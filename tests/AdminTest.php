<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Plugin\ExternalNodeBridge\Services\{Diagnostics, PrivateStore, Settings};
use Plugin\ExternalNodeBridge\Services\Upstream\{AccountManager, AccountStore};
use Symfony\Component\Yaml\Yaml;

require_once __DIR__.'/PqjcFixture.php';

final class AdminTest extends BridgeTestCase
{
    use PqjcFixture;

    public static function pqjcOnboardingFailures(): array
    {
        return [
            'page' => [503, 200, 200, null, 'pqjc_page', 'UPSTREAM_UNAVAILABLE'],
            'login' => [200, 502, 200, null, 'pqjc_login', 'UPSTREAM_UNAVAILABLE'],
            'otp' => [200, 500, 200, '两步验证失败', 'pqjc_login', 'UPSTREAM_PQJC_OTP_REJECTED'],
            'password' => [200, 500, 200, '邮箱或密码错误', 'pqjc_login', 'UPSTREAM_PQJC_CREDENTIALS_REJECTED'],
            'captcha' => [200, 422, 200, '验证码错误', 'pqjc_login', 'UPSTREAM_PQJC_VERIFICATION_FAILED'],
            'throttle' => [200, 500, 200, '请求过于频繁', 'pqjc_login', 'UPSTREAM_RATE_LIMITED'],
            'unclassified' => [200, 500, 200, 'unexpected', 'pqjc_login', 'UPSTREAM_PQJC_LOGIN_ERROR'],
            'info' => [200, 200, 500, null, 'pqjc_info', 'UPSTREAM_UNAVAILABLE'],
        ];
    }

    #[DataProvider('pqjcOnboardingFailures')]
    public function testPqjcFailureReportsStageWithoutPersistingOrEchoingSecrets(int $page, int $login, int $info, ?string $message, string $stage, string $reason): void
    {
        app('auth')->admin = (object) ['is_admin' => true];
        $this->fakePqjc($info, $login);
        $this->pqjcPageStatus = $page;
        $this->pqjcLoginError = $message === null ? null : $message.' '.self::TOTP_KEY.' sensitive-fixture';
        $before = Settings::load();
        $stores = PrivateStore::names();
        $response = $this->callAdmin('POST', 'airport', [
            'config' => ['adapter' => 'pqjc', 'email' => 'sample@example.test', 'password' => 'synthetic-credential', 'totp_secret' => self::TOTP_KEY],
            'group_ids' => [1], 'revision' => Settings::revision($before),
        ]);
        $this->assertSame(422, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertSame($stage, $data['upstream_stage']);
        $this->assertSame(max($page, $login, $info), $data['upstream_status']);
        $this->assertSame($reason, $data['error']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{16}$/D', $data['trace']);
        $rows = (new Diagnostics([]))->recent();
        $event = end($rows);
        $this->assertSame('PQJC_AUTH_FAILED', $event['event']);
        $this->assertSame($data['trace'], $event['trace']);
        $this->assertSame($reason, $event['error']);
        $this->assertSame($stage, $event['state']);
        $this->assertSame($data['upstream_status'], $event['http_status']);
        foreach (['sensitive-fixture', 'sample@', 'synthetic-credential', 'synthetic-session', self::TOTP_KEY] as $secret) {
            $this->assertStringNotContainsString($secret, json_encode([$data, $rows]));
        }
        $this->assertSame($before, Settings::load());
        $this->assertSame($stores, PrivateStore::names());
        $this->assertCount($page === 200 ? 1 : 0, $this->pqjcLogins);
    }

    public function testPqjcEncryptedOnboardingAndDistributionViaAdmin(): void
    {
        app('auth')->admin = (object) ['is_admin' => true];
        $this->fakePqjc();
        $credentials = ['email' => 'synthetic@example.test', 'password' => ' test 空格 / '];
        $response = $this->callAdmin('POST', 'airport', [
            'config' => ['adapter' => 'pqjc', 'totp_secret' => self::TOTP_KEY] + $credentials,
            'group_ids' => [1], 'revision' => Settings::revision(Settings::load()),
        ]);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $result = $response->getData(true)['result'];
        $this->assertSame(1, $result['count']);
        $this->assertSame([$credentials], $this->pqjcLogins);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['captcha_type'] === 'otp'
            && preg_match('/^[0-9]{6}$/D', $request['captcha_token']) && strlen($request['iv']) === 24 && strlen($request['key']) === 64
            && !str_contains($request->body(), self::TOTP_KEY)
            && !str_contains($request->body(), 'synthetic@') && !str_contains($request->body(), 'password'));
        Http::assertSentCount(4);
        $account = AccountStore::summary($result['source_id']);
        $this->assertSame('pqjc', $account['config']['adapter']);
        $this->assertSame(966, $account['info']['remaining_bytes']);
        $this->assertSame('Synthetic', $account['info']['plan_name']);
        $this->assertTrue($account['config']['has_totp_secret']);
        foreach ([self::TOTP_KEY, 'synthetic-session', 'synthetic@', '空格'] as $secret) {
            $this->assertStringNotContainsString($secret, json_encode($account, JSON_UNESCAPED_UNICODE).$response->getContent());
        }
        $this->assertStringContainsString('[赔钱机场] pqjc-node', $this->subscribe('user-a-token', 'meta')->getContent());
        $this->assertStringNotContainsString('pqjc-node', $this->subscribe('user-b-token', 'meta')->getContent());
    }

    public static function groupExpiryCases(): array
    {
        return [
            'new group expired before grant' => [2, -120, 0],
            'existing group expired before edit' => [1, -120, 1],
            'new group expired after grant' => [2, -30, 1],
        ];
    }

    public function testFailedGrantWriteRollsBackSettingsAndLeavesRevisionRetryable(): void
    {
        app('auth')->admin = (object) ['is_admin' => true];
        AccountStore::save('a', ['enabled' => true, 'panel_url' => 'https://panel.example',
            'auth_mode' => 'token', 'authorization' => 'synthetic-auth'], null);
        $account = AccountStore::read('a');
        $before = Settings::load();
        $revision = Settings::revision($before);
        $config = $before;
        $config['sources'][0]['group_ids'] = [1, 2];
        $body = ['config' => $config, 'revision' => $revision];
        DB::unprepared("CREATE TRIGGER reject_grant_write BEFORE UPDATE ON external_node_bridge_store
            WHEN OLD.name = 'upstream-a' BEGIN SELECT RAISE(ABORT, 'test grant write failure'); END");
        $failure = $this->callAdmin('POST', 'settings', $body);
        $this->assertSame(422, $failure->getStatusCode());
        $this->assertSame('STORAGE_UNAVAILABLE', $failure->getData(true)['error']);
        $after = Settings::load();
        $this->assertSame($before['sources'][0]['group_ids'], $after['sources'][0]['group_ids']);
        $this->assertSame($revision, Settings::revision($after));
        $this->assertSame($account, AccountStore::read('a'));

        DB::unprepared('DROP TRIGGER reject_grant_write');
        $lockedAtCommit = false;
        app('events')->listen(Illuminate\Database\Events\TransactionCommitted::class, function () use (&$lockedAtCommit) {
            $lockedAtCommit = PrivateStore::tryLocked('settings', fn () => true) === null;
        });
        $retry = $this->callAdmin('POST', 'settings', $body);
        $this->assertSame(200, $retry->getStatusCode());
        $this->assertTrue($lockedAtCommit, 'The settings lock must cover the grant transaction through commit.');
        $this->assertArrayHasKey(2, AccountStore::read('a')['group_granted_at']);
    }

    #[DataProvider('groupExpiryCases')]
    public function testEditingAuthorizedGroupsUsesEachGroupsGrantTime(int $user, int $expiryOffset, int $expectedResets): void
    {
        app('auth')->admin = (object) ['is_admin' => true];
        $now = time();
        AccountStore::save('a', ['enabled' => true, 'adapter' => 'airport', 'panel_url' => 'https://panel.example',
            'auth_mode' => 'token', 'authorization' => 'synthetic-auth'], null);
        $state = AccountStore::read('a');
        $state['rotation_policy_started_at'] = $state['expiry_cursor'] = $now - 86400;
        $state['next_check_at'] = $now + 3600;
        AccountStore::write('a', $state);

        $config = Settings::load();
        $revision = Settings::revision($config);
        $config['sources'][0]['group_ids'] = [1, 2];
        $response = $this->callAdmin('POST', 'settings', ['config' => $config, 'revision' => $revision]);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $state = AccountStore::read('a');
        $this->assertGreaterThanOrEqual($now, $state['group_granted_at'][2]);
        // Model the grant as one minute ago and exercise expiry on either side of it.
        $state['group_granted_at'][2] = $now - 60;
        AccountStore::write('a', $state);
        App\Models\User::where('id', $user)->update(['expired_at' => $now + $expiryOffset]);
        $resets = 0;
        Http::fake(function ($request) use (&$resets, $config) {
            if (str_ends_with($request->url(), '/user/resetSecurity')) {
                $resets++;
                return Http::response(['data' => true]);
            }
            return Http::response(['data' => ['subscribe_url' => $resets ? 'https://upstream.example/rotated' : $config['sources'][0]['url'],
                'uuid' => 'credential-'.$resets, 'expired_at' => null, 'u' => 0, 'd' => 0, 'transfer_enable' => 1000]]);
        });
        AccountManager::due();
        $this->assertSame($expectedResets, $resets);
        $this->assertSame($expectedResets ? 'complete' : null, AccountStore::summary('a')['rotation_phase']);
    }

    public function testAirportOnboardingAndDistribution(): void
    {
        app('auth')->admin = (object) ['is_admin' => true];
        Http::preventStrayRequests();
        Http::fake([
            'https://panel.example/api/v1/guest/comm/config' => Http::response(['data' => ['app_name' => 'Test']]),
            'https://panel.example/api/v1/passport/auth/login' => Http::response(['data' => ['auth_data' => 'synthetic-session']]),
            'https://panel.example/api/v1/user/getSubscribe' => Http::response(['data' => [
                'subscribe_url' => 'https://1.1.1.1/sub', 'uuid' => 'test', 'expired_at' => null, 'u' => 0, 'd' => 0, 'transfer_enable' => 1000,
            ]]),
            'https://1.1.1.1/sub' => Http::response(Yaml::dump(['proxies' => [self::node('airport-node')]], 6)),
        ]);
        $body = ['config' => ['panel_url' => 'https://panel.example', 'email' => 'test@example.test', 'password' => ' synthetic ',
            'rotation_interval_days' => 1],
            'prefix' => '测试机场', 'group_ids' => [1], 'revision' => Settings::revision(Settings::load())];
        $response = $this->callAdmin('POST', 'airport', $body);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertSame(1, $response->getData(true)['result']['count']);
        $id = $response->getData(true)['result']['source_id'];
        $this->assertSame(1, AccountStore::summary($id)['config']['rotation_interval_days']);
        Http::assertSent(fn ($req) => $req->url() === 'https://1.1.1.1/sub' && $req->hasHeader('User-Agent', 'clash-verge/v2.5.10'));
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/auth/login') && $req['password'] === ' synthetic ');
        $this->assertStringContainsString('测试机场 airport-node', $this->subscribe('user-a-token', 'meta')->getContent());
        $this->assertStringNotContainsString('airport-node', $this->subscribe('user-b-token', 'meta')->getContent());
        $invalid = array_replace($body, ['prefix' => 'bad,prefix', 'revision' => Settings::revision(Settings::load())]);
        $response = $this->callAdmin('POST', 'airport', $invalid);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('PREFIX_INVALID', $response->getData(true)['error']);
        $this->assertSame(422, $this->callAdmin('POST', 'airport', $body)->getStatusCode());
    }

    public function testSavedSourceOrderControlsSubscriptionNodeOrder(): void
    {
        app('auth')->admin = (object) ['is_admin' => true];
        $this->cache('a', 'mihomo', [self::node('A node')]);
        $this->cache('b', 'mihomo', [self::node('B node')]);
        $config = Settings::load();
        $config['sources'] = array_reverse($config['sources']);
        $config['sources'][0]['group_ids'] = $config['sources'][1]['group_ids'] = [1];
        $response = $this->callAdmin('POST', 'settings', [
            'config' => $config, 'revision' => Settings::revision(Settings::load()),
        ]);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertSame(['b', 'a'], array_column(Settings::load()['sources'], 'id'));
        $yaml = $this->subscribe('user-a-token', 'meta')->getContent();
        $this->assertLessThan(strpos($yaml, '[a] A node'), strpos($yaml, '[b] B node'));
    }

    public function testRotationIntervalIsValidatedAndSavedPerAccount(): void
    {
        app('auth')->admin = (object) ['is_admin' => true];
        Http::fake();
        $config = ['panel_url' => 'https://panel.example', 'auth_mode' => 'token', 'authorization' => 'synthetic'];
        $a = AccountStore::save('a', $config, null);
        AccountStore::save('b', $config, null);
        $body = ['source_id' => 'a', 'revision' => $a['revision']];
        foreach ([0, 366, 2.5, true, null] as $invalid) {
            $response = $this->callAdmin('POST', 'account-save', $body + ['config' => ['rotation_interval_days' => $invalid]]);
            $this->assertSame(422, $response->getStatusCode());
            $this->assertSame($a['revision'], AccountStore::summary('a')['revision']);
        }
        $response = $this->callAdmin('POST', 'account-save', $body + ['config' => ['rotation_interval_days' => 365]]);
        $this->assertSame(200, $response->getStatusCode());
        $account = $response->getData(true)['account'];
        $this->assertSame(365, $account['config']['rotation_interval_days']);
        // An older client may edit other fields without submitting a rotation interval.
        $response = $this->callAdmin('POST', 'account-save', ['source_id' => 'a', 'revision' => $account['revision'],
            'config' => ['check_interval' => 7200]]);
        $this->assertSame(200, $response->getStatusCode());
        $accounts = array_column($this->callAdmin('GET', 'accounts')->getData(true)['accounts'], null, 'source_id');
        $this->assertSame(365, $accounts['a']['config']['rotation_interval_days']);
        $this->assertSame(30, $accounts['b']['config']['rotation_interval_days']);
        Http::assertNothingSent();
    }

    public function testAirportSyncReadsAccountAdoptsNewUrlAndRefreshesExistingSource(): void
    {
        app('auth')->admin = (object) ['is_admin' => true];
        AccountStore::save('a', ['panel_url' => 'https://panel.example', 'adapter' => 'airport',
            'auth_mode' => 'cookie', 'cookie' => 'session=synthetic', 'enabled' => true], null);
        Http::preventStrayRequests();
        Http::fake([
            'https://panel.example/api/v1/user/getSubscribe' => Http::response(['data' => [
                'subscribe_url' => 'https://1.1.1.1/latest', 'uuid' => 'synthetic-uuid', 'plan' => ['name' => 'Gold'],
                'expired_at' => null, 'u' => 40, 'd' => 20, 'transfer_enable' => 100,
            ]]),
            'https://1.1.1.1/latest' => Http::response(Yaml::dump(['proxies' => [self::node('Latest')]], 6)),
        ]);
        $response = $this->callAdmin('POST', 'airport-sync', ['source_id' => 'a']);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $data = $response->getData(true);
        $this->assertSame('a', $data['account']['source_id']);
        $this->assertSame('Gold', $data['account']['info']['plan_name']);
        $this->assertSame(40, $data['account']['info']['remaining_bytes']);
        $this->assertSame([], $data['account']['refresh_pending']);
        $this->assertSame(1, $data['result']['count']);
        $this->assertSame('https://1.1.1.1/latest', Settings::load()['sources'][0]['url']);
        $this->assertSame(['1'], Settings::load()['sources'][0]['group_ids']);
        $this->assertStringNotContainsString('synthetic', $response->getContent());
        $this->assertStringNotContainsString('/latest', $response->getContent());
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/getSubscribe') && $request->hasHeader('Cookie', 'session=synthetic'));
        Http::assertSentCount(2);
    }

    public function testAirportSyncRefreshesUnlinkedSourceAndRejectsUncertainRotation(): void
    {
        app('auth')->admin = (object) ['is_admin' => true];
        $settings = Settings::load();
        $settings['sources'][0]['url'] = 'https://1.1.1.1/manual';
        Settings::save($settings);
        Http::preventStrayRequests();
        Http::fake(['https://1.1.1.1/manual' => Http::response(Yaml::dump(['proxies' => [self::node()]], 6))]);
        $response = $this->callAdmin('POST', 'airport-sync', ['source_id' => 'a']);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($response->getData(true)['account']);
        $this->assertSame(1, $response->getData(true)['result']['count']);

        AccountStore::write('a', ['rotation' => ['phase' => 'reset_requested']]);
        $blocked = $this->callAdmin('POST', 'airport-sync', ['source_id' => 'a']);
        $this->assertSame(422, $blocked->getStatusCode());
        $this->assertSame('UPSTREAM_ROTATION_PENDING', $blocked->getData(true)['error']);
        Http::assertSentCount(1);
    }

    private function callAdmin(string $method, string $path, array $body = [])
    {
        $router = app('router');
        $router->aliasMiddleware('admin', App\Http\Middleware\Admin::class);
        if (!collect($router->getRoutes()->getRoutes())->contains(fn ($r) => str_ends_with($r->uri(), '/admin/settings'))) {
            require dirname(__DIR__).'/ExternalNodeBridge/routes/api.php';
        }
        $request = Request::create('/api/v1/external-node-bridge/admin/'.$path, $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body));
        $request->headers->set('Accept', 'application/json');
        app()->instance('request', $request);
        return (new Illuminate\Pipeline\Pipeline(app()))->send($request)->through([
            Illuminate\Foundation\Http\Middleware\TrimStrings::class,
            Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
        ])->then(fn ($r) => $router->dispatch($r));
    }

    public function testEveryAdminRouteRejectsAnonymousAndOrdinaryUsers(): void
    {
        $routes = [['GET','session'],['GET','settings'],['POST','settings'],['POST','debug'],['GET','status'],['GET','overview'],['GET','preview?group_id=1'],['GET','export'],['POST','refresh'],['POST','airport-sync'],['POST','airport'],['GET','accounts'],['POST','account-save'],['POST','account-action'],['POST','notifications'],['POST','preflight']];
        foreach ([null, (object)['is_admin' => false]] as $user) {
            app('auth')->admin = $user;
            foreach ($routes as [$method,$path]) {
                $this->assertSame(403, $this->callAdmin($method, $path)->getStatusCode(), $path);
            }
        }
    }

    public function testSettingsReturnPlainUrlsToAuthorizedOpenConsole(): void
    {
        app('auth')->admin = (object)['is_admin' => true];
        $response = $this->callAdmin('GET', 'settings');
        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        $this->assertStringContainsString('UPSTREAM_SECRET', $response->getContent());
        $this->assertArrayNotHasKey('cache_revision', $data['config']);
        $data['config']['sources'][0]['group_ids'] = ['2'];
        $response = $this->callAdmin('POST', 'settings', ['config' => $data['config']]);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $saved = Settings::load();
        $this->assertSame($this->settings['sources'][0]['url'], $saved['sources'][0]['url']);
        $this->assertSame(['2'], $saved['sources'][0]['group_ids']);
        $this->assertSame([], Settings::authorized($saved, 1, 'mihomo'));
    }

    public function testMissingGroupCannotBeSavedAndDisabledPluginCannotBeRead(): void
    {
        app('auth')->admin = (object)['is_admin' => true];
        $c = $this->settings;
        $c['sources'][0]['group_ids'] = [999];
        $response = $this->callAdmin('POST', 'settings', ['config' => $c]);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('GROUP_NOT_FOUND', json_decode($response->getContent(), true)['error']);
        $this->assertSame(['1'], Settings::load()['sources'][0]['group_ids']);
        App\Models\Plugin::query()->update(['is_enabled' => false]);
        $response = $this->callAdmin('GET', 'export');
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('PLUGIN_DISABLED', json_decode($response->getContent(), true)['error']);
    }

    public function testOverviewAndGroupPreviewAreReadOnlyAndMaskSecrets(): void
    {
        app('auth')->admin = (object) ['is_admin' => true];
        $GLOBALS['test_templates']['clashmeta'] = str_replace('proxies: [DIRECT]', 'proxies: []', $GLOBALS['test_templates']['clashmeta']);
        $this->cache('a', 'mihomo', [self::node('Basic external')]);
        $this->cache('b', 'mihomo', [self::node('Premium external')]);
        $cache = new Plugin\ExternalNodeBridge\Services\NodeCache($this->settings, new Diagnostics($this->settings));
        $entry = $cache->read($this->settings['sources'][0]);
        $entry['via_helper'] = true;
        $cache->write($this->settings['sources'][0], 'mihomo', $entry);
        Http::fake();
        $overview = $this->callAdmin('GET', 'overview');
        $this->assertSame(200, $overview->getStatusCode(), $overview->getContent());
        $this->assertTrue($overview->headers->hasCacheControlDirective('no-store'));
        $data = json_decode($overview->getContent(), true);
        $this->assertSame(2, $data['totals']['external_nodes']);
        $this->assertSame(['a'], $data['groups'][0]['source_ids']);
        $this->assertSame(['b'], $data['groups'][1]['source_ids']);
        $this->assertTrue($data['sources'][0]['via_helper']);
        $this->assertNull($data['sources'][1]['via_helper']);
        $this->assertArrayNotHasKey('url', $data['sources'][0]);
        $this->assertStringNotContainsString('UPSTREAM_SECRET', $overview->getContent());

        $preview = $this->callAdmin('GET', 'preview?group_id=1');
        $this->assertSame(200, $preview->getStatusCode(), $preview->getContent());
        $this->assertTrue($preview->headers->hasCacheControlDirective('no-store'));
        $data = json_decode($preview->getContent(), true);
        $this->assertSame(1, $data['group_id']);
        $this->assertSame(1, $data['external_count']);
        $this->assertSame(['a'], array_column($data['sources'], 'id'));
        $this->assertStringContainsString('Basic external', $data['yaml']);
        $this->assertStringNotContainsString('Premium external', $data['yaml']);
        $this->assertStringNotContainsString('EXTERNAL_PASSWORD', $preview->getContent());
        $this->assertStringNotContainsString('UPSTREAM_SECRET', $preview->getContent());
        $missing = $this->callAdmin('GET', 'preview?group_id=999');
        $this->assertSame(422, $missing->getStatusCode());
        $this->assertSame('GROUP_NOT_FOUND', json_decode($missing->getContent(), true)['error']);
        Http::assertNothingSent();
    }

    public function testRefreshAcceptsOnlyTheSourceIdentifier(): void
    {
        app('auth')->admin = (object) ['is_admin' => true];
        $this->settings['sources'][0]['url'] = 'https://192.0.2.1/synthetic-subscription';
        Settings::save($this->settings);
        $source = $this->settings['sources'][0];
        Http::preventStrayRequests();
        Http::fake([$source['url'] => Http::response(Yaml::dump(['proxies' => [self::node()]]))]);
        $response = $this->callAdmin('POST', 'refresh', ['source_id' => 'a']);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $result = json_decode($response->getContent(), true);
        $this->assertTrue($result['ok'], $response->getContent());
        $this->assertSame('mihomo', $result['state']['target']);
        $this->assertSame(1, $result['state']['count']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === $source['url'] && $request->hasHeader('User-Agent', 'clash-verge/v2.5.10'));
    }

    public function testDebugTogglePersistsSettingsAndExportIsNoStore(): void
    {
        app('auth')->admin = (object)['is_admin' => true];
        $this->assertSame(200, $this->callAdmin('POST', 'debug', ['enabled' => true])->getStatusCode());
        $c = Settings::load();
        $this->assertTrue((new Diagnostics($c))->active());
        $this->assertGreaterThanOrEqual(time() + 3598, $c['debug_until']);
        $this->assertLessThanOrEqual(time() + 3600, $c['debug_until']);
        $response = $this->callAdmin('GET', 'export');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertStringContainsString('attachment;', $response->headers->get('Content-Disposition'));
        $this->assertStringNotContainsString('UPSTREAM_SECRET', $response->getContent());
        $this->assertSame(200, $this->callAdmin('POST', 'debug', ['enabled' => false])->getStatusCode());
        $this->assertFalse((new Diagnostics(Settings::load()))->active());
    }

    public function testNestedCredentialsSurviveRealLaravelMiddlewareAndBlankResave(): void
    {
        app('auth')->admin = (object)['is_admin' => true];
        $config = ['panel_url' => 'https://panel.example/#/login', 'email' => 'tester@example.com', 'password' => '  private password  ', 'authorization' => '', 'cookie' => '', 'api_url' => ''];
        $r = $this->callAdmin('POST', 'account-save', ['source_id' => 'a', 'config' => $config]);
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $a = json_decode($r->getContent(), true)['account'];
        $this->assertSame('  private password  ', Plugin\ExternalNodeBridge\Services\Upstream\AccountStore::read('a')['config']['password']);
        $config['password'] = '';
        $r = $this->callAdmin('POST', 'account-save', ['source_id' => 'a', 'config' => $config, 'revision' => $a['revision']]);
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $a = json_decode($r->getContent(), true)['account'];
        $this->assertSame('  private password  ', Plugin\ExternalNodeBridge\Services\Upstream\AccountStore::read('a')['config']['password']);
        $config['password'] = "bad\n";
        $r = $this->callAdmin('POST', 'account-save', ['source_id' => 'a', 'config' => $config, 'revision' => $a['revision']]);
        $this->assertSame('UPSTREAM_CREDENTIAL_CONTROL_CHARACTERS', json_decode($r->getContent(), true)['error']);
    }
}

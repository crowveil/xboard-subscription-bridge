<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Plugin\ExternalNodeBridge\Services\{BridgeException, Diagnostics, NodeCache, PrivateStore, Settings};
use Plugin\ExternalNodeBridge\Services\Upstream\{AccountManager, AccountStore, Airport, PqjcAdapter};

require_once __DIR__.'/PqjcFixture.php';

final class PqjcAccountTest extends BridgeTestCase
{
    use PqjcFixture;

    private const INPUT = ['adapter' => 'pqjc', 'auth_mode' => 'password', 'enabled' => true,
        'email' => 'demo@example.test', 'password' => ' synthetic password ', 'totp_secret' => self::TOTP_KEY];

    private function existing(array $extra = []): array
    {
        $state = $extra + ['config' => AccountStore::normalize(self::INPUT),
            'session' => 'synthetic-session', 'revision' => 'revision-a', 'next_check_at' => 0];
        AccountStore::write('a', $state);
        return $state;
    }

    private function assertRejected(string $reason, callable $operation): void
    {
        try {
            $operation();
            $this->fail('请求应被拒绝');
        } catch (BridgeException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    public function testOnboardingPinsBothOriginsAndOnlySendsTheCodeOnce(): void
    {
        $this->fakePqjc();
        $input = self::INPUT + ['panel_url' => 'https://untrusted.example', 'api_url' => 'https://untrusted.example/api/v1'];
        $result = Airport::add($input, [1], Settings::revision($this->settings));
        $id = $result['source_id'];
        $source = AccountManager::source($id);
        $this->assertSame('赔钱机场', $source['name']);
        $this->assertSame('[赔钱机场]', $source['prefix']);
        $this->assertSame(['1'], $source['group_ids']);
        $this->assertGreaterThan(0, $result['count']);
        $state = PrivateStore::read(AccountStore::name($id));
        $this->assertSame(PqjcAdapter::SITE, $state['config']['panel_url']);
        $this->assertSame(PqjcAdapter::API, $state['config']['api_url']);
        $this->assertSame(self::INPUT['password'], $state['config']['password']);
        $this->assertNotEmpty($state['session']);
        $this->assertArrayNotHasKey('rotation_policy_started_at', $state);
        $this->assertSame(self::TOTP_KEY, $state['config']['totp_secret']);
        $this->assertArrayNotHasKey('otp_code', $state['config']);
        $this->assertStringNotContainsString(self::TOTP_KEY, DB::table(PrivateStore::TABLE)->where('name', AccountStore::name($id))->value('payload'));
        $summary = AccountStore::summary($id);
        $this->assertTrue($summary['config']['has_password']);
        $this->assertTrue($summary['config']['has_totp_secret']);
        $this->assertArrayNotHasKey('email', $summary['config']);
        $visible = json_encode([$summary, $result, AccountManager::all(true), (new Diagnostics($this->settings))->recent()]);
        foreach (['totp_secret', self::INPUT['email'], self::INPUT['password'], $state['session'], self::INPUT['totp_secret']] as $value) {
            $this->assertStringNotContainsString(json_encode($value), $visible);
        }
        foreach (Http::recorded() as [$request]) {
            $this->assertStringNotContainsString(self::TOTP_KEY, $request->url().json_encode($request->headers()).$request->body());
        }
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'untrusted.example'));
        $posts = Http::recorded(fn ($request) => $request->method() === 'POST');
        $this->assertCount(1, $posts);
        $this->assertSame(PqjcAdapter::API.'/passport/auth/loginWithKEX', $posts->first()[0]->url());
        $code = $posts->first()[0]['captcha_token'];
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/D', $code);
        foreach (PrivateStore::names() as $name) {
            $this->assertStringNotContainsString(json_encode($code), json_encode(PrivateStore::read($name)));
        }
        $this->assertSame([['email' => self::INPUT['email'], 'password' => self::INPUT['password']]], $this->pqjcLogins);
    }

    public function testInvalidKeysAndNonPasswordModesAreRejectedBeforeNetworkOrStorage(): void
    {
        Http::fake();
        $revision = Settings::revision($this->settings);
        foreach ([null, '', 123456, '123456', '1234567', '12345X', 'ABCDEFGHIJKLMNOP0', "012345\n", ['123456']] as $otp) {
            $input = ['totp_secret' => $otp] + self::INPUT;
            $this->assertRejected('UPSTREAM_PQJC_TOTP_REQUIRED', fn () => Airport::add($input, [1], $revision));
            $this->assertRejected('UPSTREAM_PQJC_TOTP_REQUIRED', fn () => AccountStore::save('a', $input, null));
        }
        foreach (['token', 'cookie'] as $mode) {
            $input = ['auth_mode' => $mode] + self::INPUT;
            $this->assertRejected('UPSTREAM_ADAPTER_UNSUPPORTED', fn () => Airport::add($input, [1], $revision));
            $this->assertRejected('UPSTREAM_ADAPTER_UNSUPPORTED', fn () => AccountStore::save('a', $input, null));
        }
        $this->assertSame([], AccountStore::read('a'));
        $this->assertSame($revision, Settings::revision(Settings::load()));
        Http::assertNothingSent();
    }

    public function testBlankEditKeepsTheSameAccountAndSessionOnly(): void
    {
        Http::fake();
        $old = $this->existing();
        $edit = ['email' => '', 'password' => '', 'totp_secret' => '', 'check_interval' => 3600,
            'panel_url' => 'https://untrusted.example', 'api_url' => 'https://untrusted.example/api/v1'];
        $summary = AccountStore::save('a', $edit, $old['revision']);
        $this->assertSame(3600, $summary['config']['check_interval']);
        $current = AccountStore::read('a');
        $this->assertSame($old['session'], $current['session']);
        $this->assertSame(array_replace($old['config'], ['check_interval' => 3600]), $current['config']);
        $revision = $current['revision'];
        $this->assertRejected('UPSTREAM_CREDENTIAL_REQUIRED', fn () => AccountStore::save('a', ['email' => 'other@example.test'] + $edit, $revision));
        $this->assertRejected('UPSTREAM_PQJC_TOTP_REQUIRED', fn () => AccountStore::save('a', ['email' => 'other@example.test', 'password' => 'changed'] + $edit, $revision));
        $this->assertRejected('UPSTREAM_CONFIG_CHANGED', fn () => AccountStore::save('a', self::INPUT, $old['revision']));
        $this->assertSame($current, AccountStore::read('a'));
        Http::assertNothingSent();
    }

    public function testChangingAdapterNeverBorrowsCredentialsEvenForAnIdenticalApiUrl(): void
    {
        Http::fake();
        $old = $this->existing();
        $generic = ['adapter' => 'v2board', 'panel_url' => PqjcAdapter::API, 'email' => self::INPUT['email']];
        $this->assertRejected('UPSTREAM_CREDENTIAL_REQUIRED', fn () => AccountStore::save('a', $generic, $old['revision']));
        $saved = AccountStore::save('a', $generic + ['password' => self::INPUT['password']], $old['revision']);
        $this->assertSame(PqjcAdapter::API, $saved['config']['api_url']);
        $state = AccountStore::read('a');
        $this->assertArrayNotHasKey('session', $state);
        $this->assertArrayNotHasKey('totp_secret', $state['config']);
        $state['session'] = 'generic-session';
        AccountStore::write('a', $state);
        $this->assertRejected('UPSTREAM_CREDENTIAL_REQUIRED', fn () => AccountStore::save('a', ['password' => ''] + self::INPUT, $saved['revision']));
        $this->assertRejected('UPSTREAM_PQJC_TOTP_REQUIRED', fn () => AccountStore::save('a', ['totp_secret' => ''] + self::INPUT, $saved['revision']));
        $this->assertSame($state, AccountStore::read('a'));
        Http::assertNothingSent();
    }

    public function testAddingKeyToLegacyAccountReplacesAnExpiredSessionAndAdoptsVerifiedUrl(): void
    {
        $this->fakePqjc();
        $old = $this->existing(['session' => '', 'paused' => true, 'error' => 'UPSTREAM_PQJC_SESSION_EXPIRED']);
        $legacy = $old;
        unset($legacy['config']['totp_secret']);
        AccountStore::write('a', $legacy);
        $this->assertFalse(AccountStore::summary('a')['config']['has_totp_secret']);
        $this->cache('a', 'mihomo', [self::node()]);
        $saved = AccountStore::save('a', ['password' => '', 'email' => '', 'totp_secret' => self::INPUT['totp_secret']], $old['revision']);
        $this->assertFalse($saved['paused']);
        $this->assertNull($saved['error']);
        $this->assertSame(['mihomo'], $saved['refresh_pending']);
        $this->assertSame('pqjc', $saved['info']['family']);
        $state = AccountStore::read('a');
        $this->assertSame($old['config'], $state['config']);
        $this->assertNotEmpty($state['session']);
        $this->assertSame($state['info']['subscribe_url'], AccountManager::source('a')['url']);
        $cache = new NodeCache($this->settings, new Diagnostics($this->settings));
        $this->assertSame([], $cache->read($this->settings['sources'][0]));
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
    }

    public static function rejectedLogins(): array
    {
        return [
            'login' => [200, 422, 'UPSTREAM_LOGIN_INVALID'],
            'session' => [401, 200, 'UPSTREAM_PQJC_SESSION_EXPIRED'],
        ];
    }

    #[DataProvider('rejectedLogins')]
    public function testRejectedLoginOrSubscriptionLeavesOldStateUntouched(int $infoStatus, int $loginStatus, string $reason): void
    {
        $this->fakePqjc($infoStatus, $loginStatus);
        $old = $this->existing();
        $this->assertRejected($reason, fn () => AccountStore::save('a', ['totp_secret' => 'ABCDEFGHIJKLMNOP'], $old['revision']));
        $this->assertSame($old, AccountStore::read('a'));
        $this->assertSame($this->settings, Settings::load());
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
    }

    public function testAccountWriteFailureRollsBackSubscriptionChange(): void
    {
        $this->fakePqjc();
        $old = $this->existing();
        DB::unprepared("CREATE TRIGGER reject_account_change BEFORE UPDATE ON external_node_bridge_store
            WHEN OLD.name = 'upstream-a' BEGIN SELECT RAISE(ABORT, 'test account write failure'); END");
        $this->assertRejected('STORAGE_UNAVAILABLE', fn () => AccountStore::save('a', self::INPUT, $old['revision']));
        $this->assertSame($old, AccountStore::read('a'));
        $this->assertSame($this->settings, Settings::load());
    }

    public function testSyncReusesSessionWithoutSendingLoginOrInvokingTheHelper(): void
    {
        $this->fakePqjc();
        $old = $this->existing();
        $result = Airport::sync('a');
        $this->assertSame([], $result['account']['refresh_pending']);
        $this->assertSame('direct', $result['account']['access_via']);
        $this->assertGreaterThan(0, $result['result']['count']);
        Http::assertSent(fn ($request) => $request->url() === PqjcAdapter::API.'/user/info' && $request->hasHeader('Authorization', $old['session']));
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function testFreshSessionRejectedStopsAfterOneAttemptAndKeepsCachedNodes(): void
    {
        $this->fakePqjc(401);
        $old = $this->existing();
        $this->cache('a', 'mihomo', [self::node('cached-node')]);
        $this->assertRejected('UPSTREAM_PQJC_SESSION_EXPIRED', fn () => Airport::sync('a'));
        $state = AccountStore::read('a');
        $this->assertTrue($state['paused']);
        $this->assertSame(401, $state['http_status']);
        $this->assertArrayNotHasKey('session', $state);
        $this->assertFalse(AccountStore::suspended($state));
        $this->assertSame($this->settings, Settings::load());
        $this->assertStringContainsString('cached-node', $this->subscribe('user-a-token')->getContent());
        AccountManager::due();
        $this->assertSame($state, AccountStore::read('a'));
        $this->assertCount(1, $this->pqjcLogins);
        $this->assertCount(2, Http::recorded(fn ($request) => $request->url() === PqjcAdapter::API.'/user/info'));
    }

    public static function expiryCases(): array
    {
        return [
            'scheduled' => [401, true, 'stale-session'],
            'explicit PQJC session error' => [403, true, 'stale-session'],
            'manual sync' => [419, false, 'stale-session'],
            'missing' => [401, true, ''],
        ];
    }

    #[DataProvider('expiryCases')]
    public function testExistingAccountRefreshesOnlyOnceAndReusesNewSession(int $status, bool $scheduled, string $session): void
    {
        $this->fakePqjc();
        $this->staleStatus = $status;
        if ($status === 403) {
            $this->staleError = ['message' => '未登录或登陆已过期'];
        }
        $this->existing(['session' => $session]);
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::createFromTimestamp(1234567890));
        try {
            if ($scheduled) {
                AccountManager::due();
            } else {
                $this->assertGreaterThan(0, Airport::sync('a')['result']['count']);
            }
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
        $state = AccountStore::read('a');
        $this->assertSame('synthetic-session', $state['session'] ?? null);
        $this->assertFalse($state['paused']);
        $this->assertNull($state['error']);
        $this->assertSame('direct', $state['access_via']);
        $this->assertSame($state['info']['subscribe_url'], AccountManager::source('a')['url']);
        $this->assertGreaterThan(time(), $state['next_check_at']);
        $this->assertSame(self::TOTP_KEY, $state['config']['totp_secret']);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['captcha_token'] === '005924');
        $this->assertNull(AccountManager::run('a')['error']);
        $this->assertCount(1, $this->pqjcLogins);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
        $this->assertCount(2, Http::recorded(fn ($request) => $request->hasHeader('Authorization', 'synthetic-session')));
    }

    public function testInvalidLoginStopsAutomaticChecksAndKeepsLastConfiguration(): void
    {
        $this->fakePqjc(200, 422);
        $old = $this->existing(['session' => 'stale-session']);
        AccountManager::due();
        $state = AccountStore::read('a');
        $this->assertTrue($state['paused']);
        $this->assertSame('UPSTREAM_LOGIN_INVALID', $state['error']);
        $this->assertArrayNotHasKey('session', $state);
        $this->assertSame($old['config'], $state['config']);
        $this->assertSame($this->settings, Settings::load());
        AccountManager::due();
        $this->assertCount(1, $this->pqjcLogins);
        $this->assertStringNotContainsString(self::TOTP_KEY, json_encode([AccountStore::summary('a'), (new Diagnostics($this->settings))->recent()]));
    }

    public static function nonExpiryCases(): array
    {
        return [[403, 'UPSTREAM_ACCESS_DENIED'], [429, 'UPSTREAM_RATE_LIMITED'], [503, 'UPSTREAM_UNAVAILABLE']];
    }

    #[DataProvider('nonExpiryCases')]
    public function testUnrelatedErrorsNeverTriggerLogin(int $status, string $reason): void
    {
        $this->fakePqjc($status);
        $old = $this->existing();
        $this->assertSame($reason, AccountManager::run('a')['error']);
        $this->assertSame($old['session'], AccountStore::read('a')['session']);
        $this->assertSame([], $this->pqjcLogins);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function testLegacyAccountRetainsLiveSessionButRequiresKeyAfterExpiry(): void
    {
        $this->fakePqjc();
        $old = $this->existing();
        unset($old['config']['totp_secret']);
        AccountStore::write('a', $old);
        $this->assertNull(AccountManager::run('a')['error']);
        $old['session'] = 'stale-session';
        AccountStore::write('a', $old);
        AccountManager::due();
        $state = AccountStore::read('a');
        $this->assertSame('UPSTREAM_PQJC_TOTP_REQUIRED', $state['error']);
        $this->assertTrue($state['paused']);
        $this->assertArrayNotHasKey('session', $state);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function testForbiddenWithAccountDataIsNotTreatedAsExpiry(): void
    {
        $this->fakePqjc();
        $this->staleStatus = 403;
        $this->staleError = ['message' => '未登录或登陆已过期', 'data' => ['unexpected' => true]];
        $this->existing(['session' => 'stale-session']);
        $this->assertSame('UPSTREAM_ACCESS_DENIED', AccountManager::run('a')['error']);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function testChangingPasswordForSameAccountCanKeepSecret(): void
    {
        $this->fakePqjc();
        $old = $this->existing();
        $saved = AccountStore::save('a', ['password' => 'replacement', 'totp_secret' => ''], $old['revision']);
        $this->assertTrue($saved['config']['has_totp_secret']);
        $this->assertSame(self::TOTP_KEY, AccountStore::read('a')['config']['totp_secret']);
        $this->assertSame('replacement', $this->pqjcLogins[0]['password']);
    }

    public function testManualAndScheduledRotationNeverStartAResetOrSuspendDelivery(): void
    {
        Http::fake();
        $old = $this->existing(['rotation_policy_started_at' => 1, 'expiry_cursor' => 1, 'next_check_at' => time() + 3600]);
        User::where('id', 1)->update(['expired_at' => time() - 60]);
        AccountManager::due();
        AccountManager::run('a', 'rotate', true);
        $this->assertRejected('UPSTREAM_PQJC_RESET_UNSUPPORTED', fn () => AccountManager::run('a', 'rotate'));
        $this->assertSame($old, AccountStore::read('a'));
        $this->assertFalse(AccountStore::summary('a')['suspended']);
        Http::assertNothingSent();
    }
}

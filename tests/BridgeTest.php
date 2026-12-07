<?php

use App\Http\Controllers\V1\Client\ClientController;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Services\ServerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Plugin\ExternalNodeBridge\Services\{Diagnostics, ExternalNodeMapper, Merger, NodeCache, PrivateStore, Report, SubscriptionBridge};
use Symfony\Component\Yaml\Yaml;

final class BridgeTest extends BridgeTestCase
{
    public function testNativeTokenGateRejectsUnknownTokenBeforePlugin(): void
    {
        $this->expectException(App\Exceptions\ApiException::class);
        try {
            $this->subscribe('wrong');
        } finally {
            $this->assertSame(0, App\Services\ServerService::$calls);
        }
    }
    public function testNativeAccountGateRunsBeforePlugin(): void
    {
        $this->assertSame(403, $this->subscribe('expired-token')->getStatusCode());
        $this->assertSame(0, App\Services\ServerService::$calls);
    }
    public function testGroupsAreIsolatedAcrossSequentialRequestsAndSpoofedGroupIsIgnored(): void
    {
        $this->cache('a', 'mihomo', [self::node('A')]);
        $this->cache('b', 'mihomo', [self::node('B')]);
        foreach ([['user-a-token', '[a] A', '[b] B'], ['user-b-token', '[b] B', '[a] A'], ['user-a-token', '[a] A', '[b] B']] as [$token, $yes, $no]) {
            $r = $this->subscribe($token, 'meta', ['group_id' => 2]);
            $this->assertStringContainsString($yes, $r->getContent());
            $this->assertStringNotContainsString($no, $r->getContent());
        }
        $this->assertSame(3, App\Services\ServerService::$calls, 'Each request fetches the native node list once');
    }
    public function testGroupRevocationAndPluginDisableTakeEffectWithExistingCache(): void
    {
        $this->cache('a', 'mihomo', [self::node()]);
        $this->assertStringContainsString('[a] HK', $this->subscribe('user-a-token')->getContent());
        $c = $this->settings;
        $c['sources'][0]['group_ids'] = [];
        $this->saveSettings($c);
        $this->assertStringNotContainsString('[a] HK', $this->subscribe('user-a-token')->getContent());
        $this->saveSettings($this->settings);
        App\Models\Plugin::query()->update(['is_enabled' => false]);
        $this->assertStringNotContainsString('[a] HK', $this->subscribe('user-a-token')->getContent());
    }
    public function testCacheMissAndExpiryDoNotCallUpstream(): void
    {
        Http::fake();
        $this->assertStringContainsString('Own-1', $this->subscribe('user-a-token')->getContent());
        $this->cache('a', 'mihomo', [self::node()], 86401);
        $this->assertStringNotContainsString('[a] HK', $this->subscribe('user-a-token')->getContent());
        Http::assertNothingSent();
    }
    public static function nativeClientRequests(): array
    {
        return [
            'mihomo uses native General fallback' => [null, 'mihomo/1.19.9', 'general'],
            'default Clash Mi selects ClashMeta' => [null, self::CLASH_MI_USER_AGENT, 'meta'],
            'custom literal ClashMi header selects plain Clash' => [null, 'ClashMi/1.0.0', 'clash'],
            'native Verge selects ClashMeta' => [null, 'clash-verge/v2.4.0', 'meta'],
            'native NekoBox selects ClashMeta' => [null, 'NekoBox/1.3.0', 'meta'],
            'explicit meta wins over unknown UA' => ['meta', 'curl/8.0', 'meta'],
            'explicit unknown flag wins over Verge UA' => ['unknown-fixture', 'clash-verge/v2.4.0', 'general'],
            'Shadowrocket' => [null, 'Shadowrocket/2.2.0', 'shadowrocket'],
            'sing-box' => [null, 'sing-box/1.12.0', 'sing-box'],
            'plain Clash' => [null, 'clash/1.18.0', 'clash'],
            'unknown falls back to General' => [null, 'curl/8.0', 'general'],
            'explicit flag precedes compatible UA' => ['sing-box', 'Clash-Verge/2.0', 'sing-box'],
            'custom header with competing protocols selects sing-box' => [null, 'Clash/1.0 (sing-box/1.12)', 'sing-box'],
            'similar prefix follows native Clash matching' => [null, 'ClashMini/1.0', 'clash'],
        ];
    }

    #[DataProvider('nativeClientRequests')]
    public function testNativeFormatsReturnOnlyAuthorizedExternalNodes(?string $flag, string $userAgent, string $format): void
    {
        $GLOBALS['test_templates']['clashmeta'] = file_get_contents(dirname(__DIR__).'/ExternalNodeBridge/examples/mihomo.yaml');
        $GLOBALS['test_templates']['clash'] = Yaml::dump([
            'proxies' => [], 'proxy-groups' => [['name' => '📍 Plain Clash', 'type' => 'select', 'proxies' => []]], 'rules' => [],
        ], 5);
        // XBoard randomly picks a TLS fingerprint when a Trojan node has none.
        $fixedFingerprint = static function (array $local): array {
            $local[0]['protocol_settings']['utls'] = ['enabled' => true, 'fingerprint' => 'chrome'];
            return $local;
        };
        HookManager::registerFilter('client.subscribe.servers', $fixedFingerprint, 10);
        $tls = ['client-fingerprint' => 'firefox'];
        $this->cache('a', 'mihomo', [self::node('Shared', 'fixture-a') + $tls]);
        $this->cache('b', 'mihomo', [self::node('Shared', 'fixture-b') + $tls]);
        foreach (['a' => 1, 'b' => 2] as $source => $id) {
            $actual = $this->subscribe("user-{$source}-token", $flag, ['group_id' => 3 - $id], $userAgent);
            // Render the same records through the real controller without running the bridge hook.
            // A fresh request keeps any accidental flag rewrite in the bridge out of this baseline.
            $query = $flag === null ? [] : ['flag' => $flag];
            $headers = ['HTTP_USER_AGENT' => $userAgent, 'HTTP_HOST' => 'panel.example'];
            $nativeRequest = Request::create('/api/v1/client/subscribe', 'GET', $query, [], [], $headers);
            $user = User::findOrFail($id);
            $servers = $fixedFingerprint(ServerService::getAvailableServers($user));
            $servers[] = ExternalNodeMapper::map(self::node("[{$source}] Shared", "fixture-{$source}") + $tls);
            $native = (new ClientController())->doSubscribe($nativeRequest, $user, $servers);
            $this->assertSame(200, $actual->getStatusCode());
            $this->assertSame($native->headers->get('Content-Type'), $actual->headers->get('Content-Type'));
            $this->assertSame($native->headers->get('subscription-userinfo'), $actual->headers->get('subscription-userinfo'));
            $body = $actual->getContent();
            $this->assertSame($native->getContent(), $body);
            if ($format === 'sing-box') {
                $nodes = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['outbounds'];
                $trojans = array_filter($nodes, fn ($node) => $node['type'] === 'trojan');
                $credentials = array_column($trojans, 'password', 'tag');
            } elseif (in_array($format, ['clash', 'meta'], true)) {
                $yaml = Yaml::parse($body);
                $nodes = $yaml['proxies'];
                $credentials = array_column($nodes, 'password', 'name');
                $this->assertCount(2, $nodes);
                $this->assertSame($format === 'meta' ? '🚀 节点选择' : '📍 Plain Clash', $yaml['proxy-groups'][0]['name']);
                $this->assertSame(array_keys($credentials), $yaml['proxy-groups'][0]['proxies']);
            } else {
                $links = base64_decode($body, true);
                $this->assertIsString($links);
                $lines = preg_split('/\r?\n/', trim($links));
                if ($format === 'shadowrocket') {
                    $this->assertStringStartsWith('STATUS=', array_shift($lines));
                }
                $credentials = [];
                foreach ($lines as $link) {
                    $parts = parse_url($link);
                    $this->assertSame('trojan', $parts['scheme']);
                    parse_str($parts['query'], $options);
                    $this->assertSame($format === 'shadowrocket', isset($options['tfo']));
                    $credentials[rawurldecode($parts['fragment'])] = $parts['user'];
                }
            }
            $this->assertSame(["Own-{$id}" => "user-{$source}-private", "[{$source}] Shared" => "fixture-{$source}"], $credentials);
        }
    }

    public function testUnusableDependencyFallsBackToExactNativeBody(): void
    {
        $original = $this->subscribe('user-a-token')->getContent();
        $this->cache('a', 'mihomo', [self::node() + ['dialer-proxy' => 'Missing']]);
        $this->assertSame($original, $this->subscribe('user-a-token')->getContent());
    }

    public function testNativeAdminGateRejectsAnonymousAndNonAdmin(): void
    {
        $r = Illuminate\Http\Request::create('/admin/export');
        $middleware = new App\Http\Middleware\Admin();
        $this->assertSame(403, $middleware->handle($r, fn () => response('secret'))->getStatusCode());
        app('auth')->admin = (object)['is_admin' => false];
        $this->assertSame(403, $middleware->handle($r, fn () => response('secret'))->getStatusCode());
        app('auth')->admin = (object)['is_admin' => true];
        $this->assertSame('allowed', $middleware->handle($r, fn () => response('allowed'))->getContent());
    }
    public function testDiagnosticsDiscardSecretsAndDebugExpiry(): void
    {
        $log = new Diagnostics($this->settings);
        $log->record('CHECK', ['url' => 'https://secret.example/?token=LEAK', 'password' => 'LEAK', 'body' => 'LEAK', 'error' => 'https://secret.example', 'count' => 3, 'source_id' => 'a']);
        $this->cache('a', 'mihomo', [self::node()]);
        $this->subscribe('user-a-token');
        $report = json_encode(Report::make($this->settings), JSON_THROW_ON_ERROR);
        foreach (['LEAK', 'UPSTREAM_SECRET', 'EXTERNAL_PASSWORD', 'user-a-token', 'secret.example'] as $secret) {
            $this->assertStringNotContainsString($secret, $report);
        }
        $this->assertStringContainsString('CHECK', $report);
        $expired = new Diagnostics(array_replace($this->settings, ['debug_until' => time() - 1]));
        $expired->record('SHOULD_NOT_APPEAR');
        $this->assertStringNotContainsString('SHOULD_NOT_APPEAR', json_encode($expired->recent()));
    }
    public function testCacheIsEncryptedAndRevisionInvalidatesIt(): void
    {
        $this->cache('a', 'mihomo', [self::node()]);
        $source = $this->settings['sources'][0];
        $cache = new NodeCache($this->settings, new Diagnostics($this->settings));
        $payload = DB::table(PrivateStore::TABLE)->where('name', 'cache-'.$cache->key($source))->value('payload');
        $this->assertIsString($payload);
        $this->assertStringNotContainsString('EXTERNAL_PASSWORD', $payload);
        $decoded = json_decode(Crypt::decryptString($payload), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([self::node()], $decoded['nodes']);
        $this->assertSame($decoded, $cache->read($source));
        $c = array_replace($this->settings, ['cache_revision' => 'next']);
        $this->assertSame([], (new NodeCache($c, new Diagnostics($c)))->read($source));
    }

    public function testNativeFiltersAndTemplateApplyToTheMappedList(): void
    {
        $GLOBALS['test_settings']['show_protocol_to_server_enable'] = true;
        $GLOBALS['test_templates']['clashmeta'] = Yaml::dump([
            'proxies' => [],
            'proxy-groups' => [['name' => '🚀 Group', 'type' => 'select', 'proxies' => ['DIRECT']]],
            'rules' => ['MATCH,🚀 Group'],
        ], 5);
        $this->cache('a', 'mihomo', [
            self::node('Exit'),
            self::node('Relay') + ['dialer-proxy' => 'Exit'],
            ['type' => 'wireguard', 'name' => 'Tunnel', 'server' => 'tunnel.example', 'port' => 51820,
                'private-key' => base64_encode(str_repeat('p', 32))],
        ]);
        $full = Yaml::parse($this->subscribe('user-a-token', 'meta')->getContent());
        $names = array_column($full['proxies'], 'name');
        $this->assertSame(['[trojan]Own-1', '[trojan][a] Exit'], $names);
        $this->assertSame(['DIRECT', ...$names], $full['proxy-groups'][0]['proxies']);
        $this->assertSame('🚀 Group', $full['proxy-groups'][0]['name']);
        $this->assertContains('MATCH,🚀 Group', $full['rules']);

        $filter = $this->subscribe('user-a-token', 'meta', ['types' => 'trojan', 'filter' => 'Exit']);
        $filtered = array_column(Yaml::parse($filter->getContent())['proxies'], 'name');
        $this->assertContains('[trojan][a] Exit', $filtered);
        $this->assertNotContains('[trojan]Own-1', $filtered);
        $empty = $this->subscribe('user-a-token', 'meta', ['types' => 'vless']);
        $this->assertEmpty(Yaml::parse($empty->getContent())['proxies']);
    }

    public function testVersionedNativeFormatFiltersExternalHysteria2(): void
    {
        $this->cache('a', 'mihomo', [self::node('Always'), [
            'type' => 'hysteria2', 'name' => 'Hy2', 'server' => 'hy.example', 'port' => 443, 'password' => 'test',
        ]]);
        foreach (['verge/1.2.0' => false, 'verge/1.3.8' => true] as $ua => $supportsHy2) {
            $response = $this->subscribe('user-a-token', null, [], $ua);
            $this->assertSame(200, $response->getStatusCode());
            $names = array_column(Yaml::parse($response->getContent())['proxies'], 'name');
            $this->assertContains('[a] Always', $names);
            $this->assertSame($supportsHy2, in_array('[a] Hy2', $names, true));
        }
    }

    public function testNodeLimitPreservesTheNativeListWithoutPartialInjection(): void
    {
        $own = array_map(static fn ($id) => ['name' => "Own {$id}"], range(1, Merger::MAX_NODES - 1));
        $user = User::findOrFail(1);
        $this->cache('a', 'mihomo', [self::node('Fits')]);
        $combined = SubscriptionBridge::handle($own, $user);
        $this->assertCount(Merger::MAX_NODES, $combined);
        $this->assertSame('[a] Fits', end($combined)['name']);
        $this->cache('a', 'mihomo', [self::node('Fits'), self::node('Exceeds limit')]);
        $this->assertSame($own, SubscriptionBridge::handle($own, $user));
    }
}

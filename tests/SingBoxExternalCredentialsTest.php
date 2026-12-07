<?php

use App\Protocols\SingBox;
use App\Services\Plugin\HookManager;
use PHPUnit\Framework\Attributes\DataProvider;

final class SingBoxExternalCredentialsTest extends BridgeTestCase
{
    private const USERS = [
        1 => '00000000-0000-4000-8000-000000000001',
        2 => '00000000-0000-4000-8000-000000000002',
    ];
    private const INPUT_TYPES = ['vless', 'vmess', 'trojan', 'hysteria2', 'anytls', 'ss'];

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('XB_TEST_NATIVE_SINGBOX') === '1') {
            // Test the upstream baseline with exactly the same subscriptions and assertions.
            $this->app->bind(SingBox::class, SingBox::class);
        }
        foreach (self::USERS as $id => $uuid) {
            App\Models\User::whereKey($id)->update(['uuid' => $uuid]);
        }
        foreach ($this->settings['sources'] as &$source) {
            $source['group_ids'] = [1, 2];
        }
        unset($source);
        $this->saveSettings($this->settings);
        HookManager::registerFilter('client.subscribe.servers', function (array $servers, $user) {
            foreach (self::INPUT_TYPES as $type) {
                $settings = match ($type) {
                    'hysteria2' => ['version' => 2],
                    'ss' => ['cipher' => 'aes-128-gcm'],
                    default => ['network' => 'tcp', 'tls' => 1],
                };
                $servers[] = [
                    'name' => 'Local '.$type,
                    'type' => match ($type) {
                        'ss' => 'shadowsocks',
                        'hysteria2' => 'hysteria',
                        default => $type,
                    },
                    'host' => 'local.example', 'port' => 443, 'tags' => [],
                    'password' => $type === 'ss' ? 'local-ss-fixture' : $user->uuid,
                    'protocol_settings' => $settings,
                ];
            }
            return $servers;
        }, 10);
    }

    public static function clients(): array
    {
        return [['sing-box/1.13.0'], ['Hiddify/2.5.0'], ['SFM/1.13.0']];
    }

    #[DataProvider('clients')]
    public function testMixedSubscriptionKeepsEachNodesCredentialAcrossUsers(string $userAgent): void
    {
        $airports = $this->cacheAirports();
        $wrongCredentials = [];
        foreach (self::USERS as $id => $uuid) {
            $outbounds = $this->requestOutbounds($id, $userAgent);
            foreach (self::INPUT_TYPES as $type) {
                $field = self::credentialField($type);
                $this->assertSame($type === 'ss' ? 'local-ss-fixture' : $uuid, $outbounds['Local '.$type][$field]);
            }
            foreach ($airports as $tag => [$type, $credential]) {
                $this->assertArrayHasKey($tag, $outbounds, $userAgent);
                $this->assertSame($type === 'ss' ? 'shadowsocks' : $type, $outbounds[$tag]['type']);
                if (($outbounds[$tag][self::credentialField($type)] ?? null) !== $credential) {
                    $wrongCredentials[] = "user {$id}, {$tag}";
                }
                $this->assertContains($tag, $outbounds['Select']['outbounds']);
            }
        }
        $this->assertSame([], $wrongCredentials, 'Incorrect external outbound credentials');
    }

    public function testLocalOnlyResponseMatchesNativeGenerator(): void
    {
        // Distinct node-level values expose a patch that accidentally overrides unmarked nodes.
        HookManager::registerFilter('client.subscribe.servers', function (array $servers) {
            foreach ($servers as &$server) {
                $server['password'] = 'local-node-value';
            }
            return $servers;
        }, 11);
        $actual = $this->subscribe('user-a-token', null, [], 'sing-box/1.13.0');
        $this->assertSame(200, $actual->getStatusCode());
        $this->app->bind(SingBox::class, SingBox::class);
        $native = $this->subscribe('user-a-token', null, [], 'sing-box/1.13.0');
        $this->assertSame(200, $native->getStatusCode());
        $this->assertSame($native->getContent(), $actual->getContent());
    }

    public function testNativeClientVersionFilteringAppliesToExternalHysteria2(): void
    {
        $this->cacheAirports();
        $outbounds = $this->requestOutbounds(1, 'sing-box/1.4.0');
        foreach (['Local hysteria2', '[a] hysteria2', '[b] hysteria2'] as $tag) {
            $this->assertArrayNotHasKey($tag, $outbounds);
            $this->assertNotContains($tag, $outbounds['Select']['outbounds']);
        }
        $this->assertArrayHasKey('[a] trojan', $outbounds);
    }

    private function requestOutbounds(int $id, string $userAgent): array
    {
        $response = $this->subscribe($id === 1 ? 'user-a-token' : 'user-b-token', null, [], $userAgent);
        $this->assertSame(200, $response->getStatusCode());
        $json = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        return array_column($json['outbounds'], null, 'tag');
    }

    private static function credentialField(string $type): string
    {
        return in_array($type, ['vless', 'vmess'], true) ? 'uuid' : 'password';
    }

    private function cacheAirports(): array
    {
        $expected = [];
        foreach (['a', 'b'] as $index => $source) {
            $proxies = [];
            foreach (self::INPUT_TYPES as $protocolIndex => $type) {
                $field = self::credentialField($type);
                $credential = $field === 'uuid'
                    ? sprintf('00000000-0000-4000-8000-%012d', 100 * ($index + 1) + $protocolIndex)
                    : 'fixture-'.$source.'-'.$type;
                $proxy = [
                    'type' => $type, 'name' => $type, 'server' => $source.'.example', 'port' => 443,
                    $field => $credential,
                ];
                if ($type === 'ss') {
                    $proxy['cipher'] = 'aes-128-gcm';
                }
                $proxies[] = $proxy;
                $expected['['.$source.'] '.$type] = [$type, $credential];
            }
            $this->cache($source, 'mihomo', $proxies);
        }
        return $expected;
    }
}

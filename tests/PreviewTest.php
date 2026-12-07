<?php

use Illuminate\Support\Facades\Http;
use Plugin\ExternalNodeBridge\Services\Preview;
use Symfony\Component\Yaml\Yaml;

final class PreviewTest extends BridgeTestCase
{
    public function testPreviewMasksCredentialsAndCountsOnlyDistributedNodes(): void
    {
        Http::fake();
        $vless = ['name' => 'Vless', 'type' => 'vless', 'server' => 'node.example', 'port' => 443, 'uuid' => '11111111-1111-4111-8111-111111111111'];
        $wireguard = ['name' => 'WG', 'type' => 'wireguard', 'server' => 'node.example', 'port' => 443,
            'private-key' => 'SYNTHETIC_PRIVATE_KEY', 'pre-shared-key' => 'SYNTHETIC_PRESHARED_KEY',
            'peers' => [['pre-shared-key' => 'SYNTHETIC_NESTED_PRESHARED_KEY']]];
        $this->cache('a', 'mihomo', [self::node('Trojan'), $vless, $wireguard, self::node('Broken') + ['dialer-proxy' => 'Missing']]);
        $this->cache('b', 'mihomo', [self::node('Unauthorized', 'SYNTHETIC_OTHER_GROUP')]);

        $preview = Preview::make($this->settings, 1);
        $this->assertSame(1, $preview['group_id']);
        $this->assertSame(1, $preview['self_count']);
        $this->assertSame(2, $preview['external_count']);
        $this->assertArrayNotHasKey('separator_count', $preview);
        $this->assertSame([['id' => 'a', 'name' => 'a', 'count' => 2, 'state' => 'ok']], $preview['sources']);
        $this->assertSame([
            ['name' => '🚀 节点选择', 'type' => 'select', 'count' => 4],
            ['name' => '♻️ 自动选择', 'type' => 'url-test', 'count' => 3],
        ], $preview['groups']);
        $serialized = json_encode($preview, JSON_THROW_ON_ERROR);
        foreach (['EXTERNAL_PASSWORD', $vless['uuid'], $wireguard['private-key'], $wireguard['pre-shared-key'],
            $wireguard['peers'][0]['pre-shared-key'], '00000000-0000-4000-8000-000000000000', 'SYNTHETIC_OTHER_GROUP', 'UPSTREAM_SECRET'] as $secret) {
            $this->assertStringNotContainsString($secret, $serialized);
        }
        $byName = array_column(Yaml::parse($preview['yaml'])['proxies'], null, 'name');
        $this->assertCount(3, $byName);
        $this->assertSame('***', $byName['Own-']['password']);
        $this->assertSame('***', $byName['[a] Trojan']['password']);
        $this->assertSame('***', $byName['[a] Vless']['uuid']);
        $this->assertArrayNotHasKey('[a] WG', $byName);
        $this->assertArrayNotHasKey('[a] Broken', $byName);
        Http::assertNothingSent();
    }
}

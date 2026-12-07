<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugin\ExternalNodeBridge\Services\ExternalNodeMapper;

final class ExternalNodeMapperTest extends TestCase
{
    private const ENDPOINT = ['name' => 'Airport A', 'server' => 'edge.example', 'port' => '443'];
    private const ID = '173312d4-90c1-4bb6-a576-71c6ab17e364';

    #[DataProvider('supportedNodes')]
    public function testMapsOnlyClientConnectionData(string $type, array $fields, string $nativeType, string $credential): void
    {
        $server = ExternalNodeMapper::map(self::ENDPOINT + ['type' => $type] + $fields);
        self::assertNotNull($server);
        self::assertTrue($server[ExternalNodeMapper::MARKER]);
        self::assertSame($credential, $server['password']);
        self::assertSame($nativeType, $server['type']);
        self::assertSame(443, $server['port']);
        self::assertSame('edge.example', $server['host']);
        self::assertSame('Airport A', $server['name']);
        self::assertArrayNotHasKey('id', $server);
        self::assertArrayNotHasKey('group_ids', $server);
    }

    public static function supportedNodes(): array
    {
        return [
            'VLESS' => ['vless', ['uuid' => self::ID], 'vless', self::ID],
            'VMess' => ['vmess', ['uuid' => self::ID], 'vmess', self::ID],
            'Trojan' => ['trojan', ['password' => 'case-sensitive!'], 'trojan', 'case-sensitive!'],
            'AnyTLS' => ['anytls', ['password' => 'leading and trailing '], 'anytls', 'leading and trailing '],
            'Hysteria2' => ['hysteria2', ['password' => 0], 'hysteria', '0'],
            'Shadowsocks' => ['ss', ['password' => 'example-ss', 'cipher' => 'aes-128-gcm'], 'shadowsocks', 'example-ss'],
        ];
    }

    public function testRealityWebsocketAndTlsNamesRemainDistinct(): void
    {
        $server = ExternalNodeMapper::map(self::ENDPOINT + [
            'type' => 'vless', 'uuid' => self::ID, 'tls' => true, 'skip-cert-verify' => false,
            'servername' => 'tls.example', 'client-fingerprint' => 'chrome',
            'network' => 'ws', 'ws-opts' => ['path' => '/web', 'headers' => ['Host' => 'transport.example']],
            'reality-opts' => ['public-key' => 'example-key', 'short-id' => '01'],
        ]);
        $settings = $server['protocol_settings'];
        self::assertSame(2, $settings['tls']);
        self::assertSame('example-key', $settings['reality_settings']['public_key']);
        self::assertSame('01', $settings['reality_settings']['short_id']);
        self::assertSame('tls.example', $settings['reality_settings']['server_name']);
        self::assertFalse($settings['reality_settings']['allow_insecure']);
        self::assertSame('chrome', $settings['utls']['fingerprint']);
        self::assertSame('/web', $settings['network_settings']['path']);
        self::assertSame('transport.example', $settings['network_settings']['headers']['Host']);
    }

    public function testHysteriaPreservesIndependentObfuscationPasswordAndPortRange(): void
    {
        $server = ExternalNodeMapper::map(self::ENDPOINT + [
            'type' => 'hysteria2', 'password' => 'upstream', 'obfs' => 'salamander', 'obfs-password' => 'separate',
            'ports' => '10000-10100', 'hop-interval' => 15, 'up' => '50', 'sni' => 'tls.example',
        ]);
        self::assertSame('upstream', $server['password']);
        self::assertSame('10000-10100', $server['ports']);
        self::assertSame(2, $server['protocol_settings']['version']);
        self::assertSame('separate', $server['protocol_settings']['obfs']['password']);
        self::assertSame(50, $server['protocol_settings']['bandwidth']['up']);
    }

    public function testPublicEchFieldsRoundTripThroughNativeClashMeta(): void
    {
        $options = ['enable' => true, 'config' => base64_encode('example ECHConfigList'), 'query-server-name' => 'ech.example'];
        $node = self::ENDPOINT + ['type' => 'trojan', 'password' => 'fixture', 'ech-opts' => $options];
        $server = ExternalNodeMapper::map($node);
        $ech = $server['protocol_settings']['tls_settings']['ech'];
        self::assertSame("-----BEGIN ECH CONFIGS-----\n".$options['config']."\n-----END ECH CONFIGS-----", $ech['config']);
        self::assertSame('ech.example', $ech['query_server_name']);
        self::assertArrayNotHasKey('key', $ech);
        $output = App\Protocols\ClashMeta::buildTrojan($server['password'], $server);
        self::assertSame($options, $output['ech-opts']);
        foreach (['anytls', 'hysteria2'] as $type) {
            $server = ExternalNodeMapper::map(array_replace($node, ['type' => $type]));
            self::assertSame($ech, $server['protocol_settings']['tls']['ech']);
        }
    }

    #[DataProvider('transports')]
    public function testRetainsRepresentableTransportSettings(array $input, string $network, array $expected): void
    {
        $server = ExternalNodeMapper::map(self::ENDPOINT + ['type' => 'vless', 'uuid' => self::ID] + $input);
        self::assertSame($network, $server['protocol_settings']['network']);
        self::assertSame($expected, $server['protocol_settings']['network_settings']);
    }

    public static function transports(): array
    {
        $headers = ['Host' => 'edge.example', 'X-Public-Test' => 'fixture'];
        $http = ['method' => 'GET', 'headers' => ['Host' => ['edge.example']], 'path' => ['/a', '/b']];
        $xhttp = ['host' => 'edge.example', 'mode' => 'stream-up', 'path' => '/x'];
        $h2 = ['path' => '/h2', 'host' => ['a.example', 'b.example']];
        return [
            'WebSocket headers' => [['network' => 'ws', 'ws-opts' => ['headers' => $headers]], 'ws', ['path' => '/', 'headers' => $headers]],
            'HTTPUpgrade' => [['network' => 'ws', 'ws-opts' => ['v2ray-http-upgrade' => true, 'headers' => $headers]], 'httpupgrade',
                ['path' => '/', 'headers' => $headers, 'host' => 'edge.example']],
            'H2' => [['network' => 'h2', 'h2-opts' => $h2], 'h2', $h2],
            'HTTP camouflage' => [['network' => 'http', 'http-opts' => $http], 'tcp', ['header' => ['type' => 'http', 'request' => $http]]],
            'XHTTP' => [['network' => 'xhttp', 'xhttp-opts' => $xhttp], 'xhttp', $xhttp],
        ];
    }

    public function testVlessClientEncryptionAndMultiplexRoundTrip(): void
    {
        $smux = ['enabled' => true, 'protocol' => 'h2mux', 'max-connections' => 2, 'padding' => true,
            'brutal-opts' => ['enabled' => true, 'up' => 10, 'down' => 25]];
        $server = ExternalNodeMapper::map(self::ENDPOINT + ['type' => 'vless', 'uuid' => self::ID, 'encryption' => 'fixture-client-key', 'smux' => $smux]);
        self::assertSame(['enabled' => true, 'encryption' => 'fixture-client-key'], $server['protocol_settings']['encryption']);
        self::assertSame(25, $server['protocol_settings']['multiplex']['brutal']['down_mbps']);
        $output = App\Protocols\ClashMeta::buildVless($server['password'], $server);
        self::assertSame('fixture-client-key', $output['encryption']);
        self::assertSame($smux, $output['smux']);
    }

    public function testShadowsocksPluginUsesNativeSip003Options(): void
    {
        $ss = self::ENDPOINT + ['type' => 'ss', 'password' => 'fixture', 'cipher' => 'aes-128-gcm'];
        $params = ['mode' => 'tls', 'host' => 'edge.example'];
        $server = ExternalNodeMapper::map($ss + ['plugin' => 'obfs', 'plugin-opts' => $params]);
        self::assertSame('obfs-local', $server['protocol_settings']['plugin']);
        self::assertSame('obfs=tls;obfs-host=edge.example', $server['protocol_settings']['plugin_opts']);
        $output = App\Protocols\ClashMeta::buildShadowsocks($server['password'], $server);
        self::assertSame($params, $output['plugin-opts']);
        $server = ExternalNodeMapper::map($ss + ['plugin' => 'v2ray-plugin', 'plugin-opts' => [
            'mode' => 'websocket', 'tls' => true, 'host' => 'edge.example', 'path' => '/ws',
        ]]);
        self::assertSame('mode=websocket;tls;host=edge.example;path=/ws', $server['protocol_settings']['plugin_opts']);
    }

    #[DataProvider('unsupportedNodes')]
    public function testSkipsFieldsThatCannotSafelyBecomeANativeServer(array $proxy): void
    {
        self::assertNull(ExternalNodeMapper::map($proxy + self::ENDPOINT));
    }

    public static function unsupportedNodes(): array
    {
        return [
            'unknown type' => [['type' => 'unknown']],
            'cannot reuse a TUIC UUID as a password' => [['type' => 'tuic', 'uuid' => self::ID, 'password' => 'different']],
            'blank password' => [['type' => 'hysteria2', 'password' => '']],
            'multiline password in line-oriented subscription formats' => [['type' => 'trojan', 'password' => "a\nb"]],
            'multiline nested transport setting' => [['type' => 'vless', 'uuid' => self::ID, 'network' => 'ws', 'ws-opts' => ['path' => "/a\rb"]]],
            'missing UUID' => [['type' => 'vless', 'password' => 'not-a-uuid']],
            'port above 65535' => [['type' => 'trojan', 'password' => 'p', 'port' => 65536]],
            'unsupported port range without a primary port' => [['type' => 'hysteria2', 'password' => 'p', 'port' => null, 'ports' => '1000-1005']],
            'security mode must be a boolean' => [['type' => 'vless', 'uuid' => self::ID, 'tls' => 'false']],
            'incomplete Reality' => [['type' => 'vless', 'uuid' => self::ID, 'tls' => true, 'reality-opts' => []]],
            'do not drop pinned certificate' => [['type' => 'trojan', 'password' => 'p', 'fingerprint' => 'pin']],
            'do not drop client certificate' => [['type' => 'trojan', 'password' => 'p', 'client-cert' => 'cert']],
            'do not coerce an unsupported transport to TCP' => [['type' => 'vless', 'uuid' => self::ID, 'network' => 'other']],
            'malformed WS headers' => [['type' => 'vmess', 'uuid' => self::ID, 'network' => 'ws', 'ws-opts' => ['headers' => 'broken']]],
            'ill-formed header' => [['type' => 'vmess', 'uuid' => self::ID, 'network' => 'ws', 'ws-opts' => ['headers' => ['Bad Header' => 'custom']]]],
            'ECH private key' => [['type' => 'trojan', 'password' => 'p', 'ech-opts' => ['enable' => true, 'key' => 'private']]],
            'malformed ECH config' => [['type' => 'trojan', 'password' => 'p', 'ech-opts' => ['enable' => true, 'config' => [1]]]],
            'ECH needs TLS' => [['type' => 'vmess', 'uuid' => self::ID, 'ech-opts' => ['enable' => true]]],
            'mismatched transport options' => [['type' => 'vless', 'uuid' => self::ID, 'network' => 'grpc', 'h2-opts' => []]],
            'ambiguous SIP003 values' => [['type' => 'ss', 'password' => 'p', 'cipher' => 'aes-128-gcm', 'plugin' => 'obfs', 'plugin-opts' => ['mode' => 'tls', 'host' => 'a;b']]],
            'unsupported VMess alternative ID' => [['type' => 'vmess', 'uuid' => self::ID, 'alterId' => 8]],
            'mismatched obfuscation' => [['type' => 'hysteria2', 'password' => 'p', 'obfs-password' => 'no-obfs']],
            'injected metadata' => [['type' => 'trojan', 'password' => 'p', ExternalNodeMapper::MARKER => true, 'group_ids' => [123]]],
        ];
    }
}

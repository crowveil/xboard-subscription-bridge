<?php

namespace Plugin\ExternalNodeBridge\Services;

use App\Models\Server;

final class ExternalNodeMapper
{
    public const MARKER = '_external_node_bridge';

    private const COMMON = ['type', 'name', 'server', 'port', 'udp'];
    private const TLS = ['tls', 'sni', 'servername', 'skip-cert-verify', 'client-fingerprint', 'ech-opts'];
    private const STREAM = ['network', 'ws-opts', 'grpc-opts', 'h2-opts', 'http-opts', 'smux'];
    private const FIELDS = [
        'vmess' => ['uuid', 'alterId', 'cipher', ...self::TLS, ...self::STREAM],
        'vless' => ['uuid', 'alterId', 'cipher', 'encryption', 'flow', 'reality-opts', 'xhttp-opts', ...self::TLS, ...self::STREAM],
        'trojan' => ['password', 'reality-opts', ...self::TLS, ...self::STREAM],
        'hysteria2' => ['password', 'obfs', 'obfs-password', 'up', 'down', 'ports', 'hop-interval', ...self::TLS],
        'anytls' => ['password', 'alpn', ...self::TLS],
        'ss' => ['password', 'cipher', 'plugin', 'plugin-opts'],
    ];

    /** Return a request-local server in XBoard's subscription format, or skip an unrepresentable node. */
    public static function map(array $proxy): ?array
    {
        if (!Merger::valid($proxy)) {
            return null;
        }
        $type = $proxy['type'];
        // Use an allowlist. In particular, ignoring a dialer, client certificate, certificate pin or
        // unknown transport option here would silently change the connection.
        if (!isset(self::FIELDS[$type]) || array_diff(array_keys($proxy), self::COMMON, self::FIELDS[$type])) {
            return null;
        }
        $port = $proxy['port'] ?? null;
        if ((!is_int($port) && !(is_string($port) && ctype_digit($port))) || (int) $port < 1 || (int) $port > 65535) {
            return null;
        }
        $key = in_array($type, ['vless', 'vmess'], true) ? 'uuid' : 'password';
        $password = $proxy[$key] ?? null;
        if ((!is_string($password) && !is_int($password)) || trim((string) $password) === '') {
            return null;
        }
        // Several native INI and URI formatters write values directly into a single line.
        if ((isset($proxy['udp']) && !is_bool($proxy['udp'])) || self::hasControlCharacter($proxy)) {
            return null;
        }

        $settings = self::settings($type, $proxy);
        if ($settings === null) {
            return null;
        }
        $nativeType = match ($type) {
            'ss' => 'shadowsocks',
            'hysteria2' => 'hysteria',
            default => $type,
        };
        // Fill the defaults expected by the native generators via an unsaved Server instance.
        $server = new Server();
        $server->type = $nativeType;
        $server->protocol_settings = $settings;
        $record = [
            self::MARKER => true, 'name' => $proxy['name'], 'type' => $nativeType,
            'host' => $proxy['server'], 'port' => (int) $port, 'password' => (string) $password,
            'protocol_settings' => array_replace($server->protocol_settings, $settings),
            'tags' => [], 'rate' => 1, 'is_online' => true,
        ];
        if (isset($proxy['ports'])) {
            $record['ports'] = $proxy['ports'];
        }
        return $record;
    }

    private static function hasControlCharacter(array $values): bool
    {
        foreach ($values as $value) {
            if ((is_string($value) && preg_match('/[\x00-\x1f\x7f]/', $value)) || (is_array($value) && self::hasControlCharacter($value))) {
                return true;
            }
        }
        return false;
    }

    private static function settings(string $type, array $proxy): ?array
    {
        if ($type === 'ss') {
            return self::shadowsocks($proxy);
        }
        foreach (['sni', 'servername', 'client-fingerprint', 'flow'] as $key) {
            if (isset($proxy[$key]) && !is_string($proxy[$key])) {
                return null;
            }
        }
        foreach (['tls', 'skip-cert-verify'] as $key) {
            if (isset($proxy[$key]) && !is_bool($proxy[$key])) {
                return null;
            }
        }
        if (isset($proxy['sni'], $proxy['servername']) && $proxy['sni'] !== $proxy['servername']) {
            return null;
        }
        $mandatoryTls = in_array($type, ['trojan', 'anytls', 'hysteria2'], true);
        $useTls = $proxy['tls'] ?? $mandatoryTls;
        $tls = ['server_name' => $proxy['sni'] ?? $proxy['servername'] ?? null, 'allow_insecure' => $proxy['skip-cert-verify'] ?? false];
        if (array_key_exists('ech-opts', $proxy)) {
            $ech = self::ech($proxy['ech-opts']);
            if ($ech === null || ($ech['enabled'] && (!$useTls || isset($proxy['reality-opts'])))) {
                return null;
            }
            $tls['ech'] = $ech;
        }
        if (!$useTls && ($mandatoryTls || $tls['server_name'] !== null || $tls['allow_insecure'] || !empty($proxy['client-fingerprint']))) {
            return null;
        }

        $settings = [];
        if (isset($proxy['client-fingerprint'])) {
            $settings['utls'] = ['enabled' => true, 'fingerprint' => $proxy['client-fingerprint']];
        }
        if ($type === 'hysteria2') {
            $hysteria = self::hysteriaSettings($proxy, $tls);
            return $hysteria === null ? null : $settings + $hysteria;
        }
        if ($type === 'anytls') {
            if (isset($proxy['alpn'])) {
                if (!is_array($proxy['alpn']) || !array_is_list($proxy['alpn']) || array_filter($proxy['alpn'], 'is_string') !== $proxy['alpn']) {
                    return null;
                }
                $settings['alpn'] = $proxy['alpn'];
            }
            return $settings + ['tls' => $tls];
        }

        $transport = self::transport($proxy);
        if ($transport === null || !in_array($proxy['alterId'] ?? 0, [0, '0'], true) || ($proxy['cipher'] ?? 'auto') !== 'auto') {
            return null;
        }
        $settings += $transport + ['tls' => (int) $useTls, 'tls_settings' => $tls];
        if (array_key_exists('smux', $proxy)) {
            $multiplex = self::multiplex($proxy['smux']);
            if ($multiplex === null) {
                return null;
            }
            $settings['multiplex'] = $multiplex;
        }
        if ($type === 'vless') {
            $settings['flow'] = $proxy['flow'] ?? null;
            $encryption = $proxy['encryption'] ?? 'none';
            if (!is_string($encryption) || trim($encryption) === '') {
                return null;
            }
            if ($encryption !== 'none') {
                $settings['encryption'] = ['enabled' => true, 'encryption' => $encryption];
            }
        }
        if (isset($proxy['reality-opts'])) {
            $reality = $proxy['reality-opts'];
            if (!$useTls || !is_array($reality) || array_diff(array_keys($reality), ['public-key', 'short-id'])
                || !is_string($reality['public-key'] ?? null) || trim($reality['public-key']) === ''
                || (isset($reality['short-id']) && !is_string($reality['short-id']))) {
                return null;
            }
            $settings['tls'] = 2;
            $settings['reality_settings'] = $tls + ['public_key' => $reality['public-key'], 'short_id' => $reality['short-id'] ?? ''];
        }
        return $settings;
    }

    private static function ech(mixed $options): ?array
    {
        if (!is_array($options) || array_diff(array_keys($options), ['enable', 'config', 'query-server-name'])
            || !is_bool($options['enable'] ?? false) || (isset($options['query-server-name']) && !is_string($options['query-server-name']))) {
            return null;
        }
        $ech = ['enabled' => $options['enable'] ?? false];
        if (isset($options['query-server-name'])) {
            $ech['query_server_name'] = $options['query-server-name'];
        }
        if (isset($options['config'])) {
            $config = $options['config'];
            if (!is_string($config) || $config === '' || ($bytes = base64_decode($config, true)) === false || $bytes === '') {
                return null;
            }
            // XBoard stores the public ECHConfigList as PEM and converts it per client.
            $ech['config'] = "-----BEGIN ECH CONFIGS-----\n".chunk_split(base64_encode($bytes), 64, "\n").'-----END ECH CONFIGS-----';
        }
        return $ech;
    }

    private static function multiplex(mixed $options): ?array
    {
        if (!is_array($options) || array_diff(array_keys($options), ['enabled', 'protocol', 'max-connections', 'padding', 'brutal-opts'])
            || !is_bool($options['enabled'] ?? false) || !is_bool($options['padding'] ?? false)
            || !in_array($options['protocol'] ?? 'yamux', ['yamux', 'smux', 'h2mux'], true)) {
            return null;
        }
        $settings = ['enabled' => $options['enabled'] ?? false];
        foreach (['protocol', 'padding'] as $key) {
            if (isset($options[$key])) {
                $settings[$key] = $options[$key];
            }
        }
        if (isset($options['max-connections'])) {
            if (!is_int($options['max-connections']) || $options['max-connections'] < 1) {
                return null;
            }
            $settings['max_connections'] = $options['max-connections'];
        }
        if (array_key_exists('brutal-opts', $options)) {
            $brutal = $options['brutal-opts'];
            if (!is_array($brutal) || array_diff(array_keys($brutal), ['enabled', 'up', 'down']) || !is_bool($brutal['enabled'] ?? false)) {
                return null;
            }
            $settings['brutal'] = ['enabled' => $brutal['enabled'] ?? false];
            foreach (['up', 'down'] as $key) {
                if (isset($brutal[$key])) {
                    if (!is_int($brutal[$key]) || $brutal[$key] < 1) {
                        return null;
                    }
                    $settings['brutal'][$key.'_mbps'] = $brutal[$key];
                }
            }
        }
        return $settings;
    }

    private static function shadowsocks(array $proxy): ?array
    {
        if (!is_string($proxy['cipher'])) {
            return null;
        }
        $settings = ['cipher' => $proxy['cipher']];
        if (!isset($proxy['plugin']) && !isset($proxy['plugin-opts'])) {
            return $settings;
        }
        $plugin = $proxy['plugin'] ?? null;
        $options = $proxy['plugin-opts'] ?? null;
        if (!is_array($options)) {
            return null;
        }
        if ($plugin === 'obfs' || $plugin === 'obfs-local') {
            if (array_diff(array_keys($options), ['mode', 'host']) || !in_array($options['mode'] ?? null, ['tls', 'http'], true)) {
                return null;
            }
            $plugin = 'obfs-local';
            $params = ['obfs' => $options['mode'], 'obfs-host' => $options['host'] ?? null];
        } elseif ($plugin === 'v2ray-plugin') {
            if (array_diff(array_keys($options), ['mode', 'tls', 'host', 'path', 'headers'])
                || ($options['mode'] ?? 'websocket') !== 'websocket' || !is_bool($options['tls'] ?? false)
                || (isset($options['headers']) && $options['headers'] !== ['Host' => $options['host'] ?? null])) {
                return null;
            }
            $params = ['mode' => 'websocket', 'tls' => !empty($options['tls']) ? true : null, 'host' => $options['host'] ?? null, 'path' => $options['path'] ?? null];
        } else {
            return null;
        }
        $parts = [];
        foreach ($params as $key => $value) {
            if ($value === null) {
                continue;
            }
            if ($key === 'tls') {
                $parts[] = 'tls';
            } elseif (is_string($value) && $value !== '' && $value === trim($value) && strpbrk($value, ';\\') === false) {
                $parts[] = $key.'='.$value;
            } else {
                return null;
            }
        }
        return $settings + ['plugin' => $plugin, 'plugin_opts' => implode(';', $parts)];
    }

    private static function transport(array $proxy): ?array
    {
        $network = $proxy['network'] ?? 'tcp';
        if (!in_array($network, ['tcp', 'ws', 'grpc', 'h2', 'http', 'xhttp'], true)
            || array_diff(array_intersect(array_keys($proxy), ['ws-opts', 'grpc-opts', 'h2-opts', 'http-opts', 'xhttp-opts']), [$network.'-opts'])
            || ($network === 'xhttp' && $proxy['type'] !== 'vless')) {
            return null;
        }
        $options = $proxy[$network.'-opts'] ?? [];
        if (!is_array($options)) {
            return null;
        }
        $settings = [];
        if ($network === 'ws') {
            $headers = $options['headers'] ?? [];
            if (array_diff(array_keys($options), ['path', 'headers', 'v2ray-http-upgrade']) || !self::validHeaders($headers, false)
                || !is_bool($options['v2ray-http-upgrade'] ?? false)
                || (isset($options['path']) && !is_string($options['path']))) {
                return null;
            }
            $settings = ['path' => $options['path'] ?? '/', 'headers' => $headers];
            if (($options['v2ray-http-upgrade'] ?? false) === true) {
                $network = 'httpupgrade';
                if (isset($headers['Host'])) {
                    $settings['host'] = $headers['Host'];
                }
            }
        } elseif ($network === 'grpc') {
            if (array_diff(array_keys($options), ['grpc-service-name'])
                || (isset($options['grpc-service-name']) && !is_string($options['grpc-service-name']))) {
                return null;
            }
            $settings = ['serviceName' => $options['grpc-service-name'] ?? ''];
        } elseif ($network === 'h2') {
            if (array_diff(array_keys($options), ['path', 'host']) || (isset($options['path']) && !is_string($options['path']))
                || (isset($options['host']) && !self::stringList($options['host']))) {
                return null;
            }
            $settings = $options;
        } elseif ($network === 'http') {
            if (array_diff(array_keys($options), ['method', 'path', 'headers']) || (isset($options['method']) && !is_string($options['method']))
                || (isset($options['path']) && !self::stringList($options['path']))
                || !self::validHeaders($options['headers'] ?? [], true)) {
                return null;
            }
            $network = 'tcp';
            $settings = ['header' => ['type' => 'http', 'request' => $options]];
        } elseif ($network === 'xhttp') {
            if (array_diff(array_keys($options), ['mode', 'path', 'host']) || array_filter($options, 'is_string') !== $options) {
                return null;
            }
            $settings = $options;
        }
        return ['network' => $network, 'network_settings' => $settings];
    }

    private static function stringList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && $value !== [] && array_filter($value, 'is_string') === $value;
    }

    private static function validHeaders(mixed $headers, bool $lists): bool
    {
        if (!is_array($headers)) {
            return false;
        }
        foreach ($headers as $key => $value) {
            if (!is_string($key) || !preg_match('/^[!#$%&\'*+.^_`|~A-Za-z0-9-]+$/D', $key) || ($lists ? !self::stringList($value) : !is_string($value))) {
                return false;
            }
        }
        return true;
    }

    private static function hysteriaSettings(array $proxy, array $tls): ?array
    {
        $settings = ['version' => 2, 'tls' => $tls, 'bandwidth' => ['up' => null, 'down' => null]];
        foreach (['up', 'down', 'hop-interval'] as $key) {
            if (!isset($proxy[$key])) {
                continue;
            }
            $value = filter_var($proxy[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($value === false || is_bool($proxy[$key])) {
                return null;
            }
            if ($key === 'hop-interval') {
                $settings['hop_interval'] = $value;
            } else {
                $settings['bandwidth'][$key] = $value;
            }
        }
        if (isset($proxy['ports'])) {
            if (!is_string($proxy['ports']) || !preg_match('/^([0-9]{1,5})-([0-9]{1,5})$/D', $proxy['ports'], $range)
                || (int) $range[1] < 1 || (int) $range[2] > 65535 || (int) $range[1] > (int) $range[2]) {
                return null;
            }
        }
        if (isset($proxy['obfs']) || isset($proxy['obfs-password'])) {
            if (($proxy['obfs'] ?? null) !== 'salamander' || !is_string($proxy['obfs-password'] ?? null) || $proxy['obfs-password'] === '') {
                return null;
            }
            $settings['obfs'] = ['open' => true, 'type' => 'salamander', 'password' => $proxy['obfs-password']];
        }
        return $settings;
    }
}

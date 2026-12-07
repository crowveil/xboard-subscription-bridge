<?php

namespace Plugin\ExternalNodeBridge\Services;

use Symfony\Component\Yaml\Yaml;

final class Merger
{
    public const MAX_BYTES = 4194304;
    public const MAX_NODES = 3000;

    /** Fields mihomo requires per proxy type; nodes missing them would make clients reject the whole profile. */
    private const REQUIRED = [
        'ss' => ['cipher', 'password'], 'ssr' => ['cipher', 'password', 'obfs', 'protocol'],
        'vmess' => ['uuid'], 'vless' => ['uuid'], 'trojan' => ['password'], 'anytls' => ['password'],
        'hysteria' => [], 'hysteria2' => [], 'tuic' => [], 'wireguard' => ['private-key'],
        'socks5' => [], 'http' => [], 'snell' => ['psk'], 'ssh' => [], 'mieru' => ['username', 'password'],
    ];
    private const NON_PROXY = ['direct', 'block', 'dns', 'selector', 'urltest', 'reject', 'reject-drop', 'pass', 'compatible', 'select', 'url-test', 'fallback', 'load-balance', 'relay'];

    /** @return array{nodes: list<array>, skipped: int} */
    public static function parseSource(string $body, int $status): array
    {
        if (strlen($body) > self::MAX_BYTES) {
            throw new BridgeException('RESPONSE_TOO_LARGE', $status);
        }
        try {
            $config = Yaml::parse($body, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        } catch (\Throwable) {
            throw new BridgeException('SOURCE_NOT_MIHOMO', $status);
        }
        $proxies = $config['proxies'] ?? null;
        if (!is_array($proxies) || !array_is_list($proxies)) {
            throw new BridgeException('SOURCE_NOT_MIHOMO', $status);
        }
        if (!empty($config['proxy-providers'])) {
            throw new BridgeException('PROVIDER_OUTPUT_REJECTED', $status);
        }
        $nodes = [];
        $skipped = 0;
        foreach ($proxies as $node) {
            if (is_array($node) && is_string($node['type'] ?? null) && in_array(strtolower($node['type']), self::NON_PROXY, true)) {
                continue;
            }
            if (!self::valid($node)) {
                $skipped++;
                continue;
            }
            $nodes[] = $node;
            if (count($nodes) > self::MAX_NODES) {
                throw new BridgeException('TOO_MANY_NODES', $status);
            }
        }
        if (!$nodes) {
            throw new BridgeException('NO_COMPATIBLE_NODES', $status);
        }
        return ['nodes' => $nodes, 'skipped' => $skipped];
    }

    public static function valid(mixed $node): bool
    {
        if (!is_array($node) || !is_string($node['type'] ?? null)) {
            return false;
        }
        $type = strtolower($node['type']);
        $type = $type === 'hy2' ? 'hysteria2' : $type;
        if (!array_key_exists($type, self::REQUIRED) || $node['type'] !== $type) {
            return false;
        }
        $name = $node['name'] ?? null;
        if (!is_string($name) || trim($name) === '' || strlen($name) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            return false;
        }
        $server = $node['server'] ?? null;
        if (!is_string($server) || trim($server) === '' || strlen($server) > 255 || preg_match('/[\x00-\x20\x7f]/', $server)) {
            return false;
        }
        $port = $node['port'] ?? null;
        $portOk = (is_int($port) || (is_string($port) && ctype_digit($port))) && (int) $port >= 1 && (int) $port <= 65535;
        if (!$portOk && !(in_array($type, ['mieru', 'hysteria2', 'hysteria'], true) && is_string($node['ports'] ?? $node['port-range'] ?? null))) {
            return false;
        }
        foreach (self::REQUIRED[$type] as $field) {
            $value = $node[$field] ?? null;
            if (!is_string($value) && !is_int($value)) {
                return false;
            }
            if (trim((string) $value) === '') {
                return false;
            }
        }
        if ($type === 'tuic' && !isset($node['token']) && (!isset($node['uuid']) || !isset($node['password']))) {
            return false;
        }
        return true;
    }
}

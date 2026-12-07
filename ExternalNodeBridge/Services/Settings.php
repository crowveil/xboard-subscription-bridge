<?php

namespace Plugin\ExternalNodeBridge\Services;

use App\Models\Plugin;
use Illuminate\Support\Facades\DB;

final class Settings
{
    public const CODE = 'external_node_bridge';
    /** Input format used for upstream fetching and the shared node cache. */
    public const TARGETS = ['mihomo'];

    public static function defaults(): array
    {
        return ['cf_helper_enabled' => true, 'cf_helper_url' => 'http://flaresolverr:8191',
            'cache_revision' => 'nodes-v3', 'debug' => false, 'debug_until' => 0, 'sources' => [],
            'timeout' => 15, 'max_stale' => 86400];
    }

    public static function requireEnabled(): void
    {
        if (!Plugin::query()->where('code', self::CODE)->where('is_enabled', true)->exists()) {
            throw new BridgeException('PLUGIN_DISABLED');
        }
    }

    public static function load(): array
    {
        self::requireEnabled();
        return self::normalize(PrivateStore::read('settings'));
    }

    public static function normalize(array $raw): array
    {
        $defaults = self::defaults();
        $c = array_replace($defaults, array_intersect_key($raw, $defaults));
        if (!is_array($c['sources']) || !array_is_list($c['sources'])) {
            throw new BridgeException('CONFIG_INVALID');
        }
        $c['cf_helper_enabled'] = filter_var($c['cf_helper_enabled'], FILTER_VALIDATE_BOOLEAN);
        if (!is_string($c['cf_helper_url']) || !self::httpUrl($c['cf_helper_url'])
            || strlen($c['cf_helper_url']) > 2048 || parse_url($c['cf_helper_url'], PHP_URL_QUERY)
            || !in_array(parse_url($c['cf_helper_url'], PHP_URL_PATH) ?: '', ['', '/'], true)) {
            throw new BridgeException('CF_HELPER_URL_INVALID');
        }
        $c['cf_helper_url'] = rtrim($c['cf_helper_url'], '/');
        $c['debug'] = filter_var($c['debug'], FILTER_VALIDATE_BOOLEAN);
        $c['debug_until'] = max(0, (int) $c['debug_until']);
        $c['timeout'] = max(2, min(30, (int) $c['timeout']));
        $c['max_stale'] = max(300, min(604800, (int) $c['max_stale']));
        if (!is_string($c['cache_revision']) || !preg_match('/^[a-zA-Z0-9._-]{1,64}$/D', $c['cache_revision'])) {
            throw new BridgeException('CONFIG_INVALID');
        }
        if (count($c['sources']) > 20) {
            throw new BridgeException('TOO_MANY_SOURCES');
        }
        $seen = [];
        foreach ($c['sources'] as &$s) {
            if (!is_array($s) || !isset($s['id']) || !is_string($s['id']) || !preg_match('/^[a-z0-9_-]{1,32}$/D', $s['id']) || isset($seen[$s['id']])) {
                throw new BridgeException('SOURCE_ID_INVALID');
            }
            $seen[$s['id']] = true;
            if (!isset($s['url']) || !is_string($s['url']) || !self::httpUrl($s['url']) || strlen($s['url']) > 4096) {
                throw new BridgeException('SOURCE_URL_INVALID');
            }
            $groups = $s['group_ids'] ?? [];
            if (!is_array($groups) || !array_is_list($groups)) {
                throw new BridgeException('GROUPS_INVALID');
            }
            foreach ($groups as $g) {
                if (!is_scalar($g) || !ctype_digit((string) $g) || (int) $g < 1) {
                    throw new BridgeException('GROUPS_INVALID');
                }
            }
            $prefix = (string) ($s['prefix'] ?? '['.$s['id'].']');
            self::assertPrefix($prefix);
            $s = [
                'id' => $s['id'], 'name' => mb_substr((string) ($s['name'] ?? $s['id']), 0, 80),
                'prefix' => $prefix,
                'url' => $s['url'], 'group_ids' => array_values(array_unique(array_map('strval', $groups))),
                'airport' => ($s['airport'] ?? false) === true, 'targets' => self::TARGETS,
                'enabled' => filter_var($s['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'interval' => max(300, min(86400, (int) ($s['interval'] ?? 3600))),
            ];
        }
        unset($s);
        return $c;
    }

    public static function assertPrefix(string $prefix): void
    {
        if (mb_strlen($prefix) > 80 || preg_match('/[\x00-\x1f,="\\\\]/', $prefix)) {
            throw new BridgeException('PREFIX_INVALID');
        }
    }

    public static function authorized(array $c, mixed $groupId, string $target): array
    {
        if ($groupId === null) {
            return [];
        }
        return array_values(array_filter($c['sources'], fn ($s) => $s['enabled']
            && in_array((string) $groupId, $s['group_ids'], true)
            && in_array($target, $s['targets'], true)));
    }

    public static function revision(array $c): string
    {
        return hash_hmac('sha256', json_encode(self::normalize($c)), (string) config('app.key'));
    }

    public static function save(array $c, ?string $expectedRevision = null, ?\Closure $saveAccounts = null): void
    {
        $c = self::normalize($c);
        PrivateStore::locked('settings', function () use ($c, $expectedRevision, $saveAccounts) {
            DB::transaction(function () use ($c, $expectedRevision, $saveAccounts) {
                $current = self::normalize(PrivateStore::read('settings'));
                if ($expectedRevision !== null && !hash_equals(self::revision($current), $expectedRevision)) {
                    throw new BridgeException('SETTINGS_CHANGED');
                }
                PrivateStore::write('settings', $c);
                if ($saveAccounts !== null) {
                    $saveAccounts();
                }
            });
        });
    }

    public static function replaceSourceUrl(string $id, string $expectedUrl, string $url): void
    {
        PrivateStore::locked('settings', function () use ($id, $expectedUrl, $url) {
            $c = self::normalize(PrivateStore::read('settings'));
            foreach ($c['sources'] as &$source) {
                if ($source['id'] !== $id) {
                    continue;
                }
                if ($source['url'] !== $expectedUrl) {
                    throw new BridgeException('SETTINGS_CHANGED');
                }
                $source['url'] = $url;
                PrivateStore::write('settings', self::normalize($c));
                return;
            }
            throw new BridgeException('SOURCE_NOT_FOUND');
        });
    }

    public static function httpUrl(string $url): bool
    {
        $p = parse_url($url);
        return $p !== false && in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true)
            && !empty($p['host']) && !isset($p['user']) && !isset($p['pass']) && !isset($p['fragment'])
            && !preg_match('/[\x00-\x20|]/', $url);
    }
}

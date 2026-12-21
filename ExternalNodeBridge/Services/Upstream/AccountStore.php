<?php

namespace Plugin\ExternalNodeBridge\Services\Upstream;

use Plugin\ExternalNodeBridge\Services\{BridgeException, PrivateStore, Settings};

final class AccountStore
{
    public static function defaults(bool $pqjc = false): array
    {
        return ['enabled' => false, 'adapter' => 'auto', 'panel_url' => '', 'api_url' => '',
            'auth_mode' => 'password', 'email' => '', 'password' => '', 'authorization' => '', 'cookie' => '',
            'check_interval' => 21600, 'rotation_interval_days' => 30] + ($pqjc ? ['totp_secret' => ''] : []);
    }

    public static function name(string $id): string
    {
        if (!preg_match('/^[a-z0-9_-]{1,32}$/D', $id)) {
            throw new BridgeException('SOURCE_ID_INVALID');
        }
        return 'upstream-'.$id;
    }

    public static function read(string $id): array
    {
        $state = PrivateStore::read(self::name($id));
        if (!empty($state['config'])) {
            $defaults = self::defaults(($state['config']['adapter'] ?? '') === 'pqjc');
            $state['config'] = array_replace($defaults, array_intersect_key($state['config'], $defaults));
        }
        return $state;
    }

    public static function write(string $id, array $state): void
    {
        PrivateStore::write(self::name($id), $state);
    }

    public static function locked(string $id, callable $callback): mixed
    {
        return PrivateStore::locked(self::name($id), $callback);
    }

    /** Acquire source locks in a stable order before a multi-source settings change. */
    public static function lockedMany(array $ids, callable $callback): mixed
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        $next = function (int $index) use (&$next, $ids, $callback) {
            return isset($ids[$index]) ? self::locked($ids[$index], fn () => $next($index + 1)) : $callback();
        };
        return $next(0);
    }

    public static function publicUrl(string $url, bool $https = false): bool
    {
        if (!Settings::httpUrl($url) || strlen($url) > 4096 || ($https && parse_url($url, PHP_URL_SCHEME) !== 'https')) {
            return false;
        }
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        if ($host === 'localhost' || !str_contains($host, '.') || preg_match('/\.(?:localhost|local|internal)$/', $host)) {
            return false;
        }
        return !filter_var($host, FILTER_VALIDATE_IP) || (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    public static function normalize(#[\SensitiveParameter] array $input, #[\SensitiveParameter] array $previous = []): array
    {
        $wasPqjc = ($previous['adapter'] ?? '') === 'pqjc';
        $pqjc = ($input['adapter'] ?? $previous['adapter'] ?? '') === 'pqjc';
        $defaults = self::defaults($pqjc);
        // Nullable form fields follow Laravel conventions; structured values remain invalid.
        foreach ($defaults as $key => $default) {
            if (is_string($default) && array_key_exists($key, $input) && $input[$key] === null) {
                $input[$key] = '';
            }
        }
        if ($wasPqjc !== $pqjc) {
            // 切换登录方式时，仅保留检查计划，不能带出原邮箱、地址或凭据。
            $previous = array_intersect_key($previous, array_flip(['enabled', 'check_interval']));
        } elseif ($pqjc && ($input['email'] ?? '') === '') {
            unset($input['email']);
        }
        $c = array_replace($defaults, array_intersect_key($previous, $defaults), array_intersect_key($input, $defaults));
        if ($pqjc) {
            if ($c['auth_mode'] !== 'password') {
                throw new BridgeException('UPSTREAM_ADAPTER_UNSUPPORTED');
            }
            $c['panel_url'] = PqjcAdapter::SITE;
            $c['api_url'] = PqjcAdapter::API;
            $c['rotation_interval_days'] = $defaults['rotation_interval_days'];
        }
        $days = $c['rotation_interval_days'];
        if ((!is_int($days) && !(is_string($days) && ctype_digit($days))) || (int) $days < 1 || (int) $days > 365) {
            throw new BridgeException('UPSTREAM_ROTATION_INTERVAL_INVALID');
        }
        $c['rotation_interval_days'] = (int) $days;
        // Empty password/header inputs retain the existing value, only within the same endpoint/account.
        $credentials = $pqjc ? ['password', 'totp_secret'] : ['password', 'authorization', 'cookie'];
        foreach ($credentials as $key) {
            if (($input[$key] ?? null) === '' && isset($previous[$key])) {
                $c[$key] = $previous[$key];
            }
            if ($key === 'totp_secret') {
                // 下方按 Base32 格式单独校验。
                continue;
            }
            if (!is_string($c[$key]) || strlen($c[$key]) > 16384) {
                throw new BridgeException('UPSTREAM_CREDENTIAL_INVALID');
            }
            if (preg_match('/[\x00\r\n]/', $c[$key])) {
                throw new BridgeException('UPSTREAM_CREDENTIAL_CONTROL_CHARACTERS');
            }
        }
        if (!in_array($c['adapter'], ['auto', 'v2board', 'airport', 'pqjc'], true) || !in_array($c['auth_mode'], ['password', 'token', 'cookie'], true)) {
            throw new BridgeException('UPSTREAM_ADAPTER_UNSUPPORTED');
        }
        if (!is_string($c['panel_url']) || !is_string($c['api_url']) || !is_string($c['email'])) {
            throw new BridgeException('UPSTREAM_CONFIG_INVALID');
        }
        if (!$pqjc) {
            $panel = parse_url(trim($c['panel_url']));
            $origin = ($panel['scheme'] ?? '').'://'.($panel['host'] ?? '').(isset($panel['port']) ? ':'.$panel['port'] : '');
            if (!self::publicUrl($origin, true) || isset($panel['user']) || isset($panel['pass'])) {
                throw new BridgeException('UPSTREAM_URL_INVALID');
            }
            $c['panel_url'] = $origin;
            $c['api_url'] = rtrim(trim($c['api_url']) ?: $origin.'/api/v1', '/');
            if (!self::publicUrl($c['api_url'], true) || parse_url($c['api_url'], PHP_URL_QUERY) || !str_starts_with($c['api_url'], $origin.'/') || !str_ends_with($c['api_url'], '/api/v1')) {
                throw new BridgeException('UPSTREAM_URL_INVALID');
            }
        }
        foreach ($credentials as $key) {
            if ($previous && (($previous['api_url'] ?? '') !== $c['api_url'] || ($previous['email'] ?? '') !== trim($c['email']) || ($previous['auth_mode'] ?? '') !== $c['auth_mode']) && empty($input[$key])) {
                $c[$key] = '';
            }
        }
        $c['email'] = trim($c['email']);
        if (($c['auth_mode'] === 'password' && (!filter_var($c['email'], FILTER_VALIDATE_EMAIL) || $c['password'] === '')) || ($c['auth_mode'] === 'token' && $c['authorization'] === '') || ($c['auth_mode'] === 'cookie' && $c['cookie'] === '')) {
            throw new BridgeException('UPSTREAM_CREDENTIAL_REQUIRED');
        }
        if ($pqjc) {
            $totp = PqjcTotp::parse($c['totp_secret']);
            if ($totp === null) {
                throw new BridgeException('UPSTREAM_PQJC_TOTP_REQUIRED');
            }
            $c['totp_secret'] = $totp->secret();
        }
        foreach (['password' => 'password', 'authorization' => 'token', 'cookie' => 'cookie'] as $key => $mode) {
            if ($c['auth_mode'] !== $mode) {
                $c[$key] = '';
            }
        }
        $c['enabled'] = filter_var($c['enabled'], FILTER_VALIDATE_BOOLEAN);
        $c['check_interval'] = max(3600, min(86400, (int) $c['check_interval']));
        return $c;
    }

    /** Begin observing new expirations and a fresh rotation interval. Caller persists under the source lock. */
    public static function startRotationPolicy(array &$state): void
    {
        if (($state['config']['adapter'] ?? '') === 'pqjc') {
            return;
        }
        $state['rotation_policy_started_at'] = time();
        $state['expiry_cursor'] = $state['rotation_policy_started_at'];
        unset($state['rotation_anchor'], $state['group_granted_at']);
    }

    /** Existing groups retain their expiry cursor when another group is added. Caller holds the source lock. */
    public static function updateGroupGrants(string $id, array $before, array $after): void
    {
        $added = array_diff($after, $before);
        if (!$added) {
            return;
        }
        $state = self::read($id);
        if (empty($state['config']['enabled']) || !isset($state['rotation_policy_started_at'])) {
            return;
        }
        $grants = array_intersect_key($state['group_granted_at'] ?? [], array_flip($after));
        $state['group_granted_at'] = array_replace($grants, array_fill_keys($added, time()));
        self::write($id, $state);
    }

    public static function save(string $id, #[\SensitiveParameter] array $input, ?string $revision): array
    {
        return self::locked($id, function () use ($id, $input, $revision) {
            $source = AccountManager::source($id);
            $old = self::read($id);
            if (($old['revision'] ?? null) !== $revision) {
                throw new BridgeException('UPSTREAM_CONFIG_CHANGED');
            }
            $config = self::normalize($input, $old['config'] ?? []);
            $oldConfig = $old['config'] ?? [];
            $pqjc = $config['adapter'] === 'pqjc';
            $credentials = array_flip(['api_url', 'auth_mode', 'email', 'password', 'authorization', 'cookie', 'totp_secret']);
            $credentialsChanged = $pqjc !== (($oldConfig['adapter'] ?? '') === 'pqjc')
                || array_intersect_key($oldConfig, $credentials) !== array_intersect_key($config, $credentials);
            if ($credentialsChanged && self::suspended($old)) {
                throw new BridgeException('UPSTREAM_ROTATION_PENDING');
            }
            $state = $credentialsChanged ? [] : $old;
            $state['config'] = $config;
            $state['revision'] = bin2hex(random_bytes(12));
            if ($config['enabled'] && (!($oldConfig['enabled'] ?? false) || !isset($state['rotation_policy_started_at']))) {
                self::startRotationPolicy($state);
            }
            $state['next_check_at'] = 0;
            if ($pqjc && ($credentialsChanged || !empty($input['totp_secret']) || empty($state['session']))) {
                [$state['session'], $state['info']] = Adapters::authenticate($config);
                AccountManager::saveVerifiedPqjc($id, $source, $state);
                return self::summary($id, $state);
            }
            // Saving alone never resumes an edge block or repeats an uncertain reset.
            self::write($id, $state);
            return self::summary($id, $state);
        });
    }

    public static function summary(string $id, ?array $state = null, bool $diagnostic = false): array
    {
        $s = $state ?? self::read($id);
        $config = $s['config'] ?? null;
        if ($config) {
            if ($config['adapter'] === 'pqjc') {
                $config['has_totp_secret'] = !empty($config['totp_secret']);
                unset($config['email']);
            }
            unset($config['totp_secret']);
            foreach (['password', 'authorization', 'cookie'] as $key) {
                $config['has_'.$key] = $config[$key] !== '';
                unset($config[$key]);
            }
        }
        $result = ['source_id' => $id, 'configured' => $config !== null, 'revision' => $s['revision'] ?? null,
            'config' => $config, 'paused' => (bool) ($s['paused'] ?? false), 'error' => $s['error'] ?? null,
            'http_status' => $s['http_status'] ?? null, 'checked_at' => $s['checked_at'] ?? null,
            'probe_at' => $s['probe_at'] ?? null,
            'last_step' => $s['last_step'] ?? null,
            'attempted_at' => $s['attempted_at'] ?? null, 'next_check_at' => $s['next_check_at'] ?? null,
            'rotation_at' => $s['rotation_at'] ?? null, 'rotation_phase' => $s['rotation']['phase'] ?? null,
            'suspended' => self::suspended($s), 'info' => array_intersect_key($s['info'] ?? [], array_flip(['family', 'response_style', 'plan_name', 'expired_at', 'used_bytes', 'total_bytes', 'remaining_bytes', 'reset_day', 'next_reset_at'])),
            'credential_changed' => $s['rotation']['credential_changed'] ?? null,
            'access_via' => $s['access_via'] ?? null, 'access_at' => $s['access_at'] ?? null,
            'refresh_pending' => $s['refresh_pending'] ?? []];
        if ($diagnostic) {
            unset($result['config'], $result['revision'], $result['info']);
        }
        return $result;
    }

    public static function suspended(array $state): bool
    {
        return isset($state['rotation']['phase']) && $state['rotation']['phase'] !== 'complete';
    }

    public static function remove(string $id): void
    {
        self::locked($id, function () use ($id) {
            if (self::suspended(self::read($id))) {
                throw new BridgeException('UPSTREAM_ROTATION_PENDING');
            }
            self::write($id, []);
        });
    }
}

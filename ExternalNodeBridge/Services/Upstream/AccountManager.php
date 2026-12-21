<?php

namespace Plugin\ExternalNodeBridge\Services\Upstream;

use App\Models\User;
use Plugin\ExternalNodeBridge\Services\{BridgeException, Diagnostics, NodeCache, Settings};

final class AccountManager
{
    public static function source(string $id): array
    {
        $source = collect(Settings::load()['sources'])->firstWhere('id', $id);
        return $source ?? throw new BridgeException('SOURCE_NOT_FOUND');
    }

    public static function all(bool $diagnostic = false): array
    {
        return array_map(fn ($source) => AccountStore::summary($source['id'], null, $diagnostic), Settings::load()['sources']);
    }

    public static function run(string $id, string $action = 'check', bool $scheduled = false): array
    {
        if (!in_array($action, ['probe', 'check', 'sync', 'rotate', 'resume'], true)) {
            throw new BridgeException('ACTION_INVALID');
        }
        return self::execute($id, $action, $scheduled);
    }

    /** A scheduler tick selects its action under the same lock used to execute it. */
    private static function execute(string $id, ?string $action, bool $scheduled): array
    {
        return AccountStore::locked($id, function () use ($id, $action, $scheduled) {
            $source = self::source($id);
            $s = AccountStore::read($id);
            if ($scheduled && (empty($s['config']['enabled']) || !empty($s['paused']) || !$source['enabled'])) {
                return AccountStore::summary($id, $s);
            }
            if ($action === 'sync') {
                if (!$source['enabled'] || !$source['group_ids']) {
                    throw new BridgeException('SOURCE_NOT_ACTIVE');
                }
                if (AccountStore::suspended($s)) {
                    throw new BridgeException('UPSTREAM_ROTATION_PENDING');
                }
                if (empty($s['config'])) {
                    return AccountStore::summary($id, $s);
                }
            }
            if (empty($s['config'])) {
                throw new BridgeException('UPSTREAM_NOT_CONFIGURED');
            }
            if (!$scheduled && $action === 'rotate' && $s['config']['adapter'] === 'pqjc') {
                throw new BridgeException('UPSTREAM_PQJC_RESET_UNSUPPORTED');
            }
            if ($scheduled && !empty($s['error']) && ($s['next_check_at'] ?? 0) > time()) {
                return AccountStore::summary($id, $s);
            }
            if ($action === null) {
                $action = self::rotationDue($source, $s) ? 'rotate' : 'check';
            } elseif ($scheduled && $action === 'rotate' && !self::rotationDue($source, $s)) {
                return AccountStore::summary($id, $s);
            }
            if ($scheduled && $action === 'check' && ($s['next_check_at'] ?? 0) > time()) {
                return AccountStore::summary($id, $s);
            }
            $log = new Diagnostics(Settings::load());
            $s['attempted_at'] = time();
            AccountStore::write($id, $s);
            $adapter = Adapters::make($s['config'], function ($step) use ($id, &$s, $log) {
                $s['last_step'] = $step;
                AccountStore::write($id, $s);
                $log->record('UPSTREAM_REQUEST', ['source_id' => $id, 'state' => $step]);
            }, $id);
            $log->record('UPSTREAM_START', ['source_id' => $id, 'state' => $action]);
            try {
                if ($action === 'probe') {
                    $adapter->probe();
                    // Probe verifies only the public API, not account authentication.
                    $s['probe_at'] = time();
                } else {
                    if ($action === 'rotate') {
                        self::rotate($id, $source, $s, $adapter);
                    } elseif (AccountStore::suspended($s)) {
                        self::recover($id, $source, $s, $adapter);
                    } else {
                        $info = self::subscription($id, $s, $adapter);
                        $s['info'] = $info;
                        self::adopt($id, $source, $s, $info['subscribe_url']);
                    }
                    self::checked($s);
                }
                $log->record('UPSTREAM_OK', ['source_id' => $id, 'state' => $action]);
            } catch (Failure $e) {
                if ($e->reason === 'UPSTREAM_PQJC_SESSION_EXPIRED') {
                    unset($s['session']);
                }
                $s['error'] = $e->reason;
                $s['http_status'] = $e->httpStatus;
                $s['failures'] = min(8, ($s['failures'] ?? 0) + 1);
                $s['paused'] = $e->pause || AccountStore::suspended($s);
                $s['next_check_at'] = time() + min(86400, max(900, 300 * (2 ** $s['failures'])));
                $log->record('UPSTREAM_FAILED', ['source_id' => $id, 'error' => $e->reason, 'http_status' => $e->httpStatus, 'state' => $s['paused'] ? 'paused' : 'backoff'], true);
                $hint = $e->reason === 'UPSTREAM_PQJC_TOTP_REQUIRED'
                    ? '请在控制台编辑赔钱机场账户，填写 2FA 密钥并保存。'
                    : ($s['paused'] ? '自动账户操作已暂停，请到控制台处理后点击重新检测。' : '稍后会按退避间隔重试。');
                Notifier::enqueue($id, 'failure:'.$e->reason.':'.gmdate('Y-m-d'), '订阅桥接：'.$source['name'].'\n上游检查失败：'.$e->reason.'\n'.$hint);
            } catch (BridgeException $e) {
                $s['error'] = $e->reason;
                $s['paused'] = true;
                $log->record('UPSTREAM_FAILED', ['source_id' => $id, 'error' => $e->reason], true);
                Notifier::enqueue($id, 'failure:'.$e->reason.':'.gmdate('Y-m-d'), '订阅桥接：'.$source['name'].'\n账户操作已暂停：'.$e->reason.'。请检查控制台。');
            } catch (\Throwable $e) {
                $s['error'] = 'UPSTREAM_INTERNAL_ERROR';
                $s['paused'] = true;
                $log->record('UPSTREAM_FAILED', ['source_id' => $id, 'error' => $s['error']] + Diagnostics::errorSite($e), true);
                Notifier::enqueue($id, 'failure:internal:'.gmdate('Y-m-d'), '订阅桥接：'.$source['name'].'\n账户操作异常，已暂停。请导出脱敏诊断检查。');
            }
            $s['access_via'] = $adapter->usedHelper() ? 'cf_helper' : 'direct';
            $s['access_at'] = time();
            AccountStore::write($id, $s);
            return AccountStore::summary($id, $s);
        });
    }

    private static function checked(array &$s): void
    {
        $s['checked_at'] = time();
        $s['paused'] = false;
        $s['failures'] = 0;
        $s['next_check_at'] = $s['checked_at'] + $s['config']['check_interval'];
        $s['error'] = null;
        $s['http_status'] = null;
    }

    /** 调用方已持有来源锁。新会话、订阅地址和旧缓存的失效必须一起提交。 */
    public static function saveVerifiedPqjc(string $id, array $source, array &$state): void
    {
        self::checked($state);
        $state['access_via'] = 'direct';
        $state['access_at'] = $state['checked_at'];
        $url = $state['info']['subscribe_url'];
        if ($source['url'] === $url) {
            AccountStore::write($id, $state);
            return;
        }
        $config = Settings::load();
        $revision = Settings::revision($config);
        $index = array_search($id, array_column($config['sources'], 'id'), true);
        if ($index === false || $config['sources'][$index]['url'] !== $source['url']) {
            throw new BridgeException('SETTINGS_CHANGED');
        }
        $config['sources'][$index]['url'] = $url;
        $state['refresh_pending'] = $source['targets'];
        Settings::save($config, $revision, function () use ($id, $source, $url, $state) {
            AccountStore::write($id, $state);
            self::invalidateCache($source, $url);
        });
    }

    private static function subscription(string $id, array &$s, PanelAdapter $adapter): array
    {
        $c = $s['config'];
        $cookie = $c['auth_mode'] === 'cookie' ? $c['cookie'] : '';
        $authorization = $c['auth_mode'] === 'token' ? $c['authorization'] : ($s['session'] ?? '');
        if ($c['auth_mode'] === 'password' && $authorization === '') {
            $authorization = $adapter->login($c['email'], $c['password']);
            $s['session'] = $authorization;
            AccountStore::write($id, $s);
            return self::authenticatedSubscription($adapter, $authorization);
        }
        try {
            return $adapter->subscription($authorization, $cookie);
        } catch (Failure $e) {
            $expired = $c['adapter'] === 'pqjc' ? 'UPSTREAM_PQJC_SESSION_EXPIRED' : 'UPSTREAM_AUTH_EXPIRED';
            if ($e->reason !== $expired || $c['auth_mode'] !== 'password') {
                if ($e->reason === 'UPSTREAM_AUTH_EXPIRED') {
                    throw new Failure($e->reason, $e->httpStatus, true);
                }
                throw $e;
            }
            // Reauthenticate at most once, and never on edge blocking or reset requests.
            unset($s['session']);
            AccountStore::write($id, $s);
            $s['session'] = $adapter->login($c['email'], $c['password']);
            AccountStore::write($id, $s);
            return self::authenticatedSubscription($adapter, $s['session']);
        }
    }

    private static function authenticatedSubscription(PanelAdapter $adapter, string $authorization): array
    {
        try {
            return $adapter->subscription($authorization);
        } catch (Failure $e) {
            if ($e->reason === 'UPSTREAM_AUTH_EXPIRED') {
                throw new Failure($e->reason, $e->httpStatus, true);
            }
            throw $e;
        }
    }

    private static function rotate(string $id, array $source, array &$s, PanelAdapter $adapter): void
    {
        if (AccountStore::suspended($s)) {
            throw new Failure('UPSTREAM_ROTATION_PENDING', 0, true);
        }
        if (!$source['enabled'] || !$source['group_ids'] || !$source['targets']) {
            throw new Failure('SOURCE_NOT_ACTIVE', 0, true);
        }
        if (time() - ($s['rotation_at'] ?? 0) < 3600) {
            throw new Failure('UPSTREAM_ROTATION_COOLDOWN');
        }
        $before = self::subscription($id, $s, $adapter);
        // Persist reset intent before the request so retries can query its outcome.
        $s['rotation'] = ['phase' => 'reset_requested', 'id' => bin2hex(random_bytes(12)), 'started_at' => time(),
            'before_url' => $before['subscribe_url'], 'before_fingerprint' => $before['credential_fingerprint'],
            'source_url' => $source['url']];
        AccountStore::write($id, $s);
        $c = $s['config'];
        $adapter->reset($c['auth_mode'] === 'token' ? $c['authorization'] : ($s['session'] ?? ''), $c['auth_mode'] === 'cookie' ? $c['cookie'] : '');
        $s['rotation']['phase'] = 'reset_confirmed';
        AccountStore::write($id, $s);
        self::recover($id, $source, $s, $adapter);
    }

    private static function recover(string $id, array $source, array &$s, PanelAdapter $adapter): void
    {
        $info = self::subscription($id, $s, $adapter);
        $r = &$s['rotation'];
        $urlChanged = $info['subscribe_url'] !== $r['before_url'];
        $credentialChanged = $r['before_fingerprint'] !== null && $info['credential_fingerprint'] !== null
            ? !hash_equals($r['before_fingerprint'], $info['credential_fingerprint']) : null;
        if (!$urlChanged && $credentialChanged !== true) {
            throw new Failure('UPSTREAM_RESET_UNCONFIRMED', 0, true);
        }
        $r['credential_changed'] = $credentialChanged;
        $r['phase'] = 'sync_pending';
        $s['info'] = $info;
        AccountStore::write($id, $s);
        self::adopt($id, $source, $s, $info['subscribe_url'], true);
        $r['phase'] = 'complete';
        $s['rotation_at'] = time();
        $s['expiry_cursor'] = max((int) ($s['expiry_cursor'] ?? 0), (int) $r['started_at']);
        if (!empty($s['group_granted_at'])) {
            $s['group_granted_at'] = array_filter($s['group_granted_at'], fn ($at) => $at > $s['expiry_cursor']);
        }
        $r = array_intersect_key($r, array_flip(['phase', 'id', 'started_at', 'credential_changed']));
        Notifier::enqueue($id, 'rotation:'.$r['id'], '订阅桥接：'.$source['name'].'\n上游轮换完成，新订阅地址已保存。节点刷新后，共享此机场的用户可在客户端更新订阅。'.($credentialChanged === true ? '\n上游节点 UUID 已变更。' : '\n当前上游响应未能确认节点 UUID 已变更。'));
    }

    private static function adopt(string $id, array $source, array &$s, string $url, bool $invalidate = false): void
    {
        if (!AccountStore::publicUrl($url, $s['config']['adapter'] === 'pqjc')) {
            throw new Failure('UPSTREAM_SUBSCRIPTION_INVALID', 0, true);
        }
        if ($url === $source['url'] && !$invalidate) {
            return;
        }
        $s['refresh_pending'] = $source['targets'];
        AccountStore::write($id, $s);
        Settings::replaceSourceUrl($id, $source['url'], $url);
        self::invalidateCache($source, $url);
    }

    private static function invalidateCache(array $source, string $url): void
    {
        // A same-URL reset also needs fresh cached credentials.
        $config = Settings::load();
        $cache = new NodeCache($config, new Diagnostics($config));
        $new = array_replace($source, ['url' => $url]);
        foreach ([$source, $new] as $item) {
            $cache->locked($item, 'mihomo', fn () => $cache->write($item, 'mihomo', []));
        }
    }

    public static function due(): void
    {
        $deadline = microtime(true) + 40;
        foreach (Settings::load()['sources'] as $source) {
            if (microtime(true) > $deadline) {
                break;
            }
            $id = $source['id'];
            try {
                self::execute($id, null, true);
            } catch (\Throwable $e) {
                (new Diagnostics([]))->record('UPSTREAM_SCHEDULE_FAILED', ['source_id' => $id] + Diagnostics::errorSite($e), true);
            }
        }
    }

    private static function rotationDue(array $source, array $s): bool
    {
        $now = time();
        if ($s['config']['adapter'] === 'pqjc' || AccountStore::suspended($s) || !$source['group_ids'] || !$source['targets'] || $now - ($s['rotation_at'] ?? 0) < 3600) {
            return false;
        }
        $lastRotation = max($s['rotation_policy_started_at'], $s['rotation_at'] ?? 0);
        if ($now - $lastRotation >= $s['config']['rotation_interval_days'] * 86400) {
            return true;
        }
        $expirations = User::query()->whereIn('group_id', $source['group_ids'])
            ->where('expired_at', '>', $s['expiry_cursor'])
            ->where('expired_at', '<=', $now);
        if (empty($s['group_granted_at'])) {
            return $expirations->exists();
        }
        $latest = $expirations->groupBy('group_id')->selectRaw('group_id, MAX(expired_at) AS latest_expiry')
            ->pluck('latest_expiry', 'group_id');
        foreach ($latest as $groupId => $expiry) {
            if ($expiry > ($s['group_granted_at'][$groupId] ?? 0)) {
                return true;
            }
        }
        return false;
    }

    public static function refreshed(string $id, string $target, array $source, array $result): void
    {
        AccountStore::locked($id, function () use ($id, $target, $source, $result) {
            $current = self::source($id);
            $s = AccountStore::read($id);
            if (!isset($s['config']) || $current['url'] !== $source['url'] || !in_array($target, $s['refresh_pending'] ?? [], true)) {
                return;
            }
            if (empty($result['error']) || $result['error'] === 'NO_COMPATIBLE_NODES') {
                $s['refresh_pending'] = array_values(array_diff($s['refresh_pending'], [$target]));
                AccountStore::write($id, $s);
                if (!$s['refresh_pending']) {
                    Notifier::enqueue($id, 'refreshed:'.($s['rotation_at'] ?? $s['checked_at'] ?? time()), '订阅桥接：'.$source['name'].'\n新的 mihomo 订阅已刷新。');
                }
            }
        });
    }
}

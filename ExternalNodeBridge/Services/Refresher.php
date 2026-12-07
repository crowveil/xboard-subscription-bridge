<?php

namespace Plugin\ExternalNodeBridge\Services;

final class Refresher
{
    private const TARGET = 'mihomo';

    public function __construct(private array $config, private Diagnostics $log, private NodeCache $cache)
    {
    }

    public static function create(array $config): self
    {
        $log = new Diagnostics($config);
        return new self($config, $log, new NodeCache($config, $log));
    }

    public function refresh(array $source, string $target = self::TARGET, bool $force = false): array
    {
        Settings::requireEnabled();
        if ($target !== self::TARGET || !$source['enabled'] || !$source['group_ids']) {
            throw new BridgeException('SOURCE_NOT_ACTIVE');
        }
        $result = Upstream\AccountStore::locked($source['id'], function () use ($source, $force) {
            $state = Upstream\AccountStore::read($source['id']);
            if (Upstream\AccountStore::suspended($state)) {
                throw new BridgeException('UPSTREAM_ROTATION_PENDING');
            }
            if (!empty($state['config']) && Upstream\AccountManager::source($source['id'])['url'] !== $source['url']) {
                throw new BridgeException('SETTINGS_CHANGED');
            }
            return $this->refreshLocked($source, $force);
        });
        Upstream\AccountManager::refreshed($source['id'], self::TARGET, $source, $result);
        return $result;
    }

    private function refreshLocked(array $source, bool $force): array
    {
        $this->cache->locked($source, self::TARGET, function () use ($source, $force) {
            $entry = $this->cache->read($source);
            if (!$force && time() - ($entry['attempted_at'] ?? 0) < $source['interval']) {
                return;
            }
            $ctx = ['source_id' => $source['id'], 'target' => self::TARGET, 'trace' => bin2hex(random_bytes(8))];
            $start = microtime(true);
            $attempted = time();
            $entry['attempted_at'] = $attempted;
            $this->cache->write($source, self::TARGET, $entry);
            $this->log->record('REFRESH_START', $ctx);
            try {
                $response = SourceFetcher::fetch($source, $this->config);
                $nodes = $response['nodes'];
                $entry = ['nodes' => $nodes, 'updated_at' => time(), 'attempted_at' => $attempted, 'error' => null,
                    'http_status' => $response['http_status'], 'skipped' => $response['skipped'], 'userinfo' => $response['userinfo'],
                    'via_helper' => $response['via_helper']];
                $this->log->record('REFRESH_OK', $ctx + ['count' => count($nodes), 'duration_ms' => (int) ((microtime(true) - $start) * 1000)]);
            } catch (BridgeException $e) {
                $entry['error'] = $e->reason;
                $entry['http_status'] = $e->httpStatus ?: null;
                if (self::invalidatesCache($e)) {
                    $entry['nodes'] = [];
                    $entry['updated_at'] = null;
                    $entry['userinfo'] = null;
                    $entry['skipped'] = 0;
                    $entry['via_helper'] = null;
                }
                if ($e->reason === 'NO_COMPATIBLE_NODES') {
                    $this->log->record('REFRESH_EMPTY', $ctx + ['count' => 0]);
                } else {
                    $this->log->record('REFRESH_FAILED', $ctx + ['error' => $e->reason, 'http_status' => $entry['http_status']], true);
                }
            }
            $this->cache->write($source, self::TARGET, $entry);
        });
        return $this->cache->summary($source);
    }

    public function due(): void
    {
        Settings::requireEnabled();
        $deadline = microtime(true) + 50;
        try {
            foreach ($this->config['sources'] as $source) {
                if (microtime(true) >= $deadline) {
                    break;
                }
                if (!$source['enabled'] || !$source['group_ids']) {
                    continue;
                }
                try {
                    if (Upstream\AccountStore::suspended(Upstream\AccountStore::read($source['id']))) {
                        continue;
                    }
                    $this->refresh($source);
                } catch (\Throwable) {
                    $this->log->record('SCHEDULE_FAILED', ['source_id' => $source['id'], 'target' => self::TARGET], true);
                }
            }
        } finally {
            // Prune against the current settings under the settings lock, so a source edited
            // while this run was refreshing keeps its new cache entry.
            try {
                PrivateStore::locked('settings', function () {
                    (new NodeCache(Settings::normalize(PrivateStore::read('settings') ?: $this->config), $this->log))->prune();
                });
            } catch (\Throwable) {
                $this->log->record('CACHE_PRUNE_FAILED', [], true);
            }
        }
    }

    private static function invalidatesCache(BridgeException $error): bool
    {
        $rejected = $error->httpStatus >= 400 && $error->httpStatus < 500 && $error->httpStatus !== 429;
        if ($rejected || $error->reason === 'NO_COMPATIBLE_NODES') {
            return true;
        }
        return in_array($error->reason, ['PROVIDER_OUTPUT_REJECTED', 'SOURCE_NOT_MIHOMO'], true);
    }
}

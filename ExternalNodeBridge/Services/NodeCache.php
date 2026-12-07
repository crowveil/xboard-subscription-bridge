<?php

namespace Plugin\ExternalNodeBridge\Services;

/** Parsed nodes per source, encrypted in the plugin store; subscriptions only read this. */
final class NodeCache
{
    public function __construct(private array $config, private Diagnostics $diagnostics)
    {
    }

    public function key(array $source, string $target = 'mihomo'): string
    {
        return hash('sha256', json_encode(['schema' => 4, 'id' => $source['id'], 'url' => $source['url'],
            'target' => $target, 'revision' => $this->config['cache_revision']]));
    }

    private function name(array $source, string $target): string
    {
        return 'cache-'.$this->key($source, $target);
    }

    public function read(array $source, string $target = 'mihomo'): array
    {
        try {
            return PrivateStore::read($this->name($source, $target));
        } catch (BridgeException $e) {
            if ($e->reason === 'PRIVATE_STATE_UNREADABLE') {
                $this->diagnostics->record('CACHE_UNREADABLE', ['source_id' => $source['id'], 'target' => $target], true);
                return [];
            }
            throw $e;
        }
    }

    public function write(array $source, string $target, array $entry): void
    {
        PrivateStore::write($this->name($source, $target), $entry);
    }

    /** Non-blocking: a refresh already running for this source is not duplicated. */
    public function locked(array $source, string $target, callable $callback): mixed
    {
        return PrivateStore::tryLocked($this->name($source, $target), $callback);
    }

    public function usable(array $entry): bool
    {
        $age = time() - (int) ($entry['updated_at'] ?? 0);
        return !empty($entry['nodes']) && $age >= 0 && $age <= $this->config['max_stale'];
    }

    public function summary(array $source, string $target = 'mihomo'): array
    {
        $e = $this->read($source, $target);
        return [
            'source_id' => $source['id'], 'target' => $target,
            'updated_at' => $e['updated_at'] ?? null, 'attempted_at' => $e['attempted_at'] ?? null,
            'count' => count($e['nodes'] ?? []), 'usable' => $this->usable($e),
            'error' => $e['error'] ?? null, 'http_status' => $e['http_status'] ?? null,
            'skipped' => (int) ($e['skipped'] ?? 0), 'userinfo' => $e['userinfo'] ?? null,
            'via_helper' => isset($e['via_helper']) ? (bool) $e['via_helper'] : null,
        ];
    }

    /** Removes cache rows no current source can reach (old URLs, deleted sources). */
    public function prune(): int
    {
        $live = [];
        foreach ($this->config['sources'] as $source) {
            $live[$this->name($source, 'mihomo')] = true;
        }
        $removed = 0;
        foreach (PrivateStore::names('cache-') as $name) {
            if (!isset($live[$name])) {
                PrivateStore::delete($name);
                $removed++;
            }
        }
        return $removed;
    }
}

<?php

namespace Plugin\ExternalNodeBridge\Services;

use Plugin\ExternalNodeBridge\Services\Upstream\AccountStore;

final class SubscriptionBridge
{
    public static function handle(array $servers, mixed $user): array
    {
        $log = null;
        $ctx = [];
        try {
            $config = Settings::load();
            $log = new Diagnostics($config);
            $ctx = ['trace' => bin2hex(random_bytes(8)), 'user_ref' => Diagnostics::userRef($user->id)];
            [$merged] = self::nodesForGroup($servers, $config, $user->group_id, $log, $ctx);
            return $merged;
        } catch (\Throwable $e) {
            ($log ?? new Diagnostics(['debug' => false]))->record('BRIDGE_FALLBACK', $ctx + [
                'error' => $e instanceof BridgeException ? $e->reason : 'UNEXPECTED_ERROR',
            ] + Diagnostics::errorSite($e), true);
            return $servers;
        }
    }

    /** Append authorized, representable nodes in source order. No upstream refresh occurs during a subscription. */
    public static function nodesForGroup(array $servers, array $config, mixed $groupId, Diagnostics $log, array $ctx = []): array
    {
        $sources = Settings::authorized($config, $groupId, 'mihomo');
        $log->record('AUTHORIZED_SOURCES', $ctx + ['count' => count($sources)]);
        $cache = new NodeCache($config, $log);
        $summary = [];
        $used = array_fill_keys(array_column($servers, 'name'), true);
        $ownCount = count($servers);
        $skipped = 0;
        foreach ($sources as $source) {
            $id = $source['id'];
            $count = 0;
            $state = 'suspended';
            if (AccountStore::suspended(AccountStore::read($id))) {
                $log->record('SOURCE_ROTATION_PENDING', $ctx + ['source_id' => $id]);
            } else {
                $entry = $cache->read($source);
                $usable = $cache->usable($entry);
                $state = $usable ? 'ok' : (empty($entry['nodes']) ? 'empty' : 'stale');
                $log->record('CACHE_LOOKUP', $ctx + ['source_id' => $id, 'state' => $usable ? 'hit' : 'miss', 'count' => $usable ? count($entry['nodes']) : 0]);
                foreach ($usable ? $entry['nodes'] : [] as $proxy) {
                    $row = is_array($proxy) ? ExternalNodeMapper::map($proxy) : null;
                    if ($row === null) {
                        $skipped++;
                        continue;
                    }
                    if (count($servers) >= Merger::MAX_NODES) {
                        throw new BridgeException('TOO_MANY_NODES');
                    }
                    $base = trim($source['prefix'].' '.$row['name']);
                    $name = $base;
                    for ($suffix = 2; isset($used[$name]); $suffix++) {
                        $name = $base.' ('.$suffix.')';
                    }
                    $used[$name] = true;
                    $row['name'] = $name;
                    $servers[] = $row;
                    $count++;
                }
            }
            $summary[] = ['id' => $id, 'name' => $source['name'], 'count' => $count, 'state' => $state];
        }
        $log->record('MERGE_OK', $ctx + ['added' => count($servers) - $ownCount, 'skipped' => $skipped]);
        return [$servers, $summary];
    }
}

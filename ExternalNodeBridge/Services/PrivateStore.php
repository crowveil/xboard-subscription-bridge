<?php

namespace Plugin\ExternalNodeBridge\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Encrypted key/value state in the database, shared by web workers and the scheduler.
 * Locks use the XBoard cache store (Redis in production) so every process sees them.
 */
final class PrivateStore
{
    public const TABLE = 'external_node_bridge_store';
    private const LOCK_PREFIX = 'external-node-bridge:lock:';
    private const LOCK_SECONDS = 300;

    public static function locked(string $name, callable $callback, int $wait = 20): mixed
    {
        try {
            return Cache::lock(self::LOCK_PREFIX.$name, self::LOCK_SECONDS)->block($wait, $callback);
        } catch (LockTimeoutException) {
            throw new BridgeException('STORAGE_BUSY');
        }
    }

    /** Runs the callback only when the lock is free; returns null otherwise. */
    public static function tryLocked(string $name, callable $callback): mixed
    {
        $lock = Cache::lock(self::LOCK_PREFIX.$name, self::LOCK_SECONDS);
        if (!$lock->get()) {
            return null;
        }
        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    public static function read(string $name): array
    {
        self::requireTable();
        $payload = DB::table(self::TABLE)->where('name', $name)->value('payload');
        if ($payload === null) {
            return [];
        }
        try {
            $data = json_decode(Crypt::decryptString($payload), true, 64, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new BridgeException('PRIVATE_STATE_UNREADABLE');
        }
        return is_array($data) ? $data : [];
    }

    public static function write(string $name, array $data): void
    {
        self::requireTable();
        try {
            $payload = Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR));
            DB::table(self::TABLE)->upsert(
                [['name' => $name, 'payload' => $payload, 'updated_at' => time()]],
                ['name'],
                ['payload', 'updated_at'],
            );
        } catch (BridgeException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new BridgeException('STORAGE_UNAVAILABLE');
        }
    }

    public static function delete(string $name): void
    {
        self::requireTable();
        DB::table(self::TABLE)->where('name', $name)->delete();
    }

    /** @return list<string> */
    public static function names(string $prefix = ''): array
    {
        self::requireTable();
        return DB::table(self::TABLE)->where('name', 'like', str_replace(['%', '_'], ['\\%', '\\_'], $prefix).'%')
            ->orderBy('name')->pluck('name')->all();
    }

    public static function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function requireTable(): void
    {
        static $checked = false;
        if (!$checked) {
            if (!self::ready()) {
                throw new BridgeException('STORE_TABLE_MISSING');
            }
            $checked = true;
        }
    }
}

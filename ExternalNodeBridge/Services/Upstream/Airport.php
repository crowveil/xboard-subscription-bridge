<?php

namespace Plugin\ExternalNodeBridge\Services\Upstream;

use Illuminate\Support\Facades\DB;
use Plugin\ExternalNodeBridge\Services\{BridgeException, PrivateStore, Refresher, Settings};

final class Airport
{
    public static function sync(string $id): array
    {
        $account = AccountManager::run($id, 'sync');
        if (!empty($account['error'])) {
            throw new BridgeException($account['error'], (int) $account['http_status']);
        }
        // The account check may have adopted a new upstream URL.
        $source = AccountManager::source($id);
        $result = Refresher::create(Settings::load())->refresh($source, 'mihomo', true);
        $account = AccountStore::summary($id);
        unset($account['config'], $account['revision']);
        return ['account' => $account['configured'] ? $account : null, 'result' => $result];
    }

    public static function add(array $credentials, array $groups, string $revision, ?string $prefix = null): array
    {
        $settings = Settings::load();
        if (!hash_equals(Settings::revision($settings), $revision)) {
            throw new BridgeException('SETTINGS_CHANGED');
        }
        $account = AccountStore::normalize(array_intersect_key($credentials, array_flip(['panel_url', 'email', 'password', 'rotation_interval_days'])) + [
            'enabled' => true, 'adapter' => 'airport',
        ]);
        $name = mb_substr(parse_url($account['panel_url'], PHP_URL_HOST) ?: '', 0, 70);
        $prefix = trim((string) $prefix);
        if ($prefix === '') {
            $prefix = '['.$name.']';
        }
        Settings::assertPrefix($prefix);
        $id = bin2hex(random_bytes(8));
        $adapter = Adapters::make($account);
        try {
            $adapter->probe();
            $session = $adapter->login($account['email'], $account['password']);
            $info = $adapter->subscription($session);
        } catch (Failure $e) {
            throw new BridgeException($e->reason, $e->httpStatus);
        }
        if (!AccountStore::publicUrl($info['subscribe_url'], true)) {
            throw new BridgeException('UPSTREAM_SUBSCRIPTION_INVALID');
        }
        $settings['sources'][] = ['id' => $id, 'name' => $name, 'prefix' => $prefix, 'group_ids' => $groups,
            'airport' => true, 'url' => $info['subscribe_url'], 'enabled' => true];
        $settings = Settings::normalize($settings);
        $source = end($settings['sources']);
        PrivateStore::locked('settings', function () use ($revision, $id, $settings, $account, $session, $info) {
            $current = PrivateStore::read('settings');
            if (!hash_equals(Settings::revision($current), $revision)) {
                throw new BridgeException('SETTINGS_CHANGED');
            }
            DB::transaction(function () use ($settings, $id, $account, $session, $info) {
                $state = ['config' => $account, 'session' => $session, 'info' => $info,
                    'revision' => bin2hex(random_bytes(12)), 'checked_at' => time(), 'next_check_at' => time() + $account['check_interval']];
                AccountStore::startRotationPolicy($state);
                AccountStore::write($id, $state);
                PrivateStore::write('settings', $settings);
            });
        });
        return Refresher::create($settings)->refresh($source, 'mihomo', true);
    }
}

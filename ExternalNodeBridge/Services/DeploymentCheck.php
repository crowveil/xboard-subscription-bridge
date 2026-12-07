<?php

namespace Plugin\ExternalNodeBridge\Services;

final class DeploymentCheck
{
    public static function inspect(bool $probe = false): array
    {
        $checks = ['store_table_exists' => PrivateStore::ready()];
        $state = $checks['store_table_exists'] ? 'ok' : 'STORE_TABLE_MISSING';
        if ($state === 'ok') {
            try {
                PrivateStore::read('settings');
            } catch (\Throwable $e) {
                $state = $e instanceof BridgeException ? $e->reason : 'STORAGE_UNAVAILABLE';
            }
        }
        $checks['private_state_readable'] = $state === 'ok';
        foreach (Assets::FILES as $name) {
            $path = Assets::destination().'/'.$name;
            $checks['public_'.$name] = is_file($path) && is_readable($path);
        }
        return ['ok' => !in_array(false, $checks, true), 'checks' => $checks, 'state' => $state,
            'process_uid' => function_exists('posix_geteuid') ? posix_geteuid() : null,
            'write_probe' => false,
            'persistence' => 'Persist the plugin directory, XBoard database and original APP_KEY; mount persistence cannot be verified here.'];
    }
}

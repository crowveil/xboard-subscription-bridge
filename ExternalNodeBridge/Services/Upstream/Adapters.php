<?php

namespace Plugin\ExternalNodeBridge\Services\Upstream;

use Plugin\ExternalNodeBridge\Services\BridgeException;

final class Adapters
{
    public static function make(#[\SensitiveParameter] array $account, ?\Closure $observe = null, string $sourceId = ''): PanelAdapter
    {
        return match ($account['adapter']) {
            'airport', 'auto', 'v2board' => new V2BoardAdapter(new PanelHttp($account['api_url'], 10, $observe, $sourceId)),
            'pqjc' => new PqjcAdapter($account['totp_secret'] ?? '', $observe),
            default => throw new Failure('UPSTREAM_ADAPTER_UNSUPPORTED', 0, true),
        };
    }

    /** 验证登录和订阅后才允许写入新凭据。 */
    public static function authenticate(#[\SensitiveParameter] array $account): array
    {
        $stage = 'pqjc_page';
        try {
            $adapter = self::make($account);
            $adapter->probe();
            $stage = 'pqjc_login';
            $session = $adapter->login($account['email'], $account['password']);
            $stage = 'pqjc_info';
            $info = $adapter->subscription($session);
        } catch (Failure $e) {
            throw new BridgeException($e->reason, $e->httpStatus, $account['adapter'] === 'pqjc' ? $stage : null);
        }
        if (!AccountStore::publicUrl($info['subscribe_url'], true)) {
            throw new BridgeException('UPSTREAM_SUBSCRIPTION_INVALID');
        }
        return [$session, $info];
    }
}

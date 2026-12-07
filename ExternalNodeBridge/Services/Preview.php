<?php

namespace Plugin\ExternalNodeBridge\Services;

use App\Http\Controllers\V1\Client\ClientController;
use App\Models\User;
use App\Services\ServerService;
use Illuminate\Http\Request;
use Symfony\Component\Yaml\Yaml;

final class Preview
{
    /** The caller must enforce admin authorization. */
    public static function make(array $config, int $groupId): array
    {
        $user = new User();
        $user->forceFill([
            'group_id' => $groupId,
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 1099511627776,
            'uuid' => '00000000-0000-4000-8000-000000000000',
            'token' => 'preview',
        ]);
        $servers = ServerService::getAvailableServers($user);
        $selfCount = count($servers);
        [$servers, $sources] = SubscriptionBridge::nodesForGroup($servers, $config, $groupId, new Diagnostics($config));
        $response = app(ClientController::class)->doSubscribe(Request::create('/', 'GET', ['flag' => 'meta']), $user, $servers);
        if ($response->getStatusCode() !== 200) {
            throw new BridgeException('PREVIEW_GENERATION_FAILED');
        }
        $body = $response->getContent();
        if (strlen($body) > Merger::MAX_BYTES) {
            throw new BridgeException('MERGED_TOO_LARGE');
        }
        $profile = Yaml::parse($body);
        $groups = [];
        foreach ($profile['proxy-groups'] ?? [] as $group) {
            $groups[] = ['name' => $group['name'], 'type' => $group['type'], 'count' => count($group['proxies'] ?? [])];
        }
        $yaml = Yaml::dump(self::redact($profile), 2, 4, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
        if (strlen($yaml) > Merger::MAX_BYTES) {
            throw new BridgeException('MERGED_TOO_LARGE');
        }
        return ['group_id' => $groupId, 'self_count' => $selfCount, 'external_count' => count($servers) - $selfCount,
            'sources' => $sources, 'groups' => $groups, 'yaml' => $yaml];
    }

    private static function redact(array $data): array
    {
        foreach ($data as $key => &$value) {
            $field = str_replace('_', '-', strtolower((string) $key));
            if (str_contains($field, 'password') || str_contains($field, 'secret')
                || ($field === 'obfs' && ($data['type'] ?? null) === 'hysteria')
                || str_ends_with($field, 'private-key') || str_ends_with($field, 'pre-shared-key') || str_ends_with($field, 'preshared-key')
                || in_array($field, ['uuid', 'username', 'short-id', 'auth', 'auth-str', 'authentication', 'authorization',
                    'proxy-authorization', 'psk', 'token', 'access-token', 'api-key', 'cookie', 'set-cookie', 'reserved',
                    'ech-config', 'decryption', 'encryption'], true)) {
                $value = '***';
            } elseif (is_array($value)) {
                $value = self::redact($value);
            } elseif (is_string($value) && preg_match('~^https?://~i', $value)) {
                $url = parse_url($value);
                if (is_array($url) && (isset($url['query']) || isset($url['user']) || isset($url['pass']))) {
                    $value = '***';
                }
            }
        }
        unset($value);
        return $data;
    }
}

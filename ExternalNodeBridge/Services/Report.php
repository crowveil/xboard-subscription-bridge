<?php

namespace Plugin\ExternalNodeBridge\Services;

final class Report
{
    public static function make(array $config): array
    {
        $log = new Diagnostics($config);
        $cache = new NodeCache($config, $log);
        $states = [];
        foreach ($config['sources'] as $source) {
            $states[] = $cache->summary($source) + ['enabled' => $source['enabled'],
                'authorized_group_count' => count($source['group_ids']), 'name' => $source['name']];
        }
        $controller = app_path('Http/Controllers/V1/Client/ClientController.php');
        $accounts = array_map(fn ($source) => Upstream\AccountStore::summary($source['id'], null, true), $config['sources']);
        return [
            'deployment' => DeploymentCheck::inspect(),
            'runtime' => RuntimeCompatibility::inspect(),
            'accounts' => $accounts,
            'schema_version' => 1, 'plugin_version' => Metadata::version(), 'exported_at' => gmdate('c'),
            'php_version' => PHP_VERSION, 'debug_active' => $log->active(), 'debug_until' => $config['debug_until'],
            'tested_xboard_reference' => 'd826a3b',
            'installed_controller_sha256' => is_file($controller) ? hash_file('sha256', $controller) : null,
            'sources' => $states,
            'cf_helper' => ['enabled' => $config['cf_helper_enabled'], 'mode' => 'clearance_cookie', 'scope' => 'account_api_subscription'],
            'upstream_user_agent' => SourceFetcher::USER_AGENT,
            'events' => $log->recent(1000),
        ];
    }
}

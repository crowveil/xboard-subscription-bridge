<?php

namespace Plugin\ExternalNodeBridge\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ServerGroup;
use Illuminate\Http\Request;
use Plugin\ExternalNodeBridge\Services\{BridgeException, Diagnostics, Metadata, NodeCache, Preview, Refresher, Report, Settings};
use Plugin\ExternalNodeBridge\Services\Upstream\{AccountManager, AccountStore, CloudflareHelper, Notifier};

final class AdminController extends Controller
{
    private function action(callable $fn)
    {
        try {
            \Plugin\ExternalNodeBridge\Services\RuntimeCompatibility::requireSupported();
            $response = $fn(Settings::load());
            return $response->header('Cache-Control', 'private, no-store');
        } catch (BridgeException $e) {
            if (in_array($e->upstreamStage, ['pqjc_page', 'pqjc_login', 'pqjc_info'], true)) {
                // 新增或修改未通过验证时没有可供查询的新账户状态，只记固定类别和状态码。
                $trace = bin2hex(random_bytes(8));
                (new Diagnostics([]))->record('PQJC_AUTH_FAILED', [
                    'trace' => $trace, 'state' => $e->upstreamStage, 'http_status' => $e->httpStatus, 'error' => $e->reason,
                ], true);
                return response()->json([
                    'error' => $e->reason, 'trace' => $trace, 'upstream_stage' => $e->upstreamStage,
                    'upstream_status' => $e->httpStatus ?: null,
                ], 422)->header('Cache-Control', 'no-store');
            }
            if ($e->reason === 'PLUGIN_RESTART_REQUIRED') {
                (new Diagnostics(['debug' => false]))->record($e->reason, ['state' => 'runtime_mismatch'], true);
            }
            $status = $e->reason === 'PLUGIN_RESTART_REQUIRED' ? 503 : 422;
            return response()->json(['error' => $e->reason], $status)->header('Cache-Control', 'no-store');
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $trace = bin2hex(random_bytes(8));
            $diagnostic = Diagnostics::errorSite($e);
            (new Diagnostics(['debug' => false]))->record('ADMIN_OPERATION_FAILED', ['trace' => $trace] + $diagnostic, true);
            return response()->json(['error' => 'ADMIN_OPERATION_FAILED', 'trace' => $trace, 'diagnostic' => $diagnostic], 500)->header('Cache-Control', 'no-store');
        }
    }

    public function settings()
    {
        return $this->action(function ($c) {
            $revision = Settings::revision($c);
            unset($c['cache_revision']);
            return response()->json([
                'config' => $c, 'revision' => $revision, 'targets' => Settings::TARGETS,
                'groups' => ServerGroup::query()->orderBy('id')->get(['id', 'name']),
                'debug_active' => (new Diagnostics($c))->active(),
            ]);
        });
    }

    public function session()
    {
        return $this->action(fn ($c) => response()->json(['version' => Metadata::version(), 'release' => Metadata::release(),
            'summary' => ['sources' => count($c['sources']), 'enabled_sources' => count(array_filter($c['sources'], fn ($s) => $s['enabled']))]]));
    }

    public function save(Request $request)
    {
        return $this->action(function ($old) use ($request) {
            $request->validate(['config' => 'required|array']);
            $incoming = $request->input('config');
            if (!is_array($incoming['sources'] ?? null)) {
                throw new BridgeException('CONFIG_INVALID');
            }
            $byId = array_column($old['sources'], null, 'id');
            foreach ($incoming['sources'] as &$source) {
                if (!is_array($source)) {
                    throw new BridgeException('CONFIG_INVALID');
                }
                if (!isset($source['id']) || $source['id'] === '') {
                    $source['id'] = bin2hex(random_bytes(8));
                    $source['prefix'] ??= '['.($source['name'] ?? '外部').']';
                } elseif (!is_string($source['id']) || !isset($byId[$source['id']])) {
                    throw new BridgeException('SOURCE_ID_INVALID');
                }
            }
            unset($source);
            unset($incoming['cache_revision'], $incoming['debug'], $incoming['debug_until']);
            $c = Settings::normalize(array_replace($old, $incoming));
            $groups = ServerGroup::query()->pluck('id')->map(fn ($id) => (string) $id)->all();
            foreach ($c['sources'] as $source) {
                if (array_diff($source['group_ids'], $groups)) {
                    throw new BridgeException('GROUP_NOT_FOUND');
                }
            }
            $revision = $request->input('revision') ?? Settings::revision($old);
            AccountStore::lockedMany(array_keys($byId), function () use ($byId, $c, $request, $revision) {
                $incoming = array_column($c['sources'], null, 'id');
                foreach ($byId as $id => $source) {
                    if (AccountStore::suspended(AccountStore::read($id)) && (!isset($incoming[$id]) || $incoming[$id]['url'] !== $source['url'])) {
                        throw new BridgeException('UPSTREAM_ROTATION_PENDING');
                    }
                }
                if (!$request->input('revision') && array_filter(AccountManager::all(), fn ($s) => $s['configured'])) {
                    throw new BridgeException('SETTINGS_CHANGED');
                }
                Settings::save($c, $revision, function () use ($incoming, $byId) {
                    foreach (array_intersect_key($incoming, $byId) as $id => $source) {
                        AccountStore::updateGroupGrants(
                            $id,
                            $byId[$id]['enabled'] ? $byId[$id]['group_ids'] : [],
                            $source['enabled'] ? $source['group_ids'] : []
                        );
                    }
                    foreach (array_diff(array_keys($byId), array_keys($incoming)) as $removed) {
                        AccountStore::write($removed, []);
                    }
                });
            });
            (new Diagnostics($c))->record('CONFIG_SAVED', ['count' => count($c['sources'])]);
            $saved = Settings::load();
            $revision = Settings::revision($saved);
            unset($saved['cache_revision']);
            return response()->json(['ok' => true, 'revision' => $revision, 'config' => $saved]);
        });
    }

    public function debug(Request $request)
    {
        return $this->action(function ($c) use ($request) {
            $request->validate(['enabled' => 'required|boolean']);
            $revision = Settings::revision($c);
            $c['debug'] = $request->boolean('enabled');
            $c['debug_until'] = $c['debug'] ? time() + 3600 : 0;
            Settings::save($c, $revision);
            (new Diagnostics(array_replace($c, ['debug' => true])))->record($c['debug'] ? 'DEBUG_ENABLED' : 'DEBUG_DISABLED');
            return response()->json(['ok' => true, 'debug_active' => $c['debug'], 'debug_until' => $c['debug_until'], 'revision' => Settings::revision($c)]);
        });
    }

    public function cfHelper(Request $request)
    {
        return $this->action(function () use ($request) {
            $request->validate(['url' => 'required|string|max:2048']);
            try {
                return response()->json(CloudflareHelper::probe((string) $request->input('url')));
            } catch (BridgeException $e) {
                return response()->json(['reachable' => false, 'compatible' => false, 'error' => $e->reason]);
            }
        });
    }

    public function status()
    {
        return $this->action(fn ($c) => response()->json(Report::make($c))->header('Cache-Control', 'no-store'));
    }

    public function export()
    {
        return $this->action(fn ($c) => response()->json(Report::make($c), 200, [
            'Cache-Control' => 'no-store', 'Content-Disposition' => 'attachment; filename="external-node-bridge-diagnostics.json"',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    public function preflight()
    {
        return $this->action(fn () => response()->json(\Plugin\ExternalNodeBridge\Services\DeploymentCheck::inspect(true)));
    }

    public function refresh(Request $request)
    {
        return $this->action(function ($c) use ($request) {
            $request->validate(['source_id' => 'required|string|max:32', 'target' => 'sometimes|in:mihomo']);
            $source = collect($c['sources'])->firstWhere('id', $request->input('source_id'));
            if (!$source) {
                throw new BridgeException('SOURCE_NOT_FOUND');
            }
            $state = Refresher::create($c)->refresh($source, 'mihomo', true);
            $result = ['ok' => empty($state['error']) || $state['error'] === 'NO_COMPATIBLE_NODES', 'state' => $state];
            if ($state['error'] === 'SOURCE_NOT_MIHOMO') {
                $result['message'] = '机场未返回含 proxies 列表的 mihomo YAML，请核对上游订阅是否支持 Clash Verge Rev。';
            }
            return response()->json($result);
        });
    }

    public function preview(Request $request)
    {
        return $this->action(function ($c) use ($request) {
            $input = validator($request->query(), ['group_id' => 'required|integer'])->validate();
            $groupId = (int) $input['group_id'];
            if (!ServerGroup::query()->whereKey($groupId)->exists()) {
                throw new BridgeException('GROUP_NOT_FOUND');
            }
            return response()->json(Preview::make($c, $groupId));
        });
    }

    public function overview()
    {
        return $this->action(function ($c) {
            $cache = new NodeCache($c, new Diagnostics($c));
            $sources = $byGroup = [];
            $totals = ['sources' => count($c['sources']), 'enabled_sources' => 0, 'external_nodes' => 0, 'failing_sources' => 0];
            foreach ($c['sources'] as $source) {
                $summary = $cache->summary($source);
                unset($summary['source_id'], $summary['target']);
                $sources[] = array_intersect_key($source, array_flip(['id', 'name', 'enabled', 'group_ids', 'interval'])) + $summary;
                foreach ($source['group_ids'] as $id) {
                    $byGroup[$id][] = $source['id'];
                }
                if ($source['enabled']) {
                    $totals['enabled_sources']++;
                    $totals['failing_sources'] += $summary['error'] !== null ? 1 : 0;
                    if ($summary['usable'] && $source['group_ids'] && !AccountStore::suspended(AccountStore::read($source['id']))) {
                        $totals['external_nodes'] += $summary['count'];
                    }
                }
            }
            $groups = ServerGroup::query()->orderBy('id')->get(['id', 'name'])->map(function (ServerGroup $group) use ($byGroup) {
                $ids = $byGroup[$group->id] ?? [];
                return ['id' => $group->id, 'name' => $group->name, 'source_ids' => $ids, 'source_count' => count($ids)];
            });
            return response()->json(['sources' => $sources, 'groups' => $groups, 'totals' => $totals]);
        });
    }

    public function airport(Request $request)
    {
        return $this->action(function () use ($request) {
            $input = $request->validate([
                'config.adapter' => 'sometimes|string|in:airport,auto,v2board,pqjc',
                'config.panel_url' => 'required_unless:config.adapter,pqjc|nullable|string|max:4096', 'config.email' => 'required|email|max:254',
                'config.password' => 'required|string|max:16384', 'prefix' => 'nullable|string|max:80',
                'group_ids' => 'required|array|min:1', 'group_ids.*' => 'required|integer|distinct',
                'revision' => 'required|string|size:64',
            ]);
            $groups = $input['group_ids'];
            if (ServerGroup::query()->whereIn('id', $groups)->count() !== count($groups)) {
                throw new BridgeException('GROUP_NOT_FOUND');
            }
            $result = \Plugin\ExternalNodeBridge\Services\Upstream\Airport::add(
                \Plugin\ExternalNodeBridge\Services\CredentialInput::config($request),
                $groups,
                $input['revision'],
                $input['prefix'] ?? null
            );
            return response()->json(['result' => $result]);
        });
    }

    public function airportSync(Request $request)
    {
        return $this->action(function () use ($request) {
            $input = $request->validate(['source_id' => 'required|string|max:32']);
            return response()->json(\Plugin\ExternalNodeBridge\Services\Upstream\Airport::sync($input['source_id']));
        });
    }

    public function accounts()
    {
        return $this->action(fn () => response()->json(['accounts' => AccountManager::all(), 'notifications' => Notifier::settings()]));
    }

    public function accountSave(Request $request)
    {
        return $this->action(function () use ($request) {
            $request->validate(['source_id' => 'required|string|max:32', 'config' => 'required|array', 'revision' => 'nullable|string|max:64']);
            $id = $request->input('source_id');
            AccountManager::source($id);
            return response()->json(['account' => AccountStore::save($id, \Plugin\ExternalNodeBridge\Services\CredentialInput::config($request), $request->input('revision'))]);
        });
    }

    public function accountAction(Request $request)
    {
        return $this->action(function () use ($request) {
            $request->validate(['source_id' => 'required|string|max:32', 'action' => 'required|in:probe,check,resume,rotate,remove', 'confirm' => 'sometimes|boolean']);
            $id = $request->input('source_id');
            AccountManager::source($id);
            $action = $request->input('action');
            if (in_array($action, ['rotate', 'remove'], true) && !$request->boolean('confirm')) {
                throw new BridgeException('UPSTREAM_CONFIRM_REQUIRED');
            }
            if ($action === 'remove') {
                AccountStore::remove($id);
                return response()->json(['ok' => true]);
            }
            $state = AccountManager::run($id, $action);
            return response()->json(['ok' => empty($state['error']), 'account' => $state]);
        });
    }

    public function notifications(Request $request)
    {
        return $this->action(function () use ($request) {
            $request->validate(['action' => 'required|in:save,test', 'config' => 'sometimes|array']);
            if ($request->input('action') === 'test') {
                Notifier::test();
            } else {
                Notifier::save($request->input('config', []));
            }
            return response()->json(['ok' => true, 'notifications' => Notifier::settings()]);
        });
    }
}

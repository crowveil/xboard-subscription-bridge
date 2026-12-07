<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Plugin\ExternalNodeBridge\Services\{Diagnostics, PrivateStore, Settings};

final class ConsoleAccessTest extends BridgeTestCase
{
    private function call(string $method, string $path, array $body = [])
    {
        app('router')->aliasMiddleware('admin', App\Http\Middleware\Admin::class);
        if (!collect(app('router')->getRoutes()->getRoutes())->contains(fn ($r) => str_ends_with($r->uri(), '/admin/settings'))) {
            require dirname(__DIR__).'/ExternalNodeBridge/routes/api.php';
        }
        $r = Request::create('/api/v1/external-node-bridge/admin/'.$path, $method, $body);
        $r->headers->set('Accept', 'application/json');
        app()->instance('request', $r);
        return app('router')->dispatch($r);
    }
    private function enable(): void
    {
        app('auth')->admin = (object)['is_admin' => true];
    }

    public function testAdministratorSessionAndProtectedRoutesUsePanelLogin(): void
    {
        $this->enable();
        $this->assertSame(200, $this->call('GET', 'settings')->getStatusCode());
        $this->cache('a', 'mihomo', [self::node()]);
        $routes = app('router')->getRoutes();
        foreach (['renew', 'close'] as $removed) {
            $request = Request::create('/api/v1/external-node-bridge/admin/'.$removed, 'POST');
            try {
                $routes->match($request);
                $this->fail('Unexpected retired route '.$removed);
            } catch (Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach ([['GET', 'settings'], ['GET', 'status'], ['GET', 'overview'], ['GET', 'preview?group_id=1'], ['GET', 'export']] as [$m, $p]) {
            $r = $this->call($m, $p);
            $this->assertSame(200, $r->getStatusCode(), $p.' '.$r->getContent());
        }
        $session = json_decode($this->call('GET', 'session')->getContent(), true);
        $this->assertArrayNotHasKey('access', $session);
        $response = $this->subscribe('user-a-token', null, [], self::CLASH_MI_USER_AGENT);
        $this->assertStringContainsString('EXTERNAL_PASSWORD', $response->getContent(), json_encode((new Diagnostics($this->settings))->recent()));
    }
    public function testNativeFormNeverPersistsConsoleUrlAndKeepsPrivateSources(): void
    {
        $this->enable();
        app(App\Services\Plugin\PluginManager::class)->initializeEnabledPlugins();
        app(App\Services\Plugin\PluginConfigService::class)->updateConfig(Settings::CODE, ['console_url' => 'https://evil.example/']);
        $this->assertArrayNotHasKey('console_url', app(App\Services\Plugin\PluginConfigService::class)->getDbConfig(Settings::CODE));
        $this->assertSame($this->settings['sources'], Settings::load()['sources']);
        $this->assertStringNotContainsString('UPSTREAM_SECRET', DB::table(PrivateStore::TABLE)->where('name', 'settings')->value('payload'));
    }
    public function testNewSourceIdsAreGeneratedStableAndUrlsArePlainOnlyForAdmins(): void
    {
        $this->enable();
        $c = $this->settings;
        $new = self::source('tmp', [1]);
        unset($new['id'], $new['prefix']);
        $new['name'] = '外部 A';
        $c['sources'][] = $new;
        $this->assertSame(200, $this->call('POST', 'settings', ['config' => $c])->getStatusCode());
        $saved = Settings::load();
        $id = $saved['sources'][2]['id'];
        $this->assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $id);
        $this->assertSame('[外部 A]', $saved['sources'][2]['prefix']);
        $saved['sources'][2]['name'] = '改名';
        $saved['sources'][2]['prefix'] = '[自定义]';
        $this->call('POST', 'settings', ['config' => $saved]);
        $this->assertSame($id, Settings::load()['sources'][2]['id']);
        $this->assertSame('[自定义]', Settings::load()['sources'][2]['prefix']);
        $invalid = $saved;
        $invalid['sources'][2]['prefix'] = str_repeat('x', 81);
        $response = $this->call('POST', 'settings', ['config' => $invalid]);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('PREFIX_INVALID', json_decode($response->getContent(), true)['error']);
        app('auth')->admin = (object)['is_admin' => false];
        $this->assertSame(403, $this->call('GET', 'session')->getStatusCode());
        $this->assertSame(403, $this->call('GET', 'settings')->getStatusCode());
    }
}

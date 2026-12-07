<?php

use Illuminate\Database\MigrationServiceProvider;
use Illuminate\Support\Facades\Schema;
use Plugin\ExternalNodeBridge\Services\{Assets, PrivateStore};

final class LifecycleTest extends BridgeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        app('config')->set('database.migrations', ['table' => 'migrations']);
        app()->register(MigrationServiceProvider::class);
    }

    public function testNativeManagerInstallsPublishesAssetsEnablesAndSchedulesPlugin(): void
    {
        App\Models\Plugin::query()->delete();
        Schema::drop(PrivateStore::TABLE);
        Assets::remove();
        $manager = app(App\Services\Plugin\PluginManager::class);
        $this->assertTrue($manager->install('external_node_bridge'));
        $row = App\Models\Plugin::query()->first();
        $this->assertFalse((bool)$row->is_enabled);
        $this->assertTrue(PrivateStore::ready());
        $this->assertSame(Plugin\ExternalNodeBridge\Services\Metadata::version(), $row->version);
        foreach (['kit.css', 'kit.js', 'console.html', 'console.js', 'console.css', 'accounts.js'] as $file) {
            $this->assertFileEquals(Assets::source().'/'.$file, Assets::destination().'/'.$file);
        }
        $this->assertTrue($manager->enable('external_node_bridge'));
        $this->assertSame([], Plugin\ExternalNodeBridge\Services\Settings::load()['sources']);
        $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/external-node-bridge/admin/'));
        $this->assertCount(17, $routes);
        $this->assertTrue($routes->contains(fn ($route) => str_ends_with($route->uri(), '/admin/airport') && in_array('POST', $route->methods(), true)));
        foreach ($routes as $route) {
            $this->assertContains('api', $route->middleware());
            $this->assertContains('admin', $route->middleware());
        }
        $schedule = new Illuminate\Console\Scheduling\Schedule();
        $manager->registerPluginSchedules($schedule);
        $this->assertCount(2, $schedule->events());
        $this->assertSame('* * * * *', $schedule->events()[0]->expression);
        $this->assertTrue($schedule->events()[0]->withoutOverlapping);
        $this->assertTrue($manager->disable('external_node_bridge'));
        $this->assertFalse((bool)App\Models\Plugin::query()->first()->is_enabled);
    }

}

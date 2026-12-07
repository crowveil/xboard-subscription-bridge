<?php

use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunInSeparateProcess};
use Plugin\ExternalNodeBridge\Services\{BridgeException, RuntimeCompatibility, SubscriptionBridge};

final class MissingNodesForGroupInterface
{
    public static function handle(): void
    {
    }
}

final class RuntimeCompatibilityTest extends PHPUnit\Framework\TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLoadedComponentWithoutNodesForGroupInterfaceRequiresRestart(): void
    {
        class_alias(MissingNodesForGroupInterface::class, SubscriptionBridge::class);
        $report = RuntimeCompatibility::inspect();
        $this->assertFalse($report['compatible']);
        $this->assertTrue($report['interfaces']['SubscriptionBridge::handle']);
        $this->assertFalse($report['interfaces']['SubscriptionBridge::nodesForGroup']);
        $this->expectException(BridgeException::class);
        $this->expectExceptionMessage('PLUGIN_RESTART_REQUIRED');
        RuntimeCompatibility::requireSupported();
    }
}

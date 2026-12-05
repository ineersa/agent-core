<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Extension\ExtensionToolRegistryBridge;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Database-backed half of {@see ExtensionToolRegistryBridgeTest}: the temporary
 * status of a run is the one of its root session, whichever link leads there.
 */
#[CoversClass(ExtensionToolRegistryBridge::class)]
final class ExtensionToolRegistryBridgeTemporarySessionIdentityTest extends IsolatedKernelTestCase
{
    public function testTemporaryStatusIsTheOneOfTheRootSessionOfAnyRun(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $projection = self::getContainer()->get(RunOperationalProjectionRepository::class);
        $bridge = self::getContainer()->get(ExtensionToolRegistryBridge::class);

        $temporary = $store->createSession('temporary', temporary: true);
        $kept = $store->createSession('kept');
        // A persisted child row carries its parent session row.
        $child = $store->createSession('child');
        $store->updateMetadata($child, ['parent_id' => $temporary]);
        // Native children have no row: only the operational parent link leads to the root.
        $projection->replace(new RunState('native-child', RunStatus::Running, parentRunId: $temporary));
        $projection->replace(new RunState('native-grandchild', RunStatus::Running, parentRunId: 'native-child'));
        $projection->replace(new RunState('kept-native-child', RunStatus::Running, parentRunId: $kept));

        $this->assertTrue($bridge->isTemporarySession($temporary));
        $this->assertTrue($bridge->isTemporarySession($child), 'A persisted child inherits its parent session status');
        $this->assertTrue($bridge->isTemporarySession('native-child'), 'A native child inherits its root session status');
        $this->assertTrue($bridge->isTemporarySession('native-grandchild'));
        $this->assertFalse($bridge->isTemporarySession($kept));
        $this->assertFalse($bridge->isTemporarySession('kept-native-child'));
    }

    public function testRunWithoutAnyRootSessionIsNotReportedAsKept(): void
    {
        $bridge = self::getContainer()->get(ExtensionToolRegistryBridge::class);

        $this->expectException(\RuntimeException::class);
        $bridge->isTemporarySession('missing');
    }
}

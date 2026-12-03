<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller;

use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\CodingAgent\Tests\Extension\Support\ThrowingExtension;
use Ineersa\CodingAgent\Tests\Runtime\Controller\E2E\ControllerReplayE2eTestCase;
use Ineersa\CodingAgent\Tests\Support\ExtensionUpdateFixture;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * Only real processes show which locks a running session keeps and which
 * descriptors its consumers inherit from the controller.
 */
#[Group('controller-replay')]
final class HeadlessControllerExtensionUpdateProcessTest extends ControllerReplayE2eTestCase
{
    private ExtensionUpdateFixture $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = new ExtensionUpdateFixture();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->fixture->close();
    }

    public function testUpdateInstallsWhileAnotherSessionIsRunning(): void
    {
        $this->fixture->seed();
        $this->fixture->writePackage('project', '1.1.0');
        symlink($this->fixture->root('project'), $this->tempDir.'/.hatfield/extensions');

        $this->spawnController();
        $this->waitForEvent('runtime.ready', $this->controllerReadyTimeout());
        $this->waitUntilEveryProcessLoadedExtensions();

        // The mock clock turns any wait for a held lock into an immediate timeout.
        $updates = $this->fixture->service(
            ...AttributeSerializerValidatorTestFactory::create(),
            locks: new LockFactory(new FlockStore($this->tempDir.'/.hatfield/tmp/extension-update-locks')),
            clock: new MockClock(),
        );
        try {
            $updates->apply($updates->prepare($this->fixture->project()));
        } finally {
            $updates->cleanup();
        }

        $this->assertSame('1.1.0', $this->fixture->loadedVersion());
        $this->assertTrue($this->isRunning(), 'The other session must still be running.');
    }

    protected function tempDirPrefix(): string
    {
        return 'extension-installation-locks';
    }

    protected function extraSettingsYaml(): string
    {
        return "extensions:\n    enabled:\n        - ".ThrowingExtension::class."\n";
    }

    protected function replayExtraEnv(): array
    {
        // Develop mode retains the local variables of caught exceptions, so
        // releasing through destructors alone would keep the locks.
        return ['XDEBUG_MODE' => 'develop'];
    }

    /** Each process logs the fixture's failure after its loading operation ended. */
    private function waitUntilEveryProcessLoadedExtensions(): void
    {
        $deadline = microtime(true) + 10;
        do {
            $loaded = [];
            // Logs rotate daily, so a run may span two files.
            $lines = array_merge(...array_map(file(...), glob($this->tempDir.'/.hatfield/logs/agent-*.log')));
            foreach ($lines as $line) {
                $record = json_decode($line, true);
                if ('Extension startup diagnostics' === ($record['message'] ?? null)) {
                    $loaded[] = $record['extra']['pid'];
                }
            }
            $root = $this->controllerRootPid();
            $consumers = array_filter(
                $this->discoverControllerProcessTreePids($root),
                static fn (int $pid): bool => str_contains((string) @file_get_contents("/proc/{$pid}/cmdline"), 'messenger:consume'),
            );
            $pending = array_diff($consumers, $loaded);
            if ([] !== $consumers && [] === $pending) {
                return;
            }
            $this->assertTrue($this->isRunning(), 'Controller exited before its consumers loaded extensions.');
            usleep(50_000);
        } while (microtime(true) < $deadline);

        $this->fail('Consumers did not finish loading extensions: '.implode(', ', $pending));
    }
}

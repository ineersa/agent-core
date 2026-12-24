<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller;

use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\CodingAgent\Tests\Extension\Support\ThrowingExtension;
use Ineersa\CodingAgent\Tests\Runtime\Controller\E2E\ControllerReplayE2eTestCase;
use Ineersa\CodingAgent\Tests\Support\ExtensionUpdateFixture;
use PHPUnit\Framework\Attributes\Group;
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

    /** @var resource */
    private $loading;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = new ExtensionUpdateFixture();
        $this->assertTrue(posix_mkfifo($this->tempDir.'/loading.fifo', 0600));
        // Held for reading and writing, so that no process blocks on opening it.
        $loading = fopen($this->tempDir.'/loading.fifo', 'r+b');
        $this->assertIsResource($loading);
        $this->loading = $loading;
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        fclose($this->loading);
        $this->fixture->close();
    }

    public function testUpdateInstallsWhileAnotherSessionIsRunning(): void
    {
        $this->fixture->seed();
        $this->fixture->writePackage('project', '1.1.0');
        symlink($this->fixture->root('project'), $this->tempDir.'/.hatfield/extensions');

        $this->spawnController();
        $this->waitForEvent('runtime.ready', $this->controllerReadyTimeout());
        $this->waitUntilEveryConsumerLoadsExtensions();

        // The update waits for the loads in progress. A lock a process keeps after its load makes it time out.
        $updates = $this->fixture->service(
            ...AttributeSerializerValidatorTestFactory::create(),
            locks: new LockFactory(new FlockStore($this->tempDir.'/.hatfield/tmp/extension-update-locks')),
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
        return ['XDEBUG_MODE' => 'develop', ThrowingExtension::LOADING_FIFO => $this->tempDir.'/loading.fifo'];
    }

    /** Each process reports its PID from within its loading operation, which holds the lock. */
    private function waitUntilEveryConsumerLoadsExtensions(): void
    {
        $pending = array_filter(
            $this->discoverControllerProcessTreePids($this->controllerRootPid()),
            static fn (int $pid): bool => str_contains((string) @file_get_contents("/proc/{$pid}/cmdline"), 'messenger:consume'),
        );
        $this->assertNotSame([], $pending);
        while ([] !== $pending) {
            $read = [$this->loading];
            $write = $except = null;
            $this->assertSame(1, stream_select($read, $write, $except, 10), 'Consumers did not load extensions: '.implode(', ', $pending));
            $pending = array_diff($pending, [(int) fgets($this->loading)]);
        }
    }
}

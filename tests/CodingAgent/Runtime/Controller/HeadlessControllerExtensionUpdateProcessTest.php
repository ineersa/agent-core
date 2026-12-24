<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller;

use Amp\ByteStream\BufferedReader;
use Amp\ByteStream\ReadableResourceStream;
use Amp\CancelledException;
use Amp\TimeoutCancellation;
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

    /** @var resource */
    private $loaded;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = new ExtensionUpdateFixture();
        $this->assertTrue(posix_mkfifo($this->tempDir.'/loaded.fifo', 0600));
        // Held for reading and writing, so that no process blocks on opening it.
        $loaded = fopen($this->tempDir.'/loaded.fifo', 'r+b');
        $this->assertIsResource($loaded);
        $this->loaded = $loaded;
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        fclose($this->loaded);
        $this->fixture->close();
    }

    public function testUpdateInstallsWhileAnotherSessionIsRunning(): void
    {
        $this->fixture->seed();
        $this->fixture->writePackage('project', '1.1.0');
        symlink($this->fixture->root('project'), $this->tempDir.'/.hatfield/extensions');

        $this->spawnController();
        $this->waitForEvent('runtime.ready', $this->controllerReadyTimeout());
        $this->waitUntilEveryConsumerLoadedExtensions();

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
        return ['XDEBUG_MODE' => 'develop', ThrowingExtension::LOADED_FIFO => $this->tempDir.'/loaded.fifo'];
    }

    /** Each process reports its PID after its loading operation ended. */
    private function waitUntilEveryConsumerLoadedExtensions(): void
    {
        $pending = array_filter(
            $this->discoverControllerProcessTreePids($this->controllerRootPid()),
            static fn (int $pid): bool => str_contains((string) @file_get_contents("/proc/{$pid}/cmdline"), 'messenger:consume'),
        );
        $this->assertNotSame([], $pending);
        $reports = new BufferedReader(new ReadableResourceStream($this->loaded));
        $budget = new TimeoutCancellation(10);
        try {
            while ([] !== $pending) {
                $pending = array_diff($pending, [(int) $reports->readUntil("\n", $budget)]);
            }
        } catch (CancelledException $exception) {
            $this->fail('Consumers did not finish loading extensions: '.implode(', ', $pending).'. '.$exception->getMessage());
        }
    }
}

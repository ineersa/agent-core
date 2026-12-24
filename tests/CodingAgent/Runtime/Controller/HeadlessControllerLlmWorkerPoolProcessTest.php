<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller;

use Ineersa\CodingAgent\Tests\Runtime\Controller\E2E\ControllerReplayE2eTestCase;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Topology-only proof: HeadlessController starts one llm Fiber consumer
 * (hatfield:messenger:consume-llm, key llm#0).
 *
 * No LLM fixture / start_run / message claiming. Concurrent admission is proven
 * by FiberMessageExecutionStrategy / real-handler probes; this case only asserts
 * controller launch topology.
 *
 * Reuses ControllerE2eTestCase process spawn + process-tree teardown
 * (SIGTERM → short grace → SIGKILL). Never signals root-owned processes.
 *
 * @group controller-replay
 */
#[Group('controller-replay')]
final class HeadlessControllerLlmWorkerPoolProcessTest extends ControllerReplayE2eTestCase
{
    protected function tearDown(): void
    {
        $this->stopProcess();
        if (isset($this->tempDir) && '' !== $this->tempDir) {
            TestDirectoryIsolation::removeDirectory($this->tempDir);
        }
        $this->tempDir = '';
        // Skip parent tearDown (would double-stop and re-delete).
        TestCase::tearDown();
    }

    public function testControllerProcessStartsSingleLlmFiberConsumer(): void
    {
        $this->spawnController();
        $this->waitForEvent('runtime.ready', $this->controllerReadyTimeout());

        $rootPid = $this->controllerRootPid();
        $this->assertGreaterThan(0, $rootPid, 'Controller root PID must be known after runtime.ready');

        // The controller records each launch before it reports runtime.ready. The command it launches is
        // proven by ConsumerSupervisorTest.
        $logPath = $this->tempDir.'/.hatfield/logs/agent-'.date('Y-m-d').'.log';
        $this->assertFileExists($logPath, 'Controller agent log must exist for launch-key proof');
        $launches = array_values(array_filter(
            array_map(static fn (string $line): mixed => json_decode($line, true), file($logPath)),
            static fn (mixed $record): bool => 'Launched messenger consumer' === ($record['message'] ?? null) && 'llm' === $record['context']['transport'],
        ));
        $this->assertSame(['llm#0'], array_column(array_column($launches, 'context'), 'key'));
        $this->assertContains($launches[0]['context']['pid'], $this->discoverControllerProcessTreePids($rootPid));
    }

    protected function tempDirPrefix(): string
    {
        return 'controller-llm-pool';
    }

    /**
     * Topology test does not use replay fixtures (no LLM I/O).
     *
     * @return list<array<string, mixed>>
     */
    protected function extraSettingsYaml(): string
    {
        // Keep tool pool tiny so this topology case only asserts the llm consumer.
        return <<<'YAML'
logging:
    # This test reads launch records. Do not inherit the product log threshold.
    level: info
YAML;
    }

    protected function controllerExtraArgs(): array
    {
        return [];
    }
}

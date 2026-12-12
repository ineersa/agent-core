<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\CodingAgent\Config\BackgroundProcessConfig;
use Ineersa\CodingAgent\Config\OutputCapConfig;
use Ineersa\CodingAgent\Entity\BackgroundProcessStatusEnum;
use Ineersa\CodingAgent\Tests\Support\BackgroundProcessFixture;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\Support\TestProcessRuntime;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tests\Tool\Support\NativeToolSchemaProbe;
use Ineersa\CodingAgent\Tool\Arguments\BgStatusArgumentsDTO;
use Ineersa\CodingAgent\Tool\BackgroundProcess\DTO\BashProcessRecordDTO;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessLifecycle;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore;
use Ineersa\CodingAgent\Tool\BackgroundProcessManager;
use Ineersa\CodingAgent\Tool\BgStatusTool;
use Ineersa\CodingAgent\Tool\OutputCap;
use Ineersa\CodingAgent\Tool\RawAwareToolCallArgumentResolver;
use Ineersa\CodingAgent\Tool\RegistryBackedToolbox;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\CodingAgent\Tool\ToolRuntime;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\Event\ToolCallArgumentsResolved;
use Symfony\AI\Agent\Toolbox\EventListener\ValidateToolCallArgumentsListener;
use Symfony\AI\Agent\Toolbox\FaultTolerantToolbox;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolver;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * @covers \Ineersa\CodingAgent\Tool\BgStatusTool
 * @covers \Ineersa\CodingAgent\Tool\BackgroundProcessManager
 * @covers \Ineersa\CodingAgent\Config\BackgroundProcessConfig
 * @covers \Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore
 * @covers \Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessLifecycle
 *
 * @requires extension pdo_sqlite
 * @requires OS Linux
 *
 * DB is provided by the Symfony test container (IsolatedKernelTestCase).
 * ProcessStore and BackgroundProcessRepository come from the container.
 * Only BackgroundProcessConfig / ProcessLifecycle / BackgroundProcessManager
 * are constructed with test-specific temp dirs — no manual EntityManager setup.
 */
final class BgStatusToolTest extends IsolatedKernelTestCase
{
    private const string TEST_SESSION = 'test-session-001';

    private BackgroundProcessManager $manager;
    private BackgroundProcessConfig $config;
    private StackToolExecutionContextAccessor $contextAccessor;
    private BgStatusTool $tool;
    private string $tmpDir;

    /** @var list<resource> */
    private array $acceptanceReleases = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpDir = TestDirectoryIsolation::createOsTempDir('hatfield_bgtool_test', 0o750);

        $this->config = new BackgroundProcessConfig(
            storageDir: $this->tmpDir,
            stopGraceSeconds: 1,
            logTailChars: 5000,
        );

        // ProcessStore comes from the container (real Doctrine schema, no manual ORM).
        $store = static::getContainer()->get(ProcessStore::class);
        $lifecycle = new ProcessLifecycle($this->config, new NullLogger(), new LockFactory(new FlockStore()), TestProcessRuntime::source());
        $this->manager = new BackgroundProcessManager($store, $lifecycle, $this->config, new NullLogger());
        $this->contextAccessor = new StackToolExecutionContextAccessor();
        $this->tool = new BgStatusTool(
            $this->manager,
            $this->config,
            $this->contextAccessor,
        );
    }

    protected function tearDown(): void
    {
        foreach ([self::TEST_SESSION, 'session-A', 'session-B'] as $runId) {
            foreach (self::getContainer()->get(ProcessStore::class)->sessionSnapshots($runId) as $record) {
                $this->manager->stopByRecordId($record->id, $runId);
                $this->manager->cleanupFinishedRecord($record->id, $runId);
            }
        }
        $this->manager->shutdownCleanup();

        foreach ($this->acceptanceReleases as $release) {
            fclose($release);
        }
        $this->acceptanceReleases = [];

        TestDirectoryIsolation::removeDirectory($this->tmpDir);

        parent::tearDown();
    }

    /* ── list action ── */

    public function testListReturnsProcesses(): void
    {
        $this->withContext(self::TEST_SESSION, function (): void {
            $this->startAcceptedProcess('echo "bg process"');
        });

        $result = $this->withContext(self::TEST_SESSION, fn (): array => ($this->tool)(new BgStatusArgumentsDTO(action: 'list')));

        $data = $result;
        $this->assertIsArray($data);
        $this->assertArrayHasKey('processes', $data);
        $this->assertCount(1, $data['processes']);
        $this->assertLessThanOrEqual(120, mb_strlen($data['processes'][0]['command'], 'UTF-8'));
        $this->assertArrayHasKey('pid', $data['processes'][0]);
        $this->assertArrayNotHasKey('log_path', $data['processes'][0]);
        $this->assertArrayNotHasKey('pgid', $data['processes'][0]);
        $this->assertArrayHasKey('hint', $data);
    }

    public function testListExcludesPrivateForegroundSupervision(): void
    {
        $private = $this->manager->start('echo "private"', self::TEST_SESSION);
        $accepted = $this->startAcceptedProcess('echo "accepted"', toolCallId: 'accepted-call');

        $result = $this->withContext(self::TEST_SESSION, fn (): array => ($this->tool)(new BgStatusArgumentsDTO(action: 'list')));
        $data = $result;

        $this->assertCount(1, $data['processes']);
        $this->assertSame($accepted->pid, $data['processes'][0]['pid']);
        $this->assertNotSame($private->pid, $data['processes'][0]['pid']);
    }

    public function testARowTheRemovedCodeModeLeftIsNoBgStatusEntry(): void
    {
        // The removed code-mode runtime marked its rows with code_mode_id. No process is started here.
        $id = self::getContainer()->get(ProcessStore::class)->insertRecord([
            'session_id' => self::TEST_SESSION, 'command' => 'code_mode',
            'log_path' => $this->tmpDir.'/script.log', 'status_path' => $this->tmpDir.'/script.status',
        ]);
        self::getContainer()->get(Connection::class)->update('background_process', ['code_mode_id' => 'invocation'], ['id' => $id]);

        $listed = $this->withContext(self::TEST_SESSION, fn (): array => ($this->tool)(new BgStatusArgumentsDTO(action: 'list')));
        $this->assertSame([], $listed['processes']);
    }

    public function testListEmpty(): void
    {
        $result = $this->withContext(self::TEST_SESSION, fn (): array => ($this->tool)(new BgStatusArgumentsDTO(action: 'list')));

        $data = $result;
        $this->assertIsArray($data);
        $this->assertArrayHasKey('processes', $data);
        $this->assertEmpty($data['processes']);
        $this->assertArrayHasKey('hint', $data);
    }

    public function testCompactPreviewAndVerboseOriginalsStayBoundedForSevenJobs(): void
    {
        $store = self::getContainer()->get(ProcessStore::class);
        $connection = self::getContainer()->get(Connection::class);
        $commands = [
            'echo short',
            str_repeat('界', 120),
            str_repeat('界', 121),
            "echo first\nsecret heredoc body",
            "echo CRLF\r\nhidden",
            "echo CR\rhidden",
            "cat <<'SCRIPT'\n".str_repeat('long script body ', 1000)."\nSCRIPT",
        ];
        $ids = [];
        foreach ($commands as $index => $command) {
            $id = $store->insertRecord([
                'session_id' => self::TEST_SESSION, 'pid' => 200000 + $index, 'pgid' => 300000 + $index,
                'command' => $command, 'log_path' => $this->tmpDir.'/'.$index.'.log',
                'status_path' => $this->tmpDir.'/'.$index.'.status', 'started_at' => new \DateTimeImmutable('2026-12-12T12:00:00Z'),
            ]);
            $connection->update('background_process', ['backgrounded_at' => '2026-12-12 12:00:00'], ['id' => $id]);
            $store->applyFinishedByRecord($id, self::TEST_SESSION, 6 === $index ? null : (0 === $index ? 0 : 7), 6 === $index ? BackgroundProcessStatusEnum::FinishedUnclean : BackgroundProcessStatusEnum::Finished, false, new \DateTimeImmutable('2026-12-12T12:00:01Z'));
            $ids[] = $id;
        }
        $compact = $this->withContext(self::TEST_SESSION, fn (): array => ($this->tool)(new BgStatusArgumentsDTO(action: 'list')));
        $verbose = $this->withContext(self::TEST_SESSION, fn (): array => ($this->tool)(new BgStatusArgumentsDTO(action: 'list', verbose: true)));
        $this->assertCount(7, $compact['processes']);
        $previews = ['echo short', str_repeat('界', 120), str_repeat('界', 119).'…', 'echo first…', 'echo CRLF…', 'echo CR…', "cat <<'SCRIPT'…"];
        foreach ($compact['processes'] as $row) {
            $index = $row['pid'] - 200000;
            $this->assertSame($previews[$index], $row['command']);
            $this->assertLessThanOrEqual(120, mb_strlen($row['command'], 'UTF-8'));
            $this->assertSame(6 === $index ? 'finished (unclean)' : 'finished', $row['status']);
            $this->assertSame(6 === $index ? null : (0 === $index ? 0 : 7), $row['exit_code']);
            $this->assertSame('2026-12-12T12:00:00+00:00', $row['started_at']);
            $this->assertSame(['pid', 'status', 'exit_code', 'started_at', 'command'], array_keys($row));
        }
        foreach ($verbose['processes'] as $row) {
            $index = $row['pid'] - 200000;
            $this->assertSame($commands[$index], $row['command']);
            $this->assertSame(300000 + $index, $row['pgid']);
            $this->assertSame($this->tmpDir.'/'.$index.'.log', $row['log_path']);
        }
        // Compare the same seven retained jobs after every command becomes a long script.
        foreach ($ids as $index => $id) {
            $connection->update('background_process', ['command' => $commands[$index]."\n".str_repeat('long script body ', 1000)], ['id' => $id]);
        }
        $compact = $this->withContext(self::TEST_SESSION, fn (): array => ($this->tool)(new BgStatusArgumentsDTO(action: 'list')));
        $verbose = $this->withContext(self::TEST_SESSION, fn (): array => ($this->tool)(new BgStatusArgumentsDTO(action: 'list', verbose: true)));
        $compactBytes = \strlen(json_encode($compact, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
        $verboseBytes = \strlen(json_encode($verbose, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
        $this->assertLessThan(3000, $compactBytes);
        $this->assertGreaterThan($compactBytes * 5, $verboseBytes);
        foreach ($ids as $index => $id) {
            $connection->update('background_process', ['command' => $commands[$index]."\n".str_repeat('more body ', 10000)], ['id' => $id]);
        }
        $grown = $this->withContext(self::TEST_SESSION, fn (): array => ($this->tool)(new BgStatusArgumentsDTO(action: 'list')));
        $this->assertSame($compact, $grown);
    }

    public function testListDistinguishesStoppingFromStopped(): void
    {
        $fifo = $this->tmpDir.'/release';
        $this->assertTrue(posix_mkfifo($fifo, 0600));
        $release = fopen($fifo, 'r+b');
        $this->assertIsResource($release);
        try {
            $process = $this->startAcceptedProcess('IFS= read -r release < '.escapeshellarg($fifo), toolCallId: 'fifo-call');
            $store = self::getContainer()->get(ProcessStore::class);
            $entity = BackgroundProcessFixture::record(self::getContainer(), $process->id);
            $this->assertNotNull($entity);
            $running = $this->withContext(self::TEST_SESSION, fn (): array => ($this->tool)(new BgStatusArgumentsDTO(action: 'list')));
            $this->assertSame('running', $running['processes'][0]['status']);
            $this->assertNull($running['processes'][0]['exit_code']);
            $entity->status = BackgroundProcessStatusEnum::Stopped;
            self::getContainer()->get(EntityManagerInterface::class)->flush();

            $data = $this->withContext(self::TEST_SESSION, fn (): array => ($this->tool)(new BgStatusArgumentsDTO(action: 'list')));
            $this->assertSame('stopping', $data['processes'][0]['status']);
            $this->assertNull($entity->finishedAt);
            $this->assertSame(8, fwrite($release, "release\n"));
            $this->waitUntilFinished($process->pid);

            $data = $this->withContext(self::TEST_SESSION, fn (): array => ($this->tool)(new BgStatusArgumentsDTO(action: 'list')));
            $this->assertSame('stopped', $data['processes'][0]['status']);
            $this->assertSame(0, $data['processes'][0]['exit_code']);
            $this->assertNotNull($store->snapshot($process->id)?->finishedAt);
        } finally {
            fclose($release);
        }
    }

    /* ── log action ── */

    public function testLogReturnsContent(): void
    {
        $started = $this->withContext(self::TEST_SESSION, fn () => $this->startAcceptedProcess('echo "hello from bg"', toolCallId: 'log-call'));

        $this->waitUntilLogContains($started->logPath, 'hello from bg');

        $result = $this->withContext(self::TEST_SESSION, fn (): string => ($this->tool)(new BgStatusArgumentsDTO(action: 'log', pid: $started->pid)));

        $this->assertStringContainsString('hello from bg', $result);
        $this->assertStringContainsString('BEGIN LOG', $result);
    }

    public function testLogThrowsOnMissingPid(): void
    {
        // pid is conditionally required by BgStatusArgumentsDTO When constraints;
        // validation rejects before the handler runs.
        $result = $this->validationToolbox()->execute(new ToolCall('call-bg', 'bg_status', ['action' => 'log']));

        $message = (string) $result->getResult();
        $this->assertStringContainsString('The "pid" argument is required and must be a positive integer for the log action.', $message);
    }

    public function testLogThrowsOnUnknownPid(): void
    {
        $this->withContext(self::TEST_SESSION, fn () => $this->manager->start('echo "test"', self::TEST_SESSION));

        // Unknown pid is an execution failure (process lookup), not an input
        // validation error — the handler must still run and fail deterministically.
        $this->expectException(\Throwable::class);
        $this->withContext(self::TEST_SESSION, fn (): string => ($this->tool)(new BgStatusArgumentsDTO(action: 'log', pid: 999999)));
    }

    /* ── stop action ── */

    public function testStopAction(): void
    {
        $started = $this->withContext(self::TEST_SESSION, fn () => $this->startAcceptedProcess('sleep 30', toolCallId: 'stop-call'));
        // start() persists the row and returns a live PID; stop needs no fixed delay.

        $result = $this->withContext(self::TEST_SESSION, fn (): string => ($this->tool)(new BgStatusArgumentsDTO(action: 'stop', pid: $started->pid)));

        $this->assertStringContainsString('PID '.$started->pid, $result);
        $this->assertStringContainsString('stopped', $result);
    }

    public function testStopAlreadyFinished(): void
    {
        $started = $this->withContext(self::TEST_SESSION, fn () => $this->startAcceptedProcess('echo "quick"', toolCallId: 'finished-call'));
        $this->waitUntilFinished($started->pid);

        $result = $this->withContext(self::TEST_SESSION, fn (): string => ($this->tool)(new BgStatusArgumentsDTO(action: 'stop', pid: $started->pid)));

        $this->assertStringContainsString('already finished', $result);
    }

    /* ── definition() ── */

    public function testDefinitionReturnsToolDefinition(): void
    {
        $definition = $this->tool->definition();
        $this->assertSame('bg_status', $definition->name);
        $this->assertSame(ToolExecutionMode::Parallel, $definition->executionMode);
        // Typed DTO tool: schema is generated natively from BgStatusArgumentsDTO
        // (parametersJsonSchema === null routes through the native factory).
        $this->assertNull($definition->parametersJsonSchema);

        $schema = NativeToolSchemaProbe::for($this->tool);
        $this->assertSame('boolean', $schema['properties']['verbose']['type']);
        $this->assertNotContains('verbose', $schema['required']);
        $pid = $schema['properties']['pid'];
        // Assert\Range(min: 1) maps to modern minimum: 1 (provider-compatible).
        $this->assertSame(1, $pid['minimum']);
        $this->assertArrayNotHasKey('exclusiveMinimum', $pid);
    }

    /* ── Invalid action ── */

    public function testInvalidActionThrowsException(): void
    {
        // action is Choice-constrained on the DTO; validation rejects before
        // the handler runs.
        $result = $this->validationToolbox()->execute(new ToolCall('call-bg', 'bg_status', ['action' => 'invalid']));

        $message = (string) $result->getResult();
        $this->assertStringContainsString('Invalid action ""invalid"". Use one of: list, log, stop.', $message);
    }

    /* ── Session scoping ── */

    public function testListScopedBySession(): void
    {
        $a = $this->withContext('session-A', fn () => $this->startAcceptedProcess('echo "A-for-test-B"', 'session-A', 'a-call'));
        $b = $this->withContext('session-B', fn () => $this->startAcceptedProcess('echo "B-for-test-A"', 'session-B', 'b-call'));

        $resultA = $this->withContext('session-A', fn (): array => ($this->tool)(new BgStatusArgumentsDTO(action: 'list', verbose: true)));
        $resultB = $this->withContext('session-B', fn (): array => ($this->tool)(new BgStatusArgumentsDTO(action: 'list', verbose: true)));

        $dataA = $resultA;
        $dataB = $resultB;

        $commandsA = implode("\n", array_column($dataA['processes'], 'command'));
        $commandsB = implode("\n", array_column($dataB['processes'], 'command'));

        $this->assertStringContainsString('echo "A-for-test-B"', $commandsA);
        $this->assertStringNotContainsString('echo "B-for-test-A"', $commandsA);
        $this->assertStringContainsString('echo "B-for-test-A"', $commandsB);
        $this->assertStringNotContainsString('echo "A-for-test-B"', $commandsB);
    }

    /* ── log cap regression ── */

    public function testLogCapCapsLargeOutput(): void
    {
        // Output capping is now handled centrally by OutputCapToolResultProcessor.
        // This test verifies BgStatusTool returns raw output without embedding
        // any cap notice in the result string.
        $lowCapCfg = new OutputCapConfig(
            storageDir: $this->tmpDir.'/output-cap-low',
            defaultCap: 200,
            docCap: 200,
        );
        $lowCap = $this->outputCap($lowCapCfg);
        $lowCapTool = new BgStatusTool(
            $this->manager,
            $this->config,
            $this->contextAccessor,
        );

        $sentinel = 'CAP_SHOULD_HIDE_'.bin2hex(random_bytes(8));

        // Generate output that exceeds the cap. The sentinel must appear
        // after the cap threshold.
        $padding = str_repeat('x', 170);
        $command = 'printf \''.$padding.'\n'.$sentinel.'\n\'';

        $started = $this->withContext(self::TEST_SESSION, fn () => $this->startAcceptedProcess($command, toolCallId: 'cap-call'));
        $this->waitUntilLogContains($started->logPath, $sentinel);

        $result = $this->withContext(self::TEST_SESSION, static fn (): string => $lowCapTool(new BgStatusArgumentsDTO(action: 'log', pid: $started->pid)));

        // Tool returns raw output; capping is centralized.
        $this->assertStringNotContainsString('Output capped', $result);
        $this->assertStringContainsString($sentinel, $result, 'Large log must not be silently dropped by the tool');
    }

    /* ── Error: missing action ── */

    public function testMissingActionBecomesActionableFaultTolerantResult(): void
    {
        $result = $this->validationToolbox()->execute(new ToolCall('call-bg', 'bg_status', []));
        $this->assertStringContainsString('action', (string) $result->getResult());
    }

    /**
     * Production-shaped execution path for invalid-argument tests (registry →
     * native resolver → ValidateToolCallArgumentsListener → FaultTolerantToolbox).
     * BgStatusArgumentsDTO uses only built-in constraints, so the default
     * listener validator applies.
     */
    private function validationToolbox(): FaultTolerantToolbox
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ToolCallArgumentsResolved::class, new ValidateToolCallArgumentsListener());

        $registry = new ToolRegistry();
        $registry->registerTool(
            name: 'bg_status',
            description: 'bg_status',
            handler: $this->tool,
            promptLine: 'bg_status',
        );

        return new FaultTolerantToolbox(new RegistryBackedToolbox(
            registry: $registry,
            argumentResolver: new RawAwareToolCallArgumentResolver(new ToolCallArgumentResolver()),
            schemaFactory: NativeToolSchemaProbe::schemaFactory(),
            eventDispatcher: $dispatcher,
        ));
    }

    /* ── Helpers ── */

    private function waitUntilLogContains(string $logPath, string $needle, float $timeoutSeconds = 2.0): void
    {
        $deadline = microtime(true) + $timeoutSeconds;
        while (microtime(true) < $deadline) {
            if (is_file($logPath)) {
                $content = (string) @file_get_contents($logPath);
                if (str_contains($content, $needle)) {
                    return;
                }
            }
            usleep(10_000);
        }

        $this->fail(\sprintf('Timed out waiting for log %s to contain %s', $logPath, $needle));
    }

    private function waitUntilFinished(int $pid, float $timeoutSeconds = 2.0): void
    {
        $deadline = microtime(true) + $timeoutSeconds;
        while (microtime(true) < $deadline) {
            foreach ($this->manager->list(self::TEST_SESSION) as $entity) {
                if ($entity->pid === $pid && null !== $entity->finishedAt) {
                    return;
                }
            }
            usleep(10_000);
        }

        $this->fail(\sprintf('Timed out waiting for pid %d to finish', $pid));
    }

    private function startAcceptedProcess(string $command, string $sessionId = self::TEST_SESSION, ?string $toolCallId = null): BashProcessRecordDTO
    {
        $toolCallId ??= 'call-'.bin2hex(random_bytes(4));

        $fifo = $this->tmpDir.'/accept-'.bin2hex(random_bytes(8));
        $this->assertSame($this->tmpDir, realpath(\dirname($fifo)));
        $this->assertFalse(is_link($this->tmpDir));
        $this->assertTrue(posix_mkfifo($fifo, 0600));
        $release = fopen($fifo, 'r+b');
        $this->assertIsResource($release);
        // Keep the parent's read/write handle until teardown: the release can
        // be buffered even before the child opens the FIFO. The child cannot
        // finish between candidate resolution and acceptance.
        $this->acceptanceReleases[] = $release;
        $started = $this->manager->start(
            'IFS= read -r accepted < '.escapeshellarg($fifo).' && '.$command,
            $sessionId,
            $toolCallId,
        );

        $started = $this->manager->findByStatusPath($started->statusPath, $sessionId);
        $this->assertNotNull($started);
        $candidate = $this->manager->resolveBackgroundAcceptance($started->statusPath, $sessionId);
        $this->assertNotNull($candidate);
        $this->assertTrue($this->manager->acceptResolvedBackground($candidate));
        $this->assertSame(8, fwrite($release, "release\n"));

        return $started;
    }

    private function withContext(string $sessionId, callable $callback): mixed
    {
        $cancellationToken = new NullCancellationToken();
        $toolContext = new ToolContext(
            runId: $sessionId,
            turnNo: 0,
            toolCallId: 'test',
            toolName: 'bg_status_test',
            cancellationToken: $cancellationToken,
            timeoutSeconds: 30,
        );

        return $this->contextAccessor->with($toolContext, $callback);
    }

    private function outputCap(OutputCapConfig $config): OutputCap
    {
        return new OutputCap($config, new LockFactory(new FlockStore($this->tmpDir)), new NullLogger(), new ToolRuntime(new StackToolExecutionContextAccessor()));
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Application\Handler\ToolCallResultFactory;
use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Handler\ToolExecutor;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Tool\Exception\MalformedToolResultException;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\AgentMessageConverter;
use Ineersa\AgentCore\Tests\Support\Builder\ToolCallBuilder;
use Ineersa\AgentCore\Tests\Support\PlatformCollaborators;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestToolBatchCoordination;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Application\Message\DTO\DeliverBackgroundCompletionDTO;
use Ineersa\CodingAgent\Config\BackgroundProcessConfig;
use Ineersa\CodingAgent\Config\BashToolConfig;
use Ineersa\CodingAgent\Config\OutputCapConfig;
use Ineersa\CodingAgent\Entity\BackgroundCompletionReceiptRepository;
use Ineersa\CodingAgent\Entity\BackgroundProcess;
use Ineersa\CodingAgent\Entity\BackgroundProcessRepository;
use Ineersa\CodingAgent\Entity\BackgroundProcessStatusEnum;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Runtime\Controller\BackgroundProcessCompletionPoller;
use Ineersa\CodingAgent\Runtime\Controller\BackgroundProcessControllerSessionLifecycleListener;
use Ineersa\CodingAgent\Runtime\Controller\RuntimeEventEmitter;
use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Runtime\Projection\SubagentProgressDisplayFormatter;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\ToolProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Session\Event\ControllerSessionShutdownEvent;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionScratchDirectory;
use Ineersa\CodingAgent\Tests\Support\BackgroundProcessFixture;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\Support\TestProcessRuntime;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tests\Tool\Support\NativeToolSchemaProbe;
use Ineersa\CodingAgent\Tool\Arguments\BashArgumentsDTO;
use Ineersa\CodingAgent\Tool\Arguments\BgStatusArgumentsDTO;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessLifecycle;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore;
use Ineersa\CodingAgent\Tool\BackgroundProcessManager;
use Ineersa\CodingAgent\Tool\BashTool;
use Ineersa\CodingAgent\Tool\BgStatusTool;
use Ineersa\CodingAgent\Tool\Cli\HatfieldCliCommand;
use Ineersa\CodingAgent\Tool\NestedToolExecutor;
use Ineersa\CodingAgent\Tool\OutputCap;
use Ineersa\CodingAgent\Tool\OutputCapToolResultProcessor;
use Ineersa\CodingAgent\Tool\RawAwareToolCallArgumentResolver;
use Ineersa\CodingAgent\Tool\RegistryBackedToolbox;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\CodingAgent\Tool\ToolRuntime;
use Ineersa\CodingAgent\Tool\Validation\BashTimeout\BashTimeoutMaxValidator;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Transcript\TranscriptDisplayState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\Event\ToolCallArgumentsResolved;
use Symfony\AI\Agent\Toolbox\EventListener\ValidateToolCallArgumentsListener;
use Symfony\AI\Agent\Toolbox\FaultTolerantToolbox;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolver;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\ValidatorBuilder;

/**
 * @covers \Ineersa\CodingAgent\Tool\BashTool
 * @covers \Ineersa\CodingAgent\Tool\BackgroundProcessManager
 * @covers \Ineersa\CodingAgent\Config\BashToolConfig
 * @covers \Ineersa\CodingAgent\Config\BackgroundProcessConfig
 *
 * @requires extension pdo_sqlite
 * @requires OS Linux
 *
 * Sleep budget: tests use short-lived commands and minimal polling.
 * Backgrounded processes have at most ~100ms teardown overhead.
 *
 * ProcessStore comes from the Symfony test container (via IsolatedKernelTestCase).
 * BackgroundProcessConfig / ProcessLifecycle / BackgroundProcessManager are
 * constructed with test-specific temp dirs for process I/O files.
 */
final class BashToolTest extends IsolatedKernelTestCase
{
    private const string SCRIPT_CALL_ID = 'code-mode-script-call';

    private const string COMPOSER_MARKER = 'COMPOSER_MARKER_PID_REUSE_REGRESSION';
    private const string DATETIME_MARKER = 'DATETIME_MARKER_PID_REUSE_REGRESSION';

    private BackgroundProcessManager $manager;
    private BackgroundProcessConfig $bgConfig;
    private BashToolConfig $bashConfig;
    private StackToolExecutionContextAccessor $contextAccessor;
    private ToolRuntime $toolRuntime;
    private TestLogger $logger;
    private string $tmpDir;

    private bool $managerCreated = false;

    private string $sessionId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpDir = TestDirectoryIsolation::createOsTempDir('hatfield_bashtool_test');

        $this->bgConfig = new BackgroundProcessConfig(
            storageDir: $this->tmpDir,
            stopGraceSeconds: 1,
            logTailChars: 5000,
        );
        $this->bashConfig = new BashToolConfig(
            defaultTimeoutSeconds: 2,
            pollIntervalMicros: 50_000,
            logTailChars: 20000,
        );

        $this->contextAccessor = new StackToolExecutionContextAccessor();
        $this->toolRuntime = new ToolRuntime($this->contextAccessor);
        $this->logger = new TestLogger();
        $this->sessionId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('BashToolTest');
        self::getContainer()->get(RunOperationalProjectionRepository::class)->replace(new RunState($this->sessionId, RunStatus::Running));
    }

    protected function tearDown(): void
    {
        $this->cleanupProcesses();
        TestDirectoryIsolation::removeDirectory($this->tmpDir);

        parent::tearDown();
    }

    public function testBashToolConfigDefaults(): void
    {
        $config = new BashToolConfig();

        $this->assertSame(30, $config->defaultTimeoutSeconds);
    }

    /* ── Non-zero exit code ── */

    #[DataProvider('commandOutcomes')]
    public function testCommandOutcomeRendersWithMatchingStatus(string $command, string $text, bool $isError): void
    {
        $this->createManager();
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'bash', description: 'bash', handler: $this->makeBashTool(), promptLine: 'bash');
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: new RegistryBackedToolbox($registry, new RawAwareToolCallArgumentResolver(new ToolCallArgumentResolver()), NativeToolSchemaProbe::schemaFactory()),
            contextAccessor: $this->contextAccessor,
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
        );
        $call = ToolCallBuilder::create('bash-exit')
            ->withToolName('bash')
            ->withArguments(['command' => $command])
            ->withRunId($this->sessionId)
            ->withContext(['turn_no' => 1, 'step_id' => 'step-exit'])
            ->build();
        $this->prepareTopLevelBash($this->sessionId, $call->toolCallId, 'step-exit', $command);
        $result = $executor->execute($call);

        $this->assertSame($isError, $result->isError);
        if (str_starts_with($text, 'Command supervision ended without an exit status.')) {
            $this->assertStringStartsWith($text, $result->content[0]['text']);
            $this->assertStringContainsString("\nRetained log: ", $result->content[0]['text']);
            $this->assertStringContainsString("\nPID: ", $result->content[0]['text']);
            $this->assertStringContainsString('Inspect the retained log with read.', $result->content[0]['text']);
        } else {
            // The model text is the plain pre-structured rendering; the TUI renders the outcome map.
            $this->assertCount(1, $result->content);
            $isError ? $this->assertStringStartsWith($text, $result->content[0]['text']) : $this->assertSame($text, $result->content[0]['text']);
            $this->assertSame('completed', $result->structuredContent['state']);
        }
        $records = $this->recordsForSession($this->sessionId);
        $this->assertCount(1, $records, 'The command must execute exactly once');
        $this->assertNotNull($records[0]->finishedAt);

        $message = new ExecuteToolCall($this->sessionId, 1, 'step-exit', 1, 'execute-bash-exit', $call->toolCallId, $call->toolName, $call->arguments, 0);
        $codec = self::getContainer()->get(ToolExecutionEndPayloadCodec::class);
        $events = [
            new RunEvent($this->sessionId, 1, 1, RunEventTypeEnum::ToolExecutionStart->value, [
                'tool_call_id' => $call->toolCallId,
                'tool_name' => $call->toolName,
                'arguments' => $call->arguments,
            ]),
            new RunEvent($this->sessionId, 2, 1, RunEventTypeEnum::ToolExecutionEnd->value,
                $codec->toEventPayload(ToolCallResultFactory::fromExecuteToolCallAndToolResult($message, $result))),
        ];
        $mapper = self::getContainer()->get(RuntimeEventMapper::class);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(new SubagentProgressDisplayFormatter(), self::getContainer()->get('serializer')));
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $palette = new ThemePalette('bash-exit', [
            ThemeColorEnum::ToolOutput->value => '#39ff14',
            ThemeColorEnum::Error->value => '#ff3366',
            ThemeColorEnum::Text->value => '',
        ]);
        $displayState = new TranscriptDisplayState(previewableBlocksExpanded: false, compactGroups: false);
        $harness = new VirtualTuiHarness(
            sessionId: $this->sessionId,
            palette: $palette,
            displayState: $displayState,
        );
        $harness->screen()->setWorkingVisible(false);
        foreach ($events as $event) {
            $runtimeEvent = $mapper->toRuntimeEvent($event);
            $this->assertNotNull($runtimeEvent);
            $projector->accept($runtimeEvent);
            $harness->screen()->setTranscriptBlocks($projector->blocks());
            $harness->render();
        }
        if (str_contains($text, 'preview-tail')) {
            $this->assertStringContainsString('preview-tail', $harness->plainScreenText());
            $this->assertDoesNotMatchRegularExpression('/^[ ]+preview-head$/m', $harness->plainScreenText());
        }
        $displayState->previewableBlocksExpanded = true;
        $harness->screen()->setTranscriptBlocks($projector->blocks());
        $harness->render();
        $plain = $harness->plainScreenText();
        $this->assertStringNotContainsString('state: completed', $plain);
        foreach (array_filter(explode("\n", $text)) as $line) {
            $this->assertStringContainsString($line, $plain);
        }
        $color = $isError ? '255;51;102' : '57;255;20';
        $firstLine = preg_quote(explode("\n", $text)[0], '/');
        $this->assertMatchesRegularExpression('/\x1b\[38;2;'.$color.'m\s*'.$firstLine.'/', $harness->ansiOutput());
    }

    public static function commandOutcomes(): iterable
    {
        yield 'reported exit 1 without output' => ["bash -c 'exit 1'", 'Command failed with exit code 1.', true];
        yield 'exit 42 retains output' => ['echo "before error" && exit 42', "Command failed with exit code 42.\n\nOutput:\nbefore error\n", true];
        yield 'explicit exit still records status' => ['exit 1; :', 'Command failed with exit code 1.', true];
        // Kill only this fixture's owned supervisor before its status-file write.
        yield 'supervisor lost without status' => ['kill -KILL "$PPID"; exit 0', 'Command supervision ended without an exit status.', true];
        yield 'bounded collapsed preview then full expansion' => [
            "printf 'preview-head\\nline-one\\nline-two\\nline-three\\nline-four\\npreview-tail\\n'",
            "preview-head\nline-one\nline-two\nline-three\nline-four\npreview-tail\n", false,
        ];
        yield 'successful diagnostic-looking text' => ["printf 'Command failed with exit code 1.'", 'Command failed with exit code 1.', false];
    }

    public function testNonExistentCommand(): void
    {
        $this->createManager();

        $result = $this->withContext($this->sessionId, fn () => ($this->makeBashTool())(new BashArgumentsDTO(command: 'nonexistent_command_xyz_123')));
        $this->assertTrue($result->isError);
        $this->assertSame(127, $result->structuredContent['exit_code']);
        $this->assertStringContainsString('command not found', $result->structuredContent['output']);
    }

    public function testCommandReceivesTheSessionScratchDirectory(): void
    {
        $this->createManager();
        $scratch = self::getContainer()->get(HatfieldSessionStore::class)->resolveScratchDirectory($this->sessionId);
        try {
            $result = $this->withContext($this->sessionId, fn () => ($this->makeBashTool())(new BashArgumentsDTO(command: 'printf %s "$HATFIELD_SCRATCH_DIR"')));

            $this->assertSame($scratch, $result->structuredContent['output']);
            $this->assertDirectoryExists($scratch);
            // An inherited value is stripped; only the session's own value is set.
            $this->assertContains(SessionScratchDirectory::ENV, RuntimeProcessConfig::SESSION_INTERNAL_ENV);
        } finally {
            (new Filesystem())->remove($scratch);
        }
    }

    /* ── Timeout ── */

    public function testTimeoutReapsProcessGroupDescendants(): void
    {
        $this->createManager();
        $this->bashConfig = new BashToolConfig(
            defaultTimeoutSeconds: 1,
            pollIntervalMicros: 50_000,
            logTailChars: 20000,
        );

        $markerDir = $this->tmpDir.'/reap-marker';
        $this->assertTrue(mkdir($markerDir, 0o777, true) || is_dir($markerDir));
        $aliveMarker = $markerDir.'/alive';
        $command = \sprintf(
            'bash -c %s',
            escapeshellarg(\sprintf(
                'echo partial; touch %1$s; (while [ -f %1$s ]; do sleep 0.05; done) & sleep 10; echo should-not-see',
                escapeshellarg($aliveMarker),
            )),
        );

        try {
            $result = $this->withContext($this->sessionId, function () use ($command) {
                return ($this->makeBashTool())(new BashArgumentsDTO(command: $command));
            });
            $this->fail('Expected native timeout.');
        } catch (ToolCallException $exception) {
            $result = $exception->getMessage();
        }

        $this->assertStringStartsWith("Command timed out after 1 seconds.\n\nPartial output:\n", $result);
        $this->assertStringContainsString('partial', $result);
        $this->assertStringNotContainsString('should-not-see', $result);

        @unlink($aliveMarker);
        $deadline = microtime(true) + 2.0;
        $orphanCount = -1;
        while (microtime(true) < $deadline) {
            $orphanCount = $this->countProcessesHoldingMarker($aliveMarker);
            if (0 === $orphanCount) {
                break;
            }
            usleep(50_000);
        }
        $this->assertSame(0, $orphanCount, 'Timeout must reap the setsid process group, including descendants');
    }

    public function testTimeoutStillReportsTheTimeoutWhenTheStopIsRefused(): void
    {
        $this->createManager();
        $this->bashConfig = new BashToolConfig(defaultTimeoutSeconds: 1, pollIntervalMicros: 50_000, logTailChars: 20000);
        // The command rewrites its wrapper's PID file to a PID above any pid_max,
        // so ownership cannot be confirmed and the stop is refused.
        $foreignPid = '2147483647';
        $command = \sprintf('for f in %s/*.pid; do echo %s > "$f"; done; echo partial; exec sleep 30', escapeshellarg($this->bgConfig->storageDir), $foreignPid);
        try {
            $this->withContext($this->sessionId, fn () => ($this->makeBashTool())(new BashArgumentsDTO(command: $command)));
            $this->fail('Expected native timeout.');
        } catch (ToolCallException $exception) {
            $this->assertSame(
                "Command timed out after 1 seconds. It could not be stopped: Refusing to signal a process without its owned native group.\n\nPartial output:\npartial",
                rtrim($exception->getMessage()),
            );
        } finally {
            // Put the wrapper's own PID back, so teardown stops only the process this test started.
            $started = array_find($this->logger->records, static fn (array $record): bool => 'bash_tool.started' === $record['message']);
            $this->assertNotNull($started);
            foreach (glob($this->bgConfig->storageDir.'/*.pid') ?: [] as $pidFile) {
                if ($foreignPid === trim((string) file_get_contents($pidFile))) {
                    file_put_contents($pidFile, $started['context']['process_pid']."\n");
                }
            }
        }
        $this->assertNotNull(array_find($this->logger->records, static fn (array $record): bool => 'bash_tool.timeout_stop_failed' === $record['message']
            && 'Refusing to signal a process without its owned native group.' === $record['context']['exception']->getMessage()));
    }

    public function testTimeoutReturnsTheTimeoutResultWhereNoPsCanRun(): void
    {
        $this->createManager();
        $this->bashConfig = new BashToolConfig(defaultTimeoutSeconds: 1, pollIntervalMicros: 50_000, logTailChars: 20000);
        // Slim container images ship without ps; the stop's ownership check must not need it.
        $stubDir = $this->tmpDir.'/no-ps';
        $this->assertTrue(mkdir($stubDir, 0o777, true));
        file_put_contents($stubDir.'/ps', "#!/bin/sh\nexit 127\n");
        chmod($stubDir.'/ps', 0o755);
        $path = getenv('PATH');
        putenv('PATH='.$stubDir.':'.$path);
        try {
            $this->withContext($this->sessionId, fn () => ($this->makeBashTool())(new BashArgumentsDTO(command: 'echo partial; exec sleep 30')));
            $this->fail('Expected native timeout.');
        } catch (ToolCallException $exception) {
            $this->assertSame("Command timed out after 1 seconds.\n\nPartial output:\npartial", rtrim($exception->getMessage()));
        } finally {
            putenv(false === $path ? 'PATH' : 'PATH='.$path);
        }
    }

    /* ── Cancellation ── */

    /**
     * Cancellation is detected in the supervision loop on the second
     * isCancellationRequested() call. The first call is ToolRuntime's
     * pre-check before entering the callback, which must not trigger
     * cancellation (otherwise the command would never start).
     *
     * BashTool now throws an explicit ToolCallException after stopping the
     * native command; ToolRuntime no longer rewrites completed results.
     */
    public function testCancellationStopsProcess(): void
    {
        $callCount = 0;
        $cancellationToken = $this->createStub(CancellationTokenInterface::class);
        $cancellationToken
            ->method('isCancellationRequested')
            ->willReturnCallback(static function () use (&$callCount) {
                ++$callCount;

                // First call is the pre-check in ToolRuntime::run() —
                // must return false so the command starts running.
                // Second+ are from the supervision loop and will
                // trigger cancellation.
                return $callCount >= 2;
            });

        $context = new ToolContext(
            runId: $this->sessionId,
            turnNo: 1,
            toolCallId: 'tc_bash',
            toolName: 'bash',
            cancellationToken: $cancellationToken,
            timeoutSeconds: 30,
            stepId: 'cancel-step',
        );

        $this->createManager();
        $this->prepareTopLevelBash($this->sessionId, 'tc_bash', 'cancel-step', 'echo "before cancel" && sleep 10');

        $storedPid = null;

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Bash command cancelled');

        try {
            $this->contextAccessor->with($context, function () use (&$storedPid): string|ToolResult {
                // Capture the PID before cancellation triggers in the loop
                $entities = $this->manager->list($this->sessionId);
                if ([] !== $entities) {
                    $storedPid = $entities[0]->pid;
                }

                return ($this->makeBashTool())(new BashArgumentsDTO(command: 'echo "before cancel" && sleep 10'));
            });
        } finally {
            // Verify the process was stopped by the cancellation path
            if (null !== $storedPid) {
                $entity = $this->manager->find($storedPid, $this->sessionId);
                if (null !== $entity) {
                    $this->assertNotNull($entity->finishedAt, 'Cancelled process should be marked finished');
                }
            }
        }
    }

    /**
     * Cancel before local background acceptance stops the native command and
     * prevents detachment.
     */
    public function testCancelBeforeBackgroundAcceptanceStopsNativeAndPreventsDetach(): void
    {
        $callCount = 0;
        $cancellationToken = $this->createStub(CancellationTokenInterface::class);
        $cancellationToken
            ->method('isCancellationRequested')
            ->willReturnCallback(static function () use (&$callCount): bool {
                ++$callCount;

                // ToolRuntime pre-check must stay false so the command starts.
                return $callCount >= 2;
            });

        $this->createManager();
        $command = 'printf "started\\n"; sleep 10';
        $this->prepareTopLevelBash($this->sessionId, 'tc_bash', 'cancel-before-bg', $command, true);
        $context = new ToolContext(
            runId: $this->sessionId,
            turnNo: 1,
            toolCallId: 'tc_bash',
            toolName: 'bash',
            cancellationToken: $cancellationToken,
            timeoutSeconds: 30,
            stepId: 'cancel-before-bg',
        );

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Bash command cancelled');

        try {
            $this->contextAccessor->with($context, function () use ($command): string|ToolResult {
                return ($this->makeBashTool())(new BashArgumentsDTO(command: $command, backgrounded: true));
            });
        } finally {
            $records = $this->recordsForSession($this->sessionId);
            $this->assertCount(1, $records);
            $this->assertNull($records[0]->backgroundedAt, 'Cancel before acceptance must not detach.');
            $pid = $records[0]->pid ?? 0;
            if ($pid > 0) {
                $this->assertFalse(@posix_kill($pid, 0), 'Cancel before acceptance must stop the native command.');
            }
        }
    }

    /**
     * Acceptance first keeps the acknowledgment and native job when cancel
     * arrives afterward through ToolExecutor.
     */
    #[TestWith([null])]
    #[TestWith([120])]
    public function testBackgroundAcceptanceSurvivesLaterCancellation(?int $maximum): void
    {
        $this->bashConfig = new BashToolConfig(maxTimeoutSeconds: $maximum);
        $before = hrtime(true);
        $this->createManager();
        $fifo = $this->tmpDir.'/accept-first-release';
        $this->assertTrue(posix_mkfifo($fifo, 0600));
        $endpoint = fopen($fifo, 'r+b');
        $this->assertIsResource($endpoint);

        try {
            $arguments = [
                'command' => 'printf "started\\n"; IFS= read -r release < '.escapeshellarg($fifo).'; printf "finished\\n"',
                'backgrounded' => true,
            ];
            $registry = new ToolRegistry();
            $registry->registerTool(name: 'bash', description: 'bash', handler: $this->makeBashTool(), promptLine: 'bash');
            $token = $this->createStub(CancellationTokenInterface::class);
            $store = self::getContainer()->get(ProcessStore::class);
            $token->method('isCancellationRequested')->willReturnCallback(function () use ($store): bool {
                foreach ($store->sessionSnapshots($this->sessionId) as $record) {
                    if (null !== $record->backgroundedAt) {
                        return true;
                    }
                }

                return false;
            });
            $executor = new ToolExecutor(
                resultStore: new ToolExecutionResultStore(),
                toolbox: new RegistryBackedToolbox($registry, new RawAwareToolCallArgumentResolver(new ToolCallArgumentResolver()), NativeToolSchemaProbe::schemaFactory()),
                contextAccessor: $this->contextAccessor,
                toolSetResolver: PlatformCollaborators::toolSetResolver(),
                clock: new MonotonicClock(),
                tracer: new RunTracer(new NullLogger()),
            );
            $call = ToolCallBuilder::create('tc_bash')->withToolName('bash')->withArguments($arguments)
                ->withRunId($this->sessionId)->withContext(['cancel_token' => $token, 'turn_no' => 1, 'step_id' => 'accept-first'])->build();
            $first = new ExecuteToolCall($this->sessionId, 1, 'accept-first', 1, 'first', 'tc_bash', 'bash', $arguments, 0, mode: 'parallel');
            $batches = self::getContainer()->get(ToolBatchStoreInterface::class);
            TestToolBatchRegistration::register(new ToolBatchCollector($batches), $batches, $this->sessionId, 1, 'accept-first', [$first]);

            $result = $executor->execute($call);
            $this->assertFalse($result->isError, 'Later cancellation must not rewrite a successful background acknowledgment.');
            $this->assertTrue($result->details['backgrounded']);
            $pid = $result->structuredContent['pid'];
            $this->assertSame(['state' => 'backgrounded', 'pid' => $pid], $result->structuredContent);
            $this->assertSame("Command moved to background.\nPID: {$pid}\n\nYou will be notified when the process finishes. Use bg_status log pid={$pid} to inspect output or bg_status stop pid={$pid} to stop it.", $result->content[0]['text']);

            $records = $this->recordsForSession($this->sessionId);
            $this->assertCount(1, $records);
            $this->assertNotNull($records[0]->backgroundedAt);
            if (null === $maximum) {
                $this->assertNull($records[0]->deadlineNanoseconds);
            } else {
                $this->assertGreaterThanOrEqual($before + $maximum * 1_000_000_000, $records[0]->deadlineNanoseconds);
                $this->assertLessThanOrEqual(hrtime(true) + $maximum * 1_000_000_000, $records[0]->deadlineNanoseconds);
            }
            $this->assertNull($records[0]->finishedAt);
            $this->assertNotNull($records[0]->pid);
            $this->assertTrue(posix_kill($records[0]->pid, 0), 'Accepted background job must keep running after later cancellation.');
        } finally {
            fclose($endpoint);
        }
    }

    /* ── Argument validation (through native toolbox + validator listener) ──
     *
     * Invalid arguments are rejected by Symfony AI resolution/validation
     * before the handler runs: these tests execute through the production
     * RegistryBackedToolbox path (rewrites → resolver →
     * ValidateToolCallArgumentsListener → FaultTolerantToolbox) and assert
     * zero handler side effects (no background process started).
     */

    public function testMissingCommandBecomesActionableFaultTolerantResult(): void
    {
        $this->createManager();

        $result = $this->validationToolbox()->execute(new ToolCall('call-bash', 'bash', []));
        $this->assertStringContainsString('command', (string) $result->getResult());

        $this->assertSame([], $this->manager->list($this->sessionId), 'Handler must not run for invalid arguments.');
    }

    public function testEmptyCommandBecomesFaultTolerantResult(): void
    {
        $this->createManager();

        $result = $this->validationToolbox()->execute(new ToolCall('call-bash', 'bash', ['command' => '']));

        $message = (string) $result->getResult();
        $this->assertStringContainsString('The "command" argument is required and must be a non-empty string.', $message);
        $this->assertSame([], $this->manager->list($this->sessionId), 'Handler must not run for invalid arguments.');
    }

    public function testInvalidTimeoutBecomesFaultTolerantResult(): void
    {
        $this->createManager();

        $result = $this->validationToolbox()->execute(new ToolCall('call-bash', 'bash', ['command' => 'echo hi', 'timeout' => -5]));

        $message = (string) $result->getResult();
        $this->assertStringContainsString('The "timeout" argument must be a positive integer.', $message);
        $this->assertSame([], $this->manager->list($this->sessionId), 'Handler must not run for invalid arguments.');
    }

    public function testTimeoutExceedsConfiguredMaximumBecomesFaultTolerantResult(): void
    {
        $this->createManager();
        $this->bashConfig = new BashToolConfig(
            defaultTimeoutSeconds: 10,
            maxTimeoutSeconds: 30,
            pollIntervalMicros: 50_000,
            logTailChars: 20000,
        );

        $result = $this->validationToolbox()->execute(new ToolCall('call-bash', 'bash', ['command' => 'echo hi', 'timeout' => 9999]));

        $message = (string) $result->getResult();
        $this->assertStringContainsString('Timeout must not exceed 30 seconds (9999 provided).', $message);
        $this->assertSame([], $this->manager->list($this->sessionId), 'Handler must not run for invalid arguments.');
    }

    public function testExplicitTimeoutAboveDefaultIsAccepted(): void
    {
        $this->createManager();
        $this->bashConfig = new BashToolConfig(
            defaultTimeoutSeconds: 10,
            maxTimeoutSeconds: 30,
            pollIntervalMicros: 50_000,
            logTailChars: 20000,
        );

        $result = $this->withContext($this->sessionId, function () {
            return ($this->makeBashTool())(new BashArgumentsDTO(command: 'echo "ok"', timeout: 30));
        });

        $this->assertSame("ok\n", $result->structuredContent['output']);
    }

    /* ── Background prompt acceptance ── */

    /* ── Background prompt decline (default behaviour) ── */

    /* ── No duplicate command execution ── */

    /* ── Process finishes during prompt — regression for smoke bug A ── */

    /* ── Output capping ── */

    public function testStorageLimitRetainsTailWithoutDuplicatingLog(): void
    {
        $this->createManager();
        $result = $this->withContext($this->sessionId, fn () => ($this->makeBashTool())(
            new BashArgumentsDTO(command: 'head -c 104858600 /dev/zero; printf end-of-output'),
        ));

        $map = $result->structuredContent;
        $this->assertTrue($map['output_truncated']);
        $this->assertMatchesRegularExpression('/^\[Bash retained log: \d+ bytes; inspect the retained log with read\.\]\n'.preg_quote($map['output_path'], '/').'\n\n/', $result->content[0]['text']);
        $this->assertStringContainsString('end-of-output', $result->content[0]['text']);
        $this->assertArrayNotHasKey('expanded_tail', $result->details['retained_log']);
        $this->assertStringContainsString('discarded 1141 bytes', $map['output']);
        $this->assertStringContainsString('end-of-output', $map['output']);
        $this->assertFileExists($map['output_path']);
        $this->assertLessThanOrEqual(100 * 1024 * 1024, filesize($map['output_path']));
    }

    public function testWriterFailureDoesNotReportSuccessfulWorkloadAsToolSuccess(): void
    {
        $this->assertSame($this->tmpDir, realpath($this->tmpDir));
        $shim = $this->tmpDir.'/writer-shim.php';
        $source = TestProcessRuntime::source();
        file_put_contents($shim, '<?php if (($argv[1] ?? null) === "--internal-bash-log-writer") { exit(42); } require '.var_export($source->executablePath(), true).';');
        $locator = $this->createStub(AppExecutableLocator::class);
        $locator->method('command')->willReturn([\PHP_BINARY, $shim]);
        $this->createManager(new RuntimeProcessConfig($locator, $source->runtimeCwd()));

        try {
            $this->withContext($this->sessionId, fn () => ($this->makeBashTool())(new BashArgumentsDTO(command: 'exit 0')));
            $this->fail('Expected the tool to report the writer failure.');
        } catch (ToolCallException $exception) {
            $this->assertStringContainsString('Bash log writer failed with exit code 42; workload exited with code 0.', $exception->getMessage());
        }
        $records = $this->recordsForSession($this->sessionId);
        $this->assertCount(1, $records);
        $this->assertSame(BackgroundProcessStatusEnum::FinishedUnclean, $records[0]->status);
        $this->assertSame(0, $records[0]->exitCode);
    }

    #[TestWith(['printf hello; printf error >&2', 'helloerror', 0])]
    #[TestWith(["printf 'token=synthetic-credential-shaped-value'; exit 7", 'token=synthetic-credential-shaped-value', 7])]
    #[TestWith([':', '', 0])]
    public function testCompletedOutcomeHasPlainModelTextAndStructuredOutcome(string $command, string $output, int $exit): void
    {
        $this->createManager();
        $result = $this->withContext($this->sessionId, fn () => ($this->makeBashTool())(new BashArgumentsDTO(command: $command)));
        $this->assertInstanceOf(ToolResult::class, $result);
        $text = 0 === $exit ? $output : "Command failed with exit code {$exit}.\n\nOutput:\n".$output;
        // A silent success has placeholder text, so the model never reads the outcome map.
        $text = '' === $text ? '(no output)' : $text;
        $this->assertSame([['type' => 'text', 'text' => $text]], $result->content);
        $this->assertNull($result->details);
        $this->assertSame(0 !== $exit, $result->isError);
        $this->assertSame([
            'state' => 'completed', 'output' => $output, 'exit_code' => $exit,
            'pid' => $this->recordsForSession($this->sessionId)[0]->pid,
            'output_truncated' => false, 'output_path' => null,
        ], $result->structuredContent);
        $messages = self::getContainer()->get(AgentMessageConverter::class)->convertAgentMessages([
            new AgentMessage('tool', $result->content, toolCallId: $result->toolCallId, toolName: $result->toolName, structuredContent: $result->structuredContent),
        ]);
        $this->assertCount(1, $messages);
        $this->assertInstanceOf(ToolCallMessage::class, $messages[0]);
        $this->assertSame($text, $messages[0]->asText());
    }

    #[TestWith([':', '', false])]
    #[TestWith(["printf '%060d' 0", '00000', true])]
    public function testNativeBashCapsOnlyCommandOutput(string $command, string $expected, bool $truncated): void
    {
        $this->createManager();
        $cap = new OutputCap(new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 5), new LockFactory(new FlockStore($this->tmpDir)), $this->logger, $this->toolRuntime);
        $result = $this->withContext($this->sessionId, fn () => ($this->makeBashTool($cap))(new BashArgumentsDTO(command: $command)));
        $this->assertSame($expected, $result->structuredContent['output']);
        $this->assertSame($truncated, $result->structuredContent['output_truncated']);
        $path = $result->structuredContent['output_path'];
        if ($truncated) {
            $this->assertSame(['retained_log' => ['path' => $path, 'tail' => '00000', 'exit_code' => 0, 'expanded_tail' => '00000']], $result->details);
            $this->assertSame(str_repeat('0', 60), file_get_contents($path));
            $this->assertStringStartsWith("[Output capped: 60 chars (~15 tokens) > 5-char cap]\nSaved full output: {$path}\n", $result->content[0]['text']);
        } else {
            $this->assertNull($path);
            $this->assertSame('(no output)', $result->content[0]['text']);
        }
    }

    /**
     * Thesis: multi-megabyte completed bash output is never fully loaded into
     * the model-facing result. BashTool uses bounded log-tail reads and returns
     * a compact preview with a retained attachment path.
     * The full log is streamed into a retained attachment before returning.
     */
    #[TestWith([1024, 3_000_000], 'native read bound')]
    #[TestWith([30_000, 21_000], 'model cap below native read bound')]
    public function testOversizedCompletedOutputRetainsCommandLogWithoutSecondSpill(int $readBound, int $totalBytes): void
    {
        $this->bashConfig = new BashToolConfig(
            defaultTimeoutSeconds: 30,
            pollIntervalMicros: 50_000,
            logTailChars: $readBound,
        );
        $this->createManager();
        $result = $this->withContext($this->sessionId, function () use ($totalBytes) {
            // Write a large deterministic blob via PHP (project-contract runtime).
            return ($this->makeBashTool())(new BashArgumentsDTO(command: \sprintf(
                "php -r 'echo str_repeat(\"X\", %d);'",
                $totalBytes,
            )));
        });

        $map = $result->structuredContent;
        $this->assertTrue($map['output_truncated']);
        $this->assertLessThan(1024, \strlen($map['output']));
        $this->assertSame($map['output'], $result->details['retained_log']['expanded_tail']);
        $this->assertFileExists($map['output_path']);
        $this->assertSame($totalBytes, filesize($map['output_path']));
        $this->assertStringStartsWith($readBound < $totalBytes
            ? "[Bash output truncated: {$totalBytes} bytes > {$readBound}-byte read bound]\nFull output saved for inspection:\n{$map['output_path']}\n"
            : "[Output capped: {$totalBytes} chars (~5250 tokens) > 20000-char cap]\nSaved full output: {$map['output_path']}\n", $result->content[0]['text']);

        $call = ToolCallBuilder::create($result->toolCallId)->withToolName('bash')->withRunId($this->sessionId)->build();
        $this->assertSame($result, self::getContainer()->get(OutputCapToolResultProcessor::class)->process($result, $call));

        $outputCapDir = $this->tmpDir.'/output-cap';
        if (is_dir($outputCapDir)) {
            $capFiles = glob($outputCapDir.'/*.txt') ?: [];
            $this->assertSame([], $capFiles, 'Bash must not duplicate oversized logs into output-cap storage');
        }
    }

    /* ── Registry exposure ── */

    public function testRegistryExposesTool(): void
    {
        $this->createManager();
        $tool = $this->makeBashTool();

        $registry = new ToolRegistry([$tool]);

        $definitions = $registry->activeToolDefinitions();

        $bashDef = null;
        foreach ($definitions as $def) {
            if ('bash' === $def->name) {
                $bashDef = $def;
                break;
            }
        }

        $this->assertNotNull($bashDef, 'bash should be registered');
        $this->assertSame($tool, $bashDef->handler);
    }

    public function testToolDefinitionProperties(): void
    {
        $this->createManager();
        $tool = $this->makeBashTool();

        $def = $tool->definition();

        $this->assertSame('bash', $def->name);
        $this->assertSame($tool, $def->handler);
        $this->assertSame(ToolExecutionMode::Parallel, $def->executionMode);
        // Typed DTO tool: schema is generated natively from BashArgumentsDTO.
        $this->assertNull($def->parametersJsonSchema);

        $schema = NativeToolSchemaProbe::for($tool);
        $args = $schema;

        // Schema must have 'command' required
        $this->assertContains('command', $args['required']);
        // Schema must NOT have 'run_in_background'
        $this->assertArrayNotHasKey('run_in_background', $args['properties']);

        // Prompt line must NOT advertise a run_in_background parameter
        $this->assertStringNotContainsStringIgnoringCase('run_in_background', $def->promptLine);

        $this->assertStringContainsString('[backgrounded=true|false]', $def->promptLine);

        // bash is direct in both modes, so its schema carries the guidance: no prompt guidelines.
        $this->assertSame([], $def->promptGuidelines);
        $this->assertStringContainsString('Default timeout 2 seconds.', $def->description);
        $this->assertStringContainsString('with backgrounded=true start a tracked job and return; only its completion is reported', $def->description);
        $this->assertStringContainsString('bg_status shows or stops it by PID', $def->description);
        $this->assertStringContainsString('Processes detached with nohup or & are untracked.', $def->description);
        $this->assertStringContainsString('Output is capped; full output is saved to a file.', $def->description);
    }

    /* ── No-context execution (session-less) ── */

    public function testSuccessfulCommandWithoutContext(): void
    {
        $this->createManager();

        // No ambient ToolContext — sessionId and cancelToken are null.
        // The tool should execute the command successfully with only the
        // timeout deadline (no cancellation capability).
        $tool = $this->makeBashTool();
        $result = ($tool)(new BashArgumentsDTO(command: 'echo "no context test"'));

        $this->assertSame("no context test\n", $result->structuredContent['output']);
    }

    /* ── Session scoping ── */

    public function testBackgroundProcessIsScopedToSession(): void
    {
        $this->createManager();

        $this->withContext($this->sessionId, function () {
            return ($this->makeBashTool())(new BashArgumentsDTO(command: 'echo "session test"'));
        });

        $entities = $this->recordsForSession($this->sessionId);
        $this->assertCount(1, $entities);

        $otherEntities = $this->recordsForSession('other-session');
        $this->assertCount(0, $otherEntities);
    }

    /**
     * Foreground completion reads the native launch log paths, not the first
     * retained DB row that happens to share an OS PID.
     */
    public function testForegroundCompletionReturnsCurrentRecordLogWhenPidIsReused(): void
    {
        $this->createManager();

        $store = self::getContainer()->get(ProcessStore::class);
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $staleLogPath = $this->tmpDir.'/stale-composer.log';
        file_put_contents($staleLogPath, self::COMPOSER_MARKER."\n");

        $staleId = $store->insertRecord([
            'pid' => 424242,
            'session_id' => $this->sessionId,
            'command' => 'composer info --direct',
            'log_path' => $staleLogPath,
            'status_path' => $this->tmpDir.'/stale.status',
            'started_at' => new \DateTimeImmutable('-1 hour'),
        ]);

        $staleEntity = BackgroundProcessFixture::record(self::getContainer(), $staleId);
        $this->assertNotNull($staleEntity);
        BackgroundProcessFixture::finish($staleEntity, 0, new \DateTimeImmutable('-1 hour'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $releasePipe = $this->tmpDir.'/pid-reuse-release-'.bin2hex(random_bytes(4)).'.fifo';
        $this->assertTrue(posix_mkfifo($releasePipe, 0o600), 'Release FIFO must be created');
        $releaseArg = escapeshellarg($releasePipe);
        $releaseEndpoint = fopen($releasePipe, 'r+b');
        $this->assertIsResource($releaseEndpoint, 'Parent must own the release FIFO endpoint');
        $this->assertTrue(stream_set_blocking($releaseEndpoint, false), 'Release FIFO endpoint must be nonblocking');

        $this->bashConfig = new BashToolConfig(
            defaultTimeoutSeconds: 30,
            pollIntervalMicros: 50_000,
            logTailChars: 20000,
        );

        $token = $this->createStub(CancellationTokenInterface::class);
        $released = false;
        $token->method('isCancellationRequested')
            ->willReturnCallback(function () use ($staleId, $releaseEndpoint, &$released): bool {
                $records = $this->recordsForSession($this->sessionId);
                $current = $records[0] ?? null;
                if ($released || null === $current || $current->id === $staleId) {
                    return false;
                }
                $released = true;
                $this->assertSame(
                    8,
                    fwrite($releaseEndpoint, "release\n"),
                    'Release must be delivered to the waiting owned child',
                );

                return false;
            });

        try {
            $result = $this->withContext($this->sessionId, function () use ($releaseArg) {
                return ($this->makeBashTool())(new BashArgumentsDTO(command: 'IFS= read -r release < '.$releaseArg.'; echo '.escapeshellarg(self::DATETIME_MARKER)));
            }, cancellationToken: $token);
        } finally {
            fclose($releaseEndpoint);
        }

        $this->assertStringContainsString(self::DATETIME_MARKER, $result->structuredContent['output']);
        $this->assertStringNotContainsString(self::COMPOSER_MARKER, $result->structuredContent['output']);

        $entities = $this->recordsForSession($this->sessionId);
        $this->assertGreaterThanOrEqual(2, \count($entities));

        $byId = [];
        foreach ($entities as $entity) {
            $byId[$entity->id] = $entity;
        }

        $this->assertArrayHasKey($staleId, $byId);
        $current = null;
        foreach ($entities as $entity) {
            if ($entity->id !== $staleId) {
                $current = $entity;
                break;
            }
        }
        $this->assertNotNull($current);
        $stale = BackgroundProcessFixture::record(self::getContainer(), $staleId);
        $this->assertNotNull($stale);
        $stale->pid = $current->pid;
        $em->flush();
        $this->assertSame($stale->pid, $current->pid, 'Stale and current records must share the OS PID');
        $this->assertNotSame($byId[$staleId]->logPath, $current->logPath);
    }

    /**
     * A script's background Bash is owned by the script's run: the script's
     * cancellation token turning true after acceptance does not stop it, it is
     * visible to bg_status and notifies once. Script process exit is not run here.
     */
    public function testScriptBackgroundLaunchOutlivesScriptAndNotifiesOnce(): void
    {
        $this->createManager();
        $fifo = $this->tmpDir.'/script-release';
        $this->assertTrue(posix_mkfifo($fifo, 0600));
        $endpoint = fopen($fifo, 'r+b');
        $this->assertIsResource($endpoint);
        $scriptCancelled = false;

        try {
            $command = 'printf "started\\n"; IFS= read -r release < '.escapeshellarg($fifo).'; printf "finished\\n"';
            $outcome = $this->runInScript($command, 'script-step', $scriptCancelled);
            $this->assertIsArray($outcome);
            $this->assertSame('backgrounded', $outcome['state']);
            $pid = $outcome['pid'];
            $this->assertSame(['state' => 'backgrounded', 'pid' => $pid], $outcome);

            $records = $this->recordsForSession($this->sessionId);
            $this->assertCount(1, $records);
            $this->assertSame(self::SCRIPT_CALL_ID, $records[0]->toolCallId);
            $this->assertSame($pid, $records[0]->pid);
            $this->assertNotNull($records[0]->backgroundedAt);
            $this->assertNull($records[0]->finishedAt);

            // The script's cancellation token reports cancellation after acceptance.
            $scriptCancelled = true;
            $this->assertTrue(posix_kill($pid, 0), 'Cancellation observed after acceptance must not stop the job.');

            $bgStatus = new BgStatusTool($this->manager, $this->bgConfig, $this->contextAccessor);
            $list = $this->withContext($this->sessionId, static fn (): string => $bgStatus(new BgStatusArgumentsDTO('list')));
            $this->assertStringContainsString((string) $pid, $list);
            $this->assertSame(8, fwrite($endpoint, "release\n"));

            $deadline = hrtime(true) + 2_000_000_000;
            do {
                $record = $this->manager->findByRecordId($records[0]->id, $this->sessionId);
                if (null !== $record?->finishedAt) {
                    break;
                }
                usleep(10_000);
            } while (hrtime(true) < $deadline);
            $this->assertNotNull($record?->finishedAt);
            $log = $this->withContext($this->sessionId, static fn (): string => $bgStatus(new BgStatusArgumentsDTO('log', $pid)));
            $this->assertStringContainsString("started\nfinished", $log);

            $session = $this->sessionId;
            $bus = $this->createMock(MessageBusInterface::class);
            $bus->expects($this->once())->method('dispatch')->with($this->callback(
                static fn (DeliverBackgroundCompletionDTO $message): bool => $session === $message->runId()
                    && str_starts_with($message->text, \sprintf('[BG_PROCESS_DONE] PID %d finished (exit 0)', $pid))
                    && str_contains($message->text, 'finished'),
            ))->willReturnCallback(static function (DeliverBackgroundCompletionDTO $message): Envelope {
                // Model the owner's successful admission, not a broker enqueue.
                static::getContainer()->get(ProcessStore::class)->markCompletionNotified($message->processRecordId, $message->runId());

                return new Envelope($message);
            });
            $poller = new BackgroundProcessCompletionPoller(
                static::getContainer()->get(ProcessStore::class),
                $this->manager,
                $bus,
                new RuntimeEventEmitter(new NullLogger()),
                new NullLogger(),
                static::getContainer()->get(AgentArtifactRegistry::class),
                static::getContainer()->get(BackgroundCompletionReceiptRepository::class),
                $session,
            );
            $poll = new \ReflectionMethod($poller, 'poll');
            $poll->invoke($poller);
            $poll->invoke($poller);
            $this->assertNotNull($this->manager->findByRecordId($records[0]->id)?->completionNotifiedAt);
        } finally {
            fclose($endpoint);
        }
    }

    /** bg_status stop and session shutdown stop script-started jobs like top-level ones. */
    public function testScriptBackgroundJobsStopThroughBgStatusAndSessionShutdown(): void
    {
        $this->createManager();
        $fifo = $this->tmpDir.'/script-hold';
        $this->assertTrue(posix_mkfifo($fifo, 0600));
        $endpoint = fopen($fifo, 'r+b');
        $this->assertIsResource($endpoint);
        $cancelled = false;

        try {
            $command = 'IFS= read -r release < '.escapeshellarg($fifo);
            $stopped = $this->runInScript($command, 'script-stop', $cancelled, 'stop');
            $shutdown = $this->runInScript($command, 'script-stop', $cancelled, 'shutdown');
            $this->assertNotSame($stopped['pid'], $shutdown['pid']);
            $this->assertCount(2, $this->recordsForSession($this->sessionId));

            $bgStatus = new BgStatusTool($this->manager, $this->bgConfig, $this->contextAccessor);
            $this->withContext($this->sessionId, static fn (): string => $bgStatus(new BgStatusArgumentsDTO('stop', $stopped['pid'])));
            $this->assertNotNull($this->manager->find($stopped['pid'], $this->sessionId)?->finishedAt);
            $this->assertTrue(posix_kill($shutdown['pid'], 0));

            $listener = new BackgroundProcessControllerSessionLifecycleListener(
                self::getContainer()->get(BackgroundProcessCompletionPoller::class),
                self::getContainer()->get(ProcessStore::class),
                $this->manager,
                new NullLogger(),
            );
            $listener->onSessionShutdown(new ControllerSessionShutdownEvent($this->sessionId));
            $this->assertNotNull($this->manager->find($shutdown['pid'], $this->sessionId)?->finishedAt);
            $this->assertFalse(@posix_kill($shutdown['pid'], 0), 'Session shutdown must stop a script-started job.');
        } finally {
            fclose($endpoint);
        }
    }

    public function testScriptCancelledBeforeAcceptanceLeavesNoProcess(): void
    {
        $this->createManager();
        $calls = 0;
        $token = $this->createStub(CancellationTokenInterface::class);
        // ToolRuntime's pre-check stays false so the command starts.
        $token->method('isCancellationRequested')->willReturnCallback(static function () use (&$calls): bool {
            return ++$calls >= 2;
        });

        try {
            $this->runInScript('printf "started\\n"; exec sleep 30', 'script-cancel', token: $token);
            $this->fail('Cancellation before acceptance must fail the nested call.');
        } catch (ToolCallException $exception) {
            $this->assertStringContainsString('Bash command cancelled', $exception->getMessage());
        }
        $records = $this->recordsForSession($this->sessionId);
        $this->assertCount(1, $records);
        $this->assertNull($records[0]->backgroundedAt, 'Cancel before acceptance must not detach.');
        $this->assertNotNull($records[0]->pid);
        $this->assertFalse(@posix_kill($records[0]->pid, 0), 'Cancel before acceptance must stop the native command.');
    }

    /** Scheduled and standalone scripts have no model turn to own a background job. */
    public function testStandaloneScriptBackgroundLaunchIsRefusedBeforeStartingProcess(): void
    {
        $this->createManager();
        $cancelled = false;
        try {
            $this->runInScript('echo must-not-run', null, $cancelled);
            $this->fail('A standalone script cannot start a background job.');
        } catch (ToolCallException $exception) {
            $this->assertSame('Background Bash requires a model turn; scheduled or standalone code mode scripts cannot start background jobs.', $exception->getMessage());
        }
        $this->assertSame([], $this->recordsForSession($this->sessionId), 'Refusal must not launch a process.');
    }

    public function testNonScriptNestedBackgroundLaunchIsRefusedBeforeStartingProcess(): void
    {
        $this->createManager();
        try {
            $this->withContext($this->sessionId, fn (): mixed => $this->withContext($this->sessionId, fn () => ($this->makeBashTool())(new BashArgumentsDTO('echo must-not-run', backgrounded: true))));
            $this->fail('Only a code mode script may background a nested Bash call.');
        } catch (ToolCallException $exception) {
            $this->assertSame('Background launch requires a top-level Bash tool invocation or a code mode script.', $exception->getMessage());
        }
        $this->assertSame([], $this->recordsForSession($this->sessionId), 'Nested refusal must not launch a process.');
    }

    #[TestWith([false, null], 'manual request')]
    #[TestWith([true, null], 'model launch')]
    #[TestWith([false, 7200], 'manual request with explicit timeout')]
    public function testRequestedDetachmentKeepsSameProcessAndPollerNotifiesOnce(bool $backgrounded, ?int $timeout): void
    {
        $this->createManager();
        $session = self::getContainer()->get(HatfieldSessionStore::class)->createSession('Bash detachment');
        $fifo = $this->tmpDir.'/detach-release';
        $this->assertTrue(posix_mkfifo($fifo, 0600));
        $endpoint = fopen($fifo, 'r+b');
        $this->assertIsResource($endpoint);
        $token = $this->createStub(CancellationTokenInterface::class);
        $selected = null;
        $token->method('isCancellationRequested')->willReturnCallback(function () use ($session, $backgrounded, &$selected): bool {
            if (null === $selected) {
                $records = $this->manager->foregroundTools($session);
                if ([] === $records && $backgrounded) {
                    $records = $this->recordsForSession($session);
                }
                if ([] !== $records) {
                    $selected = $records[0];
                    if (!$backgrounded) {
                        $this->assertTrue($this->manager->requestBackground($session, $selected->id, 'tc_bash'));
                    }
                }
            }

            return false;
        });

        try {
            $arguments = ['command' => 'printf "started\\n"; IFS= read -r release < '.escapeshellarg($fifo).'; printf "finished\\n"', 'backgrounded' => $backgrounded];
            if (null !== $timeout) {
                $arguments['timeout'] = $timeout;
            }
            $registry = new ToolRegistry();
            $registry->registerTool(name: 'bash', description: 'bash', handler: $this->makeBashTool(), promptLine: 'bash');
            $executor = new ToolExecutor(
                resultStore: new ToolExecutionResultStore(),
                toolbox: new RegistryBackedToolbox($registry, new RawAwareToolCallArgumentResolver(new ToolCallArgumentResolver()), NativeToolSchemaProbe::schemaFactory()),
                contextAccessor: $this->contextAccessor,
                toolSetResolver: PlatformCollaborators::toolSetResolver(),
                clock: new MonotonicClock(),
                tracer: new RunTracer(new NullLogger()),
            );
            $call = ToolCallBuilder::create('tc_bash')->withToolName('bash')->withArguments($arguments)
                ->withRunId($session)->withContext(['cancel_token' => $token, 'turn_no' => 1, 'step_id' => 'detach-step'])->build();
            $batch = self::getContainer()->get(ToolBatchCollector::class);
            $store = self::getContainer()->get(ToolBatchStoreInterface::class);
            $first = new ExecuteToolCall($session, 1, 'detach-step', 1, 'first', 'tc_bash', 'bash', $arguments, 0, mode: 'parallel');
            $sibling = new ExecuteToolCall($session, 1, 'detach-step', 1, 'sibling', 'sibling', 'read', [], 1, mode: 'sequential');
            $initial = TestToolBatchRegistration::register($batch, $store, $session, 1, 'detach-step', [$first, $sibling]);
            $this->assertSame(['tc_bash'], array_column($initial, 'toolCallId'));
            $result = $executor->execute($call);
            $this->assertFalse($result->isError);
            $acknowledgment = $result->structuredContent;
            $receipt = ToolCallResultFactory::fromExecuteToolCallAndToolResult($first, $result);
            $collected = TestToolBatchCoordination::collect($batch, $store, $receipt);
            $this->assertTrue($collected->accepted);
            $this->assertFalse($collected->complete);
            $this->assertSame(['sibling'], array_column($collected->effectsToDispatch, 'toolCallId'));
            $duplicate = TestToolBatchCoordination::collect($batch, $store, $receipt);
            $this->assertTrue($duplicate->duplicate);
            $this->assertSame([], $duplicate->effectsToDispatch);
            $this->assertNotNull($selected);
            $this->assertSame(['state' => 'backgrounded', 'pid' => $selected->pid], $acknowledgment);
            $record = $this->manager->findByRecordId($selected->id, $session);
            $this->assertNotNull($record);
            // Foreground selection addresses the actual launch record.
            $this->assertSame($selected->id, $record->id);
            $this->assertNotNull($record->pid);
            $deadline = BackgroundProcessFixture::record(self::getContainer(), $record->id)?->deadlineNanoseconds;
            if (null === $timeout) {
                $this->assertNull($deadline);
            } else {
                $this->assertNotNull($deadline);
                $this->assertGreaterThan(hrtime(true) + 3600 * 1_000_000_000, $deadline);
            }
            $this->assertNull($record->finishedAt);
            $this->assertNotNull($record->backgroundedAt);
            $this->assertCount(1, $this->recordsForSession($session));
            $siblingResult = ToolCallResultFactory::fromExecuteToolCallAndToolResult($sibling, new ToolResult('sibling', 'read', [['type' => 'text', 'text' => 'sibling output']]));
            $settled = TestToolBatchCoordination::collect($batch, $store, $siblingResult);
            $this->assertTrue($settled->complete);
            $this->assertSame(['tc_bash', 'sibling'], array_column($settled->orderedResults, 'toolCallId'));
            $this->assertSame(8, fwrite($endpoint, "release\n"));

            $deadline = hrtime(true) + 2_000_000_000;
            do {
                $record = $this->manager->findByRecordId($selected->id, $session);
                if (null !== $record?->finishedAt) {
                    break;
                }
                usleep(10_000);
            } while (hrtime(true) < $deadline);
            $this->assertNotNull($record?->finishedAt);
            $this->assertSame(1, substr_count((string) file_get_contents($record->logPath), "started\n"));
            $bus = $this->createMock(MessageBusInterface::class);
            $bus->expects($this->once())->method('dispatch')->with($this->callback(
                static fn (DeliverBackgroundCompletionDTO $message): bool => $session === $message->runId() && str_contains($message->text, 'finished'),
            ))->willReturnCallback(static function (DeliverBackgroundCompletionDTO $message): Envelope {
                // Model the owner's successful admission, not a broker enqueue.
                static::getContainer()->get(ProcessStore::class)->markCompletionNotified($message->processRecordId, $message->runId());

                return new Envelope($message);
            });
            $poller = new BackgroundProcessCompletionPoller(
                static::getContainer()->get(ProcessStore::class),
                $this->manager,
                $bus,
                new RuntimeEventEmitter(new NullLogger()),
                new NullLogger(),
                static::getContainer()->get(AgentArtifactRegistry::class),
                static::getContainer()->get(BackgroundCompletionReceiptRepository::class),
                $session,
            );
            $poll = new \ReflectionMethod($poller, 'poll');
            $poll->invoke($poller);
            $poll->invoke($poller);
            $this->assertNotNull($this->manager->findByRecordId($selected->id)?->completionNotifiedAt);
            $this->assertSame($result->structuredContent, $executor->execute($call)->structuredContent, 'Native completion must not overwrite the original acknowledgment cache.');
            $this->assertCount(2, $store->load($session, 1, 'detach-step')->results);
            $this->assertCount(1, $this->recordsForSession($session));
        } finally {
            fclose($endpoint);
        }
    }

    #[TestWith([0], 'inline output')]
    #[TestWith([30000], 'retained output')]
    #[TestWith([104858600], 'disk capped output')]
    public function testNestedBashRemovesUnpersistedSidecarsAfterCompletion(int $outputBytes): void
    {
        $this->createManager();
        $outer = new ToolContext($this->sessionId, 1, 'tc_code_mode', 'code_mode', $this->createStub(CancellationTokenInterface::class), 30, stepId: 'outer-step');
        $inner = new ToolContext($this->sessionId, 1, 'tc_nested_bash', 'bash', $this->createStub(CancellationTokenInterface::class), 30, stepId: 'nested-step');
        $before = glob($this->tmpDir.'/*.{log,status,pid}', \GLOB_BRACE) ?: [];
        $command = 0 === $outputBytes ? 'printf nested-clean' : "head -c {$outputBytes} /dev/zero; printf end-of-output";
        $result = $this->contextAccessor->with($outer, fn () => $this->contextAccessor->with($inner, fn () => ($this->makeBashTool())(new BashArgumentsDTO(command: $command))));
        $map = $result->structuredContent;
        if ($outputBytes > 0) {
            $this->assertTrue($map['output_truncated']);
            $attachment = $map['output_path'];
            $this->assertFileExists($attachment);
            if ($outputBytes > 100 * 1024 * 1024) {
                $this->assertLessThanOrEqual(100 * 1024 * 1024, filesize($attachment));
                $this->assertStringContainsString("end-of-output\n[Bash output retention limit: discarded 1141 bytes", file_get_contents($attachment, offset: -128));
            } else {
                $this->assertSame($outputBytes + \strlen('end-of-output'), filesize($attachment));
            }
        } else {
            $this->assertSame('nested-clean', $map['output']);
            $this->assertFalse($map['output_truncated']);
        }
        $after = glob($this->tmpDir.'/*.{log,status,pid}', \GLOB_BRACE) ?: [];
        $this->assertSame($before, $after);
        $this->assertSame([], $this->recordsForSession($this->sessionId));
    }

    #[TestWith([0])]
    #[TestWith([7])]
    public function testProgrammaticBashPreservesOutputAboveModelLimitForKnownExit(int $exit): void
    {
        $this->createManager();
        $context = new ToolContext($this->sessionId, 1, 'tc_programmatic_bash', 'bash', $this->createStub(CancellationTokenInterface::class), 30, programmaticOutput: true);
        $command = "printf '%030000d' 0; printf end-of-output; exit {$exit}";
        $output = str_repeat('0', 30000).'end-of-output';
        $result = $this->contextAccessor->with($context, fn () => ($this->makeBashTool())(new BashArgumentsDTO(command: $command)));
        $this->assertSame(0 !== $exit, $result->isError);
        $this->assertSame($exit, $result->structuredContent['exit_code']);
        $this->assertSame($output, $result->structuredContent['output']);
    }

    public function testOversizeProgrammaticBashFailureKeepsExitAndLog(): void
    {
        $this->createManager();
        $context = new ToolContext($this->sessionId, 1, 'large-failure', 'bash', $this->createStub(CancellationTokenInterface::class), 30, programmaticOutput: true);
        $result = $this->contextAccessor->with($context, fn () => ($this->makeBashTool())(new BashArgumentsDTO(command: "printf '%08400000d' 0; printf end-of-output; exit 7")));
        $map = $result->structuredContent;
        $this->assertTrue($result->isError);
        $this->assertSame(7, $map['exit_code']);
        $this->assertTrue($map['output_truncated']);
        $this->assertStringEndsWith('end-of-output', $map['output']);
        $this->assertLessThan(4096, \strlen($map['output']));
        $this->assertFileExists($map['output_path']);
        $this->assertSame('end-of-output', file_get_contents($map['output_path'], offset: -13));
    }

    /* ── Helpers ── */

    public function testInvalidUtf8OutputCleansUnpersistedNestedSidecars(): void
    {
        $this->createManager();
        $outer = new ToolContext($this->sessionId, 1, 'tc_code_mode', 'code_mode', $this->createStub(CancellationTokenInterface::class), 30, stepId: 'outer-step');
        $inner = new ToolContext($this->sessionId, 1, 'tc_nested_bash', 'bash', $this->createStub(CancellationTokenInterface::class), 30, stepId: 'nested-step');
        $before = glob($this->tmpDir.'/*.{log,status,pid}', \GLOB_BRACE) ?: [];
        try {
            $this->contextAccessor->with($outer, fn () => $this->contextAccessor->with($inner, fn () => ($this->makeBashTool())(
                new BashArgumentsDTO(command: "php -r 'echo chr(0x80);'"),
            )));
            $this->fail('Invalid UTF-8 Bash output must throw before returning a text result.');
        } catch (MalformedToolResultException) {
            // Expected: output consumption fails after the command finishes.
        }
        $after = glob($this->tmpDir.'/*.{log,status,pid}', \GLOB_BRACE) ?: [];
        $this->assertSame($before, $after, 'Invocation-boundary release must delete nested sidecars even when output reading throws.');
        $this->assertSame([], $this->recordsForSession($this->sessionId));
    }

    public function testConfiguredChildBashCanDetachWithoutEndingNativeExecution(): void
    {
        self::getContainer()->get(RunOperationalProjectionRepository::class)->replace(new RunState($this->sessionId, RunStatus::Running, parentRunId: 'parent'));
        $manager = self::getContainer()->get(BackgroundProcessManager::class);
        $accessor = self::getContainer()->get(StackToolExecutionContextAccessor::class);
        $tool = self::getContainer()->get(BashTool::class);
        $fifo = $this->tmpDir.'/child-release';
        $this->assertTrue(posix_mkfifo($fifo, 0600));
        $endpoint = fopen($fifo, 'r+b');
        $this->assertIsResource($endpoint);
        $command = 'IFS= read -r release < '.escapeshellarg($fifo).'; printf child-finished';
        $batches = self::getContainer()->get(ToolBatchStoreInterface::class);
        $call = new ExecuteToolCall($this->sessionId, 1, 'child-step', 1, 'child-key', 'tc_child', 'bash', ['command' => $command], 0);
        TestToolBatchRegistration::register(new ToolBatchCollector($batches), $batches, $this->sessionId, 1, 'child-step', [$call]);
        $token = $this->createStub(CancellationTokenInterface::class);
        $checked = false;
        $token->method('isCancellationRequested')->willReturnCallback(function () use ($manager, &$checked): bool {
            $records = $manager->foregroundTools($this->sessionId);
            if (!$checked && [] !== $records) {
                $checked = true;
                $this->assertCount(1, $records);
                $this->assertTrue($manager->requestBackground($this->sessionId, $records[0]->id, 'tc_child'));
            }

            return false;
        });
        try {
            $context = new ToolContext($this->sessionId, 1, 'tc_child', 'bash', $token, 2, stepId: 'child-step');
            $result = $accessor->with($context, static fn () => $tool(new BashArgumentsDTO(command: $command, timeout: 2)));
            $this->assertTrue($checked);
            $this->assertSame('backgrounded', $result->structuredContent['state']);
            $records = $this->recordsForSession($this->sessionId);
            $this->assertCount(1, $records);
            $this->assertNotNull($records[0]->backgroundedAt);
            $this->assertNull($records[0]->finishedAt);
            $this->assertTrue(posix_kill($records[0]->pid, 0));
            $this->assertSame(8, fwrite($endpoint, "release\n"));
        } finally {
            fclose($endpoint);
            $manager->shutdownCleanup();
        }
    }

    /**
     * Create the BackgroundProcessManager once per test method.
     *
     * ProcessStore comes from the Symfony test container.
     * ProcessLifecycle and BackgroundProcessManager use test-specific temp dirs.
     */
    private function createManager(?RuntimeProcessConfig $runtime = null): void
    {
        if ($this->managerCreated) {
            return;
        }

        /** @var ProcessStore $store */
        $store = self::getContainer()->get(ProcessStore::class);
        $lifecycle = new ProcessLifecycle($this->bgConfig, new NullLogger(), new LockFactory(new FlockStore()), $runtime ?? TestProcessRuntime::source());
        $this->manager = new BackgroundProcessManager($store, $lifecycle, $this->bgConfig, new NullLogger());
        $this->managerCreated = true;
    }

    /**
     * Create a BashTool with the configured dependencies.
     */
    private function makeBashTool(?OutputCap $cap = null): BashTool
    {
        return new BashTool(
            manager: $this->manager,
            contextAccessor: $this->contextAccessor,
            toolRuntime: $this->toolRuntime,
            logger: $this->logger,
            payloads: self::getContainer()->get(ToolPayloadStoreInterface::class),
            outputCap: $cap ?? self::getContainer()->get(OutputCap::class),
            scratch: self::getContainer()->get(SessionScratchDirectory::class),
            cli: self::getContainer()->get(HatfieldCliCommand::class),
            config: $this->bashConfig,
        );
    }

    /**
     * @return list<BackgroundProcess>
     */
    private function recordsForSession(string $sessionId): array
    {
        return static::getContainer()->get(BackgroundProcessRepository::class)
            ->createQueryBuilder('p')->where('p.sessionId = :run')->setParameter('run', $sessionId)->orderBy('p.id', 'DESC')->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
    }

    private function countProcessesHoldingMarker(string $markerPath): int
    {
        $escaped = preg_quote($markerPath, '/');
        $output = [];
        exec(\sprintf('pgrep -af %s 2>/dev/null || true', escapeshellarg($markerPath)), $output);
        $count = 0;
        foreach ($output as $line) {
            if (1 === preg_match('/'.$escaped.'/', $line) && !str_contains($line, 'pgrep -af')) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * Production-shaped execution path for invalid-argument tests: registry →
     * native resolver → ValidateToolCallArgumentsListener (with the same
     * BashToolConfig the handler uses, so BashTimeoutMax matches) →
     * FaultTolerantToolbox.
     */
    private function validationToolbox(): FaultTolerantToolbox
    {
        $validator = (new ValidatorBuilder())
            ->enableAttributeMapping()
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([
                BashTimeoutMaxValidator::class => new BashTimeoutMaxValidator($this->bashConfig),
            ]))
            ->getValidator();

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ToolCallArgumentsResolved::class, new ValidateToolCallArgumentsListener($validator));

        $registry = new ToolRegistry();
        $registry->registerTool(
            name: 'bash',
            description: 'bash',
            handler: $this->makeBashTool(),
            promptLine: 'bash',
        );

        return new FaultTolerantToolbox(new RegistryBackedToolbox(
            registry: $registry,
            argumentResolver: new RawAwareToolCallArgumentResolver(new ToolCallArgumentResolver()),
            schemaFactory: NativeToolSchemaProbe::schemaFactory(),
            eventDispatcher: $dispatcher,
        ));
    }

    private function withContext(
        string $sessionId,
        callable $callback,
        ?CancellationTokenInterface $cancellationToken = null,
    ): mixed {
        if (null === $cancellationToken) {
            $cancellationToken = $this->createStub(CancellationTokenInterface::class);
            $cancellationToken->method('isCancellationRequested')->willReturn(false);
        }

        $toolCallId = 'tc_bash';
        $stepId = 'test-model-step';
        $this->prepareTopLevelBash($sessionId, $toolCallId, $stepId);
        $context = new ToolContext(
            runId: $sessionId,
            turnNo: 1,
            toolCallId: $toolCallId,
            toolName: 'bash',
            cancellationToken: $cancellationToken,
            timeoutSeconds: 30,
            stepId: $stepId,
        );

        return $this->contextAccessor->with($context, $callback);
    }

    private function prepareTopLevelBash(
        string $sessionId,
        string $toolCallId,
        string $stepId,
        string $command = 'true',
        bool $backgrounded = false,
    ): void {
        $call = new ExecuteToolCall(
            runId: $sessionId,
            turnNo: 1,
            stepId: $stepId,
            attempt: 1,
            idempotencyKey: 'bash-'.$toolCallId,
            toolCallId: $toolCallId,
            toolName: 'bash',
            args: ['command' => $command, 'backgrounded' => $backgrounded],
            orderIndex: 0,
        );
        $batches = self::getContainer()->get(ToolBatchStoreInterface::class);
        TestToolBatchRegistration::register(new ToolBatchCollector($batches), $batches, $sessionId, 1, $stepId, [$call]);
    }

    /**
     * Run a backgrounded Bash call the way CodeModeCallRequestHandler runs a
     * script's bash() call: under the code_mode owner, through the nested executor.
     *
     * @return array<string, mixed>
     */
    private function runInScript(string $command, ?string $stepId, bool &$cancelled = false, string $callId = '1', ?CancellationTokenInterface $token = null): array
    {
        if (null === $token) {
            $token = $this->createStub(CancellationTokenInterface::class);
            $token->method('isCancellationRequested')->willReturnCallback(static function () use (&$cancelled): bool {
                return $cancelled;
            });
        }
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'bash', description: 'bash', handler: $this->makeBashTool(), promptLine: 'bash');
        $toolbox = new RegistryBackedToolbox($registry, new RawAwareToolCallArgumentResolver(new ToolCallArgumentResolver()), NativeToolSchemaProbe::schemaFactory());
        $executor = new NestedToolExecutor($this->contextAccessor, new ServiceLocator([
            'toolbox' => static fn () => $toolbox,
            'registry' => static fn () => $registry,
        ]));
        $owner = new ToolContext($this->sessionId, 1, 'tc_code_mode', 'code_mode', $token, null, 0, stepId: $stepId);
        $id = '1' === $callId ? self::SCRIPT_CALL_ID : 'code-mode-'.hash('sha256', 'invocation:'.$callId);
        $value = $this->contextAccessor->with($owner, static fn (): mixed => $executor->execute($id, 'bash', ['command' => $command, 'backgrounded' => true], $owner, $token));
        $this->assertIsArray($value);

        return $value;
    }

    /**
     * Kill any running background processes owned by this test.
     */
    private function cleanupProcesses(): void
    {
        if (!isset($this->bgConfig)) {
            return;
        }

        $bgDir = $this->bgConfig->storageDir;
        if (!is_dir($bgDir)) {
            return;
        }

        foreach (new \FilesystemIterator($bgDir, \FilesystemIterator::SKIP_DOTS) as $file) {
            if ('pid' === $file->getExtension()) {
                $pid = (int) file_get_contents((string) $file);
                if ($pid > 0 && is_dir('/proc/'.$pid)) {
                    @exec('kill -KILL -'.$pid.' 2>/dev/null');
                    @exec('kill -KILL '.$pid.' 2>/dev/null');
                }
            }
        }
    }
}

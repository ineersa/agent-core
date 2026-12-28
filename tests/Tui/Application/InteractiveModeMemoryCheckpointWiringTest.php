<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Application;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\AppResourceLocator;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Config\SessionsConfig;
use Ineersa\CodingAgent\Config\SettingsOverrideWriter;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\CodingAgent\Config\TuiTranscriptPreviewsConfig;
use Ineersa\CodingAgent\Logging\ProcessMemorySnapshotLogger;
use Ineersa\CodingAgent\Mcp\Auth\McpCredentialStorage;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\ProcessReloadState;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeErrorCaptureConfig;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeExceptionBoundary;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\SessionProviderTestFactory;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\Support\TestProcessRuntime;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\Hatfield\ExtensionApi\Session\SessionContextInterface;
use Ineersa\Tui\Application\InteractiveMode;
use Ineersa\Tui\Application\SessionInitializer;
use Ineersa\Tui\Application\SessionTui;
use Ineersa\Tui\Application\TuiSessionCompositionFactory;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\SlashCommandCatalog;
use Ineersa\Tui\CompactHeader\McpStatusSnapshotProvider;
use Ineersa\Tui\Editor\PromptEditor;
use Ineersa\Tui\Extension\TuiSessionContextDecorator;
use Ineersa\Tui\Listener\QuitListener;
use Ineersa\Tui\Listener\ReloadCommandHandler;
use Ineersa\Tui\Listener\RuntimeQuestionEventHandler;
use Ineersa\Tui\Listener\TickPollListener;
use Ineersa\Tui\Listener\TuiListenerRegistrar;
use Ineersa\Tui\Picker\McpCredentialActions;
use Ineersa\Tui\Question\QuestionOverlayPromptRenderer;
use Ineersa\Tui\Runtime\TuiRuntimeContext;
use Ineersa\Tui\Tests\Support\SessionEventsExportServiceFactory;
use Ineersa\Tui\Theme\ThemeRegistry;
use Ineersa\Tui\Transcript\TranscriptBlockFactory;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Tui\Event\QuitEvent;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * Proves throwing ProcessMemorySnapshotLogger::checkpoint cannot break
 * InteractiveMode mount / tick / switch / reload wiring through the real
 * InteractiveMode::run() path. Uses the production Tui constructor (no
 * test-only TerminalInterface injection).
 * Each case owns the suspension-based loop, without a preceding fixture's driver.
 */
#[CoversClass(InteractiveMode::class)]
#[CoversClass(ProcessMemorySnapshotLogger::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class InteractiveModeMemoryCheckpointWiringTest extends IsolatedKernelTestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            TestDirectoryIsolation::removeDirectory($dir);
        }
        $this->tempDirs = [];
        parent::tearDown();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testContextUsageIsBoundDuringIterationAndClearedOnExit(bool $throw): void
    {
        $selected = '';
        $inner = $this->createStub(SessionContextInterface::class);
        $inner->method('getSessionId')->willReturnCallback(static function () use (&$selected): string { return $selected; });
        $contextApi = new TuiSessionContextDecorator($inner);
        $calls = 0;
        $mode = $this->createInteractiveMode($this->throwingSnapshot($calls), [
            new class($contextApi, $selected, $throw) implements TuiListenerRegistrar {
                public function __construct(private TuiSessionContextDecorator $api, private string &$selected, private bool $throw)
                {
                }

                public function register(TuiRuntimeContext $context): void
                {
                    $this->selected = $context->state->sessionId;
                    $context->state->footerModel = 'bound-model';
                    Assert::assertSame('bound-model', $this->api->getContextUsage()?->model);
                    if ($this->throw) {
                        throw new \RuntimeException('binding failure fixture');
                    }
                    $context->ticks->add(static function () use ($context): ?bool {
                        $context->tui->stop();

                        return null;
                    });
                }
            },
        ], contextApi: $contextApi);
        $errorLog = $this->redirectErrorLog();
        try {
            try {
                $mode->run($this->createStub(AgentSessionClient::class));
                $this->assertFalse($throw);
            } catch (\RuntimeException $exception) {
                $this->assertTrue($throw);
                $this->assertSame('binding failure fixture', $exception->getMessage());
            }
            $this->assertNull($contextApi->getContextUsage());
        } finally {
            $this->restoreErrorLog($errorLog);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testThrowingCheckpointAllowsMountTickAndQuit(bool $selected): void
    {
        $calls = 0;
        $snapshot = $this->throwingSnapshot($calls);
        $errorLog = $this->redirectErrorLog();
        $ended = [];
        $initialPreviewState = [];
        $initialCompactState = [];
        $mode = $this->createInteractiveMode($snapshot, [
            new class($ended, $initialPreviewState, $initialCompactState, $selected) implements TuiListenerRegistrar {
                /**
                 * @param list<string> $ended
                 * @param list<bool>   $initialPreviewState
                 * @param list<bool>   $initialCompactState
                 */
                public function __construct(private array &$ended, private array &$initialPreviewState, private array &$initialCompactState, private bool $selected)
                {
                }

                public function register(TuiRuntimeContext $context): void
                {
                    $tui = $context->tui;
                    Assert::assertInstanceOf(SessionTui::class, $tui);
                    $cleanup = new \ReflectionProperty(SessionTui::class, 'removeSensitiveOverlay')->getValue($tui);
                    Assert::assertInstanceOf(\Closure::class, $cleanup);
                    $context->screen->insertOverlayAfterEditor(new TextWidget('cleanup fixture'));
                    Assert::assertTrue($context->screen->hasInputOverlay());
                    Assert::assertTrue($cleanup());
                    Assert::assertFalse($context->screen->hasInputOverlay());
                    Assert::assertFalse($cleanup(), 'Repeated cleanup with no overlays must be a no-op.');
                    $ended = &$this->ended;
                    $this->initialPreviewState[] = $context->state->transcriptDisplayState->previewableBlocksExpanded;
                    $this->initialCompactState[] = $context->state->transcriptDisplayState->compactGroups;
                    $context->lifecycle->subscribe(static function () use (&$ended): void {
                        $ended[] = 'ended';
                    });
                    $context->ticks->add(function () use ($tui, $context): ?bool {
                        if ($this->selected) {
                            $context->state->draft = false;
                            $context->state->sessionId = 'selected';
                        }
                        $tui->stop();

                        return null;
                    });
                    $context->tui->addListener(static function (QuitEvent $event) use ($tui): void {
                        $tui->stop();
                    });
                }
            },
        ]);

        $client = $this->createStub(AgentSessionClient::class);

        try {
            $exit = $mode->run(
                client: $client,
            );

            $this->assertSame(0, $exit->exitCode);
            $this->assertSame(['ended'], $ended);
            $this->assertSame([false], $initialPreviewState);
            // The transcript config carries its defaults: the session starts in compact activity.
            $this->assertSame([true], $initialCompactState);
            $this->assertGreaterThanOrEqual(2, $calls, 'Mount and shutdown checkpoints must still be attempted');
        } finally {
            $this->restoreErrorLog($errorLog);
        }
    }

    public function testThrowingCheckpointAllowsSessionSwitchContinuation(): void
    {
        $calls = 0;
        $snapshot = $this->throwingSnapshot($calls);
        $errorLog = $this->redirectErrorLog();
        $iterations = 0;
        $initialPreviewStates = [];
        $initialCompactStates = [];
        $draftIds = [];
        $mode = $this->createInteractiveMode($snapshot, [
            new class($iterations, $initialPreviewStates, $initialCompactStates, $draftIds) implements TuiListenerRegistrar {
                public function __construct(private int &$iterations, private array &$initialPreviewStates, private array &$initialCompactStates, private array &$draftIds)
                {
                }

                public function register(TuiRuntimeContext $context): void
                {
                    $tui = $context->tui;
                    $switch = $context->sessionServices->switch;
                    $this->draftIds[] = $context->state->sessionId;
                    if (2 === \count($this->draftIds)) {
                        Assert::assertNull($context->sessionStore->findSession($this->draftIds[0]));
                    }
                    $displayState = $context->state->transcriptDisplayState;
                    $this->initialPreviewStates[] = $displayState->previewableBlocksExpanded;
                    $displayState->previewableBlocksExpanded = false;
                    $this->initialCompactStates[] = $displayState->compactGroups;
                    $displayState->compactGroups = true;
                    $context->ticks->add(function () use ($tui, $switch): ?bool {
                        ++$this->iterations;
                        if (1 === $this->iterations) {
                            $switch->requestNewDraft();

                            return null;
                        }
                        $tui->stop();

                        return null;
                    });
                }
            },
            new QuitListener(),
        ], new TuiTranscriptConfig(previews: new TuiTranscriptPreviewsConfig(expandedByDefault: true), compactGroups: false));

        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->once())->method('shutdown');

        try {
            $exit = $mode->run(
                client: $client,
            );

            $this->assertSame(0, $exit->exitCode);
            $this->assertGreaterThanOrEqual(2, $iterations);
            $this->assertSame([true, true], $initialPreviewStates);
            // Each session starts in the view the transcript config asks for, not in the default one.
            $this->assertSame([false, false], $initialCompactStates);
            $this->assertCount(2, array_unique($draftIds));
            $this->assertNull(self::getContainer()->get(HatfieldSessionStore::class)->findSession($draftIds[1]));
            $this->assertGreaterThanOrEqual(3, $calls, 'Mount+shutdown on first session and mount on second must attempt checkpoints');
        } finally {
            $this->restoreErrorLog($errorLog);
        }
    }

    public function testSwitchingAwayDiscardsAnUnsubmittedTemporaryDraft(): void
    {
        $calls = 0;
        $snapshot = $this->throwingSnapshot($calls);
        $errorLog = $this->redirectErrorLog();
        $sessions = [];
        $mode = $this->createInteractiveMode($snapshot, [
            self::sessionRecorder($sessions),
            new QuitListener(),
        ]);
        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->once())->method('shutdown');

        try {
            $exit = $mode->run(client: $client, temporary: true);
        } finally {
            $this->restoreErrorLog($errorLog);
        }

        $this->assertSame(0, $exit->exitCode);
        $this->assertSame([true, false], array_column($sessions, 'temporary'));
        $this->assertSame([true, true], array_column($sessions, 'draft'));
        $store = $sessions[0]['store'];
        $this->assertNotSame($sessions[0]['id'], $sessions[1]['id']);
        $this->assertNull($store->findSession($sessions[0]['id']), 'The temporary draft the user left is gone');
        $this->assertNull($store->findSession($sessions[1]['id']), 'The ordinary draft of the final quit is discarded as before');
    }

    public function testSwitchingAwayDeletesAStartedTemporarySessionAfterItsControllerStopped(): void
    {
        $calls = 0;
        $snapshot = $this->throwingSnapshot($calls);
        $errorLog = $this->redirectErrorLog();
        $sessions = [];
        $mode = $this->createInteractiveMode($snapshot, [
            self::sessionRecorder($sessions),
            new QuitListener(),
        ]);
        $client = $this->createMock(AgentSessionClient::class);
        $client->method('start')->willReturn(new RunHandle('started-run'));
        $client->method('events')->willReturn([]);
        $client->expects($this->once())->method('shutdown')->willReturnCallback(static function () use (&$sessions): void {
            // The controller wrote into the session directory: the deletion waits for it.
            Assert::assertNotNull($sessions[0]['store']->findSession($sessions[0]['id']));
        });

        try {
            $exit = $mode->run(client: $client, request: new StartRunRequest(prompt: 'hello'), temporary: true);
        } finally {
            $this->restoreErrorLog($errorLog);
        }

        $this->assertSame(0, $exit->exitCode);
        $this->assertSame([true, false], array_column($sessions, 'temporary'));
        $this->assertSame([false, true], array_column($sessions, 'draft'));
        $store = $sessions[0]['store'];
        $this->assertNull($store->findSession($sessions[0]['id']), 'The started temporary session is deleted with its row');
        $this->assertDirectoryDoesNotExist($store->resolveSessionsBasePath().'/'.$sessions[0]['id']);
        $this->assertNull($store->findSession($sessions[1]['id']));
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function testFinalQuitHandsBackOnlyAStartedTemporarySession(bool $temporary, bool $withPrompt): void
    {
        $calls = 0;
        $snapshot = $this->throwingSnapshot($calls);
        $errorLog = $this->redirectErrorLog();
        $sessions = [];
        $mode = $this->createInteractiveMode($snapshot, [self::quittingSessionRecorder($sessions)]);
        $client = $this->createStub(AgentSessionClient::class);
        $client->method('start')->willReturn(new RunHandle('started-run'));
        $client->method('events')->willReturn([]);

        try {
            $result = $mode->run(
                client: $client,
                request: $withPrompt ? new StartRunRequest(prompt: 'hello') : null,
                temporary: $temporary,
            );
        } finally {
            $this->restoreErrorLog($errorLog);
        }

        $this->assertSame(0, $result->exitCode);
        $this->assertSame($withPrompt, !$sessions[0]['draft'], 'Only a submitted session was started');
        if ($temporary && $withPrompt) {
            // Deleting it is the caller's step, after it published SessionClosing.
            $this->assertSame($sessions[0]['id'], $result->endedTemporarySessionId);
            $this->assertNotNull($sessions[0]['store']->findSession($sessions[0]['id']));
        } else {
            $this->assertNull($result->endedTemporarySessionId);
        }
    }

    public function testShutdownSignalHandsBackTheStartedTemporarySessionAfterStoppingItsClient(): void
    {
        if (!\function_exists('posix_kill') || !\function_exists('pcntl_async_signals')) {
            $this->markTestSkipped('Requires pcntl and posix.');
        }
        $calls = 0;
        $snapshot = $this->throwingSnapshot($calls);
        $errorLog = $this->redirectErrorLog();
        $sessions = [];
        $mode = $this->createInteractiveMode($snapshot, [self::signalExitRecorder($sessions)]);
        $client = $this->createMock(AgentSessionClient::class);
        $client->method('start')->willReturn(new RunHandle('started-run'));
        $client->method('events')->willReturn([]);
        $client->expects($this->once())->method('shutdown');

        try {
            $result = $mode->run(client: $client, request: new StartRunRequest(prompt: 'hello'), temporary: true);
        } finally {
            $this->restoreErrorLog($errorLog);
        }

        $this->assertSame(0, $result->exitCode);
        // Stopping the client cleared the extension selection; the session state still knows the session.
        $this->assertSame($sessions[0]['id'], $result->endedTemporarySessionId);
        $this->assertNotNull($sessions[0]['store']->findSession($sessions[0]['id']));
    }

    public function testSwitchingAwayContinuesWhenRetentionAlreadyRemovedTheTemporarySession(): void
    {
        $calls = 0;
        $snapshot = $this->throwingSnapshot($calls);
        $errorLog = $this->redirectErrorLog();
        $sessions = [];
        $mode = $this->createInteractiveMode($snapshot, [
            self::sessionRecorder($sessions, removeFirstRow: true),
            new QuitListener(),
        ]);
        $client = $this->createMock(AgentSessionClient::class);
        $client->method('start')->willReturn(new RunHandle('started-run'));
        $client->method('events')->willReturn([]);
        $client->expects($this->once())->method('shutdown');

        try {
            $result = $mode->run(client: $client, request: new StartRunRequest(prompt: 'hello'), temporary: true);
        } finally {
            $this->restoreErrorLog($errorLog);
        }

        $this->assertSame(0, $result->exitCode);
        $this->assertCount(2, $sessions, 'The requested session still starts');
        $this->assertNull($result->endedTemporarySessionId);
    }

    public function testThrowingCheckpointAllowsReloadExitBranch(): void
    {
        $calls = 0;
        $snapshot = $this->throwingSnapshot($calls);
        $draftId = '';
        $mode = $this->createInteractiveMode($snapshot, [
            new class($draftId) implements TuiListenerRegistrar {
                public function __construct(private string &$draftId)
                {
                }

                public function register(TuiRuntimeContext $context): void
                {
                    $this->draftId = $context->state->sessionId;
                    $handler = new ReloadCommandHandler($context->sessionServices->switch, $context->state, $context->screen, $context->sessionServices->questionCoordinator);
                    $context->ticks->add(static function () use ($handler): ?bool {
                        $handler->handle(new SlashCommand('reload', '', '/reload'));

                        return null;
                    });
                }
            },
        ]);

        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->once())->method('shutdown');

        try {
            ProcessReloadState::consume();
            $errorLog = $this->redirectErrorLog();
            $exit = $mode->run(
                client: $client,
            );
            $this->assertSame(ProcessReloadState::EXIT_CODE, $exit->exitCode);
            $this->assertSame('', ProcessReloadState::consume()?->sessionId);
            $this->assertNull(self::getContainer()->get(HatfieldSessionStore::class)->findSession($draftId));
            $this->assertGreaterThanOrEqual(2, $calls);
        } finally {
            if (isset($errorLog)) {
                $this->restoreErrorLog($errorLog);
            }
            ProcessReloadState::consume();
        }
    }

    #[TestWith(['SIGTERM', 'SIGTERM'])]
    #[TestWith(['SIGINT', 'SIGINT'])]
    #[TestWith(['SIGHUP', 'SIGHUP'])]
    public function testShutdownSignalLogsItsLabelAndHandsBackTheStartedTemporarySession(string $signalName, string $expectedLabel): void
    {
        if (!\function_exists('posix_kill') || !\function_exists('pcntl_async_signals')) {
            $this->markTestSkipped('Requires pcntl and posix.');
        }
        $signal = match ($signalName) {
            'SIGTERM' => \SIGTERM,
            'SIGINT' => \SIGINT,
            'SIGHUP' => \SIGHUP,
            default => throw new \InvalidArgumentException('Unsupported shutdown signal '.$signalName),
        };
        $calls = 0;
        $snapshot = $this->throwingSnapshot($calls);
        $errorLog = $this->redirectErrorLog();
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: \Stringable|string, context: array<string, mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };
        $sessions = [];
        $mode = $this->createInteractiveMode($snapshot, [self::signalExitRecorder($sessions, $signal)], logger: $logger);
        $client = $this->createMock(AgentSessionClient::class);
        $client->method('start')->willReturn(new RunHandle('started-run'));
        $client->method('events')->willReturn([]);
        $client->expects($this->once())->method('shutdown');

        try {
            $result = $mode->run(client: $client, request: new StartRunRequest(prompt: 'hello'), temporary: true);
        } finally {
            $this->restoreErrorLog($errorLog);
        }

        $this->assertSame(0, $result->exitCode);
        $this->assertSame($sessions[0]['id'], $result->endedTemporarySessionId);
        $this->assertNotNull($sessions[0]['store']->findSession($sessions[0]['id']));
        $signalRecords = array_values(array_filter($logger->records, static fn (array $record): bool => 'signal_exit' === ($record['context']['event_type'] ?? null)));
        $this->assertCount(1, $signalRecords);
        $this->assertSame($expectedLabel, $signalRecords[0]['context']['signal']);
    }

    /**
     * Records every composed session, switches away after the first and quits on the second.
     *
     * @param list<array{id: string, temporary: bool, draft: bool, store: HatfieldSessionStore}> $sessions
     */
    private static function sessionRecorder(array &$sessions, bool $removeFirstRow = false): TuiListenerRegistrar
    {
        return new class($sessions, $removeFirstRow) implements TuiListenerRegistrar {
            public function __construct(private array &$sessions, private bool $removeFirstRow)
            {
            }

            public function register(TuiRuntimeContext $context): void
            {
                $tui = $context->tui;
                $switch = $context->sessionServices->switch;
                $this->sessions[] = [
                    'id' => $context->state->sessionId,
                    'temporary' => $context->state->temporary,
                    'draft' => $context->state->draft,
                    'store' => $context->sessionStore,
                ];
                $context->ticks->add(function () use ($tui, $switch, $context): ?bool {
                    if (2 > \count($this->sessions)) {
                        if ($this->removeFirstRow) {
                            // Retention removed the idle session while its TUI stayed open.
                            $context->sessionStore->deleteSession($context->state->sessionId);
                        }
                        $switch->requestNewDraft();

                        return null;
                    }
                    $tui->stop();

                    return null;
                });
            }
        };
    }

    /**
     * Records the composed session and quits on its first tick.
     *
     * @param list<array{id: string, draft: bool, store: HatfieldSessionStore}> $sessions
     */
    private static function quittingSessionRecorder(array &$sessions): TuiListenerRegistrar
    {
        return new class($sessions) implements TuiListenerRegistrar {
            public function __construct(private array &$sessions)
            {
            }

            public function register(TuiRuntimeContext $context): void
            {
                $this->sessions[] = ['id' => $context->state->sessionId, 'draft' => $context->state->draft, 'store' => $context->sessionStore];
                $context->ticks->add(static function () use ($context): ?bool {
                    $context->tui->stop();

                    return null;
                });
            }
        };
    }

    /**
     * Records the composed session and raises the process's shutdown signal on its first tick.
     * InteractiveMode only records the signal; its own tick handler then stops the TUI.
     *
     * @param list<array{id: string, store: HatfieldSessionStore}> $sessions
     */
    private static function signalExitRecorder(array &$sessions, int $signal = \SIGINT): TuiListenerRegistrar
    {
        return new class($sessions, $signal) implements TuiListenerRegistrar {
            public function __construct(private array &$sessions, private int $signal)
            {
            }

            public function register(TuiRuntimeContext $context): void
            {
                $this->sessions[] = ['id' => $context->state->sessionId, 'store' => $context->sessionStore];
                $context->ticks->add(function (): ?bool {
                    posix_kill(getmypid(), $this->signal);

                    return null;
                });
            }
        };
    }

    /**
     * @param list<TuiListenerRegistrar> $extraRegistrars
     */
    private function createInteractiveMode(
        ProcessMemorySnapshotLogger $snapshot,
        array $extraRegistrars,
        TuiTranscriptConfig $transcript = new TuiTranscriptConfig(),
        ?TuiSessionContextDecorator $contextApi = null,
        ?AbstractLogger $logger = null,
    ): InteractiveMode {
        $cwd = TestDirectoryIsolation::createProjectTempDir('interactive-mem-');
        $this->tempDirs[] = $cwd;
        TestDirectoryIsolation::ensureDirectory($cwd.'/.hatfield');
        $appConfig = new AppConfig(
            tui: new TuiConfig(theme: 'nord', transcript: $transcript),
            logging: new LoggingConfig(),
            sessions: new SessionsConfig(),
            cwd: $cwd,
        );
        $sessionStore = new HatfieldSessionStore(
            $appConfig,
            self::getContainer()->get(EntityManagerInterface::class),
            dispatcher: new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));
        $historyProvider = SessionProviderTestFactory::history($sessionStore);
        $modelResolver = new ModelResolver($appConfig, $sessionStore, new NullLogger());
        $modelService = new ModelSelectionService(
            $appConfig,
            $modelResolver,
            new SettingsOverrideWriter(
                new SettingsPathResolver($cwd),
                PropertyAccess::createPropertyAccessor(),
                new Filesystem(),
            ),
            $sessionStore,
        );
        $sessionInit = new SessionInitializer($sessionStore, new TranscriptBlockFactory(), $modelService, $modelResolver);
        $composition = new TuiSessionCompositionFactory(
            eventDispatcher: new EventDispatcher(),
            commandCatalog: new SlashCommandCatalog(),
            denormalizer: SubagentProgressSerializerTestSupport::denormalizer(),
            boundary: new RuntimeExceptionBoundary(new RuntimeErrorCaptureConfig(), new NullLogger()),
            sessionTranscriptProvider: SessionProviderTestFactory::transcripts($this->createStub(RunHistorySourceProviderInterface::class)),
            modelService: $modelService,
            modelResolver: $modelResolver,
            appConfig: $appConfig,
            logger: new NullLogger(),
            sessionStore: $sessionStore,
            historyProvider: $historyProvider,
            childSnapshotProvider: SessionProviderTestFactory::childSnapshots($this->createStub(EventStoreInterface::class)),
            childEventsPathResolver: new SessionAgentArtifactPathResolver($sessionStore),
            exportService: SessionEventsExportServiceFactory::create(),
            runtimeQuestionEventHandler: new RuntimeQuestionEventHandler(),
            questionPromptRenderer: new QuestionOverlayPromptRenderer(),
            mcpStatusProvider: new McpStatusSnapshotProvider($this->createStub(McpToolCatalogStoreInterface::class), TestMcpConfigLoaderFactory::create(new SettingsPathResolver(__DIR__, __DIR__), __DIR__)),
            mcpCredentials: new McpCredentialActions(TestMcpConfigLoaderFactory::create(new SettingsPathResolver(__DIR__, __DIR__), __DIR__), new McpCredentialStorage(new SettingsPathResolver(__DIR__, __DIR__), new Filesystem())),
            runtimeProcess: TestProcessRuntime::source(),
        );
        $themeRegistry = new ThemeRegistry(
            $appConfig,
            new AppResourceLocator(ProjectDir::get()),
            new NullLogger(),
        );

        return new InteractiveMode(
            sessionStore: $sessionStore,
            themeRegistry: $themeRegistry,
            sessionInit: $sessionInit,
            listenerRegistrars: [
                new TickPollListener(new RuntimeQuestionEventHandler(), $snapshot),
                ...$extraRegistrars,
            ],
            promptEditor: new PromptEditor(),
            blockFactory: new TranscriptBlockFactory(),
            logger: $logger ?? new NullLogger(),
            appConfig: $appConfig,
            commandCatalog: new SlashCommandCatalog(),
            catalogRegistrars: [],
            compositionFactory: $composition,
            memorySnapshotLogger: $snapshot,
            extensionSessionContext: $contextApi ?? new TuiSessionContextDecorator($this->createStub(SessionContextInterface::class)),
        );
    }

    private function throwingSnapshot(int &$calls): ProcessMemorySnapshotLogger
    {
        $logger = new class($calls) extends AbstractLogger {
            public function __construct(private int &$calls)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                ++$this->calls;
                throw new \RuntimeException('checkpoint sink unavailable');
            }
        };

        return new ProcessMemorySnapshotLogger($logger);
    }

    /**
     * @return array{previous: string|false, path: string}
     */
    private function redirectErrorLog(): array
    {
        $previous = \ini_get('error_log');
        $dir = TestDirectoryIsolation::createProjectTempDir('mem-err-');
        $this->tempDirs[] = $dir;
        $path = $dir.'/error.log';
        ini_set('error_log', $path);

        return ['previous' => $previous, 'path' => $path];
    }

    /**
     * @param array{previous: string|false, path: string} $redirect
     */
    private function restoreErrorLog(array $redirect): void
    {
        ini_set('error_log', false === $redirect['previous'] ? '' : $redirect['previous']);
    }
}

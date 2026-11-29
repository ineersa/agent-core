<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\Ai\HatfieldModelCatalog;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\ImageToolConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Config\SessionsConfig;
use Ineersa\CodingAgent\Config\SettingsOverrideWriter;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Entity\HatfieldSession;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeExceptionBoundary;
use Ineersa\CodingAgent\Runtime\Contract\SessionTranscriptProviderInterface;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\TranscriptProjectorInterface;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptChangeSet;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Tui\Command\CommandMetadata;
use Ineersa\Tui\Command\CommandParser;
use Ineersa\Tui\Command\DispatchRuntime;
use Ineersa\Tui\Command\NoOp;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\SlashCommandCatalog;
use Ineersa\Tui\Command\SlashCommandHandler;
use Ineersa\Tui\Command\SlashCommandRegistry;
use Ineersa\Tui\Command\SubagentLiveInputPolicy;
use Ineersa\Tui\Command\SubmissionRouter;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\Editor\PromptEditor;
use Ineersa\Tui\ImagePaste\PastedImagePendingDTO;
use Ineersa\Tui\ImagePaste\PastedImageSubmissionService;
use Ineersa\Tui\ImagePaste\PastedImageValidationService;
use Ineersa\Tui\Listener\CompactCommandHandler;
use Ineersa\Tui\Listener\FooterStateInitializer;
use Ineersa\Tui\Listener\PendingModelSelection;
use Ineersa\Tui\Listener\PromptHistory;
use Ineersa\Tui\Listener\SubmitListener;
use Ineersa\Tui\Question\QuestionCoordinator;
use Ineersa\Tui\Question\QuestionKind;
use Ineersa\Tui\Question\QuestionRequest;
use Ineersa\Tui\Runtime\RunActivityStateEnum;
use Ineersa\Tui\Runtime\RuntimeEventPoller;
use Ineersa\Tui\Runtime\TuiRuntimeEventApplier;
use Ineersa\Tui\Runtime\TuiSessionLifecycleDispatcher;
use Ineersa\Tui\Runtime\TuiSessionLifecycleEventTypeEnum;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Transcript\TranscriptBlockFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Tui\Event\SubmitEvent;
use Symfony\Component\Tui\Tui;

final class SubmitListenerDispatchRuntimeTest extends TestCase
{
    use TuiRuntimeContextBuilderTrait;

    private TuiSessionState $state;
    /** @var AgentSessionClient&MockObject */
    private AgentSessionClient $client;
    private TestLogger $logger;
    private SlashCommandCatalog $catalog;
    private SubmissionRouter $router;
    private QuestionCoordinator $questionCoordinator;
    private string $tempCwd;

    protected function setUp(): void
    {
        $this->tempCwd = TestDirectoryIsolation::createOsTempDir('hatfield-dispatch');

        $this->state = new TuiSessionState('test-session');
        $this->client = $this->createMock(AgentSessionClient::class);
        $this->logger = new TestLogger();
        $this->questionCoordinator = new QuestionCoordinator();

        // Build a catalog with a template command returning DispatchRuntime
        $this->catalog = new SlashCommandCatalog();
        $this->catalog->register(
            new CommandMetadata(
                name: 'review',
                description: 'Review code',
                usage: '/review <args>',
                acceptsArguments: true,
            ),
            new class implements SlashCommandHandler {
                public function handle(SlashCommand $command): DispatchRuntime
                {
                    return new DispatchRuntime($command->originalText);
                }
            },
        );

        $parser = new CommandParser();
        $this->router = new SubmissionRouter($parser, new SlashCommandRegistry($this->catalog));
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tempCwd);
        parent::tearDown();
    }

    // ── DispatchRuntime starts new run ─────────────────────────────

    #[Test]
    public function bootstrapBlocksTypedExecutionUntilSessionReadyWithoutLosingTheDraft(): void
    {
        $this->state->handle = new RunHandle('run-1', 'bootstrapping', 'request');
        $this->state->sessionReady = false;
        $this->state->activity = RunActivityStateEnum::Completed;
        $this->client->expects($this->never())->method('start');
        $this->client->expects($this->never())->method('shellExecute');
        $commands = [];
        $this->client->expects($this->once())->method('send')->willReturnCallback(static function (string $runId, UserCommand $command) use (&$commands): void {
            $commands[] = $command;
        });
        $harness = new VirtualTuiHarness(sessionId: 'test-session');
        foreach (['A typed prompt', '/review pending', '!pwd'] as $text) {
            $this->dispatchSubmit($text, screen: $harness->screen());
            $this->assertSame($text, $harness->screen()->promptEditor()->getText());
            $this->assertSame([], $commands);
        }
        $this->state->sessionReady = true;
        $this->dispatchSubmit('Ready now', screen: $harness->screen());
        $this->assertCount(1, $commands);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function restoreAllowedCommandSpellings(): iterable
    {
        foreach (['/exit', '/quit', '/q', '/resume', '/r', '/r some-session', '/new', '/reload'] as $text) {
            yield $text => [$text];
        }
    }

    #[Test]
    #[DataProvider('restoreAllowedCommandSpellings')]
    public function restoreAllowedCommandsRunThroughEveryAliasDuringBootstrap(string $text): void
    {
        $this->state->handle = new RunHandle('run-1', 'bootstrapping', 'request');
        $this->state->sessionReady = false;
        $this->client->expects($this->never())->method('send');
        $this->client->expects($this->never())->method('start');

        $handled = [];
        $recorder = new class($handled) implements SlashCommandHandler {
            /** @param list<string> $handled */
            public function __construct(private array &$handled)
            {
            }

            public function handle(SlashCommand $command): NoOp
            {
                $this->handled[] = $command->originalText;

                return new NoOp();
            }
        };
        $registry = new SlashCommandRegistry($this->catalog);
        foreach (['exit', 'resume', 'new', 'reload'] as $name) {
            $registry->bind($name, $recorder);
        }

        $harness = new VirtualTuiHarness(sessionId: 'test-session');
        $this->dispatchSubmit($text, router: new SubmissionRouter(new CommandParser(), $registry), screen: $harness->screen());

        $this->assertSame([$text], $handled);
        $this->assertSame('', $harness->screen()->promptEditor()->getText());
    }

    #[Test]
    public function dispatchRuntimeStartsNewRunWhenNoHandle(): void
    {
        $this->state->handle = null;
        $this->state->sessionId = 'test-session';
        $this->state->activity = RunActivityStateEnum::Idle;

        $expectedHandle = new RunHandle('run-1');

        $this->client->expects($this->once())
            ->method('start')
            ->with($this->callback(static function (StartRunRequest $req): bool {
                return '/review foo bar' === $req->prompt;
            }))
            ->willReturn($expectedHandle);

        $this->dispatchSubmit('/review foo bar');

        $this->assertSame($expectedHandle, $this->state->handle);
        $this->assertSame(RunActivityStateEnum::Starting, $this->state->activity);
    }

    #[Test]
    public function dispatchRuntimeSetsPromptInRequest(): void
    {
        $this->state->handle = null;
        $this->state->sessionId = 'test-session';
        $this->state->activity = RunActivityStateEnum::Idle;

        $this->client->expects($this->once())
            ->method('start')
            ->with($this->callback(static function (StartRunRequest $req): bool {
                return '/review expanded-target' === $req->prompt;
            }))
            ->willReturn(new RunHandle('run-1'));

        $this->dispatchSubmit('/review expanded-target');

        $this->assertNotNull($this->state->request);
        $this->assertSame('/review expanded-target', $this->state->request->prompt);
    }

    // ── DispatchRuntime sends steer while active ────────────────────

    #[Test]
    public function dispatchRuntimeSendsSteerWhileActive(): void
    {
        $this->state->handle = new RunHandle('run-1');
        $this->state->activity = RunActivityStateEnum::Running;
        $this->state->sessionId = 'test-session';

        $this->client->expects($this->once())
            ->method('send')
            ->with(
                'run-1',
                $this->callback(static function (UserCommand $cmd): bool {
                    return UserCommandTypeEnum::Steer === $cmd->type && '/review foo' === $cmd->text;
                }),
            );

        $this->dispatchSubmit('/review foo');
    }

    #[Test]
    public function dispatchRuntimeSendsSteerWhileStarting(): void
    {
        $this->state->handle = new RunHandle('run-1');
        $this->state->activity = RunActivityStateEnum::Starting;
        $this->state->sessionId = 'test-session';

        $this->client->expects($this->once())
            ->method('send')
            ->with('run-1', $this->callback(static function (UserCommand $cmd): bool {
                return UserCommandTypeEnum::Steer === $cmd->type;
            }));

        $this->dispatchSubmit('/review steer');
    }

    #[Test]
    #[DataProvider('compactionQueueStates')]
    public function normalPromptQueuesWhileCompactionIsRequestedOrActive(RunActivityStateEnum $activity, bool $pending): void
    {
        $this->state->handle = new RunHandle('run-1');
        $this->state->activity = $activity;
        $this->state->isCompacting = $pending;
        $this->state->sessionId = 'test-session';

        $this->client->expects($this->never())->method('send');

        $harness = new VirtualTuiHarness(sessionId: 'test-session');
        $screen = $this->dispatchSubmit('Run the checks after compaction', screen: $harness->screen());

        $this->assertSame(['Run the checks after compaction'], $this->state->queuedFollowUps);
        $this->assertSame('Message queued — waiting for compaction to complete...', $screen->workingMessage());
        $this->assertStringContainsString('⏳ Run the checks after compaction', $harness->plainScreenText());
    }

    /** @return iterable<string, array{RunActivityStateEnum, bool}> */
    public static function compactionQueueStates(): iterable
    {
        yield 'backend compaction active' => [RunActivityStateEnum::Compacting, false];
        yield 'manual request pending after cancellation' => [RunActivityStateEnum::Cancelled, true];
    }

    #[Test]
    public function pendingCompactionPreservesTwoSubmittedPromptsAndDispatchesThemInOrder(): void
    {
        $this->state->handle = new RunHandle('run-1');
        $this->state->activity = RunActivityStateEnum::Running;
        $this->state->isCompacting = true;
        $harness = new VirtualTuiHarness(sessionId: 'test-session');
        $sent = [];
        $this->client->expects($this->exactly(2))->method('send')
            ->willReturnCallback(static function (string $runId, UserCommand $command) use (&$sent): void {
                $sent[] = [$runId, $command->type, $command->text];
            });
        $this->client->expects($this->once())->method('events')->willReturn([
            new RuntimeEvent('compaction.completed', 'run-1', 10),
        ]);

        $this->dispatchSubmit('Add regression tests.', screen: $harness->screen());
        $this->dispatchSubmit('Also update the docs.', screen: $harness->screen());
        $this->assertSame([], $sent);
        $this->assertStringContainsString('Add regression tests.', $harness->plainScreenText());
        $this->assertStringContainsString('Also update the docs.', $harness->plainScreenText());

        $projector = $this->createStub(TranscriptProjectorInterface::class);
        $projector->method('drainChanges')->willReturn(TranscriptChangeSet::incremental([]));
        $poller = new RuntimeEventPoller(
            new TuiRuntimeEventApplier($projector, SubagentProgressSerializerTestSupport::denormalizer()),
            $this->logger,
            new RuntimeExceptionBoundary($this->createStub(EventDispatcherInterface::class)),
            $this->createStub(SessionTranscriptProviderInterface::class),
        );
        $poller->poll($this->state, $this->client);

        $this->assertSame([
            ['run-1', UserCommandTypeEnum::FollowUp, 'Add regression tests.'],
            ['run-1', UserCommandTypeEnum::FollowUp, 'Also update the docs.'],
        ], $sent);
    }

    #[Test]
    #[DataProvider('failedOriginCompactionOutcomes')]
    public function failedSessionMaintenanceDispatchesOnlyFreshInput(RuntimeEvent $first, ?RuntimeEvent $completion): void
    {
        $this->state->handle = new RunHandle('run-1');
        $this->state->activity = RunActivityStateEnum::Failed;
        $this->state->pendingEditorRestoreText = 'Previously restored input';
        $this->client->expects($this->once())->method('compact')->with('run-1', null);
        $request = (new CompactCommandHandler($this->client, $this->state))
            ->handle(new SlashCommand('compact', '', '/compact'));
        $this->assertInstanceOf(TranscriptMessage::class, $request);
        $this->assertSame('Compaction requested.', $request->text);
        $sent = [];
        $this->client->expects($this->once())->method('send')
            ->willReturnCallback(static function (string $runId, UserCommand $command) use (&$sent): void {
                $sent[] = [$command->type, $command->text];
            });
        $this->client->expects($this->exactly(null !== $completion ? 3 : 2))->method('events')
            ->willReturnOnConsecutiveCalls([$first], null !== $completion ? [$completion] : [], []);
        $harness = new VirtualTuiHarness(sessionId: 'test-session');
        $this->dispatchSubmit('Continue after compaction.', screen: $harness->screen());
        $this->assertSame([], $sent);
        $this->assertStringContainsString('Continue after compaction.', $harness->plainScreenText());

        $projector = $this->createStub(TranscriptProjectorInterface::class);
        $projector->method('drainChanges')->willReturn(TranscriptChangeSet::incremental([]));
        $poller = new RuntimeEventPoller(
            new TuiRuntimeEventApplier($projector, SubagentProgressSerializerTestSupport::denormalizer()),
            $this->logger,
            new RuntimeExceptionBoundary($this->createStub(EventDispatcherInterface::class)),
            $this->createStub(SessionTranscriptProviderInterface::class),
        );
        $poller->poll($this->state, $this->client);
        if (null !== $completion) {
            $this->assertSame(RunActivityStateEnum::Compacting, $this->state->activity);
            $this->assertSame([], $sent);
            $this->state->lastPoll = 0.0;
            $poller->poll($this->state, $this->client);
        }
        $this->assertSame([[UserCommandTypeEnum::FollowUp, 'Continue after compaction.']], $sent);
        $this->assertSame([], $this->state->queuedFollowUps);
        $this->assertSame('Previously restored input', $this->state->pendingEditorRestoreText);
        $this->assertSame(RunActivityStateEnum::Starting, $this->state->activity);
        $this->assertFalse($this->state->isCompacting);
        $this->state->lastPoll = 0.0;
        $poller->poll($this->state, $this->client);
        $this->assertCount(1, $sent);
    }

    /** @return iterable<string, array{RuntimeEvent, ?RuntimeEvent}> */
    public static function failedOriginCompactionOutcomes(): iterable
    {
        yield 'backend starts and completes manual maintenance' => [
            new RuntimeEvent('compaction.started', 'run-1', 10, ['trigger' => 'manual']),
            new RuntimeEvent('compaction.completed', 'run-1', 11),
        ];
        yield 'rejected before starting' => [
            new RuntimeEvent('command.rejected', 'run-1', 10, ['commandType' => 'compact', 'reason' => 'Command rejected.']), null,
        ];
        yield 'preparation fails before starting' => [
            new RuntimeEvent('compaction.failed', 'run-1', 10, ['error' => 'Preparation failed.']), null,
        ];
    }

    #[Test]
    public function queuedCompactionMessageSurvivesImmediateRenderFailure(): void
    {
        $this->state->handle = new RunHandle('run-1');
        $this->state->activity = RunActivityStateEnum::Compacting;

        $tui = $this->getMockBuilder(Tui::class)
            ->onlyMethods(['processRender'])
            ->getMock();
        $renderCount = 0;
        $tui->expects($this->exactly(2))
            ->method('processRender')
            ->willReturnCallback(static function () use (&$renderCount): void {
                ++$renderCount;
                if (2 === $renderCount) {
                    throw new \RuntimeException('terminal unavailable');
                }
            });
        $this->client->expects($this->never())->method('send');

        $this->dispatchSubmit('Run the checks after compaction', tui: $tui);

        $this->assertSame(['Run the checks after compaction'], $this->state->queuedFollowUps);
        $this->assertSame(RunActivityStateEnum::Compacting, $this->state->activity);
        $this->assertSame([], $this->state->transcript);
        $this->assertSame('warning', $this->logger->records[0]['level']);
        $this->assertSame('submit_listener.render_failed', $this->logger->records[0]['message']);
        $this->assertSame('queued_message', $this->logger->records[0]['context']['render_reason']);
        $this->assertSame('submit_listener.render_failed', $this->logger->records[0]['context']['event_type']);
        $this->assertSame('terminal unavailable', $this->logger->records[0]['context']['exception']->getMessage());
    }

    // ── DispatchRuntime sends follow_up while idle/completed ────────

    #[Test]
    public function dispatchRuntimeSendsFollowUpWhileCompleted(): void
    {
        $this->state->handle = new RunHandle('run-1');
        $this->state->activity = RunActivityStateEnum::Completed;
        $this->state->sessionId = 'test-session';

        $this->client->expects($this->once())
            ->method('send')
            ->with(
                'run-1',
                $this->callback(static function (UserCommand $cmd): bool {
                    return UserCommandTypeEnum::FollowUp === $cmd->type && '/review follow' === $cmd->text;
                }),
            );

        $this->dispatchSubmit('/review follow');

        // Activity transitions to Starting after follow_up
        $this->assertSame(RunActivityStateEnum::Starting, $this->state->activity);
    }

    #[Test]
    public function dispatchRuntimeSendsFollowUpWhileIdle(): void
    {
        $this->state->handle = new RunHandle('run-1');
        $this->state->activity = RunActivityStateEnum::Idle;
        $this->state->sessionId = 'test-session';

        $this->client->expects($this->once())
            ->method('send')
            ->with('run-1', $this->callback(static function (UserCommand $cmd): bool {
                return UserCommandTypeEnum::FollowUp === $cmd->type;
            }));

        $this->dispatchSubmit('/review idle');
    }

    // ── Runtime error handling ─────────────────────────────────────

    #[Test]
    public function dispatchRuntimeErrorSetsFailedState(): void
    {
        $this->state->handle = null;
        $this->state->sessionId = 'test-session';
        $this->state->activity = RunActivityStateEnum::Idle;

        $this->client->expects($this->once())
            ->method('start')
            ->willThrowException(new \RuntimeException('Connection lost'));

        $screen = $this->dispatchSubmit('/review error');

        $this->assertSame(RunActivityStateEnum::Failed, $this->state->activity);
    }

    #[Test]
    public function dispatchRuntimeErrorAddsErrorBlock(): void
    {
        $this->state->handle = null;
        $this->state->sessionId = 'test-session';
        $this->state->activity = RunActivityStateEnum::Idle;

        $this->client->expects($this->once())
            ->method('start')
            ->willThrowException(new \RuntimeException('Connection lost'));

        $screen = $this->dispatchSubmit('/review error');

        $this->assertNotEmpty($this->state->transcript);
        $lastBlock = $this->state->transcript[\count($this->state->transcript) - 1];
        $this->assertStringContainsString('Runtime error:', $lastBlock->text);
        $this->assertStringContainsString('Connection lost', $lastBlock->text);
    }

    #[Test]
    public function dispatchRuntimeErrorSetsFailedActivity(): void
    {
        $this->state->handle = null;
        $this->state->sessionId = 'test-session';
        $this->state->activity = RunActivityStateEnum::Idle;

        $this->client->expects($this->once())
            ->method('start')
            ->willThrowException(new \RuntimeException('Boom'));

        $this->dispatchSubmit('/review error');

        // The SubmitListener sets activity to Failed and adds an error
        // transcript block on runtime exceptions. The working message
        // is also cleared but there is no public ChatScreen API to query
        // it directly — the visual outcome is covered by the combination
        // of Failed state (this test) + error block (dispatchRuntimeErrorAddsErrorBlock).
        $this->assertSame(RunActivityStateEnum::Failed, $this->state->activity);
    }

    // ── Draft session promotion for DispatchRuntime ─────────────

    #[Test]
    #[AllowMockObjectsWithoutExpectations]
    public function dispatchRuntimePromotesDraftSession(): void
    {
        $this->state->sessionId = '';
        $this->state->handle = null;
        $this->state->activity = RunActivityStateEnum::Idle;

        // Set up a mock EntityManager that simulates auto-increment ID
        // assignment on flush(), so createSession() can return a real ID
        // without requiring a full SQLite database.
        $nextId = 1;
        $persisted = null;
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function ($entity) use (&$persisted) {
            $persisted = $entity;
        });
        $em->method('flush')->willReturnCallback(static function () use (&$persisted, &$nextId) {
            if ($persisted instanceof HatfieldSession) {
                $persisted->id = $nextId++;
                $persisted = null;
            }
        });
        // find() returns null (no existing sessions)
        $em->method('find')->willReturn(null);

        $sessionStore = new HatfieldSessionStore(
            appConfig: new AppConfig(
                tui: new TuiConfig(theme: 'default'),
                logging: new LoggingConfig(),
                sessions: new SessionsConfig(),
                cwd: $this->tempCwd,
            ),
            entityManager: $em,
            dispatcher: new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));

        $this->client->expects($this->once())
            ->method('start')
            ->with($this->callback(static function (StartRunRequest $req): bool {
                return '/review draft' === $req->prompt;
            }))
            ->willReturn(new RunHandle('draft-run-1'));

        $screen = $this->dispatchSubmit('/review draft', $sessionStore);

        $this->assertNotSame('', $this->state->sessionId, 'Draft sessionId should be promoted');
        $this->assertSame(RunActivityStateEnum::Starting, $this->state->activity);
        $this->assertNotNull($this->state->handle);
    }

    #[Test]
    #[AllowMockObjectsWithoutExpectations]
    public function draftModelSelectionSurvivesFirstSubmitIntoStartRequest(): void
    {
        // Picker/slash/Ctrl+P must update the pending draft request through
        // PendingModelSelection so first submit starts that model, not a
        // stale AppConfig default.
        $this->state->sessionId = '';
        $this->state->handle = null;
        $this->state->activity = RunActivityStateEnum::Idle;
        $this->state->request = null;

        $appConfig = self::footerAppConfig($this->tempCwd);
        $homeDir = $this->tempCwd.'/home';
        $settingsDir = $homeDir.'/.hatfield';
        TestDirectoryIsolation::ensureDirectory($settingsDir);
        $this->assertSame($settingsDir, realpath($settingsDir));
        $settingsPath = $settingsDir.'/settings.yaml';
        $this->assertFileDoesNotExist($settingsPath);
        $this->assertFalse(is_link($settingsPath));
        file_put_contents($settingsPath, "tui:\n    theme: default\n");
        $pathResolver = new SettingsPathResolver($this->tempCwd, $homeDir);
        $homeWriter = new SettingsOverrideWriter(
            $pathResolver,
            PropertyAccess::createPropertyAccessor(),
            new Filesystem(),
        );

        $nextId = 1;
        $entityById = [];
        $persisted = null;
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function ($entity) use (&$persisted): void {
            $persisted = $entity;
        });
        $em->method('flush')->willReturnCallback(
            static function () use (&$persisted, &$nextId, &$entityById): void {
                if ($persisted instanceof HatfieldSession) {
                    $persisted->id = $nextId++;
                    $entityById[(string) $persisted->id] = $persisted;
                    $persisted = null;
                }
            },
        );
        $em->method('find')->willReturnCallback(
            static fn (string $class, mixed $id): ?HatfieldSession => $entityById[(string) $id] ?? null,
        );

        $sessionStore = new HatfieldSessionStore(
            appConfig: $appConfig,
            entityManager: $em,
            dispatcher: new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));
        $modelService = new ModelSelectionService(
            $appConfig,
            new ModelResolver($appConfig, $sessionStore, new NullLogger()),
            $homeWriter,
            $sessionStore,
        );

        $selected = AiModelReference::tryParse('llama_cpp_test/test');
        $this->assertNotNull($selected);
        PendingModelSelection::updateModel($modelService, $selected, $this->state);
        $this->assertSame('llama_cpp_test/test', $this->state->request?->model);

        $startedModel = null;
        $this->client->expects($this->once())
            ->method('start')
            ->willReturnCallback(
                static function (StartRunRequest $req) use (&$startedModel, &$entityById): RunHandle {
                    $startedModel = $req->model;
                    $entity = $entityById[$req->runId] ?? null;
                    \assert(null !== $entity);
                    $entity->model = $req->model;
                    $entity->reasoning = $req->reasoning ?? 'off';

                    return new RunHandle('draft-run-selected');
                },
            );

        $this->dispatchSubmit('/review selected-model', $sessionStore);

        $this->assertSame('llama_cpp_test/test', $startedModel, 'First submit must start the draft-selected model');
        $this->assertNotSame('', $this->state->sessionId);
        $this->assertSame('llama_cpp_test/test', $this->state->request?->model);
    }

    // ── Shell restart path for DispatchRuntime ─────────────────

    #[Test]
    public function dispatchRuntimeStartsNewRunAfterShellRun(): void
    {
        // After a first-input ! shell command, isShellRun=true and the
        // previous run is terminal. A new normal prompt (or DispatchRuntime)
        // should start a fresh LLM run, not send follow_up on the shell-only
        // handle whose runner was never initialized via start().
        $this->state->sessionId = 'test-session';
        $this->state->handle = new RunHandle('shell-run');
        $this->state->activity = RunActivityStateEnum::Completed;
        $this->state->isShellRun = true;

        $this->client->expects($this->once())
            ->method('start')
            ->with($this->callback(static function (StartRunRequest $req): bool {
                return '/review restart' === $req->prompt;
            }))
            ->willReturn(new RunHandle('fresh-run'));

        $this->client->expects($this->never())
            ->method('send');

        $this->dispatchSubmit('/review restart');

        $this->assertFalse($this->state->isShellRun);
        $this->assertSame('fresh-run', $this->state->handle->runId);
        $this->assertSame(RunActivityStateEnum::Starting, $this->state->activity);
    }

    #[Test]
    public function firstInputShellMovesDraftModelSelectionToSession(): void
    {
        // /new --model draft followed by a first-input ! command: the shell
        // promotes the draft, so the session row becomes the selection
        // authority. The draft model/reasoning must land there (not stay on
        // the pending request) so later picker changes win on the next run.
        $this->state->sessionId = '';
        $this->state->handle = null;
        $this->state->activity = RunActivityStateEnum::Idle;
        $this->state->request = new StartRunRequest(
            prompt: '',
            cwd: '/work',
            options: ['draft' => true],
            model: 'llama_cpp_test/test',
            reasoning: 'high',
        );

        $nextId = 1;
        $entityById = [];
        $persisted = null;
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function ($entity) use (&$persisted): void {
            $persisted = $entity;
        });
        $em->method('flush')->willReturnCallback(
            static function () use (&$persisted, &$nextId, &$entityById): void {
                if ($persisted instanceof HatfieldSession) {
                    $persisted->id = $nextId++;
                    $entityById[(string) $persisted->id] = $persisted;
                    $persisted = null;
                }
            },
        );
        $em->method('find')->willReturnCallback(
            static function (string $class, mixed $id) use (&$entityById): ?HatfieldSession {
                return $entityById[(string) $id] ?? null;
            },
        );
        $sessionStore = new HatfieldSessionStore(
            appConfig: self::footerAppConfig($this->tempCwd),
            entityManager: $em,
            dispatcher: new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));

        $this->client->expects($this->once())
            ->method('shellExecute')
            ->with('!ls', '1', '/work')
            ->willReturn(new RunHandle('1'));
        $started = null;
        $this->client->expects($this->once())
            ->method('start')
            ->willReturnCallback(static function (StartRunRequest $req) use (&$started): RunHandle {
                $started = $req;

                return new RunHandle('fresh-run');
            });

        $this->dispatchSubmit('!ls', $sessionStore);

        $session = $entityById['1'] ?? null;
        $this->assertInstanceOf(HatfieldSession::class, $session);
        $this->assertSame('llama_cpp_test/test', $session->model);
        $this->assertSame('high', $session->reasoning);
        $this->assertNull($this->state->request?->model);
        $this->assertNull($this->state->request?->reasoning);

        // A picker change after promotion writes session metadata only
        // (PendingModelSelection leaves the pending request alone).
        $sessionStore->updateMetadata('1', ['model' => 'llama_cpp_test/other', 'reasoning' => 'low']);

        $this->dispatchSubmit('explain the listing', $sessionStore);

        $this->assertInstanceOf(StartRunRequest::class, $started);
        $this->assertSame('explain the listing', $started->prompt);
        $this->assertSame('/work', $started->cwd);
        $this->assertSame(['draft' => true], $started->options);
        $this->assertNull($started->model, 'Session metadata must decide the model, not a stale draft value');
        $this->assertNull($started->reasoning);
    }

    // ── Normal prompt still works after refactor ────────────────────

    #[Test]
    public function normalPromptStartsNewRun(): void
    {
        $this->state->handle = null;
        $this->state->sessionId = 'test-session';
        $this->state->activity = RunActivityStateEnum::Idle;

        $this->client->expects($this->once())
            ->method('start')
            ->with($this->callback(static function (StartRunRequest $req): bool {
                return 'hello world' === $req->prompt;
            }))
            ->willReturn(new RunHandle('run-1'));

        $this->dispatchSubmit('hello world');

        $this->assertNotNull($this->state->handle);
        $this->assertSame(RunActivityStateEnum::Starting, $this->state->activity);
    }

    #[Test]
    public function normalPromptSendsFollowUpWhenIdle(): void
    {
        $this->state->handle = new RunHandle('run-1');
        $this->state->activity = RunActivityStateEnum::Idle;
        $this->state->sessionId = 'test-session';

        $this->client->expects($this->once())
            ->method('send')
            ->with('run-1', $this->callback(static function (UserCommand $cmd): bool {
                return UserCommandTypeEnum::FollowUp === $cmd->type && 'hello again' === $cmd->text;
            }));

        $this->dispatchSubmit('hello again');
    }

    // ── Subsequent shell on terminal run ───────────────────────────

    #[Test]
    public function testSubsequentShellOnCompletedRunSendsRawBangShellCommand(): void
    {
        $this->state->sessionId = 'test-session';
        $this->state->handle = new RunHandle('run-completed');
        $this->state->activity = RunActivityStateEnum::Completed;
        $this->state->isShellRun = true;

        $this->client->expects($this->once())
            ->method('send')
            ->with(
                'run-completed',
                $this->callback(static function (UserCommand $cmd): bool {
                    return UserCommandTypeEnum::ShellCommand === $cmd->type
                        && '!ls -1' === $cmd->text
                        && [] === $cmd->payload;
                }),
            );

        $this->dispatchSubmit('!ls -1');
    }

    #[Test]
    public function testSubsequentShellWhileRunningOmitsStandaloneFlag(): void
    {
        $this->state->sessionId = 'test-session';
        $this->state->handle = new RunHandle('run-active');
        $this->state->activity = RunActivityStateEnum::Running;

        $this->client->expects($this->once())
            ->method('send')
            ->with(
                'run-active',
                $this->callback(static function (UserCommand $cmd): bool {
                    return UserCommandTypeEnum::ShellCommand === $cmd->type
                        && '!pwd' === $cmd->text
                        && [] === $cmd->payload;
                }),
            );

        $this->dispatchSubmit('!pwd');
    }

    #[Test]
    public function parentHumanInputAnswerRoutesToParentRunOnMainView(): void
    {
        $parentRunId = 'parent-session-hitl';
        $this->state->sessionId = $parentRunId;
        $this->state->handle = new RunHandle($parentRunId);
        $this->state->activity = RunActivityStateEnum::WaitingHuman;

        $sent = null;
        $client = $this->client;
        $this->client->expects($this->once())->method('send')->willReturnCallback(
            static function (string $runId, UserCommand $cmd) use (&$sent, $parentRunId): void {
                $sent = [$runId, $cmd];
                self::assertSame($parentRunId, $runId);
            },
        );

        $this->questionCoordinator->enqueue(
            new QuestionRequest(
                requestId: 'parent_main_hitl',
                kind: QuestionKind::Text,
                prompt: 'Which docs file would you like me to inspect and summarize?',
                runId: $parentRunId),
            onAnswer: static function (mixed $answer) use ($client, $parentRunId): void {
                $client->send($parentRunId, new UserCommand(
                    type: UserCommandTypeEnum::AnswerHuman,
                    payload: [
                        'question_id' => 'q_docs_parent',
                        'answer' => \is_scalar($answer) ? (string) $answer : 'cancel',
                    ],
                ));
            },
        );

        $this->dispatchSubmit('docs/agents.md');

        $this->assertNotNull($sent);
        $this->assertSame(UserCommandTypeEnum::AnswerHuman, $sent[1]->type);
        $this->assertSame('q_docs_parent', $sent[1]->payload['question_id'] ?? null);
        $this->assertSame('docs/agents.md', $sent[1]->payload['answer'] ?? null);
        $this->assertFalse($this->questionCoordinator->actionRequired());
    }

    #[Test]
    public function normalPromptSubmitAppendsToPromptHistory(): void
    {
        $history = new PromptHistory();
        $this->state->handle = null;
        $this->state->sessionId = 'test-session';
        $this->state->activity = RunActivityStateEnum::Idle;

        $this->client->expects($this->once())
            ->method('start')
            ->willReturn(new RunHandle('run-1'));

        $this->dispatchSubmit('plain user prompt', history: $history);

        $this->assertSame(['plain user prompt'], self::historyPrompts($history));
    }

    #[Test]
    public function dispatchRuntimeSlashSubmitAppendsUserTypedTextNotPayloadOnly(): void
    {
        $history = new PromptHistory();
        $this->state->handle = null;
        $this->state->sessionId = 'test-session';
        $this->state->activity = RunActivityStateEnum::Idle;

        $this->client->expects($this->once())
            ->method('start')
            ->willReturn(new RunHandle('run-1'));

        $this->dispatchSubmit('/review foo bar', history: $history);

        $this->assertSame(['/review foo bar'], self::historyPrompts($history));
    }

    #[Test]
    #[AllowMockObjectsWithoutExpectations]
    public function localSlashHelpDoesNotAppendToPromptHistory(): void
    {
        $history = new PromptHistory();
        $catalogLocal = new SlashCommandCatalog();
        $catalogLocal->register(
            new CommandMetadata(
                name: 'localonly',
                description: 'Local only',
                usage: '/localonly',
                acceptsArguments: false,
            ),
            new class implements SlashCommandHandler {
                public function handle(SlashCommand $command): TranscriptMessage
                {
                    return new TranscriptMessage('local', 'system');
                }
            },
        );
        $router = new SubmissionRouter(new CommandParser(), new SlashCommandRegistry($catalogLocal));

        $this->dispatchSubmit('/localonly', history: $history, router: $router);

        $this->assertSame([], self::historyPrompts($history));
    }

    #[Test]
    #[DataProvider('draftPastedImageCases')]
    #[AllowMockObjectsWithoutExpectations]
    public function dispatchRuntimeStartsRunForPreconfiguredDraftWithPastedImage(bool $missingImage): void
    {
        $this->state->sessionId = '';
        $this->state->handle = null;
        $this->state->activity = RunActivityStateEnum::Idle;
        $this->state->request = new StartRunRequest(
            prompt: '',
            runId: '',
            cwd: $this->tempCwd,
            options: [],
            model: 'llama_cpp_test/alt',
            reasoning: 'high',
        );

        $nextId = 1;
        $session = null;
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function ($entity) use (&$session) {
            $session = $entity;
        });
        $em->method('flush')->willReturnCallback(static function () use (&$session, &$nextId) {
            if ($session instanceof HatfieldSession) {
                $session->id = $nextId++;
            }
        });
        $em->method('find')->willReturnCallback(static function () use (&$session): ?HatfieldSession {
            return $session;
        });
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturnCallback(static function () use (&$session): array {
            return ['model' => $session?->model, 'reasoning' => $session?->reasoning, 'provider_cache_key' => null];
        });
        $em->method('getConnection')->willReturn($connection);
        TestDirectoryIsolation::createHatfieldTree($this->tempCwd);
        $settings = $this->tempCwd.'/.hatfield/settings.yaml';
        $this->assertSame($settings, realpath($settings));
        $this->assertFalse(is_link($settings));

        $appConfig = self::footerAppConfig($this->tempCwd);
        $sessionStore = new HatfieldSessionStore(
            appConfig: $appConfig,
            entityManager: $em,
            dispatcher: new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));

        $modelService = new ModelSelectionService(
            $appConfig,
            new ModelResolver($appConfig, $sessionStore, new NullLogger()),
            new SettingsOverrideWriter(new SettingsPathResolver($this->tempCwd, $this->tempCwd), PropertyAccess::createPropertyAccessor(), new Filesystem()),
            $sessionStore,
        );
        (new FooterStateInitializer($appConfig, $modelService))->initialize($this->state);
        $this->assertSame('alt', $this->state->footerModel);
        $this->assertSame('high', $this->state->footerReasoning);

        $staged = $this->tempCwd.'/staged-paste-1.png';
        $this->assertSame($this->tempCwd, realpath($this->tempCwd));
        $this->assertFileDoesNotExist($staged);
        $this->assertFalse(is_link($staged));
        if (!$missingImage) {
            $png = file_get_contents(__DIR__.'/../E2E/fixtures/paste-test-1x1.png');
            $this->assertNotFalse($png);
            file_put_contents($staged, $png);
        }
        $this->state->pastedImagePendingByIndex[1] = new PastedImagePendingDTO($staged);

        $this->client->expects($this->once())
            ->method('start')
            ->with($this->callback(static function (StartRunRequest $req) use ($missingImage): bool {
                return ($missingImage ? 'describe the issue' === $req->prompt : (
                    str_contains($req->prompt, 'view_image')
                    && str_contains($req->prompt, 'attachments/pasted-image-1.png')
                ))
                    && null === $req->model && null === $req->reasoning;
            }))
            ->willReturn(new RunHandle('draft-paste-run'));

        $started = [];
        $lifecycle = new TuiSessionLifecycleDispatcher();
        $lifecycle->subscribe(function (TuiSessionLifecycleEventTypeEnum $type) use (&$started, $sessionStore): void {
            if (TuiSessionLifecycleEventTypeEnum::SessionStarted === $type) {
                $metadata = $sessionStore->findModelMetadata($this->state->sessionId);
                $started[] = [$this->state->sessionId, $metadata?->model, $metadata?->reasoning];
            }
        });
        $this->dispatchSubmit('describe [Image #1]', $sessionStore, lifecycle: $lifecycle);

        $this->assertNotSame('', $this->state->sessionId);
        $this->assertSame([[$this->state->sessionId, 'llama_cpp_test/alt', 'high']], $started);
        if ($missingImage) {
            $allocatedSessionId = $this->state->sessionId;
            $this->assertNull($this->state->handle);
            $this->assertSame('', $this->state->request->prompt);
            $selected = AiModelReference::tryParse('llama_cpp_test/test');
            $this->assertNotNull($selected);
            PendingModelSelection::updateModel($modelService, $selected, $this->state);
            PendingModelSelection::updateReasoning($modelService, 'low', $this->state);
            $this->dispatchSubmit('describe the issue', $sessionStore, lifecycle: $lifecycle);
            $this->assertSame($allocatedSessionId, $this->state->sessionId);
            $this->assertCount(1, $started);
        } else {
            $this->assertStringContainsString('view_image', $this->state->request->prompt ?? '');
        }

        $metadata = $sessionStore->findModelMetadata($this->state->sessionId);
        $this->assertSame($missingImage ? 'llama_cpp_test/test' : 'llama_cpp_test/alt', $metadata?->model);
        $this->assertSame($missingImage ? 'low' : 'high', $metadata?->reasoning);
        $this->assertSame(RunActivityStateEnum::Starting, $this->state->activity);
        $this->assertNotNull($this->state->handle);
    }

    /** @return iterable<string, array{bool}> */
    public static function draftPastedImageCases(): iterable
    {
        yield 'valid image' => [false];
        yield 'corrected submit after missing image' => [true];
    }

    // ── Helpers ─────────────────────────────────────────────────────

    /**
     * Register the SubmitListener, extract its SubmitEvent handler,
     * and invoke it with text set in the editor.
     *
     * Accepts an optional sessionStore override for tests that need
     * a custom HatfieldSessionStore (e.g. draft promotion with mock EM).
     *
     * @return ChatScreen the screen after dispatch (for state inspection)
     */
    private function dispatchSubmit(string $text, ?HatfieldSessionStore $sessionStore = null, ?PromptHistory $history = null, ?SubmissionRouter $router = null, ?ChatScreen $screen = null, ?Tui $tui = null, ?TuiSessionLifecycleDispatcher $lifecycle = null): ChatScreen
    {
        $tui ??= new Tui();
        if (null === $screen) {
            $theme = new DefaultTheme(new ThemePalette('test'));
            $promptEditor = new PromptEditor();
            $screen = new ChatScreen($theme, $this->state->sessionId, $promptEditor);
        } else {
            $promptEditor = $screen->promptEditor();
        }

        // Set the text in the editor (will be extracted by SubmitListener)
        $promptEditor->setText($text);

        $builder = $this->buildTuiContext()
            ->withTui($tui)
            ->withClient($this->client)
            ->withState($this->state)
            ->withScreen($screen)
            ->withSessionServices($this->createSessionServices(
                tui: $tui,
                state: $this->state,
                screen: $screen,
                questionCoordinator: $this->questionCoordinator,
                submissionRouter: $router ?? $this->router,
                promptHistory: $history,
            ));

        if (null !== $sessionStore) {
            $builder = $builder->withSessionStore($sessionStore);
        }
        if (null !== $lifecycle) {
            $builder->lifecycle = $lifecycle;
        }

        $context = $builder->build();

        $listener = new SubmitListener(
            sessionStore: $context->sessionStore,
            blockFactory: new TranscriptBlockFactory(),
            subagentLiveInputPolicy: new SubagentLiveInputPolicy(),
            logger: $this->logger,
            pastedImageSubmissionService: new PastedImageSubmissionService(
                new PastedImageValidationService(new ImageToolConfig(), new TestLogger()),
                $context->sessionStore,
                new AppConfig(
                    tui: new TuiConfig(theme: 'default'),
                    logging: new LoggingConfig(),
                    sessions: new SessionsConfig(),
                    cwd: $this->tempCwd,
                ),
                new TranscriptBlockFactory(),
                new TestLogger(),
            ),
        );
        $listener->register($context);

        // Extract and invoke the SubmitEvent handler.
        // SubmitEvent expects an AbstractWidget target (the editor widget)
        // and a string value. The SubmitListener closure reads text via
        // $screen->extract() which reads from the PromptEditor, so the
        // value argument is secondary but required.
        $dispatcher = $tui->getEventDispatcher();
        $listeners = $dispatcher->getListeners(SubmitEvent::class);
        $this->assertNotEmpty($listeners, 'SubmitEvent listener was not registered');

        ($listeners[0])(new SubmitEvent($promptEditor->getWidget(), $text));

        return $screen;
    }

    /**
     * AppConfig with a minimal AI catalog for draft model-selection tests.
     */
    private static function footerAppConfig(string $cwd): AppConfig
    {
        $raw = [
            'tui' => ['theme' => 'default'],
            'ai' => [
                'default_model' => 'llama_cpp_test/test',
                'default_reasoning' => 'off',
                'providers' => [
                    'llama_cpp_test' => [
                        'type' => 'generic',
                        'enabled' => true,
                        'base_url' => 'http://127.0.0.1:9052/v1',
                        'models' => [
                            'test' => [
                                'name' => 'test',
                                'context_window' => 32768,
                                'max_tokens' => 32768,
                                'input' => ['text'],
                                'tool_calling' => true,
                                'reasoning' => false,
                            ],
                            'alt' => [
                                'name' => 'alt',
                                'context_window' => 32768,
                                'max_tokens' => 32768,
                                'input' => ['text'],
                                'tool_calling' => true,
                                'reasoning' => true,
                                'thinking_level_map' => ['high' => 'high'],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $ai = AiConfig::optionalFromArray($raw);

        return new AppConfig(
            tui: new TuiConfig(theme: 'default'),
            logging: new LoggingConfig(),
            sessions: new SessionsConfig(),
            ai: $ai,
            raw: $raw,
            catalog: null !== $ai ? new HatfieldModelCatalog($ai) : null,
            cwd: $cwd,
        );
    }

    /** @return list<string> */
    private static function historyPrompts(PromptHistory $history): array
    {
        $ref = new \ReflectionProperty($history, 'prompts');

        return $ref->getValue($history);
    }
}

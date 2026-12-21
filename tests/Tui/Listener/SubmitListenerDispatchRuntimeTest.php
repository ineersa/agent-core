<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\ImageToolConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\SessionsConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeErrorCaptureConfig;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeExceptionBoundary;
use Ineersa\CodingAgent\Runtime\Contract\SessionTranscriptProviderInterface;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\TranscriptProjectorInterface;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptChangeSet;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\Hatfield\ExtensionApi\Command\CommandContextInterface;
use Ineersa\Hatfield\ExtensionApi\Command\CommandDefinitionDTO;
use Ineersa\Hatfield\ExtensionApi\Command\ExtensionCommandHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Session\Event\UserPromptSubmittedEvent;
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
use Ineersa\Tui\Extension\TuiCommandRegistryAdapter;
use Ineersa\Tui\ImagePaste\PastedImagePendingDTO;
use Ineersa\Tui\ImagePaste\PastedImageSubmissionService;
use Ineersa\Tui\ImagePaste\PastedImageValidationService;
use Ineersa\Tui\Listener\CompactCommandHandler;
use Ineersa\Tui\Listener\PromptHistory;
use Ineersa\Tui\Listener\SubmitListener;
use Ineersa\Tui\Question\QuestionCoordinator;
use Ineersa\Tui\Question\QuestionKind;
use Ineersa\Tui\Question\QuestionRequest;
use Ineersa\Tui\Runtime\RunActivityStateEnum;
use Ineersa\Tui\Runtime\RuntimeEventPoller;
use Ineersa\Tui\Runtime\TuiRuntimeEventApplier;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Transcript\TranscriptBlockFactory;
use Ineersa\Tui\Transcript\TranscriptDisplayState;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Tui\Event\SubmitEvent;
use Symfony\Component\Tui\Event\TickEvent;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Tui;

final class SubmitListenerDispatchRuntimeTest extends IsolatedKernelTestCase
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
        parent::setUp();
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
            $this->assertSame($text, $harness->screen()->promptEditor()->getWidget()->getText());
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
        foreach (['/exit', '/quit', '/q', '/resume', '/r', '/r some-session', '/new', '/reload', '/repair'] as $text) {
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
        foreach (['exit', 'resume', 'new', 'reload', 'repair'] as $name) {
            $registry->bind($name, $recorder);
        }

        $harness = new VirtualTuiHarness(sessionId: 'test-session');
        $this->dispatchSubmit($text, router: new SubmissionRouter(new CommandParser(), $registry), screen: $harness->screen());

        $this->assertSame([$text], $handled);
        $this->assertSame('', $harness->screen()->promptEditor()->getWidget()->getText());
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
            new TuiRuntimeEventApplier($projector, SubagentProgressSerializerTestSupport::denormalizer(), null),
            $this->logger,
            new RuntimeExceptionBoundary(new RuntimeErrorCaptureConfig(), new NullLogger()),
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
            new TuiRuntimeEventApplier($projector, SubagentProgressSerializerTestSupport::denormalizer(), null),
            $this->logger,
            new RuntimeExceptionBoundary(new RuntimeErrorCaptureConfig(), new NullLogger()),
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
    public function dispatchRuntimePromotesDraftSession(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $id = $store->createSession(draft: true);
        $this->state = new TuiSessionState($id, draft: true);
        $this->client->expects($this->once())->method('start')
            ->with($this->callback(static fn (StartRunRequest $req): bool => $req->runId === $id && '/review draft' === $req->prompt))
            ->willReturn(new RunHandle($id));

        $this->dispatchSubmit('/review draft', $store);

        $this->assertSame($id, $this->state->sessionId);
        $this->assertFalse($this->state->draft);
        $this->assertFalse($store->findSession($id)?->draft);
        $this->assertSame('/review draft', $store->findSession($id)?->name);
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
    public function firstInputShellPromotesExistingDraft(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $id = $store->createSession(draft: true, reasoning: 'high');
        $this->state = new TuiSessionState($id, draft: true);
        $this->client->expects($this->once())->method('shellExecute')->with('!ls', $id, '')->willReturn(new RunHandle($id));
        $this->client->expects($this->never())->method('start');

        $this->dispatchSubmit('!ls', $store);

        $this->assertSame($id, $this->state->sessionId);
        $this->assertFalse($store->findSession($id)?->draft);
        $this->assertSame('!ls', $store->findSession($id)?->name);
        $this->assertSame('high', $store->findSession($id)?->reasoning);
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

        $dispatcher = new EventDispatcher();
        $seen = [];
        $dispatcher->addListener(UserPromptSubmittedEvent::class, static function (UserPromptSubmittedEvent $event) use (&$seen): void {
            $seen[] = $event;
        });
        $publisher = new ExtensionSessionEventPublisher($dispatcher, $this->logger);
        $publisher->select('run-1', false);
        $this->dispatchSubmit('hello again', extensionEvents: $publisher);
        $this->assertEquals([new UserPromptSubmittedEvent('run-1', 'hello again')], $seen);
    }

    #[Test]
    public function resumedStartupPromptIsPublishedOnceBeforeAFailingSendUsingTheAttachedId(): void
    {
        $this->state->sessionId = '007';
        $this->state->handle = new RunHandle('7');
        $this->state->activity = RunActivityStateEnum::Idle;
        $this->state->pendingInitialPrompt = 'Continue from startup';
        $this->state->request = new StartRunRequest(prompt: 'Continue from startup', localPromptText: 'Continue from startup');
        $dispatcher = new EventDispatcher();
        $seen = [];
        $dispatcher->addListener(UserPromptSubmittedEvent::class, static function (UserPromptSubmittedEvent $event) use (&$seen): void {
            $seen[] = $event;
        });
        $publisher = new ExtensionSessionEventPublisher($dispatcher, $this->logger);
        $publisher->select('7', true);
        $this->client->expects($this->once())->method('send')->willReturnCallback(function (string $runId) use (&$seen): never {
            $this->assertSame('7', $runId);
            $this->assertEquals([new UserPromptSubmittedEvent('7', 'Continue from startup')], $seen);

            throw new \RuntimeException('Transport refused prompt');
        });

        $this->dispatchSubmit('', extensionEvents: $publisher, startupTicks: true);
        $this->assertEquals([new UserPromptSubmittedEvent('7', 'Continue from startup')], $seen);
        $this->assertSame(RunActivityStateEnum::Failed, $this->state->activity);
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
    #[TestWith([true])]
    #[TestWith([false])]
    public function extensionFeedbackKeepsItsPlaceWhenTheHandlerYields(bool $compact): void
    {
        $this->client->expects($this->never())->method('start');
        $this->client->expects($this->never())->method('send');
        $harness = new VirtualTuiHarness(sessionId: 'test-session', displayState: new TranscriptDisplayState(compactGroups: $compact));
        $history = new PromptHistory();
        $handler = $this->createMock(ExtensionCommandHandlerInterface::class);
        $handler->expects($this->once())->method('handle')->with('private-argument', $this->anything())
            ->willReturnCallback(static function (string $args, CommandContextInterface $context): void {
                \Fiber::suspend();
                $context->notify('Workflow initialized.');
            });
        (new TuiCommandRegistryAdapter($this->catalog))->register(new CommandDefinitionDTO('tasks-init', acceptsArguments: true), $handler);
        $submit = new \Fiber(fn () => $this->dispatchSubmit('/tasks-init private-argument', history: $history, screen: $harness->screen(), tui: $harness->tui()));
        $harness->startInputLoop();
        try {
            $submit->start();
            $during = self::paintedScreen($harness);

            // A runtime prompt can arrive while the extension waits for its subprocess.
            $changes = TranscriptChangeSet::incremental([(new TranscriptBlockFactory())->user('test-session', 'Next prompt', 42)]);
            $this->state->applyTranscriptChangeSet($changes);
            $harness->screen()->applyTranscriptChangeSet($changes);
            $harness->tui()->requestRender();
            $harness->tui()->processRender();
            $submit->resume();
            $after = self::paintedScreen($harness);
        } finally {
            $harness->stopInputLoop();
        }
        $this->assertStringContainsString('Running /tasks-init...', $during);
        $this->assertStringNotContainsString('private-argument', $during.$after);
        $this->assertStringNotContainsString('Running /tasks-init', $after);
        $this->assertMatchesRegularExpression('~/tasks-init.*Workflow initialized\..*Next prompt~s', $after);
        $this->assertSame(1, substr_count($after, 'Workflow initialized.'));
        $this->assertSame([], self::historyPrompts($history));
    }

    #[Test]
    public function extensionErrorsKeepTheirMessageAndSilentCommandsLeaveNoPlaceholder(): void
    {
        $this->client->expects($this->never())->method('start');
        $harness = new VirtualTuiHarness(sessionId: 'test-session');
        $adapter = new TuiCommandRegistryAdapter($this->catalog);
        $handler = $this->createMock(ExtensionCommandHandlerInterface::class);
        $handler->expects($this->exactly(2))->method('handle')->willReturnCallback(static function (string $args, CommandContextInterface $context): void {
            if ('fail' === $args) {
                $context->notify('Permission denied', 'error');
            }
        });
        $adapter->register(new CommandDefinitionDTO('probe', acceptsArguments: true), $handler);
        $harness->startInputLoop();
        try {
            $this->dispatchSubmit('/probe fail', screen: $harness->screen(), tui: $harness->tui());
            $harness->screen()->promptEditor()->getWidget()->setText('/probe');
            $harness->sendInput("\r");
            $after = self::paintedScreen($harness);
            $this->assertCount(1, $this->state->transcript);
            $this->assertSame(TranscriptBlockKindEnum::Error, $this->state->transcript[0]->kind);
            $this->assertStringContainsString('Permission denied', $after);
            $this->assertStringNotContainsString('Running /probe', $after);
        } finally {
            $harness->stopInputLoop();
        }
    }

    #[Test]
    public function removingASilentCommandDoesNotReuseAnInterveningLocalMessageId(): void
    {
        $this->client->expects($this->never())->method('start');
        $harness = new VirtualTuiHarness(sessionId: 'test-session');
        $handler = $this->createMock(ExtensionCommandHandlerInterface::class);
        $handler->expects($this->once())->method('handle')->willReturnCallback(static function (): void {
            \Fiber::suspend();
        });
        (new TuiCommandRegistryAdapter($this->catalog))->register(new CommandDefinitionDTO('silent'), $handler);
        $harness->startInputLoop();
        try {
            $submit = new \Fiber(fn () => $this->dispatchSubmit('/silent', screen: $harness->screen(), tui: $harness->tui()));
            $submit->start();
            $harness->screen()->promptEditor()->getWidget()->setText('/missing-first');
            $harness->sendInput("\r");
            $this->assertMatchesRegularExpression('~Running /silent.*Unknown command: /missing-first~s', self::paintedScreen($harness));
            $submit->resume();
            $harness->screen()->promptEditor()->getWidget()->setText('/missing-second');
            $harness->sendInput("\r");
            $this->assertMatchesRegularExpression('~Unknown command: /missing-first.*Unknown command: /missing-second~s', self::paintedScreen($harness));
            $this->assertCount(2, $this->state->transcript);
        } finally {
            $harness->stopInputLoop();
        }
    }

    #[Test]
    #[TestWith(['clear'])]
    #[TestWith(['child'])]
    #[TestWith(['stop'])]
    #[TestWith(['retention'])]
    public function lateNotificationRespectsTheCurrentTranscriptAndView(string $action): void
    {
        $this->client->expects($this->never())->method('start');
        $harness = new VirtualTuiHarness(sessionId: 'test-session');
        $handler = $this->createMock(ExtensionCommandHandlerInterface::class);
        $handler->expects($this->once())->method('handle')->willReturnCallback(static function (string $args, CommandContextInterface $context): void {
            \Fiber::suspend();
            $context->notify('Late notification', 'error');
        });
        (new TuiCommandRegistryAdapter($this->catalog))->register(new CommandDefinitionDTO('probe'), $handler);
        $harness->startInputLoop();
        try {
            $submit = new \Fiber(fn () => $this->dispatchSubmit('/probe', screen: $harness->screen(), tui: $harness->tui()));
            $submit->start();
            $this->assertStringContainsString('Running /probe', self::paintedScreen($harness));
            if ('clear' === $action) {
                $harness->screen()->promptEditor()->getWidget()->setText('/clear');
                $harness->sendInput("\r");
            } elseif ('child' === $action) {
                $this->state->subagentLiveView->active = true;
                $harness->screen()->setTranscriptBlocks([(new TranscriptBlockFactory())->system('child', 'Child view', 1)]);
                $harness->tui()->requestRender();
                $harness->tui()->processRender();
            } elseif ('stop' === $action) {
                $harness->stopInputLoop();
            } else {
                $floor = (new TranscriptBlockFactory())->system('test-session', 'Compaction marker', 2);
                $this->state->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$floor], retentionFloorBlockId: $floor->id));
                $harness->screen()->setTranscriptBlocks($this->state->transcript);
            }
            $before = $harness->terminal()->getOutput();
            $submit->resume();
            if ('retention' === $action) {
                $this->assertMatchesRegularExpression('~Late notification.*Compaction marker~s', self::paintedScreen($harness));
            } else {
                $this->assertSame($before, $harness->terminal()->getOutput());
            }
            if ('clear' === $action) {
                $this->assertSame([], $this->state->transcript);
            } elseif ('child' === $action) {
                $this->assertStringContainsString('Child view', self::paintedScreen($harness));
                $this->assertStringContainsString('Late notification', $this->state->transcript[0]->text);
            }
        } finally {
            $harness->stopInputLoop();
        }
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
    #[AllowMockObjectsWithoutExpectations]
    public function dispatchRuntimeStartsRunForPreconfiguredDraftWithPastedImage(): void
    {
        $sessionStore = self::getContainer()->get(HatfieldSessionStore::class);
        $id = $sessionStore->createSession(draft: true, reasoning: 'off');
        $this->state = new TuiSessionState($id, draft: true);

        $png = file_get_contents(__DIR__.'/../E2E/fixtures/paste-test-1x1.png');
        $this->assertNotFalse($png);
        $staged = $this->tempCwd.'/staged-paste-1.png';
        file_put_contents($staged, $png);
        $this->state->pastedImagePendingByIndex[1] = new PastedImagePendingDTO($staged);

        $this->client->expects($this->once())
            ->method('start')
            ->with($this->callback(static function (StartRunRequest $req): bool {
                return str_contains($req->prompt, 'view_image')
                    && str_contains($req->prompt, 'attachments/pasted-image-1.png')
                    && null === $req->model && null === $req->reasoning;
            }))
            ->willReturn(new RunHandle('draft-paste-run'));

        $this->dispatchSubmit('describe [Image #1]', $sessionStore);

        $this->assertNotSame('', $this->state->sessionId);
        $this->assertSame(RunActivityStateEnum::Starting, $this->state->activity);
        $this->assertNotNull($this->state->handle);
        $this->assertStringContainsString('view_image', $this->state->request->prompt ?? '');
    }

    #[Test]
    public function rejectedStagedImagePromotesBeforeFirstRunAndSelectionRemainsEditable(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $id = $store->createSession(draft: true, reasoning: 'off');
        $this->state = new TuiSessionState($id, draft: true);
        $this->state->pastedImagePendingByIndex[1] = new PastedImagePendingDTO($this->tempCwd.'/missing-image.png');
        $this->client->expects($this->once())->method('start')->willReturnCallback(function (StartRunRequest $request) use ($store, $id): RunHandle {
            $this->assertSame($id, $request->runId);
            $this->assertSame('corrected prompt', $request->prompt);
            $this->assertNull($request->model);
            $this->assertNull($request->reasoning);
            $this->assertSame('new-provider/new-model', $store->findSession($id)?->model);
            $this->assertSame('high', $store->findSession($id)?->reasoning);

            return new RunHandle($id);
        });

        $this->dispatchSubmit('describe [Image #1]', $store);
        $this->assertNull($this->state->handle);
        $this->assertFalse($this->state->draft);
        $this->assertFalse($store->findSession($id)?->draft);
        $store->updateMetadata($id, ['model' => 'new-provider/new-model', 'reasoning' => 'high']);
        $this->dispatchSubmit('corrected prompt', $store);
        $this->assertSame($id, $this->state->handle?->runId);
    }

    /** Read the frame already painted; plainScreenText() would force a redraw. */
    private static function paintedScreen(VirtualTuiHarness $harness): string
    {
        $terminal = $harness->terminal();
        $screen = new ScreenBuffer(width: $terminal->getColumns(), height: $terminal->getRows());
        $screen->write($terminal->getOutput());

        return $screen->getScreen();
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
    private function dispatchSubmit(string $text, ?HatfieldSessionStore $sessionStore = null, ?PromptHistory $history = null, ?SubmissionRouter $router = null, ?ChatScreen $screen = null, ?Tui $tui = null, ?ExtensionSessionEventPublisher $extensionEvents = null, bool $startupTicks = false): ChatScreen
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
        $promptEditor->getWidget()->setText($text);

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

        $context = $builder->build();

        $listener = new SubmitListener(
            extensionEvents: $extensionEvents ?? new ExtensionSessionEventPublisher(new EventDispatcher(), $this->logger),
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
        if ($startupTicks) {
            $context->ticks->dispatch(new TickEvent());
            $context->ticks->dispatch(new TickEvent());
        }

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

    /** @return list<string> */
    private static function historyPrompts(PromptHistory $history): array
    {
        $ref = new \ReflectionProperty($history, 'prompts');

        return $ref->getValue($history);
    }
}

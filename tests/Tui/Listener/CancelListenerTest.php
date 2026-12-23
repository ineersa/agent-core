<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeErrorCaptureConfig;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeExceptionBoundary;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\Tui\Editor\PromptEditor;
use Ineersa\Tui\Listener\CancelListener;
use Ineersa\Tui\Listener\RuntimeQuestionEventHandler;
use Ineersa\Tui\Listener\TickPollListener;
use Ineersa\Tui\Question\QuestionController;
use Ineersa\Tui\Question\QuestionCoordinator;
use Ineersa\Tui\Question\QuestionKind;
use Ineersa\Tui\Question\QuestionRequest;
use Ineersa\Tui\Runtime\RunActivityStateEnum;
use Ineersa\Tui\Runtime\SubagentLiveChildDTO;
use Ineersa\Tui\Runtime\SubagentLiveStatusEnum;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Runtime\TuiTickDispatcher;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Theme\TuiTheme;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Tui\Event\CancelEvent;
use Symfony\Component\Tui\Event\TickEvent;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\TextWidget;

class CancelListenerTest extends TestCase
{
    use TuiRuntimeContextBuilderTrait;
    private TuiSessionState $state;
    /** @var AgentSessionClient&MockObject */
    private AgentSessionClient $client;
    private LoggerInterface $logger;
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->state = new TuiSessionState('test-session');
        $this->client = $this->createMock(AgentSessionClient::class);
        $this->logger = new NullLogger();

        $this->tmpDir = sys_get_temp_dir().'/hatfield-cancel-test-'.uniqid('', true);
        mkdir($this->tmpDir.'/.hatfield/sessions', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        parent::tearDown();
    }

    // ── Active run cancellation ──────────────────────────────────

    public function testEscapeCancelsOnlyTheBootstrapAndKeepsTheScreenUnattached(): void
    {
        $this->state->handle = new RunHandle('run-123', 'bootstrapping', 'request');
        $this->state->sessionReady = false;
        $this->client->expects($this->once())->method('cancelBootstrap')->with('run-123');
        $this->client->expects($this->never())->method('cancel');
        $harness = new VirtualTuiHarness(sessionId: 'test-session');
        $this->dispatchCancelEvent(screen: $harness->screen());
        $this->assertFalse($this->state->sessionReady);
        $this->assertStringContainsString('Not attached', $harness->plainScreenText());
    }

    #[Test]
    public function cancelActiveRunSendsCancelToClient(): void
    {
        $this->state->activity = RunActivityStateEnum::Running;
        $this->state->handle = new RunHandle('run-123');

        $this->client->expects($this->once())
            ->method('cancel')
            ->with('run-123');

        $this->dispatchCancelEvent();
    }

    #[Test]
    public function cancelActiveRunTransitionsToCancelling(): void
    {
        $this->state->activity = RunActivityStateEnum::Running;
        $this->state->handle = new RunHandle('run-123');

        $this->client->expects($this->once())
            ->method('cancel');
        $this->dispatchCancelEvent();

        $this->assertSame(RunActivityStateEnum::Cancelling, $this->state->activity);
    }

    #[Test]
    public function cancelStartingRunSendsCancel(): void
    {
        $this->state->activity = RunActivityStateEnum::Starting;
        $this->state->handle = new RunHandle('run-456');

        $this->client->expects($this->once())
            ->method('cancel')
            ->with('run-456');

        $this->dispatchCancelEvent();
    }

    #[Test]
    public function cancelWaitingHumanRunSendsCancel(): void
    {
        $this->state->activity = RunActivityStateEnum::WaitingHuman;
        $this->state->handle = new RunHandle('run-789');

        $this->client->expects($this->once())
            ->method('cancel')
            ->with('run-789');

        $this->dispatchCancelEvent();
    }

    #[Test]
    public function cancelAlreadyCancellingStillSendsCancel(): void
    {
        $this->state->activity = RunActivityStateEnum::Cancelling;
        $this->state->handle = new RunHandle('run-cxl');

        $this->client->expects($this->once())
            ->method('cancel')
            ->with('run-cxl');

        $this->dispatchCancelEvent();
    }

    // ── Idle/terminal — no cancel sent ──────────────────────────

    #[Test]
    public function doesNotReopenTerminalActivityAfterCancelCompletesDuringDispatch(): void
    {
        $this->state->activity = RunActivityStateEnum::Running;
        $this->state->handle = new RunHandle('run-race');

        $this->client->expects($this->once())
            ->method('cancel')
            ->with('run-race')
            ->willReturnCallback(function (): void {
                $this->state->activity = RunActivityStateEnum::Cancelled;
            });

        $this->dispatchCancelEvent();

        $this->assertSame(RunActivityStateEnum::Cancelled, $this->state->activity);
        $this->assertFalse($this->state->activity->isActive());
    }

    #[Test]
    public function cancelIdleDoesNotCallClient(): void
    {
        $this->state->activity = RunActivityStateEnum::Idle;
        $this->state->handle = new RunHandle('run-idle');

        $this->client->expects($this->never())
            ->method('cancel');

        $this->dispatchCancelEvent();
    }

    #[Test]
    public function cancelCompletedDoesNotCallClient(): void
    {
        $this->state->activity = RunActivityStateEnum::Completed;
        $this->state->handle = new RunHandle('run-done');

        $this->client->expects($this->never())
            ->method('cancel');

        $this->dispatchCancelEvent();
    }

    #[Test]
    public function cancelFailedWithoutRuntimePollErrorDoesNotCallClient(): void
    {
        $this->state->activity = RunActivityStateEnum::Failed;
        $this->state->handle = new RunHandle('run-fail');
        $this->state->lastRuntimePollError = '';

        $this->client->expects($this->never())
            ->method('cancel');

        $this->dispatchCancelEvent();
    }

    #[Test]
    public function cancelFailedWithRuntimePollErrorSendsCancelAndTransitionsToCancelling(): void
    {
        $this->state->activity = RunActivityStateEnum::Failed;
        $this->state->handle = new RunHandle('run-fail');
        $this->state->lastRuntimePollError = 'Controller process has crashed too many times (3 restarts in 60s).';

        $this->client->expects($this->once())
            ->method('cancel')
            ->with('run-fail');

        $this->dispatchCancelEvent();

        $this->assertSame(RunActivityStateEnum::Cancelling, $this->state->activity);
    }

    #[Test]
    public function cancelFailedWithRuntimePollErrorWhenCancelThrowsShowsRecoveryBlock(): void
    {
        $this->state->activity = RunActivityStateEnum::Failed;
        $this->state->handle = new RunHandle('run-fail');
        $this->state->lastRuntimePollError = 'Controller process has crashed too many times (3 restarts in 60s).';

        $this->client->expects($this->once())
            ->method('cancel')
            ->willThrowException(new \RuntimeException('Controller stdin pipe is not available.'));

        $this->dispatchCancelEvent();

        $this->assertSame(RunActivityStateEnum::Failed, $this->state->activity);
        $this->assertCount(1, $this->state->transcript);
        $text = $this->state->transcript[0]->text;
        $this->assertStringContainsString('Cancel failed: Controller stdin pipe is not available.', $text);
        $this->assertStringContainsString('Please restart the agent', $text);
    }

    #[Test]
    public function cancelCancelledDoesNotCallClient(): void
    {
        $this->state->activity = RunActivityStateEnum::Cancelled;
        $this->state->handle = new RunHandle('run-cxl');

        $this->client->expects($this->never())
            ->method('cancel');

        $this->dispatchCancelEvent();
    }

    // ── No handle — no cancel ───────────────────────────────────

    #[Test]
    public function cancelActiveButNoHandleDoesNotCallClient(): void
    {
        $this->state->activity = RunActivityStateEnum::Running;
        $this->state->handle = null;

        $this->client->expects($this->never())
            ->method('cancel');

        $this->dispatchCancelEvent();
    }

    // ── Cancel exception transitions to Failed ──────────────────

    #[Test]
    public function cancelExceptionTransitionsToFailed(): void
    {
        $this->state->activity = RunActivityStateEnum::Running;
        $this->state->handle = new RunHandle('run-err');

        $this->client->expects($this->once())
            ->method('cancel')
            ->willThrowException(new \RuntimeException('Connection lost'));

        // The CancelListener logs info() before cancel attempt, then
        // logs error() when cancel fails in capture mode.
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->method('info');
        $this->logger->expects($this->once())
            ->method('error')
            ->with(
                $this->equalTo('Cancel command failed'),
                $this->callback(static fn (array $ctx) => 'run-err' === ($ctx['run_id'] ?? null)
                    && $ctx['exception'] instanceof \RuntimeException),
            );

        $this->dispatchCancelEvent();

        // Activity transitions to Failed (not Cancelling) on cancel failure.
        $this->assertSame(RunActivityStateEnum::Failed, $this->state->activity);
    }

    #[Test]
    public function cancelExceptionWithCaptureDisabledRethrows(): void
    {
        $this->state->activity = RunActivityStateEnum::Running;
        $this->state->handle = new RunHandle('run-crash');

        $this->client->expects($this->once())
            ->method('cancel')
            ->willThrowException(new \RuntimeException('Connection lost'));

        // The CancelListener calls logger->info() before attempting cancel.
        // With capture disabled, no error log is emitted — the exception
        // is rethrown directly from the catch block.
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->method('info');
        $this->logger->expects($this->never())
            ->method('error');
        $this->logger->expects($this->never())
            ->method('notice');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Connection lost');

        $this->dispatchCancelEvent(captureErrorEnv: '0');
    }

    // ── Subagent live view: ESC targets selected child ───────────

    #[Test]
    public function escInSubagentLiveViewCancelsSelectedChildNotParent(): void
    {
        $this->state->activity = RunActivityStateEnum::Running;
        $this->state->handle = new RunHandle('parent-run-esc');

        $child = new SubagentLiveChildDTO(
            agentRunId: 'child-run-esc',
            artifactId: 'agent_esc',
            agentName: 'scout',
            status: SubagentLiveStatusEnum::Running,
            taskSummary: 'task',
            lastActivityAtMs: 1,
            model: 'deepseek/deepseek-v4-flash',
            reasoning: 'medium',
            agentId: 'otter-4821',
        );
        $this->state->subagentLiveView->enter($child);
        $this->state->subagentLiveView->childActivity = RunActivityStateEnum::Running;

        $this->client->expects($this->once())
            ->method('cancel')
            ->with('child-run-esc');

        $screen = $this->dispatchCancelEvent();

        $this->assertSame(RunActivityStateEnum::Cancelling, $this->state->subagentLiveView->childActivity);
        $this->assertSame(RunActivityStateEnum::Running, $this->state->activity, 'Parent activity must not transition when child ESC cancel succeeds');
        $working = $screen->workingMessage();
        // The status names the child by definition name and agent_id; cancellation
        // still targets its run, and the artifact ID stays internal.
        $this->assertSame('Cancelling child scout otter-4821…', $working);
        $this->assertStringNotContainsString('Child cancelled', $working);
    }

    #[Test]
    public function escCancellingChildWithoutAgentIdShowsOnlyItsName(): void
    {
        $this->state->activity = RunActivityStateEnum::Running;
        $this->state->handle = new RunHandle('parent-run-esc');
        $this->state->subagentLiveView->enter(new SubagentLiveChildDTO(
            agentRunId: 'child-run-esc', artifactId: 'agent_esc', agentName: 'scout', status: SubagentLiveStatusEnum::Running,
            taskSummary: 'task', lastActivityAtMs: 1, model: 'deepseek/deepseek-v4-flash', reasoning: 'medium',
        ));
        $this->state->subagentLiveView->childActivity = RunActivityStateEnum::Running;
        $this->client->expects($this->once())->method('cancel')->with('child-run-esc');

        $this->assertSame('Cancelling child scout…', $this->dispatchCancelEvent()->workingMessage());
    }

    #[Test]
    public function failedChildCancelStaysReadableAfterTheNextTick(): void
    {
        $this->state->subagentLiveView->enter(new SubagentLiveChildDTO(
            agentRunId: 'child-run-esc', artifactId: 'agent_esc', agentName: 'scout', status: SubagentLiveStatusEnum::Running,
            taskSummary: 'task', lastActivityAtMs: 1, model: 'deepseek/deepseek-v4-flash', reasoning: 'medium',
        ));
        $attempts = 0;
        $this->client->expects($this->exactly(2))->method('cancel')->with('child-run-esc')->willReturnCallback(static function () use (&$attempts): void {
            if (1 === ++$attempts) {
                throw new \RuntimeException('pipe is closed');
            }
        });
        $harness = new VirtualTuiHarness();
        $ticks = new TuiTickDispatcher();
        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withClient($this->client)
            ->withState($this->state)
            ->withScreen($harness->screen())
            ->withTicks($ticks)
            ->withSessionServices($this->createSessionServices(tui: $harness->tui(), state: $this->state, screen: $harness->screen()))
            ->build();
        (new TickPollListener(new RuntimeQuestionEventHandler()))->register($context);
        $ticks->dispatch(new TickEvent());

        $this->dispatchCancelEvent(screen: $harness->screen());
        $ticks->dispatch(new TickEvent());

        $this->assertSame('Child agent working...', $harness->screen()->workingMessage());
        $this->assertStringContainsString('Child cancel failed: pipe is closed', $harness->plainScreenText());

        $this->dispatchCancelEvent(screen: $harness->screen());
        $ticks->dispatch(new TickEvent());

        $this->assertSame('Child cancelling...', $harness->screen()->workingMessage());
        $this->assertStringNotContainsString('Child cancel failed', $harness->plainScreenText());
    }

    #[Test]
    public function escOnTerminalChildInLiveViewDoesNotCancelParent(): void
    {
        $this->state->activity = RunActivityStateEnum::Running;
        $this->state->handle = new RunHandle('parent-run-terminal-esc');

        $child = new SubagentLiveChildDTO(
            agentRunId: 'child-run-terminal',
            artifactId: 'agent_terminal',
            agentName: 'scout',
            status: SubagentLiveStatusEnum::Failed,
            taskSummary: 'task',
            lastActivityAtMs: 1,
            model: 'deepseek/deepseek-v4-flash',
            reasoning: 'medium',
        );
        $this->state->subagentLiveView->enter($child);
        $this->state->subagentLiveView->childActivity = RunActivityStateEnum::Failed;

        $this->client->expects($this->never())->method('cancel');

        $this->dispatchCancelEvent();

        $this->assertSame(RunActivityStateEnum::Failed, $this->state->subagentLiveView->childActivity);
        $this->assertSame(RunActivityStateEnum::Running, $this->state->activity);
    }

    #[Test]
    public function escWithStaleChildQuestionInMainDoesNotCancelQuestionOrParentCascade(): void
    {
        $this->state->activity = RunActivityStateEnum::Running;
        $this->state->handle = new RunHandle('parent-run-stale-q');
        $this->assertFalse($this->state->subagentLiveView->active);

        $cancelled = false;
        $coordinator = new QuestionCoordinator();
        $coordinator->enqueue(
            new QuestionRequest(
                requestId: 'stale_child_q',
                kind: QuestionKind::Text,
                prompt: 'Stale child question',
                runId: 'child-run-stale'),
            onCancel: static function () use (&$cancelled): void {
                $cancelled = true;
            },
        );

        $this->client->expects($this->once())
            ->method('cancel')
            ->with('parent-run-stale-q');

        $this->dispatchCancelEvent(questionCoordinator: $coordinator);

        $this->assertFalse($cancelled, 'Stale child question must not be cancelled from main');
        $this->assertTrue($coordinator->actionRequired());
        $this->assertSame(RunActivityStateEnum::Cancelling, $this->state->activity);
    }

    #[Test]
    public function escWithActiveTextQuestionCancelsQuestionNotChildOrParent(): void
    {
        $this->state->activity = RunActivityStateEnum::Running;
        $this->state->handle = new RunHandle('parent-run-text-question');

        $child = new SubagentLiveChildDTO(
            agentRunId: 'child-run-text-question',
            artifactId: 'agent_text_question',
            agentName: 'scout',
            status: SubagentLiveStatusEnum::WaitingHuman,
            taskSummary: 'task',
            lastActivityAtMs: 1,
            model: 'deepseek/deepseek-v4-flash',
            reasoning: 'medium',
        );
        $this->state->subagentLiveView->enter($child);
        $this->state->subagentLiveView->childActivity = RunActivityStateEnum::WaitingHuman;

        $cancelled = false;
        $coordinator = new QuestionCoordinator();
        $coordinator->enqueue(
            new QuestionRequest(
                requestId: 'child_hitl_text',
                kind: QuestionKind::Text,
                prompt: 'Which file should the scout inspect next?',
                runId: 'child-run-text-question'),
            onCancel: static function () use (&$cancelled): void {
                $cancelled = true;
            },
        );
        $this->assertTrue($coordinator->actionRequired());

        $this->client->expects($this->never())
            ->method('cancel');

        $this->dispatchCancelEvent(questionCoordinator: $coordinator);

        $this->assertTrue($cancelled, 'ESC must invoke the question cancel callback for text HITL');
        $this->assertFalse($coordinator->actionRequired(), 'Text HITL should be dismissed by ESC');
        $this->assertSame(RunActivityStateEnum::Running, $this->state->subagentLiveView->childActivity);
        $this->assertSame(RunActivityStateEnum::Running, $this->state->activity);
    }

    #[Test]
    public function escWithOpenQuestionOverlayDoesNotCancelChildOrParent(): void
    {
        $this->state->activity = RunActivityStateEnum::Running;
        $this->state->handle = new RunHandle('parent-run-overlay');

        $child = new SubagentLiveChildDTO(
            agentRunId: 'child-run-overlay',
            artifactId: 'agent_overlay',
            agentName: 'scout',
            status: SubagentLiveStatusEnum::Running,
            taskSummary: 'task',
            lastActivityAtMs: 1,
            model: 'deepseek/deepseek-v4-flash',
            reasoning: 'medium',
        );
        $this->state->subagentLiveView->enter($child);
        $this->state->subagentLiveView->childActivity = RunActivityStateEnum::Running;

        $this->client->expects($this->never())
            ->method('cancel');

        $coordinator = new QuestionCoordinator();
        $coordinator->enqueue(
            new QuestionRequest(
                requestId: 'child_hitl_overlay',
                kind: QuestionKind::Choice,
                prompt: 'Which file should the scout inspect next?',
                runId: 'child-run-overlay',
                allowOther: true),
        );
        $this->assertTrue($coordinator->actionRequired());

        $ctrlRef = new \ReflectionClass(QuestionController::class);
        $controller = $ctrlRef->newInstanceWithoutConstructor();
        $ctrlRef->getProperty('isOpen')->setValue($controller, true);
        $this->assertTrue($controller->isOpen());

        $this->dispatchCancelEvent(questionController: $controller, questionCoordinator: $coordinator);

        $this->assertSame(RunActivityStateEnum::Running, $this->state->subagentLiveView->childActivity);
        $this->assertSame(RunActivityStateEnum::Running, $this->state->activity);
    }

    // ── Free-form typing (__other__): ESC must not cancel run ──

    #[Test]
    public function testEscDuringFreeFormDoesNotCancelRun(): void
    {
        // Regression guard for the user-reported bug: pressing ESC
        // during free-form typing (awaitingFreeForm=true) must NOT
        // call client->cancel(). The CancelListener guard returns
        // early and calls restoreFromFreeForm() instead. A revert
        // of the isAwaitingFreeForm() guard would fail this test.

        $this->state->activity = RunActivityStateEnum::Running;
        $this->state->handle = new RunHandle('run-freeform');

        $this->client->expects($this->never())
            ->method('cancel');

        // Create a QuestionController with awaitingFreeForm=true
        $tui = new Tui();
        $theme = new TuiTheme(new ThemePalette('test'));
        $promptEditor = new PromptEditor();
        $screen = new ChatScreen($theme, 'test-session', $promptEditor);
        $qc = new QuestionController(new QuestionCoordinator(), $screen);
        $qcRef = new \ReflectionClass($qc);
        $awaitProp = $qcRef->getProperty('awaitingFreeForm');
        $awaitProp->setValue($qc, true);
        $this->assertTrue($qc->isAwaitingFreeForm());

        // Pass the pre-configured controller to dispatchCancelEvent
        $this->dispatchCancelEvent(captureErrorEnv: '1', questionController: $qc, screen: $screen);

        // After dispatch, restoreFromFreeForm() should have reset the flag
        // (regardless of whether it could re-open — no screen in this path)
        $this->assertFalse($qc->isAwaitingFreeForm(), 'restoreFromFreeForm must reset awaitingFreeForm');

        // THE KEY ASSERTION: client->cancel() was never called despite the
        // run being active with a valid handle and awaitingFreeForm=true.
        // If the isAwaitingFreeForm() guard were removed, the cancel would
        // fire and this assertion (via expects(never)) would fail.
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iter = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iter as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }

    /**
     * Register the CancelListener and extract its CancelEvent handler,
     * then invoke it (without needing a real CancelEvent — the closure
     * doesn't use the $event parameter).
     */
    private function dispatchCancelEvent(
        ?string $captureErrorEnv = '1',
        ?QuestionController $questionController = null,
        ?QuestionCoordinator $questionCoordinator = null,
        ?ChatScreen $screen = null,
    ): ChatScreen {
        $tui = new Tui();
        $theme = new TuiTheme(new ThemePalette('test'));
        $promptEditor = new PromptEditor();
        $screen ??= new ChatScreen($theme, 'test-session', $promptEditor);

        $appConfig = new AppConfig(
            tui: new TuiConfig(theme: 'default'),
            logging: new LoggingConfig(),
            cwd: $this->tmpDir,
        );
        $sessionStore = new HatfieldSessionStore(
            appConfig: $appConfig,
            entityManager: $this->createStub(EntityManagerInterface::class),
            dispatcher: new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));

        $boundary = new RuntimeExceptionBoundary(new RuntimeErrorCaptureConfig(captureErrors: '0' !== $captureErrorEnv), new NullLogger());

        $questionCoordinator ??= new QuestionCoordinator();
        $questionController ??= new QuestionController($questionCoordinator, $screen);

        $services = $this->createSessionServices(
            tui: $tui,
            state: $this->state,
            screen: $screen,
            questionCoordinator: $questionCoordinator,
            questionController: $questionController,
        );
        $context = $this->buildTuiContext()
            ->withTui($tui)
            ->withClient($this->client)
            ->withState($this->state)
            ->withScreen($screen)
            ->withSessionServices($services)
            ->build();

        $listener = new CancelListener($this->logger, $boundary);
        $listener->register($context);

        // Extract and invoke the CancelEvent handler
        $dispatcher = $tui->getEventDispatcher();
        $listeners = $dispatcher->getListeners(CancelEvent::class);
        $this->assertNotEmpty($listeners, 'CancelEvent listener was not registered');
        ($listeners[0])(new CancelEvent(new TextWidget()));

        return $screen;
    }
}

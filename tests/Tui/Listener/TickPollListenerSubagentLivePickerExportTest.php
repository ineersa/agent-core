<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeErrorCaptureConfig;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeExceptionBoundary;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Ineersa\CodingAgent\Tests\Support\ExplicitSessionStoreFactory;
use Ineersa\CodingAgent\Tests\Support\SessionProviderTestFactory;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\Tui\Editor\PromptEditor;
use Ineersa\Tui\Listener\RuntimeQuestionEventHandler;
use Ineersa\Tui\Listener\TickPollListener;
use Ineersa\Tui\Picker\PickerOverlay;
use Ineersa\Tui\Picker\SubagentLivePickerController;
use Ineersa\Tui\Question\QuestionController;
use Ineersa\Tui\Question\QuestionCoordinator;
use Ineersa\Tui\Runtime\RunActivityStateEnum;
use Ineersa\Tui\Runtime\RuntimeEventPoller;
use Ineersa\Tui\Runtime\SubagentLiveChildViewPoller;
use Ineersa\Tui\Runtime\TuiRuntimeEventApplier;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Runtime\TuiTickDispatcher;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Tests\Support\SessionEventsExportServiceFactory;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Theme\TuiTheme;
use Ineersa\Tui\Transcript\TranscriptDisplayState;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Tui\Tui;

/** @covers \Ineersa\Tui\Listener\TickPollListener */
final class TickPollListenerSubagentLivePickerExportTest extends TestCase
{
    use TuiRuntimeContextBuilderTrait;

    public function testTickRestoresPickerExportFeedbackInsteadOfWorkingMessage(): void
    {
        $state = new TuiSessionState('session-picker-export');
        $state->handle = new RunHandle('session-picker-export', 'running');
        $state->activity = RunActivityStateEnum::Running;
        $state->subagentLiveView->pickerFeedbackMessage = 'Child agent exported to: /tmp/hatfield-child-agent_x.html';

        $screen = $this->screenFor('session-picker-export');
        $picker = $this->pickerReportingOpen($state, $screen);
        $screen->setWorkingMessage('Working...');

        $this->runOneTick($state, $screen, $picker);

        $msg = $this->workingMessage($screen);
        $this->assertStringContainsString('Child agent exported to:', $msg);
        $this->assertStringNotContainsString('Working...', $msg);
    }

    public function testTickDoesNotRewriteUnchangedPickerFeedback(): void
    {
        $state = new TuiSessionState('session-picker-unchanged');
        $state->activity = RunActivityStateEnum::Running;
        $state->handle = new RunHandle('session-picker-unchanged', 'running');
        $feedback = 'Child agent exported to: /tmp/hatfield-child-agent_unchanged.html';
        $state->subagentLiveView->pickerFeedbackMessage = $feedback;
        $state->subagentLiveView->lastPickerFeedbackWorkingMessage = $feedback;

        $screen = $this->screenFor('session-picker-unchanged');
        $picker = $this->pickerReportingOpen($state, $screen);
        $screen->setWorkingMessage($feedback);

        $this->runOneTick($state, $screen, $picker);

        $this->assertSame($feedback, $this->workingMessage($screen));
    }

    public function testTickRestoresPickerExportFailureFeedback(): void
    {
        $state = new TuiSessionState('session-picker-fail');
        $state->activity = RunActivityStateEnum::Idle;
        $state->subagentLiveView->pickerFeedbackMessage = 'Session child-run has no events to export.';

        $screen = $this->screenFor('session-picker-fail');
        $picker = $this->pickerReportingOpen($state, $screen);
        $screen->setWorkingMessage('Working...');

        $this->runOneTick($state, $screen, $picker);

        $this->assertSame('Session child-run has no events to export.', $this->workingMessage($screen));
    }

    private function screenFor(string $sessionId): ChatScreen
    {
        return new ChatScreen(
            new TuiTheme(new ThemePalette('test')),
            $sessionId,
            new PromptEditor(),
            new TuiTranscriptConfig(),
            new TranscriptDisplayState(),
        );
    }

    private function workingMessage(ChatScreen $screen): string
    {
        return $screen->workingMessage();
    }

    private function pickerReportingOpen(TuiSessionState $state, ChatScreen $screen): SubagentLivePickerController
    {
        $questionCoordinator = new QuestionCoordinator();
        $questionController = new QuestionController($questionCoordinator, $screen);
        $picker = new SubagentLivePickerController(
            new Tui(),
            $screen,
            $state,
            $this->createStub(AgentSessionClient::class),
            new SubagentLiveChildViewPoller(new TranscriptProjector(new EventDispatcher(), new TranscriptProjectionState()), new NullLogger(), SubagentProgressSerializerTestSupport::denormalizer()),
            SessionProviderTestFactory::childSnapshots($this->createStub(EventStoreInterface::class)),
            new SessionAgentArtifactPathResolver(ExplicitSessionStoreFactory::create($this->createStub(EntityManagerInterface::class), '/tmp')),
            SessionEventsExportServiceFactory::create(),
            $questionCoordinator,
            $questionController,
        );
        $overlay = new PickerOverlay();
        $overlayRef = new \ReflectionProperty(SubagentLivePickerController::class, 'overlay');
        $overlayRef->setValue($picker, $overlay);
        $openRef = new \ReflectionProperty(PickerOverlay::class, 'isOpen');
        $openRef->setValue($overlay, true);

        return $picker;
    }

    private function runOneTick(TuiSessionState $state, ChatScreen $screen, SubagentLivePickerController $picker): void
    {
        $poller = new RuntimeEventPoller(
            new TuiRuntimeEventApplier(new TranscriptProjector(new EventDispatcher(), new TranscriptProjectionState()), SubagentProgressSerializerTestSupport::denormalizer(), null),
            new NullLogger(),
            new RuntimeExceptionBoundary(new RuntimeErrorCaptureConfig(), new NullLogger()),
            SessionProviderTestFactory::transcripts($this->createStub(RunHistorySourceProviderInterface::class)),
        );

        $services = $this->createSessionServices(
            tui: new Tui(),
            state: $state,
            screen: $screen,
            parentPoller: $poller,
            childPoller: new SubagentLiveChildViewPoller(new TranscriptProjector(new EventDispatcher(), new TranscriptProjectionState()), new NullLogger(), SubagentProgressSerializerTestSupport::denormalizer()),
            subagentLivePicker: $picker,
        );
        $context = $this->buildTuiContext()
            ->withTui(new Tui())
            ->withClient($this->createStub(AgentSessionClient::class))
            ->withState($state)
            ->withScreen($screen)
            ->withSessionServices($services)
            ->build();

        $listener = new TickPollListener(new RuntimeQuestionEventHandler());
        $listener->register($context);
        $handlerRef = new \ReflectionProperty(TuiTickDispatcher::class, 'handlers');
        ($handlerRef->getValue($context->ticks)[0])();
    }
}

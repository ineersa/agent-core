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
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\Tui\Command\CommandMetadata;
use Ineersa\Tui\Command\CommandParser;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\SlashCommandCatalog;
use Ineersa\Tui\Command\SlashCommandHandler;
use Ineersa\Tui\Command\SlashCommandRegistry;
use Ineersa\Tui\Command\SubagentLiveInputPolicy;
use Ineersa\Tui\Command\SubmissionRouter;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\Editor\PromptEditor;
use Ineersa\Tui\ImagePaste\PastedImageSubmissionService;
use Ineersa\Tui\ImagePaste\PastedImageValidationService;
use Ineersa\Tui\Listener\SubmitListener;
use Ineersa\Tui\Question\QuestionCoordinator;
use Ineersa\Tui\Question\QuestionKind;
use Ineersa\Tui\Question\QuestionRequest;
use Ineersa\Tui\Runtime\RunActivityStateEnum;
use Ineersa\Tui\Runtime\SubagentLiveChildDTO;
use Ineersa\Tui\Runtime\SubagentLiveStatusEnum;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Transcript\TranscriptBlockFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Tui\Event\SubmitEvent;
use Symfony\Component\Tui\Tui;

final class SubmitListenerSubagentLiveInputTest extends TestCase
{
    use TuiRuntimeContextBuilderTrait;

    private TuiSessionState $state;
    /** @var AgentSessionClient&MockObject */
    private AgentSessionClient $client;
    private SubmissionRouter $router;
    private QuestionCoordinator $questionCoordinator;

    /** @var array<string, int> */
    private array $handlerCalls = [];

    protected function setUp(): void
    {
        $this->state = new TuiSessionState('parent-session');
        $this->state->handle = new RunHandle('parent-run-1');
        $this->client = $this->createMock(AgentSessionClient::class);
        $this->questionCoordinator = new QuestionCoordinator();
        $this->handlerCalls = [];

        // Built-in commands are already in the catalog; /tasks stands in for
        // an extension or prompt-template command.
        $catalog = new SlashCommandCatalog();
        $catalog->register(new CommandMetadata(name: 'tasks', description: 'test', usage: '/tasks'), $this->countingHandler('tasks'));
        $registry = new SlashCommandRegistry($catalog);
        foreach (['new', 'resume', 'rename', 'agents-main', 'agents-live'] as $name) {
            $registry->bind($name, $this->countingHandler($name));
        }

        $this->router = new SubmissionRouter(new CommandParser(), $registry);
        $this->enterLiveView(childRunId: 'child-run-1', childActivity: RunActivityStateEnum::Running);
    }

    #[Test]
    public function liveViewPlainTextSendsSteerToChildRunNotParent(): void
    {
        $this->client->expects($this->once())
            ->method('send')
            ->with(
                'child-run-1',
                $this->callback(static fn (UserCommand $cmd): bool => UserCommandTypeEnum::Steer === $cmd->type && 'next step please' === $cmd->text),
            );

        $screen = $this->dispatchSubmit('next step please');

        $this->assertStringContainsString('Sent steer to subagent scout', $this->liveWorkingMessage($screen));
        $this->assertSame([], $this->state->transcript, 'Child-directed text must not echo into parent transcript');
    }

    #[Test]
    public function liveViewTerminalChildBlocksNormalTextWithoutSendingToChildOrParent(): void
    {
        $this->enterLiveView(childRunId: 'child-run-1', childActivity: RunActivityStateEnum::Completed, status: SubagentLiveStatusEnum::Completed);

        $this->client->expects($this->never())->method('send');
        $this->client->expects($this->never())->method('start');

        $screen = $this->dispatchSubmit('continue after completion');

        $this->assertStringContainsString('/agents-main', $this->liveWorkingMessage($screen));
        $this->assertStringContainsString('finished', strtolower($this->liveWorkingMessage($screen)));
        $this->assertNotEmpty($this->state->subagentLiveView->childTranscript());
        $this->assertSame(TranscriptBlockKindEnum::Error, $this->state->subagentLiveView->childTranscript()[0]->kind);
        $this->assertSame(RunActivityStateEnum::Completed, $this->state->subagentLiveView->childActivity);
    }

    #[Test]
    public function liveViewBlocksNewResumeTasksAndShellWithoutInvokingHandlers(): void
    {
        $this->client->expects($this->never())->method('send');
        $this->client->expects($this->never())->method('start');

        foreach (['/new', '/resume sid', '/tasks', '/rename x', '!pwd'] as $text) {
            $screen = $this->dispatchSubmit($text);
            $this->assertStringContainsString('/agents-main', $this->liveWorkingMessage($screen), $text);
            $this->assertSame(0, $this->handlerCalls[$text] ?? 0, $text);
            $this->assertNotEmpty($this->state->subagentLiveView->childTranscript(), $text);
            $this->assertSame(
                TranscriptBlockKindEnum::Error,
                $this->state->subagentLiveView->childTranscript()[\count($this->state->subagentLiveView->childTranscript()) - 1]->kind,
                $text,
            );
        }
    }

    #[Test]
    public function liveViewAllowsAgentsMainAndAgentsLiveHandlers(): void
    {
        $this->client->expects($this->never())->method('send');

        $this->dispatchSubmit('/agents-main');
        $this->assertGreaterThan(0, $this->handlerCalls['/agents-main'] ?? 0);

        $this->enterLiveView('child-run-1', RunActivityStateEnum::Running);
        $this->dispatchSubmit('/agents-live');
        $this->assertGreaterThan(0, $this->handlerCalls['/agents-live'] ?? 0);
    }

    #[Test]
    public function liveViewNavigationSlashBypassesActiveQuestionAnswer(): void
    {
        $answered = false;
        $this->questionCoordinator->enqueue(
            new QuestionRequest(
                requestId: 'child_hitl_submit_bypass',
                kind: QuestionKind::Text,
                prompt: 'Which file should the scout inspect next?',
                runId: 'child-run-1'),
            onAnswer: static function (mixed $answer) use (&$answered): void {
                $answered = true;
            },
        );

        $this->client->expects($this->never())->method('send');

        $this->dispatchSubmit('/agents-live');

        $this->assertGreaterThan(0, $this->handlerCalls['/agents-live'] ?? 0);
        $this->assertFalse($answered, 'Navigation slash must not be consumed as the active question answer');
        $this->assertTrue($this->questionCoordinator->actionRequired(), 'Question must remain active after navigation slash');
    }

    #[Test]
    public function mainViewSlashStillRoutesNormallyWhenLiveViewInactive(): void
    {
        $this->state->subagentLiveView->exit();

        $this->client->expects($this->never())->method('send');

        $this->dispatchSubmit('/tasks');
        $this->assertGreaterThan(0, $this->handlerCalls['/tasks'] ?? 0);
    }

    public function recordHandlerCall(string $text): void
    {
        $this->handlerCalls[$text] = ($this->handlerCalls[$text] ?? 0) + 1;
    }

    private function enterLiveView(
        string $childRunId,
        RunActivityStateEnum $childActivity,
        SubagentLiveStatusEnum $status = SubagentLiveStatusEnum::Running,
    ): void {
        $child = new SubagentLiveChildDTO(
            agentRunId: $childRunId,
            artifactId: 'agent_fixture',
            agentName: 'scout',
            status: $status,
            taskSummary: 'Inspect routing',
            lastActivityAtMs: 1,
            model: 'deepseek/deepseek-v4-flash',
            reasoning: 'medium',
        );
        $this->state->subagentLiveView->enter($child);
        $this->state->subagentLiveView->childActivity = $childActivity;
        $this->state->subagentLiveView->replaceChildTranscript([]);
    }

    private function countingHandler(string $name): SlashCommandHandler
    {
        return new class($this, $name) implements SlashCommandHandler {
            public function __construct(
                private SubmitListenerSubagentLiveInputTest $test,
                private string $name,
            ) {
            }

            public function handle(SlashCommand $command): TranscriptMessage
            {
                $this->test->recordHandlerCall($command->originalText);

                return new TranscriptMessage('handled '.$this->name, 'system');
            }
        };
    }

    private function liveWorkingMessage(ChatScreen $screen): string
    {
        return $screen->workingMessage();
    }

    private function dispatchSubmit(string $text): ChatScreen
    {
        $tui = new Tui();
        $theme = new DefaultTheme(new ThemePalette('test'));
        $promptEditor = new PromptEditor();
        $screen = new ChatScreen($theme, $this->state->sessionId, $promptEditor);
        $promptEditor->getWidget()->setText($text);

        $context = $this->buildTuiContext()
            ->withTui($tui)
            ->withClient($this->client)
            ->withState($this->state)
            ->withScreen($screen)
            ->withSessionServices($this->createSessionServices(
                tui: $tui,
                state: $this->state,
                screen: $screen,
                questionCoordinator: $this->questionCoordinator,
                submissionRouter: $this->router,
            ))
            ->build();

        $listener = new SubmitListener(
            extensionEvents: new ExtensionSessionEventPublisher(new EventDispatcher(), new NullLogger()),
            sessionStore: $context->sessionStore,
            blockFactory: new TranscriptBlockFactory(),
            subagentLiveInputPolicy: new SubagentLiveInputPolicy(),
            logger: new NullLogger(),
            pastedImageSubmissionService: new PastedImageSubmissionService(
                new PastedImageValidationService(new ImageToolConfig(), new TestLogger()),
                $context->sessionStore,
                new AppConfig(
                    tui: new TuiConfig(theme: 'default'),
                    logging: new LoggingConfig(),
                    sessions: new SessionsConfig(),
                    cwd: getcwd() ?: '/tmp',
                ),
                new TranscriptBlockFactory(),
                new TestLogger(),
            ),
        );
        $listener->register($context);

        $listeners = $tui->getEventDispatcher()->getListeners(SubmitEvent::class);
        $this->assertNotEmpty($listeners);
        ($listeners[0])(new SubmitEvent($promptEditor->getWidget(), $text));

        return $screen;
    }
}

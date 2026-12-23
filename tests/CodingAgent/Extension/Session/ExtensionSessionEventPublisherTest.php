<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension\Session;

use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum as Type;
use Ineersa\CodingAgent\Tests\Support\SessionEventRecorder;
use Ineersa\Hatfield\ExtensionApi\Session\Event\AssistantMessageCompletedEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\BackgroundJobEndedEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\ChildExecutionStartedEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\InputRequestedEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\InputRequestTypeEnum;
use Ineersa\Hatfield\ExtensionApi\Session\Event\InputResolvedEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\SessionClosingEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\SessionSelectedEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\SessionTitleChangedEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\ToolFinishedEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\ToolStartedEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\TurnCompletedEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\TurnFailedEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\TurnStartedEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\UserPromptSubmittedEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class ExtensionSessionEventPublisherTest extends TestCase
{
    public function testPublishesLiveMainEventsOfTheSelectedSessionOnce(): void
    {
        $dispatcher = new EventDispatcher();
        $recorder = new SessionEventRecorder();
        $dispatcher->addSubscriber($recorder);
        $publisher = new ExtensionSessionEventPublisher($dispatcher, new NullLogger());
        $publisher->publish(new RuntimeEvent(Type::TurnStarted->value, 's', 1));
        $publisher->select('s', true);
        $publisher->select('s', false);
        $child = ['child_run_id' => 'child', 'child_sequence' => 4];
        foreach ([
            new RuntimeEvent(Type::TurnStarted->value, 's', 2, ['trigger' => 'schedule', 'prompt' => 'private']),
            new RuntimeEvent(Type::TurnStarted->value, 's', 2),
            new RuntimeEvent(Type::TurnStarted->value, 'child', 3),
            new RuntimeEvent(Type::AssistantMessageCompleted->value, 's', 3, ['content' => [['type' => 'text', 'text' => 'First'], ['type' => 'tool_call'], ['type' => 'text', 'text' => 'Second']]]),
            new RuntimeEvent(Type::AssistantMessageCompleted->value, 's', 4, ['text' => 'Flat', 'content' => [['type' => 'text', 'text' => 'Ignored']]]),
            new RuntimeEvent(Type::HumanInputRequested->value, 's', 5, ['question_id' => 'q']),
            new RuntimeEvent(Type::HumanInputRequested->value, 's', 6, ['request_id' => 'r', 'question_id' => 'q', 'approval_context' => []]),
            new RuntimeEvent(Type::HumanInputAnswered->value, 's', 7, ['request_id' => 'r']),
            new RuntimeEvent(Type::ToolExecutionStarted->value, 's', 8, ['tool_call_id' => 'call', 'tool_name' => 'bash', 'arguments' => 'private']),
            new RuntimeEvent(Type::ToolExecutionFailed->value, 's', 9, ['tool_call_id' => 'call']),
            new RuntimeEvent(Type::ToolExecutionFailed->value, 's', 10),
            new RuntimeEvent(Type::ChildExecutionStarted->value, 's', 0, $child),
            new RuntimeEvent(Type::ChildExecutionStarted->value, 's', 0, ['child_run_id' => 's', 'child_sequence' => 4]),
            new RuntimeEvent(Type::ChildInputObserved->value, 's', 0, $child + ['phase' => 'permission', 'request_id' => 'cr']),
            new RuntimeEvent(Type::BackgroundJobEnded->value, 's', 0, ['owner_run_id' => 'child', 'job_id' => 'bash:1']),
            new RuntimeEvent(Type::BackgroundJobEnded->value, 's', 0, ['owner_run_id' => 'child', 'job_id' => 'bad id']),
            new RuntimeEvent(Type::RunCompleted->value, 's', 11),
            new RuntimeEvent(Type::RunCompleted->value, 's', 11),
        ] as $event) {
            $publisher->publish($event);
        }

        $this->assertEquals([
            new SessionSelectedEvent('s', true),
            new TurnStartedEvent('s', 2, 'schedule'),
            new AssistantMessageCompletedEvent('s', 3, "First\n\nSecond"),
            new AssistantMessageCompletedEvent('s', 4, 'Flat'),
            new InputRequestedEvent('s', 5, 'q', InputRequestTypeEnum::Question),
            new InputRequestedEvent('s', 6, 'r', InputRequestTypeEnum::Approval),
            new InputResolvedEvent('s', 7, 'r'),
            new ToolStartedEvent('s', 8, 'call', 'bash'),
            new ToolFinishedEvent('s', 9, 'call'),
            new ChildExecutionStartedEvent('s', 4, 'child'),
            new InputRequestedEvent('s', 4, 'cr', InputRequestTypeEnum::Approval, 'child'),
            new BackgroundJobEndedEvent('s', 'child', 'bash:1'),
            new TurnCompletedEvent('s', 11),
        ], $recorder->events);
    }

    public function testSessionBoundariesResetSelectionAndOnlyCloseDispatchesClosing(): void
    {
        $dispatcher = new EventDispatcher();
        $recorder = new SessionEventRecorder();
        $dispatcher->addSubscriber($recorder);
        $publisher = new ExtensionSessionEventPublisher($dispatcher, new NullLogger());
        $publisher->select('s', false);
        $publisher->publish(new RuntimeEvent(Type::TurnStarted->value, 's', 5));
        $publisher->resumeAfter(3);
        $publisher->publish(new RuntimeEvent(Type::RunCompleted->value, 's', 6));
        $publisher->resumeAfter(8);
        $publisher->publish(new RuntimeEvent(Type::RunCompleted->value, 's', 8));
        $publisher->clear();
        $this->assertSame('', $publisher->sessionId());
        $publisher->publish(new RuntimeEvent(Type::TurnStarted->value, 's', 6));
        $publisher->close();
        $publisher->select('s', true);
        // A new controller replays from the start of the selection.
        $publisher->publish(new RuntimeEvent(Type::TurnStarted->value, 's', 1));
        $publisher->close();
        $this->assertSame('', $publisher->sessionId());

        $this->assertEquals([
            new SessionSelectedEvent('s', false),
            new TurnStartedEvent('s', 5, null),
            new TurnCompletedEvent('s', 6),
            new SessionSelectedEvent('s', true),
            new TurnStartedEvent('s', 1, null),
            new SessionClosingEvent('s', 'graceful'),
        ], $recorder->events);
    }

    public function testDispatchesInputDetailsAndUnmodifiedFailureWithoutConfusingItWithQuit(): void
    {
        $dispatcher = new EventDispatcher();
        $recorder = new SessionEventRecorder();
        $dispatcher->addSubscriber($recorder);
        $publisher = new ExtensionSessionEventPublisher($dispatcher, new NullLogger());
        $publisher->select('s', false);
        $choices = [['label' => 'Yes', 'description' => 'Proceed']];
        $publisher->publish(new RuntimeEvent(Type::HumanInputRequested->value, 's', 1, ['question_id' => 'q', 'prompt' => 'Continue?', 'choices' => $choices]));
        $publisher->publish(new RuntimeEvent(Type::HumanInputRequested->value, 's', 2, ['request_id' => 'a', 'approval_context' => [], 'tool_name' => 'test_tool', 'arguments' => ['foo' => 3]]));
        $publisher->publish(new RuntimeEvent(Type::ChildInputObserved->value, 's', 0, ['child_run_id' => 'c', 'child_sequence' => 9, 'phase' => 'question', 'request_id' => 'cq', 'prompt' => 'Child?', 'choices' => $choices]));
        $publisher->publish(new RuntimeEvent(Type::UserMessageSubmitted->value, 's', 3, ['text' => 'Injected by extension', 'metadata' => ['extension_message' => ['source' => 'mail']]]));
        $publisher->publish(new RuntimeEvent(Type::UserMessageSubmitted->value, 's', 4, ['text' => 'Injected without provenance']));
        $publisher->promptSubmitted('s', 'Actual input');
        $publisher->publish(new RuntimeEvent(Type::RunFailed->value, 's', 5, ['error' => " Provider: bad request\n"]));
        $publisher->publish(new RuntimeEvent(Type::RunFailed->value, 's', 6, ['error' => 'Original runtime error']));
        $publisher->publish(new RuntimeEvent(Type::HumanInputRequested->value, 's', 7, ['question_id' => 'confirm', 'prompt' => 'Yes or no?', 'schema' => ['type' => 'boolean']]));
        $publisher->publish(new RuntimeEvent(Type::ChildInputObserved->value, 's', 0, ['child_run_id' => 'c', 'child_sequence' => 10, 'phase' => 'question', 'request_id' => 'confirm-child', 'prompt' => 'Allow?', 'schema' => ['type' => 'boolean']]));
        $publisher->close();

        $confirmOptions = [['label' => 'Yes', 'description' => ''], ['label' => 'No', 'description' => '']];
        $this->assertEquals([
            new SessionSelectedEvent('s', false),
            new InputRequestedEvent('s', 1, 'q', InputRequestTypeEnum::Question, question: 'Continue?', options: $choices),
            new InputRequestedEvent('s', 2, 'a', InputRequestTypeEnum::Approval, toolName: 'test_tool', arguments: ['foo' => 3]),
            new InputRequestedEvent('s', 9, 'cq', InputRequestTypeEnum::Question, 'c', question: 'Child?', options: $choices),
            new UserPromptSubmittedEvent('s', 'Actual input'),
            new TurnFailedEvent('s', 5, " Provider: bad request\n"),
            new TurnFailedEvent('s', 6, 'Original runtime error'),
            new InputRequestedEvent('s', 7, 'confirm', InputRequestTypeEnum::Question, question: 'Yes or no?', options: $confirmOptions),
            new InputRequestedEvent('s', 10, 'confirm-child', InputRequestTypeEnum::Question, 'c', question: 'Allow?', options: $confirmOptions),
            new SessionClosingEvent('s', 'graceful'),
        ], $recorder->events);
    }

    public function testTitleChangeIsPublishedOnlyForTheSelectedSession(): void
    {
        $dispatcher = new EventDispatcher();
        $recorder = new SessionEventRecorder();
        $dispatcher->addSubscriber($recorder);
        $publisher = new ExtensionSessionEventPublisher($dispatcher, new NullLogger());
        $publisher->titleChanged('s', 'Before selection');
        $publisher->select('s', true);
        $publisher->titleChanged('other', 'Other session');
        $publisher->titleChanged('s', 'Renamed');
        $publisher->clear();
        $publisher->titleChanged('s', 'After clear');

        $this->assertEquals([
            new SessionSelectedEvent('s', true),
            new SessionTitleChangedEvent('s', 'Renamed'),
        ], $recorder->events);
    }

    public function testListenerFailureIsLoggedWithoutStoppingLaterListenersOrPublication(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(TurnStartedEvent::class, static function (): void {
            throw new \RuntimeException('Listener failed');
        }, 10);
        $recorder = new SessionEventRecorder();
        $dispatcher->addSubscriber($recorder);
        $logger = new BufferingLogger();
        $publisher = new ExtensionSessionEventPublisher($dispatcher, $logger);
        $publisher->select('s', false);
        $publisher->publish(new RuntimeEvent(Type::TurnStarted->value, 's', 1));
        $publisher->publish(new RuntimeEvent(Type::TurnStarted->value, 's', 2));

        $this->assertEquals([
            new SessionSelectedEvent('s', false),
            new TurnStartedEvent('s', 1, null),
            new TurnStartedEvent('s', 2, null),
        ], $recorder->events, 'A throwing listener does not hide the event from later listeners.');

        $logs = $logger->cleanLogs();
        $this->assertCount(2, $logs);
        $this->assertSame(['warning', 'extension.session_event_listener_failed', [
            'component' => 'extension_session_events', 'event_type' => 'session_event_listener_failed',
            'run_id' => 's', 'session_id' => 's',
            'extension_event' => TurnStartedEvent::class, 'exception_class' => \RuntimeException::class, 'error' => 'Listener failed',
        ]], $logs[0]);
    }
}

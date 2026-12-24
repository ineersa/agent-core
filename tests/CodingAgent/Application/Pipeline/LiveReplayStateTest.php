<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Application\Pipeline;

use Ineersa\AgentCore\Application\Handler\CoordinationActionValidator;
use Ineersa\AgentCore\Application\Handler\HookDispatcher;
use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\StepDispatcher;
use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Handler\ToolExecutor;
use Ineersa\AgentCore\Application\Pipeline\AdvanceRunHandler;
use Ineersa\AgentCore\Application\Pipeline\ApplyCommandHandler;
use Ineersa\AgentCore\Application\Pipeline\CommandMailboxPolicy;
use Ineersa\AgentCore\Application\Pipeline\LlmStepResultHandler;
use Ineersa\AgentCore\Application\Pipeline\RunCommit;
use Ineersa\AgentCore\Application\Pipeline\StartRunHandler;
use Ineersa\AgentCore\Application\Pipeline\ToolCallExtractor;
use Ineersa\AgentCore\Application\Pipeline\ToolCallResultHandler;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Replay\ReplayAssistantMessageFactory;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Compaction\CompactionPrepareResult;
use Ineersa\AgentCore\Contract\Compaction\CompactionServiceInterface;
use Ineersa\AgentCore\Contract\Compaction\CompactResult;
use Ineersa\AgentCore\Contract\Compaction\PreLlmCompactionGuardInterface;
use Ineersa\AgentCore\Contract\Tool\ToolLaunchInputStoreInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Coordination\DispatchCoordinationMessageDTO;
use Ineersa\AgentCore\Domain\Coordination\EnqueueCommandDTO;
use Ineersa\AgentCore\Domain\Coordination\RejectCommandDTO;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Message\ApplyShellCommand;
use Ineersa\AgentCore\Domain\Message\CompactionStepResult;
use Ineersa\AgentCore\Domain\Message\CompactRun;
use Ineersa\AgentCore\Domain\Message\ExecuteCompactionStep;
use Ineersa\AgentCore\Domain\Message\ExecuteShellToolCall;
use Ineersa\AgentCore\Domain\Message\LlmStepResult;
use Ineersa\AgentCore\Domain\Run\RunMetadata;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\Builder\AdvanceRunMessageBuilder;
use Ineersa\AgentCore\Tests\Support\Builder\StartRunMessageBuilder;
use Ineersa\AgentCore\Tests\Support\Builder\ToolCallBuilder;
use Ineersa\AgentCore\Tests\Support\Builder\ToolCallResultBuilder;
use Ineersa\AgentCore\Tests\Support\CoordinationActionTestRunner;
use Ineersa\AgentCore\Tests\Support\InMemoryEventStore;
use Ineersa\AgentCore\Tests\Support\LiveReplayRun;
use Ineersa\AgentCore\Tests\Support\PlatformCollaborators;
use Ineersa\AgentCore\Tests\Support\TestActiveRunContext;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\AgentCore\Tests\Support\TestTransitionFinalizerFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunEventProjector;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Application\Pipeline\ApplyShellCommandHandler;
use Ineersa\CodingAgent\Application\Pipeline\CompactionStepResultHandler;
use Ineersa\CodingAgent\Application\Pipeline\CompactRunHandler;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Extension\ChildRunExtensionAllowlistReaderInterface;
use Ineersa\CodingAgent\Extension\ExtensionCompactionHookDispatcher;
use Ineersa\CodingAgent\Extension\ExtensionHookRegistry;
use Ineersa\CodingAgent\Extension\ExtensionToolHandlerAdapter;
use Ineersa\CodingAgent\Runtime\Messenger\WorkerFailedEventSubscriber;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\EventLogMaxSeqBootstrapReader;
use Ineersa\CodingAgent\Session\FileRunSequenceAllocator;
use Ineersa\CodingAgent\Session\History\RunPresentationProjector;
use Ineersa\CodingAgent\Session\JsonlRunEventLog;
use Ineersa\CodingAgent\Session\RunHistorySourceDTO;
use Ineersa\CodingAgent\Tests\Support\HistoryEventStoreFactory;
use Ineersa\CodingAgent\Tests\Support\StubRunRelationshipReader;
use Ineersa\CodingAgent\Tests\Tool\Support\NativeToolSchemaProbe;
use Ineersa\CodingAgent\Tool\AskHuman\AskHumanPayloadFactory;
use Ineersa\CodingAgent\Tool\AskHumanTool;
use Ineersa\CodingAgent\Tool\RawAwareToolCallArgumentResolver;
use Ineersa\CodingAgent\Tool\RegistryBackedToolbox;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\Hatfield\ExtensionApi\Compaction\BeforeCompactionHookContextDTO;
use Ineersa\Hatfield\ExtensionApi\Compaction\BeforeCompactionHookInterface;
use Ineersa\Hatfield\ExtensionApi\Compaction\BeforeCompactionHookResultDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ExtensionToolHandlerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolver;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * Thesis: a run rebuilt from its own events is in the state the handlers left it
 * in. LiveReplayRun compares the whole state after every handler; the two other
 * classes that derive the run status must agree with it for the same events.
 */
#[CoversClass(RunStateReducer::class)]
#[CoversClass(RunPresentationProjector::class)]
#[CoversClass(DeferredChildRunEventProjector::class)]
final class LiveReplayStateTest extends TestCase
{
    private LiveReplayRun $run;

    protected function setUp(): void
    {
        $this->run = new LiveReplayRun();
    }

    public function testTwoStepsWithToolCallsThenAnAnswer(): void
    {
        $this->start();
        $this->answer(new Text('Reading both.'), new ToolCall('a', 'read', ['path' => 'a']), new ToolCall('b', 'read', ['path' => 'b']));
        $this->toolResult('b', 1, isError: true);
        $this->toolResult('a', 0);
        $this->advance();
        // A call id is unique within one batch only.
        $this->answer(new ToolCall('a', 'write', ['path' => 'c']));
        $this->toolResult('a', 0);
        $this->advance();
        $this->answer(new Text('Done.'));

        $this->assertSame(RunStatus::Completed, $this->run->live->status);
        $this->assertSame(['user', 'assistant', 'tool', 'tool', 'assistant', 'tool', 'assistant'], array_map(static fn (AgentMessage $message): string => $message->role, $this->run->live->messages));
        $this->assertOtherReducersAgree();
    }

    /** @param list<Text|Thinking|ToolCall> $parts */
    #[DataProvider('assistantMessages')]
    public function testAssistantMessage(array $parts, RunStatus $status): void
    {
        $this->start();
        $this->answer(...$parts);

        $this->assertSame($status, $this->run->live->status);
        $this->assertCount(2, $this->run->live->messages);
        $this->assertOtherReducersAgree();
    }

    /** @return iterable<string, array{list<Text|Thinking|ToolCall>, RunStatus}> */
    public static function assistantMessages(): iterable
    {
        yield 'text' => [[new Text('Hello.')], RunStatus::Completed];
        yield 'tools' => [[new ToolCall('a', 'read', ['path' => 'a'])], RunStatus::Running];
        yield 'thinking and text' => [[new Thinking('Hm.', 'signature'), new Text('Hello.')], RunStatus::Completed];
        yield 'nothing' => [[], RunStatus::Completed];
    }

    public function testMessageAfterTheEnd(): void
    {
        $this->start();
        $this->answer(new Text('Done.'));
        $this->followUp('More.');
        $this->answer(new Text('Done again.'));

        $this->assertCount(4, $this->run->live->messages);
        $this->assertOtherReducersAgree();
    }

    public function testFailedStep(): void
    {
        $this->start();
        $this->answerWith(error: ['message' => 'provider overloaded']);

        $this->assertSame(RunStatus::Failed, $this->run->live->status);
        $this->assertOtherReducersAgree();
    }

    public function testCancelDuringTheModelRequest(): void
    {
        $this->start();
        $this->cancel();
        $this->answerWith(stopReason: 'aborted');

        $this->assertSame(RunStatus::Cancelled, $this->run->live->status);
        $this->assertOtherReducersAgree();
    }

    public function testModelRequestAbortedWithoutACancel(): void
    {
        $this->start();
        $this->answerWith(stopReason: 'aborted');

        $this->assertSame(RunStatus::Cancelled, $this->run->live->status);
        $this->assertOtherReducersAgree();
    }

    public function testRepeatedCancelKeepsTheFirstReason(): void
    {
        $this->start();
        $this->cancel();
        $this->cancel('Stop again.');
        $this->answerWith(stopReason: 'aborted');

        $this->assertSame('Stop.', $this->run->live->errorMessage);
        $this->assertOtherReducersAgree();
    }

    public function testCancelWhileToolsRun(): void
    {
        $this->start();
        $this->answer(new ToolCall('a', 'read', ['path' => 'a']), new ToolCall('b', 'read', ['path' => 'b']));
        $this->toolResult('a', 0);
        $this->cancel();
        $this->toolResult('b', 1);

        $this->assertSame(RunStatus::Cancelled, $this->run->live->status);
        $this->assertOtherReducersAgree();
    }

    public function testMessageAfterAFailedStep(): void
    {
        $this->start();
        $this->answerWith(error: ['message' => 'provider overloaded']);
        $this->followUp('Again.');
        $this->answer(new Text('Done.'));

        $this->assertSame(RunStatus::Completed, $this->run->live->status);
        $this->assertOtherReducersAgree();
    }

    /** @param \Closure(self): void $work */
    #[DataProvider('interruptedWork')]
    public function testMessageAfterAPermanentWorkerFailure(\Closure $work): void
    {
        // A subagent leaves memory when it ends; only a top-level run continues from its live state.
        $this->start(child: false);
        $work($this);
        $this->failWorker();
        $this->assertSame(RunStatus::Failed, $this->run->live->status);
        $this->assertOtherReducersAgree();
        $failedTurn = $this->run->live->turnNo;

        $this->followUp('Again.');

        $this->assertGreaterThan($failedTurn, $this->run->live->turnNo);
        $this->answer(new Text('Done.'));
        $this->assertSame(RunStatus::Completed, $this->run->live->status);
        $this->assertOtherReducersAgree();
    }

    /** @return iterable<string, array{\Closure}> */
    public static function interruptedWork(): iterable
    {
        yield 'model request' => [static function (): void {}];
        yield 'open question' => [static fn (self $test) => $test->askHuman()];
    }

    /** @param \Closure(self): void $work */
    #[DataProvider('interruptedWork')]
    public function testFailedRunWithoutUnfinishedToolCallAcceptsMessageViaCommandHandler(\Closure $work): void
    {
        $this->start(child: false);
        $work($this);
        $this->failWorker();
        $failedTurn = $this->run->live->turnNo;

        $command = $this->command(CoreCommandKind::FollowUp, ['message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Again.']]]]);
        $result = $this->run->handle($this->commandHandler(), $command);

        $this->assertSame(RunEventTypeEnum::AgentCommandQueued->value, $result->events[0]->type);
        $bus = new TestMessageBus();
        foreach ($result->postCommitActions as $action) {
            CoordinationActionTestRunner::run($action, bus: $bus, store: $this->run->commands);
        }
        $this->assertCount(1, $bus->messages);
        $this->assertInstanceOf(AdvanceRun::class, $bus->messages[0]);

        $this->advance();
        $this->assertGreaterThan($failedTurn, $this->run->live->turnNo);
        $this->assertSame(RunStatus::Running, $this->run->live->status);
    }

    /** @param \Closure(self): void $work */
    #[DataProvider('interruptedWork')]
    public function testFailedRunWithoutUnfinishedToolCallAcceptsShellCommand(\Closure $work): void
    {
        $this->start(child: false);
        $work($this);
        $this->failWorker();
        $failedTurn = $this->run->live->turnNo;

        $command = new ApplyShellCommand($this->run->runId, $failedTurn, 'shell-1', 1, 'shell-clean-failed', '!ls');
        $result = $this->run->handle($this->shellHandler(), $command);

        $this->assertNotNull($result->nextState);
        $this->assertSame(RunStatus::Running, $result->nextState->status);
        $this->assertGreaterThan($failedTurn, $result->nextState->turnNo);
        $this->assertCount(1, $result->effects);
        $this->assertInstanceOf(ExecuteShellToolCall::class, $result->effects[0]);
        $this->assertSame(RunEventTypeEnum::AgentCommandApplied->value, $result->events[0]->type);
        $this->assertOtherReducersAgree();
    }

    #[DataProvider('restartModes')]
    public function testShellCommandRefusedAfterWorkerFailureDuringToolCall(bool $restart): void
    {
        [$live, $replayed, $events] = $this->failWorkerDuringToolCall();
        $state = $restart ? $replayed : $live;
        $command = new ApplyShellCommand($this->run->runId, $state->turnNo, 'shell-1', 1, 'shell-refused-key', '!ls');

        $result = $this->shellHandler()->handle($command, $state);

        $this->assertNotNull($result->nextState);
        $this->assertSame(RunStatus::Failed, $result->nextState->status);
        $this->assertEquals($state->messages, $result->nextState->messages);
        $this->assertSame([], $result->effects);
        $this->assertSame([], $result->nextState->pendingShellToolCalls);
        $this->assertCount(1, $result->events);
        $this->assertSame(RunEventTypeEnum::AgentCommandRejected->value, $result->events[0]->type);
        $this->assertSame('shell_command', $result->events[0]->payload['kind']);
        $this->assertSame(
            'The last run failed before a tool call returned its result. Run /repair, then send the message again.',
            $result->events[0]->payload['reason'],
        );
        $this->assertSame('shell-refused-key', $result->events[0]->payload['idempotency_key']);
        $this->assertSame('!ls', $result->events[0]->payload['text']);

        $allEvents = [...$events, ...$this->roundTripEvents($result->events)];
        $replayedAfter = LiveReplayRun::reducer()->replay(RunState::queued($this->run->runId), $allEvents);
        $this->assertSame(RunStatus::Failed, $replayedAfter->status);
        $this->assertEquals($state->messages, $replayedAfter->messages);
        if ($restart) {
            $this->assertEquals($result->nextState, $replayedAfter);
        }

        $projector = new RunPresentationProjector(new ReplayAssistantMessageFactory(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), 0, 800);
        foreach ($allEvents as $event) {
            $projector->observe($event);
        }
        $this->assertSame(RunStatus::Failed, $projector->presentation(0, $allEvents[array_key_last($allEvents)]->seq)->status);
    }

    #[DataProvider('unfinishedToolCallUserMessages')]
    public function testMessageRefusedAfterWorkerFailureDuringToolCall(string $kind, bool $restart): void
    {
        [$live, $replayed, $events] = $this->failWorkerDuringToolCall();
        $state = $restart ? $replayed : $live;
        $command = new ApplyCommand($this->run->runId, $state->turnNo, 'command', 1, $kind.'-key', $kind, [
            'message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Again.']]],
        ]);

        $result = $this->commandHandler()->handle($command, $state);

        $this->assertNotNull($result->nextState);
        $this->assertSame(RunStatus::Failed, $result->nextState->status);
        $this->assertEquals($state->messages, $result->nextState->messages);
        $this->assertCount(1, $result->events);
        $this->assertSame(RunEventTypeEnum::AgentCommandRejected->value, $result->events[0]->type);
        $this->assertSame($kind, $result->events[0]->payload['kind']);
        $this->assertSame(
            'The last run failed before a tool call returned its result. Run /repair, then send the message again.',
            $result->events[0]->payload['reason'],
        );
        $this->assertSame($command->payload['message'], $result->events[0]->payload['message']);
        $this->assertCount(1, $result->postCommitActions);
        $this->assertInstanceOf(RejectCommandDTO::class, $result->postCommitActions[0]);

        $replayedAfter = LiveReplayRun::reducer()->replay(
            RunState::queued($this->run->runId),
            [...$events, ...$this->roundTripEvents($result->events)],
        );
        $this->assertSame(RunStatus::Failed, $replayedAfter->status);
        $this->assertEquals($state->messages, $replayedAfter->messages);
        if ($restart) {
            $this->assertEquals($result->nextState, $replayedAfter);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function unfinishedToolCallUserMessages(): iterable
    {
        yield 'follow_up, live' => [CoreCommandKind::FollowUp, false];
        yield 'follow_up, after restart' => [CoreCommandKind::FollowUp, true];
        yield 'steer, live' => [CoreCommandKind::Steer, false];
        yield 'steer, after restart' => [CoreCommandKind::Steer, true];
    }

    #[DataProvider('restartModes')]
    public function testAppendMessageQueuedWithoutTurnAfterWorkerFailureDuringToolCall(bool $restart): void
    {
        [$live, $replayed, $events] = $this->failWorkerDuringToolCall();
        $state = $restart ? $replayed : $live;
        $command = new ApplyCommand($this->run->runId, $state->turnNo, 'command', 1, 'append-key', CoreCommandKind::AppendMessage, [
            'message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Background job finished.']]],
        ]);

        $result = $this->commandHandler()->handle($command, $state);

        $this->assertNotNull($result->nextState);
        $this->assertSame(RunStatus::Failed, $result->nextState->status);
        $this->assertEquals($state->messages, $result->nextState->messages);
        $this->assertCount(1, $result->events);
        $this->assertSame(RunEventTypeEnum::AgentCommandQueued->value, $result->events[0]->type);
        $this->assertCount(1, $result->postCommitActions);
        $this->assertInstanceOf(EnqueueCommandDTO::class, $result->postCommitActions[0]);
        $this->assertFalse(array_any($result->postCommitActions, static fn (object $action): bool => $action instanceof DispatchCoordinationMessageDTO));

        $replayedAfter = LiveReplayRun::reducer()->replay(
            RunState::queued($this->run->runId),
            [...$events, ...$this->roundTripEvents($result->events)],
        );
        $this->assertSame(RunStatus::Failed, $replayedAfter->status);
        $this->assertEquals($state->messages, $replayedAfter->messages);
    }

    /** @return iterable<string, array{bool}> */
    public static function restartModes(): iterable
    {
        yield 'live' => [false];
        yield 'after restart' => [true];
    }

    public function testUnclosedBatchOnFailedRunIsAcceptedAsBefore(): void
    {
        $state = new RunState(
            runId: $this->run->runId,
            status: RunStatus::Failed,
            turnNo: 1,
            lastSeq: 5,
            messages: [
                new AgentMessage('user', [['type' => 'text', 'text' => 'Go.']]),
                new AgentMessage('assistant', [], metadata: ['tool_calls' => [['id' => 'a', 'name' => 'read', 'arguments' => ['path' => 'a']]]]),
                new AgentMessage('user', [['type' => 'text', 'text' => 'Already behind the open call.']]),
            ],
            model: 'test/model',
        );
        $command = new ApplyCommand($this->run->runId, $state->turnNo, 'command', 1, 'follow-up-unclosed', CoreCommandKind::FollowUp, [
            'message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Again.']]],
        ]);

        $result = $this->commandHandler()->handle($command, $state);

        $this->assertNotNull($result->nextState);
        $this->assertCount(1, $result->events);
        $this->assertSame(RunEventTypeEnum::AgentCommandQueued->value, $result->events[0]->type);
        $this->assertTrue(array_any($result->postCommitActions, static fn (object $action): bool => $action instanceof DispatchCoordinationMessageDTO));
    }

    public function testUnclosedBatchOnFailedRunAcceptsShellCommandAsBefore(): void
    {
        $state = new RunState(
            runId: $this->run->runId,
            status: RunStatus::Failed,
            turnNo: 1,
            lastSeq: 5,
            messages: [
                new AgentMessage('user', [['type' => 'text', 'text' => 'Go.']]),
                new AgentMessage('assistant', [], metadata: ['tool_calls' => [['id' => 'a', 'name' => 'read', 'arguments' => ['path' => 'a']]]]),
                new AgentMessage('user', [['type' => 'text', 'text' => 'Already behind the open call.']]),
            ],
            model: 'test/model',
        );
        $command = new ApplyShellCommand($this->run->runId, $state->turnNo, 'shell-1', 1, 'shell-unclosed', '!ls');

        $result = $this->shellHandler()->handle($command, $state);

        $this->assertNotNull($result->nextState);
        $this->assertSame(RunStatus::Running, $result->nextState->status);
        $this->assertCount(1, $result->effects);
        $this->assertInstanceOf(ExecuteShellToolCall::class, $result->effects[0]);
        $this->assertSame(RunEventTypeEnum::AgentCommandApplied->value, $result->events[0]->type);
    }

    public function testRejectedMessage(): void
    {
        $this->start();
        $this->answer(new Text('Done.'));
        $this->run->commands->enqueue(new PendingCommand($this->run->runId, CoreCommandKind::FollowUp, 'broken', []));
        $this->advance();

        $this->assertSame(RunStatus::Completed, $this->run->live->status);
        $this->assertNull($this->run->live->errorMessage);
        $this->assertOtherReducersAgree();

        $this->run->handle($this->commandHandler(), $this->command(CoreCommandKind::Cancel, []));

        $this->assertNull($this->run->live->errorMessage);
        $this->assertOtherReducersAgree();
    }

    public function testCancelRejectsAQueuedMessageAndKeepsItsReason(): void
    {
        $this->start();
        $this->run->commands->enqueue(new PendingCommand($this->run->runId, CoreCommandKind::FollowUp, 'queued', ['message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'More.']]]]));
        $this->cancel();
        $this->assertSame('agent_command_rejected', $this->run->events[array_key_last($this->run->events)]->type);
        $this->assertSame('Stop.', $this->run->live->errorMessage);
        $this->answerWith(stopReason: 'aborted');

        $this->assertSame('Stop.', $this->run->live->errorMessage);
        $this->assertOtherReducersAgree();
    }

    public function testAnsweredQuestion(): void
    {
        $this->start();
        $this->askHuman();
        $this->assertSame(RunStatus::WaitingHuman, $this->run->live->status);
        $this->run->handle($this->commandHandler(), $this->command(CoreCommandKind::HumanResponse, ['question_id' => 'question', 'answer' => 'yes']));
        $this->advance();
        $this->answer(new Text('Done.'));

        $this->assertOtherReducersAgree();
    }

    public function testAnArrayAnExtensionToolReturnsIsDataWhateverItsKeys(): void
    {
        $data = ['kind' => 'interrupt', 'question_id' => 'q-1', 'prompt' => 'Continue?', 'schema' => ['type' => 'boolean'], 'ui_kind' => 'confirm'];
        $handler = new class($data) implements ExtensionToolHandlerInterface {
            /** @param array<string, mixed> $data */
            public function __construct(private readonly array $data)
            {
            }

            public function __invoke(array $arguments): mixed
            {
                return $this->data;
            }
        };
        $contexts = new StackToolExecutionContextAccessor();
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'lookup', description: 'Lookup', parametersJsonSchema: [], handler: new ExtensionToolHandlerAdapter($handler, $contexts, $this->createStub(ChildRunExtensionAllowlistReaderInterface::class)), promptLine: 'lookup');

        $this->start();
        $this->answer(new ToolCall('call', 'lookup', []));
        $stored = $this->executed($registry, $contexts, 'call', 'lookup', []);
        $this->toolResult('call', 0, result: $stored);

        $this->assertSame(RunStatus::Running, $this->run->live->status);
        $this->assertSame([], $this->run->live->pendingHumanInputRequests);
        $this->assertSame($data, $stored['details']['raw_result']);
        $toolMessage = $this->run->live->messages[array_key_last($this->run->live->messages)];
        $this->assertSame('tool', $toolMessage->role);
        $this->assertSame($data, json_decode($toolMessage->content[0]['text'], true, flags: \JSON_THROW_ON_ERROR));
        $this->advance();
        $this->answer(new Text('Done.'));
        $this->assertSame(RunStatus::Completed, $this->run->live->status);
        $this->assertOtherReducersAgree();
    }

    /**
     * The stored form of a question: sessions with an open or answered one are read back from it.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $question
     */
    #[DataProvider('askedQuestions')]
    public function testAskHumanStoresItsQuestionAsAPlainArray(array $arguments, array $question): void
    {
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'ask_human', description: 'Ask', parametersJsonSchema: null, handler: new AskHumanTool(new AskHumanPayloadFactory()), promptLine: 'ask_human');

        $this->start();
        $this->answer(new ToolCall('ask', 'ask_human', $arguments));
        $stored = $this->executed($registry, new StackToolExecutionContextAccessor(), 'ask', 'ask_human', $arguments);
        $this->toolResult('ask', 0, result: $stored);

        $this->assertIsInt($stored['details']['duration_ms']);
        unset($stored['details']['duration_ms']);
        $this->assertSame([
            'tool_name' => 'ask_human',
            'content' => [['type' => 'text', 'text' => json_encode($question, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)]],
            'details' => ['raw_result' => $question, ...$question, 'mode' => 'sequential', 'timeout_seconds' => null],
        ], $stored);
        $this->assertSame(RunStatus::WaitingHuman, $this->run->live->status);
        $waiting = array_values(array_filter($this->run->events, static fn (RunEvent $event): bool => RunEventTypeEnum::WaitingHuman->value === $event->type));
        $this->assertCount(1, $waiting);
        $this->assertSame($question, array_intersect_key($waiting[0]->payload, $question));
        $this->assertSame('ask', $waiting[0]->payload['tool_call_id']);
        $this->assertSame('ask_human', $waiting[0]->payload['tool_name']);
        $this->assertOtherReducersAgree();
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function askedQuestions(): iterable
    {
        yield 'text' => [['question' => 'Name?'], [
            'kind' => 'interrupt', 'question_id' => 'ah_d32f7ea4b09f568fe7e60eca', 'prompt' => 'Name?', 'schema' => ['type' => 'string'], 'ui_kind' => 'text',
        ]];
        yield 'confirm' => [['question' => 'Go?', 'kind' => 'confirm'], [
            'kind' => 'interrupt', 'question_id' => 'ah_16b1d7db9cb389df56d11d3d', 'prompt' => 'Go?', 'schema' => ['type' => 'boolean'], 'ui_kind' => 'confirm',
        ]];
        yield 'choice' => [['question' => 'Where?', 'choices' => ['a', 'b'], 'header' => 'Target'], [
            'kind' => 'interrupt', 'question_id' => 'ah_22de4339ffa0dda4649efbd6', 'prompt' => 'Where?', 'schema' => ['type' => 'string', 'enum' => ['a', 'b']], 'ui_kind' => 'choice',
            'header' => 'Target', 'choices' => [['label' => 'a', 'description' => ''], ['label' => 'b', 'description' => '']],
        ]];
    }

    /**
     * Recorded outside the handlers: by a history selection, or by earlier versions.
     *
     * @param list<array{string, array<string, mixed>}> $suffix
     */
    #[DataProvider('recordedSuffixes')]
    public function testStatusOfRecordedEvents(bool $question, array $suffix, RunStatus $status): void
    {
        $this->start();
        if ($question) {
            $this->askHuman();
            $this->cancel();
        } else {
            $this->answer(new Text('Done.'));
        }
        foreach ($suffix as [$type, $payload]) {
            $this->run->events[] = new RunEvent($this->run->runId, \count($this->run->events) + 1, $this->run->live->turnNo, $type, $payload);
        }

        $this->run->restart();
        $this->assertSame($status, $this->run->live->status);
        $this->assertOtherReducersAgree();
    }

    /** @return iterable<string, array{bool, list<array{string, array<string, mixed>}>, RunStatus}> */
    public static function recordedSuffixes(): iterable
    {
        $select = ['history_position_set', ['position_turn_no' => 2, 'reason' => 'history_select']];
        $resume = ['agent_command_applied', ['kind' => 'continue', 'reason' => 'deferred_continuation']];
        $message = ['agent_command_applied', ['kind' => 'follow_up', 'message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'More.']]]]];
        yield 'selected position' => [false, [$select], RunStatus::Completed];
        yield 'selected position of a running turn' => [false, [$message, $select], RunStatus::Completed];
        yield 'deferred continuation' => [false, [$resume], RunStatus::Running];
        yield 'plain continue' => [false, [['agent_command_applied', ['kind' => 'continue']]], RunStatus::Completed];
        yield 'answer after the cancelled question' => [true, [['agent_command_applied', ['kind' => 'human_response', 'question_id' => 'question', 'answer' => 'yes']]], RunStatus::Cancelled];
    }

    /** @param \Closure(self): void $compact */
    #[DataProvider('compactions')]
    public function testCompaction(\Closure $compact, bool $continue, bool $cancel, bool $restart): void
    {
        $this->start();
        if ($continue) {
            $this->answer(new ToolCall('a', 'read', ['path' => 'a']));
            $this->toolResult('a', 0);
        } else {
            $this->answer(new Text('Done.'));
        }
        $compact($this, $continue, $cancel, $restart);

        $this->assertSame(match (true) {
            $cancel => RunStatus::Cancelled,
            $continue => RunStatus::Running,
            default => RunStatus::Completed,
        }, $this->run->live->status);
        $this->assertPresentationAgrees();
        if ($cancel) {
            return;
        }
        // The next turn builds on whatever the compaction left.
        $continue ? $this->advance() : $this->followUp('More.');
        $this->answer(new Text('Done.'));
        $this->assertPresentationAgrees();
    }

    /** @return iterable<string, array{\Closure, bool, bool, bool}> */
    public static function compactions(): iterable
    {
        $worker = static fn (?string $summary, ?array $error = null, int $after = 10): \Closure => static function (self $test, bool $continue, bool $cancel, bool $restart) use ($summary, $error, $after): void {
            $effects = $test->run->handle($test->compactHandler(), $test->compactRun($continue))->effects;
            self::assertSame(RunStatus::Compacting, $test->run->live->status);
            $request = $effects[0];
            self::assertInstanceOf(ExecuteCompactionStep::class, $request);
            if ($cancel) {
                $test->cancel();
            }
            if ($restart) {
                $test->run->restart();
            }
            $test->run->handle(new CompactionStepResultHandler($test->compactionService(tokensAfter: $after), new EventFactory(), $test->run->commands), new CompactionStepResult(
                $request->runId(), $request->turnNo(), $request->stepId(), $request->attempt(), $request->idempotencyKey(),
                summaryText: $summary, error: $error, retainedTailMessages: $request->retainedTailMessages,
                messagesCompacted: $request->messagesCompacted, messagesRetained: $request->messagesRetained, firstRetainedIndex: $request->firstRetainedIndex,
                tokenEstimateBefore: $request->tokenEstimateBefore, trigger: $request->trigger, continueAfterCompaction: $request->continueAfterCompaction, model: $request->model,
            ));
            self::assertSame(null !== $summary && '' !== $summary && $after < 100 ? 'Summary.' : 'Go.', $test->run->live->messages[0]->content[0]['text']);
        };
        $outcomes = [
            'summary' => $worker('Summary.'),
            'model error' => $worker(null, ['message' => 'provider overloaded']),
            'empty summary' => $worker(''),
            'no reduction' => $worker('Summary.', after: 100),
        ];
        foreach ($outcomes as $name => $compact) {
            foreach (['maintenance' => false, 'continues' => true] as $intent => $continue) {
                yield $name.', '.$intent => [$compact, $continue, false, false];
                yield $name.', '.$intent.', after a restart' => [$compact, $continue, false, true];
                yield $name.', '.$intent.', cancelled' => [$compact, $continue, true, false];
                yield $name.', '.$intent.', cancelled, after a restart' => [$compact, $continue, true, true];
            }
        }
        $early = [
            'replacement summary' => static fn (self $test, bool $continue) => $test->run->handle($test->compactHandler(new BeforeCompactionHookResultDTO(replacementSummary: 'Summary.')), $test->compactRun($continue)),
            'cancelled by a hook' => static fn (self $test, bool $continue) => $test->run->handle($test->compactHandler(new BeforeCompactionHookResultDTO(cancelReason: 'Not now.')), $test->compactRun($continue)),
            'nothing to compact' => static fn (self $test, bool $continue) => $test->run->handle($test->compactHandler(ready: false), $test->compactRun($continue)),
        ];
        foreach ($early as $name => $compact) {
            yield $name.', maintenance' => [$compact, false, false, false];
            yield $name.', continues' => [$compact, true, false, false];
        }
    }

    private function assertOtherReducersAgree(): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $child = new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec($serializer));
        $projection = new DeferredChildRunLifecycleProjectionDTO(RunStatus::Queued, 0, 0, 'test/model', 'medium');
        foreach ($this->run->events as $index => $event) {
            $projection = $child->apply($projection, [$event]);
            $this->assertSame($this->replayedStatus($index), $projection->childStatus, \sprintf('Child projection after %d: %s', $event->seq, $event->type));
        }
        $this->assertPresentationAgrees();
    }

    private function assertPresentationAgrees(): void
    {
        $projector = new RunPresentationProjector(new ReplayAssistantMessageFactory(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), 0, 800);
        foreach ($this->run->events as $index => $event) {
            $projector->observe($event);
            $this->assertSame($this->replayedStatus($index), $projector->presentation(0, $event->seq)->status, \sprintf('Presentation after %d: %s', $event->seq, $event->type));
        }
    }

    private function replayedStatus(int $lastIndex): RunStatus
    {
        return LiveReplayRun::reducer()->replay(RunState::queued($this->run->runId), \array_slice($this->run->events, 0, $lastIndex + 1))->status;
    }

    private function start(bool $child = true): void
    {
        $this->run->handle(new StartRunHandler(new EventFactory(), AttributeSerializerValidatorTestFactory::serializer()), StartRunMessageBuilder::create($this->run->runId)
            ->withPayloadMessages([new AgentMessage('user', [['type' => 'text', 'text' => 'Go.']])])
            ->withMetadata(new RunMetadata(session: !$child ? [] : ['kind' => 'agent_child', 'parent_run_id' => 'parent', 'agent_name' => 'scout', 'artifact_id' => 'agent_1'], model: 'test/model', reasoning: 'medium', toolsScope: ['allowed_tools' => []]))
            ->build());
        $this->advance();
    }

    private function advance(): void
    {
        $this->run->handle(new AdvanceRunHandler(
            commandMailboxPolicy: new CommandMailboxPolicy($this->run->commands),
            eventFactory: new EventFactory(),
            tracer: new RunTracer(new NullLogger()),
            preLlmCompactionGuard: $this->createStub(PreLlmCompactionGuardInterface::class),
        ), AdvanceRunMessageBuilder::create($this->run->runId)->withTurnNo($this->run->live->turnNo)->withStepId('step-'.\count($this->run->events))->build());
    }

    private function followUp(string $text): void
    {
        $this->run->commands->enqueue(new PendingCommand($this->run->runId, CoreCommandKind::FollowUp, 'follow-up', ['message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => $text]]]]));
        $this->advance();
        $this->run->commands->markApplied($this->run->runId, 'follow-up');
    }

    private function answer(Text|Thinking|ToolCall ...$parts): void
    {
        $this->answerWith(new AssistantMessage(...$parts));
    }

    /** @param array<string, mixed>|null $error */
    private function answerWith(?AssistantMessage $message = null, ?string $stopReason = null, ?array $error = null): void
    {
        $operation = $this->run->live->currentOperation;
        $this->assertNotNull($operation);
        $this->run->handle(new LlmStepResultHandler(
            commandMailboxPolicy: new CommandMailboxPolicy($this->run->commands),
            eventFactory: new EventFactory(),
            toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(),
            normalizer: AttributeSerializerValidatorTestFactory::serializer(),
            toolBatchCollector: $this->run->batches,
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            toolbox: $this->createStub(ToolboxInterface::class),
            tracer: new RunTracer(new NullLogger()),
            launchInputStore: $this->createStub(ToolLaunchInputStoreInterface::class),
        ), new LlmStepResult(
            runId: $this->run->runId, turnNo: $operation->turnNo, stepId: $operation->stepId, attempt: $operation->attempt, idempotencyKey: $operation->idempotencyKey,
            assistantMessage: $message, usage: ['input_tokens' => 10, 'output_tokens' => 2], stopReason: $stopReason, error: $error, model: 'test/model',
        ));
    }

    /** @param array<string, mixed>|null $result */
    private function toolResult(string $id, int $order, bool $isError = false, ?array $result = null): void
    {
        $this->run->handle(new ToolCallResultHandler(
            toolBatchCollector: $this->run->batches, eventFactory: new EventFactory(), toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(), serializer: AttributeSerializerValidatorTestFactory::serializer(),
        ), ToolCallResultBuilder::success($this->run->runId)
            ->withTurnNo($this->run->live->turnNo)->withStepId((string) $this->run->live->activeStepId)->withToolCallId($id)->withOrderIndex($order)
            ->withIdempotencyKey(hash('sha256', \sprintf('%s|%s|%s', $this->run->runId, $this->run->live->activeStepId, $id)))
            ->withIsError($isError)->withResult($result ?? ['tool_name' => 'read', 'content' => [['type' => 'text', 'text' => 'Result '.$id]]])->build());
    }

    /**
     * Runs a registered tool and returns its result as the run stores it.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function executed(ToolRegistry $registry, StackToolExecutionContextAccessor $contexts, string $id, string $name, array $arguments): array
    {
        $toolbox = new RegistryBackedToolbox(
            registry: $registry,
            argumentResolver: new RawAwareToolCallArgumentResolver(new ToolCallArgumentResolver()),
            schemaFactory: NativeToolSchemaProbe::schemaFactory(),
            eventDispatcher: new EventDispatcher(),
        );
        $executor = new ToolExecutor(resultStore: new ToolExecutionResultStore(), toolbox: $toolbox, contextAccessor: $contexts, toolSetResolver: PlatformCollaborators::toolSetResolver(), clock: new MonotonicClock(), tracer: new RunTracer(new NullLogger()));
        $result = $executor->execute(ToolCallBuilder::create($id)->withToolName($name)->withArguments($arguments)->withRunId($this->run->runId)->build());
        $this->assertFalse($result->isError);

        return ['tool_name' => $result->toolName, 'content' => $result->content, 'details' => $result->details];
    }

    private function askHuman(): void
    {
        $this->answer(new ToolCall('ask', 'ask_human', []));
        $this->toolResult('ask', 0, result: ['tool_name' => 'ask_human', 'content' => [], 'details' => ['kind' => 'interrupt', 'question_id' => 'question', 'prompt' => 'Continue?', 'schema' => ['type' => 'string']]]);
    }

    /** Fails a run_control message permanently, as Messenger reports it. */
    private function failWorker(): void
    {
        [$live, $newEvents] = $this->runWorkerFailure();
        $this->run->committed($live, $newEvents, WorkerFailedEventSubscriber::class);
    }

    /**
     * Fails a run_control message while a tool call has no result yet.
     *
     * Live state clears pendingToolCalls while replayed state keeps {id: false};
     * return both states separately rather than weakening LiveReplayRun.
     *
     * @return array{0: RunState, 1: RunState, 2: list<RunEvent>}
     */
    private function failWorkerDuringToolCall(): array
    {
        $this->start(child: false);
        $this->answer(new ToolCall('a', 'read', ['path' => 'a']));

        [$live, $newEvents] = $this->runWorkerFailure();
        $events = [...$this->run->events, ...$this->roundTripEvents($newEvents)];
        $replayed = LiveReplayRun::reducer()->replay(RunState::queued($this->run->runId), $events);

        $this->assertSame(RunStatus::Failed, $live->status);
        $this->assertSame([], $live->pendingToolCalls);
        $this->assertSame(RunStatus::Failed, $replayed->status);
        $this->assertSame(['a' => false], $replayed->pendingToolCalls);
        $this->assertEquals($live, $replayed->with(['pendingToolCalls' => []]));

        return [$live, $replayed, $events];
    }

    /** @return array{0: RunState, 1: list<RunEvent>} */
    private function runWorkerFailure(): array
    {
        $store = new InMemoryEventStore();
        foreach ($this->run->events as $event) {
            $store->seed($event);
        }
        $context = new TestActiveRunContext();
        $context->loadRecovered($this->run->live);
        $bus = new TestMessageBus();
        $subscriber = new WorkerFailedEventSubscriber(
            $context,
            new RunCommit(
                activeRunContext: $context, eventStore: $store, logger: new NullLogger(),
                finalizer: TestTransitionFinalizerFactory::create($store, new StepDispatcher($bus, $bus, new TestLogger(), events: new EventDispatcher())),
                hookDispatcher: new HookDispatcher([]), tracer: new RunTracer(new NullLogger()), actionValidator: new CoordinationActionValidator(),
            ),
            new RunLockManager(new LockFactory(new InMemoryStore())),
            new NullLogger(),
        );
        $message = AdvanceRunMessageBuilder::create($this->run->runId)->withTurnNo($this->run->live->turnNo)->build();
        $subscriber->onWorkerMessageFailed(new WorkerMessageFailedEvent(new Envelope($message), 'run_control', new \RuntimeException('Database is locked.')));

        return [
            $context->requireLoaded($this->run->runId),
            \array_slice($store->allFor($this->run->runId), \count($this->run->events)),
        ];
    }

    /**
     * @param list<RunEvent> $events
     *
     * @return list<RunEvent>
     */
    private function roundTripEvents(array $events): array
    {
        $normalizer = new EventPayloadNormalizer();
        $stored = [];
        foreach ($events as $event) {
            $decoded = $normalizer->denormalizeRunEvent(json_decode(json_encode($normalizer->normalizeRunEvent($event), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR));
            $this->assertNotNull($decoded);
            $stored[] = $decoded;
        }

        return $stored;
    }

    private function cancel(string $reason = 'Stop.'): void
    {
        $this->run->handle($this->commandHandler(), $this->command(CoreCommandKind::Cancel, ['reason' => $reason]));
    }

    /** @param array<string, mixed> $payload */
    private function command(string $kind, array $payload): ApplyCommand
    {
        return new ApplyCommand($this->run->runId, $this->run->live->turnNo, 'command', 1, $kind.'-key', $kind, $payload);
    }

    private function commandHandler(): ApplyCommandHandler
    {
        return new ApplyCommandHandler(
            commandStore: $this->run->commands, eventFactory: new EventFactory(), messageNormalizer: new AgentMessageNormalizer(),
            toolBatchCollector: $this->run->batches, logger: new NullLogger(), serializer: AttributeSerializerValidatorTestFactory::serializer(), maxPendingCommands: 10,
        );
    }

    private function shellHandler(): ApplyShellCommandHandler
    {
        $log = new JsonlRunEventLog(new EventPayloadNormalizer(), new LockFactory(new InMemoryStore()), new FileRunSequenceAllocator(), new EventLogMaxSeqBootstrapReader(), new NullLogger(), presentations: HistoryEventStoreFactory::presentationFactory());
        $sources = $this->createStub(RunHistorySourceProviderInterface::class);
        $sources->method('historySource')->willReturn(new RunHistorySourceDTO($log, '/nonexistent/events.jsonl'));

        return new ApplyShellCommandHandler(
            new EventFactory(),
            new InMemoryEventStore(),
            AttributeSerializerValidatorTestFactory::serializer(),
            $sources,
        );
    }

    private function compactRun(bool $continue): CompactRun
    {
        return new CompactRun($this->run->runId, $this->run->live->turnNo, 'compact-1', 1, 'compact-key', $continue ? 'auto' : 'manual', continueAfterCompaction: $continue);
    }

    private function compactHandler(?BeforeCompactionHookResultDTO $hookResult = null, bool $ready = true): CompactRunHandler
    {
        $hooks = new ExtensionHookRegistry();
        if (null !== $hookResult) {
            $hooks->addBeforeCompactionHook(new class($hookResult) implements BeforeCompactionHookInterface {
                public function __construct(private BeforeCompactionHookResultDTO $result)
                {
                }

                public function beforeCompaction(BeforeCompactionHookContextDTO $context): BeforeCompactionHookResultDTO
                {
                    return $this->result;
                }
            });
        }

        return new CompactRunHandler(
            $this->compactionService($ready),
            new AppConfig(new TuiConfig(theme: 'test'), new LoggingConfig(), cwd: '/'),
            new EventFactory(),
            new ExtensionCompactionHookDispatcher($hooks, new NullLogger()),
            StubRunRelationshipReader::topLevel($this->run->runId),
            AttributeSerializerValidatorTestFactory::serializer(),
        );
    }

    private function compactionService(bool $ready = true, int $tokensAfter = 10): CompactionServiceInterface
    {
        $service = $this->createStub(CompactionServiceInterface::class);
        $service->method('prepare')->willReturnCallback(static fn (array $messages): CompactionPrepareResult => $ready
            ? CompactionPrepareResult::ready($messages, [], 100, \count($messages), 0, \count($messages), false)
            : CompactionPrepareResult::failed('too_few_messages'));
        $service->method('buildSummarizationMessages')->willReturn([]);
        $service->method('buildCompactedMessages')->willReturn(new CompactResult(
            compactedMessages: [new AgentMessage('user', [['type' => 'text', 'text' => 'Summary.']], metadata: ['compact_summary' => true])],
            tokenEstimateBefore: 100, tokenEstimateAfter: $tokensAfter, messagesCompacted: 2, messagesRetained: 0, firstRetainedIndex: 2,
        ));

        return $service;
    }
}

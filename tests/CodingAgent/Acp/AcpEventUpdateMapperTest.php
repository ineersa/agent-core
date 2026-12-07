<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\NoticeSeverity;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentThoughtChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\Notice;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCall;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Schema\ToolCallContent\Content;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\AcpSdk\Schema\ToolKind;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\CodingAgent\Acp\AcpEventUpdateMapper;
use Ineersa\CodingAgent\Acp\AcpToolCallTracker;
use Ineersa\CodingAgent\Acp\DTO\AcpEventMappingResult;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AcpEventUpdateMapperTest extends TestCase
{
    private AcpEventUpdateMapper $mapper;
    private AcpToolCallTracker $toolCalls;

    protected function setUp(): void
    {
        $this->mapper = new AcpEventUpdateMapper();
        $this->toolCalls = new AcpToolCallTracker();
    }

    public function testAssistantTextBecomesMessageChunksWhereverTheProviderPutItsFirstPiece(): void
    {
        // A provider whose first chunk carries content reports that piece as the start of the text.
        $started = $this->map(RuntimeEventTypeEnum::AssistantTextStarted, ['text' => 'The note ']);
        $delta = $this->map(RuntimeEventTypeEnum::AssistantTextDelta, ['text' => 'says: ']);
        // A provider whose first chunk is empty reports an empty start.
        $emptyStart = $this->map(RuntimeEventTypeEnum::AssistantTextStarted, ['text' => '']);

        $this->assertEquals([new AgentMessageChunk(new Text('The note '))], $started->updates);
        $this->assertEquals([new AgentMessageChunk(new Text('says: '))], $delta->updates);
        $this->assertSame([], $emptyStart->updates);
        $this->assertNull($started->stopReason);
        $this->assertNull($started->failure);
    }

    public function testAssistantThinkingBecomesThoughtChunks(): void
    {
        $result = $this->map(RuntimeEventTypeEnum::AssistantThinkingDelta, ['thinking' => 'Hmm']);

        $this->assertEquals([new AgentThoughtChunk(new Text('Hmm'))], $result->updates);
    }

    public function testAToolCallIsAnnouncedOnceAndThenOnlyUpdated(): void
    {
        $announced = $this->map(RuntimeEventTypeEnum::ToolCallStarted, ['tool_call_id' => 'call-1', 'tool_name' => 'read']);
        $arguments = $this->map(
            RuntimeEventTypeEnum::ToolCallArgumentsCompleted,
            ['tool_call_id' => 'call-1', 'tool_name' => 'read', 'arguments' => ['path' => 'notes.txt']],
        );
        $again = $this->map(RuntimeEventTypeEnum::ToolCallStarted, ['tool_call_id' => 'call-1', 'tool_name' => 'read']);
        $started = $this->map(RuntimeEventTypeEnum::ToolExecutionStarted, ['tool_call_id' => 'call-1']);
        $first = $this->map(RuntimeEventTypeEnum::ToolExecutionOutputDelta, ['tool_call_id' => 'call-1', 'delta' => 'hello ']);
        $second = $this->map(RuntimeEventTypeEnum::ToolExecutionOutputDelta, ['tool_call_id' => 'call-1', 'delta' => 'world']);
        // The end event carries no result: what streamed is the result.
        $completed = $this->map(RuntimeEventTypeEnum::ToolExecutionCompleted, ['tool_call_id' => 'call-1']);

        $this->assertEquals([new ToolCall('call-1', 'read', kind: ToolKind::Read, status: ToolCallStatus::Pending)], $announced->updates);
        $this->assertEquals([new ToolCallUpdate('call-1', title: 'read: notes.txt', rawInput: ['path' => 'notes.txt'])], $arguments->updates);
        $this->assertSame([], $again->updates);
        $this->assertEquals([new ToolCallUpdate('call-1', status: ToolCallStatus::InProgress)], $started->updates);
        $this->assertEquals([new ToolCallUpdate('call-1', content: [new Content(new Text('hello '))])], $first->updates);
        $this->assertEquals([new ToolCallUpdate('call-1', content: [new Content(new Text('hello world'))])], $second->updates);
        $this->assertEquals([
            new ToolCallUpdate('call-1', status: ToolCallStatus::Completed, content: [new Content(new Text('hello world'))], rawOutput: 'hello world'),
        ], $completed->updates);
    }

    public function testAnExecutionThatStartsWithoutStreamedToolCallEventsIsAnnouncedWithItsArguments(): void
    {
        $started = $this->map(
            RuntimeEventTypeEnum::ToolExecutionStarted,
            ['tool_call_id' => 'call-1', 'tool_name' => 'bash', 'arguments' => ['command' => 'ls']],
        );

        $this->assertEquals([
            new ToolCall('call-1', 'bash', kind: ToolKind::Execute, status: ToolCallStatus::Pending),
            new ToolCallUpdate('call-1', status: ToolCallStatus::InProgress),
            new ToolCallUpdate('call-1', title: 'bash: ls', rawInput: ['command' => 'ls']),
        ], $started->updates);
    }

    #[TestWith([RuntimeEventTypeEnum::ToolExecutionCompleted, ToolCallStatus::Completed])]
    #[TestWith([RuntimeEventTypeEnum::ToolCallAcknowledged, ToolCallStatus::Completed])]
    #[TestWith([RuntimeEventTypeEnum::ToolExecutionFailed, ToolCallStatus::Failed])]
    #[TestWith([RuntimeEventTypeEnum::ToolExecutionCancelled, ToolCallStatus::Failed])]
    public function testTheEndOfAToolCallReportsItsStatusAndItsResult(
        RuntimeEventTypeEnum $type,
        ToolCallStatus $status,
    ): void {
        $result = $this->map($type, ['tool_call_id' => 'call-1', 'tool_name' => 'bash', 'result' => 'out']);

        $this->assertEquals([
            new ToolCall('call-1', 'bash', kind: ToolKind::Execute, status: ToolCallStatus::Pending),
            new ToolCallUpdate('call-1', status: $status, content: [new Content(new Text('out'))], rawOutput: 'out'),
        ], $result->updates);
    }

    public function testAToolEventWithoutToolCallIdReportsNothing(): void
    {
        $this->assertSame([], $this->map(RuntimeEventTypeEnum::ToolExecutionCompleted, ['result' => 'out'])->updates);
        $this->assertSame([], $this->map(RuntimeEventTypeEnum::ToolExecutionStarted, [])->updates);
    }

    #[TestWith([RuntimeEventTypeEnum::RunCompleted, StopReason::EndTurn])]
    #[TestWith([RuntimeEventTypeEnum::RunCancelled, StopReason::Cancelled])]
    public function testTheTerminalRunEventsEndTheTurnWithTheirStopReason(RuntimeEventTypeEnum $type, StopReason $reason): void
    {
        $result = $this->map($type);

        $this->assertSame($reason, $result->stopReason);
        $this->assertNull($result->failure);
        $this->assertSame([], $result->updates);
    }

    public function testAFailedRunFailsTheTurnWithTheOriginalError(): void
    {
        $result = $this->map(RuntimeEventTypeEnum::RunFailed, ['error' => 'LLM request failed: HTTP 410', 'reason' => 'failed']);
        $withoutError = $this->map(RuntimeEventTypeEnum::RunFailed, ['reason' => 'failed']);

        $this->assertNull($result->stopReason);
        $this->assertSame(ErrorCode::InternalError, $result->failure?->code);
        $this->assertSame('LLM request failed: HTTP 410', $result->failure?->message);
        $this->assertSame('Run failed: failed', $withoutError->failure?->message);
    }

    public function testFailuresThatLeaveTheTurnRunningAreNoticesWithTheirOriginalText(): void
    {
        $message = $this->map(RuntimeEventTypeEnum::AssistantMessageFailed, ['text' => 'The provider closed the stream.']);
        $retry = $this->map(RuntimeEventTypeEnum::LlmRequestRetrying, ['reason' => 'HTTP 503 returned for "http://model.invalid/v1/chat/completions".']);
        $protocol = $this->map(RuntimeEventTypeEnum::ProtocolError, ['error' => 'Malformed frame.']);

        $this->assertEquals([new Notice(NoticeSeverity::Error, 'Assistant message failed', 'The provider closed the stream.')], $message->updates);
        $this->assertEquals([new Notice(NoticeSeverity::Warning, 'Retrying LLM request', 'HTTP 503 returned for "http://model.invalid/v1/chat/completions".')], $retry->updates);
        $this->assertEquals([new Notice(NoticeSeverity::Error, 'Protocol error', 'Malformed frame.')], $protocol->updates);
    }

    public function testAToolCallThatEndedByAskingTheUserIsCompletedByItsAnswer(): void
    {
        $this->map(RuntimeEventTypeEnum::ToolCallStarted, ['tool_call_id' => 'call-ask', 'tool_name' => 'ask_human']);
        $ended = $this->map(RuntimeEventTypeEnum::ToolExecutionCompleted, [
            'tool_call_id' => 'call-ask',
            'result' => '{"kind":"interrupt","question_id":"ah-1","prompt":"Continue?","schema":{"type":"boolean"},"ui_kind":"confirm"}',
        ]);
        $answered = $this->map(RuntimeEventTypeEnum::HumanInputAnswered, ['question_id' => 'ah-1', 'answer' => true]);
        // The answer to a tool approval completes no tool call here: the approval's own end event does.
        $approval = $this->map(RuntimeEventTypeEnum::HumanInputAnswered, ['question_id' => 'sg-1', 'answer' => '✅ Allow']);

        $this->assertEquals([new ToolCallUpdate('call-ask', status: ToolCallStatus::InProgress)], $ended->updates);
        $this->assertEquals(
            [new ToolCallUpdate('call-ask', status: ToolCallStatus::Completed, content: [new Content(new Text('true'))])],
            $answered->updates,
        );
        $this->assertSame([], $approval->updates);
    }

    public function testAFatalProtocolErrorFailsTheTurnWithItsOriginalText(): void
    {
        $result = $this->map(RuntimeEventTypeEnum::ProtocolError, ['error' => 'Unhandled exception in controller mode: boom.', 'fatal' => true]);

        $this->assertSame([], $result->updates);
        $this->assertSame('Unhandled exception in controller mode: boom.', $result->failure?->message);
    }

    public function testARejectedPromptFailsTheTurnWithTheReasonOfTheRuntime(): void
    {
        $rejected = $this->map(RuntimeEventTypeEnum::StatusUpdated, [
            'debug.raw_type' => RunEventTypeEnum::AgentCommandRejected->value,
            'debug.raw_payload' => ['kind' => 'follow_up', 'reason' => 'Run is already cancelled.'],
        ]);

        $this->assertSame('Run is already cancelled.', $rejected->failure?->message);
    }

    #[TestWith(['compact'])]
    #[TestWith(['human_response'])]
    #[TestWith(['append_message'])]
    public function testTheRejectionOfAnotherCommandDoesNotDecideTheTurn(string $kind): void
    {
        $result = $this->map(RuntimeEventTypeEnum::StatusUpdated, [
            'debug.raw_type' => RunEventTypeEnum::AgentCommandRejected->value,
            'debug.raw_payload' => ['kind' => $kind, 'reason' => 'No.'],
        ]);

        $this->assertSame([], $result->updates);
    }

    public function testAStatusUpdateOfAnotherKindReportsNothing(): void
    {
        $result = $this->map(RuntimeEventTypeEnum::StatusUpdated, ['debug.raw_type' => 'something.else', 'debug.raw_payload' => ['a' => 1]]);

        $this->assertSame([], $result->updates);
    }

    /** @return iterable<string, array{RuntimeEventTypeEnum}> */
    public static function eventsOfNoAcpConcern(): iterable
    {
        // turn.completed and turn.failed have no producer; turn.cancelled only precedes run.cancelled.
        foreach ([
            RuntimeEventTypeEnum::TurnStarted,
            RuntimeEventTypeEnum::TurnCompleted,
            RuntimeEventTypeEnum::TurnFailed,
            RuntimeEventTypeEnum::TurnCancelled,
            RuntimeEventTypeEnum::RunStarted,
            RuntimeEventTypeEnum::AssistantMessageStarted,
            RuntimeEventTypeEnum::AssistantMessageCompleted,
            RuntimeEventTypeEnum::AssistantThinkingStarted,
            RuntimeEventTypeEnum::AssistantThinkingCompleted,
            RuntimeEventTypeEnum::ToolCallArgumentsDelta,
            RuntimeEventTypeEnum::CancellationRequested,
            RuntimeEventTypeEnum::OperationCancelled,
            RuntimeEventTypeEnum::CommandAck,
            RuntimeEventTypeEnum::HumanInputAnswered,
            RuntimeEventTypeEnum::ApprovalRequested,
            RuntimeEventTypeEnum::CompactionStarted,
            RuntimeEventTypeEnum::CompactionCompleted,
            RuntimeEventTypeEnum::CompactionFailed,
            RuntimeEventTypeEnum::ModelNotification,
            RuntimeEventTypeEnum::ChildExecutionStarted,
            RuntimeEventTypeEnum::BackgroundJobStarted,
            RuntimeEventTypeEnum::BackgroundProcessCompleted,
            RuntimeEventTypeEnum::UserMessageSubmitted,
        ] as $type) {
            yield $type->value => [$type];
        }
    }

    #[DataProvider('eventsOfNoAcpConcern')]
    public function testEventsOfNoAcpConcernMapToNothing(RuntimeEventTypeEnum $type): void
    {
        $result = $this->map($type, ['text' => 'x', 'tool_call_id' => 'call-1', 'tool_name' => 'read', 'error' => 'x']);

        $this->assertSame([], $result->updates, $type->value);
        $this->assertNull($result->stopReason, $type->value);
        $this->assertNull($result->failure, $type->value);
    }

    private function map(RuntimeEventTypeEnum $type, array $payload = []): AcpEventMappingResult
    {
        return $this->mapper->map(new RuntimeEvent($type->value, 'run-1', 7, $payload), $this->toolCalls);
    }
}

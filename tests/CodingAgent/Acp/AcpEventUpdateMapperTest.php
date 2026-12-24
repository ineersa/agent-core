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
use Ineersa\CodingAgent\Acp\AcpStreamTracker;
use Ineersa\CodingAgent\Acp\AcpToolCallTracker;
use Ineersa\CodingAgent\Acp\DTO\AcpEventMappingResult;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\Process\RuntimeEventPerRunCompactBuffer;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AcpEventUpdateMapperTest extends TestCase
{
    /** What a client that denied a bash call was shown, as the agent wrote it: the hook encodes a refusal as TOON. */
    private const string REFUSAL_AS_TOON = "denied: true\nreason: safeguard_denied\nmessage: \"Tool \"bash\" was denied by SafeGuard: the human denied the operation.\"";

    /** What a hook that set the refusal as an array leaves: it reaches the client as JSON. */
    private const string REFUSAL_AS_JSON = '{"denied":true,"reason":"approval_denied_noninteractive","message":"Tool \\"bash\\" was denied: human approval is not available for this noninteractive execution."}';

    /** The very document as a call that ran prints it: a file that was read, or the output of a command. */
    private const string REFUSAL_AS_OUTPUT = '{"denied": true, "reason": "safeguard_denied", "message": "Tool \"bash\" was denied by SafeGuard: the human denied the operation."}';

    private AcpEventUpdateMapper $mapper;
    private AcpToolCallTracker $toolCalls;
    private AcpStreamTracker $stream;

    protected function setUp(): void
    {
        $this->mapper = new AcpEventUpdateMapper();
        $this->toolCalls = new AcpToolCallTracker();
        $this->stream = new AcpStreamTracker();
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

    public function testATextTheRuntimeBufferedUntilItsCompletionIsDeliveredByThatCompletion(): void
    {
        // The client of the runtime keeps what it reads per run, and drops the pieces of a stream that a
        // completion supersedes: a block that started and ended between two reads of its session reaches the
        // session as a completion only.
        $buffer = new RuntimeEventPerRunCompactBuffer();
        $block = ['block_id' => 'run-1_step-1_text_0', 'output_index' => 0];
        $text = 'The note says: hello.';
        foreach ([
            new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextStarted->value, 'run-1', 0, $block + ['text' => 'The ']),
            new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextDelta->value, 'run-1', 0, $block + ['text' => 'note says: ']),
            new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextDelta->value, 'run-1', 0, $block + ['text' => 'hello.']),
            new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextCompleted->value, 'run-1', 0, $block + ['text' => $text]),
            new RuntimeEvent(RuntimeEventTypeEnum::AssistantMessageCompleted->value, 'run-1', 41, [
                'message_id' => 'step-1',
                'text' => '',
                'content' => [['type' => 'text', 'text' => $text] + $block],
                'details' => ['thinking' => 'The note, again.'],
            ]),
        ] as $event) {
            $buffer->ingest($event, true);
        }

        $events = iterator_to_array($buffer->drain('run-1'), false);
        $updates = $this->mapAll($events);

        // The premise of this test is what the runtime's client delivers; the completion of the message carries
        // the whole text and the thinking that reached nobody.
        $this->assertSame(['assistant.message_completed'], array_map(static fn (RuntimeEvent $event): string => $event->type, $events));
        $this->assertEquals([new AgentThoughtChunk(new Text('The note, again.')), new AgentMessageChunk(new Text($text))], $updates);
    }

    public function testTheEndOfATextThatWasNotStreamedIsDeliveredWhenItsMessageCompletes(): void
    {
        $buffer = new RuntimeEventPerRunCompactBuffer();
        $block = ['block_id' => 'run-1_step-1_text_0', 'output_index' => 0];
        $text = 'The note says: hello.';
        $buffer->ingest(new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextStarted->value, 'run-1', 0, $block + ['text' => 'The ']), true);
        $buffer->ingest(new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextDelta->value, 'run-1', 0, $block + ['text' => 'note says: ']), true);
        $updates = $this->mapAll($buffer->drain('run-1'));

        // The client read the rest only once the message was complete.
        $buffer->ingest(new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextDelta->value, 'run-1', 0, $block + ['text' => 'hello.']), true);
        $buffer->ingest(new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextCompleted->value, 'run-1', 0, $block + ['text' => $text]), true);
        $buffer->ingest(new RuntimeEvent(RuntimeEventTypeEnum::AssistantMessageCompleted->value, 'run-1', 41, [
            'message_id' => 'step-1',
            'text' => '',
            'content' => [['type' => 'text', 'text' => $text] + $block],
        ]), true);
        $updates = [...$updates, ...$this->mapAll($buffer->drain('run-1'))];

        $this->assertEquals(
            [new AgentMessageChunk(new Text('The ')), new AgentMessageChunk(new Text('note says: ')), new AgentMessageChunk(new Text('hello.'))],
            $updates,
        );
    }

    public function testTheCompletionsOfFullyStreamedTextAddNothing(): void
    {
        // A stream event names its block and the step that streams it; the step is the id of its message.
        $block = ['block_id' => 'run-1_step-1_text_0', 'output_index' => 0, 'step_id' => 'step-1'];
        $thinking = ['block_id' => 'run-1_step-1_thinking', 'step_id' => 'step-1'];
        $this->map(RuntimeEventTypeEnum::AssistantTextStarted, $block + ['text' => 'Hel']);
        $this->map(RuntimeEventTypeEnum::AssistantTextDelta, $block + ['text' => 'lo']);
        $this->map(RuntimeEventTypeEnum::AssistantThinkingDelta, $thinking + ['thinking' => 'Hmm']);

        $blockCompleted = $this->map(RuntimeEventTypeEnum::AssistantTextCompleted, $block + ['text' => 'Hello']);
        $thinkingCompleted = $this->map(RuntimeEventTypeEnum::AssistantThinkingCompleted, $thinking + ['thinking' => 'Hmm']);
        $message = $this->map(RuntimeEventTypeEnum::AssistantMessageCompleted, [
            'message_id' => 'step-1',
            'text' => '',
            'content' => [['type' => 'text', 'text' => 'Hello'] + $block],
            'details' => ['thinking' => 'Hmm'],
        ]);

        // The client was told every piece as it came: a completion repeats nothing.
        $this->assertSame([], $blockCompleted->updates);
        $this->assertSame([], $thinkingCompleted->updates);
        $this->assertSame([], $message->updates);
    }

    public function testATextThatArrivesWholeAtItsStartIsNotRepeatedByItsCompletion(): void
    {
        // A signed completion replaces what a provider streamed, so a block may start with its whole text.
        $block = ['block_id' => 'run-1_step-1_text_0', 'output_index' => 0];
        $started = $this->map(RuntimeEventTypeEnum::AssistantTextStarted, $block + ['text' => 'Hello.']);
        $completed = $this->map(RuntimeEventTypeEnum::AssistantTextCompleted, $block + ['text' => 'Hello.']);

        $this->assertEquals([new AgentMessageChunk(new Text('Hello.'))], $started->updates);
        $this->assertSame([], $completed->updates);
    }

    public function testAMessageOfAProviderThatStreamsNothingIsDeliveredByItsCompletion(): void
    {
        $message = $this->map(RuntimeEventTypeEnum::AssistantMessageCompleted, [
            'message_id' => 'step-1',
            'text' => 'Hello.',
            'details' => ['thinking' => 'A greeting.'],
        ]);

        $this->assertEquals([new AgentThoughtChunk(new Text('A greeting.')), new AgentMessageChunk(new Text('Hello.'))], $message->updates);
    }

    /**
     * The runtime reports the stream of a message and its completion by two routes and keeps no order between
     * them, so what the stream printed can reach the session after the completion, even after the run ended. Seen
     * on the wire: `assistant.message_completed`, `run.completed`, then `assistant.message_started` and
     * `assistant.text_started`.
     */
    #[TestWith([RuntimeEventTypeEnum::AssistantTextStarted, ['block_id' => '1_step-1_text', 'step_id' => 'step-1', 'text' => 'Hello.']])]
    #[TestWith([RuntimeEventTypeEnum::AssistantTextDelta, ['block_id' => '1_step-1_text', 'step_id' => 'step-1', 'text' => 'Hello.']])]
    #[TestWith([RuntimeEventTypeEnum::AssistantTextCompleted, ['block_id' => '1_step-1_text', 'step_id' => 'step-1', 'text' => 'Hello.']])]
    #[TestWith([RuntimeEventTypeEnum::AssistantThinkingDelta, ['block_id' => '1_step-1_thinking', 'step_id' => 'step-1', 'thinking' => 'A greeting.']])]
    #[TestWith([RuntimeEventTypeEnum::AssistantThinkingCompleted, ['block_id' => '1_step-1_thinking', 'step_id' => 'step-1', 'thinking' => 'A greeting.']])]
    public function testAStreamThatReachesItsSessionAfterItsMessageCompletedAddsNothing(RuntimeEventTypeEnum $type, array $piece): void
    {
        $message = $this->map(RuntimeEventTypeEnum::AssistantMessageCompleted, [
            'message_id' => 'step-1',
            'text' => 'Hello.',
            'stop_reason' => 'stop',
            'details' => ['thinking' => 'A greeting.'],
        ]);
        $this->map(RuntimeEventTypeEnum::RunCompleted);
        $late = $this->map($type, $piece);

        // The completion delivered the whole message, which nothing had streamed.
        $this->assertEquals([new AgentThoughtChunk(new Text('A greeting.')), new AgentMessageChunk(new Text('Hello.'))], $message->updates);
        $this->assertSame([], $late->updates, $type->value);
    }

    public function testTheStreamOfTheNextMessageIsDeliveredAfterTheOneBeforeItCompleted(): void
    {
        $this->map(RuntimeEventTypeEnum::AssistantMessageCompleted, ['message_id' => 'step-1', 'text' => 'First.']);
        $next = $this->map(RuntimeEventTypeEnum::AssistantTextStarted, ['block_id' => '1_step-2_text', 'step_id' => 'step-2', 'text' => 'Second.']);

        $this->assertEquals([new AgentMessageChunk(new Text('Second.'))], $next->updates);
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

    public function testACallTheBufferTookTheAnnouncementOfIsAnnouncedBeforeItsArguments(): void
    {
        // A tool call that was announced and given its arguments between two reads of its session reaches the
        // session without its announcement: the client of the runtime drops it once the arguments complete it.
        $buffer = new RuntimeEventPerRunCompactBuffer();
        foreach ([
            new RuntimeEvent(RuntimeEventTypeEnum::ToolCallStarted->value, 'run-1', 0, ['tool_call_id' => 'call-1', 'tool_name' => 'bash']),
            new RuntimeEvent(RuntimeEventTypeEnum::ToolCallArgumentsCompleted->value, 'run-1', 0, [
                'tool_call_id' => 'call-1',
                'tool_name' => 'bash',
                'arguments' => ['command' => 'ls'],
            ]),
            new RuntimeEvent(RuntimeEventTypeEnum::ToolExecutionStarted->value, 'run-1', 12, [
                'tool_call_id' => 'call-1',
                'tool_name' => 'bash',
                'arguments' => ['command' => 'ls'],
            ]),
        ] as $event) {
            $buffer->ingest($event, true);
        }

        $events = iterator_to_array($buffer->drain('run-1'), false);
        $updates = $this->mapAll($events);

        // The premise is what the runtime's client delivers. The call is announced before anything refers to
        // it, and the start of its execution repeats neither the call nor its arguments.
        $this->assertSame(['tool_call.arguments_completed', 'tool_execution.started'], array_map(static fn (RuntimeEvent $event): string => $event->type, $events));
        $this->assertEquals([
            new ToolCall('call-1', 'bash', kind: ToolKind::Execute, status: ToolCallStatus::Pending),
            new ToolCallUpdate('call-1', title: 'bash: ls', rawInput: ['command' => 'ls']),
            new ToolCallUpdate('call-1', status: ToolCallStatus::InProgress),
        ], $updates);
    }

    public function testACallWhoseWholeLifeWasBufferedIsAnnouncedBeforeEveryUpdateOfIt(): void
    {
        // Its arguments streamed, its output streamed, and all of it was buffered until the call ended: the
        // buffer keeps what completes the streams and drops the pieces.
        $buffer = new RuntimeEventPerRunCompactBuffer();
        $call = ['tool_call_id' => 'call-1', 'tool_name' => 'read', 'arguments' => ['path' => 'notes.txt']];
        foreach ([
            new RuntimeEvent(RuntimeEventTypeEnum::ToolCallStarted->value, 'run-1', 0, ['tool_call_id' => 'call-1', 'tool_name' => 'read']),
            new RuntimeEvent(RuntimeEventTypeEnum::ToolCallArgumentsDelta->value, 'run-1', 0, ['tool_call_id' => 'call-1', 'delta' => '{"pa']),
            new RuntimeEvent(RuntimeEventTypeEnum::ToolCallArgumentsCompleted->value, 'run-1', 0, $call),
            new RuntimeEvent(RuntimeEventTypeEnum::ToolExecutionStarted->value, 'run-1', 12, $call),
            new RuntimeEvent(RuntimeEventTypeEnum::ToolExecutionOutputDelta->value, 'run-1', 0, ['tool_call_id' => 'call-1', 'delta' => 'hello ']),
            new RuntimeEvent(RuntimeEventTypeEnum::ToolExecutionOutputDelta->value, 'run-1', 0, ['tool_call_id' => 'call-1', 'delta' => 'world']),
            new RuntimeEvent(RuntimeEventTypeEnum::ToolExecutionCompleted->value, 'run-1', 13, $call),
        ] as $event) {
            $buffer->ingest($event, true);
        }

        $events = iterator_to_array($buffer->drain('run-1'), false);
        $updates = $this->mapAll($events);

        $this->assertSame(
            ['tool_call.arguments_completed', 'tool_execution.started', 'tool_execution.completed'],
            array_map(static fn (RuntimeEvent $event): string => $event->type, $events),
        );
        $this->assertEquals([
            new ToolCall('call-1', 'read', kind: ToolKind::Read, status: ToolCallStatus::Pending),
            new ToolCallUpdate('call-1', title: 'read: notes.txt', rawInput: ['path' => 'notes.txt']),
            new ToolCallUpdate('call-1', status: ToolCallStatus::InProgress),
            new ToolCallUpdate('call-1', status: ToolCallStatus::Completed, rawOutput: null),
        ], $updates);
    }

    #[TestWith([RuntimeEventTypeEnum::ToolCallArgumentsCompleted])]
    #[TestWith([RuntimeEventTypeEnum::ToolExecutionStarted])]
    #[TestWith([RuntimeEventTypeEnum::ToolExecutionOutputDelta])]
    #[TestWith([RuntimeEventTypeEnum::ToolExecutionCompleted])]
    #[TestWith([RuntimeEventTypeEnum::ToolExecutionFailed])]
    #[TestWith([RuntimeEventTypeEnum::ToolExecutionCancelled])]
    #[TestWith([RuntimeEventTypeEnum::ToolCallAcknowledged])]
    public function testNothingRefersToAToolCallBeforeItIsAnnounced(RuntimeEventTypeEnum $type): void
    {
        // Whatever event of a tool call comes first for a turn, the update that reaches the client first is
        // the announcement of the call.
        $result = $this->map($type, [
            'tool_call_id' => 'call-1',
            'tool_name' => 'bash',
            'arguments' => ['command' => 'ls'],
            'delta' => 'x',
            'result' => 'out',
        ]);

        $this->assertInstanceOf(ToolCall::class, $result->updates[0] ?? null, $type->value);
        $this->assertSame('call-1', ($result->updates[0] ?? null)?->toolCallId, $type->value);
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

    /** The runtime completes a call a hook refused and says so in `refused`; the refusal is its result as the hook wrote it. */
    #[TestWith([self::REFUSAL_AS_TOON])]
    #[TestWith([self::REFUSAL_AS_JSON])]
    public function testACallThatWasRefusedEndsAsFailedWithTheRefusalAsItWasWritten(string $refusal): void
    {
        $result = $this->map(RuntimeEventTypeEnum::ToolExecutionCompleted, ['tool_call_id' => 'call-1', 'tool_name' => 'bash', 'result' => $refusal, 'refused' => true]);

        $this->assertEquals([
            new ToolCall('call-1', 'bash', kind: ToolKind::Execute, status: ToolCallStatus::Pending),
            new ToolCallUpdate('call-1', status: ToolCallStatus::Failed, content: [new Content(new Text($refusal))], rawOutput: $refusal),
        ], $result->updates);
    }

    /**
     * What a call that ran answers is never a refusal because of what it says: a file that was read may hold the very
     * document a hook writes. Only the mark of the runtime decides.
     */
    #[TestWith(["ls: cannot open '/etc/shadow': Permission denied"])]
    #[TestWith([self::REFUSAL_AS_OUTPUT])]
    #[TestWith([self::REFUSAL_AS_TOON])]
    #[TestWith([self::REFUSAL_AS_JSON])]
    public function testTheOutputOfACallThatRanEndsItsCallAsCompleted(string $output): void
    {
        $result = $this->map(RuntimeEventTypeEnum::ToolExecutionCompleted, ['tool_call_id' => 'call-1', 'tool_name' => 'bash', 'result' => $output]);

        $this->assertEquals([
            new ToolCall('call-1', 'bash', kind: ToolKind::Execute, status: ToolCallStatus::Pending),
            new ToolCallUpdate('call-1', status: ToolCallStatus::Completed, content: [new Content(new Text($output))], rawOutput: $output),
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
            'tool_name' => 'ask_human',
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

    public function testTheDataOfAnotherToolThatLooksLikeAQuestionIsItsResult(): void
    {
        $data = '{"kind":"interrupt","question_id":"ah-1","prompt":"Continue?"}';
        $this->map(RuntimeEventTypeEnum::ToolCallStarted, ['tool_call_id' => 'call-1', 'tool_name' => 'lookup']);
        $ended = $this->map(RuntimeEventTypeEnum::ToolExecutionCompleted, ['tool_call_id' => 'call-1', 'tool_name' => 'lookup', 'result' => $data]);

        $this->assertEquals(
            [new ToolCallUpdate('call-1', status: ToolCallStatus::Completed, content: [new Content(new Text($data))], rawOutput: $data)],
            $ended->updates,
        );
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

    public function testOnlyARestartOfTheRuntimeInterruptsTheTurn(): void
    {
        $restart = $this->mapper->interruptedTurn(new RuntimeEvent(RuntimeEventTypeEnum::SessionRestoring->value, 'run-1', 0, []));
        $other = $this->mapper->interruptedTurn(new RuntimeEvent(RuntimeEventTypeEnum::SessionReady->value, 'run-1', 0, []));

        $this->assertSame(ErrorCode::InternalError, $restart?->code);
        $this->assertSame('The runtime of this session restarted during the turn, so the turn is not reported to its end. Load the session again to continue.', $restart?->message);
        $this->assertNull($other);
    }

    public function testAnErrorAboutTheSessionOrARefusedCommandFailsTheAttachOfIt(): void
    {
        $error = $this->mapper->attachFailure(
            new RuntimeEvent(RuntimeEventTypeEnum::ProtocolError->value, 'run-1', 0, ['error' => 'Session bootstrap timed out before attachment completed.']),
        );
        $refused = $this->mapper->attachFailure(
            new RuntimeEvent(RuntimeEventTypeEnum::CommandRejected->value, 'run-1', 0, ['reason' => 'The session is attached to another client.']),
        );
        // An error about another run is not that of the attach, and a fatal one fails the session like any other.
        $anotherRun = $this->mapper->attachFailure(new RuntimeEvent(RuntimeEventTypeEnum::ProtocolError->value, '', 0, ['error' => 'x']));
        $fatal = $this->mapper->attachFailure(
            new RuntimeEvent(RuntimeEventTypeEnum::ProtocolError->value, 'run-1', 0, ['error' => 'x', 'fatal' => true]),
        );
        $other = $this->mapper->attachFailure(new RuntimeEvent(RuntimeEventTypeEnum::SessionReady->value, 'run-1', 0, []));

        $this->assertSame('Session bootstrap timed out before attachment completed.', $error?->message);
        $this->assertSame('The session is attached to another client.', $refused?->message);
        $this->assertNull($anotherRun);
        $this->assertNull($fatal);
        $this->assertNull($other);
    }

    public function testACommandOfTheTurnTheControllerRefusesFailsTheTurnWithItsReason(): void
    {
        // The controller reports a command it did not dispatch at its own protocol level, apart from the run.
        $refused = static fn (string $type): RuntimeEvent => new RuntimeEvent(
            RuntimeEventTypeEnum::CommandRejected->value,
            'run-1',
            0,
            ['commandId' => 'cmd_2', 'commandType' => $type, 'status' => 'rejected', 'reason' => 'The dispatch failed.'],
        );

        $this->assertSame('The dispatch failed.', $this->mapper->refusedTurnCommand($refused(UserCommandTypeEnum::FollowUp->value))?->message);
        $this->assertSame('The dispatch failed.', $this->mapper->refusedTurnCommand($refused(UserCommandTypeEnum::AnswerHuman->value))?->message);
        // Without a reason the turn still ends, with that of the refusal.
        $this->assertSame(
            'The controller refused a command of the turn.',
            $this->mapper->refusedTurnCommand(new RuntimeEvent(RuntimeEventTypeEnum::CommandRejected->value, 'run-1', 0, [
                'commandType' => UserCommandTypeEnum::FollowUp->value,
            ]))?->message,
        );
        // Any other command decides nothing: a turn goes on after a refused cancel, as the run does.
        $this->assertNull($this->mapper->refusedTurnCommand($refused(UserCommandTypeEnum::Cancel->value)));
        $this->assertNull($this->mapper->refusedTurnCommand(new RuntimeEvent(RuntimeEventTypeEnum::CommandRejected->value, 'run-1', 0, [])));
        $this->assertNull($this->mapper->refusedTurnCommand(new RuntimeEvent(RuntimeEventTypeEnum::StatusUpdated->value, 'run-1', 0, [])));
    }

    public function testANoticeIsTheTextOfTheAgentForAClientThatCannotShowIt(): void
    {
        $withDetail = AcpEventUpdateMapper::noticeAsAgentText(new Notice(NoticeSeverity::Warning, 'Retrying LLM request', 'HTTP 503.'));
        $titleOnly = AcpEventUpdateMapper::noticeAsAgentText(new Notice(NoticeSeverity::Error, 'Protocol error'));

        // What the notice says, and all of it: nothing else of it can be shown.
        $this->assertEquals(new AgentMessageChunk(new Text("Retrying LLM request\nHTTP 503.")), $withDetail);
        $this->assertEquals(new AgentMessageChunk(new Text('Protocol error')), $titleOnly);
    }

    #[TestWith(['{"severity": "error", "title": "Protocol error"}'])]
    #[TestWith(['{"severity": "error", "title": "Protocol error", "description": null}'])]
    public function testANoticeThatCarriesNoDescriptionIsItsTitle(string $wire): void
    {
        // Through the SDK's reader, the only way a description comes to hold a null that was written. That one
        // is no description either.
        $notice = Notice::fromArray(json_decode($wire, true, 512, \JSON_THROW_ON_ERROR));

        $this->assertEquals(new AgentMessageChunk(new Text('Protocol error')), AcpEventUpdateMapper::noticeAsAgentText($notice));
    }

    public function testARejectedAnswerFailsTheTurnWithTheReasonOfTheRuntime(): void
    {
        // The runtime refuses an answer that is not the one it waits for, and keeps waiting for that one:
        // nothing else would end the turn.
        $rejected = $this->map(RuntimeEventTypeEnum::StatusUpdated, [
            'debug.raw_type' => RunEventTypeEnum::AgentCommandRejected->value,
            'debug.raw_payload' => [
                'kind' => 'human_response',
                'reason' => 'human_response rejected: question_id does not match the active pending request (expected "q-1").',
            ],
        ]);

        $this->assertSame(
            'human_response rejected: question_id does not match the active pending request (expected "q-1").',
            $rejected->failure?->message,
        );
    }

    #[TestWith(['compact'])]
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
        // turn.cancelled only precedes run.cancelled.
        foreach ([
            RuntimeEventTypeEnum::TurnStarted,
            RuntimeEventTypeEnum::TurnCancelled,
            RuntimeEventTypeEnum::RunStarted,
            RuntimeEventTypeEnum::AssistantMessageStarted,
            RuntimeEventTypeEnum::AssistantThinkingStarted,
            RuntimeEventTypeEnum::ToolCallArgumentsDelta,
            RuntimeEventTypeEnum::CancellationRequested,
            RuntimeEventTypeEnum::CommandAck,
            RuntimeEventTypeEnum::HumanInputAnswered,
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
        return $this->mapper->map(new RuntimeEvent($type->value, 'run-1', 7, $payload), $this->toolCalls, $this->stream);
    }

    /** @param iterable<RuntimeEvent> $events */
    private function mapAll(iterable $events): array
    {
        $updates = [];
        foreach ($events as $event) {
            $updates = [...$updates, ...$this->mapper->map($event, $this->toolCalls, $this->stream)->updates];
        }

        return $updates;
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentThoughtChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCall;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\UserMessageChunk;
use Ineersa\AcpSdk\Schema\ToolCallContent\Content;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\AcpSdk\Schema\ToolKind;
use Ineersa\CodingAgent\Acp\AcpHistoryReplayer;
use Ineersa\CodingAgent\Runtime\Contract\SessionTranscriptSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AcpHistoryReplayerTest extends TestCase
{
    public function testTheConversationIsReplayedInTheOrderItHappened(): void
    {
        $updates = (new AcpHistoryReplayer())->replay(new SessionTranscriptSnapshotDTO([
            new TranscriptBlock('b1', TranscriptBlockKindEnum::UserMessage, 'run-1', 2, 'Read it.'),
            new TranscriptBlock('b2', TranscriptBlockKindEnum::AssistantThinking, 'run-1', 5, 'Let me look.'),
            new TranscriptBlock('b3', TranscriptBlockKindEnum::ToolCall, 'run-1', 8, '', [
                'tool_name' => 'read',
                'arguments' => ['path' => 'notes.txt'],
                'tool_call_id' => 'call-1',
            ]),
            new TranscriptBlock('b4', TranscriptBlockKindEnum::ToolResult, 'run-1', 9, '', ['tool_call_id' => 'call-1', 'result' => 'hello']),
            new TranscriptBlock('b5', TranscriptBlockKindEnum::AssistantMessage, 'run-1', 12, 'The note says hello.'),
        ]));

        $this->assertEquals([
            new UserMessageChunk(new Text('Read it.')),
            new AgentThoughtChunk(new Text('Let me look.')),
            new ToolCall('call-1', 'read: notes.txt', kind: ToolKind::Read, status: ToolCallStatus::Completed, rawInput: ['path' => 'notes.txt']),
            new ToolCallUpdate('call-1', status: ToolCallStatus::Completed, content: [new Content(new Text('hello'))], rawOutput: 'hello'),
            new AgentMessageChunk(new Text('The note says hello.')),
        ], $updates);
    }

    /** During a turn, a call whose result is not stored yet is left to the updates of the turn; the id may be that of an earlier call. */
    public function testACallThatRunsWhileTheHistoryIsReplayedIsInProgress(): void
    {
        $call = static fn (string $id): TranscriptBlock => new TranscriptBlock($id, TranscriptBlockKindEnum::ToolCall, 'run-1', 1, '', ['tool_name' => 'read', 'tool_call_id' => 'call-1']);
        $snapshot = new SessionTranscriptSnapshotDTO([
            $call('b1'),
            new TranscriptBlock('b2', TranscriptBlockKindEnum::ToolResult, 'run-1', 2, '', ['tool_call_id' => 'call-1', 'result' => 'hello']),
            $call('b3'),
            new TranscriptBlock('b4', TranscriptBlockKindEnum::ToolResult, 'run-1', 4, '', ['tool_call_id' => 'call-1'], streaming: true),
        ]);
        $statuses = static fn (bool $turnRuns): array => array_map(
            static fn (ToolCall|ToolCallUpdate $update): ?ToolCallStatus => $update->status,
            (new AcpHistoryReplayer())->replay($snapshot, $turnRuns),
        );

        $this->assertSame([ToolCallStatus::Completed, ToolCallStatus::Completed, ToolCallStatus::InProgress], $statuses(true));
        $this->assertNotContains(ToolCallStatus::InProgress, $statuses(false));
    }

    public function testACallThatWaitsForAnAnswerWhileTheHistoryIsReplayedIsInProgress(): void
    {
        $snapshot = new SessionTranscriptSnapshotDTO([
            new TranscriptBlock('b1', TranscriptBlockKindEnum::ToolCall, 'run-1', 1, '', ['tool_name' => 'ask_human', 'tool_call_id' => 'call-ask']),
            new TranscriptBlock('b2', TranscriptBlockKindEnum::ToolResult, 'run-1', 2, '', ['tool_call_id' => 'call-ask', 'tool_name' => 'ask_human', 'result' => '{"kind":"interrupt","question_id":"ah-1"}']),
        ]);

        $this->assertEquals([new ToolCall('call-ask', 'ask_human', kind: ToolKind::Other, status: ToolCallStatus::InProgress)], (new AcpHistoryReplayer())->replay($snapshot, true, ['call-ask']));
        // Answered while the turn goes on: the call is over.
        $this->assertEquals([new ToolCall('call-ask', 'ask_human', kind: ToolKind::Other, status: ToolCallStatus::Completed)], (new AcpHistoryReplayer())->replay($snapshot, true));
    }

    public function testAFailedToolResultEndsItsToolCallAsFailed(): void
    {
        $updates = (new AcpHistoryReplayer())->replay(new SessionTranscriptSnapshotDTO([
            new TranscriptBlock('b4', TranscriptBlockKindEnum::ToolResult, 'run-1', 9, '', [
                'tool_call_id' => 'call-1',
                'result' => 'Permission denied.',
                'is_error' => true,
            ]),
        ]));

        $this->assertEquals([
            new ToolCallUpdate('call-1', status: ToolCallStatus::Failed, content: [new Content(new Text('Permission denied.'))], rawOutput: 'Permission denied.'),
        ], $updates);
    }

    /** A call a hook refused reads as it did while it ran, failed with the refusal as its content: the stored result says so. */
    public function testARefusedToolResultIsReplayedAsFailedWithTheRefusalAsItWasWritten(): void
    {
        $refusal = "denied: true\nreason: safeguard_cancelled\nmessage: \"Tool \"bash\" was cancelled by the user.\"";

        $updates = (new AcpHistoryReplayer())->replay(new SessionTranscriptSnapshotDTO([
            new TranscriptBlock('b4', TranscriptBlockKindEnum::ToolResult, 'run-1', 9, '', ['tool_call_id' => 'call-1', 'result' => $refusal, 'refused' => true]),
        ]));

        $this->assertEquals([
            new ToolCallUpdate('call-1', status: ToolCallStatus::Failed, content: [new Content(new Text($refusal))], rawOutput: $refusal),
        ], $updates);
    }

    /**
     * A result without the mark is read by its error flag alone, never by its text: a call that ran may answer with
     * the very document a hook writes, and a result stored before the mark was kept reads the same way.
     */
    public function testAResultWithoutTheMarkIsReplayedAsCompletedWhateverItsTextSays(): void
    {
        $output = '{"denied": true, "reason": "safeguard_denied", "message": "Tool \"bash\" was denied by SafeGuard: the human denied the operation."}';

        $updates = (new AcpHistoryReplayer())->replay(new SessionTranscriptSnapshotDTO([
            new TranscriptBlock('b4', TranscriptBlockKindEnum::ToolResult, 'run-1', 9, '', ['tool_call_id' => 'call-1', 'result' => $output]),
        ]));

        $this->assertEquals([
            new ToolCallUpdate('call-1', status: ToolCallStatus::Completed, content: [new Content(new Text($output))], rawOutput: $output),
        ], $updates);
    }

    public function testAToolCallWithoutArgumentsIsReplayedWithAnEmptyObjectAsItsInput(): void
    {
        $updates = (new AcpHistoryReplayer())->replay(new SessionTranscriptSnapshotDTO([
            new TranscriptBlock('b3', TranscriptBlockKindEnum::ToolCall, 'run-1', 8, '', [
                'tool_name' => 'list_files',
                'arguments' => [],
                'tool_call_id' => 'call-1',
            ]),
        ]));

        $this->assertSame(
            '{"sessionUpdate":"tool_call","toolCallId":"call-1","title":"list_files","kind":"other","status":"completed","rawInput":{}}',
            json_encode($updates[0]),
        );
    }

    public function testABlockThatNamesNoToolCallIsTheToolCallOfItsOwnBlock(): void
    {
        $updates = (new AcpHistoryReplayer())->replay(new SessionTranscriptSnapshotDTO([
            new TranscriptBlock('b9', TranscriptBlockKindEnum::ToolCall, 'run-1', 8, '', ['tool_name' => 'ask_human']),
            new TranscriptBlock('b10', TranscriptBlockKindEnum::ToolResult, 'run-1', 9, '', ['result' => 'true']),
        ]));

        $this->assertEquals([
            // Arguments that were not decoded are not reported; the call is announced by its name.
            new ToolCall('b9', 'ask_human', kind: ToolKind::Other, status: ToolCallStatus::Completed),
            new ToolCallUpdate('b10', status: ToolCallStatus::Completed, content: [new Content(new Text('true'))], rawOutput: 'true'),
        ], $updates);
    }

    public function testAToolCallThatEndedByAskingTheUserIsReplayedWithoutAResult(): void
    {
        $updates = (new AcpHistoryReplayer())->replay(new SessionTranscriptSnapshotDTO([
            new TranscriptBlock('b9', TranscriptBlockKindEnum::ToolCall, 'run-1', 8, '', ['tool_name' => 'ask_human', 'tool_call_id' => 'call-ask']),
            new TranscriptBlock('b10', TranscriptBlockKindEnum::ToolResult, 'run-1', 9, '', [
                'tool_call_id' => 'call-ask',
                'tool_name' => 'ask_human',
                'result' => '{"kind":"interrupt","question_id":"ah-1","prompt":"Continue?","schema":{"type":"boolean"},"ui_kind":"confirm"}',
            ]),
            // A result that merely looks like JSON is a result, and so is a question's array from another tool.
            new TranscriptBlock('b11', TranscriptBlockKindEnum::ToolResult, 'run-1', 10, '', ['tool_call_id' => 'call-2', 'tool_name' => 'ask_human', 'result' => '{"kind":"answer"}']),
            new TranscriptBlock('b12', TranscriptBlockKindEnum::ToolResult, 'run-1', 11, '', ['tool_call_id' => 'call-3', 'tool_name' => 'lookup', 'result' => '{"kind":"interrupt","question_id":"ah-1"}']),
        ]));

        $this->assertEquals([
            new ToolCall('call-ask', 'ask_human', kind: ToolKind::Other, status: ToolCallStatus::Completed),
            new ToolCallUpdate('call-2', status: ToolCallStatus::Completed, content: [new Content(new Text('{"kind":"answer"}'))], rawOutput: '{"kind":"answer"}'),
            new ToolCallUpdate('call-3', status: ToolCallStatus::Completed, content: [new Content(new Text('{"kind":"interrupt","question_id":"ah-1"}'))], rawOutput: '{"kind":"interrupt","question_id":"ah-1"}'),
        ], $updates);
    }

    #[TestWith([TranscriptBlockKindEnum::Progress])]
    #[TestWith([TranscriptBlockKindEnum::Question])]
    #[TestWith([TranscriptBlockKindEnum::Cancelled])]
    #[TestWith([TranscriptBlockKindEnum::Error])]
    #[TestWith([TranscriptBlockKindEnum::System])]
    public function testTheMomentOfTheConversationIsNotReplayed(TranscriptBlockKindEnum $kind): void
    {
        $updates = (new AcpHistoryReplayer())->replay(new SessionTranscriptSnapshotDTO([
            new TranscriptBlock('b6', $kind, 'run-1', 10, 'Something happened.'),
        ]));

        $this->assertSame([], $updates);
    }

    #[TestWith([TranscriptBlockKindEnum::UserMessage])]
    #[TestWith([TranscriptBlockKindEnum::AssistantMessage])]
    #[TestWith([TranscriptBlockKindEnum::AssistantThinking])]
    public function testAnEmptyMessageIsNotReplayed(TranscriptBlockKindEnum $kind): void
    {
        $updates = (new AcpHistoryReplayer())->replay(new SessionTranscriptSnapshotDTO([
            new TranscriptBlock('b1', $kind, 'run-1', 1, ''),
        ]));

        $this->assertSame([], $updates);
    }

    public function testAnEmptyHistoryReplaysNothing(): void
    {
        $this->assertSame([], (new AcpHistoryReplayer())->replay(new SessionTranscriptSnapshotDTO([])));
    }
}

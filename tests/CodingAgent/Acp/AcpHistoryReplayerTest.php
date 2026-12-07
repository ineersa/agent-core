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

    /** The refusal a hook answers a call with is no error to the runtime; live, the call is reported as failed all the same. */
    public function testARefusedToolResultIsReplayedAsFailedWithTheRefusalAsItWasWritten(): void
    {
        $refusal = "denied: true\nreason: safeguard_cancelled\nmessage: \"Tool \"bash\" was cancelled by the user.\"";

        $updates = (new AcpHistoryReplayer())->replay(new SessionTranscriptSnapshotDTO([
            new TranscriptBlock('b4', TranscriptBlockKindEnum::ToolResult, 'run-1', 9, '', ['tool_call_id' => 'call-1', 'result' => $refusal]),
        ]));

        $this->assertEquals([
            new ToolCallUpdate('call-1', status: ToolCallStatus::Failed, content: [new Content(new Text($refusal))], rawOutput: $refusal),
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
                'result' => '{"kind":"interrupt","question_id":"ah-1","prompt":"Continue?","schema":{"type":"boolean"},"ui_kind":"confirm"}',
            ]),
            // A result that merely looks like JSON is a result.
            new TranscriptBlock('b11', TranscriptBlockKindEnum::ToolResult, 'run-1', 10, '', ['tool_call_id' => 'call-2', 'result' => '{"kind":"answer"}']),
        ]));

        $this->assertEquals([
            new ToolCall('call-ask', 'ask_human', kind: ToolKind::Other, status: ToolCallStatus::Completed),
            new ToolCallUpdate('call-2', status: ToolCallStatus::Completed, content: [new Content(new Text('{"kind":"answer"}'))], rawOutput: '{"kind":"answer"}'),
        ], $updates);
    }

    #[TestWith([TranscriptBlockKindEnum::Progress])]
    #[TestWith([TranscriptBlockKindEnum::Question])]
    #[TestWith([TranscriptBlockKindEnum::Approval])]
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

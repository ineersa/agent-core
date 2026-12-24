<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentThoughtChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCall;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\UserMessageChunk;
use Ineersa\AcpSdk\Schema\ToolCallContent\Content;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\CodingAgent\Runtime\Contract\SessionTranscriptSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Tool\AskHumanTool;

/**
 * Replays a stored session as the ACP session updates a client shows for its history.
 *
 * Only the conversation is replayed: user and assistant messages, thinking and tool calls with
 * their results. Answered questions, approvals, progress, cancellations, errors and system notices
 * belong to the presentation of the moment and have no replay counterpart: a tool call that ended by
 * asking the user, as ask_human does, is replayed as a call without a result.
 */
final class AcpHistoryReplayer
{
    /**
     * @param bool         $turnRuns A turn of the session runs: a call without a result is still in progress, and the
     *                               updates of the turn complete it. Otherwise nothing follows, and the call is shown as over.
     * @param list<string> $asking   The calls whose stored result is the question they wait with: in progress too
     *
     * @return list<SessionUpdate>
     */
    public function replay(SessionTranscriptSnapshotDTO $snapshot, bool $turnRuns = false, array $asking = []): array
    {
        // Where the last result of each call is: a provider may use the id of a call again in a later turn.
        $results = [];
        foreach ($turnRuns ? $snapshot->transcriptBlocks : [] as $index => $block) {
            if (TranscriptBlockKindEnum::ToolResult === $block->kind && !$block->streaming) {
                $results[self::toolCallId($block->id, $block->meta)] = $index;
            }
        }
        foreach ($asking as $toolCallId) {
            unset($results[$toolCallId]);
        }

        $updates = [];
        foreach ($snapshot->transcriptBlocks as $index => $block) {
            $inProgress = $turnRuns && ($results[self::toolCallId($block->id, $block->meta)] ?? -1) < $index;
            $updates = [...$updates, ...$this->block($block, $inProgress)];
        }

        return $updates;
    }

    /** @return list<SessionUpdate> */
    private function block(TranscriptBlock $block, bool $inProgress): array
    {
        $meta = $block->meta;

        return match ($block->kind) {
            TranscriptBlockKindEnum::UserMessage => '' === $block->text ? [] : [new UserMessageChunk(new Text($block->text))],
            TranscriptBlockKindEnum::AssistantMessage => '' === $block->text ? [] : [new AgentMessageChunk(new Text($block->text))],
            TranscriptBlockKindEnum::AssistantThinking => '' === $block->text ? [] : [new AgentThoughtChunk(new Text($block->text))],
            TranscriptBlockKindEnum::ToolCall => $this->toolCall($block->id, $meta, $inProgress),
            TranscriptBlockKindEnum::ToolResult => $inProgress && $block->streaming ? [] : $this->toolResult($block->id, $meta),
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $meta
     *
     * @return list<SessionUpdate>
     */
    private function toolCall(string $blockId, array $meta, bool $inProgress): array
    {
        $toolCallId = self::toolCallId($blockId, $meta);
        $name = \is_string($meta['tool_name'] ?? null) ? $meta['tool_name'] : '';
        $arguments = $meta['arguments'] ?? null;

        return [
            new ToolCall(
                toolCallId: $toolCallId,
                title: \is_array($arguments) ? AcpToolCallTracker::title($name, $arguments) : $name,
                kind: AcpToolCallTracker::kind($name),
                status: $inProgress ? ToolCallStatus::InProgress : ToolCallStatus::Completed,
                rawInput: \is_array($arguments) ? AcpToolCallTracker::rawInput($arguments) : null,
            ),
        ];
    }

    /**
     * @param array<string, mixed> $meta
     *
     * @return list<SessionUpdate>
     */
    private function toolResult(string $blockId, array $meta): array
    {
        $result = $meta['result'] ?? null;
        $text = \is_string($result) ? $result : '';
        // The question an ask_human call carries for its result is of the moment, like its answer. The same array
        // from any other tool is its data.
        $question = AskHumanTool::NAME === ($meta['tool_name'] ?? null) ? json_decode($text, true) : null;
        if (\is_array($question) && 'interrupt' === ($question['kind'] ?? null)) {
            return [];
        }
        // A call that was refused reads as it did while it ran: failed, with the refusal as its content.
        // The stored result says so, never its text: a call that ran may answer with the very document of a
        // refusal, and a result stored before the mark was kept is read by its error flag alone.
        $failed = true === ($meta['is_error'] ?? false) || true === ($meta['refused'] ?? false);

        return [
            new ToolCallUpdate(
                toolCallId: self::toolCallId($blockId, $meta),
                status: $failed ? ToolCallStatus::Failed : ToolCallStatus::Completed,
                content: '' === $text ? null : [new Content(content: new Text($text))],
                rawOutput: '' === $text ? null : $text,
            ),
        ];
    }

    /**
     * The tool call a transcript block belongs to: its tool_call_id, or the block id when it carries none.
     *
     * @param array<string, mixed> $meta
     */
    private static function toolCallId(string $blockId, array $meta): string
    {
        $toolCallId = $meta['tool_call_id'] ?? null;

        return \is_string($toolCallId) && '' !== $toolCallId ? $toolCallId : $blockId;
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Transcript;

use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptChangeSet;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\Tui\Transcript\TranscriptDisplayState;
use Ineersa\Tui\Transcript\TranscriptVisualNode;
use Ineersa\Tui\Transcript\TranscriptVisualPatch;
use Ineersa\Tui\Transcript\TranscriptVisualProjector;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Direct production-contract proof for {@see TranscriptVisualProjector} patches.
 *
 * Test thesis: ordinary pure tail stream must emit a content-only visual patch
 * (no order payload, only the streaming key touched). Ordinary structural tails
 * retain historical nodes; ambiguous pairing and replacements keep full policy.
 * Existing exchanges stay bounded even with distant call/result sources.
 */
final class TranscriptVisualProjectorTest extends TestCase
{
    private const string SESSION_ID = 'visual-projector-contract';

    public function testSubagentProgressAndCommunicationRemainOutsideCompactActivity(): void
    {
        $projector = new TranscriptVisualProjector(displayState: new TranscriptDisplayState(compactGroups: true));
        $bash = new TranscriptBlock('bash', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 1, 'bash', ['tool_name' => 'bash']);
        $progress = new TranscriptBlock('progress', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, 2, 'Scout running', [
            'tool_name' => 'subagent',
            'subagent_progress' => new SubagentProgressSnapshotDTO('running', 'scout', 'agent_scout', 'child-run', 'Inspect output', 'test/model', 'medium', llmStepCount: 1, artifactPath: 'artifacts/agents/agent_scout'),
        ], streaming: true);
        $communication = new TranscriptBlock('steer', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 3, 'agent_steer', ['tool_name' => 'agent_steer']);
        $nodes = $projector->replaceAll([$bash, $progress, $communication])->nodes;
        $this->assertSame([TranscriptVisualNode::KIND_GROUP, TranscriptVisualNode::KIND_SUBAGENT, TranscriptVisualNode::KIND_TOOL_EXCHANGE], array_column($nodes, 'kind'));
        $this->assertSame($progress, $nodes[1]->primary);
        $this->assertSame($communication, $nodes[2]->primary);
    }

    public function testCompactGroupGrowsAndStableTailWaitsForVisibleBoundary(): void
    {
        $projector = new TranscriptVisualProjector(displayState: new TranscriptDisplayState(compactGroups: true));
        $thinking = new TranscriptBlock('thinking', TranscriptBlockKindEnum::AssistantThinking, self::SESSION_ID, 1, 'private reasoning', [TranscriptProjectionState::MESSAGE_COMPLETED_META_KEY => true]);
        $meta = ['tool_call_id' => 'first', 'tool_name' => 'bash'];
        $call = new TranscriptBlock('first', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 2, 'bash', $meta);
        $open = $projector->replaceAll([$thinking, $call])->nodes;
        $this->assertCount(1, $open);
        $this->assertSame(TranscriptVisualNode::KIND_GROUP, $open[0]->kind);
        $this->assertFalse($projector->isStable($open[0], followed: false));

        $result = new TranscriptBlock('result', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, 3, 'done', [...$meta, 'is_error' => false]);
        $placeholder = new TranscriptBlock('placeholder', TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, 4, '');
        $done = $projector->applyChangeSet(TranscriptChangeSet::incremental([$result, $placeholder]))->upserts;
        $this->assertCount(1, $done);
        $this->assertSame($open[0]->key, $done[0]->key);
        $this->assertFalse($projector->isStable($done[0], followed: false), 'Successful run end alone cannot close the live tail.');

        $boundary = $placeholder->with(text: 'Visible response');
        $closed = $projector->applyChangeSet(TranscriptChangeSet::incremental([$boundary]))->upserts;
        $this->assertCount(2, $closed);
        $this->assertSame($open[0]->key, $closed[0]->key);
        $this->assertTrue($projector->isStable($closed[0], followed: true));
    }

    public function testClosedCompactGroupStabilizesNonStreamingThinkingBeforeMessageCompletion(): void
    {
        $projector = new TranscriptVisualProjector(displayState: new TranscriptDisplayState(compactGroups: true));
        $thinking = new TranscriptBlock('thinking', TranscriptBlockKindEnum::AssistantThinking, self::SESSION_ID, 1, 'Reasoning');
        $meta = ['tool_call_id' => 'read', 'tool_name' => 'read'];
        $call = new TranscriptBlock('call', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 2, 'read', $meta);
        $result = new TranscriptBlock('result', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, 3, 'done', [...$meta, 'is_error' => false]);
        $boundary = new TranscriptBlock('boundary', TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, 4, 'Visible response');
        foreach ([[$thinking, $boundary], [$thinking, $call, $result, $boundary]] as $blocks) {
            $group = $projector->replaceAll($blocks)->nodes[0];
            $this->assertTrue($group->closed);
            $this->assertSame([], $group->runningMembers);
            $this->assertTrue($projector->isStable($group, followed: true));
        }
    }

    public function testCompactActivityDoesNotHideFailuresOrInteractiveAndFixedCards(): void
    {
        $projector = new TranscriptVisualProjector(displayState: new TranscriptDisplayState(compactGroups: true));
        $meta = ['tool_name' => 'bash'];
        $call = static fn (string $id, int $seq): TranscriptBlock => new TranscriptBlock($id, TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, $seq, 'bash', [...$meta, 'tool_call_id' => $id]);
        $result = static fn (string $id, int $seq, array $flags): TranscriptBlock => new TranscriptBlock($id.'-result', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, $seq, 'output', [...$meta, 'tool_call_id' => $id, ...$flags]);
        $nodes = $projector->replaceAll([
            $call('ok', 1), $result('ok', 2, ['is_error' => false]),
            $call('failed', 3), $result('failed', 4, ['is_error' => true]),
            $call('cancelled', 5), $result('cancelled', 6, ['cancelled' => true, 'is_error' => true]),
            $call('timeout', 7), $result('timeout', 8, ['timed_out' => true]),
            $call('detached', 9), $result('detached', 10, ['backgrounded' => true]),
            new TranscriptBlock('approval', TranscriptBlockKindEnum::Approval, self::SESSION_ID, 11, 'Approve?'),
            new TranscriptBlock('question', TranscriptBlockKindEnum::Question, self::SESSION_ID, 12, 'Choose'),
            $call('tail', 13),
        ])->nodes;
        $this->assertSame(['activity:exchange:ok', 'exchange:failed', 'exchange:cancelled', 'exchange:timeout', 'exchange:detached', 'approval', 'question', 'activity:exchange:tail'], array_map(static fn (TranscriptVisualNode $node): string => $node->key, $nodes));
        $this->assertTrue($projector->isStable($nodes[0], followed: true));
        $this->assertFalse($projector->isStable($nodes[7], followed: false));
    }

    public function testCompactGroupsFoldCappedNoticeOnlyInsideTheRunOfItsCall(): void
    {
        $call = static fn (int $seq, string $id): TranscriptBlock => new TranscriptBlock($id, TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, $seq, 'read', ['tool_name' => 'read', 'tool_call_id' => $id]);
        $result = static fn (int $seq, string $id, array $flags): TranscriptBlock => new TranscriptBlock($id.'-result', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, $seq, 'read completed', ['tool_name' => 'read', 'tool_call_id' => $id, ...$flags]);
        $notice = static fn (int $seq, string $id, string $callId, array $meta = []): TranscriptBlock => new TranscriptBlock('notice-'.$id, TranscriptBlockKindEnum::System, self::SESSION_ID, $seq, '[Output capped: 26964 chars (~6741 tokens) > 20000-char cap]', ['source' => 'output_cap', 'kind' => 'output_capped', 'severity' => 'warning', 'tool_call_id' => $callId, ...$meta]);
        $blocks = [
            $call(1, 'a'), $result(2, 'a', ['is_error' => false]), $notice(3, 'a', 'a'),
            $call(4, 'b'), $result(5, 'b', ['is_error' => false]), $notice(6, 'b', 'b'),
            // A result that arrives without its call block is grouped on its own, and so is its notice.
            $result(7, 'orphan', ['is_error' => false]), $notice(8, 'orphan', 'orphan'),
            // A failed call is not grouped, so the notice of its capped output keeps its own block.
            $call(9, 'failed'), $result(10, 'failed', ['is_error' => true]), $notice(11, 'failed', 'failed'),
            new TranscriptBlock('answer', TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, 12, 'Visible response'),
            // A late notice follows no grouped call, and another notification kind is not a cap notice.
            $notice(13, 'late', 'a'), $notice(14, 'nudge', 'a', ['source' => 'extension', 'kind' => 'nudge']),
        ];
        $keys = static fn (array $nodes): array => array_map(static fn (TranscriptVisualNode $node): string => $node->key, $nodes);

        $compact = new TranscriptVisualProjector(displayState: new TranscriptDisplayState(compactGroups: true));
        $nodes = $compact->replaceAll($blocks)->nodes;
        $this->assertSame(['activity:exchange:a', 'exchange:failed', 'notice-failed', 'answer', 'notice-late', 'notice-nudge'], $keys($nodes));
        $this->assertSame([TranscriptVisualNode::KIND_GROUP, TranscriptVisualNode::KIND_TOOL_EXCHANGE, TranscriptVisualNode::KIND_GENERIC, TranscriptVisualNode::KIND_MARKDOWN, TranscriptVisualNode::KIND_GENERIC, TranscriptVisualNode::KIND_GENERIC], array_column($nodes, 'kind'));
        $this->assertSame([$blocks[0], $blocks[2], $blocks[3], $blocks[5], $blocks[6], $blocks[7]], array_map(static fn (TranscriptVisualNode $member): ?TranscriptBlock => $member->primary, $nodes[0]->members));
        $this->assertSame([$blocks[1], null, $blocks[4], null, null, null], array_map(static fn (TranscriptVisualNode $member): ?TranscriptBlock => $member->secondary, $nodes[0]->members));
        $this->assertTrue($nodes[0]->closed);
        $this->assertSame([], $nodes[0]->runningMembers);
        $this->assertTrue($compact->isStable($nodes[0], followed: true));

        // Ordinary transcript: every notice keeps its own visible node between the calls.
        $ordinary = self::ordinaryProjector()->replaceAll($blocks)->nodes;
        $this->assertSame(['exchange:a', 'notice-a', 'exchange:b', 'notice-b', 'orphan-result', 'notice-orphan', 'exchange:failed', 'notice-failed', 'answer', 'notice-late', 'notice-nudge'], $keys($ordinary));
        $this->assertSame([TranscriptVisualNode::KIND_TOOL_EXCHANGE, TranscriptVisualNode::KIND_GENERIC, TranscriptVisualNode::KIND_TOOL_EXCHANGE, TranscriptVisualNode::KIND_GENERIC, TranscriptVisualNode::KIND_TOOL_EXCHANGE, TranscriptVisualNode::KIND_GENERIC, TranscriptVisualNode::KIND_TOOL_EXCHANGE, TranscriptVisualNode::KIND_GENERIC, TranscriptVisualNode::KIND_MARKDOWN, TranscriptVisualNode::KIND_GENERIC, TranscriptVisualNode::KIND_GENERIC], array_column($ordinary, 'kind'));
    }

    public function testCompactDeltasFoldAnArrivingNoticeLikeAFreshProjection(): void
    {
        $call = static fn (int $seq, string $id): TranscriptBlock => new TranscriptBlock($id, TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, $seq, 'read', ['tool_name' => 'read', 'tool_call_id' => $id]);
        $result = static fn (int $seq, string $id, array $flags): TranscriptBlock => new TranscriptBlock($id.'-result', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, $seq, 'read completed', ['tool_name' => 'read', 'tool_call_id' => $id, ...$flags]);
        $notice = static fn (int $seq, string $id): TranscriptBlock => new TranscriptBlock('notice-'.$id, TranscriptBlockKindEnum::System, self::SESSION_ID, $seq, '[Output capped]', ['source' => 'output_cap', 'kind' => 'output_capped', 'severity' => 'warning', 'tool_call_id' => $id]);
        $keys = static fn (array $nodes): array => array_map(static fn (TranscriptVisualNode $node): string => $node->key, $nodes);

        $projector = new TranscriptVisualProjector(displayState: new TranscriptDisplayState(compactGroups: true));
        $open = $projector->replaceAll([$call(1, 'a')])->nodes;
        $this->assertSame('activity:exchange:a', $open[0]->key);

        // One poll finalizes a result and appends the notice that replaced its text: the group keeps its key.
        [$resultA, $noticeA] = [$result(2, 'a', ['is_error' => false]), $notice(3, 'a')];
        $patch = $projector->applyChangeSet(TranscriptChangeSet::incremental([$resultA, $noticeA]));
        $this->assertTrue($patch->isContentOnly());
        $this->assertSame(['activity:exchange:a'], $keys($patch->upserts));
        $this->assertSame(['a', 'notice-a'], array_map(static fn (TranscriptVisualNode $member): string => $member->primary?->id ?? '', $patch->upserts[0]->members));
        $this->assertSame([$resultA, null], array_map(static fn (TranscriptVisualNode $member): ?TranscriptBlock => $member->secondary, $patch->upserts[0]->members));

        // The next call joins the open group, until its failed result leaves it and takes the notice with it.
        $patch = $projector->applyChangeSet(TranscriptChangeSet::incremental([$call(4, 'b')]));
        $this->assertTrue($patch->isContentOnly());
        $this->assertSame(['a', 'notice-a', 'b'], array_map(static fn (TranscriptVisualNode $member): string => $member->primary?->id ?? '', $patch->upserts[0]->members));

        $patch = $projector->applyChangeSet(TranscriptChangeSet::incremental([$result(5, 'b', ['is_error' => true]), $notice(6, 'b')]));
        $this->assertFalse($patch->isContentOnly());
        $this->assertSame(['activity:exchange:a', 'exchange:b', 'notice-b'], $patch->order);
        $this->assertSame(['activity:exchange:a', 'exchange:b', 'notice-b'], $keys($patch->upserts));
        $this->assertSame(['a', 'notice-a'], array_map(static fn (TranscriptVisualNode $member): string => $member->primary?->id ?? '', $patch->upserts[0]->members));

        $fresh = new TranscriptVisualProjector(displayState: new TranscriptDisplayState(compactGroups: true));
        $fresh->replaceAll($projector->exportBlocks());
        $nodes = new \ReflectionProperty(TranscriptVisualProjector::class, 'nodesByKey');
        $this->assertEquals($nodes->getValue($fresh), $nodes->getValue($projector));
    }

    public function testCompactStreamedChunksRebuildOnlyTheirNodeAndMatchAFreshProjection(): void
    {
        $meta = static fn (string $id): array => ['tool_name' => 'read', 'tool_call_id' => $id];
        $history = new TranscriptBlock('history-call', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 1, 'read', $meta('history'));
        $historyResult = new TranscriptBlock('history-result', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, 2, 'done', [...$meta('history'), 'is_error' => false]);
        $answer = new TranscriptBlock('history-answer', TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, 3, 'Earlier answer');
        $user = new TranscriptBlock('user', TranscriptBlockKindEnum::UserMessage, self::SESSION_ID, 4, 'next');
        $thinking = new TranscriptBlock('thinking', TranscriptBlockKindEnum::AssistantThinking, self::SESSION_ID, 5, 'Thinking', streaming: true);
        $callA = new TranscriptBlock('call-a', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 6, 'read', $meta('a'), true);
        $callB = new TranscriptBlock('call-b', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 7, 'read', $meta('b'));
        $resultB = new TranscriptBlock('result-b', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, 8, 'partial', $meta('b'), true);
        $projector = new TranscriptVisualProjector(displayState: new TranscriptDisplayState(compactGroups: true));
        $projector->replaceAll([$history, $historyResult, $answer, $user, $thinking, $callA, $callB, $resultB]);

        $thinking = $thinking->with(text: 'Thinking more');
        $this->assertContentChunkMatchesFreshProjection($projector, [$thinking], ['activity:thinking']);
        $thinking = $thinking->with(streaming: false);
        $this->assertContentChunkMatchesFreshProjection($projector, [$thinking], ['activity:thinking']);
        $callA = $callA->with(text: 'read more arguments');
        $this->assertContentChunkMatchesFreshProjection($projector, [$callA], ['activity:thinking']);
        $resultB = $resultB->with(text: 'partial output');
        $this->assertContentChunkMatchesFreshProjection($projector, [$resultB], ['activity:thinking']);
        // One poll can carry chunks of several members, and a result finishing successfully stays grouped.
        $callA = $callA->with(streaming: false);
        $resultB = $resultB->with(meta: [...$resultB->meta, 'is_error' => false], streaming: false);
        $this->assertContentChunkMatchesFreshProjection($projector, [$resultB, $callA], ['activity:thinking']);

        // The streaming answer is the tail; the group before it is closed.
        $reply = new TranscriptBlock('reply', TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, 9, 'Partial', streaming: true);
        $projector->applyChangeSet(TranscriptChangeSet::incremental([$reply]));
        $reply = $reply->with(text: 'Partial answer');
        $this->assertContentChunkMatchesFreshProjection($projector, [$reply], ['reply']);
        $reply = $reply->with(streaming: false);
        $this->assertContentChunkMatchesFreshProjection($projector, [$reply], ['reply']);
        // A message far from the tail is a top-level node too.
        $answer = $answer->with(text: 'Earlier answer, edited');
        $this->assertContentChunkMatchesFreshProjection($projector, [$answer], ['history-answer']);
    }

    public function testCompactUpdatesOutsideTheStreamedChunkPathKeepTheFullPolicy(): void
    {
        $meta = static fn (string $id): array => ['tool_name' => 'read', 'tool_call_id' => $id];
        $thinking = new TranscriptBlock('thinking', TranscriptBlockKindEnum::AssistantThinking, self::SESSION_ID, 1, 'Thinking');
        $call = new TranscriptBlock('call', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 2, 'read', $meta('call'));
        $result = new TranscriptBlock('result', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, 3, 'partial', $meta('call'), true);
        $placeholder = new TranscriptBlock('placeholder', TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, 4, '', streaming: true);
        $projector = new TranscriptVisualProjector(displayState: new TranscriptDisplayState(compactGroups: true));
        $projector->replaceAll([$thinking, $call, $result]);

        // A result that fails leaves the open group and splits it.
        $failed = $result->with(meta: [...$result->meta, 'is_error' => true], streaming: false);
        $this->assertFalse($this->assertMatchesFreshProjection($projector, [$failed])->isContentOnly());

        // An empty assistant message is not shown in compact view; its first text adds a node.
        $projector->replaceAll([$thinking, $call, $result, $placeholder]);
        $visible = $placeholder->with(text: 'Visible');
        $this->assertSame(['activity:thinking', 'placeholder'], $this->assertMatchesFreshProjection($projector, [$visible])->order);

        // A member of an earlier, closed group and a node that loses its text.
        $this->assertMatchesFreshProjection($projector, [$thinking->with(text: 'Thinking, revised')]);
        $this->assertFalse($this->assertMatchesFreshProjection($projector, [$visible->with(text: '')])->isContentOnly());

        // A result before its call shows twice: as its own node and in the exchange.
        $projector->replaceAll([$result, $call]);
        $this->assertMatchesFreshProjection($projector, [$result->with(text: 'more output')]);

        // A chunk that arrives with a removal.
        $this->assertMatchesFreshProjection($projector, [$call->with(text: 'read more')], ['result']);
    }

    public function testStructuralTailsRetainHistoricalNodesAndMatchFullProjection(): void
    {
        foreach ([10, 1000] as $size) {
            $projector = self::ordinaryProjector();
            $history = [];
            for ($i = 0; $i < $size; ++$i) {
                $history[] = new TranscriptBlock('history-'.$i, TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, $i + 1, 'history');
            }
            $projector->replaceAll($history);
            $nodes = new \ReflectionProperty(TranscriptVisualProjector::class, 'nodesByKey');
            $original = $nodes->getValue($projector);
            $meta = ['tool_call_id' => 'tail', 'tool_name' => 'read'];
            $batchMeta = ['tool_call_id' => 'batch', 'tool_name' => 'bash'];
            $deltas = [
                [new TranscriptBlock('user', TranscriptBlockKindEnum::UserMessage, self::SESSION_ID, 2001, 'next turn')],
                [new TranscriptBlock('call', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 2002, 'read', $meta)],
                [new TranscriptBlock('between', TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, 2003, 'between')],
                [new TranscriptBlock('result', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, 2004, 'done', $meta)],
                [new TranscriptBlock('batch-call', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 2005, 'bash', $batchMeta),
                    new TranscriptBlock('batch-result', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, 2006, 'done', $batchMeta)],
                [new TranscriptBlock('placeholder', TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, 2007, '')],
                [new TranscriptBlock('question', TranscriptBlockKindEnum::Question, self::SESSION_ID, 2008, 'Choose')],
            ];
            foreach ($deltas as $delta) {
                $patch = $projector->applyChangeSet(TranscriptChangeSet::incremental($delta));
                $this->assertFalse($patch->isFull());
                $this->assertLessThanOrEqual(2, \count($patch->upserts));
                $current = $nodes->getValue($projector);
                foreach ($original as $key => $node) {
                    $this->assertSame($node, $current[$key], 'Retained visual nodes must not be reconstructed as history grows.');
                }
                array_push($history, ...$delta);
                $reference = self::ordinaryProjector();
                $full = $reference->replaceAll($history);
                $this->assertSame($full->order, $patch->order);
                $this->assertEquals($nodes->getValue($reference), $nodes->getValue($projector));
            }
        }
    }

    public function testMixedToolFinalizationAndResultArrivalRetainHistoricalNodes(): void
    {
        foreach ([10, 1000] as $size) {
            foreach ([false, true] as $resultFirst) {
                $projector = self::ordinaryProjector();
                $history = [];
                for ($i = 0; $i < $size; ++$i) {
                    $history[] = new TranscriptBlock('history-'.$i, TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, $i + 1, 'history');
                }
                $call = new TranscriptBlock('call', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, $size + 1, 'partial arguments', [
                    'tool_call_id' => 'mixed', 'tool_name' => 'read',
                ], true);
                $projector->replaceAll([...$history, $call]);
                $nodes = new \ReflectionProperty(TranscriptVisualProjector::class, 'nodesByKey');
                $original = $nodes->getValue($projector);
                unset($original['exchange:mixed']);
                $call = $call->with(text: 'final arguments', streaming: false);
                $result = new TranscriptBlock('result', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, $size + 2, 'running', $call->meta);

                $patch = $projector->applyChangeSet(TranscriptChangeSet::incremental($resultFirst ? [$result, $call] : [$call, $result]));
                $this->assertFalse($patch->isFull());
                $this->assertCount(1, $patch->upserts);
                $this->assertSame($call, $patch->upserts[0]->primary);
                $this->assertSame($result, $patch->upserts[0]->secondary);
                foreach ($original as $key => $node) {
                    $this->assertSame($node, $nodes->getValue($projector)[$key], 'Mixed ordinary batches must retain historical nodes.');
                }
                $reference = self::ordinaryProjector();
                $full = $reference->replaceAll([...$history, $call, $result]);
                $this->assertSame($full->order, $patch->order);
                $this->assertEquals($nodes->getValue($reference), $nodes->getValue($projector));

                $result = $result->with(text: 'finished');
                $next = new TranscriptBlock('next', TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, $size + 3, 'next');
                $patch = $projector->applyChangeSet(TranscriptChangeSet::incremental([$next, $result]));
                foreach ($original as $key => $node) {
                    $this->assertSame($node, $nodes->getValue($projector)[$key]);
                }
                $full = $reference->replaceAll([...$history, $call, $result, $next]);
                $this->assertSame($full->order, $patch->order);
                $this->assertEquals($nodes->getValue($reference), $nodes->getValue($projector));
            }
        }
    }

    public function testMixedAssistantThinkingAndToolUpdatesRetainHistoricalNodes(): void
    {
        foreach ([10, 1000] as $size) {
            foreach ([false, true] as $existingCall) {
                $history = [];
                for ($i = 0; $i < $size; ++$i) {
                    $history[] = new TranscriptBlock('history-'.$i, TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, $i + 1, 'history');
                }
                $thinking = new TranscriptBlock('thinking', TranscriptBlockKindEnum::AssistantThinking, self::SESSION_ID, $size + 1, 'thinking', streaming: true);
                $assistant = new TranscriptBlock('assistant', TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, $size + 2, 'partial', streaming: true);
                $call = new TranscriptBlock('call', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, $size + 3, 'arguments', ['tool_call_id' => 'mixed', 'tool_name' => 'read'], true);
                $projector = self::ordinaryProjector();
                $projector->replaceAll([...$history, $thinking, $assistant, ...($existingCall ? [$call] : [])]);
                $nodes = new \ReflectionProperty(TranscriptVisualProjector::class, 'nodesByKey');
                $original = $nodes->getValue($projector);
                $thinking = $thinking->with(text: 'final thinking', streaming: false);
                $assistant = $assistant->with(text: 'final text', streaming: false);
                $call = $call->with(streaming: false);
                $result = new TranscriptBlock('result', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, $size + 4, 'running', $call->meta);
                $patch = $projector->applyChangeSet(TranscriptChangeSet::incremental([$call, $result, $assistant, $thinking]));
                $this->assertFalse($patch->isFull());
                $this->assertCount(3, $patch->upserts);
                foreach ($history as $block) {
                    $this->assertSame($original[$block->id], $nodes->getValue($projector)[$block->id]);
                }
                $reference = self::ordinaryProjector();
                $full = $reference->replaceAll([...$history, $thinking, $assistant, $call, $result]);
                $this->assertSame($full->order, $patch->order);
                $this->assertEquals($nodes->getValue($reference), $nodes->getValue($projector));
            }
        }
    }

    public function testMixedAssistantUpdatesRespectCanonicalPlaceholderNeighbors(): void
    {
        foreach ([['', '', true], ['', 'revealed', true], ['visible', '', true], ['', 'visible', false], ['visible', '', false]] as [$before, $after, $existingQuestion]) {
            $assistant = new TranscriptBlock('assistant', TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, 1, $before, streaming: true);
            $question = new TranscriptBlock('question', TranscriptBlockKindEnum::Question, self::SESSION_ID, 2, 'Choose');
            $next = new TranscriptBlock('next', TranscriptBlockKindEnum::AssistantThinking, self::SESSION_ID, 3, 'thinking');
            $projector = self::ordinaryProjector();
            $projector->replaceAll([$assistant, ...($existingQuestion ? [$question] : [])]);
            $nodes = new \ReflectionProperty(TranscriptVisualProjector::class, 'nodesByKey');
            $original = $nodes->getValue($projector);
            $assistant = $assistant->with(text: $after, streaming: false);
            $projector->applyChangeSet(TranscriptChangeSet::incremental([$assistant, ...($existingQuestion ? [] : [$question]), $next]));
            $reference = self::ordinaryProjector();
            $reference->replaceAll([$assistant, $question, $next]);
            $this->assertEquals($nodes->getValue($reference), $nodes->getValue($projector));
            $order = new \ReflectionProperty(TranscriptVisualProjector::class, 'nodeOrder');
            $this->assertSame($order->getValue($reference), $order->getValue($projector));
            if ('' === $before && '' === $after) {
                $this->assertSame($original['question'], $nodes->getValue($projector)['question']);
            }
        }
    }

    #[Test]
    public function testPureTailStreamEmitsContentOnlyPatchWithoutOrderSnapshot(): void
    {
        $projector = self::ordinaryProjector();

        $history = [];
        for ($i = 0; $i < 40; ++$i) {
            $history[] = new TranscriptBlock(
                id: 'hist-'.$i,
                kind: TranscriptBlockKindEnum::UserMessage,
                runId: self::SESSION_ID,
                seq: $i + 1,
                text: 'finalized history row '.$i,
            );
        }

        $streaming = new TranscriptBlock(
            id: 'stream-assistant',
            kind: TranscriptBlockKindEnum::AssistantMessage,
            runId: self::SESSION_ID,
            seq: 100,
            text: 'partial',
            streaming: true,
        );

        $bootstrap = $projector->replaceAll([...$history, $streaming]);
        $this->assertTrue($bootstrap->isFull());
        $this->assertNotNull($bootstrap->order);
        // History rows may insert turn separators; tail must remain the stream key.
        $this->assertGreaterThanOrEqual(41, \count($bootstrap->order));
        $this->assertSame('stream-assistant', $bootstrap->order[\count($bootstrap->order) - 1]);

        $streamed = $streaming->with(text: 'partial more tokens');
        $patch = $projector->applyChangeSet(TranscriptChangeSet::incremental([$streamed]));

        $this->assertFalse($patch->isFull());
        $this->assertTrue($patch->isContentOnly(), 'Pure tail stream must be content-only (non-structural)');
        $this->assertFalse($patch->orderChanged);
        $this->assertNull($patch->order, 'Content-only patch must not carry a full order snapshot');
        $this->assertCount(1, $patch->upserts);
        $this->assertSame('stream-assistant', $patch->upserts[0]->key);
        $this->assertSame([], $patch->removals);
        $this->assertSame('partial more tokens', $patch->upserts[0]->primary?->text);
        $this->assertSame(TranscriptVisualPatch::MODE_INCREMENTAL, $patch->mode);
        // Unchanged order is proven by mounted identity/render tests, not a test-only accessor.
    }

    #[Test]
    public function testExistingToolUpdatesAreBoundedAndKeepBothCanonicalSources(): void
    {
        $projector = self::ordinaryProjector();
        $call = new TranscriptBlock('call', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 1, 'arguments', [
            'tool_name' => 'read', 'tool_call_id' => 'distant', 'arguments' => ['path' => 'before.txt'],
        ], true);
        $history = [];
        for ($i = 0; $i < 1000; ++$i) {
            $history[] = new TranscriptBlock('history-'.$i, TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, $i + 2, 'retained history');
        }
        $result = new TranscriptBlock('result', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, 1002, 'progress', [
            'tool_name' => 'read', 'tool_call_id' => 'distant', 'result' => 'before result',
        ]);
        $projector->replaceAll([$call, ...$history, $result]);

        $call = $call->with(text: 'latest argument delta', meta: [...$call->meta, 'arguments' => ['path' => 'after.txt']]);
        $result = $result->with(text: 'latest progress', meta: [...$result->meta, 'result' => 'after result']);
        $patch = $projector->applyChangeSet(TranscriptChangeSet::incremental([$call, $result]));

        $this->assertTrue($patch->isContentOnly());
        $this->assertNull($patch->order, 'A stable tool update must not scan/diff the retained visual order');
        $this->assertCount(1, $patch->upserts);
        $this->assertSame('exchange:distant', $patch->upserts[0]->key);
        $this->assertSame($call, $patch->upserts[0]->primary);
        $this->assertSame($result, $patch->upserts[0]->secondary);
        $this->assertSame($call, $projector->exportBlocks()[0]);
        $this->assertSame($result, $projector->exportBlocks()[1001]);

        // A result update must not turn its exchange into a standalone card, even
        // when a simultaneous ordinary stream update expands neighboring sources.
        $stream = $history[999]->with(text: 'new assistant text');
        $result = $result->with(text: 'another progress delta');
        $patch = $projector->applyChangeSet(TranscriptChangeSet::incremental([$stream, $result]));
        $this->assertTrue($patch->isContentOnly());
        $this->assertCount(2, $patch->upserts);
        $exchange = array_values(array_filter($patch->upserts, static fn ($node): bool => 'exchange:distant' === $node->key))[0];
        $this->assertSame($call, $exchange->primary);
        $this->assertSame($result, $exchange->secondary);
    }

    #[Test]
    public function testPairingChangesKeepFullPolicyAndMatchFreshProjection(): void
    {
        $projector = self::ordinaryProjector();
        $call = new TranscriptBlock('call', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 1, 'read', [
            'tool_name' => 'read', 'tool_call_id' => 'competing',
        ]);
        $first = new TranscriptBlock('first', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, 2, 'first', [
            'tool_name' => 'read', 'tool_call_id' => 'competing',
        ]);
        $second = new TranscriptBlock('second', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, 3, 'longer second result', [
            'tool_name' => 'read', 'tool_call_id' => 'competing',
        ]);
        $duplicate = new TranscriptBlock('duplicate-call', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 4, 'read', $call->meta);
        $user = new TranscriptBlock('new-user', TranscriptBlockKindEnum::UserMessage, self::SESSION_ID, 5, 'next');
        foreach ([
            [[$call, $first], [$user, $second]],
            [[$first], [$user, $call]],
            [[$call], [$user, $duplicate]],
            [[$call, $duplicate], [$user, $first]],
        ] as [$before, $arrival]) {
            $candidate = self::ordinaryProjector();
            $candidate->replaceAll($before);
            $candidate->applyChangeSet(TranscriptChangeSet::incremental($arrival));
            $reference = self::ordinaryProjector();
            $reference->replaceAll([...$before, ...$arrival]);
            $nodes = new \ReflectionProperty(TranscriptVisualProjector::class, 'nodesByKey');
            $this->assertEquals($nodes->getValue($reference), $nodes->getValue($candidate), 'Fallback must not retain partially planned nodes.');
            $order = new \ReflectionProperty(TranscriptVisualProjector::class, 'nodeOrder');
            $this->assertSame($order->getValue($reference), $order->getValue($candidate));
        }
        $projector->replaceAll([$call, $first, $second]);
        $first = $first->with(meta: [...$first->meta, 'is_error' => true]);
        $patch = $projector->applyChangeSet(TranscriptChangeSet::incremental([$first]));
        $this->assertFalse($patch->isContentOnly(), 'Competing result scores can change pairing');
        $this->assertSame($first, $patch->upserts[0]->secondary);

        $changedCall = $call->with(meta: [...$call->meta, 'tool_name' => 'ask_human']);
        $patch = $projector->applyChangeSet(TranscriptChangeSet::incremental([$changedCall]));
        $this->assertFalse($patch->isContentOnly(), 'Suppression and tool identity changes remain structural');
        $fresh = self::ordinaryProjector()->replaceAll($projector->exportBlocks());
        $snapshot = new \ReflectionProperty($projector, 'nodesByKey')->getValue($projector);
        $this->assertEquals($fresh->nodes, array_values($snapshot));

        // Full replacement remains the explicit history/reorder path; an ordinary
        // later result uses the bounded structural tail path.
        $reordered = $projector->replaceAll([$second, $call, $first]);
        $this->assertTrue($reordered->isFull());
        $projector->replaceAll([$call]);
        $late = $projector->applyChangeSet(TranscriptChangeSet::incremental([$second]));
        $this->assertFalse($late->isContentOnly());
        $this->assertSame($second, $late->upserts[0]->secondary);
        $removed = $projector->applyChangeSet(TranscriptChangeSet::incremental([], ['second']));
        $this->assertFalse($removed->isContentOnly());
        $this->assertNull($removed->upserts[0]->secondary);
    }

    /**
     * Applies a fast-path chunk: the patch carries the changed nodes of a fresh
     * projection, and every node and member whose sources did not change is the
     * same instance as before. A full reprojection would rebuild all of them.
     *
     * @param list<TranscriptBlock> $chunk
     * @param list<string>          $changedKeys
     */
    private function assertContentChunkMatchesFreshProjection(TranscriptVisualProjector $projector, array $chunk, array $changedKeys): void
    {
        $nodes = new \ReflectionProperty(TranscriptVisualProjector::class, 'nodesByKey');
        $before = $nodes->getValue($projector);
        $patch = $this->assertMatchesFreshProjection($projector, $chunk);
        $after = $nodes->getValue($projector);

        $this->assertTrue($patch->isContentOnly());
        $this->assertSame($changedKeys, array_map(static fn (TranscriptVisualNode $node): string => $node->key, $patch->upserts));
        foreach ($patch->upserts as $node) {
            $this->assertSame($after[$node->key], $node);
        }
        foreach ($after as $key => $node) {
            $old = $before[$key];
            if ($old->sameSources($node)) {
                $this->assertSame($old, $node, 'An unchanged node must not be rebuilt.');
                continue;
            }
            foreach ($node->members as $index => $member) {
                if ($old->members[$index]->sameSources($member)) {
                    $this->assertSame($old->members[$index], $member, 'An unchanged member must not be rebuilt.');
                }
            }
        }
    }

    /**
     * @param list<TranscriptBlock> $changes
     * @param list<string>          $removals
     */
    private function assertMatchesFreshProjection(TranscriptVisualProjector $projector, array $changes, array $removals = []): TranscriptVisualPatch
    {
        $nodes = new \ReflectionProperty(TranscriptVisualProjector::class, 'nodesByKey');
        $order = new \ReflectionProperty(TranscriptVisualProjector::class, 'nodeOrder');
        $before = $nodes->getValue($projector);
        $patch = $projector->applyChangeSet(TranscriptChangeSet::incremental($changes, $removals));

        $reference = new TranscriptVisualProjector(displayState: new TranscriptDisplayState(compactGroups: true));
        $reference->replaceAll($projector->exportBlocks());
        $this->assertEquals($nodes->getValue($reference), $nodes->getValue($projector));
        $this->assertSame($order->getValue($reference), $order->getValue($projector));
        $expected = array_values(array_filter($nodes->getValue($reference), static fn (TranscriptVisualNode $node): bool => !($before[$node->key] ?? null)?->sameSources($node)));
        $this->assertEquals($expected, $patch->upserts, 'The patch carries exactly the nodes a full reprojection changes.');

        return $patch;
    }

    /**
     * The projector in the ordinary transcript view: patch assertions must not
     * depend on the product's default view (compact activity).
     */
    private static function ordinaryProjector(): TranscriptVisualProjector
    {
        return new TranscriptVisualProjector(displayState: new TranscriptDisplayState(compactGroups: false));
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptChangeSet;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;

/**
 * Stateful presentation model: canonical blocks → typed visual nodes + patches.
 *
 * Owns retained block map/order, tool call/result indexes, and current visual
 * nodes/order. Ordinary tail deltas produce dependency-bounded
 * {@see TranscriptVisualPatch} values; bootstrap/resume/history-position/preview/non-tail
 * use explicit full reprojection. In compact view a streamed chunk of a shown block
 * rebuilds only its node or the open tail group; other compact deltas reproject
 * fully and diff.
 *
 * Dirty detection is object identity + presentation revision. No text hashing.
 */
final class TranscriptVisualProjector
{
    private const string WELCOME_KEY = '__welcome__';

    private readonly TranscriptBlockWidgetFactory $factory;

    /** @var array<string, TranscriptBlock> */
    private array $blocksById = [];

    /** @var list<string> */
    private array $blockOrder = [];

    /** @var array<string, int> */
    private array $blockIndex = [];

    /**
     * tool_call_id → list of ToolResult block ids (insertion order).
     *
     * @var array<string, list<string>>
     */
    private array $toolResultIdsByCallId = [];

    /** @var array<string, TranscriptVisualNode> */
    private array $nodesByKey = [];

    /** @var list<string> */
    private array $nodeOrder = [];

    /**
     * Visual key currently owned by a primary block id (non-separator).
     *
     * @var array<string, string>
     */
    private array $visualKeyByPrimaryId = [];

    public function __construct(
        TuiTranscriptConfig $displayConfig = new TuiTranscriptConfig(),
        TranscriptDisplayState $displayState = new TranscriptDisplayState(),
    ) {
        $this->factory = new TranscriptBlockWidgetFactory(
            displayConfig: $displayConfig,
            displayState: $displayState,
        );
    }

    public function factory(): TranscriptBlockWidgetFactory
    {
        return $this->factory;
    }

    /** Local stability; the mounted adapter additionally enforces prefix contiguity. */
    public function isStable(TranscriptVisualNode $node, bool $followed): bool
    {
        if (TranscriptVisualNode::KIND_GROUP === $node->kind) {
            if (!$node->closed) {
                return false;
            }
            foreach ($node->members as $member) {
                // Every member of a closed group precedes its visible boundary.
                if (!$this->isStable($member, followed: true)) {
                    return false;
                }
            }

            return true;
        }
        if (TranscriptVisualNode::KIND_WELCOME === $node->kind) {
            return false;
        }
        foreach ([$node->primary, $node->secondary] as $block) {
            if (null === $block) {
                continue;
            }
            if ($block->streaming) {
                return false;
            }
            if (\in_array($block->kind, [TranscriptBlockKindEnum::AssistantMessage, TranscriptBlockKindEnum::AssistantThinking], true)
                && !$followed
                && true !== ($block->meta[TranscriptProjectionState::MESSAGE_COMPLETED_META_KEY] ?? false)) {
                return false;
            }
            if (\in_array($block->kind, [TranscriptBlockKindEnum::Question, TranscriptBlockKindEnum::Approval], true)
                && 'pending' === ($block->meta['status'] ?? 'pending')) {
                return false;
            }
            if (TranscriptBlockKindEnum::ToolCall === $block->kind && !$this->hasTerminalResult($block)) {
                return false;
            }
            if (TranscriptBlockKindEnum::ToolResult === $block->kind && !$this->isTerminalResult($block)) {
                return false;
            }
        }

        return true;
    }

    public function presentationRevision(): int
    {
        $state = $this->factory->displayState();

        return ($state->previewableBlocksExpanded ? 1 : 0) | ($state->compactGroups ? 2 : 0);
    }

    /**
     * Full replacement: bootstrap, resume, history position, preview, non-tail/reorder.
     *
     * @param list<TranscriptBlock> $blocks
     */
    public function replaceAll(array $blocks): TranscriptVisualPatch
    {
        $this->resetCanonical($blocks);

        return $this->fullReproject();
    }

    /**
     * Ordinary projector delta. Returns a bounded incremental patch when safe;
     * otherwise an explicit full visual snapshot (defined exceptional path).
     */
    public function applyChangeSet(TranscriptChangeSet $changes): TranscriptVisualPatch
    {
        if ($changes->isFull()) {
            return $this->replaceAll($changes->blocks());
        }

        if ($changes->isEmpty()) {
            return TranscriptVisualPatch::content([]);
        }

        if ($this->factory->displayState()->compactGroups) {
            // Late results can split a group at a non-local call. Reuse the
            // exact pairing and visibility policy, then mount only changed nodes.
            $inPlaceIds = $this->findInPlaceUpdates($changes);
            $beforeKeys = $this->nodeOrder;
            $beforeNodes = $this->nodesByKey;
            $this->applyRemovalsAndUpsertsToCanonical($changes);
            if (null !== ($patch = $this->patchCompactContent($changes, $inPlaceIds))) {
                return $patch;
            }
            $patch = $this->diffToIncrementalPatch($beforeKeys, $beforeNodes, $this->fullReproject());

            return $beforeKeys === $patch->order ? TranscriptVisualPatch::content($patch->upserts) : $patch;
        }

        // Removals that are not pure tail (or leave tool-index ambiguity) full-reproject.
        foreach ($changes->removals as $id) {
            if (!$this->isKnownBlock($id)) {
                continue;
            }
            if (!$this->isTailBlockId($id) && !$this->isSafeMidRemoval($id)) {
                $this->applyRemovalsAndUpsertsToCanonical($changes);

                return $this->fullReproject();
            }
        }

        $touchedPrimaryIds = [];
        foreach ($changes->removals as $id) {
            if ($this->isKnownBlock($id)) {
                $touchedPrimaryIds[$id] = true;
            }
        }
        foreach ($changes->upserts as $block) {
            $touchedPrimaryIds[$block->id] = true;
        }

        // Eligibility needs the old sources and candidate counts. Stable streams
        // and exchanges can update without rescanning history.
        $inPlaceIds = $this->findInPlaceUpdates($changes);

        $tailEligible = [] === $changes->removals;
        $firstNew = null;
        $hasExistingUpdates = false;
        foreach ($changes->upserts as $block) {
            if (isset($this->blocksById[$block->id])) {
                $hasExistingUpdates = true;
                $tailEligible = $tailEligible && ($inPlaceIds[$block->id] ?? false);
            } else {
                $firstNew ??= $block;
            }
        }
        $previousTail = [] === $this->blockOrder ? null : $this->blocksById[$this->blockOrder[array_key_last($this->blockOrder)]];

        // Mutate canonical state first; dependency expansion uses post-mutation indexes.
        $this->applyRemovalsAndUpsertsToCanonical($changes);

        if ($tailEligible && null !== $firstNew) {
            $blocks = $changes->upserts;
            if ($hasExistingUpdates) {
                // A poll can finalize an existing call and add its result together.
                // Plan only the changed sources, in their canonical order, so the
                // exchange uses the updated call even if its upsert arrived last.
                usort($blocks, fn (TranscriptBlock $a, TranscriptBlock $b): int => $this->blockIndex[$a->id] <=> $this->blockIndex[$b->id]);
            }
            if (null !== ($patch = $this->projectTail($blocks, $previousTail, $firstNew, $inPlaceIds))) {
                return $patch;
            }
        }

        // Neighbors cover separators/placeholders; exchange sources are resolved by
        // their existing visual dependency mapping, even when separated in history.
        $expanded = $this->expandDependencyIds(array_keys($touchedPrimaryIds));

        // Structural scan decision uses originally dirty IDs only — neighbor expansion
        // must not promote a pure content update (Error/stream) into full reproject.
        return $this->reprojectAffected(
            array_keys($expanded),
            array_keys($touchedPrimaryIds),
            $inPlaceIds,
        );
    }

    /**
     * Ordered canonical blocks retained by this presentation model.
     *
     * @return list<TranscriptBlock>
     */
    public function exportBlocks(): array
    {
        $blocks = [];
        foreach ($this->blockOrder as $id) {
            $blocks[] = $this->blocksById[$id];
        }

        return $blocks;
    }

    private function hasTerminalResult(TranscriptBlock $call): bool
    {
        // Structured subagent results deliberately render separately from their
        // calls. Display pairing must not decide execution terminality.
        foreach ($this->toolResultIdsByCallId[$this->toolCallIdMeta($call) ?? ''] ?? [] as $id) {
            if ($this->isTerminalResult($this->blocksById[$id])) {
                return true;
            }
        }

        return false;
    }

    private function isTerminalResult(TranscriptBlock $block): bool
    {
        return !$block->streaming && (\array_key_exists('is_error', $block->meta)
            || true === ($block->meta['cancelled'] ?? false)
            || true === ($block->meta['timed_out'] ?? false)
            || true === ($block->meta['backgrounded'] ?? false)
            || true === ($block->meta['subagent_final'] ?? false));
    }

    /**
     * Stable stream identity and tool pairing permit content updates. The tail
     * planner also checks assistant visibility against canonical neighbors after
     * mutation; suppression changes that move an existing node retain full policy.
     *
     * @return array<string, bool>
     */
    private function findInPlaceUpdates(TranscriptChangeSet $changes): array
    {
        if ([] !== $changes->removals) {
            return [];
        }

        $eligible = [];
        foreach ($changes->upserts as $block) {
            // A result before its call remains standalone as well as paired. Its
            // dependency key identifies only the exchange, so refresh both structurally.
            if (TranscriptBlockKindEnum::ToolResult === $block->kind
                && isset($this->nodesByKey[$block->id])
                && ($this->visualKeyByPrimaryId[$block->id] ?? $block->id) !== $block->id) {
                $eligible[$block->id] = false;
                continue;
            }

            $previous = $this->blocksById[$block->id] ?? null;
            $isContentUpdate = \in_array($block->kind, [TranscriptBlockKindEnum::ToolCall, TranscriptBlockKindEnum::ToolResult, TranscriptBlockKindEnum::AssistantMessage, TranscriptBlockKindEnum::AssistantThinking], true);
            $eligible[$block->id] = $isContentUpdate
                && null !== $previous
                && $previous->kind === $block->kind
                && $previous->runId === $block->runId
                && $previous->seq === $block->seq
                && ($previous->meta['tool_call_id'] ?? null) === ($block->meta['tool_call_id'] ?? null)
                && ($previous->meta['tool_name'] ?? null) === ($block->meta['tool_name'] ?? null)
                && $this->factory->toolPresentationPolicy()->isTranscriptWidgetSuppressed($previous) === $this->factory->toolPresentationPolicy()->isTranscriptWidgetSuppressed($block)
                && $this->factory->subagentRenderer()->supports($previous) === $this->factory->subagentRenderer()->supports($block)
                && (TranscriptBlockKindEnum::ToolResult !== $block->kind
                    || \count($this->toolResultIdsByCallId[$this->toolCallIdMeta($block) ?? ''] ?? []) <= 1);
        }

        return $eligible;
    }

    /**
     * @param list<TranscriptBlock> $blocks
     */
    private function resetCanonical(array $blocks): void
    {
        $this->blocksById = [];
        $this->blockOrder = [];
        $this->blockIndex = [];
        $this->toolResultIdsByCallId = [];
        $this->visualKeyByPrimaryId = [];

        foreach ($blocks as $block) {
            $this->blockIndex[$block->id] = \count($this->blockOrder);
            $this->blockOrder[] = $block->id;
            $this->blocksById[$block->id] = $block;
            $this->indexToolSide($block);
        }
    }

    private function applyRemovalsAndUpsertsToCanonical(TranscriptChangeSet $changes): void
    {
        if ([] !== $changes->removals) {
            $indices = [];
            foreach ($changes->removals as $id) {
                $idx = $this->blockIndex[$id] ?? null;
                if (null !== $idx) {
                    $indices[] = $idx;
                    $this->unindexToolSide($this->blocksById[$id]);
                    unset($this->blocksById[$id], $this->blockIndex[$id], $this->visualKeyByPrimaryId[$id]);
                }
            }
            if ([] !== $indices) {
                rsort($indices, \SORT_NUMERIC);
                foreach ($indices as $idx) {
                    array_splice($this->blockOrder, $idx, 1);
                }
                $this->rebuildBlockIndex();
            }
        }

        foreach ($changes->upserts as $block) {
            $idx = $this->blockIndex[$block->id] ?? null;
            if (null === $idx) {
                $this->blockIndex[$block->id] = \count($this->blockOrder);
                $this->blockOrder[] = $block->id;
                $this->blocksById[$block->id] = $block;
                $this->indexToolSide($block);
                continue;
            }

            $previous = $this->blocksById[$block->id];
            if ($previous !== $block) {
                $this->unindexToolSide($previous);
                $this->blocksById[$block->id] = $block;
                $this->indexToolSide($block);
            }
        }
    }

    private function rebuildBlockIndex(): void
    {
        $this->blockIndex = [];
        foreach ($this->blockOrder as $i => $id) {
            $this->blockIndex[$id] = $i;
        }
    }

    private function indexToolSide(TranscriptBlock $block): void
    {
        if (TranscriptBlockKindEnum::ToolResult !== $block->kind) {
            return;
        }

        $callId = $this->toolCallIdMeta($block);
        if (null === $callId) {
            return;
        }

        $list = $this->toolResultIdsByCallId[$callId] ?? [];
        if (!\in_array($block->id, $list, true)) {
            $list[] = $block->id;
            $this->toolResultIdsByCallId[$callId] = $list;
        }
    }

    private function unindexToolSide(TranscriptBlock $block): void
    {
        if (TranscriptBlockKindEnum::ToolResult !== $block->kind) {
            return;
        }

        $callId = $this->toolCallIdMeta($block);
        if (null === $callId) {
            return;
        }

        $list = $this->toolResultIdsByCallId[$callId] ?? [];
        $list = array_values(array_filter($list, static fn (string $id): bool => $id !== $block->id));
        if ([] === $list) {
            unset($this->toolResultIdsByCallId[$callId]);
        } else {
            $this->toolResultIdsByCallId[$callId] = $list;
        }
    }

    private function toolCallIdMeta(TranscriptBlock $block): ?string
    {
        $callId = $block->meta['tool_call_id'] ?? null;

        return \is_string($callId) && '' !== $callId ? $callId : null;
    }

    private function isKnownBlock(string $id): bool
    {
        return isset($this->blocksById[$id]);
    }

    private function isTailBlockId(string $id): bool
    {
        if ([] === $this->blockOrder) {
            return true;
        }

        return $this->blockOrder[\count($this->blockOrder) - 1] === $id;
    }

    /**
     * Mid-list removal is only "safe" when the block is not a tool exchange participant
     * that would require re-scoring other results. Prefer full reproject otherwise.
     */
    private function isSafeMidRemoval(string $id): bool
    {
        $block = $this->blocksById[$id] ?? null;
        if (null === $block) {
            return true;
        }

        // Tool call/result mid-removal can change pairing — exceptional full path.
        return !\in_array($block->kind, [
            TranscriptBlockKindEnum::ToolCall,
            TranscriptBlockKindEnum::ToolResult,
        ], true);
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, true>
     */
    private function expandDependencyIds(array $ids): array
    {
        $expanded = [];
        foreach ($ids as $id) {
            $idx = $this->blockIndex[$id] ?? null;
            if (null === $idx) {
                continue;
            }
            $expanded[$id] = true;
            if ($idx > 0) {
                $expanded[$this->blockOrder[$idx - 1]] = true;
            }
            if ($idx + 1 < \count($this->blockOrder)) {
                $expanded[$this->blockOrder[$idx + 1]] = true;
            }
        }

        return $expanded;
    }

    /**
     * Plan ordinary appended rows, stable content updates and distant result pairing
     * without rebuilding retained nodes. Eligibility precedes visual mutation.
     * Structural patches still carry the complete O(order) key list.
     *
     * @param list<TranscriptBlock> $blocks
     * @param array<string, bool>   $inPlaceIds
     */
    private function projectTail(array $blocks, ?TranscriptBlock $previousTail, TranscriptBlock $firstNew, array $inPlaceIds): ?TranscriptVisualPatch
    {
        if (\count($this->nodeOrder) !== \count($this->nodesByKey)) {
            return null; // Duplicate visual identities require full pairing policy.
        }
        $revision = $this->presentationRevision();
        $planned = [];
        $mapping = [];
        $consumedResults = [];
        $consumedCalls = [];
        $removals = [];
        // An upsert may have filled the formerly empty tail placeholder.
        $previousTail = null === $previousTail ? null : $this->blocksById[$previousTail->id];
        if (null !== $previousTail && isset($this->nodesByKey[$previousTail->id]) && $this->factory->toolPresentationPolicy()->shouldSuppressEmptyAssistantPlaceholder($previousTail, $firstNew)) {
            $removals[] = $previousTail->id;
        }
        $visible = \count($this->nodesByKey) - (int) isset($this->nodesByKey[self::WELCOME_KEY]) - \count($removals) > 0;
        foreach ($blocks as $block) {
            $callId = $this->toolCallIdMeta($block);
            $key = TranscriptBlockKindEnum::ToolCall === $block->kind ? $this->stableToolVisualKey($block) : $block->id;
            if (TranscriptBlockKindEnum::ToolCall === $block->kind) {
                if (isset($planned[$key]) || (isset($this->nodesByKey[$key])
                    && (!($inPlaceIds[$block->id] ?? false) || $this->nodesByKey[$key]->primary?->id !== $block->id))) {
                    return null;
                }
                foreach ($this->toolResultIdsByCallId[$callId ?? ''] ?? [] as $resultId) {
                    if ($this->blockIndex[$resultId] < $this->blockIndex[$block->id]) {
                        return null; // Result-before-call and duplicate histories keep full policy.
                    }
                }
            }
            if (null !== $callId && \count($this->toolResultIdsByCallId[$callId] ?? []) > 1) {
                return null;
            }
            $nextId = $this->blockOrder[$this->blockIndex[$block->id] + 1] ?? null;
            $suppressed = $this->factory->toolPresentationPolicy()->isTranscriptWidgetSuppressed($block)
                || $this->factory->toolPresentationPolicy()->shouldSuppressEmptyAssistantPlaceholder($block, null === $nextId ? null : $this->blocksById[$nextId]);
            if (TranscriptBlockKindEnum::AssistantMessage === $block->kind && ($inPlaceIds[$block->id] ?? false)) {
                $visibleBefore = isset($this->nodesByKey[$key]) && !\in_array($key, $removals, true);
                if ($visibleBefore === $suppressed) {
                    return null; // Revealing/hiding an existing non-tail node can change order.
                }
            }
            if ($suppressed) {
                continue;
            }
            if (TranscriptBlockKindEnum::ToolResult === $block->kind) {
                $callKey = 'exchange:'.$callId;
                $callNode = $planned[$callKey] ?? $this->nodesByKey[$callKey] ?? null;
                if (null !== $callNode && TranscriptBlockKindEnum::ToolCall === $callNode->primary?->kind) {
                    $call = $callNode->primary;
                    $match = $this->factory->toolPresentationPolicy()->findCombinableToolResultForCall($call, [$callId => [$block]], [], []);
                    if (null !== $match) {
                        $planned[$callKey] = new TranscriptVisualNode($callKey, TranscriptVisualNode::KIND_TOOL_EXCHANGE, $call, $match, $revision);
                        $mapping[$block->id] = $callKey;
                        $this->factory->toolPresentationPolicy()->markToolResultConsumedForExchange($match, $consumedResults, $consumedCalls);
                    }
                }
                if ($this->factory->toolPresentationPolicy()->shouldSkipStandaloneToolResultInList($block, $consumedCalls)) {
                    continue;
                }
            }
            if ($visible && TranscriptBlockKindEnum::UserMessage === $block->kind) {
                $separator = 'sep-before:'.$block->id;
                $planned[$separator] = new TranscriptVisualNode($separator, TranscriptVisualNode::KIND_SEPARATOR, null, null, $revision);
            }
            $match = null;
            if (TranscriptBlockKindEnum::ToolCall === $block->kind) {
                $results = array_map(fn (string $id): TranscriptBlock => $this->blocksById[$id], $this->toolResultIdsByCallId[$callId ?? ''] ?? []);
                $match = $this->factory->toolPresentationPolicy()->findCombinableToolResultForCall($block, [$callId ?? '' => $results], $consumedResults, $consumedCalls);
            }
            $planned[$key] = new TranscriptVisualNode($key, null !== $match ? TranscriptVisualNode::KIND_TOOL_EXCHANGE : $this->classifyStandalone($block), $block, $match, $revision);
            $mapping[$block->id] = $key;
            if (null !== $match) {
                $mapping[$match->id] = $key;
                $this->factory->toolPresentationPolicy()->markToolResultConsumedForExchange($match, $consumedResults, $consumedCalls);
            }
            $visible = true;
        }
        if ([] === $planned && [] === $this->nodesByKey) {
            return null;
        }
        if ([] !== $planned && isset($this->nodesByKey[self::WELCOME_KEY])) {
            $removals[] = self::WELCOME_KEY;
        }
        foreach ($removals as $key) {
            unset($this->nodesByKey[$key], $this->visualKeyByPrimaryId[$key]);
        }
        if ([] !== $removals) {
            $removed = array_fill_keys($removals, true);
            $this->nodeOrder = array_values(array_filter($this->nodeOrder, static fn (string $key): bool => !isset($removed[$key])));
        }
        foreach ($planned as $key => $node) {
            if (!isset($this->nodesByKey[$key])) {
                $this->nodeOrder[] = $key;
            }
            $this->nodesByKey[$key] = $node;
        }
        foreach ($mapping as $id => $key) {
            $this->visualKeyByPrimaryId[$id] = $key;
        }

        return TranscriptVisualPatch::structural(array_values($planned), $removals, $this->nodeOrder);
    }

    /**
     * Compact streamed chunk: content updates of blocks shown as a top-level node
     * or as a member of the open tail group rebuild only that node or group.
     * Every node is planned before any is stored, so a refusal (null) leaves the
     * visual state for the full policy untouched. Grouping is kept only when each
     * rebuilt node keeps its kind and membership and holds every source of its tool
     * call, so no other node's pairing, membership or running state can change.
     *
     * @param array<string, bool> $inPlaceIds evaluated before the canonical mutation
     */
    private function patchCompactContent(TranscriptChangeSet $changes, array $inPlaceIds): ?TranscriptVisualPatch
    {
        if ([] !== $changes->removals || [] === $this->nodeOrder || \count($this->nodeOrder) !== \count($this->nodesByKey)) {
            return null;
        }
        $revision = $this->presentationRevision();
        $tail = $this->nodesByKey[$this->nodeOrder[array_key_last($this->nodeOrder)]];
        $members = TranscriptVisualNode::KIND_GROUP === $tail->kind ? $tail->members : [];
        $topLevel = [];
        $membersChanged = false;
        foreach ($changes->upserts as $block) {
            $key = $this->visualKeyByPrimaryId[$block->id] ?? null;
            if (!($inPlaceIds[$block->id] ?? false) || null === $key) {
                return null;
            }
            $holds = static fn (?TranscriptVisualNode $node): bool => null !== $node
                && ($block->id === $node->primary?->id || $block->id === $node->secondary?->id);
            $index = null;
            $existing = $this->nodesByKey[$key] ?? null;
            if (!$holds($existing)) {
                // Duplicate member keys are ambiguous; only the open tail group is searched.
                foreach ($members as $i => $member) {
                    if ($member->key === $key) {
                        if (null !== $index || !$holds($member)) {
                            return null;
                        }
                        $index = $i;
                    }
                }
                if (null === $index) {
                    return null;
                }
                $existing = $members[$index];
            }

            $primary = $this->blocksById[$existing->primary->id];
            $secondary = null === $existing->secondary ? null : $this->blocksById[$existing->secondary->id];
            if (\in_array($primary->kind, [TranscriptBlockKindEnum::ToolCall, TranscriptBlockKindEnum::ToolResult], true)
                && (TranscriptBlockKindEnum::ToolCall !== $primary->kind
                    || ($this->toolResultIdsByCallId[$this->toolCallIdMeta($primary) ?? ''] ?? []) !== (null === $secondary ? [] : [$secondary->id])
                    || (null !== $secondary && $this->blockIndex[$secondary->id] < $this->blockIndex[$primary->id]))) {
                return null; // A result outside its call's node (standalone, earlier or competing) keeps full policy.
            }
            $node = new TranscriptVisualNode($key, null === $secondary ? $this->classifyStandalone($primary) : TranscriptVisualNode::KIND_TOOL_EXCHANGE, $primary, $secondary, $revision);
            if ($node->kind !== $existing->kind || $this->isGroupMember($node) !== (null !== $index)
                || (TranscriptBlockKindEnum::AssistantMessage === $primary->kind && '' === $primary->text)) {
                return null; // Leaving or joining a group, or hiding a message, is structural.
            }
            if (null === $index) {
                $topLevel[$key] = $node;
            } else {
                $members[$index] = $node;
                $membersChanged = true;
            }
        }

        // Nodes follow the canonical order of their primary block; the tail group is last.
        uasort($topLevel, fn (TranscriptVisualNode $a, TranscriptVisualNode $b): int => $this->blockIndex[$a->primary->id] <=> $this->blockIndex[$b->primary->id]);
        if ($membersChanged) {
            $topLevel[$tail->key] = $this->activityGroup($members, $revision, $tail->closed);
        }
        $upserts = [];
        foreach ($topLevel as $key => $node) {
            if (!$this->nodesByKey[$key]->sameSources($node)) {
                $this->nodesByKey[$key] = $node;
                $upserts[] = $node;
            }
        }

        return TranscriptVisualPatch::content($upserts);
    }

    private function fullReproject(): TranscriptVisualPatch
    {
        $revision = $this->presentationRevision();
        if ([] === $this->blockOrder) {
            $welcome = $this->welcomeNode($revision);
            $this->nodesByKey = [$welcome->key => $welcome];
            $this->nodeOrder = [$welcome->key];
            $this->visualKeyByPrimaryId = [];

            return TranscriptVisualPatch::full([$welcome]);
        }

        $toolResultsByCallId = $this->buildToolResultsByCallId();
        $consumedToolResultIds = [];
        $consumedToolCallIds = [];
        $items = [];
        $hasRenderedVisibleBlock = false;
        $visualKeyByPrimaryId = [];

        $blockCount = \count($this->blockOrder);
        for ($index = 0; $index < $blockCount; ++$index) {
            $block = $this->blocksById[$this->blockOrder[$index]];
            $nextBlock = null;
            if ($index + 1 < $blockCount) {
                $nextBlock = $this->blocksById[$this->blockOrder[$index + 1]];
            }

            if ($this->factory->toolPresentationPolicy()->isTranscriptWidgetSuppressed($block)) {
                continue;
            }
            if ($this->factory->toolPresentationPolicy()->shouldSuppressEmptyAssistantPlaceholder($block, $nextBlock)) {
                continue;
            }
            if (TranscriptBlockKindEnum::ToolResult === $block->kind
                && $this->factory->toolPresentationPolicy()->shouldSkipStandaloneToolResultInList($block, $consumedToolCallIds)) {
                continue;
            }

            if ($hasRenderedVisibleBlock && TranscriptBlockKindEnum::UserMessage === $block->kind) {
                $sepKey = 'sep-before:'.$block->id;
                $items[] = new TranscriptVisualNode(
                    key: $sepKey,
                    kind: TranscriptVisualNode::KIND_SEPARATOR,
                    primary: null,
                    secondary: null,
                    presentationRevision: $revision,
                );
            }

            $matchedToolResult = null;
            if (TranscriptBlockKindEnum::ToolCall === $block->kind) {
                $matchedToolResult = $this->factory->toolPresentationPolicy()->findCombinableToolResultForCall(
                    $block,
                    $toolResultsByCallId,
                    $consumedToolResultIds,
                    $consumedToolCallIds,
                );
            }

            if (null !== $matchedToolResult) {
                $this->factory->toolPresentationPolicy()->markToolResultConsumedForExchange(
                    $matchedToolResult,
                    $consumedToolResultIds,
                    $consumedToolCallIds,
                );
                $key = $this->stableToolVisualKey($block);
                $items[] = new TranscriptVisualNode(
                    key: $key,
                    kind: TranscriptVisualNode::KIND_TOOL_EXCHANGE,
                    primary: $block,
                    secondary: $matchedToolResult,
                    presentationRevision: $revision,
                );
                $visualKeyByPrimaryId[$block->id] = $key;
                $visualKeyByPrimaryId[$matchedToolResult->id] = $key;
            } elseif (TranscriptBlockKindEnum::ToolCall === $block->kind) {
                $key = $this->stableToolVisualKey($block);
                $items[] = new TranscriptVisualNode(
                    key: $key,
                    kind: $this->classifyStandalone($block),
                    primary: $block,
                    secondary: null,
                    presentationRevision: $revision,
                );
                $visualKeyByPrimaryId[$block->id] = $key;
            } else {
                $key = $block->id;
                $items[] = new TranscriptVisualNode(
                    key: $key,
                    kind: $this->classifyStandalone($block),
                    primary: $block,
                    secondary: null,
                    presentationRevision: $revision,
                );
                $visualKeyByPrimaryId[$block->id] = $key;
            }

            $hasRenderedVisibleBlock = true;
        }

        if ($this->factory->displayState()->compactGroups) {
            $items = $this->groupActivity($items, $revision);
        }

        if ([] === $items) {
            $welcome = $this->welcomeNode($revision);
            $this->nodesByKey = [$welcome->key => $welcome];
            $this->nodeOrder = [$welcome->key];
            $this->visualKeyByPrimaryId = [];

            return TranscriptVisualPatch::full([$welcome]);
        }

        $this->nodesByKey = [];
        $this->nodeOrder = [];
        foreach ($items as $item) {
            $this->nodesByKey[$item->key] = $item;
            $this->nodeOrder[] = $item->key;
        }
        $this->visualKeyByPrimaryId = $visualKeyByPrimaryId;

        return TranscriptVisualPatch::full($items);
    }

    /**
     * @param list<TranscriptVisualNode> $items
     *
     * @return list<TranscriptVisualNode>
     */
    private function groupActivity(array $items, int $revision): array
    {
        $grouped = $members = $memberCallIds = [];
        foreach ($items as $item) {
            if (TranscriptBlockKindEnum::AssistantMessage === $item->primary?->kind && '' === $item->primary->text) {
                continue;
            }
            if ($this->isGroupMember($item)) {
                $members[] = $item;
                foreach ([$item->primary, $item->secondary] as $source) {
                    if (null !== $source && null !== $callId = $this->toolCallIdMeta($source)) {
                        $memberCallIds[$callId] = true;
                    }
                }
                continue;
            }
            if ($this->isCappedNoticeOfMember($item, $memberCallIds)) {
                $members[] = $item;
                continue;
            }
            if ([] !== $members) {
                $grouped[] = $this->activityGroup($members, $revision, closed: true);
                $members = $memberCallIds = [];
            }
            $grouped[] = $item;
        }
        if ([] !== $members) {
            $grouped[] = $this->activityGroup($members, $revision, closed: false);
        }

        return $grouped;
    }

    private function isGroupMember(TranscriptVisualNode $item): bool
    {
        $block = $item->primary;
        if (TranscriptBlockKindEnum::AssistantThinking === $block?->kind) {
            return true;
        }
        if (TranscriptBlockKindEnum::ToolCall !== $block?->kind && TranscriptBlockKindEnum::ToolResult !== $block?->kind) {
            return false;
        }
        if ($this->factory->isUngroupableTool($block)) {
            return false;
        }
        foreach ($this->toolResultIdsByCallId[$this->toolCallIdMeta($block) ?? ''] ?? [] as $id) {
            if ($this->factory->isUngroupableTool($this->blocksById[$id])) {
                return false;
            }
        }

        return true;
    }

    /**
     * A capped-output notice belongs to the grouped call whose result text it replaced:
     * it stays a group member, so it closes nothing and is never printed on its own.
     * The call of a notice outside this run (failed, detached, subagent or late) is
     * not grouped, and that notice keeps its own visible block.
     *
     * @param array<string, true> $memberCallIds tool call ids of the calls grouped in this run
     */
    private function isCappedNoticeOfMember(TranscriptVisualNode $item, array $memberCallIds): bool
    {
        $block = $item->primary;
        if (null === $block || !$this->factory->isCappedOutputNotice($block)) {
            return false;
        }

        return isset($memberCallIds[$this->toolCallIdMeta($block) ?? '']);
    }

    /** @param non-empty-list<TranscriptVisualNode> $members */
    private function activityGroup(array $members, int $revision, bool $closed): TranscriptVisualNode
    {
        $running = [];
        foreach ($members as $member) {
            // Thinking animates only during streaming. Tool stability does not
            // depend on any following node, only on execution state.
            $block = $member->primary;
            $isRunning = TranscriptBlockKindEnum::AssistantThinking === $block?->kind
                ? $block->streaming
                : !$this->isStable($member, followed: false);
            if ($isRunning) {
                $running[$member->key] = true;
            }
        }

        return new TranscriptVisualNode('activity:'.$members[0]->key, TranscriptVisualNode::KIND_GROUP, null, null, $revision, $members, $closed, $running);
    }

    /**
     * Reproject only the dependency-bounded set of primary block IDs into visual keys.
     *
     * @param list<string>        $affectedPrimaryIds     Expanded set (neighbors + dirty)
     * @param list<string>        $structuralCandidateIds Originally dirty IDs (not neighbors)
     * @param array<string, bool> $inPlaceToolIds         Existing tools with unchanged pairing
     */
    private function reprojectAffected(
        array $affectedPrimaryIds,
        array $structuralCandidateIds,
        array $inPlaceToolIds,
    ): TranscriptVisualPatch {
        // Structural decision is based on originally dirty IDs only. Neighbor expansion
        // for separators must not force O(B) reproject on pure Error/stream content updates.
        $needsStructuralScan = false;
        foreach ($structuralCandidateIds as $id) {
            $block = $this->blocksById[$id] ?? null;
            if (null === $block) {
                // Removal: separators / pairing may drop — exceptional structural path.
                $needsStructuralScan = true;
                break;
            }
            if (TranscriptBlockKindEnum::UserMessage === $block->kind
                || TranscriptBlockKindEnum::Question === $block->kind
                || (\in_array($block->kind, [TranscriptBlockKindEnum::ToolCall, TranscriptBlockKindEnum::ToolResult], true)
                    && !($inPlaceToolIds[$id] ?? false))
            ) {
                $needsStructuralScan = true;
                break;
            }
        }

        if ($needsStructuralScan) {
            // Replacements and ambiguous arrivals retain full structural policy.
            // Ordinary tails, stable exchanges and streams bypass this scan.
            $beforeKeys = $this->nodeOrder;
            $beforeNodes = $this->nodesByKey;
            $full = $this->fullReproject();

            // Convert full snapshot into an incremental patch of only changed keys
            // when relative order of survivors is preserved and only tail-ish keys moved.
            return $this->diffToIncrementalPatch($beforeKeys, $beforeNodes, $full);
        }

        // In-place content updates, including already-paired tool sources.
        // Removals are always structural (classified before this branch); a missing
        // block here is an invariant violation → explicit full reproject.
        $revision = $this->presentationRevision();
        $upserts = [];
        foreach ($affectedPrimaryIds as $id) {
            $block = $this->blocksById[$id] ?? null;
            if (null === $block) {
                return $this->fullReproject();
            }

            if ($this->factory->toolPresentationPolicy()->isTranscriptWidgetSuppressed($block)) {
                continue;
            }

            $key = $this->visualKeyByPrimaryId[$id] ?? $id;
            $existing = $this->nodesByKey[$key] ?? null;
            // Resolve both sources through the stable dependency key. A result may
            // update an exchange whose call is far outside the neighboring blocks.
            $primary = null !== $existing?->secondary
                ? $this->blocksById[$existing->primary->id]
                : $block;
            $secondary = null !== $existing?->secondary
                ? $this->blocksById[$existing->secondary->id]
                : null;
            $node = new TranscriptVisualNode(
                key: $key,
                kind: $this->classifyStandalone($primary),
                primary: $primary,
                secondary: $secondary,
                presentationRevision: $revision,
            );

            if (null !== $existing && $existing->sameSources($node)) {
                continue;
            }

            if (null === $existing) {
                // Unexpected new key on pure content path — full reproject.
                return $this->fullReproject();
            }

            $this->nodesByKey[$key] = $node;
            $this->visualKeyByPrimaryId[$id] = $key;
            $upserts[] = $node;
        }

        if ([] === $this->nodeOrder) {
            return $this->fullReproject();
        }

        // Content-only: keyed upserts only — mounted path is O(changes).
        return TranscriptVisualPatch::content($upserts);
    }

    /**
     * After an internal full reproject, emit only keys that actually changed so the
     * reconciler and tests see a bounded operation scope for ordinary structural tails
     * (tool result arrival, single append) when survivor order is stable.
     *
     * @param list<string>                        $beforeKeys
     * @param array<string, TranscriptVisualNode> $beforeNodes
     */
    private function diffToIncrementalPatch(array $beforeKeys, array $beforeNodes, TranscriptVisualPatch $full): TranscriptVisualPatch
    {
        $afterKeys = $full->order;
        $afterNodes = $this->nodesByKey;

        // Relative order of shared keys must match for incremental apply.
        $beforeSet = array_fill_keys($beforeKeys, true);
        $afterSet = array_fill_keys($afterKeys, true);
        $prevSurv = [];
        foreach ($beforeKeys as $k) {
            if (isset($afterSet[$k])) {
                $prevSurv[] = $k;
            }
        }
        $afterSurv = [];
        foreach ($afterKeys as $k) {
            if (isset($beforeSet[$k])) {
                $afterSurv[] = $k;
            }
        }
        if ($prevSurv !== $afterSurv) {
            return $full;
        }

        // Non-tail insertion → full outer resync path.
        $seenNew = false;
        foreach ($afterKeys as $k) {
            $isNew = !isset($beforeSet[$k]);
            if ($isNew) {
                $seenNew = true;
                continue;
            }
            if ($seenNew) {
                return $full;
            }
        }

        $upserts = [];
        $removals = [];
        foreach ($beforeKeys as $k) {
            if (!isset($afterSet[$k])) {
                $removals[] = $k;
            }
        }
        foreach ($afterKeys as $k) {
            $after = $afterNodes[$k];
            $before = $beforeNodes[$k] ?? null;
            if (null === $before || !$before->sameSources($after)) {
                $upserts[] = $after;
            }
        }

        return TranscriptVisualPatch::structural($upserts, $removals, $afterKeys);
    }

    /**
     * @return array<string, list<TranscriptBlock>>
     */
    private function buildToolResultsByCallId(): array
    {
        $index = [];
        foreach ($this->toolResultIdsByCallId as $callId => $ids) {
            foreach ($ids as $id) {
                if (isset($this->blocksById[$id])) {
                    $index[$callId][] = $this->blocksById[$id];
                }
            }
        }

        return $index;
    }

    private function welcomeNode(int $revision): TranscriptVisualNode
    {
        return new TranscriptVisualNode(
            key: self::WELCOME_KEY,
            kind: TranscriptVisualNode::KIND_WELCOME,
            primary: null,
            secondary: null,
            presentationRevision: $revision,
        );
    }

    private function classifyStandalone(TranscriptBlock $block): string
    {
        if ($this->factory->subagentRenderer()->supports($block)) {
            return TranscriptVisualNode::KIND_SUBAGENT;
        }

        if (TranscriptBlockKindEnum::Question === $block->kind) {
            return TranscriptVisualNode::KIND_QUESTION;
        }

        if ($this->isMarkdownVisual($block)) {
            return TranscriptVisualNode::KIND_MARKDOWN;
        }

        // Single tool cards share the mutable exchange wrapper; a standalone result
        // must not replace its mounted subtree merely because its content changed.
        if (\in_array($block->kind, [TranscriptBlockKindEnum::ToolCall, TranscriptBlockKindEnum::ToolResult], true)) {
            return TranscriptVisualNode::KIND_TOOL_EXCHANGE;
        }

        return TranscriptVisualNode::KIND_GENERIC;
    }

    /**
     * Stable presentation key for a tool call and its eventual paired exchange.
     *
     * Invariant: canonical projection writes one ToolCall block per non-empty
     * tool_call_id (`tool_call_<id>` via ToolProjectionSubscriber). Identity is
     * that id; block id is only a degenerate fallback if meta is empty.
     */
    private function stableToolVisualKey(TranscriptBlock $callBlock): string
    {
        $callId = $callBlock->meta['tool_call_id'] ?? null;
        if (\is_string($callId) && '' !== $callId) {
            return 'exchange:'.$callId;
        }

        return 'exchange:'.$callBlock->id;
    }

    private function isMarkdownVisual(TranscriptBlock $block): bool
    {
        if (\in_array($block->kind, [
            TranscriptBlockKindEnum::UserMessage,
            TranscriptBlockKindEnum::AssistantMessage,
            TranscriptBlockKindEnum::AssistantThinking,
        ], true)) {
            return true;
        }

        return TranscriptBlockKindEnum::System === $block->kind
            && 'markdown' === ($block->meta['style'] ?? null);
    }
}

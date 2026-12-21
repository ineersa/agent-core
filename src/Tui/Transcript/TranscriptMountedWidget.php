<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptChangeSet;
use Ineersa\Tui\Theme\DefaultTheme;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Style\Direction;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * Minimum keyed adapter from visual patches to Symfony ContainerWidget children.
 *
 * Presentation policy and order decisions live in {@see TranscriptVisualProjector}.
 * This class only maps stable visual keys to mounted widgets and applies patches:
 * content (in-place), structural (remove + tail append), full (clear + ordered re-add).
 *
 * Symfony owns render caching. Semantic widget {@see apply()} is data binding only.
 */
final class TranscriptMountedWidget extends ContainerWidget
{
    private readonly TranscriptVisualProjector $projector;

    /**
     * Stable visual key → mounted widget (identity + O(1) lookup).
     *
     * @var array<string, AbstractWidget>
     */
    private array $nodes = [];

    /** @var array<string, TranscriptVisualNode> */
    private array $sources = [];

    /** @var list<string> */
    private array $order = [];

    private int $finalCount = 0;

    private bool $hasFinalPart = false;

    private bool $renderedFinalNodes = false;

    public function __construct(
        private readonly DefaultTheme $theme,
        TuiTranscriptConfig $displayConfig = new TuiTranscriptConfig(),
        TranscriptDisplayState $displayState = new TranscriptDisplayState(),
    ) {
        $this->projector = new TranscriptVisualProjector(
            displayConfig: $displayConfig,
            displayState: $displayState,
        );
        $this->applyPatch($this->projector->replaceAll([]));
        // Modest vertical rhythm between distinct transcript nodes (not every wrapped line).
        $this->setStyle(new Style(direction: Direction::Vertical, gap: 1));
    }

    /**
     * Full replacement path: bootstrap, resume, history position, preview invalidation,
     * non-tail insertion/reorder.
     *
     * @param list<TranscriptBlock> $blocks
     */
    public function setBlocks(array $blocks): bool
    {
        return $this->applyPatch($this->projector->replaceAll($blocks));
    }

    /**
     * Incremental apply for ordinary projector deltas (tail stream/update/remove).
     */
    public function applyChangeSet(TranscriptChangeSet $changes): bool
    {
        if ($changes->isEmpty() && !$changes->isFull()) {
            return false;
        }

        return $this->applyPatch($this->projector->applyChangeSet($changes));
    }

    public function beforeRender(): void
    {
        // Initial binding precedes the first frame. Pending final flags alone
        // must never turn startup resource discovery into a scrollback-clearing replay.
        $this->renderedFinalNodes = $this->finalCount > 0 || $this->hasFinalPart;
    }

    public function hasCommittedNodes(): bool
    {
        return $this->renderedFinalNodes;
    }

    /** Returns whether previously committed rows changed and require immediate replay. */
    private function applyPatch(TranscriptVisualPatch $patch): bool
    {
        $touchesFinal = $patch->isFull();
        $removedFinalPart = false;
        $removedKeys = $patch->isFull() ? array_diff($this->order, $patch->order ?? []) : $patch->removals;
        foreach ($removedKeys as $key) {
            $widget = $this->nodes[$key] ?? null;
            if ($widget instanceof StreamingMarkdownTranscriptWidget && $widget->hasFinalParts()) {
                $removedFinalPart = $this->renderedFinalNodes;
            }
        }
        foreach ($patch->upserts as $node) {
            $touchesFinal = $touchesFinal || (($this->nodes[$node->key] ?? null)?->isFinal() ?? false);
        }
        foreach ($patch->removals as $key) {
            $touchesFinal = $touchesFinal || (($this->nodes[$key] ?? null)?->isFinal() ?? false);
        }
        $oldFinalCount = $this->finalCount;
        $before = $touchesFinal ? $this->renderPrefix($oldFinalCount) : null;

        $this->reconcilePatch($patch);

        if ($patch->isFull()) {
            $this->sources = [];
        }
        foreach ($patch->removals as $key) {
            unset($this->sources[$key]);
        }
        foreach ($patch->upserts as $node) {
            $this->sources[$node->key] = $node;
        }
        if (null !== $patch->order) {
            $this->order = $patch->order;
        }

        // Pure tail tokens only reconsider the first live node, never walk history.
        // Structural patches and edits to final sources explicitly recheck the prefix.
        if ($touchesFinal || null !== $patch->order) {
            $this->finalCount = 0;
        }
        while (isset($this->order[$this->finalCount])) {
            $key = $this->order[$this->finalCount];
            if (!$this->projector->isStable($this->sources[$key], followed: isset($this->order[$this->finalCount + 1]))) {
                break;
            }
            $this->nodes[$key]->finalize();
            ++$this->finalCount;
        }
        $resetThrough = null !== $patch->order ? \count($this->order) : $oldFinalCount;
        for ($i = $this->finalCount; $i < $resetThrough && isset($this->order[$i]); ++$i) {
            $this->nodes[$this->order[$i]]->finalize(false);
        }

        // A first live message may contribute its own stable prefix. Later
        // messages must not commit across an earlier pending exchange or tail.
        $this->hasFinalPart = false;
        $partsThrough = null !== $patch->order ? \count($this->order) : $this->finalCount + 1;
        for ($i = $this->finalCount; $i < $partsThrough && isset($this->order[$i]); ++$i) {
            $widget = $this->nodes[$this->order[$i]];
            if ($widget instanceof StreamingMarkdownTranscriptWidget) {
                $this->hasFinalPart = $widget->finalizeStablePart($i === $this->finalCount) || $this->hasFinalPart;
            }
        }

        // A replacement (e.g. Cancelled) can keep the committed row count equal
        // or larger, defeating the writer's shortening check. Removal must replay
        // even then; canonical completion remains a lazy edit of the same node.
        return $removedFinalPart || (null !== $before && $before !== $this->renderPrefix($oldFinalCount));
    }

    /**
     * Render only on exceptional edits to committed sources, through Symfony's renderer.
     * Comparing rows rather than DTO identity avoids replay for invisible metadata changes.
     *
     * @return list<list<string>>|null
     */
    private function renderPrefix(int $count): ?array
    {
        $context = $this->getContext();
        if (!$this->renderedFinalNodes || 0 === $count || null === $context) {
            return null;
        }
        $renderContext = new RenderContext($context->getTerminalColumns(), $context->getTerminalRows());
        $rows = [];
        foreach (\array_slice($this->order, 0, $count) as $key) {
            $rows[] = $context->renderWidget($this->nodes[$key], $renderContext);
        }

        return $rows;
    }

    private function reconcilePatch(TranscriptVisualPatch $patch): void
    {
        if ($patch->isFull()) {
            $this->reconcileFull($patch);

            return;
        }

        if ($patch->isContentOnly()) {
            $this->reconcileContentOnly($patch);

            return;
        }

        $this->reconcileStructural($patch);
    }

    /**
     * Content-only: keyed upserts in O(changes). Projector already filtered unchanged sources.
     * Missing key or incompatible mid-list replacement falls back to explicit full snapshot.
     */
    private function reconcileContentOnly(TranscriptVisualPatch $patch): void
    {
        foreach ($patch->upserts as $node) {
            $existing = $this->nodes[$node->key] ?? null;
            if (null === $existing) {
                $this->reconcileFull($this->projector->replaceAll($this->projector->exportBlocks()));

                return;
            }

            $bound = $this->bind($existing, $node);
            if ($bound !== $existing) {
                // ContainerWidget cannot splice a mid-list child replacement.
                $this->reconcileFull($this->projector->replaceAll($this->projector->exportBlocks()));

                return;
            }
        }
    }

    /**
     * Structural: projector guarantees survivor relative order and that new keys are tail appends.
     * Remove gone keys, update existing, append new. No order revalidation here.
     */
    private function reconcileStructural(TranscriptVisualPatch $patch): void
    {
        foreach ($patch->removals as $key) {
            $this->detachKey($key);
        }

        foreach ($patch->upserts as $node) {
            $existing = $this->nodes[$node->key] ?? null;
            if (null === $existing) {
                $widget = $this->createAndBind($node);
                $this->add($widget);
                $this->nodes[$node->key] = $widget;
                continue;
            }

            $bound = $this->bind($existing, $node);
            if ($bound !== $existing) {
                // Kind/shape change on an existing key cannot be spliced mid-list.
                $this->reconcileFull($this->projector->replaceAll($this->projector->exportBlocks()));

                return;
            }
        }
    }

    /**
     * Exceptional full path: clear container and re-add in supplied order.
     * Reuses keyed widget objects when kind-compatible; O(B) is correct here.
     */
    private function reconcileFull(TranscriptVisualPatch $patch): void
    {
        $order = $patch->order ?? [];
        $desired = [];
        foreach ($patch->nodes as $node) {
            $desired[$node->key] = $node;
        }

        $previous = $this->nodes;
        $next = [];
        foreach ($order as $key) {
            $node = $desired[$key] ?? null;
            if (null === $node) {
                continue;
            }
            $existing = $previous[$key] ?? null;
            $next[$key] = null === $existing
                ? $this->createAndBind($node)
                : $this->bind($existing, $node);
        }

        $this->clear();
        foreach ($order as $key) {
            if (isset($next[$key])) {
                $this->add($next[$key]);
            }
        }
        $this->nodes = $next;
    }

    private function detachKey(string $key): void
    {
        $widget = $this->nodes[$key] ?? null;
        if (null !== $widget) {
            $this->remove($widget);
        }
        unset($this->nodes[$key]);
    }

    /**
     * Update a compatible widget in place, or return a replacement for full re-add.
     */
    private function bind(AbstractWidget $widget, TranscriptVisualNode $node): AbstractWidget
    {
        if ($widget instanceof MutableTranscriptWidget) {
            if (!$widget->canBind($node)) {
                return $this->createAndBind($node);
            }
            $widget->apply($node);

            return $widget;
        }

        if ($widget instanceof WelcomeTranscriptWidget) {
            return TranscriptVisualNode::KIND_WELCOME === $node->kind
                ? $widget
                : $this->createAndBind($node);
        }

        if ($widget instanceof TurnSeparatorWidget) {
            return TranscriptVisualNode::KIND_SEPARATOR === $node->kind
                ? $widget
                : $this->createAndBind($node);
        }

        // Generic TextWidget: mutate in place so mid-list content updates keep order.
        // Theme color is already baked into factory text via ANSI escapes.
        if ($widget instanceof TextWidget && TranscriptVisualNode::KIND_GENERIC === $node->kind) {
            $fresh = $this->createWidgetFor($node);
            if ($fresh instanceof TextWidget) {
                $widget->setText($fresh->getText());
                $style = $fresh->getStyle();
                if (null !== $style) {
                    $widget->setStyle($style);
                }

                return $widget;
            }

            return $fresh;
        }

        return $this->createAndBind($node);
    }

    private function createAndBind(TranscriptVisualNode $node): AbstractWidget
    {
        $widget = $this->createWidgetFor($node);
        if ($widget instanceof MutableTranscriptWidget) {
            $widget->apply($node);
        }

        return $widget;
    }

    private function createWidgetFor(TranscriptVisualNode $node): AbstractWidget
    {
        $factory = $this->projector->factory();

        return match ($node->kind) {
            TranscriptVisualNode::KIND_WELCOME => new WelcomeTranscriptWidget($this->theme),
            TranscriptVisualNode::KIND_SEPARATOR => new TurnSeparatorWidget($this->theme),
            TranscriptVisualNode::KIND_MARKDOWN => new StreamingMarkdownTranscriptWidget($factory, $this->theme),
            TranscriptVisualNode::KIND_GROUP => new TranscriptActivityGroupWidget($factory, $this->theme),
            TranscriptVisualNode::KIND_TOOL_EXCHANGE => new ToolExchangeTranscriptWidget($factory, $this->theme),
            TranscriptVisualNode::KIND_QUESTION => new QuestionTranscriptWidget($factory, $this->theme),
            TranscriptVisualNode::KIND_SUBAGENT => new SubagentTranscriptWidget($factory, $this->theme),
            default => $factory->buildWidget(
                $node->primary ?? throw new \LogicException('Generic visual node missing primary block.'),
                $this->theme,
            ),
        };
    }
}

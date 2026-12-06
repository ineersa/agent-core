<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\Tui\Theme\TuiTheme;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\MarkdownWidget;

/**
 * Semantic mounted node for streaming/final message markdown.
 *
 * Keeps a stable outer identity and mutates the inner MarkdownWidget in place
 * across ordinary token updates. Symfony owns render caching.
 */
final class StreamingMarkdownTranscriptWidget extends ContainerWidget implements MutableTranscriptWidget
{
    private ?TranscriptVisualNode $node = null;

    private ?MarkdownWidget $markdown = null;

    private ?MarkdownWidget $committed = null;

    private int $stableEndLine = 0;

    public function __construct(
        private readonly TranscriptBlockWidgetFactory $factory,
        private readonly TuiTheme $theme,
    ) {
    }

    public function canBind(TranscriptVisualNode $node): bool
    {
        return TranscriptVisualNode::KIND_MARKDOWN === $node->kind;
    }

    public function apply(TranscriptVisualNode $node): void
    {
        if (TranscriptVisualNode::KIND_MARKDOWN !== $node->kind || null === $node->primary) {
            throw new \LogicException('StreamingMarkdownTranscriptWidget requires a markdown visual node.');
        }

        $previous = $this->node;
        // Automatic messages and hidden thinking have no direct $markdown reference.
        // They still retain their native child tree when sources and presentation
        // revision are unchanged; rebuilding here would churn history on tail tokens.
        if (null !== $previous && $previous->sameSources($node)) {
            return;
        }

        $fresh = $this->factory->buildWidget($node->primary, $this->theme);
        if (!$fresh instanceof MarkdownWidget) {
            // Hidden-thinking TextWidget path, etc. — replace inner content once.
            $this->clear();
            $this->markdown = null;
            $this->committed = null;
            $this->stableEndLine = 0;
            $this->add($fresh);
            $this->node = $node;

            return;
        }

        $assistant = \in_array($node->primary->kind, [TranscriptBlockKindEnum::AssistantMessage, TranscriptBlockKindEnum::AssistantThinking], true);
        $complete = !$node->primary->streaming && true === ($node->primary->meta[TranscriptProjectionState::MESSAGE_COMPLETED_META_KEY] ?? false);
        if ($assistant && !$complete) {
            $this->stableEndLine = max($this->stableEndLine, $this->factory->markdown()->stableEndLine($fresh->getText()));
        }
        if ($complete) {
            // Canonical completion is a lazy edit. The writer alone decides whether
            // shortening the committed region requires replaying native scrollback.
            $this->stableEndLine = 0;
            $this->committed = null;
            $this->clear();
            $this->markdown = null;
        }
        if ($this->stableEndLine > 0) {
            $lines = explode("\n", $fresh->getText());
            $prefix = implode("\n", \array_slice($lines, 0, $this->stableEndLine));
            $tail = implode("\n", \array_slice($lines, $this->stableEndLine));
            if (null === $this->committed) {
                $this->committed = $this->factory->markdown()->create($prefix);
                $this->markdown = $this->factory->markdown()->create($tail);
                $this->clear();
                $this->add($this->committed);
                $this->add($this->markdown);
                // Native MarkdownWidget separates top-level blocks with one row.
                $this->setStyle(new Style(gap: 1));
            } else {
                $this->committed->setText($prefix);
                $this->markdown?->setText($tail);
            }
            $this->committed->setStyle($fresh->getStyle());
            $this->markdown?->setStyle($fresh->getStyle());
            $this->node = $node;

            return;
        }

        if (null !== $this->markdown) {
            $this->markdown->setText($fresh->getText());
            $this->markdown->setStyle($fresh->getStyle());
            $this->node = $node;

            return;
        }

        $this->clear();
        $this->markdown = $fresh;
        $this->add($fresh);
        $this->node = $node;
    }

    /** The mounted adapter owns prefix contiguity, including this sub-node prefix. */
    public function finalizeStablePart(bool $allowed): bool
    {
        $this->committed?->finalize($allowed);

        return $allowed && null !== $this->committed;
    }
}

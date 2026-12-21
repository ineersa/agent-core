<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\Tui\Theme\DefaultTheme;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\ContainerWidget;

/**
 * Semantic mounted node for streaming/final message markdown.
 *
 * Keeps a stable outer identity with append-only committed MarkdownWidget chunks
 * and one mutable live tail. Completion replaces them with canonical whole-document
 * markdown; Symfony owns render caching and lazy committed-row edits. The role glyph
 * is shown by the whole-message widget and, once chunks are frozen, by the first
 * chunk only; later chunks and the live tail keep its indent.
 */
final class StreamingMarkdownTranscriptWidget extends ContainerWidget implements MutableTranscriptWidget
{
    private ?TranscriptVisualNode $node = null;

    private ?GutterMarkdownWidget $markdown = null;

    /** @var list<GutterMarkdownWidget> */
    private array $committed = [];

    private int $stableEndLine = 0;

    public function __construct(
        private readonly TranscriptBlockWidgetFactory $factory,
        private readonly DefaultTheme $theme,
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
        if (!$fresh instanceof GutterMarkdownWidget) {
            // Hidden-thinking TextWidget path, etc. — replace inner content once.
            $this->clear();
            $this->markdown = null;
            $this->committed = [];
            $this->stableEndLine = 0;
            $this->add($fresh);
            $this->node = $node;

            return;
        }

        $assistant = \in_array($node->primary->kind, [TranscriptBlockKindEnum::AssistantMessage, TranscriptBlockKindEnum::AssistantThinking], true);
        $complete = !$node->primary->streaming && true === ($node->primary->meta[TranscriptProjectionState::MESSAGE_COMPLETED_META_KEY] ?? false);
        $previousEndLine = $this->stableEndLine;
        if ($assistant && !$complete) {
            // Decorations are not markdown source: the streaming indicator after
            // a blank line must not make a growing list look like a closed block.
            // Frozen chunks contain complete blocks; parse only the remaining tail
            // and translate its relative end line back into the message source.
            $rawTail = implode("\n", \array_slice(explode("\n", $node->primary->text), $this->stableEndLine));
            $this->stableEndLine += $this->factory->markdown()->stableEndLine($rawTail);
        }
        if ($complete) {
            // Canonical completion is a lazy edit. The writer alone decides whether
            // shortening the committed region requires replaying native scrollback.
            $this->stableEndLine = 0;
            $this->committed = [];
            $this->clear();
            $this->markdown = null;
        }
        if ($this->stableEndLine > 0) {
            $lines = explode("\n", $fresh->getText());
            $tail = implode("\n", \array_slice($lines, $this->stableEndLine));
            $style = $fresh->getStyle() ?? new Style();
            $padding = $style->getPadding();
            // Native MarkdownWidget separates blocks with a styled blank row.
            // Chunk-owned bottom padding uses the same chrome styling path;
            // an unstyled container gap would differ at canonical completion.
            $chunkStyle = $style->withPadding([$padding->top, $padding->right, $padding->bottom + 1, $padding->left]);
            if ($this->stableEndLine > $previousEndLine) {
                // Freeze each newly stable slice. Later reference definitions must
                // not shrink rows that have already reached native scrollback.
                $text = implode("\n", \array_slice($lines, $previousEndLine, $this->stableEndLine - $previousEndLine));
                // The glyph belongs to the message's first row, so only the chunk
                // holding its first source line shows it.
                $chunk = $this->factory->markdown()->create($text, 0 === $previousEndLine ? $fresh->getFirstLinePrefix() : '', $fresh->getIndent());
                $chunk->setStyle($chunkStyle);
                if (null !== $this->markdown) {
                    $this->remove($this->markdown);
                    // From here on the live widget shows only the tail, which never carries the glyph.
                    $this->markdown->setFirstLinePrefix('');
                } else {
                    $this->markdown = $this->factory->markdown()->create($tail, '', $fresh->getIndent());
                }
                $this->committed[] = $chunk;
                $this->add($chunk);
                $this->add($this->markdown);
            }
            $this->markdown?->setText($tail);
            $this->markdown?->setStyle($fresh->getStyle());
            if (!$node->primary->streaming) {
                // Text completion can first supply the commentary phase before
                // message completion. Adopt its style after streaming stops,
                // without forcing replay or changing frozen chunk source.
                foreach ($this->committed as $chunk) {
                    $chunk->setStyle($chunkStyle);
                }
            }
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
        foreach ($this->committed as $chunk) {
            $chunk->finalize($allowed);
        }

        return $allowed && [] !== $this->committed;
    }

    public function hasFinalParts(): bool
    {
        return ($this->committed[0] ?? null)?->isFinal() ?? false;
    }
}

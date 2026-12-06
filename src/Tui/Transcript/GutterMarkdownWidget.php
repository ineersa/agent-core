<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use League\CommonMark\Parser\MarkdownParser;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\MarkdownWidget;
use Tempest\Highlight\Highlighter;

/**
 * Markdown beside a gutter that holds the message role glyph on its first row.
 *
 * The glyph is presentation, not markdown source: joined to the source, it turns a
 * leading heading, list, fence or quote into literal paragraph text. The markdown
 * renders $indent columns narrower, the glyph fills that gutter on the first row and
 * blank space fills it on every other row, so wrapped and following rows start under
 * the text rather than under the glyph.
 */
final class GutterMarkdownWidget extends MarkdownWidget
{
    public function __construct(
        string $text,
        MarkdownParser $parser,
        Highlighter $highlighter,
        private string $firstLinePrefix,
        private readonly int $indent,
    ) {
        parent::__construct($text, $parser, $highlighter);
    }

    public function getFirstLinePrefix(): string
    {
        return $this->firstLinePrefix;
    }

    public function getIndent(): int
    {
        return $this->indent;
    }

    /**
     * An empty prefix leaves only the indent: the glyph of a streamed message belongs
     * to its first frozen chunk, never to the live tail that replaces the rest.
     */
    public function setFirstLinePrefix(string $prefix): void
    {
        if ($this->firstLinePrefix !== $prefix) {
            $this->firstLinePrefix = $prefix;
            $this->invalidate();
        }
    }

    /**
     * @return string[]
     */
    public function render(RenderContext $context): array
    {
        // A gutter needs its own columns plus one for text.
        if ($context->getColumns() <= $this->indent) {
            return parent::render($context);
        }

        $lines = parent::render($context->withColumns($context->getColumns() - $this->indent));
        if ([] === $lines) {
            // Markdown without text renders nothing; a glyph without text is still its row.
            return '' === $this->firstLinePrefix ? [] : [rtrim($this->firstLinePrefix)];
        }
        $continuation = str_repeat(' ', $this->indent);

        // The first row shows the glyph, or blank gutter space once it has moved to a frozen chunk.
        $gutter = '' === $this->firstLinePrefix ? $continuation : $this->firstLinePrefix;
        foreach ($lines as $index => $line) {
            $lines[$index] = (0 === $index ? $gutter : $continuation).$line;
        }

        return $lines;
    }
}

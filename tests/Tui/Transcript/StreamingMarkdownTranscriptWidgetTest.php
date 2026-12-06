<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Transcript;

use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Transcript\MarkdownRenderSupport;
use Ineersa\Tui\Transcript\StreamingMarkdownTranscriptWidget;
use Ineersa\Tui\Transcript\TranscriptBlockWidgetFactory;
use Ineersa\Tui\Transcript\TranscriptGlyphs;
use Ineersa\Tui\Transcript\TranscriptVisualNode;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentPreParsedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

final class StreamingMarkdownTranscriptWidgetTest extends TestCase
{
    public function testBoundaryParserOnlyReceivesTheUnstableRawTail(): void
    {
        $support = new MarkdownRenderSupport();
        // Observe the existing CommonMark parser without adding a production test API.
        $environment = (new \ReflectionProperty(MarkdownRenderSupport::class, 'environment'))->getValue($support);
        $this->assertInstanceOf(Environment::class, $environment);
        $parsed = [];
        $environment->addEventListener(DocumentPreParsedEvent::class, static function (DocumentPreParsedEvent $event) use (&$parsed): void {
            $parsed[] = $event->getMarkdown()->getContent();
        });
        $widget = new StreamingMarkdownTranscriptWidget(new TranscriptBlockWidgetFactory(markdown: $support), new DefaultTheme(new ThemePalette('test', [])));
        $source = "Frozen paragraph\n\nTail\n";
        foreach ([$source, "Frozen paragraph\n\nTail extended\n\nNext\n", "Frozen paragraph\n\nTail extended\n\nNext token\n"] as $text) {
            $block = new TranscriptBlock('live', TranscriptBlockKindEnum::AssistantMessage, 'run', 1, $text, streaming: true);
            $widget->apply(new TranscriptVisualNode('live', TranscriptVisualNode::KIND_MARKDOWN, $block, null, 0));
        }
        $this->assertSame([$source, "\nTail extended\n\nNext\n", "\nNext token\n"], $parsed);
    }

    #[DataProvider('progressiveDocuments')]
    public function testCommittedRowsMatchCanonicalBytes(TranscriptBlockKindEnum $kind, string $phase, int $width, array $parts, bool $tokenwise): void
    {
        $widget = new StreamingMarkdownTranscriptWidget(new TranscriptBlockWidgetFactory(), new DefaultTheme(new ThemePalette('test', [])));
        $tui = new Tui(terminal: new VirtualTerminal(columns: $width, rows: 24));
        $tui->add($widget);
        // The first part opens the document: the chunk that shows the glyph may be a leading block.
        $source = array_shift($parts);
        $updates = [];
        foreach ($parts as $part) {
            $source .= "\n\n".$part;
            $updates[] = $source;
        }
        if ($tokenwise) {
            $updates = array_map(static fn (int $length): string => substr($source, 0, $length), range(1, \strlen($source)));
        }
        foreach ($updates as $source) {
            $block = new TranscriptBlock('live', $kind, 'run', 1, $source, ['phase' => $phase], streaming: true);
            $widget->apply(new TranscriptVisualNode('live', TranscriptVisualNode::KIND_MARKDOWN, $block, null, 0));
            $widget->finalizeStablePart(true);
            $tui->requestRender();
            $tui->processRender();
        }
        $context = $widget->getContext();
        $this->assertNotNull($context);
        $renderContext = new RenderContext($width, 24);
        $committed = [];
        foreach (\array_slice(array_values($widget->all()), 0, -1) as $chunk) {
            array_push($committed, ...$context->renderWidget($chunk, $renderContext));
        }
        $widget->apply(new TranscriptVisualNode('live', TranscriptVisualNode::KIND_MARKDOWN, $block->with(streaming: false, meta: ['phase' => $phase, TranscriptProjectionState::MESSAGE_COMPLETED_META_KEY => true]), null, 0));
        $canonical = $context->renderWidget($widget, $renderContext);
        $this->assertCount(\count($canonical) - 1, $committed, 'Only the final one-line Tail paragraph remains live.');
        $this->assertSame($committed, \array_slice($canonical, 0, \count($committed)));
    }

    public function testStreamedMessageShowsItsGlyphOnceBesideALeadingBlock(): void
    {
        $tui = new Tui(terminal: new VirtualTerminal(columns: 40, rows: 24));
        $widget = new StreamingMarkdownTranscriptWidget(new TranscriptBlockWidgetFactory(), new DefaultTheme(new ThemePalette('test', [])));
        $tui->add($widget);
        $glyph = trim(TranscriptGlyphs::GLYPH_ASSISTANT_MESSAGE);
        $padding = '  ';
        $source = "## Overview\n\nA paragraph that follows the heading and is long enough to wrap at this width.\n\n- First item\n- Second item\n";
        foreach (range(1, \strlen($source)) as $length) {
            $block = new TranscriptBlock('live', TranscriptBlockKindEnum::AssistantMessage, 'run', 1, substr($source, 0, $length), streaming: true);
            $widget->apply(new TranscriptVisualNode('live', TranscriptVisualNode::KIND_MARKDOWN, $block, null, 0));
            $widget->finalizeStablePart(true);
            $tui->requestRender();
            $tui->processRender();
            $context = $widget->getContext();
            $this->assertNotNull($context);

            $rows = array_map(static fn (string $row): string => rtrim(AnsiUtils::stripAnsiCodes($row)), $context->renderWidget($widget, new RenderContext(40, 24)));
            $rows = array_values(array_filter($rows, static fn (string $row): bool => '' !== $row));

            $this->assertStringStartsWith($padding.$glyph.' ', $rows[0], 'The glyph leads the first row, whatever has been frozen so far.');
            if (str_contains(substr($source, 0, $length), '## ')) {
                // Before the space arrives, the streaming suffix makes "##..." a paragraph, as it always has.
                $this->assertStringNotContainsString('##', $rows[0], 'The heading is parsed as Markdown, never shown literally.');
            }
            $this->assertSame(1, substr_count(implode("\n", $rows), $glyph), 'The glyph is shown exactly once per frame.');
            foreach (\array_slice($rows, 1) as $row) {
                $this->assertStringStartsWith($padding.$padding, $row, 'Every later row starts under the text.');
            }
        }

        $widget->apply(new TranscriptVisualNode('live', TranscriptVisualNode::KIND_MARKDOWN, $block->with(streaming: false, meta: [TranscriptProjectionState::MESSAGE_COMPLETED_META_KEY => true]), null, 0));
        $context = $widget->getContext();
        $this->assertNotNull($context);
        $canonical = implode("\n", $context->renderWidget($widget, new RenderContext(40, 24)));

        $this->assertSame(1, substr_count(AnsiUtils::stripAnsiCodes($canonical), $glyph), 'Canonical completion keeps the glyph beside the heading.');
    }

    public static function progressiveDocuments(): iterable
    {
        $lead = 'An introductory paragraph long enough to wrap at narrow widths but not wide ones.';
        $original = [$lead, "```text\nA code line that also wraps at the narrower terminal width.\n```", 'A following paragraph whose words wrap at the narrower terminal width too.', "Tail\n"];
        foreach ([40, 120] as $width) {
            yield 'thinking '.$width => [TranscriptBlockKindEnum::AssistantThinking, '', $width, $original, false];
            yield 'commentary '.$width => [TranscriptBlockKindEnum::AssistantMessage, 'commentary', $width, $original, false];
            yield 'plain '.$width => [TranscriptBlockKindEnum::AssistantMessage, '', $width, $original, false];
        }
        $blocks = [
            'paragraph' => 'A paragraph with some **emphasis**.',
            'heading' => '## A heading',
            'ordered list' => "1. First ordered item\n1. Second ordered item",
            'bullet list' => "- First bullet\n- Second bullet",
            'fenced code' => "```text\nA code line\n```",
            'table' => "| A | B |\n| --- | --- |\n| x | y |",
            'thematic break' => '***',
            'block quote' => "> Quoted paragraph\n> continued",
        ];
        foreach ([TranscriptBlockKindEnum::AssistantThinking, TranscriptBlockKindEnum::AssistantMessage] as $kind) {
            foreach ($blocks as $leftName => $left) {
                foreach ($blocks as $rightName => $right) {
                    yield $kind->value.' '.$leftName.' -> '.$rightName => [$kind, '', 80, [$lead, $left, $right, "Tail\n"], true];
                }
            }
            yield $kind->value.' tight code list' => [$kind, '', 80, [$lead, "1.     alpha()\n2.     beta()\n3.     gamma()", "Tail\n"], true];
            yield $kind->value.' loose repeated-number list' => [$kind, '', 80, [$lead, "1. First\n\n1. Second\n\n1. Third", "Tail\n"], true];
            yield $kind->value.' setext heading' => [$kind, '', 80, [$lead, "Heading text\n---", "Tail\n"], true];
        }
        // A leading block streams into the chunk that shows the glyph.
        $leading = [
            'heading' => '## An introductory heading that is long enough to wrap at narrow widths',
            'bullet list' => "- An introductory bullet that is long enough to wrap\n- A second introductory bullet that wraps too",
            'fenced code' => "```text\nAn introductory code line that is long enough to wrap at narrow widths.\n```",
            'block quote' => '> An introductory quotation that is long enough to wrap at narrow widths',
        ];
        foreach ([TranscriptBlockKindEnum::AssistantThinking, TranscriptBlockKindEnum::AssistantMessage] as $kind) {
            foreach ($leading as $leadingName => $first) {
                yield $kind->value.' leading '.$leadingName => [$kind, '', 40, [$first, 'A following paragraph whose words wrap at the narrower terminal width too.', "Tail\n"], true];
            }
        }
    }
}

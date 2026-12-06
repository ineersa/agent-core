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
use Ineersa\Tui\Transcript\TranscriptVisualNode;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentPreParsedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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
        $source = 'An introductory paragraph long enough to wrap at narrow widths but not wide ones.';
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

    public static function progressiveDocuments(): iterable
    {
        $original = ["```text\nA code line that also wraps at the narrower terminal width.\n```", 'A following paragraph whose words wrap at the narrower terminal width too.', "Tail\n"];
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
                    yield $kind->value.' '.$leftName.' -> '.$rightName => [$kind, '', 80, [$left, $right, "Tail\n"], true];
                }
            }
            yield $kind->value.' tight code list' => [$kind, '', 80, ["1.     alpha()\n2.     beta()\n3.     gamma()", "Tail\n"], true];
            yield $kind->value.' loose repeated-number list' => [$kind, '', 80, ["1. First\n\n1. Second\n\n1. Third", "Tail\n"], true];
            yield $kind->value.' setext heading' => [$kind, '', 80, ["Heading text\n---", "Tail\n"], true];
        }
    }
}

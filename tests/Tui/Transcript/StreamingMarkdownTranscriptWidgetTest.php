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
use PHPUnit\Framework\Attributes\TestWith;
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
        $source = "Frozen paragraph\n\nTail";
        foreach ([$source, $source." extended\n\nNext", $source." extended\n\nNext token"] as $text) {
            $block = new TranscriptBlock('live', TranscriptBlockKindEnum::AssistantMessage, 'run', 1, $text, streaming: true);
            $widget->apply(new TranscriptVisualNode('live', TranscriptVisualNode::KIND_MARKDOWN, $block, null, 0));
        }
        $this->assertSame([$source, "\nTail extended\n\nNext", "\nNext token"], $parsed);
    }

    #[TestWith([TranscriptBlockKindEnum::AssistantThinking, '', 40])]
    #[TestWith([TranscriptBlockKindEnum::AssistantThinking, '', 120])]
    #[TestWith([TranscriptBlockKindEnum::AssistantMessage, 'commentary', 40])]
    #[TestWith([TranscriptBlockKindEnum::AssistantMessage, 'commentary', 120])]
    #[TestWith([TranscriptBlockKindEnum::AssistantMessage, '', 40])]
    #[TestWith([TranscriptBlockKindEnum::AssistantMessage, '', 120])]
    public function testCommittedRowsMatchCanonicalBytes(TranscriptBlockKindEnum $kind, string $phase, int $width): void
    {
        $widget = new StreamingMarkdownTranscriptWidget(new TranscriptBlockWidgetFactory(), new DefaultTheme(new ThemePalette('test', [])));
        $tui = new Tui(terminal: new VirtualTerminal(columns: $width, rows: 24));
        $tui->add($widget);
        $source = 'An introductory paragraph long enough to wrap at narrow widths but not wide ones.';
        $parts = ["```text\nA code line that also wraps at the narrower terminal width.\n```", 'A following paragraph whose words wrap at the narrower terminal width too.', 'Tail'];
        foreach ($parts as $part) {
            $source .= "\n\n".$part;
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
        $this->assertSame($committed, \array_slice($canonical, 0, \count($committed)));
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Transcript;

use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Transcript\MarkdownRenderSupport;
use Ineersa\Tui\Transcript\StreamingMarkdownTranscriptWidget;
use Ineersa\Tui\Transcript\TranscriptBlockWidgetFactory;
use Ineersa\Tui\Transcript\TranscriptVisualNode;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentPreParsedEvent;
use PHPUnit\Framework\TestCase;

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
}

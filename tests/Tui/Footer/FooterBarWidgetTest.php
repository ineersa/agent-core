<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Footer;

use Ineersa\Tui\Footer\FooterBarWidget;
use Ineersa\Tui\Footer\FooterSegment;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemePalette;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Widget\ContainerWidget;

#[CoversClass(FooterBarWidget::class)]
#[CoversClass(FooterSegment::class)]
final class FooterBarWidgetTest extends TestCase
{
    public function testSingleSegment(): void
    {
        $segments = [new FooterSegment(text: '◆ test', priority: 0)];

        $widget = $this->widget($segments);

        $lines = $this->renderWidget($widget, 80);

        $this->assertCount(1, $lines);
        $this->assertStringContainsString('◆ test', $lines[0]);
    }

    public function testSegmentsOrderedByPriority(): void
    {
        $segments = [
            new FooterSegment(text: 'second', priority: 10),
            new FooterSegment(text: 'first', priority: 0),
        ];

        $widget = $this->widget($segments);

        $lines = $this->renderWidget($widget, 80);

        $this->assertCount(1, $lines);
        // priority gap 10 => "  |  " separator
        $this->assertStringContainsString('first  |  second', $lines[0]);
    }

    public function testFooterRespectsTerminalWidth(): void
    {
        $segments = [
            new FooterSegment(text: 'very long segment text that should be truncated', priority: 0),
        ];

        // Narrow terminal (40 is enough to trigger truncation test without being too small)
        $widget = $this->widget($segments);
        $lines = $this->renderWidget($widget, 40);

        $this->assertCount(1, $lines);
        $this->assertStringStartsWith('  ', $lines[0]);
        $this->assertLessThanOrEqual(40, AnsiUtils::visibleWidth($lines[0]));
    }

    public function testSegmentsWrapAcrossLinesAndEveryRowFitsWidth(): void
    {
        $segments = [
            new FooterSegment(text: 'model: test/model', priority: 100),
            new FooterSegment(text: 'tokens: 1234', priority: 101),
            new FooterSegment(text: 'elapsed: 00:01', priority: 102),
            new FooterSegment(text: 'cwd: /some/very/long/project/path', priority: 110),
            new FooterSegment(text: 'branch: some-very-long-feature-branch', priority: 111),
        ];

        $widget = $this->widget($segments);

        foreach ([30, 50, 80, 120] as $width) {
            $lines = $this->renderWidget($widget, $width);
            $this->assertGreaterThan(0, \count($lines), "width {$width} must render rows");
            foreach ($lines as $i => $line) {
                $this->assertLessThanOrEqual(
                    $width,
                    AnsiUtils::visibleWidth($line),
                    "row {$i} visible width exceeds {$width}",
                );
            }
        }
    }

    public function testRendersAtPathologicalNarrowWidthsWithoutOverflow(): void
    {
        $segments = [
            new FooterSegment(text: 'model: test/model', priority: 100),
            new FooterSegment(text: 'tokens: 1234', priority: 101),
            new FooterSegment(text: 'branch: some-very-long-feature-branch', priority: 111),
        ];

        $widget = $this->widget($segments);

        // The packing budget is max(10, columns - 2), so widths <= 11 can
        // emit 12-column lines; the outer truncation must still guarantee
        // every row fits the real column count (and the Symfony Renderer
        // must not throw RenderException on overflow).
        foreach ([4, 6, 8, 11, 12, 20] as $width) {
            $lines = $this->renderWidget($widget, $width);
            $this->assertGreaterThan(0, \count($lines), "width {$width} must render rows");
            foreach ($lines as $i => $line) {
                $this->assertLessThanOrEqual($width, AnsiUtils::visibleWidth($line), "row {$i} visible width exceeds {$width}");
            }
        }
    }

    #[Test]
    public function rendersNothingBeforeTheSessionSetsItsSegmentSource(): void
    {
        $this->assertSame([], $this->renderWidget(new FooterBarWidget($this->theme()), 80));
    }

    /**
     * @param list<FooterSegment> $segments
     */
    private function widget(array $segments): FooterBarWidget
    {
        $widget = new FooterBarWidget($this->theme());
        $widget->setSegmentSource(static fn (): array => $segments);

        return $widget;
    }

    private function theme(): DefaultTheme
    {
        // Empty palette matches the previous constructor default theme.
        return new DefaultTheme(new ThemePalette('test', []));
    }

    /** @return string[] */
    private function renderWidget(FooterBarWidget $widget, int $width): array
    {
        $root = new ContainerWidget();
        $root->add($widget);

        return (new Renderer())->renderFrame($root, $width, 40)->toArray();
    }
}

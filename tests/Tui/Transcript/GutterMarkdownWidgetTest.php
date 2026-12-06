<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Transcript;

use Ineersa\Tui\Transcript\MarkdownRenderSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\MarkdownWidget;

final class GutterMarkdownWidgetTest extends TestCase
{
    private const string GLYPH = '◇ ';

    #[DataProvider('leadingBlocks')]
    public function testLeadingBlockConstructsRenderAsBlocksBesideTheGlyph(string $markdown, array $expected): void
    {
        $widget = (new MarkdownRenderSupport())->create($markdown, self::GLYPH);

        $this->assertSame($expected, self::plainRows(self::render($widget, 30)));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function leadingBlocks(): iterable
    {
        $rule = str_repeat('─', 28);

        yield 'heading' => ["## Overview\n\nShort body text.", ['◇ Overview', '', '  Short body text.']];
        yield 'bullet list' => ['- First bullet'."\n".'- Second bullet', ['◇ • First bullet', '  • Second bullet']];
        yield 'fenced code' => ["```text\nA code line\n```", ['◇ '.$rule, '    A code line', '  '.$rule]];
        yield 'block quote' => ['> Quoted line', ['◇ │ Quoted line']];
    }

    public function testWrappedRowsAlignUnderTheText(): void
    {
        $widget = (new MarkdownRenderSupport())->create('An introductory paragraph long enough to wrap at narrow widths but not wide ones.', self::GLYPH);

        $this->assertSame(['◇ An introductory', '  paragraph long enough', '  to wrap at narrow', '  widths but not wide', '  ones.'], self::plainRows(self::render($widget, 24)));
    }

    public function testRowsAreThePlainMarkdownRowsBehindTheGutter(): void
    {
        $markdown = "## Overview\n\nBody with **bold** and `code`.\n\n- item one\n- item two";
        $plain = self::render(new MarkdownWidget($markdown), 38);

        $gutter = self::render((new MarkdownRenderSupport())->create($markdown, self::GLYPH), 40);

        $this->assertCount(\count($plain), $gutter);
        foreach ($plain as $index => $row) {
            $this->assertSame((0 === $index ? self::GLYPH : '  ').$row, $gutter[$index]);
        }
    }

    public function testWithoutAPrefixItRendersPlainMarkdown(): void
    {
        $markdown = "## Overview\n\nBody with **bold** and `code`.";

        $this->assertSame(self::render(new MarkdownWidget($markdown), 40), self::render((new MarkdownRenderSupport())->create($markdown), 40));
    }

    public function testWithoutRoomForTheGutterItRendersPlainMarkdown(): void
    {
        $markdown = 'A line longer than the gutter';

        $this->assertSame(self::render(new MarkdownWidget($markdown), 2), self::render((new MarkdownRenderSupport())->create($markdown, self::GLYPH), 2));
    }

    public function testGlyphWithoutTextIsStillARowAndATextlessTailIsNone(): void
    {
        $widget = (new MarkdownRenderSupport())->create('', self::GLYPH);

        $this->assertSame(['◇'], self::plainRows(self::render($widget, 30)));

        $widget->setFirstLinePrefix('');

        $this->assertSame([], self::render($widget, 30));
    }

    public function testClearingThePrefixKeepsTheIndent(): void
    {
        $widget = (new MarkdownRenderSupport())->create('Tail text', self::GLYPH);
        self::render($widget, 30);

        $widget->setFirstLinePrefix('');

        $this->assertSame(['  Tail text'], self::plainRows(self::render($widget, 30)));
    }

    /** @return list<string> */
    private static function render(MarkdownWidget $widget, int $columns): array
    {
        $tui = new Tui(terminal: new VirtualTerminal(columns: $columns, rows: 24));
        $tui->add($widget);
        $context = $widget->getContext();
        self::assertNotNull($context);

        return $context->renderWidget($widget, new RenderContext($columns, 24));
    }

    /**
     * @param list<string> $rows
     *
     * @return list<string>
     */
    private static function plainRows(array $rows): array
    {
        return array_map(static fn (string $row): string => rtrim(AnsiUtils::stripAnsiCodes($row)), $rows);
    }
}

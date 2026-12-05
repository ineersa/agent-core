<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Ineersa\Tui\Completion\CompletionState;
use Ineersa\Tui\Completion\CompletionSuggestion;
use Ineersa\Tui\Listener\CompletionMenu;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\SelectListWidget;

#[CoversClass(CompletionMenu::class)]
final class CompletionMenuTest extends TestCase
{
    public function testNavigationRebuildUsesCurrentWidthAndKeepsPathTails(): void
    {
        foreach (['', str_repeat('detail ', 60)] as $description) {
            $harness = new VirtualTuiHarness(columns: 200, rows: 100);
            $state = new CompletionState();
            $state->open(array_map(static fn (int $id): CompletionSuggestion => new CompletionSuggestion(
                display: str_repeat('shared.directory.', 30).'leaf-'.$id,
                insertText: 'full-path-'.$id,
                description: $description,
                replacementStart: 0,
                replacementLength: 0,
                truncateFromStart: true,
            ), range(1, 12)));
            $menu = new CompletionMenu($harness->screen()->theme());
            $menu->open($harness->screen(), $state, $harness->terminal());
            $list = new \ReflectionProperty($menu, 'listWidget')->getValue($menu);
            $this->assertInstanceOf(SelectListWidget::class, $list);
            foreach ([80, 40] as $columns) {
                $harness->terminal()->simulateResize($columns, 100);
                $menu->handleNavigationInput("\x1b[B");
                $rows = $list->render(new RenderContext($columns, 1000));
                $this->assertCount(11, $rows);
                $this->assertStringContainsString('leaf-1', $rows[0]);
                $this->assertStringContainsString('leaf-2', $rows[1]);
            }
            $this->assertSame('full-path-3', $state->acceptSelected($menu->selectedValue())?->insertText);
            $menu->close($harness->screen());
        }
    }

    public function testLongMultilineSuggestionsHaveOneRowAndKeepHighlightedSelection(): void
    {
        foreach ([40, 80, 200] as $columns) {
            $harness = new VirtualTuiHarness(columns: $columns, rows: 100);
            $state = new CompletionState();
            $state->open(array_map(static fn (int $id): CompletionSuggestion => new CompletionSuggestion(
                display: '#'.$id.' — '.str_repeat("界 title\nsecond line\t", 50),
                insertText: $id.' ',
                description: 'Session '.$id,
                replacementStart: 8,
                replacementLength: 0,
            ), range(100, 111)));
            $menu = new CompletionMenu($harness->screen()->theme());
            $menu->open($harness->screen(), $state, $harness->terminal());
            $list = new \ReflectionProperty($menu, 'listWidget')->getValue($menu);
            $this->assertInstanceOf(SelectListWidget::class, $list);
            $rows = $list->render(new RenderContext($columns, 1000));
            $this->assertCount(11, $rows);
            $this->assertStringContainsString('#100', $rows[0]);
            $this->assertStringContainsString("\x1b[", $rows[0], 'Selected label retains themed highlighting.');
            $menu->handleNavigationInput("\x1b[B");
            $rows = $list->render(new RenderContext($columns, 1000));
            $this->assertCount(11, $rows);
            $this->assertSame('1', $menu->selectedValue());
            $this->assertStringContainsString('#101', $rows[1]);
            $this->assertStringContainsString('→', $rows[1]);
            $this->assertSame('101 ', $state->acceptSelected($menu->selectedValue())?->insertText);
            $menu->close($harness->screen());
        }
    }
}

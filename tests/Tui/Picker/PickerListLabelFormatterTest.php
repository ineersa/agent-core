<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Picker;

use Ineersa\Tui\Picker\PickerListLabelFormatter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\SelectListWidget;

#[CoversClass(PickerListLabelFormatter::class)]
final class PickerListLabelFormatterTest extends TestCase
{
    public function testFormattingKeepsUncoloredFavoriteMarker(): void
    {
        $items = PickerListLabelFormatter::formatItems([['value' => 'provider/model', 'label' => '* provider/model']], 40);
        $this->assertSame('* provider/model', $items[0]['label']);
        $this->assertSame('Title continued', PickerListLabelFormatter::sanitizeTitle("* Title\ncontinued"));
    }

    public function testFormattedItemsOccupyOneRowAndKeepValuesAndSelection(): void
    {
        foreach ([40, 80, 200] as $columns) {
            foreach ([false, true] as $descriptions) {
                $items = [];
                foreach (range(1, 12) as $id) {
                    $item = ['value' => (string) $id, 'label' => '#'.$id.' — '.str_repeat("界 long\r\n title\t", 50)];
                    if ($descriptions) {
                        $item['description'] = 'Session '.$id.' '.str_repeat("detail\n", 50);
                    }
                    $items[] = $item;
                }
                $formatted = PickerListLabelFormatter::formatItems($items, $columns);
                $this->assertSame(array_column($items, 'value'), array_column($formatted, 'value'));
                $list = new SelectListWidget(items: $formatted, maxVisible: 10);
                foreach ([0, 1, 11] as $selected) {
                    $list->setSelectedIndex($selected);
                    $rows = $list->render(new RenderContext($columns, 1000));
                    $this->assertCount(11, $rows);
                    $this->assertStringContainsString('→ #'.($selected + 1).' —', implode("\n", $rows));
                    foreach ($rows as $row) {
                        $this->assertLessThanOrEqual($columns, AnsiUtils::visibleWidth($row));
                    }
                }
            }
        }
    }
}

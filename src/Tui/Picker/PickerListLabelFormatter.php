<?php

declare(strict_types=1);

namespace Ineersa\Tui\Picker;

use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Symfony\Component\Tui\Ansi\AnsiUtils;

/**
 * Single-row completion and picker labels/descriptions, plus raw title and role formatting.
 */
final class PickerListLabelFormatter
{
    /**
     * @template T of array{value: string, label: string, description?: string}
     *
     * @param list<T> $items
     *
     * @return list<T>
     */
    public static function formatItems(array $items, int $columns, bool $truncateFromStart = false): array
    {
        foreach ($items as &$item) {
            // SelectListWidget reserves two cells for its selection marker and,
            // when descriptions are visible, caps the label column at 30 cells.
            $labelWidth = isset($item['description']) && $columns > 40 ? min(30, $columns - 2) : $columns - 2;
            $label = self::collapseWhitespace($item['label']);
            $item['label'] = $truncateFromStart
                ? self::truncateFromStart($label, max(1, $labelWidth))
                : AnsiUtils::truncateToWidth($label, max(1, $labelWidth));
            if (isset($item['description'])) {
                // Budget against the widest possible label column, even when
                // a shorter visible window would leave more description room.
                $item['description'] = AnsiUtils::truncateToWidth(self::collapseWhitespace($item['description']), max(1, $columns - 36));
            }
        }

        return $items;
    }

    public static function sanitizeTitle(string $title): string
    {
        $text = self::collapseWhitespace($title);
        $text = trim(preg_replace('/ +/u', ' ', $text) ?? $text);
        if ('' === $text) {
            return '';
        }

        // Drop common markdown/blockquote/list continuation noise for one-line rows.
        $text = preg_replace('/^>\s*/u', '', $text) ?? $text;
        $text = preg_replace('/^[-*]\s+/u', '', $text) ?? $text;
        $text = preg_replace('/^#+\s+/u', '', $text) ?? $text;

        return trim($text);
    }

    public static function formatRolePrefix(DefaultTheme $theme, string $displayRole): string
    {
        return match ($displayRole) {
            'user' => $theme->color(ThemeColorEnum::UserMessage, 'user:'),
            'tool' => $theme->color(ThemeColorEnum::ToolTitle, '[tool:]'),
            default => $theme->color(ThemeColorEnum::AssistantMessage, 'assistant:'),
        };
    }

    private static function collapseWhitespace(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\n"], ' ', $text);

        // Horizontal spaces in assembled labels include fixed marker columns.
        return preg_replace('/[^\S ]+/u', ' ', $text) ?? $text;
    }

    private static function truncateFromStart(string $text, int $width): string
    {
        $visibleWidth = AnsiUtils::visibleWidth($text);
        if ($visibleWidth <= $width) {
            return $text;
        }

        // Slice in terminal cells, preserving ANSI and excluding a wide character
        // straddling the left boundary rather than exceeding the row budget.
        return '…'.AnsiUtils::sliceByColumn($text, $visibleWidth - $width + 1, $width - 1, strict: true);
    }
}

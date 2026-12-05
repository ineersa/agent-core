<?php

declare(strict_types=1);

namespace Ineersa\Tui\Picker;

use Ineersa\Tui\Theme\ThemeColorEnum;
use Ineersa\Tui\Theme\TuiTheme;
use Symfony\Component\Tui\Ansi\AnsiUtils;

/**
 * Single-line picker row labels with transcript-like role prefixes.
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
    public static function formatItems(array $items, int $columns): array
    {
        foreach ($items as &$item) {
            // SelectListWidget reserves two cells for its selection marker and,
            // when descriptions are visible, caps the label column at 30 cells.
            $labelWidth = isset($item['description']) && $columns > 40 ? min(30, $columns - 2) : $columns - 2;
            $item['label'] = AnsiUtils::truncateToWidth(self::collapseWhitespace($item['label']), max(1, $labelWidth));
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
        if ('' === $text) {
            return '';
        }

        // Drop common markdown/blockquote/list continuation noise for one-line rows.
        $text = preg_replace('/^>\s*/u', '', $text) ?? $text;
        $text = preg_replace('/^[-*]\s+/u', '', $text) ?? $text;
        $text = preg_replace('/^#+\s+/u', '', $text) ?? $text;

        return trim($text);
    }

    public static function formatRolePrefix(TuiTheme $theme, string $displayRole): string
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
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }
}

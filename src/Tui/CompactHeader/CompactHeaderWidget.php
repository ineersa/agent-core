<?php

declare(strict_types=1);

namespace Ineersa\Tui\CompactHeader;

use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\AbstractWidget;

/**
 * Pi-style permanent capability bar (prompts, skills, agents, mcp) above the editor merge.
 *
 * Keeps its semantic atomic packing/truncation algorithms ({@see wrapLabel()})
 * because Symfony {@see TextWrapper} word-wraps and is NOT equivalent to the
 * ANSI-aware column flow layout used here.
 */
final class CompactHeaderWidget extends AbstractWidget
{
    private const LABEL_WIDTH = 9;

    private const VALUE_START_COL = 11;

    private ?CompactHeaderSnapshot $snapshot = null;

    public function __construct(
        private readonly DefaultTheme $theme,
    ) {
    }

    public function setSnapshot(?CompactHeaderSnapshot $snapshot): void
    {
        $this->snapshot = $snapshot;
        $this->invalidate();
    }

    /** @return string[] */
    public function render(RenderContext $context): array
    {
        if (null === $this->snapshot || $this->snapshot->isEmpty()) {
            return [];
        }

        $theme = $this->theme;
        $width = $context->getColumns();
        $lines = [];

        if ([] !== $this->snapshot->prompts) {
            $items = array_map(
                static fn (string $name): string => $theme->color(ThemeColorEnum::MarkdownLink, '/'.$name),
                $this->snapshot->prompts,
            );
            $lines = array_merge($lines, $this->wrapLabel('prompts', $items, $width, $theme));
        }

        if ([] !== $this->snapshot->skills) {
            $items = array_map(
                static fn (string $name): string => $theme->color(ThemeColorEnum::MarkdownLink, $name),
                $this->snapshot->skills,
            );
            $lines = array_merge($lines, $this->wrapLabel('skills', $items, $width, $theme));
        }

        if ([] !== $this->snapshot->agentNames) {
            $agentNames = $this->snapshot->agentNames;
            sort($agentNames, \SORT_STRING);
            $items = array_map(
                static fn (string $name): string => $theme->color(ThemeColorEnum::MarkdownLink, $name),
                $agentNames,
            );
            $lines = array_merge($lines, $this->wrapLabel('agents', $items, $width, $theme));
        }

        if ([] !== $this->snapshot->mcpServers) {
            $items = [];
            foreach ($this->snapshot->mcpServers as $server) {
                $iconStyled = $this->mcpIconStyled($theme, $server);
                $countSuffix = null !== $server->toolCount
                    ? ' '.$theme->muted('('.$server->toolCount.')')
                    : ($server->needsAuth ? ' '.$theme->muted('(needs auth)') : '');
                $items[] = $iconStyled.$theme->color(ThemeColorEnum::MarkdownLink, $server->name).$countSuffix;
            }
            $lines = array_merge($lines, $this->wrapLabel('mcp', $items, $width, $theme));
        }

        return $lines;
    }

    private function mcpIconStyled(DefaultTheme $theme, McpServerHeaderEntry $server): string
    {
        if ($server->needsAuth) {
            return $theme->muted('!').' ';
        }

        if (!$server->isConnected) {
            return $theme->error('✗').' ';
        }

        if ($server->isGlobal) {
            return $theme->success('✓').' ';
        }

        return $theme->color(ThemeColorEnum::MarkdownLink, '◈').' ';
    }

    /**
     * @param list<string> $items Styled item strings (may contain ANSI)
     *
     * @return list<string>
     */
    private function wrapLabel(string $label, array $items, int $width, DefaultTheme $theme): array
    {
        if ([] === $items) {
            return [];
        }

        $labelStyled = $theme->color(ThemeColorEnum::MarkdownHeading, $label);
        $labelPad = $this->padLabel($labelStyled, $theme);
        $indent = str_repeat(' ', self::VALUE_START_COL);
        $lines = [];
        $first = true;
        $currentLine = '';
        $currentWidth = 0;
        $prefixWidth = AnsiUtils::visibleWidth($labelPad);

        foreach ($items as $item) {
            $itemWidth = AnsiUtils::visibleWidth($item);
            $gapWidth = '' !== $currentLine ? 2 : 0;
            $totalWidth = $prefixWidth + $currentWidth + $gapWidth + $itemWidth;

            if ($totalWidth <= $width) {
                $currentLine .= ('' !== $currentLine ? '  ' : '').$item;
                $currentWidth += $gapWidth + $itemWidth;
            } else {
                if ('' !== $currentLine) {
                    $lines[] = $this->truncateLine(($first ? $labelPad : $indent).$currentLine, $width);
                    $first = false;
                    $prefixWidth = self::VALUE_START_COL;
                }
                $currentLine = $item;
                $currentWidth = $itemWidth;
            }
        }

        if ('' !== $currentLine) {
            $lines[] = $this->truncateLine(($first ? $labelPad : $indent).$currentLine, $width);
        }

        return $lines;
    }

    private function padLabel(string $label, DefaultTheme $theme): string
    {
        $pad = max(0, self::LABEL_WIDTH - AnsiUtils::visibleWidth($label));

        return $label.str_repeat(' ', $pad)
            .$theme->color(ThemeColorEnum::BorderMuted, '│').' ';
    }

    private function truncateLine(string $line, int $width): string
    {
        if (AnsiUtils::visibleWidth($line) <= $width) {
            return $line;
        }

        return AnsiUtils::truncateToWidth($line, $width);
    }
}

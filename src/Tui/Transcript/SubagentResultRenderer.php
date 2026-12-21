<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Symfony\Component\Tui\Style\Direction;
use Symfony\Component\Tui\Style\Padding;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\MarkdownWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\Tui\Widget\Util\StringUtils;

/**
 * Narrow composition seam for structured subagent tool-result widgets.
 *
 * Progress cards are owned by {@see SubagentProgressCardWidget}. This class
 * only decides when to attach optional handoff Markdown and unstructured
 * fallback TextWidget rails around that semantic card.
 */
final readonly class SubagentResultRenderer
{
    public function __construct(
        private MarkdownRenderSupport $markdown,
        private TuiTranscriptConfig $displayConfig = new TuiTranscriptConfig(),
        private TranscriptDisplayState $displayState = new TranscriptDisplayState(),
        private TranscriptLinePreviewService $linePreviewService = new TranscriptLinePreviewService(),
    ) {
    }

    public function supports(TranscriptBlock $block): bool
    {
        if (TranscriptBlockKindEnum::ToolResult !== $block->kind) {
            return false;
        }
        // Detached invocations use the generic compact acknowledgement, including
        // when a foreground progress snapshot arrived before detachment.
        if (true === ($block->meta['backgrounded'] ?? false)) {
            return false;
        }

        return isset($block->meta['details']['handoff_markdown'])
            || ($block->meta['subagent_progress'] ?? null) instanceof SubagentProgressSnapshotDTO;
    }

    public function buildWidget(TranscriptBlock $block, DefaultTheme $theme): AbstractWidget
    {
        $progress = $block->meta['subagent_progress'] ?? null;
        $resultText = $this->resolveResultText($block);

        if ($progress instanceof SubagentProgressSnapshotDTO) {
            return $this->buildProgressWidget($block, $theme, $progress, $resultText);
        }

        $handoff = $block->meta['details']['handoff_markdown'] ?? '';
        if ('' !== $handoff) {
            $container = new ContainerWidget();
            $container->setStyle(new Style(direction: Direction::Vertical, gap: 1));
            if ('' !== $resultText) {
                $container->add($this->buildFallbackWidget($block, $resultText, $theme, $this->resultColor($block)));
            }
            $container->add($this->buildHandoffMarkdownWidget($handoff, $theme));

            return $container;
        }

        if ('' !== $resultText) {
            return $this->buildFallbackWidget($block, $resultText, $theme, $this->resultColor($block));
        }

        $suffix = $block->streaming ? TranscriptGlyphs::STREAMING_SUFFIX : '';

        return new ToolDurationHeaderWidget(TranscriptGlyphs::GLYPH_TOOL.' subagent', $block, $theme, ThemeColorEnum::ToolOutput, $suffix);
    }

    private function buildProgressWidget(
        TranscriptBlock $block,
        DefaultTheme $theme,
        SubagentProgressSnapshotDTO $progress,
        string $resultText,
    ): AbstractWidget {
        $resultColor = $this->resultColor($block);
        $handoffMarkdown = $block->streaming ? '' : ($block->meta['details']['handoff_markdown'] ?? '');
        $expandHandoffHint = ('' !== $handoffMarkdown && $this->handoffNeedsExpandHint($handoffMarkdown))
            ? 'Ctrl+O to expand handoff'
            : null;

        $container = new ContainerWidget();
        $container->setStyle(new Style(direction: Direction::Vertical, gap: 1));
        $container->add(new SubagentProgressCardWidget(
            progress: $progress,
            streaming: $block->streaming,
            expandHandoffHint: $expandHandoffHint,
        ));

        if ('' !== trim($resultText)) {
            $container->add($this->buildResultTextWidget($resultText, $theme, $resultColor));
        }
        if ('' !== $handoffMarkdown) {
            $container->add($this->buildHandoffMarkdownWidget($handoffMarkdown, $theme));
        }

        return $container;
    }

    private function buildFallbackWidget(TranscriptBlock $block, string $resultText, DefaultTheme $theme, ThemeColorEnum $resultColor): ContainerWidget
    {
        $lines = explode("\n", trim($resultText));
        $body = [];
        foreach ($lines as $line) {
            $body[] = $theme->color(ThemeColorEnum::BorderAccent, '│ ').$theme->color($resultColor, $line);
        }
        $bottom = $theme->color(ThemeColorEnum::BorderAccent, '╰─');

        $container = new ContainerWidget();
        $container->add(new ToolDurationHeaderWidget('╭─ subagent', $block, $theme, ThemeColorEnum::BorderAccent));
        $container->add(new TextWidget(implode("\n", [...$body, $bottom])));

        return $container;
    }

    private function buildResultTextWidget(string $resultText, DefaultTheme $theme, ThemeColorEnum $resultColor): TextWidget
    {
        $widget = new TextWidget($theme->color($resultColor, trim($resultText)));
        $widget->setStyle(new Style(padding: Padding::from([0, 0, 0, 2])));

        return $widget;
    }

    private function resultColor(TranscriptBlock $block): ThemeColorEnum
    {
        return true === ($block->meta['is_error'] ?? false)
            ? ThemeColorEnum::Error
            : ThemeColorEnum::ToolOutput;
    }

    private function buildHandoffMarkdownWidget(string $handoffMarkdown, DefaultTheme $theme): AbstractWidget
    {
        $lines = explode("\n", $handoffMarkdown);
        $preview = $this->linePreviewService->apply(
            $lines,
            $this->displayConfig->previews->toolResultLines,
            displayState: $this->displayState,
        );

        $mdWidget = $this->markdown->create("### Handoff\n\n".implode("\n", $preview['lines']));
        $handoffPadding = Padding::from([0, 0, 0, 2]);
        $mdWidget->setStyle(new Style(color: $theme->getPalette()->get(ThemeColorEnum::ToolOutput), padding: $handoffPadding));

        if (null === $preview['ellipsis']) {
            return $mdWidget;
        }

        // MarkdownWidget strips ESC sequences; keep the styled ellipsis as a sibling TextWidget.
        $ellipsis = new TextWidget(TranscriptPreviewEllipsis::style($theme, $preview['ellipsis']));
        $ellipsis->setStyle(new Style(padding: $handoffPadding));

        $handoff = new ContainerWidget();
        $handoff->setStyle(new Style(direction: Direction::Vertical));
        $handoff->add($mdWidget);
        $handoff->add($ellipsis);

        return $handoff;
    }

    private function handoffNeedsExpandHint(string $handoffMarkdown): bool
    {
        if ($this->displayState->previewableBlocksExpanded) {
            return false;
        }

        $lines = explode("\n", $handoffMarkdown);

        return \count($lines) > $this->displayConfig->previews->toolResultLines;
    }

    private function resolveResultText(TranscriptBlock $block): string
    {
        if ($block->streaming && isset($block->meta['subagent_progress'])) {
            return '';
        }
        $details = $block->meta['details'] ?? [];
        $result = isset($details['handoff_markdown']) && true !== ($block->meta['is_error'] ?? false)
            ? ($details['handoff_summary'] ?? $block->meta['result'] ?? null)
            : ($block->meta['result'] ?? null);
        $text = \is_string($result) && '' !== $result ? $result : $block->text;

        return StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($text));
    }
}

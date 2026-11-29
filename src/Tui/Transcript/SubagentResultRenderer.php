<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\AgentCore\Contract\Tool\ChildLaunchToolName;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Tool\AgentResumeToolHandler;
use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Ineersa\Tui\Theme\TuiTheme;
use Symfony\Component\Tui\Style\Direction;
use Symfony\Component\Tui\Style\Padding;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\MarkdownWidget;
use Symfony\Component\Tui\Widget\TextWidget;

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

        $toolName = $block->meta['tool_name'] ?? null;

        return \in_array($toolName, [ChildLaunchToolName::SUBAGENT, AgentResumeToolHandler::NAME], true)
            || isset($block->meta['subagent_progress'])
            || isset($block->meta['subagent_final']);
    }

    public function buildWidget(TranscriptBlock $block, TuiTheme $theme): AbstractWidget
    {
        $progress = $block->meta['subagent_progress'] ?? null;
        $resultText = $this->resolveResultText($block);

        if ($progress instanceof SubagentProgressSnapshotDTO) {
            return $this->buildProgressWidget($block, $theme, $progress, $resultText);
        }

        $map = $block->meta['structuredContent'] ?? null;
        if (\is_string($map['handoff'] ?? null)) {
            return $this->buildHandoffMarkdownWidget($map['handoff'], $theme);
        }

        if ('' !== $resultText) {
            return $this->buildFallbackWidget($block, $resultText, $theme, $this->resultColor($block));
        }

        $suffix = $block->streaming ? TranscriptGlyphs::STREAMING_SUFFIX : '';

        return new ToolDurationHeaderWidget(TranscriptGlyphs::GLYPH_TOOL.' subagent', $block, $theme, ThemeColorEnum::ToolOutput, $suffix);
    }

    private function buildProgressWidget(
        TranscriptBlock $block,
        TuiTheme $theme,
        SubagentProgressSnapshotDTO $progress,
        string $resultText,
    ): AbstractWidget {
        $resultColor = $this->resultColor($block);
        $isError = ThemeColorEnum::Error === $resultColor;
        $map = $block->meta['structuredContent'] ?? null;
        $handoffMarkdown = \is_array($map) ? ($map['handoff'] ?? '') : ($isError ? '' : $this->resolveHandoffMarkdown($progress, $resultText));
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

        if ('' !== trim($resultText) && ($isError || \is_array($map))) {
            $container->add($this->buildResultTextWidget($resultText, $theme, $resultColor));
        }
        if ('' !== $handoffMarkdown) {
            $container->add($this->buildHandoffMarkdownWidget($handoffMarkdown, $theme));
        }

        return $container;
    }

    private function buildFallbackWidget(TranscriptBlock $block, string $resultText, TuiTheme $theme, ThemeColorEnum $resultColor): ContainerWidget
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

    private function buildResultTextWidget(string $resultText, TuiTheme $theme, ThemeColorEnum $resultColor): TextWidget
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

    private function buildHandoffMarkdownWidget(string $handoffMarkdown, TuiTheme $theme): AbstractWidget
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

    private function resolveHandoffMarkdown(SubagentProgressSnapshotDTO $progress, string $resultText): string
    {
        if (true !== RunStatus::tryFrom($progress->status)?->isTerminal()) {
            return '';
        }

        if ('' === trim($resultText) || $this->isRedundantHandoff($progress, $resultText)) {
            return '';
        }

        return trim($resultText);
    }

    private function resolveResultText(TranscriptBlock $block): string
    {
        $map = $block->meta['structuredContent'] ?? null;
        if (\is_array($map)) {
            $hint = $map['retrieval_hint'] ?? '';
            if (true === ($map['handoff_omitted'] ?? false) && \is_string($map['artifact_id'] ?? null)) {
                $hint = 'Use agent_retrieve artifact_id='.$map['artifact_id'].' mode='.($map['mode'] ?? 'handoff');
                if (\is_string($map['handoff_id'] ?? null)) {
                    $hint .= ' handoff_id='.$map['handoff_id'];
                }
            }

            return implode("\n", array_filter([$map['message'] ?? '', $hint], is_string(...)));
        }

        $result = $block->meta['result'] ?? null;

        return \is_string($result) && '' !== $result ? $result : $block->text;
    }

    private function isRedundantHandoff(SubagentProgressSnapshotDTO $progress, string $resultText): bool
    {
        $normalized = trim($resultText);
        if ('' === $normalized) {
            return true;
        }
        $artifactId = $progress->artifactId;

        return '' !== $artifactId && str_contains($normalized, $artifactId) && !str_contains($normalized, "\n\n");
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\CodingAgent\Agent\Tool\AgentResumeToolHandler;
use Ineersa\CodingAgent\Agent\Tool\AgentSteerTool;
use Ineersa\CodingAgent\Agent\Tool\NotifyParentTool;
use Ineersa\CodingAgent\Agent\Tool\SubagentToolHandler;
use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\CodingAgent\Runtime\Projection\ActivityTimeFormatter;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Tool\BashTool;
use Ineersa\CodingAgent\Tool\EditFileTool;
use Ineersa\CodingAgent\Tool\ReadFileTool;
use Ineersa\CodingAgent\Tool\ViewImageTool;
use Ineersa\CodingAgent\Tool\WriteFileTool;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Symfony\Component\Tui\Style\Padding;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\Tui\Widget\Util\StringUtils;

/**
 * Compact tool-call/result/exchange card rendering for the transcript widget tree.
 *
 * Owns ToolCall/ToolResult single-block cards and the ToolCall+ToolResult exchange
 * cards (generic, view_image, skill read, edit, write), including argument/header
 * formatting, preview truncation, and result body/color selection. Result-body
 * presentation facts live in {@see TranscriptToolResultFacts}; pairing/suppression
 * stays in {@see TranscriptToolPresentationPolicy}. Structured subagent tool results are
 * handled by the factory's exchange entry before delegation, see
 * {@see TranscriptBlockWidgetFactory::buildToolExchangeWidget()}.
 */
final readonly class TranscriptToolRenderer
{
    private const int COLLAPSED_RESULT_LINE_LIMIT = 4;

    public function __construct(
        private readonly TuiTranscriptConfig $displayConfig,
        private readonly TranscriptDisplayState $displayState,
        private readonly EditToolCallDiffRenderer $editDiffRenderer,
        private readonly WriteToolCallContentRenderer $writeContentRenderer,
        private readonly TranscriptLinePreviewService $linePreviewService,
        private readonly ToolArgumentColoredFormatter $toolArgumentColoredFormatter,
        private readonly ViewImageTranscriptFormatter $viewImageFormatter,
        private readonly TranscriptToolResultFacts $toolResultFacts,
    ) {
    }

    /**
     * Text-only deltas need no card rebuild when headers/body use other sources.
     * Keep this beside the renderer's fallback-header and collapsed-body policy.
     */
    public function toolTextCanAffectPresentation(TranscriptBlock $block): bool
    {
        $name = $block->meta['tool_name'] ?? null;
        if (!\is_string($name) || '' === $name) {
            return true;
        }
        if (TranscriptBlockKindEnum::ToolCall === $block->kind) {
            return false;
        }
        if (!$this->toolResultFacts->toolResultIsUnsuccessful($block)
            && !$this->displayState->previewableBlocksExpanded && $this->shouldHideCollapsedResult($name)) {
            return false;
        }

        $result = $block->meta['result'] ?? null;

        return !\is_string($result) || '' === $result;
    }

    public function buildToolCallWidget(TranscriptBlock $block, DefaultTheme $theme): AbstractWidget
    {
        if ($this->usesCompactLifecycleCard($block)) {
            return $this->buildCompactLifecycleWidget($block, null, $theme);
        }

        $arguments = $block->meta['arguments'] ?? null;
        if (!\is_array($arguments)) {
            $arguments = [];
        }

        if ($this->isSkillReadToolCall($block)) {
            return $this->buildSkillReadToolCallWidget($block, $theme, $arguments);
        }

        $headerLine = $this->toolCallHeaderLine($block);

        if ($this->isEditToolCall($block, $arguments)) {
            return $this->buildEditToolCallWidget($block, $theme, $headerLine, $arguments);
        }

        if ($this->isWriteToolCall($block, $arguments)) {
            return $this->buildWriteToolCallWidget($block, $theme, $headerLine, $arguments);
        }

        if ($this->isViewImageToolCall($block)) {
            return $this->buildViewImageToolCallWidget($block, $theme, $headerLine, $arguments);
        }

        $container = new ContainerWidget();
        $container->add(new TextWidget($theme->color(ThemeColorEnum::ToolTitle, $headerLine)));
        $argumentsWidget = $this->buildToolArgumentsWidget($block->meta['tool_name'] ?? null, $arguments, $theme);
        if (null !== $argumentsWidget) {
            $container->add($argumentsWidget);
        }

        return $container;
    }

    public function buildToolResultWidget(TranscriptBlock $block, DefaultTheme $theme): AbstractWidget
    {
        if ($this->usesCompactLifecycleCard($block)) {
            return $this->buildCompactLifecycleWidget($block, $block, $theme);
        }

        $header = $this->toolResultHeaderLabel($block);
        $headerLine = \sprintf('%s %s', TranscriptGlyphs::GLYPH_TOOL, $header);

        $suffix = $block->streaming ? TranscriptGlyphs::STREAMING_SUFFIX : '';
        if ('' !== $suffix) {
            $headerLine .= $suffix;
        }

        $bodyColor = $this->toolExchangeBodyColor($block);
        $headerColor = ThemeColorEnum::Error === $bodyColor ? ThemeColorEnum::Error : ThemeColorEnum::ToolOutput;

        $container = new ContainerWidget();
        $container->add(new ToolDurationHeaderWidget($headerLine, $block, $theme, $headerColor));
        $bodyWidget = $this->buildToolResultBodyWidget($block, $theme, $bodyColor, prependBlankLine: false);
        if (null !== $bodyWidget) {
            $container->add($bodyWidget);
        }

        return $container;
    }

    public function buildToolExchangeWidget(TranscriptBlock $callBlock, TranscriptBlock $resultBlock, DefaultTheme $theme): AbstractWidget
    {
        if ($this->usesCompactLifecycleCard($callBlock) || true === ($resultBlock->meta['backgrounded'] ?? false)) {
            return $this->buildCompactLifecycleWidget($callBlock, $resultBlock, $theme);
        }

        if ($this->isViewImageToolCall($callBlock)) {
            return $this->buildViewImageToolExchangeWidget($callBlock, $resultBlock, $theme);
        }

        $arguments = $callBlock->meta['arguments'] ?? null;
        if (!\is_array($arguments)) {
            $arguments = [];
        }

        if ($this->isSkillReadToolCall($callBlock)) {
            return $this->buildSkillReadToolExchangeWidget($callBlock, $resultBlock, $theme, $arguments);
        }

        if ($this->isEditToolCall($callBlock, $arguments)) {
            return $this->buildEditToolExchangeWidget($callBlock, $resultBlock, $theme, $arguments);
        }

        if ($this->isWriteToolCall($callBlock, $arguments)) {
            return $this->buildWriteToolExchangeWidget($callBlock, $resultBlock, $theme, $arguments);
        }

        return $this->buildGenericToolExchangeWidget($callBlock, $resultBlock, $theme, $arguments);
    }

    public function usesCompactLifecycleCard(TranscriptBlock $block): bool
    {
        // A background launch can render before its acknowledgement. Keep the task
        // behind Ctrl+O from the first frame, but only the result confirms acceptance.
        return $this->isCommunicationTool($block)
            || true === ($block->meta['backgrounded'] ?? false)
            || (true === ($block->meta['arguments']['backgrounded'] ?? false)
                && \in_array($block->meta['tool_name'] ?? null, [SubagentToolHandler::NAME, AgentResumeToolHandler::NAME], true));
    }

    public function compactToolLine(TranscriptBlock $block, DefaultTheme $theme, string $prefix, string $suffix = ''): string
    {
        $arguments = $block->meta['arguments'] ?? [];
        $arguments = \is_array($arguments) ? $arguments : [];
        if ($this->isSkillReadToolCall($block)) {
            return $theme->color(ThemeColorEnum::Skill, $prefix.ltrim($this->skillReadHeaderLabel($block, $arguments))).$suffix;
        }
        $command = $arguments['command'] ?? null;
        $preview = $this->isBashToolName($block->meta['tool_name'] ?? null) && \is_string($command) && '' !== $command
            ? $this->formatBashCommandLine($command, $theme)
            : implode(' ', $this->toolArgumentColoredFormatter->formatColoredLines($arguments, $theme));

        return $theme->color(ThemeColorEnum::ToolTitle, $prefix.$this->toolCallHeaderLabel($block)).$suffix
            .('' === $preview ? '' : '  '.str_replace(["\r", "\n"], ' ', $preview));
    }

    private function isCommunicationTool(TranscriptBlock $block): bool
    {
        return \in_array($block->meta['tool_name'] ?? null, [AgentSteerTool::NAME, NotifyParentTool::NAME], true);
    }

    private function buildCompactLifecycleWidget(TranscriptBlock $call, ?TranscriptBlock $result, DefaultTheme $theme): AbstractWidget
    {
        $name = (string) ($call->meta['tool_name'] ?? 'tool');
        $arguments = $call->meta['arguments'] ?? [];
        if (!\is_array($arguments)) {
            $arguments = [];
        }
        $communication = $this->isCommunicationTool($call);
        $status = 'pending';
        $color = ThemeColorEnum::Working;
        if (null !== $result) {
            if ($this->toolResultFacts->toolResultIsUnsuccessful($result)) {
                $status = true === ($result->meta['cancelled'] ?? false) ? 'cancelled' : ($communication ? 'refused' : 'failed');
                $color = ThemeColorEnum::Error;
            } elseif (true === ($result->meta['backgrounded'] ?? false)) {
                // This frozen acknowledgment is not a live process-status monitor.
                $status = 'backgrounded';
                if ($this->isBashToolName($name) && \is_string($result->meta['started_at'] ?? null)) {
                    $status .= ' · '.ActivityTimeFormatter::local(new \DateTimeImmutable($result->meta['started_at'])->getTimestamp());
                }
                $color = ThemeColorEnum::Muted;
            } elseif (!$result->streaming) {
                // Source persistence does not confirm recipient delivery or attention.
                $status = $communication ? 'source persisted' : 'completed';
                $color = $communication ? ThemeColorEnum::Muted : ThemeColorEnum::Success;
            }
        }
        $target = '';
        if ($communication) {
            $target = ' → '.(NotifyParentTool::NAME === $name ? 'parent' : 'child');
            $id = $arguments['agent_id'] ?? '';
            if (\is_string($id) && '' !== $id) {
                $target .= ' '.mb_substr($id, 0, 32);
            }
        }
        $container = new ContainerWidget();
        $container->add(new TextWidget($theme->color(ThemeColorEnum::ToolTitle, TranscriptGlyphs::GLYPH_TOOL.' '.$name).$theme->color(ThemeColorEnum::Muted, StringUtils::stripControlBytes($target)).$theme->color($color, ' · '.$status)));
        $content = new ContainerWidget();
        $content->setStyle(new Style(color: $theme->getPalette()->get(ThemeColorEnum::Muted), dim: true, italic: true));
        $container->add($content);
        if (!$this->displayState->previewableBlocksExpanded) {
            $text = $arguments['text'] ?? $arguments['command'] ?? $arguments['script'] ?? '';
            if (null !== $result && ($this->toolResultFacts->toolResultIsUnsuccessful($result) || ($communication && [] === $arguments))) {
                $text = $this->toolResultFacts->toolResultBodyText($result)."\n\n".(\is_string($text) ? $text : '');
            }
            if (null !== $result && $this->isBashToolName($name) && true === ($result->meta['backgrounded'] ?? false)) {
                $text = $this->toolResultFacts->toolResultBodyText($result);
            }
            $body = new TextWidget(StringUtils::stripControlBytes(StringUtils::sanitizeUtf8(\is_string($text) ? $text : '')));
            $body->setStyle(new Style(padding: Padding::from([0, 0, 0, 2])));
            $content->add(new TranscriptBodyPreviewWidget(
                $body,
                $this->displayState,
                $this->linePreviewService,
                $theme,
                detailsHidden: true,
                expandHint: '  ... Ctrl+O to expand',
            ));

            return $container;
        }

        // Expanded lifecycle cards use the same full argument/result builders as other tools.
        $bodies = [
            $this->buildToolArgumentsWidget($name, $arguments, $theme),
            null === $result ? null : $this->buildToolResultBodyWidget($result, $theme, ThemeColorEnum::ToolOutput, prependBlankLine: false),
        ];
        foreach ($bodies as $body) {
            if (null !== $body) {
                $content->add($body);
            }
        }

        return $container;
    }

    private function isSkillReadToolCall(TranscriptBlock $block): bool
    {
        if (ReadFileTool::NAME !== ($block->meta['tool_name'] ?? null)) {
            return false;
        }

        $skillName = $block->meta['skill_name'] ?? null;

        return \is_string($skillName) && '' !== $skillName;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function buildSkillReadToolCallWidget(TranscriptBlock $block, DefaultTheme $theme, array $arguments): TextWidget
    {
        $suffix = $block->streaming ? TranscriptGlyphs::STREAMING_SUFFIX : '';
        $headerLine = $this->skillReadHeaderLabel($block, $arguments).$suffix;

        return new TextWidget($theme->color(ThemeColorEnum::Skill, $headerLine));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function buildSkillReadToolExchangeWidget(
        TranscriptBlock $callBlock,
        TranscriptBlock $resultBlock,
        DefaultTheme $theme,
        array $arguments,
    ): AbstractWidget {
        $headerLine = $this->skillReadHeaderLabel($callBlock, $arguments);
        $expanded = $this->displayState->previewableBlocksExpanded;

        // Collapsed successful skill reads hide args/result; keep only the compact header + expand hint.
        // Failed reads use the bounded diagnostic preview instead.
        if (!$this->toolResultFacts->toolResultIsUnsuccessful($resultBlock) && !$expanded) {
            $hint = $theme->color(ThemeColorEnum::Dim, ' (Ctrl+O to expand)');

            return new ToolDurationHeaderWidget($headerLine, $resultBlock, $theme, ThemeColorEnum::Skill, $hint);
        }

        $container = new ContainerWidget();
        $container->add(new ToolDurationHeaderWidget($headerLine, $resultBlock, $theme, ThemeColorEnum::Skill));
        $bodyWidget = $this->buildToolResultBodyWidget(
            $resultBlock,
            $theme,
            $this->toolExchangeBodyColor($resultBlock),
            prependBlankLine: true,
        );
        if (null !== $bodyWidget) {
            $container->add($bodyWidget);
        }

        return $container;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function skillReadHeaderLabel(TranscriptBlock $block, array $arguments): string
    {
        $skillName = (string) ($block->meta['skill_name'] ?? '');
        $range = $this->formatReadLineRange($arguments);

        // Two-space flat-text inset matching the transcript's 2-column left padding
        // (not widget Style padding — skill cards are plain TextWidget lines).
        return \sprintf('  [skill] %s%s', $skillName, $range);
    }

    /**
     * Pi formatReadLineRange compatibility:
     * no args → no suffix; limit-only → :1-end; offset-only → :start; both → :start-end.
     *
     * @param array<string, mixed> $arguments
     */
    private function formatReadLineRange(array $arguments): string
    {
        $offset = isset($arguments['offset']) && is_numeric($arguments['offset'])
            ? (int) $arguments['offset']
            : null;
        $limit = isset($arguments['limit']) && is_numeric($arguments['limit'])
            ? (int) $arguments['limit']
            : null;

        if (null === $offset && null === $limit) {
            return '';
        }

        $start = $offset ?? 1;
        if (null !== $limit) {
            return \sprintf(':%d-%d', $start, $start + $limit - 1);
        }

        return \sprintf(':%d', $start);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function buildEditToolCallWidget(TranscriptBlock $block, DefaultTheme $theme, string $headerLine, array $arguments): ContainerWidget
    {
        $container = new ContainerWidget();
        $container->add(new TextWidget($theme->color(ThemeColorEnum::ToolTitle, $headerLine)));

        $this->appendEditBody($container, $theme, $arguments);

        return $container;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function buildWriteToolCallWidget(TranscriptBlock $block, DefaultTheme $theme, string $headerLine, array $arguments): ContainerWidget
    {
        $container = new ContainerWidget();
        $container->add(new TextWidget($theme->color(ThemeColorEnum::ToolTitle, $headerLine)));

        $this->appendWriteBody($container, $theme, $arguments);

        return $container;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function isEditToolCall(TranscriptBlock $block, array $arguments): bool
    {
        $toolName = $block->meta['tool_name'] ?? null;
        if (EditFileTool::NAME !== $toolName) {
            return false;
        }

        $patch = $arguments['patch'] ?? null;

        return \is_string($patch) && '' !== $patch;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function isWriteToolCall(TranscriptBlock $block, array $arguments): bool
    {
        $toolName = $block->meta['tool_name'] ?? null;
        if (WriteFileTool::NAME !== $toolName) {
            return false;
        }

        return \array_key_exists('content', $arguments) && \is_string($arguments['content']);
    }

    private function toolCallHeaderLabel(TranscriptBlock $block): string
    {
        $toolName = $block->meta['tool_name'] ?? null;
        if (\is_string($toolName) && '' !== $toolName) {
            return $toolName;
        }

        if ('' !== $block->text) {
            return $block->text;
        }

        return 'Tool call';
    }

    private function toolResultHeaderLabel(TranscriptBlock $block): string
    {
        $toolName = $block->meta['tool_name'] ?? null;
        if (\is_string($toolName) && '' !== $toolName) {
            return $toolName;
        }

        if ('' !== $block->text && !$this->looksLikeMultilineBody($block->text)) {
            return $block->text;
        }

        return 'Tool result';
    }

    private function looksLikeMultilineBody(string $text): bool
    {
        return str_contains($text, "\n");
    }

    private function isViewImageToolCall(TranscriptBlock $block): bool
    {
        return $this->isViewImageToolName($block->meta['tool_name'] ?? null);
    }

    private function isViewImageToolName(mixed $toolName): bool
    {
        return ViewImageTool::NAME === $toolName;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function buildGenericToolExchangeWidget(
        TranscriptBlock $callBlock,
        TranscriptBlock $resultBlock,
        DefaultTheme $theme,
        array $arguments,
    ): AbstractWidget {
        $headerLine = $this->toolCallHeaderLine($callBlock);
        $container = new ContainerWidget();
        $container->add(new ToolDurationHeaderWidget($headerLine, $resultBlock, $theme, ThemeColorEnum::ToolTitle));

        $argumentsWidget = $this->buildToolArgumentsWidget($callBlock->meta['tool_name'] ?? null, $arguments, $theme);
        if (null !== $argumentsWidget) {
            $container->add($argumentsWidget);
        }

        $bodyWidget = $this->buildToolResultBodyWidget(
            $resultBlock,
            $theme,
            $this->toolExchangeBodyColor($resultBlock),
            prependBlankLine: true,
        );
        if (null !== $bodyWidget) {
            $container->add($bodyWidget);
        }

        return $container;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function buildEditToolExchangeWidget(
        TranscriptBlock $callBlock,
        TranscriptBlock $resultBlock,
        DefaultTheme $theme,
        array $arguments,
    ): ContainerWidget {
        $headerLine = $this->toolCallHeaderLine($callBlock);

        $container = new ContainerWidget();
        $container->add(new ToolDurationHeaderWidget($headerLine, $resultBlock, $theme, ThemeColorEnum::ToolTitle));

        $this->appendEditBody($container, $theme, $arguments);

        $this->appendStyledToolExchangeResultBodyWidgets($container, $resultBlock, $theme);

        return $container;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function buildWriteToolExchangeWidget(
        TranscriptBlock $callBlock,
        TranscriptBlock $resultBlock,
        DefaultTheme $theme,
        array $arguments,
    ): ContainerWidget {
        $headerLine = $this->toolCallHeaderLine($callBlock);

        $container = new ContainerWidget();
        $container->add(new ToolDurationHeaderWidget($headerLine, $resultBlock, $theme, ThemeColorEnum::ToolTitle));

        $this->appendWriteBody($container, $theme, $arguments);

        $this->appendStyledToolExchangeResultBodyWidgets($container, $resultBlock, $theme);

        return $container;
    }

    private function buildViewImageToolExchangeWidget(
        TranscriptBlock $callBlock,
        TranscriptBlock $resultBlock,
        DefaultTheme $theme,
    ): AbstractWidget {
        $headerLine = $this->toolCallHeaderLine($callBlock);
        $container = new ContainerWidget();
        $container->add(new ToolDurationHeaderWidget($headerLine, $resultBlock, $theme, ThemeColorEnum::ToolTitle));

        $arguments = $callBlock->meta['arguments'] ?? null;
        if (!\is_array($arguments)) {
            $arguments = [];
        }
        $path = $arguments['path'] ?? null;
        if (\is_string($path) && '' !== $path) {
            $container->add(new TextWidget($this->coloredArgumentPathLine($theme, $path)));
        }

        $this->appendStyledToolExchangeResultBodyWidgets($container, $resultBlock, $theme);

        return $container;
    }

    private function appendStyledToolExchangeResultBodyWidgets(
        ContainerWidget $container,
        TranscriptBlock $resultBlock,
        DefaultTheme $theme,
    ): void {
        $bodyWidget = $this->buildToolResultBodyWidget(
            $resultBlock,
            $theme,
            $this->toolExchangeBodyColor($resultBlock),
            prependBlankLine: true,
        );
        if (null !== $bodyWidget) {
            $container->add($bodyWidget);
        }
    }

    private function buildToolResultBodyWidget(
        TranscriptBlock $resultBlock,
        DefaultTheme $theme,
        ThemeColorEnum $color,
        bool $prependBlankLine,
    ): ?TranscriptBodyPreviewWidget {
        $body = $this->toolResultFacts->toolResultBodyText($resultBlock);
        $attachmentLines = [];
        foreach ($resultBlock->meta['details']['attachments'] ?? [] as $attachment) {
            array_push($attachmentLines, ...$this->viewImageFormatter->formatToolResultLines($attachment));
        }
        if ([] !== $attachmentLines) {
            $metadata = StringUtils::stripControlBytes(StringUtils::sanitizeUtf8(implode("\n", $attachmentLines)));
            $body = '' === $body ? $metadata : $body."\n\n".$metadata;
        }
        $retained = $this->toolResultFacts->collapsedRetainedLog($resultBlock);
        if ('' === $body && null === $retained) {
            return null;
        }

        $toolName = $resultBlock->meta['tool_name'] ?? null;
        if (!$this->toolResultFacts->toolResultIsUnsuccessful($resultBlock)
            && !$this->displayState->previewableBlocksExpanded
            && $this->shouldHideCollapsedResult($toolName)) {
            return null;
        }

        if (null !== $retained) {
            if (!$this->displayState->previewableBlocksExpanded) {
                $body = StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($retained['output']));
            } else {
                $tail = StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($resultBlock->meta['details']['retained_log']['expanded_tail'] ?? ''));
                if ('' !== $tail) {
                    $body = '' === $body ? $tail : $body."\n\n".$tail;
                }
                $retained = null;
            }
        }

        return new TranscriptBodyPreviewWidget(
            body: $body,
            previewLabel: $retained['label'] ?? null,
            lineLimit: $this->collapsedResultPreviewLineLimit(),
            fromEnd: $this->isBashToolName($toolName),
            prependBlankLine: $prependBlankLine,
            displayState: $this->displayState,
            linePreviewService: $this->linePreviewService,
            theme: $theme,
            color: $color,
        );
    }

    private function toolExchangeBodyColor(TranscriptBlock $resultBlock): ThemeColorEnum
    {
        if ($this->toolResultFacts->toolResultIsUnsuccessful($resultBlock) && $this->toolResultFacts->metaIsTruthy($resultBlock->meta['is_error'] ?? false)) {
            return ThemeColorEnum::Error;
        }

        return $this->successfulToolResultBodyColor($resultBlock);
    }

    /**
     * Successful edit summaries are status chrome, not payload — keep them dim so the patch body stays primary.
     */
    private function successfulToolResultBodyColor(TranscriptBlock $resultBlock): ThemeColorEnum
    {
        if (!$this->toolResultFacts->toolResultIsUnsuccessful($resultBlock)
            && EditFileTool::NAME === ($resultBlock->meta['tool_name'] ?? null)) {
            return ThemeColorEnum::Dim;
        }

        return ThemeColorEnum::ToolOutput;
    }

    private function toolCallHeaderLine(TranscriptBlock $block): string
    {
        $suffix = $block->streaming ? TranscriptGlyphs::STREAMING_SUFFIX : '';

        return \sprintf('%s %s%s', TranscriptGlyphs::GLYPH_TOOL, $this->toolCallHeaderLabel($block), $suffix);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function appendEditBody(ContainerWidget $container, DefaultTheme $theme, array $arguments): void
    {
        $path = $arguments['path'] ?? null;
        if (\is_string($path) && '' !== $path) {
            $container->add(new TextWidget($this->coloredArgumentPathLine($theme, $path)));
        }

        $patch = $arguments['patch'] ?? '';
        if (\is_string($patch) && '' !== $patch) {
            $patchBody = $this->editDiffRenderer->buildPatchBodyWidget($patch, $theme, $this->displayConfig, $this->displayState);
            if (null !== $patchBody) {
                $container->add($patchBody);
            }
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function appendWriteBody(ContainerWidget $container, DefaultTheme $theme, array $arguments): void
    {
        $path = $arguments['path'] ?? '';
        if (!\is_string($path)) {
            $path = '';
        }
        if ('' !== $path) {
            $container->add(new TextWidget($this->coloredArgumentPathLine($theme, $path)));
        }

        $content = $arguments['content'] ?? '';
        if (!\is_string($content)) {
            $content = '';
        }

        foreach ($this->writeContentRenderer->buildContentBodyWidgets($content, $path, $theme, $this->displayConfig, $this->displayState) as $widget) {
            $container->add($widget);
        }
    }

    private function coloredArgumentPathLine(DefaultTheme $theme, string $path): string
    {
        return '    '
            .$theme->color(ThemeColorEnum::ToolArgumentKey, 'path')
            .':'
            .$theme->color(ThemeColorEnum::ToolArgumentValue, ' '.$path);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function buildViewImageToolCallWidget(TranscriptBlock $block, DefaultTheme $theme, string $headerLine, array $arguments): TextWidget
    {
        // $headerLine already includes the streaming suffix from buildToolCallWidget().
        $lines = [$theme->color(ThemeColorEnum::ToolTitle, $headerLine)];
        $path = $arguments['path'] ?? null;
        if (\is_string($path) && '' !== $path) {
            $lines[] = $this->coloredArgumentPathLine($theme, $path);
        }

        return new TextWidget(implode("\n", $lines));
    }

    /** @param array<string, mixed> $arguments */
    private function buildToolArgumentsWidget(
        mixed $toolName,
        array $arguments,
        DefaultTheme $theme,
    ): ?TextWidget {
        if ([] === $arguments) {
            return null;
        }

        $lines = [];
        if ($this->isBashToolName($toolName) && !$this->displayState->previewableBlocksExpanded) {
            $command = $arguments['command'] ?? null;
            if (\is_string($command) && '' !== $command) {
                $lines[] = $this->formatBashCommandLine($command, $theme);
            }

            unset($arguments['command']);
        }

        foreach ($this->toolArgumentColoredFormatter->formatColoredLines($arguments, $theme) as $argLine) {
            $lines[] = $argLine;
        }

        if ([] === $lines) {
            return null;
        }

        $widget = new TextWidget(implode("\n", $lines));
        $widget->setStyle(new Style(padding: Padding::from([0, 0, 0, 4])));

        return $widget;
    }

    private function formatBashCommandLine(string $command, DefaultTheme $theme): string
    {
        $display = str_replace("\n", ' ⏎ ', $command);

        return $theme->color(ThemeColorEnum::MarkdownCode, '$ '.$display);
    }

    private function shouldHideCollapsedResult(mixed $toolName): bool
    {
        return ReadFileTool::NAME === $toolName;
    }

    private function isBashToolName(mixed $toolName): bool
    {
        return BashTool::NAME === $toolName;
    }

    private function collapsedResultPreviewLineLimit(): int
    {
        if ($this->displayState->previewableBlocksExpanded) {
            return $this->displayConfig->previews->toolResultLines;
        }

        $configured = $this->displayConfig->previews->toolResultLines;
        if ($configured <= 0) {
            return $configured;
        }

        return min($configured, self::COLLAPSED_RESULT_LINE_LIMIT);
    }
}

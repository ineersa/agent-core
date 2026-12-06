<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\Tui\Theme\TuiTheme;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * Orchestrates transcript block routing for the transcript widget tree.
 *
 * Structured subagent results are delegated to {@see SubagentResultRenderer};
 * tool pairing/suppression to {@see TranscriptToolPresentationPolicy} and result-body
 * presentation facts to {@see TranscriptToolResultFacts}; tool-call/result/exchange
 * rendering to {@see TranscriptToolRenderer}; remaining kinds (markdown/thinking,
 * question, system, flat fallback) to {@see TranscriptBlockRenderer}.
 */
final readonly class TranscriptBlockWidgetFactory
{
    private readonly TranscriptToolPresentationPolicy $toolPresentationPolicy;

    private readonly TranscriptToolRenderer $toolRenderer;

    private readonly TranscriptBlockRenderer $blockRenderer;

    private readonly TranscriptToolResultFacts $toolResultFacts;

    private readonly SubagentResultRenderer $subagentRenderer;

    private readonly WriteToolCallContentRenderer $writeContentRenderer;

    public function __construct(
        private readonly TuiTranscriptConfig $displayConfig = new TuiTranscriptConfig(),
        private readonly TranscriptDisplayState $displayState = new TranscriptDisplayState(),
        private readonly EditToolCallDiffRenderer $editDiffRenderer = new EditToolCallDiffRenderer(),
        private readonly TranscriptLinePreviewService $linePreviewService = new TranscriptLinePreviewService(),
        private readonly ToolArgumentColoredFormatter $toolArgumentColoredFormatter = new ToolArgumentColoredFormatter(),
        private readonly ViewImageTranscriptFormatter $viewImageFormatter = new ViewImageTranscriptFormatter(),
        private readonly MarkdownRenderSupport $markdown = new MarkdownRenderSupport(),
    ) {
        $this->subagentRenderer = new SubagentResultRenderer(
            displayConfig: $this->displayConfig,
            displayState: $this->displayState,
            linePreviewService: $this->linePreviewService,
            markdown: $this->markdown,
        );
        $this->writeContentRenderer = new WriteToolCallContentRenderer(
            linePreview: $this->linePreviewService,
            markdown: $this->markdown,
        );
        $this->toolResultFacts = new TranscriptToolResultFacts();
        $this->toolPresentationPolicy = new TranscriptToolPresentationPolicy($this->subagentRenderer, $this->toolResultFacts);
        $this->toolRenderer = new TranscriptToolRenderer(
            $this->displayConfig,
            $this->displayState,
            $this->editDiffRenderer,
            $this->writeContentRenderer,
            $this->linePreviewService,
            $this->toolArgumentColoredFormatter,
            $this->viewImageFormatter,
            $this->toolResultFacts,
        );
        $this->blockRenderer = new TranscriptBlockRenderer($this->displayConfig, $this->displayState, $this->markdown);
    }

    public function isUngroupableTool(TranscriptBlock $block): bool
    {
        return $this->toolRenderer->isCommunicationTool($block)
            || $this->subagentRenderer->supports($block)
            || true === ($block->meta['backgrounded'] ?? false)
            || $this->toolResultFacts->toolResultIsUnsuccessful($block);
    }

    /**
     * The System block that replaces the text of a capped tool result, projected from
     * a tool_result_replace model notification. Only its structured meta identifies it;
     * its display text is never matched.
     */
    public function isCappedOutputNotice(TranscriptBlock $block): bool
    {
        $callId = $block->meta['tool_call_id'] ?? null;

        return TranscriptBlockKindEnum::System === $block->kind
            && 'output_cap' === ($block->meta['source'] ?? null)
            && 'output_capped' === ($block->meta['kind'] ?? null)
            && \is_string($callId) && '' !== $callId;
    }

    public function compactToolLine(TranscriptBlock $block, TuiTheme $theme, string $prefix, string $suffix = ''): string
    {
        return $this->toolRenderer->compactToolLine($block, $theme, $prefix, $suffix);
    }

    public function displayState(): TranscriptDisplayState
    {
        return $this->displayState;
    }

    public function markdown(): MarkdownRenderSupport
    {
        return $this->markdown;
    }

    public function subagentRenderer(): SubagentResultRenderer
    {
        return $this->subagentRenderer;
    }

    public function toolTextCanAffectPresentation(TranscriptBlock $block): bool
    {
        return $this->toolRenderer->toolTextCanAffectPresentation($block);
    }

    public function isTranscriptWidgetSuppressed(TranscriptBlock $block): bool
    {
        return $this->toolPresentationPolicy->isTranscriptWidgetSuppressed($block);
    }

    /**
     * Build a single widget for one transcript block.
     */
    public function buildWidget(TranscriptBlock $block, TuiTheme $theme): AbstractWidget
    {
        // Structured subagent result blocks stay on the dedicated renderer before generic ToolResult cards.
        if ($this->subagentRenderer->supports($block)) {
            return $this->subagentRenderer->buildWidget($block, $theme);
        }

        // ask_human HITL: Question block is authoritative; suppress duplicate tool cards (single-block render path).
        if ($this->isTranscriptWidgetSuppressed($block)) {
            return new TextWidget('');
        }

        // RENDER-04: ToolCall → compact card (glyph header, YAML-like args, arg preview).
        if (TranscriptBlockKindEnum::ToolCall === $block->kind) {
            return $this->toolRenderer->buildToolCallWidget($block, $theme);
        }

        // RENDER-04: ToolResult cards use bounded body previews, including failed results.
        if (TranscriptBlockKindEnum::ToolResult === $block->kind) {
            return $this->toolRenderer->buildToolResultWidget($block, $theme);
        }

        // All remaining kinds (markdown/thinking, question, system, flat fallback) → block renderer.
        return $this->blockRenderer->buildWidget($block, $theme);
    }

    /**
     * Visual transcript collapse: render ToolCall + matching ToolResult as one compact card.
     *
     * Canonical projection still stores separate blocks; list assembly in
     * {@see TranscriptMountedWidget}
     * pairs by tool_call_id and skips the standalone ToolResult row when consumed here.
     */
    public function buildToolExchangeWidget(TranscriptBlock $callBlock, TranscriptBlock $resultBlock, TuiTheme $theme): AbstractWidget
    {
        if ($this->subagentRenderer->supports($resultBlock)) {
            return $this->buildWidget($callBlock, $theme);
        }

        return $this->toolRenderer->buildToolExchangeWidget($callBlock, $resultBlock, $theme);
    }

    /**
     * @param array<string, list<TranscriptBlock>> $toolResultsByCallId
     * @param array<string, true>                  $consumedToolResultIds
     * @param array<string, true>                  $consumedToolCallIds
     */
    public function findCombinableToolResultForCall(
        TranscriptBlock $callBlock,
        array $toolResultsByCallId,
        array $consumedToolResultIds,
        array $consumedToolCallIds,
    ): ?TranscriptBlock {
        return $this->toolPresentationPolicy->findCombinableToolResultForCall(
            $callBlock,
            $toolResultsByCallId,
            $consumedToolResultIds,
            $consumedToolCallIds,
        );
    }

    /**
     * @param array<string, true> $consumedToolCallIds
     */
    public function shouldSkipStandaloneToolResultInList(
        TranscriptBlock $block,
        array $consumedToolCallIds,
    ): bool {
        return $this->toolPresentationPolicy->shouldSkipStandaloneToolResultInList($block, $consumedToolCallIds);
    }

    /**
     * @param array<string, true> $consumedToolResultIds
     * @param array<string, true> $consumedToolCallIds
     */
    public function markToolResultConsumedForExchange(
        TranscriptBlock $resultBlock,
        array &$consumedToolResultIds,
        array &$consumedToolCallIds,
    ): void {
        $this->toolPresentationPolicy->markToolResultConsumedForExchange(
            $resultBlock,
            $consumedToolResultIds,
            $consumedToolCallIds,
        );
    }

    /**
     * ask_human often leaves an empty assistant markdown placeholder immediately before the Question block.
     */
    public function shouldSuppressEmptyAssistantPlaceholder(TranscriptBlock $block, ?TranscriptBlock $nextBlock): bool
    {
        return $this->toolPresentationPolicy->shouldSuppressEmptyAssistantPlaceholder($block, $nextBlock);
    }
}

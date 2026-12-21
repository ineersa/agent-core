<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * Renders edit-tool patch arguments as colored unified-diff lines inside ToolCall cards.
 */
final readonly class EditToolCallDiffRenderer
{
    public function __construct(
        private TranscriptLinePreviewService $linePreview = new TranscriptLinePreviewService(),
    ) {
    }

    public function buildPatchBodyWidget(
        string $patch,
        DefaultTheme $theme,
        TuiTranscriptConfig $displayConfig,
        TranscriptDisplayState $displayState,
    ): ?TextWidget {
        $rawLines = explode("\n", str_replace(["\r\n", "\r"], "\n", $patch));
        $preview = $this->linePreview->apply(
            $rawLines,
            $displayConfig->previews->diffLines,
            displayState: $displayState,
        );

        $coloredLines = [];
        foreach ($preview['lines'] as $line) {
            $coloredLines[] = $theme->color($this->colorForPatchLine($line), '    '.$line);
        }

        if (null !== $preview['ellipsis']) {
            $coloredLines[] = '    '.TranscriptPreviewEllipsis::style($theme, $preview['ellipsis'], ThemeColorEnum::DiffContext);
        }

        if ([] === $coloredLines) {
            return null;
        }

        return new TextWidget(implode("\n", $coloredLines));
    }

    private function colorForPatchLine(string $line): ThemeColorEnum
    {
        if (str_starts_with($line, '+') && !str_starts_with($line, '+++')) {
            return ThemeColorEnum::DiffAdded;
        }

        if (str_starts_with($line, '-') && !str_starts_with($line, '---')) {
            return ThemeColorEnum::DiffRemoved;
        }

        return ThemeColorEnum::DiffContext;
    }
}

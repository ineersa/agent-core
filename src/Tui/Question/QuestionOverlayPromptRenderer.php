<?php

declare(strict_types=1);

namespace Ineersa\Tui\Question;

use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Symfony\Component\Tui\Style\Padding;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\MarkdownWidget;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * Compact markdown prompt rendering for active HITL overlays (QuestionController).
 */
final class QuestionOverlayPromptRenderer
{
    public function buildPromptWidget(string $prompt, DefaultTheme $theme): MarkdownWidget
    {
        $mdWidget = new MarkdownWidget($prompt);
        // Prompt body uses the theme-owned Prompt color so it differs from answer rows.
        // Accent stays reserved for the compact header line.
        $mdWidget->setStyle(new Style(
            padding: Padding::from([0, 0, 0, 2]),
            color: $theme->getPalette()->get(ThemeColorEnum::Prompt),
        ));

        return $mdWidget;
    }

    public function buildIndentedHeader(string $text, DefaultTheme $theme): TextWidget
    {
        return new TextWidget(
            text: $theme->color(ThemeColorEnum::Accent, '  '.$text),
            truncate: false,
        );
    }

    public function buildIndentedHint(string $text, DefaultTheme $theme): TextWidget
    {
        return new TextWidget(
            text: $theme->muted('  '.$text),
            truncate: false,
        );
    }
}

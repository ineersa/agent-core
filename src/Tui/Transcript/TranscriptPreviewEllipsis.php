<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Symfony\Component\Tui\Style\Style;

/**
 * Styles collapsed-preview indicators (e.g. "… 113 more lines") as secondary italic text.
 *
 * Visible characters stay unchanged; only ANSI attributes are applied.
 */
final class TranscriptPreviewEllipsis
{
    /**
     * Private constructor — this class is not instantiable.
     */
    private function __construct()
    {
    }

    public static function style(DefaultTheme $theme, string $ellipsis, ThemeColorEnum $color = ThemeColorEnum::Muted): string
    {
        return (new Style(color: $theme->getPalette()->get($color), italic: true))->apply($ellipsis);
    }
}

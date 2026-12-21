<?php

declare(strict_types=1);

namespace Ineersa\Tui\Theme;

use Symfony\Component\Tui\Style\Style;

/**
 * Terminal UI theme backed by Symfony TUI styling primitives: applies
 * semantic {@see ThemeColorEnum} styling tokens to text with ANSI escape codes.
 *
 * Builds a per-color Style cache on first use for efficient lookup.
 * Falls back to unstyled text when a color token has no palette entry.
 *
 * Palette data flows through {@see ThemePalette} (loaded from YAML),
 * which maps {@see ThemeColorEnum} enum values to CSS-ish color specs.
 * This class translates those specs to ANSI via {@see Style::apply()}.
 */
final class DefaultTheme
{
    /** @var array<string, Style> Cache of built Style objects keyed by ThemeColorEnum->value */
    private array $styleCache = [];

    public function __construct(
        private readonly ThemePalette $palette,
    ) {
    }

    /**
     * Apply a semantic color to the given text.
     *
     * Returns ANSI-wrapped text ready for terminal display.
     * If no style is defined for the color, returns the text unmodified.
     *
     * @return string ANSI-styled text
     */
    public function color(ThemeColorEnum $color, string $text): string
    {
        return $this->buildStyleFor($color)->apply($text);
    }

    /* ───────── Convenience aliases ───────── */

    public function muted(string $text): string
    {
        return $this->color(ThemeColorEnum::Muted, $text);
    }

    public function success(string $text): string
    {
        return $this->color(ThemeColorEnum::Success, $text);
    }

    public function warning(string $text): string
    {
        return $this->color(ThemeColorEnum::Warning, $text);
    }

    public function error(string $text): string
    {
        return $this->color(ThemeColorEnum::Error, $text);
    }

    /**
     * Get the underlying palette for introspection and direct color resolution.
     *
     * Used by callers that need a raw color spec (e.g. for constructing
     * Symfony TUI Style objects) rather than ANSI-wrapped text.
     */
    public function getPalette(): ThemePalette
    {
        return $this->palette;
    }

    /* ───────── Internal ───────── */

    /**
     * Build (or retrieve from cache) a Style for a given ThemeColorEnum.
     */
    private function buildStyleFor(ThemeColorEnum $color): Style
    {
        return $this->styleCache[$color->value] ??= new Style(color: $this->palette->get($color));
    }
}

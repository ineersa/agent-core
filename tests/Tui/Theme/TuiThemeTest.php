<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Theme;

use Ineersa\Tui\Theme\ThemeColorEnum;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Theme\TuiTheme;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TuiTheme::class)]
final class TuiThemeTest extends TestCase
{
    public function testMissingPaletteKeyFallsBackToUnstyled(): void
    {
        $palette = new ThemePalette('sparse', [ThemeColorEnum::Accent->value => 'cyan']);
        $theme = new TuiTheme($palette);

        $plain = $theme->color(ThemeColorEnum::ThinkingMax, 'max-level');

        $this->assertSame('max-level', $plain);
    }
}

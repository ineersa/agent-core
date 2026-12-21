<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Symfony\Component\Yaml\Yaml;

/**
 * Theme-backed key/value coloring for tool argument YAML lines (display only).
 *
 * Keys use {@see ThemeColorEnum::ToolArgumentKey}; values use
 * {@see ThemeColorEnum::ToolArgumentValue} so theme YAML controls the contrast.
 */
final class ToolArgumentColoredFormatter
{
    /**
     * @param array<string, mixed> $arguments
     *
     * @return list<string> ANSI-colored lines (no leading indent; caller adds card indent)
     */
    public function formatColoredLines(array $arguments, DefaultTheme $theme): array
    {
        if ([] === $arguments) {
            return [];
        }

        $lines = [];
        foreach ($arguments as $key => $value) {
            $line = trim(Yaml::dump([$key => $value], inline: 1, indent: 2));
            if ('' !== $line) {
                $lines[] = $this->colorYamlLine($line, $theme);
            }
        }

        return $lines;
    }

    private function colorYamlLine(string $line, DefaultTheme $theme): string
    {
        if (preg_match('/^(\s*)([^:]+):(.*)$/u', $line, $matches)) {
            $indent = $matches[1];
            $key = $matches[2];
            $rest = $matches[3];

            return $indent
                .$theme->color(ThemeColorEnum::ToolArgumentKey, $key)
                .':'
                .$theme->color(ThemeColorEnum::ToolArgumentValue, $rest);
        }

        return $theme->color(ThemeColorEnum::ToolArgumentValue, $line);
    }
}

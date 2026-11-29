<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Symfony\Component\Yaml\Yaml;

/**
 * Result-body presentation facts for tool results.
 *
 * Owns whether a tool result was unsuccessful (error/cancel/timeout), its
 * display body text (including successful edit result compaction), and
 * truthiness of string/numeric meta flags. Consumed by the pairing policy's
 * candidate scoring and by {@see TranscriptToolRenderer}; pairing/suppression
 * decisions stay in {@see TranscriptToolPresentationPolicy}.
 */
final readonly class TranscriptToolResultFacts
{
    /**
     * Failure status controls pairing and successful-edit compaction, not expansion.
     * Projection also sets is_error for cancelled/timed_out; color keys off is_error.
     */
    public function toolResultIsUnsuccessful(TranscriptBlock $block): bool
    {
        return $this->metaIsTruthy($block->meta['is_error'] ?? false)
            || $this->metaIsTruthy($block->meta['cancelled'] ?? false)
            || $this->metaIsTruthy($block->meta['timed_out'] ?? false);
    }

    public function toolResultBodyText(TranscriptBlock $block): string
    {
        $map = $block->meta['structuredContent'] ?? null;
        if (\is_array($map)) {
            $structured = [] === $map ? '{}' : trim(Yaml::dump($map, 8, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
            $text = $block->meta['result'] ?? '';

            return \is_string($text) && '' !== $text ? $text."\n".$structured : $structured;
        }

        $result = $block->meta['result'] ?? null;
        if (\is_string($result) && '' !== $result) {
            return $this->compactSuccessfulEditWriteResultBody($block, $result);
        }
        if (\is_scalar($result) && '' !== (string) $result) {
            return (string) $result;
        }
        if (\is_array($result) || \is_object($result)) {
            return trim(Yaml::dump($result, 4, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
        }

        $text = $block->text;
        $toolName = $block->meta['tool_name'] ?? null;
        if (\is_string($toolName) && '' !== $toolName && $text === $toolName) {
            return '';
        }
        if ('Tool result' === $text) {
            return '';
        }

        return $text;
    }

    public function metaIsTruthy(mixed $value): bool
    {
        return true === $value || 1 === $value || '1' === $value;
    }

    private function compactSuccessfulEditWriteResultBody(TranscriptBlock $block, string $result): string
    {
        if ($this->toolResultIsUnsuccessful($block)) {
            return $result;
        }

        $toolName = $block->meta['tool_name'] ?? null;
        if (!\is_string($toolName) || 'edit' !== $toolName) {
            // write (and other) successful tool results are already compact status lines.
            return $result;
        }

        $marker = 'Updated file context:';
        $pos = strpos($result, $marker);
        if (false !== $pos) {
            return rtrim(substr($result, 0, $pos));
        }

        return $result;
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;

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
        $result = $block->meta['result'] ?? null;
        if (\is_string($result) && '' !== $result) {
            return $this->compactSuccessfulEditWriteResultBody($block, $result);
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

    /** @return array{output: string, label: string}|null */
    public function collapsedRetainedLog(TranscriptBlock $block): ?array
    {
        $log = $block->meta['details']['retained_log'] ?? null;
        if (!\is_string($log['tail'] ?? null) || !\is_int($log['exit_code'] ?? null)) {
            return null;
        }
        $exit = $log['exit_code'];
        $label = 'Retained log (Ctrl+O)';

        return ['output' => $log['tail'], 'label' => 0 === $exit ? $label : "Command failed with exit code {$exit}.\n".$label];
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

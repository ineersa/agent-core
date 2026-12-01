<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Tool\BashTool;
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
        if (\is_array($map) && BashTool::NAME === ($block->meta['tool_name'] ?? null)) {
            $bash = $this->bashBody($map);
            if (null !== $bash) {
                return $bash;
            }
        }
        $result = $block->meta['result'] ?? null;
        // Text renders the same result for the model; show structured content
        // only for results that have no text.
        if (null !== $map && !(\is_string($result) && '' !== $result)) {
            return [] === $map ? '{}' : trim(Yaml::dump($map, 8, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
        }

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

    /** @return array{output: string, label: string}|null */
    public function collapsedRetainedBashOutput(TranscriptBlock $block): ?array
    {
        $map = $block->meta['structuredContent'] ?? null;
        if (BashTool::NAME !== ($block->meta['tool_name'] ?? null) || !\is_array($map)
            || 'completed' !== ($map['state'] ?? null) || true !== ($map['output_truncated'] ?? null)
            || !\is_string($map['output_path'] ?? null) || !\is_string($map['output'] ?? null) || !\is_int($map['exit_code'] ?? null)) {
            return null;
        }
        $exit = $map['exit_code'];
        $label = 'Retained log (Ctrl+O)';

        return ['output' => $map['output'], 'label' => 0 === $exit ? $label : "Command failed with exit code {$exit}.\n".$label];
    }

    public function metaIsTruthy(mixed $value): bool
    {
        return true === $value || 1 === $value || '1' === $value;
    }

    /** @param array<string, mixed> $map */
    private function bashBody(array $map): ?string
    {
        $pid = $map['pid'] ?? null;
        if ('backgrounded' === ($map['state'] ?? null) && \is_int($pid)) {
            return "Command moved to background.\nPID: {$pid}";
        }
        $exit = $map['exit_code'] ?? null;
        $output = $map['output'] ?? null;
        if ('completed' !== ($map['state'] ?? null) || !\is_int($exit) || !\is_string($output)) {
            return null;
        }
        $body = 0 === $exit ? $output : "Command failed with exit code {$exit}.".('' === $output ? '' : "\n\nOutput:\n".$output);
        $path = $map['output_path'] ?? null;
        if (true === ($map['output_truncated'] ?? false) && \is_string($path)) {
            $body .= ('' === $body ? '' : "\n\n")."[Bash output truncated]\nRetained log: {$path}";
        }

        return $body;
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

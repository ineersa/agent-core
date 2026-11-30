<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\AgentCore\Domain\Message\MessageContentText;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Tool\BashTool;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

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
        if (\array_key_exists('result', $block->meta)) {
            $payload = $block->meta['result'];
            if (true === ($block->meta['result_is_content'] ?? false) && \is_array($payload)) {
                $text = MessageContentText::join($payload, textPartsOnly: true);
                $body = '' === $text && [] !== $payload
                    ? (new JsonEncoder())->encode($payload, 'json', ['json_encode_options' => \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_PRESERVE_ZERO_FRACTION])
                    : $this->compactSuccessfulEditWriteResultBody($block, $text);
            } elseif (\is_array($payload) && BashTool::NAME === ($block->meta['tool_name'] ?? null) && null !== $bash = $this->bashBody($payload)) {
                $body = $bash;
            } else {
                $body = \is_string($payload) ? $this->compactSuccessfulEditWriteResultBody($block, $payload) : (new JsonEncoder())->encode($payload, 'json', ['json_encode_options' => \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_PRESERVE_ZERO_FRACTION]);
            }
            $recovery = $block->meta['recovery'] ?? [];
            $hint = $recovery['hint'] ?? null;
            $retryable = $recovery['retryable'] ?? null;
            if (\is_string($hint) && '' !== $hint) {
                $body .= "\nHint: ".$hint;
            }
            if (true === $retryable) {
                $body .= "\nRetryable: yes";
            }

            return $body;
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
        $map = $block->meta['result'] ?? null;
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

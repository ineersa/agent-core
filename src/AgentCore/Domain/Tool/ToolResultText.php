<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Domain\Tool;

/** Text in a tool result must be UTF-8, independently of its storage format. */
final class ToolResultText
{
    // Root depth is zero; keys and leaves count too. Reserve ample headroom
    // for batch/event/transport envelopes outside this closed-data value.
    public const int MAX_DATA_DEPTH = 64;

    public const string FAILURE_MESSAGE = 'Tool call failed: its result contained malformed UTF-8.';

    public const string INSPECTION_FAILURE_MESSAGE = 'Tool call failed: its result could not be safely inspected.';

    /**
     * The text of a failed tool call: its message, then the hint and whether
     * to retry. A code_mode script's uncaught failure is rendered the same way.
     */
    public static function failure(string $error, ?string $hint, ?bool $retryable): string
    {
        return $error.(null !== $hint ? "\nHint: ".$hint : '').(true === $retryable ? "\nRetryable: yes" : '');
    }

    public static function isValid(mixed $value): bool
    {
        return null === self::failureMessage($value);
    }

    public static function failureMessage(mixed $value, int $depth = 0): ?string
    {
        if ($depth > self::MAX_DATA_DEPTH) {
            return self::INSPECTION_FAILURE_MESSAGE;
        }
        if (\is_string($value)) {
            return mb_check_encoding($value, 'UTF-8') ? null : self::FAILURE_MESSAGE;
        }
        if (null === $value || \is_bool($value) || \is_int($value)) {
            return null;
        }
        if (\is_float($value)) {
            return is_finite($value) ? null : self::INSPECTION_FAILURE_MESSAGE;
        }
        if (!\is_array($value)) {
            // Terminal data has no opaque objects, resources, serialization
            // hooks or hidden alternate representation. Producers convert
            // supported wrapper values explicitly before this boundary.
            return self::INSPECTION_FAILURE_MESSAGE;
        }
        foreach ($value as $key => $item) {
            $failure = self::failureMessage($key, $depth + 1)
                ?? self::failureMessage($item, $depth + 1);
            if (null !== $failure) {
                return $failure;
            }
        }

        return null;
    }

    public static function finalize(ToolResult $result): ToolResult
    {
        $failure = self::failureMessage($result->content) ?? self::failureMessage($result->details) ?? self::failureMessage($result->structuredContent);
        if (null === $failure) {
            return $result;
        }

        return new ToolResult(
            toolCallId: $result->toolCallId,
            toolName: $result->toolName,
            content: [['type' => 'text', 'text' => $failure]],
            details: ['retryable' => false],
            isError: true,
        );
    }
}

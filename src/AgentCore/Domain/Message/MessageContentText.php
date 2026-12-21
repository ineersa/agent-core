<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Domain\Message;

/** Model-facing text of message content parts. */
final class MessageContentText
{
    /**
     * @param array<mixed> $content
     * @param bool         $textPartsOnly when true, parts whose `type` is not `text` are skipped
     */
    public static function join(array $content, bool $textPartsOnly): string
    {
        $parts = [];
        foreach ($content as $part) {
            if (!\is_array($part)) {
                continue;
            }
            if ($textPartsOnly && 'text' !== ($part['type'] ?? null)) {
                continue;
            }
            $text = $part['text'] ?? null;
            if (\is_string($text) && '' !== $text) {
                $parts[] = $text;
            }
        }

        return implode("\n", $parts);
    }

    /**
     * Text of every `text` part, joined with $separator. Unlike {@see self::join()}, empty
     * text parts are kept, so the separators still mark their place.
     *
     * @param array<mixed> $content
     */
    public static function joinTextParts(array $content, string $separator): string
    {
        $parts = [];
        foreach ($content as $block) {
            if (\is_array($block) && isset($block['text']) && ('text' === ($block['type'] ?? null))) {
                $parts[] = (string) $block['text'];
            }
        }

        return implode($separator, $parts);
    }

    /**
     * Model-facing JSON text for a structured tool value. An empty array is the
     * empty map that structured results have always encoded as an object.
     */
    public static function structuredJson(mixed $value): string
    {
        return [] === $value
            ? '{}'
            : json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR);
    }
}

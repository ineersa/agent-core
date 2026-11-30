<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Infrastructure\Serialization;

/** Convert framework schema maps while preserving JSON objects in typed response bodies. */
final class ToolResponseJsonDocument
{
    public static function schemaArrays(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        if (!\is_array($value)) {
            return $value;
        }
        $typed = \is_string($value[ToolResponseNormalizer::TYPE_FIELD] ?? null);
        foreach ($value as $key => $child) {
            if (!$typed || !\in_array($key, ['result', 'tool_response'], true)) {
                $value[$key] = self::schemaArrays($child);
            }
        }

        return $value;
    }
}

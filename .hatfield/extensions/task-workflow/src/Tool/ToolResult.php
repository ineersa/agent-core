<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Tool;

use Ineersa\Hatfield\ExtensionApi\Tool\DTO\ToolResponseDTO;
use Ineersa\HatfieldExt\TaskWorkflow\DTO\GitHubTaskDTO;
use Ineersa\HatfieldExt\TaskWorkflow\DTO\PullRequestDTO;

/** Shared builder for native task-workflow results. */
final class ToolResult
{
    /** @param array<string, mixed> $details */
    public static function structured(array $details): ToolResponseDTO
    {
        return new ToolResponseDTO(structuredContent: self::normalizeDetails($details));
    }

    /** @param array<string, mixed> $details */
    public static function text(string $text, array $details = []): ToolResponseDTO
    {
        return self::structured(array_merge(['message' => $text], $details));
    }

    /**
     * @param array<string, mixed> $details
     *
     * @return array<string, mixed>
     */
    private static function normalizeDetails(array $details): array
    {
        $normalized = [];
        foreach ($details as $key => $value) {
            $normalized[$key] = self::normalizeValue($value);
        }

        return $normalized;
    }

    private static function normalizeValue(mixed $value): mixed
    {
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof GitHubTaskDTO || $value instanceof PullRequestDTO) {
            return self::normalizeDetails(get_object_vars($value));
        }

        if (\is_array($value)) {
            $normalized = [];
            foreach ($value as $key => $item) {
                $normalized[$key] = self::normalizeValue($item);
            }

            return $normalized;
        }

        return $value;
    }
}

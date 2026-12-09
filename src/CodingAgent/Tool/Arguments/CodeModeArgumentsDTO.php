<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\Arguments;

use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Arguments for the code_mode tool.
 */
final class CodeModeArgumentsDTO
{
    public const int DEFAULT_TIMEOUT_SECONDS = 1800;
    public const int DEFAULT_MEMORY_LIMIT_MB = 256;
    public const int MAX_MEMORY_LIMIT_MB = 1024;

    public function __construct(
        #[Schema(description: 'PHP function body.')]
        #[Assert\NotBlank(normalizer: 'trim', message: 'The "script" argument is required and must be a non-empty string.')]
        public readonly string $script,
        #[Schema(
            description: 'Total wall-clock seconds, including nested calls. Foreground default '.self::DEFAULT_TIMEOUT_SECONDS.', capped by the remaining parent budget. After background acceptance only an explicit timeout applies, measured from launch. Nested calls share the live deadline.',
            minimum: 1,
        )]
        #[Assert\Range(
            min: 1,
            minMessage: 'The "timeout_seconds" argument must be a positive integer.',
        )]
        public readonly ?int $timeout_seconds = null,
        #[Schema(
            description: 'PHP memory limit in MiB. Default '.self::DEFAULT_MEMORY_LIMIT_MB.'.',
            minimum: 1,
            maximum: self::MAX_MEMORY_LIMIT_MB,
        )]
        #[Assert\Range(
            min: 1,
            max: self::MAX_MEMORY_LIMIT_MB,
            notInRangeMessage: 'The "memory_limit_mb" argument must be an integer between {{ min }} and {{ max }}.',
        )]
        public readonly int $memory_limit_mb = self::DEFAULT_MEMORY_LIMIT_MB,
        #[Schema(description: 'Default false; true returns on acceptance and the result arrives on completion.')]
        public readonly bool $backgrounded = false,
    ) {
    }
}

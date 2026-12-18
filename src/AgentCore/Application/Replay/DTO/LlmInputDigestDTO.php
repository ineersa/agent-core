<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Replay\DTO;

use Ineersa\AgentCore\Application\Replay\LlmInputIneligibilityEnum;

/**
 * Digest of one prepared LLM input. Without a digest, `ineligibility` says why
 * the input cannot be rebuilt from canonical records.
 */
final readonly class LlmInputDigestDTO
{
    public function __construct(
        public int $version,
        public ?string $digest,
        public int $byteCount,
        public ?LlmInputIneligibilityEnum $ineligibility = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Domain\Coordination\DTO;

/** Identity and allocated sequences only. No execution or coordination payload. */
final readonly class VerifiedTransitionDTO
{
    /** @param list<int> $eventSequences */
    public function __construct(public string $identity, public string $runId, public array $eventSequences = [], public int $predecessorSequence = 0)
    {
    }
}

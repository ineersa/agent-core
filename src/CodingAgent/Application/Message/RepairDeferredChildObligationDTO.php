<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Application\Message;

/** One captured child-maintenance step for a parent repair intent. */
final readonly class RepairDeferredChildObligationDTO
{
    public function __construct(
        public string $lifecycleId,
        public int $parentTurnNo,
        /** The child to cancel; null reconciles the invocation and delivers its result or claimed interruption. */
        public ?string $childRunId = null,
    ) {
    }
}

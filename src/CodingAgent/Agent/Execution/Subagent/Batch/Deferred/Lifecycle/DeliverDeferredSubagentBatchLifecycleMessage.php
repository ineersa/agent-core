<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Wakes one deferred child invocation, whatever happened to it.
 */
final readonly class DeliverDeferredSubagentBatchLifecycleMessage
{
    public function __construct(
        #[Assert\NotBlank]
        public string $batchLifecycleId,
    ) {
    }
}

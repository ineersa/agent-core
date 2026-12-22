<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch;

/**
 * Preparation failed before the runtime start in this attempt.
 */
final class DeferredSubagentBatchPreparationFailure extends \RuntimeException
{
    public function __construct(
        \Throwable $previous,
    ) {
        parent::__construct('Deferred subagent batch child preparation failed.', 0, $previous);
    }
}

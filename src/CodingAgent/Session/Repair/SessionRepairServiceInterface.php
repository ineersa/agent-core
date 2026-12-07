<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session\Repair;

use Ineersa\CodingAgent\Runtime\Contract\RepairResult;

interface SessionRepairServiceInterface
{
    /** Saves and cuts an incomplete log tail; returns what was done, or null when the log ends cleanly. */
    public function cutIncompleteTail(string $runId, bool $apply): ?string;

    public function integrityRefusal(string $runId): ?RepairResult;

    /** @param list<object> $postCommitActions */
    public function repair(string $runId, bool $apply, string $commandId, array $postCommitActions = []): RepairResult;
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime;

use DateTimeImmutable as ImmutableDateTime;
use Ineersa\CodingAgent\Entity\BackgroundProcessRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Extension\ExtensionRecurringJobRegistry;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundChildStatusDTO;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundWorkDTO;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundWorkSnapshotDTO;

/** Read-only presentation over existing native ownership and operational rows. */
final readonly class BackgroundWorkSnapshotProvider
{
    public function __construct(
        private DeferredSubagentBatchRepository $batches,
        private BackgroundProcessRepository $processes,
        private ExtensionRecurringJobRegistry $recurringJobs,
    ) {
    }

    /** @param list<string> $observedChildRunIds */
    public function snapshot(string $rootRunId, ?int $observedProcessId = null, array $observedChildRunIds = [], bool $includeChildHistory = false): BackgroundWorkSnapshotDTO
    {
        $children = [];
        // Active rows discover new/resumed work. Exact observed identities get
        // their final terminal status; historical inventory is on demand only.
        foreach ($this->batches->findOwnedChildStatuses($rootRunId, $observedChildRunIds, $includeChildHistory) as $row) {
            $child = new BackgroundChildStatusDTO(
                (string) $row['child_run_id'], (string) $row['artifact_id'], (string) $row['agent_name'],
                (string) $row['task'], (string) $row['model'], (string) $row['reasoning'],
                (string) $row['status'], null !== $row['backgrounded_at'],
                (int) $row['latest_input_tokens'], (int) $row['context_window'],
                $row['agent_id'],
                null === $row['started_at'] ? null : new ImmutableDateTime((string) $row['started_at']),
                null === $row['terminal_completed_at'] ? null : new ImmutableDateTime((string) $row['terminal_completed_at']),
            );
            $children[] = $child;
        }
        $work = [];
        foreach ($this->processes->findOwnedBackgroundWork($rootRunId, $observedProcessId) as $row) {
            $runId = (string) $row['session_id'];
            $terminal = null !== $row['finished_at'];
            $status = !$terminal && 'stopped' === $row['status'] ? 'stopping' : (string) $row['status'];
            if ($runId === $rootRunId) {
                $owner = 'main run:'.$rootRunId;
            } else {
                $agentId = $row['owner_agent_id'];
                $owner = null === $agentId ? (string) $row['owner_name'] : \sprintf('%s agent_id:%s', $row['owner_name'], $agentId);
            }
            $work[] = new BackgroundWorkDTO(
                (string) $row['id'], 'bash', (string) $row['command'],
                $status, $terminal, [$runId], (int) $row['id'],
                null === $row['started_at'] ? null : new ImmutableDateTime((string) $row['started_at']),
                owner: $owner, pid: (int) $row['pid'],
            );
        }

        return new BackgroundWorkSnapshotDTO($children, $work, $this->recurringJobs->sessionSchedules($rootRunId));
    }
}

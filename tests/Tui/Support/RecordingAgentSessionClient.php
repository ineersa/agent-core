<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Support;

use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundWorkSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BashBackgroundCandidateDTO;
use Ineersa\CodingAgent\Runtime\Contract\RepairResult;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;

/** Records start/send/cancel for scenario tests. */
final class RecordingAgentSessionClient implements AgentSessionClient
{
    /** @var list<array{op: string, runId: ?string, command: ?UserCommand}> */
    public array $ops = [];

    /** @return list<BashBackgroundCandidateDTO> */
    public function foregroundBash(string $runId): array
    {
        return [];
    }

    /** @return list<never> */
    public function foregroundChildren(string $runId): array
    {
        return [];
    }

    public function backgroundWork(string $rootRunId, ?int $observedProcessId = null, array $observedChildRunIds = [], bool $includeChildHistory = false): BackgroundWorkSnapshotDTO
    {
        return new BackgroundWorkSnapshotDTO([], []);
    }

    public function stopBackgroundProcess(string $runId, int $recordId): bool
    {
        throw new \LogicException('Unexpected background stop.');
    }

    public function start(StartRunRequest $request): RunHandle
    {
        $this->ops[] = ['op' => 'start', 'runId' => null, 'command' => null];

        return new RunHandle('started-run');
    }

    public function acknowledgeBootstrap(array $cut): void
    {
    }

    public function cancelBootstrap(string $runId): void
    {
    }

    public function attach(string $runId, ?string $clientSystemPrompt = null, array $clientMcpServers = []): RunHandle
    {
        $this->ops[] = ['op' => 'attach', 'runId' => $runId, 'command' => null];

        return new RunHandle($runId);
    }

    public function send(string $runId, UserCommand $command): void
    {
        $this->ops[] = ['op' => 'send', 'runId' => $runId, 'command' => $command];
    }

    public function beginObservingChildRun(string $childRunId): void
    {
    }

    public function endObservingChildRun(string $childRunId): void
    {
    }

    public function events(string $runId, int $afterSeq = 0): iterable
    {
        return [];
    }

    /**
     * No-op shutdown: this spy owns no runtime to tear down.
     */
    public function shutdown(): void
    {
    }

    public function refreshMcpCatalog(string $runId, ?string $serverName = null): void
    {
    }

    public function cancel(string $runId): void
    {
        $this->ops[] = ['op' => 'cancel', 'runId' => $runId, 'command' => null];
    }

    public function shellExecute(string $command, string $sessionId, string $cwd): RunHandle
    {
        $this->ops[] = ['op' => 'shellExecute', 'runId' => $sessionId, 'command' => null];

        return new RunHandle($sessionId);
    }

    public function repair(string $runId, bool $apply = true): RepairResult
    {
        return new RepairResult(false, false, 'No repairable corruption detected.');
    }

    public function compact(string $runId, ?string $customInstructions = null): void
    {
        $this->ops[] = ['op' => 'compact', 'runId' => $runId, 'command' => null];
    }

    public function lastSend(): ?array
    {
        for ($i = \count($this->ops) - 1; $i >= 0; --$i) {
            if ('send' === $this->ops[$i]['op']) {
                return $this->ops[$i];
            }
        }

        return null;
    }
}

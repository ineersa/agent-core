<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundWorkSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BashBackgroundCandidateDTO;
use Ineersa\CodingAgent\Runtime\Contract\RepairResult;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\Listener\CompactCommandHandler;
use Ineersa\Tui\Runtime\RunActivityStateEnum;
use Ineersa\Tui\Runtime\TuiSessionState;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CompactCommandHandlerTest extends TestCase
{
    #[Test]
    public function returnsNoActiveSessionErrorWhenRunIdMissing(): void
    {
        $state = new TuiSessionState('compact-session');
        $handler = new CompactCommandHandler(new CompactCommandSpyClient(), $state);

        $result = $handler->handle(new SlashCommand('compact', '', '/compact'));

        $this->assertInstanceOf(TranscriptMessage::class, $result);
        $this->assertSame('No active session to compact.', $result->text);
        $this->assertSame('error', $result->style);
    }

    #[Test]
    public function dispatchesCompactAndReturnsRequestMessage(): void
    {
        $client = new CompactCommandSpyClient();
        $state = new TuiSessionState('compact-session');
        $state->handle = new RunHandle('run-123');
        $handler = new CompactCommandHandler($client, $state);

        $result = $handler->handle(new SlashCommand('compact', 'Focus on key points.', '/compact Focus on key points.'));

        $this->assertInstanceOf(TranscriptMessage::class, $result);
        $this->assertSame('Compaction requested.', $result->text);
        $this->assertSame('run-123', $client->lastCompactRunId);
        $this->assertSame('Focus on key points.', $client->lastCompactInstructions);
        $this->assertTrue($state->isCompacting);
    }

    #[Test]
    public function rejectsSecondCompactWhileInProgress(): void
    {
        $state = new TuiSessionState('compact-session');
        $state->handle = new RunHandle('run-123');
        $state->isCompacting = true;
        $state->activity = RunActivityStateEnum::Compacting;
        $handler = new CompactCommandHandler(new CompactCommandSpyClient(), $state);

        $result = $handler->handle(new SlashCommand('compact', '', '/compact'));

        $this->assertInstanceOf(TranscriptMessage::class, $result);
        $this->assertSame('Compaction already in progress.', $result->text);
        $this->assertSame('error', $result->style);
    }

    #[Test]
    public function resetsCompactingStateAndReturnsErrorWhenClientThrows(): void
    {
        $client = new CompactCommandSpyClient();
        $client->throwOnCompact = true;
        $state = new TuiSessionState('compact-session');
        $state->handle = new RunHandle('run-123');
        $handler = new CompactCommandHandler($client, $state);

        $result = $handler->handle(new SlashCommand('compact', '', '/compact'));

        $this->assertInstanceOf(TranscriptMessage::class, $result);
        $this->assertStringContainsString('Compaction failed:', $result->text);
        $this->assertSame('error', $result->style);
        $this->assertFalse($state->isCompacting);
    }
}

final class CompactCommandSpyClient implements AgentSessionClient
{
    public ?string $lastCompactRunId = null;
    public ?string $lastCompactInstructions = null;
    public bool $throwOnCompact = false;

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
        throw new \RuntimeException('Unexpected start()');
    }

    public function acknowledgeBootstrap(array $cut): void
    {
    }

    public function cancelBootstrap(string $runId): void
    {
    }

    public function attach(string $runId, ?string $clientSystemPrompt = null, array $clientMcpServers = []): RunHandle
    {
        throw new \RuntimeException('Unexpected attach()');
    }

    public function send(string $runId, UserCommand $command): void
    {
        throw new \RuntimeException('Unexpected send()');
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
        throw new \RuntimeException('Unexpected cancel()');
    }

    public function shellExecute(string $command, string $sessionId, string $cwd): RunHandle
    {
        throw new \RuntimeException('Unexpected shellExecute()');
    }

    public function repair(string $runId, bool $apply = true): RepairResult
    {
        return new RepairResult(false, false, 'No repairable corruption detected.');
    }

    public function compact(string $runId, ?string $customInstructions = null): void
    {
        if ($this->throwOnCompact) {
            throw new \RuntimeException('transport unavailable');
        }

        $this->lastCompactRunId = $runId;
        $this->lastCompactInstructions = $customInstructions;
    }
}

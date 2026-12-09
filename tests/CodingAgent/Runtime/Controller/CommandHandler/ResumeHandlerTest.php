<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\CommandHandler;

use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundWorkSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BashBackgroundCandidateDTO;
use Ineersa\CodingAgent\Runtime\Contract\RepairResult;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Controller\CommandHandler\ResumeHandler;
use Ineersa\CodingAgent\Runtime\Controller\Event\ControllerCommandEvent;
use Ineersa\CodingAgent\Runtime\Controller\SessionBootstrapDelivery;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeCommand;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Thesis: JSONL resume command must passive-attach only (no AgentCore Continue).
 */
#[CoversClass(ResumeHandler::class)]
final class ResumeHandlerTest extends IsolatedKernelTestCase
{
    protected function tearDown(): void
    {
        self::getContainer()->get(SessionBootstrapDelivery::class)->cancel();
        parent::tearDown();
    }

    public function testResumeJsonlCommandCallsAttachAndEmitsRunResumed(): void
    {
        $spy = new AttachSpySessionClient();
        $handler = new ResumeHandler($spy, self::getContainer()->get(SessionBootstrapDelivery::class));

        $emitted = [];
        $emit = static function (RuntimeEvent $event) use (&$emitted): void {
            $emitted[] = $event;
        };

        $command = new RuntimeCommand(
            id: 'cmd_resume_1',
            type: 'resume',
            runId: 'run-passive-attach',
        );

        $handler(new ControllerCommandEvent($command, $emit));

        $this->assertSame(['run-passive-attach'], $spy->attachRunIds);
        $this->assertCount(1, $emitted);
        $this->assertSame(RuntimeEventTypeEnum::RunResumed->value, $emitted[0]->type);
        $this->assertSame('run-passive-attach', $emitted[0]->runId);
        $this->assertSame('attached', $emitted[0]->payload['status'] ?? null);
    }

    public function testResumeHandsTheMcpServersAClientGaveToTheClientThatAttaches(): void
    {
        $spy = new AttachSpySessionClient();
        $handler = new ResumeHandler($spy, self::getContainer()->get(SessionBootstrapDelivery::class));
        $servers = [['name' => 'echo', 'command' => 'php', 'args' => ['server.php']]];
        $command = new RuntimeCommand(
            id: 'cmd_resume_servers',
            type: 'resume',
            runId: 'run-with-servers',
            payload: ['mcp_servers' => $servers],
        );

        $handler(new ControllerCommandEvent($command, static function (RuntimeEvent $event): void {}));

        $this->assertSame(['run-with-servers'], $spy->attachRunIds);
        $this->assertSame([$servers], $spy->serversAttached);
    }

    public function testEmitsProtocolErrorWhenRunIdMissing(): void
    {
        $spy = new AttachSpySessionClient();
        $handler = new ResumeHandler($spy, self::getContainer()->get(SessionBootstrapDelivery::class));

        $emitted = [];
        $emit = static function (RuntimeEvent $event) use (&$emitted): void {
            $emitted[] = $event;
        };

        $command = new RuntimeCommand(id: 'cmd_2', type: 'resume', runId: '');
        $handler(new ControllerCommandEvent($command, $emit));

        $this->assertSame([], $spy->attachRunIds);
        $this->assertCount(1, $emitted);
        $this->assertSame(RuntimeEventTypeEnum::ProtocolError->value, $emitted[0]->type);
    }
}

/**
 * @internal test helper
 */
final class AttachSpySessionClient implements AgentSessionClient
{
    /** @var list<string> */
    public array $attachRunIds = [];
    /** @var list<list<array<string, mixed>>> The MCP servers each attach was given */
    public array $serversAttached = [];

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
        $this->attachRunIds[] = $runId;
        $this->serversAttached[] = $clientMcpServers;

        return new RunHandle(runId: $runId, status: 'attached', bootstrapRequestId: 'fixture-attach');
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
        throw new \RuntimeException('Unexpected compact()');
    }
}

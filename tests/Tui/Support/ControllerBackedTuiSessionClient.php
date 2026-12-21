<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Support;

use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\CodingAgent\Application\Message\SelectHistoryEntry;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundWorkSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Contract\RepairResult;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapDescriptorDTO;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapSpoolStore;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapTransfer;
use Ineersa\CodingAgent\Tests\Support\RecordingRuntimeEventSink;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Test-only TUI client that stands in for the controller pipe inside one kernel.
 *
 * Attach and send go through the controller's own client; maintenance replies are
 * read from the sink the test gave SessionMaintenanceHandler, and the bootstrap
 * frames from the real spool transfer, in the order the controller publishes them.
 * Only what TUI history and bootstrap tests use is supported.
 */
final class ControllerBackedTuiSessionClient implements AgentSessionClient
{
    private ?string $bootstrapRequestId = null;
    private ?string $bootstrapRunId = null;
    private ?SessionBootstrapDescriptorDTO $bootstrapDescriptor = null;
    /** @var \Generator<int, RuntimeEvent>|null */
    private ?\Generator $bootstrapStream = null;
    private bool $bootstrapEnded = false;

    public function __construct(
        private readonly InProcessAgentSessionClient $controller,
        private readonly RecordingRuntimeEventSink $sink,
        private readonly MessageBusInterface $commandBus,
        private readonly EventStoreInterface $eventStore,
        private readonly RuntimeEventMapper $mapper,
        private readonly SessionBootstrapSpoolStore $bootstrapSpools,
        private readonly SessionBootstrapTransfer $bootstrapTransfer,
    ) {
    }

    public function attach(string $runId, ?string $clientSystemPrompt = null, array $clientMcpServers = []): RunHandle
    {
        $handle = $this->controller->attach($runId, $clientSystemPrompt, $clientMcpServers);
        $this->bootstrapRequestId = $handle->bootstrapRequestId;
        $this->bootstrapRunId = $runId;
        $this->bootstrapDescriptor = null;
        $this->bootstrapStream = null;
        $this->bootstrapEnded = false;

        return $handle;
    }

    public function acknowledgeBootstrap(array $cut): void
    {
        $descriptor = SessionBootstrapDescriptorDTO::fromArray($cut);
        if (!$this->bootstrapEnded || null === $this->bootstrapDescriptor || $descriptor->toArray() !== $this->bootstrapDescriptor->toArray()) {
            throw new \RuntimeException('Bootstrap acknowledgement is stale or incomplete.');
        }
        $this->bootstrapSpools->acknowledge($descriptor);
        $this->bootstrapEnded = false;
        $this->bootstrapStream = $this->bootstrapTransfer->catchUp($descriptor);
    }

    public function cancelBootstrap(string $runId): void
    {
        if ($this->bootstrapRunId !== $runId) {
            return;
        }
        $this->bootstrapStream = null;
        $this->bootstrapDescriptor = null;
        $this->bootstrapRequestId = null;
        $this->bootstrapRunId = null;
        $this->bootstrapEnded = false;
        $this->bootstrapSpools->cancel($runId);
    }

    public function send(string $runId, UserCommand $command): void
    {
        if (UserCommandTypeEnum::SelectHistoryTurn === $command->type) {
            // As SelectHistoryTurnHandler does in the controller.
            $this->commandBus->dispatch(new SelectHistoryEntry($runId, (int) ($command->payload['turn_no'] ?? 0), Uuid::v4()->toRfc4122(), (string) ($command->payload['role'] ?? 'user')));

            return;
        }
        $this->controller->send($runId, $command);
    }

    public function events(string $runId, int $afterSeq = 0): iterable
    {
        foreach ($this->sink->drain($runId) as $event) {
            if (null !== $this->bootstrapRequestId && $runId === $this->bootstrapRunId) {
                if ('bootstrap.available' === $event->type && ($event->payload['request_id'] ?? null) === $this->bootstrapRequestId) {
                    $this->bootstrapDescriptor = SessionBootstrapDescriptorDTO::fromArray($event->payload);
                    $this->bootstrapStream = $this->bootstrapTransfer->frames($this->bootstrapDescriptor);
                    yield $event;
                }
                continue;
            }
            yield $event;
        }

        if ($runId === $this->bootstrapRunId) {
            $stream = $this->bootstrapStream;
            if (null !== $stream) {
                foreach ($stream as $event) {
                    if ('bootstrap.end' === $event->type) {
                        $this->bootstrapEnded = true;
                    } elseif ('session.ready' === $event->type) {
                        $this->bootstrapRequestId = null;
                        $this->bootstrapRunId = null;
                        $this->bootstrapDescriptor = null;
                    }
                    yield $event;
                }
                if ($this->bootstrapStream === $stream) {
                    $this->bootstrapStream = null;
                }
            }

            return;
        }

        $cut = $this->eventStore->latestSequenceFor($runId);
        if (null === $cut) {
            return;
        }
        foreach ($this->eventStore->rangeFor($runId, $afterSeq + 1, $cut) as $runEvent) {
            $runtimeEvent = $this->mapper->toRuntimeEvent($runEvent);
            if (null !== $runtimeEvent) {
                yield $runtimeEvent;
            }
        }
    }

    public function start(StartRunRequest $request): RunHandle
    {
        throw new \LogicException('Unexpected start().');
    }

    public function foregroundBash(string $runId): array
    {
        return [];
    }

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
        throw new \LogicException('Unexpected stopBackgroundProcess().');
    }

    public function beginObservingChildRun(string $childRunId): void
    {
    }

    public function endObservingChildRun(string $childRunId): void
    {
    }

    public function cancel(string $runId): void
    {
        $this->controller->cancel($runId);
    }

    public function shellExecute(string $command, string $sessionId, string $cwd): RunHandle
    {
        throw new \LogicException('Unexpected shellExecute().');
    }

    public function compact(string $runId, ?string $customInstructions = null): void
    {
        $this->controller->compact($runId, $customInstructions);
    }

    public function repair(string $runId, bool $apply = true): RepairResult
    {
        throw new \LogicException('Unexpected repair().');
    }

    public function shutdown(): void
    {
    }

    public function refreshMcpCatalog(string $runId, ?string $serverName = null): void
    {
        throw new \LogicException('Unexpected refreshMcpCatalog().');
    }
}

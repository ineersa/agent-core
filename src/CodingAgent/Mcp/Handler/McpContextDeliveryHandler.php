<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Handler;

use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Pipeline\RunMessageProcessor;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\CodingAgent\Agent\Artifact\OwnedRunIdsProvider;
use Ineersa\CodingAgent\Mcp\Context\McpContextBuilder;
use Ineersa\CodingAgent\Mcp\DTO\DeliverMcpContextDTO;
use Ineersa\CodingAgent\Runtime\Messenger\OwnerRunInitializationMiddleware;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/** Lifecycle-only producer; admission, persistence and safe-boundary delivery remain in the mailbox. */
#[AsMessageHandler(bus: 'agent.command.bus')]
final readonly class McpContextDeliveryHandler
{
    public function __construct(
        private RunLockManager $locks,
        private OwnerRunInitializationMiddleware $initialization,
        private ActiveRunContextInterface $runs,
        private RunMessageProcessor $processor,
        private CommandStoreInterface $commands,
        private EventStoreInterface $events,
        private OwnedRunIdsProvider $ownedRuns,
        private McpContextBuilder $builder,
    ) {
    }

    public function __invoke(DeliverMcpContextDTO $request): void
    {
        foreach ($this->ownedRuns->forOwner($request->runId()) as $runId) {
            // Reservations without canonical history are not started children.
            // Their launch builder will supply context using the current catalog.
            if (null === $this->events->latestSequenceFor($runId)) {
                continue;
            }
            $this->locks->synchronized($runId, function () use ($runId, $request): void {
                $this->initialization->initializeForOwner($runId, $request);
                $state = $this->runs->requireLoaded($runId);
                try {
                    if (null === $state->model) {
                        return;
                    }
                    $previous = null;
                    for ($index = \count($state->messages) - 1; $index >= 0; --$index) {
                        if (McpContextBuilder::isSnapshot($state->messages[$index])) {
                            $previous = $state->messages[$index];
                            break;
                        }
                    }
                    // A repeated lifecycle delivery may precede mailbox consumption.
                    // Compare against its latest queued snapshot as well as retained history.
                    foreach ($this->commands->pending($runId) as $pending) {
                        if (CoreCommandKind::AppendMessage !== $pending->kind) {
                            continue;
                        }
                        $message = AgentMessage::fromPayload($pending->payload['message'] ?? []);
                        if (null !== $message && McpContextBuilder::isSnapshot($message)) {
                            $previous = $message;
                        }
                    }
                    $snapshot = $this->builder->forRun($runId);
                    if (null === $snapshot && null === $previous) {
                        return;
                    }
                    $snapshot ??= McpContextBuilder::withdrawal();
                    if ($snapshot->content === $previous?->content) {
                        return;
                    }
                    $identity = 'mcp-context-'.Uuid::v7()->toRfc4122();
                    $this->processor->process('mcp_context', new ApplyCommand(
                        $runId, $state->turnNo, $identity, 1, $identity, CoreCommandKind::AppendMessage,
                        ['message' => $snapshot->toArray(), 'passive' => true],
                    ));
                } finally {
                    // This lifecycle visit must not retain completed child state in the owner.
                    if (null !== $state->parentRunId && $state->status->isTerminal()) {
                        $this->runs->release($runId);
                    }
                }
            });
        }
    }
}

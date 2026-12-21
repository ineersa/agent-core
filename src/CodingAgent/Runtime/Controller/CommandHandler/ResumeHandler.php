<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Controller\CommandHandler;

use Ineersa\CodingAgent\Runtime\Controller\Event\ControllerCommandEvent;
use Ineersa\CodingAgent\Runtime\Controller\SessionBootstrapDelivery;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Handles JSONL resume commands via Symfony EventDispatcher.
 *
 * Passive attach only: scopes the controller client to the run and emits
 * run.resumed. Does not dispatch AgentCore Continue.
 */
#[AsEventListener(event: ControllerCommandEvent::NAME_PREFIX.'resume')]
final readonly class ResumeHandler
{
    public function __construct(
        private readonly InProcessAgentSessionClient $client,
        private readonly SessionBootstrapDelivery $bootstrap,
    ) {
    }

    public function __invoke(ControllerCommandEvent $event): void
    {
        $command = $event->command;
        $runId = $command->runId ?? '';
        if ('' === $runId) {
            $event->emit(new RuntimeEvent(
                type: RuntimeEventTypeEnum::ProtocolError->value,
                runId: '',
                seq: 0,
                payload: ['error' => 'resume requires runId'],
            ));

            return;
        }

        // Gate before owner attach can publish cancellation/context events.
        $this->bootstrap->begin($runId, $command->id);
        try {
            // The MCP servers a front-end gave the session are handed over again: no file of Hatfield's keeps them.
            $handle = $this->client->attach($runId, clientMcpServers: \is_array($command->payload['mcp_servers'] ?? null) ? array_values($command->payload['mcp_servers']) : []);
            if (null === $handle->bootstrapRequestId) {
                throw new \LogicException('Controller attach requires a correlated bootstrap request.');
            }
            $this->bootstrap->expect($handle->bootstrapRequestId);
        } catch (\Throwable $exception) {
            $this->bootstrap->cancel();
            throw $exception;
        }

        $event->emit(new RuntimeEvent(
            type: RuntimeEventTypeEnum::RunResumed->value,
            runId: $handle->runId,
            seq: 0,
            payload: ['status' => $handle->status],
        ));

        // Events are NOT iterated here — they arrive through the controller's
        // periodic EventStore drain and publish transport poller (ASYNC-05).
    }
}

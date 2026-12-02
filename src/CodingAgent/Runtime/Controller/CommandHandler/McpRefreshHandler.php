<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Controller\CommandHandler;

use Ineersa\CodingAgent\Mcp\McpSessionLifecycleDispatcher;
use Ineersa\CodingAgent\Mcp\Message\McpRefreshCatalogCommand;
use Ineersa\CodingAgent\Runtime\Controller\Event\ControllerCommandEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Handles JSONL mcp_refresh commands from the parent TUI/controller process.
 *
 * Dispatches {@see McpRefreshCatalogCommand}
 * onto agent.command.bus so the mcp consumer reconnects and rewrites the
 * session catalog. Does not wait for discovery to finish.
 */
#[AsEventListener(event: ControllerCommandEvent::NAME_PREFIX.'mcp_refresh')]
final readonly class McpRefreshHandler
{
    public function __construct(
        private readonly McpSessionLifecycleDispatcher $mcpDispatcher,
        private readonly ValidatorInterface $validator,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function __invoke(ControllerCommandEvent $event): void
    {
        $runId = $event->command->runId ?? '';
        if ('' === $runId) {
            $event->emit(new RuntimeEvent(
                type: RuntimeEventTypeEnum::ProtocolError->value,
                runId: '',
                seq: 0,
                payload: ['error' => 'mcp_refresh requires runId'],
            ));

            return;
        }

        $serverName = $event->command->payload['serverName'] ?? null;
        $violations = $this->validator->validate($event->command->payload, new Assert\Collection([
            'serverName' => new Assert\Optional([new Assert\Sequentially([
                new Assert\Type('string'),
                new Assert\NotBlank(normalizer: 'trim'),
            ])]),
        ]));
        if (\count($violations) > 0) {
            $event->emit(new RuntimeEvent(
                type: RuntimeEventTypeEnum::ProtocolError->value,
                runId: $runId,
                seq: 0,
                payload: ['error' => 'mcp_refresh '.$violations->get(0)->getPropertyPath().': '.$violations->get(0)->getMessage()],
            ));

            return;
        }

        $this->logger->info('Handling mcp_refresh command', [
            'component' => 'McpRefreshHandler',
            'event_type' => 'mcp_refresh.dispatch',
            'run_id' => $runId,
            'session_id' => $runId,
        ]);

        $this->mcpDispatcher->dispatchRefresh($runId, \is_string($serverName) ? $serverName : null, $event->command->id);
    }
}

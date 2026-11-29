<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension;

use Ineersa\AgentCore\Application\Pipeline\RunMessageProcessor;
use Ineersa\CodingAgent\Extension\DTO\DeliverOwnerNotificationDTO;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'agent.command.bus')]
final readonly class OwnerNotificationMessageHandler
{
    public function __construct(private RunMessageProcessor $processor)
    {
    }

    public function __invoke(DeliverOwnerNotificationDTO $message): void
    {
        $this->processor->process('extension_notification', $message);
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension\DTO;

use Ineersa\AgentCore\Domain\Message\AbstractAgentBusMessage;
use Ineersa\Hatfield\ExtensionApi\Session\OwnerNotificationDTO;

final readonly class DeliverOwnerNotificationDTO extends AbstractAgentBusMessage
{
    public function __construct(public OwnerNotificationDTO $notification)
    {
        $key = 'extension-notification:'.hash('sha256', $notification->identity);
        parent::__construct($notification->runId, 0, $key, 1, $key);
    }
}

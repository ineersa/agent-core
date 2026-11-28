<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Application\AgentCommunication\DTO;

use Ineersa\AgentCore\Domain\Message\AbstractAgentBusMessage;
use Ineersa\Hatfield\ExtensionApi\Session\ExternalAgentMessageDTO;

final readonly class DeliverExternalAgentMessageDTO extends AbstractAgentBusMessage
{
    public string $identity;

    public function __construct(public ExternalAgentMessageDTO $message)
    {
        $this->identity = 'external-agent-'.hash('sha256', $message->source."\0".$message->messageId);
        parent::__construct($message->runId, 0, $this->identity, 1, $this->identity);
    }
}

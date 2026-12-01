<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\DTO;

use Ineersa\AgentCore\Domain\Message\AbstractAgentBusMessage;

/** Requests lifecycle-boundary delivery against the latest catalog, never a captured stale body. */
final readonly class DeliverMcpContextDTO extends AbstractAgentBusMessage
{
    public function __construct(string $runId)
    {
        parent::__construct($runId, 0, 'mcp-context', 1, '');
    }
}

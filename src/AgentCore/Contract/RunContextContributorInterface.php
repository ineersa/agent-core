<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Contract;

use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Run\RunState;

/** Supplies a new context message at a safe turn boundary, never edits prior messages. */
interface RunContextContributorInterface
{
    public function contextMessage(RunState $state): ?AgentMessage;
}

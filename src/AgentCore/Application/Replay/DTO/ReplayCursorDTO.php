<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Replay\DTO;

use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Run\RunState;

/**
 * Mutable replay position owned by one caller. The reducer appends to the
 * collections in place, so `state` carries stale copies of them until
 * RunStateReducer::finishReplay() combines both into a RunState.
 */
final class ReplayCursorDTO
{
    /**
     * @param list<AgentMessage>            $messages
     * @param array<string, bool>           $pendingToolCalls
     * @param array<string, ToolCallResult> $completedToolResultsByCallId
     */
    public function __construct(
        public RunState $state,
        public array $messages = [],
        public array $pendingToolCalls = [],
        public array $completedToolResultsByCallId = [],
    ) {
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Application\Pipeline;

use Ineersa\AgentCore\Contract\Extension\EssentialAfterTurnHookInterface;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitHookContext;
use Ineersa\CodingAgent\Application\Message\DeferredAfterTurnCoordinationDTO;
use Ineersa\CodingAgent\Application\Message\DTO\RefreshCodeModeRuntimeContextDTO;
use Ineersa\CodingAgent\Config\CodeModeConfig;

/**
 * At the end of a turn, asks for a code_mode_runtime refresh: MCP discovery that finished during the
 * turn could not refresh it then. SessionMaintenanceHandler decides under the owner lock, and writes
 * only when the listed functions changed.
 */
final readonly class CodeModeRuntimeContextRefreshHookSubscriber implements EssentialAfterTurnHookInterface
{
    public function __construct(private CodeModeConfig $codeMode)
    {
    }

    public function prepareAfterTurnCommit(AfterTurnCommitHookContext $context, int $predecessorSequence): array
    {
        // A commit with effects or a run still working is not the end of a turn.
        if (!$this->codeMode->enabled || $context->effectsCount > 0 || !$context->runState->status->isTerminal()) {
            return [];
        }

        return [new DeferredAfterTurnCoordinationDTO($context->runId, $predecessorSequence, new RefreshCodeModeRuntimeContextDTO($context->runId))];
    }
}

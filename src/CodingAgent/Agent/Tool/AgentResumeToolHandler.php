<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionOutcome;
use Ineersa\CodingAgent\Agent\Execution\AgentResumeExecutionService;
use Ineersa\CodingAgent\Tool\DTO\AgentResumeArgumentsDTO;
use Ineersa\CodingAgent\Tool\ToolRuntime;
use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;

/**
 * Execution handler for the `agent_resume` tool.
 */
final class AgentResumeToolHandler
{
    public const string NAME = 'agent_resume';

    public const string DESCRIPTION_TEMPLATE = 'Resume a completed, failed or cancelled child with retained context. Requires the child\'s agent_id. Only the current parent\'s own children are eligible, including those launched before a parent /resume.';

    public function __construct(
        private readonly StackToolExecutionContextAccessor $contextAccessor,
        private readonly ToolRuntime $toolRuntime,
        /** @var \Closure(): AgentResumeExecutionService resolved only on invoke */
        private readonly \Closure $executionService,
    ) {
    }

    public function __invoke(
        #[MapToolArguments]
        AgentResumeArgumentsDTO $arguments,
    ): DeferredToolCompletionOutcome {
        return $this->toolRuntime->run(function () use ($arguments): DeferredToolCompletionOutcome {
            $context = $this->contextAccessor->current();
            if (null === $context) {
                throw new ToolCallException('The agent_resume tool requires an active parent run context.', retryable: false);
            }

            $parentRunId = $context->runId();
            if ('' === $parentRunId) {
                throw new ToolCallException('agent_resume requires a valid parent run ID.', retryable: false);
            }

            return ($this->executionService)()->resume($parentRunId, $arguments);
        });
    }
}

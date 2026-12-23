<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Tool;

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
        private readonly ToolRuntime $toolRuntime,
        /** @var \Closure(): AgentResumeExecutionService resolved only on invoke */
        private readonly \Closure $executionService,
    ) {
    }

    public function __invoke(
        #[MapToolArguments]
        AgentResumeArgumentsDTO $arguments,
    ): DeferredToolCompletionOutcome {
        return $this->toolRuntime->run(fn (): DeferredToolCompletionOutcome => ($this->executionService)()->resume($arguments));
    }
}

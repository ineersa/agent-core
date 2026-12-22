<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Tool;

use Ineersa\AgentCore\Contract\Tool\ChildLaunchToolName;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionOutcome;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchService;
use Ineersa\CodingAgent\Tool\DTO\SubagentArgumentsDTO;
use Ineersa\CodingAgent\Tool\ToolRuntime;
use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;

/**
 * Execution handler for the `subagent` tool.
 *
 * Resolves the launch service only at invocation time through a lazy
 * service closure so ToolRegistry can register the tool definition without
 * constructing the heavy subagent execution graph at container compile time.
 */
final class SubagentToolHandler
{
    public const string NAME = ChildLaunchToolName::SUBAGENT;

    public const string DESCRIPTION = 'Launch one child from an agent definition. Results identify its actual model and reasoning level.';

    public function __construct(
        private readonly ToolRuntime $toolRuntime,
        /** @var \Closure(): DeferredSubagentBatchLaunchService resolved only on invoke */
        private readonly \Closure $launchService,
    ) {
    }

    public function __invoke(
        #[MapToolArguments]
        SubagentArgumentsDTO $arguments,
    ): DeferredToolCompletionOutcome {
        return $this->toolRuntime->run(fn (): DeferredToolCompletionOutcome => ($this->launchService)()->launch(
            agentName: trim($arguments->agent),
            task: trim($arguments->task),
            model: $arguments->model,
            reasoning: $arguments->reasoning,
        ));
    }
}

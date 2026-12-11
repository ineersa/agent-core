<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\CodingAgent\Agent\Tool\AgentCancelTool;
use Ineersa\CodingAgent\Agent\Tool\AgentResumeToolHandler;
use Ineersa\CodingAgent\Agent\Tool\AgentRetrieveTool;
use Ineersa\CodingAgent\Agent\Tool\AgentSteerTool;
use Ineersa\CodingAgent\Agent\Tool\NotifyParentTool;
use Ineersa\CodingAgent\Agent\Tool\SubagentToolHandler;

/**
 * Narrows the provider-facing tool surface on the `cli` surface.
 *
 * With bash in the set, the model sees only CLI_DIRECT_TOOLS; every other tool,
 * MCP and extension tools included, stays in the execution allowlist, where the
 * hatfield CLI reaches it from bash. The file tools leave both lists: bash does
 * their work. Without bash there is no CLI, so the set is unchanged, as it is on
 * the `direct` surface.
 */
final readonly class ToolSurfaceToolSetResolver implements ToolSetResolverInterface
{
    /** The provider tools of the `cli` surface: bash, and the tools a bash call cannot stand in for. */
    public const array CLI_DIRECT_TOOLS = [
        BashTool::NAME,
        AskHumanTool::NAME,
        ViewImageTool::NAME,
        SubagentToolHandler::NAME,
        AgentResumeToolHandler::NAME,
        AgentSteerTool::NAME,
        AgentRetrieveTool::NAME,
        AgentCancelTool::NAME,
        NotifyParentTool::NAME,
    ];

    /** Not part of a `cli` run with bash at all: bash reads and writes files. */
    private const array FILE_TOOLS = [ReadFileTool::NAME, WriteFileTool::NAME, EditFileTool::NAME];

    public function __construct(
        private ToolSetResolverInterface $inner,
        private ToolFilterRuntimeConfig $toolFilters,
    ) {
    }

    public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
    {
        // Child scope may use provider-visible names to intersect its extension allowlist.
        // The narrowing is a presentation decision and must run after that authorization step.
        return $this->narrow($this->inner->resolve($toolsRef, $turnNo, $runId));
    }

    /**
     * The surface's narrowing of a resolved set. A run's system prompt applies it too, so its
     * tool list matches the tools its requests declare.
     */
    public function narrow(ActiveToolSet $active): ActiveToolSet
    {
        if (!$this->cliWithBash($active)) {
            return $active;
        }

        return new ActiveToolSet(
            toolNames: array_values(array_intersect($active->toolNames, self::CLI_DIRECT_TOOLS)),
            allowListNames: array_values(array_diff($active->allowListNames, self::FILE_TOOLS)),
            executionModes: array_diff_key($active->executionModes, array_flip(self::FILE_TOOLS)),
            timeoutSeconds: array_diff_key($active->timeoutSeconds, array_flip(self::FILE_TOOLS)),
        );
    }

    /** Whether a set is a `cli` run with bash: one whose model works through bash and the hatfield CLI. */
    private function cliWithBash(ActiveToolSet $active): bool
    {
        return ToolSurfaceModeEnum::Cli === $this->toolFilters->surface && \in_array(BashTool::NAME, $active->toolNames, true);
    }
}

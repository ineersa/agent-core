<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Prompt;

use Ineersa\Hatfield\ExtensionApi\Prompt\PromptContributorInterface;

final readonly class WorkflowPrompt implements PromptContributorInterface
{
    public function __construct(private string $primaryRoot, private string $repository, private string $cwd)
    {
    }

    public function contribute(): string
    {
        return "## Task workflow\n\nRepository: ".$this->repository."\nPrimary checkout: ".($this->primaryRoot === $this->cwd ? 'working directory' : $this->primaryRoot)."\n\n"
            ."The issue body holds current requirements, plan, decisions, test plan and actual QA; no execution logs or agent metadata.\n"
            ."Workflow status defines task state; closing an issue does not finalize local work.\n"
            ."Task tools, transitions, commits, reviews and PRs are restricted to this session's top-level agent, including a lead-assigned worker. Its subagents are excluded.\n"
            ."Task progression is limited by the user's authorized endpoint and project review requirements. Completion requires confirmed cleanup and workspace removal.\n"
            ."The `task-workflow` skill is the procedure for task work.\n";
    }
}

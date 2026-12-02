<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\DTO;

use Ineersa\HatfieldExt\TaskWorkflow\Settings\TaskWorkflowSettings;
use Ineersa\HatfieldExt\TaskWorkflow\Store\GitHubTaskStore;
use Ineersa\HatfieldExt\TaskWorkflow\Worktree\WorkspaceStateStore;

final readonly class TaskProjectDTO
{
    public function __construct(
        public GitHubTaskStore $store,
        public WorkspaceStateStore $states,
        public TaskWorkflowSettings $settings,
    ) {
    }
}

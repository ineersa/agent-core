<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Settings;

use Ineersa\Hatfield\ExtensionApi\Exec\ExecInterface;
use Ineersa\HatfieldExt\TaskWorkflow\Claude\HatfieldSettingsReader;
use Ineersa\HatfieldExt\TaskWorkflow\DTO\TaskProjectDTO;
use Ineersa\HatfieldExt\TaskWorkflow\Exception\TaskProjectNotConfiguredException;
use Ineersa\HatfieldExt\TaskWorkflow\Exception\TaskProjectNotGitException;
use Ineersa\HatfieldExt\TaskWorkflow\Exception\TaskProjectRepositoryMismatchException;
use Ineersa\HatfieldExt\TaskWorkflow\Exec\GitExecutor;
use Ineersa\HatfieldExt\TaskWorkflow\Store\GitHubTaskStore;
use Ineersa\HatfieldExt\TaskWorkflow\Tool\InvocationControl;
use Ineersa\HatfieldExt\TaskWorkflow\Worktree\WorkspaceStateStore;
use Ineersa\HatfieldExt\TaskWorkflow\Worktree\WorktreeManager;

final readonly class TaskProjectResolver
{
    public function __construct(private ExecInterface $exec, private string $callerRoot)
    {
    }

    public function resolve(string $project, ?string $reference = null, ?InvocationControl $control = null): TaskProjectDTO
    {
        $git = new GitExecutor($this->exec);
        try {
            $primary = (new WorktreeManager($git))->primaryRoot($project, $control);
        } catch (\RuntimeException $exception) {
            throw new TaskProjectNotGitException('Cannot resolve target Git checkout: '.$exception->getMessage(), previous: $exception);
        }
        // Only the target's committed configuration is eligible, never the caller's
        // or a user-level repository default. YAML is read as data, not executed.
        $settings = TaskWorkflowSettings::fromArray((new HatfieldSettingsReader(null))->extensionSettings($primary)['task_workflow'] ?? []);
        if ('' === $settings->repository) {
            throw new TaskProjectNotConfiguredException('Target project has no task workflow configured.');
        }
        $repository = 1 === substr_count($settings->repository, '/') ? 'github.com/'.$settings->repository : $settings->repository;
        if (null !== $reference && str_starts_with($reference, 'https://') && !str_starts_with($reference, 'https://'.$repository.'/issues/')) {
            throw new TaskProjectRepositoryMismatchException('Issue URL belongs to a different repository than the target project.');
        }

        // gh needs only the explicit repository, not the target cwd or its local
        // execution configuration. WorkspaceStateStore construction/load are read-only.
        return new TaskProjectDTO(new GitHubTaskStore($this->exec, $this->callerRoot, $settings), new WorkspaceStateStore($git, $primary), $settings);
    }
}

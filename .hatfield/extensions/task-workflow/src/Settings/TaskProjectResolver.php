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
use Ineersa\HatfieldExt\TaskWorkflow\Exec\TaskProjectExecutor;
use Ineersa\HatfieldExt\TaskWorkflow\Tool\InvocationControl;
use Ineersa\HatfieldExt\TaskWorkflow\Worktree\WorktreeManager;

final readonly class TaskProjectResolver
{
    public function __construct(private ExecInterface $exec, private string $callerRoot)
    {
    }

    public function resolve(string $project, ?string $reference = null, ?InvocationControl $control = null): TaskProjectDTO
    {
        $git = new GitExecutor($this->executor($control));
        $this->assertCheckout($git, $project, $control);
        $primary = (new WorktreeManager($git))->primaryRoot($project, $control);
        if ($primary !== realpath($project)) {
            $this->assertCheckout($git, $primary, $control);
        }
        // Only the target's project-local configuration is eligible, never the caller's
        // or a user-level repository default. YAML is read as data, not executed.
        $settings = TaskWorkflowSettings::fromArray((new HatfieldSettingsReader(null))->extensionSettings($primary)['task_workflow'] ?? []);
        if ('' === $settings->repository) {
            throw new TaskProjectNotConfiguredException('Target project has no task workflow configured.');
        }
        $repository = 1 === substr_count($settings->repository, '/') ? 'github.com/'.$settings->repository : $settings->repository;
        if (null !== $reference && str_starts_with($reference, 'https://')) {
            $prefix = 'https://'.$repository.'/issues/';
            if (0 !== strncasecmp($reference, $prefix, \strlen($prefix))) {
                throw new TaskProjectRepositoryMismatchException('Issue URL belongs to a different repository than the target project.');
            }
            // Preserve the store's canonical-number validation without changing local URL semantics.
            $reference = substr($reference, \strlen($prefix));
        }

        return new TaskProjectDTO($primary, $settings, $reference);
    }

    public function executor(?InvocationControl $control = null): ExecInterface
    {
        return new TaskProjectExecutor($this->exec, $this->callerRoot, $control);
    }

    private function assertCheckout(GitExecutor $git, string $project, ?InvocationControl $control): void
    {
        $checkout = $git->git(['rev-parse', '--is-inside-work-tree'], $project, control: $control);
        if ($checkout->cancelled || $checkout->timedOut) {
            throw new \RuntimeException('Target project discovery interrupted. '.$checkout->stderr);
        }
        if ('false' === trim($checkout->stdout) || str_contains($checkout->stderr, 'not a git repository')) {
            throw new TaskProjectNotGitException('Target is not a Git checkout. '.$checkout->stderr);
        }
        if (0 !== $checkout->exitCode) {
            throw new \RuntimeException('Target project discovery failed: '.$checkout->stderr.$checkout->stdout);
        }
    }
}

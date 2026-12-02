<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Settings;

use Ineersa\Hatfield\ExtensionApi\Exec\ExecInterface;
use Ineersa\HatfieldExt\TaskWorkflow\Claude\HatfieldSettingsReader;
use Ineersa\HatfieldExt\TaskWorkflow\DTO\TaskProjectDTO;
use Ineersa\HatfieldExt\TaskWorkflow\Exception\GitHubTaskException;
use Ineersa\HatfieldExt\TaskWorkflow\Exception\TaskProjectNotConfiguredException;
use Ineersa\HatfieldExt\TaskWorkflow\Exception\TaskProjectNotGitException;
use Ineersa\HatfieldExt\TaskWorkflow\Exception\TaskProjectRepositoryMismatchException;
use Ineersa\HatfieldExt\TaskWorkflow\Exec\GitExecutor;
use Ineersa\HatfieldExt\TaskWorkflow\Exec\TaskProjectExecutor;
use Ineersa\HatfieldExt\TaskWorkflow\Tool\InvocationControl;
use Ineersa\HatfieldExt\TaskWorkflow\Worktree\WorktreeManager;
use Symfony\Component\Filesystem\Path;

final readonly class TaskProjectResolver
{
    public function __construct(private ExecInterface $exec, private string $callerRoot)
    {
    }

    public function resolve(string $project, ?string $reference = null, ?InvocationControl $control = null): TaskProjectDTO
    {
        $git = new GitExecutor($this->executor($control));
        $selectedRoot = $this->checkoutRoot($git, $project, $control);
        $primary = (new WorktreeManager($git))->primaryRoot($project, $control);
        if ($primary !== $selectedRoot) {
            $this->checkoutRoot($git, $primary, $control);
        }
        $temporary = realpath(sys_get_temp_dir());
        if (false !== $temporary && Path::isBasePath($selectedRoot, $temporary)) {
            throw new GitHubTaskException('GitHub payloads require an OS temporary directory outside the selected checkout.');
        }
        // Only the target's project-local configuration is eligible, never the caller's
        // or a user-level repository default. YAML is read as data, not executed.
        $settings = TaskWorkflowSettings::fromArray((new HatfieldSettingsReader(null))->extensionSettings($primary)['task_workflow'] ?? []);
        if ('' === $settings->repository) {
            throw new TaskProjectNotConfiguredException('Target project has no task workflow configured.');
        }
        $repository = 1 === substr_count($settings->repository, '/') ? 'github.com/'.$settings->repository : $settings->repository;
        if (null !== $reference && str_starts_with($reference, 'https://')) {
            if (1 !== preg_match('~^https://([^/]+/[^/]+/[^/]+)/issues/([1-9][0-9]*)$~D', $reference, $match)) {
                throw new GitHubTaskException('Expected a positive issue number or canonical issue URL.');
            }
            if (0 !== strcasecmp($match[1], $repository)) {
                throw new TaskProjectRepositoryMismatchException('Issue URL belongs to a different repository than the target project.');
            }
            // Preserve the store's canonical-number validation without changing local URL semantics.
            $reference = $match[2];
        }

        return new TaskProjectDTO($primary, $settings, $reference);
    }

    public function executor(?InvocationControl $control = null): ExecInterface
    {
        return new TaskProjectExecutor($this->exec, $this->callerRoot, $control);
    }

    private function checkoutRoot(GitExecutor $git, string $project, ?InvocationControl $control): string
    {
        $checkout = $git->git(['rev-parse', '--show-toplevel'], $project, control: $control);
        if ($checkout->cancelled || $checkout->timedOut) {
            throw new \RuntimeException('Target project discovery interrupted. '.$checkout->stderr);
        }
        $diagnostic = trim($checkout->stderr);
        if (str_starts_with($diagnostic, 'fatal: not a git repository') || 'fatal: this operation must be run in a work tree' === $diagnostic) {
            throw new TaskProjectNotGitException('Target is not a Git checkout. '.$checkout->stderr);
        }
        if (0 !== $checkout->exitCode) {
            throw new \RuntimeException('Target project discovery failed: '.$checkout->stderr.$checkout->stdout);
        }

        return trim($checkout->stdout);
    }
}

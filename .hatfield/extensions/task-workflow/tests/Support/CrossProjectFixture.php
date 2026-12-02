<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Tests\Support;

use Ineersa\Hatfield\ExtensionApi\Exec\ExecOptionsDTO;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecResultDTO;
use Ineersa\HatfieldExt\TaskWorkflow\Settings\TaskProjectResolver;
use Ineersa\HatfieldExt\TaskWorkflow\Settings\TaskWorkflowSettings;
use Ineersa\HatfieldExt\TaskWorkflow\Store\GitHubTaskStore;
use Ineersa\HatfieldExt\TaskWorkflow\Tests\StubExec;
use Ineersa\HatfieldExt\TaskWorkflow\Worktree\WorkspaceStateStore;
use PHPUnit\Framework\Assert;

final class CrossProjectFixture
{
    public TransitionFixture $target;
    public WorkspaceFixture $caller;
    public TaskProjectResolver $resolver;
    public GitHubTaskStore $localStore;
    public WorkspaceStateStore $localStates;
    public TaskWorkflowSettings $localSettings;

    public function __construct()
    {
        $this->target = new TransitionFixture();
        $this->caller = new WorkspaceFixture();
        $root = $this->target->workspace->root;
        Assert::assertSame($root, realpath($root));
        Assert::assertStringStartsWith(realpath($this->target->workspace->directory).'/', $root);
        Assert::assertFalse(is_link($root.'/.hatfield'));
        mkdir($root.'/.hatfield');
        file_put_contents($root.'/.hatfield/settings.yaml', "extensions:\n  settings:\n    task_workflow:\n      repository: acme/project\n");
        $exec = new StubExec(function (string $command, array $args, ?ExecOptionsDTO $options): ExecResultDTO {
            if ('git' === $command) {
                Assert::assertSame(['-C', $this->target->workspace->root], \array_slice($args, 0, 2));
                Assert::assertContains(\array_slice($args, 2), [['rev-parse', '--is-inside-work-tree'], ['worktree', 'list', '--porcelain', '-z'], ['rev-parse', '--path-format=absolute', '--git-common-dir']]);
                Assert::assertSame($this->caller->root, $options->cwd);
            } else {
                Assert::assertSame('gh', $command);
                Assert::assertSame($this->caller->root, $options->cwd);
                Assert::assertStringNotContainsString('caller/repo', implode(' ', $args));
            }

            return $this->target->exec($command, $args, $options);
        });
        $this->resolver = new TaskProjectResolver($exec, $this->caller->root);
        $this->localSettings = new TaskWorkflowSettings(repository: 'caller/repo');
        $this->localStore = new GitHubTaskStore($exec, $this->caller->root, $this->localSettings);
        $this->localStates = new WorkspaceStateStore($this->caller->git, $this->caller->root);
    }

    public function close(): void
    {
        $this->target->workspace->close();
        $this->caller->close();
    }
}

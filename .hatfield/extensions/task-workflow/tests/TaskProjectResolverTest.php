<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Tests;

use Ineersa\Hatfield\ExtensionApi\Exec\ExecOptionsDTO;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecResultDTO;
use Ineersa\HatfieldExt\TaskWorkflow\Exception\TaskProjectNotConfiguredException;
use Ineersa\HatfieldExt\TaskWorkflow\Exception\TaskProjectNotGitException;
use Ineersa\HatfieldExt\TaskWorkflow\Exception\TaskProjectRepositoryMismatchException;
use Ineersa\HatfieldExt\TaskWorkflow\Settings\TaskProjectResolver;
use Ineersa\HatfieldExt\TaskWorkflow\Tests\Support\WorkspaceFixture;
use PHPUnit\Framework\TestCase;

final class TaskProjectResolverTest extends TestCase
{
    public function testResolvesPrimaryAndReadsSettingsWithoutWritingTarget(): void
    {
        $fixture = new WorkspaceFixture();
        try {
            $this->assertSame($fixture->root, realpath($fixture->root));
            $this->assertStringStartsWith(realpath($fixture->directory).'/', $fixture->root);
            $this->assertFalse(is_link($fixture->root.'/.hatfield'));
            mkdir($fixture->root.'/.hatfield');
            file_put_contents($fixture->root.'/.hatfield/settings.yaml', "extensions:\n  settings:\n    task_workflow:\n      repository: other/target\n      workflow_field: Delivery\n");
            $linked = $fixture->directory.'/linked';
            $fixture->git->gitOk(['worktree', 'add', '-b', 'linked', $linked], $fixture->root);
            $exec = new StubExec(static function (string $command, array $args, ?ExecOptionsDTO $options) use ($fixture): ExecResultDTO {
                self::assertSame('git', $command);
                self::assertContains($args[0], ['worktree', 'rev-parse']);
                if ('worktree' === $args[0]) {
                    self::assertSame(['worktree', 'list', '--porcelain', '-z'], $args);
                }

                return $fixture->exec($command, $args, $options);
            });
            $target = (new TaskProjectResolver($exec, $fixture->directory))->resolve($fixture->root.'/.hatfield');
            $this->assertSame('other/target', $target->settings->repository);
            $this->assertSame('Delivery', $target->settings->workflowField);
            $this->assertNull($target->states->load('other/target', 7));
            $this->assertSame([], $target->states->records('other/target'));
            $this->assertDirectoryDoesNotExist($fixture->root.'/.git/hatfield');
            $linkedTarget = (new TaskProjectResolver($exec, $fixture->directory))->resolve($linked);
            $this->assertSame('other/target', $linkedTarget->settings->repository);
            $this->expectException(TaskProjectRepositoryMismatchException::class);
            (new TaskProjectResolver($exec, $fixture->directory))->resolve($fixture->root, 'https://github.com/wrong/repo/issues/7');
        } finally {
            $fixture->close();
        }
    }

    public function testMissingConfigurationIsDistinct(): void
    {
        $fixture = new WorkspaceFixture();
        try {
            $this->expectException(TaskProjectNotConfiguredException::class);
            (new TaskProjectResolver($fixture, $fixture->directory))->resolve($fixture->root);
        } finally {
            $fixture->close();
        }
    }

    public function testNonGitDirectoryIsDistinct(): void
    {
        $fixture = new WorkspaceFixture();
        try {
            $this->expectException(TaskProjectNotGitException::class);
            (new TaskProjectResolver(new StubExec(static fn (): ExecResultDTO => new ExecResultDTO('', 'not a git repository', 128)), $fixture->root))->resolve($fixture->directory);
        } finally {
            $fixture->close();
        }
    }
}

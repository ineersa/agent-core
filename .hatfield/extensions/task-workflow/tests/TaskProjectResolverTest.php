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
                self::assertSame($fixture->directory, $options->cwd);
                self::assertSame('-C', $args[0]);
                $query = \array_slice($args, 2);
                self::assertContains($query[0], ['worktree', 'rev-parse']);
                if ('worktree' === $query[0]) {
                    self::assertSame(['worktree', 'list', '--porcelain', '-z'], $query);
                }

                return $fixture->exec($command, $args, $options);
            });
            $target = (new TaskProjectResolver($exec, $fixture->directory))->resolve($fixture->root.'/.hatfield');
            $this->assertSame('other/target', $target->settings->repository);
            $this->assertSame('Delivery', $target->settings->workflowField);
            $this->assertSame($fixture->root, $target->root);
            $this->assertDirectoryDoesNotExist($fixture->root.'/.git/hatfield');
            $linkedTarget = (new TaskProjectResolver($exec, $fixture->directory))->resolve($linked);
            $this->assertSame('other/target', $linkedTarget->settings->repository);
            $mixedCase = (new TaskProjectResolver($exec, $fixture->directory))->resolve($linked, 'https://github.com/Other/Target/issues/7');
            $this->assertSame('7', $mixedCase->reference);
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

    public function testBareRepositoryIsNotACheckout(): void
    {
        $fixture = new WorkspaceFixture();
        try {
            $bare = $fixture->directory.'/bare.git';
            $fixture->git->gitOk(['init', '--bare', $bare], $fixture->root);
            $this->expectException(TaskProjectNotGitException::class);
            (new TaskProjectResolver($fixture, $fixture->root))->resolve($bare);
        } finally {
            $fixture->close();
        }
    }

    public function testOperationalFailureIsNotMisclassifiedAsNotGit(): void
    {
        $exec = new StubExec(static fn (): ExecResultDTO => new ExecResultDTO('', 'permission denied', 128));
        try {
            (new TaskProjectResolver($exec, '/caller'))->resolve('/target');
            $this->fail('Expected failure');
        } catch (\RuntimeException $exception) {
            $this->assertNotInstanceOf(TaskProjectNotGitException::class, $exception);
            $this->assertStringContainsString('permission denied', $exception->getMessage());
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

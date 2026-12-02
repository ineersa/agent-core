<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Tests;

use Ineersa\Hatfield\ExtensionApi\Exec\ExecOptionsDTO;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecResultDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCancellationTokenInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolInvocationContextDTO;
use Ineersa\HatfieldExt\TaskWorkflow\Exec\TaskProjectExecutor;
use Ineersa\HatfieldExt\TaskWorkflow\Tool\InvocationControl;
use PHPUnit\Framework\TestCase;

final class TaskProjectExecutorTest extends TestCase
{
    public function testDotenvOnlyGitDirectoryIsRefused(): void
    {
        $previous = $_ENV['GIT_DIR'] ?? null;
        $_ENV['GIT_DIR'] = '/foreign-from-dotenv';
        try {
            $adapter = new TaskProjectExecutor(new StubExec(static function (): ExecResultDTO {
                self::fail('Must not execute with foreign Dotenv context');
            }), '/caller');
            $this->expectExceptionMessage('Unset GIT_DIR');
            $adapter->exec('git', ['rev-parse'], new ExecOptionsDTO(cwd: '/target'));
        } finally {
            if (null === $previous) {
                unset($_ENV['GIT_DIR']);
            } else {
                $_ENV['GIT_DIR'] = $previous;
            }
        }
    }

    public function testTargetQueriesUseCallerCwdAndInvocationControl(): void
    {
        $token = new class implements ToolCancellationTokenInterface {
            public bool $cancelled = false;

            public function isCancellationRequested(): bool
            {
                return $this->cancelled;
            }
        };
        $control = InvocationControl::fromContext(new ToolInvocationContextDTO(runId: 'test', timeoutSeconds: 10, cancellationToken: $token));
        $calls = 0;
        $exec = new StubExec(function (string $command, array $args, ?ExecOptionsDTO $options) use ($token, &$calls): ExecResultDTO {
            ++$calls;
            $this->assertSame('git', $command);
            $this->assertSame(['-C', '/target', 'rev-parse', '--git-common-dir'], $args);
            $this->assertSame('/caller', $options->cwd);
            $this->assertSame($token, $options->cancellationToken);
            $this->assertLessThanOrEqual(10, $options->timeout);

            return new ExecResultDTO('', '', 0);
        });
        $adapter = new TaskProjectExecutor($exec, '/caller', $control);
        $adapter->exec('git', ['rev-parse', '--git-common-dir'], new ExecOptionsDTO(cwd: '/target', timeout: 120));
        $token->cancelled = true;
        try {
            $adapter->exec('git', ['rev-parse'], new ExecOptionsDTO(cwd: '/target'));
            $this->fail('Expected interruption');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('interrupted', $exception->getMessage());
            $this->assertSame(1, $calls);
        }
    }

    public function testInheritedGitDirectoryIsRefusedBeforeExecution(): void
    {
        $previous = getenv('GIT_DIR');
        putenv('GIT_DIR=/foreign');
        try {
            $adapter = new TaskProjectExecutor(new StubExec(static function (): ExecResultDTO {
                self::fail('Must not execute with foreign Git context');
            }), '/caller');
            $this->expectExceptionMessage('Unset GIT_DIR');
            $adapter->exec('git', ['rev-parse'], new ExecOptionsDTO(cwd: '/target'));
        } finally {
            putenv(false === $previous ? 'GIT_DIR' : 'GIT_DIR='.$previous);
        }
    }
}

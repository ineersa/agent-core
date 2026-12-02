<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Tests;

use Ineersa\Hatfield\ExtensionApi\Tool\ToolInvocationContextDTO;
use Ineersa\HatfieldExt\TaskWorkflow\Exception\TaskTransitionException;
use Ineersa\HatfieldExt\TaskWorkflow\Settings\TaskProjectResolver;
use Ineersa\HatfieldExt\TaskWorkflow\Tests\Support\CrossProjectFixture;
use Ineersa\HatfieldExt\TaskWorkflow\Tests\Support\TransitionFixture;
use Ineersa\HatfieldExt\TaskWorkflow\Tool\ReadTaskHandler;
use PHPUnit\Framework\TestCase;

final class ReadTaskHandlerTest extends TestCase
{
    public function testReadsTargetRecoveryWithoutChangingIt(): void
    {
        $fixture = new CrossProjectFixture();
        try {
            $record = $fixture->target->states->initialize('acme/project', 7, 'https://github.com/acme/project/issues/7', 'task/issue-7', '/fixture/worktree');
            $result = (new ReadTaskHandler($fixture->localStore, $fixture->localStates, $fixture->localSettings, $fixture->resolver))(['project' => $fixture->target->workspace->root, 'task' => 'https://github.com/acme/project/issues/7'], new ToolInvocationContextDTO(runId: 'test'));
            $this->assertSame('acme/project', $result->structuredContent['task']['repository']);
            $this->assertSame($record, $result->structuredContent['local_workspace']);
            $this->assertSame($record, $fixture->target->record());
            $this->assertSame([], glob($fixture->target->workspace->root.'/.git/hatfield/tasks/*/*.lock'));
        } finally {
            $fixture->close();
        }
    }

    public function testSelectedIssueReadDoesNotListCommentsArtifactsOrRunHooks(): void
    {
        $fixture = new TransitionFixture();
        try {
            $result = (new ReadTaskHandler($fixture->store, $fixture->states, $fixture->settings, new TaskProjectResolver($fixture, $fixture->workspace->root)))(['task' => '7'], new ToolInvocationContextDTO(runId: 'test'));
            $this->assertSame('Specification', $result->structuredContent['task']['body']);
            $this->assertSame([], $fixture->hookCalls);
            foreach ($fixture->calls as [$command, $args]) {
                $this->assertStringNotContainsString('/comments', implode(' ', $args));
                $this->assertStringNotContainsString('/artifacts', implode(' ', $args));
            }
        } finally {
            $fixture->workspace->close();
        }
    }

    public function testArtifactUrlMustBelongToSelectedIssue(): void
    {
        $this->assertSame(2, ReadTaskHandler::artifactNumber('https://github.com/acme/project/issues/7/artifacts/2', 'https://github.com/acme/project/issues/7'));
        $this->expectException(TaskTransitionException::class);
        ReadTaskHandler::artifactNumber('https://github.com/acme/project/issues/8/artifacts/2', 'https://github.com/acme/project/issues/7');
    }
}

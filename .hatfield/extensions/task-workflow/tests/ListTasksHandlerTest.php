<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Tests;

use Ineersa\Hatfield\ExtensionApi\Tool\ToolInvocationContextDTO;
use Ineersa\HatfieldExt\TaskWorkflow\Settings\TaskProjectResolver;
use Ineersa\HatfieldExt\TaskWorkflow\Tests\Support\CrossProjectFixture;
use Ineersa\HatfieldExt\TaskWorkflow\Tests\Support\TransitionFixture;
use Ineersa\HatfieldExt\TaskWorkflow\Tool\ListTasksHandler;
use PHPUnit\Framework\TestCase;

final class ListTasksHandlerTest extends TestCase
{
    public function testListsTargetWithoutLocalWrites(): void
    {
        $fixture = new CrossProjectFixture();
        try {
            $fixture->target->states->initialize('acme/project', 7, 'url', '', '/target-worktree');
            $pending = $fixture->target->states->beginCleanup('acme/project', 7, 'done');
            $fixture->localStates->initialize('caller/repo', 99, 'url', '', '/caller-worktree');
            $fixture->localStates->beginCleanup('caller/repo', 99, 'cancel');
            $result = (new ListTasksHandler($fixture->localStore, $fixture->localStates, $fixture->localSettings, $fixture->resolver))(['project' => $fixture->target->workspace->root], new ToolInvocationContextDTO(runId: 'test'));
            $this->assertSame('https://github.com/acme/project/issues/7', $result->structuredContent['tasks'][0]['url']);
            $this->assertSame([7], array_column($result->structuredContent['local_workspaces'], 'issue'));
            $this->assertSame('done', $result->structuredContent['local_workspaces'][0]['pending_operation']);
            $this->assertSame($pending, $fixture->target->record());
            $this->assertSame([], glob($fixture->target->workspace->root.'/.git/hatfield/tasks/*/*.lock'));
        } finally {
            $fixture->close();
        }
    }

    public function testClosedActiveIssueAndTerminalLocalLeftoversRemainVisibleWithoutHooks(): void
    {
        $fixture = new TransitionFixture();
        try {
            $fixture->status = 'CODE-REVIEW';
            $fixture->issueState = 'closed';
            $fixture->states->initialize('acme/project', 99, 'https://github.com/acme/project/issues/99', '', '');
            $fixture->states->beginCleanup('acme/project', 99, 'cancel');
            $result = (new ListTasksHandler($fixture->store, $fixture->states, $fixture->settings, new TaskProjectResolver($fixture, $fixture->workspace->root)))(['status' => 'CODE-REVIEW'], new ToolInvocationContextDTO(runId: 'test'));
            $decoded = $result->structuredContent;
            $this->assertArrayNotHasKey('message', $decoded);
            $this->assertSame('CODE-REVIEW', $decoded['tasks'][0]['status']);
            $this->assertSame('closed', $decoded['tasks'][0]['state']);
            $this->assertSame(99, $decoded['local_workspaces'][0]['issue']);
            $this->assertSame('cancel', $decoded['local_workspaces'][0]['pending_operation']);
            $this->assertSame([], $fixture->hookCalls);
        } finally {
            $fixture->workspace->close();
        }
    }
}

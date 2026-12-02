<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Tests;

use Ineersa\Hatfield\ExtensionApi\Tool\ToolCancellationTokenInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolInvocationContextDTO;
use Ineersa\HatfieldExt\TaskWorkflow\Exception\GitHubTaskException;
use Ineersa\HatfieldExt\TaskWorkflow\Settings\TaskProjectResolver;
use Ineersa\HatfieldExt\TaskWorkflow\Tests\Support\CrossProjectFixture;
use Ineersa\HatfieldExt\TaskWorkflow\Tests\Support\TransitionFixture;
use Ineersa\HatfieldExt\TaskWorkflow\Tool\CreateTaskHandler;
use PHPUnit\Framework\TestCase;

final class CreateTaskHandlerTest extends TestCase
{
    public function testCreatesInTargetWithoutLocalWrites(): void
    {
        $fixture = new CrossProjectFixture();
        try {
            $result = (new CreateTaskHandler($fixture->localStore, $fixture->resolver))(['project' => $fixture->target->workspace->root, 'title' => 'Target', 'body' => 'Plan'], new ToolInvocationContextDTO(runId: 'test'));
            $this->assertSame('acme/project', $result->structuredContent['task']['repository']);
            $this->assertSame('TODO', $result->structuredContent['task']['status']);
            $this->assertSame('Target', $fixture->target->taskTitle);
            $this->assertDirectoryDoesNotExist($fixture->target->workspace->root.'/.git/hatfield');
        } finally {
            $fixture->close();
        }
    }

    public function testPreparedTemplateBecomesCurrentBodyWithoutFrontmatter(): void
    {
        $fixture = new TransitionFixture();
        try {
            $result = (new CreateTaskHandler($fixture->store, new TaskProjectResolver($fixture, $fixture->workspace->root)))(['title' => 'Bug', 'body' => "---\nname: Bug report\nabout: Describe a defect\n---\n\n## Root cause\nNot investigated yet.\n\n## QA results\nNot run.\n"], new ToolInvocationContextDTO(runId: 'test'));
            $decoded = $result->structuredContent;
            $this->assertSame('TODO', $decoded['task']['status']);
            $this->assertSame(7, $decoded['task']['number']);
            $this->assertStringNotContainsString('about:', $fixture->taskBody);
            $this->assertStringContainsString('Not investigated yet.', $fixture->taskBody);
            $this->assertStringContainsString('Not run.', $fixture->taskBody);
        } finally {
            $fixture->workspace->close();
        }
    }

    public function testCancelledInvocationDoesNotReachGithub(): void
    {
        $fixture = new TransitionFixture();
        try {
            $before = \count($fixture->calls);
            $token = new class implements ToolCancellationTokenInterface {
                public function isCancellationRequested(): bool
                {
                    return true;
                }
            };
            try {
                (new CreateTaskHandler($fixture->store, new TaskProjectResolver($fixture, $fixture->workspace->root)))(['title' => 'Title', 'body' => 'Plan'], new ToolInvocationContextDTO(runId: 'test', cancellationToken: $token));
                $this->fail('Cancellation must refuse before GitHub mutation.');
            } catch (GitHubTaskException $exception) {
                $this->assertStringContainsString('interrupted', $exception->getMessage());
                $this->assertCount($before, $fixture->calls);
            }
        } finally {
            $fixture->workspace->close();
        }
    }
}

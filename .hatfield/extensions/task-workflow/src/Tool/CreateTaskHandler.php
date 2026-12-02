<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Tool;

use Ineersa\Hatfield\ExtensionApi\Tool\ContextualExtensionToolHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolInvocationContextDTO;
use Ineersa\HatfieldExt\TaskWorkflow\Settings\TaskProjectResolver;
use Ineersa\HatfieldExt\TaskWorkflow\Store\GitHubTaskStore;
use Ineersa\HatfieldExt\TaskWorkflow\Validation\TaskInputMapper;

final readonly class CreateTaskHandler implements ContextualExtensionToolHandlerInterface
{
    public function __construct(private GitHubTaskStore $store, private TaskProjectResolver $projects)
    {
    }

    /** @param array<string,mixed> $arguments */
    public function __invoke(array $arguments, ToolInvocationContextDTO $context): mixed
    {
        $input = TaskInputMapper::map($arguments, 'create');
        $control = InvocationControl::fromContext($context);
        $target = null === $input->project ? null : $this->projects->resolve($input->project, control: $control);
        $store = null === $target ? $this->store : new GitHubTaskStore($this->projects->executor($control), $target->root, $target->settings);
        $task = $store->create($input->title, $input->body, $control);

        return ToolResult::text('Created GitHub task with Workflow TODO.', ['task' => $task]);
    }
}

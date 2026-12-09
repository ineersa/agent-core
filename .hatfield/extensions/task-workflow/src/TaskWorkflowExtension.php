<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow;

use Ineersa\Hatfield\ExtensionApi\Command\CommandDefinitionDTO;
use Ineersa\Hatfield\ExtensionApi\ConfigurableExtensionInterface;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;
use Ineersa\HatfieldExt\TaskWorkflow\Assets\TaskWorkflowSkillInstaller;
use Ineersa\HatfieldExt\TaskWorkflow\Clock\AmpClock;
use Ineersa\HatfieldExt\TaskWorkflow\Command\InitializeTasksCommandHandler;
use Ineersa\HatfieldExt\TaskWorkflow\Command\TasksCommandHandler;
use Ineersa\HatfieldExt\TaskWorkflow\Exec\GitExecutor;
use Ineersa\HatfieldExt\TaskWorkflow\Pr\PrManager;
use Ineersa\HatfieldExt\TaskWorkflow\Prompt\WorkflowPrompt;
use Ineersa\HatfieldExt\TaskWorkflow\Settings\TaskProjectResolver;
use Ineersa\HatfieldExt\TaskWorkflow\Settings\TaskWorkflowConfiguration;
use Ineersa\HatfieldExt\TaskWorkflow\Settings\TaskWorkflowSettings;
use Ineersa\HatfieldExt\TaskWorkflow\Store\GitHubTaskStore;
use Ineersa\HatfieldExt\TaskWorkflow\Store\TaskStatusEnum;
use Ineersa\HatfieldExt\TaskWorkflow\Tool\CreateTaskHandler;
use Ineersa\HatfieldExt\TaskWorkflow\Tool\ListTasksHandler;
use Ineersa\HatfieldExt\TaskWorkflow\Tool\MoveTaskHandler;
use Ineersa\HatfieldExt\TaskWorkflow\Tool\ReadTaskHandler;
use Ineersa\HatfieldExt\TaskWorkflow\Tool\TaskListFormatter;
use Ineersa\HatfieldExt\TaskWorkflow\Tool\UpdateTaskHandler;
use Ineersa\HatfieldExt\TaskWorkflow\Worktree\HookRunner;
use Ineersa\HatfieldExt\TaskWorkflow\Worktree\WorkspaceStateStore;
use Ineersa\HatfieldExt\TaskWorkflow\Worktree\WorktreeManager;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class TaskWorkflowExtension implements ConfigurableExtensionInterface, LoggerAwareInterface
{
    private LoggerInterface $logger;

    /**
     * @param bool $installSkill Mirror the bundled skill into `.hatfield/skills` for Hatfield; hosts that ship the skill themselves (the Claude Code plugin) pass false
     */
    public function __construct(
        private readonly bool $installSkill = true,
        private readonly ClockInterface $clock = new AmpClock(),
    ) {
        $this->logger = new NullLogger();
    }

    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    public function getConfiguration(): ConfigurationInterface
    {
        return new TaskWorkflowConfiguration();
    }

    public function register(ExtensionApiInterface $api): void
    {
        $settings = TaskWorkflowSettings::fromArray($api->getSettings('task_workflow'));
        $exec = $api->exec();
        $git = new GitExecutor($exec);
        $worktrees = new WorktreeManager($git);
        $primary = $worktrees->primaryRoot($api->getCwd());
        if ($this->installSkill) {
            // The stable checkout owns installed guidance, including before configuration.
            (new TaskWorkflowSkillInstaller($primary, \dirname(__DIR__), $this->logger))->install();
            $current = $api->getCwd();
            if ($current !== $primary) {
                (new TaskWorkflowSkillInstaller($current, \dirname(__DIR__), $this->logger))->install(existingManagedOnly: true);
            }
            $api->registerSkill($primary.'/.hatfield/skills/'.TaskWorkflowSkillInstaller::SKILL_NAME);
        }
        if ('' === $settings->repository) {
            $this->logger->warning('task_workflow.unconfigured', ['component' => 'task_workflow', 'event_type' => 'configuration_required']);

            return;
        }
        $states = new WorkspaceStateStore($git, $primary, $this->clock);
        $store = new GitHubTaskStore($exec, $primary, $settings);
        $projects = new TaskProjectResolver($exec, $api->getCwd());
        $pr = new PrManager($exec, $primary, $settings, $this->clock);
        $api->registerPromptContributor(new WorkflowPrompt($primary, $settings->repository));
        $statuses = array_map(static fn (TaskStatusEnum $status): string => $status->value, TaskStatusEnum::cases());
        $text = ['type' => 'string'];
        $project = ['type' => ['string', 'null'], 'minLength' => 1, 'description' => 'Absolute checkout path for a lead assigning or observing another project; null means local. Its worker runs transitions and edits.'];
        $reference = ['type' => 'string', 'minLength' => 1, 'description' => 'Issue number or canonical GitHub issue URL.'];
        $schema = static fn (array $properties, array $required = []): array => ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false];
        $api->registerTool(new ToolRegistrationDTO(
            name: 'task_list',
            description: 'List bounded GitHub Workflow pages including closed active issues and unfinished local workspaces. Listing never runs hooks.',
            parametersJsonSchema: $schema(['project' => $project, 'status' => ['type' => 'string', 'enum' => $statuses], 'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000], 'perPage' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]]),
            handler: new ListTasksHandler($store, $states, $settings, $projects),
            promptSummary: 'task_list [status] [page] [perPage] — list GitHub tasks and local pending work',
            promptGuidelines: ['List tasks only when choosing work or resolving its identity. Read a selected issue directly.'],
            runtimeDefinition: <<<'PHP'
                /**
                 * List GitHub tasks by Workflow status (default TODO, IN-PROGRESS and CODE-REVIEW) and unfinished local workspaces.
                 *
                 * List only to choose work or resolve a task's identity; read a selected task with read_task().
                 * $status is one of 'TODO'|'IN-PROGRESS'|'CODE-REVIEW'|'DONE'|'CANCELLED'. $project is an absolute checkout path for another project; null means this one.
                 *
                 * @return array{tasks: list<array{number: int, url: string, title: string, status: ?string, state: string, stateReason: ?string}>, page: int, per_status_page_size: int, local_workspaces: list<array{issue: int, worktree: ?string, pending_operation: mixed, setup_complete: bool, cleanup_complete: bool}>, note: string}
                 */
                function task_list(?string $project = null, ?string $status = null, ?int $page = null, ?int $perPage = null)
                PHP,
        ));
        $api->registerTool(new ToolRegistrationDTO(
            name: 'create_task',
            description: 'Create a GitHub issue with Workflow TODO. Submit prepared Markdown from a project feature, bug or experiment template; no frontmatter.',
            parametersJsonSchema: $schema(['project' => $project, 'title' => ['type' => 'string', 'minLength' => 1], 'body' => ['type' => 'string', 'minLength' => 1]], ['title', 'body']),
            handler: new CreateTaskHandler($store, $projects),
            promptSummary: 'create_task title body — create a GitHub TODO issue',
            runtimeDefinition: <<<'PHP'
                /**
                 * Create a GitHub issue with Workflow TODO from prepared Markdown (a project feature, bug or experiment template, no frontmatter).
                 *
                 * @return array{message: string, task: array{number: int, url: string, title: string, body: string, state: string, stateReason: ?string, updatedAt: string, repository: string, status: ?string}}
                 */
                function create_task(string $title, string $body, ?string $project = null)
                PHP,
        ));
        $api->registerTool(new ToolRegistrationDTO(
            name: 'read_task',
            description: 'Read current issue specification, Workflow, native development links and local recovery. Optionally read an explicitly numbered artifact.',
            parametersJsonSchema: $schema(['project' => $project, 'task' => $reference, 'artifact' => $text], ['task']),
            handler: new ReadTaskHandler($store, $states, $settings, $projects),
            promptSummary: 'read_task task [artifact] — read the selected GitHub task',
            runtimeDefinition: <<<'PHP'
                /**
                 * Read a task's current issue specification, Workflow status, linked branches/PRs and local recovery state.
                 *
                 * $task is an issue number or canonical issue URL. $artifact optionally reads a numbered artifact document.
                 *
                 * @return array{task: array{number: int, url: string, title: string, body: string, state: string, stateReason: ?string, updatedAt: string, repository: string, status: ?string}, relationships: list<array<string, mixed>>, local_workspace: ?array<string, mixed>, artifact?: array<string, mixed>}
                 */
                function read_task(int|string $task, ?string $artifact = null, ?string $project = null)
                PHP,
        ));
        $api->registerTool(new ToolRegistrationDTO(
            name: 'update_task',
            description: 'Edit the current issue title/body, or set artifact to target those edits at that document instead. At least one edit or intentional discussion comment is required. Does not change Workflow.',
            parametersJsonSchema: $schema([
                'task' => $reference,
                'title' => ['type' => 'string', 'description' => 'New issue title, or artifact name when artifact is selected.'],
                'body' => ['type' => 'string', 'description' => 'Replacement issue body, or artifact body when artifact is selected.'],
                'artifact' => ['type' => 'string', 'description' => 'Artifact number or URL selecting the document to edit with title/body. Selection alone is not an edit.'],
                'comment' => $text,
            ], ['task']),
            handler: new UpdateTaskHandler($store, $states, $settings),
            promptSummary: 'update_task task [title] [body] [artifact] [comment] — edit current task content',
            promptGuidelines: ['Keep the specification, decisions, test plan and actual QA current in the issue body. Do not append work logs or agent metadata.'],
            runtimeDefinition: <<<'PHP'
                /**
                 * Edit the current issue title/body (or, with $artifact, that artifact document), or add a discussion comment.
                 *
                 * At least one edit or a comment is required. Does not change Workflow. Keep specification, decisions,
                 * test plan and actual QA current in the body; no work logs or agent metadata.
                 *
                 * @return array{message: string, task: array{number: int, url: string, title: string, body: string, state: string, stateReason: ?string, updatedAt: string, repository: string, status: ?string}, comment?: array<string, mixed>}
                 */
                function update_task(int|string $task, ?string $title = null, ?string $body = null, ?string $artifact = null, ?string $comment = null)
                PHP,
        ));
        $api->registerTool(new ToolRegistrationDTO(
            name: 'move_task',
            description: 'Run an ordered task transition, including configured hooks, native branches/PRs and recoverable cleanup. Terminal success requires cleanup and both Git registry and directory removal. Merge only when authorized and project review is satisfied.',
            parametersJsonSchema: $schema([
                'task' => $reference, 'to' => ['type' => 'string', 'enum' => $statuses], 'from' => ['type' => 'string', 'enum' => $statuses],
                'adopt' => ['type' => 'boolean', 'description' => 'Explicitly adopt an unmanaged issue as TODO, including historical closed issues.'],
                'pr' => ['type' => 'string', 'description' => 'Select an ambiguous native task PR by number or URL.'],
                'branch' => ['type' => 'string', 'description' => 'Select an ambiguous native linked branch.'],
                'acceptedHead' => ['type' => 'string', 'description' => 'Explicit inspected/reviewed PR SHA for DONE, required without a local submitted SHA.'],
                'prTitle' => $text, 'prBody' => $text,
            ], ['task', 'to']),
            handler: new MoveTaskHandler($store, $git, $worktrees, $pr, new HookRunner($exec), $states, $primary, $settings),
            promptSummary: 'move_task task to [from] — run a recoverable GitHub task transition',
            promptGuidelines: ['Main (including a worker assigned the task) calls transitions, not its own subagents. Honor the requested delivery endpoint. Never infer merge authorization.', 'After a hook attempt, put its actual outcome into the current issue QA summary; unrun checks stay unrun.', 'If finalization fails, retain resources and use the reported state to retry the same operation.'],
            runtimeDefinition: <<<'PHP'
                /**
                 * Run an ordered task transition: hooks, native branches/PRs and recoverable cleanup.
                 *
                 * Main (including a worker assigned the task) calls transitions, not its own subagents. Honor the requested
                 * delivery endpoint; never infer merge authorization. After a hook attempt, put its actual outcome into the
                 * issue's QA summary; unrun checks stay unrun. If finalization fails, resources are retained: retry the same operation.
                 * $to and $from are one of 'TODO'|'IN-PROGRESS'|'CODE-REVIEW'|'DONE'|'CANCELLED'. A transition can run the project's full
                 * validation hook and take many minutes: it counts against the script's time budget, so set the
                 * script's timeout_seconds accordingly or call it on its own. A failed hook returns a result with the
                 * hook outcome (Workflow unchanged) instead of throwing; repair, then retry the same transition.
                 *
                 * @return array{message: string, task?: array{number: int, url: string, title: string, body: string, state: string, stateReason: ?string, updatedAt: string, repository: string, status: ?string}, branch?: string, worktree?: string, setup?: string, pr?: string, validated_sha?: string, cleanup?: string, pending?: bool, ...}
                 */
                function move_task(int|string $task, string $to, ?string $from = null, ?bool $adopt = null, ?string $pr = null, ?string $branch = null, ?string $acceptedHead = null, ?string $prTitle = null, ?string $prBody = null)
                PHP,
        ));
        foreach ([['tasks', null], ['tasks-todo', TaskStatusEnum::TODO], ['tasks-in-progress', TaskStatusEnum::IN_PROGRESS], ['tasks-code-review', TaskStatusEnum::CODE_REVIEW], ['tasks-done', TaskStatusEnum::DONE]] as [$name, $status]) {
            $api->registerCommand(new CommandDefinitionDTO(name: $name, description: 'List GitHub tasks'.(null === $status ? '' : ' in '.$status->value), usage: '/'.$name.' [page]'), new TasksCommandHandler($status, $store, $states, $settings, new TaskListFormatter()));
        }
        $api->registerCommand(new CommandDefinitionDTO(name: 'tasks-init', description: 'Deliberately validate GitHub capabilities and initialize Workflow definitions', usage: '/tasks-init'), new InitializeTasksCommandHandler($store, $settings, $primary));
    }
}

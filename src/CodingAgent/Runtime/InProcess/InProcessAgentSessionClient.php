<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\InProcess;

use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Run\RunMetadata;
use Ineersa\AgentCore\Domain\Run\StartRunInput;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Context\AgentsContextBuilder;
use Ineersa\CodingAgent\Agent\Execution\SubagentToolSetResolver;
use Ineersa\CodingAgent\Application\Message\AttachRun;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Mcp\Catalog\McpClientServerCatalogPruner;
use Ineersa\CodingAgent\Mcp\Context\McpContextBuilder;
use Ineersa\CodingAgent\Mcp\McpSessionLifecycleDispatcher;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateService;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionScratchDirectory;
use Ineersa\CodingAgent\Skills\SkillsContextBuilder;
use Ineersa\CodingAgent\SystemPrompt\AgentsContextDiscovery;
use Ineersa\CodingAgent\SystemPrompt\AgentsContextRenderer;
use Ineersa\CodingAgent\SystemPrompt\SystemPromptBuilder;
use Ineersa\CodingAgent\Tool\Cli\HatfieldToolsContextBuilder;
use Ineersa\CodingAgent\Tool\ToolSurfaceToolSetResolver;
use Ineersa\Hatfield\ExtensionApi\Agent\ThinkingLevelEnum;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The controller's own entry into agent-core.
 *
 * The controller command handlers start, attach and steer a session through this
 * service inside the controller process: it builds the context messages, expands
 * prompt templates and dispatches the run commands on agent.command.bus. Front-ends
 * talk to the controller through JsonlProcessAgentSessionClient instead.
 */
final class InProcessAgentSessionClient
{
    public function __construct(
        private readonly AgentRunnerInterface $runner,
        private readonly SystemPromptBuilder $systemPromptBuilder,
        private readonly AgentsContextDiscovery $agentsContextDiscovery,
        private readonly AgentsContextRenderer $agentsContextRenderer,
        private readonly SkillsContextBuilder $skillsContextBuilder,
        private readonly AgentsContextBuilder $agentsContextBuilder,
        private readonly PromptTemplateService $promptTemplateService,
        private readonly HatfieldSessionStore $sessionMetaStore,
        private readonly ModelResolver $modelResolver,
        private readonly MessageBusInterface $commandBus,
        private readonly McpContextBuilder $mcpContext,
        private readonly HatfieldToolsContextBuilder $hatfieldToolsContext,
        private readonly SubagentToolSetResolver $toolSets,
        private readonly ToolSurfaceToolSetResolver $toolSurface,
        private readonly SessionScratchDirectory $scratch,
        private readonly McpClientServerCatalogPruner $mcpClientServers,
        private readonly ?McpSessionLifecycleDispatcher $mcpDispatcher = null,
        private readonly ?AgentArtifactRegistry $artifactRegistry = null,
    ) {
    }

    public function start(StartRunRequest $request): RunHandle
    {
        // Placeholder only; effective model is resolved once below and replaces this.
        $metadata = null !== $request->reasoning
            ? new RunMetadata(reasoning: $request->reasoning)
            : null;

        $messages = $this->buildContextMessages(trim($request->runId));

        return $this->startWithContext($request, $metadata, $messages);
    }

    /**
     * @param list<array<string, mixed>> $clientMcpServers The MCP servers a front-end gave the session, in the shape of configured ones
     */
    public function attach(string $runId, ?string $clientSystemPrompt = null, array $clientMcpServers = []): RunHandle
    {
        if (!$this->sessionMetaStore->exists($runId)) {
            throw new \RuntimeException(\sprintf('Session "%s" not found.', $runId));
        }

        if (null !== $clientSystemPrompt) {
            // Before the context of the session is built for this attach, from the row.
            $this->sessionMetaStore->updateMetadata($runId, ['client_system_prompt' => $clientSystemPrompt]);
        }

        // Before the attach can make the session run a turn: the catalog must not offer the tools of a server an
        // earlier client gave until MCP discovery, on its own queue, writes the catalog again.
        $this->mcpClientServers->keepOnlyClientServers($runId, $clientMcpServers);

        $bootstrapRequestId = Uuid::v4()->toRfc4122();
        $this->commandBus->dispatch(new AttachRun($runId, $this->buildContextMessages($runId), $bootstrapRequestId));

        // Attaching is a new parent lifetime: existing artifacts stay retrievable
        // and the same parent may still resume its own terminal children, which are
        // bound to this lifetime again when their continuation starts; cancellation
        // and steering keep the current-lifetime guard for everything else.
        $this->artifactRegistry?->beginParentLifetime($runId);

        // Dispatch MCP session initialize on attach so reopened sessions
        // also benefit from MCP tools (Phase 3+). An isolated session, attached again by a controller that
        // replaced its own, connects no server, as at its start.
        if (!$this->sessionMetaStore->isIsolated($runId)) {
            $this->mcpDispatcher?->dispatchInitialize($runId, 'attach', $clientMcpServers);
        }

        return new RunHandle(runId: $runId, status: 'bootstrapping', bootstrapRequestId: $bootstrapRequestId);
    }

    public function send(string $runId, UserCommand $command): void
    {
        $text = $command->text ?? '';
        // Host-provenance metadata marks automatic messages, not typed input.
        $metadata = \is_array($command->payload['metadata'] ?? null) ? $command->payload['metadata'] : [];

        // answer_human carries a payload answer and automatic messages are not
        // typed, so prompt templates do not expand them.
        if ([] === $metadata && \in_array($command->type, [UserCommandTypeEnum::Message, UserCommandTypeEnum::Steer, UserCommandTypeEnum::FollowUp], true)) {
            $text = $this->promptTemplateService->expandPromptTemplate($text);
        }

        match ($command->type) {
            UserCommandTypeEnum::Steer, UserCommandTypeEnum::Message => $this->runner->steer(
                $runId,
                new AgentMessage(
                    role: 'user',
                    content: [['type' => 'text', 'text' => $text]],
                    metadata: $metadata,
                ),
            ),
            UserCommandTypeEnum::FollowUp => $this->runner->followUp(
                $runId,
                new AgentMessage(
                    role: 'user',
                    content: [['type' => 'text', 'text' => $text]],
                    metadata: $metadata,
                ),
            ),
            UserCommandTypeEnum::AppendMessage => $this->runner->appendMessage(
                $runId,
                new AgentMessage(
                    role: 'user',
                    content: [['type' => 'text', 'text' => $text]],
                    metadata: $metadata,
                ),
            ),
            UserCommandTypeEnum::AnswerHuman => $this->runner->answerHuman(
                $runId,
                (string) ($command->payload['question_id'] ?? ''),
                $command->payload['answer'] ?? null,
            ),
            default => throw new \InvalidArgumentException(\sprintf('Unsupported UserCommand type for the controller: "%s"', $command->type->value)),
        };
    }

    public function cancel(string $runId): void
    {
        $this->runner->cancel($runId);
    }

    public function compact(string $runId, ?string $customInstructions = null): void
    {
        $this->runner->compact($runId, $customInstructions);
    }

    /**
     * @return list<AgentMessage>
     */
    private function buildContextMessages(string $runId): array
    {
        // An isolated session (an ACP systemPrompt in override mode) gives its model the client's text alone: no
        // Hatfield prompt, contributor, section or path, and no user-context message.
        if ($this->sessionMetaStore->isIsolated($runId)) {
            return [new AgentMessage(
                role: 'system',
                content: [['type' => 'text', 'text' => (string) $this->sessionMetaStore->findClientSystemPrompt($runId)]],
            )];
        }

        $messages = [];

        // Build and prepend the system prompt as the first message.
        // This ensures the model receives system instructions before user input.
        // CWD is sourced from AppConfig (bootstrap-resolved working directory).
        // Its tool lines are those of the tool definitions the run's requests send:
        // the top-level set resolve() gives once the run exists, which is not yet
        // the case when a new session starts.
        // A client's instructions (an ACP systemPrompt) ride inside this same message,
        // after a blank line: every provider still receives one system message, and the
        // context refresh on attach replaces Hatfield's text and the client's together.
        // The CLI section, the MCP servers and the scratch directory are the run's own sections of
        // that prompt, so they are rebuilt with it: on attach, recreating a scratch directory a
        // reboot removed, and constant between turns.
        $launchTools = $this->toolSurface->narrow($this->toolSets->resolveForLaunch('registered', null, null));
        $systemPromptText = $this->systemPromptBuilder->build($launchTools->toolNames, [
            'hatfield_cli' => $this->hatfieldToolsContext->build($launchTools->allowListNames),
            'mcp_servers' => $this->mcpContext->build(),
            'scratch_directory' => '' !== $runId ? $this->scratch->context($runId) : '',
        ]);
        $clientSystemPrompt = $this->sessionMetaStore->findClientSystemPrompt($runId);
        if (null !== $clientSystemPrompt) {
            $systemPromptText = '' !== $systemPromptText ? $systemPromptText."\n\n".$clientSystemPrompt : $clientSystemPrompt;
        }
        if ('' !== $systemPromptText) {
            $messages[] = new AgentMessage(
                role: 'system',
                content: [['type' => 'text', 'text' => $systemPromptText]],
            );
        }

        // Discover and inject AGENTS.md project context as a synthetic user-context
        // message (between system prompt and real user message), rebuilt on attach.
        // The controller's StartRunHandler and ResumeHandler both reach this method,
        // so it is the single injection point for every front-end.
        $agentsContext = $this->agentsContextDiscovery->discover();
        if ([] !== $agentsContext) {
            $contextText = $this->agentsContextRenderer->render($agentsContext);
            $messages[] = new AgentMessage(
                role: 'user-context',
                content: [['type' => 'text', 'text' => $contextText]],
                metadata: ['source' => 'agents_context', 'files' => array_column($agentsContext, 'path')],
            );
        }

        // Discover and inject skills context as a synthetic user-context message.
        // Skills are discovered from configured paths, rendered into
        // <skills_instructions> and <available_skills> blocks, and added
        // between the AGENTS.md context and the user message, rebuilt on attach.
        $skillsContext = $this->skillsContextBuilder->build();
        if ('' !== $skillsContext) {
            $messages[] = new AgentMessage(
                role: 'user-context',
                content: [['type' => 'text', 'text' => $skillsContext]],
                metadata: ['source' => 'skills_context'],
            );
        }

        // Discover and inject available agent definitions for the parent model.
        // Rendered into <agents_instructions> and <available_agents> blocks between
        // skills context and the user message, rebuilt on attach.
        $availableAgentsContext = $this->agentsContextBuilder->build();
        if ('' !== $availableAgentsContext) {
            $messages[] = new AgentMessage(
                role: 'user-context',
                content: [['type' => 'text', 'text' => $availableAgentsContext]],
                metadata: ['source' => 'agents_definitions_context'],
            );
        }

        return $messages;
    }

    /** @param list<AgentMessage> $messages */
    private function startWithContext(StartRunRequest $request, ?RunMetadata $metadata, array $messages): RunHandle
    {
        // The prompt of an isolated session is sent as written: a template would add Hatfield's text to it.
        $isolated = $this->sessionMetaStore->isIsolated(trim($request->runId));
        $prompt = $isolated ? $request->prompt : $this->promptTemplateService->expandPromptTemplate($request->prompt);

        if ('' !== $prompt) {
            $messages[] = new AgentMessage(
                role: 'user',
                content: [['type' => 'text', 'text' => $prompt]],
            );
        }

        // Callers own session allocation with the real prompt/title.
        // This client never creates empty-prompt sessions.
        $sessionId = trim($request->runId);
        if ('' === $sessionId) {
            throw new \RuntimeException('start requires an explicit runId; session creation belongs to the parent entrypoint.');
        }

        // Resolve effective model exactly once at the parent start boundary.
        // The exact value is persisted into RunMetadata/run_started and becomes
        // RunState.model — scheduling never re-resolves session/default later.
        $modelRef = null !== $request->model
            ? AiModelReference::tryParse($request->model)
            : $this->modelResolver->resolveInitialModel(null, $sessionId);
        if (null === $modelRef) {
            throw new \RuntimeException(\sprintf('Cannot start run_id=%s: no effective model could be resolved.', $sessionId));
        }
        $effectiveModel = $modelRef->toString();

        if (null !== $request->reasoning && null !== ThinkingLevelEnum::tryFrom($request->reasoning)) {
            $reasoning = $request->reasoning;
        } else {
            $reasoning = $this->modelResolver->resolveInitialReasoning(null, $sessionId);
        }

        $metaFields = [
            'model' => $effectiveModel,
            'model_provider' => $modelRef->providerId,
            'model_name' => $modelRef->modelName,
        ];
        if ('' !== $reasoning) {
            $metaFields['reasoning'] = $reasoning;
        }
        // Best-effort session metadata for UI/resume. The store is a no-op for
        // missing rows (e.g. UUID child/ephemeral starts); canonical execution
        // identity still lives on RunMetadata below.
        $this->sessionMetaStore->updateMetadata($sessionId, $metaFields);

        $metadata = new RunMetadata(
            session: null !== $metadata ? $metadata->session : [],
            model: $effectiveModel,
            reasoning: $reasoning,
            toolsScope: null !== $metadata ? $metadata->toolsScope : null,
            contextWindow: null !== $metadata ? $metadata->contextWindow : null,
        );

        $input = new StartRunInput(
            messages: $messages,
            runId: $sessionId,
            metadata: $metadata,
        );

        $runId = $this->runner->start($input);
        $this->artifactRegistry?->beginParentLifetime($runId);

        // Dispatch MCP session initialize after the run has started.
        // Failure is non-fatal — MCP is optional infrastructure.
        // An isolated session connects no server: it has none of its client's, and its model sees no tool.
        if (!$isolated) {
            $this->mcpDispatcher?->dispatchInitialize($runId, 'start_run', $request->mcpServers);
        }

        return new RunHandle(runId: $runId, status: 'running');
    }
}

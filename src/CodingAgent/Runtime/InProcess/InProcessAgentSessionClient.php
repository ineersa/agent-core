<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\InProcess;

use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\ApplicationDbTransactionInterface;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Run\RunMetadata;
use Ineersa\AgentCore\Domain\Run\StartRunInput;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Context\AgentsContextBuilder;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\ChildInvocationBackgroundService;
use Ineersa\CodingAgent\Agent\Execution\SubagentToolSetResolver;
use Ineersa\CodingAgent\Application\Message\AttachRun;
use Ineersa\CodingAgent\Application\Message\RepairSession;
use Ineersa\CodingAgent\Application\Message\SelectHistoryEntry;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Mcp\Catalog\McpClientServerCatalogPruner;
use Ineersa\CodingAgent\Mcp\Context\McpContextBuilder;
use Ineersa\CodingAgent\Mcp\Exception\McpRefreshRefusedException;
use Ineersa\CodingAgent\Mcp\McpSessionLifecycleDispatcher;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateService;
use Ineersa\CodingAgent\Runtime\BackgroundWorkSnapshotProvider;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundWorkSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BashBackgroundCandidateDTO;
use Ineersa\CodingAgent\Runtime\Contract\RepairResult;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeEventSinkInterface;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\Exception\BackgroundProcessUnavailableException;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapDescriptorDTO;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapSpoolStore;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapTransfer;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionScratchDirectory;
use Ineersa\CodingAgent\Skills\SkillsContextBuilder;
use Ineersa\CodingAgent\SystemPrompt\AgentsContextDiscovery;
use Ineersa\CodingAgent\SystemPrompt\AgentsContextRenderer;
use Ineersa\CodingAgent\SystemPrompt\SystemPromptBuilder;
use Ineersa\CodingAgent\Tool\BackgroundProcessManager;
use Ineersa\CodingAgent\Tool\BashBackgroundRequestService;
use Ineersa\CodingAgent\Tool\Cli\HatfieldToolsContextBuilder;
use Ineersa\CodingAgent\Tool\ToolSurfaceToolSetResolver;
use Ineersa\Hatfield\ExtensionApi\Agent\ThinkingLevelEnum;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;

/**
 * In-process implementation of AgentSessionClient.
 *
 * Calls agent-core services directly within the same process.
 * All data is still mapped through RuntimeEvent protocol DTOs so that
 * TUI code never sees agent-core domain objects.
 *
 * The AgentSessionClient service alias points here, so the controller's own
 * command handlers use this client inside the controller process. AgentCommand
 * also uses it for the TUI when --transport is not "process"; the TUI default
 * is JsonlProcessAgentSessionClient. It must stay behaviorally equivalent to
 * JsonlProcessAgentSessionClient.
 */
final class InProcessAgentSessionClient implements AgentSessionClient
{
    private ?string $bootstrapRequestId = null;
    private ?string $bootstrapRunId = null;
    private ?SessionBootstrapDescriptorDTO $bootstrapDescriptor = null;
    /** @var \Generator<int, RuntimeEvent>|null */
    private ?\Generator $bootstrapStream = null;
    private bool $bootstrapEnded = false;

    public function __construct(
        private readonly AgentRunnerInterface $runner,
        private readonly EventStoreInterface $eventStore,
        private readonly RuntimeEventMapper $mapper,
        private readonly SystemPromptBuilder $systemPromptBuilder,
        private readonly AgentsContextDiscovery $agentsContextDiscovery,
        private readonly AgentsContextRenderer $agentsContextRenderer,
        private readonly SkillsContextBuilder $skillsContextBuilder,
        private readonly AgentsContextBuilder $agentsContextBuilder,
        private readonly PromptTemplateService $promptTemplateService,
        private readonly HatfieldSessionStore $sessionMetaStore,
        private readonly ModelResolver $modelResolver,
        private readonly MessageBusInterface $commandBus,
        private readonly ApplicationDbTransactionInterface $transactions,
        private readonly BashBackgroundRequestService $backgroundRequests,
        private readonly BackgroundProcessManager $backgroundProcesses,
        private readonly ChildInvocationBackgroundService $childBackground,
        private readonly BackgroundWorkSnapshotProvider $backgroundWork,
        private readonly SessionBootstrapSpoolStore $bootstrapSpools,
        private readonly SessionBootstrapTransfer $bootstrapTransfer,
        private readonly McpContextBuilder $mcpContext,
        private readonly HatfieldToolsContextBuilder $hatfieldToolsContext,
        private readonly SubagentToolSetResolver $toolSets,
        private readonly ToolSurfaceToolSetResolver $toolSurface,
        private readonly SessionScratchDirectory $scratch,
        private readonly McpClientServerCatalogPruner $mcpClientServers,
        private readonly ?RuntimeEventSinkInterface $transientSink = null,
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

    public function foregroundChildren(string $runId): array
    {
        return $this->childBackground->candidates($runId);
    }

    /** @param list<string> $observedChildRunIds */
    public function backgroundWork(string $rootRunId, ?int $observedProcessId = null, array $observedChildRunIds = [], bool $includeChildHistory = false): BackgroundWorkSnapshotDTO
    {
        return $this->backgroundWork->snapshot($rootRunId, $observedProcessId, $observedChildRunIds, $includeChildHistory);
    }

    public function foregroundBash(string $runId): array
    {
        return array_map(
            static fn ($process): BashBackgroundCandidateDTO => new BashBackgroundCandidateDTO($process->id, (string) $process->toolCallId, $process->pid),
            $this->backgroundProcesses->foregroundTools($runId),
        );
    }

    public function stopBackgroundProcess(string $runId, int $recordId): bool
    {
        if (!$this->backgroundProcesses->isAcceptedRecord($recordId, $runId)) {
            throw new BackgroundProcessUnavailableException('Background process is no longer available in this session.');
        }

        return !$this->backgroundProcesses->stopByRecordId($recordId, $runId, waitForExit: false)->alreadyFinished;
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

        $this->bootstrapRequestId = Uuid::v4()->toRfc4122();
        $this->bootstrapRunId = $runId;
        $this->bootstrapDescriptor = null;
        $this->bootstrapStream = null;
        $this->bootstrapEnded = false;
        $this->commandBus->dispatch(new AttachRun($runId, $this->buildContextMessages($runId), $this->bootstrapRequestId));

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

        return new RunHandle(runId: $runId, status: 'bootstrapping', bootstrapRequestId: $this->bootstrapRequestId);
    }

    /** @param array<string, mixed> $cut */
    public function acknowledgeBootstrap(array $cut): void
    {
        $descriptor = SessionBootstrapDescriptorDTO::fromArray($cut);
        if (!$this->bootstrapEnded || null === $this->bootstrapDescriptor || $descriptor->toArray() !== $this->bootstrapDescriptor->toArray()) {
            throw new \RuntimeException('Bootstrap acknowledgement is stale or incomplete.');
        }
        $this->bootstrapSpools->acknowledge($descriptor);
        $this->bootstrapEnded = false;
        $this->bootstrapStream = $this->bootstrapTransfer->catchUp($descriptor);
    }

    public function cancelBootstrap(string $runId): void
    {
        if ($this->bootstrapRunId !== $runId) {
            return;
        }
        $this->bootstrapStream = null;
        $this->bootstrapDescriptor = null;
        $this->bootstrapRequestId = null;
        $this->bootstrapRunId = null;
        $this->bootstrapEnded = false;
        $this->bootstrapSpools->cancel($runId);
    }

    public function send(string $runId, UserCommand $command): void
    {
        $text = $command->text ?? '';
        // Host-provenance metadata marks automatic messages, not typed input.
        $metadata = \is_array($command->payload['metadata'] ?? null) ? $command->payload['metadata'] : [];

        // answer_human and shell_command carry machine/payload answers, and
        // automatic messages are not typed, so prompt templates do not expand them.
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
            UserCommandTypeEnum::ShellCommand => $this->handleShellCommandSend($runId, $command),
            UserCommandTypeEnum::BackgroundBash => $this->backgroundRequests->request($runId, $command->payload),
            UserCommandTypeEnum::BackgroundChild => $this->childBackground->request($runId, $command->payload),
            UserCommandTypeEnum::SelectHistoryTurn => $this->handleInProcessSelectHistoryTurn($runId, $command),
            UserCommandTypeEnum::Cancel => throw new \InvalidArgumentException(\sprintf('Unknown UserCommand type: "%s"', $command->type->value)),
        };
    }

    public function beginObservingChildRun(string $childRunId): void
    {
    }

    public function endObservingChildRun(string $childRunId): void
    {
    }

    public function events(string $runId, int $afterSeq = 0): iterable
    {
        // Yield transient streaming events BEFORE canonical events.
        // During the LLM stream, the RuntimeEventStreamObserver emits
        // thinking/text deltas into the in-memory sink. These arrive
        // before coarse completion events (llm_step_completed) that
        // finalize the message. Yielding transients first ensures the
        // projector sees streaming block creation/updates before the
        // completion handler tries to finalize them, preventing:
        //   - Duplicate assistant blocks (one from completion, one
        //     from later streaming deltas)
        //   - Thinking blocks appearing after the main response
        //   - Empty thinking blocks when deltas arrive too late
        if ($this->transientSink instanceof InMemoryRuntimeEventSink) {
            foreach ($this->transientSink->drain($runId) as $event) {
                if (null !== $this->bootstrapRequestId && $runId === $this->bootstrapRunId) {
                    if ('bootstrap.available' === $event->type && ($event->payload['request_id'] ?? null) === $this->bootstrapRequestId) {
                        $this->bootstrapDescriptor = SessionBootstrapDescriptorDTO::fromArray($event->payload);
                        $this->bootstrapStream = $this->bootstrapTransfer->frames($this->bootstrapDescriptor);
                        yield $event;
                    }
                    continue;
                }
                yield $event;
            }
        }

        if ($runId === $this->bootstrapRunId) {
            $stream = $this->bootstrapStream;
            if (null !== $stream) {
                foreach ($stream as $event) {
                    if ('bootstrap.end' === $event->type) {
                        $this->bootstrapEnded = true;
                    } elseif ('session.ready' === $event->type) {
                        $this->bootstrapRequestId = null;
                        $this->bootstrapRunId = null;
                        $this->bootstrapDescriptor = null;
                    }
                    yield $event;
                }
                if ($this->bootstrapStream === $stream) {
                    $this->bootstrapStream = null;
                }
            }

            return;
        }

        $cut = $this->eventStore->latestSequenceFor($runId);
        if (null === $cut) {
            return;
        }
        foreach ($this->eventStore->rangeFor($runId, $afterSeq + 1, $cut) as $runEvent) {
            $runtimeEvent = $this->mapper->toRuntimeEvent($runEvent);
            if (null !== $runtimeEvent) {
                yield $runtimeEvent;
            }
        }
    }

    public function cancel(string $runId): void
    {
        $this->runner->cancel($runId);
    }

    public function shellExecute(string $command, string $sessionId, string $cwd): RunHandle
    {
        // In-process and controller transports both enter the same
        // ApplyShellCommand pipeline. The configured in-process bus is
        // synchronous, so the worker has completed before this returns.
        $this->runner->shell($sessionId, $command);

        return new RunHandle(runId: $sessionId, status: 'completed');
    }

    public function compact(string $runId, ?string $customInstructions = null): void
    {
        $this->runner->compact($runId, $customInstructions);
    }

    public function repair(string $runId, bool $apply = true): RepairResult
    {
        if ('' === $runId) {
            throw new \InvalidArgumentException('repair requires a non-empty runId.');
        }

        $envelope = $this->commandBus->dispatch(new RepairSession($runId, $apply, Uuid::v4()->toRfc4122(), $this->transactions->committedTransition($runId)));
        $result = $envelope->last(HandledStamp::class)?->getResult();
        if (!$result instanceof RepairResult) {
            throw new \LogicException('In-process repair requires synchronous owner handling.');
        }

        return $result;
    }

    /**
     * No-op for process teardown: the in-process transport owns no subprocess
     * tree. Still a session-boundary hook for callers that always shut down
     * before /new or /resume.
     *
     * The /reload guards guarantee the run is idle/terminal before reload,
     * so no runner work is in flight; dropping the old container's service
     * references releases everything else via destructors.
     */
    public function shutdown(): void
    {
        if (null !== $this->bootstrapRunId) {
            $this->cancelBootstrap($this->bootstrapRunId);
        }
    }

    /**
     * In-process mode has no MCP consumer to drain the in-memory transport.
     */
    public function refreshMcpCatalog(string $runId, ?string $serverName = null): void
    {
        if ('' === $runId) {
            throw new \InvalidArgumentException('refreshMcpCatalog requires a non-empty runId.');
        }

        throw new McpRefreshRefusedException('MCP reconnect is unsupported in in-process mode: no MCP consumer is running.');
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
        // Note: Both the InProcess and JsonlProcess (controller subprocess) session
        // client paths flow through this method — the controller's StartRunHandler
        // delegates directly to this client. So a single injection point covers both.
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

    private function handleInProcessSelectHistoryTurn(string $runId, UserCommand $command): void
    {
        $targetTurnNo = (int) ($command->payload['turn_no'] ?? 0);

        $this->commandBus->dispatch(new SelectHistoryEntry($runId, $targetTurnNo, Uuid::v4()->toRfc4122(), (string) ($command->payload['role'] ?? 'user')));
    }

    /**
     * Forward a shell command submitted while a run already exists through
     * the same locked pipeline used by first-input shellExecute().
     */
    private function handleShellCommandSend(string $runId, UserCommand $command): void
    {
        $this->runner->shell($runId, $command->text ?? '');
    }
}

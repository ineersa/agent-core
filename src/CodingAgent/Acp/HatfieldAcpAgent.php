<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use Amp\Cancellation;
use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Agent\ProtocolVersion;
use Ineersa\AcpSdk\JsonNull;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\AgentCapabilities;
use Ineersa\AcpSdk\Schema\AvailableCommand;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\CloseSessionRequest;
use Ineersa\AcpSdk\Schema\CloseSessionResponse;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\DeleteSessionRequest;
use Ineersa\AcpSdk\Schema\DeleteSessionResponse;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\Implementation;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\InitializeResponse;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\LoadSessionResponse;
use Ineersa\AcpSdk\Schema\McpCapabilities;
use Ineersa\AcpSdk\Schema\McpServer;
use Ineersa\AcpSdk\Schema\McpServer\Http;
use Ineersa\AcpSdk\Schema\McpServer\Sse;
use Ineersa\AcpSdk\Schema\McpServer\Stdio;
use Ineersa\AcpSdk\Schema\McpServer\UnknownMcpServer;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\NewSessionResponse;
use Ineersa\AcpSdk\Schema\NoticeSeverity;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\PromptResponse;
use Ineersa\AcpSdk\Schema\SessionCapabilities;
use Ineersa\AcpSdk\Schema\SessionCloseCapabilities;
use Ineersa\AcpSdk\Schema\SessionDeleteCapabilities;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionSystemPromptCapabilities;
use Ineersa\AcpSdk\Schema\SessionSystemPromptModeCapabilities;
use Ineersa\AcpSdk\Schema\SessionSystemPromptOverrideCapabilities;
use Ineersa\AcpSdk\Schema\SessionUpdate\AvailableCommandsUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\Notice;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest\Boolean;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest\UnknownSetSessionConfigOptionRequest;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest\ValueId;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionResponse;
use Ineersa\AcpSdk\Schema\SystemPrompt;
use Ineersa\AcpSdk\Schema\SystemPromptMode;
use Ineersa\AcpSdk\Schema\UnstructuredCommandInput;
use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\CodingAgent\Acp\DTO\AcpClientCapabilities;
use Ineersa\CodingAgent\Acp\DTO\AcpClientSystemPromptDTO;
use Ineersa\CodingAgent\Acp\DTO\AcpProcessOptions;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateService;
use Ineersa\CodingAgent\Runtime\Controller\ControllerSessionOwnerLockStore;
use Ineersa\CodingAgent\Session\Event\SessionDeletedEvent;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tool\AskHumanTool;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;

/**
 * The ACP agent of one connection: routes the ACP methods to the sessions of the registry.
 *
 * Every session runs in the project directory of this process; a session/new or session/load for
 * another directory is refused with both directories named. The MCP servers a client gives a session
 * ride with it to its runtime; a server this agent cannot take is refused in a notice and costs the
 * session nothing. What the client said it can show when it initialized is what every session of the
 * connection goes by, and what the options of the process said is what every session it creates starts
 * with.
 *
 * A session/load of a session this process has open replays its conversation on the runtime it has, also during
 * a turn. session/close ends one session and answers once its runtime stopped. session/delete closes it the same
 * way, then deletes it for good as the session picker of the terminal does.
 *
 * Every session carries two session config options, its model and its reasoning effort, which
 * session/set_config_option changes for that session alone: through the row the controller resolves at
 * every model request, so a change holds from the next one, and never through the user's defaults.
 *
 * A client may send a system prompt with session/new and session/load. In append mode the text is stored on
 * the session's row, and the system message of the session's main agent ends with it at every start and
 * attach. A session/load without the field keeps what the session was given before. A process started with
 * --temporary and --tools=none also offers override at session/new, for a session without MCP servers: the
 * session is isolated, its model receives the client's text and one prompt's text alone, and it takes one
 * text-only prompt. The text is client content and is never logged.
 */
final class HatfieldAcpAgent extends Agent
{
    /** What the override capability carries in its _meta: Hatfield's isolation guarantee, by version. */
    public const array ISOLATION_META = ['hatfield.isolation' => ['version' => 1]];
    /** What a client sets in the _meta of an MCP server it gives: the timeoutMs of a configured one. */
    private const string TIMEOUT_META = 'hatfield.timeoutMs';
    private const string AGENT_NAME = 'hatfield';

    private ?AgentConnection $connection = null;
    private string $agentVersion = '';
    private ?AcpProcessOptions $options = null;

    public function __construct(
        private readonly AcpSessionRegistry $sessions,
        private readonly AcpSessionFactory $factory,
        private readonly HatfieldSessionStore $sessionStore,
        private readonly ToolFilterRuntimeConfig $toolFilterConfig,
        private readonly ToolRegistry $toolRegistry,
        private readonly AcpPromptRequestMapper $promptRequestMapper,
        private readonly AcpConfigOptionMapper $configOptions,
        private readonly ModelSelectionService $modelSelection,
        private readonly ModelResolver $modelResolver,
        private readonly LoggerInterface $logger,
        private readonly McpConfigLoader $mcpConfigLoader,
        private readonly PromptTemplateService $promptTemplates,
        private readonly AppConfig $appConfig,
        private readonly EventDispatcherInterface $dispatcher,
        /** The factory the controllers lock their session with, not the default one. */
        private readonly LockFactory $sessionOwnerLockFactory,
        private AcpClientCapabilities $clientCapabilities = new AcpClientCapabilities(),
    ) {
    }

    /** Binds the agent to the connection it serves and to the options of its process. One process serves one connection. */
    public function bind(AgentConnection $connection, string $agentVersion, ?AcpProcessOptions $options = null): void
    {
        $this->connection = $connection;
        $this->agentVersion = $agentVersion;
        $this->options = $options;
    }

    public function initialize(InitializeRequest $request): InitializeResponse
    {
        $this->clientCapabilities = AcpClientCapabilities::fromClientCapabilities($request->clientCapabilities);
        if (!$this->clientCapabilities->formElicitation && null !== $this->toolRegistry->toolDefinition(AskHumanTool::NAME)) {
            // ask_human needs a client that can show a question; its runs get argv and environment
            // of the tool filter, so it must be hidden before the first session client spawns.
            $this->toolFilterConfig->applyFromCli(
                $this->toolFilterConfig->tools,
                implode(',', [...ToolFilterRuntimeConfig::parseToolNameList($this->toolFilterConfig->toolsExcluded), AskHumanTool::NAME]),
                $this->toolRegistry,
            );
        }

        return new InitializeResponse(
            protocolVersion: ProtocolVersion::negotiate($request->protocolVersion),
            agentCapabilities: new AgentCapabilities(
                // A temporary session cannot be loaded: the agent that serves only those offers none to load.
                loadSession: !$this->options?->temporary,
                // The MCP servers a client may give: those Hatfield's MCP client has a transport for.
                mcpCapabilities: new McpCapabilities(http: true, sse: false),
                // Append, which is what an empty object says, and override only where the process can isolate a
                // session; elsewhere override is not offered and is refused.
                // Nothing is left to delete of a temporary session: its end deletes it.
                sessionCapabilities: new SessionCapabilities(delete: $this->options?->temporary ? null : new SessionDeleteCapabilities(), close: new SessionCloseCapabilities(), systemPrompt: true === $this->options?->isolation
                    ? new SessionSystemPromptCapabilities(mode: new SessionSystemPromptModeCapabilities(
                        override: new SessionSystemPromptOverrideCapabilities(meta: self::ISOLATION_META),
                    ))
                    : new SessionSystemPromptCapabilities()),
            ),
            agentInfo: new Implementation(name: self::AGENT_NAME, version: $this->agentVersion),
        );
    }

    public function newSession(NewSessionRequest $request, Cancellation $cancellation): NewSessionResponse
    {
        $this->assertProjectDirectory($request->cwd, 'session/new');
        // Read before anything is created: a server this agent cannot take is refused, not the session.
        [$clientMcpServers, $refusals] = $this->clientServersOf($request->mcpServers);
        // Read before anything is created: a refused system prompt leaves no session behind.
        $clientSystemPrompt = $this->clientSystemPromptOf($request->systemPrompt, true === $this->options?->isolation);
        $isolated = true === $clientSystemPrompt?->override;
        if ($isolated && [] !== $request->mcpServers) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, 'systemPrompt.mode "override" requires mcpServers to be an empty list: an isolated session connects no MCP server.'));
        }

        $session = $this->factory->draft($this->connection(), $this->clientCapabilities, $this->options, $clientMcpServers, $isolated);
        // Added before its text is written: should that write fail, what is left is a draft the client was never
        // told of, which the shutdown of the agent deletes like every session that was never prompted.
        $this->sessions->add($session);
        $session->tell($refusals);
        if (null !== $clientSystemPrompt) {
            // The mode is written with the text: the controller reads both from the row when the prompt starts the run.
            $this->sessionStore->updateMetadata($session->sessionId(), ['client_system_prompt' => $clientSystemPrompt->text, 'client_system_prompt_override' => $isolated]);
        }

        $response = new NewSessionResponse(sessionId: $session->sessionId(), configOptions: $this->configOptions->for($session->sessionId()));
        if (!$isolated) {
            // An isolated session sends its prompt as written: no template would be expanded.
            $this->advertisePromptTemplates($session->sessionId());
        }

        return $response;
    }

    public function loadSession(LoadSessionRequest $request, Cancellation $cancellation): LoadSessionResponse
    {
        if ($this->options?->temporary) {
            // Refused before anything is attached or created: as --temporary with --resume is on `hatfield`.
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, 'session/load cannot be used with --temporary: a temporary session is deleted when it ends and cannot be resumed.'));
        }

        $this->assertProjectDirectory($request->cwd, 'session/load');
        // Read before anything is attached or replaced: a server this agent cannot take is refused, not the load.
        [$clientMcpServers, $refusals] = $this->clientServersOf($request->mcpServers, $request->sessionId);
        // Read before anything is attached, and before a failed session of this connection is replaced. Override is
        // never taken here: an isolated session is temporary and cannot be loaded.
        $clientSystemPrompt = $this->clientSystemPromptOf($request->systemPrompt, false)?->text;

        $failed = $this->sessions->find($request->sessionId);
        if ($failed?->isIsolated()) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('Isolated session "%s" cannot be loaded.', $request->sessionId)));
        }
        if (null !== $failed && !$failed->isFailed()) {
            return $this->replayOpenSession($failed, $request, $clientMcpServers, $refusals, $clientSystemPrompt, $cancellation);
        }
        if (!$this->sessionStore->isResumable($request->sessionId)) {
            throw new JsonRpcException(new Error(ErrorCode::ResourceNotFound, \sprintf('No resumable session "%s".', $request->sessionId)));
        }

        // A session that failed keeps refusing work until the client loads it again: it is replaced, and what it
        // still held ends here.
        if (null !== $failed) {
            try {
                $failed->shutdown();
            } catch (\Throwable $e) {
                throw new JsonRpcException(new Error(ErrorCode::InternalError, $e->getMessage()));
            }
            $this->sessions->remove($failed);
        }

        $session = $this->factory->loaded($this->connection(), $request->sessionId, $this->clientCapabilities);
        $this->sessions->add($session);
        $session->tell($refusals);

        try {
            // The runtime stores the text as it attaches, once it owns the session: a load another live process
            // refuses leaves the session as it was.
            $session->load($cancellation, $clientSystemPrompt, $clientMcpServers);
        } catch (\Throwable $e) {
            // A session that did not load is not kept: the client may load it again.
            $this->sessions->remove($session);
            $session->shutdown();

            throw $e;
        }

        $response = new LoadSessionResponse(configOptions: $this->configOptions->for($request->sessionId));
        $this->advertisePromptTemplates($request->sessionId);

        return $response;
    }

    /** Closes the session. One this process does not hold, closed before or never opened, answers the same. */
    public function closeSession(CloseSessionRequest $request): CloseSessionResponse
    {
        $session = $this->sessions->find($request->sessionId);
        if (null !== $session) {
            $session->close();
            $this->sessions->remove($session);
        }

        return new CloseSessionResponse();
    }

    /**
     * Deletes a stored session of this project, closed first when this process has it open: a close that fails ends
     * the request before anything is deleted. What a load would not find is answered as deleted and left alone, as
     * the draft or the temporary session of another process, which ends with that process.
     */
    public function deleteSession(DeleteSessionRequest $request): DeleteSessionResponse
    {
        if ($this->options?->temporary) {
            return parent::deleteSession($request);
        }

        $sessionId = $request->sessionId;
        $this->closeSession(new CloseSessionRequest($sessionId));
        // The store takes "007" for "7", whose owner locks another name: only the id as it was issued is one here.
        if ((int) $sessionId <= 0 || $sessionId !== (string) (int) $sessionId) {
            return new DeleteSessionResponse();
        }
        $directory = $this->sessionStore->resolveSessionsBasePath().'/'.$sessionId;
        // The row goes before the files: when those could not be removed, the request that is sent again removes them
        // rather than answer that nothing is left.
        $leftFiles = !$this->sessionStore->exists($sessionId) && is_dir($directory);
        if (!$leftFiles && !$this->sessionStore->isResumable($sessionId)) {
            return new DeleteSessionResponse();
        }

        try {
            // Every running session has its controller hold this lock. Held here, it also keeps one from starting on
            // the session while it is deleted.
            $owner = $this->sessionOwnerLockFactory->createLock(ControllerSessionOwnerLockStore::resource($this->appConfig->cwd, $sessionId), ttl: null);
            if (!$owner->acquire()) {
                throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('Session "%s" is in use by another process and was not deleted.', $sessionId)));
            }
            try {
                if ($leftFiles) {
                    (new Filesystem())->remove($directory);
                    $this->dispatcher->dispatch(new SessionDeletedEvent($sessionId, $this->appConfig->cwd));
                } else {
                    $this->sessionStore->deleteSession($sessionId, allowMissing: true);
                }
            } finally {
                $owner->release();
            }
        } catch (JsonRpcException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new JsonRpcException(new Error(ErrorCode::InternalError, $e->getMessage()));
        }

        return new DeleteSessionResponse();
    }

    /**
     * Changes the model or the reasoning effort of a session and answers every option as it is now. The answer
     * is the whole list: a model takes levels with it that the effort did not have, and the effort is clamped to
     * the model's, so a client shows what the response says. Nothing is notified.
     *
     * Accepted while the session is a new draft, idle, or running a turn; refused for one that failed, with its
     * error, or is loading. A value that is refused changed nothing.
     */
    public function setSessionConfigOption(SetSessionConfigOptionRequest $request): SetSessionConfigOptionResponse
    {
        $request = $request instanceof Boolean ? $request : $this->valueIdOf($request);
        $sessionId = $request->sessionId;
        $session = $this->sessions->find($sessionId) ?? throw new JsonRpcException(new Error(ErrorCode::ResourceNotFound, \sprintf('Session not found: "%s".', $sessionId)));
        $session->assertCanChangeConfiguration();

        if ($request instanceof Boolean) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('The option "%s" of session "%s" takes a value, not true or false.', $request->configId, $sessionId)));
        }

        match ($request->configId) {
            AcpConfigOptionMapper::MODEL => $this->setModel($sessionId, $request->value),
            AcpConfigOptionMapper::EFFORT => $this->setEffort($sessionId, $request->value),
            default => throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('Unknown session config option "%s": this agent has "%s" and "%s".', $request->configId, AcpConfigOptionMapper::MODEL, AcpConfigOptionMapper::EFFORT))),
        };

        if (AcpConfigOptionMapper::MODEL === $request->configId) {
            $session->modelChosen();
        }

        return new SetSessionConfigOptionResponse(configOptions: $this->configOptions->for($sessionId));
    }

    public function prompt(PromptRequest $request, Cancellation $cancellation): PromptResponse
    {
        $session = $this->sessions->find($request->sessionId) ?? throw new JsonRpcException(new Error(ErrorCode::ResourceNotFound, \sprintf('Session not found: "%s".', $request->sessionId)));
        if ($session->isIsolated()) {
            // The model of an isolated session receives the prompt's text alone: a block the mapper would turn
            // into something else is refused, not dropped.
            foreach ($request->prompt as $position => $block) {
                if (!$block instanceof Text) {
                    throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('Unsupported prompt block type "%s" at position %d: an isolated session takes text blocks only.', AcpPromptRequestMapper::type($block), $position)));
                }
            }
        }
        $text = $this->promptRequestMapper->text($request->prompt);
        if ($session->isIsolated() && '' === $text) {
            // Refused before the session takes it: an empty prompt would use up the one prompt on a request without
            // a user message.
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, 'The prompt carries no text: an isolated session takes one prompt, which must have text.'));
        }

        if (null === $this->options?->model && $session->isDraftOnDefaultModel()) {
            $this->tellReplacedDefaultModel($session);
        }

        return new PromptResponse(stopReason: $session->prompt($text, $cancellation));
    }

    public function cancel(CancelNotification $notification): void
    {
        $this->sessions->find($notification->sessionId)?->cancel();
    }

    /**
     * Answers the load of a session this process holds with a replay of what is stored. Its runtime goes on as it
     * is, with the MCP servers and the system prompt it has: a load that brings others is refused.
     *
     * @param list<array<string, mixed>> $clientMcpServers The MCP servers of the request, in the shape of configured ones
     * @param list<Notice>               $refusals         Those of its servers this agent cannot take
     */
    private function replayOpenSession(AcpSession $session, LoadSessionRequest $request, array $clientMcpServers, array $refusals, ?string $clientSystemPrompt, Cancellation $cancellation): LoadSessionResponse
    {
        if ($session->isLoading()) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('Session "%s" is already loading.', $request->sessionId)));
        }
        // The messages name what differs and never a value: headers, variables and the prompt are the client's own.
        if (!$session->hasMcpServers($clientMcpServers)) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('Session "%s" is open with other mcpServers than this load gives. Close it with session/close first to load it with these.', $request->sessionId)));
        }
        if (null !== $clientSystemPrompt && $clientSystemPrompt !== $this->sessionStore->findClientSystemPrompt($request->sessionId)) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('Session "%s" is open with another systemPrompt than this load gives. Close it with session/close first to load it with this one.', $request->sessionId)));
        }

        $session->tell($refusals);
        $session->replay($cancellation);

        $response = new LoadSessionResponse(configOptions: $this->configOptions->for($request->sessionId));
        $this->advertisePromptTemplates($request->sessionId);

        return $response;
    }

    /**
     * Tells the client, worded as the TUI does at startup, that the session runs on another model than the configured
     * default. Decided at the first prompt: until then the client may still choose a model, and one that was chosen,
     * by it or with --model, replaced nothing.
     */
    private function tellReplacedDefaultModel(AcpSession $session): void
    {
        $stale = $this->appConfig->staleDefaultModel;
        if (null !== $stale) {
            $session->tell([new Notice(NoticeSeverity::Warning, 'Default model', \sprintf('%s: unavailable — using %s', $stale, $this->appConfig->ai?->defaultModel))]);
        }
    }

    private function advertisePromptTemplates(string $sessionId): void
    {
        // The SDK queues the handler's response before yielding. Deferring keeps this notification
        // behind that response in its FIFO writer, even when the client is slow to read.
        EventLoop::defer(function () use ($sessionId): void {
            try {
                $commands = [];
                foreach ($this->promptTemplates->allPromptTemplateCommands() as $template) {
                    $commands[] = new AvailableCommand(
                        name: $template->name,
                        description: $template->description,
                        input: null === $template->argumentHint ? null : new UnstructuredCommandInput($template->argumentHint),
                    );
                }
                if ([] !== $commands) {
                    $this->connection()->sessionUpdate(new SessionNotification($sessionId, new AvailableCommandsUpdate($commands)));
                }
            } catch (\Throwable $e) {
                // Advertisement is optional: discovery or a disconnected client must not fail the session.
                $this->logger->warning('acp.available_commands_failed', [
                    'component' => 'acp',
                    'event_type' => 'acp.available_commands_failed',
                    'run_id' => $sessionId,
                    'session_id' => $sessionId,
                    'reason' => $e->getMessage(),
                    'exception' => $e,
                ]);
            }
        });
    }

    /**
     * @throws JsonRpcException with the reader's reason when the request names no session, no option and no string
     *                          value, and for a variant of the request this agent does not know
     */
    private function valueIdOf(SetSessionConfigOptionRequest $request): ValueId
    {
        if ($request instanceof ValueId) {
            return $request;
        }

        // The SDK's reader keeps a request that fits no variant it reads as it came: not the boolean one, which the
        // caller has taken, and not the value id, which needs a string value. The reader's reason is kept beside the
        // shape the method takes.
        if (!$request instanceof UnknownSetSessionConfigOptionRequest) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, 'session/set_config_option takes {sessionId, configId, value}.'));
        }

        try {
            return ValueId::fromArray($request->data);
        } catch (\InvalidArgumentException $e) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, 'session/set_config_option takes {sessionId, configId, value}: '.$e->getMessage()));
        }
    }

    /** @throws JsonRpcException when the selection does not offer the model, with the reason it gives */
    private function setModel(string $sessionId, string $value): void
    {
        $model = AiModelReference::tryParse($value) ?? throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('Invalid value "%s" for the option "%s": a model is "provider/model".', $value, AcpConfigOptionMapper::MODEL)));

        try {
            $this->modelSelection->changeModel($model, $sessionId, writeDefaults: false);
        } catch (\RuntimeException $e) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, $e->getMessage()));
        }
    }

    /** @throws JsonRpcException when the level is none the selection knows or the option offers for the session */
    private function setEffort(string $sessionId, string $value): void
    {
        try {
            $this->modelSelection->validateExplicitSelection(null, $value);
        } catch (\InvalidArgumentException $e) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, $e->getMessage()));
        }

        // A model switch clamps the effort to the model's levels; an effort set does not: what the option
        // offers is what it takes.
        $offered = $this->modelResolver->getSettableReasoningLevels($sessionId);
        if (!\in_array($value, $offered, true)) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('Value "%s" is not one the option "%s" offers for the model of session "%s": %s.', $value, AcpConfigOptionMapper::EFFORT, $sessionId, implode(', ', $offered))));
        }

        $this->modelSelection->changeReasoning($value, $sessionId, writeDefaults: false);
    }

    /** @throws JsonRpcException when the client's working directory is not the project directory of this process */
    private function assertProjectDirectory(string $cwd, string $method): void
    {
        $project = realpath((string) getcwd());
        $requested = '' !== $cwd ? realpath($cwd) : false;
        if (\is_string($project) && \is_string($requested) && $requested === $project) {
            return;
        }

        throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('%s cwd "%s" is not the project directory of this agent "%s"; every session runs there.', $method, \is_string($requested) ? $requested : $cwd, \is_string($project) ? $project : getcwd())));
    }

    /**
     * The MCP servers of the request this agent can take, in the shape of a configured server, and a notice for
     * each one it refuses. A refusal costs the session nothing else: it is created or loaded all the same, and
     * runs without that server. Refused is a transport Hatfield's MCP client has none for, a declaration that is
     * no server this agent can read, the name of a server configured for the directory of the session, and a
     * definition no configured server could have either.
     *
     * A refusal is logged against the session where the request names one: a load does, and at a session/new
     * nothing is created before the servers are read.
     *
     * @param list<McpServer> $servers   The session-scoped MCP servers of the request
     * @param string|null     $sessionId The session the request loads, where it is a load
     *
     * @return array{list<array<string, mixed>>, list<Notice>}
     */
    private function clientServersOf(array $servers, ?string $sessionId = null): array
    {
        if ([] === $servers) {
            return [[], []];
        }

        $configured = $this->configuredServerNames($sessionId);
        $taken = [];
        $refusals = [];
        foreach ($servers as $server) {
            $name = self::clientServerName($server);
            try {
                if (isset($configured[$name])) {
                    throw new \RuntimeException(\sprintf('MCP server "%s": a server of this name is configured for this project; the configured one is used.', $name));
                }
                $definition = $this->clientServerDefinition($server);
                // Validated as a configured one is, so that what no configured server could be is refused with its reason.
                $this->mcpConfigLoader->hydrateClientServer($name, $definition);
                $taken[] = $definition;
            } catch (\RuntimeException $e) {
                $this->logger->warning('An MCP server of the ACP client was not taken', [
                    'component' => 'acp',
                    'event_type' => 'acp.client_mcp_server_refused',
                    ...$this->correlationOf($sessionId),
                    'server_name' => $name,
                    'error_class' => $e::class,
                    // The reasons name fields, never values: an env value or a header may be a secret.
                    'error_message' => DiagnosticMessageSanitizer::sanitize($e->getMessage()),
                ]);
                $refusals[] = new Notice(
                    NoticeSeverity::Warning,
                    '' === $name ? 'An MCP server without a name was not taken' : \sprintf('MCP server "%s" was not taken', $name),
                    $e->getMessage(),
                );
            }
        }

        return [$taken, $refusals];
    }

    /**
     * The names of the servers configured for the directory of the session.
     *
     * @return array<string, true>
     */
    private function configuredServerNames(?string $sessionId): array
    {
        try {
            return array_fill_keys(array_keys($this->mcpConfigLoader->load()->servers), true);
        } catch (\RuntimeException $e) {
            // A configuration that cannot be read is reported where it disables MCP, when the session initializes.
            // It refuses no session here, and no server of its client either.
            $this->logger->warning('The MCP configuration could not be read for the servers of an ACP client.', [
                'component' => 'acp',
                'event_type' => 'acp.client_mcp_servers_config_unreadable',
                ...$this->correlationOf($sessionId),
                'error_class' => $e::class,
                'error_message' => DiagnosticMessageSanitizer::sanitize($e->getMessage()),
            ]);

            return [];
        }
    }

    /**
     * The correlation fields of a log about a session, where the request names one. The id of a session is
     * the id of its run.
     *
     * @return array{session_id?: string, run_id?: string}
     */
    private function correlationOf(?string $sessionId): array
    {
        return null !== $sessionId ? ['session_id' => $sessionId, 'run_id' => $sessionId] : [];
    }

    /**
     * The limit of a call the client set in the _meta of its server, as the field of a configured one, which is
     * validated with the others.
     *
     * @param array<string, mixed>|JsonNull|null $meta
     *
     * @return array{timeoutMs?: mixed}
     */
    private static function callTimeoutOf(array|JsonNull|null $meta): array
    {
        return \is_array($meta) && \array_key_exists(self::TIMEOUT_META, $meta) ? ['timeoutMs' => $meta[self::TIMEOUT_META]] : [];
    }

    /**
     * The declaration in the shape of a configured server. What Hatfield's MCP client has no transport for, and
     * what is no server this agent can read, is refused with its reason; for the latter the SDK's own.
     *
     * @return array<string, mixed>
     */
    private function clientServerDefinition(McpServer $server): array
    {
        if ($server instanceof Stdio) {
            $definition = ['name' => $server->name, 'command' => $server->command, 'args' => $server->args, ...self::callTimeoutOf($server->meta)];
            if ([] !== $server->env) {
                $definition['env'] = array_column($server->env, 'value', 'name');
            }

            return $definition;
        }
        if ($server instanceof Http) {
            $definition = ['name' => $server->name, 'url' => $server->url, ...self::callTimeoutOf($server->meta)];
            if ([] !== $server->headers) {
                $definition['headers'] = array_column($server->headers, 'value', 'name');
            }

            return $definition;
        }
        if ($server instanceof Sse) {
            throw new \RuntimeException(\sprintf('MCP server "%s": Hatfield has no transport for an "sse" server; declare it as "http" or "stdio".', $server->name));
        }
        if ($server instanceof UnknownMcpServer) {
            // Read again as the stdio server it would have to be: that is where the SDK says what is missing.
            $name = self::clientServerName($server);
            try {
                Stdio::fromArray($server->data);
            } catch (\InvalidArgumentException $e) {
                throw new \RuntimeException(\sprintf('MCP server "%s": %s', $name, $e->getMessage()), 0, $e);
            }
        }

        return throw new \RuntimeException(\sprintf('MCP server "%s": neither an "http" nor a "stdio" server.', self::clientServerName($server)));
    }

    private static function clientServerName(McpServer $server): string
    {
        $name = match (true) {
            $server instanceof Stdio, $server instanceof Http, $server instanceof Sse => $server->name,
            $server instanceof UnknownMcpServer => $server->data['name'] ?? null,
            default => null,
        };

        return \is_string($name) ? $name : '';
    }

    /**
     * The system prompt a client sent for a session, or null when it sent none. Text blocks are joined by
     * newlines, as the blocks of a prompt are. Refused, before anything is created or attached: a mode this agent
     * does not offer here (override only where $overrideOffered), a block that is not text, and no text at all.
     */
    private function clientSystemPromptOf(SystemPrompt|JsonNull|null $systemPrompt, bool $overrideOffered): ?AcpClientSystemPromptDTO
    {
        // What the member holds decides, not whether it is null: the SDK keeps a null the client wrote apart from
        // an omitted member, and neither is a system prompt.
        if (!$systemPrompt instanceof SystemPrompt) {
            return null;
        }
        // The reader names the mode by its enum; a caller may name it by its name.
        $mode = $systemPrompt->mode instanceof SystemPromptMode ? $systemPrompt->mode->value : $systemPrompt->mode;
        $override = $overrideOffered && SystemPromptMode::Override->value === $mode;
        if (!$override && SystemPromptMode::Append->value !== $mode) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, $overrideOffered ? \sprintf('systemPrompt.mode must be "append" or "override": this agent does not support "%s".', $mode) : \sprintf('systemPrompt.mode must be "append": this agent puts the client\'s text after its own system prompt and does not support "%s". Override is offered only by a process started with --temporary and --tools=none, and only at session/new.', $mode)));
        }

        $parts = [];
        foreach ($systemPrompt->content as $position => $block) {
            if (!$block instanceof Text) {
                throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('Unsupported systemPrompt block type "%s" at position %d: the agent takes text blocks only.', AcpPromptRequestMapper::type($block), $position)));
            }
            $parts[] = $block->text;
        }
        $text = implode("\n", array_filter($parts, static fn (string $part): bool => '' !== $part));
        if ('' === $text) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, 'systemPrompt.content carries no text: give at least one text block with text.'));
        }

        return new AcpClientSystemPromptDTO($text, $override);
    }

    private function connection(): AgentConnection
    {
        return $this->connection ?? throw new \LogicException('The agent serves no connection: it was not bound by AcpAgentProcess.');
    }
}

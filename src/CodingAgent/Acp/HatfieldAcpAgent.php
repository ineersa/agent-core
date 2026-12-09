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
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\Implementation;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\InitializeResponse;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\LoadSessionResponse;
use Ineersa\AcpSdk\Schema\McpServer;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\NewSessionResponse;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\PromptResponse;
use Ineersa\AcpSdk\Schema\SessionCapabilities;
use Ineersa\AcpSdk\Schema\SessionSystemPromptCapabilities;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest\Boolean;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest\UnknownSetSessionConfigOptionRequest;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest\ValueId;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionResponse;
use Ineersa\AcpSdk\Schema\SystemPrompt;
use Ineersa\AcpSdk\Schema\SystemPromptMode;
use Ineersa\CodingAgent\Acp\DTO\AcpClientCapabilities;
use Ineersa\CodingAgent\Acp\DTO\AcpProcessOptions;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tool\AskHumanTool;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Psr\Log\LoggerInterface;

/**
 * The ACP agent of one connection: routes the ACP methods to the sessions of the registry.
 *
 * Every session runs in the project directory of this process; a session/new or session/load for
 * another directory is refused with both directories named. Session-scoped MCP servers sent by the
 * client are not part of this agent yet and are ignored with a warning. What the client said it can
 * show when it initialized is what every session of the connection goes by, and what the options of
 * the process said is what every session it creates starts with.
 *
 * Every session carries two session config options, its model and its reasoning effort, which
 * session/set_config_option changes for that session alone: through the row the controller resolves at
 * every model request, so a change holds from the next one, and never through the user's defaults.
 *
 * A client may send a system prompt with session/new and session/load. This agent offers append only:
 * the text is stored on the session's row, and the system message of the session's main agent ends with
 * it at every start and attach. A session/load without the field keeps what the session was given before.
 * The text is client content and is never logged.
 */
final class HatfieldAcpAgent extends Agent
{
    private const string AGENT_NAME = 'hatfield';

    private ?AgentConnection $connection = null;
    private string $agentVersion = '';
    private ?AcpProcessOptions $options = null;

    public function __construct(
        private readonly AcpSessionRegistry $sessions,
        private readonly AcpSessionFactory $factory,
        private readonly HatfieldSessionStore $sessionStore,
        private readonly ToolFilterRuntimeConfig $toolFilterConfig,
        private readonly ToolRegistryInterface $toolRegistry,
        private readonly AcpPromptRequestMapper $promptRequestMapper,
        private readonly AcpConfigOptionMapper $configOptions,
        private readonly ModelSelectionService $modelSelection,
        private readonly LoggerInterface $logger,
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
                // Append only, which is what an empty object says; override is not offered and is refused.
                sessionCapabilities: new SessionCapabilities(systemPrompt: new SessionSystemPromptCapabilities()),
            ),
            agentInfo: new Implementation(name: self::AGENT_NAME, version: $this->agentVersion),
        );
    }

    public function newSession(NewSessionRequest $request, Cancellation $cancellation): NewSessionResponse
    {
        $this->assertProjectDirectory($request->cwd, 'session/new');
        $this->warnAboutClientServers($request->mcpServers);
        // Read before anything is created: a refused system prompt leaves no session behind.
        $clientSystemPrompt = $this->clientSystemPromptOf($request->systemPrompt);

        $session = $this->factory->draft($this->connection(), $this->clientCapabilities, $this->options);
        // Added before its text is written: should that write fail, what is left is a draft the client was never
        // told of, which the shutdown of the agent deletes like every session that was never prompted.
        $this->sessions->add($session);
        if (null !== $clientSystemPrompt) {
            $this->sessionStore->updateMetadata($session->sessionId(), ['client_system_prompt' => $clientSystemPrompt]);
        }

        return new NewSessionResponse(sessionId: $session->sessionId(), configOptions: $this->configOptions->for($session->sessionId()));
    }

    public function loadSession(LoadSessionRequest $request, Cancellation $cancellation): LoadSessionResponse
    {
        if ($this->options?->temporary) {
            // Refused before anything is attached or created: as --temporary with --resume is on `hatfield`.
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, 'session/load cannot be used with --temporary: a temporary session is deleted when it ends and cannot be resumed.'));
        }

        $this->assertProjectDirectory($request->cwd, 'session/load');
        $this->warnAboutClientServers($request->mcpServers);
        // Read before anything is attached, and before a failed session of this connection is replaced.
        $clientSystemPrompt = $this->clientSystemPromptOf($request->systemPrompt);

        $failed = $this->sessions->find($request->sessionId);
        if (null !== $failed && !$failed->isFailed()) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('Session "%s" is already loaded.', $request->sessionId)));
        }
        if (!$this->sessionStore->isResumable($request->sessionId)) {
            throw new JsonRpcException(new Error(ErrorCode::ResourceNotFound, \sprintf('No resumable session "%s".', $request->sessionId)));
        }

        // A session that failed keeps refusing work until the client loads it again: it is replaced, and what it
        // still held ends here.
        if (null !== $failed) {
            $this->sessions->remove($failed);
            $failed->shutdown();
        }

        $session = $this->factory->loaded($this->connection(), $request->sessionId, $this->clientCapabilities);
        $this->sessions->add($session);

        try {
            // The runtime stores the text as it attaches, once it owns the session: a load another live process
            // refuses leaves the session as it was.
            $session->load($cancellation, $clientSystemPrompt);
        } catch (\Throwable $e) {
            // A session that did not load is not kept: the client may load it again.
            $this->sessions->remove($session);
            $session->shutdown();

            throw $e;
        }

        return new LoadSessionResponse(configOptions: $this->configOptions->for($request->sessionId));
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

        return new SetSessionConfigOptionResponse(configOptions: $this->configOptions->for($sessionId));
    }

    public function prompt(PromptRequest $request, Cancellation $cancellation): PromptResponse
    {
        $session = $this->sessions->find($request->sessionId) ?? throw new JsonRpcException(new Error(ErrorCode::ResourceNotFound, \sprintf('Session not found: "%s".', $request->sessionId)));

        return new PromptResponse(stopReason: $session->prompt($this->promptRequestMapper->text($request->prompt), $cancellation));
    }

    public function cancel(CancelNotification $notification): void
    {
        $this->sessions->find($notification->sessionId)?->cancel();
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
        $offered = $this->modelSelection->getOfferedReasoningLevels($sessionId);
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
     * @param list<McpServer> $servers The session-scoped MCP servers of the request
     */
    private function warnAboutClientServers(array $servers): void
    {
        if ([] === $servers) {
            return;
        }

        $this->logger->warning(
            'Session-scoped MCP servers of the ACP client are not supported and were ignored.',
            [
                'component' => 'acp',
                'event_type' => 'acp.client_mcp_servers_ignored',
                'server_count' => \count($servers),
            ],
        );
    }

    /**
     * The system prompt text a client sent for a session, or null when it sent none. Text blocks are joined by
     * newlines, as the blocks of a prompt are. Refused, before anything is created or attached: a mode other than
     * append, which this agent does not offer, a block that is not text, and no text at all.
     */
    private function clientSystemPromptOf(SystemPrompt|JsonNull|null $systemPrompt): ?string
    {
        // What the member holds decides, not whether it is null: the SDK keeps a null the client wrote apart from
        // an omitted member, and neither is a system prompt.
        if (!$systemPrompt instanceof SystemPrompt) {
            return null;
        }
        // The reader names the mode by its enum; a caller may name it by its name.
        $mode = $systemPrompt->mode instanceof SystemPromptMode ? $systemPrompt->mode->value : $systemPrompt->mode;
        if (SystemPromptMode::Append->value !== $mode) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('systemPrompt.mode must be "append": this agent puts the client\'s text after its own system prompt and does not support "%s".', $mode)));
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

        return $text;
    }

    private function connection(): AgentConnection
    {
        return $this->connection ?? throw new \LogicException('The agent serves no connection: it was not bound by AcpAgentProcess.');
    }
}

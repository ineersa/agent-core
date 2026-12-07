<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use Amp\Cancellation;
use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Agent\ProtocolVersion;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\AgentCapabilities;
use Ineersa\AcpSdk\Schema\CancelNotification;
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
use Ineersa\CodingAgent\Acp\DTO\AcpClientCapabilities;
use Ineersa\CodingAgent\Acp\DTO\AcpProcessOptions;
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
            // A temporary session cannot be loaded: the agent that serves only those offers none to load.
            agentCapabilities: new AgentCapabilities(loadSession: !$this->options?->temporary),
            agentInfo: new Implementation(name: self::AGENT_NAME, version: $this->agentVersion),
        );
    }

    public function newSession(NewSessionRequest $request, Cancellation $cancellation): NewSessionResponse
    {
        $this->assertProjectDirectory($request->cwd, 'session/new');
        $this->warnAboutClientServers($request->mcpServers);

        $session = $this->factory->draft($this->connection(), $this->clientCapabilities, $this->options);
        $this->sessions->add($session);

        return new NewSessionResponse(sessionId: $session->sessionId());
    }

    public function loadSession(LoadSessionRequest $request, Cancellation $cancellation): LoadSessionResponse
    {
        if ($this->options?->temporary) {
            // Refused before anything is attached or created: as --temporary with --resume is on `hatfield`.
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, 'session/load cannot be used with --temporary: a temporary session is deleted when it ends and cannot be resumed.'));
        }

        $this->assertProjectDirectory($request->cwd, 'session/load');
        $this->warnAboutClientServers($request->mcpServers);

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
            $session->load($cancellation);
        } catch (\Throwable $e) {
            // A session that did not load is not kept: the client may load it again.
            $this->sessions->remove($session);
            $session->shutdown();

            throw $e;
        }

        return new LoadSessionResponse();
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

    private function connection(): AgentConnection
    {
        return $this->connection ?? throw new \LogicException('The agent serves no connection: it was not bound by AcpAgentProcess.');
    }
}

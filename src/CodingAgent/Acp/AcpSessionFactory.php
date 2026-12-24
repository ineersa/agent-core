<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\CodingAgent\Acp\DTO\AcpClientCapabilities;
use Ineersa\CodingAgent\Acp\DTO\AcpProcessOptions;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionTranscriptProvider;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Creates ACP sessions, each on its own process-mode session client.
 *
 * The client locator builds a new client per call: a client drives one controller and its extension
 * event publisher holds one selected session, so two sessions can never share either.
 */
final class AcpSessionFactory
{
    public function __construct(
        private readonly ContainerInterface $clients,
        private readonly HatfieldSessionStore $sessionStore,
        private readonly AcpEventUpdateMapper $mapper,
        private readonly AcpQuestionMapper $questionMapper,
        private readonly AcpHistoryReplayer $replayer,
        private readonly SessionTranscriptProvider $transcripts,
        private readonly LoggerInterface $logger,
        private readonly ModelResolver $modelResolver,
    ) {
    }

    /**
     * A new, empty session: a stored draft that the first prompt turns into a run.
     *
     * The draft stores the selection the process starts its sessions with, as the draft of the TUI does: the model
     * given or the user's default, and the reasoning level given as far as that model supports it. The controller
     * reads the row when the first prompt starts the run.
     *
     * @param list<array<string, mixed>> $clientMcpServers The MCP servers the client gave the session, in the shape of configured ones
     * @param bool                       $isolated         The client's system prompt replaces Hatfield's context (override mode)
     */
    public function draft(AgentConnection $connection, AcpClientCapabilities $client, ?AcpProcessOptions $options = null, array $clientMcpServers = [], bool $isolated = false): AcpSession
    {
        $options ??= new AcpProcessOptions();
        $model = $options->model ?? $this->modelResolver->resolveInitialModel();
        $reasoning = $this->modelResolver->effectiveDisplayReasoning(
            $this->modelResolver->resolveInitialReasoning($options->reasoning),
            $model,
        );

        return $this->create(
            $connection,
            $this->sessionStore->createSession(draft: true, model: $model, reasoning: $reasoning, temporary: $options->temporary),
            true,
            $client,
            $options->temporary,
            $clientMcpServers,
            $isolated,
        );
    }

    /** A stored session the caller checked to be resumable. */
    public function loaded(AgentConnection $connection, string $sessionId, AcpClientCapabilities $client): AcpSession
    {
        return $this->create($connection, $sessionId, false, $client);
    }

    /**
     * @param list<array<string, mixed>> $clientMcpServers The MCP servers the client gave the session, in the shape of configured ones
     */
    private function create(AgentConnection $connection, string $sessionId, bool $draft, AcpClientCapabilities $capabilities, bool $temporary = false, array $clientMcpServers = [], bool $isolated = false): AcpSession
    {
        $client = $this->clients->get(JsonlProcessAgentSessionClient::class);

        return new AcpSession(
            sessionId: $sessionId,
            draft: $draft,
            temporary: $temporary,
            capabilities: $capabilities,
            client: $client,
            connection: $connection,
            mapper: $this->mapper,
            questionMapper: $this->questionMapper,
            replayer: $this->replayer,
            transcripts: $this->transcripts,
            sessionStore: $this->sessionStore,
            logger: $this->logger,
            modelResolver: $this->modelResolver,
            clientMcpServers: $clientMcpServers,
            isolated: $isolated,
        );
    }
}

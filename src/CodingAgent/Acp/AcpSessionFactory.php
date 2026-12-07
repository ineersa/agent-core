<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\CodingAgent\Acp\DTO\AcpClientCapabilities;
use Ineersa\CodingAgent\Runtime\Contract\SessionTranscriptProviderInterface;
use Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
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
        private readonly SessionTranscriptProviderInterface $transcripts,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** A new, empty session: a stored draft that the first prompt turns into a run. */
    public function draft(AgentConnection $connection, AcpClientCapabilities $client): AcpSession
    {
        return $this->create($connection, $this->sessionStore->createSession(draft: true), true, $client);
    }

    /** A stored session the caller checked to be resumable. */
    public function loaded(AgentConnection $connection, string $sessionId, AcpClientCapabilities $client): AcpSession
    {
        return $this->create($connection, $sessionId, false, $client);
    }

    private function create(AgentConnection $connection, string $sessionId, bool $draft, AcpClientCapabilities $capabilities): AcpSession
    {
        $client = $this->clients->get(JsonlProcessAgentSessionClient::class);

        return new AcpSession(
            sessionId: $sessionId,
            draft: $draft,
            capabilities: $capabilities,
            client: $client,
            connection: $connection,
            mapper: $this->mapper,
            questionMapper: $this->questionMapper,
            replayer: $this->replayer,
            transcripts: $this->transcripts,
            sessionStore: $this->sessionStore,
            logger: $this->logger,
        );
    }
}

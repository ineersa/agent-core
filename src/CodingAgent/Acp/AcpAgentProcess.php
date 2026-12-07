<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Transport\StreamTransport;
use Psr\Log\LoggerInterface;

use function Amp\async;
use function Amp\Future\await;

/**
 * Serves one ACP connection on the event loop and owns the sessions it opened.
 *
 * Standard input carries the client's messages and standard output the agent's, newline-delimited
 * JSON-RPC. The SDK reads the stream on the same Revolt loop the sessions poll their runtime on.
 * When the client disconnects, every session's runtime is stopped before the loop is left.
 */
final class AcpAgentProcess
{
    public function __construct(
        private readonly HatfieldAcpAgent $agent,
        private readonly AcpSessionRegistry $sessions,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Serves the client until it disconnects. */
    public function run(string $agentVersion): void
    {
        $connection = new AgentConnection(
            function (AgentConnection $connection) use ($agentVersion): HatfieldAcpAgent {
                $this->agent->bind($connection, $agentVersion);

                return $this->agent;
            },
            StreamTransport::stdio(),
            $this->logger,
        );

        try {
            // The loop ends with the connection, whatever sessions still poll: it returns once the
            // connection finished, and the SDK answered the handlers still running before that.
            await([async($connection->run(...))]);
        } finally {
            $this->shutdown();
        }
    }

    private function shutdown(): void
    {
        foreach ($this->sessions->all() as $session) {
            try {
                $session->shutdown();
            } catch (\Throwable $e) {
                // One session's runtime failing to stop must not keep the others running.
                $this->logger->error('acp.session_shutdown_failed', [
                    'component' => 'acp',
                    'event_type' => 'acp.session_shutdown_failed',
                    'session_id' => $session->sessionId(),
                    'exception' => $e,
                ]);
            }
        }
        $this->sessions->clear();
    }
}

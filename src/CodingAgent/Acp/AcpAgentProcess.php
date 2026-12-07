<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Transport\Transport;
use Ineersa\CodingAgent\Acp\DTO\AcpProcessOptions;
use Psr\Log\LoggerInterface;

use function Amp\async;
use function Amp\Future\await;

/**
 * Serves one ACP connection on the event loop and owns the sessions it opened.
 *
 * The command passes the standard streams: standard input carries the client's messages and standard
 * output the agent's, newline-delimited JSON-RPC. The SDK reads them on the same Revolt loop the
 * sessions poll their runtime on. When the client disconnects, every session's runtime is stopped
 * before the loop is left.
 */
final class AcpAgentProcess
{
    public function __construct(
        private readonly HatfieldAcpAgent $agent,
        private readonly AcpSessionRegistry $sessions,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Serves the client over the transport until the connection ends, then stops every session it opened.
     * The options are those of the process: what every session it opens starts with.
     */
    public function run(string $agentVersion, Transport $transport, ?AcpProcessOptions $options = null): void
    {
        $connection = new AgentConnection(
            function (AgentConnection $connection) use ($agentVersion, $options): HatfieldAcpAgent {
                $this->agent->bind($connection, $agentVersion, $options);

                return $this->agent;
            },
            $transport,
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

    /** A session whose runtime fails to stop is reported and does not keep the others running. */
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

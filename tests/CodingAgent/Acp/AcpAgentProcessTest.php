<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Transport\Transport;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Acp\AcpAgentProcess;
use Ineersa\CodingAgent\Acp\AcpEventUpdateMapper;
use Ineersa\CodingAgent\Acp\AcpHistoryReplayer;
use Ineersa\CodingAgent\Acp\AcpQuestionMapper;
use Ineersa\CodingAgent\Acp\AcpSession;
use Ineersa\CodingAgent\Acp\AcpSessionRegistry;
use Ineersa\CodingAgent\Acp\DTO\AcpClientCapabilities;
use Ineersa\CodingAgent\Acp\HatfieldAcpAgent;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionTranscriptProvider;
use Ineersa\CodingAgent\Tests\Acp\Support\RecordingAcpTransport;
use Ineersa\CodingAgent\Tests\Acp\Support\UncalledAcpAgent;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;

/**
 * What the process does with the sessions it opened once its connection ended. The connection itself is
 * driven over real pipes by the command tests; here it has already ended, and the runtimes are scripted
 * clients.
 */
#[AllowMockObjectsWithoutExpectations]
final class AcpAgentProcessTest extends IsolatedKernelTestCase
{
    public function testTheEndOfTheConnectionStopsEverySessionThoughTheRuntimeOfOneFailsToStop(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $registry = new AcpSessionRegistry();
        $logger = new TestLogger();

        $failing = $this->createMock(AgentSessionClient::class);
        $failing->method('shutdown')->willThrowException(new \RuntimeException('Controller did not end.'));
        $registry->add($this->session('1', $failing, $store));

        $other = $this->createMock(AgentSessionClient::class);
        $stopped = false;
        $other->method('shutdown')->willReturnCallback(static function () use (&$stopped): void {
            $stopped = true;
        });
        $registry->add($this->session('2', $other, $store));

        // A connection that is over as soon as it is served.
        $ended = new class implements Transport {
            public function receive(): ?string
            {
                return null;
            }

            public function send(string $message): void
            {
            }

            public function close(): void
            {
            }
        };

        (new AcpAgentProcess(self::getContainer()->get(HatfieldAcpAgent::class), $registry, $logger))->run('test', $ended);

        $this->assertTrue($stopped, 'The session after the one whose runtime failed to stop was left running.');
        $this->assertSame([], $registry->all());
        $this->assertSame('acp.session_shutdown_failed', $logger->records[0]['context']['event_type'] ?? null);
        $this->assertSame('1', $logger->records[0]['context']['session_id'] ?? null);
        $this->assertSame('Controller did not end.', $logger->records[0]['context']['exception']?->getMessage());
    }

    private function session(string $sessionId, AgentSessionClient&MockObject $client, HatfieldSessionStore $store): AcpSession
    {
        return new AcpSession(
            sessionId: $sessionId,
            draft: false,
            temporary: false,
            capabilities: new AcpClientCapabilities(formElicitation: true),
            client: $client,
            connection: new AgentConnection(
                static fn (): Agent => new UncalledAcpAgent(),
                new RecordingAcpTransport(),
                new NullLogger(),
            ),
            mapper: new AcpEventUpdateMapper(),
            questionMapper: new AcpQuestionMapper(),
            replayer: new AcpHistoryReplayer(),
            transcripts: self::getContainer()->get(SessionTranscriptProvider::class),
            sessionStore: $store,
            logger: new NullLogger(),
            modelResolver: self::getContainer()->get(ModelResolver::class),
        );
    }
}

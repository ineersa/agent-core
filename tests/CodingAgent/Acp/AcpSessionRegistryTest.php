<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\CodingAgent\Acp\AcpEventUpdateMapper;
use Ineersa\CodingAgent\Acp\AcpHistoryReplayer;
use Ineersa\CodingAgent\Acp\AcpQuestionMapper;
use Ineersa\CodingAgent\Acp\AcpSession;
use Ineersa\CodingAgent\Acp\AcpSessionRegistry;
use Ineersa\CodingAgent\Acp\DTO\AcpClientCapabilities;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionTranscriptProvider;
use Ineersa\CodingAgent\Tests\Acp\Support\RecordingAcpTransport;
use Ineersa\CodingAgent\Tests\Acp\Support\UncalledAcpAgent;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Psr\Log\NullLogger;

final class AcpSessionRegistryTest extends IsolatedKernelTestCase
{
    public function testSessionsAreKeptById(): void
    {
        $registry = new AcpSessionRegistry();
        $first = $this->session('1');
        $second = $this->session('2');

        $registry->add($first);
        $registry->add($second);

        $this->assertSame($first, $registry->find('1'));
        $this->assertSame($second, $registry->find('2'));
        $this->assertNull($registry->find('3'));
        $this->assertSame([$first, $second], $registry->all());
    }

    public function testASessionLeavesTheRegistryOnce(): void
    {
        $registry = new AcpSessionRegistry();
        $registry->add($this->session('1'));

        $registry->remove($registry->find('1'));
        $registry->remove($this->session('1'));

        $this->assertNull($registry->find('1'));
        $this->assertSame([], $registry->all());
    }

    public function testASessionThatWasReplacedDoesNotTakeItsSuccessorOutOfTheRegistry(): void
    {
        $registry = new AcpSessionRegistry();
        $replaced = $this->session('1');
        $successor = $this->session('1');
        $registry->add($replaced);
        $registry->add($successor);

        $registry->remove($replaced);

        $this->assertSame($successor, $registry->find('1'));
    }

    public function testClearEmptiesTheRegistry(): void
    {
        $registry = new AcpSessionRegistry();
        $registry->add($this->session('1'));
        $registry->add($this->session('2'));

        $registry->clear();

        $this->assertNull($registry->find('1'));
        $this->assertNull($registry->find('2'));
        $this->assertSame([], $registry->all());
    }

    /**
     * A session the registry keeps but never runs. The kernel provides the session store, which takes
     * no double; nothing is stored because the session is neither prompted nor shut down.
     */
    private function session(string $sessionId): AcpSession
    {
        return new AcpSession(
            sessionId: $sessionId,
            draft: true,
            temporary: false,
            capabilities: new AcpClientCapabilities(formElicitation: true),
            client: $this->createStub(AgentSessionClient::class),
            connection: new AgentConnection(
                static fn (): Agent => new UncalledAcpAgent(),
                new RecordingAcpTransport(),
                new NullLogger(),
            ),
            mapper: new AcpEventUpdateMapper(),
            questionMapper: new AcpQuestionMapper(),
            replayer: new AcpHistoryReplayer(),
            transcripts: self::getContainer()->get(SessionTranscriptProvider::class),
            sessionStore: self::getContainer()->get(HatfieldSessionStore::class),
            logger: new NullLogger(),
            modelResolver: self::getContainer()->get(ModelResolver::class),
        );
    }
}

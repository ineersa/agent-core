<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\CodingAgent\Acp\AcpEventUpdateMapper;
use Ineersa\CodingAgent\Acp\AcpHistoryReplayer;
use Ineersa\CodingAgent\Acp\AcpQuestionMapper;
use Ineersa\CodingAgent\Acp\AcpSessionFactory;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\SessionTranscriptProviderInterface;
use Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Acp\Support\RecordingAcpTransport;
use Ineersa\CodingAgent\Tests\Acp\Support\UncalledAcpAgent;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * How sessions come into being: a new one is a stored draft, a loaded one is the stored session it names,
 * and each gets a client of its own from the container.
 */
#[AllowMockObjectsWithoutExpectations]
final class AcpSessionFactoryTest extends IsolatedKernelTestCase
{
    public function testANewSessionIsAStoredDraftAndALoadedOneIsTheSessionItNamesEachOnItsOwnClient(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $clients = $this->locator([
            $this->createMock(AgentSessionClient::class),
            $this->createMock(AgentSessionClient::class),
        ]);
        $factory = new AcpSessionFactory(
            $clients,
            $store,
            new AcpEventUpdateMapper(),
            new AcpQuestionMapper(),
            new AcpHistoryReplayer(),
            $this->createMock(SessionTranscriptProviderInterface::class),
            new NullLogger(),
        );
        $connection = new AgentConnection(
            static fn (): Agent => new UncalledAcpAgent(),
            new RecordingAcpTransport(),
            new NullLogger(),
        );

        $draft = $factory->draft($connection, true);
        $loaded = $factory->loaded($connection, 'stored-session', false);

        // A draft is stored, and is no session to resume until its first prompt promoted it.
        $this->assertNotNull($store->findSession($draft->sessionId()));
        $this->assertFalse($store->isResumable($draft->sessionId()));
        $this->assertSame('stored-session', $loaded->sessionId());
        $this->assertNotSame($draft->sessionId(), $loaded->sessionId());

        // One client of the process-mode kind per session: a client drives one controller.
        $this->assertSame([JsonlProcessAgentSessionClient::class, JsonlProcessAgentSessionClient::class], $clients->requests);
    }

    public function testTheContainerHandsOutANewClientForEverySessionThatAsksForOne(): void
    {
        $container = self::getContainer();

        // Never shared: the client of one session keeps one controller and one extension event context.
        $this->assertNotSame($container->get('acp.session_client'), $container->get('acp.session_client'));
    }

    /**
     * A locator that hands out the given clients, one per request in order.
     *
     * @param list<AgentSessionClient> $clients
     */
    private function locator(array $clients): ContainerInterface
    {
        return new class($clients) implements ContainerInterface {
            /** @var list<string> */
            public array $requests = [];

            /** @param list<AgentSessionClient> $clients */
            public function __construct(private array $clients)
            {
            }

            public function get(string $id): mixed
            {
                $this->requests[] = $id;

                return array_shift($this->clients) ?? throw new \LogicException('A third session asked for a client.');
            }

            public function has(string $id): bool
            {
                return JsonlProcessAgentSessionClient::class === $id;
            }
        };
    }
}

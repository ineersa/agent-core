<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\InProcess;

use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\CodingAgent\Application\Message\AttachRun;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\ControllerSessionClientFactory;
use Ineersa\CodingAgent\Tests\Support\RecordingAgentRunner;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * @covers \Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient
 */
final class InProcessAgentSessionClientTest extends IsolatedKernelTestCase
{
    #[Test]
    public function attachRefreshesGeneratedInstructionsOnEveryResume(): void
    {
        $runId = self::getContainer()->get(HatfieldSessionStore::class)->createSession();
        $bus = new TestMessageBus();
        $client = $this->client(commandBus: $bus);

        $this->assertSame($runId, $client->attach($runId)->runId);
        $this->assertCount(1, $bus->messages);
        $refresh = $bus->messages[0];
        $this->assertInstanceOf(AttachRun::class, $refresh);
        $this->assertSame($runId, $refresh->runId);
        $this->assertSame('system', $refresh->messages[0]->role);
        $this->assertNotEmpty($refresh->messages[0]->content);

        $client->attach($runId);
        $this->assertCount(2, $bus->messages);
        $this->assertInstanceOf(AttachRun::class, $bus->messages[1]);
    }

    #[Test]
    public function attachRejectsMissingSessionWithoutDispatchingRefresh(): void
    {
        $bus = new TestMessageBus();
        try {
            $this->client(commandBus: $bus)->attach('missing-session');
            $this->fail('Missing session must not acquire refreshed state.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Session "missing-session" not found.', $error->getMessage());
        }
        $this->assertSame([], $bus->messages);
    }

    private function client(TestMessageBus $commandBus): InProcessAgentSessionClient
    {
        return ControllerSessionClientFactory::create(self::getContainer(), new RecordingAgentRunner(), $commandBus);
    }
}

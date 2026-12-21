<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\CommandHandler;

use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\CodingAgent\Application\Message\AttachRun;
use Ineersa\CodingAgent\Runtime\Controller\CommandHandler\ResumeHandler;
use Ineersa\CodingAgent\Runtime\Controller\Event\ControllerCommandEvent;
use Ineersa\CodingAgent\Runtime\Controller\SessionBootstrapDelivery;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeCommand;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\ControllerSessionClientFactory;
use Ineersa\CodingAgent\Tests\Support\RecordingAgentRunner;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Thesis: JSONL resume command must passive-attach only (no AgentCore Continue).
 */
#[CoversClass(ResumeHandler::class)]
final class ResumeHandlerTest extends IsolatedKernelTestCase
{
    protected function tearDown(): void
    {
        self::getContainer()->get(SessionBootstrapDelivery::class)->cancel();
        parent::tearDown();
    }

    public function testResumeJsonlCommandCallsAttachAndEmitsRunResumed(): void
    {
        $runId = self::getContainer()->get(HatfieldSessionStore::class)->createSession();
        $bus = new TestMessageBus();
        $runner = new RecordingAgentRunner();
        $handler = new ResumeHandler(ControllerSessionClientFactory::create(self::getContainer(), $runner, $bus), self::getContainer()->get(SessionBootstrapDelivery::class));

        $emitted = [];
        $emit = static function (RuntimeEvent $event) use (&$emitted): void {
            $emitted[] = $event;
        };

        $command = new RuntimeCommand(
            id: 'cmd_resume_1',
            type: 'resume',
            runId: $runId,
        );

        $handler(new ControllerCommandEvent($command, $emit));

        $this->assertCount(1, $bus->messages);
        $this->assertInstanceOf(AttachRun::class, $bus->messages[0]);
        $this->assertSame($runId, $bus->messages[0]->runId);
        $this->assertSame([], $runner->calls, 'Resume attaches passively: nothing reaches the AgentCore runner.');
        $this->assertCount(1, $emitted);
        $this->assertSame(RuntimeEventTypeEnum::RunResumed->value, $emitted[0]->type);
        $this->assertSame($runId, $emitted[0]->runId);
        $this->assertSame('bootstrapping', $emitted[0]->payload['status'] ?? null);
    }

    public function testEmitsProtocolErrorWhenRunIdMissing(): void
    {
        $bus = new TestMessageBus();
        $handler = new ResumeHandler(ControllerSessionClientFactory::create(self::getContainer(), new RecordingAgentRunner(), $bus), self::getContainer()->get(SessionBootstrapDelivery::class));

        $emitted = [];
        $emit = static function (RuntimeEvent $event) use (&$emitted): void {
            $emitted[] = $event;
        };

        $command = new RuntimeCommand(id: 'cmd_2', type: 'resume', runId: '');
        $handler(new ControllerCommandEvent($command, $emit));

        $this->assertSame([], $bus->messages);
        $this->assertCount(1, $emitted);
        $this->assertSame(RuntimeEventTypeEnum::ProtocolError->value, $emitted[0]->type);
    }
}

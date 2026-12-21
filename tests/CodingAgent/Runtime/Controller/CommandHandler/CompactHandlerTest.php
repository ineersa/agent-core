<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\CommandHandler;

use Ineersa\CodingAgent\Runtime\Controller\CommandHandler\CompactHandler;
use Ineersa\CodingAgent\Runtime\Controller\Event\ControllerCommandEvent;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeCommand;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Tests\Support\ControllerSessionClientFactory;
use Ineersa\CodingAgent\Tests\Support\RecordingAgentRunner;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(CompactHandler::class)]
final class CompactHandlerTest extends IsolatedKernelTestCase
{
    private RecordingAgentRunner $runner;

    private InProcessAgentSessionClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runner = new RecordingAgentRunner();
        $this->client = ControllerSessionClientFactory::create(self::getContainer(), $this->runner);
    }

    public function testDispatchesCompactToClient(): void
    {
        $handler = new CompactHandler($this->client);

        $command = new RuntimeCommand(
            id: 'cmd_1',
            type: 'compact',
            runId: 'run-123',
            payload: ['custom_instructions' => 'Focus on key points.'],
        );

        $event = new ControllerCommandEvent($command, static function (): void {});
        $handler($event);

        $this->assertSame([['method' => 'compact', 'runId' => 'run-123', 'arguments' => ['custom_instructions' => 'Focus on key points.']]], $this->runner->calls);
    }

    public function testDispatchesCompactWithoutCustomInstructions(): void
    {
        $handler = new CompactHandler($this->client);

        $command = new RuntimeCommand(
            id: 'cmd_2',
            type: 'compact',
            runId: 'run-456',
            payload: [],
        );

        $event = new ControllerCommandEvent($command, static function (): void {});
        $handler($event);

        $this->assertSame([['method' => 'compact', 'runId' => 'run-456', 'arguments' => ['custom_instructions' => null]]], $this->runner->calls);
    }

    public function testEmitsProtocolErrorWhenRunIdMissing(): void
    {
        $handler = new CompactHandler($this->client);

        $emittedEvents = [];
        $emit = static function (RuntimeEvent $event) use (&$emittedEvents): void {
            $emittedEvents[] = $event;
        };

        $command = new RuntimeCommand(
            id: 'cmd_3',
            type: 'compact',
            runId: '',
            payload: [],
        );

        $event = new ControllerCommandEvent($command, $emit);
        $handler($event);

        $this->assertSame([], $this->runner->calls);
        $this->assertCount(1, $emittedEvents);
        $this->assertSame(RuntimeEventTypeEnum::ProtocolError->value, $emittedEvents[0]->type);
        $this->assertStringContainsString('compact requires runId', $emittedEvents[0]->payload['error'] ?? '');
    }
}

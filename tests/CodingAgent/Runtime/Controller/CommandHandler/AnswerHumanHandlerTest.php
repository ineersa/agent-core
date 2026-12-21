<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\CommandHandler;

use Ineersa\CodingAgent\Runtime\Controller\CommandHandler\AnswerHumanHandler;
use Ineersa\CodingAgent\Runtime\Controller\Event\ControllerCommandEvent;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeCommand;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Tests\Support\ControllerSessionClientFactory;
use Ineersa\CodingAgent\Tests\Support\RecordingAgentRunner;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(AnswerHumanHandler::class)]
final class AnswerHumanHandlerTest extends IsolatedKernelTestCase
{
    private RecordingAgentRunner $runner;

    private InProcessAgentSessionClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runner = new RecordingAgentRunner();
        $this->client = ControllerSessionClientFactory::create(self::getContainer(), $this->runner);
    }

    public function testDispatchesAnswerHumanToClient(): void
    {
        $handler = new AnswerHumanHandler($this->client);

        $command = new RuntimeCommand(
            id: 'cmd_1',
            type: 'answer_human',
            runId: 'run-123',
            payload: [
                'question_id' => 'sg_abc',
                'answer' => '✅ Allow',
            ],
        );

        $event = new ControllerCommandEvent($command, static function (): void {});
        $handler($event);

        $this->assertNotNull($this->runner->last());
        $this->assertSame('answerHuman', $this->runner->last()['method']);
        $this->assertSame('sg_abc', $this->runner->last()['arguments']['question_id'] ?? null);
        $this->assertSame('✅ Allow', $this->runner->last()['arguments']['answer'] ?? null);
    }

    public function testEmitsProtocolErrorWhenRunIdMissing(): void
    {
        $handler = new AnswerHumanHandler($this->client);

        $emittedEvents = [];
        $emit = static function (RuntimeEvent $event) use (&$emittedEvents): void {
            $emittedEvents[] = $event;
        };

        $command = new RuntimeCommand(
            id: 'cmd_2',
            type: 'answer_human',
            runId: '',
            payload: ['question_id' => 'sg_abc'],
        );

        $event = new ControllerCommandEvent($command, $emit);
        $handler($event);

        $this->assertSame([], $this->runner->calls);
        $this->assertCount(1, $emittedEvents);
        $this->assertSame(RuntimeEventTypeEnum::ProtocolError->value, $emittedEvents[0]->type);
    }

    public function testEmitsProtocolErrorWhenQuestionIdMissing(): void
    {
        $handler = new AnswerHumanHandler($this->client);

        $emittedEvents = [];
        $emit = static function (RuntimeEvent $event) use (&$emittedEvents): void {
            $emittedEvents[] = $event;
        };

        $command = new RuntimeCommand(
            id: 'cmd_3',
            type: 'answer_human',
            runId: 'run-456',
            payload: ['answer' => 'Deny'],
        );

        $event = new ControllerCommandEvent($command, $emit);
        $handler($event);

        $this->assertSame([], $this->runner->calls);
        $this->assertCount(1, $emittedEvents);
        $this->assertSame(RuntimeEventTypeEnum::ProtocolError->value, $emittedEvents[0]->type);
        $this->assertSame('run-456', $emittedEvents[0]->runId);
    }

    public function testEmitsProtocolErrorWhenAnswerMissing(): void
    {
        $handler = new AnswerHumanHandler($this->client);

        $emittedEvents = [];
        $emit = static function (RuntimeEvent $event) use (&$emittedEvents): void {
            $emittedEvents[] = $event;
        };

        $command = new RuntimeCommand(
            id: 'cmd_5',
            type: 'answer_human',
            runId: 'run-999',
            payload: ['question_id' => 'sg_def'],
        );

        $event = new ControllerCommandEvent($command, $emit);
        $handler($event);

        // Missing answer must be rejected with protocol.error — safety-critical
        // approvals must never pass null/missing through silently.
        $this->assertSame([], $this->runner->calls);
        $this->assertCount(1, $emittedEvents);
        $this->assertSame(RuntimeEventTypeEnum::ProtocolError->value, $emittedEvents[0]->type);
    }

    public function testEmitsProtocolErrorWhenAnswerEmpty(): void
    {
        $handler = new AnswerHumanHandler($this->client);

        $emittedEvents = [];
        $emit = static function (RuntimeEvent $event) use (&$emittedEvents): void {
            $emittedEvents[] = $event;
        };

        $command = new RuntimeCommand(
            id: 'cmd_6',
            type: 'answer_human',
            runId: 'run-111',
            payload: ['question_id' => 'sg_ghi', 'answer' => ''],
        );

        $event = new ControllerCommandEvent($command, $emit);
        $handler($event);

        $this->assertSame([], $this->runner->calls);
        $this->assertCount(1, $emittedEvents);
        $this->assertSame(RuntimeEventTypeEnum::ProtocolError->value, $emittedEvents[0]->type);
    }

    public function testEmitsProtocolErrorWhenAnswerNonScalar(): void
    {
        $handler = new AnswerHumanHandler($this->client);

        $emittedEvents = [];
        $emit = static function (RuntimeEvent $event) use (&$emittedEvents): void {
            $emittedEvents[] = $event;
        };

        $command = new RuntimeCommand(
            id: 'cmd_7',
            type: 'answer_human',
            runId: 'run-222',
            payload: ['question_id' => 'sg_jkl', 'answer' => ['nested' => 'array']],
        );

        $event = new ControllerCommandEvent($command, $emit);
        $handler($event);

        $this->assertSame([], $this->runner->calls);
        $this->assertCount(1, $emittedEvents);
        $this->assertSame(RuntimeEventTypeEnum::ProtocolError->value, $emittedEvents[0]->type);
    }

    // ── QH-06 follow-up: boolean false must pass the gate (regression guard) ──

    public function testDispatchesBooleanFalseAnswer(): void
    {
        $handler = new AnswerHumanHandler($this->client);

        $command = new RuntimeCommand(
            id: 'cmd_bool_false',
            type: 'answer_human',
            runId: 'run-bool',
            payload: [
                'question_id' => 'q_confirm',
                'answer' => false,
            ],
        );

        $event = new ControllerCommandEvent($command, static function (): void {});
        $handler($event);

        // Boolean false must dispatch (confirm "No" answers). The gate at
        // line ~61 accepts is_scalar(false) and is not a string, so it must
        // NOT be rejected as ProtocolError. If a future refactor reverts the
        // gate to '' === (string) $answer, this test fails.
        $this->assertNotNull($this->runner->last());
        $this->assertSame('answerHuman', $this->runner->last()['method']);
        $this->assertSame('q_confirm', $this->runner->last()['arguments']['question_id'] ?? null);
        $this->assertFalse($this->runner->last()['arguments']['answer'] ?? null);
    }

    public function testDispatchesBooleanTrueAnswer(): void
    {
        $handler = new AnswerHumanHandler($this->client);

        $command = new RuntimeCommand(
            id: 'cmd_bool_true',
            type: 'answer_human',
            runId: 'run-bool',
            payload: [
                'question_id' => 'q_confirm',
                'answer' => true,
            ],
        );

        $event = new ControllerCommandEvent($command, static function (): void {});
        $handler($event);

        // Boolean true must dispatch (confirm "Yes" answers).
        $this->assertNotNull($this->runner->last());
        $this->assertSame('answerHuman', $this->runner->last()['method']);
        $this->assertSame('q_confirm', $this->runner->last()['arguments']['question_id'] ?? null);
        $this->assertTrue($this->runner->last()['arguments']['answer'] ?? null);
    }

    public function testEmitsProtocolErrorWhenAnswerIsExplicitNull(): void
    {
        $handler = new AnswerHumanHandler($this->client);

        $emittedEvents = [];
        $emit = static function (RuntimeEvent $event) use (&$emittedEvents): void {
            $emittedEvents[] = $event;
        };

        $command = new RuntimeCommand(
            id: 'cmd_null',
            type: 'answer_human',
            runId: 'run-null',
            payload: [
                'question_id' => 'q_null',
                'answer' => null,
            ],
        );

        $event = new ControllerCommandEvent($command, $emit);
        $handler($event);

        // Explicit null is not scalar → must be rejected. Protects against
        // a future gate relaxing is_scalar without guarding null.
        $this->assertSame([], $this->runner->calls);
        $this->assertCount(1, $emittedEvents);
        $this->assertSame(RuntimeEventTypeEnum::ProtocolError->value, $emittedEvents[0]->type);
    }
}

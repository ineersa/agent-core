<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Application\Replay;

use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Replay\ReplayAssistantMessageFactory;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\AgentMessageConverter;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ConversationHistoryConversion;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;

final class RunStateReducerTest extends TestCase
{
    public function testReplayIgnoresLegacyCommandOptionsButAppliesTheMessage(): void
    {
        $message = ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'legacy message']]];
        $state = $this->reducer()->replay(RunState::queued('legacy'), [
            new RunEvent('legacy', 1, 1, 'agent_command_queued', [
                'kind' => 'steer', 'idempotency_key' => 'key', 'options' => [],
            ]),
            new RunEvent('legacy', 2, 1, 'agent_command_applied', [
                'kind' => 'steer', 'idempotency_key' => 'key', 'options' => ['cancel_safe' => false], 'message' => $message,
            ]),
        ]);

        $this->assertSame(RunStatus::Running, $state->status);
        $this->assertSame(2, $state->lastSeq);
        $this->assertCount(1, $state->messages);
        $this->assertSame($message['content'], $state->messages[0]->toArray()['content']);
    }

    public function testOnlyExplicitDeferredContinuationResumesIdleTerminalOwners(): void
    {
        $reducer = $this->reducer();
        $resume = new RunEvent('repair', 2, 0, 'agent_command_applied', ['kind' => 'continue', 'reason' => 'deferred_continuation']);
        foreach ([RunStatus::Completed, RunStatus::Failed] as $status) {
            $terminal = new RunEvent('repair', 1, 0, 'agent_end', ['reason' => $status->value]);
            $result = $reducer->replay(RunState::queued('repair'), [$terminal, $resume]);
            $this->assertSame(RunStatus::Running, $result->status);
            $this->assertNull($result->errorMessage);
            $this->assertSame([], $result->messages);
            $unsupported = $reducer->replay(RunState::queued('repair'), [$terminal, new RunEvent('repair', 2, 0, 'agent_command_applied', ['kind' => 'continue'])]);
            $this->assertSame($status, $unsupported->status);
        }
        foreach ([
            [new RunEvent('repair', 1, 0, 'waiting_human', ['question_id' => 'question']), RunStatus::WaitingHuman],
            [new RunEvent('repair', 1, 0, 'agent_end', ['reason' => 'cancelled']), RunStatus::Cancelled],
            [new RunEvent('repair', 1, 0, 'run_started', []), RunStatus::Running],
        ] as [$event, $status]) {
            $this->assertSame($status, $reducer->replay(RunState::queued('repair'), [$event, $resume])->status);
        }
    }

    public function testStreamingReplayReleasesProcessedRecordsAndKeepsActualSequence(): void
    {
        $events = (static function (): \Generator {
            for ($seq = 1; $seq < 100; $seq += 10) {
                $event = new RunEvent('streaming', $seq, 0, 'ignored', ['body' => str_repeat('x', 1024 * 1024)]);
                $reference = \WeakReference::create($event);
                yield $event;
                unset($event);
                // Generator::current retains the yielded value until its next yield.
                // Advance with a small record before asserting the large body is released.
                yield new RunEvent('streaming', $seq + 3, 0, 'ignored', []);
                self::assertNull($reference->get());
            }
        })();

        $state = $this->reducer()->replay(RunState::queued('streaming'), $events);

        $this->assertSame(94, $state->lastSeq);
        $this->assertSame([], $state->messages);
        $this->assertFalse($events->valid());
    }

    public function testStreamingAndArrayInputsProduceTheSameState(): void
    {
        $events = [
            new RunEvent('streaming', 1, 7, 'turn_advanced', ['turn_no' => 7]),
            new RunEvent('streaming', 8, 7, 'agent_end', ['reason' => 'completed']),
        ];
        $source = (static function () use ($events): \Generator { yield from $events; })();
        $reducer = $this->reducer();

        $state = $reducer->replay(RunState::queued('streaming'), $source);

        $this->assertEquals($reducer->replay(RunState::queued('streaming'), $events), $state);
        $this->assertSame(RunStatus::Completed, $state->status);
        $this->assertSame(7, $state->turnNo);
        $this->assertSame(8, $state->lastSeq);
    }

    public function testPartialStreamFailureDoesNotReturnAState(): void
    {
        $events = (static function (): \Generator {
            yield new RunEvent('streaming', 1, 0, 'ignored', []);
            throw new \RuntimeException('Canonical record read failed.');
        })();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Canonical record read failed.');
        $this->reducer()->replay(RunState::queued('streaming'), $events);
    }

    public function testCommittedStructuredResultReplaysWithoutCopyingItIntoDetails(): void
    {
        $codec = new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer());
        $result = new ToolCallResult('run', 1, 'step', 1, 'key', 'call', 0, new ToolResult('call', 'fixture', [], explicitNullStructuredContent: true), toolName: 'fixture');
        $state = $this->reducer()->replay(RunState::queued('run'), [
            new RunEvent('run', 1, 1, RunEventTypeEnum::ToolExecutionEnd->value, $codec->toEventPayload($result)),
            new RunEvent('run', 2, 1, RunEventTypeEnum::ToolBatchCommitted->value, []),
        ]);

        $this->assertCount(1, $state->messages);
        $message = $state->messages[0];
        $this->assertInstanceOf(ToolResult::class, $message->toolResponse);
        $this->assertTrue($message->toolResponse->carriesStructuredContent());
        $this->assertNull($message->toolResponse->structuredContent);
        $this->assertSame([], $message->content);
        $this->assertNull($message->details);
    }

    public function testSerializedToolFailureReachesModelIntactAfterReplay(): void
    {
        $json = '{"content":[{"type":"text","text":"Original diagnostic","annotations":{"priority":0.5}}],"isError":true,"structuredContent":null,"_meta":{"example/trace":"xyz"}}';
        $codec = new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer());
        $result = new ToolCallResult('run', 1, 'step', 1, 'key', 'call', 0, new ToolResult('call', 'fixture', [['type' => 'text', 'text' => $json]], details: ['serialized_tool_response' => true], isError: true), isError: true, toolName: 'fixture');
        $payload = json_decode(json_encode($codec->toEventPayload($result), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
        $state = $this->reducer()->replay(RunState::queued('run'), [
            new RunEvent('run', 1, 1, RunEventTypeEnum::ToolExecutionEnd->value, $payload),
            new RunEvent('run', 2, 1, RunEventTypeEnum::ToolBatchCommitted->value, []),
        ]);

        $this->assertEquals($result->result, $state->messages[0]->toolResponse);
        $converter = new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock(), denormalizer: AttributeSerializerValidatorTestFactory::serializer());
        $this->assertSame(['content' => [['type' => 'text', 'text' => $json]], 'isError' => true, 'details' => []],
            json_decode($converter->toMessageBag($state->messages)->getMessages()[0]->asText(), true, flags: \JSON_THROW_ON_ERROR));
    }

    private function reducer(): RunStateReducer
    {
        return new RunStateReducer(
            AttributeSerializerValidatorTestFactory::denormalizer(),
            new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()),
            messageNormalizer: new AgentMessageNormalizer(),
            assistantMessageFactory: new ReplayAssistantMessageFactory(),
        );
    }
}

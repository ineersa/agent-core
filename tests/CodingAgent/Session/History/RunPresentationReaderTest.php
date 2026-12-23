<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session\History;

use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Replay\ReplayAssistantMessageFactory;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Replay\RunStateRebuilderInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\History\RunPresentationReader;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class RunPresentationReaderTest extends IsolatedKernelTestCase
{
    public function testRealArchiveCompactionDiscardAndSuppressedSeeds(): void
    {
        $run = self::getContainer()->get(HatfieldSessionStore::class)->createSession('presentation');
        $events = self::getContainer()->get(EventStoreInterface::class);
        $append = static function (int $turn, string $type, array $payload = []) use ($run, $events): void {
            PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, $turn, $type, $payload));
        };
        $append(0, 'run_started', ['payload' => ['messages' => [$this->message('system', 'SYSTEM_SECRET'), $this->message('user', 'initial')]]]);
        $append(2, 'turn_advanced', ['turn_no' => 2]);
        $append(2, 'llm_step_completed', ['assistant_message' => $this->message('assistant', 'old')]);
        $append(7, 'turn_advanced', ['turn_no' => 7]);
        $append(7, 'llm_step_completed', ['assistant_message' => $this->message('assistant', 'DISCARDED_SECRET')]);
        $append(2, 'history_position_set', ['position_turn_no' => 2, 'reason' => 'history_select']);
        $append(2, 'history_tail_discarded', ['after_turn_no' => 2]);
        $append(2, 'context_compacted', ['messages' => [$this->message('system', 'COMPACTION_SYSTEM_SECRET'), $this->message('user', 'compacted prompt'), $this->message('assistant', 'checkpoint')]]);
        $append(2, 'context_refreshed', ['messages' => [$this->message('system', 'NEW_SYSTEM_SECRET'), $this->message('user-context', 'GENERATED_SECRET', ['source' => 'agents_context'])]]);
        $assistant = $this->message('assistant', str_repeat('Visible answer ', 100));
        $assistant['tool_calls'] = [['id' => 'call_current', 'function' => ['name' => 'read', 'arguments' => 'ARGUMENT_SECRET']]];
        $assistant['details'] = ['thinking' => 'REASONING_SECRET'];
        $append(2, 'llm_step_completed', ['assistant_message' => $assistant]);
        $append(2, 'agent_end', ['reason' => 'completed']);
        $append(2, 'agent_command_queued', ['kind' => 'follow_up']);
        $append(2, 'agent_command_applied', ['kind' => 'follow_up', 'message' => $this->message('user', 'SUPPRESSED_SECRET')]);
        $append(2, 'history_position_set', ['position_turn_no' => 2, 'reason' => 'history_select']);
        $cut = $events->latestSequenceFor($run);
        self::getContainer()->get(RunOperationalProjectionRepository::class)->replace(new RunState(runId: $run, status: RunStatus::Completed, turnNo: 2, lastSeq: $cut));
        $product = self::getContainer()->get(RunPresentationReader::class)->read($run, 1, 240);
        $this->assertNotNull($product);
        $this->assertSame(5, $product->messageCount);
        $this->assertSame(3, $product->eligibleMessageCount);
        // A selected position carries no work over, as in execution replay.
        $this->assertSame(RunStatus::Completed, $product->status);
        $this->assertSame(0, $product->pendingToolCallCount);
        $this->assertNull($product->firstPendingToolCallId);
        $this->assertSame(2, $product->turnNo);
        $this->assertSame($cut, $product->lastSeq);
        $this->assertCount(1, $product->historyRecords);
        $this->assertLessThanOrEqual(800, mb_strlen($product->assistantExcerpt));
        $this->assertStringContainsString('Visible answer', $product->historyRecords[0]['summary']);
        $this->assertStringNotContainsString('SECRET', json_encode($product->historyRecords, \JSON_THROW_ON_ERROR).$product->assistantExcerpt);
    }

    public function testHistoricalStatusDoesNotDependOnDisposableOperationalRows(): void
    {
        $run = self::getContainer()->get(HatfieldSessionStore::class)->createSession('stale presentation');
        $events = self::getContainer()->get(EventStoreInterface::class);
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['messages' => []]]));
        self::getContainer()->get(RunOperationalProjectionRepository::class)->replace(new RunState(runId: $run, status: RunStatus::Completed, lastSeq: 0));
        $product = self::getContainer()->get(RunPresentationReader::class)->read($run, 1, 240);
        $this->assertSame(RunStatus::Running, $product->status);
        self::getContainer()->get(RunOperationalProjectionRepository::class)->deleteForOwnerSession($run);
        $product = self::getContainer()->get(RunPresentationReader::class)->read($run, 1, 240);
        $this->assertSame(RunStatus::Running, $product->status);
    }

    public function testRunStartedMessagesReplaceTheRefreshedContextOfAShellOnlySession(): void
    {
        $run = self::getContainer()->get(HatfieldSessionStore::class)->createSession('shell only presentation');
        $events = self::getContainer()->get(EventStoreInterface::class);
        $context = [$this->message('system', 'system prompt'), $this->message('user-context', 'instructions', ['source' => 'agents_context'])];
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, 'context_refreshed', ['messages' => $context]));
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['messages' => []]]));
        $this->assertSame(2, self::getContainer()->get(RunPresentationReader::class)->read($run, 2, 240)?->messageCount);
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['messages' => [...$context, $this->message('user', 'hello')]]]));

        $execution = self::getContainer()->get(RunStateRebuilderInterface::class)->rebuildIfStale(RunState::queued($run), $run)->rebuiltState;
        $product = self::getContainer()->get(RunPresentationReader::class)->read($run, 2, 240);

        $this->assertCount(3, $execution->messages);
        $this->assertSame(3, $product->messageCount);
        $this->assertSame(1, $product->eligibleMessageCount);
    }

    #[DataProvider('terminalEvents')]
    public function testResultsOfAnUncommittedBatchStayUntilTheNextAssistantMessage(string $type, array $payload, RunStatus $status): void
    {
        $run = self::getContainer()->get(HatfieldSessionStore::class)->createSession('terminal presentation');
        $events = self::getContainer()->get(EventStoreInterface::class);
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['messages' => []]]));
        $assistant = $this->message('assistant', 'Partial work');
        $assistant['tool_calls'] = [['id' => 'pending_call', 'function' => ['name' => 'read', 'arguments' => '{}']]];
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, 'llm_step_completed', ['assistant_message' => $assistant]));
        $codec = self::getContainer()->get(ToolExecutionEndPayloadCodec::class);
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, 'tool_execution_end', $codec->toEventPayload(new ToolCallResult($run, 0, 'old-step', 1, 'old-result', 'pending_call', 0, ['tool_name' => 'read', 'output' => 'old uncommitted result']))));
        $reader = self::getContainer()->get(RunPresentationReader::class);
        $before = $reader->read($run, 0, 800);
        $this->assertNotNull($before);
        $this->assertSame(1, $before->pendingToolCallCount);
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, $type, $payload));
        $execution = self::getContainer()->get(RunStateRebuilderInterface::class)->rebuildIfStale(RunState::queued($run), $run)->rebuiltState;
        $this->assertNotNull($execution);
        $cancelled = RunStatus::Cancelled === $status;
        $this->assertSame($cancelled ? [] : ['pending_call' => true], $execution->pendingToolCalls);
        $this->assertCount(1, $execution->messages);
        $product = $reader->read($run, 0, 800);
        $this->assertNotNull($product);
        $this->assertSame($status, $product->status);
        $this->assertSame($cancelled ? 0 : 1, $product->pendingToolCallCount);
        $this->assertSame($cancelled ? null : 'pending_call', $product->firstPendingToolCallId);
        $this->assertSame(\count($execution->pendingToolCalls), $product->pendingToolCallCount);
        $this->assertSame(\count($execution->messages), $product->messageCount);
        $this->assertSame('Partial work', $product->assistantExcerpt);

        // Repair may still commit the old batch, so the terminal event keeps its
        // results. The next assistant message ends that batch, and committing
        // the new one must not add them.
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'new-step']));
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 1, 'agent_command_applied', ['kind' => 'follow_up', 'message' => $this->message('user', 'Continue')]));
        $next = $this->message('assistant', 'New work');
        $next['tool_calls'] = [['id' => 'new_call', 'function' => ['name' => 'read', 'arguments' => '{}']]];
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 1, 'llm_step_completed', ['assistant_message' => $next]));
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 1, 'tool_execution_end', $codec->toEventPayload(new ToolCallResult($run, 1, 'new-step', 1, 'new-result', 'new_call', 0, ['tool_name' => 'read', 'output' => 'new result']))));
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 1, 'tool_batch_committed'));
        $resumedExecution = self::getContainer()->get(RunStateRebuilderInterface::class)->rebuildIfStale(RunState::queued($run), $run)->rebuiltState;
        $this->assertNotNull($resumedExecution);
        $this->assertCount(4, $resumedExecution->messages);
        $this->assertSame(['new_call'], array_values(array_filter(array_map(static fn (AgentMessage $message): ?string => $message->toolCallId, $resumedExecution->messages))));
        $this->assertSame([], $resumedExecution->pendingToolCalls);
        $resumed = $reader->read($run, 0, 800);
        $this->assertNotNull($resumed);
        $this->assertSame(4, $resumed->messageCount);
        $this->assertSame(0, $resumed->pendingToolCallCount);
        $this->assertSame(\count($resumedExecution->messages), $resumed->messageCount);
        $this->assertSame(\count($resumedExecution->pendingToolCalls), $resumed->pendingToolCallCount);
    }

    /** @return iterable<string, array{string, array<string, mixed>, RunStatus}> */
    public static function terminalEvents(): iterable
    {
        yield 'failed end' => ['agent_end', ['reason' => 'failed'], RunStatus::Failed];
        yield 'cancelled end' => ['agent_end', ['reason' => 'cancelled'], RunStatus::Cancelled];
        yield 'llm failure' => ['llm_step_failed', ['error' => ['message' => 'failed']], RunStatus::Failed];
    }

    public function testDecodedLargePayloadsAreReleasedInBothArchivePasses(): void
    {
        $run = self::getContainer()->get(HatfieldSessionStore::class)->createSession('bounded presentation');
        // Physical archive fixtures do not need live runtime event publication.
        $events = self::getContainer()->get(SessionRunEventStore::class);
        for ($i = 0; $i < 12; ++$i) {
            PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, 'agent_command_applied', ['kind' => 'follow_up', 'message' => $this->message('user', str_repeat('x', 1024 * 1024))]));
        }
        $cut = $events->latestSequenceFor($run);
        self::getContainer()->get(RunOperationalProjectionRepository::class)->replace(new RunState(runId: $run, status: RunStatus::Completed, lastSeq: $cut));
        $observed = $this->createMock(EventStoreInterface::class);
        $observed->method('latestSequenceFor')->willReturn($cut);
        $observed->expects($this->exactly(2))->method('rangeFor')->with($run, 1, $cut)->willReturnCallback(static function (string $id, int $from, int $to) use ($events): iterable {
            $refs = [];
            foreach ($events->rangeFor($id, $from, $to) as $event) {
                if (2 === \count($refs)) {
                    self::assertNull(array_shift($refs)->get());
                }
                $refs[] = \WeakReference::create($event);
                yield $event;
            }
        });
        $reader = new RunPresentationReader($observed, self::getContainer()->get(RunLockManager::class), new ReplayAssistantMessageFactory(), self::getContainer()->get(ToolExecutionEndPayloadCodec::class), sources: self::getContainer()->get(RunHistorySourceProviderInterface::class));
        $product = $reader->read($run, 2, 240);
        $this->assertSame(12, $product->messageCount);
        $this->assertSame(12, $product->eligibleMessageCount);
        $this->assertCount(2, $product->historyRecords);
        foreach ($product->historyRecords as $line) {
            $this->assertLessThanOrEqual(240, mb_strlen($line['summary']));
        }
    }

    public function testCommittedToolMessagesCountWithoutRetainingResultOrReasoningBodies(): void
    {
        $run = self::getContainer()->get(HatfieldSessionStore::class)->createSession('tool presentation');
        $events = self::getContainer()->get(SessionRunEventStore::class);
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['messages' => [$this->message('system', 'secret'), $this->message('user', 'prompt')]]]));
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, 'llm_step_completed', ['assistant_message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'call']]]]));
        $codec = self::getContainer()->get(ToolExecutionEndPayloadCodec::class);
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, 'tool_execution_end', $codec->toEventPayload(new ToolCallResult(runId: $run, turnNo: 0, stepId: 'step', attempt: 1, idempotencyKey: 'result', toolCallId: 'call', orderIndex: 0, result: ['tool_name' => 'read', 'output' => 'TOOL_SECRET']))));
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, 'tool_batch_committed'));
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, 'llm_step_completed', ['assistant_message' => ['role' => 'assistant', 'content' => null, 'details' => ['thinking' => 'REASONING_SECRET']]]));
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, 'agent_end', ['reason' => 'completed']));
        $product = self::getContainer()->get(RunPresentationReader::class)->read($run, 2, 240);
        $this->assertSame(4, $product->messageCount);
        $this->assertSame(2, $product->eligibleMessageCount);
        $this->assertSame(0, $product->pendingToolCallCount);
        $this->assertSame('Completed with status completed.', $product->assistantExcerpt);
        $this->assertFalse($product->includeAssistantExcerpt);
        $this->assertTrue($product->hasAssistantMessage);
        $this->assertStringNotContainsString('SECRET', json_encode($product->historyRecords, \JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private function message(string $role, string $text, array $metadata = []): array
    {
        return ['role' => $role, 'content' => [['type' => 'text', 'text' => $text]], 'metadata' => $metadata];
    }
}

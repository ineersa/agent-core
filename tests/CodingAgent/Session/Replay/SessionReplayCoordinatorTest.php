<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session\Replay;

use Ineersa\AgentCore\Application\Pipeline\ToolCallResultHandler;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\CodingAgent\Application\Message\AttachRun;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Runtime\Messenger\OwnerRunInitializationMiddleware;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapSpoolStore;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\Replay\SessionReplayCoordinator;
use Ineersa\CodingAgent\Session\Replay\SessionResumeMetadataProjection;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Ineersa\CodingAgent\Tests\Support\SqlLoggingKernel;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;

final class SessionReplayCoordinatorTest extends IsolatedKernelTestCase
{
    private string $path;
    private string $runId;
    private SessionReplayCoordinator $coordinator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runId = 'coordinated';
        $this->path = getcwd().'/.hatfield/sessions/coordinated/events.jsonl';
        (new Filesystem())->mkdir(\dirname($this->path));
        $this->coordinator = static::getContainer()->get(SessionReplayCoordinator::class);
    }

    public function testConfiguredOwnerColdEntryAdmitsOnlyCompletedReconstruction(): void
    {
        $container = static::getContainer();
        $this->runId = $container->get(HatfieldSessionStore::class)->createSession('owner replay');
        $this->path = $container->get(SessionRunEventStore::class)->historySource($this->runId)->path;
        (new Filesystem())->mkdir(\dirname($this->path));
        $this->write(1, 0, 'run_started', ['payload' => ['messages' => [$this->message('owner prompt')]]]);
        $this->write(7, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'owned-step']);
        $container->get(OwnerRunInitializationMiddleware::class)->initializeForOwner(
            $this->runId, new AttachRun($this->runId, [], 'owner-entry'),
        );
        $state = $container->get(ActiveRunContextInterface::class)->requireLoaded($this->runId);
        $this->assertSame(7, $state->lastSeq);
        $this->assertSame('owned-step', $state->currentOperation?->stepId);
        $this->assertCount(1, $state->messages);
        $this->assertFileExists(\dirname($this->path).'/history-index.sqlite');
    }

    public function testPendingSnapshotUsesOneMailboxReadForLongHistoryAndMissingIndex(): void
    {
        $this->write(1, 0, 'run_started', ['payload' => ['messages' => [$this->message('root')]]]);
        for ($i = 0; $i < 256; ++$i) {
            $this->write(2 + 2 * $i, 0, 'agent_command_queued', ['kind' => 'steer', 'idempotency_key' => 'reused', 'text' => 'Old text '.$i]);
            $this->write(3 + 2 * $i, 0, 'agent_command_rejected', ['kind' => 'steer', 'idempotency_key' => 'reused', 'reason' => 'settled']);
        }
        $this->write(514, 0, 'agent_command_queued', ['kind' => 'steer', 'idempotency_key' => 'reused', 'text' => 'Current text']);
        self::getContainer()->get(CommandStoreInterface::class)->enqueue(new PendingCommand($this->runId, 'steer', 'reused', ['text' => 'Current text']));
        $sql = self::getContainer()->get('test.sql_logger');
        foreach (['cold', 'missing', 'corrupt'] as $indexState) {
            if ('cold' !== $indexState) {
                (new Filesystem())->remove(\dirname($this->path).'/history-index.sqlite');
            }
            if ('corrupt' === $indexState) {
                file_put_contents(\dirname($this->path).'/history-index.sqlite', 'not a SQLite database');
            }
            $sql->records = [];
            $result = $this->coordinator->reconstruct(RunState::queued($this->runId), withTranscript: true);
            $this->assertSame(['reused' => 'Current text'], $result?->resume['queued_messages']);
            $reads = array_filter($sql->records, static fn (array $row): bool => str_starts_with($row['context']['sql'] ?? '', 'SELECT') && str_contains($row['context']['sql'], 'run_command'));
            $this->assertCount(1, $reads, 'Mailbox reads must depend on current pending work, not 257 queue events.');
            $this->assertStringNotContainsString('payload', array_values($reads)[0]['context']['sql']);
        }
    }

    public function testReusedPendingKeyNeverRetainsHistoricalTextAndStateOnlyReplayCollectsNone(): void
    {
        $this->write(1, 0, 'run_started', ['payload' => ['messages' => [$this->message('question')]]]);
        $this->write(3, 1, 'turn_advanced', ['turn_no' => 1]);
        $this->write(5, 1, 'agent_command_queued', ['kind' => 'steer', 'idempotency_key' => 'current', 'text' => str_repeat('x', 5 * 1024 * 1024)]);
        $this->write(7, 1, 'agent_command_rejected', ['kind' => 'steer', 'idempotency_key' => 'current', 'reason' => 'settled']);
        $this->write(9, 1, 'agent_command_queued', ['kind' => 'steer', 'idempotency_key' => 'current', 'text' => 'Still pending']);
        static::getContainer()->get(CommandStoreInterface::class)->enqueue(
            new PendingCommand($this->runId, 'steer', 'current', ['text' => 'Still pending']),
        );
        $display = $this->coordinator->reconstruct(RunState::queued($this->runId), withTranscript: true);
        $this->assertSame(['current' => 'Still pending'], $display?->resume['queued_messages']);
        $this->assertSame([], $this->coordinator->reconstruct(RunState::queued($this->runId))?->resume);
    }

    public function testSharedTranscriptPreservesPendingToolEvidenceAcrossCompaction(): void
    {
        $this->write(1, 0, 'run_started', ['payload' => ['messages' => [$this->message('question')]]]);
        $this->write(3, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'step']);
        $this->write(7, 1, 'llm_step_completed', ['step_id' => 'step', 'assistant_message' => ['role' => 'assistant', 'content' => [], 'tool_calls' => [['id' => 'pending', 'name' => 'read', 'arguments' => [], 'order_index' => 0]]]]);
        $this->write(11, 1, 'tool_execution_start', ['tool_call_id' => 'pending', 'tool_name' => 'read', 'attempt' => 2]);
        $this->write(20, 1, 'context_compacted', ['messages' => [$this->message('summary')], 'trigger' => 'auto', 'continue_after_compaction' => true]);
        $result = $this->coordinator->reconstruct(RunState::queued('coordinated'), withTranscript: true);
        $this->assertNotNull($result);
        $this->assertSame(['pending' => false], $result->state->pendingToolCalls);
        $this->assertSame('pending', $result->state->currentToolCalls[0]->toolCallId);
        $this->assertSame(2, $result->state->currentToolCalls[0]->attempt);
        $this->assertSame(20, $result->state->lastSeq);
        $this->assertCount(1, $result->state->messages);
        $this->assertNotEmpty($result->blocks);
        $this->assertSame(filesize($this->path), $result->endOffset);
        // Each replay projects into fresh state, so a repeated one yields the same view.
        $this->assertEquals($result->blocks, $this->coordinator->reconstruct(RunState::queued('coordinated'), withTranscript: true)?->blocks);
    }

    public function testRewindingToFirstPromptDropsTheArchivedTimer(): void
    {
        $this->write(1, 0, 'run_started', ['payload' => ['messages' => [$this->message('root')]]]);
        $this->write(2, 1, 'turn_advanced', ['turn_no' => 1]);
        $this->write(3, 1, 'agent_end', ['reason' => 'completed']);
        $this->write(4, 0, 'history_position_set', ['position_turn_no' => 0, 'reason' => 'history_select', 'selected_prompt_turn_no' => 1]);
        $result = $this->coordinator->reconstruct(RunState::queued($this->runId), withTranscript: true);
        $this->assertNotNull($result);
        $resume = new SessionResumeMetadataProjection($result->resume);
        $this->assertNull($resume->activeSince);
        $start = new \DateTimeImmutable('2025-04-01 13:00');
        $blocks = $this->coordinator->extendDisplay($result->blocks, new RunEvent($this->runId, 5, 2, 'turn_advanced', ['turn_no' => 2], $start), $resume);
        $blocks = $this->coordinator->extendDisplay($blocks, new RunEvent($this->runId, 6, 2, 'agent_end', ['reason' => 'completed'], $start->modify('+8 seconds')), $resume);
        $this->assertStringStartsWith('Worked for 8s', $blocks[array_key_last($blocks)]->text);
    }

    public function testActiveTimerSurvivesOwnerBootstrapAndOnlySettlesOnce(): void
    {
        $this->write(1, 0, 'run_started', ['payload' => ['messages' => [$this->message('root')]]]);
        $this->write(2, 1, 'turn_advanced', ['turn_no' => 1]);
        $result = $this->coordinator->reconstruct(RunState::queued($this->runId), withTranscript: true);
        $this->assertNotNull($result);
        $resume = new SessionResumeMetadataProjection($result->resume);
        $this->assertNotNull($resume->activeSince);
        $end = new RunEvent($this->runId, 3, 1, 'agent_end', ['reason' => 'completed'], new \DateTimeImmutable()->setTimestamp($resume->activeSince + 75));
        $blocks = $this->coordinator->extendDisplay($result->blocks, $end, $resume);
        $this->assertStringStartsWith('Worked for 1m15s', $blocks[array_key_last($blocks)]->text);
        $this->assertNull($resume->activeSince);
        $this->assertSame($blocks, $this->coordinator->extendDisplay($blocks, $end, $resume));
    }

    public function testDiscardedQueuedSeedAndReusedDisplayedTurnDoNotReturn(): void
    {
        $this->write(1, 0, 'run_started', ['payload' => ['messages' => [$this->message('root')]]]);
        $this->write(3, 1, 'turn_advanced', ['turn_no' => 1]);
        $this->write(5, 1, 'agent_end', ['reason' => 'completed']);
        $this->write(7, 1, 'agent_command_applied', ['kind' => 'follow_up', 'message' => $this->message('discarded')]);
        $this->write(9, 2, 'turn_advanced', ['turn_no' => 2]);
        $this->write(11, 2, 'agent_end', ['reason' => 'completed']);
        $this->write(13, 1, 'history_position_set', ['position_turn_no' => 1, 'reason' => 'history_select', 'selected_prompt_turn_no' => 2]);
        $this->write(15, 1, 'history_tail_discarded', ['after_turn_no' => 1]);
        $this->write(17, 1, 'agent_command_applied', ['kind' => 'follow_up', 'message' => $this->message('replacement')]);
        $this->write(19, 2, 'turn_advanced', ['turn_no' => 2]);
        $this->write(23, 2, 'agent_end', ['reason' => 'completed']);
        $result = $this->coordinator->reconstruct(RunState::queued('coordinated'), withTranscript: true);
        $this->assertNotNull($result);
        $this->assertCount(2, $result->state->messages);
        $this->assertStringNotContainsString('discarded', json_encode($result->state->messages, \JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('replacement', json_encode($result->state->messages, \JSON_THROW_ON_ERROR));
        $selected = $this->coordinator->reconstruct(RunState::queued('coordinated'), 1, true);
        $this->assertNotNull($selected);
        $this->assertCount(1, $selected->state->messages);
        $this->assertSame(23, $selected->state->lastSeq);
        $this->assertSame(1, $selected->state->turnNo);
        $this->assertNull($selected->state->currentOperation);
    }

    public function testDisplayEvictsCompleteGroupsWithoutTrimmingExecutionContext(): void
    {
        $text = str_repeat('x', 2 * 1024 * 1024);
        $this->write(1, 0, 'run_started', ['payload' => ['messages' => [$this->message($text)]]]);
        $this->write(3, 0, 'agent_command_applied', ['kind' => 'follow_up', 'message' => $this->message($text)]);
        $this->write(5, 0, 'agent_command_applied', ['kind' => 'follow_up', 'message' => $this->message($text)]);
        $result = $this->coordinator->reconstruct(RunState::queued('coordinated'), withTranscript: true);
        $this->assertNotNull($result);
        $this->assertCount(3, $result->state->messages);
        $this->assertLessThanOrEqual(4 * 1024 * 1024, \strlen(json_encode($result->blocks, \JSON_THROW_ON_ERROR)));
    }

    public function testDisplayBlockCountStaysBounded(): void
    {
        $this->write(1, 0, 'run_started', ['payload' => ['messages' => []]]);
        for ($seq = 2; $seq <= 2101; ++$seq) {
            $this->write($seq, 0, 'agent_command_applied', ['kind' => 'follow_up', 'message' => $this->message('bounded group')]);
        }
        $result = $this->coordinator->reconstruct(RunState::queued('coordinated'), withTranscript: true);
        $this->assertNotNull($result);
        $this->assertCount(2100, $result->state->messages);
        $this->assertLessThanOrEqual(2000, \count($result->blocks));
        $this->assertGreaterThan(1900, \count($result->blocks));
    }

    public function testPartialIndexedReadFailureReleasesTemporaryProjection(): void
    {
        $this->write(1, 0, 'run_started', ['payload' => ['messages' => [$this->message('root')]]]);
        $this->write(3, 1, 'turn_advanced', ['turn_no' => 1]);
        $this->write(5, 1, 'agent_end', ['reason' => 'completed']);
        $clean = $this->coordinator->reconstruct(RunState::queued('coordinated'), withTranscript: true);
        $this->assertNotEmpty($clean?->blocks);
        $bytes = file_get_contents($this->path);
        $this->assertIsString($bytes);
        file_put_contents($this->path, str_replace('"seq":3', '"seq":4', $bytes));
        try {
            $this->coordinator->reconstruct(RunState::queued('coordinated'), withTranscript: true);
            $this->fail('Expected a canonical location mismatch.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('does not match', $exception->getMessage());
        }
        // The failed read leaves no blocks for the next one.
        file_put_contents($this->path, $bytes);
        $this->assertEquals($clean->blocks, $this->coordinator->reconstruct(RunState::queued('coordinated'), withTranscript: true)?->blocks);
    }

    public function testHistoricalSelectionFencesArchivedOperationsOnPreviewAndColdRecovery(): void
    {
        $this->write(1, 0, 'run_started', ['payload' => ['messages' => [$this->message('root')]]]);
        $this->write(3, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'old-step']);
        $this->write(7, 1, 'llm_step_completed', ['step_id' => 'old-step', 'assistant_message' => ['role' => 'assistant', 'content' => [], 'tool_calls' => [['id' => 'old-tool', 'name' => 'read', 'arguments' => [], 'order_index' => 0]]]]);
        $this->write(11, 1, 'tool_execution_start', ['tool_call_id' => 'old-tool', 'tool_name' => 'read']);
        $preview = $this->coordinator->reconstruct(RunState::queued('coordinated'), 1);
        $this->assertNotNull($preview);
        $this->assertSame([], $preview->state->pendingToolCalls);
        $this->assertSame([], $preview->state->currentToolCalls);
        $this->assertNull($preview->state->currentOperation);
        $this->write(19, 1, 'history_position_set', ['position_turn_no' => 1, 'reason' => 'history_select', 'selected_prompt_turn_no' => 0]);
        $recovered = $this->coordinator->reconstruct(RunState::queued('coordinated'));
        $this->assertNotNull($recovered);
        $this->assertSame([], $recovered->state->pendingToolCalls);
        $this->assertSame([], $recovered->state->currentToolCalls);
        $this->assertNull($recovered->state->currentOperation);
        $this->assertSame(19, $recovered->state->lastSeq);
        $late = new ToolCallResult(
            runId: 'coordinated', turnNo: 1, stepId: 'old-step', attempt: 1, idempotencyKey: 'old-result',
            toolCallId: 'old-tool', orderIndex: 0, result: ['content' => [['type' => 'text', 'text' => 'late archived result']]],
        );
        $ignored = static::getContainer()->get(ToolCallResultHandler::class)->handle($late, $recovered->state);
        $this->assertSame([], $ignored->events);
        $this->assertNull($ignored->nextState);
    }

    public function testDisplayEvictsCompletedToolAndAnsweredQuestionGroupsWithoutOrphans(): void
    {
        $this->write(1, 0, 'run_started', ['payload' => ['messages' => [$this->message('root')]]]);
        $this->write(3, 0, 'waiting_human', ['question_id' => 'answered-question', 'prompt' => 'Proceed?']);
        $this->write(5, 0, 'agent_command_applied', ['kind' => 'human_response', 'question_id' => 'answered-question', 'answer' => 'yes']);
        $codec = static::getContainer()->get(ToolExecutionEndPayloadCodec::class);
        for ($i = 0; $i < 3; ++$i) {
            $call = 'complete-'.$i;
            $this->write(7 + $i * 6, 0, 'tool_execution_start', ['tool_call_id' => $call, 'tool_name' => 'read', 'arguments' => ['path' => 'example.txt']]);
            $result = new ToolCallResult(
                runId: 'coordinated', turnNo: 0, stepId: 'step', attempt: 1, idempotencyKey: $call,
                toolCallId: $call, orderIndex: 0,
                result: ['tool_name' => 'read', 'content' => [['type' => 'text', 'text' => str_repeat('x', 1024 * 1024)]]],
            );
            $this->write(9 + $i * 6, 0, 'tool_execution_end', $codec->toEventPayload($result));
            $this->write(11 + $i * 6, 0, 'tool_batch_committed', []);
        }
        $view = $this->coordinator->reconstruct(RunState::queued('coordinated'), withTranscript: true);
        $this->assertNotNull($view);
        $this->assertLessThanOrEqual(4 * 1024 * 1024, \strlen(json_encode($view->blocks, \JSON_THROW_ON_ERROR)));
        $ids = array_column($view->blocks, 'id');
        $this->assertNotContains('tool_call_complete-0', $ids);
        $this->assertContains('tool_call_complete-2', $ids);
        $this->assertContains('tool_result_complete-2', $ids);
        $this->assertCount(4, $view->state->messages);
        $this->assertSame([], $view->state->pendingToolCalls);
    }

    public function testHistoricalGoalToolCallsAndFollowUpsReplayAndRender(): void
    {
        // Recorded before goals were removed: a /goal prompt, goal tool calls and a goal follow-up reminder.
        $this->write(1, 0, 'run_started', ['payload' => ['messages' => [$this->message("Pursue this session goal:\nShip it")]]]);
        $codec = static::getContainer()->get(ToolExecutionEndPayloadCodec::class);
        foreach (['get_goal' => [], 'clear_goal' => ['objective' => 'Ship it']] as $tool => $arguments) {
            $call = $tool.'-call';
            $this->write(\count(file($this->path)) + 1, 0, 'tool_execution_start', ['tool_call_id' => $call, 'tool_name' => $tool, 'arguments' => $arguments]);
            $result = new ToolCallResult(
                runId: 'coordinated', turnNo: 0, stepId: 'step', attempt: 1, idempotencyKey: $call,
                toolCallId: $call, orderIndex: 0,
                result: ['tool_name' => $tool, 'content' => [['type' => 'text', 'text' => '{"goal":"Ship it"}']]],
            );
            $this->write(\count(file($this->path)) + 1, 0, 'tool_execution_end', $codec->toEventPayload($result));
            $this->write(\count(file($this->path)) + 1, 0, 'tool_batch_committed', []);
        }
        $this->write(\count(file($this->path)) + 1, 0, 'agent_command_applied', ['kind' => 'follow_up', 'message' => [
            'role' => 'user',
            'content' => [['type' => 'text', 'text' => 'A session goal remains. Call get_goal first.']],
            'metadata' => ['system_reminder' => true],
        ]]);

        $view = $this->coordinator->reconstruct(RunState::queued('coordinated'), withTranscript: true);

        $this->assertNotNull($view);
        $this->assertSame([], $view->state->pendingToolCalls);
        $this->assertCount(4, $view->state->messages);
        $ids = array_column($view->blocks, 'id');
        $this->assertContains('tool_result_get_goal-call', $ids);
        $this->assertContains('tool_call_clear_goal-call', $ids);
        $this->assertContains('tool_result_clear_goal-call', $ids);
        $this->assertStringContainsString('A session goal remains.', json_encode($view->state->messages, \JSON_THROW_ON_ERROR));
    }

    public function testUnsupportedSchemaDoesNotReplacePromptOrAdmitAnEmptyRecoveredState(): void
    {
        $this->write(1, 0, 'run_started', ['payload' => ['messages' => [$this->message('supported')]]]);
        $unsupported = static::getContainer()->get(EventPayloadNormalizer::class)->normalize('coordinated', 19, 0, 'run_started', ['payload' => ['messages' => [$this->message('unsupported')]]]);
        $unsupported['schema_version'] = '999.0';
        $line = json_encode($unsupported, \JSON_THROW_ON_ERROR)."\n";
        file_put_contents($this->path, $line, \FILE_APPEND);
        $result = $this->coordinator->reconstruct(RunState::queued('coordinated'), withTranscript: true);
        $this->assertNotNull($result);
        $this->assertSame(19, $result->state->lastSeq);
        $this->assertCount(1, $result->state->messages);
        $this->assertStringNotContainsString('unsupported', json_encode($result->state->messages, \JSON_THROW_ON_ERROR));
        file_put_contents($this->path, $line);
        try {
            $this->coordinator->reconstruct(RunState::queued('coordinated'), withTranscript: true);
            $this->fail('Known incompatible history cannot become an empty recovered session.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('no compatible replay records', $exception->getMessage());
        }
    }

    #[DataProvider('questionCancellation')]
    public function testCancelledQuestionCanBeEvictedButActiveQuestionPinsItsGroup(bool $cancel): void
    {
        $container = static::getContainer();
        $this->runId = $container->get(HatfieldSessionStore::class)->createSession('question eviction');
        $this->path = $container->get(SessionRunEventStore::class)->historySource($this->runId)->path;
        (new Filesystem())->mkdir(\dirname($this->path));
        $this->write(1, 0, 'run_started', ['payload' => ['messages' => [$this->message('root')]]]);
        $this->write(3, 0, 'waiting_human', ['question_id' => 'historic-question', 'prompt' => 'Proceed?']);
        // An aborted model operation alone does not abandon the human wait.
        $this->write(4, 0, 'llm_step_aborted', ['step_id' => 'unrelated-step']);
        if ($cancel) {
            $this->write(5, 0, 'agent_command_applied', ['kind' => 'cancel']);
        }
        $codec = $container->get(ToolExecutionEndPayloadCodec::class);
        for ($i = 0; $i < 3; ++$i) {
            $call = 'complete-'.$i;
            $this->write(7 + $i * 6, 0, 'tool_execution_start', ['tool_call_id' => $call, 'tool_name' => 'read', 'arguments' => ['path' => 'example.txt']]);
            $result = new ToolCallResult(
                runId: $this->runId, turnNo: 0, stepId: 'step', attempt: 1, idempotencyKey: $call,
                toolCallId: $call, orderIndex: 0,
                result: ['tool_name' => 'read', 'content' => [['type' => 'text', 'text' => str_repeat('x', 1024 * 1024)]]],
            );
            $this->write(9 + $i * 6, 0, 'tool_execution_end', $codec->toEventPayload($result));
            $this->write(11 + $i * 6, 0, 'tool_batch_committed', []);
        }
        $stateOnly = $this->coordinator->reconstruct(RunState::queued($this->runId));
        $this->assertNotNull($stateOnly);
        $this->assertCount($cancel ? 0 : 1, $stateOnly->state->pendingHumanInputRequests);
        if (!$cancel) {
            $this->expectException(\LengthException::class);
            $this->expectExceptionMessage('Transcript display group exceeds the bootstrap view budget');
        }
        $view = $this->coordinator->reconstruct(RunState::queued($this->runId), withTranscript: true);
        $this->assertNotNull($view);
        $this->assertLessThanOrEqual(2000, \count($view->blocks));
        $this->assertLessThanOrEqual(4 * 1024 * 1024, \strlen(json_encode($view->blocks, \JSON_THROW_ON_ERROR)));
        $this->assertNotContains('hitl_historic-question', array_column($view->blocks, 'id'));
        $this->assertContains('tool_call_complete-2', array_column($view->blocks, 'id'));
        $this->assertContains('tool_result_complete-2', array_column($view->blocks, 'id'));
        $spools = $container->get(SessionBootstrapSpoolStore::class);
        try {
            $descriptor = $spools->seal($this->runId, $view->state->lastSeq, $view->endOffset, $view->anchor, $view->blocks,
                ['status' => $view->state->status->value, 'model' => $view->state->model, 'turn_no' => $view->state->turnNo] + $view->resume);
            $this->assertTrue($spools->isActive($this->runId));
            $this->assertGreaterThan(0, $descriptor->bytes);
        } finally {
            $spools->cancel($this->runId);
        }
    }

    public static function questionCancellation(): iterable
    {
        yield 'accepted cancellation closes the question' => [true];
        yield 'operation abortion leaves the question protected' => [false];
    }

    protected static function createKernel(array $options = []): Kernel
    {
        return new SqlLoggingKernel('test', false);
    }

    /** @return array<string, mixed> */
    private function message(string $text): array
    {
        return ['role' => 'user', 'content' => [['type' => 'text', 'text' => $text]]];
    }

    /** @param array<string, mixed> $payload */
    private function write(int $seq, int $turn, string $type, array $payload): void
    {
        $record = static::getContainer()->get(EventPayloadNormalizer::class)->normalize($this->runId, $seq, $turn, $type, $payload);
        file_put_contents($this->path, json_encode($record, \JSON_THROW_ON_ERROR)."\n", \FILE_APPEND);
    }
}

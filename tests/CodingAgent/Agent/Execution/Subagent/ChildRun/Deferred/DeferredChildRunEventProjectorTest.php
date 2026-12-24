<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution\Subagent\ChildRun\Deferred;

use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Replay\ReplayAssistantMessageFactory;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunEventProjector;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

/**
 * Test thesis: committed child projection must expose only safe tool argument pairs,
 * never raw secrets or full arg blobs, while preserving assistant result text and
 * following the status and turn of the replayed run. Completed and failed LLM steps
 * each increment one durable llm_step_count that round-trips through DTO serialization.
 * llm_step_failed is always terminal Failed for deferred child/fork projection because
 * transport-owned Messenger retries never commit a still-retryable failure.
 * Canonical run_started.metadata.model always overrides a stale definition/current model
 * and must survive later incremental apply without run_started (resume/failed-child).
 */
final class DeferredChildRunEventProjectorTest extends TestCase
{
    public function testCancellationIsPendingUntilTheChildEnds(): void
    {
        $projector = new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()));
        foreach ([RunStatus::Running, RunStatus::WaitingHuman] as $initialStatus) {
            $current = new DeferredChildRunLifecycleProjectionDTO($initialStatus, 1, 10, 'test/model', 'medium');
            $cancelled = $projector->apply($current, [self::event(11, RunEventTypeEnum::AgentCommandApplied->value, ['kind' => CoreCommandKind::Cancel])]);
            $this->assertSame(RunStatus::Cancelling, $cancelled->childStatus);
            $this->assertSame(11, $cancelled->lastCommittedSeq);
            $unchanged = $projector->apply($cancelled, []);
            $this->assertSame(RunStatus::Cancelling, $unchanged->childStatus);
            $terminal = $projector->apply($unchanged, [self::event(12, RunEventTypeEnum::AgentEnd->value, ['reason' => 'cancelled'])]);
            $this->assertSame(RunStatus::Cancelled, $terminal->childStatus);
        }
    }

    public function testAFailureWhileCancellingReplacesTheFirstCancelReason(): void
    {
        $projector = new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()));
        $cancelling = $projector->apply(new DeferredChildRunLifecycleProjectionDTO(RunStatus::Running, 1, 10, 'test/model', 'medium'), [
            self::event(11, RunEventTypeEnum::AgentCommandApplied->value, ['kind' => CoreCommandKind::Cancel, 'reason' => 'Stop.']),
            self::event(12, RunEventTypeEnum::AgentCommandApplied->value, ['kind' => CoreCommandKind::Cancel]),
        ]);
        $this->assertSame('Stop.', $cancelling->errorMessage);

        $failed = $projector->apply($cancelling, [self::event(13, RunEventTypeEnum::AgentEnd->value, ['reason' => 'failed', 'error' => 'Worker crashed.'])]);
        $this->assertSame(RunStatus::Failed, $failed->childStatus);
        $this->assertSame('Worker crashed.', $failed->errorMessage);
    }

    public function testCanonicalRunStartedModelOverridesStaleDefinitionAndSurvivesResume(): void
    {
        $projector = new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()));
        $current = new DeferredChildRunLifecycleProjectionDTO(
            childStatus: RunStatus::Running,
            childTurnNo: 0,
            lastCommittedSeq: 0,
            model: 'deepseek/deepseek-v4-flash',
            reasoning: 'medium',
        );

        $failed = $projector->apply(
            $current,
            [
                self::event(1, RunEventTypeEnum::RunStarted->value, [
                    'payload' => ['metadata' => [
                        'session' => [
                            'kind' => 'agent_child',
                            'parent_run_id' => 'parent-1',
                            'agent_name' => 'scout',
                            'artifact_id' => 'agent_1',
                        ],
                        'model' => 'openai-codex/gpt-5.6-sol',
                        'reasoning' => 'xhigh',
                        'tools_scope' => ['allowed_tools' => []],
                    ]],
                ]),
                self::event(2, RunEventTypeEnum::LlmStepFailed->value, [
                    'error' => [
                        'message' => 'provider overloaded',
                        'user_message' => 'LLM provider network error.',
                        'retryable' => false,
                    ],
                    'retryable' => false,
                ]),
            ],
        );

        $this->assertSame(RunStatus::Failed, $failed->childStatus);
        $this->assertSame('openai-codex/gpt-5.6-sol', $failed->model);
        $this->assertSame('xhigh', $failed->reasoning);
        $this->assertSame(1, $failed->llmStepCount);

        // Recovery/resume apply without another run_started must keep launch model/reasoning.
        $resumed = $projector->apply(
            $failed,
            [
                self::event(3, RunEventTypeEnum::LlmStepCompleted->value, [
                    'usage' => ['input_tokens' => 5, 'output_tokens' => 1, 'total_tokens' => 6],
                    'assistant_message' => [
                        'role' => 'assistant',
                        'content' => [['type' => 'text', 'text' => 'partial recovery']],
                    ],
                ], 4),
            ],
        );

        $this->assertSame('openai-codex/gpt-5.6-sol', $resumed->model);
        $this->assertSame('xhigh', $resumed->reasoning);
        $this->assertSame(2, $resumed->llmStepCount);
        $this->assertSame(4, $resumed->childTurnNo);
        [$serializer] = AttributeSerializerValidatorTestFactory::create(withBackedEnumNormalizer: true);
        $wire = $serializer->normalize($resumed, null, [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]);
        $this->assertSame('xhigh', $serializer->denormalize($wire, DeferredChildRunLifecycleProjectionDTO::class)->reasoning);
    }

    public function testQueuedFollowUpLeavesTheResumedChildRunning(): void
    {
        $projector = new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()));
        $current = new DeferredChildRunLifecycleProjectionDTO(
            childStatus: RunStatus::Running,
            childTurnNo: 0,
            lastCommittedSeq: 109,
            model: 'openai-codex/gpt-5.6-luna',
            reasoning: 'low',
        );

        $queued = $projector->apply(
            $current,
            [self::event(110, RunEventTypeEnum::AgentCommandQueued->value, [
                'kind' => CoreCommandKind::FollowUp,
                'idempotency_key' => 'resume-follow-up',
            ], 106)],
        );

        $this->assertSame(RunStatus::Running, $queued->childStatus);
        $this->assertSame(106, $queued->childTurnNo);
        $this->assertSame(110, $queued->lastCommittedSeq);

        $resumed = $projector->apply(
            $queued,
            [
                self::event(111, RunEventTypeEnum::AgentCommandApplied->value, [
                    'kind' => CoreCommandKind::FollowUp,
                    'idempotency_key' => 'resume-follow-up',
                ]),
                self::event(112, RunEventTypeEnum::TurnAdvanced->value, [
                    'turn_no' => 111,
                ]),
            ],
        );

        $this->assertSame(RunStatus::Running, $resumed->childStatus);
        $this->assertSame(111, $resumed->childTurnNo);
        $this->assertSame(112, $resumed->lastCommittedSeq);

        $completed = $projector->apply(
            $resumed,
            [self::event(137, RunEventTypeEnum::AgentEnd->value, [
                'reason' => 'completed',
            ])],
        );

        $this->assertSame(RunStatus::Completed, $completed->childStatus);
        $this->assertTrue($completed->childStatus->isTerminal());
        $this->assertSame(137, $completed->lastCommittedSeq);
    }

    public function testLlmStepFailedIsTerminalEvenWithTrailingModelNotification(): void
    {
        $projector = new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()));
        $current = new DeferredChildRunLifecycleProjectionDTO(
            childStatus: RunStatus::Running,
            childTurnNo: 0,
            lastCommittedSeq: 0,
            model: 'deepseek/deepseek-v4-flash',
            reasoning: 'medium',
        );

        // Transport retries never commit a still-retryable failure. Exhausted
        // llm_step_failed + trailing ModelNotification + agent_end(failed) must project Failed.
        $failed = $projector->apply(
            $current,
            [
                self::event(1, RunEventTypeEnum::LlmStepFailed->value, [
                    'error' => [
                        'type' => ServerException::class,
                        'message' => 'LLM provider request failed after retries were exhausted.',
                        'user_message' => 'LLM provider request failed after retries were exhausted.',
                        'retryable' => false,
                        'error_category' => 'server',
                    ],
                    'retryable' => false,
                    'step_id' => 'advance-after-tools-sync',
                ]),
                self::event(2, RunEventTypeEnum::ModelNotification->value, [
                    'source' => 'transform_hook',
                    'message' => 'provider diagnostic notification',
                ]),
                self::event(3, RunEventTypeEnum::AgentEnd->value, [
                    'reason' => 'failed',
                    'error' => 'LLM provider request failed after retries were exhausted.',
                ], 47),
            ],
        );

        $this->assertSame(RunStatus::Failed, $failed->childStatus);
        $this->assertTrue($failed->childStatus->isTerminal());
        $this->assertSame(47, $failed->childTurnNo);
        $this->assertSame(1, $failed->llmStepCount);
        $this->assertSame(3, $failed->lastCommittedSeq);
        $this->assertSame(
            'LLM provider request failed after retries were exhausted.',
            $failed->errorMessage,
        );
    }

    public function testApplyEnforcesPrivacyStatusOrderAndMalformedArgumentSafety(): void
    {
        $projector = new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()));
        $current = new DeferredChildRunLifecycleProjectionDTO(
            childStatus: RunStatus::Running,
            childTurnNo: 0,
            lastCommittedSeq: 0,
            model: 'deepseek/deepseek-v4-flash',
            reasoning: 'medium',
        );

        $longText = str_repeat('Z', 300);
        $secretArgs = json_encode(['path' => '/safe/path.php', 'api_key' => 'super-secret', 'new_string' => 'leak'], \JSON_THROW_ON_ERROR);
        $summaries = [
            self::event(1, RunEventTypeEnum::LlmStepCompleted->value, [
                'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2],
                'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => $longText]]],
            ]),
            self::event(2, RunEventTypeEnum::LlmStepCompleted->value, [
                'usage' => ['input_tokens' => 0, 'output_tokens' => 0, 'total_tokens' => 0],
                'assistant_message' => [
                    'role' => 'assistant',
                    'content' => [['type' => 'text', 'text' => '']],
                    'tool_calls' => [['id' => 'tc1', 'name' => 'read', 'arguments' => $secretArgs]],
                ],
            ]),
            self::event(3, RunEventTypeEnum::WaitingHuman->value, ['question_id' => 'q'], 4),
            self::event(4, RunEventTypeEnum::ToolExecutionEnd->value, [
                'tool_result' => [
                    'run_id' => 'child-run',
                    'turn_no' => 4,
                    'step_id' => 'step-1',
                    'attempt' => 1,
                    'idempotency_key' => 'result-tc1',
                    'tool_call_id' => 'tc1',
                    'order_index' => 0,
                    'result' => ['tool_name' => 'read', 'content' => []],
                    'is_error' => false,
                    'error' => null,
                    'pending_human_input' => null,
                ],
            ]),
        ];

        $projection = $projector->apply(
            $current,
            $summaries,
        );

        $this->assertNotEmpty($projection->recentTools);
        $this->assertStringContainsString('safe/path.php', $projection->recentTools[0]);
        $json = json_encode($projection, \JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('super-secret', $json);
        $this->assertStringNotContainsString('leak', $json);
        $this->assertStringNotContainsString('"args"', $json);
        $this->assertSame(RunStatus::WaitingHuman, $projection->childStatus);
        $this->assertSame(4, $projection->childTurnNo);
        $this->assertSame(2, $projection->llmStepCount);
        $this->assertSame($longText, $projection->assistantResultText);
        $this->assertLessThanOrEqual(220, mb_strlen((string) $projection->assistantExcerpt));

        $projection = $projector->apply(
            $projection,
            [self::event(5, RunEventTypeEnum::TurnAdvanced->value, ['turn_no' => 5])],
        );
        $this->assertSame(RunStatus::Running, $projection->childStatus);
        $this->assertSame(5, $projection->childTurnNo);
        $this->assertSame(2, $projection->llmStepCount);

        $malformed = self::event(6, RunEventTypeEnum::LlmStepCompleted->value, [
            'assistant_message' => [
                'role' => 'assistant',
                'tool_calls' => [['id' => 'tc2', 'name' => 'grep', 'arguments' => '{not-json']],
            ],
        ]);
        $projection = $projector->apply(
            $projection,
            [$malformed],
        );
        $this->assertSame(RunStatus::Running, $projection->childStatus);
        $this->assertSame(3, $projection->llmStepCount);
        $this->assertStringContainsString('grep', json_encode($projection, \JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('not-json', json_encode($projection, \JSON_THROW_ON_ERROR));

        $projection = $projector->apply(
            $projection,
            [self::event(7, RunEventTypeEnum::TurnAdvanced->value, ['turn_no' => 6]), self::event(8, RunEventTypeEnum::AgentCommandApplied->value, ['kind' => CoreCommandKind::Cancel])],
        );
        $this->assertSame(RunStatus::Cancelling, $projection->childStatus);
        $this->assertSame(6, $projection->childTurnNo);
        $this->assertSame(3, $projection->llmStepCount);
    }

    /** The projection is written from the log alone, so it must end where a replay of that log ends. */
    #[DataProvider('statusSequences')]
    public function testStatusFollowsTheReplayedRunState(array $events): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $codec = new ToolExecutionEndPayloadCodec($serializer);
        $projector = new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), $codec);
        $reducer = new RunStateReducer($serializer, $codec, messageNormalizer: new AgentMessageNormalizer(), assistantMessageFactory: new ReplayAssistantMessageFactory());
        $projection = new DeferredChildRunLifecycleProjectionDTO(RunStatus::Running, 0, 0, 'test/model', 'medium');
        $log = [];
        foreach ($events as [$type, $payload]) {
            $log[] = $event = self::event(\count($log) + 1, $type, $payload);
            $state = $reducer->replay(RunState::queued('child'), $log);
            $projection = $projector->apply($projection, [$event]);
            $this->assertSame($state->status, $projection->childStatus, $event->seq.': '.$type);
            $this->assertSame($state->turnNo, $projection->childTurnNo);
        }
    }

    /** @return iterable<string, array{list<array{string, array<string, mixed>}>}> */
    public static function statusSequences(): iterable
    {
        $started = ['run_started', ['payload' => ['messages' => [], 'metadata' => ['model' => 'test/model', 'reasoning' => 'medium', 'tools_scope' => ['allowed_tools' => []], 'session' => ['kind' => 'agent_child', 'parent_run_id' => 'parent', 'agent_name' => 'scout', 'artifact_id' => 'agent_1']]]]];
        $turn = ['turn_advanced', ['turn_no' => 1, 'step_id' => 'step']];
        $cancel = ['agent_command_applied', ['kind' => 'cancel', 'reason' => 'stop']];
        $message = ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'more']]];
        $toolEnd = ['tool_execution_end', ['tool_result' => [
            'run_id' => 'child', 'turn_no' => 1, 'step_id' => 'step', 'attempt' => 1, 'idempotency_key' => 'key', 'tool_call_id' => 'call',
            'order_index' => 0, 'result' => ['tool_name' => 'read', 'content' => []], 'is_error' => false, 'error' => null, 'pending_human_input' => null,
        ]]];
        yield 'tool settles after a cancellation' => [[$started, $turn, $cancel, $toolEnd, ['agent_end', ['reason' => 'cancelled']]]];
        yield 'tool settles after the end' => [[$started, $turn, ['agent_end', ['reason' => 'completed']], $toolEnd]];
        yield 'failed step' => [[$started, $turn, ['llm_step_failed', ['error' => ['message' => 'boom']]], ['agent_end', ['reason' => 'failed']]]];
        $ask = static fn (string $id): array => ['waiting_human', ['question_id' => $id, 'prompt' => 'Which?', 'schema' => ['type' => 'string']]];
        $answer = static fn (string $id): array => ['agent_command_applied', ['kind' => 'human_response', 'question_id' => $id, 'answer' => 'this']];
        yield 'two open questions' => [[$started, $turn, $ask('q1'), $ask('q2'), $answer('q1'), $toolEnd, $answer('q2')]];
        yield 'cancelled question' => [[$started, $turn, $ask('q1'), $cancel, ['agent_end', ['reason' => 'cancelled']]]];
        yield 'message after the end' => [[$started, $turn, ['agent_end', ['reason' => 'completed']],
            ['agent_command_queued', ['kind' => 'follow_up']],
            ['agent_command_applied', ['kind' => 'follow_up', 'message' => $message]],
            ['turn_advanced', ['turn_no' => 2, 'step_id' => 'next']],
        ]];
    }

    public function testCompletedAndFailedLlmStepsIncrementDurableCounterAndRoundTrip(): void
    {
        $projector = new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()));
        $current = new DeferredChildRunLifecycleProjectionDTO(
            childStatus: RunStatus::Running,
            childTurnNo: 0,
            lastCommittedSeq: 0,
            model: 'deepseek/deepseek-v4-flash',
            reasoning: 'medium',
            cacheInputTokens: 0,
        );

        $projection = $projector->apply(
            $current,
            [
                self::event(1, RunEventTypeEnum::LlmStepCompleted->value, [
                    'usage' => ['input_tokens' => 10, 'output_tokens' => 2, 'total_tokens' => 12, 'cache_read_tokens' => 0],
                    'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'ok']]],
                ]),
                self::event(2, RunEventTypeEnum::LlmStepFailed->value, [
                    'error' => ['message' => 'provider overloaded'],
                ]),
                self::event(3, RunEventTypeEnum::LlmStepCompleted->value, [
                    'usage' => ['input_tokens' => 20, 'output_tokens' => 3, 'total_tokens' => 23, 'cache_read_tokens' => 18],
                ], 7),
            ],
        );

        $this->assertSame(3, $projection->llmStepCount);
        $this->assertSame(7, $projection->childTurnNo);
        $this->assertSame(30, $projection->inputTokens);
        $this->assertSame(18, $projection->cacheReadTokens);

        [$serializer] = AttributeSerializerValidatorTestFactory::create(withBackedEnumNormalizer: true);
        $wire = $serializer->normalize($projection, null, [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]);
        $roundTrip = $serializer->denormalize($wire, DeferredChildRunLifecycleProjectionDTO::class);
        $this->assertSame(3, $roundTrip->llmStepCount);
        $this->assertSame(3, $wire['llm_step_count'] ?? null);
        $this->assertSame(7, $roundTrip->childTurnNo);
        $this->assertSame(18, $roundTrip->cacheReadTokens);

        $this->assertSame(30, $roundTrip->cacheInputTokens);
    }

    /** @param array<string, mixed> $payload */
    private static function event(int $seq, string $type, array $payload, int $turnNo = 0): RunEvent
    {
        return new RunEvent('child', $seq, $turnNo, $type, $payload);
    }
}

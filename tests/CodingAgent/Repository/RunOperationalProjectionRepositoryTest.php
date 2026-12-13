<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Repository;

use Doctrine\DBAL\Connection;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Model\PlatformInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Model\ModelInvocationInput;
use Ineersa\AgentCore\Domain\Model\ModelInvocationOptions;
use Ineersa\AgentCore\Domain\Model\ModelInvocationRequest;
use Ineersa\AgentCore\Domain\Run\DTO\CurrentOperationDTO;
use Ineersa\AgentCore\Domain\Run\DTO\CurrentToolCallDTO;
use Ineersa\AgentCore\Domain\Run\HumanInputContinuationKindEnum;
use Ineersa\AgentCore\Domain\Run\PendingHumanInputRequestDTO;
use Ineersa\AgentCore\Domain\Run\RunOperationalToolCallStatusEnum;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\RunCancellationToken;
use Ineersa\CodingAgent\Entity\RunOperationalState;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Repository\RunRelationshipReader;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\SqlLoggingKernel;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class RunOperationalProjectionRepositoryTest extends IsolatedKernelTestCase
{
    private const string STATUS_SELECT = 'SELECT status, last_event_sequence FROM run_operational_state WHERE run_id = ?';

    /** @var list<list<string>> HTTP bodies the class-scoped mock provider serves in order. */
    private static array $bodies = [];
    private Connection $connection;
    private RunOperationalProjectionRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $container = self::getContainer();
        $this->connection = $container->get(Connection::class);
        $this->repository = $container->get('test.run_operational_projection_repository');
    }

    public function testReplaceMapsOnlyBoundedOperationalGraphAndReplacesCurrentChildren(): void
    {
        $this->repository->replace($this->state(
            RunStatus::WaitingHuman,
            [
                new CurrentToolCallDTO('batch-1', 'tool-1', 0, RunOperationalToolCallStatusEnum::Running, 2),
                new CurrentToolCallDTO('batch-1', 'tool-2', 1, RunOperationalToolCallStatusEnum::WaitingHuman, 2),
            ],
            [
                new PendingHumanInputRequestDTO('question-1', HumanInputContinuationKindEnum::ToolCall, ['question_id' => 'question-1'], ['tool_call_id' => 'tool-2']),
            ],
        ));

        $this->assertSame(['run-1', null, 'run-1', 'waiting_human', 3, 'step-3'], $this->connection->fetchNumeric('SELECT run_id, parent_run_id, owner_session_id, status, turn_no, active_step_id FROM run_operational_state WHERE run_id = ?', ['run-1']));
        $this->assertSame([['tool-1', 'running', 2], ['tool-2', 'waiting_human', 2]], $this->connection->fetchAllNumeric('SELECT tool_call_id, status, attempt FROM run_operational_tool_call ORDER BY order_index'));
        $this->assertSame([['question-1', 'tool_call', 'tool-2', 'waiting']], $this->connection->fetchAllNumeric('SELECT question_id, continuation_kind, tool_call_id, status FROM run_operational_human_input'));

        // Reuse managed children with the same composite identifiers instead of
        // replacing them with duplicate objects in Doctrine's identity map.
        $this->repository->replace($this->state(
            RunStatus::Running,
            [
                new CurrentToolCallDTO('batch-1', 'tool-1', 1, RunOperationalToolCallStatusEnum::Completed, 3),
                new CurrentToolCallDTO('batch-2', 'tool-3', 0, RunOperationalToolCallStatusEnum::Pending, 1),
            ],
            [
                new PendingHumanInputRequestDTO('question-1', HumanInputContinuationKindEnum::ToolCall, ['question_id' => 'question-1'], ['tool_call_id' => 'tool-1']),
            ],
        ));
        $this->assertSame(
            [['batch-1', 'tool-1', 'completed', 3], ['batch-2', 'tool-3', 'pending', 1]],
            $this->connection->fetchAllNumeric('SELECT batch_id, tool_call_id, status, attempt FROM run_operational_tool_call ORDER BY batch_id, tool_call_id'),
        );
        $this->assertSame([['question-1', 'tool-1']], $this->connection->fetchAllNumeric('SELECT question_id, tool_call_id FROM run_operational_human_input'));

        $this->repository->replace($this->state(RunStatus::Completed));
        $this->assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM run_operational_tool_call'));
        $this->assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM run_operational_human_input'));
    }

    public function testStatusAndOwnerCleanupRemovesGraph(): void
    {
        $this->repository->replace($this->state(RunStatus::Cancelling));
        $status = $this->repository->findOperationalStatus('run-1');
        $this->assertSame(RunStatus::Cancelling, $status?->status);

        $this->assertSame(1, $this->repository->deleteForOwnerSession('run-1'));
        $this->assertNull($this->repository->findOperationalStatus('run-1'));
        $this->assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM run_operational_tool_call'));
    }

    public function testFindOperationalStatusBypassesStaleIdentityMapRow(): void
    {
        $this->repository->replace($this->state(RunStatus::Running));
        $managed = $this->repository->find('run-1');
        $this->assertInstanceOf(RunOperationalState::class, $managed);

        $first = $this->repository->findOperationalStatus('run-1');
        $this->assertSame(RunStatus::Running, $first?->status);

        // Simulate a cross-process cancel write that Doctrine's identity map
        // would otherwise hide from the already-managed entity.
        $this->connection->executeStatement(
            'UPDATE run_operational_state SET status = ?, last_event_sequence = ? WHERE run_id = ?',
            [RunStatus::Cancelling->value, 42, 'run-1'],
        );

        $refreshed = $this->repository->findOperationalStatus('run-1');
        $this->assertSame(RunStatus::Cancelling, $refreshed?->status);
        $this->assertSame(42, $refreshed?->lastEventSequence);
        $this->assertSame(RunStatus::Running, $managed->status, 'Scalar polls must not hydrate or refresh the managed graph.');
    }

    /**
     * Descriptive measurement, not a budget: status polls and actual status
     * SELECTs of one streamed invocation, by caller. The container's adapter,
     * generic completions bridge, EventSource framing, cancel-aware HTTP client,
     * RunCancellationToken and this repository run unchanged; MockHttpClient
     * replaces the Amp transport, so progress-callback counts follow the mock's
     * per-chunk cadence, not Amp's per-tick one. A pass-through probe token
     * attributes each poll and writes the simulated cross-process cancel at an
     * exact adapter poll. Counts go to the Castor QA report directory and are
     * not asserted.
     */
    public function testStreamingCancellationPollMeasurement(): void
    {
        $container = self::getContainer();
        $platform = $container->get(PlatformInterface::class);
        $sql = $container->get('test.sql_logger');
        $sessions = $container->get(HatfieldSessionStore::class);
        $this->assertStringStartsWith(getcwd().'/', $sessions->resolveSessionsBasePath(), 'Fixtures stay inside the isolated test directory.');
        $run = $sessions->createSession('poll measurement');
        $this->repository->replace(new RunState($run, RunStatus::Running));
        $setStatus = fn (RunStatus $status): int => $this->connection->executeStatement('UPDATE run_operational_state SET status = ? WHERE run_id = ?', [$status->value, $run]);
        $selects = static fn (): int => \count(array_filter($sql->records, static fn (array $record): bool => self::STATUS_SELECT === ($record['context']['sql'] ?? null)));
        // 4 KiB divides evenly into every delta count below.
        $text = str_repeat('payload 0123456 ', 256);
        $invoke = function (array $chunks, ?CancellationTokenInterface $token) use ($platform, $run): array {
            self::$bodies[] = $chunks;
            $started = hrtime(true);
            // The stream observer is off: its subscribers write runtime JSONL to a piped STDOUT and never poll.
            $result = $platform->invoke(new ModelInvocationRequest('', new ModelInvocationInput($run, 1, 'step-measure', messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'measure']])]), new ModelInvocationOptions(cancelToken: $token, streamObserverEnabled: false)));
            $elapsed = (hrtime(true) - $started) / 1_000_000;
            $this->assertSame([], self::$bodies, 'The invocation made exactly one provider request.');

            return [$result, $elapsed];
        };

        $measure = function (int $deltas, int $chunks, ?int $cancelAfterAdapterPoll = null, int $timingRepetitions = 0) use ($invoke, $run, $text, $sql, $selects, $setStatus): array {
            $body = self::sseBody($text, $deltas);
            $pieces = str_split($body, (int) ceil(\strlen($body) / $chunks));
            $token = new RunCancellationToken($this->repository, $run);
            $probe = new class($token, $selects, $setStatus, $cancelAfterAdapterPoll) implements CancellationTokenInterface {
                /** @var array<string, array{polls: int, selects: int}> */
                public array $sources = [];
                public ?string $detectedBy = null;

                public function __construct(
                    private readonly CancellationTokenInterface $token,
                    private readonly \Closure $selects,
                    private readonly \Closure $setStatus,
                    private readonly ?int $cancelAfterAdapterPoll,
                ) {
                }

                public function isCancellationRequested(): bool
                {
                    $caller = debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1];
                    $source = 1 === preg_match('/^\{closure:.*\\\\(\w+::\w+)\(\)/', $caller['function'], $closure)
                        ? $closure[1].' closure'
                        : substr((string) strrchr('\\'.($caller['class'] ?? ''), '\\'), 1).'::'.$caller['function'];
                    $before = ($this->selects)();
                    $requested = $this->token->isCancellationRequested();
                    $this->sources[$source] ??= ['polls' => 0, 'selects' => 0];
                    $this->sources[$source]['selects'] += ($this->selects)() - $before;
                    if ($requested) {
                        $this->detectedBy ??= $source;
                    } elseif ('LlmPlatformAdapter::consumeStream' === $source && $this->cancelAfterAdapterPoll === $this->sources[$source]['polls'] + 1) {
                        ($this->setStatus)(RunStatus::Cancelling);
                    }
                    ++$this->sources[$source]['polls'];

                    return $requested;
                }
            };
            $sql->records = [];
            [$result] = $invoke($pieces, $probe);
            $measured = [
                'sse_bytes' => \strlen($body),
                'text_deltas' => $deltas,
                'http_body_chunks' => \count($pieces),
                'stop_reason' => $result->stopReason,
                'detected_by' => $probe->detectedBy,
                'polls' => array_sum(array_column($probe->sources, 'polls')),
                'status_selects' => $selects(),
                'by_source' => $probe->sources,
            ];
            $this->assertSame($measured['status_selects'], array_sum(array_column($probe->sources, 'selects')), 'Every status SELECT came from a token poll.');

            // Paired timing without the probe: the adapter's own RunCancellationToken
            // versus a token that never reads status. Interleaved; medians only.
            $elapsed = ['status_token' => [], 'null_token' => []];
            for ($repetition = 0; $repetition < $timingRepetitions; ++$repetition) {
                foreach (['status_token' => null, 'null_token' => new NullCancellationToken()] as $variant => $token) {
                    $sql->records = [];
                    [$timed, $elapsed[$variant][]] = $invoke($pieces, $token);
                    $this->assertSame($text, $timed->assistantMessage?->asText());
                    $this->assertSame(null === $token ? $measured['status_selects'] : 0, $selects(), $variant.': the probe only observes the polls the adapter makes.');
                }
            }
            if (0 < $timingRepetitions) {
                $measured['median_elapsed_ms'] = array_map(static function (array $durations): float {
                    sort($durations);

                    return round($durations[intdiv(\count($durations), 2)], 3);
                }, $elapsed);
            }

            return [$result, $measured];
        };

        $repetitions = 7;
        $report = ['timing_repetitions' => $repetitions];
        try {
            // Warm services and the request path once; not reported.
            $invoke([self::sseBody($text, 1)], new NullCancellationToken());
            foreach ([1, 4, 16, 64, 256] as $deltas) {
                [$result, $report['deltas, one HTTP chunk']['deltas '.$deltas]] = $measure($deltas, 1, timingRepetitions: $repetitions);
                $this->assertSame($text, $result->assistantMessage?->asText(), 'deltas '.$deltas.': decoded text is complete.');
            }
            foreach ([1, 8, 64, 512] as $chunks) {
                [$result, $report['HTTP chunks, 64 deltas']['chunks '.$chunks]] = $measure(64, $chunks, timingRepetitions: $repetitions);
                $this->assertSame($text, $result->assistantMessage?->asText(), 'chunks '.$chunks.': decoded text is complete.');
            }

            $cancellation = 'cancellation, 16 deltas in 16 HTTP chunks';
            [$result, $report[$cancellation]['not cancelled']] = $measure(16, 16);
            $this->assertSame($text, $result->assistantMessage?->asText());
            $adapterPolls = $report[$cancellation]['not cancelled']['by_source']['LlmPlatformAdapter::consumeStream']['polls'];
            $setStatus(RunStatus::Cancelling);
            [$result, $report[$cancellation]['before request']] = $measure(16, 16);
            $this->assertSame('aborted', $result->stopReason);
            $this->assertNull($result->assistantMessage?->asText());
            // Poll 1 is the adapter's pre-stream check on the open response; the
            // last in-loop poll is the one before the post-stream check.
            foreach (['before first delta' => 1, 'midstream' => intdiv($adapterPolls, 2), 'after final delta' => $adapterPolls - 1] as $name => $poll) {
                $setStatus(RunStatus::Running);
                [$result, $report[$cancellation][$name]] = $measure(16, 16, $poll);
                $this->assertSame('aborted', $result->stopReason, $name);
            }
            $setStatus(RunStatus::Running);
            [$result, $report[$cancellation]['subsequent invocation']] = $measure(16, 16);
            $this->assertSame($text, $result->assistantMessage?->asText(), 'A later invocation polls with a fresh token.');
        } finally {
            self::$bodies = [];
        }

        $reports = getenv('HATFIELD_QA_REPORTS_DIR');
        if (\is_string($reports) && '' !== $reports) {
            $reports = str_starts_with($reports, '/') ? $reports : ProjectDir::get().'/'.$reports;
            (new Filesystem())->dumpFile($reports.'/streaming-cancellation-poll-measurement.json', json_encode($report, \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR));
        }
    }

    public function testParentRunIdFromRunStateMapsOwnershipWithoutMetadataReader(): void
    {
        $this->repository->replace(new RunState('child', RunStatus::Running, parentRunId: 'parent'));
        $this->assertSame(['parent', 'parent'], $this->connection->fetchNumeric('SELECT parent_run_id, owner_session_id FROM run_operational_state WHERE run_id = ?', ['child']));

        $this->repository->replace(new RunState('child', RunStatus::Completed, parentRunId: 'parent'));
        $this->assertSame(['parent', 'parent'], $this->connection->fetchNumeric('SELECT parent_run_id, owner_session_id FROM run_operational_state WHERE run_id = ?', ['child']));
    }

    public function testLiveChildStartStateProjectsAsChildNotTopLevel(): void
    {
        // Mirrors StartRunHandler live parentRunId extraction so a newly launched
        // child is never written as a top-level operational row before replay.
        $liveChild = new RunState(
            runId: 'child-live-proj',
            status: RunStatus::Running,
            model: 'deepseek/deepseek-v4-flash',
            parentRunId: 'parent-live-proj',
        );

        $this->repository->replace($liveChild);

        $this->assertSame(
            ['parent-live-proj', 'parent-live-proj'],
            $this->connection->fetchNumeric(
                'SELECT parent_run_id, owner_session_id FROM run_operational_state WHERE run_id = ?',
                ['child-live-proj'],
            ),
        );

        $reader = new RunRelationshipReader($this->repository);
        $this->assertTrue($reader->isAgentChild('child-live-proj'));
        $this->assertSame('parent-live-proj', $reader->readParentRunId('child-live-proj'));
    }

    public function testValidationFailureDoesNotDirtyManagedProjection(): void
    {
        $this->repository->replace($this->state(RunStatus::Running));
        $invalid = new RunState('run-1', RunStatus::Running, activeStepId: str_repeat('x', 256));

        $this->expectException(ValidationFailedException::class);
        try {
            $this->repository->replace($invalid);
        } finally {
            $this->repository->replace($this->state(RunStatus::Completed));
            $this->assertSame(RunStatus::Completed->value, $this->connection->fetchOne('SELECT status FROM run_operational_state WHERE run_id = ?', ['run-1']));
        }
    }

    protected static function createKernel(array $options = []): Kernel
    {
        return new SqlLoggingKernel('test', false);
    }

    protected static function configureBootedClassContainer(): void
    {
        // Only the transport is simulated; every request must be one the measurement queued.
        self::getContainer()->set('Ineersa\CodingAgent\Infrastructure\SymfonyAi\llm.http_client', new MockHttpClient(static function (): MockResponse {
            self::assertNotSame([], self::$bodies, 'Unexpected model request.');

            return new MockResponse(array_shift(self::$bodies), ['response_headers' => ['content-type: text/event-stream']]);
        }));
    }

    /** OpenAI-compatible completion stream with $deltas equal text deltas. */
    private static function sseBody(string $text, int $deltas): string
    {
        $event = static fn (array $delta, ?string $finish = null): string => 'data: '.json_encode(['id' => 'measure', 'object' => 'chat.completion.chunk', 'created' => 1, 'model' => 'test', 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]], \JSON_THROW_ON_ERROR)."\n\n";
        $body = '';
        foreach (str_split($text, intdiv(\strlen($text), $deltas)) as $part) {
            $body .= $event(['content' => $part]);
        }

        return $body.$event([], 'stop')."data: [DONE]\n\n";
    }

    /** @param list<CurrentToolCallDTO> $toolCalls @param list<PendingHumanInputRequestDTO> $humanInputs */
    private function state(RunStatus $status, array $toolCalls = [], array $humanInputs = []): RunState
    {
        return new RunState(
            'run-1',
            $status,
            version: 7,
            turnNo: 3,
            lastSeq: 11,
            activeStepId: 'step-3',
            currentOperation: new CurrentOperationDTO(3, 'step-3', 2, 'operation-3'),
            lastAppliedAdvanceKey: 'advance-3',
            lastAppliedCompactionKey: 'compact-3',
            currentToolCalls: $toolCalls,
            pendingHumanInputRequests: $humanInputs,
        );
    }
}

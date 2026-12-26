<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\NullCancellation;
use Amp\TimeoutCancellation;
use Doctrine\DBAL\Connection;
use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Acp\AcpEventUpdateMapper;
use Ineersa\CodingAgent\Acp\AcpHistoryReplayer;
use Ineersa\CodingAgent\Acp\AcpQuestionMapper;
use Ineersa\CodingAgent\Acp\AcpSession;
use Ineersa\CodingAgent\Acp\DTO\AcpClientCapabilities;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapDescriptorDTO;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionTranscriptProvider;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpSessionObservation;
use Ineersa\CodingAgent\Tests\Acp\Support\HumanInputPayloads;
use Ineersa\CodingAgent\Tests\Acp\Support\RecordingAcpTransport;
use Ineersa\CodingAgent\Tests\Acp\Support\UncalledAcpAgent;
use Ineersa\CodingAgent\Tests\Support\SessionProviderTestFactory;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;

use function Amp\async;
use function Amp\Future\await;

/**
 * One ACP session against a scripted runtime client: what it starts, sends, asks and reports, and when it
 * refuses work. The session reads its runtime on the event loop; every wait below is the observation itself.
 */
#[AllowMockObjectsWithoutExpectations]
final class AcpSessionTest extends IsolatedKernelTestCase
{
    private const string PROVIDER_ERROR = 'LLM request failed: HTTP 410 returned for "http://model.invalid/v1/chat/completions".';
    private const string RUNTIME_RESTARTED = 'The runtime of this session restarted during the turn, so the turn is not reported to its end. Load the session again to continue.';
    private const string CONTINUATION_NOTICE = 'Background work finished, the agent continues by itself';
    private const string FAILED_CONTINUATION_NOTICE = 'The agent failed as it continued by itself';
    private const string COMPLETION = 'Background command "make test" ended.';

    private HatfieldSessionStore $store;
    private AgentSessionClient&MockObject $client;
    private SessionTranscriptProvider $transcripts;
    private RecordingAcpTransport $transport;
    private AgentConnection $connection;
    private TestLogger $logger;
    private AcpSessionObservation $observed;

    /** @var list<list<RuntimeEvent>> What the runtime reports, one list per read; a read takes the first */
    private array $reads = [];

    /** @var array<int|string, list<list<RuntimeEvent>>> What a subagent reports, one list per read, by its run id */
    private array $subagentReads = [];

    /** @var array<int|string, int> Reads of a subagent that are to fail, by its run id */
    private array $unreadableSubagents = [];

    /** @var array<int|string, list<RuntimeEvent>> All a subagent reported, in order, by its run id */
    private array $subagentHistory = [];

    /** @var array<int|string, true> The subagents whose reads answer from where the last one ended */
    private array $cursorReads = [];

    /** @var array<int|string, int> Reads taken of a subagent, by its run id */
    private array $subagentReadsTaken = [];

    private int $nextSeq = 1;

    /** How many reads of the session's own runtime were taken */
    private int $readsTaken = 0;

    /** @var list<string> The runs the session asked the runtime for events of, in order */
    private array $polledRuns = [];

    /** @var list<AcpSession> Stopped after the test, so that no session keeps reading its runtime */
    private array $sessions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = self::getContainer()->get(HatfieldSessionStore::class);
        $this->client = $this->createMock(AgentSessionClient::class);
        $this->client->method('events')->willReturnCallback(function (string $runId, int $afterSeq = 0): array {
            $this->polledRuns[] = $runId;
            if (\array_key_exists($runId, $this->subagentReads)) {
                $this->subagentReadsTaken[$runId] = ($this->subagentReadsTaken[$runId] ?? 0) + 1;
                if (($this->unreadableSubagents[$runId] ?? 0) > 0) {
                    --$this->unreadableSubagents[$runId];

                    throw new \RuntimeException('The events of the subagent cannot be read.');
                }
                if (isset($this->cursorReads[$runId])) {
                    return array_values(array_filter(
                        $this->subagentHistory[$runId],
                        static fn (RuntimeEvent $event): bool => $event->seq > $afterSeq,
                    ));
                }

                return array_shift($this->subagentReads[$runId]) ?? [];
            }

            ++$this->readsTaken;

            return array_shift($this->reads) ?? [];
        });
        $this->transcripts = self::getContainer()->get(SessionTranscriptProvider::class);
        $this->transport = new RecordingAcpTransport();
        $this->connection = new AgentConnection(
            static fn (): Agent => new UncalledAcpAgent(),
            $this->transport,
            new NullLogger(),
        );
        $this->logger = new TestLogger();
        $this->observed = new AcpSessionObservation($this->logger);
        $this->reads = [[]];
    }

    protected function tearDown(): void
    {
        $this->transport->releaseWrites();
        foreach ($this->sessions as $session) {
            $session->shutdown();
        }
        $this->observed->settleReports();
        parent::tearDown();
    }

    public function testTheFirstPromptStartsTheRunAndTurnsTheDraftIntoASession(): void
    {
        $sessionId = $this->store->createSession(draft: true);
        $session = $this->session($sessionId, draft: true);
        $this->assertFalse($this->store->isResumable($sessionId));
        $this->client->expects($this->once())->method('start')->with(new StartRunRequest(
            prompt: 'Read notes.txt',
            runId: $sessionId,
            localPromptText: 'Read notes.txt',
        ))->willReturn(new RunHandle($sessionId));
        // The turn of a first prompt starts with the run: nothing reports its message as submitted.
        $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 1]);
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantTextStarted, ['text' => 'The note ']);
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantTextDelta, ['text' => 'says hello.']);
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'Read notes.txt'));

        $this->assertTrue($this->store->isResumable($sessionId));
        $this->assertSame('Read notes.txt', $this->store->findSession($sessionId)?->prompt);
        $this->assertSame(
            [
                ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => 'The note ']]],
                ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => 'says hello.']]],
            ],
            $this->transport->sessionUpdates(),
        );
    }

    public function testALaterPromptIsSentToTheIdleRuntimeAsAFollowUp(): void
    {
        $sessionId = $this->store->createSession('Read notes.txt');
        $session = $this->session($sessionId);
        $this->client->expects($this->never())->method('start');
        $this->client->expects($this->once())->method('send')->with(
            $sessionId,
            new UserCommand(UserCommandTypeEnum::FollowUp, text: 'And now?'),
        );
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'And now?'));
    }

    public function testAPromptOnARunningSessionIsRefusedWithoutReachingTheRuntime(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $this->client->expects($this->once())->method('send');
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantTextDelta, ['text' => 'Working']);

        // Fibers run in the order they were started: the turn is running when the second prompt comes.
        $turn = async(static fn () => $session->prompt('First', new NullCancellation()));
        $refused = async(static function () use ($session): JsonRpcException {
            try {
                $session->prompt('Second', new NullCancellation());
            } catch (JsonRpcException $e) {
                return $e;
            }

            return self::fail('A running session took a second prompt.');
        });
        $settle = async(function () use ($sessionId): void {
            $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
        });

        [$stopReason, $error] = await([$turn, $refused, $settle]);

        $this->assertSame(StopReason::EndTurn, $stopReason);
        $this->assertSame(ErrorCode::InvalidParams, $error->error->code);
        $this->assertSame(\sprintf('Session "%s" is running and cannot take a prompt now.', $sessionId), $error->error->message);
    }

    public function testAFailedTurnAnswersThePromptWithTheOriginalErrorAndTheSessionRefusesFurtherPrompts(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        // Only the first prompt reaches the runtime: the refused one is answered by the session itself.
        $this->client->expects($this->once())->method('send')->with(
            $sessionId,
            new UserCommand(UserCommandTypeEnum::FollowUp, text: 'First'),
        );
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::RunFailed, ['error' => self::PROVIDER_ERROR, 'reason' => 'failed']);

        self::assertError($this->promptError($session, 'First'), self::PROVIDER_ERROR);

        // The runtime is read no more: a later event cannot revive the session, and the error is the same.
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
        self::assertError($this->promptError($session, 'Second'), self::PROVIDER_ERROR);
    }

    public function testAFailedSessionStopsItsRuntime(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $stopped = false;
        $this->client->method('shutdown')->willReturnCallback(static function () use (&$stopped): void {
            $stopped = true;
        });
        $this->report($sessionId, RuntimeEventTypeEnum::RunFailed, ['error' => self::PROVIDER_ERROR, 'reason' => 'failed']);

        self::assertError($this->promptError($session, 'First'), self::PROVIDER_ERROR);
        $this->assertTrue($session->isFailed());

        // The runtime stops in a callback the session defers to the loop, which runs once the read that found
        // the failure is over.
        $this->observed->awaitState(static function () use (&$stopped): bool {
            return $stopped;
        }, 'The runtime of the failed session kept running.');
    }

    public function testTheConfigurationOfANewDraftAndOfAnIdleSessionCanChange(): void
    {
        $draft = $this->session($this->store->createSession(draft: true), draft: true);
        $idle = $this->session($this->store->createSession('Read notes.txt'));

        // Neither refuses: the row of each is what a change writes.
        $draft->assertCanChangeConfiguration();
        $idle->assertCanChangeConfiguration();

        $this->assertFalse($draft->isFailed());
        $this->assertFalse($idle->isFailed());
    }

    public function testTheConfigurationOfAFailedSessionIsRefusedWithItsError(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::RunFailed, ['error' => self::PROVIDER_ERROR, 'reason' => 'failed']);

        self::assertError($this->promptError($session, 'First'), self::PROVIDER_ERROR);

        // The same error a prompt gets, not another one.
        self::assertError($this->configurationError($session), self::PROVIDER_ERROR);
    }

    public function testTheConfigurationOfASessionThatIsLoadingIsRefused(): void
    {
        $sessionId = $this->store->createSession('Read notes.txt');
        $session = $this->session($sessionId);
        $attached = false;
        $this->client->method('attach')->willReturnCallback(static function () use (&$attached, $sessionId): RunHandle {
            $attached = true;

            return new RunHandle($sessionId);
        });

        // The load attached and waits for the view the runtime offers, which nothing reported yet: it is loading.
        $load = async(static fn () => $session->load(new NullCancellation()));
        $this->observed->awaitState(static function () use (&$attached): bool {
            return $attached;
        }, 'The load did not attach.');

        $refused = $this->configurationError($session);
        $this->assertSame(ErrorCode::InvalidParams, $refused->error->code);
        $this->assertSame(\sprintf('Session "%s" is loading and its configuration cannot change now.', $sessionId), $refused->error->message);

        // The view the runtime offers ends the load.
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::SessionReady, ['canonical_seq' => 12, 'end_offset' => 340]);
        $load->await();
        $this->assertFalse($session->isFailed());
    }

    public function testAToolApprovalIsAskedToTheClientAndTheChosenOptionIsTheAnswerOfTheRuntime(): void
    {
        $sessionId = $this->store->createSession('Remove it');
        $session = $this->session($sessionId);
        $this->transport->answer = ['outcome' => ['outcome' => 'selected', 'optionId' => '❌ Deny']];
        $this->client->expects($this->once())->method('send')->with(
            $sessionId,
            new UserCommand(UserCommandTypeEnum::AnswerHuman, payload: ['question_id' => 'q-1', 'answer' => '❌ Deny']),
        )->willReturnCallback(function () use ($session): void {
            // The answer is given: ending the connection is what makes the run of the connection return.
            $session->shutdown();
            $this->transport->close();
        });
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, HumanInputPayloads::approval());

        // The question is asked from its own fiber; the connection then reads the client's answer.
        $session->drain();
        await([async($this->connection->run(...))]);

        $this->assertSame([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'session/request_permission',
            'params' => [
                'sessionId' => $sessionId,
                'toolCall' => ['toolCallId' => 'call-1', 'title' => 'Run "rm -rf scratch"?'],
                'options' => [
                    ['optionId' => '✅ Allow', 'name' => '✅ Allow', 'kind' => 'allow_once'],
                    ['optionId' => '❌ Deny', 'name' => '❌ Deny', 'kind' => 'reject_once'],
                ],
            ],
        ], $this->transport->sent[0]);
    }

    public function testAnAskHumanQuestionIsAskedAsAFormAndTheAcceptedValueIsTheAnswerOfTheRuntime(): void
    {
        $sessionId = $this->store->createSession('Ask me');
        $session = $this->session($sessionId);
        $this->transport->answer = ['action' => 'accept', 'content' => ['answer' => true]];
        $this->client->expects($this->once())->method('send')->with(
            $sessionId,
            new UserCommand(UserCommandTypeEnum::AnswerHuman, payload: ['question_id' => 'q-2', 'answer' => true]),
        )->willReturnCallback(function () use ($session): void {
            $session->shutdown();
            $this->transport->close();
        });
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, self::questionPayload());

        $session->drain();
        await([async($this->connection->run(...))]);

        $this->assertSame('elicitation/create', $this->transport->sent[0]['method']);
        $form = $this->transport->sent[0]['params'];
        $this->assertSame('form', $form['mode']);
        $this->assertSame('Continue?', $form['message']);
        $this->assertSame($sessionId, $form['sessionId']);
        $this->assertSame('call-ask', $form['toolCallId']);
        $this->assertSame(['answer'], $form['requestedSchema']['required']);
        $this->assertSame('boolean', $form['requestedSchema']['properties']['answer']['type']);
    }

    public function testAQuestionIsAbandonedWhenItsTurnEndsBeforeTheClientAnswered(): void
    {
        $sessionId = $this->store->createSession('Remove it');
        $session = $this->session($sessionId);
        // The prompt is the only command that reaches the runtime: the question never gets its answer.
        $this->client->expects($this->once())->method('send')->with(
            $sessionId,
            new UserCommand(UserCommandTypeEnum::FollowUp, text: 'Remove it'),
        );
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, HumanInputPayloads::approval());
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCancelled);
        $turn = async(static fn () => $session->prompt('Remove it', new NullCancellation()));

        // Asked while its turn ran, and taken back when the turn ended.
        $this->observed->awaitState(
            fn (): bool => [1] === $this->transport->requests(),
            'The question of the runtime was not asked to the client.',
        );
        $this->assertSame(StopReason::Cancelled, $turn->await());
        $this->assertSame('session/request_permission', $this->transport->sent[0]['method']);
        $this->observed->awaitLogged('acp.session.question_abandoned');
    }

    public function testQuestionsAreAskedOneAtATimeSoThatTheRuntimeGetsEveryAnswerInItsOrder(): void
    {
        $sessionId = $this->store->createSession('Remove both');
        $session = $this->session($sessionId);
        $answers = [];
        $this->client->method('send')->willReturnCallback(static function (string $runId, UserCommand $command) use (&$answers): void {
            $answers[] = $command->payload;
        });
        $reader = async($this->connection->run(...));
        // Two calls of one batch need an approval each: the runtime raises both questions, and refuses the
        // answer of the second until the first was applied.
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, HumanInputPayloads::approval());
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, [
            ...HumanInputPayloads::approval(),
            'question_id' => 'q-2',
            'tool_call_id' => 'call-2',
        ]);

        $session->drain();

        // One question is with the client at a time.
        $this->observed->awaitState(
            fn (): bool => [1] === $this->transport->requests(),
            'The first question was not asked to the client, alone.',
        );

        // The next one goes out once the runtime applied the answer of the one before it.
        $this->transport->answerRequest(0, ['outcome' => ['outcome' => 'selected', 'optionId' => '✅ Allow']]);
        $this->observed->awaitState(
            static function () use (&$answers): bool {
                return [['question_id' => 'q-1', 'answer' => '✅ Allow']] === $answers;
            },
            'The answer of the client did not reach the runtime.',
        );
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputAnswered, ['question_id' => 'q-1', 'answer' => '✅ Allow']);
        $this->endRead();
        $session->drain();
        $this->observed->awaitState(
            fn (): bool => [1, 2] === $this->transport->requests(),
            'The second question was not asked once the runtime applied the first answer.',
        );

        $this->transport->answerRequest(1, ['outcome' => ['outcome' => 'selected', 'optionId' => '❌ Deny']]);
        $this->observed->awaitState(
            static function () use (&$answers): bool {
                return 2 === \count($answers);
            },
            'The second answer of the client did not reach the runtime.',
        );
        $this->transport->close();
        await([$reader]);

        $this->assertSame([
            ['question_id' => 'q-1', 'answer' => '✅ Allow'],
            ['question_id' => 'q-2', 'answer' => '❌ Deny'],
        ], $answers);
    }

    public function testAnAcceptedEmptyFormAnswerEndsTheQuestionAndTheNextOneIsAsked(): void
    {
        $sessionId = $this->store->createSession('Pick both');
        $session = $this->session($sessionId);
        $answers = [];
        // The controller applies the answer it takes and refuses an empty one as AnswerHumanHandler does: a
        // non-fatal protocol error about the run, and nothing applied. The run would then keep waiting for
        // its answer, and so would every question queued behind it.
        $this->client->method('send')->willReturnCallback(function (string $runId, UserCommand $command) use (&$answers): void {
            if (UserCommandTypeEnum::AnswerHuman !== $command->type) {
                return;
            }
            $answers[] = $command->payload['answer'];
            if ('' === $command->payload['answer']) {
                $this->report($runId, RuntimeEventTypeEnum::ProtocolError, ['error' => 'answer_human requires non-empty answer']);

                return;
            }
            $this->report($runId, RuntimeEventTypeEnum::HumanInputAnswered, [
                'question_id' => $command->payload['question_id'],
                'answer' => $command->payload['answer'],
            ]);
        });
        $reader = async($this->connection->run(...));
        $question = static fn (string $id): array => [
            'kind' => 'interrupt',
            'question_id' => $id,
            'prompt' => 'Which colour?',
            'schema' => ['type' => 'string'],
            'ui_kind' => 'text',
            'tool_call_id' => 'call-'.$id,
            'tool_name' => 'ask_human',
        ];
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, $question('q-1'));
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, $question('q-2'));

        $session->drain();
        $this->observed->awaitState(
            fn (): bool => [1] === $this->transport->requests(),
            'The first question was not asked to the client, alone.',
        );

        // The client accepts the form with an empty string, which the offered schema rules out.
        $this->transport->answerRequest(0, ['action' => 'accept', 'content' => ['answer' => '']]);
        $this->observed->awaitState(
            static function () use (&$answers): bool {
                return 1 === \count($answers);
            },
            'The answer of the client did not reach the runtime.',
        );
        $session->drain();
        $this->observed->awaitState(
            fn (): bool => [1, 2] === $this->transport->requests(),
            'The next question was not asked after the client accepted an empty answer.',
        );

        $this->transport->answerRequest(1, ['action' => 'accept', 'content' => ['answer' => 'red']]);
        $this->observed->awaitState(
            static function () use (&$answers): bool {
                return 2 === \count($answers);
            },
            'The second answer of the client did not reach the runtime.',
        );
        $this->transport->close();
        await([$reader]);

        // The runtime got a cancellation for the empty answer, never the empty answer itself.
        $this->assertSame(['Cancelled by user', 'red'], $answers);
    }

    public function testAClientWithoutFormElicitationIsAnsweredWithTheCancellationLiteral(): void
    {
        $sessionId = $this->store->createSession('Ask me');
        $session = $this->session($sessionId, capabilities: new AcpClientCapabilities());
        $this->client->expects($this->once())->method('send')->with(
            $sessionId,
            new UserCommand(UserCommandTypeEnum::AnswerHuman, payload: ['question_id' => 'q-2', 'answer' => 'Cancelled by user']),
        );
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, self::questionPayload());

        $session->drain();

        // Nothing was asked of the client.
        $this->assertSame([], $this->transport->sent);
        $this->observed->assertLogged('acp.session.question_without_elicitation');
    }

    public function testAQuestionTheEventDoesNotDescribeIsNotAnswered(): void
    {
        $sessionId = $this->store->createSession('Whatever');
        $session = $this->session($sessionId);
        $this->client->expects($this->never())->method('send');
        // No prompt: nothing can be asked, and the runtime's question stays without an answer.
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-3']);

        $session->drain();

        $this->assertSame([], $this->transport->sent);
        $this->observed->assertLogged('acp.session.question_unanswerable');
    }

    public function testAQuestionNoAcpRequestCanCarryIsAnsweredWithTheCancellationLiteral(): void
    {
        $sessionId = $this->store->createSession('Whatever');
        $session = $this->session($sessionId);
        $answers = [];
        $this->client->method('send')->willReturnCallback(static function (string $runId, UserCommand $command) use (&$answers): void {
            $answers[] = $command->payload;
        });
        // An answer schema no elicitation property carries, then an approval without options.
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-3', 'prompt' => 'How many?', 'schema' => ['type' => 'integer']]);
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, [
            ...HumanInputPayloads::approval(),
            'question_id' => 'q-4',
            'schema' => ['type' => 'string'],
        ]);

        $session->drain();

        // Nothing was asked of the client: the runtime got the cancellation of the first question. The second
        // goes out only once the runtime applied it, like every answer.
        $this->assertSame([], $this->transport->sent);
        $this->assertSame([['question_id' => 'q-3', 'answer' => 'Cancelled by user']], $answers);

        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputAnswered, ['question_id' => 'q-3', 'answer' => 'Cancelled by user']);
        $session->drain();

        $this->assertSame([
            ['question_id' => 'q-3', 'answer' => 'Cancelled by user'],
            ['question_id' => 'q-4', 'answer' => 'Cancelled by user'],
        ], $answers);
        $this->assertSame(2, \count(array_filter(
            $this->logger->records,
            static fn (array $record): bool => 'acp.session.question_unsupported' === ($record['context']['event_type'] ?? null),
        )));
    }

    public function testAQuestionASubagentAsksIsAskedToTheClientAndAnsweredToTheRunOfTheSubagent(): void
    {
        $sessionId = $this->store->createSession('Look around');
        $session = $this->session($sessionId);
        $sent = [];
        $this->client->method('send')->willReturnCallback(function (string $runId, UserCommand $command) use (&$sent, $sessionId): void {
            $sent[] = [$runId, $command];
            if ('124' === $runId) {
                // The subagent took its answer: the next question it asked goes to the client. With the second,
                // the run of the session ends.
                $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputAnswered, ['question_id' => $command->payload['question_id']]);
                if ('q-7' === $command->payload['question_id']) {
                    $this->endRead();
                    $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
                }
            }
        });
        $this->transport->answer = ['action' => 'accept', 'content' => ['answer' => true]];
        // The reader of the connection delivers what the scripted client answers.
        $reader = async($this->connection->run(...));
        $this->nothingReportedBeforeTheTurn();
        // A report that names no run of a subagent, or that is no report, names no run to read.
        $this->subagentProgress($sessionId, 'waiting_human', '');
        $this->report($sessionId, RuntimeEventTypeEnum::ToolExecutionOutputDelta, [
            'tool_call_id' => 'call-sub',
            'tool_name' => 'subagent',
            'delta' => '',
            'order_index' => 0,
            'subagent_progress' => 'waiting_human',
        ]);
        // Neither is one whose run comes as a number.
        $this->report($sessionId, RuntimeEventTypeEnum::ToolExecutionOutputDelta, [
            'tool_call_id' => 'call-sub',
            'tool_name' => 'subagent',
            'delta' => '',
            'order_index' => 0,
            'subagent_progress' => ['status' => 'waiting_human', 'agent_run_id' => 126],
        ]);
        $this->subagentProgress($sessionId, 'waiting_human');
        // Its model answers fill its own context, not the one of the session.
        $this->subagentReports('124', RuntimeEventTypeEnum::AssistantMessageCompleted, ['message_id' => 'step-1', 'usage' => ['input_tokens' => 900]]);
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-3'] + self::questionPayload());
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-7', 'prompt' => 'And now?'] + self::questionPayload());

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'Look around'));

        $this->assertNotContains('usage_update', array_map(static fn (array $params): string => $params['update']['sessionUpdate'], $this->transport->sessionUpdates()));
        // The client is asked about the session it knows, told which subagent asks, as the TUI labels the question.
        $this->assertSame('elicitation/create', $this->requests()[0]['method']);
        $form = $this->requests()[0]['params'];
        $this->assertSame('form', $form['mode']);
        $this->assertSame("Subagent scout asks\n\nContinue?", $form['message']);
        $this->assertSame($sessionId, $form['sessionId']);
        $this->assertSame('call-ask', $form['toolCallId']);
        $this->assertSame(['answer'], $form['requestedSchema']['required']);
        $this->assertNotContains('', $this->polledRuns, 'The events of a run without a name were asked for.');
        $this->assertSame([], $this->reasonsOf('acp.session.subagent_poll_failed'), 'A run named by a number was tracked, and its read failed.');
        // The second question of the subagent was asked once the first answer reached the subagent's run.
        $this->assertSame(["Subagent scout asks\n\nContinue?", "Subagent scout asks\n\nAnd now?"], array_map(
            static fn (array $request): string => $request['params']['message'],
            $this->requests(),
        ));
        $this->assertEquals([
            [$sessionId, new UserCommand(UserCommandTypeEnum::FollowUp, text: 'Look around')],
            ['124', new UserCommand(UserCommandTypeEnum::AnswerHuman, payload: ['question_id' => 'q-3', 'answer' => true])],
            ['124', new UserCommand(UserCommandTypeEnum::AnswerHuman, payload: ['question_id' => 'q-7', 'answer' => true])],
        ], $sent);
        $this->transport->close();
        await([$reader]);
    }

    #[TestWith([['outcome' => ['outcome' => 'selected', 'optionId' => '✅ Allow']], '✅ Allow'])]
    #[TestWith([['outcome' => ['outcome' => 'selected', 'optionId' => '❌ Deny']], '❌ Deny'])]
    public function testAnApprovalASubagentNeedsIsAskedAsAPermissionRequestAndItsChoiceReachesTheSubagent(array $answer, string $chosen): void
    {
        $sessionId = $this->store->createSession('Look around');
        $session = $this->session($sessionId);
        $sent = [];
        $this->client->method('send')->willReturnCallback(function (string $runId, UserCommand $command) use (&$sent, $sessionId): void {
            $sent[] = [$runId, $command];
            if ('124' === $runId) {
                $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputAnswered, ['question_id' => 'q-1']);
                $this->endRead();
                $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
            }
        });
        $this->transport->answer = $answer;
        // The reader of the connection delivers what the scripted client answers.
        $reader = async($this->connection->run(...));
        $this->nothingReportedBeforeTheTurn();
        $this->subagentProgress($sessionId, 'waiting_human');
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, HumanInputPayloads::approval());

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'Look around'));

        $this->assertSame('session/request_permission', $this->requests()[0]['method']);
        $permission = $this->requests()[0]['params'];
        $this->assertSame($sessionId, $permission['sessionId']);
        $this->assertSame('call-1', $permission['toolCall']['toolCallId']);
        $this->assertSame('Subagent scout asks: Run "rm -rf scratch"?', $permission['toolCall']['title']);
        $this->assertSame(['✅ Allow', '❌ Deny'], array_column($permission['options'], 'optionId'));
        // The choice the client made is answered to the run of the subagent, in the option's own words.
        $this->assertEquals([
            [$sessionId, new UserCommand(UserCommandTypeEnum::FollowUp, text: 'Look around')],
            ['124', new UserCommand(UserCommandTypeEnum::AnswerHuman, payload: ['question_id' => 'q-1', 'answer' => $chosen])],
        ], $sent);
        $this->transport->close();
        await([$reader]);
    }

    public function testQuestionsOfTheSessionAndOfASubagentAreAskedOneAtATimeInTheOrderTheyWereRaised(): void
    {
        $sessionId = $this->store->createSession('Look around');
        $session = $this->session($sessionId);
        $sent = [];
        $requestsOutWhenAnswered = [];
        $this->client->method('send')->willReturnCallback(function (string $runId, UserCommand $command) use (&$sent, &$requestsOutWhenAnswered, $sessionId): void {
            if (UserCommandTypeEnum::AnswerHuman !== $command->type) {
                return;
            }
            $sent[] = [$runId, $command->payload['question_id']];
            $requestsOutWhenAnswered[] = \count($this->transport->requests());
            $this->endRead();
            if ($sessionId === $runId) {
                // The runtime applied the answer of the question of the session itself, which ends the turn
                // once its last question is answered.
                $this->report($sessionId, RuntimeEventTypeEnum::HumanInputAnswered, ['question_id' => $command->payload['question_id']]);
                if ('q-4' === $command->payload['question_id']) {
                    $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
                }
            } else {
                // The runtime applied the answer of the subagent's question, and the session asks again.
                $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputAnswered, ['question_id' => 'q-3']);
                $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-4', 'prompt' => 'And the notes?'] + self::questionPayload());
            }
        });
        $this->transport->answer = ['action' => 'accept', 'content' => ['answer' => true]];
        // The reader of the connection delivers what the scripted client answers.
        $reader = async($this->connection->run(...));
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, self::questionPayload());
        $this->subagentProgress($sessionId, 'waiting_human');
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-3', 'prompt' => 'Keep going?'] + self::questionPayload());

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'Look around'));

        // The question of the session went first, unlabelled; the one of the subagent was asked only once the
        // runtime applied the answer of the first; and one the session raised while that was with the client was
        // asked once the subagent's was answered. Each answer was sent with one question out.
        $this->assertSame(['Continue?', "Subagent scout asks\n\nKeep going?", 'And the notes?'], array_map(
            static fn (array $request): string => $request['params']['message'],
            $this->requests(),
        ));
        $this->assertSame([1, 2, 3], $requestsOutWhenAnswered);
        $this->assertSame([[$sessionId, 'q-2'], ['124', 'q-3'], [$sessionId, 'q-4']], $sent);
        $this->transport->close();
        await([$reader]);
    }

    public function testACancelWithdrawsTheQuestionASubagentAskedAndNoAnswerIsSent(): void
    {
        $sessionId = $this->store->createSession('Remove it');
        $session = $this->session($sessionId);
        // The prompt is the only command that reaches the runtime, and the cancel reaches it: the answer never
        // goes out.
        $this->client->expects($this->once())->method('cancel')->with($sessionId)->willReturnCallback(function () use ($sessionId): void {
            $this->endRead();
            $this->report($sessionId, RuntimeEventTypeEnum::RunCancelled);
        });
        $this->client->expects($this->once())->method('send')->with(
            $sessionId,
            new UserCommand(UserCommandTypeEnum::FollowUp, text: 'Remove it'),
        );
        $this->nothingReportedBeforeTheTurn();
        $this->subagentProgress($sessionId, 'waiting_human');
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, HumanInputPayloads::approval());
        $turn = async(static fn (): StopReason => $session->prompt('Remove it', new NullCancellation()));

        $this->observed->awaitState(
            fn (): bool => [1] === $this->transport->requests(),
            'The question of the subagent was not asked to the client.',
        );

        $session->cancel();

        $this->assertSame(StopReason::Cancelled, $turn->await());
        $this->assertSame('session/request_permission', $this->requests()[0]['method']);
        $this->observed->awaitLogged('acp.session.question_abandoned');

        // Its turn ended, so the subagent is not read anymore: a question it raises later is not asked.
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, [
            ...HumanInputPayloads::approval(),
            'question_id' => 'q-9',
        ]);
        $readsTaken = $this->subagentReadsTaken['124'];

        $session->drain();

        $this->assertSame($readsTaken, $this->subagentReadsTaken['124'], 'The subagent was read again once its turn ended.');
        $this->assertSame([1], $this->transport->requests());
    }

    public function testAQuestionIsWithdrawnOnceTheSubagentThatAskedItEndedAndTheNextOneIsAsked(): void
    {
        $sessionId = $this->store->createSession('Look around');
        $session = $this->session($sessionId);
        $sent = [];
        $this->client->method('send')->willReturnCallback(function (string $runId, UserCommand $command) use (&$sent, $sessionId): void {
            if (UserCommandTypeEnum::AnswerHuman === $command->type) {
                $sent[] = [$runId, $command->payload];
                $this->endRead();
                $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
            }
        });
        // The reader of the connection delivers what the scripted client answers.
        $reader = async($this->connection->run(...));
        $this->nothingReportedBeforeTheTurn();
        $this->subagentProgress($sessionId, 'waiting_human', '124', 'scout');
        $this->subagentProgress($sessionId, 'waiting_human', '125', 'mapper');
        $this->subagentProgress($sessionId, 'waiting_human', '126', 'planner');
        // The first subagent asks two things. The run of the second holds what it did and an older question it
        // already answered: that one is not asked again.
        $this->subagentReports('126', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-8'] + self::questionPayload());
        $this->subagentReports('125', RuntimeEventTypeEnum::AssistantTextDelta, ['text' => 'Looking around.']);
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-4'] + self::questionPayload());
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-6'] + self::questionPayload());
        $this->subagentReports('125', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-old'] + self::questionPayload());
        $this->subagentReports('125', RuntimeEventTypeEnum::HumanInputAnswered, ['question_id' => 'q-old']);
        $this->subagentReports('125', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-5', 'prompt' => 'Which way?'] + self::questionPayload());
        $turn = async(static fn (): StopReason => $session->prompt('Look around', new NullCancellation()));

        // One question is with the client at a time: the first one of the first subagent.
        $this->observed->awaitState(
            fn (): bool => [1] === $this->transport->requests(),
            'The question of the first subagent was not asked to the client.',
        );
        $this->assertSame("Subagent scout asks\n\nContinue?", $this->requests()[0]['params']['message']);

        // The session's own run reports a question of its own answered under the same id: that is not the answer
        // of the subagent's question, so the question behind it is still not asked.
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputAnswered, ['question_id' => 'q-4', 'answer' => true]);
        $readsTaken = $this->readsTaken;
        $this->observed->awaitState(
            fn (): bool => $readsTaken + 2 <= $this->readsTaken,
            'The report of the session was not read.',
        );
        $this->assertSame([1], $this->transport->requests(), 'An answer of another run ended the wait for the subagent\'s question.');

        // The third subagent ends while its question is still queued behind the first one: nothing is asked for
        // it, and the question with the client stays there.
        $this->endRead();
        $this->subagentProgress($sessionId, 'failed', '126', 'planner');
        $readsTaken = $this->readsTaken;
        $this->observed->awaitState(
            fn (): bool => $readsTaken + 2 <= $this->readsTaken,
            'The end of the third subagent was not read.',
        );
        $this->assertSame([1], $this->transport->requests(), 'The question of a subagent that ended was asked.');
        $this->assertSame(['q-8'], array_column($this->reasonsOf('acp.session.question_withdrawn'), 'question_id'));

        // The first subagent ended without its answers, as the result of its call says: nothing can answer its questions anymore, so they leave
        // the client, and the question of the second subagent goes to it instead.
        $this->endRead();
        $this->subagentProgress($sessionId, 'cancelled', '124', 'scout', RuntimeEventTypeEnum::ToolExecutionFailed);
        $this->observed->awaitState(
            fn (): bool => [1, 2] === $this->transport->requests(),
            'The question of the second subagent was not asked once the first was withdrawn.',
        );
        $this->assertSame("Subagent mapper asks\n\nWhich way?", $this->requests()[1]['params']['message']);

        $this->transport->answerRequest(1, ['action' => 'accept', 'content' => ['answer' => true]]);

        $this->assertSame(StopReason::EndTurn, $turn->await());
        // Both questions of the first subagent were withdrawn, the one with the client and the one behind it.
        $this->assertSame(['q-8', 'q-6', 'q-4'], array_column($this->reasonsOf('acp.session.question_withdrawn'), 'question_id'));
        $this->assertSame([['125', ['question_id' => 'q-5', 'answer' => true]]], $sent);
        $this->transport->close();
        await([$reader]);
    }

    public function testAQuestionASubagentAskedIsAskedOnceItsRunCanBeReadThoughAnEarlierReadFailed(): void
    {
        $sessionId = $this->store->createSession('Look around');
        $session = $this->session($sessionId);
        $this->client->method('send')->willReturnCallback(function (string $runId, UserCommand $command) use ($sessionId): void {
            if (UserCommandTypeEnum::AnswerHuman === $command->type) {
                // The subagent took its answer, and the run of the session ends.
                $this->endRead();
                $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
            }
        });
        // Two reads of the subagent's run fail: the turn goes on, and the question is asked once a read works.
        $this->unreadableSubagents['124'] = 2;
        $this->transport->answer = ['action' => 'accept', 'content' => ['answer' => true]];
        // The reader of the connection delivers what the scripted client answers.
        $reader = async($this->connection->run(...));
        $this->nothingReportedBeforeTheTurn();
        $this->subagentProgress($sessionId, 'waiting_human');
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-3'] + self::questionPayload());
        $turn = async(static fn (): StopReason => $session->prompt('Look around', new NullCancellation()));

        $this->observed->awaitState(
            function (): bool {
                // Both failing reads were taken, a third one took the question, and the client was asked.
                return 0 === ($this->unreadableSubagents['124'] ?? 0)
                    && 3 <= ($this->subagentReadsTaken['124'] ?? 0)
                    && [1] === $this->transport->requests();
            },
            'The question of the subagent was not asked once its run could be read.',
        );
        // The failure is logged once for the run, not for each read of it.
        $failed = $this->reasonsOf('acp.session.subagent_poll_failed');
        $this->assertCount(1, $failed);
        $this->assertSame('124', $failed[0]['run_id'] ?? null);

        $this->assertSame(StopReason::EndTurn, $turn->await());
        $this->assertSame("Subagent scout asks\n\nContinue?", $this->requests()[0]['params']['message']);
        $this->assertFalse($session->isFailed());
        $this->transport->close();
        await([$reader]);
    }

    public function testASubagentsRunIsReadOnFromWhereItsLastReadEnded(): void
    {
        $sessionId = $this->store->createSession('Look around');
        $session = $this->session($sessionId);
        $sent = [];
        $this->client->method('send')->willReturnCallback(static function (string $runId, UserCommand $command) use (&$sent): void {
            if (UserCommandTypeEnum::AnswerHuman === $command->type) {
                $sent[] = [$runId, $command->payload];
            }
        });
        // The reader of the connection delivers what the scripted client answers.
        $reader = async($this->connection->run(...));
        $this->transport->answer = ['action' => 'accept', 'content' => ['answer' => true]];
        // A client that answers a read from where the last one ended. The question
        // stays among the events of the run once answered: read from the start again, it would be raised twice.
        $this->cursorReads['124'] = true;
        $this->nothingReportedBeforeTheTurn();
        $this->subagentProgress($sessionId, 'waiting_human');
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-3'] + self::questionPayload());
        $turn = async(static fn (): StopReason => $session->prompt('Look around', new NullCancellation()));

        $this->observed->awaitState(
            function () use (&$sent): bool {
                return 2 <= ($this->subagentReadsTaken['124'] ?? 0) && [['124', ['question_id' => 'q-3', 'answer' => true]]] === $sent;
            },
            'The question of the subagent was neither asked nor answered.',
        );
        // What the loop queued by then has run.
        $this->observed->settleReports();
        $this->assertSame([1], $this->transport->requests(), 'A second read raised the question again.');

        // The run of the session reports the subagent waiting again while the client has its question: where
        // its run was read is kept, so the question is not raised a second time.
        $this->endRead();
        $this->subagentProgress($sessionId, 'waiting_human');
        $readsTaken = $this->readsTaken;
        $this->observed->awaitState(
            fn (): bool => $readsTaken + 2 <= $this->readsTaken,
            'The report of the session was not read.',
        );
        $this->assertSame([1], $this->transport->requests(), 'The question was raised again once the subagent was reported waiting again.');

        // The subagent's run reports the answer applied: nothing is left to ask, and the run of the session ends.
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputAnswered, ['question_id' => 'q-3']);
        $readsTaken = $this->readsTaken;
        $this->observed->awaitState(
            fn (): bool => $readsTaken + 2 <= $this->readsTaken,
            'The answer the subagent\'s run reported was not read.',
        );
        $this->observed->settleReports();
        $this->assertSame([1], $this->transport->requests());
        $this->assertSame([['124', ['question_id' => 'q-3', 'answer' => true]]], $sent);
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $this->assertSame(StopReason::EndTurn, $turn->await());
        $this->transport->close();
        await([$reader]);
    }

    public function testAQuestionOfASubagentThatNoRequestCanCarryIsCancelledOnItsRunAndItsWithdrawalAsksTheNextOne(): void
    {
        $sessionId = $this->store->createSession('Look around');
        $session = $this->session($sessionId);
        $sent = [];
        $this->client->method('send')->willReturnCallback(function (string $runId, UserCommand $command) use (&$sent, $sessionId): void {
            if (UserCommandTypeEnum::AnswerHuman !== $command->type) {
                return;
            }
            $sent[] = [$runId, $command->payload];
            if ($sessionId === $runId) {
                // The runtime applied the answer of the question of the session itself.
                $this->endRead();
                $this->report($sessionId, RuntimeEventTypeEnum::HumanInputAnswered, ['question_id' => $command->payload['question_id']]);
                $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
            }
        });
        $this->transport->answer = ['action' => 'accept', 'content' => ['answer' => true]];
        // The reader of the connection delivers what the scripted client answers.
        $reader = async($this->connection->run(...));
        $this->nothingReportedBeforeTheTurn();
        // The subagent asks two things, the first of which no ACP request can carry.
        $this->subagentProgress($sessionId, 'waiting_human');
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-9', 'prompt' => 'How many?', 'schema' => ['type' => 'integer']] + self::questionPayload());
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-10', 'prompt' => 'Keep going?'] + self::questionPayload());
        // The session asks one thing of its own, behind those.
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-11', 'prompt' => 'And the notes?'] + self::questionPayload());
        // Then the run reports the subagent ended, before the runtime said the cancellation was applied.
        $this->endRead();
        $this->subagentProgress($sessionId, 'failed');

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'Look around'));

        // The cancellation went to the run of the subagent, and its other question was never asked: what reached
        // the client is the question of the session, once the subagent's were withdrawn.
        $this->assertSame([
            ['124', ['question_id' => 'q-9', 'answer' => 'Cancelled by user']],
            [$sessionId, ['question_id' => 'q-11', 'answer' => true]],
        ], $sent);
        $this->assertSame(['And the notes?'], array_map(
            static fn (array $request): string => $request['params']['message'],
            $this->requests(),
        ));
        $this->assertSame([['question_id' => 'q-9', 'run_id' => '124']], array_map(
            static fn (array $reason): array => array_intersect_key($reason, ['question_id' => true, 'run_id' => true]),
            $this->reasonsOf('acp.session.question_unsupported'),
        ));
        // The question with the client was the first one, which had no request to cancel: taking it back says
        // nothing, and raises nothing.
        $this->assertSame(['q-10', 'q-9'], array_column($this->reasonsOf('acp.session.question_withdrawn'), 'question_id'));
        $this->transport->close();
        await([$reader]);
    }

    public function testAnAnswerOfASubagentsQuestionThatCannotBeDeliveredEndsThePromptWithTheErrorOfIt(): void
    {
        $sessionId = $this->store->createSession('Look around');
        $session = $this->session($sessionId);
        $this->client->method('send')->willReturnCallback(static function (string $runId, UserCommand $command): void {
            if (UserCommandTypeEnum::AnswerHuman === $command->type) {
                throw new \RuntimeException('Controller stdin is closed.');
            }
        });
        $this->nothingReportedBeforeTheTurn();
        $this->subagentProgress($sessionId, 'waiting_human');
        // The question no ACP request can carry is answered at once, and that answer cannot be handed over.
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-9', 'prompt' => 'How many?', 'schema' => ['type' => 'integer']] + self::questionPayload());
        $reader = async($this->connection->run(...));
        $failed = null;
        $turn = async(static fn () => $session->prompt('Look around', new NullCancellation()))->catch(
            static function (\Throwable $e) use (&$failed): \Throwable {
                return $failed = $e;
            },
        );

        // The subagent would wait for its answer for good: the turn ends with the error of the answer, as it does
        // for a question of the session itself, and not as a failed read of the subagent.
        $this->observed->awaitState(
            static function () use (&$failed): bool {
                return null !== $failed;
            },
            'The prompt of the turn whose answer to the subagent could not be delivered was not answered.',
        );
        self::assertError($turn->await(), 'Controller stdin is closed.');
        $this->assertSame([], $this->reasonsOf('acp.session.subagent_poll_failed'));
        $this->assertSame(1, \count(array_filter(
            $this->logger->records,
            static fn (array $record): bool => 'acp.session.poll_failed' === ($record['context']['event_type'] ?? null),
        )));
        $this->transport->close();
        await([$reader]);
    }

    /**
     * Two subagents ask the same question, so their questions share an id. The first ends while its question is
     * with the client: that request is taken back, and the question of the second goes to the client at once,
     * under the same id. The request taken back is given up by its own fiber only then, and that must leave the
     * second request alone: the second subagent ends too, its question is taken back as well, and an answer the
     * client gives it anyway reaches nobody.
     */
    public function testARequestTakenBackLeavesTheOneThatTookItsPlace(): void
    {
        $sessionId = $this->store->createSession('Look around');
        $session = $this->session($sessionId);
        $sent = [];
        $this->client->method('send')->willReturnCallback(static function (string $runId, UserCommand $command) use (&$sent): void {
            if (UserCommandTypeEnum::AnswerHuman === $command->type) {
                $sent[] = [$runId, $command->payload];
            }
        });
        // The reader of the connection delivers what the scripted client answers.
        $reader = async($this->connection->run(...));
        $this->nothingReportedBeforeTheTurn();
        $this->subagentProgress($sessionId, 'waiting_human', '124', 'scout');
        $this->subagentProgress($sessionId, 'waiting_human', '125', 'scribe');
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, self::questionPayload());
        $this->subagentReports('125', RuntimeEventTypeEnum::HumanInputRequested, self::questionPayload());
        $turn = async(static fn (): StopReason => $session->prompt('Look around', new NullCancellation()));

        // One question is with the client at a time: the first subagent's.
        $this->observed->awaitState(
            fn (): bool => [1] === $this->transport->requests(),
            'The question of the first subagent was not asked to the client.',
        );
        $this->assertSame("Subagent scout asks\n\nContinue?", $this->requests()[0]['params']['message']);

        $this->endRead();
        $this->subagentProgress($sessionId, 'completed', '124', 'scout');
        $this->observed->awaitState(
            fn (): bool => [1, 2] === $this->transport->requests(),
            'The question of the second subagent was not asked once the first was taken back.',
        );
        $this->assertSame("Subagent scribe asks\n\nContinue?", $this->requests()[1]['params']['message']);
        // The request taken back is given up by its own fiber after the second one went out.
        $this->observed->awaitState(
            fn (): bool => 1 <= \count($this->reasonsOf('acp.session.question_abandoned')),
            'The request of the first subagent was not given up.',
        );

        $this->endRead();
        $this->subagentProgress($sessionId, 'completed', '125', 'scribe');
        $this->observed->awaitState(
            fn (): bool => 2 === \count($this->reasonsOf('acp.session.question_abandoned')),
            'The request of the second subagent was not taken back.',
        );
        $this->assertSame(['124', '125'], array_column($this->reasonsOf('acp.session.question_withdrawn'), 'run_id'));

        // The client answers the request that was taken back all the same.
        $this->transport->answerRequest(1, ['action' => 'accept', 'content' => ['answer' => true]]);

        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
        $this->assertSame(StopReason::EndTurn, $turn->await());
        $this->assertSame([], $sent, 'An answer was sent for a question that was taken back.');
        $this->transport->close();
        await([$reader]);
    }

    /**
     * A question id is the hash of what is asked, so one run can ask the same thing more than once: three calls
     * of a subagent wait for their approval here under one id. Each is a question of its own, asked to the
     * client in the order of the run, and each answer goes back. The refusal of another command of that run
     * decides nothing.
     */
    public function testQuestionsOfASubagentThatShareAnIdAreEachAskedToTheClient(): void
    {
        $sessionId = $this->store->createSession('Look around');
        $session = $this->session($sessionId);
        $sent = [];
        $this->client->method('send')->willReturnCallback(function (string $runId, UserCommand $command) use (&$sent, $sessionId): void {
            if (UserCommandTypeEnum::AnswerHuman !== $command->type) {
                return;
            }
            $sent[] = $command->payload['answer'];
            $this->subagentEndRead('124');
            if (2 === \count($sent)) {
                // The third call starts while the answer to the second is applied.
                $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, self::approvalOf('call-c', 'Push?'));
            }
            // The runtime takes the answer as that of the first request of the run that waits with that id.
            $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputAnswered, ['question_id' => 'q-1']);
            if (3 === \count($sent)) {
                $this->endRead();
                $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
            }
        });
        // The reader of the connection delivers what the scripted client answers.
        $reader = async($this->connection->run(...));
        $this->nothingReportedBeforeTheTurn();
        $this->subagentProgress($sessionId, 'waiting_human');
        // Two calls wait for their approval at once. A command of that run the controller refused, a cancel, is
        // not the session's and strands nothing.
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, self::approvalOf('call-a', 'Run the tests?'));
        $this->subagentReports('124', RuntimeEventTypeEnum::CommandRejected, [
            'commandId' => 'cmd_9',
            'commandType' => UserCommandTypeEnum::Cancel->value,
            'status' => 'rejected',
            'reason' => 'The run is not active.',
        ]);
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, self::approvalOf('call-b', 'Delete the build?'));
        $turn = async(static fn (): StopReason => $session->prompt('Look around', new NullCancellation()));

        // The first approval is with the client; the second waits behind it.
        $this->observed->awaitState(
            fn (): bool => [1] === $this->transport->requests(),
            'The first approval of the subagent was not asked to the client.',
        );
        $this->assertSame([['Subagent scout asks: Run the tests?', 'call-a']], self::approvalsAsked($this->requests()));

        $this->transport->answerRequest(0, ['outcome' => ['outcome' => 'selected', 'optionId' => '✅ Allow']]);
        $this->observed->awaitState(
            fn (): bool => [1, 2] === $this->transport->requests(),
            'The second approval of the subagent was not asked once the first was answered.',
        );
        $this->assertSame(
            [['Subagent scout asks: Run the tests?', 'call-a'], ['Subagent scout asks: Delete the build?', 'call-b']],
            self::approvalsAsked($this->requests()),
        );

        $this->transport->answerRequest(1, ['outcome' => ['outcome' => 'selected', 'optionId' => '❌ Deny']]);
        $this->observed->awaitState(
            fn (): bool => [1, 2, 3] === $this->transport->requests(),
            'The approval the subagent raised under the same id while its second one was answered was not asked.',
        );
        $this->assertSame(
            [
                ['Subagent scout asks: Run the tests?', 'call-a'],
                ['Subagent scout asks: Delete the build?', 'call-b'],
                ['Subagent scout asks: Push?', 'call-c'],
            ],
            self::approvalsAsked($this->requests()),
        );

        $this->transport->answerRequest(2, ['outcome' => ['outcome' => 'selected', 'optionId' => '✅ Allow']]);

        $this->assertSame(StopReason::EndTurn, $turn->await());
        // Each answer went to the run of the subagent under the id they share, in the order they were given.
        $this->assertSame(['✅ Allow', '❌ Deny', '✅ Allow'], $sent);
        $this->transport->close();
        await([$reader]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnAnswerToASubagentThatIsRefusedEndsThePromptWithTheReasonOfTheRefusal(bool $refusedByTheRuntime): void
    {
        $sessionId = $this->store->createSession('Look around');
        $session = $this->session($sessionId);
        $sent = [];
        $this->client->method('send')->willReturnCallback(static function (string $runId, UserCommand $command) use (&$sent): void {
            if (UserCommandTypeEnum::AnswerHuman === $command->type) {
                $sent[] = [$runId, $command->payload];
            }
        });
        $this->transport->answer = ['action' => 'accept', 'content' => ['answer' => true]];
        // The reader of the connection delivers what the scripted client answers.
        $reader = async($this->connection->run(...));
        $this->nothingReportedBeforeTheTurn();
        $this->subagentProgress($sessionId, 'waiting_human', '124', 'scout');
        $this->subagentProgress($sessionId, 'waiting_human', '125', 'scribe');
        $this->subagentReports('125', RuntimeEventTypeEnum::AssistantTextDelta, ['text' => 'Looking around.']);
        // A prompt of the subagent's run that the runtime refused is not the session's: it strands nothing here.
        $this->subagentReports('124', RuntimeEventTypeEnum::StatusUpdated, [
            'debug.raw_type' => RunEventTypeEnum::AgentCommandRejected->value,
            'debug.raw_payload' => ['kind' => 'follow_up', 'reason' => 'The run waits for a human.'],
        ]);
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-3'] + self::questionPayload());
        $failed = null;
        $turn = async(static fn (): StopReason => $session->prompt('Look around', new NullCancellation()))->catch(
            static function (\Throwable $e) use (&$failed): \Throwable {
                return $failed = $e;
            },
        );
        $this->observed->awaitState(
            static function () use (&$sent): bool {
                return [['124', ['question_id' => 'q-3', 'answer' => true]]] === $sent;
            },
            'The question of the subagent was not answered.',
        );

        // The answer went out, and the run of the subagent reports that it was refused: it keeps waiting for its
        // answer. The controller says so at its own protocol level; the runtime as a status update carrying
        // its rejection. Another subagent asks something in the same read.
        $this->subagentEndRead('124');
        if ($refusedByTheRuntime) {
            $reason = 'human_response rejected: question_id does not match the active pending request (expected "q-3").';
            $this->subagentReports('124', RuntimeEventTypeEnum::StatusUpdated, [
                'debug.raw_type' => RunEventTypeEnum::AgentCommandRejected->value,
                'debug.raw_payload' => ['kind' => CoreCommandKind::HumanResponse, 'reason' => $reason],
            ]);
        } else {
            $reason = 'The tool transport is unavailable.';
            $this->subagentReports('124', RuntimeEventTypeEnum::CommandRejected, [
                'commandId' => 'cmd_3',
                'commandType' => UserCommandTypeEnum::AnswerHuman->value,
                'status' => 'rejected',
                'reason' => $reason,
            ]);
        }
        $this->subagentEndRead('125');
        $this->subagentReports('125', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-7'] + self::questionPayload());

        // The subagent would wait for its answer for good: the turn ends with the reason of the refusal, and
        // nothing is asked to the client anymore.
        $this->observed->awaitState(
            static function () use (&$failed): bool {
                return null !== $failed;
            },
            'The prompt of the turn whose answer to the subagent was refused was not answered.',
        );
        self::assertError($turn->await(), $reason);
        // A prompt carries the error to the client: the failure is pushed to it as well as nothing.
        $this->assertSame([], array_values(array_filter(
            $this->transport->sessionUpdates(),
            static fn (array $sent): bool => 'call-sub' !== ($sent['update']['toolCallId'] ?? null),
        )), 'The failure of a prompted turn was pushed to the client too.');
        $this->assertSame([1], $this->transport->requests(), 'A question was asked to the client after the turn failed.');
        $this->assertSame([], $this->reasonsOf('acp.session.subagent_poll_failed'));
        $this->transport->close();
        await([$reader]);
    }

    /**
     * The process client keeps what another run reported, beyond its questions and answers, only while that run
     * is observed, and the refusal of an answer the runtime reports is such an event. So a subagent is observed
     * from the report that it waits, and left alone wherever the session forgets it: when its run reports it
     * ended, when the turn ends, and when the session closes. What else its run reports decides nothing.
     */
    public function testASubagentIsObservedWhileTheSessionWaitsForItsQuestionAndLeftAloneWhereverItIsForgotten(): void
    {
        $sessionId = $this->store->createSession('Look around');
        $session = $this->session($sessionId);
        $sent = [];
        $this->client->method('send')->willReturnCallback(static function (string $runId, UserCommand $command) use (&$sent): void {
            $sent[] = [$runId, $command];
        });
        $observing = [];
        $this->client->method('beginObservingChildRun')->willReturnCallback(static function (string $runId) use (&$observing): void {
            $observing[] = ['begin', $runId];
        });
        $this->client->method('endObservingChildRun')->willReturnCallback(static function (string $runId) use (&$observing): void {
            $observing[] = ['end', $runId];
        });
        // The reader of the connection delivers what the scripted client answers.
        $reader = async($this->connection->run(...));
        $this->nothingReportedBeforeTheTurn();
        $this->subagentProgress($sessionId, 'waiting_human', '124', 'scout');
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-4'] + self::questionPayload());
        $this->subagentProgress($sessionId, 'waiting_human', '125', 'mapper');
        $this->subagentReports('125', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-5'] + self::questionPayload());
        // The third asks nothing and reports what a run reports around a question, refused commands included:
        // none of it is the session's, and none of it reaches the client or ends the turn otherwise.
        $this->subagentProgress($sessionId, 'waiting_human', '126', 'planner');
        $this->subagentReports('126', RuntimeEventTypeEnum::AssistantTextDelta, ['text' => 'Looking around.']);
        $this->subagentReports('126', RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 2]);
        $this->subagentReports('126', RuntimeEventTypeEnum::StatusUpdated, [
            'debug.raw_type' => RunEventTypeEnum::AgentCommandRejected->value,
            'debug.raw_payload' => ['kind' => 'cancel', 'reason' => 'Rejected because the run is not active.'],
        ]);
        $this->subagentReports('126', RuntimeEventTypeEnum::CommandRejected, [
            'commandId' => 'cmd-1', 'commandType' => 'cancel', 'status' => 'rejected', 'reason' => 'The run is not active.',
        ]);
        $turn = async(static fn (): StopReason => $session->prompt('Look around', new NullCancellation()));

        // Each is observed once its run is reported waiting.
        $this->observed->awaitState(
            static function () use (&$observing): bool {
                return [['begin', '124'], ['begin', '125'], ['begin', '126']] === $observing;
            },
            'The subagents were not observed once their runs were reported waiting.',
        );
        // A subagent reported waiting again, as every progress snapshot reports it, is not observed again.
        $this->endRead();
        $this->subagentProgress($sessionId, 'waiting_human', '125', 'mapper');
        $readsTaken = $this->readsTaken;
        $this->observed->awaitState(
            fn (): bool => $readsTaken + 2 <= $this->readsTaken,
            'The second report of the subagent was not read.',
        );
        $this->assertSame([['begin', '124'], ['begin', '125'], ['begin', '126']], $observing, 'A subagent was observed again by a report that found it tracked already.');

        // The first subagent ends: it is left alone, with the question it asked.
        $this->endRead();
        $this->subagentProgress($sessionId, 'completed', '124', 'scout');
        $this->observed->awaitState(
            static function () use (&$observing): bool {
                return [['begin', '124'], ['begin', '125'], ['begin', '126'], ['end', '124']] === $observing;
            },
            'The subagent whose run was reported ended was not left alone.',
        );
        $this->assertSame(['q-4'], array_column($this->reasonsOf('acp.session.question_withdrawn'), 'question_id'));

        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
        $this->assertSame(StopReason::EndTurn, $turn->await());
        $this->assertSame(
            [['begin', '124'], ['begin', '125'], ['begin', '126'], ['end', '124'], ['end', '125'], ['end', '126']],
            $observing,
            'The subagents a turn ends with were not left alone.',
        );
        // The reports of the subagents' waiting are the session's own, on the call that started them: they are the
        // only updates the client was sent.
        $foreign = array_values(array_filter(
            $this->transport->sessionUpdates(),
            static fn (array $sent): bool => 'call-sub' !== ($sent['update']['toolCallId'] ?? null),
        ));
        $this->assertSame([], $foreign, 'What the runs of the subagents reported reached the client.');
        // Nothing was sent to a run besides the prompts.
        $this->assertEquals([[$sessionId, new UserCommand(UserCommandTypeEnum::FollowUp, text: 'Look around')]], $sent);

        // A later turn reports a subagent waiting again: it is observed again, and left alone when the session closes.
        $this->nothingReportedBeforeTheTurn();
        $this->subagentProgress($sessionId, 'waiting_human', '124', 'scout');
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-6'] + self::questionPayload());
        $second = async(static fn (): StopReason => $session->prompt('Look again', new NullCancellation()))->catch(
            static fn (\Throwable $e): \Throwable => $e,
        );
        $this->observed->awaitState(
            static function () use (&$observing): bool {
                return 7 === \count($observing) && ['begin', '124'] === $observing[6];
            },
            'The subagent was not observed again by the turn that reports it waiting.',
        );

        $session->shutdown();

        $this->assertSame([
            ['begin', '124'],
            ['begin', '125'],
            ['begin', '126'],
            ['end', '124'],
            ['end', '125'],
            ['end', '126'],
            ['begin', '124'],
            ['end', '124'],
        ], $observing, 'The subagent the session closed on was not left alone.');
        $this->assertEquals([
            [$sessionId, new UserCommand(UserCommandTypeEnum::FollowUp, text: 'Look around')],
            [$sessionId, new UserCommand(UserCommandTypeEnum::FollowUp, text: 'Look again')],
        ], $sent);
        $this->transport->close();
        await([$reader]);
    }

    public function testWhatASubagentReportedIsDroppedWhenItsTurnEndsAndTheDropFailsNoTurnWhenTheRunCannotBeRead(): void
    {
        $sessionId = $this->store->createSession('Look around');
        $session = $this->session($sessionId);
        // Nothing answers the question: it is still with the client when the run of the session ends.
        $this->transport->answer = null;
        // The reader of the connection delivers the answers the test gives.
        $reader = async($this->connection->run(...));
        $this->nothingReportedBeforeTheTurn();
        $this->subagentProgress($sessionId, 'waiting_human');
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-16'] + self::questionPayload());
        $turn = async(static fn (): StopReason => $session->prompt('Look around', new NullCancellation()));

        $this->observed->awaitState(
            fn (): bool => [1] === $this->transport->requests(),
            'The question of the subagent was not asked to the client.',
        );
        // The run cannot be read anymore when the turn ends, so what it reported cannot be dropped.
        $this->unreadableSubagents['124'] = 1;
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $this->assertSame(StopReason::EndTurn, $turn->await());
        // The failure is said with the run it concerns, and it fails no turn: nothing waits for that run.
        $failed = $this->reasonsOf('acp.session.subagent_poll_failed');
        $this->assertCount(1, $failed);
        $this->assertSame('124', $failed[0]['run_id'] ?? null);
        $this->assertFalse($session->isFailed());
        $this->transport->close();
        await([$reader]);
    }

    public function testTheReadOfTheSessionIsTakenWholeBeforeItIsHandledSoThatNoRunIsReadWhileItIsSuspended(): void
    {
        $sessionId = $this->store->createSession('Look around');
        // A client of this test's own, since a second stub on a mock method runs beside the first: it keeps the
        // read it hands the session, which tells whether that read is over once a subagent's run is read.
        $this->client = $this->createMock(AgentSessionClient::class);
        $readOfTheSession = null;
        $suspendedWhenTheSubagentWasRead = [];
        $this->client->method('events')->willReturnCallback(function (string $runId) use (&$readOfTheSession, &$suspendedWhenTheSubagentWasRead, $sessionId): iterable {
            if ($sessionId === $runId) {
                return $readOfTheSession = new \ArrayIterator(array_shift($this->reads) ?? []);
            }
            $suspendedWhenTheSubagentWasRead[] = null !== $readOfTheSession && $readOfTheSession->valid();

            return array_shift($this->subagentReads[$runId]) ?? [];
        });
        $session = $this->session($sessionId);
        $reader = async($this->connection->run(...));
        $this->nothingReportedBeforeTheTurn();
        $this->subagentProgress($sessionId, 'waiting_human', '124', 'scout');
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-17', 'prompt' => 'Delete the build?'] + self::questionPayload());
        $this->subagentProgress($sessionId, 'cancelled', '124', 'scout');
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'Look around'));
        $this->assertSame([], $this->requests(), 'A question of a subagent whose run ended was asked.');
        // The run of the subagent was read once, to drop what it reported, and the read of the session was over then.
        $this->assertSame([false], $suspendedWhenTheSubagentWasRead, 'The run of a subagent was read while the read of the session was suspended.');
        $this->transport->close();
        await([$reader]);
    }

    /** How a client gives what the run of a subagent reported. */
    public static function howAClientGivesWhatARunReported(): array
    {
        return [
            'kept until the run is read' => [false],
            'after the sequence the session names' => [true],
        ];
    }

    /**
     * One poll reports a subagent waiting and its run ended, so the session forgets the subagent before it read
     * the run. The question the subagent asked is with the client meanwhile, which keeps a question until the
     * run is read. The run is resumed under the same id and asks again: only that question is the client's. The
     * other would be asked first otherwise, and the runtime ignores its answer without a word, so the question
     * behind it would never be asked.
     */
    #[DataProvider('howAClientGivesWhatARunReported')]
    public function testTheQuestionOfASubagentWhoseRunEndedUnreadIsNotAskedWhenThatRunWaitsAgain(bool $afterSequence): void
    {
        $sessionId = $this->store->createSession('Look around');
        $session = $this->session($sessionId);
        if ($afterSequence) {
            $this->cursorReads['124'] = true;
        }
        $sent = [];
        $this->client->method('send')->willReturnCallback(function (string $runId, UserCommand $command) use (&$sent, $sessionId): void {
            $sent[] = [$runId, $command];
            if ('124' === $runId) {
                // The subagent took its answer: the run of the session ends.
                $this->subagentEndRead('124');
                $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputAnswered, ['question_id' => $command->payload['question_id']]);
                $this->endRead();
                $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
            }
        });
        $this->transport->answer = ['action' => 'accept', 'content' => ['answer' => true]];
        // The reader of the connection delivers what the scripted client answers.
        $reader = async($this->connection->run(...));
        $this->nothingReportedBeforeTheTurn();
        $this->subagentProgress($sessionId, 'waiting_human', '124', 'scout');
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-12', 'prompt' => 'Delete the build?'] + self::questionPayload());
        $this->subagentProgress($sessionId, 'cancelled', '124', 'scout');
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'Look around'));
        $this->assertSame([], $this->requests(), 'A question of a subagent whose run ended was asked.');

        // The run is resumed under the same id and asks again.
        $this->nothingReportedBeforeTheTurn();
        $this->subagentEndRead('124');
        $this->subagentProgress($sessionId, 'waiting_human', '124', 'scout');
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-13', 'prompt' => 'Run the tests?'] + self::questionPayload());

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'Look again'));
        $this->assertSame(["Subagent scout asks\n\nRun the tests?"], array_map(
            static fn (array $request): string => $request['params']['message'],
            $this->requests(),
        ), 'The question of the run that ended was asked, alone or before the one of the run resumed.');
        $this->assertEquals([
            ['124', new UserCommand(UserCommandTypeEnum::AnswerHuman, payload: ['question_id' => 'q-13', 'answer' => true])],
        ], array_values(array_filter($sent, static fn (array $entry): bool => '124' === $entry[0])));
        $this->transport->close();
        await([$reader]);
    }

    /**
     * A turn is cancelled while a question of a subagent is with the client, and another question of that
     * subagent reaches the client only after that. The turn forgets the subagent and drops what its run reported:
     * when the run waits again, only the question of that time is the client's.
     */
    #[DataProvider('howAClientGivesWhatARunReported')]
    public function testAQuestionOfASubagentThatReachedTheClientAfterItsTurnEndedIsNotAskedWhenThatRunWaitsAgain(bool $afterSequence): void
    {
        $sessionId = $this->store->createSession('Remove it');
        $session = $this->session($sessionId);
        if ($afterSequence) {
            $this->cursorReads['124'] = true;
        }
        $sent = [];
        $this->client->method('send')->willReturnCallback(function (string $runId, UserCommand $command) use (&$sent, $sessionId): void {
            $sent[] = [$runId, $command];
            if ('124' === $runId) {
                // The subagent took its answer: the run of the session ends.
                $this->subagentEndRead('124');
                $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputAnswered, ['question_id' => $command->payload['question_id']]);
                $this->endRead();
                $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
            }
        });
        $this->client->method('cancel')->willReturnCallback(function () use ($sessionId): void {
            $this->endRead();
            $this->report($sessionId, RuntimeEventTypeEnum::RunCancelled);
        });
        // Nothing answers the question of the first turn while the client still has it: the test answers the
        // one of the second turn itself.
        $this->transport->answer = null;
        // The reader of the connection delivers the answers the test gives.
        $reader = async($this->connection->run(...));
        $this->nothingReportedBeforeTheTurn();
        $this->subagentProgress($sessionId, 'waiting_human', '124', 'scout');
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-12', 'prompt' => 'Delete the build?'] + self::questionPayload());
        // Another question of the subagent, which reaches the client only after the turn was cancelled.
        $this->subagentEndRead('124');
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-14', 'prompt' => 'Clean up?'] + self::questionPayload());
        $turn = async(static fn (): StopReason => $session->prompt('Remove it', new NullCancellation()));

        $this->observed->awaitState(
            fn (): bool => [1] === $this->transport->requests(),
            'The question of the subagent was not asked to the client.',
        );

        $session->cancel();

        $this->assertSame(StopReason::Cancelled, $turn->await());
        $this->observed->awaitLogged('acp.session.question_abandoned');

        // The run waits again in a later turn: only the question of that time is the client's.
        $this->nothingReportedBeforeTheTurn();
        $this->subagentEndRead('124');
        $this->subagentProgress($sessionId, 'waiting_human', '124', 'scout');
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-13', 'prompt' => 'Run the tests?'] + self::questionPayload());
        $second = async(static fn (): StopReason => $session->prompt('Look again', new NullCancellation()));

        $this->observed->awaitState(
            fn (): bool => 2 <= \count($this->requests()),
            'The subagent was not asked anything once its run waited again.',
        );
        $this->assertSame("Subagent scout asks\n\nRun the tests?", $this->requests()[1]['params']['message'], 'A question of the cancelled turn was asked before the one of the run that waits now.');
        $this->transport->answerRequest(1, ['action' => 'accept', 'content' => ['answer' => true]]);
        $this->assertSame(StopReason::EndTurn, $second->await());
        $this->assertEquals([
            ['124', new UserCommand(UserCommandTypeEnum::AnswerHuman, payload: ['question_id' => 'q-13', 'answer' => true])],
        ], array_values(array_filter($sent, static fn (array $entry): bool => '124' === $entry[0])), 'An answer went to a question of the cancelled turn.');
        $this->transport->close();
        await([$reader]);
    }

    /** How a turn the agent starts by itself fails on the question of a subagent while nobody prompts. */
    public static function howATurnTheAgentStartsFailsOnAQuestionOfASubagent(): array
    {
        return [
            'the runtime refuses the answer' => ['refused', false, 'The answer was rejected.'],
            'the answer cannot be handed over' => ['not handed over', false, 'Controller stdin is closed.'],
            'the answer cannot be handed over once the run failed already' => ['not handed over', true, self::PROVIDER_ERROR],
        ];
    }

    /**
     * Nobody prompts while the agent continues by itself, so no prompt would carry an error to the client: a turn
     * that fails on the question of a subagent is told to the client as a failure of the run itself is, with the
     * reason as it was given. A run that failed already was told: its answer failing on the way changes nothing.
     */
    #[DataProvider('howATurnTheAgentStartsFailsOnAQuestionOfASubagent')]
    public function testAFailureOfATurnTheAgentStartsByItselfOnAQuestionOfASubagentIsToldToTheClient(string $how, bool $afterTheRunFailed, string $reason): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId, capabilities: new AcpClientCapabilities(formElicitation: true, notices: true));
        $stopped = false;
        $this->client->method('shutdown')->willReturnCallback(static function () use (&$stopped): void {
            $stopped = true;
        });
        $hands = 0;
        $answered = false;
        $this->client->method('send')->willReturnCallback(function (string $runId, UserCommand $command) use (&$hands, &$answered, $how, $afterTheRunFailed, $session, $sessionId): void {
            if ('124' !== $runId) {
                return;
            }
            $answered = true;
            if ('refused' === $how) {
                // The subagent's run reports in its next read that the runtime refused the answer it was given.
                $this->subagentEndRead('124');
                $this->subagentReports('124', RuntimeEventTypeEnum::StatusUpdated, [
                    'debug.raw_type' => RunEventTypeEnum::AgentCommandRejected->value,
                    'debug.raw_payload' => ['kind' => CoreCommandKind::HumanResponse, 'reason' => 'The answer was rejected.'],
                ]);

                return;
            }
            if ($afterTheRunFailed && 1 === ++$hands) {
                // The run of the session fails while the answer is on its way: the client is told of that.
                $this->endRead();
                $this->report($sessionId, RuntimeEventTypeEnum::RunFailed, ['error' => self::PROVIDER_ERROR, 'reason' => 'failed']);
                $session->drain();
            }
            throw new \RuntimeException('Controller stdin is closed.');
        });
        $this->transport->answer = ['action' => 'accept', 'content' => ['answer' => true]];
        // The reader of the connection delivers what the scripted client answers.
        $reader = async($this->connection->run(...));
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'First'));

        // The turn the agent starts by itself waits for a question of a subagent, and the client answers it.
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::ModelNotification, ['text' => self::COMPLETION]);
        $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 3]);
        $this->subagentProgress($sessionId, 'waiting_human', '124', 'scout');
        $this->subagentReports('124', RuntimeEventTypeEnum::HumanInputRequested, ['question_id' => 'q-15'] + self::questionPayload());
        $session->drain();
        $this->observed->awaitState(
            fn (): bool => 1 === \count($this->requests()),
            'The question of the subagent was not asked to the client.',
        );
        $this->observed->awaitState(
            static function () use (&$answered): bool {
                return $answered;
            },
            'The answer of the client was not handed over.',
        );

        $session->drain();
        // What the client was told, in order, and nothing said twice.
        $notices = function (): array {
            return array_map(
                static fn (array $sent): array => $sent['update'],
                array_values(array_filter(
                    $this->transport->sessionUpdates(),
                    static fn (array $sent): bool => 'notice' === ($sent['update']['sessionUpdate'] ?? null),
                )),
            );
        };
        $this->observed->awaitState(
            static function () use (&$stopped): bool {
                return $stopped;
            },
            'The runtime of the failed session kept running.',
        );

        $this->assertSame([
            ['sessionUpdate' => 'notice', 'severity' => 'info', 'title' => self::CONTINUATION_NOTICE, 'description' => self::COMPLETION],
            ['sessionUpdate' => 'notice', 'severity' => 'error', 'title' => self::FAILED_CONTINUATION_NOTICE, 'description' => $reason],
        ], $notices(), 'The client was not told of the failure, or was told of something else too.');
        // Failed as a prompted turn fails it: a prompt is answered with the original error.
        $this->assertTrue($session->isFailed());
        self::assertError($this->promptError($session, 'And now?'), $reason);
        $this->transport->close();
        await([$reader]);
    }

    /** How the controller ends a turn the agent started by itself, at its own protocol level. */
    public static function howAControllerEndsATurnNobodyPromptedFor(): array
    {
        return [
            'the controller that took over reports the session restored' => ['restored', self::RUNTIME_RESTARTED],
            'the controller refuses the answer the client gave' => ['refused', 'The tool transport is unavailable.'],
        ];
    }

    /**
     * The controller ends a turn the agent started by itself at its own protocol level: the one that took over
     * after a crash reports the session restored, or it refuses to dispatch the answer of the client. Nobody
     * prompts, so no prompt carries the error: the client is told as it is of any failure of such a turn.
     */
    #[DataProvider('howAControllerEndsATurnNobodyPromptedFor')]
    public function testATurnTheAgentStartsByItselfThatTheControllerEndsIsToldToTheClient(string $how, string $reason): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId, capabilities: new AcpClientCapabilities(formElicitation: true, notices: true));
        $stopped = false;
        $this->client->method('shutdown')->willReturnCallback(static function () use (&$stopped): void {
            $stopped = true;
        });
        $answered = false;
        $this->client->method('send')->willReturnCallback(function (string $runId, UserCommand $command) use (&$answered, $how, $sessionId): void {
            if ('refused' === $how && UserCommandTypeEnum::AnswerHuman === $command->type) {
                // The controller refuses to dispatch the answer of the client, and says so at its own level.
                $answered = true;
                $this->endRead();
                $this->report($sessionId, RuntimeEventTypeEnum::CommandRejected, [
                    'commandId' => 'cmd_3',
                    'commandType' => UserCommandTypeEnum::AnswerHuman->value,
                    'status' => 'rejected',
                    'reason' => 'The tool transport is unavailable.',
                ]);
            }
        });
        // The client answers the approval only where the controller refuses that answer.
        $this->transport->answer = 'refused' === $how ? ['outcome' => ['outcome' => 'selected', 'optionId' => '✅ Allow']] : null;
        // The reader of the connection delivers the answers the transport holds.
        $reader = async($this->connection->run(...));
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'First'));

        // The turn the agent starts by itself waits for an approval.
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::ModelNotification, ['text' => self::COMPLETION]);
        $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 3]);
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, HumanInputPayloads::approval());
        $session->drain();
        $this->observed->awaitState(
            fn (): bool => [1] === $this->transport->requests(),
            'The approval was not asked to the client.',
        );

        if ('restored' === $how) {
            // The client restarted a controller that crashed mid-turn, and the one that took over offers its view.
            $this->endRead();
            $this->report($sessionId, RuntimeEventTypeEnum::SessionRestoring, ['previous_command_id' => 'cmd_1', 'command_id' => 'cmd_2']);
            $this->report($sessionId, RuntimeEventTypeEnum::BootstrapAvailable, $this->descriptor($sessionId)->toArray());
            $this->report($sessionId, RuntimeEventTypeEnum::BootstrapEnd, $this->descriptor($sessionId)->toArray());
        } else {
            $this->observed->awaitState(
                static function () use (&$answered): bool {
                    return $answered;
                },
                'The answer of the client was not handed over.',
            );
        }

        $session->drain();
        $this->observed->awaitState(
            static fn (): bool => $session->isFailed(),
            'The turn the agent started by itself was not ended by what the controller reported.',
        );
        $notices = function (): array {
            return array_map(
                static fn (array $sent): array => $sent['update'],
                array_values(array_filter(
                    $this->transport->sessionUpdates(),
                    static fn (array $sent): bool => 'notice' === ($sent['update']['sessionUpdate'] ?? null),
                )),
            );
        };
        $this->assertSame([
            ['sessionUpdate' => 'notice', 'severity' => 'info', 'title' => self::CONTINUATION_NOTICE, 'description' => self::COMPLETION],
            ['sessionUpdate' => 'notice', 'severity' => 'error', 'title' => self::FAILED_CONTINUATION_NOTICE, 'description' => $reason],
        ], $notices(), 'The client was not told of the failure, or was told of something else too.');
        $this->observed->awaitState(
            static function () use (&$stopped): bool {
                return $stopped;
            },
            'The runtime of the failed session kept running.',
        );
        // Failed as a prompted turn fails it: a prompt is answered with the original error.
        $this->assertTrue($session->isFailed());
        self::assertError($this->promptError($session, 'And now?'), $reason);
        $this->transport->close();
        await([$reader]);
    }

    public function testAClientThatCannotShowNoticesGetsWhatOneSaysAsTheTextOfTheAgent(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $this->report(
            $sessionId,
            RuntimeEventTypeEnum::LlmRequestRetrying,
            ['reason' => 'HTTP 503 returned for "http://model.invalid/v1/chat/completions".'],
        );

        $session->drain();

        $this->assertSame(
            [[
                'sessionId' => $sessionId,
                'update' => [
                    'sessionUpdate' => 'agent_message_chunk',
                    'content' => ['type' => 'text', 'text' => "Retrying LLM request\nHTTP 503 returned for \"http://model.invalid/v1/chat/completions\"."],
                ],
            ]],
            $this->transport->sessionUpdates(),
        );
    }

    public function testAClientThatShowsNoticesGetsThemAsTheyAre(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId, capabilities: new AcpClientCapabilities(formElicitation: true, notices: true));
        $this->report($sessionId, RuntimeEventTypeEnum::LlmRequestRetrying, ['reason' => 'HTTP 503.']);

        $session->drain();

        $this->assertSame(
            [[
                'sessionId' => $sessionId,
                'update' => [
                    'sessionUpdate' => 'notice',
                    'severity' => 'warning',
                    'title' => 'Retrying LLM request',
                    'description' => 'HTTP 503.',
                ],
            ]],
            $this->transport->sessionUpdates(),
        );
    }

    public function testCancelReachesTheRuntimeWhileATurnRunsOnly(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $this->client->expects($this->once())->method('cancel')->with($sessionId);
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantTextDelta, ['text' => 'Working']);

        // Idle: there is no turn to cancel.
        $session->cancel();
        $turn = async(static fn () => $session->prompt('First', new NullCancellation()));
        $cancel = async($session->cancel(...));
        $settle = async(function () use ($sessionId): void {
            $this->report($sessionId, RuntimeEventTypeEnum::RunCancelled);
        });

        $this->assertSame(StopReason::Cancelled, await([$turn, $cancel, $settle])[0]);

        // After the turn: no turn to cancel, and the runtime is not asked again.
        $session->cancel();
    }

    public function testAnIsolatedSessionTakesOnePromptAndRefusesAnotherWhileItRunsAndAfterItEnded(): void
    {
        $sessionId = $this->store->createSession(draft: true, temporary: true);
        $session = $this->session($sessionId, draft: true, temporary: true, isolated: true);
        $this->client->expects($this->once())->method('start')->with(new StartRunRequest(
            prompt: 'Brief me.',
            runId: $sessionId,
            localPromptText: 'Brief me.',
        ))->willReturn(new RunHandle($sessionId));
        // Neither of the other prompts reaches the runtime, as a follow-up or otherwise.
        $this->client->expects($this->never())->method('send');
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantTextDelta, ['text' => 'Working']);

        // Fibers run in the order they were started: the first prompt took the session when the second comes.
        $turn = async(static fn () => $session->prompt('Brief me.', new NullCancellation()));
        $concurrent = async(fn (): JsonRpcException => $this->promptError($session, 'And this too.'));
        $settle = async(function () use ($sessionId): void {
            $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
        });
        [$stopReason, $whileRunning] = await([$turn, $concurrent, $settle]);
        $afterwards = $this->promptError($session, 'One more.');

        $this->assertSame(StopReason::EndTurn, $stopReason);
        $refusal = \sprintf('Session "%s" is isolated and takes one prompt, which it was given already.', $sessionId);
        foreach ([$whileRunning, $afterwards] as $error) {
            $this->assertSame(ErrorCode::InvalidParams, $error->error->code);
            $this->assertSame($refusal, $error->error->message);
        }
        // A refused prompt does not fail the session.
        $this->assertFalse($session->isFailed());
    }

    public function testTheCancelledTurnOfAnIsolatedSessionEndsCancelledAndTheSessionTakesNoOtherPrompt(): void
    {
        $sessionId = $this->store->createSession(draft: true, temporary: true);
        $session = $this->session($sessionId, draft: true, temporary: true, isolated: true);
        $this->client->expects($this->once())->method('start')->willReturn(new RunHandle($sessionId));
        $this->client->expects($this->once())->method('cancel')->with($sessionId);
        $this->client->expects($this->never())->method('send');
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantTextDelta, ['text' => 'Working']);

        $turn = async(static fn () => $session->prompt('Brief me.', new NullCancellation()));
        $cancel = async($session->cancel(...));
        $settle = async(function () use ($sessionId): void {
            $this->report($sessionId, RuntimeEventTypeEnum::RunCancelled);
        });

        $this->assertSame(StopReason::Cancelled, await([$turn, $cancel, $settle])[0]);
        $error = $this->promptError($session, 'Try again.');
        $this->assertSame(ErrorCode::InvalidParams, $error->error->code);
        $this->assertSame(\sprintf('Session "%s" is isolated and takes one prompt, which it was given already.', $sessionId), $error->error->message);
    }

    public function testAPromptThatComesWhileAnotherIsStillStartingIsRefusedAsOnARunningSession(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $this->client->expects($this->once())->method('send')->with(
            $sessionId,
            new UserCommand(UserCommandTypeEnum::FollowUp, text: 'First'),
        );
        // The start of a prompt reports what the runtime still holds and waits for the client to take it. This
        // client takes nothing until the test lets it, so the start stays in that write for as long as needed.
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantTextDelta, ['text' => 'Working']);
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
        $this->transport->holdWrites();

        $turn = async(static fn () => $session->prompt('First', new NullCancellation()));
        $refused = async(static function () use ($session): JsonRpcException {
            try {
                $session->prompt('Second', new NullCancellation());
            } catch (JsonRpcException $e) {
                return $e;
            }

            return self::fail('A session whose prompt is still starting took another prompt.');
        });
        $error = $refused->await()->error;

        // The first prompt was still in the write of its read when the second one was refused.
        $this->assertSame([
            ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => 'Working']]],
        ], $this->transport->sessionUpdates());
        $this->assertSame(ErrorCode::InvalidParams, $error->code);
        $this->assertSame(\sprintf('Session "%s" is running and cannot take a prompt now.', $sessionId), $error->message);

        // The session was not failed: the turn of the first prompt runs and is reported to its end.
        $this->transport->releaseWrites();
        $this->assertSame(StopReason::EndTurn, $turn->await());
    }

    public function testACancelThatComesWhileAPromptIsStillStartingReachesTheTurnOnceItRuns(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $commands = [];
        $this->client->method('send')->willReturnCallback(static function (string $runId, UserCommand $command) use (&$commands): void {
            $commands[] = $command->type->value;
        });
        $this->client->method('cancel')->willReturnCallback(static function () use (&$commands): void {
            $commands[] = 'cancel';
        });
        // The start of the prompt waits for the client to take what the runtime still holds.
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantTextDelta, ['text' => 'Working']);
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCancelled);
        $this->transport->holdWrites();

        $turn = async(static fn () => $session->prompt('First', new NullCancellation()));
        // The prompt is in the write of its read, its follow-up not sent yet, when the client cancels.
        $this->observed->awaitState(
            fn (): bool => 1 === \count($this->transport->sessionUpdates()),
            'The start of the prompt reported nothing that could hold it.',
        );
        $this->assertSame([], $commands);
        $session->cancel();
        $this->assertSame([], $commands);

        $this->transport->releaseWrites();
        // The cancel was not dropped: it reaches the runtime once the turn runs, after the follow-up that started it.
        $this->observed->awaitState(
            static function () use (&$commands): bool {
                return ['follow_up', 'cancel'] === $commands;
            },
            'The cancel that came while the prompt was starting did not reach the turn.',
        );
        $this->assertSame(StopReason::Cancelled, $turn->await());
    }

    public function testAPromptReadsTheRuntimeOnlyOnceTheReadInProgressEnded(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $calls = [];
        $this->client->method('acknowledgeBootstrap')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'acknowledged';
        });
        $this->client->method('send')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'sent';
        });
        // The read of the idle session reports a late text, which the client is slow to take, and then finds the
        // controller replaced. A prompt that comes meanwhile must not turn that into a restart of its own turn.
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantTextDelta, ['text' => 'Late']);
        $this->report($sessionId, RuntimeEventTypeEnum::SessionRestoring, ['previous_command_id' => 'cmd_1', 'command_id' => 'cmd_2']);
        $this->report($sessionId, RuntimeEventTypeEnum::BootstrapAvailable, $this->descriptor($sessionId)->toArray());
        $this->report($sessionId, RuntimeEventTypeEnum::BootstrapEnd, $this->descriptor($sessionId)->toArray());
        $this->report($sessionId, RuntimeEventTypeEnum::SessionReady, ['canonical_seq' => 12, 'end_offset' => 340]);
        $this->endRead();
        // Nothing is left for the read of the prompt itself once the one above ended: the end of its turn comes later.
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
        $this->transport->holdWrites();

        $reading = async($session->drain(...));
        $this->observed->awaitState(
            fn (): bool => 1 === \count($this->transport->sessionUpdates()),
            'The read of the idle session reported nothing that could hold it.',
        );
        $turn = async(static fn () => $session->prompt('First', new NullCancellation()));
        // The read is still in its write: nothing was acknowledged or sent for the prompt.
        $this->assertSame([], $calls);

        $this->transport->releaseWrites();
        // The read ended while the session was idle: the view is acknowledged, then the follow-up goes out.
        $this->observed->awaitState(
            static function () use (&$calls): bool {
                return ['acknowledged', 'sent'] === $calls;
            },
            'The prompt did not wait for the read in progress to end before its follow-up.',
        );

        $this->assertSame(StopReason::EndTurn, $turn->await());
        await([$reading]);
        $this->assertFalse($session->isFailed());
    }

    public function testACancelledPromptRequestCancelsTheTurnItStarted(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $this->client->expects($this->once())->method('cancel')->with($sessionId);
        $cancellation = new DeferredCancellation();

        $turn = async(static fn () => $session->prompt('First', $cancellation->getCancellation()))->catch(
            static fn (CancelledException $e): CancelledException => $e,
        );
        await([$turn, async($cancellation->cancel(...))]);

        $this->assertInstanceOf(CancelledException::class, $turn->await());
        // The turn itself was cancelled at the runtime, and stays running until the runtime reports its end.
        $this->assertSame(
            \sprintf('Session "%s" is running and cannot take a prompt now.', $sessionId),
            $this->promptError($session, 'Second')->error->message,
        );
    }

    public function testCloseCancelsTheTurnAndReturnsOnceTheRuntimeStopped(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $calls = [];
        $this->client->method('cancel')->willReturnCallback(function () use (&$calls, $sessionId, $session): void {
            $this->report($sessionId, RuntimeEventTypeEnum::RunCancelled);
            $calls[] = $this->configurationError($session)->error->code;
        });
        $this->client->method('shutdown')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'shutdown';
        });
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantTextDelta, ['text' => 'Working']);

        $turn = async(static fn () => $session->prompt('First', new NullCancellation()));
        $this->observed->awaitState(fn (): bool => 1 === \count($this->transport->sessionUpdates()), 'The turn does not run.');
        // Asked twice: both are answered once the runtime stopped, and it is stopped once.
        $close = async($session->close(...));
        $again = async($session->close(...));

        $this->assertSame(StopReason::Cancelled, await([$turn, $close, $again], new TimeoutCancellation(4))[0]);
        $this->assertSame([ErrorCode::InvalidParams, 'shutdown'], $calls);
        $this->assertNotNull($this->store->findSession($sessionId));
        $this->assertStringContainsString('is closed', $this->promptError($session, 'Second')->error->message);
    }

    public function testClosePutsAnEndToAPromptThatIsStillStarting(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $this->client->expects($this->never())->method('send');
        // The start of the prompt waits for the client to take what the runtime still holds.
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantTextDelta, ['text' => 'Working']);
        $this->transport->holdWrites();
        $turn = async(static fn () => $session->prompt('First', new NullCancellation()));
        $this->observed->awaitState(
            fn (): bool => 1 === \count($this->transport->sessionUpdates()),
            'The start of the prompt reported nothing that could hold it.',
        );

        $close = async($session->close(...));
        $release = async($this->transport->releaseWrites(...));

        $this->assertSame(StopReason::Cancelled, await([$turn, $close, $release], new TimeoutCancellation(4))[0]);
    }

    public function testCloseRemovesASessionThatWasNeverPrompted(): void
    {
        $draftId = $this->store->createSession(draft: true);

        $this->session($draftId, draft: true)->close();

        $this->assertNull($this->store->findSession($draftId));
    }

    public function testACallTheReplayShowsAsRunningIsNotAnnouncedAgainByAStreamThatComesLate(): void
    {
        $sessionId = $this->store->createSession('Read notes.txt');
        $session = $this->session($sessionId);
        $call = ['id' => 'call-1', 'name' => 'read', 'arguments' => ['path' => 'notes.txt'], 'order_index' => 0];
        PreparedEventStoreSeeder::appendMany(self::getContainer()->get(PreparedTransitionEventStoreInterface::class), [
            RunEvent::forAppend($sessionId, 1, 'agent_command_applied', ['kind' => 'follow_up', 'text' => 'Read notes.txt']),
            RunEvent::forAppend($sessionId, 1, 'turn_advanced', ['turn_no' => 1]),
            RunEvent::forAppend($sessionId, 1, 'llm_step_completed', ['step_id' => 'step-1', 'assistant_message' => ['role' => 'assistant', 'content' => [], 'tool_calls' => [$call]]]),
            RunEvent::forAppend($sessionId, 1, 'tool_execution_start', ['tool_call_id' => 'call-1', 'tool_name' => 'read', 'arguments' => ['path' => 'notes.txt']]),
        ]);
        $this->endRead();
        $this->nextSeq = 4;
        // The call is stored and runs, and the stream of the model, which comes from another worker, did not announce it yet.
        $this->report($sessionId, RuntimeEventTypeEnum::UserMessageSubmitted, ['text' => 'Read notes.txt']);
        $turn = async(static fn () => $session->prompt('Read notes.txt', new NullCancellation()));
        $this->observed->awaitState(fn (): bool => [] === $this->reads, 'The turn was not read.');

        $session->replay(new NullCancellation());
        $replayed = \count($this->transport->sessionUpdates());
        $last = $this->transport->sessionUpdates()[$replayed - 1]['update'];
        $this->assertSame(['tool_call', 'call-1', 'in_progress'], [$last['sessionUpdate'], $last['toolCallId'], $last['status']]);

        $this->reads = [[]];
        $this->report($sessionId, RuntimeEventTypeEnum::ToolCallStarted, ['tool_call_id' => 'call-1', 'tool_name' => 'read']);
        $this->report($sessionId, RuntimeEventTypeEnum::ToolCallArgumentsCompleted, ['tool_call_id' => 'call-1', 'tool_name' => 'read', 'arguments' => ['path' => 'notes.txt']]);
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
        await([$turn], new TimeoutCancellation(4));

        $this->assertCount($replayed, $this->transport->sessionUpdates());
    }

    public function testCloseWaitsForATurnWhosePromptRequestWasCancelled(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $calls = [];
        $this->client->method('shutdown')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'shutdown';
        });
        $cancellation = new DeferredCancellation();
        $turn = async(static fn () => $session->prompt('First', $cancellation->getCancellation()))->catch(static fn (CancelledException $e): CancelledException => $e);
        await([$turn, async($cancellation->cancel(...))]);

        $close = async($session->close(...));
        // The turn is still read after the close was asked for: the runtime was not stopped.
        $taken = $this->readsTaken;
        $this->observed->awaitState(fn (): bool => $this->readsTaken >= $taken + 2, 'The close did not wait for the turn.');
        $calls[] = 'ended';
        $this->reads = [[]];
        $this->report($sessionId, RuntimeEventTypeEnum::RunCancelled);
        await([$close], new TimeoutCancellation(4));

        $this->assertSame(['ended', 'shutdown'], $calls);
    }

    public function testACloseThatFailedIsTriedAgain(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $failures = [new \RuntimeException('The controller does not stop.')];
        $this->client->method('shutdown')->willReturnCallback(static function () use (&$failures): void {
            if (null !== $failure = array_shift($failures)) {
                throw $failure;
            }
        });

        try {
            $session->close();
            $this->fail('A close whose runtime did not stop was answered.');
        } catch (JsonRpcException $e) {
            self::assertError($e, 'The controller does not stop.');
        }
        $this->assertTrue($session->isFailed());

        $session->close();
    }

    public function testAPromptTheRuntimeTakesAfterAReplayIsToldOnceItIsTaken(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $this->endRead();
        $turn = async(static fn () => $session->prompt('Thank it', new NullCancellation()));
        $this->observed->awaitState(fn (): bool => [] === $this->reads, 'The turn was not read.');

        $session->replay(new NullCancellation());
        $this->assertSame([], $this->transport->sessionUpdates());

        $this->reads = [[]];
        $this->report($sessionId, RuntimeEventTypeEnum::UserMessageSubmitted, ['text' => 'Thank it']);
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
        await([$turn], new TimeoutCancellation(4));

        $this->assertSame(
            [['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'user_message_chunk', 'content' => ['type' => 'text', 'text' => 'Thank it']]]],
            $this->transport->sessionUpdates(),
        );
    }

    public function testTheFirstPromptIsReplayedBeforeTheRuntimeReportedAnythingAfterTheStart(): void
    {
        $sessionId = $this->store->createSession(draft: true);
        $session = $this->session($sessionId, draft: true);
        $this->client->method('start')->willReturn(new RunHandle($sessionId));
        PreparedEventStoreSeeder::append(
            self::getContainer()->get(PreparedTransitionEventStoreInterface::class),
            RunEvent::forAppend($sessionId, 0, 'run_started', ['payload' => ['messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Read notes.txt']]]]]]),
        );
        $turn = async(static fn () => $session->prompt('Read notes.txt', new NullCancellation()));
        $this->observed->awaitState(fn (): bool => [] === $this->reads, 'The turn was not read.');

        $session->replay(new NullCancellation());

        $this->assertSame(['Read notes.txt'], array_map(static fn (array $params): string => $params['update']['content']['text'], $this->transport->sessionUpdates()));
        $this->reads = [[]];
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
        await([$turn], new TimeoutCancellation(4));
    }

    public function testAReplayDuringATurnEndsWithWhatWasReportedAndTheTurnGoesOnAfterIt(): void
    {
        $sessionId = $this->store->createSession('Read notes.txt');
        $session = $this->session($sessionId);
        $this->client->expects($this->never())->method('attach');
        // The store holds two exchanges, of four events each; the session read the first and the question of the second.
        $this->recordExchanges($sessionId);
        $this->endRead();
        $this->nextSeq = 5;
        $this->report($sessionId, RuntimeEventTypeEnum::UserMessageSubmitted, ['text' => 'Thank it']);
        $turn = async(static fn () => $session->prompt('Thank it', new NullCancellation()));
        $this->observed->awaitState(fn (): bool => [] === $this->reads || [[]] === $this->reads, 'The turn was not read.');

        $this->transport->holdWrites();
        $replay = async(static fn () => $session->replay(new NullCancellation()));
        $this->observed->awaitState(fn (): bool => 1 === \count($this->transport->sessionUpdates()), 'Nothing was replayed.');
        // The answer arrives while the client takes the replay: the runtime is not read before the replay ended.
        $this->nextSeq = 7;
        $this->reads = [[]];
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantMessageCompleted, ['message_id' => 'step-2', 'text' => 'Thanked.']);
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
        $taken = $this->readsTaken;
        $session->drain();
        $this->assertSame($taken, $this->readsTaken);
        $this->transport->releaseWrites();

        await([$replay], new TimeoutCancellation(4));
        $this->assertSame(StopReason::EndTurn, await([$turn], new TimeoutCancellation(4))[0]);
        // The answer the store already held came once, live, after the replay.
        $this->assertSame(
            ['Read notes.txt', 'The note says hello.', 'Thank it', 'Thanked.'],
            array_map(static fn (array $params): string => $params['update']['content']['text'], $this->transport->sessionUpdates()),
        );

        // Idle again, the whole conversation is replayed.
        $this->transport->sent = [];
        $session->replay(new NullCancellation());
        $this->assertSame(
            ['Read notes.txt', 'The note says hello.', 'Thank it', 'Thanked.'],
            array_map(static fn (array $params): string => $params['update']['content']['text'], $this->transport->sessionUpdates()),
        );
    }

    public function testTheContextUseIsToldAfterEachModelAnswerThatReportsItAndBeforeThePromptEnds(): void
    {
        $sessionId = $this->store->createSession('Read notes.txt');
        $session = $this->session($sessionId);
        $turn = async(fn (): StopReason => $this->prompt($session, 'Thank it'));
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::UserMessageSubmitted, ['text' => 'Thank it']);
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantMessageCompleted, ['message_id' => 'step-1', 'text' => 'One.', 'usage' => ['input_tokens' => 1200, 'output_tokens' => 30]]);
        // Neither an answer without a count nor one of zero says how full the context is.
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantMessageCompleted, ['message_id' => 'step-2', 'text' => 'Two.']);
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantMessageCompleted, ['message_id' => 'step-3', 'text' => 'Three.', 'usage' => ['input_tokens' => 0]]);
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantMessageCompleted, ['message_id' => 'step-4', 'text' => 'Four.', 'usage' => ['input_tokens' => 1500]]);
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $this->assertSame(StopReason::EndTurn, await([$turn], new TimeoutCancellation(4))[0]);
        $this->assertSame(
            ['One.', ['sessionUpdate' => 'usage_update', 'used' => 1200, 'size' => 8192], 'Two.', 'Three.', 'Four.', ['sessionUpdate' => 'usage_update', 'used' => 1500, 'size' => 8192]],
            array_map(static fn (array $params): string|array => $params['update']['content']['text'] ?? $params['update'], $this->transport->sessionUpdates()),
        );
    }

    public function testAContextWindowThatCannotBeReadCostsTheTurnNothingButTheUpdate(): void
    {
        $sessionId = $this->store->createSession('Read notes.txt');
        $session = $this->session($sessionId);
        $turn = async(fn (): StopReason => $this->prompt($session, 'Thank it'));
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::UserMessageSubmitted, ['text' => 'Thank it']);
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantMessageCompleted, ['message_id' => 'step-1', 'text' => 'One.', 'usage' => ['input_tokens' => 1200]]);
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('ALTER TABLE hatfield_session RENAME TO hatfield_session_away');
        try {
            $this->assertSame(StopReason::EndTurn, await([$turn], new TimeoutCancellation(4))[0]);
        } finally {
            $database->executeStatement('ALTER TABLE hatfield_session_away RENAME TO hatfield_session');
        }

        $this->assertFalse($session->isFailed());
        $this->assertSame(['agent_message_chunk'], array_map(static fn (array $params): string => $params['update']['sessionUpdate'], $this->transport->sessionUpdates()));
        $this->assertContains('acp.session.context_window_unreadable', array_column(array_column($this->logger->records, 'context'), 'event_type'));
    }

    /** The numbers of the last answer end the replay, whether the session attaches or is open already. */
    public function testALoadEndsWithTheContextUseOfTheLastModelAnswer(): void
    {
        $sessionId = $this->store->createSession('Read notes.txt');
        $session = $this->session($sessionId);
        $this->client->method('attach')->willReturn(new RunHandle($sessionId));
        $this->recordExchanges($sessionId, [1 => ['input_tokens' => 1200], 2 => ['input_tokens' => 1500]]);
        $usage = ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'usage_update', 'used' => 1500, 'size' => 8192]];

        $load = async(static fn () => $session->load(new NullCancellation()));
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::SessionReady, ['canonical_seq' => 8, 'end_offset' => 340]);
        await([$load], new TimeoutCancellation(4));
        $updates = $this->transport->sessionUpdates();
        $this->assertCount(5, $updates);
        $this->assertSame($usage, $updates[4]);

        $this->transport->sent = [];
        $session->replay(new NullCancellation());
        $this->assertSame($updates, $this->transport->sessionUpdates());
    }

    public function testShutdownRemovesADraftAndStopsTheRuntimeOfASession(): void
    {
        $draftId = $this->store->createSession(draft: true);
        $sessionId = $this->store->createSession('First');
        $draft = $this->session($draftId, draft: true);
        $session = $this->session($sessionId);
        $this->client->expects($this->once())->method('shutdown');

        $draft->shutdown();
        $session->shutdown();

        $this->assertNull($this->store->findSession($draftId));
        $this->assertNotNull($this->store->findSession($sessionId));
        // Both were stopped by the test itself.
        $this->sessions = [];
    }

    public function testShutdownDeletesATemporarySessionOnceItsRuntimeStopped(): void
    {
        $sessionId = $this->store->createSession('First', temporary: true);
        $sessionDir = $this->store->resolveSessionsBasePath().'/'.$sessionId;
        $session = $this->session($sessionId, temporary: true);
        // Its controller wrote into the session directory: it is stopped while the directory is still there.
        $this->client->expects($this->once())->method('shutdown')->willReturnCallback(function () use ($sessionDir): void {
            $this->assertDirectoryExists($sessionDir);
        });

        $session->shutdown();

        $this->assertNull($this->store->findSession($sessionId));
        $this->assertDirectoryDoesNotExist($sessionDir);
        // Stopped by the test itself.
        $this->sessions = [];
    }

    public function testLoadAttachesReplaysTheHandshakeAndThenTheHistory(): void
    {
        $sessionId = $this->store->createSession('Read notes.txt');
        $session = $this->session($sessionId);
        $descriptor = new SessionBootstrapDescriptorDTO(
            runId: $sessionId,
            bootstrapId: str_repeat('a', 32),
            viewEpoch: 1,
            canonicalSeq: 12,
            endOffset: 340,
            selectedAnchor: 0,
            records: 3,
            bytes: 300,
            checksum: str_repeat('b', 64),
        );
        $this->client->expects($this->once())->method('attach')->with($sessionId)->willReturn(new RunHandle($sessionId));
        $this->client->expects($this->once())->method('acknowledgeBootstrap')->with($descriptor->toArray());
        $this->recordExchanges($sessionId);

        // The view the runtime offers is acknowledged before it reports the session attached.
        $this->report($sessionId, RuntimeEventTypeEnum::BootstrapAvailable, $descriptor->toArray());
        $this->report($sessionId, RuntimeEventTypeEnum::BootstrapFrame, ['frame' => 'opaque']);
        $this->report($sessionId, RuntimeEventTypeEnum::BootstrapEnd, $descriptor->toArray());
        $this->endRead();
        $load = async(static fn () => $session->load(new NullCancellation()));
        $this->report($sessionId, RuntimeEventTypeEnum::SessionReady, ['canonical_seq' => 12, 'end_offset' => 340]);
        $load->await();

        $this->assertSame(
            [
                ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'user_message_chunk', 'content' => ['type' => 'text', 'text' => 'Read notes.txt']]],
                ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => 'The note says hello.']]],
                ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'user_message_chunk', 'content' => ['type' => 'text', 'text' => 'Thank it']]],
                ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => 'Thanked.']]],
            ],
            $this->transport->sessionUpdates(),
        );
    }

    public function testARestartOfTheRuntimeDuringATurnEndsThePromptWithAnErrorEvenWhenNoEndEventFollows(): void
    {
        $sessionId = $this->store->createSession('Remove it');
        $session = $this->session($sessionId);
        $stopped = false;
        $this->client->method('shutdown')->willReturnCallback(static function () use (&$stopped): void {
            $stopped = true;
        });
        // The view a restarted controller offers is acknowledged whatever became of the session.
        $this->client->expects($this->once())->method('acknowledgeBootstrap')->with($this->descriptor($sessionId)->toArray());
        // A replay would report this history to the client.
        $this->recordExchanges($sessionId);
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, HumanInputPayloads::approval());
        $failed = null;
        $turn = async(static fn () => $session->prompt('Remove it', new NullCancellation()))->catch(
            static function (\Throwable $e) use (&$failed): \Throwable {
                return $failed = $e;
            },
        );
        $session->drain();
        $this->observed->awaitState(
            fn (): bool => [1] === $this->transport->requests(),
            'The question of the runtime was not asked to the client.',
        );

        // The client restarted a controller that crashed mid-turn and offers its view again. Nothing reports
        // how the turn ended: the controller that ran it is gone, and the one that took over waits for a command.
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::SessionRestoring, ['previous_command_id' => 'cmd_1', 'command_id' => 'cmd_2']);
        $this->report($sessionId, RuntimeEventTypeEnum::BootstrapAvailable, $this->descriptor($sessionId)->toArray());
        $this->report($sessionId, RuntimeEventTypeEnum::BootstrapEnd, $this->descriptor($sessionId)->toArray());
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::SessionReady, ['canonical_seq' => 12, 'end_offset' => 340]);

        $this->observed->awaitState(static function () use (&$failed): bool {
            return null !== $failed;
        }, 'The prompt of the turn the runtime lost was not answered.');
        self::assertError($turn->await(), self::RUNTIME_RESTARTED);

        // The question the client still had is taken back, the runtime is stopped, and the session keeps its error.
        $this->observed->awaitState(
            fn (): bool => [1] === array_values(array_map(
                static fn (array $message): mixed => $message['params']['requestId'],
                array_filter($this->transport->sent, static fn (array $message): bool => '$/cancel_request' === ($message['method'] ?? null)),
            )),
            'The question the client still had was not taken back.',
        );
        $this->observed->awaitState(static function () use (&$stopped): bool {
            return $stopped;
        }, 'The runtime of the failed session kept running.');
        self::assertError($this->promptError($session, 'Remove it again'), self::RUNTIME_RESTARTED);
        $this->assertStringNotContainsString('The note says hello.', json_encode($this->transport->sent, \JSON_THROW_ON_ERROR));
    }

    public function testAFollowUpTheControllerRefusesToEndsThePromptWithTheReasonOfTheController(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $failed = null;
        $turn = async(static fn () => $session->prompt('Then read it again', new NullCancellation()))->catch(
            static function (\Throwable $e) use (&$failed): \Throwable {
                return $failed = $e;
            },
        );

        // The controller refused to dispatch the follow-up the turn was started with. It says so at its own
        // protocol level, and nothing of the turn follows: no start, and no end.
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::CommandRejected, [
            'commandId' => 'cmd_2',
            'commandType' => UserCommandTypeEnum::FollowUp->value,
            'status' => 'rejected',
            'reason' => 'Run "1" is attached to another client.',
        ]);

        $this->observed->awaitState(static function () use (&$failed): bool {
            return null !== $failed;
        }, 'The prompt of the turn the controller refused was not answered.');
        self::assertError($turn->await(), 'Run "1" is attached to another client.');
        // The session keeps the reason: a prompt is answered with it, not sent to the controller again.
        self::assertError($this->promptError($session, 'Read it again'), 'Run "1" is attached to another client.');
    }

    public function testAnAnswerTheControllerRefusesToEndsThePromptWithTheReasonOfTheController(): void
    {
        $sessionId = $this->store->createSession('Remove both');
        $session = $this->session($sessionId);
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, HumanInputPayloads::approval());
        $failed = null;
        $turn = async(static fn () => $session->prompt('Remove both', new NullCancellation()))->catch(
            static function (\Throwable $e) use (&$failed): \Throwable {
                return $failed = $e;
            },
        );

        $this->observed->awaitState(
            fn (): bool => [1] === $this->transport->requests(),
            'The question of the runtime was not asked to the client.',
        );
        $this->transport->answerRequest(0, ['outcome' => ['outcome' => 'selected', 'optionId' => '✅ Allow']]);

        // The client answered, but the controller refused to dispatch the answer: the turn would wait for it
        // for good.
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::CommandRejected, [
            'commandId' => 'cmd_3',
            'commandType' => UserCommandTypeEnum::AnswerHuman->value,
            'status' => 'rejected',
            'reason' => 'The tool transport is unavailable.',
        ]);
        $session->drain();

        $this->observed->awaitState(static function () use (&$failed): bool {
            return null !== $failed;
        }, 'The prompt of the turn whose answer the controller refused was not answered.');
        self::assertError($turn->await(), 'The tool transport is unavailable.');
    }

    public function testAnAnswerThatCannotBeDeliveredEndsThePromptWithTheErrorOfIt(): void
    {
        $sessionId = $this->store->createSession('Remove it');
        $session = $this->session($sessionId);
        $this->client->method('send')->willReturnCallback(static function (string $runId, UserCommand $command): void {
            if (UserCommandTypeEnum::AnswerHuman === $command->type) {
                throw new \RuntimeException('Controller stdin is closed.');
            }
        });
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, HumanInputPayloads::approval());
        $reader = async($this->connection->run(...));
        $failed = null;
        $turn = async(static fn () => $session->prompt('Remove it', new NullCancellation()))->catch(
            static function (\Throwable $e) use (&$failed): \Throwable {
                return $failed = $e;
            },
        );

        $this->observed->awaitState(
            fn (): bool => [1] === $this->transport->requests(),
            'The question of the runtime was not asked to the client.',
        );
        $this->transport->answerRequest(0, ['outcome' => ['outcome' => 'selected', 'optionId' => '✅ Allow']]);

        // The client answered, but the answer could not be handed to the runtime: the run would wait for it for
        // good, so the turn ends with the error of the answer.
        $this->observed->awaitState(static function () use (&$failed): bool {
            return null !== $failed;
        }, 'The prompt of the turn whose answer could not be delivered was not answered.');
        self::assertError($turn->await(), 'Controller stdin is closed.');
        $this->observed->assertLogged('acp.session.question_failed');
        $this->transport->close();
        await([$reader]);
    }

    public function testACancelTheControllerRefusesLeavesTheTurnRunning(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        // A turn goes on after a refused cancel: it ends as the runtime reports it, and nothing is told the client.
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::CommandRejected, [
            'commandId' => 'cmd_2',
            'commandType' => UserCommandTypeEnum::Cancel->value,
            'status' => 'rejected',
            'reason' => 'The run is not active.',
        ]);
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'Then read it again'));
        $this->assertSame([], $this->transport->sessionUpdates());
        $this->assertFalse($session->isFailed());
        // Said in the log, as the controller said it.
        $this->assertSame([['command_type' => 'cancel', 'reason' => 'The run is not active.']], $this->reasonsOf('acp.session.command_rejected'));
    }

    public function testAControllerThatCrashedBetweenTurnsIsReplacedBeforeTheNextTurnRunsOnItsSuccessor(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $calls = [];
        $this->client->method('acknowledgeBootstrap')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'acknowledged';
        });
        $this->client->method('send')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'sent';
        });
        // The controller crashed after the last turn. The client replaces it before the follow-up goes out, and
        // the one that took over offers the view of the session again.
        $this->report($sessionId, RuntimeEventTypeEnum::SessionRestoring, ['previous_command_id' => 'cmd_1', 'command_id' => 'cmd_2']);
        $this->report($sessionId, RuntimeEventTypeEnum::BootstrapAvailable, $this->descriptor($sessionId)->toArray());
        $this->report($sessionId, RuntimeEventTypeEnum::BootstrapEnd, $this->descriptor($sessionId)->toArray());
        $this->report($sessionId, RuntimeEventTypeEnum::SessionReady, ['canonical_seq' => 12, 'end_offset' => 340]);
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        // The turn runs on the successor, once the view it offered was acknowledged, and is reported to its end.
        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'Then read it again'));
        $this->assertSame(['acknowledged', 'sent'], $calls);
        $this->assertFalse($session->isFailed());
    }

    public function testAViewTheRuntimeOffersAgainWhileTheSessionIsIdleIsAcknowledgedAndNothingIsReplayed(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $this->client->expects($this->once())->method('acknowledgeBootstrap')->with($this->descriptor($sessionId)->toArray());
        // A replay would report this history to the client.
        $this->recordExchanges($sessionId);

        // Between two turns nothing is lost: the view is acknowledged as the handshake demands, and no history
        // is replayed to a client that was already told everything the session reported.
        $this->report($sessionId, RuntimeEventTypeEnum::SessionRestoring, ['previous_command_id' => 'cmd_1', 'command_id' => 'cmd_2']);
        $this->report($sessionId, RuntimeEventTypeEnum::BootstrapAvailable, $this->descriptor($sessionId)->toArray());
        $this->report($sessionId, RuntimeEventTypeEnum::BootstrapEnd, $this->descriptor($sessionId)->toArray());
        $this->report($sessionId, RuntimeEventTypeEnum::SessionReady, ['canonical_seq' => 12, 'end_offset' => 340]);

        $session->drain();

        $this->assertSame([], $this->transport->sent);
        $this->assertFalse($session->isFailed());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testABackgroundWorkThatEndsWhileTheSessionIsIdleIsAnnouncedOnceAndItsTurnIsReported(bool $notices): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId, capabilities: new AcpClientCapabilities(formElicitation: true, notices: $notices));
        $this->client->expects($this->exactly(2))->method('send');
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'First'));

        // Background work ends while nobody prompts. The runtime says why the run continues, starts a turn by
        // itself, and reports it like any other: the client is told what started it. A run that calls a tool
        // starts a turn per step, and the client is told once for the whole of it.
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::ModelNotification, ['text' => self::COMPLETION]);
        $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 3]);
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantTextStarted, ['text' => 'Running the tests.']);
        $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 4]);
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantTextStarted, ['text' => 'The tests pass.']);
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $session->drain();

        $this->assertSame([
            $notices
                ? ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'notice', 'severity' => 'info', 'title' => self::CONTINUATION_NOTICE, 'description' => self::COMPLETION]]
                : ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => self::CONTINUATION_NOTICE."\n".self::COMPLETION]]],
            ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => 'Running the tests.']]],
            ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => 'The tests pass.']]],
        ], $this->transport->sessionUpdates());
        $this->assertFalse($session->isFailed());

        // That turn ended, so the session is idle again: a prompt is answered by a turn of its own, which
        // nothing announces.
        $this->endRead();
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'And now?'));
        $this->assertCount(3, $this->transport->sessionUpdates());
    }

    /** The four orders of a prompt sent during a continuation, as the runtime reports them to the session. */
    public static function ordersOfAContinuationAndOfThePromptSentDuringIt(): array
    {
        return [
            'started before the prompt, message taken in the same run' => [false, false],
            'started before the prompt, message taken after the run ended' => [true, false],
            'started after the prompt was sent, message taken in the same run' => [false, true],
            'started after the prompt was sent, message taken after the run ended' => [true, true],
        ];
    }

    #[DataProvider('ordersOfAContinuationAndOfThePromptSentDuringIt')]
    public function testAPromptSentWhileTheAgentContinuesByItselfIsAnsweredWhenTheTurnThatTookItsMessageEnds(
        bool $takenAfterTheRunEnded,
        bool $startsAfterThePromptWasSent,
    ): void {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $sent = [];
        $this->client->method('send')->willReturnCallback(static function (string $runId, UserCommand $command) use (&$sent): void {
            $sent[] = $command->text;
        });
        // No turn is left once that prompt ended: a cancel reaches no runtime.
        $this->client->expects($this->never())->method('cancel');

        // Background work ends during the prompted turn: nothing is announced, and the prompt ends as before.
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::UserMessageSubmitted, [
            'message_id' => 'user_1_1_first',
            'text' => 'First',
            'idempotency_key' => 'first',
        ]);
        $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 1]);
        $this->report($sessionId, RuntimeEventTypeEnum::ModelNotification, ['text' => self::COMPLETION]);
        $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 2]);
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'First'));

        // Background work ends with no prompt pending: the agent continues by itself.
        $this->endRead();
        if (!$startsAfterThePromptWasSent) {
            $this->report($sessionId, RuntimeEventTypeEnum::ModelNotification, ['text' => self::COMPLETION]);
            $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 3]);
            $session->drain();
        }

        // A prompt comes meanwhile, or lands in the instant before the work ends: a follow-up, which the runtime
        // keeps for the next boundary of the turn.
        $this->endRead();
        $held = async(static fn (): StopReason => $session->prompt('/review', new TimeoutCancellation(5)));
        $this->observed->awaitState(
            static function () use (&$sent): bool {
                return ['First', '/review'] === $sent;
            },
            'The prompt sent meanwhile did not reach the runtime.',
        );

        // The continuation reports its turn, or starts it now, after the prompt was sent, which announces nothing.
        // The runtime takes the message at its next boundary, and the turn of the prompt follows in the same run,
        // or the run ends first and that turn follows after it. It reports the text a prompt template expanded to,
        // not the one the prompt named.
        $this->endRead();
        if ($startsAfterThePromptWasSent) {
            $this->report($sessionId, RuntimeEventTypeEnum::ModelNotification, ['text' => self::COMPLETION]);
            $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 3]);
        }
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantTextStarted, ['text' => 'The tests pass.']);
        if ($takenAfterTheRunEnded) {
            $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
            $this->endRead();
        }
        $this->report($sessionId, RuntimeEventTypeEnum::UserMessageSubmitted, [
            'message_id' => 'user_1_9_a',
            'text' => 'Review the changes of today.',
            'idempotency_key' => 'a',
        ]);
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 4]);
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantTextStarted, ['text' => 'They pass.']);

        // By the time the turn of the prompt reports its text, the run of the continuation has ended.
        $this->observed->awaitState(
            fn (): bool => [] !== array_filter(
                $this->transport->sessionUpdates(),
                static fn (array $sent): bool => 'They pass.' === ($sent['update']['content']['text'] ?? null),
            ),
            'The turn of the prompt was not reported.',
        );
        if ($takenAfterTheRunEnded) {
            // Still pending: that end did not end the prompt, whose message was not taken when the run ended.
            $this->assertFalse(
                $held->isComplete(),
                'The run.completed of the continuation ended the prompt with end_turn before its message was taken.',
            );
        }

        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
        $this->assertSame(StopReason::EndTurn, $held->await());
        $this->assertFalse($session->isFailed());
        $announced = $startsAfterThePromptWasSent ? [] : [[
            'sessionId' => $sessionId,
            'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => self::CONTINUATION_NOTICE."\n".self::COMPLETION]],
        ]];
        $this->assertSame([...$announced, ...[
            ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => 'The tests pass.']]],
            ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => 'They pass.']]],
        ]], $this->transport->sessionUpdates());

        // Nothing runs any more.
        $session->cancel();
    }

    public function testATurnTheAgentStartsInTheReadThatEndedThePromptIsAContinuationLikeAnyOther(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $sent = [];
        $this->client->method('send')->willReturnCallback(static function (string $runId, UserCommand $command) use (&$sent): void {
            $sent[] = $command->text;
        });
        // One cancel reaches that turn, sent while no prompt is pending.
        $this->client->expects($this->exactly(1))->method('cancel')->with($sessionId);
        $announced = ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => self::CONTINUATION_NOTICE."\n".self::COMPLETION]]];

        // One read holds the end of the prompt and, right after it, why the agent continues and the turn it
        // starts. The whole read is handled before the prompt is answered where it resumes: that turn must not
        // be taken for the prompt's.
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::UserMessageSubmitted, [
            'message_id' => 'user_1_1_first',
            'text' => 'First',
            'idempotency_key' => 'first',
        ]);
        $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 1]);
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
        $this->report($sessionId, RuntimeEventTypeEnum::ModelNotification, ['text' => self::COMPLETION]);
        $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 3]);

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'First'));
        $this->observed->awaitState(
            fn (): bool => 1 === \count($this->transport->sessionUpdates()),
            'The turn the agent started with the end of the prompt was not announced.',
        );
        $this->assertSame([$announced], $this->transport->sessionUpdates());

        // A prompt sent meanwhile is answered by the turn that takes its message, not by the end of that turn.
        $this->endRead();
        $held = async(static fn (): StopReason => $session->prompt('And now?', new TimeoutCancellation(5)));
        $this->observed->awaitState(
            static function () use (&$sent): bool {
                return ['First', 'And now?'] === $sent;
            },
            'The prompt sent meanwhile did not reach the runtime.',
        );
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
        // The session reads it with its poll, and the prompt is answered where it resumes only once the loop ran.
        $this->observed->awaitState(
            fn (): bool => [] === $this->reads,
            'The end of the continuation was not read.',
        );
        $this->assertFalse(
            $held->isComplete(),
            'The run.completed of the continuation ended the prompt with end_turn before its message was taken.',
        );

        // That prompt ends, and the agent continues again in the same read.
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::UserMessageSubmitted, [
            'message_id' => 'user_1_9_b',
            'text' => 'And now?',
            'idempotency_key' => 'b',
        ]);
        $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 4]);
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
        $this->report($sessionId, RuntimeEventTypeEnum::ModelNotification, ['text' => self::COMPLETION]);
        $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 6]);

        $this->assertSame(StopReason::EndTurn, $held->await());
        $this->observed->awaitState(
            fn (): bool => 2 === \count($this->transport->sessionUpdates()),
            'The turn the agent started with the end of the second prompt was not announced.',
        );
        $this->assertSame([$announced, $announced], $this->transport->sessionUpdates());

        // A cancel reaches that turn, with no prompt pending, as it reaches a prompted one.
        $session->cancel();

        $this->assertFalse($session->isFailed());
    }

    public function testAFailureWhileTheAgentContinuesByItselfIsToldToTheClientAndFailsTheSession(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId, capabilities: new AcpClientCapabilities(formElicitation: true, notices: true));
        $stopped = false;
        $this->client->method('shutdown')->willReturnCallback(static function () use (&$stopped): void {
            $stopped = true;
        });
        // Nothing runs once the session failed: a cancel reaches no runtime.
        $this->client->expects($this->never())->method('cancel');
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'First'));

        // The turn the agent started by itself fails while nobody prompts: no prompt would carry the error to
        // the client, so the client is told, and the session then fails as it does when a prompted turn fails.
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::ModelNotification, ['text' => self::COMPLETION]);
        $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 3]);
        $this->report($sessionId, RuntimeEventTypeEnum::RunFailed, ['error' => self::PROVIDER_ERROR, 'reason' => 'failed']);

        $session->drain();

        $this->assertSame([
            ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'notice', 'severity' => 'info', 'title' => self::CONTINUATION_NOTICE, 'description' => self::COMPLETION]],
            ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'notice', 'severity' => 'error', 'title' => self::FAILED_CONTINUATION_NOTICE, 'description' => self::PROVIDER_ERROR]],
        ], $this->transport->sessionUpdates());
        // Failed as a prompted turn fails it: a prompt is answered with the original error, and a load replaces
        // the session, as it does any failed one.
        $this->assertTrue($session->isFailed());
        self::assertError($this->promptError($session, 'And now?'), self::PROVIDER_ERROR);
        $this->observed->awaitState(
            static function () use (&$stopped): bool {
                return $stopped;
            },
            'The runtime of the failed session kept running.',
        );
        $session->cancel();
    }

    /** Where the continuation of a cancelled prompt started: before the prompt, or in the instant after it. */
    public static function whereAContinuationStarts(): array
    {
        return [
            'before the prompt was sent' => [false],
            'after the prompt was sent' => [true],
        ];
    }

    #[DataProvider('whereAContinuationStarts')]
    public function testCancelCancelsTheTurnTheAgentContinuesByItselfAndAHeldPromptEndsCancelled(bool $startsAfterThePromptWasSent): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $sent = [];
        $this->client->method('send')->willReturnCallback(static function (string $runId, UserCommand $command) use (&$sent): void {
            $sent[] = $command->text;
        });
        // One cancel for each continuation: after a turn ended there is nothing left to cancel.
        $this->client->expects($this->exactly(2))->method('cancel')->with($sessionId);
        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'First'));

        // The agent continues by itself: a cancel reaches that turn as it reaches a prompted one.
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::ModelNotification, ['text' => self::COMPLETION]);
        $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 3]);
        $session->drain();

        $session->cancel();

        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCancelled);
        $session->drain();

        $session->cancel();

        // A prompt sent during the next continuation is cancelled while its message is still queued. The runtime
        // refuses that message because it took the cancel, then cancels the run: the prompt ends cancelled, not
        // failed.
        $this->endRead();
        if (!$startsAfterThePromptWasSent) {
            $this->report($sessionId, RuntimeEventTypeEnum::ModelNotification, ['text' => self::COMPLETION]);
            $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 5]);
            $session->drain();
        }

        $this->endRead();
        $held = async(static fn (): StopReason => $session->prompt('And now?', new TimeoutCancellation(5)));
        $this->observed->awaitState(
            static function () use (&$sent): bool {
                return ['First', 'And now?'] === $sent;
            },
            'The prompt sent meanwhile did not reach the runtime.',
        );

        $session->cancel();

        // The continuation reports its turn, or starts it now, after the prompt was sent.
        $this->endRead();
        if ($startsAfterThePromptWasSent) {
            $this->report($sessionId, RuntimeEventTypeEnum::ModelNotification, ['text' => self::COMPLETION]);
            $this->report($sessionId, RuntimeEventTypeEnum::TurnStarted, ['turn_no' => 5]);
        }
        $this->report($sessionId, RuntimeEventTypeEnum::StatusUpdated, [
            'debug.raw_type' => RunEventTypeEnum::AgentCommandRejected->value,
            'debug.raw_payload' => ['kind' => 'follow_up', 'reason' => 'Rejected because cancel command was accepted.'],
        ]);
        $this->report($sessionId, RuntimeEventTypeEnum::RunCancelled);

        $this->assertSame(StopReason::Cancelled, $held->await());
        $this->assertFalse($session->isFailed());
        // The refusal is said in the log, as the runtime said it, and fails nothing.
        $this->assertSame(
            [['reason' => 'Rejected because cancel command was accepted.']],
            $this->reasonsOf('acp.session.prompt_refused_by_cancel'),
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testInvalidHistoryMetadataBecomesAProtocolError(bool $open): void
    {
        $sources = $this->createStub(RunHistorySourceProviderInterface::class);
        $sources->method('historySource')->willThrowException(new \InvalidArgumentException('Invalid prompt turn.'));
        $this->transcripts = SessionProviderTestFactory::transcripts($sources);
        $sessionId = $this->store->createSession('Read notes.txt');
        $session = $this->session($sessionId);
        try {
            if ($open) {
                $session->replay(new NullCancellation());
            } else {
                $this->client->method('attach')->willReturn(new RunHandle($sessionId));
                $this->report($sessionId, RuntimeEventTypeEnum::SessionReady, ['canonical_seq' => 12, 'end_offset' => 340]);
                $session->load(new NullCancellation());
            }
            $this->fail('Invalid history was accepted.');
        } catch (JsonRpcException $e) {
            self::assertError($e, 'Invalid prompt turn.');
        }
    }

    public function testAHistoryThatCannotBeReadFailsTheLoadWithTheOriginalError(): void
    {
        $sources = $this->createStub(RunHistorySourceProviderInterface::class);
        $sources->method('historySource')->willThrowException(new \RuntimeException('History unreadable.'));
        $this->transcripts = SessionProviderTestFactory::transcripts($sources);
        $sessionId = $this->store->createSession('Read notes.txt');
        $session = $this->session($sessionId);
        $this->client->method('attach')->willReturn(new RunHandle($sessionId));
        $this->report($sessionId, RuntimeEventTypeEnum::SessionReady, ['canonical_seq' => 12, 'end_offset' => 340]);

        try {
            $session->load(new NullCancellation());
            $this->fail('A load that could not read the history was answered.');
        } catch (JsonRpcException $e) {
            self::assertError($e, 'History unreadable.');
        }
        // The session keeps the error: a prompt is answered with it, not sent to the runtime.
        self::assertError($this->promptError($session, 'Read it again'), 'History unreadable.');
    }

    public function testAnErrorTheRuntimeReportsAboutTheSessionWhileItAttachesFailsTheLoadWithItsOriginalText(): void
    {
        $sessionId = $this->store->createSession('Read notes.txt');
        $session = $this->session($sessionId);
        $this->client->method('attach')->willReturn(new RunHandle($sessionId));
        $failed = null;
        // The view the load waits for never comes: the runtime said why, about this session, and went on
        // waiting for a command.
        $this->report($sessionId, RuntimeEventTypeEnum::ProtocolError, ['error' => 'Session bootstrap timed out before attachment completed.']);

        $load = async(static fn () => $session->load(new NullCancellation()))->catch(
            static function (\Throwable $e) use (&$failed): \Throwable {
                return $failed = $e;
            },
        );

        $this->observed->awaitState(static function () use (&$failed): bool {
            return null !== $failed;
        }, 'The load was not failed by the error the runtime reported.');
        self::assertError($load->await(), 'Session bootstrap timed out before attachment completed.');
        // The session keeps the error, and is failed: loading the stored session again replaces it.
        self::assertError($this->promptError($session, 'Read it again'), 'Session bootstrap timed out before attachment completed.');
        $this->assertTrue($session->isFailed());
    }

    public function testAnAttachTheRuntimeRefusesFailsTheLoadWithTheReasonOfTheRuntime(): void
    {
        $sessionId = $this->store->createSession('Read notes.txt');
        $session = $this->session($sessionId);
        $this->client->method('attach')->willReturn(new RunHandle($sessionId));
        $failed = null;
        $this->report($sessionId, RuntimeEventTypeEnum::CommandRejected, [
            'commandId' => 'cmd_1',
            'commandType' => 'resume',
            'status' => 'rejected',
            'reason' => 'The session is attached to another client.',
        ]);

        $load = async(static fn () => $session->load(new NullCancellation()))->catch(
            static function (\Throwable $e) use (&$failed): \Throwable {
                return $failed = $e;
            },
        );

        $this->observed->awaitState(static function () use (&$failed): bool {
            return null !== $failed;
        }, 'The load was not failed by the refused attach.');
        self::assertError($load->await(), 'The session is attached to another client.');
    }

    public function testAnErrorTheRuntimeReportsAboutAnotherRunWhileTheSessionAttachesIsNotItsFailure(): void
    {
        $sessionId = $this->store->createSession('Read notes.txt');
        $session = $this->session($sessionId);
        $this->client->method('attach')->willReturn(new RunHandle($sessionId));
        $this->report($sessionId, RuntimeEventTypeEnum::ProtocolError, ['error' => 'JSONL decode error.'], runId: '');

        $load = async(static fn () => $session->load(new NullCancellation()));
        $this->observed->awaitState(
            fn (): bool => [] !== $this->transport->sessionUpdates(),
            'The error the runtime reported about another run was not reported to the client.',
        );

        // It is the error of another run: reported and nothing more. The view the runtime offers ends the load.
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::SessionReady, ['canonical_seq' => 12, 'end_offset' => 340]);

        $load->await();
        $this->assertFalse($session->isFailed());
    }

    public function testARuntimeThatCannotAttachFailsTheLoadWithTheOriginalError(): void
    {
        $sessionId = $this->store->createSession('Read notes.txt');
        $session = $this->session($sessionId);
        $this->client->expects($this->once())->method('attach')->willThrowException(new \RuntimeException('Controller startup timed out.'));

        try {
            $session->load(new NullCancellation());
            $this->fail('A load whose runtime did not attach was answered.');
        } catch (JsonRpcException $e) {
            self::assertError($e, 'Controller startup timed out.');
        }
        self::assertError($this->promptError($session, 'Start it'), 'Controller startup timed out.');
    }

    /**
     * Records two exchanges as the history of the session, so that the current history differs from the one at its first turn.
     *
     * @param array<int, array<string, int>> $usage What the provider reported for the answer of a turn, by its number
     */
    private function recordExchanges(string $sessionId, array $usage = []): void
    {
        $events = [];
        foreach ([1 => ['Read notes.txt', 'The note says hello.'], 2 => ['Thank it', 'Thanked.']] as $turn => [$prompt, $answer]) {
            $events[] = RunEvent::forAppend($sessionId, $turn, 'agent_command_applied', ['kind' => 'follow_up', 'text' => $prompt]);
            $events[] = RunEvent::forAppend($sessionId, $turn, 'turn_advanced', ['turn_no' => $turn]);
            $events[] = RunEvent::forAppend($sessionId, $turn, 'llm_step_completed', ['step_id' => 'step-'.$turn, 'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => $answer]]]] + (isset($usage[$turn]) ? ['usage' => $usage[$turn]] : []));
            $events[] = RunEvent::forAppend($sessionId, $turn, 'agent_end', ['reason' => 'completed']);
        }
        PreparedEventStoreSeeder::appendMany(self::getContainer()->get(PreparedTransitionEventStoreInterface::class), $events);
    }

    /** @param AcpClientCapabilities|null $capabilities What the client can show; by default forms, but no notices */
    private function session(string $sessionId, bool $draft = false, ?AcpClientCapabilities $capabilities = null, bool $temporary = false, bool $isolated = false): AcpSession
    {
        return $this->sessions[] = new AcpSession(
            sessionId: $sessionId,
            draft: $draft,
            temporary: $temporary,
            capabilities: $capabilities ?? new AcpClientCapabilities(formElicitation: true),
            client: $this->client,
            connection: $this->connection,
            mapper: new AcpEventUpdateMapper(),
            questionMapper: new AcpQuestionMapper(),
            replayer: new AcpHistoryReplayer(),
            transcripts: $this->transcripts,
            sessionStore: $this->store,
            logger: $this->logger,
            modelResolver: self::getContainer()->get(ModelResolver::class),
            isolated: $isolated,
        );
    }

    /**
     * Sends the prompt and runs the loop until the turn ends. The bound is a safety cap: a turn nothing ends
     * fails the test instead of waiting for the lane's.
     */
    private function prompt(AcpSession $session, string $text): StopReason
    {
        try {
            return $session->prompt($text, new TimeoutCancellation(5));
        } catch (CancelledException $e) {
            throw new \RuntimeException('The turn did not end within the safety bound.', 0, $e);
        }
    }

    private function promptError(AcpSession $session, string $text): JsonRpcException
    {
        try {
            $this->prompt($session, $text);
        } catch (JsonRpcException $e) {
            return $e;
        }

        return $this->fail('The prompt was answered where an error was expected.');
    }

    private function configurationError(AcpSession $session): JsonRpcException
    {
        try {
            $session->assertCanChangeConfiguration();
        } catch (JsonRpcException $e) {
            return $e;
        }

        return $this->fail('The configuration changed where a refusal was expected.');
    }

    /** The view a restarted controller offers: a cut the client acknowledges before it reports the session again. */
    private function descriptor(string $sessionId): SessionBootstrapDescriptorDTO
    {
        return new SessionBootstrapDescriptorDTO(
            runId: $sessionId,
            bootstrapId: str_repeat('a', 32),
            viewEpoch: 2,
            canonicalSeq: 12,
            endOffset: 340,
            selectedAnchor: 0,
            records: 3,
            bytes: 300,
            checksum: str_repeat('b', 64),
        );
    }

    /**
     * What the session logged about an event, without the correlation fields every message carries.
     *
     * @return list<array<string, mixed>>
     */
    private function reasonsOf(string $eventType): array
    {
        $correlation = ['component' => true, 'event_type' => true, 'session_id' => true];

        return array_values(array_map(
            static fn (array $record): array => array_diff_key($record['context'], $correlation),
            array_filter($this->logger->records, static fn (array $record): bool => $eventType === ($record['context']['event_type'] ?? null)),
        ));
    }

    private static function assertError(JsonRpcException $e, string $message): void
    {
        self::assertSame(ErrorCode::InternalError, $e->error->code);
        self::assertSame($message, $e->error->message);
    }

    /**
     * @param array<string, mixed> $payload
     * @param string|null          $runId   The run the event is about when it is not the session, null for the session
     */
    private function report(string $sessionId, RuntimeEventTypeEnum $type, array $payload = [], ?string $runId = null): void
    {
        $this->reads[\count($this->reads) - 1][] = new RuntimeEvent($type->value, $runId ?? $sessionId, $this->nextSeq++, $payload);
    }

    /** Ends the current read of the runtime: what is reported next comes in a later one. */
    private function endRead(): void
    {
        $this->reads[] = [];
    }

    /**
     * A later prompt reads the runtime once before its follow-up goes out, to replace a controller that
     * crashed: what the tests report for the turn it starts comes in a read after that one.
     */
    private function nothingReportedBeforeTheTurn(): void
    {
        $this->endRead();
    }

    /**
     * The run of the session reports the state of its subagent: that it waits for a human is what makes the
     * session read the events of the subagent's run too, where its question is.
     */
    private function subagentProgress(string $sessionId, string $status, string $runId = '124', string $name = 'scout', RuntimeEventTypeEnum $type = RuntimeEventTypeEnum::ToolExecutionOutputDelta): void
    {
        $this->report($sessionId, $type, [
            'tool_call_id' => 'call-sub',
            'tool_name' => 'subagent',
            'delta' => '',
            'order_index' => 0,
            'subagent_progress' => [
                'status' => $status,
                'agent_name' => $name,
                'artifact_id' => 'art-1',
                'agent_run_id' => $runId,
                'task_summary' => 'Look around',
                'model' => 'any/model',
                'reasoning' => 'off',
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function subagentReports(string $runId, RuntimeEventTypeEnum $type, array $payload = []): void
    {
        $event = new RuntimeEvent($type->value, $runId, $this->nextSeq++, $payload);
        $this->subagentReads[$runId] ??= [[]];
        $this->subagentReads[$runId][\count($this->subagentReads[$runId]) - 1][] = $event;
        $this->subagentHistory[$runId][] = $event;
    }

    /** Ends the current read of a subagent's run: what it reports next comes in a later one. */
    private function subagentEndRead(string $runId): void
    {
        $this->subagentReads[$runId][] = [];
    }

    /** @return array<string, mixed> A tool approval a subagent's run asks, under the id of every such approval */
    private static function approvalOf(string $toolCallId, string $prompt): array
    {
        return array_replace(HumanInputPayloads::approval(toolCallId: $toolCallId), ['prompt' => $prompt]);
    }

    /**
     * @param list<array<string, mixed>> $requests
     *
     * @return list<array{string, string}> What each permission request asks: its title, and the call it is about
     */
    private static function approvalsAsked(array $requests): array
    {
        return array_map(
            static fn (array $request): array => [$request['params']['toolCall']['title'], $request['params']['toolCall']['toolCallId']],
            $requests,
        );
    }

    /** @return list<array<string, mixed>> The requests the agent sent the client, in the order it asked them */
    private function requests(): array
    {
        return array_values(array_filter(
            $this->transport->sent,
            static fn (array $message): bool => \array_key_exists('id', $message) && \array_key_exists('method', $message),
        ));
    }

    /** @return array<string, mixed> */
    private static function questionPayload(): array
    {
        return [
            'kind' => 'interrupt',
            'question_id' => 'q-2',
            'prompt' => 'Continue?',
            'schema' => ['type' => 'boolean'],
            'ui_kind' => 'confirm',
            'tool_call_id' => 'call-ask',
            'tool_name' => 'ask_human',
        ];
    }
}

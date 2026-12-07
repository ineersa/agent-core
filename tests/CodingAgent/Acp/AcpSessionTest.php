<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\NullCancellation;
use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Acp\AcpEventUpdateMapper;
use Ineersa\CodingAgent\Acp\AcpHistoryReplayer;
use Ineersa\CodingAgent\Acp\AcpQuestionMapper;
use Ineersa\CodingAgent\Acp\AcpSession;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\SessionTranscriptProviderInterface;
use Ineersa\CodingAgent\Runtime\Contract\SessionTranscriptSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapDescriptorDTO;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpSessionObservation;
use Ineersa\CodingAgent\Tests\Acp\Support\HumanInputPayloads;
use Ineersa\CodingAgent\Tests\Acp\Support\RecordingAcpTransport;
use Ineersa\CodingAgent\Tests\Acp\Support\UncalledAcpAgent;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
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

    private HatfieldSessionStore $store;
    private AgentSessionClient&MockObject $client;
    private SessionTranscriptProviderInterface&MockObject $transcripts;
    private RecordingAcpTransport $transport;
    private AgentConnection $connection;
    private TestLogger $logger;
    private AcpSessionObservation $observed;

    /** @var list<list<RuntimeEvent>> What the runtime reports, one list per read; a read takes the first */
    private array $reads = [];

    private int $nextSeq = 1;

    /** @var list<AcpSession> Stopped after the test, so that no session keeps reading its runtime */
    private array $sessions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = self::getContainer()->get(HatfieldSessionStore::class);
        $this->client = $this->createMock(AgentSessionClient::class);
        $this->client->method('events')->willReturnCallback(function (): array {
            return array_shift($this->reads) ?? [];
        });
        $this->transcripts = $this->createMock(SessionTranscriptProviderInterface::class);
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
        // The form is the params of the request, told by its mode.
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
        $this->report($sessionId, RuntimeEventTypeEnum::HumanInputRequested, HumanInputPayloads::approval());

        $session->drain();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCancelled);
        $this->assertSame(StopReason::Cancelled, $this->prompt($session, 'Remove it'));

        $this->assertSame('session/request_permission', $this->transport->sent[0]['method']);
        $this->observed->awaitLogged('acp.session.question_abandoned');
    }

    public function testAClientWithoutFormElicitationIsAnsweredWithTheCancellationLiteral(): void
    {
        $sessionId = $this->store->createSession('Ask me');
        $session = $this->session($sessionId, formElicitation: false);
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

        // Nothing was asked of the client: the runtime got the cancellation for both, so that no run waits forever.
        $this->assertSame([], $this->transport->sent);
        $this->assertSame([
            ['question_id' => 'q-3', 'answer' => 'Cancelled by user'],
            ['question_id' => 'q-4', 'answer' => 'Cancelled by user'],
        ], $answers);
        $this->assertSame(2, \count(array_filter(
            $this->logger->records,
            static fn (array $record): bool => 'acp.session.question_unsupported' === ($record['context']['event_type'] ?? null),
        )));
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
        $this->transcripts->expects($this->once())->method('transcriptAtPosition')->with($sessionId, null)->willReturn(
            new SessionTranscriptSnapshotDTO([
                new TranscriptBlock('b1', TranscriptBlockKindEnum::UserMessage, $sessionId, 2, 'Read notes.txt'),
                new TranscriptBlock('b2', TranscriptBlockKindEnum::AssistantMessage, $sessionId, 5, 'The note says hello.'),
            ]),
        );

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
            ],
            $this->transport->sessionUpdates(),
        );
    }

    public function testAViewTheRuntimeOffersAgainWhileATurnRunsIsAcknowledgedAndTheTurnEnds(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId);
        $descriptor = new SessionBootstrapDescriptorDTO(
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
        $this->client->expects($this->once())->method('acknowledgeBootstrap')->with($descriptor->toArray());
        $this->transcripts->expects($this->never())->method('transcriptAtPosition');

        // The client restarted a controller that crashed mid-turn: it offers its view again, and reports nothing
        // else until the view is acknowledged, whatever state the session is in.
        $this->report($sessionId, RuntimeEventTypeEnum::SessionRestoring, ['previous_command_id' => 'cmd_1', 'command_id' => 'cmd_2']);
        $this->report($sessionId, RuntimeEventTypeEnum::BootstrapAvailable, $descriptor->toArray());
        $this->report($sessionId, RuntimeEventTypeEnum::BootstrapEnd, $descriptor->toArray());
        $this->endRead();
        $turn = async(static fn () => $session->prompt('First', new NullCancellation()));
        $this->report($sessionId, RuntimeEventTypeEnum::SessionReady, ['canonical_seq' => 12, 'end_offset' => 340]);
        $this->report($sessionId, RuntimeEventTypeEnum::AssistantTextDelta, ['text' => 'Where it stood.']);
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $this->assertSame(StopReason::EndTurn, $turn->await());

        // No history is replayed for a turn: the client was told everything the session reported before.
        $this->assertSame(
            [['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => 'Where it stood.']]]],
            $this->transport->sessionUpdates(),
        );
    }

    public function testAHistoryThatCannotBeReadFailsTheLoadWithTheOriginalError(): void
    {
        $sessionId = $this->store->createSession('Read notes.txt');
        $session = $this->session($sessionId);
        $this->client->method('attach')->willReturn(new RunHandle($sessionId));
        $this->transcripts->method('transcriptAtPosition')->willThrowException(new \RuntimeException('History unreadable.'));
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

    private function session(string $sessionId, bool $draft = false, bool $formElicitation = true): AcpSession
    {
        return $this->sessions[] = new AcpSession(
            sessionId: $sessionId,
            draft: $draft,
            formElicitation: $formElicitation,
            client: $this->client,
            connection: $this->connection,
            mapper: new AcpEventUpdateMapper(),
            questionMapper: new AcpQuestionMapper(),
            replayer: new AcpHistoryReplayer(),
            transcripts: $this->transcripts,
            sessionStore: $this->store,
            logger: $this->logger,
        );
    }

    /** Sends the prompt and runs the loop until the turn ends. */
    private function prompt(AcpSession $session, string $text): StopReason
    {
        return $session->prompt($text, new NullCancellation());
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

    private static function assertError(JsonRpcException $e, string $message): void
    {
        self::assertSame(ErrorCode::InternalError, $e->error->code);
        self::assertSame($message, $e->error->message);
    }

    /** @param array<string, mixed> $payload */
    private function report(string $sessionId, RuntimeEventTypeEnum $type, array $payload = []): void
    {
        $this->reads[\count($this->reads) - 1][] = new RuntimeEvent($type->value, $sessionId, $this->nextSeq++, $payload);
    }

    /** Ends the current read of the runtime: what is reported next comes in a later one. */
    private function endRead(): void
    {
        $this->reads[] = [];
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

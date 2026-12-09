<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\NullCancellation;
use Amp\TimeoutCancellation;
use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\NoticeSeverity;
use Ineersa\AcpSdk\Schema\SessionUpdate\Notice;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Acp\AcpEventUpdateMapper;
use Ineersa\CodingAgent\Acp\AcpHistoryReplayer;
use Ineersa\CodingAgent\Acp\AcpQuestionMapper;
use Ineersa\CodingAgent\Acp\AcpSession;
use Ineersa\CodingAgent\Acp\DTO\AcpClientCapabilities;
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
    private const string RUNTIME_RESTARTED = 'The runtime of this session restarted during the turn, so the turn is not reported to its end. Load the session again to continue.';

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

    public function testTheServersAClientGaveAreSentWithTheRunTheSessionStarts(): void
    {
        $sessionId = $this->store->createSession(draft: true);
        $session = $this->session($sessionId, draft: true, clientMcpServers: [['name' => 'echo', 'command' => 'php']]);
        $this->client->expects($this->once())->method('start')->with(new StartRunRequest(
            prompt: 'Read notes.txt',
            runId: $sessionId,
            localPromptText: 'Read notes.txt',
            mcpServers: [['name' => 'echo', 'command' => 'php']],
        ))->willReturn(new RunHandle($sessionId));
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);

        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'Read notes.txt'));
    }

    public function testALoadAttachesTheRuntimeWithTheServersAClientGave(): void
    {
        $sessionId = $this->store->createSession('Read notes.txt');
        $session = $this->session($sessionId);
        $servers = [['name' => 'notes', 'url' => 'https://example.test/mcp']];
        $this->client->expects($this->once())->method('attach')->with($sessionId, null, $servers)->willReturn(new RunHandle($sessionId));
        $this->report($sessionId, RuntimeEventTypeEnum::SessionReady, ['canonical_seq' => 12, 'end_offset' => 340]);
        $this->transcripts->method('transcriptAtPosition')->willReturn(new SessionTranscriptSnapshotDTO([]));

        $session->load(new NullCancellation(), null, $servers);

        $this->assertFalse($session->isFailed());
    }

    public function testWhatTheSessionHasToTellTheClientIsSaidWhenItIsFirstPromptedAndNeverRepeated(): void
    {
        $sessionId = $this->store->createSession('First');
        $session = $this->session($sessionId, capabilities: new AcpClientCapabilities(formElicitation: true, notices: true));
        $session->tell([
            new Notice(NoticeSeverity::Warning, 'MCP server "bridge" was not taken', 'McpServer.command is required.'),
            new Notice(NoticeSeverity::Warning, 'MCP server "stream" was not taken', 'No transport for an "sse" server.'),
        ]);
        // Nothing is said before the client's request that created or loaded the session was answered: that
        // answer is what names the session.
        $this->assertSame([], $this->transport->sessionUpdates());

        $this->nothingReportedBeforeTheTurn();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'First'));
        $this->assertSame([
            ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'notice', 'severity' => 'warning', 'title' => 'MCP server "bridge" was not taken', 'description' => 'McpServer.command is required.']],
            ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'notice', 'severity' => 'warning', 'title' => 'MCP server "stream" was not taken', 'description' => 'No transport for an "sse" server.']],
        ], $this->transport->sessionUpdates());

        // The next prompt is not told again.
        $this->nothingReportedBeforeTheTurn();
        $this->endRead();
        $this->report($sessionId, RuntimeEventTypeEnum::RunCompleted);
        $this->assertSame(StopReason::EndTurn, $this->prompt($session, 'Second'));
        $this->assertCount(2, $this->transport->sessionUpdates());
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
        $this->transcripts->method('transcriptAtPosition')->willReturn(new SessionTranscriptSnapshotDTO([]));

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
        $this->transcripts->expects($this->never())->method('transcriptAtPosition');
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
        $this->transcripts->expects($this->never())->method('transcriptAtPosition');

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
        $this->transcripts->method('transcriptAtPosition')->willReturn(new SessionTranscriptSnapshotDTO([]));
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

    /** @param AcpClientCapabilities|null $capabilities What the client can show; by default forms, but no notices */
    private function session(string $sessionId, bool $draft = false, ?AcpClientCapabilities $capabilities = null, bool $temporary = false, array $clientMcpServers = []): AcpSession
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
            clientMcpServers: $clientMcpServers,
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

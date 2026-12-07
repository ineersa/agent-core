<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\JsonRpc\ConnectionClosedException;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\CodingAgent\Acp\DTO\AcpPendingQuestion;
use Ineersa\CodingAgent\Acp\DTO\AcpSessionStateEnum;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\SessionTranscriptProviderInterface;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapDescriptorDTO;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;

use function Amp\async;

/**
 * One ACP session on one process-mode session client.
 *
 * The client blocks while its controller boots and yields nothing on its own, so the session owns a
 * repeater that polls its events while the controller exists and reports them to the ACP client. A
 * prompt call returns when the terminal run event arrives; a human question of the run is asked to
 * the client from its own fiber so the run's other events keep flowing meanwhile.
 *
 * The state changes only from event-loop fibers: the repeater, the prompt and load handlers and the
 * question fibers. They never run at the same time, and the controller boots inside the blocking
 * calls of the handlers, never inside the repeater.
 */
final class AcpSession
{
    private const float POLL_INTERVAL = 0.02;

    private AcpSessionStateEnum $state;
    private ?Error $failure = null;

    /** @var DeferredFuture<StopReason|null> Completed with the stop reason, or errored, when the running turn ends. */
    private ?DeferredFuture $turn = null;

    /** @var DeferredFuture<void|null> Completed, or errored, when the stored session is attached and its history replayed. */
    private ?DeferredFuture $loaded = null;

    /** @var array<string, DeferredCancellation> question_id => cancellation of its request to the client */
    private array $questions = [];

    private ?SessionBootstrapDescriptorDTO $bootstrapDescriptor = null;
    private ?string $pollWatcher = null;
    private bool $draining = false;
    private readonly AcpToolCallTracker $toolCalls;

    public function __construct(
        private readonly string $sessionId,
        bool $draft,
        private readonly bool $formElicitation,
        private readonly AgentSessionClient $client,
        private readonly AgentConnection $connection,
        private readonly AcpEventUpdateMapper $mapper,
        private readonly AcpQuestionMapper $questionMapper,
        private readonly AcpHistoryReplayer $replayer,
        private readonly SessionTranscriptProviderInterface $transcripts,
        private readonly HatfieldSessionStore $sessionStore,
        private readonly LoggerInterface $logger,
    ) {
        $this->state = $draft ? AcpSessionStateEnum::Draft : AcpSessionStateEnum::Idle;
        $this->toolCalls = new AcpToolCallTracker();
    }

    public function sessionId(): string
    {
        return $this->sessionId;
    }

    /**
     * Sends the prompt and returns when its turn ends.
     *
     * The first prompt of a session created by session/new starts the run. A later one is a follow-up, the
     * next message of an idle run as the TUI sends it: a generic message is a steer, which resumes an idle
     * run through the steering path.
     *
     * @throws JsonRpcException   when the session cannot take a prompt or its turn fails
     * @throws CancelledException when the request is cancelled; the turn it started is cancelled too
     */
    public function prompt(string $text, Cancellation $cancellation): StopReason
    {
        $this->assertCanPrompt();

        try {
            if (AcpSessionStateEnum::Draft === $this->state) {
                $this->start($text);
            } else {
                $this->client->send($this->sessionId, new UserCommand(UserCommandTypeEnum::FollowUp, text: $text));
            }
        } catch (\RuntimeException $e) {
            // No turn exists for the runtime to report: the session keeps the original error itself.
            throw new JsonRpcException($this->recordFailure($this->internalError($e->getMessage())));
        }

        $this->state = AcpSessionStateEnum::Running;
        $this->toolCalls->reset();
        $this->turn = new DeferredFuture();
        $this->beginPolling();

        try {
            return $this->turn->getFuture()->await($cancellation);
        } catch (CancelledException $e) {
            // The request is gone, cancelled or with its client: the turn it started must not continue.
            $this->cancel();

            throw $e;
        } finally {
            $this->turn = null;
        }
    }

    /**
     * Attaches the stored session and returns when its history was replayed.
     *
     * @throws JsonRpcException   when the runtime cannot attach the session or fails while loading it
     * @throws CancelledException when the request is cancelled
     */
    public function load(Cancellation $cancellation): void
    {
        $this->state = AcpSessionStateEnum::Loading;
        $this->beginPolling();

        try {
            // Attaching blocks until the controller is up, so nothing observes the session meanwhile: the load is
            // awaited only once it attached. A load nothing waits for is never failed, or its error would go unhandled.
            $this->client->attach($this->sessionId);

            $this->loaded = new DeferredFuture();
            $this->loaded->getFuture()->await($cancellation);
        } catch (CancelledException $e) {
            $this->client->cancelBootstrap($this->sessionId);

            throw $e;
        } catch (\RuntimeException $e) {
            throw new JsonRpcException($this->recordFailure($this->internalError($e->getMessage())));
        } finally {
            $this->loaded = null;
        }
    }

    /** Cancels the turn the session is running, if any. A notification carries no failure, so one is logged. */
    public function cancel(): void
    {
        if (AcpSessionStateEnum::Running !== $this->state) {
            return;
        }

        try {
            $this->client->cancel($this->sessionId);
        } catch (\Throwable $e) {
            $this->logger->error('acp.session.cancel_failed', $this->logContext('acp.session.cancel_failed', ['exception' => $e]));
        }
    }

    /** Polls the client once and reports its events to the ACP client. */
    public function drain(): void
    {
        if ($this->draining) {
            return;
        }
        $this->draining = true;

        try {
            foreach ($this->client->events($this->sessionId) as $event) {
                $this->handle($event);
            }
        } catch (ConnectionClosedException $e) {
            // The ACP client is gone: the session ends with the connection.
            $this->logger->info('acp.session.client_closed', $this->logContext('acp.session.client_closed', ['exception' => $e]));
            $this->stopPolling();
        } catch (\Throwable $e) {
            // The runtime session can no longer be observed: pending calls get the original error.
            $this->logger->error('acp.session.poll_failed', $this->logContext('acp.session.poll_failed', ['exception' => $e]));
            $this->recordFailure($this->internalError($e->getMessage()));
        } finally {
            $this->draining = false;
        }
    }

    /** Stops the session's runtime. A session that was never prompted is removed rather than left as an empty draft. */
    public function shutdown(): void
    {
        $this->stopPolling();
        $this->endPending($this->internalError('The ACP connection closed before the session ended its work.'));

        if (AcpSessionStateEnum::Draft === $this->state) {
            $this->sessionStore->deleteDraft($this->sessionId);

            return;
        }

        $this->client->shutdown();
    }

    private function start(string $text): void
    {
        $this->sessionStore->promoteDraft($this->sessionId, $text, null);
        $this->client->start(
            new StartRunRequest(prompt: $text, runId: $this->sessionId, localPromptText: $text),
        );
        $this->sessionStore->updateMetadata($this->sessionId, ['run_id' => $this->sessionId, 'prompt' => $text]);
    }

    private function handle(RuntimeEvent $event): void
    {
        if (AcpSessionStateEnum::Loading === $this->state) {
            $this->handleWhileLoading($event);

            return;
        }

        if (AcpSessionStateEnum::Failed === $this->state) {
            return;
        }

        if (RuntimeEventTypeEnum::HumanInputRequested->value === $event->type) {
            $this->ask($event);

            return;
        }

        $result = $this->mapper->map($event, $this->toolCalls);
        foreach ($result->updates as $update) {
            $this->push($update);
        }

        if (null !== $result->failure) {
            $this->recordFailure($result->failure);
        } elseif (null !== $result->stopReason) {
            $this->state = AcpSessionStateEnum::Idle;
            $this->abandonQuestions();
            $turn = $this->turn;
            $this->turn = null;
            $turn?->complete($result->stopReason);
        }
    }

    /**
     * The attach handshake: the runtime offers its bounded history view, the client mounts it, and
     * session.ready reports the session attached. Only then is the transcript replayed.
     */
    private function handleWhileLoading(RuntimeEvent $event): void
    {
        $result = $this->mapper->map($event, $this->toolCalls);
        foreach ($result->updates as $update) {
            $this->push($update);
        }
        if (null !== $result->failure) {
            $this->recordFailure($result->failure);

            return;
        }

        try {
            match ($event->type) {
                RuntimeEventTypeEnum::BootstrapAvailable->value => $this->bootstrapDescriptor = SessionBootstrapDescriptorDTO::fromArray(
                    $event->payload,
                ),
                RuntimeEventTypeEnum::BootstrapEnd->value => $this->client->acknowledgeBootstrap(
                    $this->bootstrapDescriptor?->toArray() ?? [],
                ),
                RuntimeEventTypeEnum::SessionReady->value => $this->replayHistory(),
                default => null,
            };
        } catch (\RuntimeException $e) {
            $this->recordFailure($this->internalError($e->getMessage()));
        }
    }

    private function replayHistory(): void
    {
        try {
            // No position: the current history of the session, not the view at one of its turns.
            foreach ($this->replayer->replay($this->transcripts->transcriptAtPosition($this->sessionId, null)) as $update) {
                $this->push($update);
            }
        } catch (\RuntimeException $e) {
            $this->recordFailure($this->internalError($e->getMessage()));

            return;
        }

        $this->state = AcpSessionStateEnum::Idle;
        $loaded = $this->loaded;
        $this->loaded = null;
        $loaded?->complete();
    }

    /** Asks the client from its own fiber: the run waits for the answer while its other events keep flowing. */
    private function ask(RuntimeEvent $event): void
    {
        try {
            $question = $this->questionMapper->request($event, $event->payload);
        } catch (\InvalidArgumentException $e) {
            $this->logger->error('acp.session.question_unsupported', $this->logContext('acp.session.question_unsupported', ['exception' => $e]));
            $question = null;
        }
        if (null === $question) {
            // Without an answer the run keeps waiting for its question.
            $this->logger->error('acp.session.question_unanswerable', $this->logContext('acp.session.question_unanswerable'));

            return;
        }

        if (!$question->request instanceof RequestPermissionRequest && !$this->formElicitation) {
            // ask_human is hidden from such clients at initialize; a question of another source cannot be shown.
            $this->logger->warning('acp.session.question_without_elicitation', $this->logContext('acp.session.question_without_elicitation'));
            $this->answer($question, AcpQuestionMapper::CANCELLED_ANSWER);

            return;
        }

        $cancellation = new DeferredCancellation();
        $this->questions[$question->questionId] = $cancellation;

        async(function () use ($question, $cancellation): void {
            try {
                // The request carries the cancellation itself: an abandoned question leaves no pending request behind.
                $request = match (true) {
                    $question->request instanceof RequestPermissionRequest => $this->connection->requestPermission(
                        $question->request,
                        $cancellation->getCancellation(),
                    ),
                    default => $this->connection->createElicitation($question->request, $cancellation->getCancellation()),
                };
                $value = $this->questionMapper->answer($question, $request->await());
            } catch (CancelledException|ConnectionClosedException $e) {
                // The turn or the connection ended: the answer has nowhere to go.
                $this->logger->info('acp.session.question_abandoned', $this->logContext('acp.session.question_abandoned', ['exception' => $e]));

                return;
            } catch (\Throwable $e) {
                // The client could not answer or its answer is unusable: reported as it is, and the run gets the
                // cancellation instead of an endless wait.
                $this->logger->error('acp.session.question_failed', $this->logContext('acp.session.question_failed', ['exception' => $e]));
                $value = AcpQuestionMapper::CANCELLED_ANSWER;
            }

            $this->answer($question, $value);
        })->catch(function (\Throwable $e): void {
            // Nothing else waits for this fiber: an answer that could not be delivered is reported here, as it is.
            $this->logger->error('acp.session.question_failed', $this->logContext('acp.session.question_failed', ['exception' => $e]));
        })->finally(function () use ($question): void {
            unset($this->questions[$question->questionId]);
        })->ignore();
    }

    private function answer(AcpPendingQuestion $question, mixed $value): void
    {
        $this->client->send(
            $this->sessionId,
            new UserCommand(
                UserCommandTypeEnum::AnswerHuman,
                payload: ['question_id' => $question->questionId, 'answer' => $value],
            ),
        );
    }

    /** @throws JsonRpcException when the session failed earlier or is busy */
    private function assertCanPrompt(): void
    {
        if (AcpSessionStateEnum::Failed === $this->state) {
            throw new JsonRpcException($this->failure ?? $this->internalError('The session failed.'));
        }
        if (AcpSessionStateEnum::Running === $this->state || AcpSessionStateEnum::Loading === $this->state) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('Session "%s" is %s and cannot take a prompt now.', $this->sessionId, $this->state->value)));
        }
    }

    /**
     * Makes the session refuse further work with the original error and gives it to every pending
     * call. Returns it so the caller can raise it as the answer to the request it is handling.
     */
    private function recordFailure(Error $error): Error
    {
        $this->failure = $error;
        $this->state = AcpSessionStateEnum::Failed;
        $this->stopPolling();
        $this->endPending($error);

        return $error;
    }

    /** Ends the pending turn and load with the error and cancels the client requests of open questions. */
    private function endPending(Error $error): void
    {
        $this->abandonQuestions();

        $turn = $this->turn;
        $this->turn = null;
        $turn?->error(new JsonRpcException($error));

        $loaded = $this->loaded;
        $this->loaded = null;
        $loaded?->error(new JsonRpcException($error));
    }

    private function abandonQuestions(): void
    {
        $questions = $this->questions;
        $this->questions = [];
        foreach ($questions as $cancellation) {
            $cancellation->cancel();
        }
    }

    private function push(SessionUpdate $update): void
    {
        $this->connection->sessionUpdate(new SessionNotification($this->sessionId, $update));
    }

    private function beginPolling(): void
    {
        if (null === $this->pollWatcher) {
            $this->pollWatcher = EventLoop::repeat(self::POLL_INTERVAL, $this->drain(...));
        }
    }

    private function stopPolling(): void
    {
        if (null !== $this->pollWatcher) {
            EventLoop::cancel($this->pollWatcher);
            $this->pollWatcher = null;
        }
    }

    private function internalError(string $message): Error
    {
        return new Error(ErrorCode::InternalError, $message);
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function logContext(string $eventType, array $extra = []): array
    {
        return ['component' => 'acp', 'event_type' => $eventType, 'session_id' => $this->sessionId, ...$extra];
    }
}

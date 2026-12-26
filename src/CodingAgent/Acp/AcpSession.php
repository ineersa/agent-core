<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Future;
use Amp\TimeoutCancellation;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\JsonRpc\ConnectionClosedException;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Form;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\NoticeSeverity;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\Notice;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCall;
use Ineersa\AcpSdk\Schema\SessionUpdate\UsageUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\UserMessageChunk;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Acp\DTO\AcpClientCapabilities;
use Ineersa\CodingAgent\Acp\DTO\AcpPendingQuestion;
use Ineersa\CodingAgent\Acp\DTO\AcpSessionStateEnum;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapDescriptorDTO;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionTranscriptProvider;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;

use function Amp\async;

/**
 * One ACP session on one process-mode session client.
 *
 * The client blocks while its controller boots and yields nothing on its own, so the session owns a
 * repeater that polls its events while the controller exists and reports them to the ACP client. A
 * prompt call returns when the terminal run event arrives; a human question of the run is asked to
 * the client from its own fiber so the run's other events keep flowing meanwhile. The runtime takes
 * answers in the order of its questions, so one question is with the client at a time.
 *
 * The state changes only from event-loop fibers: the repeater, the prompt and load handlers and the
 * question fibers. Reporting an update waits for the client to take it, so other fibers run between two
 * events of one read: a prompt marks the session taken before its first such wait, and reads the runtime
 * only once the read in progress ended. The blocking calls of the client run on the
 * loop: a controller boots inside the prompt and load handlers, and one that crashed is restarted
 * by the client inside the read of the repeater, which stalls the loop for the time of that restart.
 * A controller that restarts during a turn ends that turn with an error: the one that ran it is
 * gone, and nothing reports how it ended.
 *
 * The runtime also runs turns that no prompt asked for, as when background work ended. Such a turn
 * is told to the client once and reported like any other. A prompt that comes meanwhile is a
 * follow-up the runtime keeps for that turn's next boundary, and the turn that takes its message
 * answers it: the end of the continuation is not the end of that prompt.
 */
final class AcpSession
{
    private const float POLL_INTERVAL = 0.02;

    /**
     * How long a close waits for the turn it cancelled to end. A turn that takes longer is stopped with the
     * runtime, as a disconnect stops one.
     */
    private const float CLOSE_CANCEL_GRACE = 5.0;

    private const string CONTINUATION_NOTICE = 'Background work finished, the agent continues by itself';
    private const string FAILED_CONTINUATION_NOTICE = 'The agent failed as it continued by itself';

    private AcpSessionStateEnum $state;
    private ?Error $failure = null;

    /** @var DeferredFuture<StopReason|null> Completed with the stop reason, or errored, when the running turn ends. */
    private ?DeferredFuture $turn = null;

    /** @var DeferredFuture<void|null> Completed, or errored, when the stored session is attached and its history replayed. */
    private ?DeferredFuture $loaded = null;

    /** @var list<array{question: AcpPendingQuestion, schema: mixed}> The questions the runtime raised and waits for, in its order */
    private array $pendingQuestions = [];

    /** The question the runtime raised first and waits for: the only one the client is asked. */
    private ?AcpPendingQuestion $asked = null;

    /** @var array<string, DeferredCancellation> question_id => cancellation of its request to the client */
    private array $openQuestions = [];

    private ?SessionBootstrapDescriptorDTO $bootstrapDescriptor = null;

    /** The last stored event the client was told of, live or by a replay: a replay ends with it, and what follows comes live. */
    private int $reportedSeq = 0;

    /** @var Future<void>|null The close of the session, from when it was asked for: every close waits for the same one */
    private ?Future $closing = null;

    /** @var DeferredFuture<null>|null Completed once the turn a close cancelled ended, or nothing can report its end */
    private ?DeferredFuture $turnOver = null;

    /** Whether a replay left out the message of the prompt because the runtime had not taken it: it is told once it has. */
    private bool $promptLeftOut = false;

    private ?string $pollWatcher = null;

    /**
     * The read of the runtime in progress, completed once it ended: reads never overlap, and a prompt reads
     * only once the one in progress ended.
     *
     * @var DeferredFuture<null>
     */
    private ?DeferredFuture $reading = null;

    /**
     * A prompt took the session and its turn is not running yet. Set before anything in the start can wait
     * and released on every exit, so no other request finds the session free in between.
     */
    private bool $starting = false;

    /** An isolated session was given its one prompt: it takes no other, whatever became of that one. */
    private bool $prompted = false;

    /** The client chose the model of the session. */
    private bool $modelChosen = false;

    /** A cancel that came while a prompt was starting: it reaches the turn once it runs. */
    private bool $cancelWhenRunning = false;

    /**
     * The runtime runs a turn that is not the prompt's: one the agent started by itself, as when background work
     * ended, or one that started after the prompt was sent and before its message was taken. True until a stop
     * reason or a failure comes, whatever is pending by then. A run that calls a tool starts a turn per step, so
     * the first of a turn nobody asked for alone is announced.
     */
    private bool $continuing = false;

    /** The runtime took the message of the pending prompt: a run that ends before that does not end the prompt. */
    private bool $promptSubmitted = false;

    /**
     * A cancel was asked while the runtime had not taken the message of the pending prompt yet. The runtime
     * refuses that message because it took the cancel, and cancels the run: the refusal is not the failure of
     * the prompt, and the cancellation is its end.
     */
    private bool $cancelWhileQueued = false;

    /** The text of the model notification the runtime reported right before the event being handled, if it did. */
    private ?string $lastNotification = null;
    private readonly AcpToolCallTracker $toolCalls;
    private readonly AcpStreamTracker $stream;
    /** @var list<array<string, mixed>> The MCP servers the client gave, in the shape of configured ones: sent as the run starts or the session attaches */
    private array $clientMcpServers = [];
    /** @var array<string, Notice> What the client is to be told once it is next prompted, by its serialized form */
    private array $untold = [];

    /**
     * The subagents the run of the session last reported as waiting for a human, from where their own runs are
     * read: their questions are in their events. Each is read on after where its last read ended. The key is the
     * run id, an integer for a numeric one, so the entry keeps the id as the string it came as.
     *
     * @var array<int|string, array{run: string, name: string|null, seq: int, unreadable: bool}>
     */
    private array $waitingSubagents = [];

    /**
     * The sequence the run of each subagent the session forgot was read to: for a client that gives what a run
     * reported after a sequence, the next read of that run starts there. The key is the run id, as above.
     *
     * @var array<int|string, int>
     */
    private array $forgottenSubagents = [];

    /**
     * @param list<array<string, mixed>> $clientMcpServers The MCP servers the client gave, in the shape of configured ones
     */
    public function __construct(
        private readonly string $sessionId,
        bool $draft,
        private readonly bool $temporary,
        private readonly AcpClientCapabilities $capabilities,
        private readonly AgentSessionClient $client,
        private readonly AgentConnection $connection,
        private readonly AcpEventUpdateMapper $mapper,
        private readonly AcpQuestionMapper $questionMapper,
        private readonly AcpHistoryReplayer $replayer,
        private readonly SessionTranscriptProvider $transcripts,
        private readonly HatfieldSessionStore $sessionStore,
        private readonly LoggerInterface $logger,
        private readonly ModelResolver $modelResolver,
        array $clientMcpServers = [],
        /** The client's system prompt replaces Hatfield's context: the session takes one text-only prompt. */
        private readonly bool $isolated = false,
    ) {
        $this->state = $draft ? AcpSessionStateEnum::Draft : AcpSessionStateEnum::Idle;
        $this->clientMcpServers = $clientMcpServers;
        $this->toolCalls = new AcpToolCallTracker();
        $this->stream = new AcpStreamTracker();
    }

    public function sessionId(): string
    {
        return $this->sessionId;
    }

    /** Whether the session is isolated (systemPrompt override): its model receives the client's text and one prompt. */
    public function isIsolated(): bool
    {
        return $this->isolated;
    }

    /** Records that the client chose the model of the session, whichever it is. */
    public function modelChosen(): void
    {
        $this->modelChosen = true;
    }

    /** Whether the session is new and runs on the default model: no prompt started it and the client chose no model. */
    public function isDraftOnDefaultModel(): bool
    {
        return AcpSessionStateEnum::Draft === $this->state && !$this->modelChosen;
    }

    /** Whether the session failed. It refuses further work with its error until the client loads it again. */
    public function isFailed(): bool
    {
        return AcpSessionStateEnum::Failed === $this->state;
    }

    /** Whether the session is loading its stored conversation, and is not open yet. */
    public function isLoading(): bool
    {
        return AcpSessionStateEnum::Loading === $this->state;
    }

    /**
     * Whether the servers are those the session was opened with, whatever their order and that of their variables.
     *
     * @param list<array<string, mixed>> $clientMcpServers Each server in the shape of a configured one
     */
    public function hasMcpServers(array $clientMcpServers): bool
    {
        return self::byName($clientMcpServers) === self::byName($this->clientMcpServers);
    }

    /**
     * Whether the configuration of the session can change now.
     *
     * It can while the session is a new draft, idle, or running a turn: the change is what the next model request
     * resolves. A session that failed refuses with the error it failed with, as it refuses a prompt; one that is
     * loading a stored session refuses until the load is over.
     *
     * @throws JsonRpcException when the session failed earlier, is loading or is closing
     */
    public function assertCanChangeConfiguration(): void
    {
        if (null !== $this->closing) {
            throw new JsonRpcException($this->closingError());
        }
        if (AcpSessionStateEnum::Failed === $this->state) {
            throw new JsonRpcException($this->failure ?? $this->internalError('The session failed.'));
        }
        if (AcpSessionStateEnum::Loading === $this->state) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('Session "%s" is loading and its configuration cannot change now.', $this->sessionId)));
        }
    }

    /**
     * What the client is to be told. It is said when the session is first prompted, and once: a notice sent while
     * the request that created or loaded the session is still being answered would name a session the client was
     * not told of yet, as that answer is written only once the request is handled.
     *
     * @param list<Notice> $notices
     */
    public function tell(array $notices): void
    {
        foreach ($notices as $notice) {
            // A client that loads the open session again and again is told once.
            $this->untold[serialize($notice)] = $notice;
        }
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
        $this->prompted = true;
        $this->promptLeftOut = false;
        // Taken from here on: the start reports what the runtime still holds, which waits for the client to take
        // it, and another prompt or a cancel that comes meanwhile finds the session taken.
        $this->starting = true;
        $cancelled = false;

        try {
            // The client's request that created or loaded the session was answered by now.
            foreach ($this->untold as $notice) {
                $this->push($notice);
                if (null !== $this->closing) {
                    // Closed while the client took the notice: the prompt never reached the runtime.
                    return StopReason::Cancelled;
                }
            }
            $this->untold = [];
            $starts = AcpSessionStateEnum::Draft === $this->state;
            if ($starts) {
                $this->start($text);
            } else {
                // A read in progress holds events from before the turn and may wait for the client to take what
                // it reports: it ends first, so none of them is handled as an event of the turn.
                $this->awaitReading($cancellation);
                if (null !== $this->closing) {
                    return StopReason::Cancelled;
                }
                // A controller that crashed since the last turn is replaced by this read, while the session is
                // idle, so the turn runs on the one that took over. Replaced in the send instead, it would
                // report the session again once the turn runs, which fails the turn.
                $this->drain();
                if (null !== $this->closing) {
                    return StopReason::Cancelled;
                }
                if (AcpSessionStateEnum::Failed === $this->state) {
                    // The read failed the session: its error is the prompt's. Nothing else changed the state meanwhile,
                    // this prompt being the only reader, and its own marker must not refuse it.
                    throw new JsonRpcException($this->failure ?? $this->internalError('The session failed.'));
                }
                $this->client->send($this->sessionId, new UserCommand(UserCommandTypeEnum::FollowUp, text: $text));
            }
        } catch (\RuntimeException $e) {
            // No turn exists for the runtime to report: the session keeps the original error itself.
            throw new JsonRpcException($this->recordFailure($this->internalError($e->getMessage())));
        } finally {
            // Released on every exit: a start that failed or was cancelled leaves nothing taken and nothing to cancel.
            $this->starting = false;
            $cancelled = $this->cancelWhenRunning;
            $this->cancelWhenRunning = false;
        }

        $this->state = AcpSessionStateEnum::Running;
        $this->toolCalls->reset();
        $this->stream->reset();
        $this->turn = new DeferredFuture();
        // The message of a prompt that starts the run is taken with the start. One sent as a follow-up is known
        // taken once the runtime reports a message as submitted.
        $this->promptSubmitted = $starts;
        $this->cancelWhileQueued = false;
        $this->beginPolling();

        // The turn runs: a cancel that came while it started reaches it now.
        if ($cancelled) {
            $this->cancel();
        }

        try {
            return $this->turn->getFuture()->await($cancellation);
        } catch (CancelledException $e) {
            // The request is gone, cancelled or with its client: the turn it started must not continue.
            $this->cancel();

            throw $e;
        } finally {
            $this->turn = null;
            $this->promptSubmitted = false;
            $this->cancelWhileQueued = false;
        }
    }

    /**
     * Attaches the stored session and returns when its history was replayed.
     *
     * A load that failed leaves the session failed, which is what lets session/load replace it.
     *
     * The text of a client system prompt is stored by the runtime as it attaches, once the session is owned and
     * before the session is attached: a load that is refused stores nothing.
     *
     * The MCP servers the client gives are handed to the runtime as it attaches. Hatfield keeps none of them, so
     * this is where a session that is to have them is given them.
     *
     * @param list<array<string, mixed>> $clientMcpServers Each server in the shape of a configured one
     *
     * @throws JsonRpcException   when the runtime cannot attach the session or fails while loading it
     * @throws CancelledException when the request is cancelled
     */
    public function load(Cancellation $cancellation, ?string $clientSystemPrompt = null, array $clientMcpServers = []): void
    {
        $this->state = AcpSessionStateEnum::Loading;
        $this->beginPolling();

        try {
            // Attaching blocks until the controller is up, so nothing observes the session meanwhile: the load is
            // awaited only once it attached. A load nothing waits for is never failed, or its error would go unhandled.
            $this->clientMcpServers = $clientMcpServers;
            $this->client->attach($this->sessionId, $clientSystemPrompt, $this->clientMcpServers);

            $this->loaded = new DeferredFuture();
            $this->loaded->getFuture()->await($cancellation);
        } catch (JsonRpcException $e) {
            // The error the session was failed with, as it is.
            throw $e;
        } catch (CancelledException $e) {
            $this->client->cancelBootstrap($this->sessionId);

            throw $e;
        } catch (\RuntimeException $e) {
            throw new JsonRpcException($this->recordFailure($this->internalError($e->getMessage())));
        } finally {
            $this->loaded = null;
        }
    }

    /**
     * Replays the stored conversation of a session that is open, and returns once the client took it. The runtime
     * is neither attached again nor disturbed.
     *
     * The replay holds the read of the runtime, so no live update comes in the middle of it, and it ends with the
     * last event the session reported: the store may be ahead of what was read, and what follows comes live. A
     * message that is still streaming is in no stored event, so the part the client got before is not in it.
     *
     * @throws JsonRpcException   when the session failed or closes, or its history cannot be read
     * @throws CancelledException when the request is cancelled
     */
    public function replay(Cancellation $cancellation): void
    {
        $this->awaitReading($cancellation);
        if (null !== $this->closing) {
            throw new JsonRpcException($this->closingError());
        }
        if (AcpSessionStateEnum::Failed === $this->state) {
            throw new JsonRpcException($this->failure ?? $this->internalError('The session failed.'));
        }
        if (AcpSessionStateEnum::Draft === $this->state) {
            // Never prompted: nothing is stored.
            return;
        }

        $reading = $this->reading = new DeferredFuture();
        try {
            $this->promptLeftOut = $this->starting || ($this->promptPending() && !$this->promptSubmitted);
            // The first event is the start of the run with the first prompt, which the start keeps to itself.
            $snapshot = $this->transcripts->transcriptAtPosition($this->sessionId, null, max(1, $this->reportedSeq));
            foreach ($this->replayer->replay($snapshot, $this->turnRuns(), $this->toolCalls->waitingForAnswer()) as $update) {
                if ($update instanceof ToolCall && ToolCallStatus::InProgress === $update->status) {
                    // The stream of the model may still announce the call or its arguments: the client has both.
                    $this->toolCalls->announce($update->toolCallId, $update->title);
                    $this->toolCalls->arguments($update->toolCallId, $update->title, []);
                }
                $this->push($update);
            }
            $this->pushContextUsage($snapshot->latestInputTokens);
        } catch (\RuntimeException|\LengthException|\InvalidArgumentException $e) {
            throw new JsonRpcException($this->internalError($e->getMessage()));
        } finally {
            $this->reading = null;
            $reading->complete();
        }
    }

    /**
     * Closes the session and returns once its runtime stopped, which is when another load can take it: its running
     * work is cancelled as session/cancel does, and a pending prompt is answered as cancelled.
     *
     * @throws JsonRpcException when the runtime cannot be stopped or the session cannot be deleted
     */
    public function close(): void
    {
        $this->closing ??= async($this->stopWorkAndRuntime(...));
        $this->closing->await();
    }

    /**
     * Cancels the turn the runtime is running for the session, if any: the one a prompt started, or the one the
     * agent started by itself. One that comes while a prompt is still starting reaches the turn once it runs. A
     * notification carries no failure, so one is logged.
     */
    public function cancel(): void
    {
        if ($this->starting) {
            // The turn is not running yet: the cancel reaches it once it does.
            $this->cancelWhenRunning = true;

            return;
        }

        $this->cancelTurn();
    }

    /**
     * Polls the client once and reports the events of the session to the ACP client, then those of the subagents
     * it was reported to wait for, whose questions the client is asked.
     */
    public function drain(): void
    {
        if (null !== $this->reading) {
            return;
        }
        $reading = new DeferredFuture();
        $this->reading = $reading;

        try {
            // Taken whole before an event is handled. Forgetting a subagent reads its run in the handling, to drop
            // what it reported, and the process client loses an event it buffers for a run while that run's own
            // read is suspended: an event of the session that arrived in that read would never be handled.
            foreach (iterator_to_array($this->client->events($this->sessionId), false) as $event) {
                $this->handle($event);
            }
            // Read once what the session itself said: a subagent whose run ended above is no longer read.
            if ([] !== $this->waitingSubagents) {
                $this->readWaitingSubagents();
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
            $this->reading = null;
            $reading->complete();
        }
    }

    /**
     * Stops the session's runtime. A session that was never prompted is removed rather than left as an empty draft.
     * A temporary session is deleted once its runtime stopped: it ended with the connection of its client, or was
     * closed by it.
     */
    public function shutdown(string $reason = 'The ACP connection closed before the session ended its work.'): void
    {
        $this->stopPolling();
        $this->endPending($this->internalError($reason));

        if (AcpSessionStateEnum::Draft === $this->state) {
            $this->sessionStore->deleteDraft($this->sessionId);

            return;
        }

        $this->client->shutdown();

        // Its controller wrote into the session directory, so it is stopped before the deletion, as `hatfield` ends a
        // temporary session; retention may already have removed one left idle for a day.
        if ($this->temporary) {
            $this->sessionStore->deleteSession($this->sessionId, allowMissing: true);
        }
    }

    private function cancelTurn(): void
    {
        if (!$this->promptPending() && !$this->continuing) {
            return;
        }

        if ($this->promptPending() && !$this->promptSubmitted) {
            // The runtime did not take the message of the prompt yet: it refuses that message because it takes the
            // cancel, and that refusal must not fail the prompt.
            $this->cancelWhileQueued = true;
        }

        try {
            $this->client->cancel($this->sessionId);
        } catch (\Throwable $e) {
            $this->logger->error('acp.session.cancel_failed', $this->logContext('acp.session.cancel_failed', ['exception' => $e]));
        }
    }

    private function stopWorkAndRuntime(): void
    {
        if ($this->turnRuns()) {
            // The run records its cancellation before its processes stop, so a later load finds no turn to go on with.
            $this->turnOver = new DeferredFuture();
            $this->cancelTurn();
            try {
                $this->turnOver->getFuture()->await(new TimeoutCancellation(self::CLOSE_CANCEL_GRACE));
            } catch (CancelledException $e) {
                $this->logger->warning('acp.session.close_cancel_timeout', $this->logContext('acp.session.close_cancel_timeout', ['exception' => $e]));
            }
        }

        $this->stopPolling();
        // A read or a replay in progress ends first: nothing about the session follows the answer to its close.
        $this->awaitReading();
        $turn = $this->turn;
        $this->turn = null;
        $turn?->complete(StopReason::Cancelled);

        try {
            $this->shutdown('The session was closed.');
        } catch (\Throwable $e) {
            // The next close tries again.
            $this->closing = null;

            throw new JsonRpcException($this->internalError($e->getMessage()));
        } finally {
            // Whatever still holds the session finds it over, and a load may take its place even when this failed. A
            // draft that could not be deleted stays one: the next close, or the disconnect, deletes it.
            if (null !== $this->closing || AcpSessionStateEnum::Draft !== $this->state) {
                $this->failure = $this->closingError();
                $this->state = AcpSessionStateEnum::Failed;
            }
        }
    }

    /** Waits for the read of the runtime in progress, or the replay that holds it, to end. */
    private function awaitReading(?Cancellation $cancellation = null): void
    {
        while (null !== ($reading = $this->reading)) {
            $reading->getFuture()->await($cancellation);
        }
    }

    private function start(string $text): void
    {
        $this->sessionStore->promoteDraft($this->sessionId, $text);
        $this->client->start(
            new StartRunRequest(prompt: $text, runId: $this->sessionId, localPromptText: $text, mcpServers: $this->clientMcpServers),
        );
        $this->sessionStore->updateMetadata($this->sessionId, ['run_id' => $this->sessionId, 'prompt' => $text]);
    }

    private function handle(RuntimeEvent $event): void
    {
        // An attached session is ready with everything stored up to that point, which its load replays.
        $readySeq = RuntimeEventTypeEnum::SessionReady->value === $event->type ? $event->payload['canonical_seq'] ?? 0 : 0;
        $this->reportedSeq = max($this->reportedSeq, $event->seq, \is_int($readySeq) ? $readySeq : 0);
        $this->acknowledgeOfferedView($event);

        if (AcpSessionStateEnum::Loading === $this->state) {
            $this->handleWhileLoading($event);

            return;
        }

        // What the runtime reported right before, when that was a notification: it says why a turn starts by itself.
        $notification = $this->lastNotification;
        $text = $event->payload['text'] ?? null;
        $this->lastNotification = RuntimeEventTypeEnum::ModelNotification->value === $event->type && \is_string($text) ? $text : null;

        // A turn whose controller restarted is reported by nobody from here on: it fails rather than wait for
        // an end that does not come. So does a turn whose command, or whose answer, the controller refused.
        // A turn the agent started by itself is one too, though the session is not Running while it runs.
        if (AcpSessionStateEnum::Running === $this->state || $this->continuing) {
            $interrupted = $this->mapper->interruptedTurn($event) ?? $this->mapper->refusedTurnCommand($event);
            if (null !== $interrupted) {
                $this->recordFailureOfATurn($interrupted);

                return;
            }
        }

        if (AcpSessionStateEnum::Failed === $this->state) {
            return;
        }

        if (RuntimeEventTypeEnum::CommandRejected->value === $event->type) {
            // A command the controller refused that strands nothing here, a cancel say, is said in the log as
            // the controller said it.
            $this->logger->warning('acp.session.command_rejected', $this->logContext('acp.session.command_rejected', [
                'command_type' => $event->payload['commandType'] ?? null,
                'reason' => $event->payload['reason'] ?? null,
            ]));
        }

        if (RuntimeEventTypeEnum::TurnStarted->value === $event->type && !$this->promptSubmitted) {
            // A turn runs that is not the prompt's: one the agent started by itself, or one that started after the
            // prompt was sent and before the runtime took its message. Its end is not the end of the prompt. Kept
            // before anything is pushed, since a push waits for the client: a cancel that comes meanwhile is one.
            $firstOfAContinuation = !$this->promptPending() && !$this->continuing;
            $this->continuing = true;
            if ($firstOfAContinuation) {
                // The runtime starts a turn that no prompt asked for, as when background work ended. A run that
                // calls a tool starts such a turn per step: said here for the first one only, with what the
                // runtime gave as the reason right before it.
                $this->push(new Notice(NoticeSeverity::Info, self::CONTINUATION_NOTICE, $notification));
            }
        }

        if (RuntimeEventTypeEnum::UserMessageSubmitted->value === $event->type && $this->promptPending()) {
            // The first message the runtime reports while the prompt is pending is the one it was sent as. It may
            // read otherwise, as the runtime expands a prompt template. What the runtime appends by itself is
            // reported as a notification.
            $this->promptSubmitted = true;
            if ($this->promptLeftOut && null !== $text) {
                $this->promptLeftOut = false;
                $this->push(new UserMessageChunk(new Text($text)));
            }
        }

        // The subagent behind a call of the session may wait for a human: its run is read from here on. The result
        // of the call carries its last state.
        $this->trackSubagent($event->payload['subagent_progress'] ?? null);

        if (RuntimeEventTypeEnum::HumanInputRequested->value === $event->type) {
            $this->ask($event);

            return;
        }

        if (RuntimeEventTypeEnum::HumanInputAnswered->value === $event->type) {
            $questionId = $event->payload['question_id'] ?? null;
            if (\is_string($questionId)) {
                $this->questionAnswered($questionId, $this->sessionId);
            }
        }

        $result = $this->mapper->map($event, $this->toolCalls, $this->stream);
        foreach ($result->updates as $update) {
            $this->push($update);
        }
        if (RuntimeEventTypeEnum::AssistantMessageCompleted->value === $event->type) {
            $this->pushContextUsage((int) ($event->payload['usage']['input_tokens'] ?? 0));
        }

        if (null !== $result->failure) {
            if ($result->refusedFollowUp && $this->cancelWhileQueued) {
                // The runtime refused the message of the prompt because it took the cancel the session asked for:
                // the run it cancels ends the prompt. Said in the log, as the runtime refused it.
                $this->logger->info('acp.session.prompt_refused_by_cancel', $this->logContext('acp.session.prompt_refused_by_cancel', [
                    'reason' => $result->failure->message,
                ]));

                return;
            }

            $this->recordFailureOfATurn($result->failure);
        } elseif (null !== $result->stopReason) {
            // The end of a run is not the end of a prompt whose message was not taken yet while a turn that is
            // not the prompt's ran: the turn of the prompt follows. A cancellation or a failure ends the prompt
            // whenever it comes.
            $held = $this->promptPending() && $this->continuing && !$this->promptSubmitted;
            $this->continuing = false;
            if ($held && StopReason::EndTurn === $result->stopReason) {
                return;
            }

            $this->state = AcpSessionStateEnum::Idle;
            // What the subagents of the turn reported and it did not read is nobody's now that the turn ended:
            // read here and dropped, so that it is not taken for what a run reports once it waits again.
            foreach ($this->waitingSubagents as $subagent) {
                $this->dropWhatSubagentReported($subagent['run'], $subagent['seq']);
            }
            $this->abandonQuestions();
            $turn = $this->turn;
            // The markers of the prompt go with its turn, here and not where the prompt resumes: the rest of
            // what one read holds is handled before that, and a turn the agent starts right after this end
            // must not be taken for the prompt's.
            $this->turn = null;
            $this->promptSubmitted = false;
            $this->cancelWhileQueued = false;
            $turn?->complete($result->stopReason);
            $this->turnIsOver();
        }
    }

    /**
     * While a session loads, the events of its attach are reported like those of a turn; an error about
     * the attach fails the load, and session.ready replays the history.
     */
    private function handleWhileLoading(RuntimeEvent $event): void
    {
        $result = $this->mapper->map($event, $this->toolCalls, $this->stream);
        foreach ($result->updates as $update) {
            $this->push($update);
        }
        if (null !== $result->failure) {
            $this->recordFailure($result->failure);

            return;
        }

        $failure = $this->mapper->attachFailure($event);
        if (null !== $failure) {
            $this->recordFailure($failure);

            return;
        }

        if (RuntimeEventTypeEnum::SessionReady->value === $event->type) {
            $this->replayHistory();
        }
    }

    /**
     * The history view the runtime offers, acknowledged as the attach handshake demands: the runtime reports
     * nothing else until its cut is acknowledged. It offers the view when the session attaches and again
     * whenever the client restarted a controller that crashed, so it is acknowledged in every state.
     */
    private function acknowledgeOfferedView(RuntimeEvent $event): void
    {
        try {
            match ($event->type) {
                RuntimeEventTypeEnum::BootstrapAvailable->value => $this->bootstrapDescriptor = SessionBootstrapDescriptorDTO::fromArray(
                    $event->payload,
                ),
                RuntimeEventTypeEnum::BootstrapEnd->value => $this->client->acknowledgeBootstrap(
                    $this->bootstrapDescriptor?->toArray() ?? [],
                ),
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
            $snapshot = $this->transcripts->transcriptAtPosition($this->sessionId, null);
            foreach ($this->replayer->replay($snapshot) as $update) {
                $this->push($update);
            }
            $this->pushContextUsage($snapshot->latestInputTokens);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            $this->recordFailure($this->internalError($e->getMessage()));

            return;
        }

        $this->state = AcpSessionStateEnum::Idle;
        $loaded = $this->loaded;
        $this->loaded = null;
        $loaded?->complete();
    }

    /**
     * Takes the question of a human_input.requested event: it is asked to the client in the order of the runtime.
     * The event is the session's own, or the one of a subagent's run, which is then named to the client.
     */
    private function ask(RuntimeEvent $event, ?string $subagentName = null): void
    {
        $question = $this->questionMapper->request($event, $event->payload, $this->sessionId, $subagentName);
        if (null === $question) {
            // The event names no question, so there is nothing to answer: the run keeps waiting for its question.
            $this->logger->error('acp.session.question_unanswerable', $this->logContext('acp.session.question_unanswerable'));

            return;
        }

        $this->pendingQuestions[] = ['question' => $question, 'schema' => $event->payload['schema'] ?? null];
        $this->askNext();
    }

    /** The question the runtime waits for, if the client is asked none: the run's other events keep flowing meanwhile. */
    private function askNext(): void
    {
        if (null !== $this->asked || [] === $this->pendingQuestions) {
            return;
        }

        $next = array_shift($this->pendingQuestions);
        $question = $next['question'];
        $this->asked = $question;
        if (null === $question->request) {
            // No ACP request carries this question: the run gets the cancellation instead of an endless wait.
            $this->logger->error('acp.session.question_unsupported', $this->logContext('acp.session.question_unsupported', [
                'question_id' => $question->questionId,
                'run_id' => $question->runId,
                'schema' => $next['schema'],
            ]));
            $this->answer($question, AcpQuestionMapper::CANCELLED_ANSWER);

            return;
        }

        if (!$question->request instanceof RequestPermissionRequest && !$this->capabilities->formElicitation) {
            // ask_human is hidden from such clients at initialize; a question of another source cannot be shown.
            $this->logger->warning('acp.session.question_without_elicitation', $this->logContext('acp.session.question_without_elicitation'));
            $this->answer($question, AcpQuestionMapper::CANCELLED_ANSWER);

            return;
        }

        $this->askClient($question, $question->request);
    }

    /**
     * The runtime applied the answer of the question it was asked: the next one goes to the client. The
     * runtime refuses the answer of any other question, so nothing is asked before that. Says whether the
     * answer was the one of the question with the client.
     */
    private function questionAnswered(string $questionId, string $runId): bool
    {
        if (null === $this->asked || $questionId !== $this->asked->questionId || $runId !== $this->asked->runId) {
            return false;
        }

        $this->asked = null;
        $this->askNext();

        return true;
    }

    /** Asks the client from the question's own fiber, and answers the runtime with what the client answered. */
    private function askClient(AcpPendingQuestion $question, RequestPermissionRequest|Form $request): void
    {
        $cancellation = new DeferredCancellation();
        $this->openQuestions[$question->questionId] = $cancellation;

        async(function () use ($question, $request, $cancellation): void {
            try {
                // The request carries the cancellation itself: an abandoned question leaves no pending request behind.
                $clientRequest = match (true) {
                    $request instanceof RequestPermissionRequest => $this->connection->requestPermission(
                        $request,
                        $cancellation->getCancellation(),
                    ),
                    default => $this->connection->createElicitation($request, $cancellation->getCancellation()),
                };
                $value = $this->questionMapper->answer($question, $clientRequest->await());
            } catch (CancelledException|ConnectionClosedException $e) {
                // The turn or the connection ended, or the subagent that asked: the answer has nowhere to go.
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
            // Nothing else waits for this fiber, and the run waits for an answer it will not get: the turn fails
            // with the error of the answer that could not be delivered.
            $this->logger->error('acp.session.question_failed', $this->logContext('acp.session.question_failed', ['exception' => $e]));
            $this->recordFailureOfATurn($this->internalError($e->getMessage()));
        })->finally(function () use ($question, $cancellation): void {
            // Only while the entry is this request's own. A request taken back is given up after the next
            // question went out, and a question id is not unique: the entry may be that of a request still
            // with the client, which must stay able to be taken back too.
            if (($this->openQuestions[$question->questionId] ?? null) === $cancellation) {
                unset($this->openQuestions[$question->questionId]);
            }
        })->ignore();
    }

    /** Answers the run the question came from: the session's own, or that of a subagent which asked. */
    private function answer(AcpPendingQuestion $question, mixed $value): void
    {
        $this->client->send(
            $question->runId,
            new UserCommand(
                UserCommandTypeEnum::AnswerHuman,
                payload: ['question_id' => $question->questionId, 'answer' => $value],
            ),
        );
    }

    /** @throws JsonRpcException when the session failed earlier or is busy */
    private function assertCanPrompt(): void
    {
        if (null !== $this->closing) {
            throw new JsonRpcException($this->closingError());
        }
        if (AcpSessionStateEnum::Failed === $this->state) {
            throw new JsonRpcException($this->failure ?? $this->internalError('The session failed.'));
        }
        if ($this->isolated && $this->prompted) {
            // Refused before anything reaches the runtime: the one prompt is the whole of what its model receives.
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('Session "%s" is isolated and takes one prompt, which it was given already.', $this->sessionId)));
        }
        // A prompt that is starting its turn has the session as one that runs it.
        $state = $this->starting ? AcpSessionStateEnum::Running : $this->state;
        if (AcpSessionStateEnum::Running === $state || AcpSessionStateEnum::Loading === $state) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('Session "%s" is %s and cannot take a prompt now.', $this->sessionId, $state->value)));
        }
    }

    /**
     * Makes the session refuse further work with the original error and gives it to every pending
     * call. Returns it so the caller can raise it as the answer to the request it is handling.
     */
    private function recordFailure(Error $error): Error
    {
        if (AcpSessionStateEnum::Failed === $this->state) {
            // Failed already: the session keeps the error it failed with, and its runtime is being stopped.
            return $this->failure ?? $error;
        }

        $this->failure = $error;
        $this->state = AcpSessionStateEnum::Failed;
        $this->stopPolling();
        $this->endPending($error);

        // A failed session takes no further work, so its runtime is stopped. Deferred out of the read that found
        // the failure: a failure may be recorded while the client's events are being read.
        EventLoop::defer(function (): void {
            try {
                $this->client->shutdown();
            } catch (\Throwable $e) {
                $this->logger->error('acp.session_shutdown_failed', $this->logContext('acp.session_shutdown_failed', ['exception' => $e]));
            }
        });

        return $error;
    }

    /**
     * Records a failure of a turn with the error as it was given, by the runtime or met in the answer of a
     * question. While no prompt is pending, no prompt would carry the error to the client: it is said here
     * first, as the end of a run is. A prompt carries it, and a session that failed already was told: neither
     * hears it twice.
     */
    private function recordFailureOfATurn(Error $error): void
    {
        if (!$this->promptPending() && AcpSessionStateEnum::Failed !== $this->state) {
            $this->push(new Notice(NoticeSeverity::Error, self::FAILED_CONTINUATION_NOTICE, $error->message));
        }
        $this->recordFailure($error);
    }

    /**
     * Ends the pending turn and load with the error, abandons every question the runtime waits for, and forgets
     * a turn the agent started by itself: the session fails or ends, and takes no more work.
     */
    private function endPending(Error $error): void
    {
        $this->continuing = false;
        $this->abandonQuestions();

        $turn = $this->turn;
        $this->turn = null;
        $turn?->error(new JsonRpcException($error));

        $loaded = $this->loaded;
        $this->loaded = null;
        $loaded?->error(new JsonRpcException($error));
    }

    /**
     * Leaves every question of the turn without an answer: the client is asked none anymore, and the request
     * of the one it was asked is cancelled. The subagents the turn waited for are forgotten with it, and their
     * runs are not observed anymore: none outlives the run it was started by. What they reported and the turn
     * did not read is dropped before the turn ends; a session that fails or closes drops nothing, since it
     * takes no turn that could read it.
     */
    private function abandonQuestions(): void
    {
        $open = $this->openQuestions;
        $this->openQuestions = [];
        $this->pendingQuestions = [];
        $this->asked = null;
        foreach ($this->waitingSubagents as $subagent) {
            $this->client->endObservingChildRun($subagent['run']);
        }
        $this->waitingSubagents = [];
        foreach ($open as $cancellation) {
            $cancellation->cancel();
        }
    }

    /**
     * Reads what the run of a subagent reported since the sequence given, and drops it. The process client keeps
     * the question of a run until the run is read, so what the session did not read when it forgot the subagent
     * would be found by the next read of that run: when a run is resumed under the same id and waits again, the
     * question of its run before would be asked first, and the runtime ignores its answer without a word, so
     * the question behind it would never be asked. A run that cannot be read fails no turn: nothing waits for it.
     */
    private function dropWhatSubagentReported(string $runId, int $since): void
    {
        try {
            foreach ($this->client->events($runId, $since) as $event) {
                $since = max($since, $event->seq);
            }
        } catch (\Throwable $e) {
            $this->logger->error('acp.session.subagent_poll_failed', $this->logContext('acp.session.subagent_poll_failed', [
                'exception' => $e,
                'run_id' => $runId,
            ]));
        }

        $this->forgottenSubagents[$runId] = $since;
    }

    /**
     * What the run of the session reported about the subagent behind one of its calls. One reported as waiting
     * for a human is read from here on, for its question; one reported as ended is forgotten, what its run
     * reported and the session did not read is dropped, and what it asked is withdrawn, since nothing answers it
     * anymore.
     */
    private function trackSubagent(mixed $progress): void
    {
        $runId = $progress['agent_run_id'] ?? null;
        // The status is that of the run of the subagent, in the words the runtime gives its run statuses.
        $reported = $progress['status'] ?? null;
        $status = \is_string($reported) ? RunStatus::tryFrom($reported) : null;
        if (null === $status || !\is_string($runId) || '' === $runId || $this->sessionId === $runId) {
            return;
        }

        if (RunStatus::WaitingHuman === $status) {
            if (!isset($this->waitingSubagents[$runId])) {
                // The process client keeps what another run reported, beyond its questions and answers, only
                // while the run is observed, and the refusal of an answer the runtime reports is such an event.
                $this->client->beginObservingChildRun($runId);
            }
            $name = $progress['agent_name'] ?? null;
            $this->waitingSubagents[$runId] = [
                'run' => $runId,
                'name' => \is_string($name) && '' !== $name ? $name : null,
                // The run may have waited in an earlier turn: a client that gives what a run reported after a
                // sequence is read on from where that turn's last read of it ended.
                'seq' => $this->waitingSubagents[$runId]['seq'] ?? $this->forgottenSubagents[$runId] ?? 0,
                'unreadable' => $this->waitingSubagents[$runId]['unreadable'] ?? false,
            ];

            return;
        }

        if ($status->isTerminal() && isset($this->waitingSubagents[$runId])) {
            $this->dropWhatSubagentReported($runId, $this->waitingSubagents[$runId]['seq']);
            unset($this->waitingSubagents[$runId]);
            $this->client->endObservingChildRun($runId);
            $this->withdrawQuestionsOf($runId, $status->value);
        }
    }

    /**
     * Reads each subagent the run of the session reported as waiting; a failing read is logged until one works.
     * Only the read is guarded: what was read is the session's to handle as its own events are, so that a
     * question which was read is never lost behind the cursor, and an answer which cannot be handed over ends
     * the turn as the answer to a question of the session itself does.
     *
     * @throws \Throwable From taking what a subagent's run reported
     */
    private function readWaitingSubagents(): void
    {
        foreach ($this->waitingSubagents as $runId => $subagent) {
            try {
                $events = iterator_to_array($this->client->events($subagent['run'], $subagent['seq']), false);
            } catch (\Throwable $e) {
                // The subagent's run cannot be read for now: said once until a read works again, and read again
                // on the next poll. Its question is not asked meanwhile, and the turn is not failed by it.
                if (!$subagent['unreadable']) {
                    $this->waitingSubagents[$runId]['unreadable'] = true;
                    $this->logger->error('acp.session.subagent_poll_failed', $this->logContext('acp.session.subagent_poll_failed', [
                        'exception' => $e,
                        'run_id' => $subagent['run'],
                    ]));
                }

                continue;
            }

            $this->waitingSubagents[$runId]['unreadable'] = false;
            $this->takeQuestionsOf($subagent['run'], $events);

            if (AcpSessionStateEnum::Failed === $this->state) {
                // The turn failed on what that run reported: nothing is asked for the others anymore.
                return;
            }
        }
    }

    /**
     * Takes what a subagent's run reported since the read before. A question it raised goes to the client in the
     * order of its run, and one its run reports as answered ends the wait for that answer. A question id is not
     * unique in a run: two requests that share one are two questions.
     *
     * @param list<RuntimeEvent> $events What the run reported since the read before, in its order
     */
    private function takeQuestionsOf(string $runId, array $events): void
    {
        /** @var list<RuntimeEvent> $raised What the run raised in this read, in its order */
        $raised = [];
        foreach ($events as $event) {
            if ($event->seq > $this->waitingSubagents[$runId]['seq']) {
                $this->waitingSubagents[$runId]['seq'] = $event->seq;
            }

            // The answer the session gave to that run was refused: the run keeps waiting for it, so the turn
            // ends here with the reason, as it does for a question of the session itself.
            $refused = $this->mapper->refusedAnswerOfAnotherRun($event);
            if (null !== $refused) {
                $this->recordFailureOfATurn($refused);

                return;
            }

            $questionId = $event->payload['question_id'] ?? null;
            if (!\is_string($questionId) || '' === $questionId) {
                continue;
            }
            if (RuntimeEventTypeEnum::HumanInputRequested->value === $event->type) {
                $raised[] = $event;

                continue;
            }
            if (RuntimeEventTypeEnum::HumanInputAnswered->value === $event->type && !$this->questionAnswered($questionId, $runId)) {
                // The run answered a request raised in this read, which never reached the client: that one is
                // gone, and no other one with that id. One raised behind the question with the client stays.
                $raised = self::withoutFirstOf($raised, $questionId);
            }
        }

        foreach ($raised as $event) {
            $this->ask($event, $this->waitingSubagents[$runId]['name']);
        }
    }

    /**
     * @param list<RuntimeEvent> $raised What a run raised, in its order
     *
     * @return list<RuntimeEvent> The same without the first request raised with that question id
     */
    private static function withoutFirstOf(array $raised, string $questionId): array
    {
        foreach ($raised as $index => $event) {
            if ($questionId === ($event->payload['question_id'] ?? null)) {
                unset($raised[$index]);

                return array_values($raised);
            }
        }

        return $raised;
    }

    /**
     * Leaves the questions of a subagent without an answer: its run ended, so nothing can answer them anymore.
     * None of them is asked to the client, the one it was asked is taken back, and a question of another run
     * goes to it.
     */
    private function withdrawQuestionsOf(string $runId, string $status): void
    {
        $pending = [];
        foreach ($this->pendingQuestions as $entry) {
            if ($runId === $entry['question']->runId) {
                $this->logWithdrawn($entry['question'], $runId, $status);
                continue;
            }
            $pending[] = $entry;
        }
        $this->pendingQuestions = $pending;

        if (null === $this->asked || $runId !== $this->asked->runId) {
            return;
        }

        $this->logWithdrawn($this->asked, $runId, $status);
        $questionId = $this->asked->questionId;
        $this->asked = null;
        // A question no ACP request carries is asked with the client never holding a request.
        ($this->openQuestions[$questionId] ?? null)?->cancel();
        unset($this->openQuestions[$questionId]);
        $this->askNext();
    }

    private function logWithdrawn(AcpPendingQuestion $question, string $runId, string $status): void
    {
        $this->logger->info('acp.session.question_withdrawn', $this->logContext('acp.session.question_withdrawn', [
            'question_id' => $question->questionId,
            'run_id' => $runId,
            'subagent_status' => $status,
        ]));
    }

    private function push(SessionUpdate $update): void
    {
        if ($update instanceof Notice && !$this->capabilities->notices) {
            // The client cannot show notices: what one says is the text of the agent for it.
            $update = AcpEventUpdateMapper::noticeAsAgentText($update);
        }
        $this->connection->sessionUpdate(new SessionNotification($this->sessionId, $update));
    }

    /**
     * Tells the client how full the context window is, with the numbers of the terminal's footer: the input tokens
     * of the last model answer and the window of the model the session has selected. Unknown numbers are not told.
     */
    private function pushContextUsage(int $latestInputTokens): void
    {
        try {
            $window = $latestInputTokens > 0 ? $this->modelResolver->getCurrentContextWindow($this->sessionId) : 0;
        } catch (\Throwable $e) {
            // The database is read here, and a turn or a load must not fail over what only informs the client.
            $this->logger->warning('acp.session.context_window_unreadable', $this->logContext('acp.session.context_window_unreadable', ['exception' => $e]));

            return;
        }
        if ($window > 0) {
            $this->push(new UsageUpdate($latestInputTokens, $window));
        }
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
        // Nothing reports the end of a turn anymore.
        $this->turnIsOver();
    }

    private function turnIsOver(): void
    {
        $over = $this->turnOver;
        $this->turnOver = null;
        $over?->complete();
    }

    /** Whether a prompt waits for the end of its turn. */
    private function promptPending(): bool
    {
        return null !== $this->turn;
    }

    /** Whether a turn runs, also one whose prompt request was cancelled and which the runtime did not end yet. */
    private function turnRuns(): bool
    {
        return AcpSessionStateEnum::Running === $this->state || $this->continuing;
    }

    private function closingError(): Error
    {
        return new Error(ErrorCode::InvalidParams, \sprintf('Session "%s" is closed. Load it again to continue.', $this->sessionId));
    }

    /**
     * @param list<array<string, mixed>> $servers
     *
     * @return array<string, array<string, mixed>>
     */
    private static function byName(array $servers): array
    {
        $byName = [];
        foreach ($servers as $server) {
            foreach (['env', 'headers'] as $map) {
                if (isset($server[$map])) {
                    ksort($server[$map], \SORT_STRING);
                }
            }
            $byName[$server['name']] = $server;
        }
        ksort($byName, \SORT_STRING);

        return $byName;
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

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Support;

use Amp\Cancellation;
use Amp\DeferredFuture;
use Amp\Future;
use Amp\TimeoutCancellation;
use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Cancelled;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Selected;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate;

/**
 * The ACP client of the process tests: keeps what the agent reported and answers its questions from a script.
 *
 * A permission request is answered with the next option id of the script, then with the standing answer when one
 * is set, or cancelled when there is neither, unless the scenario holds the request to answer it itself while the
 * turn waits; an elicitation with the next response of its script, or cancelled likewise.
 */
final class AcpTestClient extends Client
{
    /** Safety cap for the wait on a report the scenario expects; the report itself synchronizes. */
    private const float REPORT_TIMEOUT = 120.0;

    /** @var list<RequestPermissionRequest> */
    public array $permissionRequests = [];

    /** @var list<CreateElicitationRequest> */
    public array $elicitationRequests = [];

    /** @var list<string> Option ids selected, in the order the permission requests arrive */
    public array $permissionAnswers = [];

    /** The option every permission request is answered with once the script is used up; null cancels the request then. */
    public ?string $standingPermissionAnswer = null;

    /** When true, a permission request is not answered by the script: it waits for answerHeldPermission(). */
    public bool $holdPermissionRequests = false;

    /** @var list<CreateElicitationResponse> Answers, in the order the elicitations arrive */
    public array $elicitationAnswers = [];

    /** @var list<array{RequestPermissionRequest, DeferredFuture<RequestPermissionResponse>}> Held for the scenario to answer */
    private array $heldPermissions = [];

    /** Completed when a permission request is held: what a scenario waits on to act while the turn waits */
    private ?DeferredFuture $permissionHeld = null;

    /** @var list<SessionNotification> In arrival order */
    private array $notifications = [];

    /** @var list<array{string, callable, DeferredFuture}> Waits on a report of a session that did not arrive yet */
    private array $waits = [];

    public function sessionUpdate(SessionNotification $notification): void
    {
        $this->notifications[] = $notification;

        foreach ($this->waits as $index => [$sessionId, $predicate, $deferred]) {
            if ($sessionId === $notification->sessionId && $predicate($notification->update)) {
                unset($this->waits[$index]);
                $deferred->complete($notification->update);
            }
        }
    }

    public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
    {
        $this->permissionRequests[] = $request;

        if ($this->holdPermissionRequests) {
            // The connection runs this handler in its own fiber: waiting here holds the turn until the scenario answers.
            $held = new DeferredFuture();
            $this->heldPermissions[] = [$request, $held];
            $this->permissionHeld?->complete();
            $this->permissionHeld = null;

            return $held->getFuture()->await($cancellation);
        }

        $optionId = array_shift($this->permissionAnswers) ?? $this->standingPermissionAnswer;

        return new RequestPermissionResponse(null === $optionId ? new Cancelled() : new Selected($optionId));
    }

    /** @return RequestPermissionRequest The request held the longest, once there is one: the turn is waiting on it then */
    public function awaitHeldPermission(): RequestPermissionRequest
    {
        if ([] === $this->heldPermissions) {
            // Safety cap only: the request itself completes the wait.
            ($this->permissionHeld ??= new DeferredFuture())->getFuture()->await(new TimeoutCancellation(self::REPORT_TIMEOUT));
        }

        return $this->heldPermissions[0][0];
    }

    /** Answers the permission request held the longest with the option a script would have selected. */
    public function answerHeldPermission(string $optionId): void
    {
        [, $held] = array_shift($this->heldPermissions) ?? throw new \LogicException('No permission request is held.');
        $held->complete(new RequestPermissionResponse(new Selected($optionId)));
    }

    public function createElicitation(CreateElicitationRequest $request, Cancellation $cancellation): CreateElicitationResponse
    {
        $this->elicitationRequests[] = $request;

        return array_shift($this->elicitationAnswers) ?? new CreateElicitationResponse\Cancel();
    }

    public function notificationCount(): int
    {
        return \count($this->notifications);
    }

    /** @return list<string> The session every report names, in arrival order: what says whether one reached another session */
    public function reportedSessionIds(): array
    {
        return array_map(static fn (SessionNotification $notification): string => $notification->sessionId, $this->notifications);
    }

    /** @return list<SessionUpdate> What the agent reported for the session, in arrival order */
    public function updatesFor(string $sessionId): array
    {
        $updates = [];
        foreach ($this->notifications as $notification) {
            if ($notification->sessionId === $sessionId) {
                $updates[] = $notification->update;
            }
        }

        return $updates;
    }

    /**
     * The first report of the session that satisfies the predicate: the one already at hand, or the next to arrive.
     *
     * @param callable(SessionUpdate): bool $predicate
     */
    public function awaitUpdate(string $sessionId, callable $predicate): SessionUpdate
    {
        return $this->whenUpdate($sessionId, $predicate)->await(new TimeoutCancellation(self::REPORT_TIMEOUT));
    }

    /**
     * The first report of the session that satisfies the predicate, as a future: the one already at hand completes
     * at once, the next to arrive completes when it does. Lets a scenario wait for a report and for the end of the
     * turn at once.
     *
     * @param callable(SessionUpdate): bool $predicate
     */
    public function whenUpdate(string $sessionId, callable $predicate): Future
    {
        foreach ($this->notifications as $notification) {
            if ($sessionId === $notification->sessionId && $predicate($notification->update)) {
                return Future::complete($notification->update);
            }
        }

        $deferred = new DeferredFuture();
        $this->waits[] = [$sessionId, $predicate, $deferred];

        return $deferred->getFuture();
    }

    public function forgetUpdates(): void
    {
        $this->notifications = [];
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\Tui\Runtime;

/**
 * Per-iteration session-end dispatcher.
 *
 * Analogous to {@see TuiTickDispatcher}: a subscriber list so several
 * listener registrars can clean up when the session ends (quit, switch or
 * reload) without overwriting one another.
 *
 * InteractiveMode creates a fresh dispatcher each loop iteration so
 * stale subscriptions never leak across sessions.  Subscribers are
 * registered during {@see TuiListenerRegistrar::register()} and
 * called when the session's event loop has exited.
 */
final class TuiSessionLifecycleDispatcher
{
    /** @var list<callable(): void> */
    private array $subscribers = [];

    /**
     * Register a session-end handler.
     *
     * Handlers are called in registration order when
     * {@see dispatchSessionEnded()} is invoked.
     *
     * @param callable(): void $handler
     */
    public function subscribe(callable $handler): void
    {
        $this->subscribers[] = $handler;
    }

    /**
     * Call every registered session-end handler.
     *
     * Subscriber exceptions propagate immediately — later subscribers
     * are NOT called after a throw.  It is the subscriber's
     * responsibility to catch exceptions internally for local
     * degradation; otherwise the error surfaces as a TUI error and
     * short-circuits remaining handlers.
     */
    public function dispatchSessionEnded(): void
    {
        foreach ($this->subscribers as $subscriber) {
            $subscriber();
        }
    }
}

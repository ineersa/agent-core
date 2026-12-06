<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\EventListener;

use Ineersa\CodingAgent\Runtime\Contract\RuntimeErrorCaptureConfig;
use Ineersa\CodingAgent\Runtime\Protocol\JsonlCodec;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleSignalEvent;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Last-resort Symfony Console exception boundary.
 *
 * This subscriber fires for exceptions that escape all application-level
 * callback boundaries (Revolt callbacks, TUI listeners, controller event
 * loop). In a well-structured application, this should be rare — most
 * exceptions are caught earlier by RuntimeExceptionBoundary at individual
 * callback/runtime boundaries.
 *
 * When this subscriber fires, Symfony Console has already caught the
 * exception from doRunCommand() and dispatched ConsoleEvents::ERROR.
 * Returning from this listener does NOT resume the command or recover
 * the event loop — Symfony still owns the original error and will render
 * it to stderr with exit code 1 unless a listener explicitly marks it
 * handled by calling $event->setExitCode(0).
 *
 * Behavior:
 *
 * HATFIELD_CAPTURE_ERRORS=0 (test/CI mode):
 *   Rethrows the original exception so test harnesses see a loud,
 *   distinguishable crash.
 *
 * HATFIELD_CAPTURE_ERRORS=1 (default, user-facing mode):
 *   In controller mode: emits a protocol.error JSONL on stdout
 *   as a final best-effort notification before Symfony exits non-zero.
 *   Logs the exception for diagnostics.
 *
 * On a signal in controller mode:
 *   Symfony Console's signal handler exits the process and PHP flushes open
 *   output buffers to stdout, which is the controller's JSONL event stream.
 *   Open output buffers are discarded first. This runs inside the signal
 *   handler, so it must stay free of work that can fail or block.
 */
final class ConsoleErrorSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly RuntimeErrorCaptureConfig $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function onConsoleError(ConsoleErrorEvent $event): void
    {
        $exception = $event->getError();
        $command = $event->getCommand();
        $commandName = $command?->getName();

        if (!$this->config->captureErrors) {
            $this->logger->notice(
                'Error capture disabled — rethrowing console exception',
                ['exception' => $exception],
            );

            throw $exception;
        }

        // Last-resort: in controller mode, try to emit a final
        // protocol.error so the TUI/controller client sees the failure
        // before the process exits. This only fires when exceptions escape
        // all RuntimeExceptionBoundary boundaries.
        if ($this->isControllerInvocation($command, $event->getInput())) {
            $this->emitControllerError($exception);
        }

        $this->logger->error('Unhandled console exception (last-resort)', [
            'exception' => $exception,
            'command' => $commandName,
        ]);
    }

    /**
     * While the controller starts, Symfony Console's signal handler owns the
     * signals and exits the process; only once the event loop runs does the
     * controller stop gracefully. Vendor code can have an output buffer open
     * at that moment (the event loop's startup probe captures phpinfo() in
     * one), and PHP flushes open buffers to stdout on exit. Protocol frames
     * never go through output buffers, so every open buffer holds
     * non-protocol output only.
     */
    public function onConsoleSignal(ConsoleSignalEvent $event): void
    {
        if (!$this->isControllerInvocation($event->getCommand(), $event->getInput())) {
            return;
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
    }

    /**
     * @return array<string, string|array{0: string, 1: int}|list<array{0: string, 1?: int}>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::ERROR => ['onConsoleError', 0],
            ConsoleEvents::SIGNAL => ['onConsoleSignal', 0],
        ];
    }

    private function isControllerInvocation(?Command $command, InputInterface $input): bool
    {
        return 'agent' === $command?->getName() && $input->hasParameterOption('--controller');
    }

    private function emitControllerError(\Throwable $exception): void
    {
        try {
            $event = new RuntimeEvent(
                type: 'protocol.error',
                runId: '',
                seq: 0,
                payload: [
                    'error' => 'Unhandled exception in controller mode: '.$exception->getMessage(),
                    'exception_class' => $exception::class,
                ],
            );

            fwrite(\STDOUT, JsonlCodec::encodeEvent($event)."\n");
            fflush(\STDOUT);
        } catch (\Throwable $emitError) {
            $this->logger->error('Failed to emit protocol.error in controller mode', [
                'exception' => $emitError,
            ]);
        }
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Contract;

use Psr\Log\LoggerInterface;

/**
 * Top-level exception boundary for callback/runtime entry points.
 *
 * Individual listeners and controllers do not check RuntimeErrorCaptureConfig
 * directly — they use this boundary instead.
 *
 * Usage in a catch block:
 *
 *   try {
 *       $client->cancel($runId);
 *   } catch (\Throwable $e) {
 *       $this->boundary->catch($e, 'cancel_listener.cancel_command_failed', [
 *           'run_id' => $runId,
 *       ]);
 *       // If we reach here, capture mode is enabled.
 *       // Proceed with user-visible recovery (TUI error block, etc.).
 *   }
 *
 * The boundary owns the HATFIELD_CAPTURE_ERRORS decision: capture=0 rethrows
 * the original exception; capture=1 logs it with structured context and
 * returns so the caller can surface the error to the user. TUI-visible error
 * rendering stays with callers that have access to TuiSessionState/ChatScreen.
 *
 * The operation string is a dot-separated identifier that pinpoints
 * the boundary site, e.g.:
 *   - cancel_listener.cancel_command_failed
 *   - runtime_event_poller.poll_failed
 *   - headless_controller.event_drain_failed
 *   - headless_controller.command_dispatch_failed
 *   - headless_controller.llm_stdout_protocol_error
 */
final readonly class RuntimeExceptionBoundary
{
    public function __construct(
        private RuntimeErrorCaptureConfig $config,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Catch a Throwable at a top-level callback boundary.
     *
     * @param array<string, mixed> $context
     *
     * @throws \Throwable The original exception when capture is disabled
     */
    public function catch(\Throwable $e, string $operation, array $context = []): void
    {
        if (!$this->config->captureErrors) {
            throw $e;
        }

        $this->logger->error('Runtime exception at boundary', [
            'operation' => $operation,
            'exception' => $e,
            'run_id' => isset($context['run_id']) && \is_string($context['run_id']) ? $context['run_id'] : null,
            'context' => $context,
        ]);
    }
}

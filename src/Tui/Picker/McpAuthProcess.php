<?php

declare(strict_types=1);

namespace Ineersa\Tui\Picker;

use Ineersa\CodingAgent\Mcp\Auth\McpOAuthDiagnostic;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Symfony\Component\Process\Process;

/** Owns exactly one interactive CLI child for the lifetime of the picker session. */
final class McpAuthProcess
{
    private const MAX_OUTPUT_BYTES = 65536;
    public private(set) ?string $url = null;

    private ?Process $child = null;
    private string $buffer = '';
    private ?string $message = null;
    private bool $success = false;

    public function __construct(private readonly RuntimeProcessConfig $runtime)
    {
    }

    public function start(string $server): void
    {
        if (null !== $this->child) {
            throw new \LogicException('MCP authentication is already pending.');
        }
        if (\function_exists('posix_geteuid') && 0 === posix_geteuid()) {
            throw new \RuntimeException('Cannot start a cancellable MCP authentication process as root.');
        }
        $process = new Process(
            [...$this->runtime->executableCommand(), 'mcp:auth', '--machine-output', '--no-interaction', '--', $server],
            $this->runtime->runtimeCwd(),
            ['HATFIELD_SESSION_ID' => false],
            timeout: null,
        );
        $process->start();
        $this->child = $process;
    }

    /** @return array{success: bool, message: string}|null */
    public function poll(): ?array
    {
        $child = $this->child;
        if (null === $child) {
            return null;
        }
        $running = $child->isRunning();
        $this->buffer .= $child->getIncrementalOutput();
        $child->clearOutput();
        // The SDK's human fallback can contain the URL. Never consume it as a diagnostic.
        $child->clearErrorOutput();
        if (\strlen($this->buffer) > self::MAX_OUTPUT_BYTES) {
            $this->cancel();

            return ['success' => false, 'message' => 'MCP authentication produced oversized output.'];
        }
        while (false !== $end = strpos($this->buffer, "\n")) {
            $event = json_decode(substr($this->buffer, 0, $end), true);
            $this->buffer = substr($this->buffer, $end + 1);
            if ('authorization_url' === ($event['type'] ?? null) && \is_string($event['url'] ?? null)) {
                $this->url = $event['url'];
            } elseif ('result' === ($event['type'] ?? null) && \is_string($event['message'] ?? null)) {
                $this->message = McpOAuthDiagnostic::terminalText(McpOAuthDiagnostic::sanitize($event['message']));
                $this->success = true === ($event['success'] ?? null);
            }
        }
        if ($running) {
            return null;
        }
        $result = [
            'success' => $this->success && $child->isSuccessful(),
            'message' => $this->message ?? \sprintf('MCP authentication exited without a result (exit code %s).', $child->getExitCode() ?? 'unknown'),
        ];
        $this->cancel();

        return $result;
    }

    public function cancel(): void
    {
        $child = $this->child;
        $this->child = null;
        $this->url = null;
        $this->buffer = '';
        $this->message = null;
        $this->success = false;
        $child?->stop(0, 15 /* SIGTERM */);
    }
}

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
    private int $terminationStage = 0;
    private string $stderr = '';
    private ?McpOAuthDiagnostic $diagnostic = null;
    private string $buffer = '';
    private ?string $message = null;
    private bool $success = false;

    public function __construct(private readonly RuntimeProcessConfig $runtime)
    {
    }

    public function start(string $server, bool $clear = false, ?string $secret = null): void
    {
        if (null !== $this->child) {
            throw new \LogicException('MCP authentication is already pending.');
        }
        if (\function_exists('posix_geteuid') && 0 === posix_geteuid()) {
            throw new \RuntimeException('Cannot start a cancellable MCP authentication process as root.');
        }
        $process = new Process(
            [...$this->runtime->executableCommand(), $clear ? 'mcp:logout' : 'mcp:auth', '--machine-output', '--no-interaction', '--', $server],
            $this->runtime->runtimeCwd(),
            ['HATFIELD_SESSION_ID' => false, 'SHELL_VERBOSITY' => '0'],
            timeout: null,
        );
        $process->start();
        $this->diagnostic = new McpOAuthDiagnostic();
        $this->diagnostic->observe($secret);
        $this->child = $process;
    }

    /** @return array{success: bool, message: string, missingResult?: bool}|null */
    public function poll(): ?array
    {
        $child = $this->child;
        if (null === $child) {
            return null;
        }
        $running = $child->isRunning();
        $this->buffer .= $child->getIncrementalOutput();
        $child->clearOutput();
        // Stderr is only a diagnostic fallback for a child that emitted no result.
        $this->stderr = substr($this->stderr.$child->getIncrementalErrorOutput(), -self::MAX_OUTPUT_BYTES);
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
                $this->diagnostic?->observe($this->url);
                parse_str((string) parse_url($this->url, \PHP_URL_QUERY), $query);
                foreach (['state', 'code', 'code_challenge', 'code_verifier', 'client_secret', 'access_token', 'refresh_token', 'id_token'] as $key) {
                    if (\is_string($query[$key] ?? null)) {
                        $this->diagnostic?->observe($query[$key]);
                    }
                }
            } elseif ('result' === ($event['type'] ?? null) && \is_string($event['message'] ?? null)) {
                $this->message = McpOAuthDiagnostic::terminalText(McpOAuthDiagnostic::sanitize($event['message']));
                $this->success = true === ($event['success'] ?? null);
            }
        }
        if ($running) {
            return null;
        }
        $stderr = trim($this->diagnostic?->redact($this->stderr) ?? '');
        $fallback = null === $this->message;
        $result = [
            'success' => $this->success && $child->isSuccessful(),
            'message' => $this->message ?? ('' !== $stderr ? McpOAuthDiagnostic::terminalText($stderr) : \sprintf('MCP credential operation exited without a result (exit code %s).', $child->getExitCode() ?? 'unknown')),
            'missingResult' => $fallback,
        ];
        $this->cancel();

        return $result;
    }

    public function requestCancellation(): void
    {
        $this->url = null;
        if (null !== $this->child && 0 === $this->terminationStage) {
            $this->terminationStage = 1;
            $this->signalRunningChild(15);
        }
    }

    public function advanceCancellation(): void
    {
        if (null === $this->child || 0 === $this->terminationStage) {
            return;
        }
        if (!$this->child->isRunning()) {
            $this->cancel();
        } elseif (1 === $this->terminationStage) {
            $this->signalRunningChild(9);
            $this->terminationStage = 2;
        }
    }

    public function cancel(): void
    {
        $child = $this->child;
        $this->child = null;
        $this->terminationStage = 0;
        $this->url = null;
        $this->stderr = '';
        $this->diagnostic = null;
        $this->buffer = '';
        $this->message = null;
        $this->success = false;
        $child?->stop(0);
    }

    private function signalRunningChild(int $signal): void
    {
        $child = $this->child;
        if (null === $child) {
            return;
        }
        try {
            $child->signal($signal);
        } catch (\Throwable $error) {
            if ($child->isRunning()) {
                throw $error;
            }
            // Symfony can throw when the owned child exits before signal delivery.
            $this->cancel();
        }
    }
}

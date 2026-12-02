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
            return $this->rejectOutput('MCP credential operation produced oversized output.');
        }
        while (false !== $end = strpos($this->buffer, "\n")) {
            $event = json_decode(substr($this->buffer, 0, $end), true);
            $this->buffer = substr($this->buffer, $end + 1);
            if ('authorization_url' === ($event['type'] ?? null) && \is_string($event['url'] ?? null)) {
                $this->url = $event['url'];
                $this->diagnostic?->observeAuthorizationUrl($this->url);
                parse_str((string) parse_url($this->url, \PHP_URL_QUERY), $query);
                foreach (['state', 'code', 'code_challenge', 'code_verifier', 'client_secret', 'access_token', 'refresh_token', 'id_token'] as $key) {
                    if (\is_string($query[$key] ?? null)) {
                        $this->diagnostic?->observe($query[$key]);
                    }
                }
            } elseif ('result' === ($event['type'] ?? null) && \is_string($event['message'] ?? null)) {
                $this->message = $event['message'];
                $this->success = true === ($event['success'] ?? null);
            } else {
                return $this->rejectOutput('MCP credential operation produced an invalid machine event.');
            }
        }
        if ($running) {
            return null;
        }
        $stderr = trim($this->diagnostic?->redact($this->stderr) ?? '');
        $fallback = null === $this->message;
        $exitError = \sprintf('MCP credential operation exit code: %s.', $child->getExitCode() ?? 'unknown');
        $message = null === $this->message ? ('' !== $stderr ? $stderr : $exitError) : ($this->diagnostic?->redact($this->message) ?? $this->message);
        if ($this->success && !$child->isSuccessful()) {
            $message = $exitError.' '.$message;
        }
        $result = [
            'success' => $this->success && $child->isSuccessful(),
            'message' => McpOAuthDiagnostic::terminalText($message),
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
            if ($this->child->isRunning()) {
                $this->signalRunningChild(15);
            }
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

    /** @return array{success: bool, message: string, missingResult?: bool}|null */
    public function pollCompleted(): ?array
    {
        return null !== $this->child && !$this->child->isRunning() ? $this->poll() : null;
    }

    /** @return array{success: bool, message: string} */
    private function rejectOutput(string $message): array
    {
        $this->buffer = '';
        $this->requestCancellation();

        return ['success' => false, 'message' => $message];
    }

    private function signalRunningChild(int $signal): void
    {
        $this->child?->signal($signal);
    }
}

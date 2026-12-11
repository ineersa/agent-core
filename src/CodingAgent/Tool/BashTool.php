<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Tool\Exception\MalformedToolResultException;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\CodingAgent\Config\BashToolConfig;
use Ineersa\CodingAgent\Entity\BackgroundProcessStatusEnum;
use Ineersa\CodingAgent\Session\SessionScratchDirectory;
use Ineersa\CodingAgent\Tool\Arguments\BashArgumentsDTO;
use Ineersa\CodingAgent\Tool\BackgroundProcess\BashLogWriter;
use Ineersa\CodingAgent\Tool\BackgroundProcess\DTO\NativeBashObservationDTO;
use Ineersa\CodingAgent\Tool\BackgroundProcess\LogTailResult;
use Ineersa\CodingAgent\Tool\Cli\HatfieldCliCommand;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeCancellationToken;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeReplyTransportFactory;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;

use function Amp\delay;

/**
 * Execute a shell command with foreground supervision via BackgroundProcessManager.
 *
 * Bash owns native execution, replay evidence and background metadata. Results
 * contain ordinary output or acknowledgments, never owner lifecycle instructions.
 */
final class BashTool implements HatfieldToolProviderInterface
{
    public const string NAME = 'bash';

    public const string DESCRIPTION_TEMPLATE = 'Execute bash -c and wait, or with backgrounded=true start a tracked job and return; only its completion is reported, and bg_status shows or stops it by PID. Processes detached with nohup or & are untracked. Default timeout %d seconds. Output is capped; full output is saved to a file.';

    public function __construct(
        private readonly BackgroundProcessManager $manager,
        private readonly StackToolExecutionContextAccessor $contextAccessor,
        private readonly ToolRuntime $toolRuntime,
        private readonly LoggerInterface $logger,
        private readonly ToolPayloadStoreInterface $payloads,
        private readonly OutputCap $outputCap,
        private readonly SessionScratchDirectory $scratch,
        private readonly HatfieldCliCommand $cli,
        private readonly BashToolConfig $config = new BashToolConfig(),
    ) {
    }

    public function __invoke(
        #[MapToolArguments]
        BashArgumentsDTO $arguments,
    ): ToolResult {
        return $this->toolRuntime->run(function () use ($arguments): ToolResult {
            $command = trim($arguments->command);
            $timeout = $this->resolveTimeout($arguments);
            $context = $this->contextAccessor->current();
            $sessionId = $context?->runId();
            $cancelToken = $context?->cancellationToken();
            $parentTimeout = $context?->timeoutSeconds();
            if (!$cancelToken instanceof CodeModeCancellationToken && null !== $parentTimeout && $parentTimeout > 0) {
                $timeout = min($timeout, $parentTimeout);
            }
            $now = hrtime(true);
            $deadline = $this->deadline($now, $timeout);
            $backgroundTimeout = $arguments->timeout ?? $this->config->maxTimeoutSeconds;
            $backgroundDeadline = null === $backgroundTimeout ? null : $this->deadline($now, $backgroundTimeout);

            $depth = $this->contextAccessor->depth();
            $outerInvocation = 1 === $depth;
            // Only code mode pushes a nested context, marked programmatic. Its
            // call ID is deterministic per script invocation and call.
            $scriptInvocation = 2 === $depth && true === $context?->programmaticOutput();
            $toolCallId = $context?->toolCallId();
            if ($arguments->backgrounded) {
                if ($scriptInvocation && null === $context?->stepId()) {
                    throw new ToolCallException('Background Bash requires a model turn; scheduled or standalone code mode scripts cannot start background jobs.', retryable: false);
                }
                if (!($outerInvocation || $scriptInvocation) || null === $context?->stepId() || null === $sessionId || '' === $sessionId || null === $toolCallId || '' === $toolCallId) {
                    throw new ToolCallException('Background launch requires a top-level Bash tool invocation or a code mode script.', retryable: false);
                }
            }
            $invocationKey = $outerInvocation && null !== $context ? json_encode([$context->turnNo(), $context->stepId(), $toolCallId], \JSON_THROW_ON_ERROR) : null;
            $environment = null === $sessionId || '' === $sessionId ? [] : $this->scratch->environment($sessionId);
            // Only a model turn's own bash call owns `hatfield` CLI calls: a script's
            // or a scheduled bash call (no step) gets no owner, so the CLI refuses.
            if (null !== $invocationKey && null !== $context?->stepId() && null !== $sessionId && '' !== $sessionId) {
                $environment = [...$environment, ...$this->cli->ownerEnvironment($sessionId, $invocationKey)];
            }
            $startResult = $this->manager->start(
                $command,
                $sessionId,
                // A background request from a script is scoped to its run, so the
                // session owns its record and completion. Foreground nested calls
                // stay unscoped: their caller retains output, and release removes
                // their native sidecars.
                $outerInvocation || $arguments->backgrounded ? $toolCallId : null,
                $backgroundDeadline,
                backgroundRequested: $arguments->backgrounded,
                invocationKey: $invocationKey,
                foregroundDeadlineNanoseconds: $deadline,
                environment: $environment,
            );
            $pid = $startResult->pid;
            $statusPath = $startResult->statusPath;
            $logPath = $startResult->logPath;
            $retainedOutputPath = null;
            $deadline = min($deadline, $startResult->deadlineNanoseconds ?? $deadline);
            if ($startResult->accepted) {
                return $this->backgroundAcknowledgment($pid);
            }

            $this->logger->info('bash_tool.started', [
                'component' => 'tool.bash',
                'event_type' => 'bash_tool.started',
                'process_pid' => $pid,
                'status_path' => $statusPath,
                'log_path' => $logPath,
                'session_id' => $sessionId ?? 'none',
            ]);

            // Keep the native handle through output/metadata consumption, then
            // release once at this invocation boundary — including when output
            // reading throws (invalid UTF-8). Accepted detach already released.
            $stopFailure = null;
            try {
                while (true) {
                    $record = $this->manager->observeNativeByStatusPath($statusPath, $sessionId);
                    if (null === $record) {
                        $this->logger->error('bash_tool.native_launch_vanished', [
                            'component' => 'tool.bash',
                            'event_type' => 'bash_tool.native_launch_vanished',
                            'process_pid' => $pid,
                            'status_path' => $statusPath,
                            'session_id' => $sessionId ?? '',
                        ]);

                        throw new ToolCallException(\sprintf('Native Bash launch vanished unexpectedly (PID %d).', $pid), retryable: false);
                    }

                    if ($record->accepted) {
                        return $this->backgroundAcknowledgment($pid);
                    }

                    if (BackgroundProcessStatusEnum::Running !== $record->status) {
                        return $this->handleFinished($record, $sessionId, $toolCallId, $retainedOutputPath, $startResult->scoped);
                    }

                    if (null !== $cancelToken && $cancelToken->isCancellationRequested()) {
                        return $this->cancelNative($statusPath, $sessionId, $pid, $toolCallId);
                    }

                    if (hrtime(true) > $deadline) {
                        try {
                            if (!$this->manager->stopForegroundByStatusPath($statusPath, $sessionId)) {
                                return $this->backgroundAcknowledgment($pid);
                            }
                        } catch (\RuntimeException $error) {
                            // The command still timed out: report that, with the reason it
                            // could not be stopped beside it rather than in its place.
                            $stopFailure = $error;
                            $this->logger->warning('bash_tool.timeout_stop_failed', [
                                'component' => 'tool.bash',
                                'event_type' => 'bash_tool.timeout_stop_failed',
                                'process_pid' => $pid,
                                'session_id' => $sessionId ?? '',
                                'exception' => $error,
                            ]);
                        }
                        $stopNote = null === $stopFailure ? '' : ' It could not be stopped: '.$stopFailure->getMessage();
                        $renderTimeout = static fn (string $text): string => \sprintf("Command timed out after %d seconds.%s\n\nPartial output:\n%s", $timeout, $stopNote, $text);
                        $partialOutput = $this->readOutputForNativePaths(
                            $logPath,
                            $statusPath,
                            $sessionId,
                            $toolCallId,
                            $retainedOutputPath,
                            $startResult->scoped,
                            $renderTimeout,
                        );
                        $this->logger->info('bash_tool.timed_out', [
                            'component' => 'tool.bash',
                            'event_type' => 'bash_tool.timed_out',
                            'process_pid' => $pid,
                            'timeout_seconds' => $timeout,
                        ]);
                        throw new ToolCallException($renderTimeout($partialOutput), retryable: false);
                    }

                    if ($record->backgroundRequested) {
                        $candidate = $this->manager->resolveBackgroundAcceptance($statusPath, $sessionId);
                        if (null === $candidate) {
                            continue;
                        }
                        // Freshest cancel check after observation/identity resolution
                        // and again under its sidecar lock before acceptance.
                        if (null !== $cancelToken && $cancelToken->isCancellationRequested()) {
                            return $this->cancelNative($statusPath, $sessionId, $pid, $toolCallId);
                        }
                        $acknowledgment = $this->backgroundAcknowledgment($pid);
                        if (null !== $cancelToken && $cancelToken->isCancellationRequested()) {
                            return $this->cancelNative($statusPath, $sessionId, $pid, $toolCallId);
                        }
                        if (!$this->manager->acceptResolvedBackground($candidate, $cancelToken, $deadline)) {
                            continue;
                        }

                        return $acknowledgment;
                    }

                    delay($this->config->pollIntervalMicros / 1_000_000);
                }
            } finally {
                try {
                    $this->manager->releaseNativeInvocation($statusPath);
                } catch (\RuntimeException $error) {
                    if (null === $stopFailure) {
                        throw $error;
                    }
                    // Release retries the stop that already failed; the timeout result reports it.
                    $this->logger->warning('bash_tool.release_failed', [
                        'component' => 'tool.bash',
                        'event_type' => 'bash_tool.release_failed',
                        'process_pid' => $pid,
                        'session_id' => $sessionId ?? '',
                        'exception' => $error,
                    ]);
                }
            }
        });
    }

    public function definition(): ToolDefinitionDTO
    {
        return new ToolDefinitionDTO(
            name: self::NAME,
            description: \sprintf(
                self::DESCRIPTION_TEMPLATE,
                $this->config->defaultTimeoutSeconds,
            ),
            handler: $this,
            executionMode: ToolExecutionMode::Parallel,
            runtimeDefinition: \sprintf(<<<'PHP'
                /**
                 * Execute bash -c. $timeout: seconds, default %d while awaited%s.
                 * Nonzero exit codes are returned; timeouts and supervision failures throw.
                 * Replies over 8 MiB contain the last 768 output bytes and a full-output file path.
                 * $backgrounded starts a tracked job and returns immediately. Its timeout counts
                 * from launch; omitted timeout uses the configured maximum, or none.
                 * Scheduled and standalone scripts cannot start background jobs. Shell-detached processes are untracked.
                 * @return array{state: 'completed', output: string, exit_code: int, pid: int, output_truncated: bool, output_path: ?string}|array{state: 'backgrounded', pid: int}
                 */
                function bash(string $command, ?int $timeout = null, bool $backgrounded = false)
                PHP,
                $this->config->defaultTimeoutSeconds,
                null === $this->config->maxTimeoutSeconds ? '' : \sprintf(' (at most %d)', $this->config->maxTimeoutSeconds),
            ),
            promptLine: 'bash command [timeout=N] [backgrounded=true|false] — execute a shell command',
        );
    }

    private function deadline(int $now, int $timeout): int
    {
        // Native launch evidence stores an integer monotonic deadline.
        return $timeout > intdiv(\PHP_INT_MAX - $now, 1_000_000_000)
            ? \PHP_INT_MAX
            : $now + $timeout * 1_000_000_000;
    }

    private function resolveTimeout(BashArgumentsDTO $arguments): int
    {
        return $arguments->timeout ?? min($this->config->defaultTimeoutSeconds, $this->config->maxTimeoutSeconds ?? \PHP_INT_MAX);
    }

    private function cancelNative(
        string $statusPath,
        ?string $sessionId,
        int $pid,
        ?string $toolCallId,
    ): ToolResult {
        if (!$this->manager->stopForegroundByStatusPath($statusPath, $sessionId)) {
            return $this->backgroundAcknowledgment($pid);
        }
        $this->logger->info('bash_tool.cancelled', [
            'component' => 'tool.bash',
            'event_type' => 'bash_tool.cancelled',
            'process_pid' => $pid,
            'status_path' => $statusPath,
            'session_id' => $sessionId ?? '',
            'tool_call_id' => $toolCallId ?? '',
        ]);

        throw new ToolCallException(\sprintf('Bash command cancelled (PID %d).', $pid), retryable: false);
    }

    /**
     * Model calls get a presentation bound; programmatic calls get the reply
     * transport bound. Retain the available log on disk when it will not fit.
     *
     * Retention uses the existing session attachment store so the referenced
     * path outlives disposable batch bodies and nested sidecar cleanup.
     */
    private function readOutputForNativePaths(
        string $logPath,
        string $statusPath,
        ?string $runId,
        ?string $toolCallId,
        ?string &$retainedOutputPath,
        bool $scoped,
        callable $renderError,
    ): string {
        try {
            $programmatic = $this->contextAccessor->current()?->programmaticOutput() ?? false;
            $result = $this->manager->readLogTailForNativePaths(
                $logPath,
                $statusPath,
                $programmatic ? CodeModeReplyTransportFactory::MAX_REPLY_BYTES : $this->config->logTailChars,
            );

            if ($programmatic) {
                if (!$result->truncated) {
                    $reply = ['ok' => false, 'error' => $renderError('')];
                    if ($this->fitsProgrammaticLog($result->content, \strlen(CodeModeReplyTransportFactory::encode($reply)))) {
                        return $result->content;
                    }
                }
                $path = $this->retainNativeLog($logPath, $runId, $toolCallId, $retainedOutputPath);

                return 'Bash output exceeds the code-mode reply size limit. Retained log: '.$path;
            }

            if (!$result->truncated && $result->totalBytes < BashLogWriter::PREFIX) {
                return $result->content;
            }
            $path = $result->totalBytes >= BashLogWriter::PREFIX && $scoped
                ? $logPath
                : $this->retainNativeLog($logPath, $runId, $toolCallId, $retainedOutputPath);

            return $this->truncatedOutputText($result, $path, $this->config->logTailChars);
        } catch (MalformedToolResultException|ToolCallException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new ToolCallException(\sprintf('Failed to read Bash output: %s', $exception->getMessage()), retryable: false, previous: $exception);
        }
    }

    private function fitsProgrammaticLog(string $text, int $bytes): bool
    {
        // Count bounded fragments rather than allocating a second possibly
        // much larger escaped copy of the log just to reject it.
        for ($offset = 0, $length = \strlen($text); $offset < $length;) {
            $fragment = mb_strcut($text, $offset, 8192, 'UTF-8');
            $bytes += CodeModeReplyTransportFactory::stringPayloadBytes($fragment);
            if ($bytes > CodeModeReplyTransportFactory::MAX_REPLY_BYTES) {
                return false;
            }
            $offset += \strlen($fragment);
        }

        return true;
    }

    /** @param-out string $retainedOutputPath */
    private function retainNativeLog(
        string $logPath,
        ?string $runId,
        ?string $toolCallId,
        ?string &$retainedOutputPath,
    ): string {
        if (null !== $retainedOutputPath) {
            return $retainedOutputPath;
        }
        if (null === $runId || '' === $runId || null === $toolCallId || '' === $toolCallId) {
            throw new ToolCallException('Bash output retention requires an invocation identity.', retryable: false);
        }
        if (!is_file($logPath) || !is_readable($logPath)) {
            throw new ToolCallException('Bash output retention requires a readable command log.', retryable: false);
        }

        $source = fopen($logPath, 'rb');
        if (false === $source) {
            throw new \RuntimeException('Failed to open Bash log for retention.');
        }
        $owner = $this->contextAccessor->current()?->attachmentOwnerToolCallId() ?? $toolCallId;
        try {
            $size = fstat($source)['size'] ?? null;
            if (null === $size) {
                throw new \RuntimeException('Failed to measure Bash log for retention.');
            }
            $retainedOutputPath = $this->outputCap->retainStream(
                $runId,
                $source,
                min($size, BashLogWriter::LIMIT),
                fn (callable $write): string => $this->payloads->saveAttachment($runId, $owner, $write),
            );
        } finally {
            fclose($source);
        }

        return $retainedOutputPath;
    }

    private function completedResult(
        NativeBashObservationDTO $entity,
        int $exitCode,
        ?string $runId,
        ?string $toolCallId,
        ?string &$retainedOutputPath,
        bool $scoped,
    ): ToolResult {
        try {
            $programmatic = $this->contextAccessor->current()?->programmaticOutput() ?? false;
            $tail = $this->manager->readLogTailForNativePaths(
                $entity->logPath,
                $entity->statusPath,
                $programmatic ? CodeModeReplyTransportFactory::MAX_REPLY_BYTES : $this->config->logTailChars,
            );
            if (!is_readable($entity->logPath)) {
                throw new ToolCallException($tail->content, retryable: false);
            }
            $map = [
                'state' => 'completed',
                'output' => $tail->content,
                'exit_code' => $exitCode,
                'pid' => $entity->pid,
                'output_truncated' => false,
                'output_path' => null,
            ];
            $render = static fn (string $output): string => 0 === $exitCode
                ? $output
                : \sprintf("Command failed with exit code %d.\n\nOutput:\n%s", $exitCode, $output);
            $text = $tail->content;
            // Model caps apply to the model-facing text, which bounds the
            // structured output too. The nested toolbox instead uses a
            // transport budget that includes envelope overhead.
            $tailInContent = $tail->totalBytes >= BashLogWriter::PREFIX;
            $truncated = $tail->truncated || $tailInContent;
            if (!$truncated) {
                $truncated = $programmatic
                    ? !$this->fitsProgrammaticLog($tail->content, \strlen(CodeModeReplyTransportFactory::encode(['ok' => true, 'result' => array_replace($map, ['output' => ''])])))
                    : !$this->outputCap->fitsDefaultOutput($render($tail->content));
            }
            if ($truncated) {
                $map['output_truncated'] = true;
                $map['output_path'] = $tailInContent && $scoped
                    ? $entity->logPath
                    : $this->retainNativeLog($entity->logPath, $runId, $toolCallId, $retainedOutputPath);
                $map['output'] = mb_strcut($tail->content, -768, null, 'UTF-8');
                if (!$programmatic) {
                    $map['output'] = $this->outputCap->defaultOutputTail($map['output']);
                }
                $text = $this->truncatedOutputText($tail, $map['output_path'], $programmatic ? CodeModeReplyTransportFactory::MAX_REPLY_BYTES : $this->config->logTailChars);
            }

            // A silent success still needs text: an empty result would reach
            // the model as the structured outcome map.
            $modelText = $render($text);

            return $this->outcome($map, '' === $modelText ? '(no output)' : $modelText, 0 !== $exitCode, $tailInContent);
        } catch (MalformedToolResultException|ToolCallException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new ToolCallException(\sprintf('Failed to read Bash output: %s', $exception->getMessage()), retryable: false, previous: $exception);
        }
    }

    private function handleFinished(
        NativeBashObservationDTO $entity,
        ?string $sessionId,
        ?string $toolCallId,
        ?string &$retainedOutputPath,
        bool $scoped,
    ): ToolResult {
        $pid = $entity->pid;
        $exitCode = $entity->exitCode;
        $status = $entity->status;

        $this->logger->info('bash_tool.completed', [
            'component' => 'tool.bash',
            'event_type' => 'bash_tool.completed',
            'process_pid' => $pid,
            'exit_code' => $exitCode,
            'log_writer_exit_code' => $entity->logWriterExitCode,
            'status' => $status,
            'log_path' => $entity->logPath,
            'status_path' => $entity->statusPath,
        ]);

        if (BackgroundProcessStatusEnum::Finished === $status && null !== $exitCode && 0 === $entity->logWriterExitCode) {
            return $this->completedResult($entity, $exitCode, $sessionId, $toolCallId, $retainedOutputPath, $scoped);
        }

        $failure = null !== $exitCode
            ? \sprintf('Command failed with exit code %d.', $exitCode)
            : 'Command supervision ended without an exit status.';
        $logHint = '';
        if (null === $exitCode) {
            $savedPath = null;
            if ('' !== $entity->logPath && is_file($entity->logPath) && is_readable($entity->logPath) && filesize($entity->logPath) < BashLogWriter::PREFIX) {
                $savedPath = $this->retainNativeLog($entity->logPath, $sessionId, $toolCallId, $retainedOutputPath);
            }
            $logHint = null !== $savedPath
                ? \sprintf(
                    "\n\nThe supervisor exited without recording the command's final status. Workload outcome is unknown; do not blindly rerun it.\nPID: %d\nRetained log: %s\nInspect the retained log with read. Foreground records are not exposed by bg_status.",
                    $pid,
                    $savedPath,
                )
                : \sprintf(
                    "\n\nThe supervisor exited without recording the command's final status. Workload outcome is unknown; do not blindly rerun it.\nPID: %d\nNo retained command log was available.",
                    $pid,
                );
        }
        $renderError = match (true) {
            0 !== $entity->logWriterExitCode => static fn (string $output): string => \sprintf("Bash log writer failed with exit code %d; workload exited with code %d.\n\nPartial output:\n%s", $entity->logWriterExitCode, $exitCode, $output),
            default => static fn (string $output): string => \sprintf("%s\n\nOutput:\n%s%s", $failure, $output, $logHint),
        };
        $output = $this->readOutputForNativePaths($entity->logPath, $entity->statusPath, $sessionId, $toolCallId, $retainedOutputPath, $scoped, $renderError);
        throw new ToolCallException($renderError($output), retryable: false);
    }

    /**
     * Model-facing notice for output that does not fit inline. Keep it well
     * under the generic OutputCap default so the central processor does not
     * re-cap it or copy the retained log.
     */
    private function truncatedOutputText(LogTailResult $tail, string $path, int $readBound): string
    {
        if ($tail->totalBytes >= BashLogWriter::PREFIX) {
            return \sprintf(
                "[Bash retained log: %d bytes; inspect the retained log with read.]\n%s\n\n%s",
                $tail->totalBytes,
                $path,
                mb_strcut($tail->content, -768, null, 'UTF-8'),
            );
        }
        if (!$tail->truncated) {
            // The read fit, but the output exceeds the model cap.
            return $this->outputCap->cappedNotice($tail->content, $path);
        }

        return \sprintf(
            "[Bash output truncated: %d bytes > %d-byte read bound]\n".
            "Full output saved for inspection:\n%s\n".
            "\n".
            "Next: inspect a bounded byte window as hexadecimal, e.g.\n".
            "  read path=%s offset=0 limit=64\n".
            'or use an explicit character window with a text encoding if you need readable text.',
            $tail->totalBytes,
            $readBound,
            $path,
            $path,
        );
    }

    private function backgroundAcknowledgment(int $pid): ToolResult
    {
        return $this->outcome(['state' => 'backgrounded', 'pid' => $pid], \sprintf(
            "Command moved to background.\nPID: %d\n\nYou will be notified when the process finishes. Use bg_status log pid=%d to inspect output or bg_status stop pid=%d to stop it.",
            $pid,
            $pid,
            $pid,
        ));
    }

    /**
     * The text is for the model and transcript; the structured outcome is for scripts.
     *
     * @param array<string, mixed> $map
     */
    private function outcome(array $map, string $text, bool $isError = false, bool $tailInContent = false): ToolResult
    {
        $details = match (true) {
            'backgrounded' === $map['state'] => ['backgrounded' => true],
            true === ($map['output_truncated'] ?? false) => ['retained_log' => [
                'path' => $map['output_path'],
                'tail' => $map['output'],
                'exit_code' => $map['exit_code'],
                ...$tailInContent ? [] : ['expanded_tail' => $map['output']],
            ]],
            default => null,
        };

        return new ToolResult($this->contextAccessor->current()?->toolCallId() ?? '', self::NAME, [['type' => 'text', 'text' => $text]], details: $details, isError: $isError, structuredContent: $map);
    }
}

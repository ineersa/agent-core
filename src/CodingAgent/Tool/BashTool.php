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
use Ineersa\CodingAgent\Tool\Cli\HatfieldCliClient;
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

    private const int HEAD_SAMPLE_BYTES = 256;

    private const int TAIL_SAMPLE_BYTES = 512;

    private const int RETRIEVAL_CHUNK_BYTES = 4096;

    public function __construct(
        private readonly BackgroundProcessManager $manager,
        private readonly StackToolExecutionContextAccessor $contextAccessor,
        private readonly ToolRuntime $toolRuntime,
        private readonly LoggerInterface $logger,
        private readonly ToolPayloadStoreInterface $payloads,
        private readonly OutputCap $outputCap,
        private readonly SessionScratchDirectory $scratch,
        private readonly HatfieldCliClient $cli,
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
            if (null !== $parentTimeout && $parentTimeout > 0) {
                $timeout = min($timeout, $parentTimeout);
            }
            $now = hrtime(true);
            $deadline = $this->deadline($now, $timeout);
            $backgroundTimeout = $arguments->timeout ?? $this->config->maxTimeoutSeconds;
            $backgroundDeadline = null === $backgroundTimeout ? null : $this->deadline($now, $backgroundTimeout);

            $outerInvocation = 1 === $this->contextAccessor->depth();
            $toolCallId = $context?->toolCallId();
            if ($arguments->backgrounded && (!$outerInvocation || null === $context?->stepId() || null === $sessionId || '' === $sessionId || null === $toolCallId || '' === $toolCallId)) {
                throw new ToolCallException('Background launch requires a top-level Bash tool invocation.', retryable: false);
            }
            $invocationKey = $outerInvocation && null !== $context ? json_encode([$context->turnNo(), $context->stepId(), $toolCallId], \JSON_THROW_ON_ERROR) : null;
            $environment = null === $sessionId || '' === $sessionId ? [] : $this->scratch->environment($sessionId);
            // Only a model turn's own bash call owns `hatfield` CLI calls: a scheduled
            // bash call (no step) gets no owner, so the CLI refuses.
            if (null !== $invocationKey && null !== $context?->stepId() && null !== $sessionId && '' !== $sessionId) {
                $environment = [...$environment, ...$this->cli->ownerEnvironment($sessionId, $invocationKey)];
            }
            $startResult = $this->manager->start(
                $command,
                $sessionId,
                // Nested calls stay unscoped: their caller retains output, and
                // release removes their native sidecars.
                $outerInvocation ? $toolCallId : null,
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
     * Output gets the presentation bound. Retain the available log on disk when
     * it will not fit.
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
    ): string {
        try {
            $result = $this->manager->readLogTailForNativePaths($logPath, $statusPath, $this->config->logTailChars);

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
            $tail = $this->manager->readLogTailForNativePaths($entity->logPath, $entity->statusPath, $this->config->logTailChars);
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
            // structured output too.
            $tailInContent = $tail->totalBytes >= BashLogWriter::PREFIX;
            $truncated = $tail->truncated || $tailInContent;
            if (!$truncated) {
                $truncated = !$this->outputCap->fitsDefaultOutput($render($tail->content));
            }
            if ($truncated) {
                $map['output_truncated'] = true;
                $map['output_path'] = $tailInContent && $scoped
                    ? $entity->logPath
                    : $this->retainNativeLog($entity->logPath, $runId, $toolCallId, $retainedOutputPath);
                $map['output'] = $this->outputCap->defaultOutputTail(mb_strcut($tail->content, -768, null, 'UTF-8'));
                $text = $this->truncatedOutputText($tail, $map['output_path'], $this->config->logTailChars);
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
                    "\n\nThe supervisor exited without recording the command's final status. Workload outcome is unknown; do not blindly rerun it.\nPID: %d\nRetained log: %s\nInspect the retained log at that path. Foreground records are not exposed by bg_status.",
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
        $output = $this->readOutputForNativePaths($entity->logPath, $entity->statusPath, $sessionId, $toolCallId, $retainedOutputPath, $scoped);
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
                "[Bash retained log: %d bytes; inspect the retained log at its path.]\n%s\n\n%s",
                $tail->totalBytes,
                $path,
                mb_strcut($tail->content, -768, null, 'UTF-8'),
            );
        }
        if (!$tail->truncated) {
            // The read fit, but the output exceeds the model cap.
            $notice = $this->outputCap->cappedNotice($tail->content, $path);
            $preview = $this->outputPreview($tail, $path, $readBound, fromMemory: true);
            if (null !== $preview && $this->outputCap->fitsDefaultOutput($notice."\n\n".$preview)) {
                return $notice."\n\n".$preview;
            }

            return $notice;
        }

        $notice = \sprintf(
            "[Bash output truncated: %d bytes > %d-byte read bound]\nFull output saved for inspection:\n%s\n\n",
            $tail->totalBytes,
            $readBound,
            $path,
        );

        return $notice.($this->outputPreview($tail, $path, $readBound, fromMemory: false) ?? '');
    }

    private function outputPreview(LogTailResult $tail, string $path, int $readBound, bool $fromMemory): ?string
    {
        $totalBytes = $tail->totalBytes;
        $tailEnd = $totalBytes - $tail->withheldTrailingBytes;
        if ($fromMemory) {
            if ($totalBytes <= self::HEAD_SAMPLE_BYTES + self::TAIL_SAMPLE_BYTES) {
                return null;
            }
            $headBudget = self::HEAD_SAMPLE_BYTES;
            $tailBudget = self::TAIL_SAMPLE_BYTES;
        } else {
            $sampleBudget = min(self::HEAD_SAMPLE_BYTES + self::TAIL_SAMPLE_BYTES, $readBound);
            $headBudget = min(self::HEAD_SAMPLE_BYTES, intdiv($sampleBudget, 3));
            $tailBudget = min(self::TAIL_SAMPLE_BYTES, $sampleBudget - $headBudget);
        }

        $tailContent = $tail->content;
        $tailAvailable = \strlen($tailContent);
        $effectiveTailBudget = min($tailBudget, $tailAvailable, max(0, $tailEnd - $headBudget - 1));
        $tailSlice = $effectiveTailBudget > 0 ? substr($tailContent, -$effectiveTailBudget) : '';
        if (str_contains($tailSlice, "\0")) {
            return 'The output sample contains NUL bytes. Inspect a small hex sample: od -An -tx1 -N64 '.escapeshellarg($path);
        }
        // Step forward past leading UTF-8 continuation bytes so the tail slice
        // stays valid UTF-8 and strictly within its byte budget.
        $skip = 0;
        while ($skip < \strlen($tailSlice) && (\ord($tailSlice[$skip]) & 0xC0) === 0x80) {
            ++$skip;
        }
        if ($skip > 0) {
            $tailSlice = substr($tailSlice, $skip);
        }

        $head = $this->readHeadSample($path, $headBudget, $fromMemory ? $tailContent : null);
        if (null === $head) {
            return 'The output sample contains NUL bytes. Inspect a small hex sample: od -An -tx1 -N64 '.escapeshellarg($path);
        }

        $headText = $head['text'];
        $headPartial = false;
        if ('' !== $headText) {
            $lastNewline = strrpos($headText, "\n");
            if (false !== $lastNewline) {
                $headText = substr($headText, 0, $lastNewline + 1);
            } elseif ("\n" !== $head['nextByte']) {
                $headPartial = true;
            }
        }
        $headEnd = \strlen($headText);

        $tailPartial = false;
        if ('' !== $tailSlice) {
            $tailSliceLen = \strlen($tailSlice);
            $tailSliceStart = $tailEnd - $tailSliceLen;
            $tailWindowStart = $tailEnd - $tailAvailable;
            $startsAtLineBoundary = $tailSliceStart > $tailWindowStart
                && "\n" === $tailContent[$tailSliceStart - $tailWindowStart - 1];
            if (!$startsAtLineBoundary) {
                $firstNewline = strpos($tailSlice, "\n");
                if (false !== $firstNewline && $firstNewline + 1 < $tailSliceLen) {
                    $tailSlice = substr($tailSlice, $firstNewline + 1);
                } else {
                    $tailPartial = true;
                }
            }
        }
        $tailStart = $tailEnd - \strlen($tailSlice);
        $omittedBytes = $tailStart - $headEnd;

        $parts = [];
        if ($omittedBytes > 0) {
            $omittedStart = $headEnd + 1;
            $chunkBytes = min($omittedBytes, $readBound, self::RETRIEVAL_CHUNK_BYTES);
            $parts[] = 'Read omitted bytes: '.\sprintf('tail -c +%d %s | head -c %d', $omittedStart, escapeshellarg($path), $chunkBytes);
        }
        if ($headEnd > 0) {
            $headLabel = \sprintf('Head (bytes 1-%d%s):', $headEnd, $headPartial ? ', partial line' : '');
            $headDisplay = str_ends_with($headText, "\n") ? substr($headText, 0, -1) : $headText;
            $parts[] = $headLabel."\n".$headDisplay;
        }
        if ($omittedBytes > 0) {
            $parts[] = \sprintf(
                '[... %d %s omitted (bytes %d-%d) ...]',
                $omittedBytes,
                1 === $omittedBytes ? 'byte' : 'bytes',
                $headEnd + 1,
                $tailStart,
            );
        }
        if ('' !== $tailSlice) {
            $tailLabel = \sprintf('Tail (bytes %d-%d%s):', $tailStart + 1, $tailEnd, $tailPartial ? ', partial line' : '');
            $parts[] = $tailLabel."\n".$tailSlice;
        }
        if ($tail->withheldTrailingBytes > 0) {
            $parts[] = \sprintf(
                '[... %d trailing incomplete UTF-8 %s withheld (bytes %d-%d) ...]',
                $tail->withheldTrailingBytes,
                1 === $tail->withheldTrailingBytes ? 'byte' : 'bytes',
                $tailEnd + 1,
                $totalBytes,
            );
        }

        return implode("\n\n", $parts);
    }

    /**
     * Read at most $headBudget bytes (plus 3 lookahead bytes for UTF-8 boundary
     * verification) from the start of the retained log, or slice in-memory text.
     *
     * @return array{text: string, nextByte: string}|null null when the head sample contains NUL bytes
     */
    private function readHeadSample(string $path, int $headBudget, ?string $fullContent): ?array
    {
        if ($headBudget <= 0) {
            return ['text' => '', 'nextByte' => ''];
        }

        $limit = $headBudget + 3;
        if (null !== $fullContent) {
            $raw = substr($fullContent, 0, $limit);
        } else {
            $handle = fopen($path, 'rb');
            if (false === $handle) {
                throw new \RuntimeException('Failed to open retained Bash log for preview.');
            }
            try {
                $raw = '';
                while (\strlen($raw) < $limit && !feof($handle)) {
                    $chunk = fread($handle, $limit - \strlen($raw));
                    if (false === $chunk) {
                        throw new \RuntimeException('Failed to read retained Bash log head.');
                    }
                    if ('' === $chunk) {
                        break;
                    }
                    $raw .= $chunk;
                }
            } finally {
                fclose($handle);
            }
        }

        $prefix = substr($raw, 0, $headBudget);
        if (str_contains($prefix, "\0")) {
            return null;
        }

        $prefixLen = \strlen($prefix);
        if (\strlen($raw) > $prefixLen) {
            // Drop a split UTF-8 character at the right boundary only when the
            // lookahead completes one valid character, so invalid source bytes
            // are never silently discarded.
            $end = $prefixLen;
            while ($end < \strlen($raw) && $end < $prefixLen + 3 && (\ord($raw[$end]) & 0xC0) === 0x80) {
                ++$end;
            }
            if ($end > $prefixLen) {
                $start = $prefixLen - 1;
                while ($start > 0 && $start > $prefixLen - 3 && (\ord($prefix[$start]) & 0xC0) === 0x80) {
                    --$start;
                }
                $character = substr($raw, $start, $end - $start);
                if (mb_check_encoding($character, 'UTF-8') && 1 === mb_strlen($character, 'UTF-8')) {
                    $prefix = substr($prefix, 0, $start);
                }
            }
        }

        if (!mb_check_encoding($prefix, 'UTF-8')) {
            throw new MalformedToolResultException();
        }

        return ['text' => $prefix, 'nextByte' => $raw[\strlen($prefix)] ?? ''];
    }

    private function backgroundAcknowledgment(int $pid): ToolResult
    {
        return $this->outcome(['state' => 'backgrounded', 'pid' => $pid], \sprintf(
            "Command moved to background.\nPID: %d\n\nCompletion is reported automatically. If a child finishes first, its parent gets the notice instead. Do not poll. Use bg_status log pid=%d for diagnosis or bg_status stop pid=%d to stop it.",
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

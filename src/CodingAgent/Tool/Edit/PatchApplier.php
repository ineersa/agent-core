<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\Edit;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\CodingAgent\Tool\Edit\Exception\StalePatchHunkException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

use function Amp\delay;

/**
 * Applies single-file hunks while holding the target inode lock.
 */
final class PatchApplier
{
    private const float LOCK_WAIT_SECONDS = 5.0;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly StackToolExecutionContextAccessor $contexts,
        private readonly PatchFailureFormatter $failureFormatter,
        private readonly EditPatchParser $parser = new EditPatchParser(),
        private readonly EditPatchApplicator $patchApplicator = new EditPatchApplicator(),
    ) {
    }

    /**
     * @return array{
     *     patchedContent: string,
     *     originalContent: string,
     *     additions: int,
     *     deletions: int,
     *     changedLineNumbers: list<int>
     * }
     */
    public function apply(string $targetPath, string $rawPatch, \Closure $checkpoint): array
    {
        $stats = ['additions' => 0, 'deletions' => 0];
        $changedLineNumbers = [];
        $result = $this->mutate($targetPath, function (string $originalContent) use ($targetPath, $rawPatch, &$stats, &$changedLineNumbers): string {
            try {
                $chunks = $this->parser->parse($rawPatch);
                $replacements = $this->patchApplicator->computeReplacements($chunks, $originalContent);
            } catch (ToolCallException $e) {
                throw $this->wrapApplyFailure($e, $targetPath, $originalContent);
            }

            [$lines, $hadTrailingNewline] = $this->patchApplicator->splitFileLines($originalContent);
            $patchedContent = $this->patchApplicator->applyReplacements($lines, $replacements, $hadTrailingNewline);
            if ($patchedContent !== $originalContent) {
                $stats = $this->countPatchLineStatsFromChunks($chunks);
                $changedLineNumbers = $this->computeChangedLineNumbers($replacements);
            }

            return $patchedContent;
        }, $checkpoint);

        return [
            'patchedContent' => $result['content'],
            'originalContent' => $result['originalContent'],
            'additions' => $stats['additions'],
            'deletions' => $stats['deletions'],
            'changedLineNumbers' => $changedLineNumbers,
        ];
    }

    /**
     * Rewrites a file in place under its inode lock. The transform receives the
     * current content and returns the new content or throws; on a throw, or when
     * it returns the content unchanged, the file is not written.
     *
     * @param \Closure(string): string $transform
     *
     * @return array{originalContent: string, content: string}
     */
    public function mutate(string $targetPath, \Closure $transform, \Closure $checkpoint): array
    {
        $stream = false;
        $fileLocked = false;

        try {
            $checkpoint();

            // Keep the inode (including hardlinks/symlinks) and do not truncate
            // before the inode lock and final cancellation checkpoint succeed.
            error_clear_last();
            $stream = @fopen($targetPath, 'r+b');
            if (false === $stream) {
                throw new ToolCallException(rtrim(\sprintf('[E_PATCH_WRITE] Failed to open "%s" for writing: %s', $targetPath, error_get_last()['message'] ?? ''), ': '), retryable: true);
            }
            $startedAt = $this->clock->now();
            $attempts = 0;
            do {
                $checkpoint();
                $elapsed = (float) $this->clock->now()->format('U.u') - (float) $startedAt->format('U.u');
                if ($elapsed >= self::LOCK_WAIT_SECONDS) {
                    $runId = $this->contexts->current()?->runId();
                    $this->logger->warning('edit.inode_lock_timeout', [
                        'component' => 'edit_tool',
                        'event_type' => 'edit.inode_lock_timeout',
                        'run_id' => $runId,
                        'session_id' => $runId,
                        'target_path' => $targetPath,
                        'wait_seconds' => $elapsed,
                        'attempts' => $attempts,
                    ]);
                    throw new ToolCallException('[E_PATCH_LOCK_TIMEOUT] Target inode lock was not acquired within 5 seconds; target file is untouched.', retryable: false);
                }
                ++$attempts;
                $fileLocked = flock($stream, \LOCK_EX | \LOCK_NB, $wouldBlock);
                if (!$fileLocked) {
                    if (0 === $wouldBlock) {
                        throw $this->infraError('Failed to lock target file.', $targetPath);
                    }
                    delay(min(0.02, self::LOCK_WAIT_SECONDS - $elapsed));
                }
            } while (!$fileLocked);
            $checkpoint();

            $originalContent = stream_get_contents($stream);
            if (false === $originalContent) {
                throw $this->infraError('Failed to read target file under lock.', $targetPath);
            }

            $content = $transform($originalContent);
            if ($content !== $originalContent) {
                $this->writeBytesInPlace($stream, $targetPath, $content, $originalContent);
            }

            return ['originalContent' => $originalContent, 'content' => $content];
        } finally {
            if (false !== $stream) {
                if ($fileLocked) {
                    flock($stream, \LOCK_UN);
                }
                fclose($stream);
            }
        }
    }

    /**
     * @param list<EditPatchChunkDTO> $chunks
     *
     * @return array{additions: int, deletions: int}
     */
    private function countPatchLineStatsFromChunks(array $chunks): array
    {
        $additions = 0;
        $deletions = 0;

        foreach ($chunks as $chunk) {
            $oldCount = \count($chunk->oldLines);
            $newCount = \count($chunk->newLines);
            $shared = min($oldCount, $newCount);
            for ($i = 0; $i < $shared; ++$i) {
                if ($chunk->oldLines[$i] !== $chunk->newLines[$i]) {
                    ++$deletions;
                    ++$additions;
                }
            }
            if ($oldCount > $shared) {
                $deletions += $oldCount - $shared;
            }
            if ($newCount > $shared) {
                $additions += $newCount - $shared;
            }
        }

        return ['additions' => $additions, 'deletions' => $deletions];
    }

    /**
     * @param list<EditReplacementDTO> $replacements
     *
     * @return list<int>
     */
    private function computeChangedLineNumbers(array $replacements): array
    {
        $changed = [];
        usort($replacements, static fn (EditReplacementDTO $a, EditReplacementDTO $b): int => $a->startIndex <=> $b->startIndex);

        $delta = 0;
        foreach ($replacements as $replacement) {
            $patchedStart = $replacement->startIndex + $delta;
            if ([] === $replacement->newLines) {
                // Pure deletion: still surface nearby context at the patched deletion site.
                $changed[] = max(1, $patchedStart + 1);
            } else {
                for ($i = 0; $i < \count($replacement->newLines); ++$i) {
                    $changed[] = $patchedStart + $i + 1;
                }
            }

            $delta += \count($replacement->newLines) - $replacement->oldLength;
        }

        sort($changed);

        return array_values(array_unique($changed));
    }

    private function wrapApplyFailure(ToolCallException $e, string $targetPath, string $originalContent): ToolCallException
    {
        $message = $e->getMessage();
        $hint = $e->hint() ?? '';

        if ($e instanceof StalePatchHunkException) {
            $context = $this->failureFormatter->buildCurrentFileContext($originalContent, [$e->failedLine]);
            if ('' !== $context) {
                $message .= "\n\nCurrent file context:\n".$context;
            }
        }

        return new ToolCallException(
            \sprintf("This edit attempt failed. No changes from this attempt were applied; the target file is untouched.\n\n%s", $message),
            retryable: $e->retryable(),
            hint: $hint,
        );
    }

    /** @param resource $stream */
    private function writeBytesInPlace($stream, string $targetPath, string $patchedContent, string $originalContent): void
    {
        $written = $this->replaceStreamContents($stream, $patchedContent);

        if (false !== $written && $written === \strlen($patchedContent)) {
            return;
        }

        // The rollback below has its own outcome.
        $reason = error_get_last()['message'] ?? '';
        $restored = $this->replaceStreamContents($stream, $originalContent);
        $rollbackOk = false !== $restored && $restored === \strlen($originalContent);
        $rollbackStatus = $rollbackOk
            ? 'Original content restored.'
            : 'Rollback may be incomplete (write failure or short write) — verify file integrity with read or git diff.';

        if (false === $written) {
            throw new ToolCallException(\sprintf('[E_PATCH_WRITE] Failed to write patched content to "%s": %s. %s', $targetPath, '' === $reason ? 'write returned false' : $reason, $rollbackStatus), retryable: true, hint: 'Check file permissions and disk space, then retry.');
        }

        throw new ToolCallException(\sprintf('[E_PATCH_WRITE] Failed to write patched content to "%s": %s. %s', $targetPath, rtrim(\sprintf('short write (%d of %d bytes): %s', $written, \strlen($patchedContent), $reason), ': '), $rollbackStatus), retryable: true, hint: 'Check file permissions and disk space, then retry.');
    }

    /** @param resource $stream */
    private function replaceStreamContents($stream, string $content): int|false
    {
        // writeBytesInPlace() reports PHP's reason.
        error_clear_last();
        if (!rewind($stream)) {
            return false;
        }
        $written = '' === $content ? 0 : @fwrite($stream, $content);
        if (false === $written || $written !== \strlen($content)) {
            return $written;
        }

        return @ftruncate($stream, $written) && fflush($stream) ? $written : false;
    }

    private function infraError(string $context, string $targetPath): ToolCallException
    {
        return new ToolCallException(
            \sprintf('[E_PATCH_INFRA] %s for "%s".', $context, $targetPath),
            retryable: true,
            hint: 'Check filesystem availability, permissions, and disk space.',
        );
    }
}

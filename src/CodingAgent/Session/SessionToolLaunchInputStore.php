<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session;

use Ineersa\AgentCore\Contract\Tool\ToolLaunchInputStoreInterface;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolLaunchContextDTO;
use Ineersa\AgentCore\Domain\Tool\ToolLaunchInputReferenceDTO;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;

/** Sealed, per-invocation files separate from mutable batch snapshots. */
final readonly class SessionToolLaunchInputStore implements ToolLaunchInputStoreInterface
{
    public function __construct(
        private ToolBatchRunStoragePathsInterface $paths,
        private LockFactory $lockFactory,
        private Filesystem $filesystem,
    ) {
    }

    public function publish(string $runId, int $turnNo, string $stepId, string $toolCallId, string $model, string $agentsContext): ToolLaunchInputReferenceDTO
    {
        $path = $this->path($runId, $toolCallId);
        $lock = $this->lockFactory->createLock('tool-launch-input.'.hash('sha256', $runId.'|'.$toolCallId));
        $lock->acquire(true);
        try {
            if (is_link($path)) {
                throw new \RuntimeException('Tool launch input cannot be a symbolic link.');
            }
            if (is_file($path)) {
                // A rollback can leave the sealed input before batch registration.
                // Attachment may have refreshed AGENTS.md; it is not a new invocation.
                $bytes = filesize($path);
                $sha256 = hash_file('sha256', $path);
                if (false === $bytes || false === $sha256) {
                    throw new \RuntimeException('Cannot verify sealed tool launch input.');
                }
                $reference = new ToolLaunchInputReferenceDTO($runId, $turnNo, $stepId, $toolCallId, $model, $sha256, $bytes);
                $this->readFile($reference);

                return $reference;
            }
            $this->filesystem->mkdir(\dirname($path), 0700);
            $staging = $this->filesystem->tempnam(\dirname($path), '.staging-');
            try {
                $header = compact('runId', 'turnNo', 'stepId', 'toolCallId', 'model', 'agentsContext');
                $this->filesystem->appendToFile($staging, json_encode($header, \JSON_THROW_ON_ERROR)."\n");
                $bytes = filesize($staging);
                $sha256 = hash_file('sha256', $staging);
                if (false === $bytes || false === $sha256) {
                    throw new \RuntimeException('Cannot seal tool launch input.');
                }
                $stream = fopen($staging, 'rb');
                if (false === $stream) {
                    throw new \RuntimeException('Cannot open staged tool launch input.');
                }
                try {
                    $this->filesystem->dumpFile($path, $stream);
                    $this->filesystem->chmod($path, 0600);
                } finally {
                    fclose($stream);
                }

                return new ToolLaunchInputReferenceDTO($runId, $turnNo, $stepId, $toolCallId, $model, $sha256, $bytes);
            } finally {
                $this->filesystem->remove($staging);
            }
        } finally {
            $lock->release();
        }
    }

    public function read(ToolLaunchInputReferenceDTO $reference): ToolLaunchContextDTO
    {
        $lock = $this->lockFactory->createLock('tool-launch-input.'.hash('sha256', $reference->producingRunId.'|'.$reference->toolCallId));
        $lock->acquire(true);
        try {
            return $this->readFile($reference);
        } finally {
            $lock->release();
        }
    }

    public function delete(string $runId, string $toolCallId): void
    {
        $lock = $this->lockFactory->createLock('tool-launch-input.'.hash('sha256', $runId.'|'.$toolCallId));
        $lock->acquire(true);
        try {
            $this->filesystem->remove($this->path($runId, $toolCallId));
        } finally {
            $lock->release();
        }
    }

    public function deleteAllForRun(string $runId): void
    {
        $directory = \dirname($this->path($runId, 'cleanup'));
        if (is_dir($directory)) {
            $this->filesystem->remove($directory);
        }
    }

    private function readFile(ToolLaunchInputReferenceDTO $reference): ToolLaunchContextDTO
    {
        $path = $this->path($reference->producingRunId, $reference->toolCallId);
        if (!is_file($path) || is_link($path)) {
            throw new \RuntimeException('Missing or corrupt tool launch input.');
        }
        $stream = fopen($path, 'rb');
        if (false === $stream) {
            throw new \RuntimeException('Cannot open tool launch input.');
        }
        try {
            $stat = fstat($stream);
            $hash = hash_init('sha256');
            $bytes = hash_update_stream($hash, $stream);
            if (false === $stat || $stat['size'] !== $reference->bytes || $bytes !== $reference->bytes
                || hash_final($hash) !== $reference->sha256 || !rewind($stream)) {
                throw new \RuntimeException('Missing or corrupt tool launch input.');
            }
            $line = fgets($stream);
            if (false === $line || \strlen($line) !== $bytes || !str_ends_with($line, "\n")) {
                throw new \RuntimeException('Missing or corrupt tool launch input.');
            }
            $header = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
            if (!\is_array($header) || !\is_string($header['agentsContext'] ?? null) || ($header['runId'] ?? null) !== $reference->producingRunId
                || ($header['turnNo'] ?? null) !== $reference->producingTurnNo
                || ($header['stepId'] ?? null) !== $reference->producingStepId
                || ($header['toolCallId'] ?? null) !== $reference->toolCallId
                || ($header['model'] ?? null) !== $reference->producingModel) {
                throw new \RuntimeException('Tool launch input ownership mismatch.');
            }

            return new ToolLaunchContextDTO($reference->producingRunId, $reference->producingTurnNo, $reference->producingModel, $header['agentsContext']);
        } finally {
            fclose($stream);
        }
    }

    private function path(string $runId, string $toolCallId): string
    {
        if ('' === $runId || str_contains($runId, '/') || str_contains($runId, '\\') || '.' === $runId || '..' === $runId || '' === $toolCallId) {
            throw new \InvalidArgumentException('Invalid tool launch input identity.');
        }

        return \dirname($this->paths->resolveToolBatchesDirectory($runId)).'/tool-launch-inputs/'.hash('sha256', $toolCallId).'.jsonl';
    }
}

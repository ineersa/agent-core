<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Utility;

/**
 * Atomic complete-string write: Symfony's dumpFile() cannot guarantee a
 * caller-selected mode before publish or full-byte LOCK_EX verification.
 */
final class AtomicFileWriter
{
    public static function write(string $destination, string $contents, ?int $fileMode = null, ?int $directoryMode = null): void
    {
        $dir = \dirname($destination);
        error_clear_last();
        if (!is_dir($dir) && !@mkdir($dir, $directoryMode ?? 0o755, true) && !is_dir($dir)) {
            throw new AtomicFileWriterException('mkdir', rtrim(\sprintf('Failed to create directory "%s": %s', $dir, error_get_last()['message'] ?? ''), ': '));
        }

        $tmpPath = $destination.'.tmp.'.bin2hex(random_bytes(8));

        try {
            // @: Symfony's debug ErrorHandler would convert a warning into an ErrorException.
            error_clear_last();
            $written = @file_put_contents($tmpPath, $contents, \LOCK_EX);
            if (false === $written || $written !== \strlen($contents)) {
                throw new AtomicFileWriterException('write', rtrim(\sprintf('Failed to write temporary file "%s": %s', $tmpPath, error_get_last()['message'] ?? ''), ': '));
            }

            error_clear_last();
            if (null !== $fileMode && !@chmod($tmpPath, $fileMode)) {
                throw new AtomicFileWriterException('chmod', rtrim(\sprintf('Failed to apply mode %o to temporary file "%s": %s', $fileMode, $tmpPath, error_get_last()['message'] ?? ''), ': '));
            }

            error_clear_last();
            if (!@rename($tmpPath, $destination)) {
                throw new AtomicFileWriterException('rename', rtrim(\sprintf('Failed to rename temporary file "%s" to "%s": %s', $tmpPath, $destination, error_get_last()['message'] ?? ''), ': '));
            }

            if (null !== $fileMode) {
                @chmod($destination, $fileMode);
            }
        } catch (\Throwable $exception) {
            @unlink($tmpPath);

            throw $exception;
        }
    }
}

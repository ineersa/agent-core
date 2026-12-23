<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Fixtures\PHPStan\DroppedPhpReason\Source;

final class DroppedPhpReasonFixture
{
    /** @param resource $stream */
    public function forbidden(string $path, $stream): void
    {
        @file_get_contents($path);
        @file_put_contents($path, '');
        @fopen($path, 'rb');
        @mkdir($path);
        @rename($path, $path.'.new');
        @copy($path, $path.'.new');
        @scandir($path);
        @fwrite($stream, '');
    }

    public function reasonReadOnlyInsideClosure(string $path): \Closure
    {
        @mkdir($path);

        return static fn (): ?array => error_get_last();
    }

    public function closureDropsReason(string $path): \Closure
    {
        error_get_last();

        return static function () use ($path): void {
            @mkdir($path);
        };
    }

    public function arrowFunctionDropsReason(string $path): \Closure
    {
        return static fn (): string|false => @file_get_contents($path);
    }

    public function otherPaths(string $path, bool $fallback): void
    {
        $mixed = '/proc/1';
        if ($fallback) {
            $mixed = $path;
        }
        @file_get_contents($mixed);
        @file_get_contents('/processes/list');
        @file_get_contents($path.'/proc/1');
    }

    public function reasonRead(string $path): string
    {
        error_clear_last();
        $content = @file_get_contents($path);

        return false === $content ? error_get_last()['message'] ?? 'unknown' : $content;
    }

    public function procPaths(int $pid): void
    {
        $directory = '/proc/'.$pid;
        @file_get_contents('/proc/self/stat');
        @file_get_contents('/proc/'.$pid.'/stat');
        @file_get_contents("/proc/$pid/stat");
        @file_get_contents($directory.'/environ');
        @scandir('/proc');
    }

    /** @param resource $stream */
    public function notCovered(string $path, $stream): void
    {
        @unlink($path);
        @chmod($path, 0600);
        @fclose($stream);
        file_get_contents($path);
        @$this->copy($path);
    }

    private function copy(string $path): void
    {
    }
}

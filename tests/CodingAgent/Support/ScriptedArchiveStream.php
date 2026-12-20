<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

/**
 * Serves a real archive read-only under a stream URL and interrupts chosen
 * opens: a failed open, or a read that ends early although the file reports its
 * full size, or a file that cannot be inspected. Opens are counted from 1, identity checks included.
 */
final class ScriptedArchiveStream
{
    private const string SCHEME = 'hatfield-test-archive';

    /** @var resource|null */
    public $context;

    private static string $file = '';

    /** @var array<int, int|bool> open number => readable bytes, false when the open fails, true when only its stat fails */
    private static array $faults = [];

    private static int $opens = 0;

    /** @var resource */
    private $handle;

    private ?int $readable = null;

    private bool $inspectable = true;

    /** @param array<int, int|bool> $faults */
    public static function serve(string $file, array $faults): string
    {
        self::stop();
        self::$file = $file;
        self::$faults = $faults;
        self::$opens = 0;
        stream_wrapper_register(self::SCHEME, self::class);

        return self::SCHEME.'://archive/events.jsonl';
    }

    public static function stop(): void
    {
        if (\in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::SCHEME);
        }
    }

    public static function opens(): int
    {
        return self::$opens;
    }

    public function stream_open(string $path, string $mode): bool
    {
        $fault = self::$faults[++self::$opens] ?? null;
        $handle = 'rb' === $mode && false !== $fault ? fopen(self::$file, 'rb') : false;
        if (false === $handle) {
            return false;
        }
        $this->handle = $handle;
        $this->readable = \is_int($fault) ? $fault : null;
        $this->inspectable = true !== $fault;

        return true;
    }

    public function stream_read(int $count): string
    {
        if (null !== $this->readable) {
            $count = min($count, $this->readable - (int) ftell($this->handle));
        }

        return $count > 0 ? (string) fread($this->handle, $count) : '';
    }

    public function stream_eof(): bool
    {
        return feof($this->handle) || (null !== $this->readable && ftell($this->handle) >= $this->readable);
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return 0 === fseek($this->handle, $offset, $whence);
    }

    public function stream_tell(): int
    {
        return (int) ftell($this->handle);
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return $this->inspectable ? fstat($this->handle) : false;
    }

    public function stream_close(): void
    {
        fclose($this->handle);
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path): array|false
    {
        return str_ends_with($path, '/events.jsonl') ? stat(self::$file) : false;
    }
}

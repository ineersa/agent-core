<?php

declare(strict_types=1);

// Standalone child: stdout is a real, nonblocking pipe. The separate control
// socket lets the parent hold its reader until a short write AND the writer's
// readiness wait have been observed, without sleeps or scheduling assumptions.
require $argv[1];

use Ineersa\Tui\Terminal\CompleteWriteTerminal;
use Symfony\Component\Tui\Terminal\VirtualTerminal;

$control = stream_socket_client($argv[2]);
stream_set_timeout($control, 5);
$sink = '' !== ($argv[3] ?? '') ? stream_socket_client($argv[3]) : \STDOUT;
stream_set_blocking($sink, false);

$wrapper = new class {
    public mixed $context;
    public static mixed $control;
    public static mixed $sink;
    public static int $maxChunk = 0;
    public static bool $injectInterruption = false;
    private static bool $short = false;
    private static bool $waiting = false;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int|false
    {
        self::$maxChunk = max(self::$maxChunk, strlen($data));
        $written = fwrite(self::$sink, $data);
        if (!$this::$short && false !== $written && $written < strlen($data)) {
            $this::$short = true;
            fwrite($this::$control, "short\n");
        }

        return $written;
    }

    public function stream_cast(int $castAs): mixed
    {
        if ($this::$short && !$this::$waiting) {
            $this::$waiting = true;
            fwrite($this::$control, "waiting\n");
            if (self::$injectInterruption) {
                trigger_error('stream_select(): Unable to select ['.\PCNTL_EINTR.']: Interrupted system call', \E_USER_WARNING);
                fwrite(self::$control, "injected\n");
            }
        }

        return self::$sink;
    }

    public function stream_flush(): bool
    {
        return fflush(self::$sink);
    }

    public function stream_eof(): bool
    {
        return feof(self::$sink);
    }
};
$wrapper::$control = $control;
$wrapper::$sink = $sink;
$wrapper::$injectInterruption = 'interrupt' === ($argv[4] ?? '');
stream_wrapper_register('terminal-probe', $wrapper::class);
$output = fopen('terminal-probe://output', 'wb');
stream_set_chunk_size($output, 1048576);

if ("go\n" !== fgets($control)) {
    exit(2);
}

try {
    // Discover actual capacity rather than assuming an OS page/pipe size.
    $prefill = 0;
    $padding = str_repeat('p', 65536);
    while (0 < ($written = fwrite($sink, $padding))) {
        $prefill += $written;
    }
    fwrite($control, 'prefill '.$prefill."\n");
    $terminal = new CompleteWriteTerminal(new VirtualTerminal(), $output);
    $terminal->write(str_repeat("frame row\r\n", 32768)."FINAL FRAME FOOTER\r\n");
    $terminal->write("NEXT FRAME\r\n");
    fwrite($control, 'complete '.$wrapper::$maxChunk."\n");
} finally {
    fclose($output);
    if (\STDOUT !== $sink) {
        fclose($sink);
    }
    fclose($control);
}

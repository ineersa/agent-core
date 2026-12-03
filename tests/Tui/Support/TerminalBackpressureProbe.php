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
stream_set_blocking(\STDOUT, false);

$wrapper = new class {
    public mixed $context;
    public static mixed $control;
    private static bool $short = false;
    private static bool $waiting = false;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int|false
    {
        $written = fwrite(\STDOUT, $data);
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
        }

        return \STDOUT;
    }

    public function stream_flush(): bool
    {
        return fflush(\STDOUT);
    }

    public function stream_eof(): bool
    {
        return feof(\STDOUT);
    }
};
$wrapper::$control = $control;
stream_wrapper_register('terminal-probe', $wrapper::class);
$output = fopen('terminal-probe://output', 'wb');

if ("go\n" !== fgets($control)) {
    exit(2);
}

try {
    $terminal = new CompleteWriteTerminal(new VirtualTerminal(), $output);
    $terminal->write(str_repeat("frame row\r\n", 32768)."FINAL FRAME FOOTER\r\n");
    $terminal->write("NEXT FRAME\r\n");
    fwrite($control, "complete\n");
} finally {
    fclose($output);
    fclose($control);
}

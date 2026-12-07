<?php

declare(strict_types=1);

// Standalone child: the library terminal writes to STDOUT itself, so STDOUT is the
// parent's pipe, made nonblocking like the shared tty description under libuv. The
// control socket publishes the discovered pipe capacity; the parent drains only after
// it, and the frame is larger than that capacity, so the first write is always short.
require $argv[1];

use Symfony\Component\Tui\Terminal\Terminal;

$control = stream_socket_client($argv[2]);
stream_set_timeout($control, 5);
stream_set_blocking(\STDOUT, false);

if ("go\n" !== fgets($control)) {
    exit(2);
}

// Discover actual capacity rather than assuming an OS page/pipe size.
$prefill = 0;
$padding = str_repeat('p', 65536);
while (0 < ($written = fwrite(\STDOUT, $padding))) {
    $prefill += $written;
}
fwrite($control, 'prefill '.$prefill."\n");

$row = "frame row\r\n";
$terminal = new Terminal();
$terminal->write(str_repeat($row, intdiv(2 * $prefill, strlen($row)) + 1)."FINAL FRAME FOOTER\r\n");
$terminal->write("NEXT FRAME\r\n");
fwrite($control, "complete\n");
fclose($control);

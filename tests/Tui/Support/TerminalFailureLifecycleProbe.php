<?php

declare(strict_types=1);

require $argv[1];

use Ineersa\Tui\Terminal\CompleteWriteTerminal;
use Symfony\Component\Tui\Terminal\Terminal;

$before = trim((string) shell_exec('stty -g'));
$pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
[$output, $peer] = $pair;
fclose($peer);
$terminal = new CompleteWriteTerminal(new Terminal(), $output);
$terminal->start(static function (): void {}, static function (): void {}, static function (): void {});
$raw = trim((string) shell_exec('stty -g')) !== $before;
$first = null;
$second = null;
try {
    $terminal->write('frame');
} catch (ErrorException $error) {
    $first = $error;
}
$restored = trim((string) shell_exec('stty -g')) === $before;
try {
    $terminal->write('cleanup');
} catch (ErrorException $error) {
    $second = $error;
}
$terminal->stop();
fclose($output);
// If the assertion will fail, still restore this owned test tty before waiting
// for its application-level EOF exit. Never leave the harness pane raw.
if (!$restored) {
    shell_exec('stty '.escapeshellarg($before));
}
printf("\nLIFECYCLE_RESULT raw=%s restored=%s primary=%s\n", $raw ? 'yes' : 'no', $restored ? 'yes' : 'no', null !== $first && $first === $second ? 'yes' : 'no');
fgets(\STDIN);

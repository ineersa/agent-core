<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\Tui\Runtime\TuiRuntimeContext;
use Psr\Log\LoggerInterface;
use Symfony\Component\Tui\Event\StdinClosedEvent;

final readonly class TerminalInputDiagnosticsListener implements TuiListenerRegistrar
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function register(TuiRuntimeContext $context): void
    {
        $state = $context->state;
        $atMount = $this->snapshot();
        $context->tui->addListener(function (StdinClosedEvent $event) use ($state, $atMount): void {
            try {
                $this->logger->error('tui.stdin.closed', [
                    'component' => 'tui',
                    'event_type' => 'tui.stdin.closed',
                    'session_id' => $state->sessionId,
                    'run_id' => $state->sessionId,
                    'error' => $event->error,
                    'eof' => $event->eof,
                    'fread_returned_false' => $event->returnedFalse,
                    'at_mount' => $atMount,
                    'at_loss' => $this->snapshot(),
                ]);
            } catch (\Throwable $e) {
                // Logging trouble must not turn the lost input watcher into an event-loop failure.
                error_log('tui.stdin.closed logging failed: '.$e->getMessage());
            }
        });
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        $data = [
            'pid' => posix_getpid(),
            'ppid' => posix_getppid(),
            'pgid' => posix_getpgrp(),
            'sid' => posix_getsid(0),
        ];
        foreach (['stdin' => \STDIN, 'stdout' => \STDOUT, 'stderr' => \STDERR] as $name => $stream) {
            $tty = \is_resource($stream) && posix_isatty($stream);
            $data[$name] = ['is_tty' => $tty, 'tty' => $tty ? posix_ttyname($stream) : null];
        }
        if ('Linux' !== \PHP_OS_FAMILY) {
            return $data;
        }

        // The controlling terminal may differ from stdin. Fields 7 and 8 follow
        // the parenthesized process name, which can itself contain spaces and ')'.
        $stat = @file_get_contents('/proc/self/stat', false, null, 0, 4096);
        if (false !== $stat && false !== ($end = strrpos($stat, ')'))) {
            $fields = explode(' ', substr($stat, $end + 2));
            if (isset($fields[5])) {
                $data['tty_nr'] = (int) $fields[4];
                $data['tpgid'] = (int) $fields[5];
            }
        }

        // Use the kernel's masks, including inherited dispositions, without changing them.
        $status = @file_get_contents('/proc/self/status', false, null, 0, 8192);
        if (false !== $status) {
            foreach (['SigBlk', 'SigIgn', 'SigCgt'] as $key) {
                if (1 === preg_match('/^'.$key.':\s+([0-9a-f]+)$/mi', $status, $match)) {
                    $data[$key] = $match[1];
                }
            }
        }

        return $data;
    }
}

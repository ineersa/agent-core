<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\Tui\Listener\TerminalInputDiagnosticsListener;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Event\StdinClosedEvent;

final class TerminalInputDiagnosticsListenerTest extends TestCase
{
    use TuiRuntimeContextBuilderTrait;

    public function testLogsOnlyOnInputLossUsingTheCurrentSessionAndJobControlSnapshot(): void
    {
        $logger = new TestLogger();
        $harness = new VirtualTuiHarness();
        $state = new TuiSessionState('');
        $context = $this->buildTuiContext()->withTui($harness->tui())->withScreen($harness->screen())->withState($state)->build();
        (new TerminalInputDiagnosticsListener($logger))->register($context);
        $this->assertSame([], $logger->records);

        // A draft can receive a session id after the listeners were mounted.
        $state->sessionId = '21';
        $error = 'fread(): Read of 8192 bytes failed with errno=5 Input/output error';
        $context->tui->getEventDispatcher()->dispatch(new StdinClosedEvent(true, false, $error));

        $this->assertCount(1, $logger->records);
        $record = $logger->records[0];
        $this->assertSame('error', $record['level']);
        $fields = $record['context'];
        $this->assertSame('tui.stdin.closed', $fields['event_type']);
        $this->assertSame('tui', $fields['component']);
        $this->assertSame('21', $fields['session_id']);
        $this->assertSame('21', $fields['run_id']);
        $this->assertSame($error, $fields['error']);
        $this->assertTrue($fields['eof']);
        $this->assertFalse($fields['fread_returned_false']);
        foreach (['at_mount', 'at_loss'] as $snapshot) {
            $data = $fields[$snapshot];
            $this->assertSame(posix_getpid(), $data['pid']);
            $this->assertSame(posix_getppid(), $data['ppid']);
            $this->assertSame(posix_getpgrp(), $data['pgid']);
            $this->assertSame(posix_getsid(0), $data['sid']);
            $this->assertSame(posix_isatty(\STDIN), $data['stdin']['is_tty']);
            $this->assertSame(posix_isatty(\STDOUT), $data['stdout']['is_tty']);
            $this->assertSame(posix_isatty(\STDERR), $data['stderr']['is_tty']);
            if ('Linux' === \PHP_OS_FAMILY && is_readable('/proc/self/stat') && is_readable('/proc/self/status')) {
                $this->assertIsInt($data['tpgid']);
                $this->assertIsInt($data['tty_nr']);
                foreach (['SigBlk', 'SigIgn', 'SigCgt'] as $key) {
                    $this->assertMatchesRegularExpression('/^[0-9a-f]+$/i', $data[$key]);
                }
            }
        }
    }
}

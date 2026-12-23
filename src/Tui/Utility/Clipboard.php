<?php

declare(strict_types=1);

namespace Ineersa\Tui\Utility;

use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class Clipboard
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function copy(string $text): bool
    {
        // Fast path: external tools (works inside tmux too)
        if (\PHP_OS_FAMILY === 'Darwin' && $this->runPipe(['pbcopy'], $text)) {
            return true;
        }
        if (\PHP_OS_FAMILY === 'Windows' && $this->runPipe(['cmd', '/c', 'clip'], $text)) {
            return true;
        }

        if (self::commandExists('wl-copy') && $this->runPipe(['wl-copy'], $text)) {
            return true;
        }
        if (self::commandExists('xclip') && $this->runPipe(['xclip', '-selection', 'clipboard'], $text)) {
            return true;
        }
        if (self::commandExists('xsel') && $this->runPipe(['xsel', '--clipboard', '--input'], $text)) {
            return true;
        }

        // tmux: try tmux buffer (internal) then OSC-52 passthrough
        if (getenv('TMUX')) {
            // 1) tmux internal buffer (may or may not reach system clipboard depending on tmux config)
            if ($this->runPipe(['tmux', 'load-buffer', '-'], $text)) {
                // Best-effort: also push to host clipboard via OSC-52 passthrough
                self::osc52ToStdout($text, true);

                return true; // tmux buffer loaded successfully
            }
            // 2) Direct OSC-52 passthrough to the outer terminal
            if (self::osc52ToStdout($text, true)) {
                return true;
            }
        }

        // Non-tmux: plain OSC-52 to terminal
        if (self::osc52ToStdout($text, false)) {
            return true;
        }

        return false;
    }

    private static function osc52ToStdout(string $text, bool $wrapForTmux): bool
    {
        // Empty string clears clipboard per OSC-52, consistent with how pbcopy/xclip behave.

        $b64 = base64_encode($text);
        $osc = "\x1b]52;c;{$b64}\x07"; // BEL-terminated is broadly supported

        // If we're inside tmux, wrap with DCS passthrough so the host terminal sees it:
        // ESC P tmux; ESC <osc> ESC \
        if ($wrapForTmux) {
            $osc = "\x1bPtmux;\x1b".$osc."\x1b\\";
        }

        // Write to STDOUT if it's a TTY so the terminal processes it
        $isTty = \function_exists('posix_isatty') ? @posix_isatty(\STDOUT) : true;
        if ($isTty) {
            // NB: don't add newline; terminals parse the escape as-is
            fwrite(\STDOUT, $osc);
            fflush(\STDOUT);

            return true;
        }

        return false;
    }

    /**
     * @param string[] $cmd
     */
    private function runPipe(array $cmd, string $input): bool
    {
        try {
            $p = new Process($cmd);
            $p->setInput($input);
            $p->setTimeout(5);
            $p->run();

            if ($p->isSuccessful()) {
                return true;
            }
            $this->logger->warning('tui.clipboard.tool_failed', [
                'component' => 'tui.clipboard', 'event_type' => 'tui.clipboard.tool_failed',
                'tool' => $cmd[0], 'exit_code' => $p->getExitCode(),
                'error' => DiagnosticMessageSanitizer::sanitize(trim($p->getErrorOutput())),
            ]);

            return false;
        } catch (\Throwable $exception) {
            // Intentional local degradation: clipboard probing/copy is best-effort;
            // failures (process timeout, SIGPIPE, etc.) must not propagate into the
            // TUI event loop.
            $this->logger->warning('tui.clipboard.tool_failed', [
                'component' => 'tui.clipboard', 'event_type' => 'tui.clipboard.tool_failed',
                'tool' => $cmd[0], 'exception_class' => $exception::class,
                'error' => DiagnosticMessageSanitizer::sanitize($exception->getMessage()),
            ]);

            return false;
        }
    }

    private static function commandExists(string $cmd): bool
    {
        return null !== (new ExecutableFinder())->find($cmd);
    }
}

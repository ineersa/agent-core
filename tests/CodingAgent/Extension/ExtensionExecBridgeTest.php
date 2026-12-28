<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Amp\TimeoutCancellation;
use Ineersa\CodingAgent\Extension\ExtensionExecBridge;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecOptionsDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCancellationTokenInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function Amp\async;
use function Amp\Socket\listen;

/**
 * Tests for ExtensionExecBridge — the Symfony Process-backed implementation
 * of ExecInterface exposed to extensions.
 *
 * Covers basic subprocess execution, timeout handling, cooperative cancellation,
 * and exit code capture.
 */
final class ExtensionExecBridgeTest extends TestCase
{
    private const string SCOPE_INI_DIR = '/tmp/hatfield-scoped-ini';

    private ExtensionExecBridge $execBridge;

    protected function setUp(): void
    {
        $this->execBridge = new ExtensionExecBridge();
    }

    public static function cooperativeCases(): iterable
    {
        yield 'normal held command' => [false];
        yield 'termination grace' => [true];
    }

    #[DataProvider('cooperativeCases')]
    public function testHeldCommandAndTerminationGraceYield(bool $cancel): void
    {
        if (!\function_exists('pcntl_signal')) {
            $this->markTestSkipped('Native TERM readiness requires pcntl.');
        }
        $server = listen('127.0.0.1:0');
        $token = new class implements ToolCancellationTokenInterface {
            public bool $cancelled = false;

            public function isCancellationRequested(): bool
            {
                return $this->cancelled;
            }
        };
        $code = <<<'PHP'
$c = stream_socket_client($argv[1]);
pcntl_sigprocmask(SIG_BLOCK, [SIGTERM]);
fwrite($c, "READY\n");
if ($argv[2] === 'cancel') {
    pcntl_sigwaitinfo([SIGTERM]);
    fwrite($c, "TERM\n");
}
fgets($c);
echo "released";
fwrite(STDERR, "captured-error");
exit(23);
PHP;
        $future = async(fn () => $this->execBridge->exec(\PHP_BINARY, ['-r', $code, 'tcp://'.$server->getAddress()->toString(), $cancel ? 'cancel' : 'normal'], new ExecOptionsDTO(cancellationToken: $token, timeout: 8)));
        $socket = null;
        try {
            $socket = $server->accept(new TimeoutCancellation(2));
            $this->assertNotNull($socket);
            $this->assertSame("READY\n", $socket->read(new TimeoutCancellation(2)));
            $this->assertFalse($future->isComplete());
            if ($cancel) {
                $token->cancelled = true;
                $this->assertSame("TERM\n", $socket->read(new TimeoutCancellation(2)));
                // Child has received TERM but still waits for release: the
                // sibling must run inside the bridge's termination grace.
                $this->assertFalse(async(static fn () => $future->isComplete())->await(new TimeoutCancellation(2)));
            }
            $socket->write("release\n");
            $result = $future->await(new TimeoutCancellation(7));
            $this->assertSame($cancel, $result->cancelled);
            $this->assertFalse($result->timedOut);
            $this->assertSame('released', $result->stdout);
            $this->assertSame('captured-error', $result->stderr);
            $this->assertSame(23, $result->exitCode);
        } finally {
            $socket?->close();
            $server->close();
            $token->cancelled = true;
            $future->await(new TimeoutCancellation(7));
        }
    }

    public function testExecCapturesStdout(): void
    {
        $result = $this->execBridge->exec('echo', ['hello world']);

        $this->assertStringContainsString('hello world', $result->stdout);
        $this->assertSame('', $result->stderr);
        $this->assertSame(0, $result->exitCode);
        $this->assertFalse($result->timedOut);
    }

    public function testExecPrintsFormattedString(): void
    {
        $result = $this->execBridge->exec('printf', ['%s %d', 'value', 42]);

        $this->assertSame('value 42', $result->stdout);
        $this->assertSame(0, $result->exitCode);
        $this->assertFalse($result->timedOut);
    }

    public function testExecCapturesStderr(): void
    {
        // Redirect stdout to stderr via shell — find a cross-platform way
        $result = $this->execBridge->exec('sh', ['-c', 'echo error_msg >&2']);

        $this->assertStringContainsString('error_msg', $result->stderr);
        // Exit code 0 because sh succeeded even though content went to stderr
        $this->assertSame(0, $result->exitCode);
    }

    public function testExecNonZeroExitCode(): void
    {
        $result = $this->execBridge->exec('sh', ['-c', 'exit 42']);

        $this->assertSame(42, $result->exitCode);
    }

    public function testExecDeadlineStopsHeldChildBeforeMarker(): void
    {
        $server = listen('127.0.0.1:0');
        $socket = null;
        try {
            $code = <<<'PHP'
$c = stream_socket_client($argv[1], timeout: 2);
if (false === $c) {
    exit(2);
}
stream_set_timeout($c, 2);
fwrite($c, "READY\n");
// Independent escape hatch: a broken bridge cannot leave this child blocked.
fgets($c);
fwrite($c, "RELEASED\n");
PHP;
            $result = $this->execBridge->exec(\PHP_BINARY, ['-r', $code, 'tcp://'.$server->getAddress()->toString()], new ExecOptionsDTO(timeout: 0.15));
            $socket = $server->accept(new TimeoutCancellation(2));
            $this->assertNotNull($socket);
            $output = '';
            $cap = new TimeoutCancellation(2);
            while (null !== ($chunk = $socket->read($cap))) {
                $output .= $chunk;
            }
            // Read to EOF: the child opened the gate socket, then closed it
            // without reaching its own fallback release path.
            $this->assertSame("READY\n", $output);
            $this->assertTrue($result->timedOut);
            $this->assertFalse($result->cancelled);
            $this->assertNotSame(0, $result->exitCode);
        } finally {
            $socket?->close();
            $server->close();
        }
    }

    public function testExecWithCwd(): void
    {
        $result = $this->execBridge->exec(
            'pwd',
            [],
            new ExecOptionsDTO(cwd: '/tmp'),
        );

        $this->assertStringContainsString('/tmp', $result->stdout);
        $this->assertSame(0, $result->exitCode);
    }

    public function testExecWithEmptyArgsAndOptions(): void
    {
        $result = $this->execBridge->exec('true');

        $this->assertSame(0, $result->exitCode);
    }

    public function testExecWithEnv(): void
    {
        $result = $this->execBridge->exec(
            'sh',
            ['-c', 'echo $MY_VAR'],
            new ExecOptionsDTO(env: ['MY_VAR' => 'test_value']),
        );

        $this->assertStringContainsString('test_value', $result->stdout);
        $this->assertSame(0, $result->exitCode);
    }

    public function testExecDoesNotShellInterpolate(): void
    {
        // Passing "$HOME" as a positional argument to echo — it should be
        // treated as a literal string, not an expanded variable.
        $result = $this->execBridge->exec('echo', ['$HOME literal']);

        // The Process with array args does NOT shell-interpolate
        $this->assertStringContainsString('$HOME literal', $result->stdout);
    }

    public function testStartFailureReturnsStructuredResult(): void
    {
        // When proc_open fails (e.g. cwd is a file, not a directory),
        // ProcessStartFailedException (extends ProcessRuntimeException)
        // is caught and returns a structured ExecResultDTO rather than
        // propagating the exception.
        $file = sys_get_temp_dir().'/exec_test_cwd_file_'.bin2hex(random_bytes(4));
        touch($file);

        try {
            $result = $this->execBridge->exec(
                'true',
                [],
                new ExecOptionsDTO(cwd: $file),
            );

            $this->assertSame(-1, $result->exitCode);
            $this->assertFalse($result->timedOut);
            // The exception diagnostics should be in stderr
            $this->assertNotEmpty($result->stderr);
        } finally {
            @unlink($file);
        }
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function scopedPhpScanCases(): iterable
    {
        $marker = self::SCOPE_INI_DIR;

        yield 'marker without scan path removes marker and keeps scan unset' => [null, null];
        yield 'marker alone restores explicitly empty scan path' => [$marker, ''];
        yield 'colon plus marker restores unset scan path' => [':'.$marker, null];
        yield 'custom scan path plus marker restores custom verbatim' => ['/user/ini:'.$marker, '/user/ini'];
        yield 'non-matching final component leaves scan path unchanged' => [$marker.':/user/ini', $marker.':/user/ini'];
    }

    #[DataProvider('scopedPhpScanCases')]
    public function testExecRestoresUserPhpScanConfiguration(?string $scan, ?string $expected): void
    {
        $saved = $this->setProcessEnvironment([
            'H360_PHP_SCOPE_INI_DIR' => self::SCOPE_INI_DIR,
            'PHP_INI_SCAN_DIR' => $scan ?? false,
        ]);
        try {
            $result = $this->execBridge->exec('env');
        } finally {
            $this->restoreProcessEnvironment($saved);
        }

        $this->assertSame(0, $result->exitCode, $result->stderr);
        $env = $this->parseEnvOutput($result->stdout);
        $this->assertArrayNotHasKey('H360_PHP_SCOPE_INI_DIR', $env);
        if (null === $expected) {
            $this->assertArrayNotHasKey('PHP_INI_SCAN_DIR', $env);
        } else {
            $this->assertArrayHasKey('PHP_INI_SCAN_DIR', $env);
            $this->assertSame($expected, $env['PHP_INI_SCAN_DIR']);
        }
    }

    public function testExecPreservesExplicitPhpScanEnvironmentOverride(): void
    {
        $saved = $this->setProcessEnvironment([
            'H360_PHP_SCOPE_INI_DIR' => self::SCOPE_INI_DIR,
            'PHP_INI_SCAN_DIR' => '/user/ini:'.self::SCOPE_INI_DIR,
        ]);
        try {
            $result = $this->execBridge->exec('env', [], new ExecOptionsDTO(env: [
                'PHP_INI_SCAN_DIR' => '/explicit/ini',
                'H360_PHP_SCOPE_INI_DIR' => '/explicit/marker',
            ]));
        } finally {
            $this->restoreProcessEnvironment($saved);
        }

        $this->assertSame(0, $result->exitCode, $result->stderr);
        $env = $this->parseEnvOutput($result->stdout);
        $this->assertSame('/explicit/ini', $env['PHP_INI_SCAN_DIR'] ?? null);
        $this->assertSame('/explicit/marker', $env['H360_PHP_SCOPE_INI_DIR'] ?? null);
    }

    public function testExecRemovesEmptyScopeMarkerWithoutChangingScan(): void
    {
        $saved = $this->setProcessEnvironment([
            'H360_PHP_SCOPE_INI_DIR' => '',
            'PHP_INI_SCAN_DIR' => '/user/ini:',
        ]);
        try {
            $result = $this->execBridge->exec('env');
        } finally {
            $this->restoreProcessEnvironment($saved);
        }

        $this->assertSame(0, $result->exitCode, $result->stderr);
        $env = $this->parseEnvOutput($result->stdout);
        $this->assertArrayNotHasKey('H360_PHP_SCOPE_INI_DIR', $env);
        $this->assertSame('/user/ini:', $env['PHP_INI_SCAN_DIR'] ?? null);
    }

    /**
     * Thesis: extension commands do not inherit the session's internal
     * variables, from getenv() or $_ENV, while an explicit env value wins.
     */
    public function testCommandsDoNotInheritSessionInternalVariables(): void
    {
        $saved = [];
        foreach (['HATFIELD_SESSION_ID', ...RuntimeProcessConfig::SESSION_INTERNAL_ENV] as $name) {
            $saved[$name] = [getenv($name), $_ENV[$name] ?? null];
            putenv($name.'=leaked');
            $_ENV[$name] = 'leaked';
        }
        try {
            $result = $this->execBridge->exec('env', [], new ExecOptionsDTO(env: ['APP_ENV' => 'explicit']));
        } finally {
            foreach ($saved as $name => [$value, $envValue]) {
                false === $value ? putenv($name) : putenv($name.'='.$value);
                if (null === $envValue) {
                    unset($_ENV[$name]);
                } else {
                    $_ENV[$name] = $envValue;
                }
            }
        }

        $this->assertSame(0, $result->exitCode, $result->stderr);
        $lines = explode("\n", trim($result->stdout));
        $names = array_map(static fn (string $line): string => explode('=', $line, 2)[0], $lines);
        $this->assertSame(['APP_ENV'], array_values(array_intersect(RuntimeProcessConfig::SESSION_INTERNAL_ENV, $names)));
        $this->assertContains('APP_ENV=explicit', $lines);
        $this->assertContains('HATFIELD_SESSION_ID=leaked', $lines);
    }

    /**
     * @param array<string, string|false> $values
     *
     * @return array<string, array{string|false, mixed}>
     */
    private function setProcessEnvironment(array $values): array
    {
        $saved = [];
        foreach ($values as $name => $value) {
            $saved[$name] = [getenv($name), $_ENV[$name] ?? null];
            if (false === $value) {
                putenv($name);
                unset($_ENV[$name]);
            } else {
                putenv($name.'='.$value);
                $_ENV[$name] = $value;
            }
        }

        return $saved;
    }

    /** @param array<string, array{string|false, mixed}> $saved */
    private function restoreProcessEnvironment(array $saved): void
    {
        foreach ($saved as $name => [$value, $envValue]) {
            false === $value ? putenv($name) : putenv($name.'='.$value);
            if (null === $envValue) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $envValue;
            }
        }
    }

    /** @return array<string, string> */
    private function parseEnvOutput(string $stdout): array
    {
        $env = [];
        foreach (explode("\n", trim($stdout)) as $line) {
            if (!str_contains($line, '=')) {
                continue;
            }
            [$name, $value] = explode('=', $line, 2);
            $env[$name] = $value;
        }

        return $env;
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support\Mcp;

use PHPUnit\Framework\Assert;

final class McpHttpFixture
{
    /** @param callable(string, int, resource): void $test */
    public static function run(callable $test): void
    {
        // Find an available port for the HTTP fixture server
        $port = self::availablePort();
        Assert::assertNotNull($port, 'No available port found for HTTP fixture');

        // Start PHP built-in server with the HTTP fixture script
        $fixtureScript = __DIR__.'/../../Mcp/Fixtures/http-echo-server.php';
        $host = '127.0.0.1';
        $process = proc_open(
            [\PHP_BINARY, '-S', $host.':'.$port, $fixtureScript],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
        );
        Assert::assertIsResource($process, 'Failed to start HTTP fixture server');

        // Ensure cleanup on exit
        $cleanup = static function () use ($process, $pipes): void {
            foreach ($pipes as $pipe) {
                if (\is_resource($pipe)) {
                    @fclose($pipe);
                }
            }
            if (\is_resource($process)) {
                @proc_terminate($process, \SIGTERM);
                @proc_close($process);
            }
        };

        try {
            // Wait for TCP accept readiness (not HTTP health polling).
            $ready = false;
            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $stderr = stream_get_contents($pipes[2]) ?: '';
                    Assert::fail('HTTP fixture server exited before listen readiness: '.$stderr);
                }
                $socket = @stream_socket_client(\sprintf('tcp://%s:%d', $host, $port), $errno, $errstr, 0.05);
                if (false !== $socket) {
                    fclose($socket);
                    $ready = true;
                    break;
                }
                usleep(5_000);
            }
            Assert::assertTrue($ready, 'HTTP fixture server did not accept TCP connections within 5s');

            $test($host, $port, $pipes[2]);
        } finally {
            $cleanup();
        }
    }

    public static function availablePort(): ?int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if (false === $socket) {
            return null;
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        return false === $address ? null : (int) substr(strrchr($address, ':') ?: '', 1);
    }
}

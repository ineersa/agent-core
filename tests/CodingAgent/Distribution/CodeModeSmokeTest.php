<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Distribution;

use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\TestCase;

final class CodeModeSmokeTest extends TestCase
{
    public function testControllerRejectionIdentifiesFailedMilestone(): void
    {
        require_once \dirname(__DIR__, 3).'/.castor/distribution.php';
        $tmp = TestDirectoryIsolation::createOsTempDir('code-mode-smoke');
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        if (false === $listener) {
            throw new \RuntimeException('Unable to create fixture listener.');
        }
        $peer = stream_socket_client('tcp://'.stream_socket_get_name($listener, false));
        if (false === $peer) {
            throw new \RuntimeException('Unable to connect to fixture listener.');
        }
        $pipes = [fopen('php://temp', 'w+b'), fopen('php://temp', 'w+b'), fopen('php://temp', 'w+b')];
        try {
            fwrite($peer, "POST / HTTP/1.1\r\nContent-Length: 0\r\n\r\n");
            fwrite($pipes[1], '{"type":"command.rejected","payload":{"commandId":"packaged-tool-smoke","reason":"fixture rejected"}}'."\n");
            rewind($pipes[1]);

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('readiness: packaged-tool-smoke rejected: fixture rejected');
            distribution_smoke_code_mode($listener, $pipes, $tmp);
        } finally {
            foreach ([$listener, $peer, ...$pipes] as $stream) {
                fclose($stream);
            }
            TestDirectoryIsolation::removeDirectory($tmp);
        }
    }
}

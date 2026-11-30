<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Distribution;

use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CodeModeSmokeTest extends TestCase
{
    /** @param array<string, mixed> $payload */
    #[TestWith(['tool_execution.completed', ['tool_call_id' => 'call_code_mode_hold', 'is_error' => true, 'result' => 'original hold error']])]
    #[TestWith(['model.notification', ['metadata' => ['background_completion' => ['kind' => 'code_mode', 'tool_call_id' => 'call_code_mode_hold']], 'text' => 'original hold error']])]
    public function testHoldCompletionPreservesOriginalError(string $type, array $payload): void
    {
        require_once \dirname(__DIR__, 3).'/.castor/distribution.php';
        $pipes = [fopen('php://temp', 'w+b'), fopen('php://temp', 'w+b'), fopen('php://temp', 'w+b')];
        $hold = $this->openHoldServer();
        try {
            fwrite($pipes[1], json_encode(['type' => $type, 'payload' => $payload], \JSON_THROW_ON_ERROR)."\n");
            rewind($pipes[1]);

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('original hold error');
            distribution_observe_code_mode_smoke($pipes, $hold, '', 'token');
        } finally {
            foreach ([$hold, ...$pipes] as $stream) {
                fclose($stream);
            }
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testStopRejectionAfterTheObserverSendsStop(bool $completionBeforeRejection): void
    {
        require_once \dirname(__DIR__, 3).'/.castor/distribution.php';
        $tmp = TestDirectoryIsolation::createOsTempDir('code-mode-smoke');
        $hold = $this->openHoldServer();
        try {
            file_put_contents($tmp.'/code-mode-output.txt', 'token');
            $fixture = <<<'PHP'
                if (posix_setsid() < 0 || false === ($peer = stream_socket_client('tcp://'.$argv[1]))) {
                    exit(1);
                }
                echo '{"type":"tool_execution.completed","payload":{"tool_call_id":"call_code_mode_smoke","is_error":false,"result":"1"}}', "\n";
                echo '{"type":"tool_call.acknowledged","runId":"1","payload":{"tool_call_id":"call_code_mode_hold","backgrounded":true}}', "\n";
                fwrite($peer, json_encode([posix_getpgid(0), 'owned-invocation'])."\n");
                $command = json_decode((string) fgets(STDIN), true);
                if ('stop_code_mode' !== ($command['type'] ?? null) || 'code-mode-stop' !== ($command['id'] ?? null)
                    || '1' !== ($command['runId'] ?? null) || ['deferred_id' => 'owned-invocation', 'tool_call_id' => 'call_code_mode_hold'] !== ($command['payload'] ?? null)) {
                    exit(2);
                }
                if ('1' === $argv[2]) {
                    echo '{"type":"tool_execution.completed","payload":{"tool_call_id":"call_code_mode_hold","is_error":true,"result":"Code-mode invocation interrupted: stopped."}}', "\n";
                }
                echo '{"type":"command.rejected","payload":{"commandId":"code-mode-stop","reason":"fixture rejected stop"}}', "\n";
                PHP;
            $process = proc_open([\PHP_BINARY, '-r', $fixture, stream_socket_get_name($hold, false), $completionBeforeRejection ? '1' : '0'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
            if (false === $process) {
                throw new \RuntimeException('Unable to open protocol fixture.');
            }
            try {
                stream_set_blocking($pipes[1], false);
                stream_set_blocking($pipes[2], false);
                $this->expectException(\RuntimeException::class);
                $this->expectExceptionMessage('term: code-mode-stop rejected: fixture rejected stop');
                distribution_observe_code_mode_smoke($pipes, $hold, $tmp, 'token');
            } finally {
                foreach ($pipes as $stream) {
                    fclose($stream);
                }
                proc_close($process);
            }
        } finally {
            fclose($hold);
            TestDirectoryIsolation::removeDirectory($tmp);
        }
    }

    /** @return resource */
    private function openHoldServer()
    {
        $hold = stream_socket_server('tcp://127.0.0.1:0');
        if (false === $hold) {
            throw new \RuntimeException('Unable to create fixture listener.');
        }
        stream_set_blocking($hold, false);

        return $hold;
    }
}

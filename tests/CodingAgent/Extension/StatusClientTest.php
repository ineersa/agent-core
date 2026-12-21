<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Amp\TimeoutCancellation;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\HatfieldExt\Hatfield360\Exception\ReportFailedException;
use Ineersa\HatfieldExt\Hatfield360\StatusClient;
use PHPUnit\Framework\TestCase;

use function Amp\async;
use function Amp\Socket\listen;

final class StatusClientTest extends TestCase
{
    public function testContextCapabilityRequiresAListAndResetsOnEveryProbe(): void
    {
        $directory = TestDirectoryIsolation::createOsTempDir('h360-status', 0o700);
        $previous = [];
        foreach (['H360_STATUS_ENDPOINT' => $directory.'/s', 'H360_STATUS_LAUNCH_ID' => '44444444-4444-4444-8444-444444444444', 'H360_STATUS_TOKEN' => str_repeat('a', 64)] as $key => $value) {
            $previous[$key] = getenv($key);
            putenv($key.'='.$value);
        }
        $server = listen('unix://'.$directory.'/s');
        try {
            $client = StatusClient::fromEnvironment();
            $this->assertNotNull($client);
            $this->assertFalse($client->supportsContext());
            $this->assertFalse($client->supportsReasoning());
            foreach ([
                '{"ok":true,"status":"accepted","capabilities":["snapshot.context"]}' => [true, false],
                '{"ok":true,"status":"accepted","capabilities":["snapshot.reasoning"]}' => [false, true],
                '{"ok":true,"status":"accepted","capabilities":["snapshot.context","snapshot.reasoning"]}' => [true, true],
                '{"ok":true,"status":"accepted"}' => [false, false],
                '{"ok":true,"status":"duplicate","capabilities":["snapshot.context","snapshot.reasoning"]}' => [true, true],
                '{"ok":true,"status":"accepted","capabilities":{"unrelated":"snapshot.context"}}' => [false, false],
                '{"ok":true,"status":"accepted","capabilities":{"0":"snapshot.reasoning"}}' => [false, false],
                '{"ok":true,"status":"stale","capabilities":["snapshot.context","snapshot.reasoning"]}' => [false, false],
            ] as $reply => [$contextSupported, $reasoningSupported]) {
                $deadline = new TimeoutCancellation(2);
                $peer = async(function () use ($server, $deadline, $reply, $client): void {
                    $socket = $server->accept($deadline);
                    $this->assertNotNull($socket);
                    try {
                        $frame = '';
                        while (!str_contains($frame, "\n")) {
                            $frame .= $socket->read($deadline);
                        }
                        $this->assertFalse($client->supportsContext(), 'Support is cleared before awaiting the probe reply.');
                        $this->assertFalse($client->supportsReasoning(), 'Reasoning support is cleared before awaiting the probe reply.');
                        $socket->write($reply."\n");
                    } finally {
                        $socket->close();
                    }
                });
                $client->send('worker.capabilities', 'session', 2, 1, ['events' => []]);
                $this->assertSame($contextSupported, $client->supportsContext());
                $this->assertSame($reasoningSupported, $client->supportsReasoning());
                $peer->await($deadline);
            }
        } finally {
            $server->close();
            foreach ($previous as $key => $value) {
                putenv(false === $value ? $key : $key.'='.$value);
            }
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    public function testLargeWorkerFrameAndOriginalRefusalReachTheBoundary(): void
    {
        $directory = TestDirectoryIsolation::createOsTempDir('h360-status', 0o700);
        $values = ['H360_STATUS_ENDPOINT' => $directory.'/s', 'H360_STATUS_LAUNCH_ID' => '44444444-4444-4444-8444-444444444444', 'H360_STATUS_TOKEN' => str_repeat('a', 64)];
        $previous = [];
        foreach ($values as $key => $value) {
            $previous[$key] = getenv($key);
            putenv($key.'='.$value);
        }
        $server = listen('unix://'.$directory.'/s');
        try {
            $deadline = new TimeoutCancellation(2);
            $peer = async(function () use ($server, $deadline): void {
                foreach (['{"ok":true,"status":"accepted"}', '{"ok":false,"error":"actual app refusal"}'] as $reply) {
                    $socket = $server->accept($deadline);
                    $this->assertNotNull($socket);
                    try {
                        $frame = '';
                        while (!str_contains($frame, "\n")) {
                            $chunk = $socket->read($deadline);
                            $this->assertNotNull($chunk);
                            $frame .= $chunk;
                        }
                        $this->assertGreaterThan(16_384, \strlen($frame));
                        $this->assertLessThanOrEqual(StatusClient::MAX_FRAME_BYTES, \strlen($frame));
                        $socket->write($reply."\n");
                    } finally {
                        $socket->close();
                    }
                }
            });
            $client = StatusClient::fromEnvironment();
            $this->assertNotNull($client);
            $fields = ['turnId' => '1', 'reason' => 'failed', 'pendingWork' => null, 'cancelledBy' => null, 'response' => ['text' => str_repeat('😀', 4000), 'totalLength' => 4000, 'truncated' => false], 'error' => ['text' => str_repeat('x', 4000), 'totalLength' => 4000, 'truncated' => false]];
            $this->assertTrue($client->send('turn.ended', 'session', 2, 1, $fields));
            try {
                $client->send('turn.ended', 'session', 3, 1, $fields);
                $this->fail('The app refusal must reach the reporting boundary.');
            } catch (ReportFailedException $exception) {
                $this->assertSame('actual app refusal', $exception->getMessage());
            }
            $peer->await($deadline);
        } finally {
            $server->close();
            foreach ($previous as $key => $value) {
                putenv(false === $value ? $key : $key.'='.$value);
            }
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }
}

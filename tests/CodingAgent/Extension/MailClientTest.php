<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Socket\Socket;
use Amp\TimeoutCancellation;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\HatfieldExt\Hatfield360\MailClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

use function Amp\async;
use function Amp\ByteStream\splitLines;
use function Amp\Socket\listen;

final class MailClientTest extends TestCase
{
    public static function refusedFrames(): iterable
    {
        yield 'mail before hello' => ['{"type":"mail","message":{"id":"m","from":"heron","text":"hi","replyTo":null,"sentAt":1}}', false, 'unexpected mail frame'];
        yield 'duplicate hello' => ['{"type":"hello","ok":true,"name":"wren"}', true, 'after authentication'];
        yield 'unauthorized' => ['{"type":"hello","ok":false,"error":"unauthorized"}', false, 'unauthorized'];
        yield 'invalid hello' => ['{"type":"hello","ok":true,"name":12}', false, 'name'];
        yield 'bad JSON' => ['{', false, 'Syntax error'];
        yield 'oversized frame' => [str_repeat('x', 65537), false, 'exceeds 64 KiB'];
        yield 'malformed roster' => ['{"type":"result","id":1,"ok":true,"agents":[{"name":"heron"}]}', true, '[provider]'];
        yield 'malformed send result' => ['{"type":"result","id":1,"ok":true,"messageId":"m","delivered":"false"}', true, 'delivered'];
        yield 'delivery failure' => ['{"type":"mail","message":{"id":"m","from":"heron","text":"Hi","replyTo":null,"sentAt":1}}', true, 'Original delivery failure'];
    }

    #[DataProvider('refusedFrames')]
    public function testPreservesSocketBoundaryFailure(string $reply, bool $afterHello, string $error): void
    {
        $directory = TestDirectoryIsolation::createOsTempDir('mail');
        $endpoint = $directory.'/m.sock';
        $server = listen('unix://'.$endpoint);
        $deadline = new TimeoutCancellation(5);
        $peer = async(static function () use ($server, $deadline, $reply, $afterHello): void {
            $socket = $server->accept($deadline);
            self::assertNotNull($socket);
            try {
                $lines = splitLines($socket, $deadline);
                $lines->valid();
                if ($afterHello) {
                    $socket->write("{\"type\":\"hello\",\"ok\":true,\"name\":\"wren\"}\n");
                    $lines->next();
                }
                $socket->write($reply."\n");
            } finally {
                $socket->close();
            }
        });
        $logger = new TestLogger();
        try {
            $client = new MailClient($endpoint, 'launch', 'token', static fn () => throw new \RuntimeException('Original delivery failure'), $logger);
            $this->expectExceptionMessage($error);
            try {
                $client->request(['type' => str_contains($reply, 'messageId') ? 'send' : 'agents']);
            } finally {
                $peer->await($deadline);
                $this->assertSame('hatfield_360.mail_failed', $logger->records[0]['message'] ?? null);
                $this->assertStringContainsString($error, $logger->records[0]['context']['error']);
            }
        } finally {
            $server->close();
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    public function testBlockedWriteIsReleasedByDeadlineOnItsSocket(): void
    {
        $deadline = new DeferredCancellation();
        $released = new DeferredFuture();
        $socket = $this->createMock(Socket::class);
        $socket->expects($this->once())->method('close')->willReturnCallback($released->complete(...));
        $socket->expects($this->once())->method('write')->willReturnCallback(static function () use ($deadline, $released): void {
            $deadline->cancel();
            $released->getFuture()->await(new TimeoutCancellation(2));
        });
        (new \ReflectionMethod(MailClient::class, 'writeFrame'))->invoke(null, $socket, "frame\n", $deadline->getCancellation());
    }

    public function testFirstToolReconnectsAfterBackgroundFailure(): void
    {
        $directory = TestDirectoryIsolation::createOsTempDir('mail');
        $endpoint = $directory.'/m.sock';
        $server = listen('unix://'.$endpoint);
        $deadline = new TimeoutCancellation(5);
        $logged = new DeferredFuture();
        $logger = new class($logged) extends AbstractLogger {
            public function __construct(private readonly DeferredFuture $logged)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logged->complete($context);
            }
        };
        $peer = async(static function () use ($server, $deadline): void {
            foreach ([false, true] as $authorized) {
                $socket = $server->accept($deadline);
                self::assertNotNull($socket);
                try {
                    $lines = splitLines($socket, $deadline);
                    $lines->valid();
                    self::assertSame('hello', json_decode($lines->current(), true, flags: \JSON_THROW_ON_ERROR)['type']);
                    if (!$authorized) {
                        $socket->write("{\"type\":\"hello\",\"ok\":false,\"error\":\"unauthorized\"}\n");
                        continue;
                    }
                    $socket->write("{\"type\":\"hello\",\"ok\":true,\"name\":\"wren\"}\n");
                    $lines->next();
                    $request = json_decode($lines->current(), true, flags: \JSON_THROW_ON_ERROR);
                    $id = $request['id'];
                    $socket->write("{\"type\":\"result\",\"id\":$id,\"ok\":true,\"agents\":[]}\n");
                } finally {
                    $socket->close();
                }
            }
        });
        try {
            $client = new MailClient($endpoint, 'launch', 'token', static fn () => null, $logger, 'owner');
            $client->start();
            $context = $logged->getFuture()->await($deadline);
            $this->assertStringContainsString('unauthorized', $context['error']);
            $this->assertSame('owner', $context['run_id']);
            $this->assertSame('owner', $context['session_id']);
            $this->assertSame([], $client->request(['type' => 'agents'])?->agents);
            $peer->await($deadline);
        } finally {
            $server->close();
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    public function testHelloPushedMailReplyAndReconnect(): void
    {
        $directory = TestDirectoryIsolation::createOsTempDir('mail');
        $endpoint = $directory.'/m.sock';
        $server = listen('unix://'.$endpoint);
        $first = new DeferredFuture();
        $deadline = new TimeoutCancellation(5);
        $peer = async(static function () use ($server, $deadline): void {
            foreach ([1, 2] as $connection) {
                $socket = $server->accept($deadline);
                self::assertInstanceOf(Socket::class, $socket);
                $lines = splitLines($socket, $deadline);
                $lines->valid();
                self::assertSame(['type' => 'hello', 'launchId' => 'launch', 'token' => 'token'], json_decode($lines->current(), true, flags: \JSON_THROW_ON_ERROR));
                $socket->write("{\"type\":\"hello\",\"ok\":true,\"name\":\"wren\"}\n");
                if (1 === $connection) {
                    $socket->write("{\"type\":\"mail\",\"message\":{\"id\":\"m1\",\"from\":\"heron\",\"text\":\"Hello\",\"replyTo\":null,\"sentAt\":1}}\n");
                }
                $lines->next();
                $request = json_decode($lines->current(), true, flags: \JSON_THROW_ON_ERROR);
                self::assertIsInt($request['id']);
                $id = $request['id'];
                unset($request['id']);
                if (1 === $connection) {
                    self::assertSame(['type' => 'send', 'to' => 'heron', 'text' => 'Hi', 'replyTo' => 'm1'], $request);
                    $socket->write("{\"type\":\"result\",\"id\":$id,\"ok\":true,\"messageId\":\"m2\",\"delivered\":true}\n");
                } else {
                    self::assertSame(['type' => 'agents'], $request);
                    $socket->write("{\"type\":\"result\",\"id\":$id,\"ok\":true,\"agents\":[]}\n");
                }
                $socket->close();
            }
        });
        try {
            $client = new MailClient($endpoint, 'launch', 'token', $first->complete(...), new TestLogger());
            $client->start();
            $this->assertSame('m1', $first->getFuture()->await($deadline)['id']);
            $this->assertSame('m2', $client->request(['type' => 'send', 'to' => 'heron', 'text' => 'Hi', 'replyTo' => 'm1'])?->messageId);
            $this->assertSame([], $client->request(['type' => 'agents'])?->agents);
            $peer->await($deadline);
        } finally {
            $server->close();
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }
}

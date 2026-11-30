<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Socket\ServerSocket;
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
    private string $directory;
    private string $endpoint;
    private ServerSocket $server;

    protected function setUp(): void
    {
        $this->directory = TestDirectoryIsolation::createOsTempDir('mail');
        $this->endpoint = $this->directory.'/m.sock';
        $this->server = listen('unix://'.$this->endpoint);
    }

    protected function tearDown(): void
    {
        $this->server->close();
        TestDirectoryIsolation::removeDirectory($this->directory);
    }

    public static function refusedFrames(): iterable
    {
        yield 'unauthorized' => ['{"type":"hello","ok":false,"error":"unauthorized"}', false, 'unauthorized'];
        yield 'invalid hello' => ['{"type":"hello","ok":true,"name":12}', false, 'name'];
        yield 'bad JSON' => ['{', false, 'Syntax error'];
        yield 'oversized frame' => [str_repeat('x', 65537), false, 'exceeds 64 KiB'];
        yield 'closed before reply' => ['', true, 'closed the mail connection before replying'];
        yield 'mail on send-only connection' => ['{"type":"mail","message":{"id":"m","from":"heron","text":"Hi","replyTo":null,"sentAt":1}}', true, 'Unexpected Hatfield 360 mail frame on a send-only connection'];
        yield 'malformed roster' => ['{"type":"result","id":1,"ok":true,"agents":[{"name":"heron"}]}', true, '[provider]'];
        yield 'malformed send result' => ['{"type":"result","id":1,"ok":true,"messageId":"m","delivered":"false"}', true, 'delivered'];
    }

    #[DataProvider('refusedFrames')]
    public function testRequestPreservesSocketBoundaryFailure(string $reply, bool $afterHello, string $error): void
    {
        $deadline = new TimeoutCancellation(5);
        $peer = async(function () use ($deadline, $reply, $afterHello): void {
            $socket = $this->server->accept($deadline);
            self::assertNotNull($socket);
            try {
                $lines = splitLines($socket, $deadline);
                $lines->valid();
                if ($afterHello) {
                    $socket->write("{\"type\":\"hello\",\"ok\":true,\"name\":\"wren\",\"worker\":false}\n");
                    $lines->next();
                }
                if ('' !== $reply) {
                    $socket->write($reply."\n");
                }
            } finally {
                $socket->close();
            }
        });
        $logger = new TestLogger();
        $client = new MailClient($this->endpoint, 'launch', 'token', $logger);
        $this->expectExceptionMessage($error);
        try {
            $client->request(['type' => str_contains($reply, 'messageId') ? 'send' : 'agents']);
        } finally {
            $peer->await($deadline);
            $this->assertSame('hatfield_360.mail_failed', $logger->records[0]['message'] ?? null);
            $this->assertSame('request', $logger->records[0]['context']['connection']);
            $this->assertStringContainsString($error, $logger->records[0]['context']['error']);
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

    public function testEachRequestUsesItsOwnSendOnlyConnection(): void
    {
        $deadline = new TimeoutCancellation(5);
        $peer = async(function () use ($deadline): void {
            foreach (['send', 'agents'] as $type) {
                $socket = $this->server->accept($deadline);
                self::assertInstanceOf(Socket::class, $socket);
                $lines = splitLines($socket, $deadline);
                $lines->valid();
                self::assertSame(['type' => 'hello', 'launchId' => 'launch', 'token' => 'token', 'receive' => false], json_decode($lines->current(), true, flags: \JSON_THROW_ON_ERROR));
                $socket->write("{\"type\":\"hello\",\"ok\":true,\"name\":\"wren\",\"worker\":false}\n");
                $lines->next();
                $request = json_decode($lines->current(), true, flags: \JSON_THROW_ON_ERROR);
                self::assertSame($type, $request['type']);
                $socket->write('send' === $type
                    ? "{\"type\":\"result\",\"id\":1,\"ok\":true,\"messageId\":\"m2\",\"delivered\":true}\n"
                    : "{\"type\":\"result\",\"id\":1,\"ok\":true,\"agents\":[]}\n");
                $lines->next();
                self::assertFalse($lines->valid(), 'The client closes a send-only connection after its reply.');
            }
        });
        $client = new MailClient($this->endpoint, 'launch', 'token', new TestLogger());
        $this->assertSame('m2', $client->request(['type' => 'send', 'to' => 'heron', 'text' => 'Hi'])->messageId);
        $this->assertSame([], $client->request(['type' => 'agents'])->agents);
        $peer->await($deadline);
    }

    public function testReceiverDeliversMailDrainedWithTheHelloReply(): void
    {
        $deadline = new TimeoutCancellation(5);
        $peer = async(function () use ($deadline): Socket {
            $socket = $this->server->accept($deadline);
            self::assertInstanceOf(Socket::class, $socket);
            $lines = splitLines($socket, $deadline);
            $lines->valid();
            self::assertSame(['type' => 'hello', 'launchId' => 'launch', 'token' => 'token'], json_decode($lines->current(), true, flags: \JSON_THROW_ON_ERROR));
            // The app drains its queue right after the hello reply.
            $socket->write("{\"type\":\"hello\",\"ok\":true,\"name\":\"wren\",\"worker\":false}\n"
                ."{\"type\":\"mail\",\"message\":{\"id\":\"m1\",\"from\":\"heron\",\"text\":\"First\",\"replyTo\":null,\"sentAt\":1}}\n"
                ."{\"type\":\"mail\",\"message\":{\"id\":\"m2\",\"from\":\"heron\",\"text\":\"Second\",\"replyTo\":\"m0\",\"sentAt\":2}}\n");

            return $socket;
        });
        $mail = [];
        $both = new DeferredFuture();
        $client = new MailClient($this->endpoint, 'launch', 'token', new TestLogger());
        $client->receive(static function (array $message) use (&$mail, $both): void {
            $mail[] = $message;
            if (2 === \count($mail)) {
                $both->complete();
            }
        });
        $both->getFuture()->await($deadline);
        $peer->await($deadline)->close();
        $this->assertSame([
            ['id' => 'm1', 'from' => 'heron', 'text' => 'First', 'replyTo' => null],
            ['id' => 'm2', 'from' => 'heron', 'text' => 'Second', 'replyTo' => 'm0'],
        ], $mail);
    }

    public function testReceiverSkipsBadFramesAndReconnectsAfterTheConnectionFails(): void
    {
        $deadline = new TimeoutCancellation(5);
        $ended = new DeferredFuture();
        $logger = new class($ended) extends AbstractLogger {
            /** @var list<array<string, mixed>> */
            public array $contexts = [];

            public function __construct(private readonly DeferredFuture $ended)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->contexts[] = $context;
                if ('receive' === $context['connection']) {
                    $this->ended->complete();
                }
            }
        };
        $peer = async(function () use ($deadline): void {
            $socket = $this->acceptReceiver($deadline);
            $socket->write("{\"type\":\"hello\",\"ok\":true,\"name\":\"wren\",\"worker\":false}\n"
                ."{\"type\":\"result\",\"id\":1,\"ok\":true,\"agents\":[]}\n"
                ."not json\n"
                ."{\"type\":\"mail\",\"message\":{\"id\":\"m1\",\"from\":\"heron\",\"text\":\"Kept\",\"replyTo\":null,\"sentAt\":1,\"subject\":\"new field\"},\"priority\":1}\n"
                .'{"type":"mail"');
            $socket->close();
        });
        $mail = [];
        $client = new MailClient($this->endpoint, 'launch', 'token', $logger);
        $client->receive(static function (array $message) use (&$mail): void {
            $mail[] = $message;
        });
        $peer->await($deadline);
        $ended->getFuture()->await($deadline);

        $this->assertSame([['id' => 'm1', 'from' => 'heron', 'text' => 'Kept', 'replyTo' => null]], $mail);
        $this->assertSame(['receive_frame', 'receive_frame', 'receive'], array_column($logger->contexts, 'connection'));
        $this->assertStringContainsString('Unexpected Hatfield 360 result frame on the receiving connection', $logger->contexts[0]['error']);
        $this->assertStringContainsString('Incomplete Hatfield 360 mail frame', $logger->contexts[2]['error']);

        // The failed connection no longer blocks a new receiver.
        $reconnected = async(function () use ($deadline): Socket {
            $socket = $this->acceptReceiver($deadline);
            $socket->write("{\"type\":\"hello\",\"ok\":true,\"name\":\"wren\",\"worker\":false}\n");

            return $socket;
        });
        $client->receive(static fn () => null);
        $reconnected->await($deadline)->close();
    }

    private function acceptReceiver(TimeoutCancellation $deadline): Socket
    {
        $socket = $this->server->accept($deadline);
        $this->assertInstanceOf(Socket::class, $socket);
        $lines = splitLines($socket, $deadline);
        $lines->valid();
        $this->assertSame(['type' => 'hello', 'launchId' => 'launch', 'token' => 'token'], json_decode($lines->current(), true, flags: \JSON_THROW_ON_ERROR));

        return $socket;
    }
}

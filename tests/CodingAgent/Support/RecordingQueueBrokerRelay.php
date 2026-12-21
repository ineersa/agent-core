<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Amp\Future;
use Amp\NullCancellation;
use Amp\Socket\ServerSocket;
use Amp\Socket\Socket;
use Ineersa\SqliteQueue\Protocol\ControlField;
use Ineersa\SqliteQueue\Protocol\Frame;
use Ineersa\SqliteQueue\Protocol\Operation;

use function Amp\async;
use function Amp\ByteStream\pipe;
use function Amp\Socket\connect;
use function Amp\Socket\listen;

/**
 * Relays queue-broker connections and records the queues of each WAIT_ANY request,
 * decoded with the library's own frame codec. $onWaitAny runs once the request is
 * on its way to the broker, while the client is suspended in that wait.
 */
final class RecordingQueueBrokerRelay
{
    /** @var list<list<string>> */
    public array $waitAnyQueues = [];

    private readonly ServerSocket $server;

    /** @var list<Future<mixed>> */
    private array $streams = [];

    public function __construct(
        private readonly string $brokerPath,
        public readonly string $path,
        private readonly ?\Closure $onWaitAny = null,
    ) {
        $this->server = listen('unix://'.$path);
        $this->streams[] = async(function (): void {
            while (null !== $client = $this->server->accept()) {
                $broker = connect('unix://'.$this->brokerPath);
                $this->streams[] = async(static fn (): int => pipe($broker, $client));
                $this->streams[] = async(fn () => $this->forwardRequests($client, $broker));
            }
        });
    }

    /** Stop accepting and wait until every relayed connection has ended. */
    public function close(): void
    {
        $this->server->close();
        Future\await($this->streams);
    }

    private function forwardRequests(Socket $client, Socket $broker): void
    {
        try {
            while (null !== $frame = Frame::read($client, new NullCancellation())) {
                Frame::write($broker, $frame->encode(), new NullCancellation());
                if (Operation::WaitAny->value === $frame->control[ControlField::Operation->value]) {
                    $this->waitAnyQueues[] = $frame->control[ControlField::Queues->value];
                    $this->onWaitAny?->__invoke();
                }
            }
        } finally {
            $broker->close();
            $client->close();
        }
    }
}

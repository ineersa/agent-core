<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Support;

use Amp\DeferredFuture;
use Ineersa\AcpSdk\Transport\Transport;

/**
 * The ACP stream of a session under test: keeps what the agent sends and answers its requests from a script.
 *
 * Reading waits for the next message the agent itself made possible, or for the close, so that a run of the
 * connection never ends before the script wants it to.
 */
final class RecordingAcpTransport implements Transport
{
    /** @var list<array<string, mixed>> Every message the agent sent, decoded, in order */
    public array $sent = [];

    /** @var array<string, mixed>|null The JSON-RPC result that answers the next request of the agent */
    public ?array $answer = null;

    /** @var list<string> Messages waiting to be read */
    private array $incoming = [];

    /** @var list<DeferredFuture<null>> Readers waiting for a message or for the close */
    private array $readers = [];

    private bool $closed = false;

    /** @var DeferredFuture<null>|null While set, every write waits for it, as a write waits for a client that reads slowly */
    private ?DeferredFuture $held = null;

    public function receive(): ?string
    {
        while (true) {
            if ([] !== $this->incoming) {
                return array_shift($this->incoming);
            }
            if ($this->closed) {
                return null;
            }

            $reader = new DeferredFuture();
            $this->readers[] = $reader;
            $reader->getFuture()->await();
        }
    }

    public function send(string $message): void
    {
        $decoded = json_decode($message, true, 512, \JSON_THROW_ON_ERROR);
        $this->sent[] = $decoded;

        if (\array_key_exists('id', $decoded) && \array_key_exists('method', $decoded) && null !== $this->answer) {
            $this->deliver($decoded['id'], $this->answer);
        }
        $this->held?->getFuture()->await();
    }

    /** Holds every write from now on until {@see releaseWrites()}: what the agent sent stays unconfirmed to it meanwhile. */
    public function holdWrites(): void
    {
        $this->held = new DeferredFuture();
    }

    /** Lets the writes it held through: the agent is told they were written. */
    public function releaseWrites(): void
    {
        $this->held?->complete();
        $this->held = null;
    }

    public function close(): void
    {
        $this->releaseWrites();
        $this->closed = true;
        $this->incoming = [];
        $this->wakeReaders();
    }

    /** @return list<int> The ids of the requests the agent sent, in order */
    public function requests(): array
    {
        return array_column($this->requestsSent(), 'id');
    }

    /**
     * Answers the request the agent sent at the given index of {@see requests()}, as a client would.
     *
     * @param array<string, mixed> $result
     */
    public function answerRequest(int $index, array $result): void
    {
        $requests = $this->requestsSent();

        $this->deliver($requests[$index]['id'], $result);
    }

    /** @return list<array<string, mixed>> The params of the session/update notifications the agent sent */
    public function sessionUpdates(): array
    {
        return array_values(array_map(
            static fn (array $message): array => $message['params'],
            array_filter($this->sent, static fn (array $message): bool => 'session/update' === ($message['method'] ?? null)),
        ));
    }

    /** @return list<array<string, mixed>> The requests the agent sent, in order */
    private function requestsSent(): array
    {
        return array_values(array_filter(
            $this->sent,
            static fn (array $message): bool => \array_key_exists('id', $message) && \array_key_exists('method', $message),
        ));
    }

    /** @param array<string, mixed> $result */
    private function deliver(int|string $id, array $result): void
    {
        $this->incoming[] = json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], \JSON_THROW_ON_ERROR);
        $this->wakeReaders();
    }

    private function wakeReaders(): void
    {
        $readers = $this->readers;
        $this->readers = [];
        foreach ($readers as $reader) {
            $reader->complete(null);
        }
    }
}

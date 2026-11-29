<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\Hatfield360;

use Amp\Cancellation;
use Amp\Socket\DnsSocketConnector;
use Amp\Socket\Socket;
use Amp\TimeoutCancellation;
use Ineersa\HatfieldExt\Hatfield360\DTO\MailFrameDTO;
use Psr\Log\LoggerInterface;

use function Amp\async;

/**
 * Hatfield 360 agent mail socket client.
 *
 * The interactive process holds the launch's single receiving connection.
 * Tool calls, which run in other processes, open short send-only connections
 * so they never replace that receiver.
 */
final class MailClient
{
    private const int MAX_FRAME_BYTES = 65536;
    private const int TIMEOUT_SECONDS = 5;
    private readonly MailProtocol $protocol;
    private bool $receiving = false;

    public function __construct(
        private readonly string $endpoint,
        private readonly string $launchId,
        private readonly string $token,
        private readonly LoggerInterface $logger,
    ) {
        $this->protocol = new MailProtocol();
    }

    /**
     * Connects once as the launch's receiver in the background and hands each
     * pushed message to $deliver until the app closes the connection.
     *
     * @param \Closure(array{id: string, from: string, text: string, replyTo: ?string}): void $deliver
     */
    public function receive(\Closure $deliver): void
    {
        if ($this->receiving) {
            return;
        }
        $this->receiving = true;
        async(function () use ($deliver): void {
            $socket = null;
            $buffer = '';
            try {
                $socket = $this->connect(true, $buffer, new TimeoutCancellation(self::TIMEOUT_SECONDS));
                foreach ($this->frames($socket, $buffer, null) as $frame) {
                    if (null === $frame->message) {
                        throw new \UnexpectedValueException('Unexpected Hatfield 360 '.$frame->type.' frame on the receiving connection.');
                    }
                    $deliver(['id' => $frame->message['id'], 'from' => $frame->message['from'], 'text' => $frame->message['text'], 'replyTo' => $frame->message['replyTo']]);
                }
            } catch (\Throwable $exception) {
                $this->logFailure('receive', $exception);
            } finally {
                $socket?->close();
            }
        })->ignore();
    }

    /**
     * Sends one request on its own send-only connection and returns the reply.
     *
     * @param array<string, mixed> $body
     */
    public function request(array $body): MailFrameDTO
    {
        $deadline = new TimeoutCancellation(self::TIMEOUT_SECONDS);
        $socket = null;
        $buffer = '';
        try {
            $socket = $this->connect(false, $buffer, $deadline);
            $frame = self::encode($body + ['id' => 1]);
            if (\strlen($frame) > self::MAX_FRAME_BYTES + 1) {
                throw new \UnexpectedValueException('Hatfield 360 mail frame exceeds 64 KiB.');
            }
            self::writeFrame($socket, $frame, $deadline);
            foreach ($this->frames($socket, $buffer, $deadline) as $reply) {
                if ('result' !== $reply->type || 1 !== $reply->id) {
                    throw new \UnexpectedValueException('Unexpected Hatfield 360 '.$reply->type.' frame on a send-only connection.');
                }

                return $reply;
            }
            throw new \UnexpectedValueException('Hatfield 360 closed the mail connection before replying.');
        } catch (\Throwable $exception) {
            $this->logFailure('request', $exception);
            throw $exception;
        } finally {
            $socket?->close();
        }
    }

    /** @param string $buffer receives bytes read after the hello reply */
    private function connect(bool $receive, string &$buffer, Cancellation $deadline): Socket
    {
        $socket = (new DnsSocketConnector())->connect('unix://'.$this->endpoint, cancellation: $deadline);
        try {
            self::writeFrame($socket, self::encode(['type' => 'hello', 'launchId' => $this->launchId, 'token' => $this->token, ...($receive ? [] : ['receive' => false])]), $deadline);
            foreach ($this->frames($socket, $buffer, $deadline) as $frame) {
                if ('hello' !== $frame->type || true !== $frame->ok) {
                    throw new \UnexpectedValueException('Hatfield 360 mail hello refused: '.($frame->error ?? 'unexpected '.$frame->type.' frame'));
                }

                return $socket;
            }
            throw new \UnexpectedValueException('Hatfield 360 closed the mail connection before hello.');
        } catch (\Throwable $exception) {
            $socket->close();
            throw $exception;
        }
    }

    /**
     * Yields validated NDJSON frames until the peer closes the socket. The
     * shared buffer keeps frames that arrived with an earlier one, such as
     * queued mail drained right after the hello reply.
     *
     * @return \Generator<int, MailFrameDTO>
     */
    private function frames(Socket $socket, string &$buffer, ?Cancellation $deadline): \Generator
    {
        while (true) {
            while (false !== $newline = strpos($buffer, "\n")) {
                if ($newline > self::MAX_FRAME_BYTES) {
                    throw new \UnexpectedValueException('Hatfield 360 mail frame exceeds 64 KiB.');
                }
                $line = substr($buffer, 0, $newline);
                $buffer = substr($buffer, $newline + 1);
                yield $this->protocol->decode($line);
            }
            if (\strlen($buffer) > self::MAX_FRAME_BYTES) {
                throw new \UnexpectedValueException('Hatfield 360 mail frame exceeds 64 KiB.');
            }
            $chunk = $socket->read($deadline);
            if (null === $chunk) {
                break;
            }
            $buffer .= $chunk;
        }
        if ('' !== $buffer) {
            throw new \UnexpectedValueException('Incomplete Hatfield 360 mail frame at socket closure.');
        }
    }

    private static function writeFrame(Socket $socket, string $frame, Cancellation $deadline): void
    {
        // Amp writes have no cancellation argument. Close only the exact socket
        // captured for this write, never another connection.
        $subscription = $deadline->subscribe(static fn () => $socket->close());
        try {
            $deadline->throwIfRequested();
            $socket->write($frame);
        } finally {
            $deadline->unsubscribe($subscription);
        }
    }

    /** @param array<string, mixed> $frame */
    private static function encode(array $frame): string
    {
        return json_encode($frame, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_LINE_TERMINATORS)."\n";
    }

    private function logFailure(string $connection, \Throwable $exception): void
    {
        $this->logger->warning('hatfield_360.mail_failed', ['component' => 'hatfield_360', 'event_type' => 'mail_failed', 'connection' => $connection, 'exception_class' => $exception::class, 'error' => $exception->getMessage()]);
    }
}

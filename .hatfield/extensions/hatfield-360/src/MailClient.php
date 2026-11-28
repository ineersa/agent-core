<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\Hatfield360;

use Amp\ByteStream\StreamException;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\Future;
use Amp\Socket\DnsSocketConnector;
use Amp\Socket\Socket;
use Amp\TimeoutCancellation;
use Ineersa\HatfieldExt\Hatfield360\DTO\MailFrameDTO;
use Psr\Log\LoggerInterface;

use function Amp\async;

final class MailClient
{
    private const int MAX_FRAME_BYTES = 65536;
    /** @var Future<bool>|null */
    private ?Future $ready = null;
    private ?Socket $socket = null;
    private int $nextId = 0;
    private ?\Throwable $unobservedFailure = null;
    private readonly MailProtocol $protocol;
    /** @var array<int, DeferredFuture<MailFrameDTO|null>> */
    private array $pending = [];

    /** @param \Closure(array{id: string, from: string, text: string, replyTo: ?string}): void $deliver */
    public function __construct(
        private readonly string $endpoint,
        private readonly string $launchId,
        private readonly string $token,
        private readonly \Closure $deliver,
        private readonly LoggerInterface $logger,
        private readonly string $runId = '',
    ) {
        $this->protocol = new MailProtocol();
    }

    public function start(): void
    {
        if (null !== $this->ready) {
            return;
        }
        $ready = new DeferredFuture();
        $this->ready = $ready->getFuture();
        $this->ready->ignore();
        async($this->readConnection(...), $ready)->ignore();
    }

    /** @param array<string, mixed> $body
     */
    public function request(array $body): ?MailFrameDTO
    {
        $backgroundFailure = $this->unobservedFailure;
        $this->unobservedFailure = null;
        $this->start();
        $deadline = new TimeoutCancellation(5);
        $id = ++$this->nextId;
        $socket = null;
        try {
            if (!$this->ready?->await($deadline) || null === $socket = $this->socket) {
                if (null !== $backgroundFailure) {
                    throw $backgroundFailure;
                }

                return null;
            }
            $frame = self::encode($body + ['id' => $id]);
            if (\strlen($frame) > self::MAX_FRAME_BYTES + 1) {
                throw new \UnexpectedValueException('Hatfield 360 mail frame exceeds 64 KiB.');
            }
            $result = $this->pending[$id] = new DeferredFuture();
            self::writeFrame($socket, $frame, $deadline);

            $reply = $result->getFuture()->await($deadline);
            if (null === $reply && null !== $backgroundFailure) {
                throw $backgroundFailure;
            }

            return $reply;
        } catch (StreamException|CancelledException $exception) {
            $this->logFailure($exception);
            $socket?->close();
            throw $exception;
        } catch (\Throwable $exception) {
            if ($this->unobservedFailure === $exception) {
                $this->unobservedFailure = null;
            }
            throw $exception;
        } finally {
            unset($this->pending[$id]);
        }
    }

    /** @param DeferredFuture<bool> $ready */
    private function readConnection(DeferredFuture $ready): void
    {
        $socket = null;
        $authenticated = false;
        $failure = null;
        try {
            $deadline = new TimeoutCancellation(5);
            $socket = (new DnsSocketConnector())->connect('unix://'.$this->endpoint, cancellation: $deadline);
            self::writeFrame($socket, self::encode(['type' => 'hello', 'launchId' => $this->launchId, 'token' => $this->token]), $deadline);
            $buffer = '';
            while (null !== $chunk = $socket->read($authenticated ? null : $deadline)) {
                $buffer .= $chunk;
                while (false !== $newline = strpos($buffer, "\n")) {
                    if ($newline > self::MAX_FRAME_BYTES) {
                        throw new \UnexpectedValueException('Hatfield 360 mail frame exceeds 64 KiB.');
                    }
                    $frame = $this->protocol->decode(substr($buffer, 0, $newline));
                    $buffer = substr($buffer, $newline + 1);
                    if (!$authenticated) {
                        if ('hello' !== $frame->type || true !== $frame->ok) {
                            throw new \UnexpectedValueException('Hatfield 360 mail hello refused: '.($frame->error ?? 'unexpected '.$frame->type.' frame'));
                        }
                        $authenticated = true;
                        $this->socket = $socket;
                        $ready->complete(true);
                    } elseif (null !== $frame->message) {
                        ($this->deliver)(['id' => $frame->message['id'], 'from' => $frame->message['from'], 'text' => $frame->message['text'], 'replyTo' => $frame->message['replyTo']]);
                    } elseif (null !== $frame->id) {
                        $pending = $this->pending[$frame->id] ?? null;
                        unset($this->pending[$frame->id]);
                        $pending?->complete($frame);
                    } else {
                        throw new \UnexpectedValueException('Unexpected Hatfield 360 mail hello after authentication.');
                    }
                }
                if (\strlen($buffer) > self::MAX_FRAME_BYTES) {
                    throw new \UnexpectedValueException('Hatfield 360 mail frame exceeds 64 KiB.');
                }
            }
            if ('' !== $buffer) {
                throw new \UnexpectedValueException('Incomplete Hatfield 360 mail frame at socket closure.');
            }
        } catch (\Throwable $exception) {
            $this->logFailure($exception);
            $failure = $exception;
        } finally {
            $socket?->close();
            $this->socket = null;
            $this->ready = null;
            if (null !== $failure && [] === $this->pending) {
                $this->unobservedFailure = $failure;
            }
            foreach ($this->pending as $pending) {
                null === $failure ? $pending->complete(null) : $pending->error($failure);
            }
            $this->pending = [];
            if (!$authenticated) {
                null === $failure ? $ready->complete(false) : $ready->error($failure);
            }
        }
    }

    private static function writeFrame(Socket $socket, string $frame, Cancellation $deadline): void
    {
        // Amp writes have no cancellation argument. Close only the exact socket
        // captured for this write, never a later connection in the client field.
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

    private function logFailure(\Throwable $exception): void
    {
        $this->logger->warning('hatfield_360.mail_failed', ['component' => 'hatfield_360', 'event_type' => 'mail_failed', 'run_id' => $this->runId, 'session_id' => $this->runId, 'exception_class' => $exception::class, 'error' => $exception->getMessage()]);
    }
}

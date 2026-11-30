<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\Hatfield360;

use Amp\Cancellation;
use Amp\Socket\DnsSocketConnector;
use Amp\Socket\Socket;
use Amp\TimeoutCancellation;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCancellationTokenInterface;
use Ineersa\HatfieldExt\Hatfield360\DTO\MailFrameDTO;
use Ineersa\HatfieldExt\Hatfield360\Exception\MailRefusedException;
use Ineersa\HatfieldExt\Hatfield360\Exception\MailUnavailableException;
use Ineersa\HatfieldExt\Hatfield360\Validator\MailFrameValidator;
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
    // The app gives the window up to 30 seconds to open or confirm closing a worker pane.
    private const int PANE_OPERATION_TIMEOUT_SECONDS = 35;
    private readonly MailFrameValidator $frames;
    private bool $receiving = false;

    public function __construct(
        private readonly string $endpoint,
        private readonly string $launchId,
        private readonly string $token,
        private readonly LoggerInterface $logger,
    ) {
        $this->frames = new MailFrameValidator();
    }

    /**
     * Connects as the launch's receiver in the background and hands each
     * pushed message to $deliver until the connection ends. A call while
     * connected does nothing; a call after the connection ended reconnects.
     *
     * @param \Closure(array{id: string, from: string, text: string, replyTo: ?string, to?: string, cc?: string}, string): void $deliver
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
                [$socket, $hello] = $this->connect(true, $buffer, new TimeoutCancellation(self::TIMEOUT_SECONDS));
                foreach ($this->lines($socket, $buffer, null) as $line) {
                    try {
                        $frame = $this->frames->decode($line);
                        if (null === $frame->message) {
                            throw new \UnexpectedValueException('Unexpected Hatfield 360 '.$frame->type.' frame on the receiving connection.');
                        }
                    } catch (\Throwable $exception) {
                        // Framing is intact, so one bad frame skips only itself.
                        $this->logFailure('receive_frame', $exception);
                        continue;
                    }
                    $deliver(['id' => $frame->message['id'], 'from' => $frame->message['from'], 'text' => $frame->message['text'], 'replyTo' => $frame->message['replyTo'], ...array_intersect_key($frame->message, ['to' => true, 'cc' => true])], (string) $hello->name);
                }
            } catch (\Throwable $exception) {
                $this->logFailure('receive', $exception);
            } finally {
                $socket?->close();
                $this->receiving = false;
            }
        })->ignore();
    }

    /** Whether the app has identified this launch as a lead. */
    public function isLead(): bool
    {
        $buffer = '';
        try {
            [$socket, $hello] = $this->connect(false, $buffer, new TimeoutCancellation(self::TIMEOUT_SECONDS));
            $socket->close();

            return false === $hello->worker;
        } catch (\Throwable $exception) {
            // Keep peer tools available to report the connection error, but never assume the lead role.
            $this->logFailure('role', $exception);

            return false;
        }
    }

    /**
     * Sends one request on its own send-only connection and returns the reply.
     *
     * @param array<string, mixed> $body
     */
    public function request(array $body, ?ToolCancellationTokenInterface $cancellation = null): MailFrameDTO
    {
        $deadline = new TimeoutCancellation(\in_array($body['type'] ?? null, ['start', 'resume', 'close'], true) ? self::PANE_OPERATION_TIMEOUT_SECONDS : self::TIMEOUT_SECONDS);
        $socket = null;
        $buffer = '';
        $dispatchStarted = false;
        try {
            self::checkBeforeDispatch($cancellation);
            [$socket] = $this->connect(false, $buffer, $deadline);
            $frame = self::encode($body + ['id' => 1]);
            if (\strlen($frame) > self::MAX_FRAME_BYTES + 1) {
                throw new \UnexpectedValueException('Hatfield 360 mail frame exceeds 64 KiB.');
            }
            self::checkBeforeDispatch($cancellation);
            $dispatchStarted = true;
            self::writeFrame($socket, $frame, $deadline);
            // After dispatch only the app can confirm the outcome; cancellation is not a rollback.
            foreach ($this->lines($socket, $buffer, $deadline) as $line) {
                $reply = $this->frames->decode($line);
                if ('result' !== $reply->type || 1 !== $reply->id) {
                    throw new \UnexpectedValueException('Unexpected Hatfield 360 '.$reply->type.' frame on a send-only connection.');
                }

                return $reply;
            }
            throw new \UnexpectedValueException('Hatfield 360 closed the mail connection before replying.');
        } catch (\Throwable $exception) {
            $this->logFailure('request', $exception);
            if ($dispatchStarted && true === $cancellation?->isCancellationRequested()) {
                throw new MailUnavailableException('The worker request may already have reached Hatfield 360; its outcome could not be confirmed. '.$exception->getMessage(), previous: $exception);
            }
            throw $exception;
        } finally {
            $socket?->close();
        }
    }

    private static function checkBeforeDispatch(?ToolCancellationTokenInterface $cancellation): void
    {
        if (true === $cancellation?->isCancellationRequested()) {
            throw new MailRefusedException('The worker request was cancelled before it was sent.');
        }
    }

    /**
     * @param string $buffer receives bytes read after the hello reply
     *
     * @return array{Socket, MailFrameDTO}
     */
    private function connect(bool $receive, string &$buffer, Cancellation $deadline): array
    {
        $socket = (new DnsSocketConnector())->connect('unix://'.$this->endpoint, cancellation: $deadline);
        try {
            self::writeFrame($socket, self::encode(['type' => 'hello', 'launchId' => $this->launchId, 'token' => $this->token, ...($receive ? [] : ['receive' => false])]), $deadline);
            foreach ($this->lines($socket, $buffer, $deadline) as $line) {
                $frame = $this->frames->decode($line);
                if ('hello' !== $frame->type || true !== $frame->ok) {
                    throw new \UnexpectedValueException('Hatfield 360 mail hello refused: '.($frame->error ?? 'unexpected '.$frame->type.' frame'));
                }

                return [$socket, $frame];
            }
            throw new \UnexpectedValueException('Hatfield 360 closed the mail connection before hello.');
        } catch (\Throwable $exception) {
            $socket->close();
            throw $exception;
        }
    }

    /**
     * Yields NDJSON lines until the peer closes the socket. The shared buffer
     * keeps frames that arrived with an earlier one, such as queued mail
     * drained right after the hello reply.
     *
     * @return \Generator<int, string>
     */
    private function lines(Socket $socket, string &$buffer, ?Cancellation $deadline): \Generator
    {
        while (true) {
            while (false !== $newline = strpos($buffer, "\n")) {
                if ($newline > self::MAX_FRAME_BYTES) {
                    throw new \UnexpectedValueException('Hatfield 360 mail frame exceeds 64 KiB.');
                }
                $line = substr($buffer, 0, $newline);
                $buffer = substr($buffer, $newline + 1);
                yield $line;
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

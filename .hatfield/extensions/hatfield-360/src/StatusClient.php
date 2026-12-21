<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\Hatfield360;

use Amp\ByteStream\StreamException;
use Amp\CancelledException;
use Amp\Socket\DnsSocketConnector;
use Amp\TimeoutCancellation;
use Ineersa\HatfieldExt\Hatfield360\Exception\ReportFailedException;
use Ineersa\HatfieldExt\Hatfield360\Exception\WorkerEventsUnsupportedException;
use Symfony\Component\Uid\Uuid;

final class StatusClient
{
    public const int MAX_FRAME_BYTES = 65_536;
    private bool $contextSupported = false;
    private bool $reasoningSupported = false;

    private function __construct(
        private readonly string $endpoint,
        private readonly string $launchId,
        #[\SensitiveParameter] private readonly string $token,
    ) {
    }

    public static function fromEnvironment(): ?self
    {
        $endpoint = self::endpoint();
        $launchId = getenv('H360_STATUS_LAUNCH_ID');
        $token = getenv('H360_STATUS_TOKEN');
        if (null === $endpoint || !self::uuid($launchId) || !self::token($token)) {
            return null;
        }

        return new self($endpoint, $launchId, $token);
    }

    /** Retry a transient response once with exactly the same owner identity. */
    public static function registerManual(string $instanceId, int $pid, string $pidNamespace, string $startTicks): ?self
    {
        $endpoint = self::endpoint();
        $bootstrap = getenv('H360_STATUS_BOOTSTRAP_TOKEN');
        if (false !== getenv('H360_STATUS_LAUNCH_ID') || false !== getenv('H360_STATUS_TOKEN')
            || null === $endpoint || !self::token($bootstrap)
            || !self::uuid($instanceId) || $pid < 1 || $pid > 0x7FFF_FFFF
            || 1 !== preg_match('/\A[1-9][0-9]{0,19}\z/', $pidNamespace)
            || 1 !== preg_match('/\A[1-9][0-9]{0,19}\z/', $startTicks)) {
            return null;
        }
        $request = [
            'version' => 1, 'kind' => 'launch.register', 'bootstrapToken' => $bootstrap,
            'instanceId' => $instanceId, 'provider' => 'hatfield',
            'owner' => ['pid' => $pid, 'pidNamespace' => $pidNamespace, 'startTicks' => $startTicks],
        ];
        $reply = self::request($endpoint, $request);
        if (null === $reply || true === ($reply['retryable'] ?? false) || \in_array($reply['error'] ?? null, ['unavailable', 'limit'], true)) {
            $reply = self::request($endpoint, $request);
        }
        if (\is_string($reply['error'] ?? null)) {
            throw new ReportFailedException($reply['error']);
        }
        $launchId = $reply['launchId'] ?? null;
        $token = $reply['token'] ?? null;
        if (true !== ($reply['ok'] ?? null) || !self::uuid($launchId) || !self::token($token)) {
            return null;
        }

        return new self($endpoint, $launchId, $token);
    }

    /** @param array<array-key, mixed> $fields */
    public function send(string $kind, string $sessionId, int $sequence, int $sessionEpoch, array $fields = []): bool
    {
        if ('worker.capabilities' === $kind) {
            $this->contextSupported = false;
            $this->reasoningSupported = false;
        }
        $reply = $this->sendEvent($kind, $sessionId, $sequence, $sessionEpoch, (string) Uuid::v7(), $fields);

        return \in_array($reply, ['accepted', 'duplicate'], true);
    }

    public function supportsContext(): bool
    {
        return $this->contextSupported;
    }

    public function supportsReasoning(): bool
    {
        return $this->reasoningSupported;
    }

    /** @param array<array-key, mixed> $fields */
    private function sendEvent(string $kind, string $sessionId, int $sequence, int $sessionEpoch, string $eventId, array $fields): ?string
    {
        if (!EventSchema::id($eventId) || !EventSchema::accepts($kind, $sessionId, $sequence, $sessionEpoch, $fields)) {
            return null;
        }

        $reply = self::request($this->endpoint, [
            'version' => 1,
            'kind' => $kind,
            'launchId' => $this->launchId,
            'token' => $this->token,
            'eventId' => $eventId,
            'sessionId' => $sessionId,
            'sequence' => $sequence,
            'sessionEpoch' => $sessionEpoch,
        ] + $fields);

        if ('worker.capabilities' === $kind && false === ($reply['ok'] ?? null) && 'invalid' === ($reply['error'] ?? null)) {
            throw new WorkerEventsUnsupportedException($reply['error']);
        }
        if (\is_string($reply['error'] ?? null)) {
            throw new ReportFailedException($reply['error']);
        }

        if ('worker.capabilities' === $kind) {
            $validCapabilities = true === ($reply['ok'] ?? null)
                && \in_array($reply['status'] ?? null, ['accepted', 'duplicate'], true)
                && \is_array($reply['capabilities'] ?? null)
                && array_is_list($reply['capabilities'])
                && array_all($reply['capabilities'], static fn (mixed $capability): bool => \is_string($capability));
            $this->contextSupported = $validCapabilities && \in_array('snapshot.context', $reply['capabilities'], true);
            $this->reasoningSupported = $validCapabilities && \in_array('snapshot.reasoning', $reply['capabilities'], true);
        }

        return true === ($reply['ok'] ?? null) && \is_string($reply['status'] ?? null) ? $reply['status'] : null;
    }

    private static function endpoint(): ?string
    {
        $endpoint = getenv('H360_STATUS_ENDPOINT');

        return \is_string($endpoint) && str_starts_with($endpoint, '/') && !str_contains($endpoint, "\0") && \strlen($endpoint) <= 103
            ? $endpoint : null;
    }

    /** @phpstan-assert-if-true =string $value */
    private static function uuid(mixed $value): bool
    {
        return \is_string($value) && 1 === preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $value);
    }

    /** @phpstan-assert-if-true string $value */
    private static function token(#[\SensitiveParameter] mixed $value): bool
    {
        return \is_string($value) && 1 === preg_match('/\A[0-9a-f]{64}\z/', $value);
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @return array<array-key, mixed>|null
     */
    private static function request(string $endpoint, #[\SensitiveParameter] array $payload): ?array
    {
        try {
            // Raw UTF-8 keeps an astral character at 4 bytes instead of a 12-byte escape pair.
            $frame = json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE)."\n";
            if (\strlen($frame) > self::MAX_FRAME_BYTES) {
                return null;
            }

            $cancellation = new TimeoutCancellation(0.25);
            // The default Amp connector backs off without observing cancellation.
            // One connection attempt keeps the launch reporter's deadline bounded.
            $socket = (new DnsSocketConnector())->connect('unix://'.$endpoint, cancellation: $cancellation);
            // Close on the same absolute deadline to bound uncancellable socket writes.
            $subscription = $cancellation->subscribe(static fn () => $socket->close());
            try {
                $socket->write($frame);
                $reply = '';
                while (\strlen($reply) < self::MAX_FRAME_BYTES) {
                    $chunk = $socket->read($cancellation, self::MAX_FRAME_BYTES - \strlen($reply));
                    if (null === $chunk) {
                        return null;
                    }
                    $reply .= $chunk;
                    $end = strpos($reply, "\n");
                    if (false !== $end) {
                        $decoded = json_decode(substr($reply, 0, $end), flags: \JSON_THROW_ON_ERROR);

                        return $decoded instanceof \stdClass ? get_object_vars($decoded) : null;
                    }
                }
            } finally {
                $cancellation->unsubscribe($subscription);
                $socket->close();
            }
        } catch (CancelledException|StreamException|\JsonException $exception) {
            // Propagate the actual failure to the reporting boundary for local degradation logging.
            return ['ok' => false, 'error' => $exception->getMessage(), 'retryable' => true];
        }

        return null;
    }
}

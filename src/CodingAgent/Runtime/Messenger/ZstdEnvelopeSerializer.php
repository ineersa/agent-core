<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Messenger;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Exception\RuntimeException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * llm transport serializer: native PHP envelopes, stored as one Zstd level 3 frame when that is smaller.
 *
 * ExecuteLlmStep and ExecuteCompactionStep carry the complete prepared history, so their native
 * bodies are large and highly repetitive. The inner serializer still owns the envelope, its stamps
 * and retries; this class only changes the stored bytes, marked by the Content-Encoding header.
 * Small or unprofitable bodies, and every body written without the optional zstd extension, stay
 * native, so a delivery without the header is always a plain native envelope.
 *
 * A compressed delivery read without zstd fails closed: decode() throws outside the decoding
 * failure contract, so the transport neither acknowledges nor rejects the claim. The consumer
 * stops with this error and the broker redelivers the durable message after its reservation
 * expires, for a runtime that provides zstd. Corrupt frames are decoding failures carrying the
 * original compressed envelope and the actual codec error.
 */
final readonly class ZstdEnvelopeSerializer implements SerializerInterface
{
    public const string ENCODING_HEADER = 'Content-Encoding';
    private const string ZSTD = 'zstd';
    private const int LEVEL = 3;
    /** Smaller bodies fit a few SQLite pages; compressing them saves little. */
    private const int MIN_COMPRESSED_BYTES = 16_384;
    private const string FRAME_MAGIC = "\x28\xB5\x2F\xFD";

    public function __construct(
        #[Autowire(service: 'messenger.transport.native_php_serializer')]
        private SerializerInterface $inner,
        #[Autowire(param: 'hatfield.sqlite_queue.max_payload')]
        private int $maxPayload,
    ) {
    }

    public function encode(Envelope $envelope): array
    {
        $encoded = $this->inner->encode($envelope);
        $length = \strlen($encoded['body']);
        // A body above the budget stays native so the broker refuses it as before.
        if ($length < self::MIN_COMPRESSED_BYTES || $length > $this->maxPayload || !\extension_loaded('zstd')) {
            return $encoded;
        }

        error_clear_last();
        $compressed = @zstd_compress($encoded['body'], self::LEVEL);
        if (!\is_string($compressed)) {
            throw new RuntimeException('Could not zstd-compress the llm envelope: '.(error_get_last()['message'] ?? 'unknown error'));
        }
        if (\strlen($compressed) >= $length) {
            return $encoded;
        }

        $encoded['body'] = $compressed;
        $encoded['headers'] = [self::ENCODING_HEADER => self::ZSTD] + ($encoded['headers'] ?? []);

        return $encoded;
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        $encoding = $encodedEnvelope['headers'][self::ENCODING_HEADER] ?? null;
        if (null === $encoding) {
            return $this->inner->decode($encodedEnvelope);
        }
        if (self::ZSTD !== $encoding) {
            return MessageDecodingFailedException::wrap($encodedEnvelope, \sprintf('Unsupported llm envelope encoding "%s".', $encoding));
        }
        if (!\extension_loaded('zstd')) {
            throw new RuntimeException('The llm envelope is zstd-compressed, but the zstd PHP extension is not loaded. The delivery stays queued; resume the session with a PHP runtime that provides zstd.');
        }

        $size = self::frameContentSize($encodedEnvelope['body']);
        if (null === $size) {
            return MessageDecodingFailedException::wrap($encodedEnvelope, 'The zstd llm envelope does not declare its decompressed size.');
        }
        // The extension allocates the declared size and refuses larger output, which bounds decompression.
        if ($size > $this->maxPayload) {
            return MessageDecodingFailedException::wrap($encodedEnvelope, \sprintf('The zstd llm envelope declares %d decompressed bytes, above the %d-byte payload budget.', $size, $this->maxPayload));
        }

        error_clear_last();
        $body = @zstd_uncompress($encodedEnvelope['body']);
        if (!\is_string($body) || \strlen($body) !== $size) {
            $error = error_get_last()['message'] ?? \sprintf('expected %d bytes, got %d.', $size, \is_string($body) ? \strlen($body) : 0);

            return MessageDecodingFailedException::wrap($encodedEnvelope, 'Could not zstd-decompress the llm envelope: '.$error);
        }

        $plain = $encodedEnvelope;
        $plain['body'] = $body;
        unset($plain['headers'][self::ENCODING_HEADER]);

        return $this->inner->decode($plain);
    }

    /**
     * Reads Frame_Content_Size from a Zstandard frame header (RFC 8878, section 3.1.1.1).
     */
    private static function frameContentSize(string $frame): ?int
    {
        if (!str_starts_with($frame, self::FRAME_MAGIC) || !isset($frame[4])) {
            return null;
        }

        $descriptor = \ord($frame[4]);
        $singleSegment = 0 !== ($descriptor & 0x20);
        $fieldSize = [$singleSegment ? 1 : 0, 2, 4, 8][$descriptor >> 6];
        if (0 === $fieldSize) {
            return null;
        }
        // Window_Descriptor is absent in single-segment frames; Dictionary_ID takes 0, 1, 2 or 4 bytes.
        $offset = 5 + ($singleSegment ? 0 : 1) + [0, 1, 2, 4][$descriptor & 0x03];
        $field = substr($frame, $offset, $fieldSize);
        if (\strlen($field) !== $fieldSize) {
            return null;
        }

        $size = match ($fieldSize) {
            1 => \ord($field),
            2 => unpack('v', $field)[1] + 256,
            4 => unpack('V', $field)[1],
            default => unpack('P', $field)[1],
        };

        return $size >= 0 ? $size : null;
    }
}

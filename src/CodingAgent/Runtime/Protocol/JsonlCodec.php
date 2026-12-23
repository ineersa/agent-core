<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Protocol;

/**
 * Encodes/decodes runtime commands and events to/from JSONL format.
 *
 * JSONL = one JSON object per line. Used for both stdin commands and stdout events
 * in the headless process transport.
 */
final class JsonlCodec
{
    /**
     * Encodes a RuntimeCommand to a JSONL line.
     */
    public static function encodeCommand(RuntimeCommand $command): string
    {
        return self::encodeLine($command->toArray());
    }

    /**
     * Decodes a JSONL line into a RuntimeCommand.
     */
    public static function decodeCommand(string $line): RuntimeCommand
    {
        return RuntimeCommand::fromArray(self::decodeLine($line));
    }

    /**
     * Encodes a RuntimeEvent to a JSONL line.
     */
    public static function encodeEvent(RuntimeEvent $event): string
    {
        $wire = $event->toArray();
        // An empty structured map must stay a JSON object on the wire.
        if ([] === ($wire['payload']['structuredContent'] ?? null)) {
            $wire['payload']['structuredContent'] = new \stdClass();
        }

        return self::encodeLine($wire);
    }

    /**
     * Decodes a JSONL line into a RuntimeEvent.
     */
    public static function decodeEvent(string $line): RuntimeEvent
    {
        return RuntimeEvent::fromArray(self::decodeLine($line));
    }

    /**
     * Write a complete JSONL line, retrying short positive writes.
     *
     * After false, error_get_last() holds PHP's reason, or null when PHP gave none.
     *
     * @param resource $stream
     */
    public static function write($stream, string $line): bool
    {
        $offset = 0;
        $length = \strlen($line);

        while ($offset < $length) {
            error_clear_last();
            $written = @fwrite($stream, substr($line, $offset));
            if (false === $written || 0 === $written) {
                return false;
            }

            $offset += $written;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function encodeLine(array $data): string
    {
        return json_encode($data, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeLine(string $line): array
    {
        $trimmed = trim($line);

        if ('' === $trimmed) {
            throw new \RuntimeException('Empty line in JSONL stream');
        }

        /** @var array<string, mixed> $data */
        $data = json_decode($trimmed, true, 512, \JSON_THROW_ON_ERROR);

        if (!\is_array($data)) {
            throw new \RuntimeException(\sprintf('Expected JSON object, got %s', get_debug_type($data)));
        }

        return $data;
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Replay;

use Ineersa\AgentCore\Application\Replay\DTO\LlmInputDigestDTO;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;

/**
 * Typed digest of a prepared LLM input: version, operation identity, tools
 * reference and the ordered messages. Values are hashed as they stream, so no
 * serialized copy of the history is retained.
 *
 * The encoding tags every value with its type: `1.0` and `1`, `-0.0` and `0.0`,
 * and key order all change the digest. Values that the canonical JSON archive
 * cannot reproduce make the input ineligible instead of producing a digest.
 */
final readonly class LlmInputDigestCodec
{
    public const int VERSION = 1;

    /**
     * @param (\Closure(int): void)|null $afterMessage receives the bytes hashed so far after each message
     */
    public function digest(ExecuteLlmStep $step, ?\Closure $afterMessage = null): LlmInputDigestDTO
    {
        $context = hash_init('sha256');
        $bytes = 0;
        $this->scalar($context, $bytes, 's', 'hatfield.llm_input');
        $this->scalar($context, $bytes, 'i', (string) self::VERSION);
        foreach ([$step->runId(), $step->stepId(), $step->idempotencyKey(), $step->toolsRef] as $text) {
            $this->scalar($context, $bytes, 's', $text);
        }
        foreach ([$step->turnNo(), $step->attempt(), \count($step->messages)] as $number) {
            $this->scalar($context, $bytes, 'i', (string) $number);
        }
        foreach ($step->messages as $message) {
            $ineligibility = $this->message($context, $bytes, $message);
            if (null !== $ineligibility) {
                return new LlmInputDigestDTO(self::VERSION, null, $bytes, $ineligibility);
            }
            if (null !== $afterMessage) {
                $afterMessage($bytes);
            }
        }

        return new LlmInputDigestDTO(self::VERSION, hash_final($context), $bytes);
    }

    private function message(\HashContext $context, int &$bytes, AgentMessage $message): ?LlmInputIneligibilityEnum
    {
        $timestamp = $message->timestamp;
        if (null !== $timestamp && '000000' !== $timestamp->format('u')) {
            return LlmInputIneligibilityEnum::SubsecondTimestamp;
        }
        // Canonical decoding keeps array content parts only, renumbered as a list.
        if (!array_is_list($message->content) || [] !== array_filter($message->content, static fn (mixed $part): bool => !\is_array($part))) {
            return LlmInputIneligibilityEnum::UnsupportedValue;
        }
        $this->scalar($context, $bytes, 'M', (string) \count(get_object_vars($message)));
        foreach (get_object_vars($message) as $property => $value) {
            $this->scalar($context, $bytes, 'k', $property);
            $ineligibility = $value instanceof \DateTimeImmutable
                ? $this->scalar($context, $bytes, 't', $value->format('Y-m-d\TH:i:s.uP'))
                : $this->value($context, $bytes, $value);
            if (null !== $ineligibility) {
                return $ineligibility;
            }
        }

        return null;
    }

    private function value(\HashContext $context, int &$bytes, mixed $value): ?LlmInputIneligibilityEnum
    {
        return match (true) {
            null === $value => $this->scalar($context, $bytes, 'N', ''),
            \is_bool($value) => $this->scalar($context, $bytes, 'b', $value ? '1' : '0'),
            \is_int($value) => $this->scalar($context, $bytes, 'i', (string) $value),
            // Exact IEEE 754 bits keep the sign of zero and every fraction.
            \is_float($value) => $this->scalar($context, $bytes, 'd', pack('E', $value)),
            \is_string($value) => $this->scalar($context, $bytes, 's', $value),
            \is_array($value) => $this->list($context, $bytes, $value),
            \is_object($value) => LlmInputIneligibilityEnum::NonArrayObject,
            default => LlmInputIneligibilityEnum::UnsupportedValue,
        };
    }

    /** @param array<array-key, mixed> $value */
    private function list(\HashContext $context, int &$bytes, array $value): ?LlmInputIneligibilityEnum
    {
        $this->scalar($context, $bytes, 'a', (string) \count($value));
        foreach ($value as $key => $item) {
            \is_int($key) ? $this->scalar($context, $bytes, 'i', (string) $key) : $this->scalar($context, $bytes, 's', $key);
            $ineligibility = $this->value($context, $bytes, $item);
            if (null !== $ineligibility) {
                return $ineligibility;
            }
        }

        return null;
    }

    /** Type tag, length and value, hashed without concatenating large strings. */
    private function scalar(\HashContext $context, int &$bytes, string $tag, string $value): null
    {
        $prefix = $tag.\strlen($value).':';
        hash_update($context, $prefix);
        hash_update($context, $value);
        $bytes += \strlen($prefix) + \strlen($value);

        return null;
    }
}

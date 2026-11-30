<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Infrastructure\Serialization;

use Ineersa\AgentCore\Application\Tool\ToolResponseRegistry;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final readonly class AgentMessageStorageNormalizer implements NormalizerInterface, DenormalizerInterface
{
    public function __construct(private ToolResponseRegistry $registry, private ToolResponseNormalizer $responses)
    {
    }

    public function getSupportedTypes(?string $format): array
    {
        return [AgentMessage::class => true];
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof AgentMessage;
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return AgentMessage::class === $type;
    }

    /** @return array<string, mixed> */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        if (!$data instanceof AgentMessage) {
            throw new \InvalidArgumentException('Expected an agent message.');
        }
        $payload = $data->toArray();
        if ('tool' === $data->role) {
            $response = $data->toolResponse ?? throw new \UnexpectedValueException('Tool message is missing its response.');
            $payload[ToolResponseNormalizer::TYPE_FIELD] = $this->registry->responseType($response);
            $payload['tool_response'] = $this->responses->normalize($response);
        }

        return $payload;
    }

    /**
     * @template T of object
     *
     * @param class-string<T>|string $type
     *
     * @return ($type is class-string<T> ? T : mixed)
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        $data = ToolResponseJsonDocument::schemaArrays($data);
        if (!\is_array($data)) {
            throw new \UnexpectedValueException('Agent message must be a map.');
        }
        if ('tool' !== ($data['role'] ?? null)) {
            $message = AgentMessage::fromPayload($data);
        } else {
            $tag = $data[ToolResponseNormalizer::TYPE_FIELD] ?? null;
            if (!\is_string($tag)) {
                throw new \UnexpectedValueException('Tool message is missing its registered response type.');
            }
            $response = $this->responses->denormalize($data['tool_response'] ?? null, $this->registry->responseClass($tag));
            $message = new AgentMessage('tool', [],
                timestamp: isset($data['timestamp']) ? new \DateTimeImmutable($data['timestamp']) : null,
                name: $data['name'] ?? null,
                toolCallId: $data['tool_call_id'] ?? null,
                toolName: $data['tool_name'] ?? null,
                metadata: $data['metadata'] ?? [],
                toolResponse: $response,
            );
        }
        if (!$message instanceof $type) {
            throw new \UnexpectedValueException('Malformed agent message for '.$type.'.');
        }

        return $message;
    }
}

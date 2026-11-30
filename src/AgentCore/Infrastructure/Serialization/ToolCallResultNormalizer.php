<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Infrastructure\Serialization;

use Ineersa\AgentCore\Application\Tool\ToolResponseRegistry;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Run\PendingHumanInputRequestDTO;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class ToolCallResultNormalizer implements NormalizerInterface, DenormalizerInterface, NormalizerAwareInterface, DenormalizerAwareInterface
{
    use DenormalizerAwareTrait;
    use NormalizerAwareTrait;

    public function __construct(private readonly ToolResponseRegistry $registry, private readonly ToolResponseNormalizer $responses)
    {
    }

    public function getSupportedTypes(?string $format): array
    {
        return [ToolCallResult::class => true];
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof ToolCallResult;
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return ToolCallResult::class === $type;
    }

    /** @return array<string, mixed> */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        if (!$data instanceof ToolCallResult) {
            throw new \InvalidArgumentException('Expected a tool call result envelope.');
        }
        $response = $data->result;

        return [
            'run_id' => $data->runId(), 'turn_no' => $data->turnNo(), 'step_id' => $data->stepId(),
            'attempt' => $data->attempt(), 'idempotency_key' => $data->idempotencyKey(),
            'tool_call_id' => $data->toolCallId, 'order_index' => $data->orderIndex,
            'tool_name' => $data->toolName, 'arguments' => $data->arguments, 'mode' => $data->mode,
            'tool_idempotency_key' => $data->toolIdempotencyKey, 'standalone' => $data->standalone,
            'result' => null === $response ? null : $this->responses->normalize($response),
            ...null === $response ? [] : [ToolResponseNormalizer::TYPE_FIELD => $this->registry->responseType($response)],
            'is_error' => null !== $response && $this->registry->isError($response),
            'error' => $data->error,
            'pending_human_input' => null === $data->pendingHumanInput ? null : $this->normalizer->normalize($data->pendingHumanInput, $format, $context),
        ];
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
            throw new \UnexpectedValueException('Tool call result envelope must be a map.');
        }
        ToolResponseSchemaValidator::requireFields($data, [
            'run_id' => 'string', 'turn_no' => 'int', 'step_id' => 'string',
            'attempt' => 'int', 'idempotency_key' => 'string', 'tool_call_id' => 'string', 'order_index' => 'int',
            'tool_name' => 'string', 'arguments' => 'array', 'mode' => '?string', 'tool_idempotency_key' => '?string',
            'standalone' => 'bool', 'result' => null, 'is_error' => 'bool', 'error' => '?array', 'pending_human_input' => '?array',
        ], 'Tool call result');
        $response = $data['result'] ?? null;
        $tag = $data[ToolResponseNormalizer::TYPE_FIELD] ?? null;
        if (null !== $response || null !== $tag) {
            if (!\is_string($tag) || null === $response) {
                throw new \UnexpectedValueException('Tool call result must contain a response and registered response type together.');
            }
            $response = $this->responses->denormalize($response, $this->registry->responseClass($tag));
        }
        $pending = $data['pending_human_input'] ?? null;

        $result = (new ToolCallResult(
            $data['run_id'], $data['turn_no'], $data['step_id'], $data['attempt'], $data['idempotency_key'],
            $data['tool_call_id'], $data['order_index'], $response, null !== $response && $this->registry->isError($response),
            $data['error'] ?? null,
            null === $pending ? null : $this->denormalizer->denormalize($pending, PendingHumanInputRequestDTO::class, $format, $context),
            $data['tool_name'], $data['arguments'], $data['mode'], $data['tool_idempotency_key'], $data['standalone'],
        ))->finalized();
        if (!$result instanceof $type) {
            throw new \UnexpectedValueException('Unsupported tool call result type: '.$type.'.');
        }

        return $result;
    }
}

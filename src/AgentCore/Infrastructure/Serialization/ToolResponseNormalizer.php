<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Infrastructure\Serialization;

use Ineersa\AgentCore\Application\Tool\ToolResponseRegistry;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Domain\Tool\ToolResultText;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/** Normalizes only admitted responses; the enclosing record owns the discriminator. */
final class ToolResponseNormalizer implements NormalizerInterface, DenormalizerInterface
{
    public const string TYPE_FIELD = '_response_type';

    public function __construct(private readonly ToolResponseRegistry $registry)
    {
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $this->registry->supports($data);
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return \in_array($type, $this->registry->classes(), true);
    }

    public function getSupportedTypes(?string $format): array
    {
        return array_fill_keys($this->registry->classes(), true);
    }

    /** @return array<string, mixed> */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        if ($data instanceof ToolResult) {
            $response = [
                'toolCallId' => $data->toolCallId,
                'toolName' => $data->toolName,
                'content' => $data->content,
                'details' => $data->details,
                'isError' => $data->isError,
            ];
            if ($data->carriesStructuredContent()) {
                $response['structuredContent'] = $data->structuredContent;
            }
        } elseif ($data instanceof \JsonSerializable) {
            $response = $this->registry->adapterFor($data)->normalize($data);
        } else {
            throw new \InvalidArgumentException('Unsupported tool response: '.get_debug_type($data).'.');
        }

        $this->validate($response, !$data instanceof ToolResult);

        return $response;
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
        if ($data instanceof \stdClass) {
            $data = get_object_vars($data);
        }
        if (!\is_array($data)) {
            throw new \UnexpectedValueException('Tool response data must be a map.');
        }
        $this->validate($data, true);
        if (ToolResult::class !== $type) {
            $adapter = $this->registry->adapterForClass($type);

            $result = $adapter->denormalize($data);
            if (!$result instanceof $type) {
                throw new \UnexpectedValueException('Tool response adapter returned an unexpected type for '.$type.'.');
            }

            return $result;
        }

        $data = self::nativeArrays($data);
        $this->validate($data, false);
        ToolResponseSchemaValidator::requireFields($data, [
            'toolCallId' => 'string', 'toolName' => 'string', 'content' => 'array', 'details' => null, 'isError' => 'bool',
        ], 'Native tool response');
        $structured = $data['structuredContent'] ?? null;

        $result = new ToolResult(
            toolCallId: $data['toolCallId'],
            toolName: $data['toolName'],
            content: $data['content'],
            details: $data['details'] ?? null,
            isError: $data['isError'],
            structuredContent: $structured,
            explicitNullStructuredContent: null === $structured && \array_key_exists('structuredContent', $data),
        );

        return $result;
    }

    /** @param array<array-key, mixed> $data */
    private function validate(array $data, bool $allowObjects): void
    {
        if (null !== $failure = ToolResultText::failureMessage($data, allowObjects: $allowObjects, maxDepth: $allowObjects ? 512 : ToolResultText::MAX_DATA_DEPTH)) {
            throw new \UnexpectedValueException($failure);
        }
    }

    private static function nativeArrays(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }

        return \is_array($value) ? array_map(self::nativeArrays(...), $value) : $value;
    }
}

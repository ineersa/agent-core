<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session;

use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Infrastructure\Serialization\ToolResponseNormalizer;
use Ineersa\AgentCore\Infrastructure\Serialization\ToolResponseSchemaValidator;
use Ineersa\AgentCore\Schema\SchemaVersion;
use Ineersa\CodingAgent\Mcp\Tool\McpToolResponseAdapter;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/** Converts only schema-defined response slots; arbitrary event data remains a JSON tree. */
final readonly class LegacySessionRecordMigrator
{
    public function __construct(private NormalizerInterface&DenormalizerInterface $serializer, private McpToolResponseAdapter $mcp)
    {
    }

    public function migrate(\stdClass $record): \stdClass
    {
        ToolResponseSchemaValidator::requireFields(get_object_vars($record), [
            'run_id' => 'string', 'seq' => 'int', 'turn_no' => 'int', 'type' => 'string', 'payload' => null,
        ], 'Legacy event');
        $payload = $record->payload;
        if (!$payload instanceof \stdClass && [] !== $payload) {
            throw new \UnexpectedValueException('Event payload must be an object.');
        }

        if ([] === $payload) {
            $payload = new \stdClass();
        }

        switch ($record->type) {
            case RunEventTypeEnum::ToolExecutionEnd->value:
            case RunEventTypeEnum::ToolCallAcknowledged->value:
                ToolResponseSchemaValidator::requireFields(get_object_vars($payload), ['tool_result' => \stdClass::class], 'Legacy tool event');
                $payload->tool_result = $this->result($this->map($payload->tool_result));
                break;
            case RunEventTypeEnum::RunStarted->value:
                if (isset($payload->payload->messages)) {
                    $payload->payload->messages = array_map($this->message(...), $payload->payload->messages);
                }
                break;
            case RunEventTypeEnum::ContextRefreshed->value:
            case RunEventTypeEnum::ContextCompacted->value:
                if (isset($payload->messages)) {
                    $payload->messages = array_map($this->message(...), $payload->messages);
                }
                break;
            case RunEventTypeEnum::AgentCommandApplied->value:
                if (isset($payload->message)) {
                    $payload->message = $this->message($payload->message);
                }
                break;
        }

        $record->schema_version = SchemaVersion::V2;

        return $record;
    }

    /** @param array<string, mixed> $envelope
     * @return array<string, mixed>
     */
    private function result(array $envelope): array
    {
        ToolResponseSchemaValidator::requireFields($envelope, [
            'run_id' => 'string', 'turn_no' => 'int', 'step_id' => 'string', 'attempt' => 'int',
            'idempotency_key' => 'string', 'tool_call_id' => 'string', 'order_index' => 'int',
            'result' => \stdClass::class, 'is_error' => 'bool',
        ], 'Legacy tool result envelope');
        if (isset($envelope[ToolResponseNormalizer::TYPE_FIELD])) {
            ToolResponseSchemaValidator::requireFields($envelope, [
                'tool_name' => 'string', 'arguments' => null, 'mode' => '?string', 'tool_idempotency_key' => '?string', 'standalone' => 'bool',
            ], 'Typed tool result envelope');
            $this->serializer->denormalize($envelope, ToolCallResult::class);

            return $envelope;
        }

        $legacy = $this->map($envelope['result']);
        ToolResponseSchemaValidator::requireFields($legacy, ['tool_name' => 'string'], 'Legacy tool result');
        $response = $this->response($legacy, $legacy['details'] ?? null, $envelope['tool_call_id'], $legacy['tool_name'], $envelope['is_error']);
        $message = new ToolCallResult(
            $envelope['run_id'], $envelope['turn_no'], $envelope['step_id'], $envelope['attempt'], $envelope['idempotency_key'],
            $envelope['tool_call_id'], $envelope['order_index'], $response, $envelope['is_error'],
            isset($envelope['error']) ? $this->nativeArrays($envelope['error']) : null,
            toolName: $legacy['tool_name'], arguments: $this->nativeArrays($legacy['arguments'] ?? []), mode: $legacy['mode'] ?? null,
            toolIdempotencyKey: $legacy['tool_idempotency_key'] ?? null, standalone: $legacy['standalone'] ?? false,
        );

        return $this->serializer->normalize($message) + $envelope;
    }

    private function message(mixed $legacy): mixed
    {
        if (!$legacy instanceof \stdClass || 'tool' !== ($legacy->role ?? null)) {
            return $legacy;
        }
        $data = get_object_vars($legacy);
        if (isset($data[ToolResponseNormalizer::TYPE_FIELD])) {
            $this->serializer->denormalize($data, AgentMessage::class);

            return $legacy;
        }
        $details = $data['details'] ?? null;
        ToolResponseSchemaValidator::requireFields($data, ['tool_call_id' => 'string', 'tool_name' => 'string'], 'Legacy tool message');
        $envelope = $details instanceof \stdClass && isset($details->tool_name, $details->content);
        $response = $this->response($data, $envelope ? ($details->details ?? null) : $details, $data['tool_call_id'], $data['tool_name'], $data['is_error'] ?? false);
        $metadata = $this->nativeArrays($data['metadata'] ?? []);
        if ($envelope && isset($details->arguments)) {
            $metadata['arguments'] = $this->nativeArrays($details->arguments);
        }
        $message = new AgentMessage('tool', [],
            timestamp: isset($data['timestamp']) ? new \DateTimeImmutable($data['timestamp']) : null,
            name: $data['name'] ?? null, toolCallId: $data['tool_call_id'], toolName: $data['tool_name'], metadata: $metadata, toolResponse: $response,
        );
        unset($data['content'], $data['details'], $data['structuredContent'], $data['is_error']);

        return $this->serializer->normalize($message) + $data;
    }

    /** @param array<string, mixed> $data */
    private function response(array $data, mixed $details, string $callId, string $name, bool $isError): ToolResult|\JsonSerializable
    {
        ToolResponseSchemaValidator::requireFields($data, ['content' => 'array'], 'Legacy tool response');
        $content = $data['content'];
        if ($details instanceof \stdClass && true === ($details->serialized_tool_response ?? false)) {
            $block = $this->map($content[0] ?? null);
            ToolResponseSchemaValidator::requireFields($block, ['text' => 'string'], 'Legacy marked MCP response');
            $value = (new JsonEncoder())->decode($block['text'], 'json', ['json_decode_associative' => false]);

            return $this->mcp->denormalize($this->map($value));
        }

        $content = $this->nativeArrays($content);
        $details = $this->nativeArrays($details);
        $structured = $this->nativeArrays($data['structuredContent'] ?? null);
        $hasStructured = \array_key_exists('structuredContent', $data);
        if (\is_array($details) && \array_key_exists('raw_result', $details)) {
            $raw = $details['raw_result'];
            unset($details['raw_result']);
            $refs = \is_array($raw) && \is_array($raw['attachment_refs'] ?? null) ? $raw['attachment_refs'] : [];
            foreach ($refs as $ref) {
                if (!\is_array($ref) || !\is_string($ref['type'] ?? null) || !\is_string($ref['path'] ?? null) || '' === $ref['path']) {
                    continue;
                }
                $part = array_intersect_key($ref, array_flip(['type', 'path', 'media_type', 'bytes', 'width', 'height']));
                if (!\in_array($part, $content, true)) {
                    $content[] = $part;
                }
            }
            // Only replace the exact V1 display of an unchanged success. Capped,
            // failed and augmented text is the historical response, not the stash.
            if (!$hasStructured && [] === $refs && !$isError
                && !isset($details['output_cap']) && true !== ($details['cancelled'] ?? false) && true !== ($details['stale_due_to_cancel'] ?? false)
                && !isset($details['model_notifications']) && $this->matchesLegacyText($raw, $content)) {
                $structured = $raw;
                $hasStructured = true;
                $content = [];
            }
        }

        return new ToolResult($callId, $name, $content, $details, $isError, $structured, $hasStructured && null === $structured);
    }

    /** @param array<int, array<string, mixed>> $content */
    private function matchesLegacyText(mixed $raw, array $content): bool
    {
        $text = match (true) {
            null === $raw => '',
            \is_scalar($raw) => (string) $raw,
            default => json_encode($raw, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR),
        };

        return [['type' => 'text', 'text' => $text]] === $content || (null === $raw && [] === $content);
    }

    /** @return array<string, mixed> */
    private function map(mixed $data): array
    {
        if (!$data instanceof \stdClass) {
            throw new \UnexpectedValueException('Expected a stored JSON object.');
        }

        return get_object_vars($data);
    }

    private function nativeArrays(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }

        return \is_array($value) ? array_map($this->nativeArrays(...), $value) : $value;
    }
}

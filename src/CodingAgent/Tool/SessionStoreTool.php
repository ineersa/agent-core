<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Domain\Tool\ToolResultText;
use Ineersa\CodingAgent\Repository\RunRelationshipReaderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Encoder\JsonDecode;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class SessionStoreTool implements HatfieldToolProviderInterface
{
    private const int VALUE_LIMIT = 262144;
    private const int SESSION_LIMIT = 1048576;
    private const array ACTIONS = ['save', 'load', 'list', 'delete', 'clear'];
    private const array JSON_OPTIONS = [JsonEncode::OPTIONS => \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_LINE_TERMINATORS | \JSON_PRESERVE_ZERO_FRACTION];

    public function __construct(
        private HatfieldSessionStore $sessions,
        private RunRelationshipReaderInterface $relationships,
        private StackToolExecutionContextAccessor $contexts,
        private ToolRuntime $runtime,
        private ValidatorInterface $validator,
        private Filesystem $filesystem,
        private JsonEncoder $json = new JsonEncoder(),
    ) {
    }

    /** @param array<string, mixed> $arguments */
    public function __invoke(array $arguments): mixed
    {
        return $this->runtime->run(function () use ($arguments): mixed {
            $action = $arguments['action'] ?? null;
            $usesKey = \in_array($action, ['save', 'load', 'delete'], true);
            $fields = ['action' => new Assert\Required([new Assert\Choice(choices: self::ACTIONS), new Assert\NotNull()])];
            if ($usesKey) {
                $fields['key'] = new Assert\Required([new Assert\Type('string'), new Assert\NotBlank(), new Assert\Length(min: 1, charset: 'UTF-8')]);
            }
            if ('save' === $action) {
                if (!\array_key_exists('value', $arguments)) {
                    throw new ToolCallException('session_store save requires value (which may be null).', retryable: false);
                }
                $fields['value'] = new Assert\Required();
            }
            $violations = $this->validator->validate($arguments, new Assert\Collection(fields: $fields));
            if (0 !== \count($violations)) {
                $exception = new ValidationFailedException($arguments, $violations);
                throw new ToolCallException($exception->getMessage(), retryable: false, previous: $exception);
            }
            $key = $usesKey && \is_string($arguments['key']) ? $arguments['key'] : '';
            $serialized = 'save' === $action ? $this->encodeValue($arguments['value']) : '';

            $runId = $this->contexts->requireCurrent()->runId();
            $owner = $this->relationships->readParentRunId($runId) ?? $runId;

            return $this->sessions->withStorage($owner, function () use ($action, $key, $serialized, $owner): mixed {
                $this->runtime->checkpoint();
                $directory = $this->sessions->resolveSessionsBasePath().'/'.$owner;
                $path = $directory.'/working-values.json';
                for ($candidate = $path; \dirname($candidate) !== $candidate; $candidate = \dirname($candidate)) {
                    if (is_link($candidate)) {
                        throw new ToolCallException('Session working values cannot use symbolic links.', retryable: false);
                    }
                }
                if ('clear' === $action) {
                    $this->filesystem->remove($path);

                    return ['cleared' => true];
                }
                /** @var array<array-key, string> $entries */
                $entries = [];
                if ($this->filesystem->exists($path)) {
                    /** @var list<array{string, string}> $rows */
                    $rows = $this->json->decode($this->filesystem->readFile($path), JsonEncoder::FORMAT, [JsonDecode::ASSOCIATIVE => true]);
                    foreach ($rows as [$entryKey, $entryValue]) {
                        $entries[$entryKey] = $entryValue;
                    }
                }
                if ('load' === $action) {
                    if (!isset($entries[$key])) {
                        throw new ToolCallException('session_store key not found.', retryable: false);
                    }

                    $context = $this->contexts->requireCurrent();

                    return new ToolResult($context->toolCallId(), $context->toolName(),
                        [['type' => 'text', 'text' => $entries[$key]]],
                        structuredContent: $this->json->decode($entries[$key], JsonEncoder::FORMAT, [JsonDecode::ASSOCIATIVE => true]));
                }
                if ('delete' === $action) {
                    $deleted = isset($entries[$key]);
                    if ($deleted) {
                        unset($entries[$key]);
                        $this->write($path, $entries);
                    }

                    return ['deleted' => $deleted];
                }
                if ('save' === $action) {
                    $entries[$key] = $serialized;
                }
                $used = 0;
                $inventory = [];
                foreach ($entries as $entryKey => $value) {
                    $bytes = \strlen($value);
                    $used += \strlen((string) $entryKey) + $bytes;
                    if ('list' === $action) {
                        $inventory[] = ['key' => (string) $entryKey, 'value_bytes' => $bytes];
                    }
                }
                if ('list' === $action) {
                    return ['entries' => $inventory, 'used_bytes' => $used, 'limit_bytes' => self::SESSION_LIMIT];
                }
                if ($used > self::SESSION_LIMIT) {
                    throw new ToolCallException('session_store quota exceeded (1048576 bytes including keys).', retryable: false);
                }
                $this->write($path, $entries);

                return ['key' => $key, 'value_bytes' => \strlen($serialized), 'used_bytes' => $used];
            });
        });
    }

    public function definition(): ToolDefinitionDTO
    {
        return new ToolDefinitionDTO(
            name: 'session_store',
            description: 'Save, load, list, delete or clear small JSON working values in this conversation. Save requires key and value (null is valid); load and delete require key. Clear removes all entries. Session store is shared with subagents and persists across turns. Use files for large data.',
            handler: $this,
            // Keep the raw map: native DTO mapping cannot preserve omission
            // versus explicit null for the conditionally required JSON value.
            parametersJsonSchema: [
                'type' => 'object',
                'properties' => [
                    'action' => ['type' => 'string', 'enum' => self::ACTIONS],
                    'key' => ['type' => 'string', 'minLength' => 1],
                    'value' => ['description' => 'Any JSON value (up to 262144 serialized UTF-8 bytes); save only.'],
                ],
                'required' => ['action'],
                'additionalProperties' => false,
            ],
            runtimeDefinition: <<<'PHP'
                /**
                 * Keep small JSON working values across turns, scripts and subagents of this conversation.
                 *
                 * $action: 'save' (needs $key and $value), 'load' and 'delete' (need $key), 'list', 'clear'.
                 * A null $value counts as omitted, so null cannot be saved through this function. Values are up to
                 * 262144 serialized bytes, 1048576 per conversation. Loading a missing key throws. Use files for large data.
                 *
                 * @return mixed load: the stored value; save: array{key: string, value_bytes: int, used_bytes: int}; list: array{entries: list<array{key: string, value_bytes: int}>, used_bytes: int, limit_bytes: int}; delete: array{deleted: bool}; clear: array{cleared: true}
                 */
                function session_store(string $action, ?string $key = null, mixed $value = null)
                PHP,
            promptLine: 'session_store action=save|load|list|delete|clear — keep small JSON working values across turns and code_mode calls; use files for large data',
            // Declared so that code mode loads a stored null as null, not as text.
            outputJsonSchema: ['description' => 'The JSON value returned by action=load; any JSON value, including null.'],
        );
    }

    private function encodeValue(mixed $value): string
    {
        if (null !== $failure = ToolResultText::failureMessage($value)) {
            throw new ToolCallException('Invalid session_store JSON value: '.$failure, retryable: false);
        }
        try {
            $encoded = $this->json->encode($value, JsonEncoder::FORMAT, self::JSON_OPTIONS);
        } catch (NotEncodableValueException $exception) {
            throw new ToolCallException('Invalid session_store JSON value: '.$exception->getMessage(), retryable: false, previous: $exception);
        }
        if (\strlen($encoded) > self::VALUE_LIMIT) {
            throw new ToolCallException('session_store value exceeds 262144 serialized UTF-8 bytes.', retryable: false);
        }

        return $encoded;
    }

    /** @param array<array-key, string> $entries */
    private function write(string $path, array $entries): void
    {
        $this->filesystem->dumpFile($path, $this->json->encode(array_map(static fn (int|string $key, string $value): array => [(string) $key, $value], array_keys($entries), array_values($entries)), JsonEncoder::FORMAT, self::JSON_OPTIONS));
    }
}

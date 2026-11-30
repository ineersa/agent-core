<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session;

use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Message\ExecuteShellToolCall;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionCorrelation;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolPayloadDataDTO;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolPayloadReferenceDTO;
use Ineersa\AgentCore\Infrastructure\Serialization\ToolResponseJsonDocument;
use Ineersa\CodingAgent\Session\Exception\ToolPayloadException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Immutable, content-addressed data shared by transport and the batch index. */
final readonly class SessionToolPayloadStore implements ToolPayloadStoreInterface
{
    /** @param array{run_id: string, path: string, workspace_replies?: true}|null $runRoot */
    public function __construct(
        private ToolBatchRunStoragePathsInterface $paths,
        private SerializerInterface&NormalizerInterface&DenormalizerInterface $serializer,
        private ValidatorInterface $validator,
        private Filesystem $filesystem,
        private ?array $runRoot = null,
    ) {
    }

    public function forRun(string $runId): ToolPayloadStoreInterface
    {
        $root = $this->root($runId);
        if (null !== $this->runRoot) {
            return $this;
        }

        return new self($this->paths, $this->serializer, $this->validator, $this->filesystem, ['run_id' => $runId, 'path' => $root]);
    }

    public function forWorkspaceReplies(string $runId, string $workspace): self
    {
        $this->root($runId);

        return new self($this->paths, $this->serializer, $this->validator, $this->filesystem, ['run_id' => $runId, 'path' => $workspace.'/replies', 'workspace_replies' => true]);
    }

    public function publish(ExecuteToolCall|ExecuteShellToolCall|ToolCallResult $message): ToolPayloadReferenceDTO
    {
        $kind = match (true) {
            $message instanceof ExecuteToolCall => 'call',
            $message instanceof ExecuteShellToolCall => 'shell',
            default => 'result',
        };
        // Preserve the configured snake-case representation. Private bus fields
        // are explicit constructor inputs, not inferred getter properties.
        $data = $message instanceof ToolCallResult
            ? (new ToolExecutionEndPayloadCodec($this->serializer))->normalizeResult($message)
            : $this->serializer->normalize($message);
        $data += ['run_id' => $message->runId(), 'turn_no' => $message->turnNo(), 'step_id' => $message->stepId(), 'attempt' => $message->attempt(), 'idempotency_key' => $message->idempotencyKey()];
        $document = new ToolPayloadDataDTO($kind, $data);
        $this->validate($document);
        $json = (new JsonEncoder())->encode(['kind' => $document->kind, 'data' => $document->data], 'json', ['json_encode_options' => \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION]);
        $name = $message instanceof ExecuteToolCall ? $message->toolName : ($message instanceof ExecuteShellToolCall ? 'bash' : $message->toolName);
        $reference = new ToolPayloadReferenceDTO($kind, $message->runId(), $message->turnNo(), $message->stepId(), $message->attempt(), $message->idempotencyKey(), $message->toolCallId, $message instanceof ExecuteShellToolCall ? 0 : $message->orderIndex, $name, hash('sha256', $json), \strlen($json));
        $this->seal($reference, $json);

        return $reference;
    }

    public function publishCorrelation(DeferredToolCompletionCorrelation $correlation): ToolPayloadReferenceDTO
    {
        $data = $this->serializer->normalize($correlation);
        $document = new ToolPayloadDataDTO('correlation', $data);
        $this->validate($document);
        $json = (new JsonEncoder())->encode(['kind' => $document->kind, 'data' => $document->data], 'json', ['json_encode_options' => \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION]);
        $reference = new ToolPayloadReferenceDTO('correlation', $correlation->runId, $correlation->turnNo, $correlation->stepId, $correlation->attempt, $correlation->idempotencyKey, $correlation->toolCallId, $correlation->orderIndex, $correlation->toolName, hash('sha256', $json), \strlen($json));
        $this->seal($reference, $json);

        return $reference;
    }

    public function withStorage(string $runId, callable $write): mixed
    {
        return $this->paths->withStorage($runId, $write);
    }

    public function publishFirstResult(ToolCallResult $message, ToolPayloadReferenceDTO $invocation): ToolPayloadReferenceDTO
    {
        return $this->withStorage($message->runId(), function () use ($message, $invocation): ToolPayloadReferenceDTO {
            $this->assertIdentity($message, $invocation);
            $first = $this->findFirstResult($invocation);
            if (null !== $first) {
                return $first;
            }
            $reference = $this->publish($message);
            $this->filesystem->dumpFile($this->firstResultPath($reference), $this->serializer->serialize($reference, 'json'));

            return $reference;
        });
    }

    public function findFirstResult(ToolPayloadReferenceDTO $invocation): ?ToolPayloadReferenceDTO
    {
        $path = $this->firstResultPath($invocation);
        if (!is_file($path)) {
            return null;
        }
        if (is_link($path) || filesize($path) > 16384) {
            throw new ToolPayloadException('Invalid retained result reference.');
        }
        $reference = $this->serializer->deserialize(file_get_contents($path), ToolPayloadReferenceDTO::class, 'json');
        $this->validate($reference);
        if ('result' !== $reference->kind || $this->firstResultPath($reference) !== $path || filesize($this->path($reference)) !== $reference->bytes || hash_file('sha256', $this->path($reference)) !== $reference->sha256) {
            throw new ToolPayloadException('Retained result identity or checksum changed.');
        }

        return $reference;
    }

    public function saveAttachment(string $runId, string $toolCallId, callable $write): string
    {
        return $this->withStorage($runId, function () use ($runId, $toolCallId, $write): string {
            // Transcript references outlive disposable batch bodies, until permanent session deletion.
            $path = \dirname($this->root($runId)).'/tool-attachments/'.hash('sha256', $toolCallId).'/'.bin2hex(random_bytes(16)).'.txt';
            if (is_link(\dirname($path)) || is_link(\dirname($path, 2))) {
                throw new ToolPayloadException('Tool attachment directory cannot be a symbolic link.');
            }
            $this->filesystem->mkdir(\dirname($path), 0700);
            $handle = fopen($path, 'xb');
            try {
                $write($handle);
            } finally {
                fclose($handle);
            }

            return $path;
        });
    }

    /** @return list<array{path: string, byte_count: int}> */
    public function attachmentReferences(string $runId, string $toolCallId): array
    {
        return $this->withStorage($runId, function () use ($runId, $toolCallId): array {
            $directory = \dirname($this->root($runId)).'/tool-attachments/'.hash('sha256', $toolCallId);
            if (is_link($directory) || is_link(\dirname($directory))) {
                throw new ToolPayloadException('Tool attachment directory cannot be a symbolic link.');
            }
            $references = [];
            $paths = glob($directory.'/*.txt');
            foreach (false === $paths ? [] : $paths as $path) {
                if (is_link($path) || !is_file($path)) {
                    throw new ToolPayloadException('Invalid retained tool attachment.');
                }
                $references[] = ['path' => $path, 'byte_count' => filesize($path)];
            }

            return $references;
        });
    }

    /**
     * Read the sealed response tree in the sandbox without hydrating host DTOs.
     *
     * @return array<string, mixed>
     */
    public function readWorkspaceReply(ToolPayloadReferenceDTO $reference): array
    {
        if (!($this->runRoot['workspace_replies'] ?? false) || 'result' !== $reference->kind) {
            throw new ToolPayloadException('Expected a code-mode workspace result.');
        }
        $this->validate($reference);
        $raw = ToolResponseJsonDocument::schemaArrays((new JsonEncoder())->decode($this->readJson($reference), 'json', ['json_decode_associative' => false]));
        $data = $raw['data'] ?? null;
        if ('result' !== ($raw['kind'] ?? null) || !\is_array($data)
            || [$data['run_id'], $data['turn_no'], $data['step_id'], $data['attempt'], $data['idempotency_key'], $data['tool_call_id'], $data['order_index']]
                !== [$reference->runId, $reference->turnNo, $reference->stepId, $reference->attempt, $reference->idempotencyKey, $reference->toolCallId, $reference->orderIndex]) {
            throw new ToolPayloadException('Code-mode reply does not match its reference.');
        }
        $body = $data['result'] ?? null;
        if (!$body instanceof \stdClass && !\is_array($body)) {
            throw new ToolPayloadException('Code-mode reply has no response body.');
        }
        if ('native' !== $data['_response_type']) {
            // Host admission already limited external replies to registered DTOs.
            // The script gets the SDK's root map and unmodified nested JSON values.
            return ['ok' => true, 'result' => (array) $body];
        }

        return ToolResponseJsonDocument::schemaArrays(((array) $body)['structuredContent']);
    }

    public function read(ToolPayloadReferenceDTO $reference): ExecuteToolCall|ExecuteShellToolCall|ToolCallResult|DeferredToolCompletionCorrelation
    {
        $this->validate($reference);

        $json = $this->readJson($reference);
        $document = $this->serializer->denormalize(ToolResponseJsonDocument::schemaArrays((new JsonEncoder())->decode($json, 'json', ['json_decode_associative' => false])), ToolPayloadDataDTO::class);
        $this->validate($document);
        if ($document->kind !== $reference->kind) {
            throw new ToolPayloadException('Tool data kind does not match its reference.');
        }
        $type = match ($reference->kind) {
            'call' => ExecuteToolCall::class,
            'shell' => ExecuteShellToolCall::class,
            'result' => ToolCallResult::class,
            'correlation' => DeferredToolCompletionCorrelation::class,
            default => throw new ToolPayloadException('Unsupported tool data kind.'),
        };
        $message = $this->serializer->denormalize($document->data, $type);
        $this->validate($message);
        $this->assertIdentity($message, $reference);

        return $message instanceof ToolCallResult ? $message->finalized() : $message;
    }

    public function readCorrelation(ToolPayloadReferenceDTO $reference): DeferredToolCompletionCorrelation
    {
        $data = $this->read($reference);
        if (!$data instanceof DeferredToolCompletionCorrelation) {
            throw new ToolPayloadException('Deferred correlation reference has a different data kind.');
        }

        return $data;
    }

    public function deleteCall(string $runId, string $toolCallId): void
    {
        $this->filesystem->remove($this->directory($runId, $toolCallId));
    }

    public function deleteAllForRun(string $runId): void
    {
        $this->filesystem->remove(\dirname($this->directory($runId, 'cleanup')));
    }

    private function firstResultPath(ToolPayloadReferenceDTO $ref): string
    {
        return $this->directory($ref->runId, $ref->toolCallId).'/first-'.hash('sha256', serialize([$ref->turnNo, $ref->stepId, $ref->attempt, $ref->idempotencyKey, $ref->orderIndex])).'.json';
    }

    private function readJson(ToolPayloadReferenceDTO $reference): string
    {
        $path = $this->path($reference);
        if (!is_file($path) || is_link($path)) {
            throw new ToolPayloadException('Active tool data is missing.');
        }
        $stream = fopen($path, 'rb');
        if (false === $stream) {
            throw new ToolPayloadException('Active tool data cannot be opened.');
        }
        try {
            $stat = fstat($stream);
            if (false === $stat || $stat['size'] !== $reference->bytes) {
                throw new ToolPayloadException('Active tool data failed its integrity check.');
            }
            $json = stream_get_contents($stream);
            if (false === $json) {
                throw new ToolPayloadException('Active tool data cannot be read.');
            }
            if (\strlen($json) !== $reference->bytes || hash('sha256', $json) !== $reference->sha256) {
                throw new ToolPayloadException('Active tool data failed its integrity check.');
            }

            return $json;
        } finally {
            fclose($stream);
        }
    }

    private function assertIdentity(ExecuteToolCall|ExecuteShellToolCall|ToolCallResult|DeferredToolCompletionCorrelation $message, ToolPayloadReferenceDTO $reference): void
    {
        $expected = [$reference->runId, $reference->turnNo, $reference->stepId, $reference->attempt, $reference->idempotencyKey, $reference->toolCallId];
        if ($message instanceof DeferredToolCompletionCorrelation) {
            $actual = [$message->runId, $message->turnNo, $message->stepId, $message->attempt, $message->idempotencyKey, $message->toolCallId, $message->orderIndex, $message->toolName];
            if ($actual !== [...$expected, $reference->orderIndex, $reference->toolName]) {
                throw new ToolPayloadException('Deferred correlation data identity does not match its reference.');
            }

            return;
        }
        $actual = [$message->runId(), $message->turnNo(), $message->stepId(), $message->attempt(), $message->idempotencyKey(), $message->toolCallId];
        // Shells have no batch order. Results may omit the routing tool name.
        if (!$message instanceof ExecuteShellToolCall) {
            $actual[] = $message->orderIndex;
            $expected[] = $reference->orderIndex;
        }
        if ($message instanceof ExecuteToolCall) {
            $actual[] = $message->toolName;
            $expected[] = $reference->toolName;
        }
        if ($actual !== $expected) {
            throw new ToolPayloadException('Tool data identity does not match its reference.');
        }
    }

    private function seal(ToolPayloadReferenceDTO $reference, string $json): void
    {
        if ($this->runRoot['workspace_replies'] ?? false) {
            // The process owner holds the invocation lock for these writes.
            // Do not acquire the session lock inside it: session deletion can
            // hold that lock while retiring native processes.
            $this->sealOwned($reference, $json);

            return;
        }
        $this->withStorage($reference->runId, fn () => $this->sealOwned($reference, $json));
    }

    private function sealOwned(ToolPayloadReferenceDTO $reference, string $json): void
    {
        $this->validate($reference);
        $path = $this->path($reference);
        $this->filesystem->mkdir(\dirname($path), 0700);
        if (is_link($path)) {
            throw new ToolPayloadException('Tool data cannot be a symbolic link.');
        }
        if (is_file($path)) {
            if (filesize($path) !== $reference->bytes || hash_file('sha256', $path) !== $reference->sha256) {
                throw new ToolPayloadException('Immutable tool data has changed.');
            }

            return;
        }
        $this->filesystem->dumpFile($path, $json);
        $this->filesystem->chmod($path, 0600);
    }

    private function path(ToolPayloadReferenceDTO $reference): string
    {
        return $this->directory($reference->runId, $reference->toolCallId).'/'.$reference->sha256.'.json';
    }

    private function directory(string $runId, string $toolCallId): string
    {
        $path = $this->root($runId).'/'.hash('sha256', $toolCallId);
        if (is_link($path) || is_link(\dirname($path))) {
            throw new ToolPayloadException('Tool data directory cannot be a symbolic link.');
        }

        return $path;
    }

    private function root(string $runId): string
    {
        if ('' === $runId || '.' === $runId || '..' === $runId || str_contains($runId, '/') || str_contains($runId, '\\') || str_contains($runId, "\0")) {
            throw new ToolPayloadException('Invalid tool data run identity.');
        }
        if (null !== $this->runRoot) {
            if ($this->runRoot['run_id'] !== $runId) {
                throw new ToolPayloadException('Scoped tool data has a different run identity.');
            }

            return $this->runRoot['path'];
        }

        return \dirname($this->paths->resolveToolBatchesDirectory($runId)).'/tool-payloads';
    }

    private function validate(object $data): void
    {
        $errors = $this->validator->validate($data);
        if (0 !== \count($errors)) {
            throw new ValidationFailedException($data, $errors);
        }
    }
}

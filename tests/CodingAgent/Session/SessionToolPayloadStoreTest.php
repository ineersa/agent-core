<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session;

use Ineersa\AgentCore\Domain\Message\ExecuteShellToolCall;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionCorrelation;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolPayloadReferenceDTO;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Session\Exception\ToolPayloadException;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionToolPayloadStore;
use Ineersa\CodingAgent\Session\ToolBatchRunStoragePathsInterface;
use Ineersa\CodingAgent\Tests\Support\CountingToolBatchRunStoragePaths;
use Ineersa\CodingAgent\Tests\Support\SqlLoggingKernel;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class SessionToolPayloadStoreTest extends IsolatedKernelTestCase
{
    public function testScopeReusesPathsButRevalidatesWriteAuthority(): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('scoped bodies');
        $paths = new CountingToolBatchRunStoragePaths($container->get(ToolBatchRunStoragePathsInterface::class));
        $store = new SessionToolPayloadStore($paths, $container->get('serializer'), $container->get(ValidatorInterface::class), new Filesystem());
        $sql = $container->get('test.sql_logger');
        $sql->records = [];
        $scoped = $store->forRun($run);
        $references = [];
        for ($i = 0; $i < 12; ++$i) {
            $references[] = $scoped->publish(new ExecuteToolCall($run, 1, 'tools', 1, 'key-'.$i, 'call-'.$i, 'echo', ['text' => 'hello'], $i));
        }
        $this->assertSame(1, $paths->calls);
        $this->assertSame(12, $this->parentCounts($sql), 'Authoritative existence on every publication; path resolution reads only the child index.');
        $sql->records = [];
        foreach ($references as $i => $reference) {
            $this->assertSame('call-'.$i, $scoped->read($reference)->toolCallId);
        }
        $this->assertSame(1, $paths->calls);
        $this->assertSame(0, $this->parentCounts($sql));
        foreach ($references as $reference) {
            $scoped->deleteCall($run, $reference->toolCallId);
        }
        $this->assertSame(1, $paths->calls);
        $this->assertSame(0, $this->parentCounts($sql));
        $store->forRun($run);
        $this->assertSame(2, $paths->calls);
        $this->assertSame(0, $this->parentCounts($sql));
    }

    public function testScopeRetainsDifferentDataKindsForTheSameCallAndRejectsChangedBytes(): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('shared call data');
        $store = $container->get(SessionToolPayloadStore::class)->forRun($run);
        $call = new ExecuteToolCall($run, 1, 'tools', 1, 'key', 'same-call', 'echo', ['value' => 42], 0);
        $result = new ToolCallResult($run, 1, 'tools', 1, 'key', 'same-call', 0, new ToolResult('same-call', 'echo', [['type' => 'text', 'text' => 'done']]), toolName: 'echo');
        $correlation = new DeferredToolCompletionCorrelation('deferred', $run, 1, 'tools', 1, 'key', 'same-call', 'echo', ['value' => 42], 0, argSchema: ['type' => 'object', 'properties' => ['value' => ['type' => 'integer']]], toolsRef: 'tools-ref');
        $callRef = $store->publish($call);
        $resultRef = $store->publish($result);
        $correlationRef = $store->publishCorrelation($correlation);
        $this->assertCount(3, array_unique([$callRef->sha256, $resultRef->sha256, $correlationRef->sha256]));
        $this->assertEquals($call, $store->read($callRef));
        $this->assertSame('done', $store->read($resultRef)->result->content[0]['text']);
        $this->assertEquals($correlation, $store->readCorrelation($correlationRef));
        $root = $container->get(HatfieldSessionStore::class)->resolveSessionsBasePath().'/'.$run.'/runtime/tool-payloads/'.hash('sha256', 'same-call');
        $path = $root.'/'.$callRef->sha256.'.json';
        $this->assertSame(0600, fileperms($path) & 0777);
        $this->assertSame(0600, fileperms($root.'/'.$correlationRef->sha256.'.json') & 0777);
        $this->assertSame(0700, fileperms($root) & 0777);
        $original = file_get_contents($path);
        $this->assertIsString($original);
        file_put_contents($path, str_repeat('x', \strlen($original)));
        $this->expectException(ToolPayloadException::class);
        $this->expectExceptionMessage('integrity check');
        $store->read($callRef);
    }

    public function testIdentityChecksKeepCallResultShellAndCorrelationPoliciesSeparate(): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('identity policies');
        $store = $container->get(SessionToolPayloadStore::class);
        $call = $store->publish(new ExecuteToolCall($run, 1, 'tools', 1, 'key', 'call', 'echo', [], 0));
        $response = new ToolResult('call', 'unknown', [['type' => 'text', 'text' => 'done']]);
        $result = $store->publish(new ToolCallResult($run, 1, 'tools', 1, 'key', 'call', 0, $response));
        $correlation = $store->publishCorrelation(new DeferredToolCompletionCorrelation('deferred', $run, 1, 'tools', 1, 'key', 'call', 'echo', [], 0));
        foreach ([$call, $result, $correlation] as $reference) {
            $bad = new ToolPayloadReferenceDTO(...[...get_object_vars($reference), 'orderIndex' => 7]);
            try {
                $store->read($bad);
                $this->fail('Batch-backed data must retain its order identity.');
            } catch (ToolPayloadException $exception) {
                $this->assertStringContainsString('identity', $exception->getMessage());
            }
        }
        foreach ([$call, $correlation] as $reference) {
            $bad = new ToolPayloadReferenceDTO(...[...get_object_vars($reference), 'toolName' => 'different']);
            try {
                $store->read($bad);
                $this->fail('Invocation and correlation routing identities must match.');
            } catch (ToolPayloadException $exception) {
                $this->assertStringContainsString('identity', $exception->getMessage());
            }
        }
        $this->assertEquals($response, $store->read(new ToolPayloadReferenceDTO(...[...get_object_vars($result), 'toolName' => 'different']))->result);
        $shell = new ExecuteShellToolCall($run, 1, 'shell', 1, 'shell-call', 'printf hello', true);
        $reference = $store->publish($shell);
        $this->assertEquals($shell, $store->read(new ToolPayloadReferenceDTO(...[...get_object_vars($reference), 'orderIndex' => 7, 'toolName' => 'different'])));
    }

    public function testReadRefusesWrongLengthKindAndInvocationIdentity(): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('refusal');
        $store = $container->get(SessionToolPayloadStore::class);
        $reference = $store->publish(new ExecuteToolCall($run, 1, 'tools', 1, 'key', 'call', 'echo', [], 0));
        foreach ([['call', 1, $reference->bytes + 1, 'integrity check'], ['result', 1, $reference->bytes, 'kind'], ['call', 2, $reference->bytes, 'identity']] as [$kind, $attempt, $bytes, $reason]) {
            $bad = new ToolPayloadReferenceDTO($kind, $run, 1, 'tools', $attempt, 'key', 'call', 0, 'echo', $reference->sha256, $bytes);
            try {
                $store->read($bad);
                $this->fail('Changed reference must be rejected.');
            } catch (ToolPayloadException $exception) {
                $this->assertStringContainsString($reason, $exception->getMessage());
            }
        }
        $this->assertSame('call', $store->read($reference)->toolCallId);
    }

    #[DataProvider('normalizationProvider')]
    public function testPublicationUsesOneNormalizerRepresentationAndPropagatesFailures(string $mode, ?string $exceptionType = null, ?string $failure = null): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('normalization reuse');
        $normalizer = new class($container->get('serializer'), $mode) implements NormalizerInterface, DenormalizerInterface {
            public int $resultCalls = 0;

            public function __construct(private SerializerInterface&NormalizerInterface&DenormalizerInterface $inner, private string $mode)
            {
            }

            public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
            {
                $normalized = $this->inner->normalize($data, $format, $context);
                if ($data instanceof ToolCallResult && 1 === ++$this->resultCalls) {
                    if ('throw' === $this->mode) {
                        throw new \RuntimeException('Injected normalizer failure.');
                    }
                    if ('throw-utf8' === $this->mode) {
                        throw new \JsonException('Injected UTF-8 failure.', \JSON_ERROR_UTF8);
                    }
                    if ('non-array' === $this->mode) {
                        return 'unexpected representation';
                    }
                    if ('utf8' === $this->mode) {
                        $normalized['result']['content'][0]['text'] = "\xff";
                    }
                }

                return $normalized;
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return \is_object($data);
            }

            public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
            {
                return $this->inner->denormalize($data, $type, $format, $context);
            }

            public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
            {
                return true;
            }

            public function getSupportedTypes(?string $format): array
            {
                return ['*' => false];
            }
        };
        $serializer = new Serializer([$normalizer], [new JsonEncoder()]);
        $store = new SessionToolPayloadStore($container->get(ToolBatchRunStoragePathsInterface::class), $serializer, $container->get(ValidatorInterface::class), new Filesystem());
        $result = new ToolCallResult($run, 3, 'tools', 2, 'private-key', 'call', 4, new ToolResult('call', 'echo', [['type' => 'text', 'text' => 'complete']]), toolName: 'echo');
        try {
            $reference = $store->publish($result);
        } catch (\Throwable $exception) {
            if (null === $exceptionType || null === $failure) {
                throw $exception;
            }
            $this->assertInstanceOf($exceptionType, $exception);
            $this->assertStringContainsString($failure, $exception->getMessage());
            $this->assertSame(1, $normalizer->resultCalls);
            $this->assertDirectoryDoesNotExist($container->get(HatfieldSessionStore::class)->resolveSessionsBasePath().'/'.$run.'/runtime/tool-payloads');

            return;
        }
        $this->assertNull($exceptionType, 'A malformed result must not be published.');
        $this->assertSame(1, $normalizer->resultCalls);
        $this->assertSame([$run, 3, 'tools', 2, 'private-key', 4, 'echo'], [$reference->runId, $reference->turnNo, $reference->stepId, $reference->attempt, $reference->idempotencyKey, $reference->orderIndex, $reference->toolName]);
        $actual = $store->read($reference);
        $this->assertEquals($result, $actual);
        $path = $container->get(HatfieldSessionStore::class)->resolveSessionsBasePath().'/'.$run.'/runtime/tool-payloads/'.hash('sha256', 'call').'/'.$reference->sha256.'.json';
        $data = json_decode(file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR)['data'];
        $this->assertSame('private-key', $data['idempotency_key']);
        $this->assertSame('call', $data['tool_call_id']);
        $this->assertArrayNotHasKey('toolCallId', $data);
    }

    public static function normalizationProvider(): iterable
    {
        yield 'valid' => ['valid'];
        yield 'malformed representation' => ['utf8', NotEncodableValueException::class, 'Malformed UTF-8'];
        yield 'normalizer exception' => ['throw', \RuntimeException::class, 'Injected normalizer failure.'];
        yield 'UTF-8 exception' => ['throw-utf8', \JsonException::class, 'Injected UTF-8 failure.'];
        yield 'non-array representation' => ['non-array', \UnexpectedValueException::class, 'normalization must produce an array'];
    }

    public function testDocumentSerializationFailuresPropagateWithoutPublishingAFile(): void
    {
        $container = self::getContainer();
        $sessions = $container->get(HatfieldSessionStore::class);
        $run = $sessions->createSession('strict document serialization');
        $store = $container->get(SessionToolPayloadStore::class);
        try {
            $store->publish(new ToolCallResult($run, 1, 'tools', 1, "key-\xff", 'call', 0, new ToolResult('call', 'unknown', [['type' => 'text', 'text' => 'valid body']])));
            $this->fail('Explicit private identities still require strict serialization.');
        } catch (NotEncodableValueException $exception) {
            $this->assertStringContainsString('UTF-8', $exception->getMessage());
        }
        $this->assertDirectoryDoesNotExist($sessions->resolveSessionsBasePath().'/'.$run.'/runtime/tool-payloads');
    }

    protected static function createKernel(array $options = []): Kernel
    {
        return new SqlLoggingKernel('test', false);
    }

    private function parentCounts(TestLogger $sql): int
    {
        return \count(array_filter($sql->records, static fn (array $record): bool => str_contains(strtolower($record['context']['sql'] ?? ''), 'from hatfield_session')));
    }
}

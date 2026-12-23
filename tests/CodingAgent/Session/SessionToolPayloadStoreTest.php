<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session;

use Ineersa\AgentCore\Domain\Message\ExecuteShellToolCall;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Message\ToolPayloadMessage;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionCorrelation;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolPayloadReferenceDTO;
use Ineersa\AgentCore\Domain\Tool\ToolResultText;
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
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class SessionToolPayloadStoreTest extends IsolatedKernelTestCase
{
    public function testRetainedTextAttachmentCanBeReadAndEnumerated(): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('attachments');
        $store = $container->get(SessionToolPayloadStore::class);
        $this->assertSame([], $store->attachmentReferences($run, 'call'));
        $path = $store->saveAttachment($run, 'call', static fn ($handle) => fwrite($handle, 'hello'));
        $this->assertStringEndsWith('.txt', $path);
        $this->assertSame('hello', file_get_contents($path));
        $this->assertSame([['path' => $path, 'byte_count' => 5]], $store->attachmentReferences($run, 'call'));
        $this->assertSame([], $store->attachmentReferences($run, 'another-call'));
    }

    public function testRetainedBinaryAttachmentIsEnumeratedAndUnsafeExtensionsAreRejected(): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('binary attachments');
        $store = $container->get(SessionToolPayloadStore::class);
        $path = $store->saveAttachment($run, 'call', static fn ($handle) => fwrite($handle, "a\x00b"), 'abcd123456');
        $this->assertStringEndsWith('.abcd123456', $path);
        foreach (['', 'PNG', 'a/b', '123456789ab', "txt\n", 'é'] as $invalid) {
            try {
                $store->saveAttachment($run, 'call', fn () => $this->fail('Invalid extension reached the writer.'), $invalid);
                $this->fail('Invalid extension was accepted.');
            } catch (ToolPayloadException $e) {
                $this->assertSame('Invalid tool attachment extension.', $e->getMessage());
            }
        }
        $this->assertSame([['path' => $path, 'byte_count' => 3]], $store->attachmentReferences($run, 'call'));
    }

    public function testFailedAttachmentWriteLeavesNoFileAndPreservesException(): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('failed attachment');
        $store = $container->get(SessionToolPayloadStore::class);
        $error = new \RuntimeException('fixture callback failed');
        $path = null;
        try {
            $store->saveAttachment($run, 'call', static function ($handle) use (&$path, $error): never {
                $path = stream_get_meta_data($handle)['uri'];
                fwrite($handle, 'partial');

                throw $error;
            });
            $this->fail('Expected attachment write to throw.');
        } catch (\RuntimeException $caught) {
            $this->assertSame($error, $caught);
        }
        $this->assertIsString($path);
        $this->assertFileDoesNotExist($path);
        $this->assertSame([], $store->attachmentReferences($run, 'call'));
    }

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
        $result = new ToolCallResult($run, 1, 'tools', 1, 'key', 'same-call', 0, ['tool_name' => 'echo', 'content' => [['type' => 'text', 'text' => 'done']]]);
        $correlation = new DeferredToolCompletionCorrelation('deferred', $run, 1, 'tools', 1, 'key', 'same-call', 'echo', ['value' => 42], 0, argSchema: ['type' => 'object', 'properties' => ['value' => ['type' => 'integer']]], toolsRef: 'tools-ref');
        $callRef = $store->publish($call);
        $resultRef = $store->publish($result);
        $correlationRef = $store->publishCorrelation($correlation);
        $this->assertCount(3, array_unique([$callRef->sha256, $resultRef->sha256, $correlationRef->sha256]));
        $this->assertEquals($call, $store->read($callRef));
        $this->assertSame('done', $store->read($resultRef)->result['content'][0]['text']);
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
        $result = $store->publish(new ToolCallResult($run, 1, 'tools', 1, 'key', 'call', 0, 'done'));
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
        $this->assertSame('done', $store->read(new ToolPayloadReferenceDTO(...[...get_object_vars($result), 'toolName' => 'different']))->result);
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

    /**
     * The retained batch keeps the digest of the stored call body. A redelivered
     * call must hash to the same value, or its admission refuses it for good.
     */
    #[TestWith(['call'])]
    #[TestWith(['child-call'])]
    public function testCallStoredByAnEarlierReleaseIsReadFromItsQueuedMessageAndKeepsItsDigest(string $fixture): void
    {
        [$store, $path] = $this->storeHolding($fixture);
        $retained = $this->storedReference($fixture);
        $queued = (new PhpSerializer())->decode(['body' => $this->stored($fixture.'-queued.txt')])->getMessage();
        $this->assertInstanceOf(ToolPayloadMessage::class, $queued);
        $this->assertEquals($retained, $queued->reference);

        $call = $store->read($queued->reference);

        $this->assertInstanceOf(ExecuteToolCall::class, $call);
        $this->assertSame('bash', $call->toolName);
        unlink($path);
        $this->assertEquals($retained, $store->publish($call));
        $this->assertStringEqualsFile($path, $this->stored($fixture.'.json'));
    }

    public function testDeferredCorrelationStoredByAnEarlierReleaseIsStillRead(): void
    {
        [$store] = $this->storeHolding('correlation');

        $correlation = $store->readCorrelation($this->storedReference('correlation'));

        $this->assertStringContainsString('"tool_idempotency_key":null', $this->stored('correlation.json'));
        $this->assertSame('d4821189-aa5e-59b8-81a6-89696d2762b8', $correlation->deferredId);
        $this->assertSame('scout', $correlation->arguments['agent']);
        $this->assertSame('parallel', $correlation->mode);
        $this->assertSame('toolset:run:4:turn:14', $correlation->toolsRef);
    }

    #[DataProvider('normalizationProvider')]
    public function testPublicationReusesTheCheckedNormalizerRepresentation(string $mode, ?string $failure): void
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
        $result = new ToolCallResult($run, 3, 'tools', 2, 'private-key', 'call', 4, ['tool_name' => 'echo', 'content' => [['type' => 'text', 'text' => 'complete']]]);
        $reference = $store->publish($result);
        $this->assertSame(null === $failure ? 1 : 2, $normalizer->resultCalls);
        $this->assertSame([$run, 3, 'tools', 2, 'private-key', 4, 'echo'], [$reference->runId, $reference->turnNo, $reference->stepId, $reference->attempt, $reference->idempotencyKey, $reference->orderIndex, $reference->toolName]);
        $actual = $store->read($reference);
        $expected = null === $failure ? $result : $result->withRepresentationFailure($failure);
        $this->assertEquals($expected, $actual);
        $path = $container->get(HatfieldSessionStore::class)->resolveSessionsBasePath().'/'.$run.'/runtime/tool-payloads/'.hash('sha256', 'call').'/'.$reference->sha256.'.json';
        $data = json_decode(file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR)['data'];
        $this->assertSame('private-key', $data['idempotency_key']);
        $this->assertSame('call', $data['tool_call_id']);
        $this->assertArrayNotHasKey('toolCallId', $data);
    }

    public static function normalizationProvider(): iterable
    {
        yield 'valid' => ['valid', null];
        yield 'malformed representation' => ['utf8', ToolResultText::FAILURE_MESSAGE];
        yield 'normalizer exception' => ['throw', ToolResultText::INSPECTION_FAILURE_MESSAGE.' Injected normalizer failure.'];
        yield 'UTF-8 exception' => ['throw-utf8', ToolResultText::FAILURE_MESSAGE];
        yield 'non-array representation' => ['non-array', ToolResultText::INSPECTION_FAILURE_MESSAGE];
    }

    public function testDocumentSerializationFailuresPropagateWithoutPublishingAFile(): void
    {
        $container = self::getContainer();
        $sessions = $container->get(HatfieldSessionStore::class);
        $run = $sessions->createSession('strict document serialization');
        $store = $container->get(SessionToolPayloadStore::class);
        try {
            $store->publish(new ToolCallResult($run, 1, 'tools', 1, "key-\xff", 'call', 0, 'valid body'));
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

    /** @return array{SessionToolPayloadStore, string} a store holding the body as the earlier release wrote it, and its path */
    private function storeHolding(string $fixture): array
    {
        $container = self::getContainer();
        $root = $container->get(HatfieldSessionStore::class)->resolveSessionsBasePath().'/stored-by-0.4.1';
        $paths = $this->createStub(ToolBatchRunStoragePathsInterface::class);
        $paths->method('withStorage')->willReturnCallback(static fn (string $runId, callable $write): mixed => $write());
        $paths->method('resolveToolBatchesDirectory')->willReturn($root.'/tool-batches');
        $store = new SessionToolPayloadStore($paths, $container->get('serializer'), $container->get(ValidatorInterface::class), new Filesystem());
        $reference = $this->storedReference($fixture);
        $path = $root.'/tool-payloads/'.hash('sha256', $reference->toolCallId).'/'.$reference->sha256.'.json';
        (new Filesystem())->dumpFile($path, $this->stored($fixture.'.json'));

        return [$store, $path];
    }

    private function storedReference(string $fixture): ToolPayloadReferenceDTO
    {
        return self::getContainer()->get('serializer')->deserialize($this->stored($fixture.'-reference.json'), ToolPayloadReferenceDTO::class, 'json');
    }

    /** Records taken unchanged from a session that Hatfield 0.4.1 wrote. */
    private function stored(string $file): string
    {
        return (string) file_get_contents(__DIR__.'/Fixtures/stored-by-0.4.1/'.$file);
    }
}

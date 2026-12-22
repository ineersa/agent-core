<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Handler\ToolExecutor;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Tool\ToolCall;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\Builder\ToolCallBuilder;
use Ineersa\AgentCore\Tests\Support\PlatformCollaborators;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Config\OutputCapConfig;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tool\OutputCap;
use Ineersa\CodingAgent\Tool\OutputCapLlmTransformHook;
use Ineersa\CodingAgent\Tool\OutputCapToolResultProcessor;
use Ineersa\CodingAgent\Tool\ToolRuntime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult as SymfonyToolResult;
use Symfony\AI\Platform\Result\ToolCall as SymfonyToolCall;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\String\Exception\InvalidArgumentException;

use function Symfony\Component\String\u;

/**
 * Dense behavioral proof for OutputCap: capping, persistence, cleanup, path
 * classification, notice text, and primary/late-stage agreement.
 *
 * Thesis: notices, classification, persistence, sanitization, and notification
 * contracts fail if production OutputCap behavior diverges.
 */
final class OutputCapTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = TestDirectoryIsolation::createOsTempDir('hatfield-output-cap-test');
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            TestDirectoryIsolation::removeDirectory($this->tmpDir);
        }
    }

    public static function executorPersistenceCases(): iterable
    {
        yield 'contended cancellation' => [true];
        yield 'completed oversized success survives late cancellation' => [false];
    }

    #[DataProvider('executorPersistenceCases')]
    public function testExecutorPersistenceCancellationRespectsCompletedResults(bool $contended): void
    {
        $accessor = new StackToolExecutionContextAccessor();
        $factory = new LockFactory(new FlockStore($this->tmpDir));
        $cap = new OutputCap(new OutputCapConfig(storageDir: $this->tmpDir), $factory, new NullLogger(), new ToolRuntime($accessor));
        $scope = $this->tmpDir.'/run-'.hash('sha256', 'executor-run');
        $owner = $factory->createLock('output-cap:'.hash('sha256', $scope));
        if ($contended) {
            $this->assertTrue($owner->acquire(false));
        }
        $token = new class implements CancellationTokenInterface {
            public bool $cancelled = false;

            public function isCancellationRequested(): bool
            {
                return $this->cancelled;
            }
        };
        $entered = new DeferredFuture();
        $toolbox = new class($token, $entered, $contended) implements ToolboxInterface {
            public int $calls = 0;

            public function __construct(private CancellationTokenInterface $token, private DeferredFuture $entered, private bool $contended)
            {
            }

            public function getTools(): array
            {
                return [];
            }

            public function execute(SymfonyToolCall $call): SymfonyToolResult
            {
                ++$this->calls;
                $this->entered->complete();
                if (!$this->contended) {
                    $this->token->cancelled = true;
                }

                return new SymfonyToolResult($call, str_repeat('x', 30000));
            }
        };
        $processor = new OutputCapToolResultProcessor($cap, AttributeSerializerValidatorTestFactory::denormalizer(), $this->createStub(ToolPayloadStoreInterface::class));
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox, contextAccessor: $accessor, toolSetResolver: PlatformCollaborators::toolSetResolver(), clock: new MonotonicClock(), tracer: new RunTracer(new NullLogger()), toolResultProcessors: [$processor],
        );
        $call = ToolCallBuilder::create('executor-call')
            ->withToolName('read')->withArguments([])->withRunId('executor-run')
            ->withContext(['cancel_token' => $token])->build();
        $future = \Amp\async(static function () use ($executor, $call, $accessor): array {
            $result = $executor->execute($call);

            return [$result, $accessor->current()];
        });
        try {
            $entered->getFuture()->await(new TimeoutCancellation(2));
            if ($contended) {
                $this->assertFalse($future->isComplete());
                $token->cancelled = true;
            }
            [$result, $context] = $future->await(new TimeoutCancellation(2));
            $this->assertNull($context);
            $this->assertSame(1, $toolbox->calls);
            $this->assertSame($contended, $result->isError);
            $artifacts = glob($scope.'/*.txt') ?: [];
            $this->assertCount($contended ? 0 : 1, $artifacts);
            if ($contended) {
                $this->assertTrue($owner->isAcquired(), 'Cancellation must finish before the holder releases.');
                $this->assertFalse($result->details['retryable']);
            }
        } finally {
            $token->cancelled = true;
            $owner->release();
            $future->await(new TimeoutCancellation(2));
        }
    }

    public static function cooperativeScopeCases(): iterable
    {
        yield 'persist after release' => ['persist'];
        yield 'cancel persistence' => ['cancel'];
        yield 'mandatory cleanup ignores cancellation' => ['cleanup'];
    }

    #[DataProvider('cooperativeScopeCases')]
    public function testScopeWaitYieldsBeforeArtifactMutation(string $operation): void
    {
        $accessor = new StackToolExecutionContextAccessor();
        $factory = new LockFactory(new FlockStore($this->tmpDir));
        $cap = new OutputCap(new OutputCapConfig(storageDir: $this->tmpDir), $factory, new NullLogger(), new ToolRuntime($accessor));
        $run = 'contended';
        $scope = $this->tmpDir.'/run-'.hash('sha256', $run);
        $existing = 'cleanup' === $operation ? $cap->persist('retained', $run) : null;
        $owner = $factory->createLock('output-cap:'.hash('sha256', $scope));
        $this->assertTrue($owner->acquire(false));
        $cancelled = 'cleanup' === $operation;
        $token = $this->createStub(CancellationTokenInterface::class);
        $token->method('isCancellationRequested')->willReturnCallback(static function () use (&$cancelled): bool { return $cancelled; });
        $entered = new DeferredFuture();
        $waiting = \Amp\async(static fn () => $accessor->with(new ToolContext('run', 1, 'call', 'read', $token, 30), static function () use ($entered, $cap, $run, $operation): ?string {
            $entered->complete();
            if ('cleanup' === $operation) {
                $cap->cleanupRun($run, 'shutdown');

                return null;
            }

            return $cap->persist('payload', $run);
        }));
        try {
            $entered->getFuture()->await(new TimeoutCancellation(2));
            \Amp\async(static function () use ($waiting, $scope, $existing): void {
                self::assertFalse($waiting->isComplete());
                if (null === $existing) {
                    self::assertDirectoryDoesNotExist($scope);
                } else {
                    self::assertSame('retained', file_get_contents($existing));
                }
            })->await(new TimeoutCancellation(2));
            if ('cancel' === $operation) {
                $cancelled = true;
                try {
                    $waiting->await(new TimeoutCancellation(2));
                    $this->fail('Expected cancellation before artifact creation.');
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString('cancelled', $e->getMessage());
                }
                $this->assertDirectoryDoesNotExist($scope);
            }
            $owner->release();
            if ('cancel' !== $operation) {
                $path = $waiting->await(new TimeoutCancellation(2));
                if ('cleanup' === $operation) {
                    $this->assertNull($path);
                    $this->assertDirectoryDoesNotExist($scope);
                } else {
                    $this->assertSame('payload', file_get_contents($path));
                }
            }
            $this->assertSame('next', file_get_contents($cap->persist('next', $run)));
        } finally {
            $cancelled = true;
            $owner->release();
        }
    }

    public function testStructuredDocumentFitsOnlyWithinBothConfiguredAndHardCaps(): void
    {
        $map = ['handoff' => str_repeat('x', 600)];
        $this->assertFalse($this->outputCap(new OutputCapConfig(docCap: 500))->fitsDocumentMap($map, 50_000));
        $this->assertFalse($this->outputCap(new OutputCapConfig(docCap: 60_000))->fitsDocumentMap(['handoff' => str_repeat('x', 50_000)], 50_000));
        $this->assertTrue($this->outputCap(new OutputCapConfig(docCap: 1000))->fitsDocumentMap($map, 50_000));
    }

    public function testSmallTextIsNotCapped(): void
    {
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir));
        $this->assertNull($cap->capIfNeeded('Hello, world!', 'test-run'));
        $this->assertNull($cap->capIfNeeded('', 'test-run'));
    }

    public function testDefaultRetentionRemainsTwentyFourHours(): void
    {
        $this->assertSame(86400, new OutputCapConfig()->retentionSeconds);
    }

    public function testCaptureByteBoundaryLeavesSmallOutputForOrdinaryCharacterCapping(): void
    {
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir));
        $chunk = str_repeat('a', 8192);
        $chunks = static function () use ($chunk): \Generator {
            for ($i = 0; $i < 128; ++$i) {
                yield $chunk;
            }
        };
        $text = $cap->capture($chunks(), null);
        $this->assertIsString($text);
        $this->assertSame(OutputCap::STREAM_BYTE_LIMIT, \strlen($text));
        $this->assertSame(0, iterator_count(new \FilesystemIterator($this->tmpDir)));
        $result = $cap->capIfNeeded($text, 'boundary-run');
        $this->assertNotNull($result);
        $this->assertSame(OutputCap::STREAM_BYTE_LIMIT, $result->charCount);
        $this->assertNull($result->byteCount);
    }

    public function testInterruptedCaptureDoesNotPublishAnArtifact(): void
    {
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir));
        $chunks = static function (): \Generator {
            yield str_repeat('a', 8192);
            throw new \RuntimeException('producer cancelled');
        };
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('producer cancelled');
            $cap->capture($chunks(), 'cancelled-run');
        } finally {
            $this->assertSame(0, iterator_count(new \FilesystemIterator($this->tmpDir)));
        }
    }

    #[DataProvider('characterBoundaryCases')]
    public function testByteShortcutPreservesCharacterBoundaries(string $text, bool $fits): void
    {
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 4));
        $result = $cap->capIfNeeded($text, 'boundary-run');
        if ($fits) {
            $this->assertNull($result);
        } else {
            $this->assertNotNull($result);
            $this->assertSame(5, $result->charCount);
            $this->assertSame($text, file_get_contents($result->savedPath));
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function characterBoundaryCases(): iterable
    {
        yield 'empty' => ['', true];
        yield 'ASCII below' => ['abc', true];
        yield 'ASCII exact' => ['abcd', true];
        yield 'ASCII over' => ['abcde', false];
        yield 'multibyte exact' => [str_repeat('é', 4), true];
        yield 'multibyte over' => [str_repeat('é', 5), false];
        yield 'combining exact' => [str_repeat("e\u{0301}", 4), true];
        yield 'combining over' => [str_repeat("e\u{0301}", 5), false];
        yield 'joined emoji exact' => [str_repeat('👩‍👩‍👧‍👧', 4), true];
        yield 'joined emoji over' => [str_repeat('👩‍👩‍👧‍👧', 5), false];
    }

    public function testMalformedShortTextStillUsesUnicodeRefusal(): void
    {
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir));
        $this->expectException(InvalidArgumentException::class);
        $cap->capIfNeeded("\xff", null);
    }

    public function testConfiguredRootWithSymlinkedPathComponentPersistsInsideCanonicalRoot(): void
    {
        $canonicalRoot = $this->tmpDir.'/canonical-output-cap';
        mkdir($canonicalRoot, 0750);
        $linkedRoot = $this->tmpDir.'/linked-output-cap';
        symlink($canonicalRoot, $linkedRoot);
        $path = $this->outputCap(new OutputCapConfig(storageDir: $linkedRoot))->persist('content', 'run');

        $this->assertStringStartsWith($canonicalRoot.'/', $path);
        $this->assertFileExists($path);
        unlink($linkedRoot); // TestDirectoryIsolation intentionally owns directories, not symlink roots.
    }

    public function testSymlinkedConfiguredRootStaleCleanupRespectsCanonicalScopeLock(): void
    {
        $canonicalRoot = $this->tmpDir.'/canonical-output-cap';
        mkdir($canonicalRoot, 0750);
        $linkedRoot = $this->tmpDir.'/linked-output-cap';
        symlink($canonicalRoot, $linkedRoot);
        $runId = 'locked-run';
        $scopeName = 'run-'.hash('sha256', $runId);
        $scope = $canonicalRoot.'/'.$scopeName;
        mkdir($scope, 0750);
        touch($scope, time() - 2);

        $lockFactory = new LockFactory(new FlockStore($this->tmpDir));
        $lock = $lockFactory->createLock('output-cap:'.hash('sha256', $canonicalRoot.'/'.$scopeName));
        $lock->acquire(true);
        try {
            (new OutputCap(
                new OutputCapConfig(storageDir: $linkedRoot, retentionSeconds: 1),
                $lockFactory,
                new NullLogger(), new ToolRuntime(new StackToolExecutionContextAccessor())))->cleanup();
        } finally {
            $lock->release();
            unlink($linkedRoot); // TestDirectoryIsolation intentionally owns directories, not symlink roots.
        }

        $this->assertDirectoryExists($scope);
    }

    public function testTextExactlyAtCapBoundaryIsNotCapped(): void
    {
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 10));
        $this->assertNull($cap->capIfNeeded('1234567890', 'test-run'));
    }

    public function testOversizedTextProducesNoticePersistenceAndMetrics(): void
    {
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 10));
        $text = str_repeat('a', 100);

        $result = $cap->capIfNeeded($text, 'test-run');
        $this->assertNotNull($result);
        $this->assertSame(100, $result->charCount);
        $this->assertSame(25, $result->tokenEstimate);
        $this->assertSame(10, $result->cap);
        $this->assertFileExists($result->savedPath);
        $this->assertStringEqualsFile($result->savedPath, $text);
        $this->assertStringContainsString($this->tmpDir, $result->savedPath);
        $this->assertStringContainsString('Output capped', $result->noticeText);
        $this->assertStringContainsString('100', $result->noticeText);
        $this->assertStringContainsString('25', $result->noticeText);
        $this->assertStringContainsString('Do not rerun the original command', $result->noticeText);
        $this->assertStringContainsString('read the saved file in parts of about 200 lines, or search it', $result->noticeText);
        $this->assertStringContainsString('read the whole saved file at once', $result->noticeText);
        $this->assertStringNotContainsString('read(', $result->noticeText);
        $this->assertStringNotContainsString('bash(', $result->noticeText);
        $this->assertStringNotContainsString($text, $result->noticeText);
    }

    public function testPersistCreatesRunScopedFileWithRestrictiveDirectories(): void
    {
        $nestedDir = $this->tmpDir.'/nested/subdir';
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $nestedDir));
        $path = $cap->persist('prefixed content', 'run-abc123');

        $this->assertFileExists($path);
        $this->assertStringEqualsFile($path, 'prefixed content');
        $this->assertTrue(str_starts_with($path, '/'));
        $this->assertStringContainsString('run-'.hash('sha256', 'run-abc123').'/', $path);
        $this->assertStringEndsWith('.txt', $path);
        $this->assertDirectoryExists($nestedDir);
        $perms = fileperms($nestedDir) & 0777;
        $this->assertLessThanOrEqual(0750, $perms);

        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}\.txt$/', basename($path));
    }

    public function testPersistReusesTheFileOfIdenticalTextAndRestoresAlteredContent(): void
    {
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir));
        $path = $cap->persist('same output', 'test-run');
        $scope = \dirname($path);
        touch($scope, time() - 7200);
        clearstatcache();

        $this->assertSame($path, $cap->persist('same output', 'test-run'));
        clearstatcache();
        $this->assertGreaterThan(time() - 3600, filemtime($scope), 'Reuse must keep the scope fresh for the stale sweep.');
        $this->assertNotSame($path, $cap->persist('other output', 'test-run'));
        $this->assertCount(2, glob($scope.'/*.txt') ?: []);

        // An interrupted write or an edited file must not be served as the full output.
        file_put_contents($path, 'same');
        $this->assertSame($path, $cap->persist('same output', 'test-run'));
        $this->assertStringEqualsFile($path, 'same output');

        $target = $this->tmpDir.'/target';
        file_put_contents($target, 'same output');
        unlink($path);
        symlink($target, $path);
        $this->assertSame($path, $cap->persist('same output', 'test-run'));
        $this->assertFalse(is_link($path));
        $this->assertStringEqualsFile($target, 'same output');
    }

    public function testPersistThrowsOnUnwritableDirectory(): void
    {
        $cap = $this->outputCap(new OutputCapConfig(
            storageDir: '/proc/hatfield-output-cap-blocked-'.bin2hex(random_bytes(4)),
        ));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Failed to create output cap storage directory');
        $cap->persist('should fail', 'test-run');
    }

    public function testDocLikePathsUseDocCapAndNullUsesDefault(): void
    {
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 50, docCap: 100));
        $text = str_repeat('a', 75);

        $this->assertNotNull($cap->capIfNeeded($text, 'test-run', '/path/to/file.php'));
        $this->assertNull($cap->capIfNeeded($text, 'test-run', '/path/to/file.md'));
        $this->assertNull($cap->capIfNeeded($text, 'test-run', '/path/to/file.MD'));
        $this->assertNull($cap->capIfNeeded($text, 'test-run', '/path/to/file.txt'));
        $this->assertNull($cap->capIfNeeded($text, 'test-run', '/path/to/file.toon'));
        $this->assertNotNull($cap->capIfNeeded($text, 'test-run'));
    }

    public function testCleanupDeletesStaleAndPreservesRecentAndMissingDir(): void
    {
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir, retentionSeconds: 3600));
        $fresh = $cap->persist('fresh', 'fresh-run');
        $stale = $cap->persist('stale', 'stale-run');
        touch($stale, time() - 7200);
        touch(\dirname($stale), time() - 7200);

        $cap->cleanup();
        $this->assertFileExists($fresh);
        $this->assertFileDoesNotExist($stale);

        $missingDir = $this->tmpDir.'/nonexistent';
        $missing = $this->outputCap(new OutputCapConfig(storageDir: $missingDir));
        $missing->cleanup();
        $this->assertDirectoryDoesNotExist($missingDir);
    }

    public function testPersistTriggersCleanupOnFirstUse(): void
    {
        @mkdir($this->tmpDir, 0750, true);
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir, retentionSeconds: 3600));
        $oldScope = $this->tmpDir.'/run-'.hash('sha256', 'crashed-run');
        mkdir($oldScope, 0750);
        $oldPath = $oldScope.'/output.txt';
        file_put_contents($oldPath, 'old data');
        touch($oldScope, time() - 7200);

        $newPath = $cap->persist('new data', 'test-run');
        $this->assertFileDoesNotExist($oldPath);
        $this->assertFileExists($newPath);
    }

    public function testReadContextualNoticeUsesOriginalPathAndOffset(): void
    {
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 10));
        $result = $cap->capIfNeeded(str_repeat('x', 20), 'test-run', 'src/Foo.php');
        $this->assertNotNull($result);

        $notice = $cap->buildContextualNotice('read', ['path' => 'src/Foo.php', 'offset' => 40], $result);
        $this->assertStringContainsString('read(path: "src/Foo.php", offset: 40, limit: 200)', $notice);
        $this->assertStringContainsString('Do not repeat the original full read', $notice);
        $this->assertStringContainsString(escapeshellarg('src/Foo.php'), $notice);

        $generic = $cap->buildContextualNotice('bash', ['command' => 'ls'], $result);
        $this->assertSame($result->noticeText, $generic);

        // Typed read calls arrive flat (DTO fields at the top level).
        $flatNotice = $cap->buildContextualNotice('read', ['path' => 'src/Foo.php', 'offset' => 40], $result);
        $this->assertStringContainsString('read(path: "src/Foo.php", offset: 40, limit: 200)', $flatNotice);
    }

    #[DataProvider('documentClassificationProvider')]
    public function testResolveCapPathClassifiesDocumentCases(
        ?string $toolName,
        array $arguments,
        bool $isError,
        ?string $expectedPath,
    ): void {
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir));
        $this->assertSame(
            $expectedPath,
            $cap->resolveCapPath($toolName, $arguments, $isError),
        );
    }

    /**
     * @return iterable<string, array{0: ?string, 1: array<string, mixed>, 2: bool, 3: ?string}>
     */
    public static function documentClassificationProvider(): iterable
    {
        yield 'markdown read path' => ['read', ['path' => 'docs/settings.md'], false, 'docs/settings.md'];
        yield 'raw tool with top-level arguments key stays flat' => [
            'mcp_search',
            ['arguments' => ['path' => 'docs/settings.md'], 'query' => 'x'],
            false,
            null,
        ];
        yield 'raw tool flat path is still extracted' => ['mcp_fetch', ['path' => 'a.txt'], false, 'a.txt'];
        yield 'file_path key' => ['read', ['file_path' => './a.php'], false, './a.php'];
        yield 'file key' => ['write', ['file' => 'x.txt'], false, 'x.txt'];
        yield 'hatfield_docs list is default' => [
            'hatfield_docs',
            ['operation' => 'list'],
            false,
            null,
        ];
        yield 'hatfield_docs read is document' => [
            'hatfield_docs',
            ['operation' => 'read', 'id' => 'settings'],
            false,
            'hatfield-docs-read.md',
        ];
        yield 'hatfield_docs read error is default' => [
            'hatfield_docs',
            ['operation' => 'read', 'id' => 'settings'],
            true,
            null,
        ];
        yield 'agent_resume handoff is document' => [
            'agent_resume',
            ['agent_id' => 'otter-4821', 'task' => 'continue'],
            false,
            'handoff-report.md',
        ];
        yield 'agent_retrieve handoff is document' => [
            'agent_retrieve',
            ['agent_id' => 'otter-4821'],
            false,
            'handoff-report.md',
        ];
        yield 'failed subagent is default' => ['subagent', ['agent' => 'scout', 'task' => 'x'], true, null];
        yield 'bash remains default' => ['bash', ['command' => 'ls'], false, null];
    }

    public function testBashResultBudgetAcrossPrimaryAndReplay(): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::denormalizer();
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 50));
        $processor = new OutputCapToolResultProcessor($cap, $serializer, $this->createStub(ToolPayloadStoreInterface::class));
        $hook = new OutputCapLlmTransformHook($cap, $serializer);
        $lower = new OutputCapLlmTransformHook($this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 5)), $serializer);
        $call = new ToolCall('bash-cap', 'bash', [], 0, runId: 'test-run');
        $empty = ['state' => 'completed', 'output' => '', 'exit_code' => 0, 'pid' => 123, 'output_truncated' => false, 'output_path' => null];
        $inline = [...$empty, 'output' => str_repeat('x', 30)];
        // The envelope alone is over the 50-character budget: Bash bounds its text and
        // outcome together, so a current result passes both layers unchanged.
        foreach ([['(no output)', $empty], ['Running in the background.', ['state' => 'backgrounded', 'pid' => 123]], [$inline['output'], $inline]] as [$text, $map]) {
            $content = [['type' => 'text', 'text' => $text]];
            $result = new ToolResult('bash-cap', 'bash', $content, structuredContent: $map);
            $message = new AgentMessage('tool', $content, toolCallId: 'bash-cap', toolName: 'bash', structuredContent: $map);
            $this->assertSame($result, $processor->process($result, $call));
            $this->assertSame($message, $hook->transformContext([$message], null, 'test-run')[0]);
        }
        // A smaller cap on replay bounds the text and does not cap the notice again.
        $message = new AgentMessage('tool', [['type' => 'text', 'text' => $inline['output']]], toolCallId: 'bash-cap', toolName: 'bash', structuredContent: $inline);
        $replayed = $lower->transformContext([$message], null, 'test-run')[0];
        $this->assertNull($replayed->structuredContent);
        $this->assertStringContainsString('Output capped', $replayed->content[0]['text']);
        $this->assertSame($inline['output'], file_get_contents($replayed->metadata['model_notifications'][0]['metadata']['saved_path']));
        $this->assertSame($replayed, $lower->transformContext([$replayed], null, 'test-run')[0]);
        // Bash bounds its own outcome; an unbounded one is an ordinary oversized result.
        $big = [...$empty, 'output' => str_repeat('z', 80)];
        $processed = $processor->process(new ToolResult('bash-cap', 'bash', [['type' => 'text', 'text' => 'text']], structuredContent: $big), $call);
        $this->assertNull($processed->structuredContent);
        $this->assertSame([['type' => 'text', 'text' => 'bash completed']], $processed->content);
        // Sessions of earlier versions recorded Bash results without text: the
        // structured JSON the model reads falls under the generic budget.
        $textless = new AgentMessage('tool', [], toolCallId: 'bash-cap', toolName: 'bash', structuredContent: $big);
        $capped = $hook->transformContext([$textless], null, 'test-run')[0];
        $this->assertNull($capped->structuredContent);
        $this->assertStringContainsString('Output capped', $capped->content[0]['text']);
        $this->assertSame($big, json_decode((string) file_get_contents($capped->metadata['model_notifications'][0]['metadata']['saved_path']), true));
        foreach ([...array_map(static fn ($map) => ['bash', $map], [
            [...$empty, 'extra' => str_repeat('x', 60)],
            [...$empty, 'pid' => '123'],
            [...$empty, 'output_truncated' => true, 'output_path' => '/'.str_repeat('p', 4096)],
            ['state' => 'backgrounded', 'pid' => 123, 'output' => str_repeat('x', 60)],
        ]), ['other', $inline]] as [$name, $map]) {
            $invalidCall = new ToolCall('bash-cap', $name, [], 0, runId: 'test-run');
            $this->assertNull($processor->process(new ToolResult('bash-cap', $name, [], structuredContent: $map), $invalidCall)->structuredContent);
            $invalid = new AgentMessage('tool', [], toolCallId: 'bash-cap', toolName: $name, structuredContent: $map);
            $this->assertNull($hook->transformContext([$invalid], null, 'test-run')[0]->structuredContent);
        }
    }

    public function testStructuredContentCountsTowardTheBudgetBesideModelText(): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::denormalizer();
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 50));
        $processor = new OutputCapToolResultProcessor($cap, $serializer, $this->createStub(ToolPayloadStoreInterface::class));
        $call = new ToolCall('structured-cap', 'fixture', [], 0, runId: 'test-run');
        $text = [['type' => 'text', 'text' => 'summary']];

        foreach ([[$text, ['k' => 'v']], [[], ['k' => 'v']], [[], [1, 2.0]]] as [$content, $value]) {
            $small = new ToolResult('structured-cap', 'fixture', $content, structuredContent: $value);
            $this->assertSame($small, $processor->process($small, $call));
        }
        foreach ([$text, []] as $content) {
            $value = ['payload' => str_repeat('s', 80)];
            $processed = $processor->process(new ToolResult('structured-cap', 'fixture', $content, structuredContent: $value), $call);
            $this->assertNull($processed->structuredContent, 'An oversized structured value must not persist inline.');
            $this->assertSame([['type' => 'text', 'text' => 'fixture completed']], $processed->content);
            $saved = $processed->details['model_notifications'][0]['metadata']['saved_path'];
            $this->assertStringContainsString(str_repeat('s', 80), (string) file_get_contents($saved));
        }

        // Oversized text beside a small structured value: the capped result
        // drops both, so the saved output must still hold the structured value.
        $processed = $processor->process(new ToolResult('structured-cap', 'fixture', [['type' => 'text', 'text' => str_repeat('t', 80)]], structuredContent: ['record_id' => 'abc']), $call);
        $this->assertNull($processed->structuredContent);
        $saved = (string) file_get_contents($processed->details['model_notifications'][0]['metadata']['saved_path']);
        $this->assertStringContainsString(str_repeat('t', 80), $saved);
        $this->assertStringContainsString('{"record_id":"abc"}', $saved);

        // Text that is the structured value as JSON is saved once, not twice.
        $mirrored = ['payload' => str_repeat('m', 80)];
        $json = json_encode($mirrored, \JSON_THROW_ON_ERROR);
        $processed = $processor->process(new ToolResult('structured-cap', 'fixture', [['type' => 'text', 'text' => $json]], structuredContent: $mirrored), $call);
        $this->assertSame($json, (string) file_get_contents($processed->details['model_notifications'][0]['metadata']['saved_path']));

        // The late hook measures what the model reads: text, not the structured value beside it.
        $hook = new OutputCapLlmTransformHook($cap, $serializer);
        $message = new AgentMessage('tool', $text, toolCallId: 'structured-cap', toolName: 'fixture', structuredContent: ['payload' => str_repeat('s', 80)]);
        $this->assertSame($message, $hook->transformContext([$message], null, 'test-run')[0]);
    }

    public function testPrimaryAndLateHookAgreeOnDocClassification(): void
    {
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 20000, docCap: 50000);
        $outputCap = $this->outputCap($cfg);
        $processor = new OutputCapToolResultProcessor($outputCap, AttributeSerializerValidatorTestFactory::denormalizer(), $this->createStub(ToolPayloadStoreInterface::class));
        $hook = new OutputCapLlmTransformHook($outputCap, AttributeSerializerValidatorTestFactory::denormalizer());

        $body = str_repeat('D', 25000);
        $this->assertGreaterThan(20000, u($body)->length());
        $this->assertLessThan(50000, u($body)->length());

        $docsCall = new ToolCall(
            toolCallId: 'call-docs-1',
            toolName: 'hatfield_docs',
            arguments: ['operation' => 'read', 'id' => 'settings'],
            orderIndex: 0,
            runId: 'test-run',
        );
        $docsResult = new ToolResult(
            toolCallId: 'call-docs-1',
            toolName: 'hatfield_docs',
            content: [['type' => 'text', 'text' => $body]],
            details: ['raw_result' => $body],
            isError: false,
        );
        $processedDocs = $processor->process($docsResult, $docsCall);
        $this->assertSame($body, $processedDocs->content[0]['text'] ?? null);
        $this->assertArrayNotHasKey('output_cap', \is_array($processedDocs->details) ? $processedDocs->details : []);

        $docsMessage = new AgentMessage(
            role: 'tool',
            content: [['type' => 'text', 'text' => $body]],
            toolCallId: 'call-docs-1',
            toolName: 'hatfield_docs',
            details: ['arguments' => ['operation' => 'read', 'id' => 'settings']],
        );
        $this->assertSame($body, $hook->transformContext([$docsMessage], null, 'test-run')[0]->content[0]['text'] ?? null);

        $handoff = str_repeat('S', 20478);
        $subCall = new ToolCall(
            toolCallId: 'call-sub-1',
            toolName: 'subagent',
            arguments: ['task' => 'scout'],
            orderIndex: 0,
            runId: 'test-run',
        );
        $subResult = new ToolResult(
            toolCallId: 'call-sub-1',
            toolName: 'subagent',
            content: [['type' => 'text', 'text' => $handoff]],
            details: ['raw_result' => $handoff],
            isError: false,
        );
        $this->assertSame($handoff, $processor->process($subResult, $subCall)->content[0]['text'] ?? null);
        $subMessage = new AgentMessage(
            role: 'tool',
            content: [['type' => 'text', 'text' => $handoff]],
            toolCallId: 'call-sub-1',
            toolName: 'subagent',
            details: ['arguments' => ['task' => 'scout']],
        );
        $this->assertSame($handoff, $hook->transformContext([$subMessage], null, 'test-run')[0]->content[0]['text'] ?? null);
    }

    public function testHatfieldDocsReadOverDocCapIsCappedAtFiftyK(): void
    {
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 20000, docCap: 50000);
        $processor = new OutputCapToolResultProcessor($this->outputCap($cfg), AttributeSerializerValidatorTestFactory::denormalizer(), $this->createStub(ToolPayloadStoreInterface::class));
        $body = str_repeat('Z', 50001);
        $toolCall = new ToolCall(
            toolCallId: 'call-docs-over',
            toolName: 'hatfield_docs',
            arguments: ['operation' => 'read', 'id' => 'agents'],
            orderIndex: 0,
            runId: 'test-run',
        );
        $result = new ToolResult(
            toolCallId: 'call-docs-over',
            toolName: 'hatfield_docs',
            content: [['type' => 'text', 'text' => $body]],
            details: ['raw_result' => $body],
            isError: false,
        );

        $processed = $processor->process($result, $toolCall);
        $details = \is_array($processed->details) ? $processed->details : [];
        $this->assertArrayHasKey('output_cap', $details);
        $this->assertSame(50000, $details['output_cap']['cap']);
        $this->assertStringContainsString('hatfield_docs completed', (string) ($processed->content[0]['text'] ?? ''));
    }

    public function testCleanupFailureLogsOnlyStructuredCategoryWithoutSensitiveScopeData(): void
    {
        $logger = new TestLogger();
        $cap = new OutputCap(
            new OutputCapConfig(storageDir: $this->tmpDir),
            new LockFactory(new FlockStore($this->tmpDir)),
            $logger, new ToolRuntime(new StackToolExecutionContextAccessor()));
        $runId = 'sensitive-run-id';
        file_put_contents($this->tmpDir.'/run-'.hash('sha256', $runId), 'not a directory');

        $cap->cleanupRun($runId, 'shutdown');

        $this->assertCount(1, $logger->records);
        $record = $logger->records[0];
        $this->assertSame('output_cap.session_cleanup_failed', $record['message']);
        $this->assertSame('operation_exception', $record['context']['failure_kind']);
        $encoded = json_encode($record['context'], \JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($runId, $encoded);
        $this->assertStringNotContainsString($this->tmpDir, $encoded);
    }

    public function testTraversalLikeRunIdStaysInHashedScopeAndCleanupUnlinksScopeSymlinkWithoutFollowingTarget(): void
    {
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 1));
        $path = $cap->persist('owned', '../../not-a-path');
        $this->assertSame(
            $this->tmpDir.'/run-'.hash('sha256', '../../not-a-path'),
            \dirname($path),
        );

        $target = $this->tmpDir.'/outside-target';
        mkdir($target, 0750);
        $targetFile = $target.'/preserved.txt';
        file_put_contents($targetFile, 'outside');
        $symlinkRunId = 'symlink-run';
        $scope = $this->tmpDir.'/run-'.hash('sha256', $symlinkRunId);
        symlink($target, $scope);

        $cap->cleanupRun($symlinkRunId, 'starting');
        $cap->cleanupRun($symlinkRunId, 'starting');

        $this->assertFileExists($targetFile);
        $this->assertFileDoesNotExist($scope);
    }

    private function outputCap(OutputCapConfig $config): OutputCap
    {
        return new OutputCap($config, new LockFactory(new FlockStore($this->tmpDir)), new NullLogger(), new ToolRuntime(new StackToolExecutionContextAccessor()));
    }
}

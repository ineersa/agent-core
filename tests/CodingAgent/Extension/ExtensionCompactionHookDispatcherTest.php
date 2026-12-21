<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Ineersa\CodingAgent\Extension\ExtensionCompactionHookDispatcher;
use Ineersa\CodingAgent\Extension\ExtensionHookRegistry;
use Ineersa\Hatfield\ExtensionApi\Compaction\BeforeCompactionHookContextDTO;
use Ineersa\Hatfield\ExtensionApi\Compaction\BeforeCompactionHookInterface;
use Ineersa\Hatfield\ExtensionApi\Compaction\BeforeCompactionHookResultDTO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Thesis: CompactRun public extension hooks receive the context, merge in order
 * (first cancel and first replacement win, instructions append, metadata merges
 * to JSON-safe values), and exceptions fail closed (no silent summary fallback).
 */
final class ExtensionCompactionHookDispatcherTest extends TestCase
{
    public function testPublicHookReceivesContextAndCanReplace(): void
    {
        $captured = null;
        $dispatcher = $this->dispatcher(new class($captured) implements BeforeCompactionHookInterface {
            public function __construct(private mixed &$captured)
            {
            }

            public function beforeCompaction(BeforeCompactionHookContextDTO $context): BeforeCompactionHookResultDTO
            {
                $this->captured = $context;

                return BeforeCompactionHookResultDTO::replaceSummary('OM summary');
            }
        });
        $context = $this->context();

        $result = $dispatcher->dispatchForCompactRun($context);

        $this->assertTrue($result->hasReplacementSummary());
        $this->assertSame('OM summary', $result->replacementSummary);
        $this->assertSame($context, $captured);
    }

    public function testHooksMergeInOrderAndMetadataIsJsonSafe(): void
    {
        $first = new BeforeCompactionHookResultDTO(replacementSummary: 'first', additionalInstructions: 'keep ids', metadata: ['a' => 1, 'shared' => 'first']);
        // Metadata is a mutable property, so constructor validation does not guarantee JSON-safe values.
        $first->metadata['object'] = new \stdClass();
        $first->metadata['nested'] = ['keep' => true, 'closure' => static fn (): int => 1];
        $second = new BeforeCompactionHookResultDTO(replacementSummary: 'second', additionalInstructions: 'keep paths', metadata: ['shared' => 'second']);
        $third = new BeforeCompactionHookResultDTO(cancelReason: 'quota', metadata: ['b' => 2]);
        $skipped = new BeforeCompactionHookResultDTO(metadata: ['skipped' => true]);

        $result = $this->dispatcher(
            $this->returning($first),
            $this->returning($second),
            $this->returning($third),
            $this->returning($skipped),
        )->dispatchForCompactRun($this->context());

        $this->assertSame('quota', $result->cancelReason);
        $this->assertSame('first', $result->replacementSummary);
        $this->assertSame("keep ids\nkeep paths", $result->additionalInstructions);
        $this->assertSame(['a' => 1, 'shared' => 'second', 'nested' => ['keep' => true], 'b' => 2], $result->metadata);
    }

    public function testPublicHookExceptionFailsClosedAsCancel(): void
    {
        $result = $this->dispatcher(new class implements BeforeCompactionHookInterface {
            public function beforeCompaction(BeforeCompactionHookContextDTO $context): BeforeCompactionHookResultDTO
            {
                throw new \RuntimeException('boom');
            }
        })->dispatchForCompactRun($this->context());

        $this->assertTrue($result->cancels());
        $this->assertStringContainsString('extension_hook_failed', (string) $result->cancelReason);
        $this->assertFalse($result->hasReplacementSummary());
        $this->assertTrue($result->metadata['extension_hook_error'] ?? false);
    }

    private function dispatcher(BeforeCompactionHookInterface ...$hooks): ExtensionCompactionHookDispatcher
    {
        $registry = new ExtensionHookRegistry();
        foreach ($hooks as $hook) {
            $registry->addBeforeCompactionHook($hook);
        }

        return new ExtensionCompactionHookDispatcher($registry, new NullLogger());
    }

    private function returning(BeforeCompactionHookResultDTO $result): BeforeCompactionHookInterface
    {
        return new class($result) implements BeforeCompactionHookInterface {
            public function __construct(private BeforeCompactionHookResultDTO $result)
            {
            }

            public function beforeCompaction(BeforeCompactionHookContextDTO $context): BeforeCompactionHookResultDTO
            {
                return $this->result;
            }
        };
    }

    private function context(): BeforeCompactionHookContextDTO
    {
        return new BeforeCompactionHookContextDTO(
            runId: 'run-1',
            turnNo: 3,
            trigger: 'manual',
            requiredStartSeq: 1,
            requiredEndSeq: 42,
            tokenEstimateBefore: 1000,
            messagesCompacted: 5,
            messagesRetained: 2,
            firstRetainedIndex: 5,
            priorSummaryPresent: false,
            customInstructions: null,
            resolvedModel: 'provider/model',
            thinkingLevel: null,
        );
    }
}

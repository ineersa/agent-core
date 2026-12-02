<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Tool\ToolCall;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\CodingAgent\Config\OutputCapConfig;
use Ineersa\CodingAgent\Tests\Support\McpResultMapperFixture;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tool\OutputCap;
use Ineersa\CodingAgent\Tool\OutputCapToolResultProcessor;
use Ineersa\CodingAgent\Tool\ToolRuntime;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

use function Symfony\Component\String\u;

/**
 * Integration contract proof: a large tool result passing through the generic
 * OutputCapToolResultProcessor produces a ModelNotification, compact ToolResult
 * content, sanitized details without raw full output, and attaches structured
 * model_notifications / output_cap metadata.
 *
 * Test thesis: when output exceeds the cap, the processor must:
 *  - produce a ToolResult with compact content (tool_name completed)
 *  - remove raw_result from details
 *  - attach a model_notifications array with exactly one notification
 *  - the notification has delivery=tool_result_replace and source=output_cap
 *  - output_cap audit metadata is present
 *  - the notification text is the exact model-facing cap notice
 *  - when output fits within the cap, the result passes through unchanged
 */
final class OutputCapToolResultProcessorContractTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = TestDirectoryIsolation::createOsTempDir('hatfield-opc-contract');
    }

    protected function tearDown(): void
    {
        if (isset($this->tmpDir) && is_dir($this->tmpDir)) {
            TestDirectoryIsolation::removeDirectory($this->tmpDir);
        }
    }

    public function testOversizedMcpEnvelopeRetainsAttachmentReferenceWithoutBase64(): void
    {
        $payloads = $this->createStub(ToolPayloadStoreInterface::class);
        $resultProcessor = new OutputCapToolResultProcessor($this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 100)), AttributeSerializerValidatorTestFactory::denormalizer(), $payloads, $this->createStub(DeferredToolCompletionRepositoryInterface::class));
        $rawBinary = base64_encode(str_repeat("a\x00", 400));
        $payloads->method('saveAttachment')->willReturn($this->tmpDir.'/audio.wav');
        $mapped = McpResultMapperFixture::create($payloads)->map(['content' => [['type' => 'audio', 'data' => $rawBinary, 'mimeType' => 'audio/wav']], 'isError' => false], new ToolContext('test-run', 1, 'call-1', 'mcp_fixture', new NullCancellationToken(), null));
        $processed = $resultProcessor->process($mapped, new ToolCall('call-1', 'mcp_fixture', [], 0, runId: 'test-run'));

        $this->assertNull($processed->structuredContent);
        $this->assertSame([['type' => 'text', 'text' => 'mcp_fixture completed']], $processed->content);
        $this->assertStringNotContainsString($rawBinary, $processed->details['model_notifications'][0]['text']);
        $saved = file_get_contents($processed->details['output_cap']['saved_path']);
        $this->assertStringNotContainsString($rawBinary, $saved);
        $this->assertStringContainsString('"path":"'.$this->tmpDir.'/audio.wav"', $saved);
        $this->assertStringContainsString('audio/wav, 800 bytes', $saved);
    }

    public function testStructuredOnlyOverflowRetainsArtifactAndDropsCanonicalMap(): void
    {
        $processor = new OutputCapToolResultProcessor($this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 50)), AttributeSerializerValidatorTestFactory::denormalizer(), $this->createStub(ToolPayloadStoreInterface::class), $this->createStub(DeferredToolCompletionRepositoryInterface::class));
        $call = new ToolCall('call-1', 'fixture', [], 0, runId: 'test-run');
        $small = new ToolResult('call-1', 'fixture', [], structuredContent: []);
        $this->assertSame($small, $processor->process($small, $call));

        $map = ['value' => str_repeat('A', 300)];
        $processed = $processor->process(new ToolResult('call-1', 'fixture', [], structuredContent: $map), $call);
        $this->assertNull($processed->structuredContent);
        $this->assertSame('fixture completed', $processed->content[0]['text']);
        $this->assertSame($map, json_decode(file_get_contents($processed->details['output_cap']['saved_path']), true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testOversizedResultProducesNotificationAndCompactContent(): void
    {
        // Cap set low so our test text triggers capping.
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 50, docCap: 50);
        $outputCap = $this->outputCap($cfg);
        $processor = new OutputCapToolResultProcessor($outputCap, AttributeSerializerValidatorTestFactory::denormalizer(), $this->createStub(ToolPayloadStoreInterface::class), $this->createStub(DeferredToolCompletionRepositoryInterface::class));

        $rawSentinel = 'RAW_SENTINEL_'.bin2hex(random_bytes(8));
        $largeText = str_repeat('A', 300).$rawSentinel;

        $result = new ToolResult(
            toolCallId: 'call-1',
            toolName: 'read',
            content: [['type' => 'text', 'text' => $largeText]],
            details: [
                'raw_result' => $largeText,
                'mode' => 'parallel',
                'duration_ms' => 42,
                'sources' => [['name' => 'src', 'reference' => '/x', 'content' => 'x']],
            ],
            isError: false,
        );

        $toolCall = new ToolCall(
            toolCallId: 'call-1',
            toolName: 'read',
            arguments: ['path' => './test.txt'],
            orderIndex: 0,
            runId: 'test-run',
        );

        $processed = $processor->process($result, $toolCall);

        // Compact content: not the raw text.
        $this->assertNotSame($largeText, $processed->content[0]['text']);
        $this->assertStringContainsString('read completed', $processed->content[0]['text']);

        // Raw output must NOT be in details.
        $details = \is_array($processed->details) ? $processed->details : [];
        $this->assertArrayNotHasKey('raw_result', $details,
            'Raw full output must not leak into capped ToolResult details');

        // Safe operational metadata must be preserved.
        $this->assertArrayHasKey('mode', $details);
        $this->assertSame('parallel', $details['mode']);
        $this->assertArrayHasKey('sources', $details);

        // model_notifications must be present with exactly one notification.
        $this->assertArrayHasKey('model_notifications', $details);
        $notifications = $details['model_notifications'];
        $this->assertIsArray($notifications);
        $this->assertCount(1, $notifications);

        $notif = $notifications[0];
        $this->assertIsArray($notif);
        $this->assertSame('output_cap', $notif['source']);
        $this->assertSame('output_capped', $notif['kind']);
        $this->assertSame('warning', $notif['severity']);
        $this->assertSame('tool_result_replace', $notif['delivery']);
        $this->assertStringContainsString('Output capped', $notif['text']);
        $this->assertStringContainsString('./test.txt', $notif['text'],
            'Read-capped notice must reference the original file path, not the saved artifact');
        $this->assertStringContainsString('read(path:', $notif['text']);
        $this->assertStringContainsString('limit: 200', $notif['text']);
        $this->assertStringContainsString('Do not repeat the original full read or read the saved output with read', $notif['text']);
        $this->assertStringNotContainsString('head -200', $notif['text'],
            'Read-capped notice must NOT suggest shell head on saved artifact');
        $this->assertNotEmpty($notif['id']);
        $this->assertSame('call-1', $notif['tool_call_id'] ?? null);
        $this->assertSame('read', $notif['tool_name'] ?? null);

        // Notification metadata has cap metrics.
        $this->assertArrayHasKey('cap', $notif['metadata']);
        $this->assertArrayHasKey('saved_path', $notif['metadata']);

        // output_cap audit metadata must be present.
        $this->assertArrayHasKey('output_cap', $details);
        $this->assertTrue($details['output_cap']['capped']);
        $this->assertSame(50, $details['output_cap']['cap']);
    }

    public function testToolCallRunIdTakesPrecedenceOverContextFallbackAndMissingRunIdFailsOnlyWhenCapped(): void
    {
        $processor = new OutputCapToolResultProcessor(
            $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 10)),
            AttributeSerializerValidatorTestFactory::denormalizer(), $this->createStub(ToolPayloadStoreInterface::class), $this->createStub(DeferredToolCompletionRepositoryInterface::class));
        $result = new ToolResult('call-run', 'bash', [['type' => 'text', 'text' => str_repeat('x', 20)]], [], false);
        $explicit = new ToolCall('call-run', 'bash', [], 0, runId: 'explicit-run', context: ['run_id' => 'context-run']);
        $processed = $processor->process($result, $explicit);
        $details = \is_array($processed->details) ? $processed->details : [];
        $this->assertStringContainsString('run-'.hash('sha256', 'explicit-run'), (string) $details['output_cap']['saved_path']);

        $fallback = new ToolCall('call-fallback', 'bash', [], 0, context: ['run_id' => 'context-run']);
        $fallbackResult = new ToolResult('call-fallback', 'bash', [['type' => 'text', 'text' => str_repeat('y', 20)]], [], false);
        $fallbackProcessed = $processor->process($fallbackResult, $fallback);
        $fallbackDetails = \is_array($fallbackProcessed->details) ? $fallbackProcessed->details : [];
        $this->assertStringContainsString('run-'.hash('sha256', 'context-run'), (string) $fallbackDetails['output_cap']['saved_path']);

        $small = new ToolResult('call-small', 'bash', [['type' => 'text', 'text' => 'small']], [], false);
        $this->assertSame($small, $processor->process($small, new ToolCall('call-small', 'bash', [], 0)));
        $this->expectException(\LogicException::class);
        $processor->process($result, new ToolCall('call-missing', 'bash', [], 0));
    }

    public function testGenericCappedResultSuggestsReadOnSavedArtifactWithOffsetLimit(): void
    {
        // Test thesis: generic (non-read) tool output caps use the generic
        // notice from OutputCap::buildCappedNotice(), which now suggests
        // read(savedPath, offset: 1, limit: 200) for chunked inspection
        // and grep for targeted search.  This is safe because the saved
        // cap artefact is rendered tool output text (plain content; read the original path for follow-up inspection).
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 50, docCap: 50);
        $outputCap = $this->outputCap($cfg);
        $processor = new OutputCapToolResultProcessor($outputCap, AttributeSerializerValidatorTestFactory::denormalizer(), $this->createStub(ToolPayloadStoreInterface::class), $this->createStub(DeferredToolCompletionRepositoryInterface::class));

        $largeText = str_repeat('B', 300).'GENERIC_SENTINEL_'.bin2hex(random_bytes(8));

        $result = new ToolResult(
            toolCallId: 'call-g1',
            toolName: 'bash',
            content: [['type' => 'text', 'text' => $largeText]],
            details: [
                'raw_result' => $largeText,
            ],
            isError: false,
        );

        $toolCall = new ToolCall(
            toolCallId: 'call-g1',
            toolName: 'bash',
            arguments: ['command' => 'cat large.log'],
            orderIndex: 3,
            runId: 'test-run',
        );

        $processed = $processor->process($result, $toolCall);

        $details = \is_array($processed->details) ? $processed->details : [];
        $this->assertArrayHasKey('model_notifications', $details);
        $notifications = $details['model_notifications'];
        $this->assertCount(1, $notifications);

        $notif = $notifications[0];
        $noticeText = $notif['text'];

        // Generic notice uses read + grep on saved artefact, not shell head.
        $this->assertStringContainsString('read(path:', $noticeText,
            'Generic cap notice must suggest read on saved artefact with offset+limit');
        $this->assertStringContainsString('limit: 200', $noticeText);
        $this->assertStringContainsString('without offset+limit', $noticeText);
        $this->assertStringContainsString('Do not rerun the original command', $noticeText);
        $this->assertStringNotContainsString('head -200', $noticeText,
            'Generic cap notice must NOT suggest shell head (use read instead)');
    }

    public function testResultUnderCapPassesThroughUnchanged(): void
    {
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 5000, docCap: 5000);
        $outputCap = $this->outputCap($cfg);
        $processor = new OutputCapToolResultProcessor($outputCap, AttributeSerializerValidatorTestFactory::denormalizer(), $this->createStub(ToolPayloadStoreInterface::class), $this->createStub(DeferredToolCompletionRepositoryInterface::class));

        $smallText = 'Small result text';

        $result = new ToolResult(
            toolCallId: 'call-2',
            toolName: 'bash',
            content: [['type' => 'text', 'text' => $smallText]],
            details: ['raw_result' => $smallText],
            isError: false,
        );

        $toolCall = new ToolCall(
            toolCallId: 'call-2',
            toolName: 'bash',
            arguments: [],
            orderIndex: 1,
            runId: 'test-run',
        );

        $processed = $processor->process($result, $toolCall);

        // Content unchanged.
        $this->assertSame($smallText, $processed->content[0]['text']);

        // Details: raw_result preserved (no cap applied).
        $details = \is_array($processed->details) ? $processed->details : [];
        $this->assertArrayHasKey('raw_result', $details);
        $this->assertSame($smallText, $details['raw_result']);

        // No model_notifications added for non-capped results.
        $this->assertArrayNotHasKey('model_notifications', $details);
        $this->assertArrayNotHasKey('output_cap', $details);
    }

    public function testEmptyContentPassesThrough(): void
    {
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 5000);
        $outputCap = $this->outputCap($cfg);
        $processor = new OutputCapToolResultProcessor($outputCap, AttributeSerializerValidatorTestFactory::denormalizer(), $this->createStub(ToolPayloadStoreInterface::class), $this->createStub(DeferredToolCompletionRepositoryInterface::class));

        $result = new ToolResult(
            toolCallId: 'call-3',
            toolName: 'read',
            content: [],
            details: ['raw_result' => ''],
            isError: false,
        );

        $toolCall = new ToolCall(
            toolCallId: 'call-3',
            toolName: 'read',
            arguments: [],
            orderIndex: 2,
            runId: 'test-run',
        );

        $processed = $processor->process($result, $toolCall);

        // Returns unchanged.
        $this->assertSame([], $processed->content);
        $this->assertArrayHasKey('raw_result', \is_array($processed->details) ? $processed->details : []);
    }

    public function testSuccessfulForkHandoffBetweenDefaultAndDocCapStaysInline(): void
    {
        // Thesis: successful fork/subagent handoff reports use docCap (50k),
        // not defaultCap (20k), even though the tool call has no path argument.
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 20000, docCap: 50000);
        $outputCap = $this->outputCap($cfg);
        $processor = new OutputCapToolResultProcessor($outputCap, AttributeSerializerValidatorTestFactory::denormalizer(), $this->createStub(ToolPayloadStoreInterface::class), $this->createStub(DeferredToolCompletionRepositoryInterface::class));

        $handoff = str_repeat('H', 25000)."\n## Result\n";
        $this->assertGreaterThan(20000, u($handoff)->length());
        $this->assertLessThan(50000, u($handoff)->length());

        $result = new ToolResult(
            toolCallId: 'call-fork-1',
            toolName: 'fork',
            content: [['type' => 'text', 'text' => $handoff]],
            details: ['raw_result' => $handoff],
            isError: false,
        );
        $toolCall = new ToolCall(
            toolCallId: 'call-fork-1',
            toolName: 'fork',
            arguments: ['task' => 'do work'],
            orderIndex: 0,
            runId: 'test-run',
        );

        $processed = $processor->process($result, $toolCall);

        $this->assertSame($handoff, $processed->content[0]['text'] ?? null);
        $details = \is_array($processed->details) ? $processed->details : [];
        $this->assertArrayNotHasKey('model_notifications', $details);
        $this->assertArrayNotHasKey('output_cap', $details);
    }

    public function testSuccessfulSubagentHandoffBetweenDefaultAndDocCapStaysInline(): void
    {
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 20000, docCap: 50000);
        $outputCap = $this->outputCap($cfg);
        $processor = new OutputCapToolResultProcessor($outputCap, AttributeSerializerValidatorTestFactory::denormalizer(), $this->createStub(ToolPayloadStoreInterface::class), $this->createStub(DeferredToolCompletionRepositoryInterface::class));

        $handoff = str_repeat('S', 30000);
        $result = new ToolResult(
            toolCallId: 'call-sub-1',
            toolName: 'subagent',
            content: [['type' => 'text', 'text' => $handoff]],
            details: ['raw_result' => $handoff],
            isError: false,
        );
        $toolCall = new ToolCall(
            toolCallId: 'call-sub-1',
            toolName: 'subagent',
            arguments: ['prompt' => 'review'],
            orderIndex: 1,
            runId: 'test-run',
        );

        $processed = $processor->process($result, $toolCall);

        $this->assertSame($handoff, $processed->content[0]['text'] ?? null);
        $details = \is_array($processed->details) ? $processed->details : [];
        $this->assertArrayNotHasKey('model_notifications', $details);
    }

    public function testOrdinaryNoPathToolStillUsesDefaultCap(): void
    {
        // Thesis: non-report tools without a path still cap at defaultCap.
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 20000, docCap: 50000);
        $outputCap = $this->outputCap($cfg);
        $processor = new OutputCapToolResultProcessor($outputCap, AttributeSerializerValidatorTestFactory::denormalizer(), $this->createStub(ToolPayloadStoreInterface::class), $this->createStub(DeferredToolCompletionRepositoryInterface::class));

        $large = str_repeat('B', 25000);
        $result = new ToolResult(
            toolCallId: 'call-bash-cap',
            toolName: 'bash',
            content: [['type' => 'text', 'text' => $large]],
            details: ['raw_result' => $large],
            isError: false,
        );
        $toolCall = new ToolCall(
            toolCallId: 'call-bash-cap',
            toolName: 'bash',
            arguments: ['command' => 'cat big.log'],
            orderIndex: 2,
            runId: 'test-run',
        );

        $processed = $processor->process($result, $toolCall);

        $this->assertStringContainsString('bash completed', (string) ($processed->content[0]['text'] ?? ''));
        $details = \is_array($processed->details) ? $processed->details : [];
        $this->assertArrayHasKey('output_cap', $details);
        $this->assertSame(20000, $details['output_cap']['cap']);
        $this->assertTrue($details['output_cap']['capped']);
    }

    public function testSuccessfulCodeModeBetweenDefaultAndDocCapStaysInline(): void
    {
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 20000, docCap: 50000);
        $outputCap = $this->outputCap($cfg);
        $processor = new OutputCapToolResultProcessor($outputCap, AttributeSerializerValidatorTestFactory::denormalizer(), $this->createStub(ToolPayloadStoreInterface::class), $this->createStub(DeferredToolCompletionRepositoryInterface::class));

        $body = str_repeat('C', 25000)."\ncode_mode diagnostics\nstdout:\nout";
        $this->assertGreaterThan(20000, u($body)->length());
        $this->assertLessThan(50000, u($body)->length());

        $result = new ToolResult(
            toolCallId: 'call-code-mode-1',
            toolName: 'code_mode',
            content: [['type' => 'text', 'text' => $body]],
            details: ['raw_result' => $body],
            isError: false,
        );
        $toolCall = new ToolCall(
            toolCallId: 'call-code-mode-1',
            toolName: 'code_mode',
            arguments: ['script' => 'echo "out"; return "x";'],
            orderIndex: 3,
            runId: 'test-run',
        );

        $processed = $processor->process($result, $toolCall);

        $this->assertSame($body, $processed->content[0]['text'] ?? null);
        $details = \is_array($processed->details) ? $processed->details : [];
        $this->assertArrayNotHasKey('model_notifications', $details);
        $this->assertArrayNotHasKey('output_cap', $details);
    }

    private function outputCap(OutputCapConfig $config): OutputCap
    {
        return new OutputCap($config, new LockFactory(new FlockStore($this->tmpDir)), new NullLogger(), new ToolRuntime(new StackToolExecutionContextAccessor()));
    }
}

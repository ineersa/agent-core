<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\AgentMessageConverter;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ConversationHistoryConversion;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\CodingAgent\Config\OutputCapConfig;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tool\OutputCap;
use Ineersa\CodingAgent\Tool\OutputCapLlmTransformHook;
use Ineersa\CodingAgent\Tool\ToolRuntime;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * @covers \Ineersa\CodingAgent\Tool\OutputCapLlmTransformHook
 */
final class OutputCapLlmTransformHookTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = TestDirectoryIsolation::createOsTempDir('hatfield-output-cap-hook-test');
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            TestDirectoryIsolation::removeDirectory($this->tmpDir);
        }
    }

    /* ── Core capping: over-cap tool message ── */

    public function testOversizedToolMessageIsCapped(): void
    {
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 500);
        $cap = $this->outputCap($cfg);
        $hook = new OutputCapLlmTransformHook($cap, AttributeSerializerValidatorTestFactory::denormalizer());
        $converter = new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock(), denormalizer: AttributeSerializerValidatorTestFactory::serializer());

        $prefix = str_repeat('A', 250);
        $suffix = str_repeat('B', 250);
        $sentinel = 'SENTINEL_SHOULD_BE_HIDDEN_'.bin2hex(random_bytes(8));
        $largeText = $prefix."\n".$sentinel."\n".$suffix;

        $message = new AgentMessage(role: 'tool', content: [], toolCallId: 'call-1', toolName: 'some_tool', toolResponse: new ToolResult('call-1', 'some_tool', [['type' => 'text', 'text' => $largeText]]));

        $transformed = $hook->transformContext([$message], null, 'test-run');
        $messageBag = $converter->toMessageBag($transformed);

        $toolMessages = array_filter(
            $messageBag->getMessages(),
            static fn (object $m): bool => $m instanceof ToolCallMessage,
        );

        $this->assertCount(1, $toolMessages);

        $toolMsg = reset($toolMessages);
        $this->assertInstanceOf(ToolCallMessage::class, $toolMsg);

        $providerContent = $toolMsg->asText();
        $this->assertNotNull($providerContent);

        $this->assertStringContainsString('Output capped', $providerContent);
        $this->assertStringNotContainsString($sentinel, $providerContent);

        // The persisted file must contain the full sentinel.
        $this->assertDirectoryExists($cfg->storageDir);
        $files = glob($cfg->storageDir.'/run-'.hash('sha256', 'test-run').'/*.txt') ?: [];
        $this->assertNotEmpty($files, 'Expected at least one persisted file');

        $foundSentinel = false;
        foreach ($files as $file) {
            if (str_contains((string) file_get_contents($file), $sentinel)) {
                $foundSentinel = true;
                break;
            }
        }
        $this->assertTrue($foundSentinel, 'Persisted file must contain the full sentinel');
    }

    public function testStructuredOnlyToolMessageIsCappedWithoutLeakingTheMap(): void
    {
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 50));
        $hook = new OutputCapLlmTransformHook($cap, AttributeSerializerValidatorTestFactory::denormalizer());
        $message = new AgentMessage('tool', [], toolCallId: 'call', toolName: 'fixture', toolResponse: new ToolResult('call', 'fixture', [], structuredContent: ['value' => str_repeat('x', 100)]));

        [$transformed] = $hook->transformContext([$message], null, 'test-run');

        $this->assertNull($transformed->toolResponse->structuredContent);
        $this->assertStringContainsString('Output capped', $transformed->toolResponse->content[0]['text']);
    }

    public function testOnlyBoundedChildOmissionIsExemptFromLateCap(): void
    {
        $cap = $this->outputCap(new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 50, docCap: 50));
        $hook = new OutputCapLlmTransformHook($cap, AttributeSerializerValidatorTestFactory::denormalizer());
        $map = [
            'artifact_id' => 'agent_saved', 'agent_run_id' => 'child', 'status' => 'completed',
            'handoff' => null, 'handoff_omitted' => true, 'mode' => 'handoff',
        ];
        $valid = new AgentMessage('tool', [], toolCallId: 'valid', toolName: 'subagent', toolResponse: new ToolResult('valid', 'subagent', [], structuredContent: $map));
        $this->assertSame([$valid], $hook->transformContext([$valid], null, 'test-run'));

        foreach ([
            ['fixture', $map],
            ['subagent', array_replace($map, ['handoff' => 'Unexpected body'])],
            ['subagent', $map + ['extra' => 'Unexpected field']],
            ['subagent', $map + ['message' => str_repeat('x', 2048), 'retrieval_hint' => str_repeat('y', 2048)]],
        ] as $index => [$tool, $invalid]) {
            $message = new AgentMessage('tool', [], toolCallId: 'invalid-'.$index, toolName: $tool, toolResponse: new ToolResult('invalid-'.$index, $tool, [], structuredContent: $invalid));
            [$transformed] = $hook->transformContext([$message], null, 'test-run');
            $this->assertNull($transformed->toolResponse->structuredContent);
            $this->assertStringContainsString('Output capped', $transformed->toolResponse->content[0]['text']);
        }
    }

    /* ── Details fallback capping ── */

    public function testToolMessageWithEmptyTextButLargeDetailsIsCapped(): void
    {
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 500);
        $cap = $this->outputCap($cfg);
        $hook = new OutputCapLlmTransformHook($cap, AttributeSerializerValidatorTestFactory::denormalizer());
        $converter = new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock(), denormalizer: AttributeSerializerValidatorTestFactory::serializer());

        $sentinel = 'DETAILS_SENTINEL_'.bin2hex(random_bytes(8));
        $largeResult = str_repeat('X', 600).$sentinel;

        // Simulate a tool result where the text content is empty but
        // `details.raw_result` contains a huge string. This pattern
        // occurs when tools emit only structured details, leaving
        // AgentMessageNormalizer to embed raw_result in the JSON
        // text part, or when the text part is somehow empty and
        // AgentMessageConverter falls back to stringifying details.
        $message = new AgentMessage(role: 'tool', content: [], toolCallId: 'call-2', toolName: 'extension_tool', toolResponse: new ToolResult('call-2', 'extension_tool', [], details: ['raw_result' => $largeResult]));

        $transformed = $hook->transformContext([$message], null, 'test-run');
        $messageBag = $converter->toMessageBag($transformed);

        $toolMessages = array_filter(
            $messageBag->getMessages(),
            static fn (object $m): bool => $m instanceof ToolCallMessage,
        );

        $this->assertCount(1, $toolMessages);

        $toolMsg = reset($toolMessages);
        $providerContent = $toolMsg->asText();
        $this->assertNotNull($providerContent);

        $this->assertStringContainsString('Output capped', $providerContent);
        $this->assertStringNotContainsString($sentinel, $providerContent);
    }

    /* ── Small message passes through ── */

    public function testSmallToolMessageIsUnchanged(): void
    {
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 500);
        $cap = $this->outputCap($cfg);
        $hook = new OutputCapLlmTransformHook($cap, AttributeSerializerValidatorTestFactory::denormalizer());

        $smallText = 'Hello, tool!';

        $message = new AgentMessage(role: 'tool', content: [], toolCallId: 'call-3', toolName: 'safe_tool', toolResponse: new ToolResult('call-3', 'safe_tool', [['type' => 'text', 'text' => $smallText]]));

        $transformed = $hook->transformContext([$message], null, 'test-run');

        $this->assertCount(1, $transformed);
        $this->assertSame('tool', $transformed[0]->role);
        $this->assertSame($smallText, $transformed[0]->toolResponse->content[0]['text'] ?? '');
    }

    /* ── Non-tool messages are untouched ── */

    public function testNonToolMessagesAreUnchanged(): void
    {
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 10);
        $cap = $this->outputCap($cfg);
        $hook = new OutputCapLlmTransformHook($cap, AttributeSerializerValidatorTestFactory::denormalizer());

        $userMsg = new AgentMessage(
            role: 'user',
            content: [['type' => 'text', 'text' => str_repeat('U', 500)]],
        );

        $assistantMsg = new AgentMessage(
            role: 'assistant',
            content: [['type' => 'text', 'text' => str_repeat('A', 500)]],
        );

        $systemMsg = new AgentMessage(
            role: 'system',
            content: [['type' => 'text', 'text' => str_repeat('S', 500)]],
        );

        $transformed = $hook->transformContext([$userMsg, $assistantMsg, $systemMsg]);

        $this->assertCount(3, $transformed);
        $this->assertSame('user', $transformed[0]->role);
        $this->assertSame('assistant', $transformed[1]->role);
        $this->assertSame('system', $transformed[2]->role);

        // Content is unchanged — even though it's way over the 10-char cap
        $this->assertSame(str_repeat('U', 500), $transformed[0]->content[0]['text'] ?? '');
    }

    /* ── Preserves metadata fields ── */

    public function testMetadataFieldsArePreserved(): void
    {
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 500);
        $cap = $this->outputCap($cfg);
        $hook = new OutputCapLlmTransformHook($cap, AttributeSerializerValidatorTestFactory::denormalizer());

        $timestamp = new \DateTimeImmutable('2025-01-01 12:00:00');

        $message = new AgentMessage(role: 'tool', content: [], timestamp: $timestamp, name: 'tool-executor', toolCallId: 'call-meta', toolName: 'meta_tool', metadata: ['order_index' => 7], toolResponse: new ToolResult('call-meta', 'meta_tool', [['type' => 'text', 'text' => 'small']], details: ['raw_result' => 'meta content'], isError: true));

        $transformed = $hook->transformContext([$message], null, 'test-run');

        $this->assertCount(1, $transformed);
        $t = $transformed[0];

        $this->assertSame('tool', $t->role);
        $this->assertNotNull($t->timestamp);
        $this->assertSame($timestamp->getTimestamp(), $t->timestamp->getTimestamp());
        $this->assertSame('tool-executor', $t->name);
        $this->assertSame('call-meta', $t->toolCallId);
        $this->assertSame('meta_tool', $t->toolName);
        $this->assertSame(['raw_result' => 'meta content'], $t->toolResponse->details);
        $this->assertTrue($t->toolResponse->isError);
        $this->assertSame(['order_index' => 7], $t->metadata);
    }

    /* ── Image ref parts are preserved ── */

    public function testImageRefContentPartsArePreserved(): void
    {
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 500);
        $cap = $this->outputCap($cfg);
        $hook = new OutputCapLlmTransformHook($cap, AttributeSerializerValidatorTestFactory::denormalizer());

        $message = new AgentMessage(role: 'tool', content: [], toolCallId: 'call-img', toolName: 'view_image', toolResponse: new ToolResult('call-img', 'view_image', [
            ['type' => 'text', 'text' => 'tool result text'],
            [
                'type' => 'image_ref',
                'path' => '/tmp/test-image.jpg',
                'media_type' => 'image/jpeg',
                'width' => 800,
                'height' => 600,
                'bytes' => 12345,
            ],
        ]));

        $transformed = $hook->transformContext([$message], null, 'test-run');

        $this->assertCount(1, $transformed);
        $content = $transformed[0]->toolResponse->content;
        $this->assertCount(2, $content, 'Expected text + image_ref content parts');

        $types = array_column($content, 'type');
        $this->assertContains('text', $types);
        $this->assertContains('image_ref', $types);

        // Image ref data should be preserved
        foreach ($content as $part) {
            if (($part['type'] ?? '') === 'image_ref') {
                $this->assertSame('/tmp/test-image.jpg', $part['path']);
                $this->assertSame(800, $part['width']);
                $this->assertSame(600, $part['height']);
            }
        }
    }

    /* ── Multi-text parts combined ── */

    public function testMultipleTextPartsAreCombinedForCapping(): void
    {
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 500);
        $cap = $this->outputCap($cfg);
        $hook = new OutputCapLlmTransformHook($cap, AttributeSerializerValidatorTestFactory::denormalizer());

        // Each part individually small, but combined exceeds cap
        $sentinel = 'MULTI_PART_SENTINEL_'.bin2hex(random_bytes(8));

        $message = new AgentMessage(role: 'tool', content: [], toolCallId: 'call-multi', toolName: 'multi_part_tool', toolResponse: new ToolResult('call-multi', 'multi_part_tool', [
            ['type' => 'text', 'text' => str_repeat('P', 200)],
            ['type' => 'text', 'text' => str_repeat('Q', 200)],
            ['type' => 'text', 'text' => $sentinel],
            ['type' => 'text', 'text' => str_repeat('R', 150)],
        ]));

        $transformed = $hook->transformContext([$message], null, 'test-run');

        $this->assertCount(1, $transformed);
        // Content should be a single text part (combined and capped)
        $content = $transformed[0]->toolResponse->content;
        $this->assertCount(1, $content);
        $this->assertStringContainsString('Output capped', $content[0]['text'] ?? '');
        $this->assertStringNotContainsString($sentinel, $content[0]['text'] ?? '');
    }

    /* ── Empty tool message passes through ── */

    public function testEmptyToolMessagePassesThrough(): void
    {
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 10);
        $cap = $this->outputCap($cfg);
        $hook = new OutputCapLlmTransformHook($cap, AttributeSerializerValidatorTestFactory::denormalizer());

        $message = new AgentMessage(role: 'tool', content: [], toolCallId: 'call-empty', toolName: 'empty_tool', toolResponse: new ToolResult('call-empty', 'empty_tool', []));

        $transformed = $hook->transformContext([$message], null, 'test-run');

        $this->assertCount(1, $transformed);
        $this->assertSame($message, $transformed[0]);
    }

    /* ── Stable late-hook notification ID ── */

    /**
     * Test thesis: repeated late-hook transforms of the same oversized
     * AgentMessage must produce the same model_notification ID.  The previous
     * code hashed noticeText (which includes a random saved path), causing
     * every transform to create a new ID and duplicate TUI notification
     * blocks / events.  The fix uses original content hash instead.
     */
    public function testLateHookProducesStableNotificationIdOnRepeatTransform(): void
    {
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 100);
        $cap = $this->outputCap($cfg);
        $hook = new OutputCapLlmTransformHook($cap, AttributeSerializerValidatorTestFactory::denormalizer());

        $largeText = str_repeat('X', 500);

        $message = new AgentMessage(role: 'tool', content: [], toolCallId: 'call-stable', toolName: 'some_tool', toolResponse: new ToolResult('call-stable', 'some_tool', [['type' => 'text', 'text' => $largeText]]));

        $first = $hook->transformContext([$message], null, 'test-run');
        $second = $hook->transformContext([$message], null, 'test-run');

        $this->assertCount(1, $first);
        $this->assertCount(1, $second);

        $notifsA = \is_array($first[0]->metadata['model_notifications'] ?? null)
            ? $first[0]->metadata['model_notifications']
            : [];
        $notifsB = \is_array($second[0]->metadata['model_notifications'] ?? null)
            ? $second[0]->metadata['model_notifications']
            : [];

        $this->assertCount(1, $notifsA);
        $this->assertCount(1, $notifsB);

        $this->assertSame($notifsA[0]['id'], $notifsB[0]['id'],
            'Repeated late-hook transforms must produce the same notification ID');

        // Saved paths differ (each invocation persists to a new random file)
        // but the notification identity is stable.
        $this->assertNotSame(
            $notifsA[0]['metadata']['saved_path'] ?? null,
            $notifsB[0]['metadata']['saved_path'] ?? null,
            'Sanity: saved paths should differ across invocations',
        );
    }

    /* ── Read-tool late hook produces original-path guidance ── */

    /**
     * Test thesis: when the late defense-in-depth hook caps a read-tool
     * AgentMessage, the notice must guide follow-up reads to the ORIGINAL
     * file path (not the saved output-cap artifact).  Reading the saved
     * artifact with the read tool adds presentation noise; guide follow-up reads to the original path.
     */
    public function testLateHookReadNoticeUsesOriginalPathNotSavedArtifact(): void
    {
        $cfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: 50);
        $outputCap = $this->outputCap($cfg);
        $hook = new OutputCapLlmTransformHook($outputCap, AttributeSerializerValidatorTestFactory::denormalizer());
        $converter = new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock(), denormalizer: AttributeSerializerValidatorTestFactory::serializer());

        $sentinel = 'READ_SENTINEL_'.bin2hex(random_bytes(8));
        $largeText = str_repeat('R', 200)."\n".$sentinel;

        $message = new AgentMessage(
            role: 'tool', content: [], toolCallId: 'call-read-late', toolName: 'read',
            metadata: ['arguments' => ['path' => './src/file.php', 'offset' => 42]],
            toolResponse: new ToolResult('call-read-late', 'read', [['type' => 'text', 'text' => $largeText]], details: ['arguments' => ['path' => './untrusted', 'offset' => 99]]),
        );

        $transformed = $hook->transformContext([$message], null, 'test-run');
        $messageBag = $converter->toMessageBag($transformed);

        $toolMessages = array_filter(
            $messageBag->getMessages(),
            static fn (object $m): bool => $m instanceof ToolCallMessage,
        );
        $this->assertCount(1, $toolMessages);

        $toolMsg = reset($toolMessages);
        $providerContent = $toolMsg->asText();
        $this->assertNotNull($providerContent);

        // Must cap.
        $this->assertStringContainsString('Output capped', $providerContent);
        $this->assertStringNotContainsString($sentinel, $providerContent);
        $providerContent = json_decode($providerContent, true, flags: \JSON_THROW_ON_ERROR)['content'][0]['text'];

        // Must reference original file, NOT saved artifact via read.
        $this->assertStringNotContainsString('./untrusted', $providerContent);
        $this->assertStringContainsString('./src/file.php', $providerContent,
            'Late-hook read notice must reference original file path');
        $this->assertStringContainsString('read(path:', $providerContent);
        $this->assertStringContainsString('offset: 42', $providerContent,
            'Late-hook read notice must use original offset');
        $this->assertStringContainsString('limit: 200', $providerContent);
        $this->assertStringNotContainsString('head -200', $providerContent,
            'Late-hook read notice must NOT suggest shell head (generic path)');

        // The notification text in metadata should match what was sent to provider.
        $notifications = \is_array($transformed[0]->metadata['model_notifications'] ?? null)
            ? $transformed[0]->metadata['model_notifications']
            : [];
        $this->assertCount(1, $notifications);
        $this->assertStringContainsString('./src/file.php', $notifications[0]['text']);
        $this->assertStringContainsString('offset: 42', $notifications[0]['text']);
    }

    public function testEmptyContentDoesNotCopyResponseDataIntoMessageText(): void
    {
        $normalizer = new AgentMessageNormalizer();
        $response = new ToolResult('call-empty-content', 'read', [], details: ['diagnostic' => str_repeat('Z', 1000)]);
        $result = new ToolCallResult('r1', 1, 's1', 1, 'ik1', 'call-empty-content', 0, $response);

        $message = $normalizer->toolMessage($result);

        // Embedding the response in message text duplicates its payload and triggers false late capping.
        $this->assertSame([], $message->content);
        $this->assertNull($message->details);
        $this->assertSame($response, $message->toolResponse);
    }

    /* ── Helpers ── */
    private function outputCap(OutputCapConfig $config): OutputCap
    {
        return new OutputCap($config, new LockFactory(new FlockStore($this->tmpDir)), new NullLogger(), new ToolRuntime(new StackToolExecutionContextAccessor()));
    }
}

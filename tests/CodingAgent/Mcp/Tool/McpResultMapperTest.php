<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Tool;

use Ineersa\AgentCore\Application\Handler\ToolCallResultFactory;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Message\MessageContentText;
use Ineersa\AgentCore\Domain\Message\ToolResultType;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\AgentMessageConverter;
use Ineersa\CodingAgent\Config\ImageToolConfig;
use Ineersa\CodingAgent\Mcp\Tool\McpResultMapper;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionToolPayloadStore;
use Ineersa\CodingAgent\Tests\Support\McpResultMapperFixture;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class McpResultMapperTest extends IsolatedKernelTestCase
{
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aB1kAAAAASUVORK5CYII=';

    public function testValidatesOriginalJsonBeforeNormalizingCompleteEnvelope(): void
    {
        $raw = ['content' => [], 'isError' => false, 'structuredContent' => (object) ['empty' => new \stdClass(), 'list' => [], 'numeric' => (object) ['0' => 'zero']], '_meta' => ['private' => true]];
        $schema = ['type' => 'object', 'properties' => [
            'empty' => ['const' => new \stdClass()],
            'list' => ['const' => []],
            'numeric' => ['type' => 'object'],
        ]];
        $result = $this->mapper()->map($raw, $this->context(), $schema);
        $this->assertSame(['content' => [], 'isError' => false, 'structuredContent' => ['empty' => [], 'list' => [], 'numeric' => ['zero']]], $result->structuredContent);
        $this->assertSame('{"empty":{},"list":[],"numeric":{"0":"zero"}}', MessageContentText::join($result->content, textPartsOnly: true));
    }

    #[DataProvider('fallbacks')]
    public function testFallbackUsesServerValueNotEnvelope(array $raw, string $expected): void
    {
        $result = $this->mapper()->map($raw, $this->context());
        $this->assertSame($expected, MessageContentText::join($result->content, textPartsOnly: true));
        $this->assertSame($raw['isError'], $result->isError);
    }

    public static function fallbacks(): iterable
    {
        yield 'empty blocks and explicit null' => [['content' => [], 'isError' => false, 'structuredContent' => null], 'null'];
        yield 'empty text block and empty list' => [['content' => [['type' => 'text', 'text' => '']], 'isError' => false, 'structuredContent' => []], '[]'];
        yield 'true empty success' => [['content' => [], 'isError' => false], 'fixture completed'];
        yield 'structured-only error' => [['content' => [], 'isError' => true, 'structuredContent' => (object) ['reason' => 'missing']], '{"reason":"missing"}'];
        yield 'true empty error' => [['content' => [], 'isError' => true], 'MCP tool returned an error (no detail available).'];
    }

    #[DataProvider('invalidSchemas')]
    public function testRejectsInvalidOutputWithoutExposingPayloadOrSchema(array $schema, string $message): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage($message);
        $this->mapper()->map(['content' => [], 'isError' => false, 'structuredContent' => (object) ['secret' => [], 'value' => 'private payload']], $this->context(), $schema);
    }

    public static function invalidSchemas(): iterable
    {
        yield 'shape mismatch' => [['properties' => ['secret' => ['const' => new \stdClass()]]], 'MCP structured content does not match the declared output schema.'];
        yield 'unresolvable schema' => [['$ref' => '#/$defs/private-missing-definition'], 'MCP declared output schema could not be applied.'];
    }

    public function testReportedErrorIsDataAndKeepsAllItsText(): void
    {
        $raw = ['content' => [['type' => 'text', 'text' => str_repeat('詳細', 600)], ['type' => 'text', 'text' => 'Last detail']], 'isError' => true, 'structuredContent' => []];
        $result = $this->mapper()->map($raw, $this->context(), ['type' => 'object']);
        $this->assertTrue($result->isError);
        $this->assertSame($raw, $result->structuredContent);
        $this->assertSame($raw['content'], $result->content);
        $this->assertSame('call', $result->toolCallId);
        $this->assertSame('fixture', $result->toolName);
    }

    public function testTextResourcesAndRedactedLinksHaveNativeText(): void
    {
        $raw = ['content' => [
            ['type' => 'text', 'text' => 'First'],
            ['type' => 'resource', 'resource' => ['uri' => 'file:///readme.md', 'text' => 'Resource body']],
            ['type' => 'resource_link', 'uri' => 'https://user:pass@example.test:8080/path?token=secret#credential'],
            ['type' => 'resource_link', 'uri' => 'https://example.test:notaport/path'],
            ['type' => 'resource_link', 'uri' => 'file:///readme.md'],
            ['type' => 'resource_link', 'uri' => 'DATA:application/octet-stream;base64,YmluYXJ5'],
        ], 'isError' => false];
        $result = $this->mapper()->map($raw, $this->context());
        $this->assertSame("First\nResource body\n[MCP resource: https://example.test:8080/path]\n[MCP resource: unknown]\n[MCP resource: file:///readme.md]\n[MCP resource: data URI]", MessageContentText::join($result->content, textPartsOnly: true));
        $this->assertSame($raw, $result->structuredContent);
    }

    public function testBinaryAttachmentsUseDecodedBytesAndDoNotExposeBase64AsText(): void
    {
        [$store, $run] = $this->storage();
        $raw = ['content' => [
            ['type' => 'audio', 'data' => base64_encode("a\x00udio"), 'mimeType' => ' Audio/WebM ; codecs=opus'],
            ['type' => 'resource', 'resource' => ['uri' => 'file:///blob', 'blob' => base64_encode("\xffblob"), 'mimeType' => 'application/x-unknown-fixture']],
            ['type' => 'image', 'data' => '!not-base64!', 'mimeType' => 'image/png'],
        ], 'isError' => false];
        $result = McpResultMapperFixture::create($store)->map($raw, $this->context($run));
        $attachments = $result->details['raw_result']['attachments'];
        $this->assertCount(2, $attachments);
        $this->assertCount(2, $store->attachmentReferences($run, 'owner'));
        $this->assertSame([], $store->attachmentReferences($run, 'call'));
        $this->assertStringEndsWith('.weba', $attachments[0]['path']);
        $this->assertStringEndsWith('.bin', $attachments[1]['path']);
        $this->assertSame("a\x00udio", file_get_contents($attachments[0]['path']));
        $this->assertSame("\xffblob", file_get_contents($attachments[1]['path']));
        $text = MessageContentText::join($result->content, textPartsOnly: true);
        $this->assertStringContainsString($attachments[0]['path'].' (audio/webm, 6 bytes)', $text);
        $this->assertStringContainsString($attachments[1]['path'].' (application/x-unknown-fixture, 5 bytes)', $text);
        $this->assertStringContainsString('[MCP image block failed: invalid base64]', $text);
        $this->assertStringNotContainsString($raw['content'][0]['data'], $text);
        $this->assertStringNotContainsString($raw['content'][1]['resource']['blob'], $text);
        $this->assertStringNotContainsString('!not-base64!', $text);
        $this->assertSame(['content' => [
            ['type' => 'audio', 'mimeType' => ' Audio/WebM ; codecs=opus', 'path' => $attachments[0]['path'], 'bytes' => 6],
            ['type' => 'resource', 'resource' => ['uri' => 'file:///blob', 'mimeType' => 'application/x-unknown-fixture', 'path' => $attachments[1]['path'], 'bytes' => 5]],
            ['type' => 'text', 'text' => '[MCP image block failed: invalid base64]'],
        ], 'isError' => false], $result->structuredContent);
        $this->assertPersistedWithoutBinary($store, $run, $result, [$raw['content'][0]['data'], $raw['content'][1]['resource']['blob'], '!not-base64!']);
        $message = new AgentMessage('tool', $result->content, toolCallId: $result->toolCallId, toolName: $result->toolName, details: $result->details, structuredContent: $result->structuredContent);
        $wire = self::getContainer()->get(AgentMessageConverter::class)->toMessageBagForTarget([$message], 'target')->getMessages()[0];
        $this->assertSame($text, $wire->asText());
    }

    public function testDetectsImageFromBytesAndReturnsAnImageRef(): void
    {
        [$store, $run] = $this->storage();
        $raw = ['content' => [['type' => 'image', 'data' => self::PNG, 'mimeType' => 'image/jpeg']], 'isError' => false];
        $result = McpResultMapperFixture::create($store)->map($raw, $this->context($run));
        $image = $result->content[1];
        $this->assertSame(ToolResultType::IMAGE_REF, $image['type']);
        $this->assertSame([1, 1], [$image['width'], $image['height']]);
        $this->assertSame('image/png', $image['media_type']);
        $this->assertStringEndsWith('.png', $image['path']);
        $this->assertSame(base64_decode(self::PNG), file_get_contents($image['path']));
        $this->assertSame([$image], $result->details['raw_result']['attachment_refs']);
        $this->assertSame(['content' => [['type' => 'image', 'mimeType' => 'image/jpeg', 'path' => $image['path'], 'bytes' => \strlen(base64_decode(self::PNG))]], 'isError' => false], $result->structuredContent);
        $this->assertPersistedWithoutBinary($store, $run, $result, [self::PNG]);
        $this->assertStringNotContainsString(self::PNG, MessageContentText::join($result->content, textPartsOnly: true));
    }

    #[DataProvider('unattachedImages')]
    public function testUnattachedImageKeepsItsSourceAndExplainsWhy(string $encoded, ImageToolConfig $config, string $reason): void
    {
        [$store, $run] = $this->storage();
        $result = McpResultMapperFixture::create($store, $config)->map(['content' => [['type' => 'image', 'data' => $encoded, 'mimeType' => 'image/png']], 'isError' => false], $this->context($run));
        $this->assertCount(1, $result->content);
        $this->assertStringContainsString($reason, $result->content[0]['text']);
        $this->assertSame([], $result->details['raw_result']['attachment_refs']);
        $this->assertSame(base64_decode($encoded), file_get_contents($result->details['raw_result']['attachments'][0]['path']));
    }

    public static function unattachedImages(): iterable
    {
        yield 'unsupported' => [base64_encode('plain text'), new ImageToolConfig(), 'text/plain, 10 bytes); unsupported or invalid image'];
        yield 'too many bytes' => [self::PNG, new ImageToolConfig(maxBytes: 8), 'exceeds maximum allowed size of 8 bytes'];
        yield 'too large' => [self::PNG, new ImageToolConfig(maxWidth: 0), 'dimensions 1x1 exceed maximum allowed 0x2000'];
    }

    /** @param list<string> $encoded */
    private function assertPersistedWithoutBinary(SessionToolPayloadStore $store, string $run, ToolResult $result, array $encoded): void
    {
        $canonical = ToolCallResultFactory::fromExecuteToolCallAndToolResult(new ExecuteToolCall($run, 1, 'step', 1, 'key', 'call', 'fixture', [], 0), $result);
        $reference = $store->publish($canonical);
        $this->assertSame($result->structuredContent, $store->read($reference)->result['structuredContent']);
        $sessionBase = self::getContainer()->get(HatfieldSessionStore::class)->resolveSessionsBasePath();
        $serialized = file_get_contents($sessionBase.'/'.$run.'/runtime/tool-payloads/'.hash('sha256', 'call').'/'.$reference->sha256.'.json');
        foreach ($encoded as $payload) {
            $this->assertStringNotContainsString($payload, $serialized);
        }
    }

    private function context(string $run = 'run'): ToolContext
    {
        return new ToolContext($run, 1, 'call', 'fixture', new NullCancellationToken(), null, attachmentOwnerToolCallId: 'owner');
    }

    private function mapper(): McpResultMapper
    {
        return McpResultMapperFixture::create($this->createStub(ToolPayloadStoreInterface::class));
    }

    /** @return array{SessionToolPayloadStore, string} */
    private function storage(): array
    {
        $container = self::getContainer();

        return [$container->get(SessionToolPayloadStore::class), $container->get(HatfieldSessionStore::class)->createSession('MCP attachments')];
    }
}

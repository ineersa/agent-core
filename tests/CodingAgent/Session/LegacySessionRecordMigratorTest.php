<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session;

use Ineersa\AgentCore\Application\Tool\ToolResponseRegistry;
use Ineersa\AgentCore\Infrastructure\Serialization\AgentMessageStorageNormalizer;
use Ineersa\AgentCore\Infrastructure\Serialization\ToolCallResultNormalizer;
use Ineersa\AgentCore\Infrastructure\Serialization\ToolResponseNormalizer;
use Ineersa\CodingAgent\Mcp\Tool\McpToolResponseAdapter;
use Ineersa\CodingAgent\Session\LegacySessionRecordMigrator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Serializer;

final class LegacySessionRecordMigratorTest extends TestCase
{
    public function testConvertsNativeAndMarkedMcpHistory(): void
    {
        $adapter = new McpToolResponseAdapter();
        $registry = new ToolResponseRegistry([$adapter]);
        $responses = new ToolResponseNormalizer($registry);
        $serializer = new Serializer([new ToolCallResultNormalizer($registry, $responses), new AgentMessageStorageNormalizer($registry, $responses)]);
        $migration = new LegacySessionRecordMigrator($serializer, $adapter);
        $native = $migration->migrate(json_decode('{"schema_version":"1.0","run_id":"run","turn_no":1,"seq":3,"type":"tool_execution_end","payload":{"tool_result":{"run_id":"run","turn_no":1,"step_id":"step","attempt":1,"idempotency_key":"key","tool_call_id":"call","order_index":0,"is_error":false,"result":{"tool_name":"tool","content":[],"structuredContent":null}}}}', flags: \JSON_THROW_ON_ERROR));
        $this->assertSame('2.0', $native->schema_version);
        $this->assertSame(3, $native->seq);
        $this->assertArrayHasKey('structuredContent', $native->payload->tool_result['result']);
        $this->assertNull($native->payload->tool_result['result']['structuredContent']);

        $message = (object) ['role' => 'tool', 'tool_call_id' => 'call', 'tool_name' => 'mcp', 'content' => [(object) ['type' => 'text', 'text' => '{"content":[{"type":"text","text":"hello","annotations":{"audience":["user"]}}],"isError":false,"structuredContent":{"map":{},"list":[]}}']], 'details' => (object) ['details' => (object) ['serialized_tool_response' => true]]];
        $message->details->tool_name = 'mcp';
        $message->details->content = $message->content;
        $record = (object) ['schema_version' => '1.0', 'run_id' => 'run', 'turn_no' => 0, 'seq' => 1, 'type' => 'run_started', 'payload' => (object) ['payload' => (object) ['messages' => [$message]], 'untouched' => new \stdClass()]];
        $migrated = $migration->migrate($record);
        $stored = $migrated->payload->payload->messages[0];
        $this->assertArrayNotHasKey('content', $stored);
        $this->assertInstanceOf(\stdClass::class, $stored['tool_response']['structuredContent']->map);
        $this->assertSame([], $stored['tool_response']['structuredContent']->list);
        $this->assertSame(['user'], $stored['tool_response']['content'][0]['annotations']['audience']);
        $this->assertInstanceOf(\stdClass::class, $migrated->payload->untouched);
    }

    public function testPromotesOnlyProvenRedundantNativeRepresentations(): void
    {
        $adapter = new McpToolResponseAdapter();
        $registry = new ToolResponseRegistry([$adapter]);
        $migration = new LegacySessionRecordMigrator(new Serializer([new AgentMessageStorageNormalizer($registry, new ToolResponseNormalizer($registry))]), $adapter);
        $ref = ['type' => 'image_ref', 'path' => '/retained/image.png'];
        foreach ([
            [42, '42', [], [], false, true, 42, []],
            [[1, 2], '[1,2]', [], [], false, true, [1, 2], []],
            [null, '', [], [], false, true, null, []],
            [42, '42', ['structuredContent' => null], [], false, true, null, [['type' => 'text', 'text' => '42']]],
            [42, '42', [], ['output_cap' => ['capped' => true]], false, false, null, [['type' => 'text', 'text' => '42']]],
            [[1, 2], 'Original error', [], ['retryable' => false], true, false, null, [['type' => 'text', 'text' => 'Original error']]],
            [['attachment_refs' => [$ref]], 'Image available', [], [], false, false, null, [['type' => 'text', 'text' => 'Image available'], $ref]],
        ] as [$raw, $text, $fields, $metadata, $error, $hasStructured, $structured, $content]) {
            $legacy = ['role' => 'tool', 'tool_call_id' => 'call', 'tool_name' => 'native', 'content' => [['type' => 'text', 'text' => $text]], 'details' => ['raw_result' => $raw] + $metadata, 'is_error' => $error] + $fields;
            $event = ['schema_version' => '1.0', 'run_id' => 'run', 'turn_no' => 1, 'seq' => 2, 'type' => 'context_refreshed', 'payload' => ['messages' => [$legacy]]];
            $response = $migration->migrate(json_decode(json_encode($event, \JSON_THROW_ON_ERROR), flags: \JSON_THROW_ON_ERROR))->payload->messages[0]['tool_response'];
            $this->assertSame($metadata, $response['details']);
            $this->assertSame($hasStructured, \array_key_exists('structuredContent', $response));
            $this->assertSame($structured, $response['structuredContent'] ?? null);
            $this->assertSame($content, $response['content']);
            $this->assertSame($error, $response['isError']);
        }
    }
}

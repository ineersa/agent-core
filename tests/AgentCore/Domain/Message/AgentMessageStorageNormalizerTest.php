<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Domain\Message;

use Ineersa\AgentCore\Application\Tool\ToolResponseRegistry;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Infrastructure\Serialization\AgentMessageStorageNormalizer;
use Ineersa\AgentCore\Infrastructure\Serialization\ToolResponseNormalizer;
use Ineersa\CodingAgent\Mcp\Tool\McpToolResponseAdapter;
use Mcp\Schema\Result\CallToolResult;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Serializer;

final class AgentMessageStorageNormalizerTest extends TestCase
{
    public function testStoresOneTypedResponsePerToolMessage(): void
    {
        $registry = new ToolResponseRegistry([new McpToolResponseAdapter()]);
        $serializer = new Serializer([new AgentMessageStorageNormalizer($registry, new ToolResponseNormalizer($registry))], [new JsonEncoder()]);
        foreach ([new CallToolResult([]), new CallToolResult([], structuredContent: null), new CallToolResult([], structuredContent: (object) ['map' => new \stdClass(), 'list' => []]), new ToolResult('call', 'test', [], structuredContent: 42)] as $response) {
            $message = new AgentMessage('tool', [], toolCallId: 'call', toolName: 'test', toolResponse: $response);
            $json = $serializer->serialize($message, 'json');
            $data = $serializer->decode($json, 'json');
            $this->assertArrayHasKey('tool_response', $data);
            $this->assertArrayNotHasKey('content', $data);
            $this->assertArrayNotHasKey('details', $data);
            $this->assertArrayNotHasKey('is_error', $data);
            $hydrated = $serializer->deserialize($json, AgentMessage::class, 'json', ['json_decode_associative' => false]);
            $this->assertSame($json, $serializer->serialize($hydrated, 'json'));
        }
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Tool;

use Ineersa\AgentCore\Application\Tool\ToolResponseRegistry;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Infrastructure\Serialization\ToolResponseNormalizer;
use Ineersa\CodingAgent\Mcp\Tool\McpToolResponseAdapter;
use Mcp\Schema\Result\CallToolResult;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Serializer;

final class McpToolResponseAdapterTest extends TestCase
{
    public function testReceivedResponseSurvivesJsonBoundaryWithoutLosingShape(): void
    {
        $registry = new ToolResponseRegistry([new McpToolResponseAdapter()]);
        $normalizer = new ToolResponseNormalizer($registry);
        $serializer = new Serializer([$normalizer], [new JsonEncoder()]);
        $fields = [
            'content' => [
                ['type' => 'text', 'text' => 'Original diagnostic', 'annotations' => ['audience' => ['user'], 'priority' => 0.5]],
                ['type' => 'resource', 'resource' => ['uri' => 'test://resource', 'text' => 'resource', '_meta' => ['empty' => new \stdClass()]]],
            ],
            'isError' => true,
            '_meta' => ['example/trace' => (object) ['object' => new \stdClass(), 'list' => []]],
        ];

        foreach ([[], ['structuredContent' => null], ['structuredContent' => (object) ['object' => new \stdClass(), 'list' => []]]] as $structured) {
            $received = CallToolResult::fromArray($fields + $structured);
            $this->assertTrue($registry->isError($received));
            $type = $registry->responseType($received);
            $this->assertSame('mcp.call_tool_result', $type);
            $json = $serializer->serialize($received, 'json');
            $this->assertSame($serializer->encode($received, 'json'), $json);
            $decoded = $serializer->decode($json, 'json', ['json_decode_associative' => false]);
            $hydrated = $serializer->denormalize($decoded, $registry->responseClass($type));
            $this->assertInstanceOf(CallToolResult::class, $hydrated);
            $this->assertSame($received->hasStructuredContent(), $hydrated->hasStructuredContent());
            $this->assertSame($json, $serializer->serialize($hydrated, 'json'));
        }
    }

    public function testSdkResponseDoesNotInheritNativeDepthBudget(): void
    {
        $registry = new ToolResponseRegistry([new McpToolResponseAdapter()]);
        $normalizer = new ToolResponseNormalizer($registry);
        $serializer = new Serializer([$normalizer], [new JsonEncoder()]);
        $tree = [];
        for ($depth = 0; $depth < 80; ++$depth) {
            $tree = [$tree];
        }
        $received = new CallToolResult([], structuredContent: $tree);
        $json = $serializer->serialize($received, 'json');
        $this->assertSame($serializer->encode($received, 'json'), $json);
        $this->assertSame($json, $serializer->serialize($serializer->deserialize($json, CallToolResult::class, 'json', ['json_decode_associative' => false]), 'json'));
        $this->expectException(\UnexpectedValueException::class);
        $normalizer->normalize(new ToolResult('call', 'tool', [], structuredContent: $tree));
    }

    public function testNativeResultPreservesPresenceAndRecovery(): void
    {
        $registry = new ToolResponseRegistry([]);
        $normalizer = new ToolResponseNormalizer($registry);
        $serializer = new Serializer([$normalizer]);
        foreach ([false, true] as $present) {
            $response = new ToolResult('call', 'tool', [], ['hint' => 'retry', 'retryable' => true], true, explicitNullStructuredContent: $present);
            $this->assertTrue($registry->isError($response));
            $this->assertSame('native', $registry->responseType($response));
            $normalized = $serializer->normalize($response);
            $this->assertSame($present, \array_key_exists('structuredContent', $normalized));
            $this->assertEquals($response, $serializer->denormalize($normalized, $registry->responseClass('native')));
        }
    }

    public function testUnregisteredSerializableIsNotAResponse(): void
    {
        $registry = new ToolResponseRegistry([new McpToolResponseAdapter()]);
        $normalizer = new ToolResponseNormalizer($registry);
        $unknown = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                self::unexpected();
            }

            private static function unexpected(): never
            {
                throw new \LogicException('Unknown serialization hook must not be called.');
            }
        };
        $this->assertFalse($normalizer->supportsNormalization($unknown));
        $this->expectException(\InvalidArgumentException::class);
        $registry->responseType($unknown);
    }

    public function testUnregisteredObjectInsideSdkResultIsRejected(): void
    {
        $registry = new ToolResponseRegistry([new McpToolResponseAdapter()]);
        $normalizer = new ToolResponseNormalizer($registry);
        $this->expectException(\UnexpectedValueException::class);
        $normalizer->normalize(new CallToolResult([], structuredContent: new \DateTimeImmutable()));
    }
}

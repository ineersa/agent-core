<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Application\Pipeline;

use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Tool\ToolResponseRegistry;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Infrastructure\Serialization\ToolCallResultNormalizer;
use Ineersa\AgentCore\Infrastructure\Serialization\ToolResponseJsonDocument;
use Ineersa\AgentCore\Infrastructure\Serialization\ToolResponseNormalizer;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\CodingAgent\Mcp\Tool\McpToolResponseAdapter;
use Mcp\Schema\Result\CallToolResult;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Serializer;

final class ToolExecutionEndPayloadCodecTest extends TestCase
{
    public function testRoundTripsSdkResponseThroughJson(): void
    {
        $registry = new ToolResponseRegistry([new McpToolResponseAdapter()]);
        $serializer = new Serializer([new ToolCallResultNormalizer($registry, new ToolResponseNormalizer($registry))], [new JsonEncoder()]);
        $codec = new ToolExecutionEndPayloadCodec($serializer);
        $tree = (object) ['empty' => new \stdClass(), 'list' => []];
        for ($depth = 0; $depth < 80; ++$depth) {
            $tree = (object) ['nested' => $tree];
        }
        foreach ([null, $tree] as $structured) {
            $sdk = CallToolResult::fromArray(['content' => [['type' => 'text', 'text' => 'Original', 'annotations' => ['priority' => 0.5]]], '_meta' => ['tree' => $tree], 'isError' => true, 'structuredContent' => $structured]);
            $result = new ToolCallResult('run', 3, 'step', 2, 'key', 'call', 4, $sdk, true, toolName: 'inspect', arguments: ['key' => 9]);
            $json = $serializer->encode($codec->toEventPayload($result), 'json');
            $payload = ToolResponseJsonDocument::schemaArrays($serializer->decode($json, 'json', ['json_decode_associative' => false]));
            $decoded = $codec->fromEventPayload($payload);
            $this->assertSame('inspect', $decoded->toolName);
            $this->assertSame(['key' => 9], $decoded->arguments);
            $this->assertTrue($decoded->isError);
            $this->assertInstanceOf(CallToolResult::class, $decoded->result);
            $this->assertTrue($decoded->result->hasStructuredContent());
            $this->assertSame($serializer->encode($sdk, 'json'), $serializer->encode($decoded->result, 'json'));
        }
    }

    public function testRejectsMissingCanonicalToolResultPayload(): void
    {
        [$serializer] = AttributeSerializerValidatorTestFactory::create(withBackedEnumNormalizer: true);
        $codec = new ToolExecutionEndPayloadCodec($serializer);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('ToolExecutionEnd payload must contain an array tool_result.');

        $codec->fromEventPayload([]);
    }

    public function testRejectsPartialEnvelopeWithFieldDiagnostic(): void
    {
        $codec = new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer());

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Tool call result [run_id]: This field is missing.');
        $codec->fromEventPayload(['tool_result' => ['tool_call_id' => 'call']]);
    }
}

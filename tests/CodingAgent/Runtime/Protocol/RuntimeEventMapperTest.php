<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Protocol;

use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class RuntimeEventMapperTest extends TestCase
{
    public function testToolFailureProjectsMetadataOnlyRecoveryHint(): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $codec = new ToolExecutionEndPayloadCodec($serializer);
        $mapper = new RuntimeEventMapper(new EventDispatcher(), $codec, $serializer);
        $result = new ToolCallResult('run', 1, 'step', 1, 'key', 'call', 0, new ToolResult('call', 'unknown', [['type' => 'text', 'text' => 'Original diagnostic']], details: ['hint' => 'Retry when the service is available.', 'retryable' => true], isError: true), isError: true);

        $event = $mapper->toRuntimeEvent(new RunEvent('run', 4, 1, RunEventTypeEnum::ToolExecutionEnd->value, $codec->toEventPayload($result)));

        $this->assertNotNull($event);
        $this->assertSame(RuntimeEventTypeEnum::ToolExecutionFailed->value, $event->type);
        $this->assertTrue($event->payload['is_error']);
        $this->assertSame($result->result->content, $event->payload['result']);
        $this->assertTrue($event->payload['result_is_content']);
        $this->assertSame(['hint' => 'Retry when the service is available.', 'retryable' => true], $event->payload['recovery']);
    }

    public function testToolFailureProjectsRetryabilityWithoutHint(): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $codec = new ToolExecutionEndPayloadCodec($serializer);
        $mapper = new RuntimeEventMapper(new EventDispatcher(), $codec, $serializer);
        $result = new ToolCallResult('run', 1, 'step', 1, 'key', 'call', 0, new ToolResult('call', 'unknown', [['type' => 'text', 'text' => 'Original diagnostic']], details: ['retryable' => true], isError: true), isError: true);

        $event = $mapper->toRuntimeEvent(new RunEvent('run', 4, 1, RunEventTypeEnum::ToolExecutionEnd->value, $codec->toEventPayload($result)));

        $this->assertNotNull($event);
        $this->assertSame(RuntimeEventTypeEnum::ToolExecutionFailed->value, $event->type);
        $this->assertTrue($event->payload['is_error']);
        $this->assertSame($result->result->content, $event->payload['result']);
        $this->assertTrue($event->payload['result_is_content']);
        $this->assertSame(['retryable' => true], $event->payload['recovery']);
    }

    public function testToolExecutionEndSelectsPresentEmptyStructuredPayloadOverContent(): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $codec = new ToolExecutionEndPayloadCodec($serializer);
        $mapper = new RuntimeEventMapper(new EventDispatcher(), $codec, $serializer);
        $result = new ToolCallResult('run', 1, 'step', 1, 'key', 'call-1', 0, new ToolResult('call-1', 'unknown', [
            ['type' => 'text', 'text' => 'first'],
            ['type' => 'thinking', 'text' => 'hidden'],
            ['type' => 'text', 'text' => ''],
            ['type' => 'text', 'text' => 'last'],
        ], structuredContent: []));

        $event = $mapper->toRuntimeEvent(new RunEvent('run', 4, 1, RunEventTypeEnum::ToolExecutionEnd->value, $codec->toEventPayload($result)));

        $this->assertNotNull($event);
        $this->assertSame(RuntimeEventTypeEnum::ToolExecutionCompleted->value, $event->type);
        $this->assertSame([], $event->payload['result']);
        $this->assertFalse($event->payload['result_is_content']);
        $this->assertArrayNotHasKey('structuredContent', $event->payload);
    }
}

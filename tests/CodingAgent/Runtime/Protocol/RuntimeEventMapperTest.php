<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Protocol;

use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class RuntimeEventMapperTest extends TestCase
{
    public function testToolExecutionEndCarriesModelFacingTextPartsJoinedWithNewlines(): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $codec = new ToolExecutionEndPayloadCodec($serializer);
        $mapper = new RuntimeEventMapper(new EventDispatcher(), $codec, $serializer);
        $result = new ToolCallResult('run', 1, 'step', 1, 'key', 'call-1', 0, [
            'structuredContent' => ['script_only' => true],
            'content' => [
                ['type' => 'text', 'text' => 'first'],
                ['type' => 'thinking', 'text' => 'hidden'],
                ['type' => 'text', 'text' => ''],
                ['type' => 'text', 'text' => 'last'],
            ],
        ]);

        $event = $mapper->toRuntimeEvent(new RunEvent('run', 4, 1, RunEventTypeEnum::ToolExecutionEnd->value, $codec->toEventPayload($result)));

        $this->assertNotNull($event);
        $this->assertSame(RuntimeEventTypeEnum::ToolExecutionCompleted->value, $event->type);
        $this->assertSame("first\nlast", $event->payload['result'] ?? null);
        $this->assertArrayNotHasKey('structuredContent', $event->payload);
    }

    #[TestWith([[], '{}'])]
    #[TestWith([false, 'false'])]
    #[TestWith([0, '0'])]
    #[TestWith(['', "''"])]
    public function testEmptyTextRendersStructuredResultAsYaml(mixed $structured, string $expected): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $codec = new ToolExecutionEndPayloadCodec($serializer);
        $mapper = new RuntimeEventMapper(new EventDispatcher(), $codec, $serializer);
        $result = new ToolCallResult('run', 1, 'step', 1, 'key', 'call-1', 0, [
            'content' => [],
            'structuredContent' => $structured,
        ]);
        $event = $mapper->toRuntimeEvent(new RunEvent('run', 4, 1, RunEventTypeEnum::ToolExecutionEnd->value, $codec->toEventPayload($result)));

        $this->assertNotNull($event);
        $this->assertSame($expected, $event->payload['result'] ?? null);
        $this->assertArrayNotHasKey('structuredContent', $event->payload);
    }

    public function testToolFailureIncludesOriginalErrorAndOnlyDisplayDetails(): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $codec = new ToolExecutionEndPayloadCodec($serializer);
        $mapper = new RuntimeEventMapper(new EventDispatcher(), $codec, $serializer);
        $result = new ToolCallResult('run', 1, 'step', 1, 'key', 'call-1', 0, [
            'content' => [['type' => 'text', 'text' => 'Failure context']],
            'details' => ['retryable' => true, 'raw_result' => ['attachment_refs' => [
                ['path' => '/saved/image.png', 'media_type' => 'image/png', 'bytes' => 20, 'data' => 'not-display-data'],
            ]]],
        ], isError: true, error: ['message' => 'Original diagnostic']);
        $event = $mapper->toRuntimeEvent(new RunEvent('run', 4, 1, RunEventTypeEnum::ToolExecutionEnd->value, $codec->toEventPayload($result)));

        $this->assertNotNull($event);
        $this->assertSame(RuntimeEventTypeEnum::ToolExecutionFailed->value, $event->type);
        $this->assertSame("Failure context\nOriginal diagnostic", $event->payload['result']);
        $this->assertSame(['attachments' => [['path' => '/saved/image.png', 'media_type' => 'image/png', 'bytes' => 20]]], $event->payload['details']);
    }

    /** A call a hook refused is completed by the runtime, not failed: its event carries the mark beside the result. */
    public function testTheEndOfACallAHookRefusedCarriesTheMarkAndStaysACompletion(): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $codec = new ToolExecutionEndPayloadCodec($serializer);
        $mapper = new RuntimeEventMapper(new EventDispatcher(), $codec, $serializer);
        $result = new ToolCallResult('run', 1, 'step', 1, 'key', 'call-1', 0, [
            'content' => [['type' => 'text', 'text' => 'denied: true']],
            'details' => ['refused' => true, 'raw_result' => 'denied: true'],
        ]);

        $event = $mapper->toRuntimeEvent(new RunEvent('run', 4, 1, RunEventTypeEnum::ToolExecutionEnd->value, $codec->toEventPayload($result)));

        $this->assertNotNull($event);
        $this->assertSame(RuntimeEventTypeEnum::ToolExecutionCompleted->value, $event->type);
        $this->assertFalse($event->payload['is_error']);
        $this->assertTrue($event->payload['refused']);
        $this->assertSame('denied: true', $event->payload['result']);
    }

    /** The result of a call that ran carries no mark, whatever it says: a file that was read may hold a refusal. */
    public function testTheEndOfACallThatRanCarriesNoMarkWhateverItsResultSays(): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $codec = new ToolExecutionEndPayloadCodec($serializer);
        $mapper = new RuntimeEventMapper(new EventDispatcher(), $codec, $serializer);
        $result = new ToolCallResult('run', 1, 'step', 1, 'key', 'call-1', 0, [
            'content' => [['type' => 'text', 'text' => '{"denied": true, "reason": "safeguard_denied"}']],
            'details' => ['raw_result' => '{"denied": true, "reason": "safeguard_denied"}'],
        ]);

        $event = $mapper->toRuntimeEvent(new RunEvent('run', 4, 1, RunEventTypeEnum::ToolExecutionEnd->value, $codec->toEventPayload($result)));

        $this->assertNotNull($event);
        $this->assertSame(RuntimeEventTypeEnum::ToolExecutionCompleted->value, $event->type);
        $this->assertArrayNotHasKey('refused', $event->payload);
    }
}

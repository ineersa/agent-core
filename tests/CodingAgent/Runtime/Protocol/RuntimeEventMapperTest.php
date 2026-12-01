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
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class RuntimeEventMapperTest extends TestCase
{
    public function testPassiveContextDoesNotAnnounceHumanActivity(): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $mapper = new RuntimeEventMapper(new EventDispatcher(), new ToolExecutionEndPayloadCodec($serializer), $serializer);
        $payload = ['kind' => 'append_message', 'passive' => true, 'message' => [
            'role' => 'user-context', 'content' => [['type' => 'text', 'text' => 'Scoped capabilities']],
        ]];
        $this->assertNull($mapper->toRuntimeEvent(new RunEvent('run', 4, 1, RunEventTypeEnum::AgentCommandApplied->value, $payload)));
        $this->assertNull($mapper->toRuntimeEvent(new RunEvent('run', 3, 1, RunEventTypeEnum::AgentCommandQueued->value, $payload)));
        $payload['idempotency_key'] = 'external-command';
        $payload['passive'] = false;
        $this->assertSame(RuntimeEventTypeEnum::UserMessageSubmitted->value, $mapper->toRuntimeEvent(new RunEvent('run', 5, 1, RunEventTypeEnum::AgentCommandApplied->value, $payload))?->type);
    }

    public function testToolExecutionEndCarriesModelFacingTextPartsJoinedWithNewlines(): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $codec = new ToolExecutionEndPayloadCodec($serializer);
        $mapper = new RuntimeEventMapper(new EventDispatcher(), $codec, $serializer);
        $result = new ToolCallResult('run', 1, 'step', 1, 'key', 'call-1', 0, [
            'structuredContent' => [],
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
        $this->assertSame([], $event->payload['structuredContent'] ?? null);
    }
}

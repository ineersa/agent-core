<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Domain\Message;

use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Notification\ModelNotificationDTO;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\AgentMessageConverter;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ConversationHistoryConversion;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;

/**
 * Thesis: first typed delivery=tool_result_replace replaces model-facing tool
 * content exactly; later rows do not win. DTO invariants reject blank text.
 */
final class AgentMessageNormalizerModelNotificationTest extends TestCase
{
    public function testFirstValidReplacementTextWins(): void
    {
        $notifications = [
            new ModelNotificationDTO(
                id: 'first',
                source: 'output_cap',
                kind: 'output_capped',
                severity: 'warning',
                delivery: 'tool_result_replace',
                text: 'replacement wins',
                toolCallId: 'c1',
            ),
            new ModelNotificationDTO(
                id: 'second',
                source: 'output_cap',
                kind: 'output_capped',
                severity: 'warning',
                delivery: 'tool_result_replace',
                text: 'later ignored',
                toolCallId: 'c1',
            ),
        ];

        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $result = new ToolCallResult(
            runId: 'run-1',
            turnNo: 1,
            stepId: 'step-1',
            attempt: 1,
            idempotencyKey: 'ik',
            toolCallId: 'c1',
            orderIndex: 0,
            result: new ToolResult('c1', 'fixture', [['type' => 'text', 'text' => 'normal tool content']], ['model_notifications' => $serializer->normalize($notifications)]),
            isError: false,
            error: null,
            toolName: 'fixture',
        );

        $message = (new AgentMessageNormalizer())->toolMessage($result);
        $converter = new AgentMessageConverter(new ConversationHistoryConversion(), new NativeClock(), $serializer);
        $wire = json_decode($converter->toMessageBag([$message])->getMessages()[0]->asText(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame([['type' => 'text', 'text' => 'replacement wins']], $wire['content']);
        $this->assertEquals($result->result, $message->toolResponse);
    }

    public function testNoNotificationsUsesNormalContent(): void
    {
        $result = new ToolCallResult(
            runId: 'run-1',
            turnNo: 1,
            stepId: 'step-1',
            attempt: 1,
            idempotencyKey: 'ik',
            toolCallId: 'c1',
            orderIndex: 0,
            result: new ToolResult('c1', 'unknown', [['type' => 'text', 'text' => 'normal tool content']]),
            isError: false,
            error: null,
        );

        $message = (new AgentMessageNormalizer())->toolMessage($result);
        $this->assertSame('normal tool content', $message->toolResponse->content[0]['text'] ?? null);
    }
}

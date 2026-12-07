<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Support;

use Ineersa\AgentCore\Domain\Run\HumanInputContinuationKindEnum;

/**
 * The payload of the `human_input.requested` event a tool approval raises, as the mappers and the sessions read it.
 */
final class HumanInputPayloads
{
    /**
     * @param list<string>|null $options    The labels the approval offers, null when the event carries no schema
     * @param string|null       $toolCallId The call the answer continues, null when the event does not name it
     *
     * @return array<string, mixed>
     */
    public static function approval(?array $options = ['✅ Allow', '❌ Deny'], ?string $toolCallId = 'call-1'): array
    {
        $payload = [
            'kind' => 'interrupt',
            'question_id' => 'q-1',
            'prompt' => 'Run "rm -rf scratch"?',
            'schema' => null === $options ? null : ['type' => 'string', 'enum' => $options],
            'ui_kind' => 'approval',
            'continuation_kind' => HumanInputContinuationKindEnum::ToolCall->value,
            'tool_name' => 'bash',
        ];
        if (null !== $toolCallId) {
            $payload['tool_call_id'] = $toolCallId;
        }

        return $payload;
    }
}

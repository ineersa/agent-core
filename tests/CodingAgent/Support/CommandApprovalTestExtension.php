<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Ineersa\Hatfield\ExtensionApi\Approval\ApprovalAnswerContextDTO;
use Ineersa\Hatfield\ExtensionApi\Approval\ApprovalAnswerHookInterface;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallDecisionDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallHookInterface;

/**
 * Minimal test extension that asks for approval on one fixed bash command
 * and blocks it when no approval channel is present.
 */
final readonly class CommandApprovalTestExtension implements HatfieldExtensionInterface, ToolCallHookInterface, ApprovalAnswerHookInterface
{
    public const string COMMAND = 'rm -f probe.txt';
    public const string ALLOW = '✅ Allow';
    public const string DENY = '❌ Deny';
    public const string CANCELLED = 'Cancelled by user';
    public const string REASON_DENIED = 'approval_denied';
    public const string REASON_CANCELLED = 'approval_cancelled';
    public const string REASON_NO_CHANNEL = 'approval_no_channel';
    public const string REASON_UNKNOWN = 'approval_unknown_answer';

    public function register(ExtensionApiInterface $api): void
    {
        $api->registerToolCallHook($this);
    }

    public function onToolCall(ToolCallContextDTO $context): ToolCallDecisionDTO
    {
        if ('bash' !== $context->toolName || self::COMMAND !== ($context->arguments['command'] ?? null)) {
            return ToolCallDecisionDTO::allow();
        }

        $channel = getenv('HATFIELD_APPROVAL_CHANNEL');
        if (!\is_string($channel) || '' === trim($channel)) {
            return ToolCallDecisionDTO::block(
                reason: self::REASON_NO_CHANNEL,
                details: [
                    'auto_denied' => true,
                    'message' => \sprintf('Tool "%s" was blocked: no approval channel.', $context->toolName),
                ],
            );
        }

        return ToolCallDecisionDTO::requireApproval(
            prompt: \sprintf('Allow running "%s"?', self::COMMAND),
            questionId: 'approval-'.$context->toolCallId,
            schema: [
                'type' => 'string',
                'enum' => [self::ALLOW, self::DENY],
            ],
            details: [
                'command' => self::COMMAND,
            ],
        );
    }

    public function onApprovalAnswered(ApprovalAnswerContextDTO $context): void
    {
    }

    public function resolveApprovalAnswer(ApprovalAnswerContextDTO $context): ToolCallDecisionDTO
    {
        return match ($context->answer) {
            self::ALLOW => ToolCallDecisionDTO::allow(),
            self::DENY => ToolCallDecisionDTO::block(
                reason: self::REASON_DENIED,
                details: [
                    'message' => \sprintf('Tool "%s" was denied by the user.', $context->toolName),
                ],
            ),
            self::CANCELLED => ToolCallDecisionDTO::block(
                reason: self::REASON_CANCELLED,
                details: [
                    'message' => \sprintf('Tool "%s" was cancelled by the user.', $context->toolName),
                ],
            ),
            default => ToolCallDecisionDTO::block(
                reason: self::REASON_UNKNOWN,
                details: [
                    'message' => \sprintf('Tool "%s" was denied: unrecognized approval answer.', $context->toolName),
                ],
            ),
        };
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension;

use Ineersa\AgentCore\Contract\Extension\HookSubscriberInterface;
use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitEventSummary;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitHookContext;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterTurnCommitEventSummaryDTO;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterTurnCommitHookContextDTO;
use Psr\Log\LoggerInterface;

/**
 * Bridges AgentCore after-turn hook dispatch to ExtensionApi hooks.
 *
 * Maps only the already-committed hot batch from AfterTurnCommitHookContext.
 * Never reads EventStore/history for this path.
 */
final readonly class ExtensionAfterTurnCommitHookSubscriber implements HookSubscriberInterface
{
    public function __construct(
        private ExtensionHookRegistry $hookRegistry,
        private LoggerInterface $logger,
        private HatfieldSessionStore $sessions,
        private ?ChildRunExtensionAllowlistReaderInterface $extensionAllowlistReader = null,
    ) {
    }

    public function handleAfterTurnCommit(AfterTurnCommitHookContext $context): AfterTurnCommitHookContext
    {
        // No extension sees an isolated session's turn: none may send its content to a model or add to it.
        if ($this->sessions->isIsolated($context->runId)) {
            return $context;
        }

        $dto = new AfterTurnCommitHookContextDTO(
            runId: $context->runId,
            turnNo: $context->turnNo,
            status: $context->status,
            events: array_map(
                static function (AfterTurnCommitEventSummary $e): AfterTurnCommitEventSummaryDTO {
                    return new AfterTurnCommitEventSummaryDTO(
                        seq: $e->seq,
                        type: $e->type,
                        payload: $e->payload,
                        turnNo: $e->turnNo,
                        createdAt: $e->createdAt,
                    );
                },
                $context->events,
            ),
            effectsCount: $context->effectsCount,
        );

        $allowed = $this->extensionAllowlistReader?->readAllowedExtensions($context->runId);

        foreach ($this->hookRegistry->afterTurnCommitHooks($allowed) as $hook) {
            try {
                $hook->onAfterTurnCommit($dto);
            } catch (\Throwable $e) {
                $this->logger->warning('extension.after_turn_commit_hook_failed', [
                    'component' => 'extension_after_turn_hook',
                    'event_type' => 'after_turn_commit_hook_failed',
                    'run_id' => $context->runId,
                    'turn_no' => $context->turnNo,
                    'hook' => $hook::class,
                    // Hook exceptions come from extension code, so the message is redacted and bounded.
                    'exception_class' => $e::class,
                    'error' => DiagnosticMessageSanitizer::sanitize($e->getMessage()),
                ]);
            }
        }

        return $context;
    }
}

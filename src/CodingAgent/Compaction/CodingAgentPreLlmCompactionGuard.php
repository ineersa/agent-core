<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Compaction;

use Ineersa\AgentCore\Application\Pipeline\AdvanceRunHandler;
use Ineersa\AgentCore\Contract\Compaction\PreLlmCompactionGuardInterface;
use Ineersa\AgentCore\Contract\Model\RunModelResolverInterface;
use Ineersa\CodingAgent\Config\CompactionConfig;
use Ineersa\CodingAgent\Repository\RunRelationshipReaderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * CodingAgent implementation of the pre-LLM compaction guard.
 *
 * Resolves per-provider/per-model runtime settings and checks the latest
 * provider-reported context token count against compact_after_tokens.
 * Uses committed llm_step_completed event usage as the authoritative
 * context size — NOT the text-only CompactionTokenEstimator.
 *
 * Registered in the container so {@see AdvanceRunHandler}
 * can inject the AgentCore contract without depending on CodingAgent.
 *
 * Not readonly because it carries a small in-process dedup map that
 * prevents repeated pre-LLM compaction for the same run+turnNo after
 * a previous pre-LLM compaction already completed.
 */
final class CodingAgentPreLlmCompactionGuard implements PreLlmCompactionGuardInterface
{
    /**
     * In-process dedup: run+turnNo keys for which pre-LLM compaction has
     * already been attempted (and either succeeded or failed).  Prevents
     * infinite AdvanceRun → compact → AdvanceRun loops when tokens remain
     * above threshold after compaction.
     *
     * Cleared on process restart (intentional — the next process should
     * re-evaluate).
     *
     * @var array<string, true>
     */
    private array $preLlmCompacted = [];

    public function __construct(
        private readonly CompactionConfig $compactionConfig,
        private readonly ProviderContextUsageResolver $providerUsageResolver,
        private readonly RunModelResolverInterface $modelResolver,
        private readonly RunRelationshipReaderInterface $relationshipReader,
        private readonly HatfieldSessionStore $sessions,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function shouldCompactBeforeLlmStep(
        string $runId,
        int $nextTurnNo,
        array $messages,
        ?string $activeStepId,
        ?string $activeModel = null,
    ): bool {
        // An isolated session's content goes to no model but its own: it is never compacted, even after a step a
        // provider ended with a tool call that was not offered.
        if ($this->sessions->isIsolated($runId)) {
            return false;
        }

        // Subagent children never compact — do not schedule pre-LLM CompactRun.
        // Missing operational identity fails closed (do not schedule CompactRun).
        try {
            if ($this->relationshipReader->isAgentChild($runId)) {
                return false;
            }
        } catch (\RuntimeException $e) {
            $this->logger->warning('Pre-LLM compaction skipped because operational run relationship is unavailable.', [
                'component' => 'compaction',
                'event_type' => 'pre_llm_compaction.relationship_unavailable',
                'run_id' => $runId,
                'session_id' => $runId,
                'error_class' => $e::class,
                'error_message' => $e->getMessage(),
            ]);

            return false;
        }

        // One-shot guard: prevent repeated pre-LLM compaction for the
        // same run+turnNo.  When the pre-LLM guard fires, the AdvanceRun
        // is replaced with a CompactRun effect.  After compaction succeeds,
        // CompactionStepResultHandler dispatches another AdvanceRun to
        // continue.  If token count is still above threshold, the guard
        // would fire again — this dedup prevents that loop.
        $dedupKey = \sprintf('%s|%d', $runId, $nextTurnNo);
        if (isset($this->preLlmCompacted[$dedupKey])) {
            return false;
        }

        // Prefer canonical RunState model from the scheduler. Session/default
        // remains config-only fallback when the caller cannot supply state model.
        $modelForSettings = null !== $activeModel && '' !== trim($activeModel)
            ? trim($activeModel)
            : null;
        if (null === $modelForSettings) {
            $modelForSettings = $this->modelResolver->resolveActiveModel($runId);
        }
        $runtimeSettings = $this->compactionConfig->resolveRuntimeSettings($modelForSettings);

        if (!$runtimeSettings->autoEnabled) {
            return false;
        }

        // Do not compact when another compaction is already in flight.
        if (null !== $activeStepId && str_starts_with($activeStepId, 'compact-')) {
            return false;
        }

        // Check the provider-measured context token count against the
        // compact_after_tokens threshold.  The text-only estimator is NOT
        // used as the trigger baseline — it undercounts real provider
        // context by omitting tool schemas, JSON envelope, and provider-
        // specific overhead.  No provider measurement means no auto-compaction.
        $effectiveTokens = $this->providerUsageResolver->getLatestEligibleInputTokens($runId);

        if (null !== $effectiveTokens && $effectiveTokens >= $runtimeSettings->compactAfterTokens) {
            $this->preLlmCompacted[$dedupKey] = true;

            return true;
        }

        return false;
    }
}

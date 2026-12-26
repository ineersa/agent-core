<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session\Bootstrap;

use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\Exception\RunContextNotLoadedException;
use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress\DeferredSubagentBatchProgressSnapshotFactory;
use Ineersa\CodingAgent\Agent\Tool\AgentResumeToolHandler;
use Ineersa\CodingAgent\Agent\Tool\SubagentToolHandler;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Runtime\Projection\SubagentProgressDisplayFormatter;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\Event\RunEventPublishedEvent;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\Replay\SessionReplayCoordinator;
use Ineersa\CodingAgent\Session\Replay\SessionResumeMetadataProjection;
use Ineersa\CodingAgent\Session\SessionHistoryProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/** Owner-local temporary display products, never a second execution-state registry. */
final class SessionBootstrapProducer
{
    private ?string $runId = null;
    /** @var list<TranscriptBlock> */
    private array $blocks = [];
    private ?SessionResumeMetadataProjection $resume = null;
    private ?\Throwable $projectionFailure = null;

    public function __construct(
        private readonly SessionReplayCoordinator $coordinator,
        private readonly ActiveRunContextInterface $registry,
        private readonly PendingTransitionRecovery $recovery,
        private readonly RunHistorySourceProviderInterface $sources,
        private readonly HatfieldSessionStore $sessions,
        private readonly SessionBootstrapSpoolStore $spools,
        private readonly LoggerInterface $logger,
        private readonly SessionBootstrapEmissionGate $emissionGate,
        private readonly SessionHistoryProvider $history,
        private readonly DeferredSubagentBatchRepository $subagentCalls,
        private readonly DeferredSubagentBatchProgressSnapshotFactory $subagentProgress,
        private readonly SubagentProgressDisplayFormatter $subagentProgressFormatter,
    ) {
    }

    /** Called under the existing owner lock, before attach changes canonical state. */
    public function prepare(string $runId): RunState
    {
        if (null !== $this->runId) {
            throw new \LogicException('Bootstrap projection is already in use.');
        }
        if (!$this->sessions->exists($runId)) {
            throw new \RuntimeException('Bootstrap requires a registered parent session.');
        }
        $this->emissionGate->prepare($runId);
        $this->recovery->recover($runId);
        try {
            $state = $this->registry->requireLoaded($runId);
            $result = $this->coordinator->display($state);
        } catch (RunContextNotLoadedException $exception) {
            $this->logger->debug('session.bootstrap.cold_owner', ['run_id' => $runId, 'session_id' => $runId, 'component' => 'session_bootstrap', 'event_type' => 'session.bootstrap.cold_owner', 'exception_class' => $exception::class, 'exception_message' => DiagnosticMessageSanitizer::sanitize($exception->getMessage())]);
            $result = $this->coordinator->reconstruct(RunState::queued($runId), withTranscript: true);
            if (null === $result || $result->state->lastSeq < 1) {
                throw new \RuntimeException('Bootstrap recovery produced no canonical state.');
            }
            $this->registry->loadRecovered($result->state);
        }
        $this->runId = $runId;
        $this->blocks = $result->blocks;
        $this->resume = new SessionResumeMetadataProjection($result->resume);
        $this->projectionFailure = null;

        return $result->state;
    }

    #[AsEventListener]
    public function onPublished(RunEventPublishedEvent $published): void
    {
        if ($published->event->runId !== $this->runId || null !== $this->projectionFailure) {
            return;
        }
        try {
            $this->blocks = $this->coordinator->extendDisplay($this->blocks, $published->event, $this->resume ?? throw new \LogicException('Missing bootstrap metadata.'));
        } catch (\Throwable $exception) {
            // A disposable display failure must not undo an accepted attach mutation.
            // Seal fails visibly after policy completes; no partial view is published.
            $this->projectionFailure = $exception;
            $this->blocks = [];
            $this->logger->warning('session.bootstrap.projection_failed', ['run_id' => $published->event->runId, 'session_id' => $published->event->runId, 'component' => 'session_bootstrap', 'event_type' => 'session.bootstrap.projection_failed', 'exception_class' => $exception::class, 'exception_message' => DiagnosticMessageSanitizer::sanitize($exception->getMessage())]);
        }
    }

    public function seal(): SessionBootstrapDescriptorDTO
    {
        $runId = $this->runId;
        if (null === $runId) {
            throw new \LogicException('No prepared bootstrap.');
        }
        try {
            if (null !== $this->projectionFailure) {
                throw $this->projectionFailure;
            }
            $state = $this->registry->requireLoaded($runId);
            $source = $this->sources->historySource($runId);
            $cut = $source->log->historyCut($source->path, $runId);
            if (null === $cut || $cut['sequence'] !== $state->lastSeq) {
                throw new \RuntimeException('Bootstrap owner and canonical cut diverged.');
            }
            $resume = $this->resume?->toArray() ?? throw new \LogicException('Missing bootstrap metadata.');
            if (\array_key_exists('selected_prompt_turn_no', $resume)) {
                $turn = $resume['selected_prompt_turn_no'];
                $resume['editor_prompt_text'] = 0 === $turn ? '' : $this->history->promptText($runId, $turn);
                unset($resume['selected_prompt_turn_no']);
            }

            return $this->spools->seal($runId, $cut['sequence'], $cut['end_offset'], $cut['anchor'], $this->withRunningSubagents($runId),
                ['status' => $state->status->value, 'model' => $state->model, 'turn_no' => $state->turnNo] + $resume);
        } finally {
            $this->release();
        }
    }

    public function release(): void
    {
        $this->emissionGate->release();
        $this->runId = null;
        $this->blocks = [];
        $this->projectionFailure = null;
        $this->resume = null;
    }

    /**
     * The progress of a running subagent call is not stored, and an attaching screen drops the update sent at
     * start-up. A settled call keeps the card of its own result, whatever its child did later.
     *
     * @return list<TranscriptBlock>
     */
    private function withRunningSubagents(string $runId): array
    {
        $blocks = $this->blocks;
        foreach ($blocks as $index => $block) {
            try {
                if (!$block->streaming || TranscriptBlockKindEnum::ToolResult !== $block->kind || !\in_array($block->meta['tool_name'] ?? null, [SubagentToolHandler::NAME, AgentResumeToolHandler::NAME], true)) {
                    continue;
                }
                $call = $this->subagentCalls->findByParentRunAndToolCall($runId, $block->meta['tool_call_id']);
                if (null !== $call?->child && DeferredSubagentBatchLaunchStatusEnum::Launched === $call->launchStatus) {
                    $progress = $this->subagentProgress->build($call);
                    $blocks[$index] = $block->with(text: $this->subagentProgressFormatter->format($progress), meta: ['subagent_progress' => $progress] + $block->meta);
                }
            } catch (\Throwable $exception) {
                // Only this card has to wait for the next event of its child.
                $this->logger->warning('session.bootstrap.subagent_progress_failed', ['run_id' => $runId, 'session_id' => $runId, 'component' => 'session_bootstrap', 'event_type' => 'session.bootstrap.subagent_progress_failed', 'exception_class' => $exception::class, 'exception_message' => DiagnosticMessageSanitizer::sanitize($exception->getMessage())]);
            }
        }

        // The view was cut to its budget without the snapshots. An open group may not be trimmable.
        try {
            return $blocks === $this->blocks ? $blocks : $this->coordinator->boundDisplay($blocks);
        } catch (\LengthException|\JsonException $exception) {
            $this->logger->warning('session.bootstrap.subagent_display_failed', ['run_id' => $runId, 'session_id' => $runId, 'component' => 'session_bootstrap', 'event_type' => 'session.bootstrap.subagent_display_failed', 'exception_class' => $exception::class, 'exception_message' => DiagnosticMessageSanitizer::sanitize($exception->getMessage())]);

            return $this->blocks;
        }
    }
}

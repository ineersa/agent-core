<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Artifact;

use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use Ineersa\CodingAgent\Agent\Tool\AgentRetrieveTool;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Session\History\RunPresentationDTO;
use Ineersa\CodingAgent\Session\History\RunPresentationReader;
use Psr\Log\LoggerInterface;

/**
 * Resolves parent-scoped subagent artifacts and renders bounded, privacy-safe
 * retrieval output for the {@see AgentRetrieveTool}.
 */
final class AgentArtifactRetrievalService
{
    public const int DEFAULT_LIMIT = 20;

    public const int MAX_LIMIT = 100;

    public const int HISTORY_SUMMARY_CHARS = 240;

    public function __construct(
        private readonly AgentArtifactRegistry $artifactRegistry,
        private readonly DeferredSubagentChildRepository $children,
        private readonly DeferredSubagentBatchRepository $invocations,
        private readonly DeferredSubagentBatchIdentityFactory $identities,
        private readonly RunPresentationReader $presentationReader,
        private readonly EventStoreInterface $eventStore,
        private readonly LoggerInterface $logger,
        private readonly ToolExecutionEndPayloadCodec $toolExecutionEndPayloadCodec,
    ) {
    }

    /** @return array<string, mixed> */
    public function retrieve(string $parentRunId, AgentRetrieveArgumentsDTO $args): array
    {
        if ('' === trim($parentRunId)) {
            throw new ToolCallException('agent_retrieve requires an active parent run context.', retryable: false);
        }

        try {
            $mode = $args->resolvedMode();
            $limit = $args->resolvedLimit(self::DEFAULT_LIMIT, self::MAX_LIMIT);
        } catch (\InvalidArgumentException $e) {
            throw new ToolCallException($e->getMessage(), retryable: false);
        }

        $entry = $this->children->findEntryByAgentId($parentRunId, $args->agent_id)
            ?? throw new ToolCallException(\sprintf('Unknown agent_id "%s" in the current parent session.', $args->agent_id), retryable: false, hint: 'Use the agent_id from this session\'s child launch, background or completion result.');

        $childState = match ($mode) {
            AgentRetrieveModeEnum::Metadata => $this->loadChildPresentation($entry, 0),
            AgentRetrieveModeEnum::History => $this->loadChildPresentation($entry, $limit),
            default => null,
        };

        return ['agent_id' => $args->agent_id, 'agent_name' => $entry->agentName, 'mode' => $mode->value, 'status' => $entry->status->value] + match ($mode) {
            AgentRetrieveModeEnum::Handoff => ['handoff' => $this->latestHandoff($entry)],
            AgentRetrieveModeEnum::Metadata => $this->metadata($entry, $childState),
            AgentRetrieveModeEnum::Events => $this->events($entry, $limit),
            AgentRetrieveModeEnum::History => ['messages' => $childState->historyRecords ?? [], 'eligible_message_count' => $childState->eligibleMessageCount ?? 0],
            AgentRetrieveModeEnum::HandoffHistory => $this->handoffHistory($entry, $args->trimmedHandoffId()),
            // Internal identities stay available for diagnostics only.
            AgentRetrieveModeEnum::Debug => ['artifact_id' => $entry->artifactId, 'agent_run_id' => $entry->agentRunId, 'parent_run_id' => $entry->parentRunId, 'artifact_dir' => ($paths = AgentArtifactPathsDTO::forArtifactId($entry->artifactId))->artifactDir, 'events_path' => $paths->eventsPath],
        };
    }

    /** @return array<string, mixed> */
    private function metadata(AgentArtifactEntryDTO $entry, ?RunPresentationDTO $state): array
    {
        $metadata = ['created_at' => $entry->createdAt->format(\DateTimeInterface::ATOM)];
        foreach (['started_at' => $entry->startedAt, 'completed_at' => $entry->completedAt] as $key => $date) {
            if (null !== $date) {
                $metadata[$key] = $date->format(\DateTimeInterface::ATOM);
            }
        }
        foreach (['summary' => $entry->summary, 'failure_reason' => $entry->failureReason] as $key => $text) {
            if ('' !== $text) {
                $metadata[$key] = $this->truncateLine($text, 500);
            }
        }
        $eventCount = $state->eventCount ?? 0;
        if (null === $state) {
            foreach ($this->eventStore->rangeFor($entry->agentRunId, 1, \PHP_INT_MAX) as $event) {
                ++$eventCount;
            }
        } else {
            $metadata['child_state'] = [
                'run_status' => $state->status->value, 'turn_no' => $state->turnNo, 'last_seq' => $state->lastSeq,
                'message_count' => $state->messageCount, 'pending_tool_calls' => $state->pendingToolCallCount,
            ];
        }

        return $metadata + ['event_count' => $eventCount];
    }

    /** @return array<string, mixed> */
    private function events(AgentArtifactEntryDTO $entry, int $limit): array
    {
        $eventCount = 0;
        $slice = [];
        foreach ($this->eventStore->rangeFor($entry->agentRunId, 1, \PHP_INT_MAX) as $event) {
            ++$eventCount;
            // Retain bounded sanitized summaries, never decoded event payloads.
            $slice[] = [
                'seq' => $event->seq, 'turn_no' => $event->turnNo, 'type' => $event->type,
                'created_at' => $event->createdAt->format(\DateTimeInterface::ATOM), 'summary' => $this->summarizeEvent($event),
            ];
            if (\count($slice) > $limit) {
                array_shift($slice);
            }
        }

        return ['events' => $slice, 'event_count' => $eventCount];
    }

    /** @return array<string, mixed> */
    private function handoffHistory(AgentArtifactEntryDTO $entry, ?string $handoffId): array
    {
        if (null !== $handoffId) {
            try {
                $body = $this->artifactRegistry->readHandoff($entry->parentRunId, $entry->artifactId, $handoffId);
            } catch (\InvalidArgumentException $e) {
                throw new ToolCallException($e->getMessage(), retryable: false);
            }

            return ['handoff_id' => $handoffId, 'handoff' => $body];
        }

        return ['handoffs' => array_map(fn (array $row): array => [
            'id' => $this->identities->handoffId($row['lifecycle_id'], AgentArtifactStatusEnum::from($row['outcome'])),
            'status' => $row['outcome'],
            'created_at' => new \DateTimeImmutable($row['terminal_completion_enqueued_at'])->format('Y-m-d\TH:i:s.uP'),
            'summary' => $this->truncateLine($row['outcome_summary'], 160),
        ], $this->invocations->findSettledOfChild($entry->agentRunId))];
    }

    /** Empty before the first result. While a resume runs, the handoff of the invocation before it. */
    private function latestHandoff(AgentArtifactEntryDTO $entry): string
    {
        $latest = array_last($this->invocations->findSettledOfChild($entry->agentRunId));

        return null === $latest ? '' : $this->artifactRegistry->readHandoff($entry->parentRunId, $entry->artifactId, $this->identities->handoffId($latest['lifecycle_id'], AgentArtifactStatusEnum::from($latest['outcome'])));
    }

    private function loadChildPresentation(AgentArtifactEntryDTO $entry, int $limit): ?RunPresentationDTO
    {
        try {
            return $this->presentationReader->read($entry->agentRunId, $limit, self::HISTORY_SUMMARY_CHARS);
        } catch (\Throwable $e) {
            $this->logger->debug('agent_retrieve.child_state_unavailable', [
                'component' => 'agent.retrieve',
                'parent_run_id' => $entry->parentRunId,
                'agent_run_id' => $entry->agentRunId,
                'artifact_id' => $entry->artifactId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function summarizeEvent(RunEvent $event): string
    {
        $payload = $event->payload;

        return match ($event->type) {
            RunEventTypeEnum::ToolExecutionStart->value => $this->summarizeToolStart($payload),
            RunEventTypeEnum::ToolExecutionEnd->value => $this->summarizeToolEnd($payload),
            RunEventTypeEnum::ToolExecutionUpdate->value => 'tool progress update (payload omitted)',
            RunEventTypeEnum::LlmStepCompleted->value => $this->summarizeLlmCompleted($payload),
            RunEventTypeEnum::LlmStepFailed->value => 'llm step failed (details omitted)',
            RunEventTypeEnum::WaitingHuman->value => 'waiting for human input (unsupported for child runs)',
            RunEventTypeEnum::RunStarted->value => 'run started',
            RunEventTypeEnum::AgentEnd->value => 'agent ended',
            default => 'event (payload omitted)',
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function summarizeToolStart(array $payload): string
    {
        $name = $payload['tool_name'] ?? $payload['toolName'] ?? 'unknown';

        return \is_string($name)
            ? 'tool start: '.$name
            : 'tool start';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function summarizeToolEnd(array $payload): string
    {
        $typedResult = $this->toolExecutionEndPayloadCodec->fromEventPayload($payload);
        $name = $typedResult->result['tool_name'] ?? 'unknown';
        $exit = $payload['exit_code'] ?? $payload['exitCode'] ?? null;
        $base = \is_string($name) ? 'tool end: '.$name : 'tool end';
        if (\is_int($exit)) {
            return $base.' exit='.$exit;
        }

        return $base.' (output omitted)';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function summarizeLlmCompleted(array $payload): string
    {
        $inner = $payload['payload'] ?? $payload;
        if (!\is_array($inner)) {
            return 'llm step completed';
        }

        $toolCalls = $inner['tool_calls'] ?? $inner['toolCalls'] ?? [];
        $count = \is_array($toolCalls) ? \count($toolCalls) : 0;

        return \sprintf('llm step completed (tool_calls=%d, text omitted)', $count);
    }

    private function truncateLine(string $text, int $max): string
    {
        $normalized = preg_replace('/\s+/', ' ', $text) ?? $text;
        if (mb_strlen($normalized) <= $max) {
            return $normalized;
        }

        return mb_substr($normalized, 0, $max - 1).'…';
    }
}

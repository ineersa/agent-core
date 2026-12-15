<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Artifact;

use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Validated tool arguments for {@see AgentArtifactRetrievalService}.
 *
 * @internal
 */
final class AgentRetrieveArgumentsDTO
{
    public function __construct(
        #[Schema(description: AgentIdFactory::SCHEMA_DESCRIPTION)]
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: AgentIdFactory::PATTERN, message: AgentIdFactory::INVALID_MESSAGE, htmlPattern: AgentIdFactory::SCHEMA_PATTERN)]
        public readonly string $agent_id,
        #[Schema(description: 'Default handoff: latest handoff. metadata: status, timestamps, counts and failure details. events/history: bounded summaries without raw payloads. handoff_history: prior handoffs. debug: internal IDs and artifact paths.')]
        #[Assert\Choice(choices: ['handoff', 'metadata', 'events', 'history', 'handoff_history', 'debug'], message: 'Invalid mode "{{ value }}". Supported modes: handoff, metadata, events, history, handoff_history, debug.')]
        public readonly ?string $mode = null,
        #[Schema(description: 'Maximum events/history rows. Default '.AgentArtifactRetrievalService::DEFAULT_LIMIT.'.')]
        #[Assert\Range(min: 1, max: AgentArtifactRetrievalService::MAX_LIMIT)]
        public readonly ?int $limit = null,
        #[Schema(description: 'Handoff UUID for handoff_history; absent lists handoffs.')]
        #[Assert\Length(min: 1)]
        public readonly ?string $handoff_id = null,
    ) {
    }

    public function trimmedHandoffId(): ?string
    {
        if (null === $this->handoff_id) {
            return null;
        }

        $trimmed = trim($this->handoff_id);

        return '' === $trimmed ? null : $trimmed;
    }

    public function resolvedMode(): AgentRetrieveModeEnum
    {
        $raw = $this->mode;
        if (null === $raw || '' === trim($raw)) {
            return AgentRetrieveModeEnum::Handoff;
        }

        $mode = AgentRetrieveModeEnum::tryFrom(trim($raw));
        if (null === $mode) {
            throw new \InvalidArgumentException(\sprintf('Invalid mode "%s". Supported modes: handoff, metadata, events, history, handoff_history, debug.', $raw));
        }

        return $mode;
    }

    public function resolvedLimit(int $defaultLimit, int $maxLimit): int
    {
        if (null === $this->limit) {
            return $defaultLimit;
        }

        if ($this->limit < 1 || $this->limit > $maxLimit) {
            throw new \InvalidArgumentException(\sprintf('limit must be between 1 and %d.', $maxLimit));
        }

        return $this->limit;
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Artifact;

use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;

/**
 * Locates a child run by its run id. Found children are kept per process, for their identity only: the status and
 * outcome are those of the first lookup. Misses are not kept, since another process may reserve that child later.
 */
final class AgentChildRunDirectory
{
    /** @var array<string, AgentArtifactEntryDTO> */
    private array $cache = [];

    public function __construct(private readonly DeferredSubagentChildRepository $children)
    {
    }

    /** Returns null when the run is not a known child run, including every parent session. */
    public function locate(string $agentRunId): ?AgentArtifactEntryDTO
    {
        $entry = $this->cache[$agentRunId] ?? $this->children->findEntry($agentRunId);
        if (null !== $entry) {
            $this->cache[$agentRunId] = $entry;
        }

        return $entry;
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Artifact;

use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;

/**
 * Relative paths for a parent-scoped agent artifact.
 *
 * All paths are relative to the parent session directory
 * (<sessionsBase>/<parentRunId>/).  Callers that need absolute
 * paths should use {@see SessionAgentArtifactPathResolver}.
 *
 * Handoffs live under {@see $artifactDir}/handoffs/<uuid>.md, one file per invocation.
 */
final readonly class AgentArtifactPathsDTO
{
    /**
     * @param string $artifactDir Relative: artifacts/agents/<artifact_id>/
     * @param string $eventsPath  Relative: artifacts/agents/<artifact_id>/events.jsonl
     */
    public function __construct(
        public string $artifactDir,
        public string $eventsPath,
    ) {
    }

    /**
     * Build paths for a given artifact ID.
     *
     * The artifact directory is the leaf component under
     * artifacts/agents/ — all files live inside it.
     */
    public static function forArtifactId(string $artifactId): self
    {
        $dir = "artifacts/agents/{$artifactId}";

        return new self(
            artifactDir: $dir,
            eventsPath: "{$dir}/events.jsonl",
        );
    }
}

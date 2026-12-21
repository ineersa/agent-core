<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Compaction;

use Ineersa\AgentCore\Contract\Model\RunModelResolverInterface;
use Ineersa\CodingAgent\Config\ModelResolver;

/**
 * Session/default model lookup for configuration surfaces (UI, compaction config).
 *
 * Execution identity for LLM steps is canonical RunState.model scheduled onto
 * ExecuteLlmStep. This resolver must not classify run IDs as child/parent domains
 * or look up deferred child definition models.
 */
final readonly class ModelSelectionActiveModelResolver implements RunModelResolverInterface
{
    public function __construct(
        private ModelResolver $modelResolver,
    ) {
    }

    public function resolveActiveModel(string $runId): ?string
    {
        return $this->modelResolver->resolveInitialModel(
            explicitModel: null,
            sessionId: $runId,
        )?->toString();
    }
}

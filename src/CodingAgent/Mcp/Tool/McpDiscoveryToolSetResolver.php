<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Tool;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;

final readonly class McpDiscoveryToolSetResolver implements ToolSetResolverInterface
{
    public function __construct(private ToolSetResolverInterface $inner, private McpDiscoveryService $discovery)
    {
    }

    public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
    {
        // Child scope may use provider-visible names to intersect its extension allowlist.
        // Discovery is a presentation decision and must run after that authorization step.
        $active = $this->inner->resolve($toolsRef, $turnNo, $runId);

        return null === $runId || '' === $runId ? $active : $this->discovery->project($active, $runId);
    }
}

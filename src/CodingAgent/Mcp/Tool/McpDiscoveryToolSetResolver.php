<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Tool;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\CodingAgent\Mcp\Config\McpServerDiscoveryEnum;
use Ineersa\CodingAgent\Tool\CodeModeTool;

final readonly class McpDiscoveryToolSetResolver implements ToolSetResolverInterface
{
    public function __construct(private ToolSetResolverInterface $inner, private McpToolRegistrar $registrar)
    {
    }

    public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
    {
        // Child scope may use provider-visible names to intersect its extension allowlist.
        // Discovery is a presentation decision and must run after that authorization step.
        $active = $this->inner->resolve($toolsRef, $turnNo, $runId);

        if (null === $runId || '' === $runId
            || !\in_array(CodeModeTool::NAME, $active->toolNames, true)
            || !\in_array(CodeModeTool::NAME, $active->allowListNames, true)) {
            return $active;
        }

        $hidden = [];
        [$catalog, $owned] = $this->registrar->registeredCatalog($runId);
        foreach ($catalog->servers ?? [] as $server) {
            if (McpServerDiscoveryEnum::CodeMode === $server->discovery) {
                foreach ($server->tools as $tool) {
                    if (isset($owned[$tool->hatfieldName])) {
                        $hidden[] = $tool->hatfieldName;
                    }
                }
            }
        }
        if ([] === $hidden) {
            return $active;
        }

        return new ActiveToolSet(
            toolNames: array_values(array_diff($active->toolNames, $hidden)),
            allowListNames: $active->allowListNames,
            executionModes: $active->executionModes,
            timeoutSeconds: $active->timeoutSeconds,
        );
    }
}

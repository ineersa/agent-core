<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Application\Message\DTO;

/** Rebuild a run's code_mode_runtime context between turns, when its MCP functions may have changed. */
final readonly class RefreshCodeModeRuntimeContextDTO
{
    public function __construct(public string $runId)
    {
    }
}

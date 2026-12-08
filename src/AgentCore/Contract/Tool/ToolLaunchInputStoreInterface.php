<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Contract\Tool;

use Ineersa\AgentCore\Domain\Tool\DTO\ToolLaunchContextDTO;
use Ineersa\AgentCore\Domain\Tool\ToolLaunchInputReferenceDTO;

interface ToolLaunchInputStoreInterface
{
    public function publish(string $kind, string $runId, int $turnNo, string $stepId, string $toolCallId, string $model, string $agentsContext): ToolLaunchInputReferenceDTO;

    public function read(ToolLaunchInputReferenceDTO $reference): ToolLaunchContextDTO;

    public function delete(string $runId, string $toolCallId): void;

    public function deleteAllForRun(string $runId): void;
}

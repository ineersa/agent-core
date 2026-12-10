<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\InProcess;

use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Run\StartRunInput;

/**
 * @internal a runner that records every start it is given and runs nothing
 */
final class StartCapturingNoopAgentRunner implements AgentRunnerInterface
{
    /** @var list<StartRunInput> */
    public array $starts = [];

    public function start(StartRunInput $input): string
    {
        $this->starts[] = $input;

        return $input->runId ?? 'run';
    }

    public function shell(string $runId, string $rawInput): void
    {
    }

    public function steer(string $runId, AgentMessage $message): void
    {
    }

    public function followUp(string $runId, AgentMessage $message): void
    {
    }

    public function appendMessage(string $runId, AgentMessage $message): void
    {
    }

    public function cancel(string $runId, ?string $reason = null): void
    {
    }

    public function answerHuman(string $runId, string $questionId, mixed $answer): void
    {
    }

    public function compact(string $runId, ?string $customInstructions = null): void
    {
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Run\StartRunInput;

/**
 * Test-only runner that records each call by method name and starts nothing.
 */
final class RecordingAgentRunner implements AgentRunnerInterface
{
    /** @var list<array{method: string, runId: string, arguments: array<string, mixed>}> */
    public array $calls = [];

    public function start(StartRunInput $input): string
    {
        $runId = $input->runId ?? 'run';
        $this->calls[] = ['method' => 'start', 'runId' => $runId, 'arguments' => ['input' => $input]];

        return $runId;
    }

    public function steer(string $runId, AgentMessage $message): void
    {
        $this->calls[] = ['method' => 'steer', 'runId' => $runId, 'arguments' => ['message' => $message]];
    }

    public function followUp(string $runId, AgentMessage $message): void
    {
        $this->calls[] = ['method' => 'followUp', 'runId' => $runId, 'arguments' => ['message' => $message]];
    }

    public function appendMessage(string $runId, AgentMessage $message): void
    {
        $this->calls[] = ['method' => 'appendMessage', 'runId' => $runId, 'arguments' => ['message' => $message]];
    }

    public function cancel(string $runId, ?string $reason = null): void
    {
        $this->calls[] = ['method' => 'cancel', 'runId' => $runId, 'arguments' => ['reason' => $reason]];
    }

    public function answerHuman(string $runId, string $questionId, mixed $answer): void
    {
        $this->calls[] = ['method' => 'answerHuman', 'runId' => $runId, 'arguments' => ['question_id' => $questionId, 'answer' => $answer]];
    }

    public function compact(string $runId, ?string $customInstructions = null): void
    {
        $this->calls[] = ['method' => 'compact', 'runId' => $runId, 'arguments' => ['custom_instructions' => $customInstructions]];
    }

    /** @return array{method: string, runId: string, arguments: array<string, mixed>}|null */
    public function last(): ?array
    {
        return [] === $this->calls ? null : $this->calls[\count($this->calls) - 1];
    }
}

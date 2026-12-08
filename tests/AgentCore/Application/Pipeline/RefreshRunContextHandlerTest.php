<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Application\Pipeline;

use Ineersa\AgentCore\Application\Pipeline\RefreshRunContextHandler;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\RefreshRunContext;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;

final class RefreshRunContextHandlerTest extends IsolatedKernelTestCase
{
    public function testRefreshPreservesHistoryAndReplaysWithoutDuplicatingContext(): void
    {
        $old = [new AgentMessage('system', [['type' => 'text', 'text' => 'old']]), new AgentMessage('user-context', [], metadata: ['source' => 'skills_context'])];
        $old[] = new AgentMessage('user-context', [['type' => 'text', 'text' => '<mcp_servers>removed</mcp_servers>']], metadata: ['source' => 'mcp_servers']);
        $tail = [new AgentMessage('user', [['type' => 'text', 'text' => 'compacted summary']], metadata: ['compact_summary' => true]), new AgentMessage('user', [['type' => 'text', 'text' => 'question']])];
        $fresh = [new AgentMessage('system', [['type' => 'text', 'text' => 'new']]), new AgentMessage('user-context', [], metadata: ['source' => 'agents_context'])];
        $fresh[] = new AgentMessage('user-context', [['type' => 'text', 'text' => '<mcp_servers>current</mcp_servers>']], metadata: ['source' => 'mcp_servers']);
        $state = new RunState('refresh-test', RunStatus::Completed, messages: [...$old, ...$tail]);
        $result = (new RefreshRunContextHandler())->handle(new RefreshRunContext($state->runId, $fresh), $state);
        $this->assertSame([...$fresh, ...$tail], $result->nextState?->messages);
        $this->assertSame(RunStatus::Completed, $result->nextState?->status);
        $this->assertSame([], $result->effects);
        $this->assertCount(3, $result->events[0]->payload['messages']);

        $start = RunEvent::forAppend($state->runId, 0, RunEventTypeEnum::RunStarted->value, ['payload' => ['messages' => array_map(static fn (AgentMessage $m): array => $m->toArray(), $state->messages)]]);
        $reducer = self::getContainer()->get(RunStateReducer::class);
        $replayed = $reducer->replay($state, [$start, $result->events[0], $result->events[0]]);
        $this->assertEquals($result->nextState?->messages, $replayed->messages);
        $withoutMcp = [$fresh[0], $fresh[1]];
        $removed = (new RefreshRunContextHandler())->handle(new RefreshRunContext($state->runId, $withoutMcp), $result->nextState);
        $this->assertSame([...$withoutMcp, ...$tail], $removed->nextState->messages);
    }

    public function testRepeatedResumeKeepsOneScratchDirectoryMessage(): void
    {
        $scratch = static fn (string $path): AgentMessage => new AgentMessage('user-context', [['type' => 'text', 'text' => '<scratch_directory>'.$path.'</scratch_directory>']], metadata: ['source' => 'scratch_directory']);
        $system = new AgentMessage('system', [['type' => 'text', 'text' => 'system']]);
        $question = new AgentMessage('user', [['type' => 'text', 'text' => 'question']]);
        $state = new RunState('scratch-refresh', RunStatus::Completed, messages: [$system, $scratch('/tmp/start'), $question]);
        $handler = new RefreshRunContextHandler();

        $first = $handler->handle(new RefreshRunContext($state->runId, [$system, $scratch('/tmp/first')]), $state);
        $second = $handler->handle(new RefreshRunContext($state->runId, [$system, $scratch('/tmp/second')]), $first->nextState);

        $this->assertEquals([$system, $scratch('/tmp/second'), $question], $second->nextState?->messages);
        $start = RunEvent::forAppend($state->runId, 0, RunEventTypeEnum::RunStarted->value, ['payload' => ['messages' => array_map(static fn (AgentMessage $m): array => $m->toArray(), $state->messages)]]);
        $replayed = self::getContainer()->get(RunStateReducer::class)->replay($state, [$start, $first->events[0], $second->events[0]]);
        $this->assertCount(1, array_filter($replayed->messages, static fn (AgentMessage $m): bool => 'scratch_directory' === ($m->metadata['source'] ?? null)));
    }
}

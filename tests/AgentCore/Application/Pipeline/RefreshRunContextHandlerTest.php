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

    /** A session from before the run's sections moved into the system prompt loses their old messages on refresh. */
    public function testRefreshDropsTheOldSectionMessages(): void
    {
        $section = static fn (string $source): AgentMessage => new AgentMessage('user-context', [['type' => 'text', 'text' => '<'.$source.'>old</'.$source.'>']], metadata: ['source' => $source]);
        $question = new AgentMessage('user', [['type' => 'text', 'text' => 'question']]);
        $state = new RunState('section-refresh', RunStatus::Completed, messages: [
            new AgentMessage('system', [['type' => 'text', 'text' => 'old system']]),
            $section('mcp_servers'), $section('hatfield_tools'), $section('scratch_directory'), $question,
        ]);
        $system = new AgentMessage('system', [['type' => 'text', 'text' => "system\n<scratch_directory>/tmp/s</scratch_directory>"]]);

        $refreshed = (new RefreshRunContextHandler())->handle(new RefreshRunContext($state->runId, [$system]), $state);

        $this->assertSame([$system, $question], $refreshed->nextState?->messages);
        $start = RunEvent::forAppend($state->runId, 0, RunEventTypeEnum::RunStarted->value, ['payload' => ['messages' => array_map(static fn (AgentMessage $m): array => $m->toArray(), $state->messages)]]);
        $replayed = self::getContainer()->get(RunStateReducer::class)->replay($state, [$start, $refreshed->events[0]]);
        $this->assertEquals([$system, $question], $replayed->messages);
    }
}

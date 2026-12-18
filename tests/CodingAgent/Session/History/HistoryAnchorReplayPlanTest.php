<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session\History;

use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\History\HistoryAnchorReplayPlan;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The scalar plan selects exactly what startup recovery's history index
 * selects for a turn anchor at the cut that ends with it, and an earlier
 * anchor keeps its selection after later branches.
 */
final class HistoryAnchorReplayPlanTest extends PerMethodIsolatedKernelTestCase
{
    /** @param list<array{int, string, array<string, mixed>}> $records turn, type, payload */
    #[DataProvider('archives')]
    public function testSelectsWhatStartupRecoverySelectsAtEachTurnCut(array $records): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('anchor plan');
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        $source = $container->get(RunHistorySourceProviderInterface::class)->historySource($run);
        $atCut = [];
        foreach ([[0, 'run_started', ['payload' => ['messages' => []]]], ...$records] as [$turn, $type, $payload]) {
            PreparedEventStoreSeeder::appendMany($store, [RunEvent::forAppend($run, $turn, $type, $payload)]);
            if ('turn_advanced' !== $type) {
                continue;
            }
            $events = $container->get(EventStoreInterface::class)->allFor($run);
            $anchor = $events[array_key_last($events)]->seq;
            $index = array_column(iterator_to_array($source->log->selectedEvents($source->path, $run, $anchor, $anchor), false), 'seq');
            $this->assertSame($index, $this->selected($events, $anchor), 'anchor '.$anchor);
            $atCut[$anchor] = $index;
        }
        $this->assertGreaterThanOrEqual(2, \count($atCut));

        // Later records, including discards of the anchor's branch, change nothing.
        $events = $container->get(EventStoreInterface::class)->allFor($run);
        foreach ($atCut as $anchor => $expected) {
            $this->assertSame($expected, $this->selected(array_values(array_filter($events, static fn (RunEvent $event): bool => $event->seq <= $anchor)), $anchor), 'anchor '.$anchor.' after later branches');
        }
    }

    /** @return iterable<string, array{list<array{int, string, array<string, mixed>}>}> */
    public static function archives(): iterable
    {
        $applied = static fn (string $text): array => ['kind' => 'follow_up', 'message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => $text]]]];
        $answer = static fn (string $step): array => ['step_id' => $step, 'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => $step]]]];
        $done = ['reason' => 'completed'];
        yield 'reordered turn numbers with selection and edit' => [[
            [100, 'turn_advanced', ['turn_no' => 100, 'step_id' => 'a']], [100, 'llm_step_completed', $answer('a')], [100, 'agent_end', $done],
            [100, 'agent_command_applied', $applied('u2')],
            [80, 'turn_advanced', ['turn_no' => 80, 'step_id' => 'b']], [80, 'llm_step_completed', $answer('b')], [80, 'agent_end', $done],
            [100, 'history_position_set', ['position_turn_no' => 100, 'reason' => 'history_select']],
            [100, 'history_tail_discarded', ['after_turn_no' => 100, 'reason' => 'mutate_behind_tip']],
            [100, 'agent_command_applied', $applied('edit')],
            [101, 'turn_advanced', ['turn_no' => 101, 'step_id' => 'c']], [101, 'history_position_set', ['position_turn_no' => 101, 'reason' => 'continue']],
        ]];
        yield 'turn number reused after a discard, then selected again' => [[
            [1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'a']], [1, 'llm_step_completed', $answer('a')], [1, 'agent_end', $done],
            [1, 'agent_command_applied', $applied('u2')],
            [2, 'turn_advanced', ['turn_no' => 2, 'step_id' => 'b']], [2, 'llm_step_completed', $answer('b')], [2, 'agent_end', $done],
            [1, 'history_position_set', ['position_turn_no' => 1, 'reason' => 'history_select']],
            [1, 'history_tail_discarded', ['after_turn_no' => 1, 'reason' => 'mutate_behind_tip']],
            [1, 'agent_command_applied', $applied('u2-again')],
            [2, 'turn_advanced', ['turn_no' => 2, 'step_id' => 'b2']], [2, 'llm_step_completed', $answer('b2')], [2, 'agent_end', $done],
            [1, 'history_position_set', ['position_turn_no' => 1, 'reason' => 'history_select']],
            [1, 'history_tail_discarded', ['after_turn_no' => 1, 'reason' => 'mutate_behind_tip']],
            [1, 'agent_command_applied', $applied('u2-third')],
            [2, 'turn_advanced', ['turn_no' => 2, 'step_id' => 'b3']],
        ]];
        yield 'position naming a discarded turn' => [[
            [1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'a']], [1, 'llm_step_completed', $answer('a')], [1, 'agent_end', $done],
            [1, 'agent_command_applied', $applied('u2')],
            [2, 'turn_advanced', ['turn_no' => 2, 'step_id' => 'b']], [2, 'llm_step_completed', $answer('b')], [2, 'agent_end', $done],
            [1, 'history_position_set', ['position_turn_no' => 1, 'reason' => 'history_select']],
            [1, 'history_tail_discarded', ['after_turn_no' => 1, 'reason' => 'mutate_behind_tip']],
            [2, 'history_position_set', ['position_turn_no' => 2, 'reason' => 'restore']],
            [1, 'agent_command_applied', $applied('after-discard')],
            [3, 'turn_advanced', ['turn_no' => 3, 'step_id' => 'c']],
        ]];
        yield 'launch abandoned by a selection' => [[
            [1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'a']], [1, 'llm_step_completed', $answer('a')], [1, 'agent_end', $done],
            [1, 'agent_command_queued', $applied('abandoned')], [1, 'agent_command_applied', $applied('abandoned')],
            [1, 'history_position_set', ['position_turn_no' => 1, 'reason' => 'history_select']],
            [1, 'agent_command_applied', $applied('next')],
            [2, 'turn_advanced', ['turn_no' => 2, 'step_id' => 'b']],
        ]];
        yield 'records written before their turn exists, and a position away from the tip' => [[
            [1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'a']], [1, 'llm_step_completed', $answer('a')], [1, 'agent_end', $done],
            [2, 'agent_command_applied', $applied('early')],
            [2, 'turn_advanced', ['turn_no' => 2, 'step_id' => 'b']], [2, 'llm_step_completed', $answer('b')], [2, 'agent_end', $done],
            [1, 'history_position_set', ['position_turn_no' => 1, 'reason' => 'restore']],
            [1, 'agent_command_applied', $applied('branch')],
            [3, 'turn_advanced', ['turn_no' => 3, 'step_id' => 'c']],
            [0, 'history_tail_discarded', ['after_turn_no' => 0, 'reason' => 'mutate_behind_tip']],
            [0, 'agent_command_applied', $applied('fresh')],
            [4, 'turn_advanced', ['turn_no' => 4, 'step_id' => 'd']],
        ]];
    }

    public function testRefusesAnythingButTheCutEndingAtTheAnchor(): void
    {
        $run = 'run-1';
        $events = [new RunEvent($run, 1, 0, 'run_started', []), new RunEvent($run, 2, 1, 'turn_advanced', ['turn_no' => 1]), new RunEvent($run, 3, 1, 'agent_end', [])];
        foreach (['past the anchor' => [$events, 2], 'not a turn record' => [\array_slice($events, 0, 1), 1], 'missing the anchor' => [\array_slice($events, 0, 1), 2], 'out of order' => [[$events[1], $events[0]], 2]] as $name => [$input, $anchor]) {
            try {
                HistoryAnchorReplayPlan::build($input, $anchor);
                $this->fail($name);
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        $plan = HistoryAnchorReplayPlan::build(\array_slice($events, 0, 2), 2);
        $this->expectException(\RuntimeException::class);
        iterator_to_array($plan->select($events));
    }

    /**
     * @param list<RunEvent> $events
     *
     * @return list<int>
     */
    private function selected(array $events, int $anchor): array
    {
        return array_column(iterator_to_array(HistoryAnchorReplayPlan::build($events, $anchor)->select($events), false), 'seq');
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Application\Pipeline;

use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitEventSummary;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Observation\ObserveDeferredSubagentBatchChildTurnMessage;
use Ineersa\CodingAgent\Application\Message\DeferredAfterTurnCoordinationDTO;
use Ineersa\CodingAgent\Application\Pipeline\DeferredAfterTurnCoordinationHandler;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class DeferredAfterTurnCoordinationHandlerTest extends IsolatedKernelTestCase
{
    public static function mismatchedIdentities(): iterable
    {
        yield 'run' => ['run'];
        yield 'predecessor' => ['predecessor'];
        yield 'allocated sequences' => ['sequences'];
    }

    #[DataProvider('mismatchedIdentities')]
    public function testObservationRetainsOwnerAndSequenceChecks(string $mismatch): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('identity fence');
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        $message = new ObserveDeferredSubagentBatchChildTurnMessage('batch', 1, $run, RunStatus::Completed, 1, [new AfterTurnCommitEventSummary(0, 'agent_end', [])]);
        $action = new DeferredAfterTurnCoordinationDTO($run, 0, $message);
        $store->appendTransition([new RunEvent($run, 0, 0, 'agent_end', [])], 0);
        $pending = $store->verifiedPendingTransition($run);
        $this->assertNotNull($pending);
        $action = $action->bindCanonicalSequences($pending->eventSequences);
        if ('run' === $mismatch) {
            $pending = new VerifiedTransitionDTO($pending->identity, 'different', $pending->eventSequences);
        } elseif ('predecessor' === $mismatch) {
            $action = new DeferredAfterTurnCoordinationDTO($run, 1, $action->message);
        } elseif ('action' === $mismatch) {
            $action = new DeferredAfterTurnCoordinationDTO($run, 0, new ObserveDeferredSubagentBatchChildTurnMessage('different', 1, $run, RunStatus::Completed, 1, $action->message->committedEvents));
        } else {
            $pending = new VerifiedTransitionDTO($pending->identity, $run, [999]);
        }
        try {
            $container->get(DeferredAfterTurnCoordinationHandler::class)($action, $pending);
            $this->fail('Mismatched captured identities cannot coordinate.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString(match ($mismatch) {
                'run', 'predecessor' => 'verified owner transition',
                'sequences' => 'allocated canonical sequences',
            }, $exception->getMessage());
        }
        $this->assertNotNull($store->verifiedPendingTransition($run));
        $this->assertNull($store->latestSequenceFor($run));
    }

    public function testBindingUsesAllocatedSequencesAfterAnAbandonedPreparation(): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('allocation hole');
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        $event = new RunEvent($run, 0, 1, 'agent_end', ['status' => 'completed']);
        $summary = new AfterTurnCommitEventSummary(0, 'agent_end', ['status' => 'completed']);
        $store->appendTransition([$event], 0);
        $mismatch = new ObserveDeferredSubagentBatchChildTurnMessage('batch', 1, $run, RunStatus::Completed, 1, [$summary, $summary]);
        try {
            (new DeferredAfterTurnCoordinationDTO($run, 0, $mismatch))->bindCanonicalSequences($store->verifiedPendingTransition($run)->eventSequences);
            $this->fail('A mismatched observation cannot publish an intent.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Child observation differs from the staged event batch.', $exception->getMessage());
        }
        $container->get(PendingTransitionRecovery::class)->recover($run);
        $this->assertNull($store->verifiedPendingTransition($run));
        $this->assertNull($store->latestSequenceFor($run));
        $message = new ObserveDeferredSubagentBatchChildTurnMessage('batch', 1, $run, RunStatus::Completed, 1, [$summary]);
        $store->appendTransition([$event], 0);
        $pending = $store->verifiedPendingTransition($run);
        $this->assertNotNull($pending);
        $this->assertSame([2], $pending->eventSequences);
        $bound = (new DeferredAfterTurnCoordinationDTO($run, 0, $message))->bindCanonicalSequences($pending->eventSequences);
        $this->assertSame(2, $bound->message->committedEvents[0]->seq);
        $this->assertSame(0, $bound->message->predecessorSequence);
        $store->finalizeVerifiedTransition($run, $pending, true);
        $this->assertSame(2, $store->latestSequenceFor($run));
    }
}

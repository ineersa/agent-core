<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Application\Pipeline;

use Ineersa\AgentCore\Application\Handler\StepDispatcher;
use Ineersa\AgentCore\Application\Pipeline\LocalMetadataCoordinator;
use Ineersa\AgentCore\Contract\ApplicationDbTransactionInterface;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Coordination\MarkCommandAppliedDTO;
use Ineersa\AgentCore\Domain\Coordination\TransitionPlan;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\MessageBusInterface;

final class LocalMetadataCoordinatorTest extends TestCase
{
    public function testEventOnlyPlanCommitsIdentityInMetadataTransaction(): void
    {
        $transactions = $this->createMock(ApplicationDbTransactionInterface::class);
        $transactions->expects($this->once())->method('transactional')->willReturnCallback(static fn (callable $apply) => $apply());
        $transactions->expects($this->once())->method('recordTransition')->with('run-1', 'verified');
        $batches = $this->createMock(ToolBatchStoreInterface::class);
        $batches->expects($this->once())->method('prepareChanges')->willReturn(static fn () => null);
        $commands = $this->createMock(CommandStoreInterface::class);
        foreach (['prepareEnqueue', 'enqueue', 'markApplied', 'markRejected'] as $method) {
            $commands->expects($this->never())->method($method);
        }

        $coordinator = new LocalMetadataCoordinator($transactions, $batches, $commands, $this->dispatcher());
        $coordinator->apply(new TransitionPlan('run-1', new VerifiedTransitionDTO('verified', 'run-1', [1]), [], [], []), static fn () => null);
    }

    public function testAnotherRunsTransitionCannotCommitMetadata(): void
    {
        $transactions = $this->createMock(ApplicationDbTransactionInterface::class);
        $transactions->expects($this->never())->method('transactional');
        $batches = $this->createMock(ToolBatchStoreInterface::class);
        $batches->expects($this->never())->method('prepareChanges');
        $coordinator = new LocalMetadataCoordinator($transactions, $batches, $this->createStub(CommandStoreInterface::class), $this->dispatcher());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Local metadata requires matching transition identity.');
        $coordinator->apply(new TransitionPlan('run-1', new VerifiedTransitionDTO('identity', 'run-2'), [], [], []), static fn () => null);
    }

    public function testMailboxOnlyPlanStillAppliesInsideOneTransaction(): void
    {
        $order = [];
        $verified = new VerifiedTransitionDTO('verified', 'run-1');
        $batches = $this->createMock(ToolBatchStoreInterface::class);
        $batches->expects($this->once())->method('prepareChanges')->with([], $this->identicalTo($verified))
            ->willReturn(static function () use (&$order): void {
                $order[] = 'batch_apply';
            });
        $transactions = $this->createMock(ApplicationDbTransactionInterface::class);
        $transactions->expects($this->once())->method('transactional')
            ->willReturnCallback(static function (callable $apply) use (&$order): void {
                $order[] = 'begin';
                $apply();
                $order[] = 'commit';
            });
        $commands = $this->createMock(CommandStoreInterface::class);
        $commands->expects($this->once())->method('markApplied')->with('run-1', 'command-1')
            ->willReturnCallback(static function () use (&$order): void {
                $order[] = 'command_apply';
            });

        $coordinator = new LocalMetadataCoordinator($transactions, $batches, $commands, $this->dispatcher());
        $coordinator->apply(new TransitionPlan('run-1', $verified, [new MarkCommandAppliedDTO('run-1', 'command-1')], [], []), static fn () => null);

        $this->assertSame(['begin', 'batch_apply', 'command_apply', 'commit'], $order);
    }

    private function dispatcher(): StepDispatcher
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');

        return new StepDispatcher($bus, $bus, new NullLogger(), new EventDispatcher());
    }
}

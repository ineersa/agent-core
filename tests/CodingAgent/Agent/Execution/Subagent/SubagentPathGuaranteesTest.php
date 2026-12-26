<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution\Subagent;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Message\StartRun;
use Ineersa\AgentCore\Domain\Message\ToolPayloadMessage;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\ChildInvocationBackgroundService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeliverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress\DeferredSubagentBatchProgressDeliveryService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress\DeferredSubagentBatchProgressSnapshotFactory;
use Ineersa\CodingAgent\Application\Message\DTO\BackgroundChildInvocationDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Runtime\BackgroundWorkSnapshotProvider;
use Ineersa\CodingAgent\Runtime\ChildRunTranscriptSnapshotProvider;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundChildStatusDTO;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapProducer;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\Replay\SessionReplayCoordinator;
use Ineersa\CodingAgent\Tests\Support\RecordingRuntimeEventSink;
use Ineersa\CodingAgent\Tests\Support\SqlLoggingKernel;
use Ineersa\CodingAgent\Tests\Support\SubagentPathHarness;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/** What the subagent path promises its parent, whatever the path looks like inside. */
#[Group('db')]
final class SubagentPathGuaranteesTest extends PerMethodIsolatedKernelTestCase
{
    private const int PAST_DEADLINE = 86401;

    private ClockInterface $systemClock;
    private MockClock $time;
    private SubagentPathHarness $path;
    private RecordingRuntimeEventSink $shown;
    private string $parent;

    protected function tearDown(): void
    {
        Clock::set($this->systemClock);
        unset($_ENV['HATFIELD_SESSION_ID']);
        parent::tearDown();
    }

    public function testParentCallGetsExactlyOneResult(): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $this->assertDelivered('call-1', 'Report A');

        $this->path->redeliverTool();
        $this->restart();

        $this->assertDelivered('call-1', 'Report A');
    }

    public function testChildSuccessAfterAClaimedTimeoutIsNotDelivered(): void
    {
        $child = $this->launch();
        $this->time->sleep(self::PAST_DEADLINE);
        // The due timer is older in the queue than the answer, and the answer older than the cancel it causes.
        $this->path->modelSays($child, 'Report A');

        $this->assertDelivered('call-1', 'timed out', true);
        $this->assertStringNotContainsString('Report A', $this->textOf('call-1'));
        // The handoff quotes the late answer as partial context, never as the result.
        $this->assertStringContainsString('status: failed', $this->retrieve('call-2', $this->agentId('call-1')));
    }

    public function testChildSuccessAfterAClaimedParentCancelIsNotDelivered(): void
    {
        $child = $this->launch();
        self::getContainer()->get(AgentRunnerInterface::class)->cancel($this->parent);
        $this->path->modelSays($child, 'Report A');

        $this->assertDelivered('call-1', 'cancel', true);
        $this->assertStringNotContainsString('Report A', $this->textOf('call-1'));
    }

    /** The children have ended, but nothing has recorded that on their calls yet. */
    public function testParentCancelClaimsEveryCallWhoseResultWasNotSent(): void
    {
        $children = $this->launchTwo();
        foreach ($children as $callId => $child) {
            $this->path->modelSays($child, 'Report of '.$callId, pump: false);
            $this->assertTrue($this->path->handleNext());
            $this->path->takeOwnerMessage(DeliverDeferredSubagentBatchLifecycleMessage::class);
        }
        self::getContainer()->get(AgentRunnerInterface::class)->cancel($this->parent);
        $this->path->pump();

        foreach ([false, true] as $replayed) {
            if ($replayed) {
                $this->restart();
            }
            foreach ($children as $callId => $child) {
                $this->assertDelivered($callId, 'cancel', true);
                $this->assertStringNotContainsString('Report of', $this->textOf($callId));
                $this->assertSame('cancelled', $this->artifactStatus($child));
            }
        }
    }

    /**
     * The accepted exception. AgentCore keeps the first result that reaches a cancelling run and answers the other
     * pending calls itself. A result that is on its way when the cancel is applied can be replaced like that.
     */
    public function testParentCancelCanReplaceAResultThatWasAlreadySent(): void
    {
        $children = $this->launchTwo();
        foreach ($children as $callId => $child) {
            $this->path->modelSays($child, 'Report of '.$callId, pump: false);
        }
        $outcomes = static fn (): array => self::getContainer()->get('doctrine')->getConnection()->fetchFirstColumn('SELECT outcome FROM deferred_subagent_batch ORDER BY id');
        while ($outcomes() !== ['completed', 'completed']) {
            $this->assertTrue($this->path->handleNext());
        }
        $this->assertSame([], [...$this->path->results($this->parent, 'call-1'), ...$this->path->results($this->parent, 'call-2')]);
        self::getContainer()->get(AgentRunnerInterface::class)->cancel($this->parent);
        $this->path->pump();

        $this->assertDelivered('call-1', 'Report of call-1');
        $this->assertDelivered('call-2', 'cancel', true);
        $this->assertSame('completed', $this->artifactStatus($children['call-2']), 'The child keeps its own outcome.');
    }

    public function testChildSuccessCommittedBeforeTheTimeoutClaimWins(): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A', pump: false);
        $this->assertTrue($this->path->handleNext());
        $this->time->sleep(self::PAST_DEADLINE);
        $this->path->pump();

        $this->assertDelivered('call-1', 'Report A');
    }

    public function testArtifactOutcomeEqualsTheDeliveredResultAlsoAfterAResume(): void
    {
        $child = $this->launch();
        $this->time->sleep(self::PAST_DEADLINE);
        $this->path->modelSays($child, 'Report A');
        $agentId = $this->agentId('call-1');
        $this->assertStringContainsString('timed out', $this->retrieve('call-2', $agentId));

        $this->resume('call-3', $agentId);
        $this->path->modelSays($child, 'Report B');

        $this->assertDelivered('call-3', 'Report B');
        $this->assertStringContainsString('Report B', $this->retrieve('call-4', $agentId));
        $this->assertDelivered('call-1', 'timed out', true);
    }

    public function testHandoffIsImmutableAndIsWhatAgentRetrieveReturns(): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $agentId = $this->agentId('call-1');
        $this->time->sleep(1);
        $this->resume('call-2', $agentId);
        $this->path->modelSays($child, 'Report B');

        preg_match_all('/^  ([0-9a-f-]{36}),completed/m', $this->retrieve('call-3', $agentId, ['mode' => 'handoff_history']), $handoffs);
        $this->assertCount(2, $handoffs[1]);
        foreach (['Report A', 'Report B'] as $index => $report) {
            $delivered = $this->path->results($this->parent, 'call-'.($index + 1))[0]['result']['details']['handoff_markdown'];
            $this->assertStringContainsString($report, $delivered);
            $this->assertStringContainsString(json_encode($delivered, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES), $this->retrieve('call-handoff-'.$index, $agentId, ['mode' => 'handoff_history', 'handoff_id' => $handoffs[1][$index]]));
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function abandonments(): iterable
    {
        yield 'timeout' => [false];
        yield 'parent cancel' => [true];
    }

    #[DataProvider('abandonments')]
    public function testAbandonedForegroundChildIsToldToStop(bool $parentCancel): void
    {
        $child = $this->launch();
        $parentCancel ? self::getContainer()->get(AgentRunnerInterface::class)->cancel($this->parent) : $this->time->sleep(self::PAST_DEADLINE);
        $this->path->pump();

        $this->assertStopRequested($child);
        $this->path->modelSays($child, 'Report A');
        $this->assertSame('cancelled', $this->storedChildStatus());
        $this->assertCount(1, $this->path->results($this->parent, 'call-1'));
    }

    #[DataProvider('abandonments')]
    public function testAbandonedCallEndsWhenTheChildLogCannotBeRead(bool $parentCancel): void
    {
        $child = $this->launch();
        file_put_contents(self::getContainer()->get(RunHistorySourceProviderInterface::class)->historySource($child)->path, "not an event\n");
        $parentCancel ? self::getContainer()->get(AgentRunnerInterface::class)->cancel($this->parent) : $this->time->sleep(self::PAST_DEADLINE);
        try {
            $this->path->pump();
        } catch (HandlerFailedException $failure) {
            $refused = $failure->getEnvelope()->getMessage();
            $this->assertInstanceOf(ApplyCommand::class, $refused, $failure->getMessage());
            $this->assertSame($child, $refused->runId(), 'Only the broken child itself can fail, when it is told to stop.');
        }
        $this->path->pump();

        $this->assertDelivered('call-1', $parentCancel ? 'cancel' : 'timed out', true);
        $this->assertCount(1, $this->path->results($this->parent, 'call-1'));
    }

    public function testParentCancelSurvivesALostWakeUp(): void
    {
        $child = $this->launch();
        self::getContainer()->get(AgentRunnerInterface::class)->cancel($this->parent);
        $this->assertTrue($this->path->handleNext());
        $this->restart();

        $this->assertStopRequested($child);
        $this->assertDelivered('call-1', 'cancel', true);
    }

    public function testTimeoutSurvivesAControllerRestart(): void
    {
        $child = $this->launch();
        $this->restart();
        $this->assertSame([], $this->path->results($this->parent, 'call-1'));
        $this->time->sleep(self::PAST_DEADLINE);
        $this->path->pump();

        $this->assertDelivered('call-1', 'timed out', true);
        $this->assertStopRequested($child);
    }

    public function testLostObservationSurvivesAControllerRestart(): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A', pump: false);
        $this->assertTrue($this->path->handleNext());
        $this->restart();

        $this->assertDelivered('call-1', 'Report A');
    }

    /** The timed-out call already has its result, so nothing waits for this child any more. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testChildOfASettledCallIsFollowedToItsEndAfterAControllerRestart(bool $stopped): void
    {
        $child = $this->launch();
        $this->time->sleep(self::PAST_DEADLINE);
        $this->assertTrue($this->path->handleNext());
        if (!$stopped) {
            $this->path->takeOwnerMessage(ApplyCommand::class);
        }
        $this->path->pump();
        $this->assertDelivered('call-1', 'timed out', true);
        if ($stopped) {
            $this->assertStopRequested($child);
            $this->path->modelSays($child, 'Too late', pump: false);
            $this->assertTrue($this->path->handleNext());
        }
        $this->restart();

        if (!$stopped) {
            $this->assertStopRequested($child);
            $this->path->modelSays($child, 'Too late');
        }
        $this->assertSame('cancelled', $this->storedChildStatus());
        $this->assertSame([], self::getContainer()->get(DeferredSubagentBatchRepository::class)->findOwnedChildStatuses($this->parent));
    }

    /** No later trigger exists here: the clock stands still, so no timer is due, and nothing restarts. */
    public function testWakeUpOfTheLastChildCommitCanReadThatCommit(): void
    {
        $child = $this->launch();
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $published = [];
        $this->path->beforeOwnerSend(function (object $message) use ($child, $connection, &$published): void {
            if ($message instanceof DeliverDeferredSubagentBatchLifecycleMessage) {
                $this->assertFalse($connection->isTransactionActive(), 'A wake-up is never sent from the metadata transaction.');
                $published[] = \count($this->path->payloads($child, 'agent_end'));
            }
        });
        $this->path->modelSays($child, 'Report A', pump: false);
        $this->assertTrue($this->path->handleNext());
        $this->assertSame([1], $published, 'The commit that ends the child sends one wake-up, after its events are published.');
        $this->path->beforeOwnerSend(null);
        $this->path->pump();

        $this->assertDelivered('call-1', 'Report A');
        $this->assertSame('completed', $this->storedChildStatus());
    }

    /** The stored status of the child survives the start of the controller, before anything has loaded the child again. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testChildInTheMiddleOfATurnGoesOnAfterAControllerRestart(bool $launchRecorded): void
    {
        $this->path->modelCalls($this->parent, ['call-1' => ['subagent', ['agent' => 'scout', 'task' => 'inspect']]]);
        if ($launchRecorded) {
            $this->path->runTools();
        } else {
            $this->path->killToolWorkerAt(StartRun::class, true);
            while (!$this->path->awaitsModel($this->childRunId())) {
                $this->assertTrue($this->path->handleNext());
            }
        }
        $child = $this->childRunId();
        $statuses = static fn (): ?RunStatus => self::getContainer()->get(RunOperationalStatusReaderInterface::class)->findOperationalStatus($child)?->status;
        $parent = $this->parent;
        $listed = static fn (): array => array_column(self::getContainer()->get(DeferredSubagentBatchRepository::class)->findOwnedChildStatuses($parent, includeHistory: true), 'status');
        $this->restart($launchRecorded ? null : fn () => $this->path->redeliverTool(pump: false));
        $this->assertSame(RunStatus::Running, $statuses());
        $this->path->redeliverTool();

        $this->assertCount(1, $this->path->payloads($child, 'run_started'));
        $this->assertSame(['running'], $listed());
        $this->path->modelSays($child, 'Report A');
        $this->assertDelivered('call-1', 'Report A');
        $this->assertSame(RunStatus::Completed, $statuses());
        $this->assertSame(['completed'], $listed());
        $this->assertSame([], self::getContainer()->get(DeferredSubagentBatchRepository::class)->findOwnedChildStatuses($this->parent), 'Nothing is active any more.');
    }

    /** A command needs the parent of its run, and the new controller has not loaded the child yet. */
    public function testToolCallOfARunningChildStillRunsAfterAControllerRestart(): void
    {
        $child = $this->launch(['agent' => 'shell']);
        $this->path->modelCalls($child, ['child-call' => ['bash', ['command' => 'echo from-the-child']]]);
        $this->path->toolWorker();
        $this->restart();
        $this->path->redeliverTool();

        $result = $this->path->results($child, 'child-call')[0];
        $this->assertFalse($result['is_error'], json_encode($result['result'], \JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('from-the-child', json_encode($result['result']['content'], \JSON_THROW_ON_ERROR));
        $this->path->modelSays($child, 'Report A');
        $this->assertDelivered('call-1', 'Report A');
    }

    /** The redelivered call is already settled in the background, so nothing after the crash sets the timer again. */
    public function testBackgroundedChildKeepsItsDeadlineWhenTheToolWorkerDies(): void
    {
        $this->path->modelCalls($this->parent, ['call-1' => ['subagent', ['agent' => 'scout', 'task' => 'inspect', 'backgrounded' => true]]]);
        $this->path->killToolWorkerAt(BackgroundChildInvocationDTO::class, true);
        $this->path->pump();
        $this->path->redeliverTool();
        $this->assertDelivered('call-1', 'moved to background');
        $child = $this->childRunId();
        $this->assertTrue($this->path->awaitsModel($child));

        $this->time->sleep(self::PAST_DEADLINE);
        $this->path->pump();
        $this->assertStopRequested($child);
    }

    /** The background request completes the registration, so the redelivered call does not announce it any more. */
    public function testChildSentToTheBackgroundByHandKeepsItsDeadlineWhenTheToolWorkerDies(): void
    {
        $this->path->modelCalls($this->parent, ['call-1' => ['subagent', ['agent' => 'scout', 'task' => 'inspect']]]);
        // The registration is stored. Its announcement sends this wake-up first, and the deadline after it.
        $this->path->killToolWorkerAt(DeliverDeferredSubagentBatchLifecycleMessage::class, false);
        $this->path->pump();
        $background = self::getContainer()->get(ChildInvocationBackgroundService::class);
        $candidates = $background->candidates($this->parent);
        $this->assertCount(1, $candidates);
        $this->assertTrue($background->request($this->parent, ['lifecycle_id' => $candidates[0]->lifecycleId, 'tool_call_id' => 'call-1']));
        $this->path->pump();
        $this->path->redeliverTool();
        $this->assertDelivered('call-1', 'moved to background');
        $child = $this->childRunId();
        $this->assertTrue($this->path->awaitsModel($child));

        $this->time->sleep(self::PAST_DEADLINE);
        $this->path->pump();
        $this->assertStopRequested($child);
    }

    public function testParentGoesOnWhenTheDeadlineOfABackgroundedCallCannotBeSent(): void
    {
        $this->launch();
        $background = self::getContainer()->get(ChildInvocationBackgroundService::class);
        $this->assertTrue($background->request($this->parent, ['lifecycle_id' => $background->candidates($this->parent)[0]->lifecycleId, 'tool_call_id' => 'call-1']));
        // The deadline is the first wake-up that the background request sends.
        $this->path->beforeOwnerSend(function (object $message): void {
            if ($message instanceof DeliverDeferredSubagentBatchLifecycleMessage) {
                $this->path->beforeOwnerSend(null);
                throw new \RuntimeException('database is locked');
            }
        });
        $this->path->pump();

        $this->assertDelivered('call-1', 'moved to background');
        $this->assertTrue($this->path->awaitsModel($this->parent));
    }

    public function testBackgroundCompletionIsDeliveredOnce(): void
    {
        $child = $this->launch(['backgrounded' => true]);
        $this->assertDelivered('call-1', 'moved to background');
        $this->path->modelSays($this->parent, 'Waiting.');
        $this->path->modelSays($child, 'Report A');
        $this->assertSame(1, $this->noticesOf('Report A'));

        $this->path->redeliverTool();
        $this->restart();

        $this->assertSame(1, $this->noticesOf('Report A'));
        $this->assertDelivered('call-1', 'moved to background');
    }

    /** The registered call proves that the continuation was sent; the child has not started it yet. */
    public function testBackgroundResumeStaysInTheBackgroundWhenItsLaunchCouldNotBeRecorded(): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $agentId = $this->agentId('call-1');
        $db = self::getContainer()->get('doctrine')->getConnection();
        $db->executeStatement("CREATE TEMP TRIGGER refuse_launched BEFORE UPDATE ON deferred_subagent_batch WHEN NEW.launch_status = 'launched' BEGIN SELECT RAISE(ABORT, 'disk full'); END");
        $this->path->modelCalls($this->parent, ['call-2' => ['agent_resume', ['agent_id' => $agentId, 'task' => 'continue', 'backgrounded' => true]]]);
        $this->path->runUntil($this->path->toolWorker());
        $db->executeStatement('DROP TRIGGER refuse_launched');
        $this->path->pump();

        $this->assertDelivered('call-2', 'moved to background');
        $this->path->modelSays($this->parent, 'Waiting.');
        $this->path->modelSays($child, 'Report B');
        $this->assertSame(1, $this->noticesOf('Report B'));
        $this->assertDelivered('call-2', 'moved to background');
    }

    public function testCrashBetweenPublicationAndDeliveryKeepsOneHandoffAndOneResult(): void
    {
        $child = $this->launch();
        $this->time->sleep(self::PAST_DEADLINE);
        $this->path->beforeOwnerSend(static function (object $message): void {
            if ($message instanceof ToolPayloadMessage) {
                throw new \RuntimeException('process died');
            }
        });
        try {
            $this->path->pump();
            $this->fail('The result must not be sent.');
        } catch (HandlerFailedException) {
        }
        $this->path->beforeOwnerSend(null);
        $handoffs = fn (): array => array_map(file_get_contents(...), glob($this->isolatedCwd().'/.hatfield/sessions/'.$this->parent.'/artifacts/agents/*/handoffs/*.md'));
        $published = $handoffs();
        $this->assertCount(1, $published);

        // The child goes on until it stops, so its context is no longer what the handoff says.
        $this->path->modelSays($child, 'Report A');
        $this->restart();

        $this->assertDelivered('call-1', 'timed out', true);
        $this->assertSame($published, $handoffs());
        $this->assertSame($published[0], $this->path->results($this->parent, 'call-1')[0]['result']['structuredContent']['handoff']);
    }

    /** The handoff of the ended child is written, its result is not sent, and then the parent is cancelled. */
    public function testCancelledResultCarriesItsOwnHandoffAfterAnotherWasPublished(): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A', pump: false);
        $this->path->beforeOwnerSend(static function (object $message): void {
            if ($message instanceof ToolPayloadMessage) {
                throw new \RuntimeException('process died');
            }
        });
        try {
            $this->path->pump();
            $this->fail('The result must not be sent.');
        } catch (HandlerFailedException) {
        }
        $this->path->beforeOwnerSend(null);
        $runner = self::getContainer()->get(AgentRunnerInterface::class);
        $runner->cancel($this->parent);
        $this->path->pump();

        $this->assertDelivered('call-1', 'cancel', true);
        $delivered = $this->path->results($this->parent, 'call-1')[0]['result']['structuredContent'];
        $this->assertSame('cancelled', $delivered['status']);
        $this->assertStringContainsString('Status: cancelled', $delivered['handoff']);
        $this->assertStringNotContainsString('Status: completed', $delivered['handoff']);

        $runner->followUp($this->parent, new AgentMessage('user', [['type' => 'text', 'text' => 'go on']]));
        $this->path->pump();
        $quoted = json_encode($delivered['handoff'], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString($quoted, $this->retrieve('call-2', $this->agentId('call-1')));
        $history = $this->retrieve('call-3', $this->agentId('call-1'), ['mode' => 'handoff_history']);
        $this->assertSame(1, preg_match_all('/^  ([0-9a-f-]{36}),cancelled/m', $history, $handoffs));
        $this->assertStringContainsString($quoted, $this->retrieve('call-4', $this->agentId('call-1'), ['mode' => 'handoff_history', 'handoff_id' => $handoffs[1][0]]));
    }

    /** @return iterable<string, array{bool, string}> */
    public static function launchCrashes(): iterable
    {
        yield 'reservation written' => [false, 'forget files'];
        yield 'artifact registered' => [false, ''];
        yield 'start queued' => [true, ''];
        yield 'child started' => [true, 'start child'];
    }

    #[DataProvider('launchCrashes')]
    public function testLaunchRedeliveredAfterACrashEndsWithOneRunningChild(bool $queued, string $then): void
    {
        $this->path->modelCalls($this->parent, ['call-1' => ['subagent', ['agent' => 'scout', 'task' => 'inspect']]]);
        $this->path->killToolWorkerAt(StartRun::class, $queued);
        if ('start child' === $then) {
            $this->path->pump();
        } elseif ('forget files' === $then) {
            new Filesystem()->remove($this->isolatedCwd().'/.hatfield/sessions/'.$this->parent.'/artifacts');
        }
        $this->path->redeliverTool();

        $child = $this->childRunId();
        $this->assertSame('launched', $this->launchStatus());
        $this->path->modelSays($child, 'Report A');
        $this->assertDelivered('call-1', 'Report A');
        $this->assertCount(1, $this->path->payloads($child, 'run_started'));
    }

    public function testLaunchWhoseStatusWriteFailsStillEndsLaunchedAndDelivers(): void
    {
        $db = self::getContainer()->get('doctrine')->getConnection();
        $db->executeStatement("CREATE TEMP TRIGGER refuse_launched BEFORE UPDATE ON deferred_subagent_batch WHEN NEW.launch_status = 'launched' BEGIN SELECT RAISE(ABORT, 'disk full'); END");
        $this->path->modelCalls($this->parent, ['call-1' => ['subagent', ['agent' => 'scout', 'task' => 'inspect']]]);
        $this->path->killToolWorkerAt(StartRun::class, true);
        $this->path->redeliverTool(pump: false);
        $db->executeStatement('DROP TRIGGER refuse_launched');
        $this->path->pump();

        $child = $this->childRunId();
        $this->path->modelSays($child, 'Report A');
        $this->assertDelivered('call-1', 'Report A');
        $this->assertSame('launched', $this->launchStatus());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFailedResumeLeavesTheChildAsItWas(bool $redelivered): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $agentId = $this->agentId('call-1');
        if ($redelivered) {
            $this->path->modelCalls($this->parent, ['call-2' => ['agent_resume', ['agent_id' => $agentId, 'task' => 'continue']]]);
            $this->path->killToolWorkerAt(ApplyCommand::class, false);
        }
        $this->path->beforeOwnerSend(static function (object $message) use ($child): void {
            if ($message instanceof ApplyCommand && $child === $message->runId()) {
                throw new \RuntimeException('queue is read-only');
            }
        });
        $redelivered ? $this->path->redeliverTool() : $this->resume('call-2', $agentId);
        $this->path->beforeOwnerSend(null);

        $this->assertDelivered('call-2', 'failed to follow_up the child', true);
        $this->assertSame('completed', $this->storedChildStatus());
        $this->assertStringContainsString('Report A', $this->retrieve('call-3', $agentId));

        $this->resume('call-4', $agentId);
        $this->path->modelSays($child, 'Report B');
        $this->assertDelivered('call-4', 'Report B');
    }

    /** The resume fails, and so does the write that would have recorded that. */
    #[TestWith(['the reservation cannot be read back'])]
    #[TestWith(['the failure cannot be stored'])]
    #[TestWith(['the failure cannot be stored', true])]
    public function testResumeCanBeRepeatedAtOnceAfterAFailedReservation(string $failure, bool $restart = false): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $agentId = $this->agentId('call-1');
        $db = self::getContainer()->get('doctrine')->getConnection();
        if ('the failure cannot be stored' === $failure) {
            $db->executeStatement("CREATE TEMP TRIGGER refuse_failed BEFORE UPDATE ON deferred_subagent_batch WHEN NEW.launch_status = 'failed' BEGIN SELECT RAISE(ABORT, 'disk full'); END");
            $this->path->beforeOwnerSend(static function (object $message) use ($child): void {
                if ($message instanceof ApplyCommand && $child === $message->runId()) {
                    throw new \RuntimeException('queue is read-only');
                }
            });
            $this->resume('call-2', $agentId);
            $this->path->beforeOwnerSend(null);
            $db->executeStatement('DROP TRIGGER refuse_failed');
            $this->assertSame('reserved', $db->fetchOne("SELECT launch_status FROM deferred_subagent_batch WHERE parent_tool_call_id = 'call-2'"));
            if ($restart) {
                $this->restart();
                $this->assertSame('failed', self::getContainer()->get('doctrine')->getConnection()->fetchOne("SELECT launch_status FROM deferred_subagent_batch WHERE parent_tool_call_id = 'call-2'"));
            }
        } else {
            $this->path->failStatement('INSERT INTO deferred_subagent_batch', 'WHERE parent_run_id = ? AND parent_tool_call_id = ?');
            $this->resume('call-2', $agentId);
        }
        $this->assertTrue($this->path->results($this->parent, 'call-2')[0]['is_error']);
        $this->assertStringContainsString('Report A', $this->retrieve('call-3', $agentId));

        $this->resume('call-4', $agentId, 'next task');
        $this->assertSame(['next task'], $this->tasksGivenTo($child));
        $this->path->modelSays($child, 'Report B');
        $this->assertDelivered('call-4', 'Report B');
    }

    /** The repeated call failed after the child had started, and the wake-ups that would have said so are lost. */
    public function testReservationWhoseChildAlreadyRunsIsNotMarkedFailed(): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $agentId = $this->agentId('call-1');
        $this->path->modelCalls($this->parent, ['call-2' => ['agent_resume', ['agent_id' => $agentId, 'task' => 'continue']]]);
        $this->path->killToolWorkerAt(ApplyCommand::class, true);
        while (!$this->path->awaitsModel($child)) {
            $this->assertTrue($this->path->handleNext());
            $this->path->takeOwnerMessage(DeliverDeferredSubagentBatchLifecycleMessage::class);
        }
        $this->path->failStatement('SELECT', 'WHERE parent_run_id = ? AND parent_tool_call_id = ?');
        $this->path->redeliverTool();
        $this->assertDelivered('call-2', 'database is locked', true);

        $this->resume('call-3', $agentId, 'next task');
        $this->assertDelivered('call-3', 'already in flight', true);
        $this->path->modelSays($child, 'Report B');
        $this->assertSame('completed', $this->storedChildStatus());
        $this->assertStringContainsString('Report B', $this->retrieve('call-4', $agentId));

        $this->resume('call-5', $agentId, 'next task');
        $this->assertSame(['continue', 'next task'], $this->tasksGivenTo($child));
    }

    public function testResumeCancelledBeforeItReachedTheChildLeavesTheChildAsItWas(): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $agentId = $this->agentId('call-1');
        $this->path->modelCalls($this->parent, ['call-2' => ['agent_resume', ['agent_id' => $agentId, 'task' => 'continue']]]);
        $this->path->killToolWorkerAt(ApplyCommand::class, false);
        $runner = self::getContainer()->get(AgentRunnerInterface::class);
        $runner->cancel($this->parent);
        // The ended child gets no command: it would reject each one, and each rejection is a new wake-up.
        for ($handled = 0; $handled < 50 && $this->path->handleNext(); ++$handled) {
        }
        $this->assertLessThan(50, $handled);
        $this->assertSame([], $this->path->payloads($child, 'agent_command_rejected'));
        $this->path->redeliverTool();

        $this->assertDelivered('call-2', 'cancel', true);
        $this->assertSame('completed', $this->storedChildStatus());
        $listed = self::getContainer()->get(DeferredSubagentBatchRepository::class)->findOwnedChildStatuses($this->parent, includeHistory: true)[0];
        $this->assertSame(['continue', 'cancelled'], [$listed['task'], $listed['status']], 'The list shows the resume that never ran, not the end of the call before.');
        $this->assertNotNull($listed['terminal_completed_at']);

        $runner->followUp($this->parent, new AgentMessage('user', [['type' => 'text', 'text' => 'go on']]));
        $this->path->pump();
        $this->resume('call-3', $agentId);
        // A new controller finds the interrupted call again. It must not stop the continuation that runs now.
        $this->restart();
        $this->assertSame([], $this->path->payloads($child, 'agent_command_rejected'));
        $this->path->modelSays($child, 'Report B');
        $this->assertDelivered('call-3', 'Report B');
    }

    public function testResumeIsListedAsRunningBeforeItsChildStarts(): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $agentId = $this->agentId('call-1');
        $listed = fn (): array => array_map(
            static fn (BackgroundChildStatusDTO $row): array => [$row->runId, $row->task, $row->status],
            self::getContainer()->get(BackgroundWorkSnapshotProvider::class)->snapshot($this->parent)->children,
        );
        $this->assertSame([], $listed());
        $this->path->modelCalls($this->parent, ['call-2' => ['agent_resume', ['agent_id' => $agentId, 'task' => 'continue']]]);
        $this->path->killToolWorkerAt(ApplyCommand::class, true);

        $this->assertSame([[$child, 'continue', 'running']], $listed());
        $this->path->redeliverTool();
        $this->assertSame([[$child, 'continue', 'running']], $listed());
        $this->path->modelSays($child, 'Report B');
        $this->assertSame([], $listed());
    }

    public function testResumeStillQueuedWhenItsCallTimesOutNeverStarts(): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $agentId = $this->agentId('call-1');
        $this->path->modelCalls($this->parent, ['call-2' => ['agent_resume', ['agent_id' => $agentId, 'task' => 'continue']]]);
        $this->path->killToolWorkerAt(ApplyCommand::class, true);
        $this->path->redeliverTool(pump: false);
        $this->time->sleep(self::PAST_DEADLINE);
        // The refusal is an event of the child, so it wakes the settled call. That must not become a cancel, which
        // the ended child would refuse with the next event.
        for ($handled = 0; $handled < 50 && $this->path->handleNext(); ++$handled) {
        }
        $this->assertLessThan(50, $handled);

        $this->assertDelivered('call-2', 'timed out', true);
        $this->assertFalse($this->path->awaitsModel($child));
        $this->assertSame(['follow_up'], array_column($this->path->payloads($child, 'agent_command_rejected'), 'kind'));
        $this->assertSame(['follow_up'], array_column($this->path->payloads($child, 'agent_command_queued'), 'kind'));
        $this->assertSame([], $this->path->payloads($child, 'agent_command_applied'));
        $this->assertSame('completed', $this->storedChildStatus());

        $this->resume('call-3', $agentId);
        $this->path->modelSays($child, 'Report B');
        $this->assertDelivered('call-3', 'Report B');
    }

    /** The interrupted task still waits in the child's mailbox when the next continuation arrives there. */
    public function testResumeWhoseCallTimedOutNeverRunsWithTheNextResume(): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $agentId = $this->agentId('call-1');
        $this->path->beforeOwnerSend(static function (object $message) use ($child): void {
            if ($message instanceof AdvanceRun && $child === $message->runId()) {
                throw new \RuntimeException('process died');
            }
        });
        $this->resume('call-2', $agentId, 'abandoned task');
        $this->time->sleep(self::PAST_DEADLINE);
        $this->restart();
        $this->assertDelivered('call-2', 'timed out', true);
        $this->assertFalse($this->path->awaitsModel($child));

        $this->resume('call-3', $agentId, 'next task');
        $this->assertSame(['next task'], $this->tasksGivenTo($child));
        $this->assertCount(1, $this->path->payloads($child, 'agent_command_rejected'));
        $this->path->modelSays($child, 'Report B');
        $this->assertDelivered('call-3', 'Report B');
        $this->assertSame('completed', $this->storedChildStatus());
    }

    /** The timed-out child ended by itself before it took the cancel, and the parent has resumed it since. */
    public function testCancelOfAnEarlierCallDoesNotStopTheNextResume(): void
    {
        $child = $this->launch();
        $this->time->sleep(self::PAST_DEADLINE);
        $this->assertTrue($this->path->handleNext());
        $late = $this->path->takeOwnerMessage(ApplyCommand::class);
        $this->path->modelSays($child, 'Report A');
        $this->assertDelivered('call-1', 'timed out', true);
        $this->assertSame('completed', $this->storedChildStatus());

        $this->resume('call-2', $this->agentId('call-1'));
        $events = \count([...self::getContainer()->get(EventStoreInterface::class)->allFor($child)]);
        self::getContainer()->get('agent.command.bus')->dispatch($late);
        $this->assertTrue($this->path->handleNext());
        $this->assertFalse($this->path->handleNext(), 'A dropped cancel wakes nobody.');
        $this->assertCount($events, [...self::getContainer()->get(EventStoreInterface::class)->allFor($child)]);

        $this->path->modelSays($child, 'Report B');
        $this->assertDelivered('call-2', 'Report B');
        $this->assertSame('completed', $this->storedChildStatus());
        $this->assertNotContains('cancel', array_column([...$this->path->payloads($child, 'agent_command_applied'), ...$this->path->payloads($child, 'agent_command_rejected')], 'kind'));
    }

    /** A retry can deliver the wake-up of the old call after the child has received its next task and before it starts it. */
    public function testLateWakeUpOfAnEarlierCallDoesNotEndTheNextResume(): void
    {
        $child = $this->launch();
        $this->time->sleep(self::PAST_DEADLINE);
        $this->path->pump();
        $this->assertDelivered('call-1', 'timed out', true);
        $this->path->modelSays($child, 'Report A', pump: false);
        $this->assertTrue($this->path->handleNext());
        $late = $this->path->takeOwnerMessage(DeliverDeferredSubagentBatchLifecycleMessage::class);
        $this->path->pump();

        $this->path->beforeOwnerSend(static function (object $message) use ($child, &$late): void {
            if (null !== $late && $message instanceof AdvanceRun && $child === $message->runId()) {
                [$wakeUp, $late] = [$late, null];
                self::getContainer()->get('agent.command.bus')->dispatch(new Envelope($wakeUp, [new ReceivedStamp('run_control')]));
            }
        });
        $this->resume('call-2', $this->agentId('call-1'));
        $this->assertNull($late);
        $this->assertSame([], $this->path->results($this->parent, 'call-2'));

        $this->path->modelSays($child, 'Report B');
        $this->assertDelivered('call-2', 'Report B');
        $this->assertSame('completed', $this->storedChildStatus());
    }

    /**
     * The resume has read the child's log when the late cancel of the timed-out call adds its refusal to it. The wake-up
     * of that call then writes the ended child with a newer position than the resume knows.
     */
    #[TestWith([false], 'before the resume is reserved')]
    #[TestWith([true], 'checked before the reservation, written after it')]
    public function testResumeNeverTakesTheEndThatAnEarlierCallWritesLate(bool $writesAfterReservation): void
    {
        [$child, $cancel] = $this->childThatEndedBeforeTheCancelOfItsTimeout();
        $worker = $this->resumeUpToItsReservation('call-2', $this->agentId('call-1'));

        $bus = self::getContainer()->get('agent.command.bus');
        $bus->dispatch(new Envelope($cancel, [new ReceivedStamp('run_control')]));
        $this->assertCount(1, $this->path->payloads($child, 'agent_command_rejected'));
        $wakeUp = $this->path->takeOwnerMessage(DeliverDeferredSubagentBatchLifecycleMessage::class);
        $owner = new \Fiber(static fn () => $bus->dispatch(new Envelope($wakeUp, [new ReceivedStamp('run_control')])));
        if ($writesAfterReservation) {
            $this->path->runUntil($owner, 'ORDER BY resume.id DESC', 'Beginning transaction');
            $this->path->runUntil($worker);
            try {
                $this->path->runUntil($owner);
                $this->fail('The write of a call that is no longer the current one is refused.');
            } catch (HandlerFailedException $refused) {
                $this->assertInstanceOf(OptimisticLockException::class, $refused->getPrevious());
            }
            $bus->dispatch(new Envelope($wakeUp, [new ReceivedStamp('run_control')]));
        } else {
            $this->path->runUntil($owner);
            $this->path->runUntil($worker);
        }
        $this->path->pump();
        $this->assertSame([], $this->path->results($this->parent, 'call-2'));

        $this->path->modelSays($child, 'Report B');
        $this->assertDelivered('call-2', 'Report B');
    }

    /** The user can write to an ended child. What it does then, before it takes the task of the resume, is not the resume's. */
    public function testResumeNeverTakesWhatTheChildDidBeforeItTookTheTask(): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $worker = $this->resumeUpToItsReservation('call-2', $this->agentId('call-1'));
        $this->path->runUntil($worker, 'INSERT INTO deferred_subagent_batch', 'FROM deferred_subagent_batch WHERE lifecycle_id');

        self::getContainer()->get(AgentRunnerInterface::class)->followUp($child, new AgentMessage('user', [['type' => 'text', 'text' => 'a question of the user']]));
        $this->path->pump();
        $this->path->modelSays($child, 'Answer for the user');
        $this->path->runUntil($worker);
        $this->path->pump();
        $this->assertSame([], $this->path->results($this->parent, 'call-2'));

        $this->path->modelSays($child, 'Report B');
        $this->assertDelivered('call-2', 'Report B');
    }

    /** The user stops the child while the task waits there behind a question of the user. The child rejects the task. */
    #[TestWith([false])]
    #[TestWith([true], 'the call timed out before')]
    public function testResumeRejectedByAStoppedChildEndsWithTheChild(bool $timedOut): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $agentId = $this->agentId('call-1');
        $this->resumeBehindAQuestionOfTheUser($child, $agentId);
        if ($timedOut) {
            $this->time->sleep(self::PAST_DEADLINE);
            $this->path->pump();
        }
        $runner = self::getContainer()->get(AgentRunnerInterface::class);
        $runner->cancel($child);
        $this->path->pump();
        $this->assertSame(['follow_up'], array_column($this->path->payloads($child, 'agent_command_rejected'), 'kind'));

        // The child has already gone on with the next message of the user when the wake-up of its end arrives.
        $runner->appendMessage($child, new AgentMessage('user', [['type' => 'text', 'text' => 'another message']]));
        $this->path->pump();
        $this->path->modelSays($child, 'Aborted answer', pump: false);
        $this->assertTrue($this->path->handleNext());
        $late = $this->path->takeOwnerMessage(DeliverDeferredSubagentBatchLifecycleMessage::class);
        $this->path->pump();
        $this->assertTrue($this->path->awaitsModel($child));
        self::getContainer()->get('agent.command.bus')->dispatch($late);
        $this->path->pump();
        $this->assertDelivered('call-2', $timedOut ? 'timed out' : 'was cancelled', $timedOut);

        $this->path->modelSays($child, 'Answer for the user');
        $this->resume('call-3', $agentId, 'next task');
        $this->path->modelSays($child, 'Report B');
        $this->assertDelivered('call-3', 'Report B');
        $this->assertSame(['a question of the user', 'next task'], $this->tasksGivenTo($child));
    }

    /** The next message of the user makes the child reject the task that still waits. Its run is not the timed-out call's. */
    public function testTimedOutResumeDoesNotStopTheChildTheUserGoesOnWith(): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $this->path->beforeOwnerSend(static function (object $message) use ($child): void {
            if ($message instanceof AdvanceRun && $child === $message->runId()) {
                throw new \RuntimeException('process died');
            }
        });
        $this->resume('call-2', $this->agentId('call-1'));
        $this->time->sleep(self::PAST_DEADLINE);
        $this->restart();
        $this->assertDelivered('call-2', 'timed out', true);

        self::getContainer()->get(AgentRunnerInterface::class)->followUp($child, new AgentMessage('user', [['type' => 'text', 'text' => 'a question of the user']]));
        $this->path->pump();
        $this->assertCount(1, $this->path->payloads($child, 'agent_command_rejected'));
        $this->assertSame(['a question of the user'], $this->tasksGivenTo($child));
        $this->assertNotContains('cancel', array_column($this->path->payloads($child, 'agent_command_applied'), 'kind'));
    }

    public function testResumeThatArrivesWhileTheChildRunsTheNextOneIsRefused(): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $agentId = $this->agentId('call-1');
        $this->path->modelCalls($this->parent, ['call-2' => ['agent_resume', ['agent_id' => $agentId, 'task' => 'abandoned task']]]);
        $this->path->killToolWorkerAt(ApplyCommand::class, true);
        $late = $this->path->takeOwnerMessage(ApplyCommand::class);
        $this->time->sleep(self::PAST_DEADLINE);
        $this->restart();
        $this->path->redeliverTool();
        $this->assertDelivered('call-2', 'timed out', true);

        $this->resume('call-3', $agentId, 'next task');
        self::getContainer()->get('agent.command.bus')->dispatch($late);
        $this->path->pump();
        $this->path->modelSays($child, 'Report B');

        $this->assertFalse($this->path->awaitsModel($child), 'The child ends with the task it was given last.');
        $this->assertSame(['next task'], $this->tasksGivenTo($child));
        $this->assertDelivered('call-3', 'Report B');
    }

    /**
     * The worker died after it sent its message to the child. Its redelivered call sees the cancelled parent, returns
     * an ordinary cancelled result and never waits for the child.
     */
    #[TestWith(['agent_resume'])]
    #[TestWith(['subagent'])]
    public function testCallSentToTheChildBeforeACrashEndsWithItsCancelledParent(string $tool): void
    {
        $runner = self::getContainer()->get(AgentRunnerInterface::class);
        $db = self::getContainer()->get('doctrine')->getConnection();
        if ('subagent' === $tool) {
            $this->path->modelCalls($this->parent, ['call-2' => ['subagent', ['agent' => 'scout', 'task' => 'inspect']]]);
            $this->path->killToolWorkerAt(StartRun::class, true);
            $child = $this->childRunId();
        } else {
            $this->path->modelSays($child = $this->launch(), 'Report A');
            $this->path->modelCalls($this->parent, ['call-2' => ['agent_resume', ['agent_id' => $this->agentId('call-1'), 'task' => 'continue']]]);
            $this->path->killToolWorkerAt(ApplyCommand::class, true);
        }
        $this->path->pump();
        $this->assertTrue($this->path->awaitsModel($child), 'The child works for the dead call.');

        $runner->cancel($this->parent);
        $this->path->pump();
        $this->assertStopRequested($child);
        $this->path->redeliverTool();
        $this->assertDelivered('call-2', 'cancel', true);
        $this->path->modelSays($child, 'Report B');

        $this->assertSame('cancelled', $this->storedChildStatus());
        $this->assertSame(['cancelled'], $db->fetchFirstColumn("SELECT outcome FROM deferred_subagent_batch WHERE parent_tool_call_id = 'call-2'"));
        $this->assertCount(1, $this->path->results($this->parent, 'call-2'));

        $runner->followUp($this->parent, new AgentMessage('user', [['type' => 'text', 'text' => 'go on']]));
        $this->path->pump();
        $this->resume('call-3', $db->fetchOne('SELECT agent_id FROM deferred_subagent_child'));
        $this->path->modelSays($child, 'Report C');
        $this->assertDelivered('call-3', 'Report C');
    }

    /** @return iterable<string, array{string, string}> */
    public static function lateReservations(): iterable
    {
        foreach (['subagent', 'agent_resume'] as $tool) {
            foreach (['while the parent commits its cancel', 'after that commit', 'in the next turn'] as $moment) {
                yield $tool.' '.$moment => [$tool, $moment];
            }
        }
    }

    /** The worker passed its cancellation checkpoint before the cancel, and reserves the invocation later. */
    #[DataProvider('lateReservations')]
    public function testParentCancelCatchesACallThatIsReservedLate(string $tool, string $moment): void
    {
        $runner = self::getContainer()->get(AgentRunnerInterface::class);
        $db = self::getContainer()->get('doctrine')->getConnection();
        $call = ['subagent', ['agent' => 'scout', 'task' => 'inspect']];
        if ('agent_resume' === $tool) {
            $this->path->modelSays($this->launch(), 'Report A');
            $call = ['agent_resume', ['agent_id' => $this->agentId('call-1'), 'task' => 'continue']];
        }
        $this->path->modelCalls($this->parent, ['call-2' => $call]);
        $worker = $this->path->toolWorker();
        // The second lookup belongs to the reservation, just before its transaction.
        $lookup = 'WHERE parent_run_id = ? AND parent_tool_call_id = ?';
        $this->path->runUntil($worker, $lookup, $lookup);
        $reservations = static fn (): array => $db->fetchAllAssociative("SELECT interruption_kind, outcome FROM deferred_subagent_batch WHERE parent_tool_call_id = 'call-2'");
        $this->assertSame([], $reservations());

        $runner->cancel($this->parent);
        if ('while the parent commits its cancel' === $moment) {
            $parentCommit = new \Fiber(fn () => $this->path->handleNext());
            // Between the look for waiting calls and the transaction.
            $this->path->runUntil($parentCommit, 'terminal_completion_enqueued_at IS NULL', 'FROM run_operational_state');
            $this->path->runUntil($worker, 'subagent' === $tool ? StartRun::class : ApplyCommand::class);
            $this->path->runUntil($parentCommit);
            $this->assertSame([['interruption_kind' => 'parent_cancelled', 'outcome' => null]], $reservations(), 'The commit of the cancel claims the call.');
        } else {
            $this->path->pump();
            if ('in the next turn' === $moment) {
                // The queue gives the call of the slow worker to another one, which ends the cancelled turn.
                $this->path->redeliverTool();
                $runner->followUp($this->parent, new AgentMessage('user', [['type' => 'text', 'text' => 'go on']]));
                $this->path->pump();
                $this->assertTrue($this->path->awaitsModel($this->parent));
            }
        }
        $this->path->runUntil($worker);
        $this->path->pump();
        $this->assertDelivered('call-2', 'after that commit' === $moment ? 'no longer waits for this call' : 'cancel', true);

        if ('while the parent commits its cancel' === $moment) {
            $child = $this->childRunId();
            if ('subagent' === $tool) {
                $this->assertStopRequested($child);
                $this->path->modelSays($child, 'Too late');
            }
            $this->assertFalse($this->path->awaitsModel($child));
            $this->assertSame('subagent' === $tool ? 'cancelled' : 'completed', $this->storedChildStatus(), 'A claimed continuation never starts.');
            $this->assertSame([['interruption_kind' => 'parent_cancelled', 'outcome' => 'cancelled']], $reservations());
        } else {
            $this->assertSame([], $reservations(), 'Nothing is reserved for a call that nobody waits for.');
            $this->assertSame('subagent' === $tool ? 0 : 1, (int) $db->fetchOne('SELECT COUNT(*) FROM run_operational_state WHERE parent_run_id = ?', [$this->parent]), 'No child starts.');
            $this->assertSame('subagent' === $tool ? [] : ['completed'], $db->fetchFirstColumn('SELECT terminal_status FROM deferred_subagent_child'));
        }
    }

    /** The redelivered call cannot tell whether the child has the continuation. The child does, so it must stay supervised. */
    #[DataProvider('abandonments')]
    public function testResumeSentBeforeACrashStaysSupervisedWhenItsEvidenceIsUnreadable(bool $parentCancel): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $this->path->modelCalls($this->parent, ['call-2' => ['agent_resume', ['agent_id' => $this->agentId('call-1'), 'task' => 'continue']]]);
        $this->path->killToolWorkerAt(ApplyCommand::class, true);
        $this->redeliverWithoutHistoryIndex($child);
        $this->assertTrue($this->path->awaitsModel($child), 'The child runs the continuation.');
        $this->assertSame([], $this->path->results($this->parent, 'call-2'));

        $parentCancel ? self::getContainer()->get(AgentRunnerInterface::class)->cancel($this->parent) : $this->time->sleep(self::PAST_DEADLINE);
        $this->path->pump();
        $this->assertStopRequested($child);
        $this->path->modelSays($child, 'Report B');
        $this->assertSame('cancelled', $this->storedChildStatus());
        $this->assertDelivered('call-2', $parentCancel ? 'cancel' : 'timed out', true);
    }

    #[DataProvider('abandonments')]
    public function testResumeNeverSentBeforeACrashLeavesTheChildResumableWhenItsEvidenceIsUnreadable(bool $parentCancel): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $agentId = $this->agentId('call-1');
        $this->path->modelCalls($this->parent, ['call-2' => ['agent_resume', ['agent_id' => $agentId, 'task' => 'continue']]]);
        $this->path->killToolWorkerAt(ApplyCommand::class, false);
        $this->redeliverWithoutHistoryIndex($child);
        $this->assertFalse($this->path->awaitsModel($child));
        $this->assertSame([], $this->path->results($this->parent, 'call-2'));

        $runner = self::getContainer()->get(AgentRunnerInterface::class);
        $parentCancel ? $runner->cancel($this->parent) : $this->time->sleep(self::PAST_DEADLINE);
        $this->path->pump();
        $this->assertDelivered('call-2', $parentCancel ? 'cancel' : 'timed out', true);
        $this->assertSame($parentCancel ? 'cancelled' : 'failed', self::getContainer()->get(DeferredSubagentBatchRepository::class)->findOwnedChildStatuses($this->parent, includeHistory: true)[0]['status']);
        $this->assertSame('completed', $this->storedChildStatus());
        $this->assertSame([], $this->path->payloads($child, 'agent_command_rejected'));

        if ($parentCancel) {
            $runner->followUp($this->parent, new AgentMessage('user', [['type' => 'text', 'text' => 'go on']]));
            $this->path->pump();
        }
        $this->resume('call-3', $agentId);
        $this->path->modelSays($child, 'Report B');
        $this->assertDelivered('call-3', 'Report B');
    }

    /** The call got an error as its result while its child already ran, and a parallel call keeps the parent's step open. */
    public function testChildWhoseCallCouldNotBeRegisteredCanBeResumedAfterItEnded(): void
    {
        $this->path->failStatement('INSERT INTO deferred_subagent_batch', 'INSERT INTO tool_deferred_completion');
        $children = $this->launchTwo();
        $this->assertDelivered('call-1', 'database is locked', true);
        $this->path->modelSays($children['call-1'], 'Report A');
        $this->assertSame([], $this->path->results($this->parent, 'call-2'));
        $this->path->modelSays($children['call-2'], 'Report B');
        $this->assertDelivered('call-2', 'Report B');
        $this->assertDelivered('call-1', 'database is locked', true);

        $agentId = self::getContainer()->get(DeferredSubagentChildRepository::class)->findEntry($children['call-1'])->agentId;
        $this->assertStringContainsString('Report A', $this->retrieve('call-3', $agentId));
        $this->resume('call-4', $agentId, 'next task');
        $this->path->modelSays($children['call-1'], 'Report C');
        $this->assertDelivered('call-4', 'Report C');
    }

    /** The parent has the error of the failed registration, and the child still sends its progress to that card. */
    #[TestWith([false], 'live')]
    #[TestWith([true], 'reopened')]
    public function testLateProgressLeavesTheCardOfAFinishedCallAsItIs(bool $reopened): void
    {
        $this->path->failStatement('INSERT INTO deferred_subagent_batch', 'INSERT INTO tool_deferred_completion');
        $children = $this->launchTwo();
        $this->assertDelivered('call-1', 'database is locked', true);
        $transcripts = self::getContainer()->get(ChildRunTranscriptSnapshotProvider::class);
        $projector = new TranscriptProjector(self::getContainer()->get('event_dispatcher'));
        $card = static fn (): TranscriptBlock => array_values(array_filter($projector->blocks(), static fn (TranscriptBlock $block): bool => 'tool_result_call-1' === $block->id))[0];
        if ($reopened) {
            $projector->replaceProjectedBlocks($transcripts->snapshot($this->parent)->transcriptBlocks);
        } else {
            array_map($projector->accept(...), $transcripts->snapshot($this->parent)->replayEvents);
        }
        $final = $card();
        $this->assertStringContainsString('database is locked', $final->text);
        $this->assertFalse($final->streaming);

        $this->shown->drain('');
        $this->path->modelSays($children['call-1'], 'Report A');
        $late = array_filter($this->shown->drain($this->parent), static fn (RuntimeEvent $event): bool => 'call-1' === ($event->payload['tool_call_id'] ?? null));
        $this->assertNotSame([], $late);
        array_map($projector->accept(...), $late);
        $this->assertEquals($final, $card());
    }

    /** Progress is not stored, and a screen that is still attaching drops what is sent to it. */
    public function testReopenedSessionShowsTheCardOfEveryRunningCallBeforeItsChildGoesOn(): void
    {
        $children = $this->launchTwo();
        $this->restart();
        $cards = $this->cardsAtAttach();
        $this->assertSame(['call-1', 'call-2'], array_keys($cards));
        foreach ($children as $callId => $child) {
            $this->assertTrue($cards[$callId]['streaming']);
            $this->assertSame([$child, 'inspect '.$callId, 'running'], self::identity($cards[$callId]));
        }
    }

    public function testReopenedSessionKeepsHealthyCardsWhenOneProjectionIsCorrupt(): void
    {
        $children = $this->launchTwo();
        self::getContainer()->get('doctrine')->getConnection()->executeStatement("UPDATE deferred_subagent_child SET child_lifecycle_projection = '{\"child_status\":\"bogus\"}' WHERE child_run_id = ?", [$children['call-2']]);
        $this->sealView();

        $cards = $this->cardsAtAttach();
        $this->assertSame([$children['call-1'], 'inspect call-1', 'running'], self::identity($cards['call-1']));
        $this->assertArrayNotHasKey('subagent_progress', $cards['call-2']['meta']);
    }

    public function testReopenedSessionShowsAQueuedResumeAndLeavesSettledCardsAsTheyAre(): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $agentId = $this->agentId('call-1');
        $this->path->modelCalls($this->parent, ['call-2' => ['agent_resume', ['agent_id' => $agentId, 'task' => 'continue']]]);
        // The child has not taken the task yet: that waits in the owner queue.
        $this->path->runUntil($this->path->toolWorker());
        $this->restart();
        $cards = $this->cardsAtAttach();
        $this->assertTrue($cards['call-2']['streaming']);
        $this->assertSame([$child, 'continue', 'running'], self::identity($cards['call-2']));
        // The finished call of the same child keeps its own final snapshot.
        $this->assertFalse($cards['call-1']['streaming']);
        $this->assertSame([$child, 'inspect', 'completed'], self::identity($cards['call-1']));

        self::getContainer()->get(AgentRunnerInterface::class)->cancel($this->parent);
        $this->path->pump();
        $this->restart();
        $cancelled = $this->cardsAtAttach()['call-2'];
        $this->assertFalse($cancelled['streaming']);
        self::getContainer()->get(AgentRunnerInterface::class)->followUp($this->parent, new AgentMessage('user', [['type' => 'text', 'text' => 'go on']]));
        $this->path->pump();
        $this->resume('call-3', $agentId, 'next task');
        $this->restart();
        $cards = $this->cardsAtAttach();
        $this->assertSame([$child, 'next task', 'running'], self::identity($cards['call-3']));
        $this->assertSame($cancelled, $cards['call-2']);

        $this->path->modelSays($child, 'Report C');
        // The second lookup of a call would fail, and all three calls are settled.
        $lookup = 'FROM deferred_subagent_batch WHERE parent_run_id = ? AND parent_tool_call_id';
        $this->path->failStatement($lookup, $lookup);
        $this->sealView();
        $this->assertSame($cancelled, $this->cardsAtAttach()['call-2']);
    }

    /** @param string $update what the row of the running call holds instead */
    #[TestWith(["UPDATE deferred_subagent_child SET child_lifecycle_projection = '{\"child_status\":\"bogus\"}'"], 'unreadable child')]
    #[TestWith(['DELETE FROM deferred_subagent_batch'], 'no call')]
    #[TestWith(["UPDATE deferred_subagent_batch SET launch_status = 'failed'"], 'failed launch')]
    public function testSessionOpensWithAPlainCardWhenItsCallHasNoSnapshot(string $update): void
    {
        $this->launch();
        self::getContainer()->get('doctrine')->getConnection()->executeStatement($update);
        $this->sealView();

        $card = $this->cardsAtAttach()['call-1'];
        $this->assertSame([true, 'Running…'], [$card['streaming'], $card['text']]);
        $this->assertArrayNotHasKey('subagent_progress', $card['meta']);
    }

    /** The view is just below its budget of 4 MiB without the snapshot, and above it with the snapshot. */
    public function testSnapshotOfARunningCallKeepsAFullViewInItsBudget(): void
    {
        $this->path->modelSays($this->parent, 'OLD ANSWER '.str_repeat('x', 4 * 1024 * 1024 - 500_000));
        self::getContainer()->get(AgentRunnerInterface::class)->followUp($this->parent, new AgentMessage('user', [['type' => 'text', 'text' => 'delegate more']]));
        $this->path->pump();
        $child = $this->launch(['task' => str_repeat('t', 180_000)]);
        $this->sealView();

        $this->assertSame([$child, 'running'], [self::identity($this->cardsAtAttach()['call-1'])[0], self::identity($this->cardsAtAttach()['call-1'])[2]]);
    }

    public function testOversizedSnapshotCannotPreventOpeningAnUntrimmableView(): void
    {
        $child = $this->launch();
        self::getContainer()->get('doctrine')->getConnection()->executeStatement('UPDATE deferred_subagent_child SET task = ? WHERE child_run_id = ?', [str_repeat('t', 4 * 1024 * 1024), $child]);
        $this->sealView();

        $this->assertArrayNotHasKey('subagent_progress', $this->cardsAtAttach()['call-1']['meta']);
    }

    public function testParentCancelLeavesABackgroundedChildRunning(): void
    {
        $child = $this->launch(['backgrounded' => true]);
        self::getContainer()->get(AgentRunnerInterface::class)->cancel($this->parent);
        // The cancelled model request ends, and with it the parent's turn.
        $this->path->modelSays($this->parent, 'Aborted.');
        $this->assertSame([['reason' => 'cancelled', 'error_message' => 'Run cancelled by command.']], $this->path->payloads($this->parent, 'agent_end'));
        $this->assertSame([], $this->path->payloads($child, 'agent_end'));
        $this->restart();
        $this->assertSame([], $this->path->payloads($child, 'agent_end'));

        $this->path->modelSays($child, 'Report A');
        $this->assertSame('completed', $this->storedChildStatus());
        $this->assertSame(1, $this->noticesOf('Report A'));
    }

    public function testReplayedCardTakesItsToolNameAndFinalStateFromTheToolResult(): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        $this->resume('call-2', $this->agentId('call-1'));
        $this->time->sleep(self::PAST_DEADLINE);
        $this->path->pump();

        $this->assertSame([], $this->path->payloads($this->parent, 'tool_execution_update'), 'Progress is not stored.');
        $cards = [];
        foreach (self::getContainer()->get(ChildRunTranscriptSnapshotProvider::class)->snapshot($this->parent)->transcriptBlocks as $block) {
            if (TranscriptBlockKindEnum::ToolResult === $block->kind) {
                $cards[$block->meta['tool_call_id']] = [$block->meta['tool_name'], $block->meta['subagent_progress']->status, $block->meta['subagent_progress']->agentRunId, $block->meta['subagent_final']];
            }
        }
        $this->assertSame(['call-1' => ['subagent', 'completed', $child, true], 'call-2' => ['agent_resume', 'failed', $child, true]], $cards);
    }

    public function testResultOfAChildLaunchedBeforeTheUpgradeHasNoAgentIdLine(): void
    {
        $child = $this->launch();
        self::getContainer()->get('doctrine')->getConnection()->executeStatement('UPDATE deferred_subagent_child SET agent_id = NULL WHERE child_run_id = ?', [$child]);
        $this->path->modelSays($child, 'Report A');

        $results = $this->path->results($this->parent, 'call-1');
        $this->assertCount(1, $results);
        $this->assertSame('Subagent scout completed.', $results[0]['result']['details']['handoff_summary']);
        $this->assertStringNotContainsString('agent_id', json_encode($results, \JSON_THROW_ON_ERROR));
    }

    /** The run ends with the first result it gets, and answers the call beside it itself: that result has no snapshot. */
    public function testEveryCancelledParallelCallIsShownAfterTheSessionIsReopened(): void
    {
        $children = $this->launchTwo();
        self::getContainer()->get(AgentRunnerInterface::class)->cancel($this->parent);
        $this->path->pump();
        foreach ($children as $child) {
            $this->path->modelSays($child, 'Late report');
        }
        $this->restart();

        $shown = static function (string $parent): array {
            $shown = [];
            foreach (self::getContainer()->get(SessionReplayCoordinator::class)->transcriptAtPosition($parent, null)->transcriptBlocks as $block) {
                if (\in_array($block->kind, [TranscriptBlockKindEnum::ToolCall, TranscriptBlockKindEnum::ToolResult], true)) {
                    $shown[$block->meta['tool_call_id']][$block->kind->value] = $block;
                }
            }

            return $shown;
        };
        $before = $shown($this->parent);
        $this->assertSame(['call-1', 'call-2'], array_keys($before));
        $this->assertSame('cancelled', $before['call-1']['tool_result']->meta['subagent_progress']->status);
        $this->assertSame('inspect call-2', $before['call-2']['tool_call']->meta['arguments']['task']);
        $this->assertSame(['Cancelled', true, 'subagent'], [$before['call-2']['tool_result']->text, $before['call-2']['tool_result']->meta['cancelled'], $before['call-2']['tool_result']->meta['tool_name']]);

        // A past card does not depend on what happens to the child later.
        self::getContainer()->get(AgentRunnerInterface::class)->followUp($this->parent, new AgentMessage('user', [['type' => 'text', 'text' => 'go on']]));
        $this->path->pump();
        $this->resume('call-3', self::getContainer()->get(DeferredSubagentChildRepository::class)->findEntry($children['call-2'])->agentId);
        $after = $shown($this->parent);
        $this->assertArrayHasKey('call-3', $after);
        $this->assertEquals($before['call-2'], $after['call-2']);
    }

    public function testStillCancellingChildIsNotPresentedAsCancelled(): void
    {
        $child = $this->launch();
        self::getContainer()->get(AgentRunnerInterface::class)->cancel($child);
        $this->path->pump();
        $this->assertSame('cancelling', $this->storedChildStatus());
        $this->assertNotContains('cancelled', $this->shownStatuses());

        $this->path->modelSays($child, 'Report A');
        $this->assertContains('cancelled', $this->shownStatuses());
        $this->assertDelivered('call-1', 'cancelled');
    }

    public function testDeletingASessionDeletesItsSubagentRows(): void
    {
        $child = $this->launch();
        $this->path->modelSays($child, 'Report A');
        self::getContainer()->get(HatfieldSessionStore::class)->deleteSession($this->parent);

        $db = self::getContainer()->get('doctrine')->getConnection();
        $this->assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM deferred_subagent_child'));
        $this->assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM deferred_subagent_batch'));
        $this->assertSame([], $db->fetchFirstColumn('SELECT run_id FROM run_operational_state WHERE run_id IN (?, ?)', [$this->parent, $child]));
    }

    protected function afterKernelBoot(): void
    {
        $this->systemClock = Clock::get();
        Clock::set($this->time = new MockClock());
        SubagentPathHarness::writeAgentDefinition($this->isolatedCwd());
        SubagentPathHarness::writeAgentDefinition($this->isolatedCwd(), 'shell', 'bash');
        $this->path = new SubagentPathHarness($c = self::getContainer());
        $c->set(DeferredSubagentBatchProgressDeliveryService::class, new DeferredSubagentBatchProgressDeliveryService(
            $c->get(DeferredSubagentBatchProgressSnapshotFactory::class), $c->get(NormalizerInterface::class), $this->shown = new RecordingRuntimeEventSink(), true,
        ));
        $this->parent = $this->path->startParent();
    }

    protected static function createKernel(array $options = []): Kernel
    {
        return new SqlLoggingKernel('test', false);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return string the run id of the running child
     */
    private function launch(array $arguments = []): string
    {
        $this->path->modelCalls($this->parent, ['call-1' => ['subagent', $arguments + ['agent' => 'scout', 'task' => 'inspect']]]);
        $this->path->runTools();

        return $this->childRunId();
    }

    private function resume(string $callId, string $agentId, string $task = 'continue'): void
    {
        $this->path->modelCalls($this->parent, [$callId => ['agent_resume', ['agent_id' => $agentId, 'task' => $task]]]);
        $this->path->runTools();
    }

    /** @return list<string> the texts of the continuations that entered the child's history */
    private function tasksGivenTo(string $child): array
    {
        $applied = array_filter($this->path->payloads($child, 'agent_command_applied'), static fn (array $payload): bool => 'follow_up' === $payload['kind']);

        return array_column($applied, 'text');
    }

    /** @param array<string, mixed> $arguments */
    private function retrieve(string $callId, string $agentId, array $arguments = []): string
    {
        $this->path->modelCalls($this->parent, [$callId => ['agent_retrieve', ['agent_id' => $agentId] + $arguments]]);
        $this->path->runTools();

        return $this->textOf($callId);
    }

    /**
     * The controller dies with everything it had queued or loaded, and a new one opens the session.
     */
    /** @return array{string, ApplyCommand} the child of `call-1`, and the cancel it has not received yet */
    private function childThatEndedBeforeTheCancelOfItsTimeout(): array
    {
        $child = $this->launch();
        $this->time->sleep(self::PAST_DEADLINE);
        $this->assertTrue($this->path->handleNext());
        $cancel = $this->path->takeOwnerMessage(ApplyCommand::class);
        $this->path->pump();
        $this->assertDelivered('call-1', 'timed out', true);
        $this->path->modelSays($child, 'Report A', pump: false);
        $this->assertTrue($this->path->handleNext());
        // The row stays behind the log: the wake-up of the child's last commit is lost.
        $this->path->takeOwnerMessage(DeliverDeferredSubagentBatchLifecycleMessage::class);

        return [$child, $cancel];
    }

    /** @return \Fiber<mixed, mixed, mixed, mixed> the tool worker, which has read the child's log and reserves next */
    private function resumeUpToItsReservation(string $callId, string $agentId): \Fiber
    {
        $this->path->modelCalls($this->parent, [$callId => ['agent_resume', ['agent_id' => $agentId, 'task' => 'continue']]]);
        $worker = $this->path->toolWorker();
        $this->path->runUntil($worker, 'SELECT * FROM deferred_subagent_child WHERE child_run_id', 'FROM deferred_subagent_batch WHERE parent_run_id = ? AND parent_tool_call_id');

        return $worker;
    }

    /** `call-2` resumes the ended child, but a question of the user reaches it first and keeps it busy. */
    private function resumeBehindAQuestionOfTheUser(string $child, string $agentId): void
    {
        $worker = $this->resumeUpToItsReservation('call-2', $agentId);
        $this->path->runUntil($worker, 'INSERT INTO deferred_subagent_batch', 'FROM deferred_subagent_batch WHERE lifecycle_id');
        self::getContainer()->get(AgentRunnerInterface::class)->followUp($child, new AgentMessage('user', [['type' => 'text', 'text' => 'a question of the user']]));
        $this->path->pump();
        $this->path->runUntil($worker);
        $this->path->pump();
        $this->assertTrue($this->path->awaitsModel($child));
    }

    private function restart(?\Closure $first = null): void
    {
        $_ENV['HATFIELD_SESSION_ID'] = $this->parent;
        self::$kernel->shutdown();
        self::bootKernel(['environment' => 'test', 'debug' => false]);
        $this->path->restart(self::getContainer(), $this->parent, $first);
    }

    /** The worker cannot look for the continuation in the child's log, because the index of that log does not open. */
    private function redeliverWithoutHistoryIndex(string $child): void
    {
        $index = \dirname(self::getContainer()->get(RunHistorySourceProviderInterface::class)->historySource($child)->path).'/history-index.sqlite';
        rename($index, $index.'.away');
        mkdir($index);
        $this->path->redeliverTool(pump: false);
        rmdir($index);
        rename($index.'.away', $index);
        $this->path->pump();
    }

    /** @return array<string, string> child run ids by parent call */
    private function launchTwo(): array
    {
        $calls = [];
        foreach (['call-1', 'call-2'] as $callId) {
            $calls[$callId] = ['subagent', ['agent' => 'scout', 'task' => 'inspect '.$callId]];
        }
        $this->path->modelCalls($this->parent, $calls);
        $this->path->runTools();

        $children = self::getContainer()->get('doctrine')->getConnection()->fetchAllKeyValue('SELECT batch.parent_tool_call_id, child.child_run_id FROM deferred_subagent_batch batch JOIN deferred_subagent_child child ON child.batch_lifecycle_id = batch.lifecycle_id ORDER BY batch.id');
        $this->assertCount(2, $children, 'Both children run at the same time.');

        return $children;
    }

    private function sealView(): void
    {
        $producer = self::getContainer()->get(SessionBootstrapProducer::class);
        $producer->prepare($this->parent);
        $producer->seal();
    }

    /** @return array<string, array<string, mixed>> the tool results a screen mounts when it opens the session, by call */
    private function cardsAtAttach(): array
    {
        $files = glob(self::getContainer()->get(HatfieldSessionStore::class)->resolveSessionsBasePath().'/'.$this->parent.'/runtime/bootstrap/*.jsonl');
        $this->assertCount(1, $files);
        $cards = [];
        foreach (file($files[0]) as $line) {
            $record = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
            if ('block' === $record['kind'] && TranscriptBlockKindEnum::ToolResult->value === $record['data']['kind']) {
                $cards[$record['data']['meta']['tool_call_id']] = $record['data'];
            }
        }

        return $cards;
    }

    /**
     * @param array<string, mixed> $card
     *
     * @return list<string|null> the child run, its task and its status
     */
    private static function identity(array $card): array
    {
        $progress = $card['meta']['subagent_progress'] ?? [];

        return [$progress['agent_run_id'] ?? null, $progress['task_summary'] ?? null, $progress['status'] ?? null];
    }

    private function artifactStatus(string $childRunId): ?string
    {
        return self::getContainer()->get(DeferredSubagentChildRepository::class)->findEntry($childRunId)?->status->value;
    }

    private function childRunId(): string
    {
        $ids = self::getContainer()->get('doctrine')->getConnection()->fetchFirstColumn('SELECT child_run_id FROM deferred_subagent_child');
        $this->assertCount(1, $ids);

        return $ids[0];
    }

    /** @return list<string> child statuses shown on the parent's cards */
    private function shownStatuses(): array
    {
        return array_map(static fn (RuntimeEvent $event): string => $event->payload['subagent_progress']['status'], $this->shown->drain($this->parent));
    }

    private function launchStatus(): string
    {
        return self::getContainer()->get('doctrine')->getConnection()->fetchOne('SELECT launch_status FROM deferred_subagent_batch');
    }

    private function storedChildStatus(): string
    {
        $projection = self::getContainer()->get('doctrine')->getConnection()->fetchOne('SELECT child_lifecycle_projection FROM deferred_subagent_child');

        return json_decode($projection, true, flags: \JSON_THROW_ON_ERROR)['child_status'];
    }

    private function assertStopRequested(string $child): void
    {
        $kinds = array_column($this->path->payloads($child, 'agent_command_queued'), 'kind');
        $kinds = [...$kinds, ...array_column($this->path->payloads($child, 'agent_command_applied'), 'kind')];
        $this->assertContains('cancel', $kinds);
    }

    private function assertDelivered(string $callId, string $text, bool $isError = false): void
    {
        $this->assertStringContainsString($text, $this->textOf($callId));
        $this->assertSame($isError, $this->path->results($this->parent, $callId)[0]['is_error']);
    }

    private function textOf(string $callId): string
    {
        $results = $this->path->results($this->parent, $callId);
        $this->assertCount(1, $results, 'Call '.$callId.' must have exactly one result.');

        return implode("\n", array_column($results[0]['result']['content'], 'text'));
    }

    private function agentId(string $callId): string
    {
        return $this->path->results($this->parent, $callId)[0]['result']['structuredContent']['agent_id'];
    }

    /** Messages given to the parent's model, tool results aside, that contain the text. */
    private function noticesOf(string $text): int
    {
        return \count(array_filter(
            $this->path->payloads($this->parent, 'agent_command_applied'),
            static fn (array $payload): bool => str_contains(json_encode($payload, \JSON_THROW_ON_ERROR), $text),
        ));
    }
}

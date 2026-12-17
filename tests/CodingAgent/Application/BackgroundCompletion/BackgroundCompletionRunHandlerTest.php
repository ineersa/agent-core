<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Application\BackgroundCompletion;

use Ineersa\AgentCore\Application\Pipeline\AdvanceRunHandler;
use Ineersa\AgentCore\Application\Pipeline\ApplyCommandHandler;
use Ineersa\AgentCore\Application\Pipeline\HandlerResult;
use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Run\PendingHumanInputRequestDTO;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunDirectory;
use Ineersa\CodingAgent\Application\BackgroundCompletion\BackgroundCompletionConsumptionPolicy;
use Ineersa\CodingAgent\Application\BackgroundCompletion\BackgroundCompletionDispositionEnum;
use Ineersa\CodingAgent\Application\BackgroundCompletion\BackgroundCompletionRunHandler;
use Ineersa\CodingAgent\Application\BackgroundCompletion\DTO\BackgroundCompletionProvenanceDTO;
use Ineersa\CodingAgent\Application\BackgroundCompletion\DTO\BackgroundCompletionReceiptDTO;
use Ineersa\CodingAgent\Application\Message\DTO\DeliverBackgroundCompletionDTO;
use Ineersa\CodingAgent\Entity\BackgroundCompletionReceiptRepository;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\Replay\SessionResumeMetadataProjection;
use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Ineersa\CodingAgent\Tests\Support\SubmissionFixture;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class BackgroundCompletionRunHandlerTest extends IsolatedKernelTestCase
{
    public function testPendingBashWorkWrittenBeforeCleanupStillDecodes(): void
    {
        // The mailbox, transition journal and queue store native PHP objects.
        // Every Bash delivery through 0.3.11 carried these null properties too.
        $origin = ['kind' => 'bash', 'process_id' => 41];
        $serializer = new PhpSerializer();
        foreach ([
            new BackgroundCompletionProvenanceDTO('job', 'owner'),
            new BackgroundCompletionReceiptDTO('job', 'owner', 'owner', 'owner', 'owner', 'done', 'done', BackgroundCompletionDispositionEnum::Pending, $origin),
            new DeliverBackgroundCompletionDTO('owner', 'job', 'done', origin: $origin),
        ] as $message) {
            $fields = (array) $message;
            $fields['deferredId'] = null;
            if (!$message instanceof BackgroundCompletionProvenanceDTO) {
                $fields['invocation'] = null;
            }
            $body = $serializer->encode(new Envelope((object) $fields))['body'];
            $legacy = str_replace('O:8:\\"stdClass\\"', \sprintf('O:%d:\\"%s\\"', \strlen($message::class), addslashes($message::class)), $body);
            $decoded = $serializer->decode(['body' => $legacy])->getMessage();
            $this->assertInstanceOf($message::class, $decoded);
            $this->assertSame('job', $decoded->identity);
            $this->assertSame($message->origin ?? null, $decoded->origin ?? null);
        }
    }

    #[TestWith(['bash', RunStatus::WaitingHuman, true])]
    #[TestWith(['subagent', RunStatus::WaitingHuman, true])]
    #[TestWith(['bash', RunStatus::WaitingHuman, false])]
    #[TestWith(['subagent', RunStatus::Running, true])]
    public function testPassiveCompletionDefersForHumanWait(string $kind, RunStatus $status, bool $pendingRequest): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $question = PendingHumanInputRequestDTO::modelTurnFromInterruptPayload(['question_id' => 'pending-question']);
        $waiting = $f->parentState->with(['status' => $status, 'pendingToolCalls' => [], 'activeStepId' => null, 'pendingHumanInputRequests' => $pendingRequest ? [$question] : []]);
        $handler = $c->get(BackgroundCompletionRunHandler::class);
        $accepted = $handler->handle(new DeliverBackgroundCompletionDTO($f->parent, 'passive-result', 'Result', origin: ['kind' => $kind]), $waiting);
        $this->commit($waiting, $accepted);
        $advance = $c->get(AdvanceRunHandler::class)->handle(new AdvanceRun($f->parent, 1, 'boundary', 1, 'boundary'), $accepted->nextState);
        $this->assertNull($advance->nextState);
        $this->assertSame([], $advance->events);
        $this->assertCount(1, $c->get(CommandStoreInterface::class)->pending($f->parent));
        $this->assertSame(BackgroundCompletionDispositionEnum::Pending, $c->get(BackgroundCompletionReceiptRepository::class)->receipt('passive-result')->disposition);
    }

    public function testExplicitRunCancellationStillClearsQuestionWithPendingCompletion(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $waiting = $f->parentState->with(['status' => RunStatus::WaitingHuman, 'pendingToolCalls' => [], 'activeStepId' => null, 'pendingHumanInputRequests' => [PendingHumanInputRequestDTO::modelTurnFromInterruptPayload(['question_id' => 'pending-question'])]]);
        $accepted = $c->get(BackgroundCompletionRunHandler::class)->handle(new DeliverBackgroundCompletionDTO($f->parent, 'passive-result', 'Result'), $waiting);
        $this->commit($waiting, $accepted);
        $cancelled = $c->get(ApplyCommandHandler::class)->handle(new ApplyCommand($f->parent, 1, 'cancel', 1, 'cancel', CoreCommandKind::Cancel), $accepted->nextState);
        $this->assertSame(RunStatus::Cancelled, $cancelled->nextState->status);
        $this->assertSame([], $cancelled->nextState->pendingHumanInputRequests);
    }

    #[TestWith(['bash'])]
    #[TestWith(['subagent'])]
    public function testFrozenOriginSurvivesForwardRetryCanonicalReplayAndConsumption(string $kind): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $f->append($f->child, 4, 1, 'agent_end', ['reason' => 'completed']);
        $child = $f->childState->with(['lastSeq' => 4, 'status' => RunStatus::Completed]);
        $origin = ['kind' => $kind, 'tool_call_id' => 'original-call'];
        $origin += 'bash' === $kind
            ? ['process_id' => 71, 'pid' => 1234]
            : ['lifecycle_id' => $f->lifecycle, 'children' => [['run_id' => 'grandchild', 'artifact_id' => 'original-artifact']]];
        $delivery = new DeliverBackgroundCompletionDTO($f->child, 'opaque-identity', 'Exact producer body', origin: $origin);
        $handler = $c->get(BackgroundCompletionRunHandler::class);
        $source = $handler->handle($delivery, $child);
        $this->commit($child, $source);
        $receipts = $c->get(BackgroundCompletionReceiptRepository::class);
        $this->assertSame($origin, $receipts->receipt($delivery->identity)->origin);
        $forward = $source->postCommitEffects[0];
        $this->assertInstanceOf(DeliverBackgroundCompletionDTO::class, $forward);
        $this->assertSame($f->parent, $forward->runId());
        $this->assertSame($f->child, $forward->sourceRunId);
        $this->assertSame($origin, $forward->origin);
        $this->assertSame(\sprintf("Background completion from child owner scout agent_id: %s. The child was not resumed.\n\n%s", $f->agentId, $delivery->text), $forward->text);

        // A resumed producer or transport retry cannot replace frozen attribution.
        $retry = $handler->handle(new DeliverBackgroundCompletionDTO($f->child, $delivery->identity, 'Different body', origin: ['kind' => 'other']), $child->with(['status' => RunStatus::Running]));
        $this->assertEquals($forward, $retry->postCommitEffects[0]);
        $accepted = $handler->handle($forward, $f->parentState);
        $this->commit($f->parentState, $accepted);
        $queued = $accepted->events[0];
        $this->assertSame('agent_command_queued', $queued->type);
        $mapper = $c->get(RuntimeEventMapper::class);
        $this->assertNull($mapper->toRuntimeEvent($queued), 'Presentation suppression must not prevent mailbox admission.');
        $this->assertCount(1, $c->get(CommandStoreInterface::class)->pending($f->parent));
        $resume = new SessionResumeMetadataProjection();
        $resume->observe($queued, $mapper->toRuntimeEvent($queued), true);
        $this->assertSame([], $resume->toArray()['queued_messages']);
        $advance = $c->get(AdvanceRunHandler::class)->handle(new AdvanceRun($f->parent, 1, 'boundary', 1, 'boundary'), $accepted->nextState->with(['pendingToolCalls' => [], 'activeStepId' => null]));
        $this->commit($accepted->nextState, $advance);
        $this->assertSame([], $c->get(CommandStoreInterface::class)->pending($f->parent));
        $receipt = $receipts->receipt($delivery->identity);
        $this->assertSame(BackgroundCompletionDispositionEnum::Consumed, $receipt->disposition);
        $this->assertSame($origin, $receipt->origin);
        $this->assertSame([], $handler->handle($delivery, $child)->events);

        $events = $c->get(SessionRunEventStore::class)->allFor($f->parent);
        $applied = array_find($events, static fn (RunEvent $event): bool => 'agent_command_applied' === $event->type && 'opaque-identity' === ($event->payload['idempotency_key'] ?? null));
        $this->assertInstanceOf(RunEvent::class, $applied);
        $this->assertSame('user', $applied->payload['message']['role']);
        $this->assertSame($forward->text, $applied->payload['text']);
        $runtime = $mapper->toRuntimeEvent($applied);
        $this->assertSame(RuntimeEventTypeEnum::ModelNotification->value, $runtime->type);
        $provenance = $runtime->payload['metadata']['background_completion'];
        $this->assertSame($f->child, $provenance['run_id']);
        $this->assertSame('opaque-identity', $provenance['identity']);
        foreach ($origin as $key => $value) {
            $this->assertSame($value, $provenance[$key]);
        }
        $projector = new TranscriptProjector($c->get('event_dispatcher'), new TranscriptProjectionState());
        $projector->accept($runtime);
        $block = $projector->blocks()[0];
        $this->assertSame(TranscriptBlockKindEnum::System, $block->kind);
        $this->assertSame($forward->text, $block->text);
        $this->assertSame($provenance, $block->meta['producer_metadata']['background_completion']);
        $replayed = $c->get(RunStateReducer::class)->replay(new RunState($f->parent, RunStatus::Running), $events);
        $message = $replayed->messages[array_key_last($replayed->messages)];
        $this->assertSame('user', $message->role);
        $this->assertSame($forward->text, $message->content[0]['text']);
        $this->assertSame($provenance, $message->metadata['background_completion']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testChildCompletionStillForwardsWhenTheOwnerAgentIdIsUnavailable(bool $corrupt): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $f->append($f->child, 4, 1, 'agent_end', ['reason' => 'completed']);
        $child = $f->childState->with(['lastSeq' => 4, 'status' => RunStatus::Completed]);
        // The owner was already located; only its label lookup later fails.
        $this->assertNotNull($c->get(AgentChildRunDirectory::class)->locate($f->child));
        $path = $c->get(SessionAgentArtifactPathResolver::class)->registryPath($f->parent);
        $this->assertStringStartsWith(realpath(getcwd()).\DIRECTORY_SEPARATOR, realpath($path));
        $this->assertFalse(is_link($path));
        $corrupt ? file_put_contents($path, 'corrupt') : unlink($path);
        $logger = new TestLogger();
        $handler = new BackgroundCompletionRunHandler(
            $c->get(BackgroundCompletionReceiptRepository::class), $c->get(AgentChildRunDirectory::class), $c->get(AgentArtifactRegistry::class),
            $c->get(ApplyCommandHandler::class), $c->get(SerializerInterface::class), $c->get(ValidatorInterface::class),
            $c->get(CommandStoreInterface::class), $c->get(BackgroundCompletionConsumptionPolicy::class), $c->get(EventFactory::class), $logger,
        );
        $origin = ['kind' => 'bash', 'tool_call_id' => 'original-call', 'process_id' => 71, 'pid' => 1234];

        $source = $handler->handle(new DeliverBackgroundCompletionDTO($f->child, 'label-free', 'Exact producer body', origin: $origin), $child);

        $forward = $source->postCommitEffects[0];
        $this->assertInstanceOf(DeliverBackgroundCompletionDTO::class, $forward);
        $this->assertSame($f->parent, $forward->runId());
        $this->assertSame($f->child, $forward->sourceRunId);
        $this->assertSame($origin, $forward->origin);
        $this->assertSame("Background completion from child owner scout. The child was not resumed.\n\nExact producer body", $forward->text);
        $warnings = array_values(array_filter($logger->records, static fn (array $record): bool => 'warning' === $record['level']));
        $this->assertCount(1, $warnings);
        $this->assertSame('background_completion.owner_agent_id_unavailable', $warnings[0]['message']);
        $this->assertSame($f->child, $warnings[0]['context']['run_id']);
        $this->assertSame($f->parent, $warnings[0]['context']['parent_run_id']);
        $this->assertStringContainsString($corrupt ? 'Corrupt registry.json' : 'no agent artifact reservation', $warnings[0]['context']['error']);
    }

    private function commit(RunState $state, HandlerResult $result): void
    {
        $c = self::getContainer();
        $c->get(PreparedTransitionEventStoreInterface::class)->appendTransition($result->events, ['run_id' => $state->runId, 'predecessor_seq' => $state->lastSeq, 'actions' => $result->postCommitActions]);
        $c->get(PendingTransitionRecovery::class)->recover($state->runId);
    }
}

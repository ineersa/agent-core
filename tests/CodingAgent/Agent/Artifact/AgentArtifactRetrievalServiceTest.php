<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Artifact;

use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Replay\ReplayAssistantMessageFactory;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRetrievalService;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunDirectory;
use Ineersa\CodingAgent\Agent\Artifact\AgentRetrieveArgumentsDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\History\RunPresentationReader;
use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\ValidatorBuilder;

#[CoversClass(AgentArtifactRetrievalService::class)]
final class AgentArtifactRetrievalServiceTest extends IsolatedKernelTestCase
{
    private HatfieldSessionStore $hatfieldSessionStore;
    private AgentArtifactRegistry $registry;
    private AgentChildRunDirectory $directory;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var HatfieldSessionStore $store */
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $this->hatfieldSessionStore = $store;

        $serializer = new Serializer(
            [new DateTimeNormalizer(), new BackedEnumNormalizer(), new ObjectNormalizer(
                classMetadataFactory: ($__cmf = new ClassMetadataFactory(new AttributeLoader())),
                nameConverter: new MetadataAwareNameConverter($__cmf, new CamelCaseToSnakeCaseNameConverter()),
            )],
            [new JsonEncoder()],
        );

        $validator = (new ValidatorBuilder())->enableAttributeMapping()->getValidator();
        $pathResolver = new SessionAgentArtifactPathResolver($this->hatfieldSessionStore);

        $this->registry = new AgentArtifactRegistry(
            pathResolver: $pathResolver,
            serializer: $serializer,
            validator: $validator,
            lockFactory: new LockFactory(new FlockStore()),
        );

        $this->directory = new AgentChildRunDirectory(
            children: self::getContainer()->get(DeferredSubagentChildRepository::class),
            artifactRegistry: $this->registry,
        );
    }

    public function testRetrievesCompletedHandoffByAgentId(): void
    {
        $parent = 'parent-a';
        $artifactId = 'agent_done';
        $childRun = 'child-run-1';
        $this->registry->create($parent, $artifactId, $childRun, 'scout');
        $this->registry->update($parent, $artifactId, status: AgentArtifactStatusEnum::Completed, summary: 'ok', handoffContent: "## Result\n\nFound routing config.");

        $service = $this->makeService();
        $out = $service->retrieve($parent, $this->args(['agent_id' => $this->registry->agentIdOf($parent, $artifactId), 'mode' => 'handoff']));

        $this->assertSame($this->registry->agentIdOf($parent, $artifactId), $out['agent_id']);
        $this->assertSame('scout', $out['agent_name']);
        $this->assertArrayNotHasKey('artifact_id', $out);
        $this->assertArrayNotHasKey('agent_run_id', $out);
        $this->assertStringNotContainsString($childRun, json_encode($out, \JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('Found routing config.', $out['handoff']);
        $this->assertSame('completed', $out['status']);
    }

    public function testRetrievesFailedMetadataWithFailureReason(): void
    {
        $parent = 'parent-b';
        $artifactId = 'agent_fail';
        $childRun = 'child-run-2';
        $this->registry->create($parent, $artifactId, $childRun, 'reviewer');
        $this->registry->update(
            $parent,
            $artifactId,
            status: AgentArtifactStatusEnum::Failed,
            failureReason: 'Child attempted unsupported human interaction.',
        );

        $service = $this->makeService();
        $out = $service->retrieve($parent, $this->args(['agent_id' => $this->registry->agentIdOf($parent, $artifactId), 'mode' => 'metadata']));

        $this->assertSame('failed', $out['status']);
        $this->assertSame('Child attempted unsupported human interaction.', $out['failure_reason']);
    }

    public function testRetrievesNeedsClarificationMetadataWhenReservedStatusSet(): void
    {
        $parent = 'parent-c';
        $artifactId = 'agent_nc';
        $childRun = 'child-run-3';
        $this->registry->create($parent, $artifactId, $childRun, 'scout');
        $this->registry->update(
            $parent,
            $artifactId,
            status: AgentArtifactStatusEnum::NeedsClarification,
            needsClarification: 'Reserved future interactive mode note.',
        );

        $service = $this->makeService();
        $out = $service->retrieve($parent, $this->args(['agent_id' => $this->registry->agentIdOf($parent, $artifactId), 'mode' => 'metadata']));

        $this->assertSame('needs_clarification', $out['status']);
        $this->assertSame('Reserved future interactive mode note.', $out['needs_clarification']);
    }

    public function testResolvesOnlyAmongTheCallingParentsChildren(): void
    {
        $this->registry->create('parent-other', 'agent_other_first', 'other-run-1', 'worker');
        $this->registry->create('parent-other', 'agent_other_second', 'other-run-2', 'worker');
        $this->registry->create('parent-current', 'agent_current', 'current-run', 'worker');
        $this->registry->update('parent-current', 'agent_current', handoffContent: 'current handoff');
        $foreign = $this->registry->agentIdOf('parent-other', 'agent_other_second');
        $this->assertNotNull($foreign);

        $service = $this->makeService();
        $out = $service->retrieve('parent-current', $this->args(['agent_id' => $this->registry->agentIdOf('parent-current', 'agent_current')]));
        $this->assertSame('current handoff', $out['handoff']);

        try {
            // A handle names a child only within its own parent; never search globally.
            $service->retrieve('parent-current', $this->args(['agent_id' => $foreign]));
            $this->fail('expected ToolCallException');
        } catch (ToolCallException $e) {
            $this->assertSame(\sprintf('Unknown agent_id "%s" in the current parent session.', $foreign), $e->getMessage());
        }
    }

    public function testRejectsUnknownAgentId(): void
    {
        $service = $this->makeService();

        foreach (['otter-0001', '../secret'] as $agentId) {
            try {
                $service->retrieve('parent-x', $this->args(['agent_id' => $agentId]));
                $this->fail('expected ToolCallException');
            } catch (ToolCallException $e) {
                $this->assertStringContainsString(\sprintf('Unknown agent_id "%s"', $agentId), $e->getMessage());
            }
        }
    }

    public function testArgumentsRequireOneWellFormedAgentId(): void
    {
        $validator = (new ValidatorBuilder())->enableAttributeMapping()->getValidator();

        $this->assertCount(0, $validator->validate(new AgentRetrieveArgumentsDTO(agent_id: 'otter-4821')));
        foreach (['' => 'This value should not be blank.', 'agent_abc123' => 'agent_id must be', '../secret' => 'agent_id must be', "otter-4821\n" => 'agent_id must be'] as $agentId => $message) {
            $violations = $validator->validate(new AgentRetrieveArgumentsDTO(agent_id: (string) $agentId));
            $this->assertCount(1, $violations, (string) $agentId);
            $this->assertSame('agent_id', $violations[0]->getPropertyPath());
            $this->assertStringContainsString($message, (string) $violations[0]->getMessage());
        }
        $this->assertSame(['agent_id', 'mode', 'limit', 'handoff_id'], array_map(
            static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
            (new \ReflectionMethod(AgentRetrieveArgumentsDTO::class, '__construct'))->getParameters(),
        ));
    }

    public function testBoundedEventsOmitRawPayloadSecrets(): void
    {
        $parent = $this->hatfieldSessionStore->createSession('event summaries');
        $artifactId = 'agent_events';
        $childRun = 'child-events';
        $entry = $this->registry->create($parent, $artifactId, $childRun, 'scout');
        self::getContainer()->get(AgentChildRunDirectory::class)->register($entry);
        $eventStore = self::getContainer()->get(PreparedTransitionEventStoreInterface::class);

        $secret = 'RAW_TOOL_OUTPUT_SECRET_12345';
        /** @var ToolExecutionEndPayloadCodec $toolExecutionEndPayloadCodec */
        $toolExecutionEndPayloadCodec = self::getContainer()->get(ToolExecutionEndPayloadCodec::class);
        for ($i = 1; $i <= 25; ++$i) {
            PreparedEventStoreSeeder::append($eventStore, RunEvent::forAppend(
                runId: $childRun,
                turnNo: 0,
                type: RunEventTypeEnum::ToolExecutionEnd->value,
                payload: $toolExecutionEndPayloadCodec->toEventPayload(new ToolCallResult(
                    runId: $childRun,
                    turnNo: 0,
                    stepId: 'tool-step',
                    attempt: 1,
                    idempotencyKey: 'tool-result-'.$i,
                    toolCallId: 'call-'.$i,
                    orderIndex: $i,
                    result: ['tool_name' => 'bash', 'output' => $secret.'-'.$i],
                )),
            ));
        }

        $observed = $this->createMock(EventStoreInterface::class);
        $observed->expects($this->never())->method('allFor');
        $observed->expects($this->exactly(2))->method('rangeFor')->with($childRun, 1, \PHP_INT_MAX)
            ->willReturnCallback(function (string $runId, int $start, int $end) use ($eventStore): iterable {
                $references = [];
                foreach ($eventStore->rangeFor($runId, $start, $end) as $event) {
                    if (2 === \count($references)) {
                        $this->assertNull(array_shift($references)->get(), 'Retrieval must release decoded events rather than collect archive payloads.');
                    }
                    $references[] = \WeakReference::create($event);
                    yield $event;
                }
            });
        $service = $this->makeService(eventStore: $observed);
        $out = $service->retrieve($parent, $this->args(['agent_id' => $this->registry->agentIdOf($parent, $artifactId), 'mode' => 'events', 'limit' => 5]));

        $this->assertSame(25, $out['event_count']);
        $this->assertSame([21, 22, 23, 24, 25], array_column($out['events'], 'seq'));
        $this->assertStringNotContainsString($secret, json_encode($out, \JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('tool end: bash', $out['events'][0]['summary']);
        $metadata = $service->retrieve($parent, $this->args(['agent_id' => $this->registry->agentIdOf($parent, $artifactId), 'mode' => 'metadata']));
        $this->assertSame(25, $metadata['event_count']);
    }

    public function testBoundedHistorySkipsSystemAndOmitsRawText(): void
    {
        $parent = $this->hatfieldSessionStore->createSession('history summaries');
        $artifactId = 'agent_hist';
        $childRun = 'child-hist';
        $this->registry->create($parent, $artifactId, $childRun, 'scout');

        $secret = 'FULL_PROMPT_SECRET_XYZ';
        $toolSecret = 'RAW_TOOL_OUTPUT_HISTORY_SECRET_999';
        $messages = [
            new AgentMessage(role: 'system', content: [['type' => 'text', 'text' => $secret]]),
            new AgentMessage(role: 'user-context', content: [['type' => 'text', 'text' => 'agents md context']]),
            new AgentMessage(role: 'tool', content: [['type' => 'text', 'text' => $toolSecret]], toolName: 'read'),
        ];
        for ($i = 0; $i < 30; ++$i) {
            $messages[] = new AgentMessage(role: 'user', content: [['type' => 'text', 'text' => 'short user message '.$i]]);
        }

        $entry = $this->registry->get($parent, $artifactId);
        $this->directory->register($entry);
        $eventStore = self::getContainer()->get(EventStoreInterface::class);
        PreparedEventStoreSeeder::append($eventStore, RunEvent::forAppend($childRun, 0, RunEventTypeEnum::RunStarted->value, ['payload' => ['messages' => array_map(static fn (AgentMessage $m): array => $m->toArray(), $messages)]]));
        $service = $this->makeService(eventStore: $eventStore);
        $out = $service->retrieve($parent, $this->args(['agent_id' => $this->registry->agentIdOf($parent, $artifactId), 'mode' => 'history', 'limit' => 3]));

        $this->assertSame(30, $out['eligible_message_count']);
        $this->assertSame(['user', 'user', 'user'], array_column($out['messages'], 'role'));
        $this->assertSame(['short user message 27', 'short user message 28', 'short user message 29'], array_column($out['messages'], 'summary'));
        $this->assertStringNotContainsString($secret, json_encode($out, \JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($toolSecret, json_encode($out, \JSON_THROW_ON_ERROR));
    }

    public function testDebugModeEmitsRelativeArtifactPathsOnly(): void
    {
        $parent = 'parent-debug';
        $artifactId = 'agent_debug_paths';
        $childRun = 'child-debug-run';
        $this->registry->create($parent, $artifactId, $childRun, 'scout');

        $isolatedRoot = (string) getcwd();
        $this->assertNotSame('', $isolatedRoot);

        $service = $this->makeService();
        $out = $service->retrieve($parent, $this->args(['agent_id' => $this->registry->agentIdOf($parent, $artifactId), 'mode' => 'debug']));

        $this->assertSame('debug', $out['mode']);
        // Internal identities remain available to diagnostics only.
        $this->assertSame($artifactId, $out['artifact_id']);
        $this->assertSame($childRun, $out['agent_run_id']);
        $this->assertSame($parent, $out['parent_run_id']);
        $this->assertSame('artifacts/agents/'.$artifactId, $out['artifact_dir']);
        $this->assertSame('artifacts/agents/'.$artifactId.'/metadata.json', $out['metadata_path']);
        $this->assertSame('artifacts/agents/'.$artifactId.'/events.jsonl', $out['events_path']);
        $this->assertArrayNotHasKey('handoff_path', $out);
        $this->assertStringNotContainsString($isolatedRoot, json_encode($out, \JSON_THROW_ON_ERROR));
    }

    public function testRetrievesCancelledHandoffWithPartialContext(): void
    {
        $parent = 'parent-cancel-retrieve';
        $artifactId = 'agent_cancel_handoff';
        $childRun = 'child-cancel-retrieve';
        $this->registry->create($parent, $artifactId, $childRun, 'scout');
        $this->registry->update($parent, $artifactId, status: AgentArtifactStatusEnum::Cancelled, summary: 'Cancelled by parent run.', handoffContent: "# Subagent handoff\n\nStatus: cancelled\nArtifact: {$artifactId}\n\n## Partial context\n\n- turn_no: 2\n\n## Retrieval\n\nUse agent_retrieve");

        $service = $this->makeService();
        $out = $service->retrieve($parent, $this->args(['agent_id' => $this->registry->agentIdOf($parent, $artifactId), 'mode' => 'handoff']));

        $this->assertSame('cancelled', $out['status']);
        $this->assertSame($this->registry->agentIdOf($parent, $artifactId), $out['agent_id']);
        $this->assertStringContainsString('Partial context', $out['handoff']);
    }

    public function testRetrievesCancelledMetadata(): void
    {
        $parent = $this->hatfieldSessionStore->createSession('cancel metadata');
        $artifactId = 'agent_cancel_meta';
        $childRun = 'child-cancel-meta';
        $this->registry->create($parent, $artifactId, $childRun, 'scout');
        $this->registry->update($parent, $artifactId, status: AgentArtifactStatusEnum::Cancelled, summary: 'Child run was cancelled.');

        $this->directory->register($this->registry->get($parent, $artifactId));
        $events = self::getContainer()->get(EventStoreInterface::class);
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($childRun, 4, RunEventTypeEnum::TurnAdvanced->value, ['turn_no' => 4]));
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($childRun, 4, RunEventTypeEnum::AgentEnd->value, ['reason' => 'cancelled']));
        $service = $this->makeService(eventStore: $events);
        $out = $service->retrieve($parent, $this->args(['agent_id' => $this->registry->agentIdOf($parent, $artifactId), 'mode' => 'metadata']));

        $this->assertSame('cancelled', $out['status']);
        $this->assertSame(4, $out['child_state']['turn_no']);
        $this->assertSame(2, $out['child_state']['last_seq']);
    }

    public function testHandoffHistoryListsAndFetchesByHandoffId(): void
    {
        $parent = 'parent-handoff-history';
        $artifactId = 'agent_hist_retrieve';
        $childRun = 'child-hist-retrieve';
        $this->registry->create($parent, $artifactId, $childRun, 'scout');
        $this->registry->update(
            $parent,
            $artifactId,
            status: AgentArtifactStatusEnum::Completed,
            summary: 'first done',
            handoffContent: '# First archive body',
        );
        $firstId = $this->registry->listHandoffHistory($parent, $artifactId)[0]['id'];
        $this->registry->update(
            $parent,
            $artifactId,
            status: AgentArtifactStatusEnum::Completed,
            summary: 'second done',
            handoffContent: '# Latest handoff body',
        );

        $service = $this->makeService();

        $list = $service->retrieve($parent, $this->args([
            'agent_id' => $this->registry->agentIdOf($parent, $artifactId),
            'mode' => 'handoff_history',
        ]));
        $this->assertSame($firstId, $list['handoffs'][0]['id']);
        $this->assertSame('completed', $list['handoffs'][0]['status']);
        $this->assertSame('first done', $list['handoffs'][0]['summary']);
        $this->assertStringNotContainsString('# Latest handoff body', json_encode($list, \JSON_THROW_ON_ERROR));

        $body = $service->retrieve($parent, $this->args([
            'agent_id' => $this->registry->agentIdOf($parent, $artifactId),
            'mode' => 'handoff_history',
            'handoff_id' => $firstId,
        ]));
        $this->assertSame($firstId, $body['handoff_id']);
        $this->assertStringContainsString('# First archive body', $body['handoff']);

        $latest = $service->retrieve($parent, $this->args([
            'agent_id' => $this->registry->agentIdOf($parent, $artifactId),
            'mode' => 'handoff',
        ]));
        $this->assertStringContainsString('# Latest handoff body', $latest['handoff']);
    }

    private function makeService(?EventStoreInterface $eventStore = null): AgentArtifactRetrievalService
    {
        $eventStore ??= $this->createStub(EventStoreInterface::class);
        $presentation = new RunPresentationReader($eventStore, self::getContainer()->get(RunLockManager::class), new ReplayAssistantMessageFactory(), self::getContainer()->get(ToolExecutionEndPayloadCodec::class), sources: self::getContainer()->get(RunHistorySourceProviderInterface::class));

        return new AgentArtifactRetrievalService(
            artifactRegistry: $this->registry,
            presentationReader: $presentation,
            eventStore: $eventStore,
            logger: self::getContainer()->get('logger'),
            toolExecutionEndPayloadCodec: self::getContainer()->get(ToolExecutionEndPayloadCodec::class),
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function args(array $arguments): AgentRetrieveArgumentsDTO
    {
        return new AgentRetrieveArgumentsDTO(
            agent_id: \is_string($arguments['agent_id'] ?? null) ? $arguments['agent_id'] : throw new \LogicException('agent_id is required.'),
            mode: isset($arguments['mode']) && \is_string($arguments['mode']) ? $arguments['mode'] : null,
            limit: isset($arguments['limit']) && \is_int($arguments['limit']) ? $arguments['limit'] : null,
            handoff_id: isset($arguments['handoff_id']) && \is_string($arguments['handoff_id']) ? $arguments['handoff_id'] : null,
        );
    }
}

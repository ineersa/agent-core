<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Fork;

use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Application\Pipeline\AgentRunner;
use Ineersa\AgentCore\Application\Pipeline\StartRunHandler;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Application\Tool\ToolResponseRegistry;
use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\Compaction\CompactionServiceInterface;
use Ineersa\AgentCore\Contract\Compaction\MessageSnapshotCompactionResult;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Hook\LlmRequestRetryObserverInterface;
use Ineersa\AgentCore\Contract\Hook\LlmStreamObserverInterface;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Message\StartRun;
use Ineersa\AgentCore\Domain\Model\CostCalculatorInterface;
use Ineersa\AgentCore\Domain\Model\ModelInvocationInput;
use Ineersa\AgentCore\Domain\Model\ModelInvocationRequest;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Run\StartRunInput;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionOutcome;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolLaunchContextDTO;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\AgentMessageConverter;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\AgentMessageToolCallSequenceValidator;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ConversationHistoryConversion;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\DynamicToolDescriptionProcessor;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\LlmPlatformAdapter;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\LlmProviderErrorClassifier;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ProviderCompatibilityRequestShaper;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ProviderRequestPreparer;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ReasoningOptionsFeatureShaper;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\Retry\LlmRequestRetryPolicy;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\NullRunOperationalStatusReader;
use Ineersa\AgentCore\Tests\Support\PlatformCollaborators;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunEventStoreFactory;
use Ineersa\CodingAgent\Agent\Execution\AgentResumeExecutionService;
use Ineersa\CodingAgent\Agent\Execution\RunStartedMetadataReader;
use Ineersa\CodingAgent\Agent\Execution\SessionAwareModelResolver;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Recovery\DeferredSubagentBatchRecoveryService;
use Ineersa\CodingAgent\Agent\Fork\ForkExecutionService;
use Ineersa\CodingAgent\Agent\Fork\ForkTaskPromptBuilder;
use Ineersa\CodingAgent\Config\Ai\AiCompatibility;
use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\Ai\AiModelDefinition;
use Ineersa\CodingAgent\Config\Ai\AiProviderConfig;
use Ineersa\CodingAgent\Config\Ai\HatfieldModelCatalog;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Config\SettingsOverrideWriter;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Entity\HatfieldSession;
use Ineersa\CodingAgent\Infrastructure\SymfonyAi\ProjectedSymfonyModelCatalog;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\Replay\SessionReplayCoordinator;
use Ineersa\CodingAgent\Session\Replay\SessionRunStateReplayService;
use Ineersa\CodingAgent\Tests\Support\ChatGPTAuthFixture;
use Ineersa\CodingAgent\Tests\Support\ChatGPTNativeReplayFixture;
use Ineersa\CodingAgent\Tests\Support\HttpRequestBodyDecoder;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\DTO\AgentResumeArgumentsDTO;
use Ineersa\Tui\Tests\Support\AgentTaskPresentationAssertionsTrait;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Bridge\OpenAIChatGPT\Auth\AuthStorageInterface;
use Symfony\AI\Platform\Bridge\OpenAIChatGPT\Factory;
use Symfony\AI\Platform\Bridge\OpenResponses\ResponsesModel;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\ProviderInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

// Cases replace compaction and runner services (and the resume case replaces the command bus) before resolution.
#[Group('db')]
final class ForkExecutionServiceTest extends PerMethodIsolatedKernelTestCase
{
    use AgentTaskPresentationAssertionsTrait;

    public function testNativeSnapshotSurvivesPersistedForkAndColdChildReplayWithoutParentControls(): void
    {
        $container = self::getContainer();
        $em = $container->get('doctrine.orm.default_entity_manager');
        $entity = new HatfieldSession();
        $entity->cwd = (string) getcwd();
        $entity->model = 'openai-codex/gpt-5.5';
        $entity->reasoning = 'low';
        $em->persist($entity);
        $em->flush();
        $parent = (string) $entity->id;
        $parentKey = $entity->providerCacheKey;
        $this->appendCanonicalParentRun($parent, $entity->model, 2);
        $container->get(RunOperationalProjectionRepository::class)->replace(new RunState($parent, RunStatus::Running));
        $frames = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$frames): MockResponse {
            $frames[] = HttpRequestBodyDecoder::decode($options);

            return ChatGPTNativeReplayFixture::response(1 === \count($frames));
        });
        $adapter = $this->forkProviderAdapter($this->httpProvider($http));
        $inheritedHuman = 'Read both fixtures'.str_repeat("\nInherited human detail.", 9)."\nInherited human final line.";
        $messages = [new AgentMessage('user', [['type' => 'text', 'text' => $inheritedHuman]])];
        $native = $adapter->invoke(new ModelInvocationRequest('', new ModelInvocationInput(runId: $parent, messages: $messages)));
        $this->assertNull($native->error);
        $this->assertNotNull($native->assistantMessage);
        $messages[] = (new AgentMessageNormalizer())->assistantMessage($native->assistantMessage, 'openai-codex/gpt-5.5');
        foreach (['call_one', 'call_two'] as $id) {
            $messages[] = new AgentMessage('tool', [], toolCallId: $id.'|fc_'.$id, toolName: 'read_file', toolResponse: new ToolResult($id.'|fc_'.$id, 'read_file', [['type' => 'text', 'text' => 'contents']]));
        }
        $messages[] = new AgentMessage('user', [['type' => 'text', 'text' => 'Upgrade parent reasoning']]);
        $container->get(HatfieldSessionStore::class)->updateMetadata($parent, ['reasoning' => 'high']);
        $parentResult = $adapter->invoke(new ModelInvocationRequest('', new ModelInvocationInput(runId: $parent, messages: $messages)));
        $this->assertNull($parentResult->error);
        $this->assertSame('high', $frames[1]['reasoning']['effort']);
        $this->assertCount(0, array_filter($frames[1]['input'], static fn (array $item): bool => 'configuration_update' === ($item['type'] ?? null)));
        $snapshot = new ToolLaunchContextDTO(kind: ToolLaunchContextDTO::KIND_FORK, producingRunId: $parent, producingTurnNo: 2, producingModel: 'openai-codex/gpt-5.5', forkMessages: $messages);
        $commandBus = new TestMessageBus();
        $runner = new AgentRunner($commandBus, $container->get(SerializerInterface::class));
        $container->set(AgentRunnerInterface::class, $runner);
        $compaction = $this->createStub(CompactionServiceInterface::class);
        $compaction->method('compactMessages')->willReturnCallback(static fn (string $runId, int $turnNo, array $history): MessageSnapshotCompactionResult => MessageSnapshotCompactionResult::structuralNoOp($history));
        $container->set(CompactionServiceInterface::class, $compaction);
        $fork = $container->get(ForkExecutionService::class);
        $specification = "Implement the decided change.\nPreserve fixture ordering and validate the result.";
        $launch = $this->withToolContext($parent, 'native-fork', static fn () => $fork->execute($parent, $specification, $snapshot, modelOverride: 'openai-codex/gpt-5.5', reasoningOverride: 'low'), launchContext: $snapshot);
        $this->assertCount(1, $commandBus->messages);
        $command = $commandBus->messages[0];
        $this->assertInstanceOf(StartRun::class, $command);
        $started = $command->payload;
        $inherited = array_values(array_filter($started->messages, static fn (AgentMessage $message): bool => 'user' === $message->role));
        $this->assertSame($messages[0], $inherited[0]);
        $this->assertSame([], $inherited[0]->metadata);
        $snapshot = array_values(array_filter($started->messages, static fn (AgentMessage $message): bool => !\in_array($message->role, ['system', 'user-context'], true)));
        $this->assertSame($messages, \array_slice($snapshot, 0, -1), 'Inherited messages keep their identity and metadata.');
        $child = $container->get(DeferredSubagentChildRepository::class)->findOrderedByBatchLifecycleId($launch->deferredId)[0];
        $childId = $child->childRunId;
        $key = $container->get(DeferredSubagentChildRepository::class)->findProviderCacheKey($childId);
        $this->assertNotNull($key);
        $store = $container->get(AgentChildRunEventStoreFactory::class)->create($parent, $childId, $child->artifactId);
        $assignment = $inherited[array_key_last($inherited)];
        $this->assertSame(['agent_task' => ['artifact_id' => $child->artifactId]], $assignment->metadata);
        $this->assertSame($specification, $assignment->content[0]['text']);
        $this->assertSame($assignment, $started->messages[array_key_last($started->messages)]);
        $this->assertCount(1, array_filter($started->messages, static fn (AgentMessage $message): bool => $message->content === [['type' => 'text', 'text' => $specification]]));
        $this->assertCount(1, array_filter($started->messages, static fn (AgentMessage $message): bool => $message->content === [['type' => 'text', 'text' => $inheritedHuman]]));
        $system = array_values(array_filter($started->messages, static fn (AgentMessage $message): bool => 'system' === $message->role));
        $this->assertCount(1, $system);
        $this->assertSame(1, substr_count($system[0]->content[0]['text'], new ForkTaskPromptBuilder()->forkChildSystemPromptAppend()));
        $start = $container->get(StartRunHandler::class)->handle($command, RunState::queued($childId));
        $canonical = PreparedEventStoreSeeder::append($store, $start->events[0]);
        $this->assertAgentTaskPresentation([$canonical], $child->artifactId, $assignment->content[0]['text'], 'Implement the decided change.', $inheritedHuman);
        $em->clear();
        $cold = $container->get(AgentChildRunEventStoreFactory::class)->create($parent, $childId, $child->artifactId);
        $coordinator = $container->get(SessionReplayCoordinator::class);
        $replay = new SessionRunStateReplayService($cold, $coordinator);
        $state = $replay->rebuildIfStale(RunState::queued($childId), $childId)->rebuiltState;
        $this->assertNotNull($state);
        $this->assertSame($assignment->metadata, $state->messages[array_key_last($state->messages)]->metadata);
        $this->assertSame($specification, $state->messages[array_key_last($state->messages)]->content[0]['text']);
        foreach ([0, 1] as $restart) {
            $em->clear();
            $result = $this->forkProviderAdapter($this->httpProvider($http))->invoke(new ModelInvocationRequest('', new ModelInvocationInput(runId: $childId, messages: $state->messages)));
            $this->assertNull($result->error);
            $body = $frames[2 + $restart];
            $this->assertSame(ChatGPTNativeReplayFixture::items(), ChatGPTNativeReplayFixture::replayedItems($body));
            $this->assertSame($key, $body['prompt_cache_key']);
            $this->assertNotSame($parentKey, $body['prompt_cache_key']);
            $this->assertSame('low', $body['reasoning']['effort']);
            $this->assertSame([], array_values(array_filter($body['input'], static fn (array $item): bool => 'configuration_update' === ($item['type'] ?? null))));
        }
        $parentAgain = $this->forkProviderAdapter($this->httpProvider($http))->invoke(new ModelInvocationRequest('', new ModelInvocationInput(runId: $parent, messages: $messages)));
        $this->assertNull($parentAgain->error);
        $this->assertSame($parentKey, $frames[4]['prompt_cache_key']);
        $this->assertSame('high', $frames[4]['reasoning']['effort']);
        $this->assertSame([], array_values(array_map(static fn (array $item): string => $item['reasoning']['effort'], array_filter($frames[4]['input'], static fn (array $item): bool => 'configuration_update' === ($item['type'] ?? null)))));
    }

    public function testDeferredForkKeepsProviderKeyThroughRequestsWorkerRecreationAndResume(): void
    {
        $container = self::getContainer();
        $em = $container->get('doctrine.orm.default_entity_manager');
        $session = new HatfieldSession();
        $session->cwd = (string) getcwd();
        $session->model = 'deepseek/deepseek-v4-flash';
        $em->persist($session);
        $em->flush();
        $parent = (string) $session->id;
        $started = [];
        $runner = $this->createMock(AgentRunnerInterface::class);
        $runner->expects($this->exactly(2))->method('start')->willReturnCallback(
            static function (StartRunInput $input) use (&$started): string {
                $started[] = $input;

                return $input->runId;
            },
        );
        $resumeCommands = new TestMessageBus();
        $container->set('agent.command.bus', $resumeCommands);
        $container->set(AgentRunnerInterface::class, $runner);
        $compaction = $this->createStub(CompactionServiceInterface::class);
        $compaction->method('compactMessages')->willReturnCallback(
            static fn (string $runId, int $turnNo, array $messages): MessageSnapshotCompactionResult => MessageSnapshotCompactionResult::structuralNoOp($messages),
        );
        $container->set(CompactionServiceInterface::class, $compaction);
        $this->appendCanonicalParentRun($parent, 'deepseek/deepseek-v4-flash', 2);
        $container->get(RunOperationalProjectionRepository::class)->replace(new RunState($parent, RunStatus::Running));
        $fork = $container->get(ForkExecutionService::class);
        $launch = $this->withToolContext($parent, 'fork-cache-one', fn () => $fork->execute(
            $parent, 'first fork', $this->forkLaunchContext($parent), modelOverride: 'openai-codex/gpt-5.5',
        ));
        $this->assertInstanceOf(DeferredToolCompletionOutcome::class, $launch);
        $child = $container->get(DeferredSubagentChildRepository::class)->findOrderedByBatchLifecycleId($launch->deferredId)[0];
        $this->assertSame($started[0]->runId, $child->childRunId);
        $store = $container->get(AgentChildRunEventStoreFactory::class)->create($parent, $child->childRunId, $child->artifactId);
        $metadata = $container->get(SerializerInterface::class)->normalize($started[0]->metadata);
        PreparedEventStoreSeeder::append($store, RunEvent::forAppend($child->childRunId, 1, 'run_started', ['payload' => ['metadata' => $metadata]]));

        $frames = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$frames): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame('https://api.openai.com/v1/responses', $url);
            $frames[] = HttpRequestBodyDecoder::decode($options);

            return new MockResponse('data: {"type":"response.output_text.delta","delta":"ok"}'."\n\n".'data: {"type":"response.completed","response":{"id":"resp_test","status":"completed","output":[]}}'."\n\n", ['response_headers' => ['content-type: text/event-stream']]);
        });
        try {
            $adapter = $this->forkProviderAdapter($this->httpProvider($httpClient));
            $messages = [new AgentMessage('user', [['type' => 'text', 'text' => 'first']])];
            $first = $adapter->invoke(new ModelInvocationRequest('fallback/unused', new ModelInvocationInput(runId: $child->childRunId, messages: $messages)));
            $this->assertNotNull($first->assistantMessage);
            $messages[] = new AgentMessage('assistant', [['type' => 'text', 'text' => $first->assistantMessage->asText()]]);
            $messages[] = new AgentMessage('user', [['type' => 'text', 'text' => 'second']]);
            $second = $adapter->invoke(new ModelInvocationRequest('fallback/unused', new ModelInvocationInput(runId: $child->childRunId, messages: $messages)));
            $this->assertNotNull($second->assistantMessage);
            $this->assertSame($container->get(DeferredSubagentChildRepository::class)->findProviderCacheKey($child->childRunId), $frames[0]['prompt_cache_key']);
            $this->assertSame($frames[0]['prompt_cache_key'], $frames[1]['prompt_cache_key']);
            $this->assertArrayNotHasKey('previous_response_id', $frames[1]);
            $this->assertCount(3, $frames[1]['input']);

            // Worker recreation must retain the durable key and send full history.
            $container->get('doctrine.orm.default_entity_manager')->clear();
            $adapter = $this->forkProviderAdapter($this->httpProvider($httpClient));
            $messages[] = new AgentMessage('assistant', [['type' => 'text', 'text' => $second->assistantMessage->asText()]]);
            $messages[] = new AgentMessage('user', [['type' => 'text', 'text' => 'recreated worker']]);
            $third = $adapter->invoke(new ModelInvocationRequest('fallback/unused', new ModelInvocationInput(runId: $child->childRunId, messages: $messages)));
            $this->assertNotNull($third->assistantMessage);
            $this->assertSame($frames[0]['prompt_cache_key'], $frames[2]['prompt_cache_key']);
            $this->assertArrayNotHasKey('previous_response_id', $frames[2]);

            $terminal = PreparedEventStoreSeeder::append($store, RunEvent::forAppend($child->childRunId, 1, 'agent_end', ['reason' => 'completed']));
            $container->get(DeferredSubagentBatchRecoveryService::class)->recover($launch->deferredId);
            $container->get(RunOperationalProjectionRepository::class)->replace(new RunState(
                $child->childRunId, RunStatus::Completed, parentRunId: $parent, lastSeq: $terminal->seq,
            ));
            $container->get(AgentArtifactRegistry::class)->update($parent, $child->artifactId, status: AgentArtifactStatusEnum::Completed);
            $resume = $container->get(AgentResumeExecutionService::class);
            $stepId = 'cache-resume-step';
            $batchStore = $container->get(ToolBatchStoreInterface::class);
            TestToolBatchRegistration::register(new ToolBatchCollector($batchStore, new ToolResponseRegistry([])), $batchStore, $parent, 2, $stepId, [
                new ExecuteToolCall(
                    runId: $parent,
                    turnNo: 2,
                    stepId: $stepId,
                    attempt: 1,
                    idempotencyKey: 'cache-resume',
                    toolCallId: 'cache-resume',
                    toolName: 'agent_resume',
                    args: ['artifact_id' => $child->artifactId, 'task' => 'resume'],
                    orderIndex: 0,
                ),
            ]);
            $this->withToolContext($parent, 'cache-resume', static fn () => $resume->resume($parent,
                new AgentResumeArgumentsDTO(artifact_id: $child->artifactId, task: 'resume'),
            ), toolName: 'agent_resume', stepId: $stepId);
            $followUps = array_values(array_filter($resumeCommands->messages, static fn (object $message): bool => $message instanceof ApplyCommand && 'follow_up' === $message->kind));
            $this->assertCount(1, $followUps);
            $this->assertSame($child->childRunId, $followUps[0]->runId());
            $messages[] = new AgentMessage('assistant', [['type' => 'text', 'text' => $third->assistantMessage->asText()]]);
            $messages[] = new AgentMessage('user', [['type' => 'text', 'text' => 'resume']]);
            $resumed = $adapter->invoke(new ModelInvocationRequest('fallback/unused', new ModelInvocationInput(runId: $child->childRunId, messages: $messages)));
            $this->assertNotNull($resumed->assistantMessage);
            $this->assertSame($frames[0]['prompt_cache_key'], $frames[3]['prompt_cache_key']);
            $other = $this->withToolContext($parent, 'fork-cache-two', fn () => $fork->execute(
                $parent, 'different fork', $this->forkLaunchContext($parent), modelOverride: 'openai-codex/gpt-5.5',
            ));
            $otherChild = $container->get(DeferredSubagentChildRepository::class)->findOrderedByBatchLifecycleId($other->deferredId)[0];
            $result = $adapter->invoke(new ModelInvocationRequest('fallback/unused', new ModelInvocationInput(
                runId: $otherChild->childRunId, messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'different fork']])],
            )));
            $this->assertNotNull($result->assistantMessage);
            $this->assertCount(5, $frames);
            $this->assertNotSame($frames[0]['prompt_cache_key'], $frames[4]['prompt_cache_key']);
        } finally {
            $httpClient->reset();
        }
    }

    public function testForkExecutionEntersDeferredSingleChildLifecycleOnce(): void
    {
        $parentRunId = 'parent-fork-int-1';
        $toolCallId = 'call-fork-int-1';

        $agentRunner = $this->createMock(AgentRunnerInterface::class);
        $agentRunner->expects($this->once())->method('start')->willReturnCallback(
            static fn (StartRunInput $input): string => $input->runId,
        );

        $compaction = $this->createMock(CompactionServiceInterface::class);
        $compaction->expects($this->atLeastOnce())
            ->method('compactMessages')
            ->willReturnCallback(
                function (
                    string $runId,
                    int $turnNo,
                    array $messages,
                    string $trigger = 'manual',
                    ?string $customInstructions = null,
                    ?string $activeModel = null,
                ) use ($parentRunId): MessageSnapshotCompactionResult {
                    $this->assertSame($parentRunId, $runId);
                    $this->assertSame(2, $turnNo);
                    $this->assertSame('fork', $trigger);
                    $this->assertSame('deepseek/deepseek-v4-flash', $activeModel);

                    return MessageSnapshotCompactionResult::structuralNoOp($messages);
                },
            );

        $container = self::getContainer();
        $container->set(AgentRunnerInterface::class, $agentRunner);
        $container->set(CompactionServiceInterface::class, $compaction);

        $this->appendCanonicalParentRun($parentRunId, 'deepseek/deepseek-v4-flash', 2);
        $container->get(RunOperationalProjectionRepository::class)->replace(new RunState($parentRunId, RunStatus::Running));

        $forkExecution = $container->get(ForkExecutionService::class);

        $launchContext = $this->forkLaunchContext($parentRunId);
        $outcome = $this->withToolContext($parentRunId, $toolCallId, static fn () => $forkExecution->execute(
            $parentRunId,
            'Delegated integration task',
            $launchContext,
        ));

        $this->assertInstanceOf(DeferredToolCompletionOutcome::class, $outcome);

        $batch = $container->get(DeferredSubagentBatchRepository::class)
            ->findByParentRunAndToolCall($parentRunId, $toolCallId);
        $this->assertNotNull($batch);
        $this->assertSame(DeferredSubagentBatchLaunchStatusEnum::Launched, $batch->launchStatus);

        $retry = $this->withToolContext($parentRunId, $toolCallId, static fn () => $forkExecution->execute(
            $parentRunId,
            'Delegated integration task',
            $launchContext,
        ));
        $this->assertSame($outcome->deferredId, $retry->deferredId);
    }

    public function testForkFailsClosedWhenParentRunStateMissing(): void
    {
        $parentRunId = 'parent-fork-missing-state';

        $compaction = $this->createMock(CompactionServiceInterface::class);
        $compaction->expects($this->never())->method('compactMessages');
        self::getContainer()->set(CompactionServiceInterface::class, $compaction);

        $forkExecution = self::getContainer()->get(ForkExecutionService::class);

        try {
            $this->withToolContext($parentRunId, 'refused-fork', static fn () => $forkExecution->execute($parentRunId, 'must not launch', new ToolLaunchContextDTO(kind: ToolLaunchContextDTO::KIND_FORK, producingRunId: $parentRunId, producingTurnNo: 2, producingModel: 'deepseek/deepseek-v4-flash')));
            $this->fail('Expected ToolCallException');
        } catch (ToolCallException $e) {
            // Missing operational relationship fails closed before canonical replay.
            $this->assertStringContainsString('Operational relationship for run', $e->getMessage());
            $this->assertStringContainsString($parentRunId, $e->getMessage());
            $this->assertFalse($e->retryable());
        }
    }

    public function testNestedForkRejectedBeforeReservation(): void
    {
        $childRunId = 'child-fork-nested-1';
        $eventStore = self::getContainer()->get(EventStoreInterface::class);
        PreparedEventStoreSeeder::append($eventStore, new RunEvent(
            runId: $childRunId,
            seq: 1,
            turnNo: 1,
            type: RunEventTypeEnum::RunStarted->value,
            payload: [
                'payload' => [
                    'metadata' => [
                        'session' => [
                            'kind' => 'agent_child',
                            'parent_run_id' => 'parent-1',
                            'agent_name' => 'fork',
                            'artifact_id' => 'agent_fork1',
                        ],
                        'model' => 'deepseek/deepseek-v4-flash',
                        'reasoning' => 'medium',
                        'tools_scope' => ['allowed_tools' => []],
                    ],
                ],
            ],
        ));

        // Stub compaction so ForkExecutionService can resolve without PlatformInterface providers.
        $compaction = $this->createStub(CompactionServiceInterface::class);
        $compaction->method('compactMessages')->willThrowException(new \LogicException('compactMessages must not run for nested fork'));
        self::getContainer()->set(CompactionServiceInterface::class, $compaction);

        self::getContainer()->get(RunOperationalProjectionRepository::class)->replace(
            new RunState($childRunId, RunStatus::Running, parentRunId: 'parent-1'),
        );

        $forkExecution = self::getContainer()->get(ForkExecutionService::class);

        try {
            $this->withToolContext($childRunId, 'refused-fork', static fn () => $forkExecution->execute($childRunId, 'must not launch', new ToolLaunchContextDTO(kind: ToolLaunchContextDTO::KIND_FORK, producingRunId: $childRunId, producingTurnNo: 2, producingModel: 'deepseek/deepseek-v4-flash')));
            $this->fail('Expected ToolCallException');
        } catch (ToolCallException $e) {
            $this->assertStringContainsString('is an agent child; nested launches are not supported', $e->getMessage());
        }
    }

    private function httpProvider(HttpClientInterface $client): ProviderInterface
    {
        $record = ChatGPTAuthFixture::record();
        $storage = $this->createStub(AuthStorageInterface::class);
        $storage->method('update')->willReturnCallback(static fn (callable $update) => $update($record));

        return Factory::createProvider(
            ChatGPTAuthFixture::service($storage, $client), $client,
            new ProjectedSymfonyModelCatalog(['gpt-5.5' => new AiModelDefinition(id: 'gpt-5.5', reasoning: true)], ResponsesModel::class, 'openai-codex'),
            name: 'openai-codex',
        );
    }

    private function forkProviderAdapter(ProviderInterface $provider): LlmPlatformAdapter
    {
        $container = self::getContainer();
        $catalog = new HatfieldModelCatalog(new AiConfig(defaultModel: 'openai-codex/gpt-5.5', providers: [
            'openai-codex' => new AiProviderConfig(id: 'openai-codex', type: 'chatgpt', enabled: true,
                compatibility: AiCompatibility::fromArray(['thinking_format' => 'chatgpt']),
                models: ['gpt-5.5' => new AiModelDefinition(id: 'gpt-5.5', reasoning: true, thinkingLevelMap: ['low' => 'low', 'high' => 'high'], compatibility: null)]),
        ]));
        $config = new AppConfig(new TuiConfig(theme: 'default'), new LoggingConfig(), catalog: $catalog);
        $store = $container->get(HatfieldSessionStore::class);
        $selection = new ModelSelectionService($config, new ModelResolver($config, $store, new NullLogger()), $container->get(SettingsOverrideWriter::class), $store);
        $metadataReader = new RunStartedMetadataReader($container->get(EventStoreInterface::class), AttributeSerializerValidatorTestFactory::denormalizer());
        $resolver = new SessionAwareModelResolver($selection, $catalog, $store,
            $container->get(DeferredSubagentChildRepository::class), $metadataReader);

        return new LlmPlatformAdapter(
            statusReader: new NullRunOperationalStatusReader(),
            toolDescriptionProcessor: new DynamicToolDescriptionProcessor(toolbox: $this->createStub(ToolboxInterface::class), toolSetResolver: PlatformCollaborators::toolSetResolver()), platform: new Platform([$provider]),
            transformContextHooks: [], convertToLlmHook: PlatformCollaborators::convertHook(new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock(), denormalizer: AttributeSerializerValidatorTestFactory::serializer())), streamObserver: $this->createStub(LlmStreamObserverInterface::class), costCalculator: $this->createStub(CostCalculatorInterface::class),
            logger: new NullLogger(), denormalizer: AttributeSerializerValidatorTestFactory::denormalizer(), modelResolver: $resolver,
            providerRequestPreparer: new ProviderRequestPreparer(new ProviderCompatibilityRequestShaper([new ReasoningOptionsFeatureShaper()]), eventDispatcher: new EventDispatcher()), errorClassifier: new LlmProviderErrorClassifier(), toolCallSequenceValidator: new AgentMessageToolCallSequenceValidator(), retryObserver: $this->createStub(LlmRequestRetryObserverInterface::class), requestRetryPolicy: new LlmRequestRetryPolicy(), clock: new NativeClock(),
        );
    }

    private function appendCanonicalParentRun(string $runId, ?string $model, int $turnNo): void
    {
        $metadata = ['session' => ['kind' => 'parent']];
        if (null !== $model) {
            $metadata['model'] = $model;
        }
        $eventStore = self::getContainer()->get(EventStoreInterface::class);
        PreparedEventStoreSeeder::append($eventStore, new RunEvent(
            runId: $runId,
            seq: 1,
            turnNo: 0,
            type: RunEventTypeEnum::RunStarted->value,
            payload: ['payload' => ['metadata' => $metadata, 'messages' => []]],
        ));
        PreparedEventStoreSeeder::append($eventStore, new RunEvent(
            runId: $runId,
            seq: 2,
            turnNo: $turnNo,
            type: RunEventTypeEnum::TurnAdvanced->value,
            payload: ['turn_no' => $turnNo, 'step_id' => 'parent-step'],
        ));
    }

    private function withToolContext(string $parentRunId, string $toolCallId, callable $callback, string $toolName = 'fork', ?ToolLaunchContextDTO $launchContext = null, ?string $stepId = null): mixed
    {
        $accessor = self::getContainer()->get(StackToolExecutionContextAccessor::class);
        $launchContext ??= $this->forkLaunchContext($parentRunId);
        $context = new ToolContext(
            runId: $parentRunId,
            turnNo: 2,
            toolCallId: $toolCallId,
            toolName: $toolName,
            cancellationToken: new NullCancellationToken(),
            timeoutSeconds: 120,
            orderIndex: 0,
            stepId: $stepId,
            parentModel: $launchContext->producingModel,
            launchContext: $launchContext,
        );

        return $accessor->with($context, $callback);
    }

    private function forkLaunchContext(string $parentRunId): ToolLaunchContextDTO
    {
        return new ToolLaunchContextDTO(
            kind: ToolLaunchContextDTO::KIND_FORK,
            producingRunId: $parentRunId,
            producingTurnNo: 2,
            producingModel: 'deepseek/deepseek-v4-flash',
        );
    }
}

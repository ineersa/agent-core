<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Application\Handler;

use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Handler\ToolExecutor;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Contract\Tool\ToolLaunchInputStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolResultProcessorInterface;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolBatchStateDTO;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolLaunchContextDTO;
use Ineersa\AgentCore\Domain\Tool\ToolCallHumanInputAnswerDTO;
use Ineersa\AgentCore\Tests\Support\Builder\ToolCallBuilder;
use Ineersa\AgentCore\Tests\Support\PlatformCollaborators;
use Ineersa\AgentCore\Tests\Support\TestToolBatchCoordination;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult as SymfonyToolResult;
use Symfony\AI\Platform\Result\ToolCall as SymfonyToolCall;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\Serializer as MessengerSerializer;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Configured Messenger + durable SessionToolBatchStore boundary for ToolLaunchContextDTO.
 *
 * Proves the subagent launch reference, mixed ordinary-null batches, and HITL
 * answer copies survive the real container serializer and filesystem store.
 */
#[Group('db')]
final class ToolLaunchContextConfiguredBoundaryTest extends IsolatedKernelTestCase
{
    public function testConfiguredMessengerAndDurableStorePreserveLaunchReferenceAndOrdinaryNull(): void
    {
        $hatfield = self::getContainer()->get(HatfieldSessionStore::class);
        \assert($hatfield instanceof HatfieldSessionStore);
        $runId = $hatfield->createSession('tool-launch-context-boundary');

        $inputStore = self::getContainer()->get(ToolLaunchInputStoreInterface::class);
        $launchContext = $inputStore->publish(
            kind: ToolLaunchContextDTO::KIND_SUBAGENT,
            runId: $runId,
            turnNo: 4,
            stepId: 'step-subagent',
            toolCallId: 'subagent-1',
            model: 'openai-codex/gpt-5.6-sol',
            agentsContext: 'AGENTS.md body',
        );
        $subagentCall = new ExecuteToolCall(
            runId: $runId,
            turnNo: 4,
            stepId: 'step-subagent',
            attempt: 1,
            idempotencyKey: 'subagent-ik',
            toolCallId: 'subagent-1',
            toolName: 'subagent',
            args: ['agent' => 'scout', 'task' => 'delegated'],
            orderIndex: 0,
            parentModel: 'openai-codex/gpt-5.6-sol',
            launchContext: $launchContext,
        )->withHumanInputAnswer(new ToolCallHumanInputAnswerDTO(
            questionId: 'q-subagent',
            answer: ['approved' => true],
            continuationRef: [
                'run_id' => $runId,
                'turn_no' => 4,
                'step_id' => 'step-subagent',
                'tool_call_id' => 'subagent-1',
            ],
            requestPayload: ['hook' => 'safe_guard'],
        ));
        $ordinary = new ExecuteToolCall(
            runId: $runId,
            turnNo: 4,
            stepId: 'step-subagent',
            attempt: 1,
            idempotencyKey: 'bash-ik',
            toolCallId: 'bash-1',
            toolName: 'bash',
            args: ['command' => 'ls'],
            orderIndex: 1,
            parentModel: 'openai-codex/gpt-5.6-sol',
        );
        $batch = new ToolBatchStateDTO(
            expectedOrder: ['subagent-1' => 0, 'bash-1' => 1],
            calls: ['subagent-1' => $subagentCall, 'bash-1' => $ordinary],
            pendingQueue: ['subagent-1'],
            inFlight: [],
            results: [],
            finalized: false,
            awaitingHumanInput: ['subagent-1' => 'q-subagent'],
        );

        /** @var SerializerInterface $serializer */
        $serializer = self::getContainer()->get(SerializerInterface::class);
        // llm/tool transports use FrameworkBundle's Symfony Messenger serializer
        // backed by the same configured SerializerInterface as SessionToolBatchStore.
        $messengerSerializer = new MessengerSerializer($serializer, 'json');
        $encoded = $messengerSerializer->encode(new Envelope($subagentCall));
        $decoded = $messengerSerializer->decode($encoded)->getMessage();
        $this->assertInstanceOf(ExecuteToolCall::class, $decoded);
        $this->assertNotNull($decoded->launchContext);
        $this->assertSame('subagent', $decoded->launchContext->kind);
        $this->assertSame($runId, $decoded->launchContext->producingRunId);
        $this->assertSame(4, $decoded->launchContext->producingTurnNo);
        $this->assertSame('openai-codex/gpt-5.6-sol', $decoded->launchContext->producingModel);
        $resolved = $inputStore->read($decoded->launchContext);
        $this->assertSame('AGENTS.md body', $resolved->agentsContext);
        $this->assertSame('q-subagent', $decoded->humanInputAnswer?->questionId);

        /** @var ToolBatchStoreInterface $store */
        $store = self::getContainer()->get(ToolBatchStoreInterface::class);
        $collector = self::getContainer()->get(ToolBatchCollector::class);
        TestToolBatchRegistration::register(
            $collector,
            $store,
            $runId,
            4,
            'step-subagent',
            [$subagentCall, $ordinary],
        );
        // Preserve the HITL wait marker on the durable schedule for this boundary.
        TestToolBatchCoordination::suspend(
            $collector,
            $store,
            $runId,
            4,
            'step-subagent',
            'subagent-1',
            'q-subagent',
        );
        $loaded = $store->load($runId, 4, 'step-subagent');
        $this->assertNotNull($loaded);
        $restoredSubagent = $loaded->calls['subagent-1'];
        $this->assertNotNull($restoredSubagent->launchContext);
        $this->assertSame('subagent', $restoredSubagent->launchContext->kind);
        $this->assertSame($runId, $restoredSubagent->launchContext->producingRunId);
        $this->assertSame(4, $restoredSubagent->launchContext->producingTurnNo);
        $this->assertSame('openai-codex/gpt-5.6-sol', $restoredSubagent->launchContext->producingModel);
        $restoredInput = $inputStore->read($restoredSubagent->launchContext);
        $this->assertSame('AGENTS.md body', $restoredInput->agentsContext);
        $this->assertNull($restoredSubagent->humanInputAnswer, 'A renewed suspension clears the previous approval.');
        $this->assertNull($loaded->calls['bash-1']->launchContext);
        $this->assertSame(['subagent-1' => 'q-subagent'], $loaded->awaitingHumanInput);
    }

    public function testMismatchedLaunchContextFailsClosedBeforeToolboxExecution(): void
    {
        $accessor = new StackToolExecutionContextAccessor();
        $toolbox = new class implements ToolboxInterface {
            public bool $executed = false;

            public function getTools(): array
            {
                return [];
            }

            public function execute(SymfonyToolCall $toolCall): SymfonyToolResult
            {
                $this->executed = true;

                return new SymfonyToolResult($toolCall, 'should-not-run', new SourceCollection());
            }
        };
        $processor = $this->createMock(ToolResultProcessorInterface::class);
        $processor->expects($this->never())->method('process');
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: $accessor,
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResultProcessors: [$processor],
        );

        $result = $executor->execute(ToolCallBuilder::create('subagent-mismatch')
            ->withToolName('subagent')
            ->withArguments(['task' => 'x'])
            ->withOrderIndex(0)
            ->withRunId('run-a')
            ->withContext([
                'turn_no' => 2,
                'parent_model' => 'model-a',
                'cancel_token' => new class implements CancellationTokenInterface {
                    public function isCancellationRequested(): bool
                    {
                        return false;
                    }
                },
                'launch_context' => new ToolLaunchContextDTO(
                    kind: ToolLaunchContextDTO::KIND_SUBAGENT,
                    producingRunId: 'run-b',
                    producingTurnNo: 2,
                    producingModel: 'model-a',
                ),
            ])
            ->build());

        $this->assertFalse($toolbox->executed);
        $this->assertTrue($result->isError);
        $this->assertSame(ToolCallException::class, $result->details['error_type'] ?? null);
        $this->assertStringContainsString('does not match tool envelope run', $result->content[0]['text'] ?? '');
        $this->assertNull($accessor->current());
    }
}

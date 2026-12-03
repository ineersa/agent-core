<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\CommandHandler;

use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Contract\Tool\ToolExecutorInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\ExecuteShellToolCall;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Tool\ToolCall;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\CodingAgent\Runtime\Controller\CommandHandler\ExecuteShellToolCallWorker;
use Ineersa\CodingAgent\Runtime\Projection\SubagentProgressDisplayFormatter;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\ToolProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Ineersa\Tui\Transcript\TranscriptDisplayState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[CoversClass(ExecuteShellToolCallWorker::class)]
final class ExecuteShellToolCallWorkerTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testDispatchedShellResultProjectsBashDisplayDetails(bool $backgrounded): void
    {
        $path = '/home/user/project/.hatfield/sessions/42/artifacts/attachments/'.str_repeat('a', 64).'/'.str_repeat('b', 64).'.txt';
        $map = $backgrounded ? ['state' => 'backgrounded', 'pid' => 123] : [
            'state' => 'completed', 'output' => "start-output\ncommand-tail\x1b[38;2;11;22;33m", 'exit_code' => 7, 'pid' => 123, 'output_truncated' => true, 'output_path' => $path,
        ];
        $bus = new TestMessageBus();
        $executor = $this->createStub(ToolExecutorInterface::class);
        $details = $backgrounded ? ['backgrounded' => true] : ['retained_log' => ['path' => $path, 'tail' => $map['output'], 'exit_code' => 7]];
        $text = $backgrounded ? "Command moved to background.\nPID: 123" : "Command failed with exit code 7.\n\nOutput:\nSaved full output: {$path}";
        $executor->method('execute')->willReturn(new ToolResult('shell-card', 'bash', [['type' => 'text', 'text' => $text]], $details, isError: !$backgrounded, structuredContent: $map));
        $worker = new ExecuteShellToolCallWorker($bus, $executor, new TestLogger(), new ToolExecutionResultStore());
        $worker(new ExecuteShellToolCall(runId: '42', turnNo: 1, stepId: 'step', attempt: 1, toolCallId: 'shell-card', commandText: 'fixture', standalone: true));
        $this->assertCount(1, $bus->messages);
        $dispatched = $bus->messages[0];
        $this->assertInstanceOf(ToolCallResult::class, $dispatched);
        $this->assertSame($map, $dispatched->result['structuredContent'] ?? null);
        $this->assertSame($details, $dispatched->result['details'] ?? null);

        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $codec = new ToolExecutionEndPayloadCodec($serializer);
        $dispatcher = new EventDispatcher();
        $mapper = new RuntimeEventMapper($dispatcher, $codec, $serializer);
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(new SubagentProgressDisplayFormatter(), $serializer));
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $events = [
            new RunEvent('42', 1, 1, RunEventTypeEnum::ToolExecutionStart->value, ['tool_call_id' => 'shell-card', 'tool_name' => 'bash', 'arguments' => ['command' => 'fixture']]),
            new RunEvent('42', 2, 1, RunEventTypeEnum::ToolExecutionEnd->value, $codec->toEventPayload($dispatched)),
        ];
        foreach ($events as $event) {
            $runtime = $mapper->toRuntimeEvent($event);
            $this->assertNotNull($runtime);
            $projector->accept($runtime);
        }
        $state = new TranscriptDisplayState(previewableBlocksExpanded: false);
        $harness = new VirtualTuiHarness(columns: 54, rows: 35, sessionId: '42', displayState: $state);
        $harness->screen()->setWorkingVisible(false);
        $harness->screen()->setTranscriptBlocks($projector->blocks());
        $harness->render();
        $collapsed = $harness->plainScreenText();
        if ($backgrounded) {
            $this->assertStringContainsString('bash · backgrounded', $collapsed);
            $this->assertStringContainsString('PID: 123', $collapsed);
        } else {
            $this->assertStringContainsString('exit code 7', $collapsed);
            $this->assertStringContainsString('command-tail', $collapsed);
            $this->assertStringNotContainsString("\x1b[38;2;11;22;33m", $harness->ansiOutput());
            $this->assertStringContainsString('Retained log', $collapsed);
            $this->assertStringNotContainsString('aaaa', $collapsed);
        }
        $state->previewableBlocksExpanded = true;
        $harness->screen()->setTranscriptBlocks($projector->blocks());
        $harness->render();
        $expanded = $harness->plainScreenText();
        $this->assertStringContainsString($backgrounded ? 'PID: 123' : 'bbbb', $expanded);
        $this->assertStringNotContainsString('state:', $expanded);
    }

    public function testSuccessfulDeliveryReleasesRememberedResultsAcrossRepeatedCalls(): void
    {
        $store = new ToolExecutionResultStore();
        $executor = $this->rememberingExecutor($store, 'ok');
        $worker = new ExecuteShellToolCallWorker(new TestMessageBus(), $executor, new TestLogger(), $store);

        for ($i = 0; $i < 5; ++$i) {
            $toolCallId = 'shell-success-'.$i;
            $worker(new ExecuteShellToolCall(
                runId: 'run-shell-success',
                turnNo: 1,
                stepId: 'shell-step',
                attempt: 1,
                toolCallId: $toolCallId,
                commandText: 'true',
                standalone: true,
            ));
            $this->assertNull($store->findByRunToolCall('run-shell-success', $toolCallId));
        }
    }

    public function testFailedDeliveryKeepsRememberedResult(): void
    {
        $store = new ToolExecutionResultStore();
        $executor = $this->rememberingExecutor($store, 'kept-on-failure');
        $bus = new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                throw new \RuntimeException('dispatch failed');
            }
        };
        $logger = new TestLogger();
        $worker = new ExecuteShellToolCallWorker($bus, $executor, $logger, $store);

        $result = $worker(new ExecuteShellToolCall(
            runId: 'run-shell-fail',
            turnNo: 1,
            stepId: 'shell-step',
            attempt: 1,
            toolCallId: 'shell-fail-1',
            commandText: 'true',
            standalone: true,
        ));

        $this->assertSame('shell-fail-1', $result->toolCallId);
        $this->assertNotNull($store->findByRunToolCall('run-shell-fail', 'shell-fail-1'));
        $this->assertSame('runtime.result_send_failed', $logger->records[array_key_last($logger->records)]['message']);
    }

    private function rememberingExecutor(ToolExecutionResultStore $store, string $text): ToolExecutorInterface
    {
        return new class($store, $text) implements ToolExecutorInterface {
            public function __construct(
                private ToolExecutionResultStore $store,
                private string $text,
            ) {
            }

            public function execute(ToolCall $toolCall): ToolResult
            {
                $result = new ToolResult(
                    toolCallId: $toolCall->toolCallId,
                    toolName: 'bash',
                    content: [['type' => 'text', 'text' => $this->text]],
                    details: [],
                    isError: false,
                );
                $this->store->remember(
                    $toolCall->runId ?? 'missing-run',
                    $toolCall->toolCallId,
                    'bash',
                    null,
                    $result,
                );

                return $result;
            }
        };
    }
}

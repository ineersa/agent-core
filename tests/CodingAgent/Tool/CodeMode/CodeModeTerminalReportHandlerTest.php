<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool\CodeMode;

use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionCorrelation;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\CodingAgent\Config\BackgroundProcessConfig;
use Ineersa\CodingAgent\Entity\BackgroundProcessRepository;
use Ineersa\CodingAgent\Runtime\InProcess\InMemoryRuntimeEventSink;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\Support\TestProcessRuntime;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessLifecycle;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeProcessOwner;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeReplyTransportFactory;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeTerminalIdentity;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeTerminalReportHandler;
use Ineersa\CodingAgent\Tool\CodeMode\DTO\CodeModeTerminalReportDTO;
use Ineersa\CodingAgent\Tool\OutputCap;
use Ineersa\CodingAgent\Tool\OutputCapToolResultProcessor;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/** @covers \Ineersa\CodingAgent\Tool\CodeMode\CodeModeTerminalReportHandler */
final class CodeModeTerminalReportHandlerTest extends IsolatedKernelTestCase
{
    public function testDispatchesRetainedCanonicalResultWithFinalDiagnosticsAfterExit(): void
    {
        $root = TestDirectoryIsolation::createProjectTempDir('code-mode-terminal');
        $previous = getenv('HATFIELD_CONSUMER_STDOUT_EVENTS');
        putenv('HATFIELD_CONSUMER_STDOUT_EVENTS=0');
        try {
            $container = self::getContainer();
            $runId = $container->get(HatfieldSessionStore::class)->createSession('canonical terminal report');
            $call = new DeferredToolCompletionCorrelation('invocation', $runId, 3, 'agent-step', 2, 'agent-key', 'agent-call', 'code_mode', ['script' => 'return 42;'], 4);
            $deferred = $container->get(DeferredToolCompletionRepositoryInterface::class);
            TestToolBatchRegistration::registerDeferredInvocation($container->get(ToolBatchStoreInterface::class), $call);
            $deferred->registerPending($call);
            $store = $container->get(ProcessStore::class);
            $owner = new CodeModeProcessOwner(
                new ProcessLifecycle(new BackgroundProcessConfig(storageDir: $root), new NullLogger(), new LockFactory(new FlockStore($root)), TestProcessRuntime::source()),
                $container->get(BackgroundProcessRepository::class),
                $store,
            );
            $workspace = $root.'/workspace';
            $deferred->markBackgrounded($call->deferredId, new \DateTimeImmutable());
            $listener = stream_socket_server('tcp://127.0.0.1:0');
            $this->assertIsResource($listener);
            $address = stream_socket_get_name($listener, false);
            $this->assertIsString($address);
            $port = substr($address, strrpos($address, ':') + 1);
            $owner->launch($runId, $call->deferredId, $workspace, 'exit 0', hrtime(true),
                ['explicitTimeout' => null, 'callerTimeout' => null, 'retainOutput' => false, 'attachmentOwner' => $call->toolCallId],
                afterExit: 'exec 3<>/dev/tcp/127.0.0.1/'.$port.'; IFS= read -r release <&3');
            $peer = stream_socket_accept($listener, 2);
            $this->assertIsResource($peer);
            $payloads = $container->get(ToolPayloadStoreInterface::class);
            $raw = CodeModeTerminalIdentity::forInvocation($runId, $call->deferredId);
            $payloads->publishFirstResult(new ToolCallResult(
                $runId, $raw->turnNo, $raw->stepId, $raw->attempt, $raw->idempotencyKey, $raw->toolCallId, $raw->orderIndex,
                new ToolResult($raw->toolCallId, 'code_mode', [], structuredContent: ['ok' => true, 'result' => ['attachment_refs' => [['type' => 'image_ref', 'path' => 'opaque-data']]]]),
            ), $raw);
            $bus = new TestMessageBus();
            $handler = new CodeModeTerminalReportHandler(
                $owner, $deferred, $bus, $container->get(OutputCap::class), $payloads,
                $container->get(OutputCapToolResultProcessor::class),
                $container->get(CodeModeReplyTransportFactory::class),
                $container->get(RunOperationalStatusReaderInterface::class),
            );
            $report = new CodeModeTerminalReportDTO($runId, $call->deferredId);
            $fs = new Filesystem();
            $fs->dumpFile($workspace.'/stdout.log', "shutdown output\n");
            $fs->dumpFile($workspace.'/stderr.log', "shutdown warning\n");
            $handler($report);
            $events = iterator_to_array($container->get(InMemoryRuntimeEventSink::class)->drain($runId));
            $this->assertSame(['background_job.started', 'background_job.ended'], array_column($events, 'type'));
            $this->assertSame([['job_id' => 'code-mode:invocation', 'owner_run_id' => $runId], ['job_id' => 'code-mode:invocation', 'owner_run_id' => $runId]], array_column($events, 'payload'));

            $this->assertCount(1, $bus->messages);
            $message = $bus->messages[0];
            $this->assertInstanceOf(ToolCallResult::class, $message);
            $this->assertSame([$runId, 3, 'agent-step', 2, 'agent-key', 'agent-call', 4], [
                $message->runId(), $message->turnNo(), $message->stepId(), $message->attempt(),
                $message->idempotencyKey(), $message->toolCallId, $message->orderIndex,
            ]);
            $this->assertFalse($message->isError);
            $this->assertEquals(new ToolResult('agent-call', 'code_mode', [], structuredContent: [
                'code_mode_value' => ['attachment_refs' => [['type' => 'image_ref', 'path' => 'opaque-data']]],
                'code_mode_diagnostics' => ['stdout' => 'shutdown output', 'stderr' => 'shutdown warning'],
            ]), $message->result);
            $this->assertNull($message->toolIdempotencyKey);
            $this->assertNull($message->mode);
            $this->assertSame(['script' => 'return 42;'], $message->arguments);
        } finally {
            if (\is_resource($peer ?? null)) {
                fclose($peer);
            }
            if (\is_resource($listener ?? null)) {
                fclose($listener);
            }
            putenv(false === $previous ? 'HATFIELD_CONSUMER_STDOUT_EVENTS' : 'HATFIELD_CONSUMER_STDOUT_EVENTS='.$previous);
            TestDirectoryIsolation::removeDirectory($root);
        }
    }
}

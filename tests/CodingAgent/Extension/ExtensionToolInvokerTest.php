<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Handler\ToolExecutor;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolResponseRegistry;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolExecutorInterface;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolResultProcessorInterface;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\ToolCall;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Infrastructure\Serialization\ToolResponseNormalizer;
use Ineersa\CodingAgent\Extension\ExtensionToolInvoker;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\OutputCap;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecInterface;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecResultDTO;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ContextualExtensionToolHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\DTO\ToolResponseDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolInvocationContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolInvocationRequestDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;
use Ineersa\HatfieldExt\ObservationalMemory\Query\OmQueryService;
use Ineersa\HatfieldExt\ObservationalMemory\Runtime\OmSettings;
use Ineersa\HatfieldExt\ObservationalMemory\Tool\OmToolRegistrationFactory;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class ExtensionToolInvokerTest extends IsolatedKernelTestCase
{
    public function testNativeBudgetRetainedOutputsAndStickyCancellationSurviveProcessingFailure(): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('standalone native tools');
        $projection = $container->get(RunOperationalProjectionRepository::class);
        $projection->replace(new RunState($run, RunStatus::Completed));
        $contexts = $container->get(StackToolExecutionContextAccessor::class);
        $payloads = $container->get(ToolPayloadStoreInterface::class);
        $toolSets = $container->get(ToolSetResolverInterface::class);
        $makeInvoker = static fn (ToolExecutorInterface $executor): ExtensionToolInvoker => new ExtensionToolInvoker(
            static fn () => $executor, $contexts, $projection, $container->get(EventStoreInterface::class),
            $container->get(ToolExecutionResultStore::class), $payloads, $container->get(ToolResponseNormalizer::class), $container->get(ToolResponseRegistry::class), $run, $toolSets,
        );
        $invoker = $makeInvoker($container->get(ToolExecutorInterface::class));
        $api = $container->get(ExtensionApiInterface::class);
        $handler = new class($projection) implements ContextualExtensionToolHandlerInterface {
            public ?int $budget = null;
            public bool $observedCancellation = false;

            public function __construct(private RunOperationalProjectionRepository $projection)
            {
            }

            public function __invoke(array $arguments, ToolInvocationContextDTO $context): mixed
            {
                $this->budget = $context->timeoutSeconds;
                if ($arguments['cancel'] ?? false) {
                    $this->projection->replace(new RunState($context->runId, RunStatus::Cancelling));
                    $this->observedCancellation = $context->cancellationToken?->isCancellationRequested() ?? false;
                    $this->projection->replace(new RunState($context->runId, RunStatus::Completed));
                }

                return \array_key_exists('structured', $arguments)
                    ? new ToolResponseDTO(structuredContent: $arguments['structured'], explicitNullStructuredContent: null === $arguments['structured'])
                    : 'native handler returned';
            }
        };
        $api->registerTool(new ToolRegistrationDTO('native_probe', 'Observe native context', ['type' => 'object'], $handler, timeoutSeconds: 10));
        $budget = $invoker->invoke(new ToolInvocationRequestDTO($run, 'budget', 'native_probe', []));
        $this->assertFalse($budget->isError);
        $this->assertSame(10, $handler->budget);
        $this->assertNull($budget->structuredContent);
        $this->assertFalse($budget->explicitNullStructuredContent);
        foreach ([['value' => null], [1, false], false, null] as $index => $value) {
            $structured = $invoker->invoke(new ToolInvocationRequestDTO($run, 'structured-'.$index, 'native_probe', ['structured' => $value]));
            $this->assertFalse($structured->isError, $structured->text);
            $this->assertSame($value, $structured->structuredContent);
            $this->assertSame(null === $value, $structured->explicitNullStructuredContent);
            $this->assertSame('', $structured->text);
            $this->assertSame([], $structured->content);
        }

        $path = $this->isolatedCwd().'/large.txt';
        file_put_contents($path, str_repeat('x', 1_200_000)."\n");
        $direct = $invoker->invoke(new ToolInvocationRequestDTO($run, 'direct', 'read', ['path' => $path], true));
        $this->assertFalse($direct->isError, $direct->content[0]['text']);
        $this->assertCount(1, $direct->outputs, 'Native capture and processor must not retain duplicate copies.');
        $standaloneCodeMode = $invoker->invoke(new ToolInvocationRequestDTO($run, 'outer', 'code_mode', ['script' => 'return 42;'], true));
        $this->assertTrue($standaloneCodeMode->isError);
        $this->assertStringContainsString('Code-mode session broker unavailable.', $standaloneCodeMode->content[0]['text']);

        $container->get(OutputCap::class)->cleanupRun($run, 'test-retained-output');
        $reference = $direct->outputs[0];
        $this->assertFileExists($reference->path);
        $this->assertStringContainsString('tool-attachments', $reference->path);
        $this->assertSame($reference->byteCount, filesize($reference->path));
        $this->assertSame(hash_file('sha256', $path), hash_file('sha256', $reference->path));

        $processor = new class implements ToolResultProcessorInterface {
            public function process(ToolResult $result, ToolCall $toolCall): ToolResult
            {
                throw new \RuntimeException('processor failed after cancellation');
            }
        };
        $executor = new ToolExecutor(new ToolExecutionResultStore(), $container->get(ToolboxInterface::class), $contexts, $toolSets, clock: new MonotonicClock(), tracer: new RunTracer(new NullLogger()), toolResultProcessors: [$processor], toolResponses: new ToolResponseRegistry([]));
        $cancelled = $makeInvoker($executor)->invoke(new ToolInvocationRequestDTO($run, 'cancelled', 'native_probe', ['cancel' => true]));
        $this->assertTrue($handler->observedCancellation);
        $this->assertSame(RunStatus::Completed, $projection->findOperationalStatus($run)?->status);
        $this->assertTrue($cancelled->isError, 'Keep the processor failure rather than replacing it with success.');
        $this->assertStringContainsString('result could not be processed', $cancelled->content[0]['text']);
        $this->assertTrue($cancelled->cancelled, 'Owner continuation cannot clear the invocation cancellation latch.');
    }

    public function testRegisteredRecallPreservesNativeInterruptMapAndCancellationFlag(): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('cancel registered recall');
        $projection = $container->get(RunOperationalProjectionRepository::class);
        $projection->replace(new RunState($run, RunStatus::Completed));
        $cwd = $this->isolatedCwd();
        $exec = $this->createStub(ExecInterface::class);
        $exec->method('exec')->willReturn(new ExecResultDTO($cwd."\n".$cwd, '', 0));
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects($this->never())->method('request');
        $query = new OmQueryService(
            $exec,
            $cwd,
            static function (string $runId) use ($projection): bool {
                // Cancel after the handler's initial checkpoint, before Librarian I/O.
                $projection->replace(new RunState($runId, RunStatus::Cancelling));

                return false;
            },
            OmSettings::fromArray(['librarian' => ['url' => 'http://librarian.test/_mcp']]),
            librarianHttpClient: $http,
        );
        $api = $container->get(ExtensionApiInterface::class);
        $api->registerTool(OmToolRegistrationFactory::recall($query));
        $invoker = new ExtensionToolInvoker(
            static fn () => $container->get(ToolExecutorInterface::class),
            $container->get(StackToolExecutionContextAccessor::class), $projection, $container->get(EventStoreInterface::class),
            $container->get(ToolExecutionResultStore::class), $container->get(ToolPayloadStoreInterface::class),
            $container->get(ToolResponseNormalizer::class), $container->get(ToolResponseRegistry::class), $run, $container->get(ToolSetResolverInterface::class),
        );
        $response = $invoker->invoke(new ToolInvocationRequestDTO($run, 'recall-cancel', 'recall', ['id' => str_repeat('a', 12)]));

        $this->assertSame(['cancelled' => true, 'message' => 'Librarian request cancelled.'], $response->structuredContent, $response->text);
        $this->assertTrue($response->cancelled);
        $this->assertFalse($response->isError);
        $this->assertSame([], $response->content);
        $this->assertSame('', $response->text);
    }

    protected static function configureIsolatedProjectBeforeKernelBoot(string $classCwd): void
    {
        file_put_contents($classCwd.'/.hatfield/settings.yaml', "tools:\n    code_mode:\n        enabled: true\nextensions:\n    enabled: []\n");
    }
}

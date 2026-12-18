<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Application\Handler;

use Ineersa\AgentCore\Application\Handler\ExecuteLlmStepReferenceWorker;
use Ineersa\AgentCore\Application\Handler\ExecuteLlmStepWorker;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Contract\Exception\LlmInputReferenceRefusedException;
use Ineersa\AgentCore\Contract\LlmInputReferenceResolverInterface;
use Ineersa\AgentCore\Contract\Model\PlatformInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStepReference;
use Ineersa\AgentCore\Domain\Message\LlmStepResult;
use Ineersa\AgentCore\Domain\Model\ModelInvocationRequest;
use Ineersa\AgentCore\Domain\Model\PlatformInvocationResult;
use Ineersa\AgentCore\Tests\Support\SymfonyAiTestMessages;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ExecuteLlmStepReferenceWorkerTest extends TestCase
{
    /** @var list<ModelInvocationRequest> */
    private array $requests = [];

    public function testResolvedInputRunsThroughTheOrdinaryWorker(): void
    {
        $bus = new TestMessageBus();
        $resolved = new ExecuteLlmStep('run-1', 2, 'step-2', 1, 'key-2', 'tools-2', [new AgentMessage('user', [['type' => 'text', 'text' => 'REPLAYED']])]);
        $worker = $this->worker($bus, static fn (): ExecuteLlmStep => $resolved, new TestLogger());

        $result = $worker(self::reference());

        $this->assertNull($result->error);
        $this->assertCount(1, $this->requests);
        $this->assertSame('REPLAYED', $this->requests[0]->input->messages[0]->content[0]['text']);
        $this->assertSame([$result], $bus->messages);
    }

    public function testRefusedInputFailsTheStepWithoutAProviderCall(): void
    {
        $bus = new TestMessageBus();
        $logger = new TestLogger();
        $worker = $this->worker($bus, static fn (): never => throw new LlmInputReferenceRefusedException('Replayed LLM input does not match the digest recorded for its start record.'), $logger);

        $result = $worker(self::reference());

        $this->assertSame([], $this->requests);
        $this->assertSame([$result], $bus->messages);
        $this->assertInstanceOf(LlmStepResult::class, $result);
        $this->assertSame(['run-1', 2, 'step-2', 1, 'key-2', 'tools-2'], [$result->runId(), $result->turnNo(), $result->stepId(), $result->attempt(), $result->idempotencyKey(), $result->toolsRef]);
        $this->assertSame(['type' => 'llm_input_reference_refused', 'message' => 'Replayed LLM input does not match the digest recorded for its start record.', 'retryable' => false], $result->error);
        $this->assertSame('error', $result->stopReason);
        $this->assertSame(['llm_input.reference_refused'], array_column($logger->records, 'message'));
    }

    public function testOtherResolutionFailuresPropagateForTransportRetry(): void
    {
        $bus = new TestMessageBus();
        $logger = new TestLogger();
        $failure = new \RuntimeException('Canonical history was replaced while the LLM input was replayed.');
        $worker = $this->worker($bus, static fn (): never => throw $failure, $logger);

        try {
            $worker(self::reference());
            $this->fail('A transient resolution failure must propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
        $this->assertSame([], $bus->messages, 'No result is committed; the same reference is retried.');
        $this->assertSame([], $this->requests);
        $this->assertSame(['llm_input.reference_resolution_failed'], array_column($logger->records, 'message'));
    }

    /** @param \Closure(ExecuteLlmStepReference): ExecuteLlmStep $resolve */
    private function worker(TestMessageBus $bus, \Closure $resolve, TestLogger $logger): ExecuteLlmStepReferenceWorker
    {
        $resolver = new class($resolve) implements LlmInputReferenceResolverInterface {
            public function __construct(private readonly \Closure $resolve)
            {
            }

            public function resolve(ExecuteLlmStepReference $reference): ExecuteLlmStep
            {
                return ($this->resolve)($reference);
            }
        };
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(function (ModelInvocationRequest $request): PlatformInvocationResult {
            $this->requests[] = $request;

            return new PlatformInvocationResult(SymfonyAiTestMessages::assistantText('Answer.'), model: 'test/model-a');
        });

        return new ExecuteLlmStepReferenceWorker($resolver, new ExecuteLlmStepWorker($bus, $platform, new RunTracer(new NullLogger()), new NullLogger()), $bus, $logger);
    }

    private static function reference(): ExecuteLlmStepReference
    {
        return (new ExecuteLlmStepReference('run-1', 2, 'step-2', 1, 'key-2', 'tools-2', 1, 'abc'))->bindCanonicalStartRecord(4, 900);
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Handler;

use Ineersa\AgentCore\Contract\Exception\LlmInputReferenceRefusedException;
use Ineersa\AgentCore\Contract\LlmInputReferenceResolverInterface;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStepReference;
use Ineersa\AgentCore\Domain\Message\LlmStepResult;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Rebuilds a referenced LLM input and runs it through the ordinary worker once.
 *
 * Input that cannot be rebuilt exactly, including history the replay cannot
 * decode or apply, fails the step without a provider call, with the resolver's
 * own message. Any other resolver failure, such as a failed archive read,
 * propagates so the transport retries the same reference; when retries run out
 * the operation stays interrupted and remains eligible for /repair.
 */
final readonly class ExecuteLlmStepReferenceWorker
{
    public function __construct(
        private LlmInputReferenceResolverInterface $resolver,
        private ExecuteLlmStepWorker $worker,
        private MessageBusInterface $commandBus,
        private LoggerInterface $logger,
    ) {
    }

    #[AsMessageHandler(bus: 'agent.execution.bus')]
    public function __invoke(ExecuteLlmStepReference $reference): LlmStepResult
    {
        $context = [
            'run_id' => $reference->runId(),
            'session_id' => $reference->runId(),
            'turn_no' => $reference->turnNo(),
            'step_id' => $reference->stepId(),
            'component' => 'llm_input_reference',
        ];
        try {
            $step = $this->resolver->resolve($reference);
        } catch (LlmInputReferenceRefusedException $exception) {
            $this->logger->warning('llm_input.reference_refused', [...$context, 'event_type' => 'llm_input.reference_refused', 'error_message' => $exception->getMessage()]);
            $result = new LlmStepResult(
                runId: $reference->runId(),
                turnNo: $reference->turnNo(),
                stepId: $reference->stepId(),
                attempt: $reference->attempt(),
                idempotencyKey: $reference->idempotencyKey(),
                assistantMessage: null,
                usage: [],
                stopReason: 'error',
                error: ['type' => 'llm_input_reference_refused', 'message' => $exception->getMessage(), 'retryable' => false],
                toolsRef: $reference->toolsRef,
                modelNotifications: [],
            );
            $this->commandBus->dispatch($result);

            return $result;
        } catch (\Throwable $exception) {
            $this->logger->warning('llm_input.reference_resolution_failed', [...$context, 'event_type' => 'llm_input.reference_resolution_failed', 'exception_class' => $exception::class, 'error_message' => $exception->getMessage()]);

            throw $exception;
        }

        return ($this->worker)($step);
    }
}

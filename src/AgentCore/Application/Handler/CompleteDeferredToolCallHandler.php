<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Handler;

use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionStatusEnum;
use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Domain\Message\CompleteDeferredToolCall;
use Ineersa\AgentCore\Infrastructure\RunLogContext;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class CompleteDeferredToolCallHandler
{
    public function __construct(
        private DeferredToolCompletionRepositoryInterface $deferredRepository,
        private MessageBusInterface $commandBus,
        private RunLockManager $locks,
        private ToolBatchStoreInterface $batches,
        private LoggerInterface $logger,
    ) {
    }

    #[AsMessageHandler(bus: 'agent.command.bus')]
    public function __invoke(CompleteDeferredToolCall $message): void
    {
        if (DeferredToolCompletionStatusEnum::Completed === $this->deferredRepository->status($message->deferredId)) {
            return;
        }
        $correlation = $this->deferredRepository->findByDeferredId($message->deferredId);
        if (null === $correlation) {
            $this->logger->warning('deferred_tool_completion.unknown_correlation', [
                'deferred_id' => $message->deferredId,
                'component' => 'tool',
                'event_type' => 'deferred_tool_completion.unknown_correlation',
            ]);

            throw new \RuntimeException(\sprintf('Unknown deferred tool completion id "%s".', $message->deferredId));
        }

        RunLogContext::enter([
            'run_id' => $correlation->runId,
            'session_id' => $correlation->runId,
            'component' => 'tool',
            'event_type' => 'deferred_tool_completion.started',
            'deferred_id' => $message->deferredId,
            'tool_call_id' => $correlation->toolCallId,
        ]);

        try {
            if (DeferredToolCompletionStatusEnum::Completed === $this->deferredRepository->status($message->deferredId)) {
                return;
            }

            $toolCallResult = ToolCallResultFactory::fromDeferredCorrelationAndCompletion(
                $correlation,
                $message->content,
                $message->details,
                $message->isError,
                $message->error,
                $message->structuredContent,
            );
            // Keep the existing pending correlation until sending succeeds. A
            // transport loss needs explicit repair, not another publication queue.
            $this->locks->afterRelease($correlation->runId, function () use ($message, $correlation, $toolCallResult): void {
                try {
                    $this->commandBus->dispatch($toolCallResult);
                    $this->settle($message->deferredId, $correlation->runId, $correlation->turnNo, $correlation->stepId);
                } catch (\Throwable $exception) {
                    $this->logger->warning('deferred_tool_completion.delivery_failed', [
                        'run_id' => $correlation->runId,
                        'session_id' => $correlation->runId,
                        'component' => 'deferred_tool_completion',
                        'event_type' => 'deferred_tool_completion.delivery_failed',
                        'deferred_id' => $message->deferredId,
                        'exception_class' => $exception::class,
                        'error' => DiagnosticMessageSanitizer::sanitize($exception->getMessage()),
                    ]);
                }
            });
        } finally {
            RunLogContext::leave();
        }
    }

    /** Settle sent or explicitly discarded completions, then retry guarded cleanup. */
    public function settle(string $deferredId, string $runId, int $turnNo, string $stepId): void
    {
        $this->locks->synchronized($runId, function () use ($deferredId, $runId, $turnNo, $stepId): void {
            $this->deferredRepository->markCompleted($deferredId);
            // Synchronous delivery and obsolete destinations can leave a settled
            // batch retained solely by its pending deferred marker.
            $this->batches->delete($runId, $turnNo, $stepId);
        });
    }
}

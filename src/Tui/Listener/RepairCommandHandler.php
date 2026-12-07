<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\RepairResult;
use Ineersa\CodingAgent\Runtime\Contract\SessionRepairRefusalReasonEnum;
use Ineersa\Tui\Command\CommandResult;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\SlashCommandHandler;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\Runtime\TuiSessionState;
use Psr\Log\LoggerInterface;

/**
 * Handler for the /repair slash command on the active session.
 *
 * Routes through {@see AgentSessionClient} so repair executes in the owning
 * runtime (controller process in production), not the TUI parent.
 *
 * @internal Registered by RepairCommandRegistrar
 */
final class RepairCommandHandler implements SlashCommandHandler
{
    public function __construct(
        private readonly AgentSessionClient $client,
        private readonly TuiSessionState $state,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function handle(SlashCommand $command): CommandResult
    {
        if ('' !== trim($command->args)) {
            return new TranscriptMessage(
                '/repair does not accept arguments.',
                'system',
                'error',
            );
        }

        $runId = $this->state->handle?->runId;
        if (null === $runId || '' === $runId) {
            return new TranscriptMessage(
                'No active session to repair.',
                'system',
                'error',
            );
        }

        try {
            $result = $this->client->repair($runId, true);
        } catch (\Throwable $exception) {
            $this->logger->error('session_repair.command_failed', [
                'run_id' => $runId,
                'component' => 'tui.repair_command',
                'event_type' => 'session_repair.command_failed',
                'exception_class' => $exception::class,
                'exception_code' => $exception->getCode(),
                'exception_message' => $exception->getMessage(),
            ]);

            return new TranscriptMessage(
                'Session repair failed: '.$exception->getMessage(),
                'system',
                'error',
            );
        }

        if (null !== $result->tailRepair) {
            $message = $result->tailRepair;
            if (null !== $result->refusalReason || $result->repairableStaleCancellationDetected || $result->activeOperationsRedriven > 0) {
                $message .= ' '.$this->formatUserMessage($result);
            }
            if (!$this->state->sessionReady) {
                $message .= ' Run /reload to attach the session.';
            }

            return new TranscriptMessage($message, 'system', null !== $result->refusalReason ? 'error' : 'system');
        }

        return new TranscriptMessage(
            $this->formatUserMessage($result),
            'system',
            $this->messageStyle($result),
        );
    }

    private function formatUserMessage(RepairResult $result): string
    {
        if (null !== $result->refusalReason) {
            return match ($result->refusalReason) {
                SessionRepairRefusalReasonEnum::DuplicateSequences => 'Session repair refused: duplicate event sequences.',
                SessionRepairRefusalReasonEnum::ActiveStreaming => 'Session repair refused: the session is actively streaming.',
                SessionRepairRefusalReasonEnum::AmbiguousPendingWork => 'Session repair refused: pending tool work is ambiguous.',
                SessionRepairRefusalReasonEnum::NoEvents => 'Session repair refused: no canonical events were found.',
                SessionRepairRefusalReasonEnum::ReplayValidationFailed => 'Session repair refused: replay validation failed.',
            };
        }

        if ($result->staleCancellationRepaired) {
            return $result->message;
        }

        if ($result->activeOperationsRedriven > 0) {
            return $result->message;
        }

        if (!$result->repairableStaleCancellationDetected) {
            return 'No repairable corruption detected.';
        }

        return $result->message;
    }

    private function messageStyle(RepairResult $result): string
    {
        if (null !== $result->refusalReason) {
            return 'error';
        }

        if ($result->staleCancellationRepaired || $result->activeOperationsRedriven > 0) {
            return 'system';
        }

        return 'muted';
    }
}

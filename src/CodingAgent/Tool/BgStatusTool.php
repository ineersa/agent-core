<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Tool\Exception\MalformedToolResultException;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\CodingAgent\Config\BackgroundProcessConfig;
use Ineersa\CodingAgent\Entity\BackgroundProcessStatusEnum;
use Ineersa\CodingAgent\Tool\Arguments\BgStatusArgumentsDTO;
use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;

/**
 * Inspect, tail-log, and stop user-accepted background processes.
 *
 * Implements HatfieldToolProviderInterface for automatic registration
 * as a permanent tool and the Symfony AI native tool contract (typed DTO arguments).
 *
 * Actions:
 *  - list:  Show user-accepted background processes with status, scoped to
 *           the current session via ambient ToolContext.
 *  - log:   Return the tail of a background process log file, scoped to
 *           the current session.
 *  - stop:  Terminate a background process (TERM → grace → KILL), scoped
 *           to the current session.
 *
 * Session ownership: resolves the current run/session ID from the ambient
 * StackToolExecutionContextAccessor (ToolContext::runId()) and passes it
 * to every BackgroundProcessManager call. This ensures the LLM sees and
 * operates only on user-accepted processes it owns; private foreground
 * supervision rows are never exposed.
 */
final class BgStatusTool implements HatfieldToolProviderInterface
{
    public const string NAME = 'bg_status';

    public const string DESCRIPTION = 'Inspect or stop this session\'s tracked background Bash jobs.';

    public function __construct(
        private readonly BackgroundProcessManager $manager,
        private readonly BackgroundProcessConfig $config,
        private readonly StackToolExecutionContextAccessor $contextAccessor,
    ) {
    }

    /**
     * Execute the bg_status tool.
     *
     * @param BgStatusArgumentsDTO $arguments
     *                                        and optionally 'pid' (int)
     *
     * @return array<string, mixed>|string Structured list, or log/stop text
     *
     * @throws ToolCallException on validation or execution failures
     */
    public function __invoke(
        #[MapToolArguments]
        BgStatusArgumentsDTO $arguments,
    ): array|string {
        // action is Choice-constrained and pid is conditionally required on
        // the DTO; the native ValidateToolCallArgumentsListener guarantees
        // both before the handler runs.
        return match ($arguments->action) {
            'list' => $this->handleList($arguments->verbose),
            'log' => $this->handleLog($arguments),
            'stop' => $this->handleStop($arguments),
            default => throw new \LogicException('Unreachable: action is Choice-constrained on BgStatusArgumentsDTO and rejected before invocation.'),
        };
    }

    /**
     * Return the tool definition for automatic provider registration.
     */
    public function definition(): ToolDefinitionDTO
    {
        return new ToolDefinitionDTO(
            name: self::NAME,
            description: self::DESCRIPTION,
            handler: $this,
            executionMode: ToolExecutionMode::Parallel,
            promptLine: 'bg_status action [pid] [verbose] — list, view logs for, or stop background processes',
        );
    }

    // ─── Action handlers ────────────────────────────────────────────

    /**
     * @return array<string, mixed> Background processes with compact previews or full details
     */
    private function handleList(bool $verbose): array
    {
        $entities = $this->manager->list($this->contextAccessor->requireCurrent()->runId());

        if ([] === $entities) {
            return [
                'processes' => [],
                'hint' => 'No background processes tracked. action=log and action=stop take a pid.',
            ];
        }

        $processes = [];
        foreach ($entities as $entity) {
            $status = $entity->status->value;
            if (BackgroundProcessStatusEnum::Stopped === $entity->status && null === $entity->finishedAt) {
                $status = 'stopping';
            }

            $command = $entity->command;
            if (!$verbose) {
                $firstLine = substr($command, 0, strcspn($command, "\r\n"));
                $command = $firstLine !== $command || mb_strlen($firstLine, 'UTF-8') > 120
                    ? mb_substr($firstLine, 0, 119, 'UTF-8').'…'
                    : $firstLine;
            }

            $processes[] = [
                'pid' => $entity->pid,
                'status' => $status,
                'exit_code' => $entity->exitCode,
                'started_at' => $entity->startedAt->format(\DateTimeInterface::ATOM),
                'command' => $command,
                ...($verbose ? ['pgid' => $entity->pgid, 'log_path' => $entity->logPath] : []),
            ];
        }

        return [
            'processes' => $processes,
            'hint' => 'Use verbose=true for full commands, PGIDs and log paths. action=log and action=stop take a pid.',
        ];
    }

    /**
     * @return string Log tail content
     *
     * @throws ToolCallException
     */
    private function handleLog(BgStatusArgumentsDTO $arguments): string
    {
        /** @var int $pid DTO When constraints require a positive pid for the log action. */
        $pid = $arguments->pid;

        try {
            $result = $this->manager->readLogTail($this->contextAccessor->requireCurrent()->runId(), $pid, $this->config->logTailChars);
        } catch (MalformedToolResultException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            throw new ToolCallException($e->getMessage(), retryable: false, hint: 'The process may have already finished or belongs to a different session. Run bg_status list to see available processes for this session.');
        }

        $lines = [];
        $lines[] = \sprintf('Background process PID %d log output:', $pid);
        $lines[] = \sprintf('Log path: %s', $result->logPath);
        $lines[] = \sprintf('Total log size: %d bytes', $result->totalBytes);

        if ($result->truncated) {
            $lines[] = \sprintf('(Showing last %d of %d bytes)', $this->config->logTailChars, $result->totalBytes);
        }

        $lines[] = '';
        $lines[] = '--- BEGIN LOG ---';
        $lines[] = $result->content;
        $lines[] = '--- END LOG ---';

        $text = implode("\n", $lines);

        // Output capping is now handled centrally by OutputCapToolResultProcessor.
        return $text;
    }

    /**
     * @return string Stop result summary
     *
     * @throws ToolCallException
     */
    private function handleStop(BgStatusArgumentsDTO $arguments): string
    {
        /** @var int $pid DTO When constraints require a positive pid for the stop action. */
        $pid = $arguments->pid;

        try {
            $result = $this->manager->stop($pid, $this->contextAccessor->requireCurrent()->runId());
        } catch (\RuntimeException $e) {
            throw new ToolCallException($e->getMessage(), retryable: false, hint: 'The process may have already finished. Run bg_status list to see current state.');
        }

        if ($result->alreadyFinished) {
            return \sprintf('Process PID %d had already finished.', $pid);
        }

        $signalDesc = match ($result->signalSent) {
            'term' => 'SIGTERM (graceful shutdown)',
            'term+kill' => 'SIGTERM then SIGKILL (forced termination)',
            default => $result->signalSent,
        };

        return \sprintf(
            'Process PID %d stopped. Signal: %s. PGID: %s.',
            $pid,
            $signalDesc,
            $result->pgid ?? 'N/A',
        );
    }
}

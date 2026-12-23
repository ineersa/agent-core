<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\CodingAgent\Infrastructure\ProviderQuota\ProviderQuotaProbeService;
use Ineersa\Tui\Command\CommandResult;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\SlashCommandHandler;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\Footer\ContextUsageFormatter;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Utility\ThrowableMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Tui\Tui;

/**
 * Handler for the /usage slash command.
 *
 * Probes configured provider quotas and formats current-session totals from
 * {@see TuiSessionState::$usage}.
 *
 * @internal Registered by BuiltInSlashCommandBinder
 */
final class UsageCommandHandler implements SlashCommandHandler
{
    public function __construct(
        private readonly ProviderQuotaProbeService $quotaProbe,
        private readonly TuiSessionState $state,
        private readonly ChatScreen $screen,
        private readonly Tui $tui,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function handle(SlashCommand $command): CommandResult
    {
        $this->showProbingIndicator();

        try {
            try {
                $report = $this->quotaProbe->probe();
            } catch (\Throwable $e) {
                // Unexpected probe failures must not blank session totals — still
                // render what we know from local TUI state.
                return new TranscriptMessage(
                    implode("\n", [
                        '## Provider usage / quota status',
                        '',
                        'Provider probes failed: '.ThrowableMessage::sanitize($e),
                        '',
                        ...$this->formatSessionLines(),
                    ]),
                    'system',
                    'markdown',
                );
            }

            $lines = ['## Provider usage / quota status', ''];
            foreach ($report->sections as $section) {
                $lines[] = '### '.$section->title;
                foreach ($section->lines as $line) {
                    $lines[] = $line;
                }
                $lines[] = '';
            }
            $lines = [...$lines, ...$this->formatSessionLines()];

            return new TranscriptMessage(implode("\n", $lines), 'system', 'markdown');
        } finally {
            $this->clearProbingIndicator();
        }
    }

    private function showProbingIndicator(): void
    {
        // Synchronous provider HTTP can take up to the probe timeout. Paint the
        // working indicator and force a frame before blocking so the user sees
        // progress immediately on the Revolt event loop.
        $this->screen->setWorkingMessage('Checking provider usage...');
        try {
            $this->tui->requestRender();
            $this->tui->processRender();
        } catch (\Throwable $e) {
            $this->logger->debug('UsageCommandHandler: immediate probing render failed (non-fatal)', [
                'component' => 'UsageCommandHandler',
                'event_type' => 'usage_probe_indicator_render_failed',
                'session_id' => $this->state->sessionId,
                'exception_class' => $e::class,
                'error' => DiagnosticMessageSanitizer::sanitize($e->getMessage()),
            ]);
        }
    }

    private function clearProbingIndicator(): void
    {
        // Clear only our exact message so a concurrent agent run's working
        // status is not clobbered when /usage finishes mid-run.
        if ('Checking provider usage...' === $this->screen->workingMessage()) {
            $this->screen->setWorkingMessage('');
        }
    }

    /**
     * @return list<string>
     */
    private function formatSessionLines(): array
    {
        $usage = $this->state->usage;
        $lines = ['### Session totals'];

        $invocation = $this->state->footerInvocation;
        if (null !== $invocation) {
            $lines[] = \sprintf('- **%s:** `%s` (reasoning: %s)', $invocation->completed ? 'Last response' : 'Answering', $invocation->model, $invocation->reasoning);
        }
        $model = trim($this->state->footerModel);
        if ('' !== $model) {
            $reasoning = trim($this->state->footerReasoning);
            $modelLine = '- **Selected model:** `'.$model.'`';
            if ('' !== $reasoning) {
                $modelLine .= ' (reasoning: '.$reasoning.')';
            }
            $lines[] = $modelLine;
        }

        $context = ContextUsageFormatter::format(
            '' !== $model ? $model : null,
            $usage->latestInputTokens,
            $this->state->contextWindow,
        );
        if (null !== $context) {
            $lines[] = '- **Context (latest turn):** '.$context->text
                .\sprintf(' (%s / %s tokens)', number_format($usage->latestInputTokens), number_format($this->state->contextWindow));
        } elseif ($this->state->contextWindow > 0) {
            $lines[] = \sprintf(
                '- **Context window:** %s tokens (latest-turn usage unavailable)',
                number_format($this->state->contextWindow),
            );
        }

        $lines[] = \sprintf(
            '- **Tokens (session cumulative):** %s in / %s out',
            number_format($usage->inputTokens),
            number_format($usage->outputTokens),
        );
        $lines[] = \sprintf('- **Estimated cost:** $%.3f', $usage->totalCost);

        if ($usage->hasCacheTelemetry) {
            $cachePct = $usage->cacheReadHitPercentage();
            $cacheLine = \sprintf(
                '- **Cache:** %s read / %s creation',
                number_format($usage->cacheReadTokens),
                number_format($usage->cacheCreationTokens),
            );
            if (null !== $cachePct) {
                $cacheLine .= \sprintf(' (%.0f%% hit)', $cachePct);
            }
            $lines[] = $cacheLine;
        }

        return $lines;
    }
}

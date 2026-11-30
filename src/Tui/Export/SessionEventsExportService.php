<?php

declare(strict_types=1);

namespace Ineersa\Tui\Export;

use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\CodingAgent\Session\Export\EffectiveModelContextProjector;
use Ineersa\CodingAgent\Session\Export\EffectiveModelContextSnapshot;
use Ineersa\Tui\Export\DTO\SessionExportResultDTO;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Exports canonical session events as JSONL (byte copy) or HTML (effective model context).
 */
final class SessionEventsExportService
{
    public function __construct(
        private readonly EffectiveModelContextProjector $contextProjector,
        private readonly ToolboxInterface $toolbox,
        private readonly Filesystem $filesystem,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function exportEventsFile(
        string $eventsPath,
        string $outputPath,
        string $headerSessionId,
        string $sessionName = '',
        string $sessionCwd = '',
        string $createdAt = '',
    ): SessionExportResultDTO {
        if (!is_file($eventsPath)) {
            return $this->noEvents($headerSessionId, $outputPath);
        }

        try {
            $eventsContent = $this->filesystem->readFile($eventsPath);
        } catch (IOException $exception) {
            return $this->failed($headerSessionId, $outputPath, 'session_export.events_read_failed', \sprintf('Cannot read session events: %s', $eventsPath), $exception);
        }

        if ('' === trim($eventsContent)) {
            return $this->noEvents($headerSessionId, $outputPath);
        }

        if (str_ends_with($outputPath, '.jsonl')) {
            return $this->exportJsonl($headerSessionId, $eventsPath, $outputPath);
        }

        return $this->exportHtml($headerSessionId, $eventsContent, $outputPath, $sessionName, $sessionCwd, $createdAt);
    }

    private static function escapeHtml(string $text): string
    {
        return htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Byte-copies the live events file with native copy(), which refuses a
     * destination that is the source itself (directly or through a symlink).
     * Rewriting the session's own events.jsonl would drop events appended
     * meanwhile and change the inode that JsonlAppendJournal checks.
     */
    private function exportJsonl(string $sessionId, string $eventsPath, string $outputPath): SessionExportResultDTO
    {
        try {
            $this->filesystem->mkdir(\dirname($outputPath));
        } catch (IOException $exception) {
            return $this->writeFailed($sessionId, $outputPath, $exception);
        }

        error_clear_last();
        if (!@copy($eventsPath, $outputPath)) {
            $reason = error_get_last()['message'] ?? 'copy() refused the destination; it may be the session events file itself.';

            return $this->writeFailed($sessionId, $outputPath, new IOException($reason, path: $outputPath));
        }

        return new SessionExportResultDTO(SessionExportOutcomeEnum::Exported, $outputPath);
    }

    /**
     * Generate a standalone HTML export of the effective current model context.
     */
    private function exportHtml(
        string $sessionId,
        string $eventsContent,
        string $outputPath,
        string $sessionName,
        string $sessionCwd,
        string $createdAt,
    ): SessionExportResultDTO {
        try {
            $snapshot = $this->contextProjector->project($eventsContent, $sessionId);
        } catch (\RuntimeException $exception) {
            return $this->failed($sessionId, $outputPath, 'session_export.context_projection_failed', $exception->getMessage(), $exception);
        }

        if ([] === $snapshot->messages && null === $snapshot->compaction) {
            return $this->noEvents($sessionId, $outputPath);
        }

        $displayName = '' !== $sessionName ? $sessionName : 'Session '.$sessionId;
        $title = self::escapeHtml($displayName);
        $html = $this->buildHtml($title, $sessionId, $sessionCwd, $createdAt, $snapshot);

        try {
            $this->filesystem->dumpFile($outputPath, $html);
        } catch (IOException $exception) {
            return $this->writeFailed($sessionId, $outputPath, $exception);
        }

        return new SessionExportResultDTO(SessionExportOutcomeEnum::Exported, $outputPath);
    }

    private function noEvents(string $sessionId, string $outputPath): SessionExportResultDTO
    {
        return new SessionExportResultDTO(
            SessionExportOutcomeEnum::NoEvents,
            $outputPath,
            \sprintf('Session %s has no events to export.', $sessionId),
        );
    }

    private function writeFailed(string $sessionId, string $outputPath, IOException $exception): SessionExportResultDTO
    {
        return $this->failed($sessionId, $outputPath, 'session_export.write_failed', \sprintf('Failed to write export to: %s', $outputPath), $exception);
    }

    /**
     * Export failures degrade to a Failed result shown to the user; the cause is logged here.
     */
    private function failed(
        string $sessionId,
        string $outputPath,
        string $eventType,
        string $message,
        \Throwable $exception,
    ): SessionExportResultDTO {
        $this->logger->warning('Session export failed.', [
            'component' => 'session_export',
            'event_type' => $eventType,
            'session_id' => $sessionId,
            'error_class' => $exception::class,
            'error_message' => $exception->getMessage(),
        ]);

        $cause = $exception->getMessage();
        if ('' !== $cause && $cause !== $message) {
            $message .= ': '.$cause;
        }

        return new SessionExportResultDTO(SessionExportOutcomeEnum::Failed, $outputPath, $message);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function strFromArray(array $data, string $key, string $default = ''): string
    {
        $value = $data[$key] ?? null;

        return \is_string($value) ? $value : $default;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function intFromArray(array $data, string $key, int $default = 0): int
    {
        $value = $data[$key] ?? null;

        return \is_int($value) ? $value : $default;
    }

    private function buildHtml(
        string $title,
        string $sessionId,
        string $cwd,
        string $createdAt,
        EffectiveModelContextSnapshot $snapshot,
    ): string {
        $bodyHtml = $this->renderContext($snapshot);

        $escapedTitle = $title;
        $escapedSessionId = self::escapeHtml($sessionId);
        $escapedCwd = self::escapeHtml($cwd);
        $escapedCreatedAt = self::escapeHtml($createdAt);

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{$escapedTitle} — Hatfield Session Export</title>
<style>
{$this->exportCss()}
</style>
</head>
<body>
<header class="session-header">
  <h1>{$escapedTitle}</h1>
  <div class="session-meta">
    <span>Session: {$escapedSessionId}</span>
    {$this->metaIf($escapedCwd, 'CWD', $escapedCwd)}
    {$this->metaIf($escapedCreatedAt, 'Created', $escapedCreatedAt)}
  </div>
  <p class="session-subtitle">Effective model context (current prompt snapshot)</p>
</header>
<main class="transcript">
{$bodyHtml}
</main>
<footer class="export-footer">
  Exported from Hatfield agent-core
</footer>
</body>
</html>
HTML;
    }

    private function metaIf(string $value, string $label, string $escapedValue): string
    {
        if ('' === $value) {
            return '';
        }

        return " | {$label}: {$escapedValue}";
    }

    private function renderContext(EffectiveModelContextSnapshot $snapshot): string
    {
        $html = '';
        $toolDefinitionsHtml = $this->renderActiveToolDefinitions($snapshot->availableTools);
        $toolsPending = '' !== $toolDefinitionsHtml;

        if (null !== $snapshot->compaction) {
            $html .= $this->renderCompactionBanner($snapshot->compaction);
        }

        $html .= $this->renderAvailableToolsSnapshot(
            $snapshot->availableTools,
            $snapshot->availableToolsSchemaTokensEstimate,
        );

        foreach ($snapshot->messages as $message) {
            $html .= $this->renderMessage($message);

            if ($toolsPending && 'system' === $message->role) {
                $html .= $toolDefinitionsHtml;
                $toolsPending = false;
            }
        }

        if ($toolsPending) {
            $html = $toolDefinitionsHtml.$html;
        }

        return $html;
    }

    /**
     * @param array<string, mixed> $compaction
     */
    private function renderCompactionBanner(array $compaction): string
    {
        $summaryText = self::strFromArray($compaction, 'summary_text');
        $trigger = self::strFromArray($compaction, 'trigger', 'unknown');
        $messagesCompacted = self::intFromArray($compaction, 'messages_compacted');
        $messagesRetained = self::intFromArray($compaction, 'messages_retained');
        $tokensBefore = self::intFromArray($compaction, 'estimated_tokens_before');
        $tokensAfter = self::intFromArray($compaction, 'estimated_tokens_after');
        $seq = self::intFromArray($compaction, 'seq');
        $hookMetadata = \is_array($compaction['hook_metadata'] ?? null) ? $compaction['hook_metadata'] : null;

        $metaParts = [];
        if ('' !== $trigger) {
            $metaParts[] = 'trigger: '.$trigger;
        }
        if ($seq > 0) {
            $metaParts[] = 'seq '.$seq;
        }
        if ($messagesCompacted > 0) {
            $metaParts[] = number_format($messagesCompacted).' messages compacted';
        }
        if ($messagesRetained > 0) {
            $metaParts[] = number_format($messagesRetained).' retained';
        }
        if ($tokensBefore > 0 || $tokensAfter > 0) {
            $metaParts[] = number_format($tokensBefore).' → '.number_format($tokensAfter).' tokens';
        }

        $html = '  <section class="compaction-banner">'."\n";
        $html .= '    <div class="compaction-label">Compaction checkpoint</div>'."\n";
        if ([] !== $metaParts) {
            $html .= '    <div class="compaction-meta">'.self::escapeHtml(implode(' · ', $metaParts))."</div>\n";
        }

        if (null !== $hookMetadata && [] !== $hookMetadata) {
            $source = self::strFromArray($hookMetadata, 'om_source');
            $projection = self::strFromArray($hookMetadata, 'om_projection');
            $html .= '    <div class="compaction-om">'."\n";
            $html .= '      <div class="compaction-om-label">Observational memory</div>'."\n";
            if ('' !== $source || '' !== $projection) {
                $bits = array_filter([$source, $projection], static fn (string $value): bool => '' !== $value);
                $html .= '      <div class="compaction-om-meta">'.self::escapeHtml(implode(' · ', $bits))."</div>\n";
            }
            $html .= '      <pre class="pretty-json">'.self::escapeHtml(self::encodePrettyJson($hookMetadata))."</pre>\n";
            $html .= "    </div>\n";
        }

        if ('' === $summaryText) {
            $html .= '    <div class="compaction-missing">Compaction checkpoint present, but summary_text is missing.</div>'."\n";
        } else {
            $html .= '    <div class="compaction-summary-note">Summary content is rendered once in the effective model context below.</div>'."\n";
        }

        $html .= "  </section>\n";

        return $html;
    }

    /**
     * @param list<string>|null $tools
     */
    private function renderAvailableToolsSnapshot(?array $tools, ?int $estimate): string
    {
        if (null === $tools) {
            return '';
        }

        $items = [];
        foreach ($tools as $entry) {
            if ('' === $entry) {
                continue;
            }
            $items[] = self::escapeHtml($entry);
        }

        $estimateLabel = null === $estimate
            ? 'schema token estimate unavailable'
            : \sprintf('~%s schema tokens', number_format($estimate));
        if ([] === $items) {
            $summary = \sprintf('Available tools (0 · %s)', $estimateLabel);

            $html = '  <details class="available-tools available-tools-empty" open>'."\n";
            $html .= '    <summary>'.self::escapeHtml($summary)."</summary>\n";
            $html .= '    <div class="available-tools-empty-note">Latest retained LLM snapshot recorded zero available tools.</div>'."\n";
            $html .= "  </details>\n";

            return $html;
        }

        $summary = \sprintf(
            'Available tools (%d · %s)',
            \count($items),
            $estimateLabel,
        );

        $html = '  <details class="available-tools" open>'."\n";
        $html .= '    <summary>'.self::escapeHtml($summary)."</summary>\n";
        $html .= "    <ul class=\"available-tools-list\">\n";
        foreach ($items as $item) {
            $html .= '      <li>'.$item."</li>\n";
        }
        $html .= "    </ul>\n";
        $html .= "  </details>\n";

        return $html;
    }

    private function renderMessage(AgentMessage $message): string
    {
        $role = $message->role;
        $metadata = $message->metadata;
        $isCompactSummary = true === ($metadata['compact_summary'] ?? false);
        /** @var array<int, array<string, mixed>> $contentBlocks */
        $contentBlocks = [];
        foreach ($message->content as $block) {
            if (\is_array($block)) {
                $contentBlocks[] = $block;
            }
        }
        $response = $message->toolResponse;
        $text = match (true) {
            $response instanceof ToolResult => $response->carriesStructuredContent() ? self::encodePrettyJson($response->structuredContent) : $this->extractTextFromContentBlocks($response->content),
            $response instanceof \JsonSerializable => self::encodePrettyJson($response),
            default => $this->extractTextFromContentBlocks($contentBlocks),
        };
        $cssRole = self::escapeHtml($role);
        if ($isCompactSummary) {
            $cssRole .= ' message-compact-summary';
        }

        $html = '  <div class="message message-'.$cssRole.'">'."\n";
        $html .= '    <div class="message-role">'.self::escapeHtml($isCompactSummary ? 'compaction summary' : $role)."</div>\n";

        if ($isCompactSummary) {
            $html .= '    <div class="compact-summary-badge">OM-backed compaction summary in model context</div>'."\n";
        }

        if ('' !== $text) {
            /** @var positive-int $contentLen */
            $contentLen = mb_strlen($text);
            if ($contentLen > 500 && \in_array($role, ['system', 'developer', 'user-context'], true)) {
                $label = match ($role) {
                    'system' => 'System instructions',
                    'developer' => 'Developer instructions',
                    default => 'Context',
                };
                $html .= '    <details class="instruction-block" open>'."\n";
                $html .= '      <summary>'.self::escapeHtml($label).' ('.number_format($contentLen).' chars)</summary>'."\n";
                $html .= '      <div class="message-content">'.self::escapeHtml($text)."</div>\n";
                $html .= "    </details>\n";
            } elseif ($isCompactSummary) {
                $html .= '    <details class="compaction-in-context" open>'."\n";
                $html .= '      <summary>'.self::escapeHtml(\sprintf('Summary in context (%s chars)', number_format($contentLen)))."</summary>\n";
                $html .= '      <div class="message-content">'.self::escapeHtml($text)."</div>\n";
                $html .= "    </details>\n";
            } else {
                $html .= '    <div class="message-content">'.self::escapeHtml($text)."</div>\n";
            }
        }

        $thinking = '';
        $details = $message->details;
        if (\is_array($details) && \is_string($details['thinking'] ?? null)) {
            $thinking = $details['thinking'];
        }
        if ('' !== $thinking) {
            $html .= '    <details class="thinking-block" open>'."\n";
            $html .= '      <summary>Thinking</summary>'."\n";
            $html .= '      <div class="thinking-content">'.self::escapeHtml($thinking)."</div>\n";
            $html .= "    </details>\n";
        }

        $toolCalls = $metadata['tool_calls'] ?? null;
        if (\is_array($toolCalls) && [] !== $toolCalls) {
            $html .= $this->renderToolCalls($toolCalls);
        }

        if ('tool' === $role) {
            $meta = [];
            $toolName = $message->toolName ?? '';
            $toolCallId = $message->toolCallId ?? '';
            if ('' !== $toolName) {
                $meta[] = 'tool: '.$toolName;
            }
            if ('' !== $toolCallId) {
                $meta[] = 'id: '.$toolCallId;
            }
            if ($response instanceof ToolResult && $response->isError) {
                $meta[] = 'error';
            }
            if ([] !== $meta) {
                $html .= '    <div class="message-meta">'.self::escapeHtml(implode(' · ', $meta))."</div>\n";
            }
        }

        $html .= "  </div>\n";

        return $html;
    }

    /**
     * Renders host tool definitions only for the tools the session's latest retained
     * LLM snapshot recorded. Without that snapshot the host toolbox cannot be
     * attributed to the exported session (child runs and restricted tool sets see a
     * different set), so no definitions are rendered.
     *
     * @param list<string>|null $availableTools
     */
    private function renderActiveToolDefinitions(?array $availableTools): string
    {
        if (null === $availableTools || [] === $availableTools) {
            return '';
        }

        $tools = array_values(array_filter(
            $this->toolbox->getTools(),
            static fn (Tool $tool): bool => \in_array($tool->getName(), $availableTools, true),
        ));
        if ([] === $tools) {
            return '';
        }

        $count = \count($tools);
        $html = '  <details class="tool-definitions" open>'."\n";
        $html .= '    <summary>'.self::escapeHtml(\sprintf('Tool definitions (%d)', $count))."</summary>\n";

        foreach ($tools as $tool) {
            $name = self::escapeHtml($tool->getName());
            $description = self::escapeHtml($tool->getDescription());
            $parameters = $tool->getParameters() ?? new \stdClass();
            $json = self::encodePrettyJson($parameters);

            $html .= '    <div class="tool-definition">'."\n";
            $html .= '      <div class="tool-definition-name">'.$name."</div>\n";
            $html .= '      <div class="tool-definition-description">'.$description."</div>\n";
            $html .= '      <pre class="pretty-json">'.self::escapeHtml($json)."</pre>\n";
            $html .= "    </div>\n";
        }

        $html .= "  </details>\n";

        return $html;
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     */
    private function extractTextFromContentBlocks(array $blocks): string
    {
        $parts = [];
        foreach ($blocks as $block) {
            if ('text' === ($block['type'] ?? null) && isset($block['text'])) {
                $parts[] = (string) $block['text'];
                continue;
            }

            $type = self::strFromArray($block, 'type', 'unknown');
            $parts[] = \sprintf(
                "\n[%s content]\n%s\n",
                $type,
                self::encodePrettyJson($block),
            );
        }

        return implode('', $parts);
    }

    private static function encodePrettyJson(mixed $value): string
    {
        $json = json_encode($value, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        return false === $json ? '{}' : $json;
    }

    /**
     * @param array<int, mixed> $toolCalls
     */
    private function renderToolCalls(array $toolCalls): string
    {
        $html = '';

        foreach ($toolCalls as $tc) {
            if (!\is_array($tc)) {
                continue;
            }

            $tcName = self::escapeHtml(self::strFromArray($tc, 'name', 'unknown'));
            $tcId = self::escapeHtml(self::strFromArray($tc, 'id'));
            $tcArgs = $tc['arguments'] ?? null;

            $html .= '    <div class="tool-call-inline">'."\n";
            $html .= '      <details>'."\n";
            $html .= '        <summary>';
            $html .= '<span class="tool-name">📎 '.$tcName.'</span>';
            if ('' !== $tcId) {
                $html .= ' <span class="tool-call-id">'.$tcId.'</span>';
            }
            $html .= "</summary>\n";

            if (null !== $tcArgs) {
                $html .= '        <div class="tool-args">'.$this->renderPrettyJson($tcArgs)."</div>\n";
            }

            $html .= "      </details>\n";
            $html .= "    </div>\n";
        }

        return $html;
    }

    private function renderPrettyJson(mixed $value): string
    {
        if (\is_string($value)) {
            $decoded = json_decode($value, true);
            if (null !== $decoded) {
                $value = $decoded;
            }
        }

        if (\is_array($value) || \is_object($value)) {
            $json = self::encodePrettyJson($value);
        } else {
            $json = self::encodePrettyJson([$value]);
        }

        return '<pre class="pretty-json">'.self::escapeHtml($json).'</pre>'."\n";
    }

    private function exportCss(): string
    {
        return <<<'CSS'
/* Hatfield Session Export — effective model context */
:root {
    --bg: #1a1a2e;
    --surface: #16213e;
    --surface-alt: #0f3460;
    --text: #e0e0e0;
    --text-muted: #a0a0a0;
    --accent: #e94560;
    --accent-dim: #c23152;
    --border: #2a2a4a;
    --user-bg: #1a3a5c;
    --assistant-bg: #16213e;
    --tool-bg: #1a2a3a;
    --error-bg: #3a1a1a;
    --code-bg: #0d1117;
    --compaction-bg: #2a2140;
    --font: system-ui, -apple-system, sans-serif;
    --mono: 'SF Mono', 'Fira Code', 'Cascadia Code', monospace;
}
* { box-sizing: border-box; margin: 0; padding: 0; }
body {
    background: var(--bg);
    color: var(--text);
    font-family: var(--font);
    line-height: 1.6;
    max-width: 900px;
    margin: 0 auto;
    padding: 2rem 1rem;
}
.session-header {
    border-bottom: 2px solid var(--border);
    padding-bottom: 1rem;
    margin-bottom: 2rem;
}
.session-header h1 {
    color: var(--accent);
    font-size: 1.5rem;
    margin-bottom: 0.5rem;
}
.session-meta, .session-subtitle {
    color: var(--text-muted);
    font-size: 0.85rem;
}
.session-subtitle { margin-top: 0.5rem; }
.message {
    padding: 0.75rem 1rem;
    border: 1px solid var(--border);
    border-radius: 8px;
    margin-bottom: 0.75rem;
}
.message-role {
    font-size: 0.7rem;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--text-muted);
    margin-bottom: 0.35rem;
}
.message-user { background: var(--user-bg); }
.message-assistant { background: var(--assistant-bg); }
.message-tool { background: var(--tool-bg); }
.message-system,
.message-developer,
.message-user-context { background: var(--surface); }
.message-user-context .message-role { color: var(--accent-dim); }
.message-compact-summary { background: var(--compaction-bg); border-color: var(--accent-dim); }
.compact-summary-badge {
    display: inline-block;
    margin-bottom: 0.5rem;
    padding: 0.15rem 0.5rem;
    border-radius: 999px;
    background: var(--surface-alt);
    color: var(--accent);
    font-size: 0.72rem;
    font-weight: 600;
}
.message-content {
    white-space: pre-wrap;
    word-break: break-word;
}
.message-meta {
    font-size: 0.7rem;
    color: var(--text-muted);
    margin-top: 0.5rem;
}
.thinking-block { margin: 0.5rem 0; }
.thinking-block summary,
.instruction-block summary,
.compaction-in-context summary {
    color: var(--text-muted);
    font-size: 0.8rem;
    cursor: pointer;
}
.thinking-content {
    margin-top: 0.35rem;
    padding: 0.5rem 0.75rem;
    background: var(--code-bg);
    border-radius: 4px;
    font-family: var(--mono);
    font-size: 0.82rem;
    white-space: pre-wrap;
    color: var(--text-muted);
}
.compaction-banner {
    margin-bottom: 1rem;
    padding: 0.85rem 1rem;
    border: 1px solid var(--accent-dim);
    border-radius: 8px;
    background: var(--compaction-bg);
}
.compaction-label {
    font-size: 0.75rem;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--accent);
    font-weight: 700;
}
.compaction-meta, .compaction-om-meta, .compaction-missing, .compaction-summary-note {
    margin-top: 0.35rem;
    color: var(--text-muted);
    font-size: 0.82rem;
}
.available-tools-empty-note {
    margin-top: 0.4rem;
    color: var(--text-muted);
    font-size: 0.8rem;
}
.compaction-om { margin-top: 0.75rem; }
.compaction-om-label {
    font-size: 0.75rem;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--accent-dim);
    margin-bottom: 0.25rem;
}
.available-tools, .tool-definitions {
    margin: 0 0 0.75rem;
    padding: 0.5rem 0.75rem;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 6px;
    font-size: 0.85rem;
}
.available-tools summary, .tool-definitions summary {
    cursor: pointer;
    color: var(--text-muted);
    font-weight: 600;
}
.available-tools-list {
    margin: 0.4rem 0 0 1.1rem;
    color: var(--text);
}
.tool-definition {
    margin-top: 0.75rem;
    padding-top: 0.75rem;
    border-top: 1px solid var(--border);
}
.tool-definition:first-of-type {
    margin-top: 0.5rem;
    padding-top: 0;
    border-top: none;
}
.tool-definition-name {
    font-family: var(--mono);
    font-weight: 600;
    color: var(--accent);
}
.tool-definition-description {
    margin: 0.35rem 0 0.5rem;
    color: var(--text);
    white-space: pre-wrap;
}
.tool-call-inline {
    padding: 0.35rem 0;
    margin: 0.25rem 0;
}
.tool-call-inline summary { cursor: pointer; font-size: 0.82rem; }
.tool-name {
    color: var(--accent);
    font-family: var(--mono);
    font-size: 0.82rem;
}
.tool-call-id { color: var(--text-muted); font-size: 0.72rem; }
.tool-args { margin-top: 0.35rem; padding: 0 0.5rem 0.5rem; }
.pretty-json {
    padding: 0.5rem 0.75rem;
    background: var(--code-bg);
    border-radius: 4px;
    font-family: var(--mono);
    font-size: 0.78rem;
    white-space: pre-wrap;
    overflow-x: auto;
    max-height: 400px;
    overflow-y: auto;
    color: var(--text-muted);
    line-height: 1.4;
    margin: 0.35rem 0 0;
}
.instruction-block .message-content {
    max-height: 500px;
    overflow-y: auto;
    margin-top: 0.35rem;
}
.export-footer {
    margin-top: 3rem;
    padding-top: 1rem;
    border-top: 1px solid var(--border);
    color: var(--text-muted);
    font-size: 0.75rem;
    text-align: center;
}
details[open] > summary { margin-bottom: 0.25rem; }
CSS;
    }
}

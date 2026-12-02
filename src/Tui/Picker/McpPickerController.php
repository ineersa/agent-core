<?php

declare(strict_types=1);

namespace Ineersa\Tui\Picker;

use Ineersa\Tui\CompactHeader\McpServerStatusView;
use Ineersa\Tui\CompactHeader\McpStatusSnapshot;
use Ineersa\Tui\CompactHeader\McpStatusSnapshotProvider;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Widget\SelectListKeybindings;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Tui\Event\SelectEvent;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\SelectListWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\Tui\Widget\Util\StringUtils;

final class McpPickerController
{
    private const REFRESH_INTERVAL_SECONDS = 2.5;

    private float $lastBuildAt = 0.0;
    private PickerOverlay $overlay;
    private ?McpStatusSnapshot $snapshot = null;
    private ?string $serverName = null;
    private ?string $feedback = null;
    private ?TextWidget $header = null;

    /** @param \Closure(string, McpStatusSnapshot): string $reconnect */
    public function __construct(
        private readonly Tui $tui,
        private readonly ChatScreen $screen,
        private readonly TuiSessionState $state,
        private readonly McpStatusSnapshotProvider $statusProvider,
        private readonly \Closure $reconnect,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ClockInterface $clock = new Clock(),
    ) {
        $this->overlay = new PickerOverlay();
    }

    public function open(): void
    {
        if (!$this->overlay->isOpen()) {
            $this->lastBuildAt = (float) $this->clock->now()->format('U.u');
            $this->snapshot = $this->buildSnapshot();
            $this->show();
        }
    }

    public function tick(): null
    {
        if (!$this->overlay->isOpen()) {
            return null;
        }

        $now = (float) $this->clock->now()->format('U.u');
        if ($now - $this->lastBuildAt < self::REFRESH_INTERVAL_SECONDS) {
            return null;
        }

        $this->lastBuildAt = $now;
        $snapshot = $this->buildSnapshot();
        // Partial catalog writes can share a generation; compare the actual views too.
        $prior = $this->snapshot;
        if (serialize($snapshot) !== serialize($prior)) {
            $selected = $this->overlay->listWidget()?->getSelectedItem()['value'] ?? null;
            $current = array_column($snapshot->servers, null, 'name');
            $previous = array_column($prior->servers ?? [], null, 'name');
            if (null === $prior || $snapshot->generation !== $prior->generation
                || serialize($current[$this->serverName] ?? null) !== serialize($previous[$this->serverName] ?? null)
                || $snapshot->catalogError !== $prior->catalogError
                || $snapshot->configError !== $prior->configError) {
                $this->feedback = null;
            }
            $this->snapshot = $snapshot;
            $this->show($selected);
        }

        return null;
    }

    private function buildSnapshot(): McpStatusSnapshot
    {
        try {
            return $this->statusProvider->build($this->state->sessionId);
        } catch (\Throwable $e) {
            $error = '' !== $e->getMessage() ? $e->getMessage() : $e::class;
            $this->logger->warning('MCP manager snapshot failed', [
                'component' => 'mcp', 'event_type' => 'catalog.manager_snapshot_failed',
                'run_id' => $this->state->sessionId, 'session_id' => $this->state->sessionId,
                'error_message' => $error,
            ]);

            return new McpStatusSnapshot([], catalogError: $error);
        }
    }

    private function show(?string $selected = null): void
    {
        $server = null;
        $items = [];
        foreach ($this->snapshot->servers ?? [] as $view) {
            if ($view->name === $this->serverName) {
                $server = $view;
            }
            $items[] = ['value' => $view->name, 'label' => $this->display($view->name).' — '.$this->status($view)];
        }

        if (null === $server) {
            $this->feedback = null;
        }
        $this->serverName = $server?->name;
        $heading = 'MCP servers — Enter for details, Esc to close';
        if (null !== $this->snapshot?->configError) {
            $heading = 'Failed to load MCP config: '.$this->display($this->snapshot->configError).' (Esc to close)';
        } elseif (null !== $this->snapshot?->catalogError) {
            $heading = 'Failed to load MCP catalog: '.$this->display($this->snapshot->catalogError).' (Esc to close)';
            $items = [];
        } elseif ([] === $items) {
            $heading = 'No MCP servers configured (see docs/mcp.md). Esc to close';
        } elseif (null !== $server) {
            $heading = $this->detailHeading($server);
            $items = [['value' => 'reconnect', 'label' => 'Reconnect']];
            foreach ($server->toolNames as $toolName) {
                $items[] = ['value' => 'tool:'.$toolName, 'label' => 'Tool: '.$this->display($toolName)];
            }
        }

        if (null === $server && null === $this->snapshot?->configError && $this->snapshot?->invalidated && [] !== $items) {
            $heading .= "\nMCP catalog invalidated (failed discovery) — try /mcp reconnect.";
        }

        $list = $this->overlay->listWidget();
        $mount = null === $list;
        $list ??= new SelectListWidget(items: [], maxVisible: SelectListKeybindings::MAX_VISIBLE, keybindings: SelectListKeybindings::standard());
        $this->header ??= new TextWidget();
        $this->header->setText($heading);
        $list->setItems($items);
        foreach ($items as $index => $item) {
            if ($item['value'] === $selected) {
                $list->setSelectedIndex($index);
                break;
            }
        }

        if ($mount) {
            $list->onSelect(function (SelectEvent $event): void {
                $value = $event->getItem()['value'];
                if (null === $this->serverName) {
                    $this->serverName = $value;
                    $this->show();
                } elseif ('reconnect' === $value) {
                    $this->feedback = ($this->reconnect)($this->serverName, $this->snapshot ?? new McpStatusSnapshot([]));
                    $this->show($value);
                }
            });
            $list->onCancel(function (): void {
                if (null !== $this->serverName) {
                    $name = $this->serverName;
                    $this->serverName = null;
                    $this->feedback = null;
                    $this->show($name);
                } else {
                    $this->overlay->close();
                }
            });
            $this->overlay->mount($this->tui, $this->screen, $list, $this->header);
        } else {
            $this->tui->requestRender();
        }
    }

    private function detailHeading(McpServerStatusView $server): string
    {
        $heading = $this->display($server->name).' — '.$this->display($server->transport).' — '.$this->status($server).' (Esc to go back)';
        if (null !== $server->errorMessage) {
            $heading .= "\nError: ".$this->display($server->errorMessage);
        }
        if (null !== $this->feedback) {
            $heading .= "\n".$this->display($this->feedback);
        }

        return $heading;
    }

    private function display(string $value): string
    {
        return StringUtils::stripControlBytes(StringUtils::sanitizeUtf8(str_replace(["\n", "\t"], ' ', $value)));
    }

    private function status(McpServerStatusView $server): string
    {
        return match ($server->status) {
            'connected' => 'Connected ('.\count($server->toolNames).' tools)',
            'failed' => 'Failed',
            default => 'Not initialized',
        };
    }
}

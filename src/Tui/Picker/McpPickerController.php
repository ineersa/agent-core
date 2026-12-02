<?php

declare(strict_types=1);

namespace Ineersa\Tui\Picker;

use Ineersa\Tui\CompactHeader\McpServerStatusView;
use Ineersa\Tui\CompactHeader\McpStatusSnapshot;
use Ineersa\Tui\CompactHeader\McpStatusSnapshotProvider;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Widget\SelectListKeybindings;
use Symfony\Component\Tui\Event\SelectEvent;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\SelectListWidget;
use Symfony\Component\Tui\Widget\TextWidget;

final class McpPickerController
{
    private PickerOverlay $overlay;
    private ?McpStatusSnapshot $snapshot = null;
    private ?string $serverName = null;
    private ?string $feedback = null;
    private ?TextWidget $header = null;

    /** @param \Closure(string): string $reconnect */
    public function __construct(
        private readonly Tui $tui,
        private readonly ChatScreen $screen,
        private readonly TuiSessionState $state,
        private readonly McpStatusSnapshotProvider $statusProvider,
        private readonly \Closure $reconnect,
    ) {
        $this->overlay = new PickerOverlay();
    }

    public function open(): void
    {
        if (!$this->overlay->isOpen()) {
            $this->snapshot = $this->statusProvider->build($this->state->sessionId);
            $this->show();
        }
    }

    public function tick(): null
    {
        if ($this->overlay->isOpen()) {
            $snapshot = $this->statusProvider->build($this->state->sessionId);
            // Partial writes can share a generation, so compare their visible contents too.
            if (serialize($snapshot) !== serialize($this->snapshot)) {
                $selected = $this->overlay->listWidget()?->getSelectedItem()['value'] ?? null;
                if ($snapshot->generation !== $this->snapshot?->generation) {
                    $this->feedback = null;
                }
                $this->snapshot = $snapshot;
                $this->show($selected);
            }
        }

        return null;
    }

    private function show(?string $selected = null): void
    {
        $this->overlay->close(false);
        $server = null;
        $items = [];
        foreach ($this->snapshot->servers ?? [] as $view) {
            if ($view->name === $this->serverName) {
                $server = $view;
            }
            $items[] = ['value' => $view->name, 'label' => $view->name.' — '.$this->status($view)];
        }

        $this->serverName = $server?->name;
        $heading = 'MCP servers — Enter for details, Esc to close';
        if (null !== $this->snapshot?->configError) {
            $heading = 'Failed to load MCP config: '.$this->snapshot->configError.' (Esc to close)';
        } elseif ([] === $items) {
            $heading = 'No MCP servers configured (see docs/mcp.md). Esc to close';
        } elseif (null !== $server) {
            $heading = $this->detailHeading($server);
            $items = [['value' => 'reconnect', 'label' => 'Reconnect']];
            foreach ($server->toolNames as $toolName) {
                $items[] = ['value' => '', 'label' => 'Tool: '.$toolName];
            }
        }

        $this->header = new TextWidget($heading);
        $list = new SelectListWidget(items: $items, maxVisible: SelectListKeybindings::MAX_VISIBLE, keybindings: SelectListKeybindings::standard());
        foreach ($items as $index => $item) {
            if ($item['value'] === $selected) {
                $list->setSelectedIndex($index);
                break;
            }
        }

        $list->onSelect(function (SelectEvent $event) use ($server): void {
            $value = $event->getItem()['value'];
            if (null === $server) {
                $this->serverName = $value;
                $this->show();
            } elseif ('reconnect' === $value) {
                $this->feedback = ($this->reconnect)($server->name);
                $this->header?->setText($this->detailHeading($server));
                $this->tui->requestRender();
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
    }

    private function detailHeading(McpServerStatusView $server): string
    {
        $heading = $server->name.' — '.$server->transport.' — '.$this->status($server).' (Esc to go back)';
        if (null !== $server->errorMessage) {
            $heading .= "\nError: ".$server->errorMessage;
        }
        if (null !== $this->feedback) {
            $heading .= "\n".$this->feedback;
        }

        return $heading;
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

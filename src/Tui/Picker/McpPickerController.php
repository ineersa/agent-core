<?php

declare(strict_types=1);

namespace Ineersa\Tui\Picker;

use Ineersa\CodingAgent\Mcp\Auth\McpOAuthDiagnostic;
use Ineersa\Tui\Command\McpReconnectAction;
use Ineersa\Tui\CompactHeader\McpServerStatusView;
use Ineersa\Tui\CompactHeader\McpStatusSnapshot;
use Ineersa\Tui\CompactHeader\McpStatusSnapshotProvider;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Utility\ThrowableMessage;
use Ineersa\Tui\Widget\SelectListKeybindings;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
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
    private ?string $pendingServer = null;
    private bool $sensitiveFrameRequested = false;
    private bool $clearing = false;

    public function __construct(
        private readonly Tui $tui,
        private readonly ChatScreen $screen,
        private readonly TuiSessionState $state,
        private readonly McpStatusSnapshotProvider $statusProvider,
        private readonly McpReconnectAction $reconnect,
        private readonly McpCredentialActions $credentials,
        private readonly McpAuthProcess $authProcess,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        $this->overlay = new PickerOverlay();
    }

    public function open(): void
    {
        if (!$this->overlay->isOpen()) {
            $this->lastBuildAt = (float) Clock::get()->now()->format('U.u');
            $this->snapshot = $this->buildSnapshot();
            $this->show();
        }
    }

    public function authenticate(string $name): ?string
    {
        if ($this->state->activity->isActive()) {
            return 'Cannot authenticate MCP while a run is active — wait for it to finish or cancel it first.';
        }
        if (null !== $this->pendingServer) {
            return 'MCP authentication is already pending.';
        }
        $snapshot = $this->buildSnapshot();
        $server = array_column($snapshot->servers, null, 'name')[$name] ?? null;
        try {
            $definition = $this->credentials->eligible($name);
            if (null === $definition || ('needs_auth' !== $server?->status && !$this->credentials->exists($definition))) {
                return 'Authentication is not available for MCP server '.$this->label($name).'.';
            }
            $this->authProcess->start($name, secret: $definition->oauth?->clientSecret);
        } catch (\Throwable $error) {
            return $this->reportFailure($error);
        }
        $this->clearing = false;
        $this->pendingServer = $this->serverName = $name;
        $this->feedback = null;
        $this->snapshot = $snapshot;
        $this->show();

        return null;
    }

    public function clearCredentials(string $name): ?string
    {
        if ($this->state->activity->isActive()) {
            return 'Cannot clear MCP credentials while a run is active — wait for it to finish or cancel it first.';
        }
        if (null !== $this->pendingServer) {
            return 'An MCP credential operation is already pending.';
        }
        try {
            $definition = $this->credentials->eligible($name);
            if (null === $definition || !$this->credentials->exists($definition)) {
                return 'No OAuth credential file is available to clear for MCP server '.$this->label($name).'.';
            }
            $this->authProcess->start($name, clear: true, secret: $definition->oauth?->clientSecret);
        } catch (\Throwable $error) {
            return $this->reportFailure($error);
        }

        $this->clearing = true;
        $this->pendingServer = $this->serverName = $name;
        $this->feedback = null;
        $this->snapshot = $this->buildSnapshot();
        $this->show();

        return null;
    }

    public function hideAuthorizationUrl(): bool
    {
        if (!$this->sensitiveFrameRequested) {
            return false;
        }
        $this->sensitiveFrameRequested = false;
        $this->overlay->close();
        $this->header = null;
        $this->tui->requestRender();

        return true;
    }

    public function close(): void
    {
        $this->cancelAuthentication();
        $this->overlay->close();
        $this->header = null;
    }

    public function tick(): null
    {
        if (null !== $this->pendingServer) {
            $this->pollOperation();

            return null;
        }
        try {
            $this->authProcess->advanceCancellation();
        } catch (\Throwable $error) {
            $this->screen->setTransientStatus('mcp', $this->reportFailure($error));
        }
        if (!$this->overlay->isOpen()) {
            return null;
        }

        $now = (float) Clock::get()->now()->format('U.u');
        if ($now - $this->lastBuildAt < self::REFRESH_INTERVAL_SECONDS) {
            return null;
        }

        $this->lastBuildAt = $now;
        $snapshot = $this->buildSnapshot();
        // Partial catalog writes can share a generation; compare the actual views too.
        $prior = $this->snapshot;
        if (serialize($snapshot) !== serialize($prior) || null !== $this->serverName) {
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
            $items[] = ['value' => $view->name, 'label' => $this->label($view->name).' — '.$this->status($view)];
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
            try {
                $definition = $this->credentials->eligible($server->name);
                if (null !== $definition) {
                    $exists = $this->credentials->exists($definition);
                    if ($exists || 'needs_auth' === $server->status) {
                        $items[] = ['value' => 'authenticate', 'label' => $exists ? 'Re-authenticate' : 'Authenticate'];
                    }
                    if ($exists) {
                        $items[] = ['value' => 'clear', 'label' => 'Clear credentials'];
                    }
                }
            } catch (\Throwable $error) {
                $heading .= "\n".$this->reportFailure($error);
            }
            foreach ($server->toolNames as $toolName) {
                $items[] = ['value' => 'tool:'.$toolName, 'label' => 'Tool: '.$this->display($toolName)];
            }
        }

        if (null === $server && null === $this->snapshot?->configError && $this->snapshot?->invalidated && [] !== $items) {
            $heading .= "\nMCP catalog invalidated (failed discovery) — try /mcp reconnect.";
        }

        if (null !== $this->pendingServer) {
            $heading = ($this->clearing ? 'Clearing credentials for MCP server ' : 'Authenticating MCP server ').$this->label($this->pendingServer).' (Esc to cancel)';
            if (null !== $this->authProcess->url) {
                $this->sensitiveFrameRequested = true;
                $heading .= "\nIf the browser did not open, visit: ".$this->display($this->authProcess->url);
            }
            $items = [['value' => 'cancel', 'label' => $this->clearing ? 'Cancel clearing credentials' : 'Cancel authentication']];
        }

        $list = $this->overlay->listWidget();
        $mount = null === $list;
        $list ??= new SelectListWidget(items: [], maxVisible: SelectListKeybindings::MAX_VISIBLE, keybindings: SelectListKeybindings::standard());
        $this->header ??= new TextWidget();
        $this->header->setText($heading);
        $items = PickerListLabelFormatter::formatItems($items, $this->tui->getTerminal()->getColumns());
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
                if (null !== $this->pendingServer) {
                    $this->cancelFromOverlay();
                } elseif (null === $this->serverName) {
                    $this->serverName = $value;
                    $this->show();
                } elseif ('reconnect' === $value) {
                    $this->feedback = ($this->reconnect)($this->serverName, $this->snapshot)->text;
                    $this->show($value);
                } elseif ('authenticate' === $value) {
                    $refusal = $this->authenticate($this->serverName);
                    if (null !== $refusal) {
                        $this->feedback = $refusal;
                        $this->show($value);
                    }
                } elseif ('clear' === $value) {
                    $this->feedback = $this->clearCredentials($this->serverName);
                    $this->show();
                }
            });
            $list->onCancel(function (): void {
                if (null !== $this->pendingServer) {
                    $this->cancelFromOverlay();
                } elseif (null !== $this->serverName) {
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
        $heading = $this->label($server->name).' — '.$this->display($server->transport).' — '.$this->status($server).' (Esc to go back)';
        if (null !== $server->errorMessage) {
            $heading .= "\nError: ".$this->display($server->errorMessage);
        }
        if (null !== $this->feedback) {
            $heading .= "\n".$this->display($this->feedback);
        }

        return $heading;
    }

    /** @phpstan-impure Reads the child process state, which can change between calls. */
    private function pollOperation(bool $completedOnly = false): bool
    {
        $priorUrl = $this->authProcess->url;
        try {
            $result = $completedOnly ? $this->authProcess->pollCompleted() : $this->authProcess->poll();
        } catch (\Throwable $error) {
            try {
                $this->authProcess->requestCancellation();
            } catch (\Throwable $signalError) {
                $this->reportFailure($signalError);
            }
            $result = ['success' => false, 'message' => $this->reportFailure($error)];
        }
        if (null !== $result) {
            if ($result['missingResult'] ?? false) {
                $this->logger->warning('MCP credential child exited without a result', [
                    'component' => 'mcp', 'event_type' => 'oauth.child_missing_result',
                    'run_id' => $this->state->sessionId, 'session_id' => $this->state->sessionId,
                    'error_message' => $result['message'],
                ]);
            }
            $name = $this->pendingServer;
            $this->pendingServer = null;
            $this->feedback = $result['message'];
            if ($result['success'] && null !== $name) {
                $this->feedback .= ' '.($this->reconnect)($name)->text;
            }
            $this->snapshot = $this->buildSnapshot();
            if (!\in_array($this->serverName, array_column($this->snapshot->servers, 'name'), true) || null !== $this->snapshot->catalogError) {
                $this->screen->setTransientStatus('mcp', $this->display(McpOAuthDiagnostic::sanitize($this->feedback)));
            }
            $this->show();
        } elseif ($priorUrl !== $this->authProcess->url) {
            $this->show();
        }

        return null !== $result;
    }

    private function cancelFromOverlay(): void
    {
        if ($this->pollOperation(completedOnly: true)) {
            return;
        }
        $name = $this->pendingServer;
        try {
            $this->authProcess->requestCancellation();
        } catch (\Throwable $error) {
            $failure = $this->reportFailure($error);
            if ($this->pollOperation(completedOnly: true)) {
                return;
            }
            $this->pendingServer = null;
            $this->feedback = $failure;
            $this->show();

            return;
        }
        $this->pendingServer = null;
        $this->feedback = ($this->clearing ? 'MCP credential clearing cancelled for ' : 'MCP authentication cancelled for ').$this->label($name ?? '').'.';
        $this->show();
    }

    private function cancelAuthentication(): void
    {
        $this->pendingServer = null;
        try {
            $this->authProcess->cancel();
        } catch (\Throwable $error) {
            $this->screen->setTransientStatus('mcp', $this->reportFailure($error));
        }
    }

    private function reportFailure(\Throwable $error): string
    {
        $message = McpOAuthDiagnostic::terminalText(McpOAuthDiagnostic::sanitize(ThrowableMessage::sanitize($error)));
        $this->logger->warning('MCP credential operation failed', [
            'component' => 'mcp', 'event_type' => 'oauth.tui_operation_failed',
            'run_id' => $this->state->sessionId, 'session_id' => $this->state->sessionId,
            'error_message' => $message,
        ]);

        return $message;
    }

    private function label(string $name): string
    {
        return '"'.addcslashes($this->display($name), '\\"').'"';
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
            'needs_auth' => 'Needs authentication',
            default => 'Not initialized',
        };
    }
}

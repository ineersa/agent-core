<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\CodingAgent\Infrastructure\ProviderQuota\ProviderQuotaProbeService;
use Ineersa\Tui\Command\BuiltInSlashCommands;
use Ineersa\Tui\Export\SessionEventsExportService;
use Ineersa\Tui\Runtime\TuiRuntimeContext;
use Ineersa\Tui\Runtime\TuiSessionLifecycleEventTypeEnum;
use Ineersa\Tui\Utility\Clipboard;
use Psr\Log\LoggerInterface;

/**
 * Binds the built-in slash commands that need session state.
 *
 * Command metadata is static data in {@see BuiltInSlashCommands}; each session binds fresh handlers wired to
 * that session's state, pickers and client. The MCP picker also polls on the TUI tick and closes when the
 * session ends.
 */
final readonly class BuiltInSlashCommandBinder implements TuiListenerRegistrar
{
    public function __construct(
        private Clipboard $clipboard,
        private SessionEventsExportService $exportService,
        private ExtensionSessionEventPublisher $extensionEvents,
        private SettingsShowCommandHandler $settingsShow,
        private ProviderQuotaProbeService $quotaProbe,
        private LoggerInterface $logger,
    ) {
    }

    public function register(TuiRuntimeContext $context): void
    {
        $services = $context->sessionServices;
        $registry = $services->commandRegistry;
        $state = $context->state;

        $registry->bind('bg', new BackgroundProcessCommandHandler($context, $this->logger));
        $registry->bind('compact', new CompactCommandHandler($context->client, $state));
        $registry->bind('copy', new CopyCommandHandler($state, $this->clipboard));
        $registry->bind('export', new ExportCommandHandler($state, $context->sessionStore, $this->exportService));
        $registry->bind('history', new HistoryCommandHandler($services->historyPicker));
        $registry->bind('hotkeys', new HotkeysCommandHandler($context->screen->promptEditor()));
        $registry->bind('repair', new RepairCommandHandler($context->client, $state, $this->logger));
        $registry->bind('settings-show', $this->settingsShow);
        $registry->bind('usage', new UsageCommandHandler($this->quotaProbe, $state, $context->screen, $context->tui, $this->logger));

        $registry->bind('new', new NewSessionCommandHandler($context->switch));
        $registry->bind('temporary', new TemporarySessionCommandHandler($context->switch));
        $registry->bind('resume', new ResumeSessionCommandHandler($context->switch, $context->sessionStore, $services->sessionPicker));
        $registry->bind('rename', new RenameSessionCommandHandler($context->sessionStore, $services->sessionPicker, $this->extensionEvents));
        $registry->bind('reload', new ReloadCommandHandler($context->switch, $state, $context->screen, $services->questionCoordinator));

        $registry->bind('agents-live', new AgentsLiveCommandHandler($services->subagentLivePicker));
        $registry->bind('agents-main', new AgentsMainCommandHandler(
            $state,
            $context->screen,
            $services->questionCoordinator,
            $services->questionController,
            $services->childPoller,
            $context->client,
        ));

        $registry->bind('mcp', new McpCommandHandler($services->mcpPicker, $services->mcpReconnect));
        $context->ticks->add($services->mcpPicker->tick(...));
        $context->lifecycle->subscribe(static function (TuiSessionLifecycleEventTypeEnum $event) use ($services): void {
            if (TuiSessionLifecycleEventTypeEnum::SessionEnded === $event) {
                $services->mcpPicker->close();
            }
        });
    }
}

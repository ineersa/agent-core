<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\Tui\Command\BuiltInSlashCommands;
use Ineersa\Tui\Runtime\TuiRuntimeContext;
use Ineersa\Tui\Runtime\TuiSessionLifecycleEventTypeEnum;

/**
 * Registers the /mcp slash command.
 *
 * Command metadata is static data in {@see BuiltInSlashCommands}; each
 * session binds a fresh handler.
 *
 * @internal Autowired via {@see TuiListenerRegistrar} and the `app.tui_listener` tag
 */
final class McpCommandRegistrar implements TuiListenerRegistrar
{
    public function register(TuiRuntimeContext $context): void
    {
        $services = $context->sessionServices;
        $services->commandRegistry->bind('mcp', new McpCommandHandler($services->mcpPicker, $services->mcpReconnect));
        $context->ticks->add($services->mcpPicker->tick(...));
        $context->lifecycle->subscribe(static function (TuiSessionLifecycleEventTypeEnum $event) use ($services): void {
            if (TuiSessionLifecycleEventTypeEnum::SessionEnded === $event) {
                $services->mcpPicker->close();
            }
        });
    }
}

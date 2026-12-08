<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension;

use Ineersa\CodingAgent\Runtime\Controller\ConsumerSupervisor;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Loads Hatfield extensions on every console command invocation.
 *
 * Extensions must be loaded in every process — not just the main `agent`
 * command — because Messenger worker processes (messenger:consume) handle
 * tool execution in separate PHP processes with their own container.
 * Without loading here, the tool worker's ExtensionHookRegistry would be
 * empty and extension hooks (e.g. SafeGuard) would never fire.
 *
 * After extensions register tools, worker commands reapply the controller's
 * tool filters from HATFIELD_TOOLS* so the provider-visible ToolRegistry in
 * LLM and tool workers matches the parent CLI allowlist/denylist. Other
 * commands ignore those variables: a session exports them into every bash
 * command it runs, and they must not reach unrelated commands or a nested
 * agent, which applies its own --tools / --tools-excluded.
 */
final class ExtensionLoaderSubscriber implements EventSubscriberInterface
{
    private bool $loaded = false;

    public function __construct(
        private readonly ExtensionManager $extensionManager,
        private readonly ToolFilterRuntimeConfig $toolFilterConfig,
        private readonly ToolRegistryInterface $toolRegistry,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::COMMAND => 'onConsoleCommand',
        ];
    }

    public function onConsoleCommand(ConsoleCommandEvent $event): void
    {
        if ($this->loaded) {
            return;
        }
        $this->loaded = true;

        $diagnostics = $this->extensionManager->loadExtensions();

        // ConsumerSupervisor passes the controller environment on consumer
        // launch/recycle; workers get no filter options. The controller itself
        // receives the same filters via --tools / --tools-excluded argv. An
        // unknown name here is a configuration error from the worker's own
        // controller and still throws.
        if (\in_array($event->getCommand()?->getName(), ConsumerSupervisor::WORKER_COMMANDS, true)) {
            $this->toolFilterConfig->hydrateFromEnvironment();
        }
        // Every command applies the filters: without inherited ones they still
        // hide the tools settings disable (code_mode), for example in setup's
        // tool list, which never runs AgentStartup.
        $this->toolFilterConfig->applyToRegistry($this->toolRegistry);

        if ([] !== $diagnostics) {
            $this->logger->warning('Extension startup diagnostics', [
                'count' => \count($diagnostics),
                'diagnostics' => $diagnostics,
            ]);
        }
    }
}

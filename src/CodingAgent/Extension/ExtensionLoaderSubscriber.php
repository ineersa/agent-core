<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension;

use Ineersa\CodingAgent\Runtime\Controller\ConsumerSupervisor;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Loads Hatfield extensions on every console command invocation except session:list.
 *
 * Extensions must be loaded in every process — not just the main `agent`
 * command — because Messenger worker processes (messenger:consume) handle
 * tool execution in separate PHP processes with their own container.
 * Without loading here, the tool worker's ExtensionHookRegistry would be
 * empty and extension hooks (e.g. SafeGuard) would never fire.
 *
 * session:list only reads the session catalog and integrations call it in the
 * background, so a slow or broken extension must not affect it.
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
        private readonly ToolRegistry $toolRegistry,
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
        $command = $event->getCommand()?->getName();
        if ($this->loaded || 'session:list' === $command) {
            return;
        }
        $this->loaded = true;

        $diagnostics = $this->extensionManager->loadExtensions();

        // ConsumerSupervisor passes the controller environment on consumer
        // launch/recycle; workers get no filter options. The controller itself
        // receives the same filters via --tools / --tools-excluded argv, and its
        // surface, like the workers', only through the environment. An unknown
        // name here is a configuration error from the worker's own controller
        // and still throws. Any other command keeps the settings' surface, even
        // when it inherited a session's environment.
        if (\in_array($command, ConsumerSupervisor::WORKER_COMMANDS, true)
            || ('agent' === $command && $event->getInput()->hasParameterOption('--controller'))) {
            $this->toolFilterConfig->hydrateFromEnvironment();
            $this->toolFilterConfig->applyToRegistry($this->toolRegistry);
        }

        if ([] !== $diagnostics) {
            $this->logger->warning('Extension startup diagnostics', [
                'count' => \count($diagnostics),
                'diagnostics' => $diagnostics,
            ]);
        }
    }
}

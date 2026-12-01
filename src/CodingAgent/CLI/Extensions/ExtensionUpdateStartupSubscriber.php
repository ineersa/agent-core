<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\CLI\Extensions;

use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Extension\Exception\ExtensionUpdateCheckException;
use Ineersa\CodingAgent\Extension\ExtensionUpdateService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/** Update installed extensions before ExtensionLoaderSubscriber declares any extension code. */
final class ExtensionUpdateStartupSubscriber implements EventSubscriberInterface
{
    // /reload rebuilds the kernel in the same PHP process. Its old extension
    // classes cannot be undeclared, so check only on the initial owning startup.
    // Do not use environment state: that would leak this decision into workers.
    private static bool $checked = false;

    public function __construct(private readonly ExtensionUpdateService $updates, private readonly AppConfig $config, private readonly LoggerInterface $logger)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [ConsoleEvents::COMMAND => ['onConsoleCommand', 256]];
    }

    public function onConsoleCommand(ConsoleCommandEvent $event): void
    {
        $input = $event->getInput();
        $sessionId = getenv('HATFIELD_SESSION_ID');
        $ownedWorker = false !== $sessionId && '' !== $sessionId;
        if (self::$checked || 'agent' !== $event->getCommand()?->getName() || !$input->isInteractive()
            || true === $input->getOption('headless') || true === $input->getOption('controller')
            || $ownedWorker
        ) {
            return;
        }
        self::$checked = true;
        if (!$this->config->extensions->autoUpdate) {
            return;
        }

        $io = new SymfonyStyle($input, $event->getOutput());
        $io->text('Checking installed extension updates before session startup…');
        try {
            $plans = $this->updates->prepare($this->config->cwd);
            $this->updates->cleanup();
            if ([] !== $plans) {
                $this->updates->apply($plans);
                foreach ($plans as $plan) {
                    $io->section(ucfirst($plan->scope).' extensions updated: '.$plan->root);
                    $io->table(['Package (including dependencies)', 'Previous', 'Installed'], array_map(
                        static fn (array $change): array => [$change['package'], $change['current'], $change['target']],
                        $plan->changes,
                    ));
                    if ([] !== $plan->requirementChanges) {
                        $io->table(['Direct extension requirement', 'Previous', 'Installed'], array_map(
                            static fn (array $change): array => [$change['package'], $change['current'], $change['target']],
                            $plan->requirementChanges,
                        ));
                    }
                }
                $io->success('Extension updates completed.');
            }
        } catch (ExtensionUpdateCheckException $e) {
            $io->warning(OutputFormatter::escape($e->getMessage())."\nContinuing with installed extensions.");
            $this->logger->warning('Extension update check failed; continuing with installed extensions', [
                'component' => 'extension_update',
                'event_type' => 'extension_update_check_failed',
                'exception' => $e,
            ]);
        }
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\EventListener;

use Ineersa\CodingAgent\Config\Ai\AiCatalog;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Logs why the user AI catalog was ignored.
 *
 * The catalog is read while AppConfig is being built. The log handler takes its
 * path and level from AppConfig, so the logger has no handler at that point and
 * drops every record. By the time a command starts, both exist.
 */
final readonly class AiCatalogWarningSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private AiCatalog $aiCatalog,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [ConsoleEvents::COMMAND => 'onConsoleCommand'];
    }

    public function onConsoleCommand(): void
    {
        $error = $this->aiCatalog->userCatalogError();
        if (null === $error) {
            return;
        }

        $this->logger->warning('Using the bundled AI catalog: '.$error, [
            'component' => 'ai_catalog',
            'event_type' => 'ai_catalog.user_copy_invalid',
        ]);
    }
}

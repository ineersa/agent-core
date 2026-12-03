<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\CLI;

use Ineersa\CodingAgent\Build\InstalledArtifactCache;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'cache:installed:cleanup', description: 'Remove unused installed-artifact caches and older version files.')]
final class InstalledCacheCleanupCommand
{
    public function __construct(private readonly InstalledArtifactCache $cache)
    {
    }

    public function __invoke(
        OutputInterface $output,
        #[Option('Also reclaim inactive version files in this install directory')] ?string $installDir = null,
        #[Option('Report the same selected removals without deleting anything')] bool $dryRun = false,
    ): int {
        $events = $this->cache->cleanup($this->cache->cleanupRoot(), null === $installDir ? null : new \SplFileInfo($installDir), $dryRun);
        foreach ($events as $event) {
            $output->writeln($event['action'].' '.$event['path'].' ('.$event['reason'].')', OutputInterface::OUTPUT_RAW);
        }

        return Command::SUCCESS;
    }
}

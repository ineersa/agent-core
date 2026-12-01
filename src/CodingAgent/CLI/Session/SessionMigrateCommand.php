<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\CLI\Session;

use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionHistoryMigrator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'session:migrate', description: 'Migrate stored session history while Hatfield is stopped')]
final readonly class SessionMigrateCommand
{
    public function __construct(private HatfieldSessionStore $store, private SessionHistoryMigrator $migrator)
    {
    }

    public function __invoke(
        OutputInterface $output,
        #[Option('Select the project (default: current working directory)')] ?string $cwd = null,
        #[Option('Inspect without changing session files')] bool $dryRun = false,
        #[Option('Remove only verified migration backups; do not migrate')] bool $cleanupBackups = false,
    ): int {
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $current = getcwd();
        if (false === $current || (null !== $cwd && ('' === $cwd || realpath($cwd) !== realpath($current)))) {
            $errorOutput->writeln('Invalid project working directory.');

            return Command::INVALID;
        }
        $total = 0;
        $peak = 0;
        try {
            $this->migrator->migrate($this->store->resolveSessionsBasePath(), $dryRun, $cleanupBackups, static function (string $path, string $status, int $input, int $written) use ($output, &$total, &$peak): void {
                $output->writeln(\sprintf('%s: %s (%d input bytes, %d output bytes)', $path, $status, $input, $written), OutputInterface::OUTPUT_RAW);
                if ('would migrate' === $status) {
                    $total += $input;
                    $peak = max($peak, $written);
                }
            });
        } catch (\Throwable $exception) {
            $errorOutput->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);

            return Command::FAILURE;
        }
        if ($dryRun && !$cleanupBackups) {
            $output->writeln(\sprintf('Estimated backup size: %d bytes; peak temporary file: %d bytes.', $total, $peak));
        }

        return Command::SUCCESS;
    }
}

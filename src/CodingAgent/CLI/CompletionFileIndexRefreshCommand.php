<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\CLI;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Rebuild the file mention completion index from the project CWD now.
 *
 * Manual refresh for operators. Symfony Scheduler refreshes through
 * {@see FileMentionIndexBuilder::refreshScheduled()} instead, which may
 * reuse another scheduler's publication from the last few seconds; this
 * command always rebuilds. Never call from the TUI input/startup path.
 *
 * Delegates to {@see FileMentionIndexBuilder::refresh()}: Git-native
 * enumeration in worktrees, bounded Finder fallback otherwise, hard entry
 * cap, atomic temp+rename write, outcome diagnostics.
 *
 * Exit behaviour:
 *   - SUCCESS when built or lock held (another build in progress).
 *   - FAILURE when scan/write/rename fails.
 */
#[AsCommand(
    name: 'completion:file-index:refresh',
    description: 'Rebuild the file mention completion index for the current project.',
)]
final class CompletionFileIndexRefreshCommand extends Command
{
    public function __construct(
        private readonly FileMentionIndexBuilder $builder,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $_output): int
    {
        return $this->builder->refresh() ? Command::SUCCESS : Command::FAILURE;
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\CLI;

use Ineersa\CodingAgent\Build\InstalledArtifactCache;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;

#[AsCommand(name: 'install:publish', description: 'Publish a checked executable as an immutable installed version.')]
final class InstallPublishCommand
{
    public function __construct(private readonly InstalledArtifactCache $artifacts)
    {
    }

    public function __invoke(
        OutputInterface $output,
        #[Option('Checked executable to publish')] string $source = '',
        #[Option('Absolute installation directory')] string $installDir = '',
    ): int {
        $errors = Validation::createValidator()->validate(['source' => $source, 'install-dir' => $installDir], new Assert\Collection([
            'source' => new Assert\NotBlank(), 'install-dir' => new Assert\NotBlank(),
        ]));
        if (\count($errors) > 0) {
            $output->writeln((string) $errors, OutputInterface::OUTPUT_RAW);

            return Command::INVALID;
        }
        $path = $this->artifacts->publish($source, $installDir);
        $output->writeln('Published '.$path, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}

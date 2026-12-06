<?php

declare(strict_types=1);

/*
 * Runs the real ConsoleErrorSubscriber behind Symfony Console's signal handler.
 *
 * The "agent" command opens two nested output buffers, writes non-protocol output
 * into each, sends SIGTERM to this process and then only executes opcodes. With
 * asynchronous pcntl signals the handler runs while both buffers are still open,
 * so the signal exit is forced with nothing timed. The command never finishes:
 * the handler exits the process, or the loop ends and the marker below says it
 * never ran.
 *
 * Usage: php SignalExitConsoleFixture.php <controller|plain>
 */

use Ineersa\CodingAgent\EventListener\ConsoleErrorSubscriber;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeErrorCaptureConfig;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

require dirname(__DIR__, 4).'/vendor/autoload.php';

$dispatcher = new EventDispatcher();
$dispatcher->addSubscriber(new ConsoleErrorSubscriber(new RuntimeErrorCaptureConfig(), new NullLogger()));

$application = new Application('signal-exit-fixture');
$application->setDispatcher($dispatcher);
$application->addCommands([new class extends Command {
    protected function configure(): void
    {
        $this->setName('agent');
        $this->addOption('controller', null, InputOption::VALUE_NONE);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ob_start();
        echo 'NON-PROTOCOL-OUTPUT-'.str_repeat('x', 20000);
        ob_start();
        echo 'NON-PROTOCOL-OUTPUT-'.str_repeat('y', 20000);
        posix_kill(getmypid(), \SIGTERM);
        // The handler runs at the next opcode boundary; the loop only supplies boundaries.
        $sum = 0;
        for ($i = 0; $i < 5000000; ++$i) {
            $sum += $i;
        }

        echo 'SIGNAL-HANDLER-NEVER-RAN '.$sum;
        ob_end_clean();
        ob_end_clean();

        return 0;
    }
}]);
$application->setDefaultCommand('agent', true);

$definition = new InputDefinition([new InputOption('controller', null, InputOption::VALUE_NONE)]);
$input = 'controller' === ($argv[1] ?? '') ? ['--controller' => true] : [];
exit($application->run(new ArrayInput($input, $definition)));

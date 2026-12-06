<?php

declare(strict_types=1);

/*
 * Runs the real ConsoleErrorSubscriber behind Symfony Console's signal handling.
 *
 * The "agent" command opens nested output buffers with non-protocol output, sends
 * SIGTERM to this process and then only executes opcodes. With asynchronous pcntl
 * signals the handler runs while the buffers are still open, so the signal exit is
 * forced with nothing timed. The command never finishes: the handler exits the
 * process. If it does not, the loop ends and the fixture reports that on stderr
 * with exit code 1, outside the buffers.
 *
 * Usage: php SignalExitConsoleFixture.php <controller|plain|unremovable>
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
        $this->addOption('layout', null, InputOption::VALUE_REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ('unremovable' === $input->getOption('layout')) {
            // What vendor code can leave behind: a buffer that may be emptied but not removed.
            ob_start(null, 0, \PHP_OUTPUT_HANDLER_CLEANABLE);
            echo 'NON-PROTOCOL-OUTPUT-'.str_repeat('z', 20000);
        }
        ob_start();
        echo 'NON-PROTOCOL-OUTPUT-'.str_repeat('x', 20000);
        ob_start();
        echo 'NON-PROTOCOL-OUTPUT-'.str_repeat('y', 20000);
        if (0 === posix_geteuid() || false !== getenv('HATFIELD_SESSION_ID') || !posix_kill(getmypid(), \SIGTERM)) {
            throw new RuntimeException('Cannot signal an unsafe or unavailable QA fixture.');
        }
        // The handler runs at the next opcode boundary; the loop only supplies boundaries.
        $sum = 0;
        for ($i = 0; $i < 5000000; ++$i) {
            $sum += $i;
        }

        fwrite(\STDERR, 'SIGNAL-HANDLER-NEVER-RAN');

        return 1;
    }
}]);
$application->setDefaultCommand('agent', true);

$layout = $argv[1] ?? '';
$input = ['--controller' => 'plain' !== $layout];
if ('unremovable' === $layout) {
    $input['--layout'] = 'unremovable';
}
$definition = new InputDefinition([
    new InputOption('controller', null, InputOption::VALUE_NONE),
    new InputOption('layout', null, InputOption::VALUE_REQUIRED),
]);
exit($application->run(new ArrayInput($input, $definition)));

<?php

declare(strict_types=1);

use DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver;
use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Application\Pipeline\RunCommit;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\ApplicationDbTransactionInterface;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Coordination\MarkCommandAppliedDTO;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Ineersa\CodingAgent\Session\Event\ControllerSessionStartingEvent;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\JsonlAppendJournal;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use Symfony\Component\Filesystem\Filesystem;

require dirname(__DIR__, 4).'/vendor/autoload.php';

// Each process uses the parent harness's disposable CWD and SQLite file. Exiting
// from an existing span bypasses all owner finally blocks, including dispatch.
StaticDriver::setKeepStaticConnections(false);
$phase = $argv[1];
$kernel = new Kernel('test', false);
$kernel->boot();
$c = $kernel->getContainer()->get('test.service_container');
($c->get(StartupDatabaseMigrator::class))();
$sessions = $c->get(HatfieldSessionStore::class);
$store = $c->get(PreparedTransitionEventStoreInterface::class);
$commands = $c->get(CommandStoreInterface::class);
$db = $c->get(ApplicationDbTransactionInterface::class);
$run = $argv[2] ?? $sessions->createSession('interrupted commit');
$path = $sessions->resolveSessionsBasePath().'/'.$run.'/events.jsonl';
if (!str_starts_with($path, getcwd().'/')) {
    throw new RuntimeException('Expected an isolated session archive.');
}
$c->get(RunLockManager::class)->synchronized($run, static function () use ($phase, $c, $run, $path, $commands, $db, $store): void {
    if ('recover' === $phase || 'interrupt-recovery' === $phase) {
        $c->get('event_dispatcher')->dispatch(new ControllerSessionStartingEvent($run));
        if ('interrupt-recovery' === $phase) {
            // Stop the actual byte completion immediately before it publishes the cut.
            $journal = new JsonlAppendJournal(new class extends Filesystem {
                public function remove(string|iterable $files): void
                {
                    exit(77);
                }
            });
            $pending = $store->verifiedPendingTransition($run);
            $journal->finalizeVerified($path, $pending->identity, $db->committedTransition($run) === $pending->identity);
        }
        $before = $store->latestSequenceFor($run);
        $c->get(PendingTransitionRecovery::class)->recover($run);
        $c->get(PendingTransitionRecovery::class)->recover($run);
        echo json_encode([$before, $store->latestSequenceFor($run), $commands->has($run, 'input'), $db->committedTransition($run), count($c->get('messenger.transport.llm')->getSent())], \JSON_THROW_ON_ERROR);

        return;
    }
    if ('retry' !== $phase) {
        $commands->enqueue(new PendingCommand($run, 'steer', 'input', []));
        echo $run;
    }
    $state = RunState::queued($run);
    $c->get(ActiveRunContextInterface::class)->loadRecovered($state);
    $c->get('monolog.logger')->pushHandler(new class($phase, $path) extends TestHandler {
        public function __construct(private string $phase, private string $path)
        {
            parent::__construct();
        }

        public function handle(LogRecord $record): bool
        {
            $stop = match ($this->phase) {
                'before-commit' => 'commit.publish_context',
                'published' => 'finalize.canonical_finalize',
                default => 'finalize.local_metadata',
            };
            if ('agent_loop.trace.finish' !== $record->message || 'latency_probe.'.$stop !== ($record->context['span_name'] ?? '') || 'ok' !== $record->context['status']) {
                return false;
            }
            if ('partial' === $this->phase) {
                // Inject the exact matching prefix left by a short physical write.
                file_put_contents($this->path, file_get_contents($this->path.'.append.staged', length: 31), \FILE_APPEND);
            }
            exit(77);
        }
    });
    $c->get(RunCommit::class)->commit($state, $state, [RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'llama_cpp_test/test', 'session' => []]]]), RunEvent::forAppend($run, 1, 'agent_command_applied', ['idempotency_key' => 'input'])], [new ExecuteLlmStep($run, 1, 's', 1, 'key', 'tools')], false, postCommitActions: [new MarkCommandAppliedDTO($run, 'input')]);
    throw new RuntimeException('Expected interruption point was not reached.');
});

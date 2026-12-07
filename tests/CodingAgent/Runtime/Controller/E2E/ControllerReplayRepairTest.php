<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\E2E;

use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Runtime\Controller\E2E\Support\ControllerReplayFixtureKernel;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DependencyInjection\ContainerInterface;

/** Real controller wiring must execute repair without relying on TUI transport env. */
#[Group('controller-replay')]
final class ControllerReplayRepairTest extends ControllerReplayE2eTestCase
{
    public function testRepairReturnsExplicitRefusalFromOwningRuntime(): void
    {
        $this->spawnController();
        $this->waitForEvent('runtime.ready', $this->controllerReadyTimeout());
        $this->writeCommand([
            'v' => 1,
            'id' => 'repair-empty-session',
            'type' => 'repair',
            'runId' => $this->sessionId,
        ]);

        $events = $this->collectEventsUntil('session.repair.completed', 5.0);
        $byType = $this->indexByType($events);
        $this->assertArrayHasKey('session.repair.completed', $byType, $this->collectDiagnostics($events));
        $result = $byType['session.repair.completed'][0];
        $this->assertSame($this->sessionId, $result['runId']);
        $this->assertSame('repair-empty-session', $result['payload']['commandId']);
        $this->assertSame('completed', $result['payload']['status']);
        $this->assertSame('no_events', $result['payload']['refusal_reason']);
    }

    /**
     * The pending attach transfer filters controller output. Its failure reply,
     * the repair reply sent while it is still armed and the next attach must all
     * reach the client through the real controller pipe.
     */
    public function testFailedAttachReportsTornTailAndRepairRepliesBeforeTheSessionAttachesAgain(): void
    {
        $this->runId = ControllerReplayFixtureKernel::withContainer($this->tempDir, $this->tempDir.'/app_test-replay-'.$this->sessionId.'.sqlite', static function (ContainerInterface $container): string {
            ($container->get(StartupDatabaseMigrator::class))();
            $run = $container->get(HatfieldSessionStore::class)->createSession('torn tail');
            PreparedEventStoreSeeder::appendMany($container->get(PreparedTransitionEventStoreInterface::class), [
                RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'llama_cpp_test/test', 'session' => []], 'messages' => []]]),
                RunEvent::forAppend($run, 1, 'turn_advanced', ['turn_no' => 1]),
                RunEvent::forAppend($run, 1, 'agent_end', ['reason' => 'completed']),
            ]);

            return $run;
        });
        $archive = $this->tempDir.'/.hatfield/sessions/'.$this->runId.'/events.jsonl';
        file_put_contents($archive, str_repeat("\0", 2927), \FILE_APPEND);

        $this->spawnController();
        $this->waitForEvent('runtime.ready', $this->controllerReadyTimeout());
        $this->writeCommand(['v' => 1, 'id' => 'resume-torn', 'type' => 'resume', 'runId' => $this->runId]);
        $events = $this->collectEventsUntil(null, 10.0, static fn (array $event): bool => 'protocol.error' === ($event['type'] ?? null));
        $refusals = $this->indexByType($events)['protocol.error'] ?? [];
        $this->assertCount(1, $refusals, $this->collectDiagnostics($events));
        $this->assertStringContainsString('incomplete record', $refusals[0]['payload']['error']);
        $this->assertStringContainsString('Run /repair', $refusals[0]['payload']['error']);

        $this->writeCommand(['v' => 1, 'id' => 'repair-torn', 'type' => 'repair', 'runId' => $this->runId]);
        $events = $this->collectEventsUntil('session.repair.completed', 10.0);
        $byType = $this->indexByType($events);
        $this->assertArrayHasKey('session.repair.completed', $byType, $this->collectDiagnostics($events));
        $reply = $byType['session.repair.completed'][0]['payload'];
        $this->assertSame('repair-torn', $reply['commandId']);
        $this->assertSame('completed', $reply['status']);
        $this->assertNull($reply['refusal_reason']);
        $this->assertStringContainsString('Cut an incomplete tail of 2927 bytes', $reply['tail_repair']);
        $this->assertStringEndsWith("\n", (string) file_get_contents($archive));

        $this->writeCommand(['v' => 1, 'id' => 'resume-repaired', 'type' => 'resume', 'runId' => $this->runId]);
        $events = $this->collectEventsUntil(null, 10.0, static fn (array $event): bool => \in_array($event['type'] ?? null, ['bootstrap.available', 'protocol.error'], true));
        $byType = $this->indexByType($events);
        $this->assertArrayHasKey('bootstrap.available', $byType, $this->collectDiagnostics($events));
        $this->assertArrayNotHasKey('protocol.error', $byType, $this->collectDiagnostics($events));
    }

    protected function replayExtraEnv(): array
    {
        return '' === $this->runId ? [] : ['HATFIELD_REPLAY_SESSION_ID' => $this->runId];
    }

    protected function tempDirPrefix(): string
    {
        return 'test-controller-repair';
    }
}

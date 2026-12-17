<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\CodingAgent\Entity\BackgroundProcess;
use Ineersa\CodingAgent\Entity\BackgroundProcessStatusEnum;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundChildStatusDTO;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundWorkDTO;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundWorkSnapshotDTO;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient;
use Ineersa\CodingAgent\Tests\Support\BackgroundProcessFixture;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\BackgroundProcess\DTO\BashProcessRecordDTO;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore;
use Ineersa\CodingAgent\Tool\BackgroundProcessManager;
use Ineersa\Hatfield\ExtensionApi\Session\DTO\ScheduleDTO;
use Ineersa\Tui\Command\SlashCommandCatalog;
use Ineersa\Tui\Listener\BackgroundProcessCommandRegistrar;
use Ineersa\Tui\Listener\SubmitListener;
use Ineersa\Tui\Runtime\SubagentLiveChildDTO;
use Ineersa\Tui\Runtime\SubagentLiveStatusEnum;
use Ineersa\Tui\Runtime\TuiRuntimeContext;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Tui\Event\TickEvent;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\SelectListWidget;

final class BackgroundProcessCommandHandlerTest extends IsolatedKernelTestCase
{
    use TuiRuntimeContextBuilderTrait;

    private BackgroundProcessManager $manager;
    private VirtualTuiHarness $harness;
    private TuiRuntimeContext $context;
    private AgentSessionClient $native;
    private string $directory;
    /** @var resource */
    private $release;
    private int $reads = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = self::getContainer()->get(BackgroundProcessManager::class);
        $this->directory = TestDirectoryIsolation::createOsTempDir('bg-picker');
        $this->assertTrue(posix_mkfifo($this->directory.'/release', 0600));
        $this->release = fopen($this->directory.'/release', 'r+b');
    }

    protected function tearDown(): void
    {
        if (isset($this->harness)) {
            $this->harness->stopInputLoop();
        }
        foreach (['visible', 'foreign', 'parent'] as $runId) {
            foreach (self::getContainer()->get(ProcessStore::class)->sessionSnapshots($runId) as $record) {
                $this->manager->stopByRecordId($record->id, $runId);
                $this->manager->cleanupFinishedRecord($record->id, $runId);
            }
        }
        $this->manager->shutdownCleanup();
        fclose($this->release);
        TestDirectoryIsolation::removeDirectory($this->directory);
        parent::tearDown();
    }

    public static function clients(): iterable
    {
        yield 'process' => [JsonlProcessAgentSessionClient::class];
        yield 'in-process' => [InProcessAgentSessionClient::class];
    }

    public function testSchedulesShareOneSummaryWithTheEarliestLocalTime(): void
    {
        $previous = Clock::get();
        Clock::set($clock = new MockClock('2026-12-17 11:46:15', \IntlTimeZone::createDefault()->toDateTimeZone()));
        try {
            $this->mount(InProcessAgentSessionClient::class, new BackgroundWorkSnapshotDTO([], [], [
                new ScheduleDTO('later', 'Every 2 minutes', true, $clock->now()->modify('+2 minutes')),
                new ScheduleDTO('ending', 'Every hour', true, null),
                new ScheduleDTO('first', 'Every minute', true, $clock->now()->modify('+1 minute')),
            ]), columns: 40);
            $this->context->state->sessionReady = true;
            $this->context->ticks->dispatch(new TickEvent());
            $this->assertStringContainsString('/schedule  3 active · next 11:47:15', $this->harness->plainScreenText());
        } finally {
            Clock::set($previous);
        }
    }

    public function testSnapshotDetailsFollowSelectionAndLiveRowsKeepSeparateClocks(): void
    {
        $previous = Clock::get();
        Clock::set($clock = new MockClock('2025-01-02 20:22:15', \IntlTimeZone::createDefault()->toDateTimeZone()));
        try {
            $command = 'echo '.str_repeat('long ', 50);
            $snapshot = new BackgroundWorkSnapshotDTO([
                new BackgroundChildStatusDTO('child', 'artifact', 'scout', 'Read', 'provider/model', 'low', 'running', true, startedAt: $clock->now()->modify('-38 seconds')),
            ], [
                new BackgroundWorkDTO('1', 'bash', $command.'first', 'running', false, ['visible'], startedAt: $clock->now()->modify('-252 seconds'), owner: 'main', pid: 123),
                new BackgroundWorkDTO('2', 'bash', $command.'second', 'running', false, ['child'], startedAt: $clock->now()->modify('-10 seconds'), owner: 'scout', pid: 456),
            ]);
            $this->mount(InProcessAgentSessionClient::class, $snapshot, columns: 80);
            $this->context->state->sessionReady = true;
            $this->context->ticks->dispatch(new TickEvent());
            $text = $this->harness->plainScreenText();
            $this->assertStringContainsString('4m12s', $text);
            $this->assertStringContainsString('38s', $text);
            $this->open();
            $this->assertStringContainsString('Started 20:18:03', $this->harness->plainScreenText());
            $this->assertStringContainsString('first', $this->harness->plainScreenText());
            $this->harness->terminal()->simulateResize(28, 30);
            $narrow = $this->harness->plainScreenText();
            $this->assertStringContainsString('snapshot 20:22:15', $narrow);
            $this->assertStringContainsString('Enter', $narrow);
            $this->assertStringContainsString('Esc', $narrow);
            $this->assertStringContainsString('first', $narrow);
            $this->harness->sendInput("\x1b[B");
            $text = $this->harness->plainScreenText();
            $this->assertStringContainsString('second', $text);
            $this->assertStringContainsString('PID 456 | scout', $text);
            $this->assertStringContainsString('Started 20:22:05', $text);
            $this->harness->terminal()->simulateResize(80, 30);
            $this->harness->sendInput("\r");
            $this->harness->sendInput("\x1b");
            $this->assertStringContainsString('second', $this->harness->plainScreenText());
        } finally {
            Clock::set($previous);
        }
    }

    public function testLongMultilineBackgroundWorkOccupiesOneRowAfterConfirmation(): void
    {
        $work = array_map(static fn (int $id): BackgroundWorkDTO => new BackgroundWorkDTO('work-'.$id, 'bash', 'bash call-'.$id.' | run:visible | PID '.$id.' '.str_repeat("界 long\n text\t", 60), 'running', false, ['visible'], startedAt: new \DateTimeImmutable('2000-01-01')), range(1, 12));
        foreach ([40, 80, 200] as $columns) {
            $this->mount(InProcessAgentSessionClient::class, new BackgroundWorkSnapshotDTO([], $work), columns: $columns);
            try {
                $this->open();
                $rows = $this->list()->render(new RenderContext($columns, 1000));
                $this->assertCount(11, $rows);
                $this->assertStringContainsString('work-1 ', $rows[0]);
                $this->assertStringContainsString('work-2 ', $rows[1]);
                $this->harness->sendInput("\r");
                $this->harness->sendInput("\x1b");
                $this->assertCount(11, $this->list()->render(new RenderContext($columns, 1000)));
                $this->harness->sendInput("\x1b");
            } finally {
                $this->harness->stopInputLoop();
            }
        }
    }

    #[DataProvider('clients')]
    public function testOpeningSnapshotSurvivesConfirmationTicksAndChangesUntilReopened(string $clientClass): void
    {
        $first = $this->start();
        $private = $this->start(accepted: false);
        $foreign = $this->start('foreign');
        $this->start();
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->update('background_process', ['status' => BackgroundProcessStatusEnum::Stopped->value], ['id' => $first->id]);
        $this->mount($clientClass);
        $this->open();
        $this->assertSame(1, $this->reads);
        $screen = $this->harness->plainScreenText();
        $this->assertStringContainsString('[stopping]', $screen);
        $this->assertStringContainsString('PID '.$first->pid.' |', $screen);
        $this->assertStringContainsString('read -r release', $screen);
        $this->assertStringContainsString('Started ', $screen);
        $this->assertStringNotContainsString('PID '.$private->pid.' |', $screen);
        $this->assertStringNotContainsString('PID '.$foreign->pid.' |', $screen);
        $later = $this->start();
        $this->harness->sendInput("\x1b[B");
        $this->harness->sendInput("\r");
        $this->assertSame('no', $this->list()->getSelectedItem()['value']);
        $this->assertStringContainsString('Cancel this background work?', $this->harness->plainScreenText());
        $this->context->ticks->dispatch(new TickEvent());
        $readsAfterStatusPoll = $this->reads;
        $this->harness->sendInput("\r"); // Default No restores the opening snapshot.
        $this->assertStringNotContainsString('PID '.$later->pid.' |', implode("\n", $this->list()->render(new RenderContext(120, 80))));
        $this->harness->sendInput("\r");
        $this->harness->sendInput("\x1b"); // Confirmation Escape also restores it.
        $this->assertSame('1', $this->list()->getSelectedItem()['value']);
        $this->assertSame($readsAfterStatusPoll, $this->reads);
        $this->harness->sendInput("\x1b");
        $this->assertFalse($this->harness->screen()->hasInputOverlay());
        $this->assertSame($this->harness->screen()->editorWidget(), $this->harness->tui()->getFocus());
        $this->open();
        $this->assertSame($readsAfterStatusPoll + 1, $this->reads);
        $this->assertStringContainsString('PID '.$later->pid.' |', $this->harness->plainScreenText());
    }

    #[DataProvider('clients')]
    public function testConfirmedStopRendersResultAndAcceptsInput(string $clientClass): void
    {
        // Intent/UI only. Do not wait on native exit in this virtual harness.
        $process = $this->start();
        $this->mount($clientClass);
        $this->open();
        $this->assertTrue(posix_kill($process->pid, 0), 'Opening the picker must never enforce deadlines.');
        $this->assertNull($this->manager->findByRecordId($process->id)->finishedAt);
        $before = \strlen($this->harness->terminal()->getOutput());
        $this->confirm();
        $rendered = substr($this->harness->terminal()->getOutput(), $before);
        if (JsonlProcessAgentSessionClient::class === $clientClass) {
            // This virtual harness has no controller. Process-backed stops now
            // refuse rather than mutating locally or starting a controller.
            $this->assertStringContainsString('Controller unavailable', $rendered);
            $this->assertFalse($this->manager->findByRecordId($process->id)->stoppedByUser);
            $this->harness->sendInput('responsive');
            $this->assertStringContainsString('responsive', substr($this->harness->terminal()->getOutput(), $before));

            return;
        }
        $this->assertStringContainsString('Cancellation requested', $rendered);
        $this->assertMatchesRegularExpression('/\e\[/', $rendered);
        $this->harness->sendInput('responsive');
        $this->assertStringContainsString('responsive', substr($this->harness->terminal()->getOutput(), $before));
        $record = $this->manager->findByRecordId($process->id);
        $this->assertTrue($record->stoppedByUser);
        $this->assertSame(1, $this->reads);
    }

    #[DataProvider('clients')]
    public function testFinishedSnapshotSelectionKeepsOrdinaryNotificationPending(string $clientClass): void
    {
        $process = $this->start();
        $this->mount($clientClass);
        $this->open();
        // Seed finished metadata directly. This proves picker UX for a finished
        // snapshot without waiting on OS exit; it does not prove native settlement
        // or model notification delivery.
        $entity = self::getContainer()->get(EntityManagerInterface::class)->find(BackgroundProcess::class, $process->id);
        $this->assertNotNull($entity);
        BackgroundProcessFixture::finish($entity, 0, new \DateTimeImmutable());
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->confirm();
        $this->assertNull($this->manager->findByRecordId($process->id)->completionNotifiedAt);
        $this->assertStringContainsString('finished.', $this->harness->plainScreenText());
        $this->assertSame(1, $this->reads);
    }

    public function testDeletedSnapshotRecordCannotRetargetReusedPid(): void
    {
        $process = $this->start();
        $this->mount(JsonlProcessAgentSessionClient::class);
        $this->open();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $old = $em->find(BackgroundProcess::class, $process->id);
        $replacement = clone $old;
        $replacement->id = 0;
        $em->remove($old);
        $em->flush();
        $em->persist($replacement);
        $em->flush();
        try {
            $this->assertNotSame($process->id, $replacement->id);
            $this->confirm();
            $this->assertTrue(posix_kill($process->pid, 0), 'Stale ID must not stop another row with the same PID.');
            $this->assertNull($replacement->finishedAt);
            $this->assertStringContainsString('termination is not confirmed', $this->harness->plainScreenText());
        } finally {
            $this->manager->stopByRecordId($replacement->id, 'visible');
        }
    }

    public function testLiveChildScopeCannotListOrStopParentAndModalKeepsFocus(): void
    {
        $parent = $this->start();
        $this->mount(JsonlProcessAgentSessionClient::class);
        $this->context->state->subagentLiveView->active = true;
        $this->context->state->subagentLiveView->selected = new SubagentLiveChildDTO('child', 'artifact', 'child', SubagentLiveStatusEnum::Running, 'task', 0, 'test/model', 'off');
        $this->open();
        $this->assertFalse($this->harness->screen()->hasInputOverlay());
        $this->assertNull($this->manager->findByRecordId($parent->id)->finishedAt);
        $this->context->state->subagentLiveView->active = false;
        $this->open();
        $list = $this->list();
        $dialog = new SelectListWidget(items: [['value' => 'ok', 'label' => 'Another dialog']]);
        $this->harness->screen()->insertOverlayAfterEditor($dialog);
        $this->harness->tui()->setFocus($dialog);
        $this->harness->sendInput("\r");
        $this->assertSame($dialog, $this->harness->tui()->getFocus());
        $this->assertSame('0', $list->getSelectedItem()['value']);
        $this->assertNull($this->manager->findByRecordId($parent->id)->finishedAt);
        $this->harness->screen()->removeOverlay($dialog);
        $this->assertFalse($this->harness->screen()->hasInputOverlay(), 'No abandoned background picker remains after focus changes.');
        $this->harness->tui()->setFocus($this->harness->screen()->editorWidget());
        $this->open();
        $this->context->state->sessionId = 'changed';
        $this->confirm();
        $this->assertNull($this->manager->findByRecordId($parent->id)->finishedAt);
        $this->assertStringContainsString('visible session changed', $this->harness->plainScreenText());
    }

    #[DataProvider('clients')]
    public function testClientRefusesPrivateOrForeignRecords(string $clientClass): void
    {
        $private = $this->start(accepted: false);
        $foreign = $this->start('foreign');
        $client = self::getContainer()->get($clientClass);
        foreach ([$private, $foreign] as $process) {
            try {
                $client->stopBackgroundProcess('visible', $process->id);
                $this->fail('The record must not be stopped from this visible session.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString(JsonlProcessAgentSessionClient::class === $clientClass ? 'Controller unavailable' : 'no longer available', $e->getMessage());
            }
            $this->assertTrue(posix_kill($process->pid, 0));
            $this->assertNull($this->manager->findByRecordId($process->id)->finishedAt);
        }
    }

    public function testPickerExcludesChildrenButPersistentRowsKeepCanonicalOrderAndHideTerminalWork(): void
    {
        $snapshot = new BackgroundWorkSnapshotDTO(work: [
            new BackgroundWorkDTO('child-batch', 'agent', 'CHILD_INVOCATION', 'running', false, ['child']),
            new BackgroundWorkDTO('bash', 'bash', 'CHILD_OWNED_BASH', 'running', false, ['child']),
            new BackgroundWorkDTO('live-bash', 'bash', 'LIVE_BASH', 'running', false, ['visible']),
            new BackgroundWorkDTO('failed-bash', 'bash', 'FAILED_BASH', 'failed', true, ['visible']),
        ], children: [
            new BackgroundChildStatusDTO('12345678-1234-5678-9012-123456789012', 'agent_1234567890abcdef', 'scout', 'SCOUT_TASK '.str_repeat('task ', 10), 'provider/gpt-6.1-sol', 'low', 'running', true, 10000, 272000, 'otter-0001'),
            new BackgroundChildStatusDTO('87654321-1234-5678-9012-123456789012', 'agent_fedcba0987654321', 'fork', 'FORK_TASK '.str_repeat('task ', 10), 'provider/gpt-6.1-sol', 'low', 'waiting_human', true, 23000, 272000, 'lynx-0002'),
            new BackgroundChildStatusDTO('cancelled-run', 'cancelled-artifact', 'fork', 'CANCELLED_TASK', 'provider/model', 'low', 'cancelled', true),
        ]);
        $this->mount(JsonlProcessAgentSessionClient::class, $snapshot);
        $this->context->state->sessionReady = true;
        $this->context->ticks->dispatch(new TickEvent());
        foreach ([80, 120] as $width) {
            $this->harness->terminal()->simulateResize($width, 30);
            $rendered = $this->harness->plainScreenText();
            $this->assertStringContainsString('⚠ needs input', $rendered);
            $this->assertStringContainsString('8% 23.0k/272.0k gpt-6.1-sol', $rendered);
            $this->assertStringContainsString('4% 10.0k/272.0k gpt-6.1-sol', $rendered);
            // The agent_id leads each child row; a narrow row truncates the task after it.
            $this->assertStringContainsString('otter-0001 scout — SCOUT_TA', $rendered);
            $this->assertStringContainsString('lynx-0002 fork — FORK_TA', $rendered);
            // Rows name children by agent_id, not their artifact or run identity.
            $this->assertStringNotContainsString('agent_1234567890abcdef', $rendered);
            $this->assertStringNotContainsString('12345678-1234', $rendered);
        }
        $text = $this->harness->plainScreenText();
        $this->assertLessThan(strpos($text, 'FORK_TASK'), strpos($text, 'SCOUT_TASK'));
        $this->assertStringContainsString('needs input', $text);
        $this->assertStringContainsString('23.0k/272.0k', $text);
        $this->assertStringNotContainsString('CANCELLED_TASK', $text);
        $this->assertStringNotContainsString('FAILED_BASH', $text);
        $this->open();
        $picker = implode("\n", $this->list()->render(new RenderContext(120, 80)));
        $this->assertStringContainsString('CHILD_OWNED_BASH', $picker);
        $this->assertStringContainsString('LIVE_BASH', $picker);
        $this->assertStringNotContainsString('CHILD_INVOCATION', $picker);
        $this->assertStringNotContainsString('SCOUT_TASK', $picker);
        $this->assertStringNotContainsString('FORK_TASK', $picker);
        $this->assertStringNotContainsString('FAILED_BASH', $picker);
    }

    public function testStatusPollStartsOnlyAfterDraftPromotion(): void
    {
        $this->mount(JsonlProcessAgentSessionClient::class, new BackgroundWorkSnapshotDTO(work: [], children: []));
        $state = $this->context->state;
        $state->sessionId = '42';
        $state->sessionReady = true;
        $state->draft = true;
        $reads = $this->reads;
        $this->context->ticks->dispatch(new TickEvent());
        $this->assertSame($reads, $this->reads);
        $state->draft = false;
        $this->context->ticks->dispatch(new TickEvent());
        $this->assertSame($reads + 1, $this->reads);
    }

    private function start(string $runId = 'visible', bool $accepted = true): BashProcessRecordDTO
    {
        $command = 'read -r release < '.escapeshellarg($this->directory.'/release');
        $toolCallId = 'call-'.bin2hex(random_bytes(4));

        $process = $this->manager->start(
            $command,
            $runId,
            $toolCallId,
        );
        $process = $this->manager->findByStatusPath($process->statusPath, $runId);
        $this->assertNotNull($process);

        if ($accepted) {
            $candidate = $this->manager->resolveBackgroundAcceptance($process->statusPath, $runId);
            $this->assertNotNull($candidate);
            $this->manager->acceptResolvedBackground($candidate);
        }

        return $process;
    }

    private function mount(string $clientClass, ?BackgroundWorkSnapshotDTO $snapshot = null, ?\Closure $send = null, int $columns = 120): void
    {
        $this->native = self::getContainer()->get($clientClass);
        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->never())->method('start');
        $client->expects(null === $send ? $this->never() : $this->once())->method('send')->willReturnCallback($send ?? static fn () => null);
        $client->expects($this->never())->method('cancel');
        $client->method('backgroundWork')->willReturnCallback(function (string $runId, ?int $observedProcessId = null, array $observedChildRunIds = [], bool $includeChildHistory = false) use ($snapshot): BackgroundWorkSnapshotDTO {
            // Opening snapshots are counted separately from exact-record stop
            // revalidation and UI-only settlement; those must not refresh an open picker.
            if (null === $observedProcessId) {
                ++$this->reads;
            }

            return $snapshot ?? $this->native->backgroundWork($runId, $observedProcessId, $observedChildRunIds, $includeChildHistory);
        });
        $client->method('stopBackgroundProcess')->willReturnCallback(function (string $runId, int $id): bool {
            $this->assertFalse($this->harness->screen()->hasInputOverlay(), 'Close before the native stop action.');
            $this->assertSame($this->harness->screen()->editorWidget(), $this->harness->tui()->getFocus());

            return $this->native->stopBackgroundProcess($runId, $id);
        });
        $this->harness = new VirtualTuiHarness(columns: $columns, sessionId: 'visible');
        $state = new TuiSessionState('visible');
        $catalog = new SlashCommandCatalog();
        $registrar = self::getContainer()->get(BackgroundProcessCommandRegistrar::class);
        $services = $this->createSessionServices(tui: $this->harness->tui(), screen: $this->harness->screen(), state: $state, client: $client, catalog: $catalog);
        $this->context = $this->buildTuiContext()->withTui($this->harness->tui())->withScreen($this->harness->screen())->withState($state)->withClient($client)->withSessionServices($services)->build();
        $registrar->register($this->context);
        self::getContainer()->get(SubmitListener::class)->register($this->context);
        $this->harness->startInputLoop();
    }

    private function open(): void
    {
        $this->harness->sendInput('/bg');
        $this->harness->sendInput("\r");
    }

    private function confirm(): void
    {
        $this->harness->sendInput("\r");
        $this->harness->sendInput("\x1b[B");
        $this->harness->sendInput("\r");
    }

    private function list(): SelectListWidget
    {
        $list = $this->harness->tui()->getFocus();
        $this->assertInstanceOf(SelectListWidget::class, $list);

        return $list;
    }
}

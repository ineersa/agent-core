<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Picker;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\Protocol\HistoryEntryView;
use Ineersa\CodingAgent\Runtime\Protocol\HistoryView;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\RunHistoryIndex;
use Ineersa\CodingAgent\Session\SessionHistoryProvider;
use Ineersa\CodingAgent\Tests\Support\ExplicitSessionStoreFactory;
use Ineersa\CodingAgent\Tests\Support\HistoryEventStoreFactory;
use Ineersa\CodingAgent\Tests\Support\SessionProviderTestFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Tui\Application\TuiSessionSwitchService;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Editor\PromptEditor;
use Ineersa\Tui\Listener\HistoryCommandHandler;
use Ineersa\Tui\Picker\HistoryPickerController;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Tests\Support\RecordingAgentSessionClient;
use Ineersa\Tui\Tests\Support\TuiSessionSwitchServiceTrait;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Theme\TuiTheme;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\SelectListWidget;

#[CoversClass(HistoryPickerController::class)]
final class HistoryPickerControllerTest extends TestCase
{
    use TuiSessionSwitchServiceTrait;

    private Tui $tui;
    private ChatScreen $screen;
    private TuiSessionState $state;
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = TestDirectoryIsolation::createProjectTempDir('history-picker');
        $this->tui = new Tui();
        $promptEditor = new PromptEditor();
        $this->screen = new ChatScreen(
            new TuiTheme(new ThemePalette('test')),
            'test-session',
            $promptEditor,
        );
        $this->screen->mount($this->tui);
        $this->state = new TuiSessionState(
            sessionId: 'test-session',
            resuming: false,
        );
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->directory);
        parent::tearDown();
    }

    #[Test]
    public function testIsOpenIsFalseInitially(): void
    {
        $provider = $this->historyProvider();
        $switcher = $this->sessionSwitch();
        $controller = new HistoryPickerController($this->tui, $this->screen, $this->state, $provider, $switcher);

        $this->assertFalse(self::pickerOpen($controller));
    }

    public function testLongMultilineHistoryItemsOccupyOneRow(): void
    {
        $provider = $this->historyProvider(array_merge(...array_map(
            static fn (int $id): array => self::promptEvents('test-session', $id, 'Prompt '.$id.' '.str_repeat("界 long\ntext\t", 60)),
            range(1, 12),
        )));
        $entries = $provider->forSession('test-session')->entries;
        $this->assertCount(12, $entries);
        foreach ($entries as $entry) {
            $this->assertStringContainsString("界 long\ntext\t", $entry->text);
            $this->assertGreaterThan(200, mb_strwidth($entry->text), 'The fixture must exceed the widest terminal.');
        }
        foreach ([40, 80, 200] as $columns) {
            $harness = new VirtualTuiHarness(columns: $columns);
            $picker = new HistoryPickerController($harness->tui(), $harness->screen(), $this->state, $provider, $this->sessionSwitch());
            $picker->open();
            $list = $harness->tui()->getFocus();
            $this->assertInstanceOf(SelectListWidget::class, $list);
            $this->assertCount(11, $list->render(new RenderContext($columns, 1000)));
            $list->handleInput("\x1b[B");
            $this->assertCount(11, $list->render(new RenderContext($columns, 1000)));
            $picker->closePicker();
        }
    }

    /**
     * Thesis: /history renders HistoryView turns directly; SessionHistoryProvider is the
     * single user-prompt filter, so the controller must not re-filter roles.
     */
    #[Test]
    public function testBuildItemsRendersProviderUserPrompts(): void
    {
        $history = $this->createUserPromptHistory();
        $theme = new TuiTheme(new ThemePalette('test'));
        $items = HistoryPickerController::buildItems($history, $theme);

        $this->assertCount(2, $items);
        $this->assertSame(['1', '3'], array_column($items, 'value'));
        $this->assertStringContainsString('Hello', $items[0]['label']);
        $this->assertStringContainsString('Follow-up', $items[1]['label']);
        foreach ($items as $item) {
            $this->assertStringNotContainsString('├─', $item['label']);
            $this->assertStringNotContainsString('└─', $item['label']);
        }
    }

    #[Test]
    public function testInitialSelectedIndexPrefersNextUserPromptAfterTip(): void
    {
        // Tip at turn 1 (before second user prompt turn 3).
        $history = $this->createUserPromptHistory(positionTurnNo: 1);
        $this->assertSame(1, HistoryPickerController::initialSelectedIndex($history));
    }

    #[Test]
    public function testBuildItemsEmptyHistory(): void
    {
        $history = new HistoryView(entries: [], selectedAnchor: 0);
        $theme = new TuiTheme(new ThemePalette('test'));
        $this->assertSame([], HistoryPickerController::buildItems($history, $theme));
    }

    #[Test]
    public function testOpenMountsOverlayWithHistory(): void
    {
        $provider = $this->historyProvider([
            ...self::promptEvents('test-session', 1, 'Hello'),
            ...self::promptEvents('test-session', 3, 'Follow-up'),
        ]);
        $switcher = $this->sessionSwitch();

        $controller = new HistoryPickerController($this->tui, $this->screen, $this->state, $provider, $switcher);
        $controller->open();

        $this->assertTrue(self::pickerOpen($controller));
        $controller->closePicker();
        $this->assertFalse(self::pickerOpen($controller));
    }

    #[Test]
    public function testOpenShowsStatusWhenEmpty(): void
    {
        $provider = $this->historyProvider();
        $switcher = $this->sessionSwitch();

        $controller = new HistoryPickerController($this->tui, $this->screen, $this->state, $provider, $switcher);
        $controller->open();

        $this->assertFalse(self::pickerOpen($controller));
    }

    #[Test]
    public function testOnSelectCallsSelectHistoryTurnForSelectedPrompt(): void
    {
        $provider = $this->historyProvider([
            ...self::promptEvents('test-session', 1, 'Hello'),
            ...self::promptEvents('test-session', 3, 'Follow-up'),
        ]);

        $client = new RecordingAgentSessionClient();
        $switcher = $this->historySwitch($client);

        $controller = new HistoryPickerController($this->tui, $this->screen, $this->state, $provider, $switcher);
        $controller->open();

        $overlayRef = new \ReflectionProperty($controller, 'overlay');
        $overlay = $overlayRef->getValue($controller);
        $this->assertNotNull($overlay);
        $list = $overlay->listWidget();
        $this->assertNotNull($list);
        $list->setSelectedIndex(1);
        // Enter confirms selection (select_confirm keybinding).
        $list->handleInput("\n");

        $this->assertSame([3], $this->selectedTurns($client));
    }

    /** Provider contract: HistoryView turns are already user prompts only. */
    #[Test]
    public function testHistoryPickerRendersUserPromptsAndFinalAnswers(): void
    {
        $sessionId = 'history-overlay-session';
        $harness = new VirtualTuiHarness(sessionId: $sessionId);
        $provider = $this->historyProvider(self::sampleEvents($sessionId));
        $picker = new HistoryPickerController($harness->tui(), $harness->screen(), new TuiSessionState($sessionId), $provider, $this->sessionSwitch());

        (new HistoryCommandHandler($picker))->handle(new SlashCommand('history', '', '/history'));

        $screen = $harness->plainScreenText();
        $this->assertSame(1, substr_count($screen, 'Session history — Enter to select position (Esc to close)'));
        $this->assertSame(1, substr_count($screen, 'hello'));
        $this->assertSame(1, substr_count($screen, 'Can you create file'));
        $this->assertSame(1, substr_count($screen, 'Done! Created file'));
        $this->assertStringContainsString('assistant: Done! Created file', $screen);
    }

    #[Test]
    public function testHistoryPickerRemountDoesNotDuplicateRows(): void
    {
        $sessionId = 'history-remount-session';
        $harness = new VirtualTuiHarness(sessionId: $sessionId);
        $provider = $this->historyProvider(self::sampleEvents($sessionId));
        $picker = new HistoryPickerController($harness->tui(), $harness->screen(), new TuiSessionState($sessionId), $provider, $this->sessionSwitch());

        (new HistoryCommandHandler($picker))->handle(new SlashCommand('history', '', '/history'));
        $picker->closePicker();
        $picker->open();
        $screen = $harness->plainScreenText();
        $this->assertSame(1, substr_count($screen, 'Session history — Enter to select position (Esc to close)'));
        $this->assertSame(1, substr_count($screen, 'hello'));
    }

    #[Test]
    public function testIndexedPagesNavigateBothDirectionsAndSelectSparsePromptsThroughNativeInput(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('history-picker-pages');
        try {
            $sessionId = 'paged-history';
            $sessionStore = new HatfieldSessionStore(
                new AppConfig(tui: new TuiConfig(theme: 'default'), logging: new LoggingConfig(), cwd: $directory),
                $this->createStub(EntityManagerInterface::class),
                new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));
            $events = [];
            for ($i = 70; $i >= 1; --$i) {
                $events[] = RunEvent::forAppend($sessionId, $i, 'agent_command_applied', ['kind' => 'follow_up', 'text' => 'Prompt number '.$i]);
                $events[] = RunEvent::forAppend($sessionId, $i, 'turn_advanced', ['turn_no' => $i]);
            }
            $store = HistoryEventStoreFactory::create($sessionStore, $events);
            $provider = new SessionHistoryProvider($store, new RunHistoryIndex(new LockFactory(new FlockStore()), new NullLogger()));
            $harness = new VirtualTuiHarness(sessionId: $sessionId);
            $client = new RecordingAgentSessionClient();
            $switcher = $this->historySwitch($client);
            $picker = new HistoryPickerController($harness->tui(), $harness->screen(), new TuiSessionState($sessionId), $provider, $switcher);
            (new HistoryCommandHandler($picker))->handle(new SlashCommand('history', '', '/history'));
            $this->assertStringContainsString('Prompt number 1', $harness->plainScreenText());
            for ($i = 0; $i < 32; ++$i) {
                $harness->tui()->handleInput("\x1b[A");
            }
            $this->assertStringContainsString('Older entries...', $harness->plainScreenText());
            $harness->tui()->handleInput("\n");
            $this->assertStringContainsString('Prompt number 33', $harness->plainScreenText());
            $this->assertStringContainsString('Newer entries...', $harness->plainScreenText());
            $harness->tui()->handleInput("\x1b[B");
            $harness->tui()->handleInput("\n");
            $this->assertStringContainsString('Prompt number 1', $harness->plainScreenText());
            for ($i = 0; $i < 32; ++$i) {
                $harness->tui()->handleInput("\x1b[A");
            }
            $harness->tui()->handleInput("\n");
            $harness->tui()->handleInput("\n");
            $this->assertStringNotContainsString('Session history', $harness->plainScreenText());
            $this->assertSame([33], $this->selectedTurns($client));
        } finally {
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    /** A switch service whose session has a run, so history selection reaches the client. */
    private function historySwitch(RecordingAgentSessionClient $client): TuiSessionSwitchService
    {
        $state = new TuiSessionState('history-switch-session');
        $state->handle = new RunHandle('history-switch-session');

        return $this->sessionSwitch($state, client: $client);
    }

    /** @return list<mixed> turn numbers of the history selections sent to the client */
    private function selectedTurns(RecordingAgentSessionClient $client): array
    {
        $turns = [];
        foreach ($client->ops as $op) {
            if ('send' === $op['op'] && UserCommandTypeEnum::SelectHistoryTurn === $op['command']->type) {
                $turns[] = $op['command']->payload['turn_no'] ?? null;
            }
        }

        return $turns;
    }

    /** @param list<RunEvent> $events */
    private function historyProvider(array $events = []): SessionHistoryProvider
    {
        return SessionProviderTestFactory::history(
            ExplicitSessionStoreFactory::create($this->createStub(EntityManagerInterface::class), $this->directory),
            $events,
        );
    }

    /** @return list<RunEvent> */
    private static function promptEvents(string $sessionId, int $turnNo, string $text): array
    {
        return [
            RunEvent::forAppend($sessionId, $turnNo, 'agent_command_applied', ['kind' => 'follow_up', 'text' => $text]),
            RunEvent::forAppend($sessionId, $turnNo, 'turn_advanced', ['turn_no' => $turnNo]),
        ];
    }

    /** @return list<RunEvent> */
    private static function sampleEvents(string $sessionId): array
    {
        return [
            ...self::promptEvents($sessionId, 1, 'hello'),
            ...self::promptEvents($sessionId, 2, 'Can you create file'),
            RunEvent::forAppend($sessionId, 2, 'llm_step_completed', ['step_id' => 'two', 'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Done! Created file']]]]),
            RunEvent::forAppend($sessionId, 2, 'agent_end', ['reason' => 'completed']),
        ];
    }

    private function createUserPromptHistory(int $positionTurnNo = 3): HistoryView
    {
        return new HistoryView(
            entries: [
                new HistoryEntryView(turnNo: 1, text: 'Hello', anchor: 1),
                new HistoryEntryView(turnNo: 3, text: 'Follow-up', anchor: 3),
            ],
            selectedAnchor: $positionTurnNo,
        );
    }

    private static function pickerOpen(HistoryPickerController $controller): bool
    {
        $overlayRef = new \ReflectionProperty($controller, 'overlay');
        $overlay = $overlayRef->getValue($controller);

        return null !== $overlay && $overlay->isOpen();
    }
}

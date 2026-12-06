<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Picker;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\Tui\Editor\PromptEditor;
use Ineersa\Tui\Picker\SessionPickerController;
use Ineersa\Tui\Runtime\Contract\TuiSessionSwitchServiceInterface;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Transcript\TranscriptDisplayState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\SelectListWidget;

#[CoversClass(SessionPickerController::class)]
final class SessionPickerControllerTest extends IsolatedKernelTestCase
{
    public function testLongMultilineSessionItemsOccupyOneRow(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        foreach (range(1, 12) as $id) {
            $store->createSession('Title '.$id.' '.str_repeat("界 long\n text\t", 60));
        }
        foreach ([40, 80, 200] as $columns) {
            $harness = new VirtualTuiHarness(columns: $columns);
            $picker = new SessionPickerController($harness->tui(), $harness->screen(), $store, $this->createStub(TuiSessionSwitchServiceInterface::class));
            $picker->open();
            $list = $harness->tui()->getFocus();
            $this->assertInstanceOf(SelectListWidget::class, $list);
            $this->assertCount(11, $list->render(new RenderContext($columns, 1000)));
            $selected = $list->getSelectedItem();
            $this->assertNotNull($selected);
            $this->assertStringContainsString('#'.$selected['value'].' —', $selected['label']);
            $list->handleInput("\x1b[B");
            $this->assertCount(11, $list->render(new RenderContext($columns, 1000)));
            $picker->closePicker();
        }
    }

    #[Test]
    public function testApplySelectEffectCallsSwitchResume(): void
    {
        $switch = new class implements TuiSessionSwitchServiceInterface {
            public ?string $resumedSessionId = null;

            public function requestResume(string $sessionId): void
            {
                $this->resumedSessionId = $sessionId;
            }

            public function requestNewDraft(
                ?StartRunRequest $request = null,
                bool $temporary = false,
            ): void {
            }

            public function selectHistoryTurn(int $targetTurnNo, string $role = 'user'): void
            {
                // No-op: this test does not exercise history selection.
            }

            public function requestReload(string $sessionId): void
            {
            }
        };

        $em = $this->createStub(EntityManagerInterface::class);
        $sessionStore = new HatfieldSessionStore(
            new AppConfig(tui: new TuiConfig(theme: 'default'), logging: new LoggingConfig()),
            $em,
            dispatcher: new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));
        $controller = new SessionPickerController($this->tui(), $this->screen(), $sessionStore, $switch);

        $controller->applySelectEffect('42');

        $this->assertSame('42', $switch->resumedSessionId);
    }

    private function createTheme(): DefaultTheme
    {
        return new DefaultTheme(new ThemePalette('test'));
    }

    private function tui(): Tui
    {
        return new Tui();
    }

    private function screen(): ChatScreen
    {
        return new ChatScreen(
            $this->createTheme(),
            'test-session',
            new PromptEditor(),
            new TuiTranscriptConfig(),
            new TranscriptDisplayState(),
        );
    }
}

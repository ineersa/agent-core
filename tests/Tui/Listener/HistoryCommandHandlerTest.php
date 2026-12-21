<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\CodingAgent\Tests\Support\ExplicitSessionStoreFactory;
use Ineersa\CodingAgent\Tests\Support\SessionProviderTestFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Tui\Command\NoOp;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Editor\PromptEditor;
use Ineersa\Tui\Listener\HistoryCommandHandler;
use Ineersa\Tui\Picker\HistoryPickerController;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Tests\Support\TuiSessionSwitchServiceTrait;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Theme\TuiTheme;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Tui;

#[CoversClass(HistoryCommandHandler::class)]
final class HistoryCommandHandlerTest extends TestCase
{
    use TuiSessionSwitchServiceTrait;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = TestDirectoryIsolation::createProjectTempDir('history-command');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->directory);
        parent::tearDown();
    }

    #[Test]
    public function testHandleReturnsNoOp(): void
    {
        $picker = $this->openablePicker();
        $handler = new HistoryCommandHandler($picker);

        $command = new SlashCommand(name: 'history', args: '', originalText: '/history');
        $result = $handler->handle($command);

        $this->assertInstanceOf(NoOp::class, $result);
    }

    #[Test]
    public function testHandleOpensPickerWithHistoryData(): void
    {
        $picker = $this->openablePicker();
        $handler = new HistoryCommandHandler($picker);

        $command = new SlashCommand(name: 'history', args: '', originalText: '/history');
        $handler->handle($command);

        $this->assertTrue(self::pickerOpen($picker), 'Handler should cause picker to open');
    }

    private function openablePicker(): HistoryPickerController
    {
        $provider = SessionProviderTestFactory::history(
            ExplicitSessionStoreFactory::create($this->createStub(EntityManagerInterface::class), $this->directory),
            [
                RunEvent::forAppend('test-session', 1, 'agent_command_applied', ['kind' => 'follow_up', 'text' => 'Root turn']),
                RunEvent::forAppend('test-session', 1, 'turn_advanced', ['turn_no' => 1]),
            ],
        );

        $switcher = $this->sessionSwitch();
        $tui = new Tui();
        $screen = new ChatScreen(
            new TuiTheme(new ThemePalette('test')),
            'test-session',
            new PromptEditor(),
        );
        $screen->mount($tui);
        $state = new TuiSessionState(sessionId: 'test-session', resuming: false);
        $picker = new HistoryPickerController($tui, $screen, $state, $provider, $switcher);

        return $picker;
    }

    private static function pickerOpen(HistoryPickerController $controller): bool
    {
        $overlayRef = new \ReflectionProperty($controller, 'overlay');
        $overlay = $overlayRef->getValue($controller);

        return null !== $overlay && $overlay->isOpen();
    }
}

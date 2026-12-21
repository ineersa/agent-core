<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\Tui\Application\TuiSessionSwitchService;
use Ineersa\Tui\Command\NoOp;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\Editor\PromptEditor;
use Ineersa\Tui\Listener\ResumeSessionCommandHandler;
use Ineersa\Tui\Picker\SessionPickerController;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Tests\Support\TuiSessionSwitchServiceTrait;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemePalette;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Tui\Tui;

/**
 * Uses IsolatedKernelTestCase because HatfieldSessionStore::exists() now uses
 * concrete HatfieldSessionRepository::existsById(), and that repository is final.
 */
#[CoversClass(ResumeSessionCommandHandler::class)]
final class ResumeSessionCommandHandlerTest extends IsolatedKernelTestCase
{
    use TuiSessionSwitchServiceTrait;

    private HatfieldSessionStore $sessionStore;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var HatfieldSessionStore $sessionStore */
        $sessionStore = self::getContainer()->get(HatfieldSessionStore::class);
        $this->sessionStore = $sessionStore;
    }

    #[Test]
    public function testHandleWithValidSessionIdCallsSwitchAndReturnsNoOp(): void
    {
        $sessionId = $this->sessionStore->createSession('Test Session');
        $switch = $this->sessionSwitch();
        $handler = $this->createHandler($switch);

        $result = $handler->handle(new SlashCommand('resume', $sessionId, '/resume '.$sessionId));

        $this->assertInstanceOf(NoOp::class, $result);
        $this->assertSame($sessionId, $switch->consumePendingSwitch()?->sessionId, 'Expected requestResume() with session ID');
    }

    #[Test]
    public function testDraftCannotBeResumed(): void
    {
        $id = $this->sessionStore->createSession(draft: true);
        $switch = $this->sessionSwitch();
        $result = $this->createHandler($switch)->handle(new SlashCommand('resume', $id, '/resume '.$id));
        $this->assertInstanceOf(TranscriptMessage::class, $result);
        $this->assertSame('Session not found: '.$id, $result->text);
        $this->assertNull($switch->consumePendingSwitch());
    }

    #[Test]
    public function testHandleWithInvalidSessionIdReturnsError(): void
    {
        $switch = $this->sessionSwitch();
        $handler = $this->createHandler($switch);

        $result = $handler->handle(new SlashCommand('resume', '999', '/resume 999'));

        $this->assertInstanceOf(TranscriptMessage::class, $result);
        $this->assertStringContainsString('999', $result->text);
        $this->assertSame('error', $result->role);
        $this->assertNull($switch->consumePendingSwitch(), 'Switch should NOT be called for invalid session');
    }

    #[Test]
    public function testHandleWithMalformedSessionIdReturnsError(): void
    {
        $switch = $this->sessionSwitch();
        $handler = $this->createHandler($switch);

        $result = $handler->handle(new SlashCommand('resume', '42 extra', '/resume 42 extra'));

        $this->assertInstanceOf(TranscriptMessage::class, $result);
        $this->assertStringContainsString('42 extra', $result->text);
        $this->assertSame('error', $result->role);
        $this->assertNull($switch->consumePendingSwitch(), 'Switch should NOT be called for malformed ID');
    }

    #[Test]
    public function testHandleWithSessionIdZeroReturnsError(): void
    {
        $switch = $this->sessionSwitch();
        $handler = $this->createHandler($switch);

        $result = $handler->handle(new SlashCommand('resume', '0', '/resume 0'));

        $this->assertInstanceOf(TranscriptMessage::class, $result);
        $this->assertStringContainsString('0', $result->text);
        $this->assertSame('error', $result->role);
        $this->assertNull($switch->consumePendingSwitch(), 'Switch should NOT be called for session 0');
    }

    private function createHandler(TuiSessionSwitchService $switch): ResumeSessionCommandHandler
    {
        $pickerController = new SessionPickerController(
            new Tui(),
            new ChatScreen(
                new DefaultTheme(new ThemePalette('test')),
                'test-session',
                new PromptEditor(),
            ),
            $this->sessionStore,
            $switch,
        );

        return new ResumeSessionCommandHandler($switch, $this->sessionStore, $pickerController);
    }
}

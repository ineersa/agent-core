<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\Tui\Command\CommandMetadata;
use Ineersa\Tui\Command\NoOp;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\SlashCommandCatalog;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\Editor\PromptEditor;
use Ineersa\Tui\Listener\SessionCommandRegistrar;
use Ineersa\Tui\Runtime\Contract\TuiSessionSwitchServiceInterface;
use Ineersa\Tui\Runtime\TuiRuntimeContext;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemePalette;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Tui\Tui;

final class SessionCommandRegistrarTest extends TestCase
{
    use TuiRuntimeContextBuilderTrait;
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/hatfield-sesscmd-test-'.uniqid('', true);
        mkdir($this->tmpDir.'/.hatfield/sessions', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        parent::tearDown();
    }

    #[Test]
    public function testRegistersNewCommandWithCorrectMetadata(): void
    {
        [$catalog, $picker] = $this->buildContextAndPicker(new TuiSessionState('test-session'));
        $context = $this->buildContext(new TuiSessionState('test-session'), $picker, $catalog);

        $registrar = new SessionCommandRegistrar(new ExtensionSessionEventPublisher(new EventDispatcher(), new NullLogger()));
        $registrar->register($context);

        $this->assertTrue($catalog->has('new'));

        $meta = $catalog->getMetadata('new');
        $this->assertInstanceOf(CommandMetadata::class, $meta);
        $this->assertSame('new', $meta->name);
        $this->assertFalse($meta->acceptsArguments);
        $this->assertSame('/new', $meta->usage);
        $this->assertNotEmpty($meta->description);
    }

    #[Test]
    public function testRegistersRenameCommandWithCorrectMetadata(): void
    {
        [$catalog, $picker] = $this->buildContextAndPicker(new TuiSessionState('test-session'));
        $context = $this->buildContext(new TuiSessionState('test-session'), $picker, $catalog);

        $registrar = new SessionCommandRegistrar(new ExtensionSessionEventPublisher(new EventDispatcher(), new NullLogger()));
        $registrar->register($context);

        $this->assertTrue($catalog->has('rename'));

        $meta = $catalog->getMetadata('rename');
        $this->assertInstanceOf(CommandMetadata::class, $meta);
        $this->assertSame('rename', $meta->name);
        $this->assertTrue($meta->acceptsArguments);
        $this->assertSame('/rename [session id] [new name]', $meta->usage);
        $this->assertNotEmpty($meta->description);
    }

    #[Test]
    public function testRegistersResumeCommandWithCorrectMetadata(): void
    {
        [$catalog, $picker] = $this->buildContextAndPicker(new TuiSessionState('test-session'));
        $context = $this->buildContext(new TuiSessionState('test-session'), $picker, $catalog);

        $registrar = new SessionCommandRegistrar(new ExtensionSessionEventPublisher(new EventDispatcher(), new NullLogger()));
        $registrar->register($context);

        $this->assertTrue($catalog->has('resume'));
        $this->assertTrue($catalog->has('r'), 'Alias r should resolve to resume');

        $meta = $catalog->getMetadata('resume');
        $this->assertInstanceOf(CommandMetadata::class, $meta);
        $this->assertSame('resume', $meta->name);
        $this->assertContains('r', $meta->aliases);
        $this->assertTrue($meta->acceptsArguments);
        $this->assertSame('/resume [session id]', $meta->usage);
        $this->assertNotEmpty($meta->description);
    }

    #[Test]
    public function testCommandsAppearInHelpOutput(): void
    {
        [$catalog, $picker] = $this->buildContextAndPicker(new TuiSessionState('test-session'));
        $context = $this->buildContext(new TuiSessionState('test-session'), $picker, $catalog);

        $registrar = new SessionCommandRegistrar(new ExtensionSessionEventPublisher(new EventDispatcher(), new NullLogger()));
        $registrar->register($context);

        $result = $context->sessionServices->commandRegistry->execute(new SlashCommand('help', '', '/help'));

        $this->assertInstanceOf(TranscriptMessage::class, $result);
        $this->assertStringContainsString('/new', $result->text);
        $this->assertStringContainsString('/temporary', $result->text);
        $this->assertStringContainsString('/resume', $result->text);
        $this->assertStringContainsString('/rename', $result->text);
    }

    #[Test]
    public function testRegistersTemporaryCommandLikeNew(): void
    {
        [$catalog, $picker] = $this->buildContextAndPicker(new TuiSessionState('test-session'));
        $switch = $this->createMock(TuiSessionSwitchServiceInterface::class);
        $switch->expects($this->once())->method('requestNewDraft')->with($this->isNull(), $this->isTrue());
        $context = $this->buildContext(new TuiSessionState('test-session'), $picker, $catalog, switch: $switch);

        $registrar = new SessionCommandRegistrar(new ExtensionSessionEventPublisher(new EventDispatcher(), new NullLogger()));
        $registrar->register($context);

        $this->assertTrue($catalog->has('temporary'));
        $meta = $catalog->getMetadata('temporary');
        $this->assertInstanceOf(CommandMetadata::class, $meta);
        $this->assertSame('temporary', $meta->name);
        $this->assertFalse($meta->acceptsArguments);
        $this->assertSame('/temporary', $meta->usage);
        $this->assertNotEmpty($meta->description);

        $result = $context->sessionServices->commandRegistry->execute(new SlashCommand('temporary', '', '/temporary'));

        $this->assertInstanceOf(NoOp::class, $result);
    }

    #[Test]
    public function testNewCommandHandlerReturnsNoOp(): void
    {
        [$catalog, $picker] = $this->buildContextAndPicker(new TuiSessionState('test-session'));
        $context = $this->buildContext(new TuiSessionState('test-session'), $picker, $catalog);

        $registrar = new SessionCommandRegistrar(new ExtensionSessionEventPublisher(new EventDispatcher(), new NullLogger()));
        $registrar->register($context);

        $result = $context->sessionServices->commandRegistry->execute(new SlashCommand('new', '', '/new'));

        $this->assertInstanceOf(NoOp::class, $result);
    }

    #[Test]
    public function testRepeatRegistrationBindsHandlersWithoutThrowing(): void
    {
        [$catalog, $picker] = $this->buildContextAndPicker(new TuiSessionState('test-session'));
        $context = $this->buildContext(new TuiSessionState('test-session'), $picker, $catalog);

        $registrar = new SessionCommandRegistrar(new ExtensionSessionEventPublisher(new EventDispatcher(), new NullLogger()));

        // First session iteration
        $registrar->register($context);
        $this->assertTrue($catalog->has('new'));
        $this->assertTrue($catalog->has('resume'));
        $this->assertTrue($catalog->has('rename'));

        // Second session iteration — binds fresh handlers without throwing
        $secondContext = $this->buildContext(new TuiSessionState('test-session'), $picker, $catalog);
        $registrar->register($secondContext);
        $this->assertTrue($catalog->has('new'));

        // Verify commands still work after re-binding
        $result = $secondContext->sessionServices->commandRegistry->execute(new SlashCommand('new', '', '/new'));
        $this->assertInstanceOf(NoOp::class, $result);
    }

    private function buildContextAndPicker(TuiSessionState $state): array
    {
        return [new SlashCommandCatalog(), $this->createSessionServices(state: $state)->sessionPicker];
    }

    private function buildContext(TuiSessionState $state, $picker, SlashCommandCatalog $catalog, ?TuiSessionSwitchServiceInterface $switch = null): TuiRuntimeContext
    {
        $tui = new Tui();
        $theme = new DefaultTheme(new ThemePalette('test'));
        $promptEditor = new PromptEditor();
        $screen = new ChatScreen($theme, $state->sessionId, $promptEditor);
        $builder = $this->buildTuiContext()
            ->withTui($tui)
            ->withState($state)
            ->withScreen($screen)
            ->withSessionServices($this->createSessionServices(catalog: $catalog));
        if (null !== $switch) {
            $builder->switchService = $switch;
        }

        return $builder->build();
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iter = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iter as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }
}

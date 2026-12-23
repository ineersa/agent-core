<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\ImageToolConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\SessionsConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Tui\Command\SlashCommandCatalog;
use Ineersa\Tui\Completion\SlashCommandCompletionProvider;
use Ineersa\Tui\ImagePaste\ClipboardImageReadOutcomeEnum;
use Ineersa\Tui\ImagePaste\ClipboardImageReadResultDTO;
use Ineersa\Tui\ImagePaste\PastedImageSubmissionService;
use Ineersa\Tui\ImagePaste\PastedImageValidationService;
use Ineersa\Tui\Listener\CompletionListener;
use Ineersa\Tui\Listener\ImagePasteInputListener;
use Ineersa\Tui\Listener\SubmitListener;
use Ineersa\Tui\Runtime\TuiSessionLifecycleDispatcher;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Runtime\TuiTickDispatcher;
use Ineersa\Tui\Tests\ImagePaste\DelayedFakeClipboardImageReader;
use Ineersa\Tui\Tests\ImagePaste\FakeClipboardImageReader;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Ineersa\Tui\Transcript\TranscriptBlockFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Tui\Event\SubmitEvent;
use Symfony\Component\Tui\Event\TickEvent;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Widget\InputWidget;

#[CoversClass(ImagePasteInputListener::class)]
final class ImagePasteInputVirtualTest extends TestCase
{
    use TuiRuntimeContextBuilderTrait;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = TestDirectoryIsolation::createOsTempDir('image-paste-virtual');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tempDir);
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideCtrlVSequences(): iterable
    {
        yield 'legacy' => ["\x16"];
        yield 'kitty' => ["\x1b[118;5u"];
    }

    #[Test]
    #[DataProvider('provideCtrlVSequences')]
    public function ctrlVInsertsPlaceholderImmediatelyBeforeAsyncReadCompletes(string $sequence): void
    {
        $png = file_get_contents(__DIR__.'/../E2E/fixtures/paste-test-1x1.png');
        $this->assertNotFalse($png);
        $temp = $this->tempDir.'/paste-virtual.png';
        file_put_contents($temp, $png);

        $harness = new VirtualTuiHarness(sessionId: 'paste-virtual');
        $state = new TuiSessionState('paste-virtual');
        $ticks = new TuiTickDispatcher();
        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->withTicks($ticks)
            ->build();

        $reader = new DelayedFakeClipboardImageReader(ClipboardImageReadResultDTO::image($temp), delayPolls: 3);
        $listener = new ImagePasteInputListener(
            $reader,
            new PastedImageValidationService(new ImageToolConfig(), new TestLogger()),
            new TranscriptBlockFactory(),
            new TestLogger(),
        );
        $listener->register($context);
        $harness->startInputLoop();

        $harness->sendInput($sequence);
        $this->assertStringContainsString('[Image #1]', $harness->screen()->promptEditor()->getWidget()->getText());
        $this->assertSame(1, $state->pastedImagePasteInProgressIndex);
        $this->assertArrayNotHasKey(1, $state->pastedImagePendingByIndex);

        $this->dispatchTicks($ticks, 5);
        $this->assertArrayHasKey(1, $state->pastedImagePendingByIndex);
        $this->assertNull($state->pastedImagePasteInProgressIndex);
    }

    #[Test]
    public function secondCtrlVWhileReadingIsRejected(): void
    {
        $harness = new VirtualTuiHarness(sessionId: 'paste-dup');
        $state = new TuiSessionState('paste-dup');
        $ticks = new TuiTickDispatcher();
        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->withTicks($ticks)
            ->build();

        $reader = new DelayedFakeClipboardImageReader(
            ClipboardImageReadResultDTO::noImage('no image'),
            delayPolls: 10,
        );
        $listener = new ImagePasteInputListener(
            $reader,
            new PastedImageValidationService(new ImageToolConfig(), new TestLogger()),
            new TranscriptBlockFactory(),
            new TestLogger(),
        );
        $listener->register($context);
        $harness->startInputLoop();

        $harness->sendInput("\x16");
        $harness->sendInput("\x16");

        $plain = $harness->plainScreenText();
        $this->assertStringContainsString('Already reading', $plain);
    }

    #[Test]
    public function bracketedTextPasteStillInsertsPlainText(): void
    {
        $harness = new VirtualTuiHarness(sessionId: 'paste-bracket');
        $state = new TuiSessionState('paste-bracket');
        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->build();

        $listener = new ImagePasteInputListener(
            new FakeClipboardImageReader(ClipboardImageReadResultDTO::noImage('no image')),
            new PastedImageValidationService(new ImageToolConfig(), new TestLogger()),
            new TranscriptBlockFactory(),
            new TestLogger(),
        );
        $listener->register($context);
        $harness->startInputLoop();

        $harness->sendInput("\x1b[200~bracket_paste_ok\x1b[201~");

        $this->assertStringContainsString('bracket_paste_ok', $harness->screen()->promptEditor()->getWidget()->getText());
        $this->assertStringNotContainsString('[Image #', $harness->screen()->promptEditor()->getWidget()->getText());
    }

    #[Test]
    public function removingPlaceholderBeforePollCompletesDiscardsStagedBytes(): void
    {
        $png = file_get_contents(__DIR__.'/../E2E/fixtures/paste-test-1x1.png');
        $this->assertNotFalse($png);
        $temp = $this->tempDir.'/paste-discard.png';
        file_put_contents($temp, $png);

        $harness = new VirtualTuiHarness(sessionId: 'paste-discard');
        $state = new TuiSessionState('paste-discard');
        $ticks = new TuiTickDispatcher();
        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->withTicks($ticks)
            ->build();

        $reader = new DelayedFakeClipboardImageReader(ClipboardImageReadResultDTO::image($temp), delayPolls: 5);
        $listener = new ImagePasteInputListener(
            $reader,
            new PastedImageValidationService(new ImageToolConfig(), new TestLogger()),
            new TranscriptBlockFactory(),
            new TestLogger(),
        );
        $listener->register($context);
        $harness->startInputLoop();

        $harness->sendInput("\x16");
        $harness->screen()->promptEditor()->getWidget()->setText('');
        $this->dispatchTicks($ticks, 8);

        $this->assertArrayNotHasKey(1, $state->pastedImagePendingByIndex);
        $this->assertNull($state->pastedImagePasteInProgressIndex);
    }

    /** @return iterable<string, array{string}> */
    public static function provideFailedImageReads(): iterable
    {
        yield 'no image in the clipboard' => ['no-image'];
        yield 'image without a file' => ['no-path'];
        yield 'invalid image' => ['invalid'];
    }

    #[Test]
    #[DataProvider('provideFailedImageReads')]
    public function removingAFailedPlaceholderLeavesTheCursorAtTheEnd(string $failure): void
    {
        $invalid = $this->tempDir.'/invalid.png';
        file_put_contents($invalid, 'not an image');
        $result = match ($failure) {
            'no-image' => ClipboardImageReadResultDTO::noImage('no image'),
            'no-path' => new ClipboardImageReadResultDTO(ClipboardImageReadOutcomeEnum::Image),
            default => ClipboardImageReadResultDTO::image($invalid),
        };

        $harness = new VirtualTuiHarness(sessionId: 'paste-cursor');
        $state = new TuiSessionState('paste-cursor');
        $state->nextPastedImageIndex = 2;
        $ticks = new TuiTickDispatcher();
        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->withTicks($ticks)
            ->build();
        $listener = new ImagePasteInputListener(
            new FakeClipboardImageReader($result),
            new PastedImageValidationService(new ImageToolConfig(), new TestLogger()),
            new TranscriptBlockFactory(),
            new TestLogger(),
        );
        $listener->register($context);
        $harness->startInputLoop();
        try {
            $pasted = implode("\n", range(1, 12));
            $harness->sendInput("\x1b[200~".$pasted."\x1b[201~");
            $harness->sendInput(' [Image #1] fix this ');
            $harness->sendInput("\x16");
            $editor = $harness->screen()->promptEditor()->getWidget();
            $this->assertSame($pasted.' [Image #1] fix this [Image #2]', $editor->getText());

            $this->dispatchTicks($ticks, 1);
            $harness->sendInput('X');

            $this->assertSame($pasted.' [Image #1] fix this X', $editor->getText());
        } finally {
            $harness->stopInputLoop();
        }
    }

    #[Test]
    public function inFlightSubmitIsBlockedWhilePlaceholderRemains(): void
    {
        $state = new TuiSessionState('paste-submit-block');
        $state->pastedImagePasteInProgressIndex = 1;
        $text = '[Image #1] describe';

        $harness = new VirtualTuiHarness(sessionId: 'paste-submit-block');
        $screen = $harness->screen();
        $blockFactory = new TranscriptBlockFactory();

        $method = new \ReflectionMethod(SubmitListener::class, 'promotePastedImagesInPrompt');
        $result = $method->invoke(
            null,
            $text,
            $state,
            $screen,
            $blockFactory,
            new HatfieldSessionStore(
                new AppConfig(
                    tui: new TuiConfig(theme: 'default'),
                    logging: new LoggingConfig(),
                    sessions: new SessionsConfig(),
                    cwd: $this->tempDir,
                ),
                $this->createStub(EntityManagerInterface::class),
                new EventDispatcher(), lockFactory: new LockFactory(new FlockStore())),
            new PastedImageSubmissionService(
                new PastedImageValidationService(new ImageToolConfig(), new TestLogger()),
                new HatfieldSessionStore(
                    new AppConfig(
                        tui: new TuiConfig(theme: 'default'),
                        logging: new LoggingConfig(),
                        sessions: new SessionsConfig(),
                        cwd: $this->tempDir,
                    ),
                    $this->createStub(EntityManagerInterface::class),
                    new EventDispatcher(), lockFactory: new LockFactory(new FlockStore())),
                new AppConfig(
                    tui: new TuiConfig(theme: 'default'),
                    logging: new LoggingConfig(),
                    sessions: new SessionsConfig(),
                    cwd: $this->tempDir,
                ),
                new TranscriptBlockFactory(),
                new TestLogger(),
            ),
            new TestLogger(),
            new TuiSessionLifecycleDispatcher(),
        );

        $this->assertNull($result);
        $plain = $harness->plainScreenText();
        $this->assertStringContainsString('still being read', $plain);
    }

    #[Test]
    public function bracketedImagePathStagesOwnedCopyAndPreservesSource(): void
    {
        $privateDirectory = $this->tempDir.'/private';
        mkdir($privateDirectory, 0700);
        $source = $privateDirectory.'/image with spaces.png';
        $original = file_get_contents(__DIR__.'/../E2E/fixtures/paste-test-1x1.png');
        $this->assertNotFalse($original);
        $previousUmask = umask(0022);
        $staged = null;
        $harness = null;
        try {
            file_put_contents($source, $original);
            chmod($source, 0644);
            $this->assertSame(0700, fileperms($privateDirectory) & 0777);
            $this->assertSame(0644, fileperms($source) & 0777);
            [$harness, $state] = $this->pathPasteHarness();
            $harness->sendInput("\x1b[200~  ".$source);
            $this->assertSame([], $state->pastedImagePendingByIndex);
            $harness->sendInput(" \n\x1b[201~");
            $this->assertSame('[Image #1]', $harness->screen()->promptEditor()->getWidget()->getText());
            $staged = $state->pastedImagePendingByIndex[1]->stagedPath;
            $this->assertNotSame($source, $staged);
            $this->assertFileEquals($source, $staged);
            $this->assertSame(0600, fileperms($staged) & 0777);
            // Pending cleanup owns the staged copy, never the pasted source.
            unlink($staged);
            $this->assertFileExists($source);
            $this->assertSame($original, file_get_contents($source));
            $this->assertSame(0644, fileperms($source) & 0777);
        } finally {
            umask($previousUmask);
            $harness?->stopInputLoop();
            if (null !== $staged && is_file($staged)) {
                unlink($staged);
            }
        }
    }

    #[Test]
    public function bracketedPasteClosesCompletionBeforeImageListenerConsumesIt(): void
    {
        [$harness, $state] = $this->pathPasteHarness();
        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->build();
        (new CompletionListener(new SlashCommandCompletionProvider(new SlashCommandCatalog())))->register($context);
        $submitted = null;
        $harness->screen()->editorWidget()->onSubmit(static function (SubmitEvent $event) use (&$submitted): void {
            $submitted = $event->getValue();
        });

        try {
            $harness->sendInput('/');
            $harness->sendInput('h');
            $harness->sendInput('e');
            $this->assertStringContainsString('Completions — arrows move', $harness->plainScreenText());
            $this->assertStringContainsString('/help', $harness->plainScreenText());
            $harness->sendInput("\x1b[200~lp\x1b[201~");
            $this->assertSame('/help', $harness->screen()->promptEditor()->getWidget()->getText());
            $this->assertStringNotContainsString('Completions — arrows move', $harness->plainScreenText());
            $harness->sendInput("\r");
            $this->assertSame('/help', $submitted);
        } finally {
            $harness->stopInputLoop();
        }
    }

    #[Test]
    public function ordinaryBracketedPastesRemainText(): void
    {
        $nonImage = $this->tempDir.'/not-image.png';
        file_put_contents($nonImage, 'ordinary text');
        foreach (['ordinary text', $nonImage, $this->tempDir.'/missing.png', 'prefix '.$nonImage] as $text) {
            [$harness, $state] = $this->pathPasteHarness();
            $harness->sendInput("\x1b[200~".$text."\x1b[201~");
            $this->assertSame($text, $harness->screen()->promptEditor()->getWidget()->getText());
            $this->assertSame([], $state->pastedImagePendingByIndex);
        }
        $this->assertFileExists($nonImage);
    }

    #[Test]
    public function ordinaryPasteRequestsRenderedFrameWithoutForcedRender(): void
    {
        [$harness] = $this->pathPasteHarness();
        try {
            $harness->tui()->processRender();
            $harness->sendInput("\x1b[200~visible plain paste\x1b[201~");
            // Read the actual output; plainScreenText() would force a render and mask regressions.
            $buffer = new ScreenBuffer(width: $harness->terminal()->getColumns(), height: $harness->terminal()->getRows());
            $buffer->write($harness->terminal()->getOutput());
            $this->assertStringContainsString('visible plain paste', $buffer->getScreen());
            $harness->sendInput("\x1b[200~ more\x1b[201~ trailing");
            $buffer->write($harness->terminal()->consumeOutput());
            $this->assertStringContainsString('visible plain paste more trailing', $buffer->getScreen());
        } finally {
            $harness->stopInputLoop();
        }
    }

    #[Test]
    public function imagePathPasteRoutesToOtherFocusedWidget(): void
    {
        $source = $this->tempDir.'/focused-image.png';
        copy(__DIR__.'/../E2E/fixtures/paste-test-1x1.png', $source);
        [$harness, $state] = $this->pathPasteHarness();
        $other = new InputWidget();
        $harness->tui()->getFocusManager()->setFocus($other);
        try {
            $harness->sendInput("\x1b[200~".$source."\x1b[201~");
            $this->assertSame($source, $other->getValue());
            $this->assertSame('', $harness->screen()->promptEditor()->getWidget()->getText());
            $this->assertSame([], $state->pastedImagePendingByIndex);
            $this->assertSame(1, $state->nextPastedImageIndex);
            $this->assertFileExists($source);
        } finally {
            $harness->stopInputLoop();
        }
    }

    #[Test]
    public function oversizedImagePathShowsValidationErrorWithoutDeletingSource(): void
    {
        $source = $this->tempDir.'/large.png';
        copy(__DIR__.'/../E2E/fixtures/paste-test-1x1.png', $source);
        [$harness, $state] = $this->pathPasteHarness(new ImageToolConfig(maxBytes: 1));
        $harness->sendInput("\x1b[200~".$source."\x1b[201~");
        $this->assertSame([], $state->pastedImagePendingByIndex);
        $this->assertSame('', $harness->screen()->promptEditor()->getWidget()->getText());
        $this->assertStringContainsString('exceeds maximum size', $harness->plainScreenText());
        $this->assertFileExists($source);
    }

    #[Test]
    public function damagedSupportedImageShowsValidationErrorAndPreservesSource(): void
    {
        $source = $this->tempDir.'/damaged.gif';
        file_put_contents($source, 'GIF89a');
        [$harness, $state] = $this->pathPasteHarness();
        $harness->sendInput("\x1b[200~".$source."\x1b[201~");
        $this->assertSame([], $state->pastedImagePendingByIndex);
        $this->assertSame('', $harness->screen()->promptEditor()->getWidget()->getText());
        $this->assertStringContainsString('Failed to read pasted image dimensions', $harness->plainScreenText());
        $this->assertSame('GIF89a', file_get_contents($source));
    }

    /** @return array{VirtualTuiHarness, TuiSessionState} */
    private function pathPasteHarness(?ImageToolConfig $config = null): array
    {
        $harness = new VirtualTuiHarness(sessionId: 'path-paste');
        $state = new TuiSessionState('path-paste');
        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->build();
        $listener = new ImagePasteInputListener(
            new FakeClipboardImageReader(ClipboardImageReadResultDTO::noImage('no image')),
            new PastedImageValidationService($config ?? new ImageToolConfig(), new TestLogger()),
            new TranscriptBlockFactory(),
            new TestLogger(),
        );
        $listener->register($context);
        $harness->startInputLoop();

        return [$harness, $state];
    }

    private function dispatchTicks(TuiTickDispatcher $ticks, int $count): void
    {
        $ref = new \ReflectionClass($ticks);
        $prop = $ref->getProperty('handlers');
        $handlers = $prop->getValue($ticks);
        $event = new TickEvent();
        for ($i = 0; $i < $count; ++$i) {
            foreach ($handlers as $handler) {
                $handler($event);
            }
        }
    }
}

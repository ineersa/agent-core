<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Ineersa\Tui\Command\NoOp;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\SlashCommandCatalog;
use Ineersa\Tui\Command\SlashCommandRegistry;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\Listener\BuiltInSlashCommandBinder;
use Ineersa\Tui\Runtime\TuiRuntimeContext;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(BuiltInSlashCommandBinder::class)]
final class BuiltInSlashCommandBinderTest extends TestCase
{
    use TuiRuntimeContextBuilderTrait;

    private const array SESSION_COMMANDS = [
        'agents-live', 'agents-main', 'bg', 'compact', 'copy', 'export', 'history', 'hotkeys', 'mcp',
        'new', 'reload', 'rename', 'repair', 'resume', 'settings-show', 'temporary', 'usage',
    ];

    #[Test]
    public function bindsFreshSessionHandlersOnEveryRegistration(): void
    {
        $binder = $this->builtInSlashCommandBinder();
        $first = $this->context('first');
        $second = $this->context('second');

        $binder->register($first);
        $binder->register($second);
        $binder->register($second);

        $firstHandlers = self::handlers($first->sessionServices->commandRegistry);
        $secondHandlers = self::handlers($second->sessionServices->commandRegistry);
        $names = array_keys($firstHandlers);
        sort($names);
        $this->assertSame(self::SESSION_COMMANDS, $names);
        foreach (self::SESSION_COMMANDS as $name) {
            if ('settings-show' === $name) {
                // Process-owned and stateless: every session shares the one service.
                $this->assertSame($firstHandlers[$name], $secondHandlers[$name]);
                continue;
            }
            $this->assertNotSame($firstHandlers[$name], $secondHandlers[$name], $name);
        }
    }

    #[Test]
    public function boundHandlersAnswerThroughNamesAndAliases(): void
    {
        $context = $this->context('aliases');
        $this->builtInSlashCommandBinder()->register($context);
        $registry = $context->sessionServices->commandRegistry;

        $compact = $registry->execute(new SlashCommand('cmp', '', '/cmp'));
        $this->assertInstanceOf(TranscriptMessage::class, $compact);
        $this->assertSame('No active session to compact.', $compact->text);

        $copy = $registry->execute(new SlashCommand('cp', '', '/cp'));
        $this->assertInstanceOf(TranscriptMessage::class, $copy);
        $this->assertStringContainsString('Nothing to copy', $copy->text);
        $this->assertSame('muted', $copy->style);

        $this->assertInstanceOf(NoOp::class, $registry->execute(new SlashCommand('new', '', '/new')));
        $this->assertInstanceOf(NoOp::class, $registry->execute(new SlashCommand('temporary', '', '/temporary')));
    }

    private function context(string $sessionId): TuiRuntimeContext
    {
        $harness = new VirtualTuiHarness(sessionId: $sessionId);

        return $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState(new TuiSessionState($sessionId))
            ->withScreen($harness->screen())
            ->withSessionServices($this->createSessionServices(catalog: new SlashCommandCatalog()))
            ->build();
    }

    /**
     * @return array<string, object>
     */
    private static function handlers(SlashCommandRegistry $registry): array
    {
        /** @var array<string, object> $handlers */
        $handlers = (new \ReflectionProperty($registry, 'handlers'))->getValue($registry);

        return $handlers;
    }
}

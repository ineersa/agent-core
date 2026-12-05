<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI;

use Ineersa\CodingAgent\CLI\ReloadArgvBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Relaunch argv reconstruction for /reload: one-shot --prompt is dropped,
 * model/reasoning are dropped when resuming so the current session selection
 * is not overwritten by stale launch argv after picker/Ctrl+P changes, stale
 * --resume is replaced by the current session id, and the persistent launch
 * policy is otherwise preserved untouched.
 */
#[CoversClass(ReloadArgvBuilder::class)]
final class ReloadArgvBuilderTest extends TestCase
{
    #[Test]
    public function testKeepsScriptNameAndPersistentPolicyOnResume(): void
    {
        $argv = ['/usr/bin/php', 'bin/console', 'agent', '--model=deepseek/deepseek-v4-pro', '--reasoning=high', '--transport=process', '--tools-excluded=bash', '--cwd=/work'];

        $result = ReloadArgvBuilder::build($argv, '7');

        $this->assertSame('/usr/bin/php', $result[0]);
        $this->assertSame([
            '/usr/bin/php',
            'bin/console',
            'agent',
            '--transport=process',
            '--tools-excluded=bash',
            '--cwd=/work',
            '--resume=7',
        ], $result);
    }

    #[Test]
    public function testDropsModelAndReasoningWhenResumingInAllForms(): void
    {
        $this->assertSame(
            ['php', 'bin/console', 'agent', '--resume=7'],
            ReloadArgvBuilder::build(['php', 'bin/console', 'agent', '--model=deepseek/deepseek-v4-pro', '--reasoning=high'], '7'),
        );
        $this->assertSame(
            ['php', 'bin/console', 'agent', '--resume=7'],
            ReloadArgvBuilder::build(['php', 'bin/console', 'agent', '--model', 'deepseek/deepseek-v4-pro', '--reasoning', 'high'], '7'),
        );
    }

    #[Test]
    public function testKeepsModelAndReasoningForFreshDraftRelaunch(): void
    {
        $this->assertSame(
            ['php', 'bin/console', 'agent', '--model=deepseek/deepseek-v4-pro', '--reasoning=high'],
            ReloadArgvBuilder::build(['php', 'bin/console', 'agent', '--model=deepseek/deepseek-v4-pro', '--reasoning=high', '--prompt=hi'], ''),
        );
    }

    #[Test]
    public function testDropsOneShotPromptInAllForms(): void
    {
        $this->assertSame(
            ['php', 'bin/console', 'agent', '--resume=7'],
            ReloadArgvBuilder::build(['php', 'bin/console', 'agent', '--prompt=hello'], '7'),
        );
        $this->assertSame(
            ['php', 'bin/console', 'agent', '--resume=7'],
            ReloadArgvBuilder::build(['php', 'bin/console', 'agent', '--prompt', 'hello'], '7'),
        );
    }

    #[Test]
    public function testStaleResumeIsReplaced(): void
    {
        $this->assertSame(
            ['php', 'bin/console', 'agent', '--resume=9'],
            ReloadArgvBuilder::build(['php', 'bin/console', 'agent', '--resume=3'], '9'),
        );
        $this->assertSame(
            ['php', 'bin/console', 'agent', '--resume=9'],
            ReloadArgvBuilder::build(['php', 'bin/console', 'agent', '--resume', '3'], '9'),
        );
        $this->assertSame(
            ['php', 'bin/console', 'agent', '--resume=9'],
            ReloadArgvBuilder::build(['php', 'bin/console', 'agent', '--resume=3', '--resume=4'], '9'),
        );
    }

    #[Test]
    public function testEmptySessionIdOmitsResumeFlag(): void
    {
        $this->assertSame(
            ['php', 'bin/console', 'agent'],
            ReloadArgvBuilder::build(['php', 'bin/console', 'agent', '--prompt=hi'], ''),
        );
    }

    #[Test]
    public function testDropsTemporaryInEveryFormForResumeAndDraft(): void
    {
        // --temporary is refused together with --resume, and applies only to the
        // session a launch starts, never to one chosen since with /new or /resume.
        $this->assertSame(
            ['php', 'bin/console', 'agent', '--resume=7'],
            ReloadArgvBuilder::build(['php', 'bin/console', 'agent', '--temporary'], '7'),
        );
        $this->assertSame(
            ['php', 'bin/console', 'agent'],
            ReloadArgvBuilder::build(['php', 'bin/console', 'agent', '--temporary=1'], ''),
        );
        $this->assertSame(
            ['php', 'bin/console', 'agent'],
            ReloadArgvBuilder::build(['php', 'bin/console', 'agent', '--no-temporary'], ''),
        );
    }
}

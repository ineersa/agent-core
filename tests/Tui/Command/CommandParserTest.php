<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Command;

use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Tui\Command\CommandParser;
use Ineersa\Tui\Command\NormalPromptCommand;
use Ineersa\Tui\Command\ShellCommand;
use Ineersa\Tui\Command\SlashCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CommandParser::class)]
final class CommandParserTest extends TestCase
{
    private CommandParser $parser;

    protected function setUp(): void
    {
        $this->parser = new CommandParser();
    }

    // ─── NormalPrompt cases ────────────────────────────────────────────

    public function testEmptyStringReturnsNormalPrompt(): void
    {
        $result = $this->parser->parse('');

        $this->assertInstanceOf(NormalPromptCommand::class, $result);
    }

    public function testWhitespaceOnlyReturnsNormalPrompt(): void
    {
        $result = $this->parser->parse('   ');

        $this->assertInstanceOf(NormalPromptCommand::class, $result);
    }

    public function testNormalTextReturnsNormalPrompt(): void
    {
        $result = $this->parser->parse('hello world');

        $this->assertInstanceOf(NormalPromptCommand::class, $result);
    }

    public function testExistingAbsolutePathsReturnNormalPrompts(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('test-command-paths');
        try {
            $this->assertSame($directory, realpath($directory));
            $file = $directory.'/example.txt';
            $spacedFile = $directory.'/file with spaces.txt';
            file_put_contents($file, 'example');
            file_put_contents($spacedFile, 'example');

            foreach ([$directory, $directory.'/', $file, $spacedFile] as $path) {
                $this->assertInstanceOf(NormalPromptCommand::class, $this->parser->parse($path));
            }
            foreach ([$directory, $file] as $path) {
                $this->assertInstanceOf(NormalPromptCommand::class, $this->parser->parse($path.' please inspect this'));
                $this->assertInstanceOf(NormalPromptCommand::class, $this->parser->parse('  '.$path."\nplease inspect this  "));
            }
        } finally {
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    public function testMissingAbsolutePathStillUsesSlashCommandParsing(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('test-command-paths');
        try {
            $path = $directory.'/missing';
            $result = $this->parser->parse($path.' details');

            $this->assertInstanceOf(SlashCommand::class, $result);
            // Command names are lower-cased; the system temporary path may not be.
            $this->assertSame(strtolower(substr($path, 1)), $result->name);
            $this->assertSame('details', $result->args);
        } finally {
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    // ─── SlashCommand cases ────────────────────────────────────────────

    public function testSlashHelpReturnsSlashCommand(): void
    {
        $result = $this->parser->parse('/help');

        $this->assertInstanceOf(SlashCommand::class, $result);
        $this->assertSame('help', $result->name);
        $this->assertSame('', $result->args);
        $this->assertSame('/help', $result->originalText);
    }

    public function testSlashHelpWithArgs(): void
    {
        $result = $this->parser->parse('/help me please');

        $this->assertInstanceOf(SlashCommand::class, $result);
        $this->assertSame('help', $result->name);
        $this->assertSame('me please', $result->args);
        $this->assertSame('/help me please', $result->originalText);
    }

    public function testSlashExit(): void
    {
        $result = $this->parser->parse('/exit');

        $this->assertInstanceOf(SlashCommand::class, $result);
        $this->assertSame('exit', $result->name);
        $this->assertSame('', $result->args);
    }

    public function testSlashAloneReturnsNormalPrompt(): void
    {
        $result = $this->parser->parse('/');

        $this->assertInstanceOf(NormalPromptCommand::class, $result);
    }

    public function testDoubleSlashEscapedReturnsNormalPrompt(): void
    {
        $result = $this->parser->parse('//escaped');

        $this->assertInstanceOf(NormalPromptCommand::class, $result);
    }

    public function testSlashCommandNameIsLowercased(): void
    {
        $result = $this->parser->parse('/HeLp');

        $this->assertInstanceOf(SlashCommand::class, $result);
        $this->assertSame('help', $result->name);
    }

    public function testSlashCommandWithLeadingWhitespace(): void
    {
        $result = $this->parser->parse('  /help  ');

        $this->assertInstanceOf(SlashCommand::class, $result);
        $this->assertSame('help', $result->name);
        $this->assertSame('', $result->args);
        $this->assertSame('/help', $result->originalText);
    }

    public function testSlashCommandArgsPreserveInternalWhitespace(): void
    {
        $result = $this->parser->parse('/search  foo   bar');

        $this->assertInstanceOf(SlashCommand::class, $result);
        $this->assertSame('search', $result->name);
        $this->assertSame('foo   bar', $result->args);
    }

    public function testSlashCommandWithUnderscoreName(): void
    {
        $result = $this->parser->parse('/my_command arg');

        $this->assertInstanceOf(SlashCommand::class, $result);
        $this->assertSame('my_command', $result->name);
        $this->assertSame('arg', $result->args);
    }

    public function testSlashCommandWithNumericName(): void
    {
        $result = $this->parser->parse('/123cmd');

        $this->assertInstanceOf(SlashCommand::class, $result);
        $this->assertSame('123cmd', $result->name);
    }

    public function testSlashSkillColonName(): void
    {
        $result = $this->parser->parse('/skill:datadog-logs focus');

        $this->assertInstanceOf(SlashCommand::class, $result);
        $this->assertSame('skill:datadog-logs', $result->name);
        $this->assertSame('focus', $result->args);
        $this->assertSame('/skill:datadog-logs focus', $result->originalText);
    }

    // ─── ShellCommand cases ─────────────────────────────────────────────

    public function testShellSingleExclamation(): void
    {
        $result = $this->parser->parse('!ls -la');

        $this->assertInstanceOf(ShellCommand::class, $result);
        $this->assertSame('ls -la', $result->command);
        $this->assertSame('!ls -la', $result->originalText);
    }

    public function testShellDoubleExclamationStillParsedForRouting(): void
    {
        // Parser still recognizes !! so the router can produce a clear
        // unsupported-command message. Must not be silently executed.
        $result = $this->parser->parse('!!secret cmd');

        $this->assertInstanceOf(ShellCommand::class, $result);
        $this->assertSame('secret cmd', $result->command);
        $this->assertSame('!!secret cmd', $result->originalText);
    }

    public function testShellCommandWithLeadingWhitespace(): void
    {
        $result = $this->parser->parse('  !ls  ');

        $this->assertInstanceOf(ShellCommand::class, $result);
        $this->assertSame('ls', $result->command);
        $this->assertSame('!ls', $result->originalText);
    }

    public function testShellDoubleExclamationWithWhitespace(): void
    {
        $result = $this->parser->parse('  !!hidden  ');

        $this->assertInstanceOf(ShellCommand::class, $result);
        $this->assertSame('hidden', $result->command);
        $this->assertSame('!!hidden', $result->originalText);
    }

    // ─── Multiline / edge cases ─────────────────────────────────────────

    public function testMultilineWithSlashInMiddleIsNormalPrompt(): void
    {
        $result = $this->parser->parse("hello\n/world");

        $this->assertInstanceOf(NormalPromptCommand::class, $result);
    }

    public function testMultilineWithExclamationInMiddleIsNormalPrompt(): void
    {
        $result = $this->parser->parse("hello\n!world");

        $this->assertInstanceOf(NormalPromptCommand::class, $result);
    }
}

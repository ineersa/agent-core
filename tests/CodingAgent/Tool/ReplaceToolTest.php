<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\Tool\Support\ToolValidationHarness;
use Ineersa\CodingAgent\Tool\Arguments\ReplaceArgumentsDTO;
use Ineersa\CodingAgent\Tool\Edit\EditLockDiagnosticsService;
use Ineersa\CodingAgent\Tool\Edit\PatchApplier;
use Ineersa\CodingAgent\Tool\Edit\PatchFailureFormatter;
use Ineersa\CodingAgent\Tool\ReplaceTool;
use Ineersa\CodingAgent\Tool\ToolRuntime;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Clock\MockClock;

/**
 * @covers \Ineersa\CodingAgent\Tool\ReplaceTool
 * @covers \Ineersa\CodingAgent\Tool\Edit\PatchApplier
 */
final class ReplaceToolTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = TestDirectoryIsolation::createOsTempDir('hatfield_replace_test');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
    }

    public function testReplaceChangesTheSingleExactMatch(): void
    {
        $path = $this->file("a\nreturn 1;\nb\n");

        $result = ($this->tool(false))(new ReplaceArgumentsDTO($path, 'return 1;', "return 2;\n// two"));

        $this->assertSame("a\nreturn 2;\n// two\nb\n", file_get_contents($path));
        $this->assertSame(['replacements' => 1, 'lines' => [2]], $result->structuredContent);
        $this->assertFalse($result->isError);
    }

    public function testReplaceRefusesSeveralMatchesWithTheirLinesAndLeavesTheFile(): void
    {
        $content = "x = 1\ny\nx = 1\n";
        $path = $this->file($content);

        try {
            ($this->tool(false))(new ReplaceArgumentsDTO($path, 'x = 1', 'x = 2'));
            $this->fail('Expected ToolCallException');
        } catch (ToolCallException $exception) {
            $this->assertStringContainsString('found 2 times', $exception->getMessage());
            $this->assertStringContainsString('(lines 1, 3)', $exception->getMessage());
        }
        $this->assertSame($content, file_get_contents($path));
    }

    public function testOverlappingMatchesAreNotUniqueButReplaceAllReplacesWhatStrReplaceDoes(): void
    {
        $content = "foo\nfoo\nfoo\n";
        $path = $this->file($content);
        try {
            ($this->tool(false))(new ReplaceArgumentsDTO($path, "foo\nfoo\n", "bar\n"));
            $this->fail('Expected ToolCallException');
        } catch (ToolCallException $exception) {
            $this->assertStringContainsString('found 2 times', $exception->getMessage());
            $this->assertStringContainsString('(lines 1, 2)', $exception->getMessage());
        }
        $this->assertSame($content, file_get_contents($path));

        $result = ($this->tool(true))(new ReplaceArgumentsDTO($path, "foo\nfoo\n", "bar\n"));

        $this->assertSame("bar\nfoo\n", file_get_contents($path));
        $this->assertSame(['replacements' => 1, 'lines' => [1]], $result->structuredContent);
    }

    public function testBothRefuseAMissingTextAndLeaveTheFile(): void
    {
        foreach ([false, true] as $all) {
            $content = "line\r\nother\n";
            $path = $this->file($content);
            try {
                // Line endings must match exactly: "\n" does not match "\r\n".
                ($this->tool($all))(new ReplaceArgumentsDTO($path, "line\nother", 'x'));
                $this->fail('Expected ToolCallException');
            } catch (ToolCallException $exception) {
                $this->assertStringContainsString('was not found', $exception->getMessage());
            }
            $this->assertSame($content, file_get_contents($path));
        }
    }

    public function testReplaceAllChangesEveryMatchAndReportsUpdatedLines(): void
    {
        $path = $this->file("foo\nfoo foo\nbar\n");

        $result = ($this->tool(true))(new ReplaceArgumentsDTO($path, 'foo', "baz\nqux"));

        $this->assertSame("baz\nqux\nbaz\nqux baz\nqux\nbar\n", file_get_contents($path));
        $this->assertSame(['replacements' => 3, 'lines' => [1, 3, 4]], $result->structuredContent);
        $this->assertSame('replace_all', $result->toolName);
    }

    public function testValidationRefusesEmptyTextOrMissingFileBeforeTouchingTheFile(): void
    {
        $path = $this->file("same\n");
        $toolbox = ToolValidationHarness::toolbox($this->tool(false));

        $empty = (string) $toolbox->execute(new ToolCall('c1', 'replace', ['path' => $path, 'old' => '', 'new' => 'x']))->getResult();
        $missing = (string) $toolbox->execute(new ToolCall('c3', 'replace', ['path' => $this->tmpDir.'/none.txt', 'old' => 'a', 'new' => 'b']))->getResult();

        $this->assertStringContainsString('must not be empty', $empty);
        $this->assertStringContainsString('does not exist or is not readable', $missing);
        $this->assertSame("same\n", file_get_contents($path));
    }

    public function testIdenticalTextSucceedsWithoutChangingTheFile(): void
    {
        $path = $this->file("same\nsame\n");

        $one = ($this->tool(false))(new ReplaceArgumentsDTO($path, "same\nsame", "same\nsame"));
        $all = ($this->tool(true))(new ReplaceArgumentsDTO($path, 'same', 'same'));

        $this->assertSame("same\nsame\n", file_get_contents($path));
        $this->assertSame(['replacements' => 1, 'lines' => [1]], $one->structuredContent);
        $this->assertSame(\sprintf('No changes made: "old" and "new" are identical (1 occurrence(s) in %s at line(s) 1).', $path), $one->content[0]['text']);
        $this->assertSame(['replacements' => 2, 'lines' => [1, 2]], $all->structuredContent);
        $this->assertStringStartsWith('No changes made', $all->content[0]['text']);
    }

    public function testIdenticalTextThatIsNotFoundStillFails(): void
    {
        $path = $this->file("same\n");

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('The text to replace was not found');
        ($this->tool(false))(new ReplaceArgumentsDTO($path, 'other', 'other'));
    }

    public function testDefinitionsAreScriptOnlyWithRuntimeDeclarations(): void
    {
        $replace = $this->tool(false)->definition();
        $all = $this->tool(true)->definition();

        $this->assertSame(['replace', 'replace_all'], [$replace->name, $all->name]);
        $this->assertTrue($replace->scriptOnly && $all->scriptOnly);
        $this->assertSame('', $replace->promptLine);
        $this->assertStringEndsWith('function replace(string $path, string $old, string $new)', (string) $replace->runtimeDefinition);
        $this->assertStringEndsWith('function replace_all(string $path, string $old, string $new)', (string) $all->runtimeDefinition);
    }

    private function tool(bool $all): ReplaceTool
    {
        $accessor = new StackToolExecutionContextAccessor();

        return new ReplaceTool(
            new ToolRuntime($accessor),
            new PatchApplier(new MockClock(), new EditLockDiagnosticsService(new TestLogger(), $accessor), new PatchFailureFormatter()),
            $accessor,
            $all,
        );
    }

    private function file(string $content): string
    {
        $path = $this->tmpDir.'/'.bin2hex(random_bytes(4)).'.txt';
        file_put_contents($path, $content);

        return $path;
    }
}

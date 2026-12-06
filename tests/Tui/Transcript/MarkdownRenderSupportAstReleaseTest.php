<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Transcript;

use Ineersa\Tui\Transcript\MarkdownRenderSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Widget-owned parsers must release Markdown ASTs when widgets are evicted.
 *
 * MarkdownParser keeps the last document in closedBlockParsers until the next
 * parse. Sharing one parser across widgets would pin evicted ASTs for the
 * factory lifetime. The production probe keeps the factory, drops the widget,
 * collects cycles, and asserts the Document is unreachable without parsing
 * again. The shared-parser counterfactual keeps the parser and must stay alive.
 *
 * Runs under XDEBUG_MODE=off in a child process: debugger retainers can keep
 * observed objects alive and make WeakReference proofs environment-dependent.
 */
final class MarkdownRenderSupportAstReleaseTest extends TestCase
{
    #[DataProvider('boundaries')]
    public function testOnlyBlocksBeforeTheLastAreStable(string $text, int $line): void
    {
        $this->assertSame($line, (new MarkdownRenderSupport())->stableEndLine($text));
    }

    public function testIncompleteOrderedMarkerDoesNotCloseTheList(): void
    {
        $support = new MarkdownRenderSupport();
        $this->assertSame(1, $support->stableEndLine("Intro\n\n1.     alpha()\n2"));
    }

    #[DataProvider('boundaries')]
    public function testTailParsingKeepsWholeDocumentBoundaries(string $text, int $line): void
    {
        $support = new MarkdownRenderSupport();
        $boundary = 0;
        for ($length = 1; $length <= \strlen($text); ++$length) {
            $source = substr($text, 0, $length);
            $tail = implode("\n", \array_slice(explode("\n", $source), $boundary));
            $next = $boundary + $support->stableEndLine($tail);
            $this->assertSame(max($boundary, $support->stableEndLine($source)), $next, $source);
            $boundary = $next;
        }
        $this->assertSame($line, $boundary);
    }

    public static function boundaries(): iterable
    {
        yield 'partial paragraph' => ['Partial', 0];
        yield 'blank line alone' => ["First\n\n", 0];
        yield 'unfinished next paragraph' => ["First\n\nSecond", 0];
        yield 'next paragraph' => ["First\n\nSecond\n", 1];
        yield 'open fence' => ["First\n\n```php\ncode\n\nmore", 1];
        yield 'closed last fence' => ["First\n\n```php\ncode\n```\n", 1];
        yield 'fence followed by paragraph' => ["First\n\n```php\ncode\n```\n\nNext\n", 5];
        yield 'growing list' => ["First\n\n- one\n- two\n  - nested", 1];
        yield 'finished list' => ["First\n\n- one\n- two\n\nNext\n", 4];
        yield 'growing table' => ["First\n\n| a | b |\n|---|---|\n| x | longer cell |", 1];
        yield 'finished table' => ["First\n\n| a | b |\n|---|---|\n| x | longer cell |\n\nNext\n", 5];
        yield 'nested quote' => ["First\n\n> quoted\n>\n> - nested", 1];
        yield 'finished quote' => ["First\n\n> quoted\n>\n> - nested\n\nNext\n", 5];
    }

    public function testEvictedWidgetAstBecomesUnreachableWhileFactoryRetained(): void
    {
        $result = $this->runProbe('production');
        $this->assertTrue($result['ok']);
        $this->assertSame('production', $result['mode']);
        $this->assertGreaterThanOrEqual(200, $result['closed_before_evict']);
        $this->assertSame('Document', $result['root_class']);
        $this->assertFalse($result['document_alive_after_evict']);
        $this->assertTrue($result['factory_retained']);
        $this->assertFalse($result['shared_parser_retained']);
        $this->assertFalse($result['parsed_after_evict']);
    }

    public function testSharedParserCounterfactualRetainsAstWithoutRepparse(): void
    {
        $result = $this->runProbe('shared-parser');
        $this->assertTrue($result['ok']);
        $this->assertSame('shared-parser', $result['mode']);
        $this->assertGreaterThanOrEqual(200, $result['closed_before_evict']);
        $this->assertTrue($result['document_alive_after_evict']);
        $this->assertTrue($result['shared_parser_retained']);
        $this->assertFalse($result['parsed_after_evict']);
    }

    /**
     * @return array{
     *     ok: bool,
     *     mode: string,
     *     closed_before_evict: int,
     *     root_class: string,
     *     document_alive_after_evict: bool,
     *     factory_retained: bool,
     *     shared_parser_retained: bool,
     *     parsed_after_evict: bool
     * }
     */
    private function runProbe(string $mode): array
    {
        $process = new Process(
            [\PHP_BINARY, __DIR__.'/Fixtures/markdown-render-support-ast-release.php', $mode],
            env: [
                'HATFIELD_SESSION_ID' => false,
                'XDEBUG_MODE' => 'off',
            ],
            timeout: 8,
        );

        try {
            $process->mustRun();

            return json_decode($process->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
        } finally {
            $process->stop(0);
        }
    }
}

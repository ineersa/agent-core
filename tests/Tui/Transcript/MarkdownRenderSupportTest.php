<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Transcript;

use Ineersa\Tui\Transcript\MarkdownRenderSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkdownRenderSupportTest extends TestCase
{
    #[DataProvider('boundaries')]
    public function testOnlyBlocksBeforeTheLastAreStable(string $text, int $line): void
    {
        $this->assertSame($line, (new MarkdownRenderSupport())->stableEndLine($text));
    }

    public static function boundaries(): iterable
    {
        yield 'partial paragraph' => ['Partial', 0];
        yield 'blank line alone' => ["First\n\n", 0];
        yield 'next paragraph' => ["First\n\nSecond", 1];
        yield 'open fence' => ["First\n\n```php\ncode\n\nmore", 1];
        yield 'closed last fence' => ["First\n\n```php\ncode\n```\n", 1];
        yield 'fence followed by paragraph' => ["First\n\n```php\ncode\n```\n\nNext", 5];
        yield 'growing list' => ["First\n\n- one\n- two\n  - nested", 1];
        yield 'finished list' => ["First\n\n- one\n- two\n\nNext", 4];
        yield 'growing table' => ["First\n\n| a | b |\n|---|---|\n| x | longer cell |", 1];
        yield 'finished table' => ["First\n\n| a | b |\n|---|---|\n| x | longer cell |\n\nNext", 5];
        yield 'nested quote' => ["First\n\n> quoted\n>\n> - nested", 1];
        yield 'finished quote' => ["First\n\n> quoted\n>\n> - nested\n\nNext", 5];
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session\LlmInput;

use Ineersa\AgentCore\Application\Replay\DTO\ReplayCursorDTO;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\CodingAgent\Session\LlmInput\DTO\LlmInputReplayCacheEntryDTO;
use Ineersa\CodingAgent\Session\LlmInput\LlmInputReplayCache;
use PHPUnit\Framework\TestCase;

final class LlmInputReplayCacheTest extends TestCase
{
    public function testCheckoutIsAPrivateCopyOfTheArchivesCut(): void
    {
        $cache = new LlmInputReplayCache(1000, 8, 500);
        $this->assertTrue($cache->publish('run-1', self::entry(100, 10)));

        $copy = $cache->checkout('run-1', 1, 2, 101);
        $this->assertNotNull($copy);
        $copy->cursor->messages[] = new AgentMessage('user', [['type' => 'text', 'text' => 'mutated']]);
        $this->assertCount(1, $cache->checkout('run-1', 1, 2, 150)?->cursor->messages ?? [], 'Advancing a checkout leaves the published cursor alone.');

        $this->assertNull($cache->checkout('run-1', 1, 2, 99), 'A cached cut past the requested one is never used.');
        $this->assertNull($cache->checkout('run-1', 1, 2, 100), 'The same cut is read again, not trusted.');
        $this->assertNull($cache->checkout('run-1', 1, 3, 150), 'Another archive does not share the cut.');
        $this->assertNull($cache->checkout('run-2', 1, 2, 150));
    }

    public function testAnOlderCutNeverReplacesALaterOneOfTheSameArchive(): void
    {
        $cache = new LlmInputReplayCache(1000, 8, 500);
        $this->assertTrue($cache->publish('run-1', self::entry(200, 10)));
        $this->assertFalse($cache->publish('run-1', self::entry(100, 10)));
        $this->assertFalse($cache->publish('run-1', self::entry(200, 10)));
        $this->assertSame(200, $cache->checkout('run-1', 1, 2, 300)?->endOffset);
        $this->assertTrue($cache->publish('run-1', self::entry(100, 10, inode: 9)), 'A replaced archive starts over.');
        $this->assertSame(100, $cache->checkout('run-1', 1, 9, 300)?->endOffset);
    }

    public function testOversizedEntriesBypassAndOthersAreEvictedByCountAndBytes(): void
    {
        $cache = new LlmInputReplayCache(100, 3, 60);
        $this->assertFalse($cache->publish('big', self::entry(10, 61)));
        $this->assertSame(0, $cache->estimatedBytes());

        // Numeric run ids must keep their keys.
        foreach (['1', '2', '3'] as $run) {
            $this->assertTrue($cache->publish($run, self::entry(10, 30)));
        }
        $this->assertNotNull($cache->checkout('1', 1, 2, 11), 'Checkout marks the run recently used.');
        $this->assertTrue($cache->publish('4', self::entry(10, 30)));
        $this->assertNull($cache->checkout('2', 1, 2, 11), 'Count bound evicts the least recently used run.');
        $this->assertSame(90, $cache->estimatedBytes());

        $this->assertTrue($cache->publish('5', self::entry(10, 50)));
        $this->assertLessThanOrEqual(100, $cache->estimatedBytes());
        $this->assertNotNull($cache->checkout('5', 1, 2, 11));
        $this->assertNull($cache->checkout('3', 1, 2, 11));
        $this->assertNull($cache->checkout('1', 1, 2, 11));
        $this->assertNotNull($cache->checkout('4', 1, 2, 11));
    }

    private static function entry(int $endOffset, int $bytes, int $inode = 2): LlmInputReplayCacheEntryDTO
    {
        return new LlmInputReplayCacheEntryDTO(1, $inode, $endOffset, $endOffset - 5, 3, new ReplayCursorDTO(RunState::queued('run'), [new AgentMessage('user', [['type' => 'text', 'text' => 'cached']])]), $bytes);
    }
}

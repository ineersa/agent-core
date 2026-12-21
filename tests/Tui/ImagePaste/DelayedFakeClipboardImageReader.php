<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\ImagePaste;

use Ineersa\Tui\ImagePaste\ClipboardImageReaderInterface;
use Ineersa\Tui\ImagePaste\ClipboardImageReadResultDTO;

/** Defers terminal result until pollCount reaches delayPolls (simulates slow clipboard). */
final class DelayedFakeClipboardImageReader implements ClipboardImageReaderInterface
{
    private bool $reading = false;
    private int $polls = 0;

    public function __construct(
        private readonly ClipboardImageReadResultDTO $terminal,
        private readonly int $delayPolls = 5,
    ) {
    }

    public function isReading(): bool
    {
        return $this->reading;
    }

    public function startRead(): ?ClipboardImageReadResultDTO
    {
        if ($this->reading) {
            return ClipboardImageReadResultDTO::failed('A clipboard image read is already in progress.');
        }

        $this->reading = true;
        $this->polls = 0;

        return null;
    }

    public function poll(): ?ClipboardImageReadResultDTO
    {
        if (!$this->reading) {
            return null;
        }

        ++$this->polls;
        if ($this->polls < $this->delayPolls) {
            return null;
        }

        $this->reading = false;

        return $this->terminal;
    }

    public function cancel(): void
    {
        $this->reading = false;
        $this->polls = 0;
    }
}

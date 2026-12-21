<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\ImagePaste;

use Ineersa\Tui\ImagePaste\ClipboardImageReaderInterface;
use Ineersa\Tui\ImagePaste\ClipboardImageReadResultDTO;

/** Synchronous test double: start() completes on the next poll(). */
final class FakeClipboardImageReader implements ClipboardImageReaderInterface
{
    private ?ClipboardImageReadResultDTO $pendingTerminal = null;

    public function __construct(
        private ?ClipboardImageReadResultDTO $result = null,
    ) {
    }

    public function isReading(): bool
    {
        return null !== $this->pendingTerminal;
    }

    public function startRead(): ?ClipboardImageReadResultDTO
    {
        if ($this->isReading()) {
            return ClipboardImageReadResultDTO::failed('A clipboard image read is already in progress.');
        }

        $this->pendingTerminal = $this->result ?? ClipboardImageReadResultDTO::unavailable('test unavailable');

        return null;
    }

    public function poll(): ?ClipboardImageReadResultDTO
    {
        if (null === $this->pendingTerminal) {
            return null;
        }

        $terminal = $this->pendingTerminal;
        $this->pendingTerminal = null;

        return $terminal;
    }

    public function cancel(): void
    {
        $this->pendingTerminal = null;
    }
}

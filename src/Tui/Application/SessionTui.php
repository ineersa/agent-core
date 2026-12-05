<?php

declare(strict_types=1);

namespace Ineersa\Tui\Application;

use Symfony\Component\Tui\Tui;

/** Flushes sensitive session UI before Symfony restores the terminal. */
final class SessionTui extends Tui
{
    /** @var (\Closure(): bool)|null */
    private ?\Closure $removeSensitiveOverlay = null;

    /** @param \Closure(): bool $removeSensitiveOverlay */
    public function setSensitiveOverlayCleanup(\Closure $removeSensitiveOverlay): void
    {
        $this->removeSensitiveOverlay = $removeSensitiveOverlay;
    }

    public function stop(): void
    {
        $cleanup = $this->removeSensitiveOverlay;
        $this->removeSensitiveOverlay = null;
        try {
            if (null !== $cleanup && $cleanup()) {
                $this->requestRender();
                $this->processRender();
            }
        } finally {
            parent::stop();
        }
    }
}

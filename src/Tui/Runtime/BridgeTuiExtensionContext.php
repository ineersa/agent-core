<?php

declare(strict_types=1);

namespace Ineersa\Tui\Runtime;

use Ineersa\Hatfield\ExtensionApi\Tui\TuiExtensionContextInterface;
use Symfony\Component\Tui\Widget\AbstractWidget;

/**
 * Adapts {@see TuiRuntimeContext} to the public ExtensionApi TUI contract.
 */
final class BridgeTuiExtensionContext implements TuiExtensionContextInterface
{
    public function __construct(
        private readonly TuiRuntimeContext $runtime,
    ) {
    }

    public function requestRender(bool $force = false): void
    {
        if ($force) {
            $this->runtime->screen->requestRender(true);

            return;
        }
        $this->runtime->tui->requestRender();
    }

    public function setStatus(string $key, ?string $text): void
    {
        $this->runtime->screen->setStatus($key, $text);
    }

    public function setTransientStatus(string $key, string $text): void
    {
        $this->runtime->screen->setTransientStatus($key, $text);
    }

    public function setExtensionWarning(string $name, ?string $message): void
    {
        $this->runtime->screen->setExtensionWarning($name, $message);
        $this->runtime->tui->requestRender();
    }

    public function onTick(\Closure $listener): void
    {
        // Extensions must never force active 100Hz ticks; always return null.
        $this->runtime->ticks->add(static function () use ($listener): ?bool {
            $listener();

            return null;
        });
    }

    public function insertOverlayAfterEditor(AbstractWidget $widget): void
    {
        $this->runtime->screen->insertOverlayAfterEditor($widget);
    }

    public function removeOverlay(AbstractWidget $widget): void
    {
        $this->runtime->screen->removeOverlay($widget);
    }

    public function setFocus(AbstractWidget $widget): void
    {
        $this->runtime->tui->setFocus($widget);
    }

    public function formatMuted(string $text): string
    {
        return $this->runtime->screen->theme()->muted($text);
    }
}

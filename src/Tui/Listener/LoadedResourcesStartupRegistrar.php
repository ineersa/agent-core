<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\CodingAgent\Runtime\LoadedResources\LoadedResourcesSummaryBuilder;
use Ineersa\Tui\Layout\InputPriority;
use Ineersa\Tui\Runtime\TuiRuntimeContext;
use Ineersa\Tui\Theme\ThemeRegistry;
use Symfony\Component\Tui\Event\InputEvent;

/**
 * Pre-seeds the loaded-resources block during registrar setup so the first paint
 * includes startup chrome in one batch (avoids a second tick pop-in). Ctrl+R
 * toggles source-path expansion.
 */
final readonly class LoadedResourcesStartupRegistrar implements TuiListenerRegistrar
{
    public function __construct(
        private LoadedResourcesSummaryBuilder $loadedResourcesSummaryBuilder,
        private ThemeRegistry $themeRegistry,
    ) {
    }

    public function register(TuiRuntimeContext $context): void
    {
        $screen = $context->screen;
        $tui = $context->tui;

        if (!$context->state->resuming) {
            $screen->setLoadedResourcesSummary($this->loadedResourcesSummaryBuilder->build(
                $this->themeRegistry->getLoadedThemeResourceItems(),
                $this->themeRegistry->getThemeResourceConflicts(),
            ));
        }

        $tui->addListener(static function (InputEvent $event) use ($screen, $tui): void {
            $keys = $screen->editorWidget()->getKeybindings();
            if (!$keys->matches($event->getData(), 'toggle_loaded_resources')) {
                return;
            }

            if (!$screen->hasLoadedResourcesBlock()) {
                return;
            }

            $event->stopPropagation();

            $screen->toggleLoadedResourcesExpanded();
            $tui->requestRender(force: true);
        }, priority: InputPriority::EXTENSION_DEFAULT);
    }
}

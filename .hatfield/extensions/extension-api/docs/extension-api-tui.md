---
builtin: true
description: Read when building a TUI extension with overlays, status-panel rows, focus, ticks or retained prompt lookup.
---

# TUI Extension API

TUI-capable extensions implement `TuiExtensionInterface` in addition to
`HatfieldExtensionInterface`. The interactive host calls
`registerTui(TuiExtensionContextInterface $context): void`; keep the context for later
overlay, status and render calls.

```php
use Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface;
use Ineersa\Hatfield\ExtensionApi\Tui\TuiExtensionContextInterface;
use Ineersa\Hatfield\ExtensionApi\Tui\TuiExtensionInterface;

final class HelloExtension implements HatfieldExtensionInterface, TuiExtensionInterface
{
    // register(ExtensionApiInterface $api): void, as in extension-api.md

    public function registerTui(TuiExtensionContextInterface $context): void
    {
        $context->setStatus('hello', 'hello extension ready');
    }
}
```

## Approved dependency

Generic TUI contracts intentionally depend on **Symfony TUI** public widgets/events/input.
That is part of the public API. Do **not** depend on in-repo `Ineersa\Tui\*` classes.

`TuiProjectExtensionInterface` is a deprecated empty sub-interface of `TuiExtensionInterface`;
implement `TuiExtensionInterface` directly.

## Capabilities (public context)

`TuiExtensionContextInterface` exposes exactly:

- `setStatus($key, $text|null)` — keyed **status-panel** rows (not the footer bar)
- `setTransientStatus($key, $text)` — one-shot status-panel notice; cleared on the next nonempty submit. Persistent `setStatus` lifetime is unchanged.
- `setExtensionWarning($name, $message|null)` — keyed plain-text warnings under `[Extensions]` in startup loaded resources, including resumed sessions. Null clears a resolved warning. This does not write to the status panel or footer.
- `insertOverlayAfterEditor` / `removeOverlay` — overlay widgets below the editor
- `setFocus` — focus an overlay widget
- `onTick` — idle-safe tick callbacks (host discards return values; self-throttle)
- `requestRender(bool $force = false)`
- `formatMuted` / `formatRolePrefix` — themed text helpers for pickers
- `turnRowsInDisplayOrder($sessionId)` — **read-only** retained user-prompt rows
  (`turnNo`, `title`, `displayRole`) for session-history pickers

There is no footer-segment API and no API to retain/write transcript rows from this context.
Extensions must not mutate core transcript widgets directly.

This context is UI only. The selected session and its live events come from
`ExtensionApiInterface::session()` and the `Session\Event` classes; see
[extension-api-runtime.md](extension-api-runtime.md).

## UX guidelines

- Keep overlays dismissible (Esc) where practical.
- Do not block the editor loop with unbounded work — use hooks/jobs for heavy IO.
- Session-scoped feature data should live under project `.hatfield/` paths from `getCwd()`.

## Related

- Overview: [extension-api.md](extension-api.md)
- Runtime hooks: [extension-api-runtime.md](extension-api-runtime.md)

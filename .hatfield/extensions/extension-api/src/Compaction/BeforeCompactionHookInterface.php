<?php

declare(strict_types=1);

namespace Ineersa\Hatfield\ExtensionApi\Compaction;

/**
 * Public before-compaction hook for extensions.
 *
 * Invoked synchronously after safe partition preparation for run compaction,
 * with the canonical coverage watermark on the context.
 *
 * Hooks may cancel, provide a replacement summary, append instructions, or attach
 * JSON-safe metadata. They must not mutate the complete prompt message list.
 */
interface BeforeCompactionHookInterface
{
    public function beforeCompaction(BeforeCompactionHookContextDTO $context): BeforeCompactionHookResultDTO;
}

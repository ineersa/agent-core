<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Contract;

use Ineersa\CodingAgent\Runtime\Protocol\HistoryView;

/**
 * Provides bounded retained conversation pages.
 */
interface HistoryProviderInterface
{
    /**
     * @return HistoryView one page, empty when no retained conversation entries
     */
    public function forSession(string $runId, ?int $before = null, ?int $after = null): HistoryView;
}

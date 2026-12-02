<?php

declare(strict_types=1);

namespace Ineersa\Tui\CompactHeader;

/**
 * Snapshot used by /mcp: configured servers and catalog status.
 */
final readonly class McpStatusSnapshot
{
    /**
     * @param list<McpServerStatusView>  $servers
     * @param list<McpServerHeaderEntry> $headerEntries
     */
    public function __construct(
        public array $servers,
        public ?string $configError = null,
        public array $headerEntries = [],
        public bool $invalidated = false,
        public ?string $catalogError = null,
        public int $generation = 0,
    ) {
    }
}

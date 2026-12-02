<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Catalog;

/**
 * Status of an MCP server during discovery / in the session catalog.
 */
enum McpServerCatalogStatusEnum: string
{
    /** Server connected successfully and tools were discovered. */
    case CONNECTED = 'connected';

    /** Server discovery requires interactive authentication. */
    case NEEDS_AUTH = 'needs_auth';

    /** Server discovery failed for a reason other than interactive authentication. */
    case FAILED = 'failed';
}

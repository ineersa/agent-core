<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Config;

enum McpServerDiscoveryEnum: string
{
    case Direct = 'direct';
    case CodeMode = 'codemode';
}

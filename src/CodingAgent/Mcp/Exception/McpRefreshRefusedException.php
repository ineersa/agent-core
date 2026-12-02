<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Exception;

final class McpRefreshRefusedException extends \RuntimeException
{
    public static function unknownServer(string $name): self
    {
        return new self(\sprintf('Unknown or disabled MCP server "%s".', $name));
    }
}

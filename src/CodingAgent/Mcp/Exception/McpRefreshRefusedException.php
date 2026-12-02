<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Exception;

use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

final class McpRefreshRefusedException extends UnrecoverableMessageHandlingException
{
    public static function unknownServer(string $name): self
    {
        return new self(\sprintf('Unknown or disabled MCP server "%s".', $name));
    }
}

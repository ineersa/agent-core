<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Exception;

use Mcp\Client\Exception\AuthorizationException;

final class McpInteractionRequiredException extends AuthorizationException
{
    public function __construct(string $diagnostic = '')
    {
        parent::__construct('MCP server needs authentication. Run hatfield mcp:auth <server> and reconnect.'.('' === $diagnostic ? '' : ' '.$diagnostic));
    }
}

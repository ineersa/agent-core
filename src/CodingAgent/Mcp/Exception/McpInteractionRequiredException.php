<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Exception;

use Mcp\Client\Exception\AuthorizationException;

final class McpInteractionRequiredException extends AuthorizationException
{
    public function __construct(public readonly string $serverName, public readonly string $diagnostic = '')
    {
        $argument = match (true) {
            1 === preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.-]*$/D', $serverName) => $serverName,
            1 === preg_match('/[\x00-\x1f\x7f]/', $serverName) => "\$'".addcslashes($serverName, "\000..\037\177\\'")."'",
            default => "'".str_replace("'", "'\\''", $serverName)."'",
        };
        $separator = str_starts_with($serverName, '-') ? '-- ' : '';
        parent::__construct('MCP server needs authentication. Run hatfield mcp:auth '.$separator.$argument.' and reconnect.'.('' === $diagnostic ? '' : ' '.$diagnostic));
    }
}

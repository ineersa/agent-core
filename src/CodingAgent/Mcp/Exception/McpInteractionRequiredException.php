<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Exception;

use Mcp\Client\Exception\AuthorizationException;

final class McpInteractionRequiredException extends AuthorizationException
{
    public function __construct(string $diagnostic = '', bool $completeMessage = false)
    {
        parent::__construct($completeMessage ? $diagnostic : 'MCP server needs authentication. Run hatfield mcp:auth <server> and reconnect.'.('' === $diagnostic ? '' : ' '.$diagnostic));
    }

    public static function fromRedactedMessage(string $message): self
    {
        return new self($message, completeMessage: true);
    }
}

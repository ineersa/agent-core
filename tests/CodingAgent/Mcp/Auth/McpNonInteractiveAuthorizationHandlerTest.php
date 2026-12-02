<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Auth;

use Ineersa\CodingAgent\Mcp\Auth\McpNonInteractiveAuthorizationHandler;
use Ineersa\CodingAgent\Mcp\Exception\McpInteractionRequiredException;
use PHPUnit\Framework\TestCase;

final class McpNonInteractiveAuthorizationHandlerTest extends TestCase
{
    public function testAuthorizationFailsWithInteractionRequired(): void
    {
        $this->expectException(McpInteractionRequiredException::class);
        $this->expectExceptionMessage("hatfield mcp:auth 'team github'");
        new McpNonInteractiveAuthorizationHandler('team github')->authorize(
            'https://issuer.test/authorize?state=fixture-state',
            'http://127.0.0.1:8765/callback',
        );
    }
}

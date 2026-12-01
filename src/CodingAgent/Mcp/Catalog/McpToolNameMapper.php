<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Catalog;

/** Shared runtime naming for catalog registration and configuration scope projection. */
final class McpToolNameMapper
{
    public static function map(string $server, string $tool): string
    {
        return self::serverPrefix($server).self::sanitize($tool);
    }

    public static function serverPrefix(string $server): string
    {
        return self::sanitize($server).'_';
    }

    /**
     * Allow ASCII letters, digits, underscores and hyphens; replace other
     * characters, collapse underscores and trim edge underscores. Empty
     * components map to `unknown`, preserving existing runtime tool identities.
     */
    private static function sanitize(string $name): string
    {
        $sanitized = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $name);
        $sanitized = preg_replace('/_+/', '_', $sanitized ?? '');
        $sanitized = trim($sanitized ?? '', '_');

        return '' === $sanitized ? 'unknown' : $sanitized;
    }
}

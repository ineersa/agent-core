<?php

declare(strict_types=1);

namespace Ineersa\Tui\Completion;

use Ineersa\Tui\CompactHeader\McpStatusSnapshotProvider;
use Symfony\Component\Tui\Widget\Util\StringUtils;

final readonly class McpServerCompletionProvider implements CompletionProvider
{
    public function __construct(private McpStatusSnapshotProvider $statusProvider)
    {
    }

    public function getSuggestions(CompletionContext $context): array
    {
        if (!preg_match('/^(\/mcp\s+reconnect\s+)(.*)$/D', $context->text, $matches)) {
            return [];
        }

        [, $command, $prefix] = $matches;
        $suggestions = [];
        foreach ($this->statusProvider->build('')->servers as $server) {
            $name = $server->name;
            // The editor rejects control-bearing inserts after removing the prefix;
            // the slash parser also trims names at the argument boundaries.
            if (str_starts_with($name, $prefix) && $name === trim($name)
                && !StringUtils::hasControlChars($name)
                && $name === StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($name))) {
                $suggestions[] = new CompletionSuggestion(
                    display: $name,
                    insertText: $name,
                    description: 'Reconnect MCP server',
                    replacementStart: \strlen($command),
                    replacementLength: \strlen($prefix),
                );
            }
        }

        return $suggestions;
    }
}

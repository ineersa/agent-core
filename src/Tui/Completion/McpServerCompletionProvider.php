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
            if (str_starts_with($server->name, $prefix)) {
                $suggestions[] = new CompletionSuggestion(
                    display: StringUtils::stripControlBytes(StringUtils::sanitizeUtf8(str_replace(["\n", "\t"], ' ', $server->name))),
                    insertText: $server->name,
                    description: 'Reconnect MCP server',
                    replacementStart: \strlen($command),
                    replacementLength: \strlen($prefix),
                );
            }
        }

        return $suggestions;
    }
}

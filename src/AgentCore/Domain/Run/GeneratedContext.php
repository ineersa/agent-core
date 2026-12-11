<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Domain\Run;

use Ineersa\AgentCore\Domain\Message\AgentMessage;

/** Generated instructions are separate from conversation and compaction messages. */
final class GeneratedContext
{
    public static function isGeneratedUserContext(AgentMessage $message): bool
    {
        // code_mode_runtime, mcp_servers, hatfield_tools and scratch_directory are no longer generated as
        // messages (the last three are system prompt sections now), but older sessions still hold them:
        // listing them lets a context refresh or compaction drop them.
        return 'user-context' === $message->role && \in_array($message->metadata['source'] ?? null, ['agents_context', 'skills_context', 'agents_definitions_context', 'mcp_servers', 'code_mode_runtime', 'hatfield_tools', 'scratch_directory'], true);
    }

    /**
     * @param list<AgentMessage> $history
     * @param list<AgentMessage> $context
     *
     * @return list<AgentMessage>
     */
    public static function replace(array $history, array $context): array
    {
        // Start and compaction both keep the generated system message at index zero.
        foreach ($history as $index => $message) {
            if ((0 === $index && 'system' === $message->role)
                || self::isGeneratedUserContext($message)) {
                continue;
            }
            $context[] = $message;
        }

        return $context;
    }

    /**
     * The context a run holds now, as a refresh of its context takes it back: the generated system message and the
     * generated user-context messages, in order.
     *
     * @param list<AgentMessage> $history
     *
     * @return list<AgentMessage>
     */
    public static function current(array $history): array
    {
        $context = [];
        foreach ($history as $index => $message) {
            if ((0 === $index && 'system' === $message->role) || self::isGeneratedUserContext($message)) {
                $context[] = $message;
            }
        }

        return $context;
    }
}

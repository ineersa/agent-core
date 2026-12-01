<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Fork;

use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\CodingAgent\SystemPrompt\SystemPromptBuilder;

final readonly class ForkChildMessageComposer
{
    public function __construct(
        private SystemPromptBuilder $systemPromptBuilder,
        private ForkTaskPromptBuilder $taskPromptBuilder,
    ) {
    }

    /**
     * @param list<AgentMessage> $inheritedMessages
     * @param list<string>       $allowedToolNames
     * @param list<string>|null  $allowedExtensions
     *
     * @return array{systemPrompt: string, messages: list<AgentMessage>}
     */
    public function compose(
        array $inheritedMessages,
        string $task,
        string $artifactId,
        array $allowedToolNames,
        string $agentsMd,
        string $skillsContext,
        ?array $allowedExtensions = null,
        string $mcpContext = '',
    ): array {
        $systemMessageText = $this->buildSystemMessageText($allowedToolNames, $allowedExtensions);
        $messages = [];
        if ('' !== trim($systemMessageText)) {
            $messages[] = new AgentMessage(role: 'system', content: [['type' => 'text', 'text' => $systemMessageText]]);
        }

        foreach ([
            ['text' => $agentsMd, 'source' => 'agents_context'],
            ['text' => $skillsContext, 'source' => 'skills_context'],
            ['text' => $mcpContext, 'source' => 'mcp_servers'],
        ] as $channel) {
            $body = trim($channel['text']);
            if ('' === $body) {
                continue;
            }
            $messages[] = new AgentMessage(
                role: 'user-context',
                content: [['type' => 'text', 'text' => $body]],
                metadata: ['source' => $channel['source']],
            );
        }

        foreach ($inheritedMessages as $message) {
            if ('system' === $message->role || 'user-context' === $message->role) {
                continue;
            }
            $messages[] = $message;
        }

        // Artifact identity stays in host metadata, not model-facing task text. The child
        // receives the fork operating contract + task handoff instructions; no separate agent_child_contract.

        $messages[] = new AgentMessage(
            role: 'user',
            content: [['type' => 'text', 'text' => $this->taskPromptBuilder->buildTaskUserMessage($task)]],
            metadata: ['agent_task' => ['artifact_id' => $artifactId]],
        );

        return [
            'systemPrompt' => $systemMessageText,
            'messages' => $messages,
        ];
    }

    /**
     * @param list<string>      $allowedToolNames
     * @param list<string>|null $allowedExtensions
     */
    private function buildSystemMessageText(array $allowedToolNames, ?array $allowedExtensions): string
    {
        $parts = [];
        $base = $this->systemPromptBuilder->buildChildHarnessFragment($allowedToolNames);
        if ('' !== trim($base)) {
            $parts[] = $base;
        }
        $append = $this->taskPromptBuilder->forkChildSystemPromptAppend();
        if ('' !== trim($append)) {
            $parts[] = trim($append);
        }
        $appends = $this->systemPromptBuilder->buildChildAppendsFragment($allowedToolNames, $allowedExtensions);
        if ('' !== trim($appends)) {
            $parts[] = trim($appends);
        }

        return implode("\n\n", $parts);
    }
}

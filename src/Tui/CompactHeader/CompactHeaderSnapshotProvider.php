<?php

declare(strict_types=1);

namespace Ineersa\Tui\CompactHeader;

use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDiscovery;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateService;
use Ineersa\CodingAgent\Skills\SkillDiscovery;

final class CompactHeaderSnapshotProvider
{
    public function __construct(
        private readonly PromptTemplateService $promptTemplates,
        private readonly SkillDiscovery $skillDiscovery,
        private readonly AgentDefinitionDiscovery $agentDefinitionDiscovery,
        private readonly McpStatusSnapshotProvider $mcpStatusProvider,
    ) {
    }

    public function build(string $sessionId): CompactHeaderSnapshot
    {
        $prompts = [];
        foreach ($this->promptTemplates->allPromptTemplateCommands() as $template) {
            $prompts[] = $template->name;
        }
        sort($prompts, \SORT_STRING);

        $skills = [];
        foreach ($this->skillDiscovery->discover() as $skill) {
            $skills[] = $skill->name;
        }
        sort($skills, \SORT_STRING);

        $catalog = $this->agentDefinitionDiscovery->discover();
        $agentNames = array_map(static fn ($d) => $d->name, $catalog->all());
        sort($agentNames, \SORT_STRING);

        return new CompactHeaderSnapshot(
            prompts: $prompts,
            skills: $skills,
            agentNames: $agentNames,
            mcpServers: $this->mcpStatusProvider->build($sessionId)->headerEntries,
        );
    }
}

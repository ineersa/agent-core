<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\LoadedResources;

use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDiscovery;
use Ineersa\CodingAgent\Config\Ai\AiCatalog;
use Ineersa\CodingAgent\Config\Ai\Exception\InvalidAiCatalogException;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Extension\ExtensionManager;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateLoader;
use Ineersa\CodingAgent\Runtime\Contract\LoadedResourceConflictDTO;
use Ineersa\CodingAgent\Runtime\Contract\LoadedResourceItemDTO;
use Ineersa\CodingAgent\Runtime\Contract\LoadedResourceSectionDTO;
use Ineersa\CodingAgent\Runtime\Contract\LoadedResourcesSummaryDTO;
use Ineersa\CodingAgent\Skills\SkillDiscovery;
use Ineersa\CodingAgent\SystemPrompt\AgentsContextDiscovery;

/**
 * Aggregates discovery/load results into a display-only startup summary DTO.
 */
final readonly class LoadedResourcesSummaryBuilder
{
    public function __construct(
        private AgentsContextDiscovery $agentsContextDiscovery,
        private SkillDiscovery $skillDiscovery,
        private PromptTemplateLoader $promptTemplateLoader,
        private AgentDefinitionDiscovery $agentDefinitionDiscovery,
        private ExtensionManager $extensionManager,
        private ?AiCatalog $aiCatalog = null,
        private ?AppConfig $appConfig = null,
    ) {
    }

    /**
     * The TUI owns theme loading, so its caller supplies the theme results.
     *
     * @param list<LoadedResourceItemDTO>     $themeItems
     * @param list<LoadedResourceConflictDTO> $themeConflicts
     */
    public function build(array $themeItems, array $themeConflicts): LoadedResourcesSummaryDTO
    {
        $sections = [
            $this->buildContextSection(),
            $this->buildSkillsSection(),
            $this->buildPromptsSection(),
            new LoadedResourceSectionDTO(
                label: 'Themes',
                items: $themeItems,
                conflicts: $themeConflicts,
            ),
            $this->buildAgentsSection(),
            $this->buildExtensionsSection(),
        ];

        $catalogSection = $this->buildAiCatalogSection();
        if (null !== $catalogSection) {
            $sections[] = $catalogSection;
        }

        $defaultModelSection = $this->buildDefaultModelSection();
        if (null !== $defaultModelSection) {
            $sections[] = $defaultModelSection;
        }

        return new LoadedResourcesSummaryDTO($sections);
    }

    private function buildAiCatalogSection(): ?LoadedResourceSectionDTO
    {
        if (null === $this->aiCatalog) {
            return null;
        }

        try {
            if (!$this->aiCatalog->isBundledNewerThanUser()) {
                return null;
            }
            $message = 'update available — run `hatfield providers:update`';
        } catch (InvalidAiCatalogException $exception) {
            // The parser quotes file content, which may span lines; the header renders one line.
            $message = 'using the bundled catalog — '.preg_replace('/\s+/', ' ', $exception->getMessage());
        }

        // Message-only conflict branch in LoadedResourcesWidget::formatConflict
        // (empty winnerPath + message) → "⚠ AI Catalog: update available — …"
        return new LoadedResourceSectionDTO(
            label: 'AI Catalog',
            items: [],
            conflicts: [
                new LoadedResourceConflictDTO(
                    name: 'AI Catalog',
                    winnerPath: '',
                    loserPath: '',
                    message: $message,
                ),
            ],
        );
    }

    private function buildDefaultModelSection(): ?LoadedResourceSectionDTO
    {
        $stale = $this->appConfig?->staleDefaultModel;
        if (null === $stale || '' === $stale) {
            return null;
        }

        // appConfig is non-null here: staleDefaultModel can only be set when it is.
        $effective = $this->appConfig->ai?->defaultModel;
        $message = \sprintf('unavailable — using %s', $effective);

        // Message-only conflict branch → "⚠ <stale>: unavailable — using <effective>"
        // ('Default model' is the section label, not part of the ⚠ line.)
        return new LoadedResourceSectionDTO(
            label: 'Default model',
            items: [],
            conflicts: [
                new LoadedResourceConflictDTO(
                    name: $stale,
                    winnerPath: '',
                    loserPath: '',
                    message: $message,
                ),
            ],
        );
    }

    private function buildContextSection(): LoadedResourceSectionDTO
    {
        $items = [];
        foreach ($this->agentsContextDiscovery->discoverPaths() as $entry) {
            $path = (string) ($entry['path'] ?? '');
            $items[] = new LoadedResourceItemDTO(
                name: '' !== basename($path) ? basename($path) : 'AGENTS.md',
                sourcePath: $path,
            );
        }

        return new LoadedResourceSectionDTO(
            label: 'Context',
            items: $items,
        );
    }

    private function buildSkillsSection(): LoadedResourceSectionDTO
    {
        $items = [];
        foreach ($this->skillDiscovery->discover() as $skill) {
            $items[] = new LoadedResourceItemDTO(
                name: $skill->name,
                sourcePath: $skill->skillFile,
            );
        }

        $conflicts = [];
        foreach ($this->skillDiscovery->getCollisions() as $collision) {
            $conflicts[] = new LoadedResourceConflictDTO(
                name: (string) ($collision['name'] ?? ''),
                winnerPath: (string) ($collision['winner'] ?? ''),
                loserPath: (string) ($collision['ignored'] ?? ''),
            );
        }

        return new LoadedResourceSectionDTO(
            label: 'Skills',
            items: $items,
            conflicts: $conflicts,
        );
    }

    private function buildPromptsSection(): LoadedResourceSectionDTO
    {
        $result = $this->promptTemplateLoader->load();
        $items = [];
        foreach ($result->templates as $template) {
            $items[] = new LoadedResourceItemDTO(
                name: $template->name,
                sourcePath: $template->filePath,
            );
        }

        $conflicts = [];
        foreach ($result->diagnostics as $diagnostic) {
            $conflicts[] = new LoadedResourceConflictDTO(
                name: '' !== $diagnostic->name ? $diagnostic->name : basename($diagnostic->path),
                winnerPath: $diagnostic->winnerPath,
                loserPath: $diagnostic->loserPath,
                // A parser message may span lines; the header renders one line.
                message: preg_replace('/\s+/', ' ', $diagnostic->message) ?? $diagnostic->message,
            );
        }

        return new LoadedResourceSectionDTO(
            label: 'Prompts',
            items: $items,
            conflicts: $conflicts,
        );
    }

    private function buildAgentsSection(): LoadedResourceSectionDTO
    {
        $catalog = $this->agentDefinitionDiscovery->discover();
        $items = [];
        foreach ($catalog->all() as $agent) {
            $items[] = new LoadedResourceItemDTO(
                name: $agent->name,
                sourcePath: $agent->sourcePath,
            );
        }

        $conflicts = [];
        foreach ($catalog->diagnostics() as $diagnostic) {
            $conflicts[] = new LoadedResourceConflictDTO(
                name: '' !== $diagnostic->name ? $diagnostic->name : basename($diagnostic->path),
                winnerPath: $diagnostic->winnerPath,
                loserPath: $diagnostic->loserPath,
                // A parser message may span lines; the header renders one line.
                message: preg_replace('/\s+/', ' ', $diagnostic->message) ?? $diagnostic->message,
            );
        }

        return new LoadedResourceSectionDTO(
            label: 'Agents',
            items: $items,
            conflicts: $conflicts,
        );
    }

    private function buildExtensionsSection(): LoadedResourceSectionDTO
    {
        $items = [];
        $conflicts = [];
        foreach ($this->extensionManager->getLoadOutcomes() as $outcome) {
            $items[] = new LoadedResourceItemDTO(
                name: $outcome->className,
                sourcePath: '',
                disabled: !$outcome->loaded,
            );
            if (!$outcome->loaded) {
                $conflicts[] = new LoadedResourceConflictDTO(
                    name: $outcome->className,
                    winnerPath: '',
                    loserPath: $outcome->className,
                    message: $outcome->errorMessage,
                );
            }
        }

        return new LoadedResourceSectionDTO(
            label: 'Extensions',
            items: $items,
            conflicts: $conflicts,
        );
    }
}

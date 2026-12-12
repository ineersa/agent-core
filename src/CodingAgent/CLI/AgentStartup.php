<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\CLI;

use Ineersa\CodingAgent\PromptTemplate\PromptTemplatesRuntimeConfig;
use Ineersa\CodingAgent\Skills\SkillsConfig;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;

/**
 * Startup shared by the commands that open a project for agent sessions: agent (TUI and controller)
 * and acp.
 *
 * Resolves the working directory, prepares the project for Hatfield and applies the CLI options to
 * the runtime configurations before any session or child process reads them.
 */
final class AgentStartup
{
    public function __construct(
        private readonly SkillsConfig $skillsConfig,
        private readonly PromptTemplatesRuntimeConfig $promptTemplatesConfig,
        private readonly ToolFilterRuntimeConfig $toolFilterConfig,
        private readonly ProjectGitignoreInitializer $projectGitignoreInitializer,
        private readonly ToolRegistryInterface $toolRegistry,
    ) {
    }

    /**
     * @param list<string> $skillsPath
     * @param list<string> $skills
     * @param list<string> $promptTemplate
     */
    public function __invoke(
        string $cwd,
        bool $noSkills,
        array $skillsPath,
        array $skills,
        bool $noPromptTemplates,
        array $promptTemplate,
        string $tools,
        string $toolsExcluded,
        bool $controller = false,
    ): void {
        // Override CWD before any service access when --cwd is provided.
        // This ensures app.cwd reflects the requested directory, not the
        // directory where the cached container was compiled.
        if ('' !== $cwd) {
            if (!is_dir($cwd)) {
                throw new \RuntimeException(\sprintf('Working directory does not exist: %s', $cwd));
            }
            chdir($cwd);

            // Keep HATFIELD_CWD env var in sync with the resolved CWD so
            // any service that reads it lazily (e.g. via %%env(HATFIELD_CWD)%%)
            // gets the correct value even though Kernel::boot() already ran with
            // the original CWD.
            $_ENV['HATFIELD_CWD'] = $cwd;
            putenv('HATFIELD_CWD='.$cwd);
        }

        $projectCwd = getcwd();
        if (false === $projectCwd) {
            throw new \RuntimeException('Unable to determine project working directory.');
        }
        ($this->projectGitignoreInitializer)($projectCwd);

        // Populate skills config from CLI options before any session starts.
        // SkillDiscovery reads this config lazily on first discover() call.
        $this->skillsConfig->noSkills = $noSkills;
        $this->skillsConfig->skillsPaths = $skillsPath;
        $this->skillsConfig->preloadSkills = $skills;

        // Populate prompt-template runtime config from CLI options.
        // This is read by PromptTemplateLoader when the service first
        // loads templates, and by JsonlProcessAgentSessionClient when
        // spawning a controller child process.
        $this->promptTemplatesConfig->promptTemplatePaths = $promptTemplate;
        $this->promptTemplatesConfig->noPromptTemplates = $noPromptTemplates;

        // Apply tool filtering before any session/client starts so the
        // system prompt and toolbox reflect CLI-specified allowlist/denylist.
        // Canonical state is also stored for process-transport controller/worker
        // propagation (argv + dedicated internal env).
        $this->toolFilterConfig->applyFromCli($tools, $toolsExcluded, $this->toolRegistry);
        if ($controller) {
            // Direct controller launches also accept the internal environment.
            // Non-empty CLI values win; ordinary agents ignore enclosing filters.
            $this->toolFilterConfig->hydrateFromEnvironment();
            $this->toolFilterConfig->applyToRegistry($this->toolRegistry);
        }
    }
}

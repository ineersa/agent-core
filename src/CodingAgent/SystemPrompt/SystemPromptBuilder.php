<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\SystemPrompt;

use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Extension\ExtensionHookRegistry;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeUnsupportedTools;
use Ineersa\CodingAgent\Tool\CodeModeTool;
use Ineersa\CodingAgent\Tool\ToolDefinitionDTO;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Symfony\AI\Platform\Message\Template;
use Symfony\AI\Platform\Message\TemplateRenderer\StringTemplateRenderer;

/**
 * Builds and renders the Hatfield system prompt from template files.
 *
 * Template resolution precedence (first match wins):
 *   1. {cwd}/.hatfield/SYSTEM.md  (project override)
 *   2. ~/.hatfield/SYSTEM.md      (home override)
 *   3. {projectDir}/config/SYSTEM.md (built-in default)
 *
 * Append templates are loaded from (both, when present):
 *   1. ~/.hatfield/APPEND_SYSTEM.md
 *   2. {cwd}/.hatfield/APPEND_SYSTEM.md
 *
 * Rendered with the same variables as the base template, except
 * {appends_part} is empty to avoid infinite recursion.
 *
 * Uses Symfony AI's StringTemplateRenderer for deterministic {variable}
 * placeholder substitution.
 *
 * Supported placeholders:
 *   {available_tools_list} — deduped permanent tool prompt lines
 *   {registered_guidelines} — permanent tool guidelines grouped by owning tool
 *     as <tool name="..."> blocks (registration order; tools with no guidelines
 *     emit no group)
 *   {background_coordination} — main-agent background waiting guidance
 *   {appends_part} — rendered append template content
 *   {date} — current date (Y-m-d)
 *   {cwd} — current working directory
 *
 * Uses SettingsPathResolver for home-directory resolution (shared with
 * other Hatfield config loading) instead of its own environment sniffing.
 *
 * This class lives in CodingAgent because it depends on ToolRegistryInterface
 * (CodingAgent-owned). AgentCore and TUI must not depend on it.
 */
final readonly class SystemPromptBuilder
{
    private const string BACKGROUND_COORDINATION = <<<'PROMPT'
After starting background work, continue with independent work if any remains. Otherwise, end your turn. Background work continues, and its notifications will resume the conversation. Do not use sleeps, dummy commands, or repeated status checks to wait for completion.

Do not read or tail background logs merely to check completion or fetch results that will arrive automatically. Inspect in-flight output when needed for a concrete decision, diagnosis, or user-requested progress check.

Act on child notices when they require a decision or correction, and send steering when needed. Otherwise, continue independent work or end your turn rather than inventing work or repeating progress updates.
PROMPT;

    private string $projectDir;

    public function __construct(
        private ToolRegistryInterface $toolRegistry,
        private SettingsPathResolver $pathResolver,
        private StringTemplateRenderer $templateRenderer,
        private AppConfig $appConfig,
        string $projectDir,
        private ?ExtensionHookRegistry $promptContributorProvider = null,
    ) {
        $this->projectDir = rtrim($projectDir, '/');
    }

    /**
     * Build and render the system prompt.
     *
     * CWD is sourced from AppConfig (bootstrap-resolved working directory).
     * Falls back to projectDir when AppConfig.cwd is empty.
     *
     * @return string Fully rendered system prompt
     *
     * @throws \RuntimeException When the built-in template is missing or CWD is not configured
     */
    public function build(): string
    {
        if ('' === $this->appConfig->cwd) {
            throw new \RuntimeException('CWD is not configured. Ensure AppConfig::$cwd is set.');
        }

        $cwd = rtrim($this->appConfig->cwd, '/');

        // Resolve and render the base template.
        $baseContent = $this->loadBaseTemplate($cwd);

        // Resolve and render append templates (with empty appends_part to avoid recursion).
        $appendsContent = $this->buildAppendsContent($cwd);

        // Build the variable map shared by both base and append rendering.
        $variables = $this->buildVariables($cwd, $appendsContent);

        return $this->render($baseContent, $variables);
    }

    /**
     * Build the child-safe harness fragment for subagent system prompts.
     *
     * Uses config/SUBAGENT_SYSTEM.md (no available_agents / subagent guidance).
     * Tool lines and guidelines are limited to {@see $allowedToolNames}.
     *
     * @param list<string> $allowedToolNames runtime tool names for the child
     */
    public function buildChildHarnessFragment(array $allowedToolNames): string
    {
        if ('' === $this->appConfig->cwd) {
            throw new \RuntimeException('CWD is not configured. Ensure AppConfig::$cwd is set.');
        }

        $cwd = rtrim($this->appConfig->cwd, '/');
        $templatePath = $this->projectDir.'/config/SUBAGENT_SYSTEM.md';
        if (!is_file($templatePath)) {
            throw new \RuntimeException(\sprintf('Built-in SUBAGENT_SYSTEM.md not found at "%s".', $templatePath));
        }

        $content = file_get_contents($templatePath);
        if (false === $content) {
            throw new \RuntimeException(\sprintf('Failed to read SUBAGENT_SYSTEM.md: %s', $templatePath));
        }

        $variables = $this->buildChildVariables($cwd, $allowedToolNames, '');

        return $this->render($content, $variables);
    }

    /**
     * Build rendered APPEND_SYSTEM.md (+ prompt contributors) for child append mode.
     *
     * Uses child-safe placeholders ({available_tools_list}, {registered_guidelines},
     * date, cwd) and empty {appends_part} to avoid recursion.
     *
     * @param list<string>      $allowedToolNames  runtime tool names for the child
     * @param list<string>|null $allowedExtensions null keeps all contributors (parent)
     */
    public function buildChildAppendsFragment(array $allowedToolNames, ?array $allowedExtensions = null): string
    {
        if ('' === $this->appConfig->cwd) {
            throw new \RuntimeException('CWD is not configured. Ensure AppConfig::$cwd is set.');
        }

        $cwd = rtrim($this->appConfig->cwd, '/');

        return $this->buildChildAppendsContent($cwd, $allowedToolNames, $allowedExtensions);
    }

    /**
     * Load the base template content based on precedence.
     *
     * 1. {cwd}/.hatfield/SYSTEM.md
     * 2. ~/.hatfield/SYSTEM.md
     * 3. {projectDir}/config/SYSTEM.md (built-in)
     */
    private function loadBaseTemplate(string $cwd): string
    {
        // Project override: {cwd}/.hatfield/SYSTEM.md
        $projectSystem = $cwd.'/.hatfield/SYSTEM.md';
        if (is_file($projectSystem)) {
            $content = file_get_contents($projectSystem);
            if (false === $content) {
                throw new \RuntimeException(\sprintf('Failed to read project SYSTEM.md: %s', $projectSystem));
            }

            return $content;
        }

        // Home override: ~/.hatfield/SYSTEM.md
        $homeDir = $this->pathResolver->getHomeDir();
        $homeSystem = $homeDir.'/.hatfield/SYSTEM.md';
        if (is_file($homeSystem)) {
            $content = file_get_contents($homeSystem);
            if (false === $content) {
                throw new \RuntimeException(\sprintf('Failed to read home SYSTEM.md: %s', $homeSystem));
            }

            return $content;
        }

        // Built-in default: {projectDir}/config/SYSTEM.md
        $defaultPath = $this->projectDir.'/config/SYSTEM.md';
        if (!is_file($defaultPath)) {
            throw new \RuntimeException(\sprintf('Built-in SYSTEM.md not found at "%s". Reinstall the application or check your config/ directory.', $defaultPath));
        }

        $content = file_get_contents($defaultPath);
        if (false === $content) {
            throw new \RuntimeException(\sprintf('Failed to read built-in SYSTEM.md: %s', $defaultPath));
        }

        return $content;
    }

    /**
     * Build the rendered append templates content.
     *
     * Loads ~/.hatfield/APPEND_SYSTEM.md and {cwd}/.hatfield/APPEND_SYSTEM.md,
     * concatenates with blank-line separator, and renders with the same variable
     * set except {appends_part} is empty.
     */
    private function buildAppendsContent(string $cwd): string
    {
        $parts = [];

        // Home append: ~/.hatfield/APPEND_SYSTEM.md
        $homeDir = $this->pathResolver->getHomeDir();
        $homeAppend = $homeDir.'/.hatfield/APPEND_SYSTEM.md';
        if (is_file($homeAppend)) {
            $content = file_get_contents($homeAppend);
            if (false !== $content && '' !== $content) {
                $parts[] = $content;
            }
        }

        // Project append: {cwd}/.hatfield/APPEND_SYSTEM.md
        $projectAppend = $cwd.'/.hatfield/APPEND_SYSTEM.md';
        if (is_file($projectAppend)) {
            $content = file_get_contents($projectAppend);
            if (false !== $content && '' !== $content) {
                $parts[] = $content;
            }
        }

        // Drain prompt contributors (extension-registered) BEFORE the
        // empty-parts check, so contributors still apply when no static
        // APPEND_SYSTEM.md files exist (the common case).
        $contributorOutput = $this->drainContributors();
        if ('' !== $contributorOutput) {
            $parts[] = $contributorOutput;
        }

        if ([] === $parts) {
            return '';
        }

        // Concatenate with blank-line separator.
        $concatenated = implode("\n\n", $parts);

        // Render append content with empty {appends_part} to avoid recursion.
        $appendVariables = $this->buildVariables($cwd, '');

        return $this->render($concatenated, $appendVariables);
    }

    /**
     * Build the template variable map.
     *
     * @param string $cwd            Current working directory
     * @param string $appendsContent Already-rendered append content (or empty string)
     *
     * @return array<string, string>
     */
    private function buildVariables(string $cwd, string $appendsContent): array
    {
        return [
            'available_tools_list' => $this->buildToolsList(),
            'registered_guidelines' => $this->buildGuidelines(),
            'background_coordination' => self::BACKGROUND_COORDINATION,
            'appends_part' => $appendsContent,
            'date' => date('Y-m-d'),
            'cwd' => $cwd,
        ];
    }

    /**
     * Build the deduped available-tools list from permanent tool prompt lines.
     */
    private function buildToolsList(): string
    {
        $surface = $this->codeModeSurface();
        $lines = null === $surface ? $this->toolRegistry->permanentToolLines() : $this->toolRegistry->permanentToolLinesForNames($surface);

        return implode("\n", $lines);
    }

    /**
     * With code mode on, the model sees only the direct tools, so only they get
     * prompt lines and guidelines; the others are described as script functions.
     *
     * @return list<string>|null null when code mode is off
     */
    private function codeModeSurface(): ?array
    {
        if (null === $this->toolRegistry->toolDefinition(CodeModeTool::NAME)) {
            return null;
        }

        return CodeModeUnsupportedTools::providerSurface(array_map(static fn (ToolDefinitionDTO $tool): string => $tool->name, $this->toolRegistry->activeToolDefinitions()));
    }

    /**
     * Drain registered prompt contributors and concatenate their output.
     *
     * Empty contributions are skipped. Contributors run in registration order.
     *
     * @param list<string>|null $allowedExtensions null keeps all contributors
     */
    private function drainContributors(?array $allowedExtensions = null): string
    {
        if (null === $this->promptContributorProvider) {
            return '';
        }

        $contributions = [];
        foreach ($this->promptContributorProvider->promptContributors($allowedExtensions) as $contributor) {
            $output = $contributor->contribute();
            if ('' !== $output) {
                $contributions[] = $output;
            }
        }

        return implode("\n\n", $contributions);
    }

    /**
     * Build permanent tool guidelines grouped by owning tool for {registered_guidelines}.
     *
     * Output shape (registration order; empty-guideline tools omitted):
     *   <tool name="bash">
     *   ...guidelines...
     *   </tool>
     *
     * Tool-name attributes are XML-escaped. Guideline body text is trusted
     * registry content and is not rewritten.
     */
    private function buildGuidelines(): string
    {
        return $this->renderGroupedGuidelines($this->toolRegistry->permanentGuidelinesByTool($this->codeModeSurface()));
    }

    /**
     * @param list<string> $allowedToolNames
     *
     * @return array<string, string>
     */
    private function buildChildVariables(string $cwd, array $allowedToolNames, string $appendsContent): array
    {
        return [
            'available_tools_list' => $this->buildToolsListForNames(CodeModeUnsupportedTools::providerSurface($allowedToolNames)),
            'registered_guidelines' => $this->buildGuidelinesForNames(CodeModeUnsupportedTools::providerSurface($allowedToolNames)),
            'appends_part' => $appendsContent,
            'date' => date('Y-m-d'),
            'cwd' => $cwd,
        ];
    }

    /**
     * @param list<string>      $allowedToolNames
     * @param list<string>|null $allowedExtensions
     */
    private function buildChildAppendsContent(string $cwd, array $allowedToolNames, ?array $allowedExtensions = null): string
    {
        $parts = [];

        $homeDir = $this->pathResolver->getHomeDir();
        $homeAppend = $homeDir.'/.hatfield/APPEND_SYSTEM.md';
        if (is_file($homeAppend)) {
            $content = file_get_contents($homeAppend);
            if (false !== $content && '' !== $content) {
                $parts[] = $content;
            }
        }

        $projectAppend = $cwd.'/.hatfield/APPEND_SYSTEM.md';
        if (is_file($projectAppend)) {
            $content = file_get_contents($projectAppend);
            if (false !== $content && '' !== $content) {
                $parts[] = $content;
            }
        }

        $contributorOutput = $this->drainContributors($allowedExtensions);
        if ('' !== $contributorOutput) {
            // Opaque extension/user markdown: never parse or scrub contributor text.
            $parts[] = $contributorOutput;
        }

        if ([] === $parts) {
            return '';
        }

        $concatenated = implode("\n\n", $parts);
        $appendVariables = $this->buildChildVariables($cwd, $allowedToolNames, '');

        // Only {available_tools_list} and {registered_guidelines} inside APPEND_SYSTEM
        // are structurally filtered to the child permanent subset (TOOLS-R00). No post-render
        // text scrubbing — excluded tools must not appear in those placeholders at all.
        return $this->render($concatenated, $appendVariables);
    }

    /**
     * @param list<string> $allowedToolNames
     */
    private function buildToolsListForNames(array $allowedToolNames): string
    {
        return implode("\n", $this->toolRegistry->permanentToolLinesForNames($allowedToolNames));
    }

    /**
     * @param list<string> $allowedToolNames
     */
    private function buildGuidelinesForNames(array $allowedToolNames): string
    {
        return $this->renderGroupedGuidelines(
            $this->toolRegistry->permanentGuidelinesByTool($allowedToolNames),
        );
    }

    /**
     * @param array<string, list<string>> $grouped
     */
    private function renderGroupedGuidelines(array $grouped): string
    {
        if ([] === $grouped) {
            return '';
        }

        $blocks = [];
        foreach ($grouped as $toolName => $guidelines) {
            if ([] === $guidelines) {
                continue;
            }

            $escapedName = htmlspecialchars($toolName, \ENT_XML1 | \ENT_QUOTES, 'UTF-8');
            $blocks[] = '<tool name="'.$escapedName."\">\n".implode("\n", $guidelines)."\n</tool>";
        }

        return implode("\n", $blocks);
    }

    /**
     * Render a template using Symfony AI's StringTemplateRenderer.
     *
     * Placeholders use {variable} syntax (e.g. {date}, {cwd}).
     *
     * @param array<string, string> $variables
     */
    private function render(string $template, array $variables): string
    {
        return $this->templateRenderer->render(Template::string($template), $variables);
    }
}

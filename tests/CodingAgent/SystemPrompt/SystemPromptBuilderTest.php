<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\SystemPrompt;

use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Extension\ExtensionHookRegistry;
use Ineersa\CodingAgent\Extension\ExtensionRegistrationContext;
use Ineersa\CodingAgent\SystemPrompt\SystemPromptBuilder;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tool\ToolDefinitionDTO;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\Hatfield\ExtensionApi\Prompt\PromptContributorInterface;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\TemplateRenderer\StringTemplateRenderer;

/**
 * Tests for SystemPromptBuilder.
 *
 * Covers:
 * - Built-in template rendering with all placeholders
 * - Home/project SYSTEM.md override precedence
 * - Append template loading and rendering
 * - Placeholder substitution
 * - Dedupe rendering (tools list, guidelines)
 * - System message injection (integration)
 *
 * @group system-prompt
 */
final class SystemPromptBuilderTest extends TestCase
{
    private string $projectDir;
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->projectDir = ProjectDir::get();

        // Create a temp directory for test templates without polluting real .hatfield/
        $this->tmpDir = TestDirectoryIsolation::createOsTempDir('system_prompt_test');
        mkdir($this->tmpDir.'/.hatfield', 0777, true);
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
    }

    /* ───────── Built-in template rendering ───────── */

    public function testBuiltInTemplateRendersWithEmptyRegistry(): void
    {
        $builder = $this->createBuilder();

        $result = $builder->build([]);

        // The built-in config/SYSTEM.md is used when no override exists.
        // Verify key structural elements are present.
        $this->assertStringContainsString('You are a coding assistant in Hatfield.', $result);
        // Tools are declared by their schemas, not listed again.
        $this->assertStringNotContainsString('<available_tools>', $result);
        $this->assertStringContainsString('<context_channels>', $result);
        $this->assertStringContainsString('<available_agents>', $result);

        // Verify placeholders are replaced (empty values from empty registry)
        $this->assertStringNotContainsString('{available_tools_list}', $result);
        $this->assertStringNotContainsString('{registered_guidelines}', $result);
        $this->assertStringNotContainsString('{appends_part}', $result);
        $this->assertStringNotContainsString('{date}', $result);
        $this->assertStringNotContainsString('{cwd}', $result);

        // Verify date is present (any date in Y-m-d format)
        $this->assertMatchesRegularExpression('/\d{4}-\d{2}-\d{2}/', $result);

        // Verify CWD is present
        $this->assertStringContainsString($this->tmpDir, $result);
    }

    public function testBackgroundWaitingGuidanceDistinguishesMainFromChildren(): void
    {
        $builder = $this->createBuilder();
        $main = $builder->build([]);
        $child = $builder->buildChildHarnessFragment([]);

        $this->assertStringContainsString('<background_coordination>', $main);
        $this->assertStringNotContainsString('{background_coordination}', $main);
        $this->assertStringContainsString('Otherwise, end your turn', $main);
        $this->assertStringContainsString('completion resumes the conversation', $main);
        $this->assertStringContainsString('Do not claim completion', $main);
        $this->assertStringContainsString('Do not wait by polling', $main);
        $this->assertStringContainsString('diagnose a problem', $main);
        // Child lifecycle appears only when the run can launch or resume children.
        $this->assertStringNotContainsString('Subagents share files', $main);
        $withChildren = $builder->build(['agent_resume']);
        $this->assertStringContainsString('Subagents share files and cannot launch or resume children.', $withChildren);
        $this->assertStringContainsString('Act on child notices that need a decision or correction', $withChildren);
        $this->assertStringNotContainsString('<background_coordination>', $child);
        $this->assertStringNotContainsString('Do not wait by polling', $child);
        $this->assertStringContainsString('You are operating as a child agent', $child);
    }

    public function testProjectTemplateCanUseBackgroundCoordinationVariable(): void
    {
        file_put_contents($this->tmpDir.'/.hatfield/SYSTEM.md', 'Custom prompt: {background_coordination}');

        $result = $this->createBuilder()->build([]);

        $this->assertStringStartsWith('Custom prompt: After starting background work', $result);
        $this->assertStringContainsString('Do not wait by polling', $result);
        $this->assertStringNotContainsString('{background_coordination}', $result);
    }

    public function testBuiltInTemplateDoesNotContainHardcodedToolUsageBlock(): void
    {
        // The built-in SYSTEM.md must NOT hardcode tool usage details.
        // Tool guidance comes from registry-backed metadata via {available_tools_list}
        // and {registered_guidelines}, not a static <tool_usage> block.
        $builder = $this->createBuilder();

        $result = $builder->build([]);

        $this->assertStringNotContainsString('<tool_usage>', $result);
        $this->assertStringNotContainsString('</tool_usage>', $result);
    }

    public function testBuiltInTemplateWithRegisteredTools(): void
    {
        $registry = $this->createRegistryWithTools();
        $builder = $this->createBuilder($registry);

        $result = $builder->build($this->toolNames($registry));

        // The built-in template lists no tool lines; guidelines appear grouped by owning tool.
        $this->assertStringNotContainsString('- read: Read file contents', $result);

        $this->assertStringContainsString('<tool name="read">', $result);
        $this->assertStringContainsString('Use read for files', $result);
        $this->assertStringContainsString('<tool name="write">', $result);
        $this->assertStringContainsString('Use write for files', $result);
        $readPos = strpos($result, '<tool name="read">');
        $writePos = strpos($result, '<tool name="write">');
        $this->assertNotFalse($readPos);
        $this->assertNotFalse($writePos);
        $this->assertLessThan($writePos, $readPos);
    }

    public function testToolsListAndGuidelinesDeduped(): void
    {
        $registry = new ToolRegistry();
        $registry->registerTool(
            name: 'read',
            description: 'Read',
            parametersJsonSchema: [],
            handler: $this->dummyHandler(),
            promptLine: '- read: Read file contents',
            promptGuidelines: ['Read files as plain text', 'Read files as plain text'],
        );
        $registry->registerTool(
            name: 'read2',
            description: 'Read 2',
            parametersJsonSchema: [],
            handler: $this->dummyHandler(),
            promptLine: '- read: Read file contents',
            promptGuidelines: ['Read files as plain text', 'Use read for text files'],
        );

        // A custom template can still list tool lines.
        file_put_contents($this->tmpDir.'/.hatfield/SYSTEM.md', "{available_tools_list}\n{registered_guidelines}");
        $builder = $this->createBuilder($registry);
        $result = $builder->build($this->toolNames($registry));

        // Deduped lines: '- read: Read file contents' appears only once
        $this->assertSame(1, substr_count($result, '- read: Read file contents'));

        // Within-tool guideline dedupe for read; read2 still owns its own copy.
        $this->assertStringContainsString('<tool name="read">', $result);
        $this->assertStringContainsString('<tool name="read2">', $result);
        $this->assertSame(2, substr_count($result, 'Read files as plain text'));
        $this->assertSame(1, substr_count($result, 'Use read for text files'));
    }

    public function testPromptListsOnlyTheGivenProviderTools(): void
    {
        // The caller passes the run's resolved provider tool names; nothing else
        // registered gets a prompt line or guidelines.
        $builder = $this->createBuilder($this->createRegistryWithTools());

        $child = $builder->buildChildHarnessFragment(['read']);
        $this->assertStringContainsString('Use read for files', $child);
        $this->assertStringNotContainsString('Use write for files', $child);

        file_put_contents($this->tmpDir.'/.hatfield/SYSTEM.md', "{available_tools_list}\n{registered_guidelines}");
        $main = $builder->build(['write']);
        $this->assertStringContainsString('- write: Write file contents', $main);
        $this->assertStringContainsString('Use write for files', $main);
        $this->assertStringNotContainsString('- read: Read file contents', $main);
        $this->assertStringNotContainsString('Use read for files', $main);
    }

    /**
     * A run's own sections fill their placeholders in the built-in templates, the CLI and MCP
     * sections after the tool guidelines and the scratch directory after the working directory;
     * bash's guidelines stay its own. Empty sections leave no gap.
     */
    public function testRunSectionsFillTheirPlaceholdersAndBashKeepsOnlyItsGuidelines(): void
    {
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'bash', description: 'Bash', parametersJsonSchema: [], handler: $this->dummyHandler(), promptLine: '- bash: runs shell', promptGuidelines: ['Bash guide']);
        $sections = [
            'hatfield_cli' => '<hatfield_cli>cli</hatfield_cli>',
            'mcp_servers' => '<mcp_servers>servers</mcp_servers>',
            'scratch_directory' => '<scratch_directory>scratch</scratch_directory>',
        ];
        $builder = $this->createBuilder($registry);

        foreach ([$builder->build(['bash'], $sections), $builder->buildChildHarnessFragment(['bash'], $sections)] as $prompt) {
            $this->assertStringContainsString("<tool name=\"bash\">\nBash guide\n</tool>\n\n<hatfield_cli>cli</hatfield_cli>\n\n<mcp_servers>servers</mcp_servers>\n", $prompt);
            $this->assertStringEndsWith('Working directory: '.$this->tmpDir."\n<scratch_directory>scratch</scratch_directory>\n", $prompt);
        }
        foreach ([$builder->build(['bash']), $builder->buildChildHarnessFragment(['bash'])] as $prompt) {
            $this->assertStringNotContainsString('hatfield_cli', $prompt);
            $this->assertStringNotContainsString('scratch', $prompt);
            $this->assertStringNotContainsString("\n\n\n", $prompt);
        }
    }

    public function testGuidelinesRenderGroupedByToolWithEscapedNameAndNoEmptyGroups(): void
    {
        $registry = new ToolRegistry();
        $registry->registerTool(
            name: 'bash',
            description: 'Bash',
            parametersJsonSchema: [],
            handler: $this->dummyHandler(),
            promptLine: '- bash: runs shell',
            promptGuidelines: ['Bash guide A', 'Bash guide B'],
        );
        $registry->registerTool(
            name: 'empty_tool',
            description: 'No guidelines',
            parametersJsonSchema: [],
            handler: $this->dummyHandler(),
            promptLine: '- empty_tool: silent',
            promptGuidelines: [],
        );
        $registry->registerTool(
            name: 'weird"name',
            description: 'Needs attribute escaping',
            parametersJsonSchema: [],
            handler: $this->dummyHandler(),
            promptLine: '- weird: escaped name',
            promptGuidelines: ['Escaped owner guide'],
        );

        $builder = $this->createBuilder($registry);
        $result = $builder->build($this->toolNames($registry));

        $expected = <<<'XML'
<tool name="bash">
Bash guide A
Bash guide B
</tool>
<tool name="weird&quot;name">
Escaped owner guide
</tool>
XML;
        $this->assertStringContainsString($expected, $result);
        $this->assertStringNotContainsString('<tool name="empty_tool">', $result);
        $this->assertStringNotContainsString('name="weird"name"', $result);
    }

    public function testChildHarnessGuidelinesAreSubsetGrouped(): void
    {
        $registry = $this->createRegistryWithTools();
        $builder = $this->createBuilder($registry);

        $fragment = $builder->buildChildHarnessFragment(['read']);

        $this->assertStringContainsString('<tool name="read">', $fragment);
        $this->assertStringContainsString('Use read for files', $fragment);
        $this->assertStringNotContainsString('<tool name="write">', $fragment);
        $this->assertStringNotContainsString('Use write for files', $fragment);
    }

    /* ───────── Template override precedence ───────── */

    public function testProjectOverrideReplacesBuiltIn(): void
    {
        $projectSystemPath = $this->tmpDir.'/.hatfield/SYSTEM.md';
        file_put_contents($projectSystemPath, 'Custom project system prompt. Date: {date} CWD: {cwd}');

        $builder = $this->createBuilder();

        $result = $builder->build([]);

        $this->assertStringContainsString('Custom project system prompt.', $result);
        $this->assertStringNotContainsString('You are a coding assistant in Hatfield.', $result);
        $this->assertStringContainsString(date('Y-m-d'), $result);
        $this->assertStringContainsString($this->tmpDir, $result);
    }

    public function testHomeOverrideReplacesBuiltInWhenNoProjectOverride(): void
    {
        // SettingsPathResolver reads HOME env at construction time.
        // We set HOME temporarily to point at our test home dir.
        $homeDir = $this->tmpDir.'/home';
        mkdir($homeDir.'/.hatfield', 0777, true);
        file_put_contents($homeDir.'/.hatfield/SYSTEM.md', 'Home system prompt. Date: {date}');

        $oldHome = getenv('HOME');
        putenv('HOME='.$homeDir);

        try {
            // Use a different dir as cwd so project override isn't found
            $otherDir = $this->tmpDir.'/other';
            @mkdir($otherDir);

            // Builder captures HOME at construction through SettingsPathResolver.
            // CWD is sourced from AppConfig, so set it on the builder.
            $builder = $this->createBuilder(cwd: $otherDir);

            $result = $builder->build([]);

            $this->assertStringContainsString('Home system prompt.', $result);
            $this->assertStringNotContainsString('You are a coding assistant in Hatfield.', $result);
            $this->assertStringContainsString(date('Y-m-d'), $result);
        } finally {
            putenv('HOME='.($oldHome ?: ''));
        }
    }

    public function testProjectOverrideTakesPrecedenceOverHomeOverride(): void
    {
        $homeDir = $this->tmpDir.'/home';
        mkdir($homeDir.'/.hatfield', 0777, true);
        file_put_contents($homeDir.'/.hatfield/SYSTEM.md', 'Home system prompt.');

        file_put_contents($this->tmpDir.'/.hatfield/SYSTEM.md', 'Project system prompt.');

        $oldHome = getenv('HOME');
        putenv('HOME='.$homeDir);

        try {
            $builder = $this->createBuilder();

            $result = $builder->build([]);

            $this->assertStringContainsString('Project system prompt.', $result);
            $this->assertStringNotContainsString('Home system prompt.', $result);
        } finally {
            putenv('HOME='.($oldHome ?: ''));
        }
    }

    /* ───────── Append template rendering ───────── */

    public function testAppendTemplatesRenderedAndInserted(): void
    {
        // Add project APPEND_SYSTEM.md
        file_put_contents(
            $this->tmpDir.'/.hatfield/APPEND_SYSTEM.md',
            'Append content. Date: {date} CWD: {cwd}',
        );

        $builder = $this->createBuilder();

        $result = $builder->build([]);

        // Append content should be rendered
        $this->assertStringContainsString('Append content.', $result);
        $this->assertStringContainsString(date('Y-m-d'), $result);
        $this->assertStringContainsString($this->tmpDir, $result);

        // Built-in content should still be present
        $this->assertStringContainsString('You are a coding assistant in Hatfield.', $result);
    }

    public function testBothHomeAndProjectAppendTemplatesMerged(): void
    {
        $homeDir = $this->tmpDir.'/home';
        mkdir($homeDir.'/.hatfield', 0777, true);
        file_put_contents($homeDir.'/.hatfield/APPEND_SYSTEM.md', 'Home append: {cwd}');

        file_put_contents(
            $this->tmpDir.'/.hatfield/APPEND_SYSTEM.md',
            'Project append: {cwd}',
        );

        $oldHome = getenv('HOME');
        putenv('HOME='.$homeDir);

        try {
            $builder = $this->createBuilder();

            $result = $builder->build([]);

            // Home append appears first, then project append
            $this->assertStringContainsString('Home append: '.$this->tmpDir, $result);
            $this->assertStringContainsString('Project append: '.$this->tmpDir, $result);

            // Home content appears before project content
            $homePos = strpos($result, 'Home append:');
            $projectPos = strpos($result, 'Project append:');
            $this->assertNotFalse($homePos);
            $this->assertNotFalse($projectPos);
            $this->assertLessThan($projectPos, $homePos);
        } finally {
            putenv('HOME='.($oldHome ?: ''));
        }
    }

    public function testAppendTemplateDoesNotRecurseIntoAppendsPart(): void
    {
        // APPEND_SYSTEM.md that contains {appends_part}
        file_put_contents(
            $this->tmpDir.'/.hatfield/APPEND_SYSTEM.md',
            'Append with appends_part placeholder: [{appends_part}]',
        );

        $builder = $this->createBuilder();

        $result = $builder->build([]);

        // {appends_part} in append content should be empty (no recursion)
        $this->assertStringContainsString('Append with appends_part placeholder: []', $result);
    }

    public function testNoAppendTemplatesResultsInEmptyAppendsPart(): void
    {
        $builder = $this->createBuilder();

        $result = $builder->build([]);

        // {appends_part} in the built-in template should be replaced with empty string
        $this->assertStringNotContainsString('{appends_part}', $result);
    }

    public function testContributorDrainedWhenNoAppendFilesExist(): void
    {
        // The common case: no APPEND_SYSTEM.md files, but a prompt
        // contributor is registered. The contributor output MUST appear
        // in the rendered prompt — this is finding #1's regression test.
        $provider = new ExtensionHookRegistry();
        $provider->addPromptContributor(new class implements PromptContributorInterface {
            public function contribute(): string
            {
                return 'EXTENSION_WORKFLOW_RULES_MARKER';
            }
        });

        $builder = $this->createBuilder(promptContributorProvider: $provider);
        $result = $builder->build([]);

        $this->assertStringContainsString('EXTENSION_WORKFLOW_RULES_MARKER', $result);
    }

    public function testContributorAndAppendFileMerged(): void
    {
        // When BOTH a contributor AND an APPEND_SYSTEM.md file exist,
        // both outputs must appear in the rendered prompt.
        file_put_contents(
            $this->tmpDir.'/.hatfield/APPEND_SYSTEM.md',
            'Static rules from project.',
        );

        $provider = new ExtensionHookRegistry();
        $provider->addPromptContributor(new class implements PromptContributorInterface {
            public function contribute(): string
            {
                return 'Dynamic rules from extension.';
            }
        });

        $builder = $this->createBuilder(promptContributorProvider: $provider);
        $result = $builder->build([]);

        $this->assertStringContainsString('Static rules from project.', $result);
        $this->assertStringContainsString('Dynamic rules from extension.', $result);
    }

    public function testChildAppendsFilterExtensionContributorsAndNeverGetParentCoordination(): void
    {
        file_put_contents($this->tmpDir.'/.hatfield/APPEND_SYSTEM.md', 'Static rules. [{background_coordination}]');

        $provider = new ExtensionHookRegistry();
        $provider->addPromptContributor(new class implements PromptContributorInterface {
            public function contribute(): string
            {
                return 'Process rules.';
            }
        });
        ExtensionRegistrationContext::withOwner('Vendor\\SelectedExtension', static fn () => $provider->addPromptContributor(new class implements PromptContributorInterface {
            public function contribute(): string
            {
                return 'Selected extension rules.';
            }
        }));
        ExtensionRegistrationContext::withOwner('Vendor\\OtherExtension', static fn () => $provider->addPromptContributor(new class implements PromptContributorInterface {
            public function contribute(): string
            {
                return 'Other extension rules.';
            }
        }));
        $builder = $this->createBuilder(promptContributorProvider: $provider);

        $unrestricted = $builder->buildChildAppendsFragment([]);
        $selected = $builder->buildChildAppendsFragment([], ['Vendor\\SelectedExtension']);

        $this->assertSame('Static rules. [{background_coordination}]'."\n\n".'Process rules.'."\n\n".'Selected extension rules.'."\n\n".'Other extension rules.', $unrestricted);
        $this->assertSame('Static rules. [{background_coordination}]'."\n\n".'Process rules.'."\n\n".'Selected extension rules.', $selected);
        $this->assertStringContainsString('Static rules. [After starting background work', $builder->build([]));
    }

    /* ───────── Placeholder substitution ───────── */

    public function testAllPlaceholdersAreSubstituted(): void
    {
        $registry = $this->createRegistryWithTools();
        $builder = $this->createBuilder($registry);

        // Use a custom SYSTEM.md override that explicitly tests all placeholders
        file_put_contents($this->tmpDir.'/.hatfield/SYSTEM.md', implode("\n", [
            'Tools: [{available_tools_list}]',
            'Guidelines: [{registered_guidelines}]',
            'Appends: [{appends_part}]',
            'Date: [{date}]',
            'CWD: [{cwd}]',
        ]));

        file_put_contents(
            $this->tmpDir.'/.hatfield/APPEND_SYSTEM.md',
            'Extra guidelines: ignore',
        );

        $result = $builder->build($this->toolNames($registry));

        $this->assertStringContainsString('Tools: [- read: Read file contents'."\n".'- write: Write file contents]', $result);
        $this->assertStringContainsString(
            'Guidelines: [<tool name="read">'."\n".'Use read for files'."\n".'</tool>'."\n".'<tool name="write">'."\n".'Use write for files'."\n".'</tool>]',
            $result,
        );
        $this->assertStringContainsString('Appends: [Extra guidelines: ignore]', $result);
        $this->assertStringContainsString('Date: ['.date('Y-m-d').']', $result);
        $this->assertStringContainsString('CWD: ['.$this->tmpDir.']', $result);
    }

    public function testPlaceholdersAreSubstitutedInOverrideTemplate(): void
    {
        file_put_contents(
            $this->tmpDir.'/.hatfield/SYSTEM.md',
            '{date} at {cwd} with tools [{available_tools_list}]',
        );

        $builder = $this->createBuilder();

        $result = $builder->build([]);

        $this->assertStringContainsString(date('Y-m-d').' at '.$this->tmpDir.' with tools []', $result);
    }

    /* ───────── CWD handling ───────── */

    public function testCwdWithTrailingSlashDoesNotCauseDoubleSlash(): void
    {
        $trailingCwd = $this->tmpDir.'/';
        file_put_contents(
            $this->tmpDir.'/.hatfield/SYSTEM.md',
            'CWD: {cwd}',
        );

        // CWD is sourced from AppConfig; set it with trailing slash.
        $builder = $this->createBuilder(cwd: $trailingCwd);

        $result = $builder->build([]);

        // CWD in output should not have trailing slash
        $this->assertStringContainsString('CWD: '.$this->tmpDir, $result);
        $this->assertStringNotContainsString('CWD: '.$this->tmpDir.'/', $result);
        $this->assertStringNotContainsString('//.hatfield', $result);
    }

    public function testCwdFromConfigUsedForTemplateResolution(): void
    {
        file_put_contents(
            $this->tmpDir.'/.hatfield/SYSTEM.md',
            'CWD: {cwd}',
        );

        $builder = $this->createBuilder();

        // CWD comes from AppConfig (set to tmpDir in createBuilder).
        $result = $builder->build([]);

        $this->assertStringContainsString('CWD: '.$this->tmpDir, $result);
    }

    public function testEmptyCwdThrows(): void
    {
        // Create builder with empty CWD in AppConfig.
        $bogusDir = $this->tmpDir.'/bogus-project';
        $builder = $this->createBuilder(null, $bogusDir, '');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('CWD is not configured');

        $builder->build([]);
    }

    /* ───────── Error cases ───────── */

    public function testMissingBuiltInTemplateThrows(): void
    {
        // Create builder with a non-existent project dir so config/SYSTEM.md cannot be found.
        // CWD is set to a dir with no SYSTEM.md override, so built-in is used
        // (which also doesn't exist).
        $bogusDir = $this->tmpDir.'/nonexistent-project';
        $builder = $this->createBuilder(null, $bogusDir, $this->tmpDir.'/noprojectoverride');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Built-in SYSTEM.md not found');

        $builder->build([]);
    }

    /* ───────── Integration-style: InProcessAgentSessionClient injection ───────── */

    public function testSystemPromptIsPrependedAsFirstMessage(): void
    {
        // This test verifies that the SystemPromptBuilder produces output that
        // would be correctly injected as a system AgentMessage.
        // Verifies the builder output is non-empty and contains valid system
        // prompt text from the built-in template.

        $builder = $this->createBuilder();

        $systemPromptText = $builder->build([]);

        // The system prompt starts with the built-in content (no override).
        // It should be non-empty.
        $this->assertNotEmpty($systemPromptText);

        // Should begin with the SYSTEM.md content (role: 'system' message)
        $this->assertStringContainsString('You are a coding assistant in Hatfield.', $systemPromptText);
    }

    public function testToolGuidanceComesFromRegistryMetadataNotHardcodedBlock(): void
    {
        // Tools registered with guidelines get them rendered via {registered_guidelines}
        // rather than relying on a hardcoded <tool_usage> block in SYSTEM.md.
        $registry = new ToolRegistry();
        $registry->registerTool(
            name: 'read',
            description: 'Read text files',
            parametersJsonSchema: ['type' => 'object', 'properties' => ['path' => ['type' => 'string']]],
            handler: $this->dummyHandler(),
            promptLine: '- read: examines text files',
            promptGuidelines: ['Use read with offset/limit for targeted context.'],
        );
        $registry->registerTool(
            name: 'edit',
            description: 'Edit files via @@ hunks',
            parametersJsonSchema: [],
            handler: $this->dummyHandler(),
            promptLine: '- edit: applies @@ hunks',
            promptGuidelines: ['Provide @@ hunks with seek hints and context lines.'],
        );
        $registry->registerTool(
            name: 'bash',
            description: 'Execute shell commands',
            parametersJsonSchema: [],
            handler: $this->dummyHandler(),
            promptLine: '- bash: runs shell commands',
            promptGuidelines: ['Long-running commands may be offered to the user to move to background.'],
        );

        $builder = $this->createBuilder($registry);

        $result = $builder->build($this->toolNames($registry));

        // Prompt lines repeat the schemas and are not listed by the built-in template.
        $this->assertStringNotContainsString('examines text files', $result);

        // Registry guidelines must appear in the rendered prompt (via {registered_guidelines})
        $this->assertStringContainsString('targeted context', $result);
        $this->assertStringContainsString('seek hints', $result);
        $this->assertStringContainsString('move to background', $result);

        // The built-in template must NOT have a hardcoded <tool_usage> block
        $this->assertStringNotContainsString('<tool_usage>', $result);
    }

    public function testBuildChildHarnessFragmentFiltersTools(): void
    {
        $registry = $this->createRegistryWithTools();
        $builder = $this->createBuilder($registry);

        $fragment = $builder->buildChildHarnessFragment(['read']);

        $this->assertStringNotContainsString('<available_tools>', $fragment);
        $this->assertStringContainsString('<tool name="read">', $fragment);
        $this->assertStringNotContainsString('<tool name="write">', $fragment);
        $this->assertStringNotContainsString('<available_agents>', $fragment);
        $this->assertStringContainsString('Working directory:', $fragment);
    }

    /* ───────── Private helpers ───────── */

    private function createBuilder(
        ?ToolRegistryInterface $registry = null,
        ?string $projectDir = null,
        ?string $cwd = null,
        ?ExtensionHookRegistry $promptContributorProvider = null,
    ): SystemPromptBuilder {
        return new SystemPromptBuilder(
            toolRegistry: $registry ?? $this->createEmptyRegistry(),
            pathResolver: new SettingsPathResolver($projectDir ?? $this->projectDir),
            templateRenderer: new StringTemplateRenderer(),
            appConfig: new AppConfig(
                tui: new TuiConfig(theme: 'test'),
                logging: new LoggingConfig(),
                cwd: $cwd ?? $this->tmpDir,
            ),
            projectDir: $projectDir ?? $this->projectDir,
            promptContributorProvider: $promptContributorProvider,
        );
    }

    /** @return list<string> */
    private function toolNames(ToolRegistryInterface $registry): array
    {
        return array_map(static fn (ToolDefinitionDTO $tool): string => $tool->name, $registry->activeToolDefinitions());
    }

    private function createEmptyRegistry(): ToolRegistryInterface
    {
        return new ToolRegistry();
    }

    private function createRegistryWithTools(): ToolRegistryInterface
    {
        $registry = new ToolRegistry();
        $registry->registerTool(
            name: 'read',
            description: 'Read file contents',
            parametersJsonSchema: ['type' => 'object', 'properties' => ['path' => ['type' => 'string']]],
            handler: $this->dummyHandler(),
            promptLine: '- read: Read file contents',
            promptGuidelines: ['Use read for files'],
        );
        $registry->registerTool(
            name: 'write',
            description: 'Write file contents',
            parametersJsonSchema: ['type' => 'object', 'properties' => ['path' => ['type' => 'string'], 'content' => ['type' => 'string']]],
            handler: $this->dummyHandler(),
            promptLine: '- write: Write file contents',
            promptGuidelines: ['Use write for files'],
        );

        return $registry;
    }

    private function dummyHandler(): object
    {
        return new class {
            public function __invoke(array $arguments = []): string
            {
                return 'handler result';
            }
        };
    }

    /*
     * Recursively remove a directory.
     */
}

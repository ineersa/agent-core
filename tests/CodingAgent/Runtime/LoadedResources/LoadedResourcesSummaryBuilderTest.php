<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\LoadedResources;

use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDiscovery;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionParser;
use Ineersa\CodingAgent\Agent\Definition\AgentFrontmatterParser;
use Ineersa\CodingAgent\Config\AgentsConfig;
use Ineersa\CodingAgent\Config\Ai\AiCatalog;
use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\AppResourceLocator;
use Ineersa\CodingAgent\Config\ExtensionsConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\PromptsConfig;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Extension\ExtensionManager;
use Ineersa\CodingAgent\Markdown\MarkdownFrontmatterExtractor;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateFrontmatterParser;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateLoader;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplatesRuntimeConfig;
use Ineersa\CodingAgent\Runtime\Contract\LoadedResourceSectionDTO;
use Ineersa\CodingAgent\Runtime\Contract\LoadedResourcesSummaryDTO;
use Ineersa\CodingAgent\Runtime\LoadedResources\LoadedResourcesSummaryBuilder;
use Ineersa\CodingAgent\Skills\SkillDiscovery;
use Ineersa\CodingAgent\Skills\SkillsConfig;
use Ineersa\CodingAgent\Skills\Validation\SkillFrontmatterValidator;
use Ineersa\CodingAgent\SystemPrompt\AgentsContextDiscovery;
use Ineersa\CodingAgent\Tests\Support\ExtensionUpdateFixture;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Contract tests: skill, prompt, and agent collisions surface winner vs loser paths in summary DTO.
 */
final class LoadedResourcesSummaryBuilderTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = TestDirectoryIsolation::createOsTempDir('loaded-resources-builder');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
    }

    #[Test]
    public function testSkillCollisionWinnerAndIgnoredPathsPropagate(): void
    {
        $high = $this->tmpDir.'/high/myskill';
        $low = $this->tmpDir.'/low/myskill';
        mkdir($high, 0777, true);
        mkdir($low, 0777, true);
        file_put_contents($high.'/SKILL.md', "---\nname: myskill\ndescription: high\n---\n");
        file_put_contents($low.'/SKILL.md', "---\nname: myskill\ndescription: low\n---\n");

        $skillsConfig = new SkillsConfig(noSkills: true, skillsPaths: [$this->tmpDir.'/high', $this->tmpDir.'/low']);
        $skillDiscovery = new SkillDiscovery(
            config: $skillsConfig,
            pathResolver: new SettingsPathResolver($this->tmpDir),
            appConfig: $this->appConfig($this->tmpDir),
            extractor: new MarkdownFrontmatterExtractor(),
            resources: new AppResourceLocator($this->tmpDir),
            filesystem: new Filesystem(),
            frontmatterValidator: new SkillFrontmatterValidator(...AttributeSerializerValidatorTestFactory::create()),
            lockFactory: new LockFactory(new InMemoryStore()),
            logger: new NullLogger(),
        );

        $builder = new LoadedResourcesSummaryBuilder(
            agentsContextDiscovery: new AgentsContextDiscovery(
                pathResolver: new SettingsPathResolver($this->tmpDir),
                appConfig: $this->appConfig($this->tmpDir),
            ),
            skillDiscovery: $skillDiscovery,
            promptTemplateLoader: $this->emptyPromptLoader(),
            agentDefinitionDiscovery: $this->disabledAgentDiscovery(),
            extensionManager: $this->emptyExtensionManager(),
        );

        $summary = $builder->build([], []);
        $skills = $this->sectionByLabel($summary, 'Skills');

        $this->assertCount(1, $skills->conflicts);
        $this->assertSame('myskill', $skills->conflicts[0]->name);
        $this->assertStringContainsString('/high/myskill', $skills->conflicts[0]->winnerPath);
    }

    #[Test]
    public function testPromptCollisionWinnerAndLoserPathsPropagate(): void
    {
        $homeDir = $this->tmpDir.'/home';
        $cwd = $this->tmpDir.'/project';
        mkdir($homeDir, 0777, true);
        mkdir($cwd, 0777, true);
        mkdir($homeDir.'/.hatfield/prompts', 0777, true);
        mkdir($cwd.'/.hatfield/prompts', 0777, true);
        $globalFile = $homeDir.'/.hatfield/prompts/review.md';
        $projectFile = $cwd.'/.hatfield/prompts/review.md';
        file_put_contents($globalFile, "Global review.\n");
        file_put_contents($projectFile, "Project review.\n");

        $pathResolver = new SettingsPathResolver('/app', $homeDir);
        $promptLoader = new PromptTemplateLoader(
            promptsConfig: new PromptsConfig(),
            runtimeConfig: new PromptTemplatesRuntimeConfig(),
            pathResolver: $pathResolver,
            cwd: $cwd,
            frontmatterParser: new PromptTemplateFrontmatterParser(new MarkdownFrontmatterExtractor()),
            logger: new NullLogger(),
        );

        $builder = new LoadedResourcesSummaryBuilder(
            agentsContextDiscovery: new AgentsContextDiscovery(
                pathResolver: new SettingsPathResolver($this->tmpDir),
                appConfig: $this->appConfig($cwd),
            ),
            skillDiscovery: $this->emptySkillDiscovery($cwd),
            promptTemplateLoader: $promptLoader,
            agentDefinitionDiscovery: $this->disabledAgentDiscovery(),
            extensionManager: $this->emptyExtensionManagerForCwd($cwd),
        );

        $summary = $builder->build([], []);
        $prompts = $this->sectionByLabel($summary, 'Prompts');

        $this->assertCount(1, $prompts->conflicts);
        $this->assertSame('review', $prompts->conflicts[0]->name);
        $this->assertSame($globalFile, $prompts->conflicts[0]->winnerPath);
        $this->assertSame($projectFile, $prompts->conflicts[0]->loserPath);
    }

    #[Test]
    public function testAiCatalogSkewAddsWarningConflictSection(): void
    {
        $home = $this->tmpDir.'/home';
        mkdir($home.'/.hatfield', 0777, true);
        $catalogPath = $this->tmpDir.'/ai-catalog.yaml';
        file_put_contents($catalogPath, "version: 2\nproviders: {}\n");
        file_put_contents($home.'/.hatfield/ai-catalog.yaml', "version: 1\nproviders: {}\n");

        $builder = new LoadedResourcesSummaryBuilder(
            agentsContextDiscovery: new AgentsContextDiscovery(
                pathResolver: new SettingsPathResolver($this->tmpDir),
                appConfig: $this->appConfig($this->tmpDir),
            ),
            skillDiscovery: $this->emptySkillDiscovery($this->tmpDir),
            promptTemplateLoader: $this->emptyPromptLoader(),
            agentDefinitionDiscovery: $this->disabledAgentDiscovery(),
            extensionManager: $this->emptyExtensionManager(),
            aiCatalog: new AiCatalog($catalogPath, $home),
        );

        $summary = $builder->build([], []);
        $section = $this->sectionByLabel($summary, 'AI Catalog');

        $this->assertSame('AI Catalog', $section->label);
        $this->assertSame([], $section->items);
        $this->assertCount(1, $section->conflicts);
        $this->assertSame('AI Catalog', $section->conflicts[0]->name);
        $this->assertSame('', $section->conflicts[0]->winnerPath);
        $this->assertSame('update available — run `hatfield providers:update`', $section->conflicts[0]->message);
        $this->assertContains($section, $summary->nonEmptySections());
    }

    #[Test]
    public function testBrokenAiCatalogAddsWarningWithParserMessageOnOneLine(): void
    {
        $home = $this->tmpDir.'/home';
        mkdir($home.'/.hatfield', 0777, true);
        $catalogPath = $this->tmpDir.'/ai-catalog.yaml';
        file_put_contents($catalogPath, "version: 2\nproviders: {}\n");
        file_put_contents($home.'/.hatfield/ai-catalog.yaml', "version: 1\nproviders:\n    zai: {label: [\n");
        $builder = new LoadedResourcesSummaryBuilder(
            agentsContextDiscovery: new AgentsContextDiscovery(
                pathResolver: new SettingsPathResolver($this->tmpDir),
                appConfig: $this->appConfig($this->tmpDir),
            ),
            skillDiscovery: $this->emptySkillDiscovery($this->tmpDir),
            promptTemplateLoader: $this->emptyPromptLoader(),
            agentDefinitionDiscovery: $this->disabledAgentDiscovery(),
            extensionManager: $this->emptyExtensionManager(),
            aiCatalog: new AiCatalog($catalogPath, $home),
        );

        $section = $this->sectionByLabel($builder->build([], []), 'AI Catalog');

        $this->assertCount(1, $section->conflicts);
        $message = $section->conflicts[0]->message;
        $this->assertStringContainsString('using the bundled catalog', $message);
        $this->assertStringContainsString($home.'/.hatfield/ai-catalog.yaml', $message);
        $this->assertStringContainsString('Malformed inline YAML string', $message);
        $this->assertStringNotContainsString("\n", $message);
    }

    #[Test]
    public function testStaleDefaultModelAddsWarningConflictSection(): void
    {
        $appConfig = new AppConfig(
            cwd: $this->tmpDir,
            logging: new LoggingConfig(),
            tui: new TuiConfig(theme: 'default', themePaths: []),
            ai: new AiConfig(defaultModel: 'deepseek/deepseek-v4-pro'),
            staleDefaultModel: 'openai/gpt-5',
        );

        $builder = new LoadedResourcesSummaryBuilder(
            agentsContextDiscovery: new AgentsContextDiscovery(
                pathResolver: new SettingsPathResolver($this->tmpDir),
                appConfig: $appConfig,
            ),
            skillDiscovery: $this->emptySkillDiscovery($this->tmpDir),
            promptTemplateLoader: $this->emptyPromptLoader(),
            agentDefinitionDiscovery: $this->disabledAgentDiscovery(),
            extensionManager: $this->emptyExtensionManager(),
            appConfig: $appConfig,
        );

        $summary = $builder->build([], []);
        $section = $this->sectionByLabel($summary, 'Default model');

        $this->assertSame('Default model', $section->label);
        $this->assertSame([], $section->items);
        $this->assertCount(1, $section->conflicts);
        $this->assertSame('openai/gpt-5', $section->conflicts[0]->name);
        $this->assertSame('', $section->conflicts[0]->winnerPath);
        $this->assertSame('unavailable — using deepseek/deepseek-v4-pro', $section->conflicts[0]->message);
        $this->assertContains($section, $summary->nonEmptySections());
    }

    #[Test]
    public function testStaleDefaultModelAbsentWhenNull(): void
    {
        $appConfig = $this->appConfig($this->tmpDir);
        $builder = new LoadedResourcesSummaryBuilder(
            agentsContextDiscovery: new AgentsContextDiscovery(
                pathResolver: new SettingsPathResolver($this->tmpDir),
                appConfig: $appConfig,
            ),
            skillDiscovery: $this->emptySkillDiscovery($this->tmpDir),
            promptTemplateLoader: $this->emptyPromptLoader(),
            agentDefinitionDiscovery: $this->disabledAgentDiscovery(),
            extensionManager: $this->emptyExtensionManager(),
            appConfig: $appConfig,
        );

        foreach ($builder->build([], [])->sections as $section) {
            $this->assertNotSame('Default model', $section->label);
        }
    }

    #[Test]
    public function testAiCatalogAbsentWhenNoSkewOrNullCatalog(): void
    {
        $withoutCatalog = new LoadedResourcesSummaryBuilder(
            agentsContextDiscovery: new AgentsContextDiscovery(
                pathResolver: new SettingsPathResolver($this->tmpDir),
                appConfig: $this->appConfig($this->tmpDir),
            ),
            skillDiscovery: $this->emptySkillDiscovery($this->tmpDir),
            promptTemplateLoader: $this->emptyPromptLoader(),
            agentDefinitionDiscovery: $this->disabledAgentDiscovery(),
            extensionManager: $this->emptyExtensionManager(),
        );

        foreach ($withoutCatalog->build([], [])->sections as $section) {
            $this->assertNotSame('AI Catalog', $section->label);
        }

        $home = $this->tmpDir.'/home-equal';
        mkdir($home.'/.hatfield', 0777, true);
        $catalogPath = $this->tmpDir.'/ai-catalog-equal.yaml';
        file_put_contents($catalogPath, "version: 1\nproviders: {}\n");
        file_put_contents($home.'/.hatfield/ai-catalog.yaml', "version: 1\nproviders: {}\n");

        $equal = new LoadedResourcesSummaryBuilder(
            agentsContextDiscovery: new AgentsContextDiscovery(
                pathResolver: new SettingsPathResolver($this->tmpDir),
                appConfig: $this->appConfig($this->tmpDir),
            ),
            skillDiscovery: $this->emptySkillDiscovery($this->tmpDir),
            promptTemplateLoader: $this->emptyPromptLoader(),
            agentDefinitionDiscovery: $this->disabledAgentDiscovery(),
            extensionManager: $this->emptyExtensionManager(),
            aiCatalog: new AiCatalog($catalogPath, $home),
        );

        foreach ($equal->build([], [])->sections as $section) {
            $this->assertNotSame('AI Catalog', $section->label);
        }
    }

    #[Test]
    public function testAgentCollisionWinnerAndLoserPathsPropagate(): void
    {
        $homeDir = $this->tmpDir.'/home';
        $cwd = $this->tmpDir.'/project';
        mkdir($homeDir, 0777, true);
        mkdir($cwd, 0777, true);
        mkdir($homeDir.'/.hatfield/agents', 0777, true);
        mkdir($cwd.'/.agents', 0777, true);
        // Scope-before-specificity: user Hatfield wins over project generic .agents.
        $winner = $homeDir.'/.hatfield/agents/collide.md';
        $loser = $cwd.'/.agents/collide.md';
        file_put_contents($winner, "---\nname: collide\ndescription: User-hatfield version\ntools: [read]\n---\n");
        file_put_contents($loser, "---\nname: collide\ndescription: Project-agents version\ntools: [read]\n---\n");

        $pathResolver = new SettingsPathResolver($this->tmpDir, $homeDir);
        $agentDiscovery = new AgentDefinitionDiscovery(
            agentsConfig: new AgentsConfig(),
            pathResolver: $pathResolver,
            parser: $this->agentDefinitionParser(),
            cwd: $cwd,
        );

        $builder = new LoadedResourcesSummaryBuilder(
            agentsContextDiscovery: new AgentsContextDiscovery(
                pathResolver: new SettingsPathResolver($this->tmpDir),
                appConfig: $this->appConfig($cwd),
            ),
            skillDiscovery: $this->emptySkillDiscovery($cwd),
            promptTemplateLoader: $this->emptyPromptLoaderForCwd($cwd),
            agentDefinitionDiscovery: $agentDiscovery,
            extensionManager: $this->emptyExtensionManagerForCwd($cwd),
        );

        $summary = $builder->build([], []);
        $agents = $this->sectionByLabel($summary, 'Agents');

        $this->assertCount(1, $agents->conflicts);
        $this->assertSame('collide', $agents->conflicts[0]->name);
        $this->assertSame($winner, $agents->conflicts[0]->winnerPath);
        $this->assertSame($loser, $agents->conflicts[0]->loserPath);
    }

    #[Test]
    public function testLoadProblemsOfPromptsAndAgentsAreShownWithTheirReason(): void
    {
        $template = $this->tmpDir.'/broken.md';
        file_put_contents($template, "---\ndescription: [\n---\nBody\n");
        $pathResolver = new SettingsPathResolver($this->tmpDir, $this->tmpDir.'/home');
        $builder = new LoadedResourcesSummaryBuilder(
            agentsContextDiscovery: new AgentsContextDiscovery(pathResolver: $pathResolver, appConfig: $this->appConfig($this->tmpDir)),
            skillDiscovery: $this->emptySkillDiscovery($this->tmpDir),
            promptTemplateLoader: new PromptTemplateLoader(
                promptsConfig: new PromptsConfig([$template]),
                runtimeConfig: new PromptTemplatesRuntimeConfig(),
                pathResolver: $pathResolver,
                cwd: $this->tmpDir,
                frontmatterParser: new PromptTemplateFrontmatterParser(new MarkdownFrontmatterExtractor()),
                logger: new NullLogger(),
            ),
            agentDefinitionDiscovery: new AgentDefinitionDiscovery(
                agentsConfig: new AgentsConfig(paths: [$this->tmpDir.'/missing-agents']),
                pathResolver: $pathResolver,
                parser: $this->agentDefinitionParser(),
                cwd: $this->tmpDir,
            ),
            extensionManager: $this->emptyExtensionManager(),
        );

        $summary = $builder->build([], []);

        $prompts = $this->sectionByLabel($summary, 'Prompts')->conflicts;
        $this->assertCount(1, $prompts);
        $this->assertSame('broken.md', $prompts[0]->name);
        $this->assertStringContainsString('could not be parsed: Malformed inline YAML string', $prompts[0]->message);
        $agents = $this->sectionByLabel($summary, 'Agents')->conflicts;
        $this->assertCount(1, $agents);
        $this->assertSame('missing-agents', $agents[0]->name);
        $this->assertSame('Agent definition path not found: '.$this->tmpDir.'/missing-agents', $agents[0]->message);
    }

    private function sectionByLabel(LoadedResourcesSummaryDTO $summary, string $label): LoadedResourceSectionDTO
    {
        foreach ($summary->sections as $section) {
            if ($label === $section->label) {
                return $section;
            }
        }

        $this->fail('Missing section: '.$label);
    }

    private function appConfig(string $cwd): AppConfig
    {
        return new AppConfig(
            cwd: $cwd,
            logging: new LoggingConfig(),
            tui: new TuiConfig(theme: 'default', themePaths: []),
        );
    }

    private function emptyPromptLoader(): PromptTemplateLoader
    {
        return new PromptTemplateLoader(
            promptsConfig: new PromptsConfig(),
            runtimeConfig: (static function (): PromptTemplatesRuntimeConfig {
                $c = new PromptTemplatesRuntimeConfig();
                $c->noPromptTemplates = true;

                return $c;
            })(),
            pathResolver: new SettingsPathResolver($this->tmpDir),
            cwd: $this->tmpDir,
            frontmatterParser: new PromptTemplateFrontmatterParser(new MarkdownFrontmatterExtractor()),
            logger: new NullLogger(),
        );
    }

    private function disabledAgentDiscovery(): AgentDefinitionDiscovery
    {
        return new AgentDefinitionDiscovery(
            agentsConfig: new AgentsConfig(enabled: false),
            pathResolver: new SettingsPathResolver($this->tmpDir),
            parser: new AgentDefinitionParser(new AgentFrontmatterParser(new MarkdownFrontmatterExtractor()), $this->createStub(DenormalizerInterface::class), $this->createStub(ValidatorInterface::class)),
            cwd: $this->tmpDir,
        );
    }

    private function emptySkillDiscovery(string $cwd): SkillDiscovery
    {
        $skillsConfig = new SkillsConfig(noSkills: true);

        return new SkillDiscovery(
            config: $skillsConfig,
            pathResolver: new SettingsPathResolver($this->tmpDir),
            appConfig: $this->appConfig($cwd),
            extractor: new MarkdownFrontmatterExtractor(),
            resources: new AppResourceLocator($this->tmpDir),
            filesystem: new Filesystem(),
            frontmatterValidator: new SkillFrontmatterValidator(...AttributeSerializerValidatorTestFactory::create()),
            lockFactory: new LockFactory(new InMemoryStore()),
            logger: new NullLogger(),
        );
    }

    private function agentDefinitionParser(): AgentDefinitionParser
    {
        $reflectionExtractor = new ReflectionExtractor();
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $objectNormalizer = new ObjectNormalizer(
            classMetadataFactory: $classMetadataFactory,
            nameConverter: null,
            propertyAccessor: PropertyAccess::createPropertyAccessor(),
            propertyTypeExtractor: $reflectionExtractor,
        );
        $serializer = new Serializer(normalizers: [$objectNormalizer], encoders: []);
        $validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator();

        return new AgentDefinitionParser(
            frontmatterParser: new AgentFrontmatterParser(new MarkdownFrontmatterExtractor()),
            denormalizer: $serializer,
            validator: $validator,
        );
    }

    private function emptyPromptLoaderForCwd(string $cwd): PromptTemplateLoader
    {
        return new PromptTemplateLoader(
            promptsConfig: new PromptsConfig(),
            runtimeConfig: (static function (): PromptTemplatesRuntimeConfig {
                $c = new PromptTemplatesRuntimeConfig();
                $c->noPromptTemplates = true;

                return $c;
            })(),
            pathResolver: new SettingsPathResolver($this->tmpDir),
            cwd: $cwd,
            frontmatterParser: new PromptTemplateFrontmatterParser(new MarkdownFrontmatterExtractor()),
            logger: new NullLogger(),
        );
    }

    private function emptyExtensionManagerForCwd(string $cwd): ExtensionManager
    {
        $config = new AppConfig(
            cwd: $cwd,
            logging: new LoggingConfig(),
            tui: new TuiConfig(theme: 'default', themePaths: []),
            extensions: new ExtensionsConfig(enabled: []),
        );

        return new ExtensionManager(
            config: $config,
            extensionApi: $this->createStub(ExtensionApiInterface::class),
            logger: new NullLogger(),
            eventDispatcher: new EventDispatcher(),
            pathResolver: new SettingsPathResolver('/tmp', '/tmp/home'),
            locks: ExtensionUpdateFixture::locks(),
        );
    }

    private function emptyExtensionManager(): ExtensionManager
    {
        $config = $this->appConfig($this->tmpDir);
        $config = new AppConfig(
            cwd: $this->tmpDir,
            logging: new LoggingConfig(),
            tui: new TuiConfig(theme: 'default', themePaths: []),
            extensions: new ExtensionsConfig(enabled: []),
        );

        return new ExtensionManager(
            config: $config,
            extensionApi: $this->createStub(ExtensionApiInterface::class),
            logger: new NullLogger(),
            eventDispatcher: new EventDispatcher(),
            pathResolver: new SettingsPathResolver('/tmp', '/tmp/home'),
            locks: ExtensionUpdateFixture::locks(),
        );
    }
}

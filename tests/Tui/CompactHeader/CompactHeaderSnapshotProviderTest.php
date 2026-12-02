<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\CompactHeader;

use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDiscovery;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionParser;
use Ineersa\CodingAgent\Agent\Definition\AgentFrontmatterParser;
use Ineersa\CodingAgent\Config\AgentsConfig;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\AppResourceLocator;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\PromptsConfig;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Markdown\MarkdownFrontmatterExtractor;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateArgumentParser;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateFrontmatterParser;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateLoader;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateService;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplatesRuntimeConfig;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateSubstitutor;
use Ineersa\CodingAgent\Skills\SkillDiscovery;
use Ineersa\CodingAgent\Skills\SkillsConfig;
use Ineersa\CodingAgent\Skills\Validation\SkillFrontmatterValidator;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Tui\CompactHeader\CompactHeaderSnapshotProvider;
use Ineersa\Tui\CompactHeader\McpStatusSnapshotProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Validation;

final class CompactHeaderSnapshotProviderTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = TestDirectoryIsolation::createProjectTempDir('compact-header-provider');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
    }

    #[Test]
    public function aggregatesPromptsSkillsAgentsAndMcp(): void
    {
        $this->writePrompt('review', "---\ndescription: Review\n---\nBody\n");
        $this->writePrompt('plan', "---\ndescription: Plan\n---\nBody\n");
        $promptCatalog = $this->promptService();

        mkdir($this->tmpDir.'/.agents/skills/castor', 0777, true);
        file_put_contents(
            $this->tmpDir.'/.agents/skills/castor/SKILL.md',
            "---\nname: castor\ndescription: Castor\n---\n",
        );

        $skillDiscovery = new SkillDiscovery(
            config: new SkillsConfig(),
            pathResolver: new SettingsPathResolver($this->tmpDir, $this->tmpDir),
            appConfig: $this->appConfig(),
            extractor: new MarkdownFrontmatterExtractor(),
            resources: new AppResourceLocator($this->tmpDir),
            filesystem: new Filesystem(),
            frontmatterValidator: new SkillFrontmatterValidator(...AttributeSerializerValidatorTestFactory::create()),
            lockFactory: new LockFactory(new InMemoryStore()),
            logger: new NullLogger(),
        );

        $agentsDir = $this->tmpDir.'/.hatfield/agents';
        mkdir($agentsDir, 0777, true);
        file_put_contents($agentsDir.'/scout.md', "---\nname: scout\ndescription: Scout\n---\n");
        file_put_contents($agentsDir.'/worker.md', "---\nname: worker\ndescription: Worker\n---\n");

        $agentDiscovery = new AgentDefinitionDiscovery(
            agentsConfig: new AgentsConfig(enabled: true),
            pathResolver: new SettingsPathResolver($this->tmpDir, $this->tmpDir),
            parser: $this->agentParser(),
            cwd: $this->tmpDir,
        );

        $mcpStore = $this->createStub(McpToolCatalogStoreInterface::class);
        $mcpStore->method('read')->willReturn(new McpToolCatalogDTO(
            servers: [
                'browser' => new McpServerCatalogEntryDTO('browser', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: []),
                'bad' => new McpServerCatalogEntryDTO('bad', 'stdio', McpServerCatalogStatusEnum::FAILED, errorMessage: 'x'),
            ],
        ));

        $snapshot = (new CompactHeaderSnapshotProvider($promptCatalog, $skillDiscovery, $agentDiscovery, new McpStatusSnapshotProvider($mcpStore, $this->createMcpConfigLoader())))->build('sess-1');

        $this->assertSame(['plan', 'review'], $snapshot->prompts);
        $this->assertSame(['castor'], $snapshot->skills);
        $this->assertSame(['scout', 'worker'], $snapshot->agentNames);
        $this->assertCount(2, $snapshot->mcpServers);
        $byName = [];
        foreach ($snapshot->mcpServers as $entry) {
            $byName[$entry->name] = $entry;
        }
        $this->assertTrue($byName['browser']->isConnected);
        $this->assertFalse($byName['bad']->isConnected);
    }

    #[Test]
    public function emptySessionIdSkipsMcpRead(): void
    {
        $promptCatalog = $this->promptService();

        $skillDiscovery = new SkillDiscovery(
            config: new SkillsConfig(noSkills: true),
            pathResolver: new SettingsPathResolver($this->tmpDir, $this->tmpDir),
            appConfig: $this->appConfig(),
            extractor: new MarkdownFrontmatterExtractor(),
            resources: new AppResourceLocator($this->tmpDir),
            filesystem: new Filesystem(),
            frontmatterValidator: new SkillFrontmatterValidator(...AttributeSerializerValidatorTestFactory::create()),
            lockFactory: new LockFactory(new InMemoryStore()),
            logger: new NullLogger(),
        );

        $agentDiscovery = new AgentDefinitionDiscovery(
            agentsConfig: new AgentsConfig(enabled: false),
            pathResolver: new SettingsPathResolver($this->tmpDir, $this->tmpDir),
            parser: $this->agentParser(),
            cwd: $this->tmpDir,
        );

        $mcpStore = $this->createStub(McpToolCatalogStoreInterface::class);
        $mcpStore->method('read')->willReturnCallback(static function (string $runId): never {
            if ('' === $runId) {
                throw new \RuntimeException('must not be called');
            }
            throw new \RuntimeException('unexpected');
        });

        $snapshot = (new CompactHeaderSnapshotProvider($promptCatalog, $skillDiscovery, $agentDiscovery, new McpStatusSnapshotProvider($mcpStore, $this->createMcpConfigLoader())))->build('');

        $this->assertSame([], $snapshot->mcpServers);
    }

    #[Test]
    public function nonEmptySessionIdReadsMcpCatalog(): void
    {
        $promptCatalog = $this->promptService();

        $skillDiscovery = new SkillDiscovery(
            config: new SkillsConfig(noSkills: true),
            pathResolver: new SettingsPathResolver($this->tmpDir, $this->tmpDir),
            appConfig: $this->appConfig(),
            extractor: new MarkdownFrontmatterExtractor(),
            resources: new AppResourceLocator($this->tmpDir),
            filesystem: new Filesystem(),
            frontmatterValidator: new SkillFrontmatterValidator(...AttributeSerializerValidatorTestFactory::create()),
            lockFactory: new LockFactory(new InMemoryStore()),
            logger: new NullLogger(),
        );

        $agentDiscovery = new AgentDefinitionDiscovery(
            agentsConfig: new AgentsConfig(enabled: false),
            pathResolver: new SettingsPathResolver($this->tmpDir, $this->tmpDir),
            parser: $this->agentParser(),
            cwd: $this->tmpDir,
        );

        $mcpStore = $this->createMock(McpToolCatalogStoreInterface::class);
        $mcpStore->expects($this->once())->method('read')->with('sess-nonempty')->willReturn(null);

        (new CompactHeaderSnapshotProvider($promptCatalog, $skillDiscovery, $agentDiscovery, new McpStatusSnapshotProvider($mcpStore, $this->createMcpConfigLoader())))->build('sess-nonempty');
    }

    #[Test]
    public function nullMcpCatalogOmitsServers(): void
    {
        $promptCatalog = $this->promptService();

        $skillDiscovery = new SkillDiscovery(
            config: new SkillsConfig(noSkills: true),
            pathResolver: new SettingsPathResolver($this->tmpDir, $this->tmpDir),
            appConfig: $this->appConfig(),
            extractor: new MarkdownFrontmatterExtractor(),
            resources: new AppResourceLocator($this->tmpDir),
            filesystem: new Filesystem(),
            frontmatterValidator: new SkillFrontmatterValidator(...AttributeSerializerValidatorTestFactory::create()),
            lockFactory: new LockFactory(new InMemoryStore()),
            logger: new NullLogger(),
        );

        $agentDiscovery = new AgentDefinitionDiscovery(
            agentsConfig: new AgentsConfig(enabled: false),
            pathResolver: new SettingsPathResolver($this->tmpDir, $this->tmpDir),
            parser: $this->agentParser(),
            cwd: $this->tmpDir,
        );

        $mcpStore = $this->createStub(McpToolCatalogStoreInterface::class);
        $mcpStore->method('read')->willReturn(null);

        $snapshot = (new CompactHeaderSnapshotProvider($promptCatalog, $skillDiscovery, $agentDiscovery, new McpStatusSnapshotProvider($mcpStore, $this->createMcpConfigLoader())))->build('sess-2');

        $this->assertSame([], $snapshot->mcpServers);
        $this->assertTrue($snapshot->isEmpty());
    }

    #[Test]
    public function mcpAvailabilityComesFromConfigLoader(): void
    {
        $json = <<<'JSON'
{
  "mcpServers": {
    "context7": {
      "url": "https://example.test/context7"
    },
    "websearch": {
      "url": "https://example.test/websearch",
      "availability": "specific"
    }
  }
}
JSON;
        mkdir($this->tmpDir.'/.hatfield', 0777, true);
        file_put_contents($this->tmpDir.'/.hatfield/mcp.json', $json);

        $promptCatalog = $this->promptService();

        $skillDiscovery = new SkillDiscovery(
            config: new SkillsConfig(noSkills: true),
            pathResolver: new SettingsPathResolver($this->tmpDir, $this->tmpDir),
            appConfig: $this->appConfig(),
            extractor: new MarkdownFrontmatterExtractor(),
            resources: new AppResourceLocator($this->tmpDir),
            filesystem: new Filesystem(),
            frontmatterValidator: new SkillFrontmatterValidator(...AttributeSerializerValidatorTestFactory::create()),
            lockFactory: new LockFactory(new InMemoryStore()),
            logger: new NullLogger(),
        );

        $agentDiscovery = new AgentDefinitionDiscovery(
            agentsConfig: new AgentsConfig(enabled: false),
            pathResolver: new SettingsPathResolver($this->tmpDir, $this->tmpDir),
            parser: $this->agentParser(),
            cwd: $this->tmpDir,
        );

        $mcpStore = $this->createStub(McpToolCatalogStoreInterface::class);
        $mcpStore->method('read')->willReturn(new McpToolCatalogDTO(
            servers: [
                'context7' => new McpServerCatalogEntryDTO('context7', 'http', McpServerCatalogStatusEnum::CONNECTED, tools: [new McpToolDefinitionDTO('context7_a', 'context7', 'a', '', []), new McpToolDefinitionDTO('context7_b', 'context7', 'b', '', [])]),
                'websearch' => new McpServerCatalogEntryDTO('websearch', 'http', McpServerCatalogStatusEnum::CONNECTED, tools: [new McpToolDefinitionDTO('websearch_x', 'websearch', 'x', '', [])]),
            ],
        ));

        $snapshot = (new CompactHeaderSnapshotProvider(
            $promptCatalog,
            $skillDiscovery,
            $agentDiscovery,
            new McpStatusSnapshotProvider($mcpStore, $this->createMcpConfigLoader()),
        ))->build('sess-avail');

        $byName = [];
        foreach ($snapshot->mcpServers as $entry) {
            $byName[$entry->name] = $entry;
        }

        $this->assertTrue($byName['context7']->isGlobal);
        $this->assertFalse($byName['websearch']->isGlobal);
    }

    private function appConfig(): AppConfig
    {
        return new AppConfig(
            tui: new TuiConfig(theme: 'default', themePaths: []),
            logging: new LoggingConfig(),
            cwd: $this->tmpDir,
        );
    }

    private function createMcpConfigLoader(): McpConfigLoader
    {
        return TestMcpConfigLoaderFactory::create(
            new SettingsPathResolver($this->tmpDir, $this->tmpDir),
            $this->tmpDir,
        );
    }

    private function agentParser(): AgentDefinitionParser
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
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        return new AgentDefinitionParser(
            frontmatterParser: new AgentFrontmatterParser(new MarkdownFrontmatterExtractor()),
            denormalizer: $serializer,
            validator: $validator,
        );
    }

    private function promptService(): PromptTemplateService
    {
        $loader = new PromptTemplateLoader(
            promptsConfig: new PromptsConfig(),
            runtimeConfig: new PromptTemplatesRuntimeConfig(),
            pathResolver: new SettingsPathResolver($this->tmpDir, $this->tmpDir),
            cwd: $this->tmpDir,
            frontmatterParser: new PromptTemplateFrontmatterParser(new MarkdownFrontmatterExtractor()),
            logger: new TestLogger(),
        );

        return new PromptTemplateService(
            $loader,
            new PromptTemplateArgumentParser(),
            new PromptTemplateSubstitutor(),
        );
    }

    private function writePrompt(string $name, string $contents): void
    {
        $directory = $this->tmpDir.'/.hatfield/prompts';
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($directory.'/'.$name.'.md', $contents);
    }
}

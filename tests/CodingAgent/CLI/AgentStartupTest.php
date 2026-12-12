<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI;

use Ineersa\CodingAgent\CLI\AgentStartup;
use Ineersa\CodingAgent\CLI\ProjectGitignoreInitializer;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplatesRuntimeConfig;
use Ineersa\CodingAgent\Skills\SkillsConfig;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The startup the agent and acp commands share: the working directory it resolves, the project it prepares
 * there, and the options it stores in the runtime configurations before anything reads them.
 */
final class AgentStartupTest extends TestCase
{
    private string $cwd;
    private string|false $hatfieldCwd;
    private mixed $hatfieldCwdInEnv;

    protected function setUp(): void
    {
        parent::setUp();

        // The startup changes the working directory of the process: what it was is restored after the test.
        $this->cwd = (string) getcwd();
        $this->hatfieldCwd = getenv('HATFIELD_CWD');
        $this->hatfieldCwdInEnv = $_ENV['HATFIELD_CWD'] ?? null;
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        unset($_ENV['HATFIELD_CWD']);
        if (null !== $this->hatfieldCwdInEnv) {
            $_ENV['HATFIELD_CWD'] = $this->hatfieldCwdInEnv;
        }
        if (false !== $this->hatfieldCwd) {
            putenv('HATFIELD_CWD='.$this->hatfieldCwd);
        } else {
            putenv('HATFIELD_CWD');
        }

        parent::tearDown();
    }

    public function testTheGivenDirectoryBecomesTheProjectDirectoryEverythingIsPreparedIn(): void
    {
        $project = TestDirectoryIsolation::createProjectTempDir('agent-startup');
        $skills = new SkillsConfig();
        $promptTemplates = new PromptTemplatesRuntimeConfig();
        $toolFilter = new ToolFilterRuntimeConfig();
        $registry = $this->createStub(ToolRegistryInterface::class);
        $allowed = null;
        $excluded = null;
        $registry->method('setAllowedToolNames')->willReturnCallback(static function (array $names) use (&$allowed): void {
            $allowed = $names;
        });
        $registry->method('setExcludedToolNames')->willReturnCallback(static function (array $names) use (&$excluded): void {
            $excluded = $names;
        });
        $startup = new AgentStartup($skills, $promptTemplates, $toolFilter, new ProjectGitignoreInitializer(), $registry);

        try {
            $startup(
                $project,
                true,
                ['skills/path'],
                ['preloaded-skill'],
                true,
                ['templates/path'],
                'read,write',
                'bash,edit',
            );

            $this->assertSame($project, getcwd());
            $this->assertSame($project, getenv('HATFIELD_CWD'));
            $this->assertSame($project, $_ENV['HATFIELD_CWD']);
            // The project was prepared for Hatfield in the directory that was resolved first.
            $this->assertFileExists($project.'/.hatfield/.gitignore');
            $this->assertTrue($skills->noSkills);
            $this->assertSame(['skills/path'], $skills->skillsPaths);
            $this->assertSame(['preloaded-skill'], $skills->preloadSkills);
            $this->assertTrue($promptTemplates->noPromptTemplates);
            $this->assertSame(['templates/path'], $promptTemplates->promptTemplatePaths);
            $this->assertSame('read,write', $toolFilter->tools);
            $this->assertSame('bash,edit', $toolFilter->toolsExcluded);
            $this->assertSame(['read', 'write'], $allowed);
            $this->assertContains('bash', $excluded ?? [], 'The excluded tools did not reach the registry.');
            $this->assertContains('edit', $excluded ?? [], 'The excluded tools did not reach the registry.');
        } finally {
            TestDirectoryIsolation::removeDirectory($project);
        }
    }

    #[TestWith([true, 'read', '', '', 'bash', 'read', 'bash'])]
    #[TestWith([true, '', '', 'read', 'bash', 'read', 'bash'])]
    #[TestWith([true, 'read', 'bash', 'bash', 'read', 'read', 'bash'])]
    #[TestWith([true, '', '', '', '', '', ''])]
    #[TestWith([false, '', '', 'read', 'bash', '', ''])]
    #[TestWith([true, '', '', 'none', '', 'none', ''])]
    #[TestWith([false, '', '', 'none', '', '', ''])]
    public function testOnlyControllersUseEnvironmentFiltersWhenCliValuesAreEmpty(bool $controller, string $cliAllowed, string $cliExcluded, string $envAllowed, string $envExcluded, string $expectedAllowed, string $expectedExcluded): void
    {
        $project = TestDirectoryIsolation::createProjectTempDir('controller-startup-filters');
        $saved = [];
        foreach (['HATFIELD_TOOLS' => $envAllowed, 'HATFIELD_TOOLS_EXCLUDED' => $envExcluded] as $key => $value) {
            $saved[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            putenv($key.'='.$value);
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
        $registry = new ToolRegistry();
        foreach (['bash', 'read'] as $name) {
            $registry->registerTool($name, $name, new class {}, $name);
        }
        $filters = new ToolFilterRuntimeConfig();
        $startup = new AgentStartup(new SkillsConfig(), new PromptTemplatesRuntimeConfig(), $filters, new ProjectGitignoreInitializer(), $registry);
        try {
            $startup($project, false, [], [], false, [], $cliAllowed, $cliExcluded, $controller);
            $this->assertSame($expectedAllowed, $filters->tools);
            $this->assertSame($expectedExcluded, $filters->toolsExcluded);
            $expectedVisible = match (true) {
                '' === $expectedAllowed && '' === $expectedExcluded => ['bash', 'read'],
                'none' === $expectedAllowed => [],
                default => ['read'],
            };
            $this->assertSame($expectedVisible, $registry->activeToolNames());
            $this->assertSame($expectedAllowed, $filters->processEnv()['HATFIELD_TOOLS']);
            $this->assertSame($expectedExcluded, $filters->processEnv()['HATFIELD_TOOLS_EXCLUDED']);
        } finally {
            foreach ($saved as $key => [$env, $arrayEnv, $server]) {
                false === $env ? putenv($key) : putenv($key.'='.$env);
                unset($_ENV[$key], $_SERVER[$key]);
                if (null !== $arrayEnv) {
                    $_ENV[$key] = $arrayEnv;
                }
                if (null !== $server) {
                    $_SERVER[$key] = $server;
                }
            }
            chdir($this->cwd);
            TestDirectoryIsolation::removeDirectory($project);
        }
    }

    public function testADirectoryThatDoesNotExistIsRefusedBeforeTheProjectIsPrepared(): void
    {
        $project = TestDirectoryIsolation::createProjectTempDir('agent-startup');
        $registry = $this->createMock(ToolRegistryInterface::class);
        $registry->expects($this->never())->method('setExcludedToolNames');
        $startup = new AgentStartup(
            new SkillsConfig(),
            new PromptTemplatesRuntimeConfig(),
            new ToolFilterRuntimeConfig(),
            new ProjectGitignoreInitializer(),
            $registry,
        );
        $missing = $project.'/missing';

        try {
            $startup($missing, false, [], [], false, [], '', '');

            $this->fail('A directory that does not exist was accepted.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Working directory does not exist: '.$missing, $e->getMessage());
        } finally {
            TestDirectoryIsolation::removeDirectory($project);
        }

        $this->assertSame($this->cwd, getcwd());
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool\CodeMode;

use Ineersa\CodingAgent\Tool\CodeMode\CodeModeRuntimeContextBuilder;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use PHPUnit\Framework\TestCase;

final class CodeModeRuntimeContextBuilderTest extends TestCase
{
    public function testDeclaresTheFunctionsOfTheToolSet(): void
    {
        $registry = $this->registry(withCodeMode: true);
        $builder = new CodeModeRuntimeContextBuilder($registry);

        $parent = $builder->build();
        $this->assertStringStartsWith('<code_mode_functions>', $parent);
        $this->assertStringContainsString("/** Read. */\nfunction read(string \$path)\n\n/** Write. */\nfunction write(string \$path, string \$content)\n```", $parent);
        $this->assertStringNotContainsString('function bash', $parent, 'A tool without a definition has no function.');

        $this->assertStringNotContainsString('function write', $builder->build(['code_mode', 'read']));
        $this->assertSame('', $builder->build(['read', 'write']), 'A child without code_mode gets no functions.');
        $this->assertSame('', $builder->build(['code_mode', 'bash']), 'A tool set without functions gets no message.');
    }

    /**
     * A generated MCP function is listed for the tool sets that hold its tool: a parent's set leaves out the tools of
     * a `specific` server, and a child granted that server holds them.
     */
    public function testListsGeneratedMcpFunctionsOfTheToolSetOnly(): void
    {
        $registry = $this->registry(withCodeMode: true);
        $registry->addDynamicTool('private-docs_search', 'Search private docs', static fn (): string => '', ['type' => 'object'], runtimeDefinition: "/** Search private docs */\nfunction private_docs_search()");
        $builder = new CodeModeRuntimeContextBuilder($registry);

        $this->assertStringContainsString("function write(string \$path, string \$content)\n\n/** Search private docs */\nfunction private_docs_search()\n```", $builder->build(['code_mode', 'read', 'write', 'private-docs_search']));
        $this->assertStringNotContainsString('private_docs_search', $builder->build(['code_mode', 'read', 'write']));
    }

    public function testDeclaresTheBootstrapHelpersAndTheReplaceFactsWithReplace(): void
    {
        $registry = $this->registry(withCodeMode: true);
        $context = (new CodeModeRuntimeContextBuilder($registry))->build();

        $this->assertStringContainsString('function searchTools(string $query, ?string $server = null, int $limit = 20): array', $context);
        $this->assertStringContainsString('function describeTool(string $name): array', $context);
        $this->assertStringContainsString('function notify_owner(string $message): array', $context);
        $this->assertStringNotContainsString('match exact bytes', $context);

        $registry->registerTool(name: 'replace', description: 'Replace', handler: static fn (): string => '', promptLine: 'replace', runtimeDefinition: "/** Replace. */\nfunction replace(string \$path, string \$old, string \$new)");
        $this->assertStringContainsString("<code_mode_functions>\nThese functions are not direct tools: call them only inside code_mode scripts.\nreplace match exact bytes. A missing or empty \$old throws without writing; \$old === \$new succeeds without writing.", (new CodeModeRuntimeContextBuilder($registry))->build());
    }

    public function testStatesThatBashIsAlsoDirectWhenItIsAFunction(): void
    {
        $this->assertStringNotContainsString('bash is also a direct tool', (new CodeModeRuntimeContextBuilder($this->registry(withCodeMode: true)))->build());

        $registry = new ToolRegistry();
        $handler = static fn (): string => '';
        $registry->registerTool(name: 'code_mode', description: 'Run PHP', handler: $handler, promptLine: 'code_mode');
        $registry->registerTool(name: 'bash', description: 'Bash', handler: $handler, promptLine: 'bash', runtimeDefinition: "/** Bash. */\nfunction bash(string \$command)");
        $this->assertStringContainsString("<code_mode_functions>\nThese functions are not direct tools: call them only inside code_mode scripts.\nbash is also a direct tool with the same contract.\n\n```php", (new CodeModeRuntimeContextBuilder($registry))->build());
    }

    public function testCodeModeOffGivesNoMessage(): void
    {
        $this->assertSame('', new CodeModeRuntimeContextBuilder($this->registry(withCodeMode: false))->build());
    }

    private function registry(bool $withCodeMode): ToolRegistry
    {
        $registry = new ToolRegistry();
        $handler = static fn (): string => '';
        if ($withCodeMode) {
            $registry->registerTool(name: 'code_mode', description: 'Run PHP', handler: $handler, promptLine: 'code_mode');
        }
        $registry->registerTool(name: 'read', description: 'Read', handler: $handler, promptLine: 'read', runtimeDefinition: "/** Read. */\nfunction read(string \$path)");
        $registry->registerTool(name: 'write', description: 'Write', handler: $handler, promptLine: 'write', runtimeDefinition: "/** Write. */\nfunction write(string \$path, string \$content)");
        $registry->registerTool(name: 'bash', description: 'Bash', handler: $handler, promptLine: 'bash');

        return $registry;
    }
}

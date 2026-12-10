<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Tests;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Hatfield\ExtensionApi\Tool\DTO\ToolResponseDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ExtensionToolHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;
use Ineersa\HatfieldExt\TaskWorkflow\Claude\TaskWorkflowMcpServerFactory;
use Ineersa\HatfieldExt\TaskWorkflow\Tests\Support\TransitionFixture;
use Ineersa\HatfieldExt\TaskWorkflow\Tests\Support\WorkspaceFixture;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\RequestContext;
use Mcp\Server\Session\SessionInterface;
use Mcp\Server\Transport\StdioTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Yaml\Yaml;

final class TaskWorkflowMcpServerFactoryTest extends TestCase
{
    public function testEmptyNativeMapRoundTripsAsAnSdkObject(): void
    {
        $handler = new class implements ExtensionToolHandlerInterface {
            public function __invoke(array $arguments): ToolResponseDTO
            {
                return new ToolResponseDTO(structuredContent: []);
            }
        };
        $registration = new ToolRegistrationDTO('empty_map', 'Return an empty map', ['type' => 'object'], $handler);
        $context = new RequestContext($this->createStub(SessionInterface::class), new CallToolRequest('empty_map', []));
        // The production registration set has no empty-map outcome; drive its actual
        // SDK adapter with a fixture registration rather than adding a production tool.
        $call = new \ReflectionMethod(TaskWorkflowMcpServerFactory::class, 'callTool');
        $result = $call->invoke(new TaskWorkflowMcpServerFactory(new NullLogger()), $registration, $context);
        $this->assertInstanceOf(CallToolResult::class, $result);
        $wire = json_encode($result, \JSON_THROW_ON_ERROR);
        $decoded = json_decode($wire, flags: \JSON_THROW_ON_ERROR);
        $this->assertCount(1, $decoded->content);
        $this->assertSame('text', $decoded->content[0]->type);
        $this->assertSame('{}', $decoded->content[0]->text);
        $this->assertInstanceOf(\stdClass::class, $decoded->structuredContent);
        $decodedArray = json_decode($wire, true, flags: \JSON_THROW_ON_ERROR);
        $decodedArray['structuredContent'] = $decoded->structuredContent;
        $roundTrip = CallToolResult::fromArray($decodedArray);
        $this->assertTrue($roundTrip->hasStructuredContent());
        $this->assertSame($wire, json_encode($roundTrip, \JSON_THROW_ON_ERROR));
    }

    public function testLateLinkingUsesTheHostClockInsideTheStdioHandlerFiber(): void
    {
        $fixture = new TransitionFixture();
        try {
            $this->writeSettings($fixture->workspace, Yaml::dump(['extensions' => ['settings' => ['task_workflow' => [
                'repository' => 'acme/project',
                'worktree_root' => $fixture->settings->worktreeRoot,
                'hooks' => $fixture->settings->hooks,
            ]]]], 8));
            $fixture->unlinkedPrViews = 2;
            $start = $fixture->clock->now();
            // A native-compatible virtual clock never suspends the MCP-owned
            // handler fiber. An accidental AmpClock here cannot advance it.
            $factory = new TaskWorkflowMcpServerFactory(new NullLogger(), $fixture, $fixture->clock);

            $responses = $this->exchange($fixture->workspace, [
                ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'move_task', 'arguments' => ['task' => '7', 'to' => 'IN-PROGRESS']]],
                ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'move_task', 'arguments' => ['task' => '7', 'to' => 'CODE-REVIEW']]],
            ], $factory);

            $this->assertFalse($responses[3]['result']['isError']);
            $this->assertSame('Validation passed; PR ready for review.', $responses[3]['result']['structuredContent']['message']);
            $this->assertSame(
                $responses[3]['result']['structuredContent'],
                json_decode($responses[3]['result']['content'][0]['text'], true, flags: \JSON_THROW_ON_ERROR),
            );
            $this->assertSame('CODE-REVIEW', $fixture->status);
            $this->assertEquals($start->modify('+3 seconds'), $fixture->clock->now());
            $this->assertDirectoryDoesNotExist($fixture->workspace->root.'/.hatfield/skills');
        } finally {
            $fixture->workspace->close();
        }
    }

    public function testServesRegisteredToolsAndCommandsOverStdioWithoutInstallingHatfieldSkill(): void
    {
        $workspace = new WorkspaceFixture();
        try {
            $this->writeSettings($workspace, "extensions:\n    settings:\n        task_workflow:\n            repository: acme/project\n");

            $responses = $this->exchange($workspace, [
                ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
                // tasks-init refuses before any GitHub call when hooks are missing.
                ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'run_command', 'arguments' => ['command' => 'tasks-init']]],
            ]);

            $this->assertStringContainsString('acme/project', $responses[1]['result']['instructions']);
            $this->assertStringContainsString('Primary checkout: working directory', $responses[1]['result']['instructions']);
            $this->assertStringContainsString('including a lead-assigned worker. Its subagents are excluded.', $responses[1]['result']['instructions']);
            $tools = array_column($responses[2]['result']['tools'], null, 'name');
            foreach (['create_task', 'read_task', 'task_list'] as $name) {
                $this->assertSame(['string', 'null'], $tools[$name]['inputSchema']['properties']['project']['type']);
                $this->assertStringContainsString('Its worker runs transitions and edits', $tools[$name]['inputSchema']['properties']['project']['description']);
            }
            foreach (['move_task', 'update_task'] as $name) {
                $this->assertArrayNotHasKey('project', $tools[$name]['inputSchema']['properties']);
            }
            $this->assertSame(['task_list', 'create_task', 'read_task', 'update_task', 'move_task', 'run_command'], array_keys($tools));
            $this->assertSame(['task', 'to'], $tools['move_task']['inputSchema']['required']);
            $this->assertStringContainsString('Never infer merge authorization.', $tools['move_task']['description']);
            $this->assertStringContainsString('Main (including a worker assigned the task)', $tools['move_task']['description']);
            $this->assertContains('tasks-init', $tools['run_command']['inputSchema']['properties']['command']['enum']);
            $this->assertTrue($responses[3]['result']['isError']);
            $this->assertStringContainsString('Configure a committed script for each project hook', $responses[3]['result']['content'][0]['text']);
            $this->assertDirectoryDoesNotExist($workspace->root.'/.hatfield/skills');
        } finally {
            $workspace->close();
        }
    }

    public function testUnconfiguredProjectExposesNoToolsAndPointsToSetup(): void
    {
        $workspace = new WorkspaceFixture();
        try {
            $responses = $this->exchange($workspace, [['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']]);

            $this->assertStringContainsString('not configured', $responses[1]['result']['instructions']);
            $this->assertSame([], $responses[2]['result']['tools']);
        } finally {
            $workspace->close();
        }
    }

    public function testNonGitDirectoryLogsOriginalErrorAndExposesNoTools(): void
    {
        $directory = TestDirectoryIsolation::createOsTempDir('mcp-non-git-');
        try {
            $this->assertSame($directory, realpath($directory));
            $logger = new TestLogger();
            $factory = new TaskWorkflowMcpServerFactory($logger);
            $responses = $this->exchangeInDirectory($directory, $directory, [
                ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
            ], $factory, 'agy');

            $this->assertSame([], $responses[2]['result']['tools']);
            $this->assertStringContainsString('Task workflow is unavailable for this directory:', $responses[1]['result']['instructions']);
            $this->assertStringContainsString('git worktree list', $responses[1]['result']['instructions']);
            $unavailable = array_values(array_filter(
                $logger->records,
                static fn (array $record): bool => 'task_workflow.mcp.registration_unavailable' === $record['message'],
            ));
            $this->assertCount(1, $unavailable);
            $this->assertSame('warning', $unavailable[0]['level']);
            $this->assertSame('agy', $unavailable[0]['context']['run_id']);
            $this->assertSame('registration_unavailable', $unavailable[0]['context']['event_type']);
            $this->assertStringContainsString('git worktree list', (string) $unavailable[0]['context']['error']);
        } finally {
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    public function testCustomRunIdIsLoggedForToolInvocations(): void
    {
        $workspace = new WorkspaceFixture();
        try {
            $this->writeSettings($workspace, "extensions:\n    settings:\n        task_workflow:\n            repository: acme/project\n");
            $logger = new TestLogger();
            $factory = new TaskWorkflowMcpServerFactory($logger);

            $responses = $this->exchange($workspace, [
                ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'read_task', 'arguments' => ['task' => 'not-an-issue']]],
            ], $factory, 'agy');

            $this->assertTrue($responses[2]['result']['isError']);
            $started = array_values(array_filter(
                $logger->records,
                static fn (array $record): bool => 'task_workflow.claude.tool_started' === $record['message'],
            ));
            $this->assertCount(1, $started);
            $this->assertSame('agy', $started[0]['context']['run_id']);
            $this->assertSame('read_task', $started[0]['context']['tool']);
        } finally {
            $workspace->close();
        }
    }

    private function writeSettings(WorkspaceFixture $workspace, string $yaml): void
    {
        $this->assertSame($workspace->root, realpath($workspace->root));
        mkdir($workspace->root.'/.hatfield');
        file_put_contents($workspace->root.'/.hatfield/settings.yaml', $yaml);
    }

    /**
     * @param list<array<string, mixed>> $requests
     *
     * @return array<int, array<string, mixed>> Responses keyed by request id
     */
    private function exchange(WorkspaceFixture $workspace, array $requests, ?TaskWorkflowMcpServerFactory $factory = null, string $runId = TaskWorkflowMcpServerFactory::RUN_ID): array
    {
        return $this->exchangeInDirectory($workspace->root, $workspace->directory, $requests, $factory, $runId);
    }

    /**
     * @param list<array<string, mixed>> $requests
     *
     * @return array<int, array<string, mixed>> Responses keyed by request id
     */
    private function exchangeInDirectory(string $cwd, string $ioDirectory, array $requests, ?TaskWorkflowMcpServerFactory $factory = null, string $runId = TaskWorkflowMcpServerFactory::RUN_ID): array
    {
        $messages = [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ...$requests,
        ];
        // Plain files, unlike php://memory, are selectable like a real stdin pipe.
        $inputFile = $ioDirectory.'/mcp-input.jsonl';
        file_put_contents($inputFile, implode("\n", array_map(static fn (array $message): string => json_encode($message, \JSON_THROW_ON_ERROR), $messages))."\n");
        $input = fopen($inputFile, 'rb');
        $outputFile = $ioDirectory.'/mcp-output.jsonl';
        $output = fopen($outputFile, 'wb');
        $this->assertIsResource($input);
        $this->assertIsResource($output);

        // The io directory stands in for HOME, so no user settings leak in.
        $server = ($factory ?? new TaskWorkflowMcpServerFactory(new NullLogger()))->create($cwd, $ioDirectory, 'test', $runId);
        $server->run(new StdioTransport($input, $output));

        // The transport closes both streams when input ends.
        $responses = [];
        foreach (explode("\n", trim((string) file_get_contents($outputFile))) as $line) {
            $message = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
            if (isset($message['id'])) {
                $responses[$message['id']] = $message;
            }
        }

        return $responses;
    }
}

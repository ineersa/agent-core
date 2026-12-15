<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\CodingAgent\Agent\Artifact\AgentRetrieveArgumentsDTO;
use Ineersa\CodingAgent\Config\BashToolConfig;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;
use Symfony\AI\Agent\Toolbox\FaultTolerantToolbox;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolverInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Container wiring of ToolCallArgumentResolver: config/services.yaml injects
 * the app serializer (camel_case_to_snake_case name converter). The DTO
 * argument boundary is canonical snake_case (agent_id/handoff_id), so
 * the reflected provider schema and the serializer accept the same keys.
 */
final class ToolCallArgumentResolverContainerTest extends IsolatedKernelTestCase
{
    public function testContainerResolverDenormalizesSnakeCaseProviderKeys(): void
    {
        $resolver = self::getContainer()->get(ToolCallArgumentResolverInterface::class);

        $arguments = $resolver->resolveArguments(
            new Tool(
                reference: new ExecutionReference(SnakeCaseResolutionProbe::class),
                name: 'probe',
                description: 'Probe',
            ),
            new ToolCall('call-snake-container', 'probe', ['agent_id' => 'otter-4821', 'handoff_id' => 'h-1', 'limit' => 5]),
        );

        $this->assertArrayHasKey('arguments', $arguments);
        $dto = $arguments['arguments'];
        $this->assertInstanceOf(AgentRetrieveArgumentsDTO::class, $dto);
        $this->assertSame('otter-4821', $dto->agent_id);
        $this->assertSame('h-1', $dto->handoff_id);
        $this->assertSame(5, $dto->limit);
    }

    public function testContainerAgentRetrieveSchemaUsesSnakeCaseProviderKeys(): void
    {
        $parameters = $this->toolboxParameters('agent_retrieve');

        $properties = $parameters['properties'] ?? [];
        $this->assertIsArray($properties);
        $this->assertSame(['agent_id', 'mode', 'limit', 'handoff_id'], array_keys($properties));
        $this->assertSame(['agent_id'], $parameters['required'] ?? null, 'agent_retrieve takes one required child selector.');
        $this->assertArrayNotHasKey('handoffId', $properties, 'agent_retrieve provider schema must not expose camelCase handoffId.');
    }

    public function testContainerSchemasNeverExposeANullKeyword(): void
    {
        // Assert\Regex yields no HTML pattern for a regex with modifiers, and
        // Symfony AI then emits `pattern: null`. OpenAI rejects the whole
        // request for it, whether or not the model calls the tool.
        $tools = self::getContainer()->get(ToolboxInterface::class)->getTools();
        $this->assertNotSame([], $tools);
        foreach ($tools as $tool) {
            $this->assertSame([], $this->nullKeywordPaths($tool->getParameters() ?? []), \sprintf('Tool %s exposes null schema keywords.', $tool->getName()));
        }
    }

    #[TestWith(['agent_cancel'])]
    #[TestWith(['agent_resume'])]
    #[TestWith(['agent_retrieve'])]
    #[TestWith(['agent_steer'])]
    public function testContainerSchemaExposesAnchoredAgentIdPattern(string $toolName): void
    {
        $this->assertSame('^[a-z]+-[0-9]{4}$', $this->toolboxParameterSchema($toolName, 'agent_id')['pattern']);
    }

    public function testContainerSchemaOmitsBashMaximumByDefault(): void
    {
        $config = self::getContainer()->get(BashToolConfig::class);
        $timeout = $this->toolboxParameterSchema('bash', 'timeout');

        $this->assertSame(30, $config->defaultTimeoutSeconds);

        // Settings-derived schema fragment: same BashToolConfig the runtime
        // BashTimeoutMax constraint consumes.
        $this->assertNull($config->maxTimeoutSeconds);
        $this->assertArrayNotHasKey('maximum', $timeout);
        $this->assertSame(
            \sprintf('Timeout in seconds (default: %d). Provide an explicit higher value for commands that need more than the default. After background acceptance the explicit timeout or, when omitted, the configured maximum applies from launch. Without either there is no deadline.', $config->defaultTimeoutSeconds),
            $timeout['description'],
        );
    }

    public function testContainerSchemaExposesPositiveIntegerBoundsWithoutExclusiveMinimum(): void
    {
        // Assert\Range(min: 1) must produce modern `minimum: 1` — the draft-04
        // boolean `exclusiveMinimum: true` form (Assert\Positive) is rejected
        // by OpenAI/Codex. Regression for the provider-side tools[1].parameters
        // rejection on the child toolset.
        foreach (['bash' => ['timeout'], 'read' => ['offset', 'limit'], 'bg_status' => ['pid']] as $toolName => $properties) {
            foreach ($properties as $property) {
                $schema = $this->toolboxParameterSchema($toolName, $property);
                $this->assertSame(1, $schema['minimum'], \sprintf('Tool %s.%s must expose minimum: 1.', $toolName, $property));
                $this->assertArrayNotHasKey('exclusiveMinimum', $schema, \sprintf('Tool %s.%s must not expose a boolean exclusiveMinimum.', $toolName, $property));
            }
        }
    }

    public function testContainerSchemasFollowConstructorRequiredness(): void
    {
        foreach (['bash' => ['command'], 'write' => ['path', 'content'], 'view_image' => ['path'], 'agent_resume' => ['agent_id', 'task'], 'agent_retrieve' => ['agent_id'], 'agent_cancel' => ['agent_id'], 'agent_steer' => ['text', 'agent_id']] as $name => $required) {
            $parameters = $this->toolboxParameters($name);
            $this->assertSame($required, $parameters['required'] ?? [], $name);
        }
    }

    public function testContainerValidatorAcceptsBashTimeoutAboveOneHour(): void
    {
        $toolbox = new FaultTolerantToolbox(self::getContainer()->get(ToolboxInterface::class));
        $result = $toolbox->execute(new ToolCall('call-bash-long', 'bash', ['command' => 'echo accepted', 'timeout' => 3601]));

        $outcome = $result->getResult();
        $this->assertInstanceOf(ToolResult::class, $outcome);
        $this->assertFalse($outcome->isError);
        $this->assertSame(0, $outcome->structuredContent['exit_code']);
        $this->assertSame("accepted\n", $outcome->structuredContent['output']);
    }

    public function testContainerValidatorEnforcesReadFileTargetClassConstraint(): void
    {
        // Production wiring proof: the app container validator resolves the
        // autowired ReadFileTargetValidator/EditFileTargetValidator through
        // the service-aware constraint
        // validator factory, and the real listener turns violations into
        // deterministic fault results.
        $toolbox = new FaultTolerantToolbox(self::getContainer()->get(ToolboxInterface::class));

        $result = $toolbox->execute(new ToolCall('call-read-missing', 'read', ['path' => '/definitely/not/here.txt']));

        $message = (string) $result->getResult();
        $this->assertStringContainsString('does not exist', $message);
        $this->assertStringContainsString('Check the file path and try again.', $message);
    }

    /**
     * The subagent's model and reasoning are refused at the argument boundary,
     * before the handler runs: no child can be prepared from them.
     *
     * @param array<string, string> $override
     */
    #[TestWith([['model' => 'nowhere/missing'], 'Model "nowhere/missing" is not an enabled model.'])]
    #[TestWith([['model' => 'zai/glm-5.3-flash'], 'Model "zai/glm-5.3-flash" is not an enabled model.'])]
    #[TestWith([['reasoning' => 'extreme'], 'Reasoning "extreme" is not a reasoning level. Use one of: "off", "minimal", "low", "medium", "high", "xhigh", "max".'])]
    public function testContainerValidatorRefusesSubagentModelAndReasoningOverrides(array $override, string $expected): void
    {
        $toolbox = new FaultTolerantToolbox(self::getContainer()->get(ToolboxInterface::class));

        $result = $toolbox->execute(new ToolCall('call-subagent-override', 'subagent', ['agent' => 'scout', 'task' => 'look'] + $override));

        $message = (string) $result->getResult();
        $this->assertStringContainsString($expected, $message);
        $this->assertStringNotContainsString('active parent run context', $message);
    }

    /**
     * Flat provider schema: typed DTO tools expose their DTO properties at the
     * Tool root (no {arguments: ...} envelope).
     *
     * @return array<string, mixed>
     */
    private function toolboxParameterSchema(string $toolName, string $property): array
    {
        $parameters = $this->toolboxParameters($toolName);
        $propertySchema = $parameters['properties'][$property] ?? null;
        $this->assertIsArray($propertySchema, \sprintf('Tool %s must expose a %s property schema.', $toolName, $property));

        return $propertySchema;
    }

    /**
     * @return array<string, mixed>
     */
    private function toolboxParameters(string $toolName): array
    {
        $toolbox = self::getContainer()->get(ToolboxInterface::class);
        foreach ($toolbox->getTools() as $tool) {
            if ($tool->getName() === $toolName) {
                $parameters = $tool->getParameters() ?? [];
                $this->assertIsArray($parameters, \sprintf('Tool %s must expose a parameter schema.', $toolName));

                return $parameters;
            }
        }

        $this->fail(\sprintf('Tool %s not registered in the container toolbox.', $toolName));
    }

    /**
     * Null is a legal value inside enum, const, default and examples, never as a keyword's own value.
     *
     * @param array<array-key, mixed> $schema
     *
     * @return list<string>
     */
    private function nullKeywordPaths(array $schema, string $path = ''): array
    {
        $paths = [];
        foreach ($schema as $keyword => $value) {
            if (\in_array($keyword, ['enum', 'const', 'default', 'examples'], true)) {
                continue;
            }
            if (null === $value) {
                $paths[] = $path.'/'.$keyword;
            } elseif (\is_array($value)) {
                array_push($paths, ...$this->nullKeywordPaths($value, $path.'/'.$keyword));
            }
        }

        return $paths;
    }
}

final class SnakeCaseResolutionProbe
{
    public function __invoke(
        #[MapToolArguments]
        AgentRetrieveArgumentsDTO $arguments,
    ): string {
        return 'ok';
    }
}

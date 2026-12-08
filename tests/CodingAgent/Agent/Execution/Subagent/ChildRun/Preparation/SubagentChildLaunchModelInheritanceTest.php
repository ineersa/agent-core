<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution\Subagent\ChildRun\Preparation;

use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolLaunchContextDTO;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunIdentityDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Preparation\SubagentChildLaunchInputFactory;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Symfony\Component\Yaml\Yaml;

final class SubagentChildLaunchModelInheritanceTest extends IsolatedKernelTestCase
{
    public function testExplicitChildModelWinsOverParentSnapshot(): void
    {
        $parentRunId = 'parent-explicit-model-reasoning';
        $this->seedParentRunStarted($parentRunId, reasoning: 'medium');
        $factory = self::getContainer()->get(SubagentChildLaunchInputFactory::class);
        \assert($factory instanceof SubagentChildLaunchInputFactory);

        $prepared = $factory->buildPrepared(
            identity: $this->identity($parentRunId, 'deepseek/deepseek-v4-flash'),
            definition: $this->definition('deepseek/deepseek-v4-flash', thinking: 'high'),
            allowedTools: [],
            mcp: [],
            parentModel: 'openai-codex/gpt-5.6-sol',
        );

        $this->assertSame('deepseek/deepseek-v4-flash', $prepared->startRunInput->metadata?->model);
        $this->assertSame('high', $prepared->startRunInput->metadata?->reasoning);
    }

    public function testMissingExplicitUsesParentSnapshot(): void
    {
        $parentRunId = 'parent-inherit-model-reasoning';
        $this->seedParentRunStarted($parentRunId, reasoning: 'medium');
        $factory = self::getContainer()->get(SubagentChildLaunchInputFactory::class);
        \assert($factory instanceof SubagentChildLaunchInputFactory);

        $prepared = $factory->buildPrepared(
            identity: $this->identity($parentRunId, null),
            definition: $this->definition(null),
            allowedTools: [],
            mcp: [],
            parentModel: 'deepseek/deepseek-v4-flash',
        );

        $this->assertSame('deepseek/deepseek-v4-flash', $prepared->startRunInput->metadata?->model);
        $this->assertSame('medium', $prepared->startRunInput->metadata?->reasoning);
    }

    public function testMissingParentAndExplicitFailsClosed(): void
    {
        $factory = self::getContainer()->get(SubagentChildLaunchInputFactory::class);
        \assert($factory instanceof SubagentChildLaunchInputFactory);

        $this->expectException(\RuntimeException::class);
        $factory->buildPrepared(
            identity: $this->identity('parent-missing-model', null),
            definition: $this->definition(null),
            allowedTools: [],
            mcp: [],
            parentModel: null,
        );
    }

    public function testInheritedProjectContextComesFromOwnerPreparedLaunchContext(): void
    {
        $parentRunId = 'parent-canonical-user-context';
        $canonicalContext = 'CANONICAL_AGENTS_CONTEXT';
        $this->seedParentRunStarted($parentRunId, reasoning: 'medium');

        $factory = self::getContainer()->get(SubagentChildLaunchInputFactory::class);
        \assert($factory instanceof SubagentChildLaunchInputFactory);
        $prepared = $factory->buildPrepared(
            identity: $this->identity($parentRunId, 'deepseek/deepseek-v4-flash'),
            definition: $this->definition('deepseek/deepseek-v4-flash', inheritProjectContext: true),
            allowedTools: [],
            mcp: [],
            parentModel: 'deepseek/deepseek-v4-flash',
            launchContext: new ToolLaunchContextDTO(
                producingRunId: $parentRunId,
                producingTurnNo: 1,
                producingModel: 'deepseek/deepseek-v4-flash',
                agentsContext: $canonicalContext,
            ),
        );

        $contexts = array_filter(
            $prepared->startRunInput->messages,
            static fn (AgentMessage $message): bool => 'agents_context' === ($message->metadata['source'] ?? null),
        );
        $this->assertCount(1, $contexts);
        $context = array_values($contexts)[0];
        $this->assertSame($canonicalContext, $context->content[0]['text'] ?? null);
    }

    public function testMismatchedProducingRunIdFailsClosed(): void
    {
        $parentRunId = 'parent-mismatch-run';
        $this->seedParentRunStarted($parentRunId, reasoning: 'medium');
        $factory = self::getContainer()->get(SubagentChildLaunchInputFactory::class);
        \assert($factory instanceof SubagentChildLaunchInputFactory);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('does not match parent run');
        $factory->buildPrepared(
            identity: $this->identity($parentRunId, 'deepseek/deepseek-v4-flash'),
            definition: $this->definition('deepseek/deepseek-v4-flash', inheritProjectContext: true),
            allowedTools: [],
            mcp: [],
            parentModel: 'deepseek/deepseek-v4-flash',
            launchContext: new ToolLaunchContextDTO(
                producingRunId: 'other-parent',
                producingTurnNo: 1,
                producingModel: 'deepseek/deepseek-v4-flash',
                agentsContext: 'x',
            ),
        );
    }

    public function testMissingParentRunStartedReasoningUsesCanonicalDefault(): void
    {
        $parentRunId = 'parent-missing-reasoning';
        $this->seedParentRunStarted($parentRunId, reasoning: null);
        $factory = self::getContainer()->get(SubagentChildLaunchInputFactory::class);
        \assert($factory instanceof SubagentChildLaunchInputFactory);

        $prepared = $factory->buildPrepared(
            identity: $this->identity($parentRunId, null),
            definition: $this->definition(null),
            allowedTools: [],
            mcp: [],
            parentModel: 'deepseek/deepseek-v4-flash',
        );

        $this->assertSame('deepseek/deepseek-v4-flash', $prepared->startRunInput->metadata?->model);
        // Canonical ModelResolver product default when run_started omits reasoning.
        $this->assertSame('medium', $prepared->startRunInput->metadata?->reasoning);
    }

    public function testToolModelOverrideReplacesTheDefinitionModelAndKeepsItsLevelClampedToTheModel(): void
    {
        $parentRunId = 'parent-override-model';
        $this->seedParentRunStarted($parentRunId, reasoning: 'low');
        $factory = $this->factory();
        $definition = $this->definition('fixture/plain', thinking: 'high');

        $prepared = $factory->buildPrepared(
            identity: $this->identity($parentRunId, null),
            definition: $definition,
            allowedTools: [],
            mcp: [],
            parentModel: 'deepseek/deepseek-v4-flash',
            modelOverride: 'fixture/levels',
        );

        // The definition's high is not a level of fixture/levels: it runs at the next one up.
        $this->assertSame('fixture/levels', $prepared->startRunInput->metadata?->model);
        $this->assertSame('xhigh', $prepared->startRunInput->metadata?->reasoning);
        $this->assertSame(['model' => 'fixture/levels', 'reasoning' => 'xhigh'], $factory->resolveLaunchIdentity($definition, $parentRunId, 'deepseek/deepseek-v4-flash', 'fixture/levels'));
    }

    public function testToolModelOverrideWithoutLevelsFallsBackToTheParentLevelWhenTheDefinitionHasNone(): void
    {
        $parentRunId = 'parent-override-model-chain';
        $this->seedParentRunStarted($parentRunId, reasoning: 'medium');

        $launch = $this->factory()->resolveLaunchIdentity($this->definition('fixture/plain'), $parentRunId, 'deepseek/deepseek-v4-flash', 'fixture/levels');

        $this->assertSame(['model' => 'fixture/levels', 'reasoning' => 'medium'], $launch);
    }

    public function testToolReasoningOverrideReplacesTheDefinitionLevelOnTheDefinitionModel(): void
    {
        $parentRunId = 'parent-override-reasoning';
        $this->seedParentRunStarted($parentRunId, reasoning: 'low');

        $prepared = $this->factory()->buildPrepared(
            identity: $this->identity($parentRunId, null),
            definition: $this->definition('fixture/levels', thinking: 'low'),
            allowedTools: [],
            mcp: [],
            parentModel: 'deepseek/deepseek-v4-flash',
            reasoningOverride: 'medium',
        );

        $this->assertSame('fixture/levels', $prepared->startRunInput->metadata?->model);
        $this->assertSame('medium', $prepared->startRunInput->metadata?->reasoning);
    }

    public function testToolReasoningOverrideTheModelLacksIsClampedNotRefused(): void
    {
        $parentRunId = 'parent-override-reasoning-clamp';
        $this->seedParentRunStarted($parentRunId, reasoning: 'low');

        $launch = $this->factory()->resolveLaunchIdentity($this->definition('fixture/levels'), $parentRunId, null, null, 'max');

        // No level above max: the nearest one below is taken.
        $this->assertSame(['model' => 'fixture/levels', 'reasoning' => 'xhigh'], $launch);
    }

    public function testDefinitionLevelIsClampedToTheDefinitionModelWithoutOverrides(): void
    {
        $parentRunId = 'parent-definition-clamp';
        $this->seedParentRunStarted($parentRunId, reasoning: 'low');

        $launch = $this->factory()->resolveLaunchIdentity($this->definition('fixture/levels', thinking: 'high'), $parentRunId);

        $this->assertSame(['model' => 'fixture/levels', 'reasoning' => 'xhigh'], $launch);
    }

    protected static function configureIsolatedProjectBeforeKernelBoot(string $classCwd): void
    {
        $target = $classCwd.'/.hatfield/settings.yaml';
        self::assertSame($classCwd.'/.hatfield', realpath(\dirname($target)));
        self::assertFalse(is_link($target));
        $model = static fn (array $extra): array => ['context_window' => 32768, 'max_tokens' => 256, 'input' => ['text'], 'tool_calling' => true] + $extra;
        file_put_contents($target, Yaml::dump(['ai' => ['providers' => ['fixture' => [
            'type' => 'generic',
            'enabled' => true,
            'base_url' => 'https://fixture.invalid/v1',
            'api_key' => 'dummy',
            'completions_path' => '/chat/completions',
            'models' => [
                'levels' => $model(['reasoning' => true, 'thinking_level_map' => ['off' => null, 'low' => 'low', 'medium' => 'medium', 'xhigh' => 'xhigh']]),
                'plain' => $model(['reasoning' => false]),
            ],
        ]]]], 8, 2));
    }

    private function factory(): SubagentChildLaunchInputFactory
    {
        $factory = self::getContainer()->get(SubagentChildLaunchInputFactory::class);
        \assert($factory instanceof SubagentChildLaunchInputFactory);

        return $factory;
    }

    /**
     * @param list<array<string, mixed>> $messages
     */
    private function seedParentRunStarted(string $parentRunId, ?string $reasoning, array $messages = []): void
    {
        $eventStore = self::getContainer()->get(EventStoreInterface::class);
        \assert($eventStore instanceof EventStoreInterface);
        $metadata = [
            'session' => ['kind' => 'parent'],
            'model' => 'deepseek/deepseek-v4-flash',
        ];
        if (null !== $reasoning) {
            $metadata['reasoning'] = $reasoning;
        }
        PreparedEventStoreSeeder::append($eventStore, new RunEvent(
            runId: $parentRunId,
            seq: 1,
            turnNo: 0,
            type: RunEventTypeEnum::RunStarted->value,
            payload: ['payload' => ['metadata' => $metadata, 'messages' => $messages]],
            createdAt: new \DateTimeImmutable(),
        ));
    }

    private function identity(string $parentRunId, ?string $model): ChildRunIdentityDTO
    {
        return new ChildRunIdentityDTO(
            parentRunId: $parentRunId,
            childRunId: 'child-1',
            artifactId: 'agent_child1',
            displayName: 'scout',
            taskSummary: 'task',
        );
    }

    private function definition(?string $model, ?string $thinking = null, bool $inheritProjectContext = false): AgentDefinitionDTO
    {
        return new AgentDefinitionDTO(
            name: 'scout',
            description: 'd',
            tools: [],
            model: $model,
            thinking: $thinking,
            inheritProjectContext: $inheritProjectContext,
            instructions: 'do work',
        );
    }
}

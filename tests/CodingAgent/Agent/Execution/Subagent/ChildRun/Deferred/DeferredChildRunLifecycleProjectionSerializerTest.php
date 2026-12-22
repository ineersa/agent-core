<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution\Subagent\ChildRun\Deferred;

use Doctrine\DBAL\Connection;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredPendingToolCallRowDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Doctrine JSON boundary for deferred child lifecycle projections.
 *
 * Thesis: repository Serializer path preserves canonical keys/null omission;
 * corrupt rows fail closed without partial objects.
 */
final class DeferredChildRunLifecycleProjectionSerializerTest extends IsolatedKernelTestCase
{
    public function testFullProjectionRoundTripsCanonicalShape(): void
    {
        $projection = new DeferredChildRunLifecycleProjectionDTO(
            childStatus: RunStatus::WaitingHuman,
            childTurnNo: 4,
            lastCommittedSeq: 12,
            model: 'deepseek/deepseek-v4-flash',
            reasoning: 'medium',
            errorMessage: 'boom',
            assistantResultText: 'hello world',
            assistantExcerpt: 'hello',
            toolCount: 2,
            llmStepCount: 3,
            inputTokens: 100,
            latestInputTokens: 40,
            contextWindow: 128000,
            outputTokens: 20,
            reasoningTokens: 5,
            totalTokens: 125,
            cost: 0.0123,
            recentTools: ['read path.php', 'edit path.php'],
            activeToolLine: 'bash ls',
            pendingToolCalls: [
                'tc1' => new DeferredPendingToolCallRowDTO(name: 'bash', displayLine: 'bash ls'),
            ],
        );

        $wire = $this->encodeProjection($projection);

        $this->assertSame('deepseek/deepseek-v4-flash', $wire['model']);
        $this->assertSame('medium', $wire['reasoning']);
        $this->assertSame('waiting_human', $wire['child_status']);
        $this->assertSame(4, $wire['child_turn_no']);
        $this->assertSame(12, $wire['last_committed_seq']);
        $this->assertSame('boom', $wire['error_message']);
        $this->assertSame('hello world', $wire['assistant_result_text']);
        $this->assertSame('hello', $wire['assistant_excerpt']);
        $this->assertSame(2, $wire['tool_count']);
        $this->assertSame(3, $wire['llm_step_count']);
        $this->assertSame(100, $wire['input_tokens']);
        $this->assertSame(40, $wire['latest_input_tokens']);
        $this->assertSame(128000, $wire['context_window']);
        $this->assertSame(20, $wire['output_tokens']);
        $this->assertSame(5, $wire['reasoning_tokens']);
        $this->assertSame(125, $wire['total_tokens']);
        $this->assertSame(0.0123, $wire['cost']);
        $this->assertArrayNotHasKey('provider', $wire);
        $this->assertSame(['read path.php', 'edit path.php'], $wire['recent_tools']);
        $this->assertSame('bash ls', $wire['active_tool']);
        $this->assertSame(
            ['tc1' => ['name' => 'bash', 'display_line' => 'bash ls']],
            $wire['pending_tool_calls'],
        );

        $roundTrip = $this->decodeStored($wire);
        $this->assertEquals($projection, $roundTrip);
        $this->assertSame($wire, $this->encodeProjection($roundTrip));
    }

    public function testOptionalNullsAreOmittedOnWrite(): void
    {
        $projection = new DeferredChildRunLifecycleProjectionDTO(
            childStatus: RunStatus::Running,
            childTurnNo: 0,
            lastCommittedSeq: 0,
            model: 'deepseek/deepseek-v4-flash',
            reasoning: 'medium',
            errorMessage: '',
            assistantResultText: '',
            assistantExcerpt: '',
            contextWindow: 0,
            cost: 0.0,
            activeToolLine: '',
        );

        $wire = $this->encodeProjection($projection);
        $this->assertArrayNotHasKey('error_message', $wire);
        $this->assertArrayNotHasKey('assistant_result_text', $wire);
        $this->assertArrayNotHasKey('assistant_excerpt', $wire);
        $this->assertArrayNotHasKey('context_window', $wire);
        $this->assertArrayNotHasKey('cost', $wire);
        $this->assertArrayNotHasKey('provider', $wire);
        $this->assertArrayNotHasKey('active_tool', $wire);
        $this->assertSame('deepseek/deepseek-v4-flash', $wire['model']);
        $this->assertSame('medium', $wire['reasoning']);
        $this->assertSame('running', $wire['child_status']);
        $this->assertSame([], $wire['pending_tool_calls']);
        $this->assertSame([], $wire['recent_tools']);
    }

    public function testInvalidChildStatusFailsAtBoundary(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid deferred child lifecycle projection');
        $this->decodeStored([
            'child_status' => 'not-a-status',
            'child_turn_no' => 1,
            'last_committed_seq' => 1,
            'model' => 'deepseek/deepseek-v4-flash',
            'reasoning' => 'medium',
        ]);
    }

    public function testMalformedPendingToolCallFailsAtBoundary(): void
    {
        try {
            $this->decodeStored([
                'child_status' => 'running',
                'child_turn_no' => 1,
                'last_committed_seq' => 1,
                'model' => 'deepseek/deepseek-v4-flash',
                'reasoning' => 'medium',
                'pending_tool_calls' => [
                    'tc1' => ['name' => '', 'display_line' => ''],
                ],
            ]);
            $this->fail('Expected domain validation failure for blank pending tool call fields.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('Invalid deferred child lifecycle projection', $exception->getMessage());
            $this->assertInstanceOf(ValidationFailedException::class, $exception->getPrevious());
        }
    }

    public function testStandaloneSerializerRoundTripMatchesRepository(): void
    {
        // Non-kernel path still hydrates nested pending rows via PhpDoc + ArrayDenormalizer.
        [$serializer, $validator] = AttributeSerializerValidatorTestFactory::create(withBackedEnumNormalizer: true);
        $projection = new DeferredChildRunLifecycleProjectionDTO(
            childStatus: RunStatus::Running,
            childTurnNo: 1,
            lastCommittedSeq: 1,
            model: 'deepseek/deepseek-v4-flash',
            reasoning: 'medium',
            inputTokens: 1,
            pendingToolCalls: [
                'tc1' => new DeferredPendingToolCallRowDTO(name: 'bash', displayLine: 'bash ls'),
            ],
        );

        /** @var array<string, mixed> $wire */
        $wire = $serializer->normalize($projection, null, [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
        ]);
        $this->assertSame(
            ['tc1' => ['name' => 'bash', 'display_line' => 'bash ls']],
            $wire['pending_tool_calls'],
        );

        $decoded = $serializer->denormalize($wire, DeferredChildRunLifecycleProjectionDTO::class);
        $this->assertInstanceOf(DeferredChildRunLifecycleProjectionDTO::class, $decoded);
        $this->assertCount(0, $validator->validate($decoded));
        $this->assertEquals($projection, $decoded);
    }

    /** @param array<string, mixed> $wire */
    private function decodeStored(array $wire): ?DeferredChildRunLifecycleProjectionDTO
    {
        $children = self::getContainer()->get(DeferredSubagentChildRepository::class);
        $children->insertReservedChild('batch', 'parent', new DeferredSubagentBatchChildIntentDTO('child', 'agent_1', 'scout', 'task', 'test/model', 'medium'));
        self::getContainer()->get(Connection::class)->update('deferred_subagent_child', ['child_lifecycle_projection' => json_encode($wire, \JSON_THROW_ON_ERROR)], ['child_run_id' => 'child']);

        return $children->findByChildRunId('child')?->childLifecycleProjection;
    }

    /**
     * @return array<string, mixed>
     */
    private function encodeProjection(DeferredChildRunLifecycleProjectionDTO $projection): array
    {
        $serializer = self::getContainer()->get(SerializerInterface::class);
        $json = $serializer->serialize(
            $projection,
            'json',
            [AbstractObjectNormalizer::SKIP_NULL_VALUES => true],
        );

        /** @var array<string, mixed> $wire */
        $wire = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);

        return $wire;
    }
}

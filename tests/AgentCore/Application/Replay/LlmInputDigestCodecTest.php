<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Application\Replay;

use Ineersa\AgentCore\Application\Replay\LlmInputDigestCodec;
use Ineersa\AgentCore\Application\Replay\LlmInputIneligibilityEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LlmInputDigestCodecTest extends TestCase
{
    public function testEqualInputsShareOneDigestAndCountTheirBytes(): void
    {
        $codec = new LlmInputDigestCodec();
        $first = $codec->digest($this->step());
        $second = $codec->digest($this->step());

        $this->assertSame(LlmInputDigestCodec::VERSION, $first->version);
        $this->assertNull($first->ineligibility);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $first->digest);
        $this->assertSame($first->digest, $second->digest);
        $this->assertGreaterThan(\strlen('Ünïcode ✓ text'), $first->byteCount);
        $this->assertSame($first->byteCount, $second->byteCount);
    }

    /** @return iterable<string, array{ExecuteLlmStep}> */
    public static function changedInputs(): iterable
    {
        $message = static fn (array $arguments, array $metadata = []): AgentMessage => new AgentMessage('assistant', [['type' => 'text', 'text' => 'Ünïcode ✓ text']], metadata: ['source_model' => 'test/model', 'tool_calls' => [['id' => 'call', 'name' => 'probe', 'arguments' => $arguments]], ...$metadata]);
        $step = static fn (array $messages, string $runId = 'run', int $turnNo = 2, string $stepId = 'step', int $attempt = 1, string $key = 'key', string $tools = 'toolset:run:run:turn:2'): ExecuteLlmStep => new ExecuteLlmStep($runId, $turnNo, $stepId, $attempt, $key, $tools, $messages);
        $user = new AgentMessage('user', [['type' => 'text', 'text' => 'Start']]);

        yield 'float one as integer' => [$step([$user, $message(['b' => 1, 'n' => -0.0, 'f' => 2.5])])];
        yield 'positive zero' => [$step([$user, $message(['b' => 1.0, 'n' => 0.0, 'f' => 2.5])])];
        yield 'nested key order' => [$step([$user, $message(['n' => -0.0, 'b' => 1.0, 'f' => 2.5])])];
        yield 'metadata key order' => [$step([$user, new AgentMessage('assistant', [['type' => 'text', 'text' => 'Ünïcode ✓ text']], metadata: ['tool_calls' => [['id' => 'call', 'name' => 'probe', 'arguments' => ['b' => 1.0, 'n' => -0.0, 'f' => 2.5]]], 'source_model' => 'test/model'])])];
        yield 'message order' => [$step([$message(['b' => 1.0, 'n' => -0.0, 'f' => 2.5]), $user])];
        yield 'string instead of integer' => [$step([$user, $message(['b' => 1.0, 'n' => -0.0, 'f' => '2.5'])])];
        yield 'run' => [$step([$user, $message(['b' => 1.0, 'n' => -0.0, 'f' => 2.5])], runId: 'other')];
        yield 'turn' => [$step([$user, $message(['b' => 1.0, 'n' => -0.0, 'f' => 2.5])], turnNo: 3)];
        yield 'step' => [$step([$user, $message(['b' => 1.0, 'n' => -0.0, 'f' => 2.5])], stepId: 'other')];
        yield 'attempt' => [$step([$user, $message(['b' => 1.0, 'n' => -0.0, 'f' => 2.5])], attempt: 2)];
        yield 'operation key' => [$step([$user, $message(['b' => 1.0, 'n' => -0.0, 'f' => 2.5])], key: 'other')];
        yield 'tools reference' => [$step([$user, $message(['b' => 1.0, 'n' => -0.0, 'f' => 2.5])], tools: 'toolset:run:run:turn:3')];
        yield 'missing message' => [$step([$message(['b' => 1.0, 'n' => -0.0, 'f' => 2.5])])];
        yield 'error flag' => [$step([$user, new AgentMessage('assistant', [['type' => 'text', 'text' => 'Ünïcode ✓ text']], isError: true, metadata: ['source_model' => 'test/model', 'tool_calls' => [['id' => 'call', 'name' => 'probe', 'arguments' => ['b' => 1.0, 'n' => -0.0, 'f' => 2.5]]]])])];
        yield 'whole-second timestamp' => [$step([$user, new AgentMessage('assistant', [['type' => 'text', 'text' => 'Ünïcode ✓ text']], timestamp: new \DateTimeImmutable('2026-12-17T10:00:00+00:00'), metadata: ['source_model' => 'test/model', 'tool_calls' => [['id' => 'call', 'name' => 'probe', 'arguments' => ['b' => 1.0, 'n' => -0.0, 'f' => 2.5]]]])])];
    }

    #[DataProvider('changedInputs')]
    public function testEveryTypedDifferenceChangesTheDigest(ExecuteLlmStep $changed): void
    {
        $codec = new LlmInputDigestCodec();
        $digest = $codec->digest($changed);

        $this->assertNull($digest->ineligibility);
        $this->assertNotSame($codec->digest($this->step())->digest, $digest->digest);
    }

    /** @return iterable<string, array{AgentMessage, LlmInputIneligibilityEnum}> */
    public static function ineligibleMessages(): iterable
    {
        yield 'empty object argument' => [new AgentMessage('assistant', [], metadata: ['tool_calls' => [['id' => 'call', 'arguments' => new \stdClass()]]]), LlmInputIneligibilityEnum::NonArrayObject];
        yield 'enum in details' => [new AgentMessage('tool', [], details: ['status' => RunStatus::Running]), LlmInputIneligibilityEnum::NonArrayObject];
        yield 'nested date' => [new AgentMessage('tool', [], structuredContent: ['at' => new \DateTimeImmutable('2026-12-17T10:00:00+00:00')]), LlmInputIneligibilityEnum::NonArrayObject];
        yield 'subsecond timestamp' => [new AgentMessage('user', [['type' => 'text', 'text' => 'x']], timestamp: new \DateTimeImmutable('2026-12-17T10:00:00.250000+00:00')), LlmInputIneligibilityEnum::SubsecondTimestamp];
        yield 'string content part' => [new AgentMessage('user', ['text']), LlmInputIneligibilityEnum::UnsupportedValue];
        yield 'keyed content parts' => [new AgentMessage('user', [1 => ['type' => 'text', 'text' => 'x']]), LlmInputIneligibilityEnum::UnsupportedValue];
    }

    #[DataProvider('ineligibleMessages')]
    public function testValuesTheArchiveCannotReproduceAreIneligible(AgentMessage $message, LlmInputIneligibilityEnum $reason): void
    {
        $digest = (new LlmInputDigestCodec())->digest(new ExecuteLlmStep('run', 1, 'step', 1, 'key', 'tools', [new AgentMessage('user', [['type' => 'text', 'text' => 'Start']]), $message]));

        $this->assertNull($digest->digest);
        $this->assertSame($reason, $digest->ineligibility);
        $this->assertSame(LlmInputDigestCodec::VERSION, $digest->version);
    }

    public function testCallbackSeesTheBytesHashedAfterEachMessage(): void
    {
        $seen = [];
        $digest = (new LlmInputDigestCodec())->digest($this->step(), static function (int $bytes) use (&$seen): void {
            $seen[] = $bytes;
        });

        $this->assertCount(2, $seen);
        $this->assertLessThan($seen[1], $seen[0]);
        $this->assertSame($digest->byteCount, $seen[1]);
    }

    private function step(): ExecuteLlmStep
    {
        return new ExecuteLlmStep('run', 2, 'step', 1, 'key', 'toolset:run:run:turn:2', [
            new AgentMessage('user', [['type' => 'text', 'text' => 'Start']]),
            new AgentMessage('assistant', [['type' => 'text', 'text' => 'Ünïcode ✓ text']], metadata: ['source_model' => 'test/model', 'tool_calls' => [['id' => 'call', 'name' => 'probe', 'arguments' => ['b' => 1.0, 'n' => -0.0, 'f' => 2.5]]]]),
        ]);
    }
}

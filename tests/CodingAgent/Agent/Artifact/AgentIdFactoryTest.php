<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Artifact;

use Ineersa\CodingAgent\Agent\Artifact\AgentIdFactory;
use PHPUnit\Framework\TestCase;

final class AgentIdFactoryTest extends TestCase
{
    public function testHandlesAreFrozenForAKnownParent(): void
    {
        $factory = new AgentIdFactory();

        $this->assertSame(640_000, $factory->capacity());
        $this->assertSame(
            ['camel-6184', 'caribou-4103', 'cheetah-2022', 'cheetah-9941'],
            array_map(static fn (int $position): string => $factory->forPosition('known-parent', $position), [0, 1, 2, 3]),
        );
        $this->assertSame('osprey-6709', $factory->forPosition('another-parent', 0), 'Another parent starts elsewhere.');
    }

    public function testEveryPositionOfOneParentHasItsOwnWellFormedHandle(): void
    {
        $factory = new AgentIdFactory();
        $seen = [];
        // The stride wraps the whole space hundreds of times over these positions.
        for ($position = 0; $position < 25_000; ++$position) {
            $agentId = $factory->forPosition('parent', $position);
            $this->assertMatchesRegularExpression(AgentIdFactory::PATTERN, $agentId);
            $this->assertArrayNotHasKey($agentId, $seen, \sprintf('Position %d repeats position %d.', $position, $seen[$agentId] ?? -1));
            $seen[$agentId] = $position;
        }
        $last = $factory->forPosition('parent', $factory->capacity() - 1);
        $this->assertArrayNotHasKey($last, $seen);
    }

    public function testPositionsOutsideTheSpaceAreRefused(): void
    {
        $factory = new AgentIdFactory();

        foreach ([-1, $factory->capacity()] as $position) {
            try {
                $factory->forPosition('parent', $position);
                $this->fail('An exhausted or negative position must not get a handle.');
            } catch (\OverflowException $exception) {
                $this->assertStringContainsString('no agent_id left', $exception->getMessage());
            }
        }
    }
}

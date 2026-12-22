<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution\Subagent\Batch\Deferred\Launch;

use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeferredSubagentBatchIdentityFactoryTest extends TestCase
{
    /** Identities Hatfield 0.4.1 stored. A redelivered launch must find the same child again. */
    #[DataProvider('storedIdentities')]
    public function testIdentitiesMatchTheOnesStoredByEarlierReleases(string $toolCallId, string $lifecycleId, string $childRunId, string $artifactId): void
    {
        $factory = new DeferredSubagentBatchIdentityFactory();

        $this->assertSame($lifecycleId, $factory->batchLifecycleId('4', $toolCallId));
        $this->assertSame(['childRunId' => $childRunId, 'artifactId' => $artifactId], $factory->childIdentity('4', $toolCallId, 1));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function storedIdentities(): iterable
    {
        yield 'foreground child' => ['chatcmpl-tool-959eaa4cd19939f3', '9a45caec-6484-5098-a592-e5761c9917c7', '9097f7a9-0a60-5448-b076-ea355be4a369', 'agent_495f3a3c2f6adc00'];
        yield 'background child' => ['chatcmpl-tool-872314fea0df4f1c', 'd4821189-aa5e-59b8-81a6-89696d2762b8', '767bf522-2f14-55a4-a83e-95ba03dc78b1', 'agent_387814c42e2e947a'];
    }
}

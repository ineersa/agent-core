<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Artifact;

use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\ChildRunFixture;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;

final class AgentArtifactSessionListingTest extends IsolatedKernelTestCase
{
    public function testChildRunsAreNotSessions(): void
    {
        $sessions = self::getContainer()->get(HatfieldSessionStore::class);
        $parent = $sessions->createSession('Test parent session');
        ChildRunFixture::create(self::getContainer(), $parent, 'scout-001', 'child-run');

        $listed = array_column($sessions->listSessions(), 'sessionId');
        $this->assertContains($parent, $listed);
        $this->assertNotContains('child-run', $listed);
        $this->assertFalse($sessions->exists('child-run'));
    }
}

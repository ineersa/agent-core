<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Artifact;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

final class AgentArtifactRegistryTest extends TestCase
{
    private string $projectDir;
    private SessionAgentArtifactPathResolver $pathResolver;
    private AgentArtifactRegistry $registry;
    private TestLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectDir = TestDirectoryIsolation::createOsTempDir('hatfield-agent-registry');
        TestDirectoryIsolation::createHatfieldTree($this->projectDir, withSessions: true);
        $this->pathResolver = new SessionAgentArtifactPathResolver(new HatfieldSessionStore(
            appConfig: new AppConfig(tui: new TuiConfig(theme: 'default'), logging: new LoggingConfig(), cwd: $this->projectDir),
            entityManager: $this->createStub(EntityManagerInterface::class),
            dispatcher: new EventDispatcher(), lockFactory: new LockFactory(new FlockStore())));
        $this->registry = new AgentArtifactRegistry($this->pathResolver, new LockFactory(new FlockStore()), $this->logger = new TestLogger());
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        TestDirectoryIsolation::removeDirectory($this->projectDir);
    }

    public function testAHandoffIsWrittenOnceUnderItsParentSession(): void
    {
        $this->assertSame("# First\n\nDone.", $this->registry->storeHandoff('parent', 'agent_1', 'first', "# First\n\nDone."));
        $this->assertSame("# First\n\nDone.", $this->registry->storeHandoff('parent', 'agent_1', 'first', 'rendered again'), 'A repetition keeps the first text.');
        $this->registry->storeHandoff('parent', 'agent_1', 'second', '# Second');

        $this->assertSame("# First\n\nDone.", $this->registry->readHandoff('parent', 'agent_1', 'first'));
        $this->assertSame('# Second', $this->registry->readHandoff('parent', 'agent_1', 'second'));
        $this->assertSame("# First\n\nDone.", file_get_contents($this->projectDir.'/.hatfield/sessions/parent/artifacts/agents/agent_1/handoffs/first.md'));
    }

    public function testAHandoffThatCannotBeWrittenIsAnError(): void
    {
        $directory = $this->pathResolver->resolveArtifactDir('parent', 'agent_1');
        mkdir($directory, recursive: true);
        touch($directory.'/handoffs');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Failed to write handoff "first" for artifact "agent_1"');
        $this->registry->storeHandoff('parent', 'agent_1', 'first', 'text');
    }

    #[TestWith(['parent', 'agent_1', 'missing'])]
    #[TestWith(['parent', '../evil', 'first'])]
    #[TestWith(['../evil', 'agent_1', 'first'])]
    #[TestWith(['parent', 'agent_1', '../../evil'])]
    #[TestWith(['parent', 'agent_1', "evil\0"])]
    public function testOnlyExistingHandoffsWithPlainIdsAreRead(string $parent, string $artifact, string $handoff): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->registry->readHandoff($parent, $artifact, $handoff);
    }

    public function testChildrenKeepTheLifetimeTheyWereBoundIn(): void
    {
        $this->registry->bindToCurrentParentLifetime('parent', 'agent_1');
        $this->registry->bindToCurrentParentLifetime('parent', 'agent_2');
        $this->assertTrue($this->registry->belongsToCurrentParentLifetime('parent', 'agent_1'));
        $this->assertTrue($this->registry->belongsToCurrentParentLifetime('parent', 'agent_2'));

        $this->registry->beginParentLifetime('parent');
        $this->registry->bindToCurrentParentLifetime('parent', 'agent_2');
        $this->assertFalse($this->registry->belongsToCurrentParentLifetime('parent', 'agent_1'));
        $this->assertTrue($this->registry->belongsToCurrentParentLifetime('parent', 'agent_2'));
        $this->assertFalse($this->registry->belongsToCurrentParentLifetime('other', 'agent_2'));
    }

    public function testCorruptLifetimesAreUnknownAndLogged(): void
    {
        $this->registry->bindToCurrentParentLifetime('parent', 'agent_1');
        file_put_contents($this->pathResolver->resolveArtifactsBasePath('parent').'/lifetimes.json', '{not json');

        $this->assertFalse($this->registry->belongsToCurrentParentLifetime('parent', 'agent_1'));
        $this->assertSame(['agent_artifacts.lifetimes_unreadable'], array_values(array_unique(array_column($this->logger->records, 'message'))));

        // The next session start replaces the file.
        $this->registry->beginParentLifetime('parent');
        $this->registry->bindToCurrentParentLifetime('parent', 'agent_1');
        $this->assertTrue($this->registry->belongsToCurrentParentLifetime('parent', 'agent_1'));
    }

    public function testLifetimesThatCannotBeReadAreLoggedWithTheReasonAndKept(): void
    {
        if (0 === posix_geteuid()) {
            $this->markTestSkipped('Root bypasses the filesystem permission contract.');
        }
        $this->registry->bindToCurrentParentLifetime('parent', 'agent_1');
        $path = $this->pathResolver->resolveArtifactsBasePath('parent').'/lifetimes.json';
        $before = file_get_contents($path);
        chmod($path, 0);

        $this->assertFalse($this->registry->belongsToCurrentParentLifetime('parent', 'agent_1'));
        $this->registry->beginParentLifetime('parent');
        try {
            $this->registry->bindToCurrentParentLifetime('parent', 'agent_2');
            $this->fail('A child that cannot be bound must not start.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Permission denied', $exception->getMessage());
        }

        chmod($path, 0600);
        $this->assertSame($before, file_get_contents($path));
        $this->assertCount(2, $this->logger->records);
        foreach ($this->logger->records as $record) {
            $this->assertStringContainsString('Permission denied', $record['context']['error']);
        }
    }

    public function testResolveArtifactsBasePath(): void
    {
        $parentRunId = 'parent-'.bin2hex(random_bytes(4));
        $expected = $this->projectDir.'/.hatfield/sessions/'.$parentRunId.'/artifacts/agents';

        $this->assertSame($expected, $this->pathResolver->resolveArtifactsBasePath($parentRunId));
    }

    public function testResolveArtifactsBasePathRejectsPathTraversal(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('path separators');

        $this->pathResolver->resolveArtifactsBasePath('../sessions');
    }

    public function testResolveArtifactDir(): void
    {
        $parentRunId = 'parent-'.bin2hex(random_bytes(4));
        $expected = $this->projectDir.'/.hatfield/sessions/'.$parentRunId.'/artifacts/agents/agent_01HX';

        $this->assertSame($expected, $this->pathResolver->resolveArtifactDir($parentRunId, 'agent_01HX'));
    }

    public function testResolveArtifactDirRejectsDotInArtifactId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must not be "."');

        $this->pathResolver->resolveArtifactDir('parent', '.');
    }

    public function testResolveArtifactDirRejectsPathTraversal(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('path separators');

        $this->pathResolver->resolveArtifactDir('parent', 'a/b');
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Repository\RunRelationshipReaderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionScratchDirectory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

final class SessionScratchDirectoryTest extends IsolatedKernelTestCase
{
    private HatfieldSessionStore $store;
    private TestLogger $logger;
    private SessionScratchDirectory $scratch;
    /** @var list<string> */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Scratch directories live in the system temp directory. Castor points
        // TMPDIR at a scope it allocated for this QA run; never run against the
        // real temp directory a user's sessions use.
        $run = (string) getenv('HATFIELD_QA_RUN_ID');
        if ('' === $run || !str_starts_with(basename(sys_get_temp_dir()), 'qa-'.substr($run, -8).'-')) {
            $this->fail('The system temp directory is not the QA run scope: '.sys_get_temp_dir());
        }

        $this->store = self::getContainer()->get(HatfieldSessionStore::class);
        $this->logger = new TestLogger();
        $relationships = new class implements RunRelationshipReaderInterface {
            public function isAgentChild(string $runId): bool
            {
                return str_starts_with($runId, 'child-');
            }

            public function readParentRunId(string $runId): ?string
            {
                if ('unknown' === $runId) {
                    throw new \RuntimeException('Operational relationship for run "unknown" is missing.');
                }

                return str_starts_with($runId, 'child-') ? substr($runId, 6) : null;
            }

            public function requireKnownTopLevel(string $runId): void
            {
            }
        };
        $this->scratch = new SessionScratchDirectory($this->store, $relationships, $this->logger);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->created);
        parent::tearDown();
    }

    public function testContextCreatesAnOwnerOnlyDirectoryAndNamesItsVariable(): void
    {
        $path = $this->path('41');

        $context = $this->scratch->context('41');

        $this->assertDirectoryExists($path);
        $this->assertFalse(is_link($path));
        $this->assertSame(0700, fileperms($path) & 0777);
        $this->assertSame(posix_geteuid(), fileowner($path));
        $this->assertStringStartsWith(rtrim(sys_get_temp_dir(), '/').'/hatfield-scratch-', $path);
        $this->assertStringContainsString($path, $context);
        $this->assertStringContainsString('$HATFIELD_SCRATCH_DIR', $context);
        $this->assertStringContainsString('may disappear', $context);
    }

    public function testTheSameSessionIdInAnotherProjectStoreGetsAnotherDirectory(): void
    {
        $otherProject = TestDirectoryIsolation::createProjectTempDir('scratch-other-project');
        $other = new HatfieldSessionStore(
            appConfig: new AppConfig(tui: new TuiConfig(theme: 'default'), logging: new LoggingConfig(), cwd: $otherProject),
            entityManager: $this->createStub(EntityManagerInterface::class),
            dispatcher: new EventDispatcher(),
            lockFactory: new LockFactory(new FlockStore()),
        );
        try {
            $this->assertNotSame($this->store->resolveScratchDirectory('1'), $other->resolveScratchDirectory('1'));
            $this->assertSame(\dirname($this->store->resolveScratchDirectory('1')), \dirname($other->resolveScratchDirectory('1')));
        } finally {
            TestDirectoryIsolation::removeDirectory($otherProject);
        }
    }

    public function testAChildRunUsesItsParentsDirectoryAndVariable(): void
    {
        $path = $this->path('42');

        $this->assertSame(['HATFIELD_SCRATCH_DIR' => $path], $this->scratch->environment('42'));
        $this->assertSame(['HATFIELD_SCRATCH_DIR' => $path], $this->scratch->environment('child-42'));
    }

    public function testFilesSurviveAResumeAndAMissingDirectoryIsRecreatedEmpty(): void
    {
        $path = $this->path('43');
        $this->scratch->context('43');
        file_put_contents($path.'/kept.txt', 'kept');

        $this->scratch->context('43');
        $this->assertFileExists($path.'/kept.txt');

        (new Filesystem())->remove($path);
        $this->assertSame(['HATFIELD_SCRATCH_DIR' => $path], $this->scratch->environment('43'));
        $this->assertDirectoryExists($path);
        $this->assertSame(['.', '..'], scandir($path));
        $this->assertSame([], $this->logger->records);
    }

    public function testASymlinkIsRefusedWithItsReasonAndTheSessionGoesOnWithoutAVariable(): void
    {
        $path = $this->path('44');
        $target = TestDirectoryIsolation::createProjectTempDir('scratch-symlink-target');
        try {
            symlink($target, $path);

            $context = $this->scratch->context('44');

            $this->assertSame('<scratch_directory>Unavailable for this session: Scratch directory "'.$path.'" is a symbolic link.</scratch_directory>', $context);
            $this->assertSame([], $this->scratch->environment('44'));
            $this->assertTrue(is_link($path), 'The refused path is left as it was');
            $this->assertSame(0750, fileperms($target) & 0777, 'The link target is not touched');
            $this->assertCount(2, $this->logger->records);
            $this->assertSame('scratch_directory.refused', $this->logger->records[0]['message']);
        } finally {
            TestDirectoryIsolation::removeDirectory($target);
        }
    }

    public function testANonDirectoryIsRefused(): void
    {
        $path = $this->path('45');
        file_put_contents($path, 'not a directory');

        $this->assertStringContainsString('exists and is not a directory', $this->scratch->context('45'));
        $this->assertSame([], $this->scratch->environment('45'));
    }

    public function testAnUnknownRunIsReportedAndGetsNoVariable(): void
    {
        $this->assertSame([], $this->scratch->environment('unknown'));
        $this->assertSame('scratch_directory.refused', $this->logger->records[0]['message']);
        $this->assertStringContainsString('relationship', $this->logger->records[0]['context']['exception']->getMessage());
    }

    private function path(string $sessionId): string
    {
        $path = $this->store->resolveScratchDirectory($sessionId);
        $this->created[] = $path;

        return $path;
    }
}

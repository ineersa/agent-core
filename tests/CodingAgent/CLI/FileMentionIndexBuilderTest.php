<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\CLI\FileMentionIndexBuilder;
use Ineersa\CodingAgent\CLI\FileMentionIndexLockHeldException;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\FileMentionsConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Tui\Completion\CompletionContext;
use Ineersa\Tui\Completion\FileMentionCompletionProvider;
use Ineersa\Tui\Completion\FileMentionIndexReader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Process\Process;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[CoversClass(FileMentionIndexBuilder::class)]
final class FileMentionIndexBuilderTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = TestDirectoryIsolation::createOsTempDir('editor09-builder');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
    }

    #[Test]
    public function nonGitRequiresOptInForSchedulingAndReadingButNotManualRefresh(): void
    {
        $cwd = $this->tmpDir.'/project';
        mkdir($cwd);
        touch($cwd.'/.env.example');
        $index = $this->tmpDir.'/index.jsonl';
        $builder = new FileMentionIndexBuilder($cwd, $index, $this->createLogger(), $this->createLockFactory());
        $builder->refreshScheduled();
        $this->assertFileDoesNotExist($index);
        $this->assertTrue($builder->refresh());
        $this->assertSame(['.env.example'], $this->indexPaths($index));
        $reader = FileMentionIndexReader::fromBuilder($index, $builder);
        $this->assertSame([], $reader->getEntries());
        $this->assertSame([], $reader->getPathsLower());
        $this->assertSame([], $reader->getBasenamesLower());
    }

    #[Test]
    public function optedInFinderPrunesHiddenAndGeneratedDirectoriesButKeepsDotfiles(): void
    {
        $cwd = $this->tmpDir.'/project';
        mkdir($cwd.'/src', 0755, true);
        touch($cwd.'/src/.env.example');
        foreach (['.npm', '__pycache__', 'coverage'] as $name) {
            mkdir($cwd.'/src/'.$name);
            touch($cwd.'/src/'.$name.'/hidden');
        }
        $index = $this->tmpDir.'/index.jsonl';
        $config = new AppConfig(new TuiConfig('test'), new LoggingConfig(), cwd: $cwd, fileMentions: new FileMentionsConfig(indexNonGit: true));
        $builder = FileMentionIndexBuilder::fromAppConfig($config, $index, new TestLogger(), $this->createLockFactory());
        $builder->refreshScheduled();
        $reader = FileMentionIndexReader::fromBuilder($index, $builder);
        $this->assertSame(['src', 'src/.env.example'], $reader->getPathsLower());
    }

    #[Test]
    public function includesFilesAndDirectories(): void
    {
        mkdir($this->tmpDir.'/src', 0755, true);
        touch($this->tmpDir.'/src/foo.php');
        mkdir($this->tmpDir.'/src/nested', 0755, true);
        touch($this->tmpDir.'/src/nested/bar.php');

        $indexPath = $this->tmpDir.'/index.jsonl';
        $builder = new FileMentionIndexBuilder($this->tmpDir, $indexPath, logger: $this->createLogger(), lockFactory: $this->createLockFactory());
        $count = $builder->build();

        $this->assertGreaterThanOrEqual(3, $count);

        $lines = file($indexPath, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        $this->assertNotFalse($lines);

        $paths = array_map(static fn (string $l): string => json_decode($l, true)['path'], $lines);
        sort($paths);

        $this->assertContains('src', $paths);
        $this->assertContains('src/foo.php', $paths);
        $this->assertContains('src/nested', $paths);
        $this->assertContains('src/nested/bar.php', $paths);
    }

    #[Test]
    public function excludesDefaultNoisyDirectories(): void
    {
        mkdir($this->tmpDir.'/vendor', 0755, true);
        touch($this->tmpDir.'/vendor/excluded.php');
        mkdir($this->tmpDir.'/node_modules', 0755, true);
        touch($this->tmpDir.'/node_modules/excluded.js');
        mkdir($this->tmpDir.'/var', 0755, true);
        touch($this->tmpDir.'/var/excluded.log');
        mkdir($this->tmpDir.'/.git', 0755, true);
        touch($this->tmpDir.'/.git/config');
        mkdir($this->tmpDir.'/.hatfield', 0755, true);
        mkdir($this->tmpDir.'/.hatfield/sessions', 0755, true);
        touch($this->tmpDir.'/.hatfield/sessions/excluded.json');
        mkdir($this->tmpDir.'/.hatfield/tmp', 0755, true);
        touch($this->tmpDir.'/.hatfield/tmp/excluded.tmp');
        mkdir($this->tmpDir.'/.hatfield/cache', 0755, true);
        touch($this->tmpDir.'/.hatfield/cache/excluded.cache');

        // Files OUTSIDE excluded dirs should be included.
        touch($this->tmpDir.'/included.php');

        $indexPath = $this->tmpDir.'/index.jsonl';
        $builder = new FileMentionIndexBuilder($this->tmpDir, $indexPath, logger: $this->createLogger(), lockFactory: $this->createLockFactory());
        $count = $builder->build();

        $lines = file($indexPath, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        $this->assertNotFalse($lines);

        $paths = array_map(static fn (string $l): string => json_decode($l, true)['path'], $lines);

        // Included paths should appear.
        $this->assertContains('included.php', $paths);

        // Excluded directories should NOT appear.
        foreach ($paths as $path) {
            $this->assertStringNotContainsString('vendor/', $path);
            $this->assertStringNotContainsString('node_modules/', $path);
            $this->assertStringNotContainsString('var/', $path);
            $this->assertStringNotContainsString('.git/', $path);
            $this->assertStringNotContainsString('.hatfield/sessions', $path);
            $this->assertStringNotContainsString('.hatfield/tmp', $path);
            $this->assertStringNotContainsString('.hatfield/cache', $path);
        }
    }

    /**
     * Non-Git Finder fallback must pre-prune cache-* / nested noisy trees
     * (old code only excluded exact `.hatfield/cache` and still descended
     * into cache-qa / cache-paraT variants).
     */
    #[Test]
    public function nonGitFallbackExcludesCacheSuffixedAndNestedNoisyTrees(): void
    {
        // Bare directory tree without .git → Finder fallback path.
        mkdir($this->tmpDir.'/src', 0755, true);
        touch($this->tmpDir.'/src/kept.php');

        mkdir($this->tmpDir.'/.hatfield/cache-qa-20260729-deadbeef', 0755, true);
        touch($this->tmpDir.'/.hatfield/cache-qa-20260729-deadbeef/huge.cache');
        mkdir($this->tmpDir.'/.hatfield/cache-paraT16', 0755, true);
        touch($this->tmpDir.'/.hatfield/cache-paraT16/para.cache');
        mkdir($this->tmpDir.'/.hatfield/cache', 0755, true);
        touch($this->tmpDir.'/.hatfield/cache/excluded.cache');
        mkdir($this->tmpDir.'/.hatfield/sessions/sess', 0755, true);
        touch($this->tmpDir.'/.hatfield/sessions/sess/events.jsonl');
        mkdir($this->tmpDir.'/.hatfield/tmp', 0755, true);
        touch($this->tmpDir.'/.hatfield/tmp/tmp.file');

        mkdir($this->tmpDir.'/tools/phar/vendor/pkg', 0755, true);
        touch($this->tmpDir.'/tools/phar/vendor/pkg/excluded.php');
        mkdir($this->tmpDir.'/apps/web/node_modules/pkg', 0755, true);
        touch($this->tmpDir.'/apps/web/node_modules/pkg/excluded.js');
        mkdir($this->tmpDir.'/packages/foo/var/cache', 0755, true);
        touch($this->tmpDir.'/packages/foo/var/cache/excluded.log');

        // Legitimate source whose basename substring is not a path component.
        touch($this->tmpDir.'/src/vendorish.php');

        $indexPath = $this->tmpDir.'/index.jsonl';
        $builder = new FileMentionIndexBuilder($this->tmpDir, $indexPath, logger: $this->createLogger(), lockFactory: $this->createLockFactory());
        $builder->build();

        $paths = $this->indexPaths($indexPath);

        $this->assertContains('src', $paths);
        $this->assertContains('src/kept.php', $paths);
        $this->assertContains('src/vendorish.php', $paths);

        foreach ($paths as $path) {
            $this->assertStringNotContainsString('cache-qa-', $path, $path);
            $this->assertStringNotContainsString('cache-paraT', $path, $path);
            $this->assertStringNotContainsString('.hatfield/cache/', $path, $path);
            $this->assertStringNotContainsString('.hatfield/sessions', $path, $path);
            $this->assertStringNotContainsString('.hatfield/tmp', $path, $path);
            $this->assertStringNotContainsString('/vendor/', '/'.$path.'/');
            $this->assertStringNotContainsString('/node_modules/', '/'.$path.'/');
            $this->assertStringNotContainsString('/var/', '/'.$path.'/');
        }
    }

    /**
     * Git-native enumeration: tracked + untracked non-ignored files,
     * inferred parent dirs, nested .gitignore, NUL-safe special names,
     * and explicit noisy trees even when tracked.
     */
    #[Test]
    public function gitWorktreeEnumeratesTrackedUntrackedAndExcludesNoisyTrees(): void
    {
        if (!$this->gitAvailable()) {
            $this->markTestSkipped('git is not available.');
        }

        $repo = $this->tmpDir.'/git-repo';
        mkdir($repo, 0755, true);
        $this->runGit($repo, ['init', '-q']);
        $this->runGit($repo, ['config', 'user.email', 'test@example.com']);
        $this->runGit($repo, ['config', 'user.name', 'Test']);

        // Nested ignore of build/ (must not appear even if present on disk).
        file_put_contents($repo.'/.gitignore', "build/\n.hatfield/cache-*/\n");
        mkdir($repo.'/src/nested', 0755, true);
        file_put_contents($repo.'/src/nested/tracked.php', "<?php\n");
        mkdir($repo.'/build', 0755, true);
        file_put_contents($repo.'/build/artifact.bin', 'x');

        // Path with spaces (and a newline-named file via direct write).
        mkdir($repo.'/dir with spaces', 0755, true);
        file_put_contents($repo.'/dir with spaces/file.php', "<?php\n");
        $newlineName = "weird\nname.php";
        file_put_contents($repo.'/'.$newlineName, "<?php\n");

        // Explicit noisy trees (also force-add one tracked vendor file so
        // --cached would surface it without our path-component filter).
        mkdir($repo.'/tools/phar/vendor/pkg', 0755, true);
        file_put_contents($repo.'/tools/phar/vendor/pkg/excluded.php', "<?php\n");
        mkdir($repo.'/.hatfield/cache-qa-20260729-deadbeef', 0755, true);
        file_put_contents($repo.'/.hatfield/cache-qa-20260729-deadbeef/huge.cache', 'x');
        mkdir($repo.'/.hatfield/sessions/s1', 0755, true);
        file_put_contents($repo.'/.hatfield/sessions/s1/events.jsonl', '{}');
        mkdir($repo.'/var/tmp', 0755, true);
        file_put_contents($repo.'/var/tmp/x.log', 'x');

        $this->runGit($repo, ['add', '-A']);
        // Force-add ignored noisy path if git refused it; ignore failure.
        $this->runGitAllowFail($repo, ['add', '-f', 'tools/phar/vendor/pkg/excluded.php']);
        $this->runGit($repo, ['commit', '-q', '-m', 'seed']);

        // Untracked non-ignored file must still be indexed.
        file_put_contents($repo.'/src/untracked.php', "<?php\n");

        $indexPath = $this->tmpDir.'/git-index.jsonl';
        $builder = new FileMentionIndexBuilder($repo, $indexPath, logger: $this->createLogger(), lockFactory: $this->createLockFactory());
        mkdir($repo.'/.github');
        touch($repo.'/.github/example');
        $builder->refreshScheduled();
        $paths = $this->indexPaths($indexPath);
        $reader = FileMentionIndexReader::fromBuilder($indexPath, $builder);
        $this->assertContains('.github/example', $reader->getPathsLower());

        $this->assertContains('src', $paths);
        $this->assertContains('src/nested', $paths);
        $this->assertContains('src/nested/tracked.php', $paths);
        $this->assertContains('src/untracked.php', $paths);
        $this->assertContains('dir with spaces', $paths);
        $this->assertContains('dir with spaces/file.php', $paths);
        $this->assertContains($newlineName, $paths);

        foreach ($paths as $path) {
            $this->assertStringNotContainsString('build/', $path, $path);
            $this->assertStringNotContainsString('cache-qa-', $path, $path);
            $this->assertStringNotContainsString('.hatfield/sessions', $path, $path);
            $this->assertStringNotContainsString('/vendor/', '/'.$path.'/');
            $this->assertStringNotContainsString('/var/', '/'.$path.'/');
        }
    }

    #[Test]
    public function writesAtomically(): void
    {
        touch($this->tmpDir.'/existing.php');

        $indexPath = $this->tmpDir.'/index.jsonl';
        $builder = new FileMentionIndexBuilder($this->tmpDir, $indexPath, logger: $this->createLogger(), lockFactory: $this->createLockFactory());
        $builder->build();

        $this->assertFileExists($indexPath);

        // No leftover tmp files after build.
        $tmpFiles = glob($this->tmpDir.'/*.tmp.*');
        $this->assertEmpty($tmpFiles, 'No temp files should remain after atomic rename.');
    }

    #[Test]
    public function capsEntriesAtMaxLimit(): void
    {
        // Create many files.
        for ($i = 0; $i < 100; ++$i) {
            touch($this->tmpDir.'/file_'.str_pad((string) $i, 3, '0', \STR_PAD_LEFT).'.txt');
        }

        $indexPath = $this->tmpDir.'/index.jsonl';
        $builder = new FileMentionIndexBuilder($this->tmpDir, $indexPath, logger: $this->createLogger(), lockFactory: $this->createLockFactory());
        $count = $builder->build();

        $this->assertLessThanOrEqual(50_000, $count);
        $this->assertGreaterThan(0, $count);
    }

    #[Test]
    public function nonBlockingLockPreventsConcurrentBuild(): void
    {
        touch($this->tmpDir.'/a.php');

        $indexPath = $this->tmpDir.'/index.jsonl';
        // Both builders share the same LockFactory → same lock resource.
        $lockFactory = $this->createLockFactory();

        // Manually hold the lock to simulate concurrent build.
        $lock = $lockFactory->createLock('file_mention_index.'.hash('xxh32', $indexPath), ttl: 300.0);
        $this->assertTrue($lock->acquire(false), 'Should acquire lock when no one holds it.');

        $builder = new FileMentionIndexBuilder($this->tmpDir, $indexPath, logger: $this->createLogger(), lockFactory: $lockFactory);

        // Builder should throw because lock is held.
        $this->expectException(FileMentionIndexLockHeldException::class);
        $builder->build();
    }

    #[Test]
    public function lockReleasedAfterBuild(): void
    {
        touch($this->tmpDir.'/a.php');

        $indexPath = $this->tmpDir.'/index.jsonl';
        $lockFactory = $this->createLockFactory();

        $builder1 = new FileMentionIndexBuilder($this->tmpDir, $indexPath, logger: $this->createLogger(), lockFactory: $lockFactory);
        $count = $builder1->build();
        $this->assertGreaterThan(0, $count);

        // Lock should be released — second build with same lock factory succeeds.
        $builder2 = new FileMentionIndexBuilder($this->tmpDir, $indexPath, logger: $this->createLogger(), lockFactory: $lockFactory);
        $count2 = $builder2->build();
        $this->assertGreaterThan(0, $count2);
    }

    #[Test]
    public function keepsOldIndexOnBuildFailure(): void
    {
        // Create a valid existing index.
        $indexPath = $this->tmpDir.'/index.jsonl';
        file_put_contents($indexPath, '{"path":"old.php","dir":false}');

        // Try to build with a non-existent cwd — should fail.
        $builder = new FileMentionIndexBuilder(
            $this->tmpDir.'/nonexistent',
            $indexPath,
            logger: $this->createLogger(),
            lockFactory: $this->createLockFactory(),
        );

        try {
            $builder->build();
            $this->fail('Expected RuntimeException for non-existent cwd.');
        } catch (\RuntimeException) {
            // Expected — build failed.
        }

        // Old index should still exist and be intact.
        $this->assertFileExists($indexPath);
        $content = file_get_contents($indexPath);
        $this->assertNotFalse($content);
        $this->assertStringContainsString('old.php', $content);
    }

    /**
     * Round-trip: builder writes index → reader reloads → provider
     * creates suggestion → applying replacement produces expected.
     *
     * @ path text.  Exercises the full index → completion chain.
     */
    #[Test]
    public function roundTripBuilderToCompletion(): void
    {
        // ── Build filesystem fixtures ──
        mkdir($this->tmpDir.'/src', 0755, true);
        touch($this->tmpDir.'/src/foo.php');
        mkdir($this->tmpDir.'/src/nested', 0755, true);
        touch($this->tmpDir.'/src/nested/bar.php');
        mkdir($this->tmpDir.'/dir with spaces', 0755, true);
        touch($this->tmpDir.'/dir with spaces/file.php');

        // ── Builder writes index ──
        $indexPath = $this->tmpDir.'/index.jsonl';
        $builder = new FileMentionIndexBuilder($this->tmpDir, $indexPath, logger: $this->createLogger(), lockFactory: $this->createLockFactory());
        $count = $builder->build();
        $this->assertGreaterThan(0, $count);

        // ── Reader loads the index ──
        $reader = new FileMentionIndexReader($indexPath);

        // ── Provider creates suggestions ──
        $provider = new FileMentionCompletionProvider($reader);

        // ── @ matching: verify suggestions are correct ──
        $suggestions = $provider->getSuggestions(
            CompletionContext::forCursorAtEnd('@src/'),
        );
        $this->assertGreaterThan(0, \count($suggestions));

        // Find the src/foo.php suggestion
        $foo = null;
        foreach ($suggestions as $s) {
            if (str_ends_with($s->display, 'src/foo.php')) {
                $foo = $s;
                break;
            }
        }
        $this->assertNotNull($foo);
        $this->assertStringStartsWith('@', $foo->insertText);
        $this->assertStringEndsWith(' ', $foo->insertText);

        // ── Simulate acceptance via CompletionListener ──
        $currentText = '@src/';
        $applied = substr_replace(
            $currentText,
            $foo->insertText,
            $foo->replacementStart,
            $foo->replacementLength,
        );
        $this->assertStringStartsWith('@', $applied);

        // ── @ directory suggestion ──
        $dirSuggs = $provider->getSuggestions(
            CompletionContext::forCursorAtEnd('@src'),
        );
        $nestedDir = null;
        foreach ($dirSuggs as $s) {
            // Display includes @ prefix and trailing / for dirs,
            // e.g. "@src/nested/".
            $displayWithoutAt = substr($s->display, 1);
            if ('src/nested/' === $displayWithoutAt) {
                $nestedDir = $s;
                break;
            }
        }
        $this->assertNotNull($nestedDir);
        $this->assertStringEndsWith('/', $nestedDir->insertText);

        // ── Quoted path suggestion ──
        $quotedSuggs = $provider->getSuggestions(
            CompletionContext::forCursorAtEnd('@"dir'),
        );
        $this->assertGreaterThan(0, \count($quotedSuggs));

        $quoted = null;
        foreach ($quotedSuggs as $s) {
            if (str_contains($s->insertText, 'dir with spaces')) {
                $quoted = $s;
                break;
            }
        }
        $this->assertNotNull($quoted);
        $this->assertStringStartsWith('@"', $quoted->insertText);

        // Simulate acceptance of quoted suggestion.
        $quotedText = '@"dir';
        $quotedApplied = substr_replace(
            $quotedText,
            $quoted->insertText,
            $quoted->replacementStart,
            $quoted->replacementLength,
        );
        $this->assertStringStartsWith('@', $quotedApplied);
        $this->assertStringContainsString('dir with spaces', $quotedApplied);
    }

    #[Test]
    public function indexesFilesWhenCwdIsVcsIgnoredByParentGitignore(): void
    {
        // Simulate an isolated project nested inside a git repository
        // where the parent .gitignore ignores the project directory
        // (e.g. var/tmp/test-* in agent-core's .gitignore).
        // The builder should fall back to Finder so the index is
        // not empty — the explicit exclude list handles noisy dirs.
        if (!$this->gitAvailable()) {
            $this->markTestSkipped('git is not available for VCS-ignored CWD test.');
        }

        // ── Create a temporary git repo with a .gitignore ──
        $gitRepo = $this->tmpDir.'/parent-repo';
        mkdir($gitRepo, 0755, true);
        file_put_contents($gitRepo.'/.gitignore', "/ignored-scratch/\n");
        $this->runGit($gitRepo, ['init', '-q']);

        // ── Create the CWD inside the ignored directory ──
        $cwd = $gitRepo.'/ignored-scratch/my-project';
        mkdir($cwd, 0755, true);
        touch($cwd.'/included.php');
        mkdir($cwd.'/vendor', 0755, true);
        touch($cwd.'/vendor/excluded.php');

        // ── Verify git sees the cwd as ignored ──
        $check = new Process([
            'git', '-C', $cwd, 'check-ignore', '.',
        ]);
        $check->run();
        if (0 !== $check->getExitCode()) {
            $this->markTestSkipped('CWD is not recognized as git-ignored; test setup may need adjustment.');
        }

        $indexPath = $cwd.'/index.jsonl';
        $builder = new FileMentionIndexBuilder($cwd, $indexPath, logger: $this->createLogger(), lockFactory: $this->createLockFactory());
        $count = $builder->build();

        $this->assertGreaterThan(0, $count, 'Index must contain entries even when CWD is VCS-ignored.');

        $paths = $this->indexPaths($indexPath);

        // included.php should appear (not filtered by VCS ignore).
        $this->assertContains('included.php', $paths);

        // vendor/ should NOT appear (explicit exclude).
        foreach ($paths as $path) {
            $this->assertStringNotContainsString('vendor/', $path);
        }
    }

    #[Test]
    public function scheduledRefreshRunsEveryMinuteOnTheDefaultSchedule(): void
    {
        $attributes = (new \ReflectionClass(FileMentionIndexBuilder::class))->getAttributes(AsPeriodicTask::class);

        $this->assertCount(1, $attributes);
        $arguments = $attributes[0]->getArguments();
        $this->assertSame(60, $arguments['frequency']);
        $this->assertSame('default', $arguments['schedule']);
        $this->assertSame('refreshScheduled', $arguments['method']);
    }

    #[Test]
    public function unchangedScheduledRefreshLeavesThePublicationAloneButManualRefreshReplacesIt(): void
    {
        $cwd = $this->tmpDir.'/project';
        mkdir($cwd);
        touch($cwd.'/a.php');
        $index = $this->tmpDir.'/cache/index.jsonl';
        $logger = new TestLogger();
        $builder = $this->createScheduledBuilder($cwd, $index, $this->createLockFactory(), new MockClock('+1 hour'), $logger);
        $builder->refreshScheduled();
        $published = $this->indexStat($index);

        // A throwaway sibling would change the directory timestamp even if removed.
        touch(\dirname($index), 1_700_000_000);

        // Editing file contents does not change a path-only completion index.
        file_put_contents($cwd.'/a.php', 'edited');
        $builder->refreshScheduled();
        $this->assertSame($published, $this->indexStat($index));
        $this->assertSame(1_700_000_000, $this->indexStat(\dirname($index))['mtime']);
        $this->assertSame(['file_mention_index.refresh_completed', 'file_mention_index.refresh_unchanged'], $this->eventTypes($logger));

        $this->assertTrue($builder->refresh());
        $this->assertNotSame($published['ino'], $this->indexStat($index)['ino']);
    }

    #[Test]
    public function scheduledRefreshPreservesMatchingPrefixAndDetectsShorterLongerAndEmptyIndexes(): void
    {
        $cwd = $this->tmpDir.'/project';
        mkdir($cwd);
        touch($cwd.'/a.php');
        $index = $this->tmpDir.'/index.jsonl';
        $builder = $this->createScheduledBuilder($cwd, $index, $this->createLockFactory(), new MockClock('+1 hour'), new TestLogger());
        $line = '{"path":"a.php","dir":false}'."\n";
        foreach ([$line.$line, substr($line, 0, -1), str_replace('a.php', 'b.php', $line), ''] as $stale) {
            file_put_contents($index, $stale);
            $builder->refreshScheduled();
            $this->assertSame($line, file_get_contents($index));
        }

        unlink($cwd.'/a.php');
        $builder->refreshScheduled();
        $this->assertSame('', file_get_contents($index));
        $empty = $this->indexStat($index);
        $builder->refreshScheduled();
        $this->assertSame($empty, $this->indexStat($index));
    }

    #[Test]
    public function scheduledRefreshAppendsTheRemainingLinesAfterAMatchingPrefix(): void
    {
        $cwd = $this->tmpDir.'/project';
        mkdir($cwd);
        mkdir($cwd.'/src');
        touch($cwd.'/src/a.php');
        $index = $this->tmpDir.'/index.jsonl';
        $prefix = '{"path":"src","dir":true}'."\n";
        file_put_contents($index, $prefix);
        $this->createScheduledBuilder($cwd, $index, $this->createLockFactory(), new MockClock('+1 hour'), new TestLogger())->refreshScheduled();

        $this->assertSame($prefix.'{"path":"src/a.php","dir":false}'."\n", file_get_contents($index));
    }

    #[Test]
    public function unencodablePathsDoNotCountTowardsWrittenEntries(): void
    {
        $cwd = $this->tmpDir.'/project';
        mkdir($cwd);
        touch($cwd.'/a.php');
        touch($cwd."/bad-\xff.php");
        $index = $this->tmpDir.'/index.jsonl';
        $builder = new FileMentionIndexBuilder($cwd, $index, $this->createLogger(), $this->createLockFactory());
        $this->assertSame(1, $builder->build());
        $this->assertSame(['a.php'], $this->indexPaths($index));
    }

    #[Test]
    public function readerSeesSameSecondReplacementWithoutAnotherScheduledWrite(): void
    {
        $cwd = $this->tmpDir.'/project';
        mkdir($cwd);
        touch($cwd.'/a.php');
        $index = $this->tmpDir.'/index.jsonl';
        $builder = $this->createScheduledBuilder($cwd, $index, $this->createLockFactory(), new MockClock('+1 hour'), new TestLogger());
        $builder->refreshScheduled();
        $mtime = $this->indexStat($index)['mtime'];
        $reader = new FileMentionIndexReader($index);
        $this->assertSame(['a.php'], $reader->getPathsLower());

        rename($cwd.'/a.php', $cwd.'/b.php');
        $this->assertTrue($builder->refresh());
        touch($index, $mtime);
        $builder->refreshScheduled();
        $this->assertSame(['b.php'], $reader->getPathsLower());
    }

    #[Test]
    public function scheduledRefreshReplacesEvenAnIdenticalSymlinkWithoutWritingThroughIt(): void
    {
        $cwd = $this->tmpDir.'/project';
        mkdir($cwd);
        touch($cwd.'/a.php');
        $index = $this->tmpDir.'/index.jsonl';
        $target = $this->tmpDir.'/target';
        $line = '{"path":"a.php","dir":false}'."\n";
        file_put_contents($target, $line);
        $before = $this->indexStat($target);
        symlink($target, $index);

        $clock = new MockClock(new \DateTimeImmutable('@'.$before['mtime']));
        $this->createScheduledBuilder($cwd, $index, $this->createLockFactory(), $clock, new TestLogger())->refreshScheduled();

        $this->assertFalse(is_link($index));
        $this->assertSame($line, file_get_contents($index));
        $this->assertSame($before, $this->indexStat($target));
    }

    #[Test]
    public function scheduledRefreshReusesAnotherSchedulersRecentPublicationUntilTheWindowExpires(): void
    {
        touch($this->tmpDir.'/a.php');
        $indexPath = $this->tmpDir.'/index.jsonl';
        $lockFactory = $this->createLockFactory();

        // Scheduler A publishes first.
        $loggerA = new TestLogger();
        $this->createScheduledBuilder($this->tmpDir, $indexPath, $lockFactory, new MockClock(), $loggerA)->refreshScheduled();
        $this->assertSame(['file_mention_index.refresh_completed'], $this->eventTypes($loggerA));
        $published = $this->indexStat($indexPath);

        // Scheduler B (another controller on the same checkout) ticks four
        // seconds later; the newly created file must not be published.
        touch($this->tmpDir.'/b.php');
        $clockB = new MockClock(new \DateTimeImmutable('@'.($published['mtime'] + 4)));
        $loggerB = new TestLogger();
        $schedulerB = $this->createScheduledBuilder($this->tmpDir, $indexPath, $lockFactory, $clockB, $loggerB);
        $schedulerB->refreshScheduled();

        $this->assertSame(['file_mention_index.refresh_coalesced'], $this->eventTypes($loggerB));
        $this->assertSame($published, $this->indexStat($indexPath), 'A coalesced refresh must not replace the index.');
        $this->assertNotContains('b.php', $this->indexPaths($indexPath));
        $this->assertSame([], glob($indexPath.'.tmp.*'), 'A coalesced refresh must not write temporary output.');

        // Five seconds after publication the window has expired.
        $clockB->sleep(1);
        $schedulerB->refreshScheduled();

        $this->assertSame(['file_mention_index.refresh_coalesced', 'file_mention_index.refresh_completed'], $this->eventTypes($loggerB));
        $this->assertNotSame($published['ino'], $this->indexStat($indexPath)['ino']);
        $this->assertContains('b.php', $this->indexPaths($indexPath));
    }

    #[Test]
    public function scheduledRefreshSkipsBeforeScanningWhenIndexIsRecent(): void
    {
        $indexPath = $this->tmpDir.'/index.jsonl';
        file_put_contents($indexPath, '{"path":"sentinel.php","dir":false}'."\n");
        $now = time();
        touch($indexPath, $now);

        // A scan of the nonexistent cwd would fail; the skip must come first.
        $logger = new TestLogger();
        $this->createScheduledBuilder($this->tmpDir.'/nonexistent', $indexPath, $this->createLockFactory(), new MockClock(new \DateTimeImmutable('@'.($now + 4))), $logger)->refreshScheduled();

        $this->assertSame(['file_mention_index.refresh_coalesced'], $this->eventTypes($logger));
        $this->assertSame(['sentinel.php'], $this->indexPaths($indexPath));
    }

    #[Test]
    public function scheduledRefreshObservesIndexReplacedByAnotherProcess(): void
    {
        touch($this->tmpDir.'/a.php');
        $indexPath = $this->tmpDir.'/index.jsonl';
        file_put_contents($indexPath, '{"path":"sentinel.php","dir":false}'."\n");
        $now = time();
        touch($indexPath, $now);

        $clock = new MockClock(new \DateTimeImmutable('@'.$now));
        $logger = new TestLogger();
        $scheduler = $this->createScheduledBuilder($this->tmpDir, $indexPath, $this->createLockFactory(), $clock, $logger);
        $scheduler->refreshScheduled();
        $this->assertSame(['file_mention_index.refresh_coalesced'], $this->eventTypes($logger));

        // Another process changes the index metadata; this long-lived
        // scheduler must read the new modification time. (Process and
        // FlockStore also stat other paths in between, so this does not
        // isolate the builder's explicit stat-cache clear.)
        $touch = new Process([\PHP_BINARY, '-r', 'exit(touch($argv[1], (int) $argv[2]) ? 0 : 1);', $indexPath, (string) ($now - 60)]);
        $touch->mustRun();

        $scheduler->refreshScheduled();

        $this->assertSame(['file_mention_index.refresh_coalesced', 'file_mention_index.refresh_completed'], $this->eventTypes($logger));
        $this->assertContains('a.php', $this->indexPaths($indexPath));
    }

    #[Test]
    public function manualBuildIgnoresRecentPublication(): void
    {
        touch($this->tmpDir.'/a.php');
        $indexPath = $this->tmpDir.'/index.jsonl';
        file_put_contents($indexPath, '{"path":"sentinel.php","dir":false}'."\n");
        $now = time();
        touch($indexPath, $now);

        $logger = new TestLogger();
        $builder = $this->createScheduledBuilder($this->tmpDir, $indexPath, $this->createLockFactory(), new MockClock(new \DateTimeImmutable('@'.$now)), $logger);

        $this->assertTrue($builder->refresh());
        $this->assertSame(['file_mention_index.refresh_completed'], $this->eventTypes($logger));
        $this->assertContains('a.php', $this->indexPaths($indexPath));
        $this->assertNotContains('sentinel.php', $this->indexPaths($indexPath));
    }

    #[Test]
    public function scheduledRefreshBuildsMissingIndex(): void
    {
        touch($this->tmpDir.'/a.php');
        $indexPath = $this->tmpDir.'/index.jsonl';

        $logger = new TestLogger();
        $this->createScheduledBuilder($this->tmpDir, $indexPath, $this->createLockFactory(), new MockClock(), $logger)->refreshScheduled();

        $this->assertSame(['file_mention_index.refresh_completed'], $this->eventTypes($logger));
        $this->assertContains('a.php', $this->indexPaths($indexPath));
    }

    #[Test]
    public function failedScheduledRefreshKeepsPreviousIndexAndDoesNotSuppressNextScheduler(): void
    {
        touch($this->tmpDir.'/a.php');
        $indexPath = $this->tmpDir.'/index.jsonl';
        file_put_contents($indexPath, '{"path":"old.php","dir":false}'."\n");
        $now = time();
        touch($indexPath, $now - 60);
        $lockFactory = $this->createLockFactory();

        $failedLogger = new TestLogger();
        try {
            $this->createScheduledBuilder($this->tmpDir.'/nonexistent', $indexPath, $lockFactory, new MockClock(new \DateTimeImmutable('@'.$now)), $failedLogger)->refreshScheduled();
            $this->fail('A failed scheduled refresh must propagate so the Scheduler records the failure.');
        } catch (FileMentionIndexLockHeldException $e) {
            $this->fail('Unexpected lock contention: '.$e->getMessage());
        } catch (\RuntimeException $e) {
            $failure = $e;
        }

        $this->assertSame(['file_mention_index.refresh_failed'], $this->eventTypes($failedLogger));
        $failedRecords = array_values(array_filter($failedLogger->records, static fn (array $record): bool => 'file_mention_index.refresh_failed' === ($record['context']['event_type'] ?? null)));
        $this->assertSame($failure->getMessage(), $failedRecords[0]['context']['message'], 'The logged error must carry the original message.');
        $this->assertSame(['old.php'], $this->indexPaths($indexPath));
        $this->assertSame([], glob($indexPath.'.tmp.*'));

        $nextLogger = new TestLogger();
        $this->createScheduledBuilder($this->tmpDir, $indexPath, $lockFactory, new MockClock(new \DateTimeImmutable('@'.($now + 1))), $nextLogger)->refreshScheduled();

        $this->assertSame(['file_mention_index.refresh_completed'], $this->eventTypes($nextLogger));
        $this->assertContains('a.php', $this->indexPaths($indexPath));
    }

    #[Test]
    public function scheduledRefreshDoesNotTreatFutureTimestampAsFresh(): void
    {
        touch($this->tmpDir.'/a.php');
        $indexPath = $this->tmpDir.'/index.jsonl';
        file_put_contents($indexPath, '{"path":"sentinel.php","dir":false}'."\n");
        $now = time();
        touch($indexPath, $now + 60);

        $logger = new TestLogger();
        $this->createScheduledBuilder($this->tmpDir, $indexPath, $this->createLockFactory(), new MockClock(new \DateTimeImmutable('@'.$now)), $logger)->refreshScheduled();

        $this->assertSame(['file_mention_index.refresh_completed'], $this->eventTypes($logger));
        $this->assertContains('a.php', $this->indexPaths($indexPath));
    }

    #[Test]
    public function recentPublicationOfAnotherCheckoutDoesNotSuppressScheduledRefresh(): void
    {
        $checkoutA = $this->tmpDir.'/checkout-a';
        $checkoutB = $this->tmpDir.'/checkout-b';
        mkdir($checkoutA);
        mkdir($checkoutB);
        touch($checkoutA.'/a.php');
        touch($checkoutB.'/b.php');
        $indexA = $checkoutA.'/index.jsonl';
        $indexB = $checkoutB.'/index.jsonl';
        $lockFactory = $this->createLockFactory();

        $this->createScheduledBuilder($checkoutA, $indexA, $lockFactory, new MockClock(), new TestLogger())->refreshScheduled();
        $clock = new MockClock(new \DateTimeImmutable('@'.$this->indexStat($indexA)['mtime']));

        $logger = new TestLogger();
        $this->createScheduledBuilder($checkoutB, $indexB, $lockFactory, $clock, $logger)->refreshScheduled();

        $this->assertSame(['file_mention_index.refresh_completed'], $this->eventTypes($logger));
        $this->assertContains('b.php', $this->indexPaths($indexB));
    }

    #[Test]
    public function scheduledRefreshTreatsHeldLockAsSkippedWithoutReplacingIndex(): void
    {
        touch($this->tmpDir.'/a.php');
        $indexPath = $this->tmpDir.'/index.jsonl';
        file_put_contents($indexPath, '{"path":"sentinel.php","dir":false}'."\n");
        touch($indexPath, time() - 60);
        $lockFactory = $this->createLockFactory();
        $lock = $lockFactory->createLock('file_mention_index.'.hash('xxh32', $indexPath), ttl: 300.0);
        $this->assertTrue($lock->acquire(false));

        $logger = new TestLogger();
        $this->createScheduledBuilder($this->tmpDir, $indexPath, $lockFactory, new MockClock(), $logger)->refreshScheduled();

        $this->assertSame(['file_mention_index.refresh_lock_held'], $this->eventTypes($logger));
        $this->assertSame(['sentinel.php'], $this->indexPaths($indexPath));
        $lock->release();
    }

    /**
     * @return list<string>
     */
    private function indexPaths(string $indexPath): array
    {
        $lines = file($indexPath, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        $this->assertNotFalse($lines);

        return array_map(static fn (string $l): string => json_decode($l, true)['path'], $lines);
    }

    private function gitAvailable(): bool
    {
        $which = new Process(['which', 'git']);
        $which->run();

        return 0 === $which->getExitCode() && '' !== trim($which->getOutput());
    }

    /**
     * @param list<string> $args
     */
    private function runGit(string $cwd, array $args): void
    {
        $process = new Process(array_merge(['git', '-C', $cwd], $args));
        $process->run();
        $this->assertSame(
            0,
            $process->getExitCode(),
            'git '.implode(' ', $args).' failed: '.$process->getErrorOutput().$process->getOutput(),
        );
    }

    /**
     * @param list<string> $args
     */
    private function runGitAllowFail(string $cwd, array $args): void
    {
        $process = new Process(array_merge(['git', '-C', $cwd], $args));
        $process->run();
    }

    private function createLockFactory(): LockFactory
    {
        // FlockStore in the test tmp dir so locks are isolated to this test.
        return new LockFactory(new FlockStore($this->tmpDir));
    }

    private function createLogger(): LoggerInterface
    {
        return $this->createStub(LoggerInterface::class);
    }

    private function createScheduledBuilder(string $cwd, string $indexPath, LockFactory $lockFactory, MockClock $clock, TestLogger $logger): FileMentionIndexBuilder
    {
        return new FileMentionIndexBuilder($cwd, $indexPath, logger: $logger, lockFactory: $lockFactory, clock: $clock, indexNonGit: true);
    }

    /**
     * @return list<string>
     */
    private function eventTypes(TestLogger $logger): array
    {
        return array_values(array_filter(
            array_map(static fn (array $record): mixed => $record['context']['event_type'] ?? null, $logger->records),
            static fn (mixed $eventType): bool => \is_string($eventType) && str_starts_with($eventType, 'file_mention_index.refresh_'),
        ));
    }

    /**
     * @return array{ino: int, mtime: int}
     */
    private function indexStat(string $indexPath): array
    {
        clearstatcache(true, $indexPath);
        $stat = stat($indexPath);
        $this->assertNotFalse($stat);

        return ['ino' => $stat['ino'], 'mtime' => $stat['mtime']];
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Distribution;

use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * Contract: release builds keep their PHP and runtime pins, and one distribution
 * build of a checkout runs at a time.
 */
final class DistributionBuildTest extends TestCase
{
    public function testZstdIsOptionalForSystemPhpButIncludedInNativeBuilds(): void
    {
        $root = ProjectDir::get();
        $composer = json_decode((string) file_get_contents($root.'/composer.json'), true, flags: \JSON_THROW_ON_ERROR);
        $pin = json_decode((string) file_get_contents($root.'/tools/static/pin.json'), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('ext-zstd', $composer['require']);
        $this->assertArrayHasKey('ext-zstd', $composer['suggest']);
        $this->assertContains('zstd', $pin['extensions']);
        foreach (['bin/console' => '$requiredExtensions', 'installer/bash-installer' => 'REQUIRED_EXTENSIONS'] as $file => $variable) {
            $this->assertSame(1, preg_match('/^ *'.preg_quote($variable, '/').' ?=.*$/m', (string) file_get_contents($root.'/'.$file), $match));
            $this->assertStringNotContainsString('zstd', $match[0]);
        }
    }

    public function testReleaseChecksPhpStartupBeforeComposerWithoutProvisioningZstd(): void
    {
        $root = ProjectDir::get();
        $workflow = Yaml::parseFile($root.'/.github/workflows/release.yml');
        $this->assertFileDoesNotExist($root.'/.github/actions/setup-zstd/action.yml');
        $this->assertStringNotContainsString('zstd', (string) file_get_contents($root.'/.github/workflows/release.yml'));
        foreach (['phar', 'static', 'publish'] as $job) {
            $setup = [];
            foreach ($workflow['jobs'][$job]['steps'] as $step) {
                $uses = $step['uses'] ?? '';
                if ('./.github/actions/static-prerequisites' === $uses) {
                    $setup[] = 'prerequisites';
                } elseif (str_starts_with($uses, 'shivammathur/setup-php@')) {
                    $this->assertSame('8.5.14', $step['with']['php-version'], $job);
                    $this->assertSame('composer:v2', $step['with']['tools']);
                    $this->assertSame(5, $step['timeout-minutes']);
                    $this->assertTrue($step['env']['fail-fast']);
                    $setup[] = 'php';
                } elseif ('Check clean PHP startup' === $step['name']) {
                    $this->assertStringContainsString("php -r '' 2>&1", $step['run']);
                    $this->assertStringContainsString('php --ini', $step['run']);
                    $this->assertReleasePhpGuard($step['run'], $job);
                    $setup[] = 'startup';
                } elseif (str_starts_with($step['run'] ?? '', 'composer install ')) {
                    $this->assertStringNotContainsString('--ignore-platform-req', $step['run']);
                    $setup[] = 'composer';
                }
            }
            $this->assertSame('static' === $job ? ['prerequisites', 'php', 'startup', 'composer'] : ['php', 'startup', 'composer'], $setup, $job);
        }
    }

    public function testNativeReleasePinsLinuxAmd64RunnerAndBoundsStaticBuild(): void
    {
        $workflow = Yaml::parseFile(ProjectDir::get().'/.github/workflows/release.yml');
        $static = $workflow['jobs']['static'];
        $runners = array_column($static['strategy']['matrix']['include'], 'runner', 'target');
        $this->assertSame('ubuntu-26.04', $runners['linux-amd64']);
        $this->assertSame('${{ matrix.runner }}', $static['runs-on']);
        $steps = array_column($static['steps'], null, 'name');
        $this->assertSame(45, $steps['Build static binary via Castor (exact PHAR handoff)']['timeout-minutes']);
    }

    public function testRuntimeRestoreRecoversOnlyAnExactDraftPrerelease(): void
    {
        $workflow = Yaml::parseFile(ProjectDir::get().'/.github/workflows/release.yml');
        $steps = array_column($workflow['jobs']['static']['steps'], null, 'name');
        $restore = $steps['Restore published runtime if present']['run'];
        $publish = $steps['Publish verified runtime prerelease'];
        $this->assertSame("steps.restore.outputs.hit == 'false'", $publish['if']);
        $this->assertStringNotContainsString('--clobber', $publish['run']);

        $fakeGh = <<<'BASH'
gh() {
  case "$1" in
    api) printf '%s' "$RELEASE_STATE"; return "$LOOKUP_STATUS" ;;
    release)
      printf '%s\n' "$*"
      if [[ "$2" == download ]]; then
        touch "var/tmp/static-runtime/$FINGERPRINT/php"
      fi
      ;;
    *) return 99 ;;
  esac
}
BASH;
        $work = TestDirectoryIsolation::createProjectTempDir('runtime-restore');
        $fingerprint = str_repeat('a', 64);
        $tag = 'static-runtime-'.$fingerprint;
        try {
            foreach ([
                'absent' => ['', 0, 0, 'hit=false', ''],
                'draft prerelease' => ["true\ttrue", 0, 0, 'hit=false', "release delete $tag --repo test/repo --yes"],
                'published prerelease' => ["false\ttrue", 0, 0, 'hit=true', "release download $tag --repo test/repo --dir var/tmp/static-runtime/$fingerprint --pattern php --pattern micro.sfx --pattern sha256.json --pattern provenance.json"],
                'draft non-prerelease' => ["true\tfalse", 0, 1, null, ''],
                'published non-prerelease' => ["false\tfalse", 0, 1, null, ''],
                'failed lookup with partial result' => ["true\ttrue", 2, 2, null, ''],
            ] as $case => [$state, $lookupStatus, $status, $hit, $command]) {
                $output = $work.'/'.str_replace(' ', '-', $case).'.out';
                $process = new Process(['bash', '-c', $fakeGh."\n".$restore], $work, [
                    'RELEASE_STATE' => $state,
                    'LOOKUP_STATUS' => (string) $lookupStatus,
                    'FINGERPRINT' => $fingerprint,
                    'GITHUB_REPOSITORY' => 'test/repo',
                    'GITHUB_OUTPUT' => $output,
                ]);
                $this->assertSame($status, $process->run(), $case.': '.$process->getErrorOutput());
                $this->assertSame($command, trim($process->getOutput()), $case);
                $this->assertSame($hit, is_file($output) ? trim((string) file_get_contents($output)) : null, $case);
            }
        } finally {
            TestDirectoryIsolation::removeDirectory($work);
        }
    }

    public function testBuildLockRefusesASecondBuildUntilTheFirstEnds(): void
    {
        $root = ProjectDir::get();
        require_once $root.'/.castor/helpers.php';
        require_once $root.'/.castor/distribution.php';
        // The tasks lock the checkout's own var/tmp, so the holder takes that lock.
        $directory = distribution_root().'/var/tmp';
        $refusal = \sprintf('Another distribution build holds the lock "distribution-build" in %s. Run again when it ends.', $directory);
        $release = new InputStream();
        $holder = new Process(
            [\PHP_BINARY, '-r', 'require getenv("CASTOR_DISTRIBUTION"); $lock = distribution_build_lock(getenv("LOCK_DIRECTORY")); echo "held\n"; fgets(STDIN); $lock->release();'],
            $root,
            ['CASTOR_DISTRIBUTION' => $root.'/.castor/distribution.php', 'LOCK_DIRECTORY' => $directory],
        );
        $holder->setInput($release);
        try {
            $holder->start();
            // Without a held lock the calls below would run real builds.
            $this->assertTrue($holder->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'held')), $holder->getErrorOutput());

            foreach (['distribution:build' => distribution_build(...), 'distribution:build-static' => distribution_build_static(...)] as $task => $build) {
                try {
                    $build();
                    $this->fail($task.' must not run while another build holds the lock.');
                } catch (\RuntimeException $refused) {
                    $this->assertSame($refusal, $refused->getMessage(), $task);
                }
            }

            $release->close();
            $this->assertSame(0, $holder->wait(), $holder->getErrorOutput());
            distribution_build_lock($directory)->release();
        } finally {
            $release->close();
            if ($holder->isRunning()) {
                $holder->stop();
            }
        }
    }

    public function testPharChecksumsKeepANativeArtifactAlreadyInTheDistDirectory(): void
    {
        $root = ProjectDir::get();
        require_once $root.'/.castor/helpers.php';
        require_once $root.'/.castor/distribution.php';
        $dist = TestDirectoryIsolation::createProjectTempDir('distribution-checksums');
        try {
            $native = distribution_artifact_name(distribution_host_target());
            foreach (['hatfield.phar', $native] as $name) {
                $this->assertSame(\strlen($name), file_put_contents($dist.'/'.$name, $name));
            }

            distribution_write_sha256sums($dist);

            $listed = array_map(static fn (string $line): string => substr($line, 66), file($dist.'/SHA256SUMS', \FILE_IGNORE_NEW_LINES) ?: []);
            sort($listed);
            $this->assertSame([$native, 'hatfield.phar'], $listed);
            ob_start();
            try {
                distribution_verify_sha256sums($dist);
            } finally {
                $verified = ob_get_clean();
            }
            $this->assertSame("SHA256SUMS verified for {$dist}\n", $verified);
        } finally {
            TestDirectoryIsolation::removeDirectory($dist);
        }
    }

    private function assertReleasePhpGuard(string $script, string $job): void
    {
        $work = TestDirectoryIsolation::createProjectTempDir('release-php');
        try {
            $directory = $work.'/tools/static';
            TestDirectoryIsolation::ensureDirectory($directory);
            $pin = $directory.'/pin.json';
            $this->assertSame(realpath($work).'/tools/static', realpath($directory));
            $this->assertFalse(is_link($pin));
            $this->assertFileDoesNotExist($pin);

            $command = ['bash', '-c', 'php() { "$TEST_PHP" "$@"; }'."\n".$script];
            foreach ([\PHP_VERSION, '0.0.0'] as $version) {
                $json = json_encode(['php_version' => $version], \JSON_THROW_ON_ERROR);
                $this->assertSame(\strlen($json), file_put_contents($pin, $json));
                $process = new Process($command, $work, ['TEST_PHP' => \PHP_BINARY]);
                $matches = \PHP_VERSION === $version;
                $this->assertSame($matches ? 0 : 1, $process->run(), $job.': '.$process->getErrorOutput());
                if (!$matches) {
                    $this->assertStringContainsString("Release PHP version mismatch: expected '0.0.0', got ".\PHP_VERSION, $process->getErrorOutput(), $job);
                }
            }
        } finally {
            TestDirectoryIsolation::removeDirectory($work);
        }
    }
}

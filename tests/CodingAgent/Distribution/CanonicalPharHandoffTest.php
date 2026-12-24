<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Distribution;

use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Behavioral contract: distribution_resolve_canonical_phar_for_static prefers an
 * existing non-empty dist/hatfield.phar handoff (smoke + identity) and does not
 * rebuild/overwrite it. Pin structure is checked against committed tools/static/pin.json.
 */
final class CanonicalPharHandoffTest extends TestCase
{
    public function testDarwinExecutableUsesFirstTextVnodeNotProcessTitle(): void
    {
        require_once ProjectDir::get().'/.castor/helpers.php';
        require_once ProjectDir::get().'/.castor/distribution.php';
        $output = "p123\0camp-process\0\nftxt\0n/installed/hatfield renamed\0\nftxt\0n/usr/lib/dyld\0\n";
        $this->assertSame('/installed/hatfield renamed', distribution_lsof_executable($output));
        $this->expectException(\RuntimeException::class);
        distribution_lsof_executable("p123\0camp-process\0\n");
    }

    public function testResolverPrefersExistingDistPharHandoffWithoutRebuild(): void
    {
        $root = ProjectDir::get();
        $distPhp = $root.'/.castor/distribution.php';
        $helpersPhp = $root.'/.castor/helpers.php';
        $this->assertFileExists($distPhp);
        $this->assertFileExists($helpersPhp);

        require_once $helpersPhp;
        require_once $distPhp;
        $this->assertTrue(
            \function_exists('distribution_resolve_canonical_phar_for_static'),
            'distribution_resolve_canonical_phar_for_static must load from .castor/distribution.php',
        );

        $work = TestDirectoryIsolation::createProjectTempDir('canonical-phar-handoff');
        $dist = $work.'/dist';
        mkdir($dist, 0755, true);
        $pharPath = $dist.'/hatfield.phar';

        // Fake >1KB "PHAR" that answers --version / list like the real product.
        $version = '9.9.9-test';
        $commit = 'deadbeefcafebabe';
        $payload = <<<PHP
#!/usr/bin/env php
<?php
declare(strict_types=1);
\$args = array_slice(\$argv, 1);
if (\$args === ['--version'] || (\$args[0] ?? '') === '--version') {
    echo "Hatfield {$version} (commit {$commit})\\n";
    exit(0);
}
if ((\$args[0] ?? '') === 'list') {
    echo "agent\\nabout\\nlist\\n";
    exit(0);
}
fwrite(STDERR, "unexpected argv: " . implode(' ', \$args) . "\\n");
exit(2);
PHP;
        // Pad past the 1KB smoke size gate without changing behavior.
        $payload .= "\n".str_repeat("// pad-to-exceed-1kb-smoke-gate\n", 40);
        $this->assertGreaterThan(1024, \strlen($payload));
        file_put_contents($pharPath, $payload);
        chmod($pharPath, 0755);
        $hashBefore = hash_file('sha256', $pharPath);
        $this->assertNotFalse($hashBefore);

        try {
            $resolved = distribution_resolve_canonical_phar_for_static($dist, $version, $commit);
            $this->assertSame('handoff', $resolved['source']);
            $this->assertSame($pharPath, $resolved['path']);
            $this->assertFileExists($pharPath);
            $hashAfter = hash_file('sha256', $pharPath);
            $this->assertSame($hashBefore, $hashAfter, 'handoff PHAR must not be rebuilt/overwritten');

            // Mismatch fail-closed: wrong expected version must not rewrite handoff.
            try {
                distribution_resolve_canonical_phar_for_static($dist, '0.0.0-mismatch', $commit);
                $this->fail('Expected RuntimeException on version mismatch');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('missing expected version', $e->getMessage());
            }
            $this->assertSame($hashBefore, hash_file('sha256', $pharPath));
        } finally {
            TestDirectoryIsolation::removeDirectory($work);
        }
    }

    public function testPinRequiresExactPhpPatchPhpmicroAndSourceSha(): void
    {
        $root = ProjectDir::get();
        $pinPath = $root.'/tools/static/pin.json';
        $this->assertFileExists($pinPath);
        $pin = json_decode((string) file_get_contents($pinPath), true);
        $this->assertIsArray($pin);

        $this->assertIsInt($pin['runtime_revision'] ?? null);
        $this->assertGreaterThan(0, $pin['runtime_revision']);

        // Exact committed pins (release reproducibility contract).
        $this->assertSame('8.5.14', $pin['php_version'] ?? null);
        $this->assertSame(
            '1aa2b57cb65747377cb76c54c21780b6fb5b1906af431f8e2812e5ab3435e17e',
            $pin['php_source_sha256'] ?? null,
        );
        $this->assertSame('https://github.com/static-php/phpmicro.git', $pin['phpmicro_repository'] ?? null);
        $this->assertSame('fb6d497b6f4cf138ee3851a30c905d64b7b19aed', $pin['phpmicro_commit'] ?? null);
        $this->assertSame('tools/static/phpmicro-linux-self-path.patch', $pin['phpmicro_patch'] ?? null);
        $this->assertSame(
            '4b9b19379f76fe37a7e91ed202655b5d8b4464604e800de3bc9ea56006e70cc8',
            $pin['phpmicro_patch_sha256'] ?? null,
        );
        $patchPath = $root.'/'.(string) $pin['phpmicro_patch'];
        $this->assertFileExists($patchPath);
        $this->assertSame(
            $pin['phpmicro_patch_sha256'],
            hash_file('sha256', $patchPath),
            'tracked phpmicro patch bytes must match pin SHA-256',
        );
        $patchBody = (string) file_get_contents($patchPath);
        $this->assertStringContainsString('realpath("/proc/self/exe"', $patchBody);
        $this->assertStringContainsString('getauxval(AT_EXECFN)', $patchBody);

        // Invariant/format checks beyond exact literals.
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', (string) $pin['php_version']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $pin['php_source_sha256']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{40}$/', (string) $pin['phpmicro_commit']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $pin['phpmicro_patch_sha256']);
        $this->assertIsArray($pin['extensions'] ?? null);
        $this->assertNotEmpty($pin['extensions']);
        $this->assertContains('phar', $pin['extensions']);
        $this->assertContains('pcntl', $pin['extensions']);
        // The read tool requires finfo even when startup and command listing succeed.
        $this->assertContains('fileinfo', $pin['extensions']);
        $this->assertContains('gd', $pin['extensions']);
        $this->assertContains('exif', $pin['extensions']);
        $this->assertTrue((bool) ($pin['micro_fake_cli'] ?? false));
        $this->assertSame(['cli', 'micro'], $pin['sapi'] ?? null);
        $this->assertNotEmpty($pin['static_php_cli_commit'] ?? null);
        $this->assertNotEmpty($pin['static_php_cli_repository'] ?? null);
    }

    public function testRuntimeRecipeDownloadsPinnedPhpArchiveDirectlyWithoutBuildRedownload(): void
    {
        $root = ProjectDir::get();
        require_once $root.'/.castor/helpers.php';
        require_once $root.'/.castor/distribution.php';

        $pin = distribution_static_pin();
        $recipe = distribution_runtime_recipe($pin, '/tmp/staged-phpmicro');

        $this->assertContains('--with-php='.$pin['php_version'], $recipe['download']);
        $this->assertContains(
            '--custom-url=php-src:https://www.php.net/distributions/php-'.$pin['php_version'].'.tar.xz',
            $recipe['download'],
        );
        $this->assertContains('--custom-local=php-micro:/tmp/staged-phpmicro', $recipe['download']);

        $this->assertContains('--dl-with-php='.$pin['php_version'], $recipe['build']);
        $this->assertContains('--dl-custom-local=php-micro:/tmp/staged-phpmicro', $recipe['build']);
        foreach ($recipe['build'] as $arg) {
            $this->assertFalse(
                str_starts_with($arg, '--dl-custom-url='),
                'Build must reuse the SHA-256-verified php-src archive instead of forcing a custom-url redownload.',
            );
        }
    }

    public function testDarwinIsAnOptionalAdditionToTheFivePublishedPayloads(): void
    {
        $root = ProjectDir::get();
        require_once $root.'/.castor/helpers.php';
        require_once $root.'/.castor/distribution.php';

        $payloads = array_values(array_filter(
            HATFIELD_DIST_ARTIFACTS,
            static fn (string $name): bool => 'SHA256SUMS' !== $name,
        ));
        $this->assertCount(7, $payloads);
        $this->assertContains('hatfield.phar', $payloads);
        $targets = ['linux-amd64', 'linux-arm64', 'darwin-arm64'];
        $this->assertSame($targets, array_keys(distribution_targets()));
        foreach ($targets as $target) {
            $this->assertContains('hatfield.'.$target, $payloads);
            $this->assertContains('runtime-'.$target.'.json', $payloads);
            $this->assertNotContains('hatfield.'.$target.'.php', $payloads);
        }

        $workflow = (string) file_get_contents($root.'/.github/workflows/release.yml');
        $definition = Yaml::parse($workflow);
        $jobs = $definition['jobs'];
        $this->assertSame(['linux-amd64', 'linux-arm64'], array_column($jobs['static']['strategy']['matrix']['include'], 'target'));
        $this->assertSame(['phar', 'static'], $jobs['publish']['needs']);
        $publish = array_column($jobs['publish']['steps'], null, 'name');
        $files = $publish['Create GitHub Release with complete asset set']['with']['files'];
        $this->assertStringNotContainsString('darwin', $files);
        $this->assertCount(6, explode("\n", trim($files)));
        $this->assertStringContainsString('-eq 5', $publish['Generate one SHA256SUMS for every asset via Castor']['run']);

        $darwin = $jobs['darwin'];
        $this->assertSame("github.event_name == 'workflow_dispatch' && startsWith(github.ref, 'refs/tags/v')", $darwin['if']);
        $this->assertSame(['darwin-arm64'], $darwin['strategy']['matrix']['target']);
        $this->assertSame('macos-15', $darwin['runs-on']);
        $steps = array_column($darwin['steps'], null, 'name');
        $this->assertStringContainsString('gh release download', $steps['Download published release']['run']);
        $this->assertStringContainsString('castor distribution:verify', $steps['Build static binary via Castor (exact PHAR handoff)']['run']);
        $upload = $steps['Add macOS assets to the release'];
        $this->assertSame("matrix.target == 'darwin-arm64'", $upload['if']);
        $this->assertStringContainsString('hatfield.darwin-arm64', $upload['run']);
        $this->assertStringContainsString('runtime-darwin-arm64.json', $upload['run']);
        $this->assertStringContainsString('SHA256SUMS', $upload['run']);
        $this->assertStringNotContainsString('darwin-amd64', $workflow);
        $this->assertStringNotContainsString('hatfield.${{ matrix.target }}.php', $workflow);
        $this->assertStringNotContainsString('var/tmp/dist/hatfield.linux-amd64.php', $workflow);
        $this->assertStringNotContainsString('-eq 9', $workflow);
    }

    public function testIntelMacNativeTargetIsRejected(): void
    {
        require_once ProjectDir::get().'/.castor/helpers.php';
        require_once ProjectDir::get().'/.castor/distribution.php';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unknown static target: darwin-amd64.');
        distribution_assert_host_can_build('darwin-amd64');
    }
}

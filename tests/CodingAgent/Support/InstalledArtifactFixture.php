<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Ineersa\CodingAgent\Build\InstalledArtifactCache;
use PHPUnit\Framework\Assert;
use Symfony\Component\Filesystem\Path;

/** All destructive distribution fixtures stay inside one helper-owned tree. */
final class InstalledArtifactFixture
{
    public readonly string $root;

    public function __construct()
    {
        $this->root = TestDirectoryIsolation::createProjectTempDir('installed-safety');
        Assert::assertSame($this->root, realpath($this->root));
    }

    public function path(string $relative): string
    {
        $path = Path::canonicalize($this->root.'/'.$relative);
        Assert::assertTrue(Path::isBasePath($this->root, $path));
        $existing = $path;
        while (!file_exists($existing) && !is_link($existing)) {
            $existing = \dirname($existing);
        }
        $resolved = realpath($existing);
        Assert::assertNotFalse($resolved);
        Assert::assertTrue(Path::isBasePath($this->root, $resolved), 'Fixture path cannot resolve into real configuration');

        return $path;
    }

    public function directory(string $relative): string
    {
        $path = $this->path($relative);
        Assert::assertFalse(is_link($path));
        if (!is_dir($path)) {
            mkdir($path, 0755, true);
        }
        Assert::assertSame($path, realpath($path));

        return $path;
    }

    public function write(string $relative, string $contents, bool $executable = false): string
    {
        $this->directory(\dirname($relative));
        $path = $this->path($relative);
        Assert::assertFalse(is_link($path));
        Assert::assertSame(\dirname($path), realpath(\dirname($path)));
        file_put_contents($path, $contents);
        if ($executable) {
            chmod($path, 0755);
        }

        return $path;
    }

    public function executable(string $relative, string $label): string
    {
        return $this->write($relative, "#!/bin/sh\nprintf '%s\\n' ".escapeshellarg('Hatfield '.$label)."\n", true);
    }

    public function symlink(string $targetRelative, string $linkRelative): void
    {
        $target = $this->path($targetRelative);
        $this->directory(\dirname($linkRelative));
        $link = $this->path($linkRelative);
        Assert::assertFalse(file_exists($link) || is_link($link));
        symlink($target, $link);
    }

    /** @return list<array{action: string, path: string, identity: string, reason: string}> */
    public function collect(InstalledArtifactCache $service, string $cache = 'cache', ?string $install = null, bool $dryRun = false): array
    {
        $root = $this->path($cache);
        $metadata = null === $install ? null : new \SplFileInfo($this->path($install));

        return $service->cleanup($root, $metadata, $dryRun);
    }

    public function close(): void
    {
        Assert::assertSame($this->root, realpath($this->root));
        TestDirectoryIsolation::removeDirectory($this->root);
    }
}

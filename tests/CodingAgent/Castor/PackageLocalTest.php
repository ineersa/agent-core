<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Castor;

use Ineersa\CodingAgent\Tests\Support\InstalledArtifactFixture;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use PHPUnit\Framework\TestCase;

final class PackageLocalTest extends TestCase
{
    public function testLocalHelperInvokesCandidatePublisherAndKeepsOldBytes(): void
    {
        require_once ProjectDir::get().'/.castor/distribution.php';
        $f = new InstalledArtifactFixture();
        try {
            $payload = "#!/usr/bin/env php\n<?php\nrequire ".var_export(ProjectDir::get().'/vendor/autoload.php', true).";\n"
                .'$app = new Symfony\\Component\\Console\\Application();'
                .'$app->addCommand(new Ineersa\\CodingAgent\\CLI\\InstallPublishCommand(new Ineersa\\CodingAgent\\Build\\InstalledArtifactCache()));'
                .'exit($app->run());'."\n";
            $artifact = $f->write('candidate', $payload, true);
            $destination = $f->path('bin/hatfield');
            ob_start();
            try {
                distribution_install_local_binary($artifact, $destination);
                $first = realpath($destination);
                $f->write('candidate', $payload."// changed build\n", true);
                distribution_install_local_binary($artifact, $destination);
            } finally {
                ob_end_clean();
            }
            clearstatcache(true);
            $this->assertTrue(is_link($destination));
            $this->assertSame($payload, file_get_contents($first));
            $this->assertSame($payload."// changed build\n", file_get_contents($destination));
            $record = json_decode((string) file_get_contents($f->path('bin/.hatfield-versions/publication.json')), true);
            $this->assertSame(basename($first), $record['from']);
        } finally {
            $f->close();
        }
    }

    public function testCleanupFailureReportsOriginalErrorWithoutFailingInstall(): void
    {
        require_once ProjectDir::get().'/.castor/distribution.php';
        $f = new InstalledArtifactFixture();
        try {
            $artifact = $f->write('hatfield', "#!/bin/sh\nprintf '%s\\n' \"\$@\"\necho 'original cleanup failure' >&2\nexit 7\n", true);
            ob_start();
            try {
                distribution_cleanup_installed($artifact);
                $output = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            $this->assertStringContainsString('cache:installed:cleanup', $output);
            $this->assertStringContainsString('--install-dir='.$f->root, $output);
            $this->assertStringContainsString('original cleanup failure', $output);
            $this->assertStringContainsString('installed successfully', $output);
        } finally {
            $f->close();
        }
    }
}

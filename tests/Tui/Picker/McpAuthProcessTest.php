<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Picker;

use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Tui\Picker\McpAuthProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class McpAuthProcessTest extends TestCase
{
    public function testMissingResultReportsSanitizedStderrWithNormalChildVerbosity(): void
    {
        if (\function_exists('posix_geteuid') && 0 === posix_geteuid()) {
            $this->markTestSkipped('The cancellable child is not started as root.');
        }
        $root = TestDirectoryIsolation::createProjectTempDir('mcp-auth-process');
        $locator = $this->createStub(AppExecutableLocator::class);
        $locator->method('command')->willReturn([\PHP_BINARY, '-r', <<<'PHP'
            if (false !== getenv('HATFIELD_SESSION_ID')) { exit(9); }
            $url = 'https://example.test/start?state=fixture-state';
            echo json_encode(['type' => 'authorization_url', 'url' => $url]), PHP_EOL;
            fwrite(STDERR, 'Bootstrap failed (verbosity '.getenv('SHELL_VERBOSITY').') '.$url.' fixture-state configured-secret');
            exit(1);
            PHP, '--']);
        $process = new McpAuthProcess(new RuntimeProcessConfig($locator, $root));
        $prior = getenv('SHELL_VERBOSITY');
        try {
            putenv('SHELL_VERBOSITY=-1');
            $process->start('fixture', secret: 'configured-secret');
            $child = new \ReflectionProperty(McpAuthProcess::class, 'child')->getValue($process);
            $this->assertInstanceOf(Process::class, $child);
            $child->setTimeout(3);
            $this->assertSame(1, $child->wait());
            $this->assertSame(['success' => false, 'message' => 'Bootstrap failed (verbosity 0) <redacted> <redacted> <redacted>', 'missingResult' => true], $process->poll());
            $this->assertNull($process->url);
        } finally {
            putenv(false === $prior ? 'SHELL_VERBOSITY' : 'SHELL_VERBOSITY='.$prior);
            $process->cancel();
            TestDirectoryIsolation::removeDirectory($root);
        }
    }
}

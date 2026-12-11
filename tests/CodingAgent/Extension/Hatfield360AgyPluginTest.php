<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class Hatfield360AgyPluginTest extends TestCase
{
    public function testAgyPluginLifecycleHookAndMcpServerSuitePasses(): void
    {
        $plugin = ProjectDir::get().'/.agy-plugin/hatfield-360';
        $process = new Process(
            ['node', '--test', $plugin.'/test/lifecycle.test.mjs', $plugin.'/test/integration.test.mjs'],
            ProjectDir::get(),
            ['HATFIELD_SESSION_ID' => false],
            timeout: 30,
        );
        $this->assertSame(0, $process->run(), $process->getOutput()."\n".$process->getErrorOutput());
    }
}

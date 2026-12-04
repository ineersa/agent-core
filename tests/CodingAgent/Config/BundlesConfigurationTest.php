<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Config;

use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use PHPUnit\Framework\TestCase;

final class BundlesConfigurationTest extends TestCase
{
    public function testConditionalBundlesDeclareTheSameEnvironmentSet(): void
    {
        $bundles = require ProjectDir::get().'/config/bundles.php';
        foreach ($bundles as $bundle => $environments) {
            if (isset($environments['all'])) {
                continue;
            }
            $names = array_keys($environments);
            sort($names);
            $this->assertSame(['dev', 'prod', 'test'], $names, $bundle.' must keep generated config references independent of the active environment');
        }
    }
}

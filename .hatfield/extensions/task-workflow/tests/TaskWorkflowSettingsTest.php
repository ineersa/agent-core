<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Tests;

use Ineersa\HatfieldExt\TaskWorkflow\Settings\TaskWorkflowSettings;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class TaskWorkflowSettingsTest extends TestCase
{
    #[TestWith(['acme/project', 'github.com', 'acme/project'])]
    #[TestWith(['github.example.com/acme/project', 'github.example.com', 'acme/project'])]
    public function testTheConfiguredRepositorySplitsIntoHostAndPath(string $repository, string $host, string $path): void
    {
        $settings = new TaskWorkflowSettings(repository: $repository);

        $this->assertSame($host, $settings->repositoryHost());
        $this->assertSame($path, $settings->repositoryPath());
    }
}

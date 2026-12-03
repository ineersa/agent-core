<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Tests;

use Ineersa\HatfieldExt\TaskWorkflow\Tests\Support\WorkspaceFixture;
use Ineersa\HatfieldExt\TaskWorkflow\Worktree\HookRunner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ProjectTaskHooksTest extends TestCase
{
    public function testRepeatedSetupUpdatesOnlyParentExclusionsAndCleanupIsNoOp(): void
    {
        $fixture = new WorkspaceFixture();
        $path = getenv('PATH');
        $server = $_SERVER;
        $env = $_ENV;
        try {
            $hooks = $fixture->root.'/.hatfield/task-hooks';
            (new Filesystem())->mirror(\dirname(__DIR__, 3).'/task-hooks', $hooks);
            mkdir($fixture->root.'/vendor');
            file_put_contents($fixture->root.'/vendor/autoload.php', '<?php require '.var_export(\dirname(__DIR__, 4).'/vendor/autoload.php', true).';');
            mkdir($fixture->root.'/.vera');
            file_put_contents($fixture->root.'/.vera/index', 'index');
            $worktree = $fixture->directory.'/task';
            mkdir($worktree);
            $this->assertSame($fixture->directory, realpath($fixture->directory));
            $bin = $fixture->directory.'/bin';
            mkdir($bin);
            // Exercise the real hook chain without running package managers or nested QA.
            foreach (['composer', 'npm', 'castor'] as $command) {
                file_put_contents($bin.'/'.$command, "#!/bin/sh\nprintf '%s %s\\n' '$command' \"\$*\" >> commands\n");
                chmod($bin.'/'.$command, 0o700);
            }
            $_ENV['PATH'] = $_SERVER['PATH'] = $bin.':'.$path;
            putenv('PATH='.$_ENV['PATH']);
            foreach ([$worktree, $fixture->root] as $target) {
                $plugin = $target.'/.claude-plugin/hatfield-360';
                foreach (['proper-lockfile', 'retry', '@anthropic-ai/claude-agent-sdk'] as $package) {
                    mkdir($plugin.'/node_modules/'.$package, 0o755, true);
                }
                foreach (['package.json', 'package-lock.json'] as $manifest) {
                    file_put_contents($plugin.'/'.$manifest, '{}');
                }
            }
            foreach (['var', '.hatfield/cache', '.hatfield/cache-test', '.hatfield/locks', '.hatfield/extensions/vendor', '.hatfield/tmp', '.hatfield/skills'] as $directory) {
                mkdir($worktree.'/'.$directory, 0o755, true);
            }
            mkdir($fixture->directory.'/.idea');
            $parentIml = $fixture->directory.'/.idea/parent.iml';
            file_put_contents($parentIml, <<<'XML'
<?xml version="1.0"?>
<module>
  <!-- Keep the parent project's own configuration. -->
  <component name="NewModuleRootManager">
    <content url="file://$PROJECT_DIR$">
      <sourceFolder url="file://$PROJECT_DIR$/src" isTestSource="false" />
      <excludeFolder url="file://$PROJECT_DIR$/unrelated" />
    </content>
  </component>
</module>
XML);
            $context = ['HATFIELD_TASK_REPOSITORY' => 'owner/repo', 'HATFIELD_TASK_NUMBER' => '1', 'HATFIELD_TASK_URL' => 'url', 'HATFIELD_TASK_BRANCH' => 'task/1', 'HATFIELD_TASK_BASE_BRANCH' => 'main', 'HATFIELD_TASK_WORKTREE' => $worktree, 'HATFIELD_TASK_SETUP_ATTEMPTED' => '1', 'HATFIELD_TASK_REASON' => 'start', 'HATFIELD_TASK_RESOURCE_ID' => 'stable', 'HATFIELD_TASK_DATA_DIR' => $fixture->directory.'/data'];
            $runner = new HookRunner($fixture);
            $result = $runner->run($fixture->root, '.hatfield/task-hooks/setup.sh', 3, $context);
            $this->assertSame(0, $result->exitCode, $result->stderr);
            $updated = file_get_contents($parentIml);
            $result = $runner->run($fixture->root, '.hatfield/task-hooks/setup.sh', 3, $context);
            $this->assertSame(0, $result->exitCode, $result->stderr);
            $this->assertSame($updated, file_get_contents($parentIml));
            $this->assertFileEquals($fixture->root.'/vendor/autoload.php', $worktree.'/vendor/autoload.php');
            $this->assertFileEquals($fixture->root.'/.vera/index', $worktree.'/.vera/index');
            $this->assertDirectoryDoesNotExist($worktree.'/.idea');

            $document = new \DOMDocument();
            $document->load($parentIml);
            $xpath = new \DOMXPath($document);
            $this->assertSame(1, $xpath->query('//comment()')->length);
            $this->assertSame(1, $xpath->query('//sourceFolder')->length);
            $urls = [];
            foreach ($document->getElementsByTagName('excludeFolder') as $exclusion) {
                $urls[] = $exclusion->getAttribute('url');
            }
            $expected = ['file://$PROJECT_DIR$/unrelated'];
            foreach (['vendor', 'var', '.vera', '.hatfield/cache', '.hatfield/cache-test', '.hatfield/locks', '.hatfield/extensions/vendor', '.hatfield/tmp'] as $directory) {
                $expected[] = 'file://$PROJECT_DIR$/task/'.$directory;
            }
            $this->assertEqualsCanonicalizing($expected, $urls);

            foreach (['review' => $worktree, 'done' => $fixture->root] as $reason => $target) {
                $context['HATFIELD_TASK_REASON'] = $reason;
                $result = $runner->run($fixture->root, '.hatfield/task-hooks/validate.sh', 3, $context);
                $this->assertSame(0, $result->exitCode, $result->stderr);
                $this->assertSame(['composer install --no-interaction --no-progress', 'composer install -d .hatfield/extensions --no-interaction --no-progress', 'castor check'], \array_slice(file($target.'/commands', \FILE_IGNORE_NEW_LINES), -3));
                $this->assertSame(['npm ci --omit=dev --omit=optional --ignore-scripts --no-audit --no-fund --fetch-retries=0'], file($target.'/.claude-plugin/hatfield-360/commands', \FILE_IGNORE_NEW_LINES));
            }
            $context['HATFIELD_TASK_REASON'] = 'cancel';
            $this->assertSame(0, $runner->run($fixture->root, '.hatfield/task-hooks/cleanup.sh', 3, $context)->exitCode);
            $this->assertDirectoryExists($worktree);
            $this->assertSame($updated, file_get_contents($parentIml));
        } finally {
            $_SERVER = $server;
            $_ENV = $env;
            putenv(false === $path ? 'PATH' : 'PATH='.$path);
            $fixture->close();
        }
    }
}

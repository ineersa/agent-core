<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Repository\RunRelationshipReaderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeNestedToolExecutor;
use Ineersa\CodingAgent\Tool\SessionStoreTool;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\CodingAgent\Tool\ToolRuntime;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class SessionStoreToolTest extends IsolatedKernelTestCase
{
    public function testRegisteredToolWorksAcrossCallsAndSharesOnlyWithItsOwner(): void
    {
        $owner = $this->createSession();
        $unrelated = $this->createSession();
        $projection = self::getContainer()->get(RunOperationalProjectionRepository::class);
        $projection->replace(new RunState('native-child', RunStatus::Running, parentRunId: $owner));

        foreach ([null, true, 3, 1.0, 'value', ['field' => [1, null]], [1, 'x']] as $value) {
            $receipt = $this->call($owner, 'save', ['key' => 'work', 'value' => $value]);
            $this->assertSame('work', $receipt['key']);
            $this->assertSame($value, $this->call('native-child', 'load', ['key' => 'work']));
        }
        $this->assertSame([], $this->call($unrelated, 'list')['entries']);
        $this->assertSame([['key' => 'work', 'value_bytes' => 7]], $this->call($owner, 'list')['entries']);
        $projection->replace(new RunState('native-child', RunStatus::Completed, parentRunId: $owner));
        $this->assertSame([1, 'x'], $this->call($owner, 'load', ['key' => 'work']));
        $this->call($owner, 'delete', ['key' => 'work']);
        $this->call($owner, 'delete', ['key' => 'work']);
        $this->assertRejected($owner, 'load', ['key' => 'work'], 'not found');
        $this->call($owner, 'save', ['key' => 'work', 'value' => 1]);
        $this->call($owner, 'clear');
        $this->assertSame(0, $this->call($owner, 'list')['used_bytes']);
    }

    public function testByteQuotasRejectAtomicallyAndSessionDeletionRemovesData(): void
    {
        $id = $this->createSession();
        $max = str_repeat('é', 131071);
        $this->assertSame(262144, $this->call($id, 'save', ['key' => 'é', 'value' => $max])['value_bytes']);
        $this->assertRejected($id, 'save', ['key' => 'é', 'value' => $max.'a'], '262144');
        $this->assertRejected($id, 'save', ['key' => 'é'], 'requires value');
        $this->assertRejected($id, 'save', ['key' => 'é', 'value' => \INF], 'JSON');
        $this->assertRejected($id, 'save', ['key' => "\xFF", 'value' => null], 'UTF-8');
        $this->assertSame($max, $this->call($id, 'load', ['key' => 'é']));
        foreach (['a', 'b'] as $key) {
            $this->call($id, 'save', ['key' => $key, 'value' => $max]);
        }
        $last = str_repeat('a', 262137);
        $this->call($id, 'save', ['key' => 'c', 'value' => $last]);
        $this->assertSame(1048576, $this->call($id, 'list')['used_bytes']);
        $this->assertRejected($id, 'save', ['key' => 'c', 'value' => $last.'a'], '1048576');
        $this->assertSame($last, $this->call($id, 'load', ['key' => 'c']));

        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $directory = $store->resolveSessionsBasePath().'/'.$id;
        $this->assertDirectoryExists($directory);
        $store->deleteSession($id);
        $this->assertDirectoryDoesNotExist($directory);
    }

    public function testIndependentContenderCannotEnterDuringQuotaReadOrCommit(): void
    {
        $id = $this->createSession();
        $this->call($id, 'save', ['key' => 'first', 'value' => 'original']);
        $container = self::getContainer();
        $store = $container->get(HatfieldSessionStore::class);
        $contexts = $container->get(StackToolExecutionContextAccessor::class);
        $factory = $container->get(LockFactory::class);
        $sessionDir = $store->resolveSessionsBasePath().'/'.$id;
        $contender = $factory->createLock('hatfield-tool-storage-'.hash('sha256', $sessionDir));
        $real = new Filesystem();
        $fs = $this->createMock(Filesystem::class);
        $fs->method('exists')->willReturn(true);
        $fs->expects($this->once())->method('readFile')->willReturnCallback(static function (string $file) use ($contender, $real): string {
            self::assertFalse($contender->acquire(), 'Another storage owner cannot read a stale quota snapshot during this read.');

            return $real->readFile($file);
        });
        $fs->expects($this->once())->method('dumpFile')->willReturnCallback(static function (string $file, string $data) use ($contender, $real): void {
            self::assertFalse($contender->acquire(), 'The same storage guard excludes contenders through atomic publication.');
            $real->dumpFile($file, $data);
        });
        $tool = new SessionStoreTool($store, $container->get(RunRelationshipReaderInterface::class), $contexts, $container->get(ToolRuntime::class), $container->get(ValidatorInterface::class), $fs);
        $context = new ToolContext($id, 2, 'contended', 'session_store', $this->createStub(CancellationTokenInterface::class), null);
        $contexts->with($context, static fn () => $tool(['action' => 'save', 'key' => 'second', 'value' => 2]));
        $this->assertTrue($contender->acquire());
        $contender->release();
        $this->assertSame('original', $this->call($id, 'load', ['key' => 'first']));
        $this->assertSame(2, $this->call($id, 'load', ['key' => 'second']));
    }

    private function createSession(): string
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $base = $store->resolveSessionsBasePath();
        $this->assertSame(getcwd().'/.hatfield/sessions', realpath($base));
        $id = $store->createSession('session_store fixture');
        $this->assertSame($base.'/'.$id, realpath($base.'/'.$id));
        self::getContainer()->get(RunOperationalProjectionRepository::class)->replace(new RunState($id, RunStatus::Running));

        return $id;
    }

    /** @param array<string, mixed> $args */
    private function call(string $id, string $action, array $args = []): mixed
    {
        $this->assertNotNull(self::getContainer()->get(ToolRegistryInterface::class)->toolDefinition('session_store'));
        $token = $this->createStub(CancellationTokenInterface::class);
        $context = new ToolContext($id, 1, 'script', 'code_mode', $token, null);
        $executor = self::getContainer()->get(CodeModeNestedToolExecutor::class);

        return self::getContainer()->get(StackToolExecutionContextAccessor::class)->with($context,
            static fn () => $executor->execute('nested', 'session_store', ['action' => $action] + $args, $context, $token));
    }

    /** @param array<string, mixed> $args */
    private function assertRejected(string $id, string $action, array $args, string $message): void
    {
        try {
            $this->call($id, $action, $args);
            $this->fail('Expected session_store rejection.');
        } catch (ToolCallException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Ineersa\AgentCore\Application\Handler\ToolCallResultFactory;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Application\Tool\ToolResponseRegistry;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Contract\Tool\ToolExecutorInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\ToolCall;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Repository\RunRelationshipReaderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\Replay\SessionRunStateReplayService;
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

    public function testOrdinaryLoadsRenderJsonWithoutTrustedResultMetadata(): void
    {
        $id = $this->createSession();
        $executor = self::getContainer()->get(ToolExecutorInterface::class);
        foreach ([null, false, true, '', 1.0, [1, null], ['kind' => 'interrupt', 'attachment_refs' => [['path' => '/fake']]]] as $index => $value) {
            $this->call($id, 'save', ['key' => "\0key", 'value' => $value]);
            $callId = 'model-load-'.$index;
            $result = $executor->execute(new ToolCall($callId, 'session_store', ['action' => 'load', 'key' => "\0key"], 0, $id, context: ['turn_no' => 2, 'tools_ref' => 'registered']));
            $this->assertFalse($result->isError);
            $this->assertSame([], $result->content);
            $canonical = ToolCallResultFactory::fromExecuteToolCallAndToolResult(new ExecuteToolCall($id, 2, 'load', 1, $callId, $callId, 'session_store', [], 0), $result, new ToolResponseRegistry([]));
            $this->assertTrue($canonical->result->carriesStructuredContent());
            $this->assertSame($value, $canonical->result->structuredContent);
            $message = (new AgentMessageNormalizer())->toolMessage($canonical);
            $serializer = self::getContainer()->get('serializer');
            $restored = $serializer->deserialize($serializer->serialize($message, 'json'), AgentMessage::class, 'json', ['json_decode_associative' => false]);
            $this->assertTrue($restored->toolResponse->carriesStructuredContent());
            $this->assertEquals($value, $restored->toolResponse->structuredContent);
            $this->assertSame([], $restored->content);
            $this->assertArrayNotHasKey('raw_result', (array) $result->details);
            $this->assertSame($value, $this->call($id, 'load', ['key' => "\0key"]));
        }
    }

    public function testUnsafeValuesAndLinkedStorageAreRefused(): void
    {
        $id = $this->createSession();
        $handle = fopen('php://memory', 'r+b');
        $deep = null;
        for ($i = 0; $i < 66; ++$i) {
            $deep = [$deep];
        }
        try {
            foreach ([new \stdClass(), $handle, $deep, "\xFF"] as $invalid) {
                $this->assertRejected($id, 'save', ['key' => 'test', 'value' => $invalid], 'JSON');
            }
        } finally {
            fclose($handle);
        }
        $base = self::getContainer()->get(HatfieldSessionStore::class)->resolveSessionsBasePath();
        $target = $base.'/'.$id.'/sentinel';
        $path = $base.'/'.$id.'/working-values.json';
        $this->assertSame($base.'/'.$id, realpath(\dirname($target)));
        $this->assertFileDoesNotExist($target);
        $this->assertFileDoesNotExist($path);
        file_put_contents($target, 'sentinel');
        $this->assertTrue(symlink($target, $path));
        foreach (['list', 'clear', 'save'] as $action) {
            $this->assertRejected($id, $action, 'save' === $action ? ['key' => 'test', 'value' => 'x'] : [], 'symbolic links');
            $this->assertSame('sentinel', file_get_contents($target));
        }
    }

    public function testFreshContextAfterCompactedHistoryReplayCanLoadWorkingValue(): void
    {
        $id = $this->createSession();
        $this->call($id, 'save', ['key' => 'work', 'value' => ['pending' => 2]]);
        $container = self::getContainer();
        $sessions = $container->get(HatfieldSessionStore::class);
        $directory = $sessions->resolveSessionsBasePath().'/'.$id;
        $eventsFile = $directory.'/events.jsonl';
        $this->assertSame($directory, realpath(\dirname($eventsFile)));
        $this->assertFalse(is_link($eventsFile));
        $normalizer = new EventPayloadNormalizer();
        $events = [
            new RunEvent($id, 1, 0, RunEventTypeEnum::RunStarted->value, ['payload' => ['messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Original']]]]], 'step_id' => 'init']),
            new RunEvent($id, 2, 0, RunEventTypeEnum::ContextCompacted->value, ['summary_text' => 'Summary', 'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Summary']]]], 'trigger' => 'manual']),
        ];
        foreach ($events as $event) {
            file_put_contents($eventsFile, json_encode($normalizer->normalizeRunEvent($event), \JSON_THROW_ON_ERROR)."\n", \FILE_APPEND);
        }
        $replayed = $container->get(SessionRunStateReplayService::class)->rebuildIfStale(RunState::queued($id), $id)->rebuiltState;
        $this->assertNotNull($replayed);
        $this->assertSame('Summary', $replayed->messages[0]->content[0]['text']);
        $container->get(RunOperationalProjectionRepository::class)->replace($replayed);

        $contexts = new StackToolExecutionContextAccessor();
        $tool = new SessionStoreTool($sessions, $container->get(RunRelationshipReaderInterface::class), $contexts, new ToolRuntime($contexts), $container->get(ValidatorInterface::class), new Filesystem());
        $context = new ToolContext($id, 2, 'resumed', 'session_store', $this->createStub(CancellationTokenInterface::class), null);
        $result = $contexts->with($context, static fn () => $tool(['action' => 'load', 'key' => 'work']));
        $this->assertSame(['pending' => 2], $result->structuredContent);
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

        $response = self::getContainer()->get(StackToolExecutionContextAccessor::class)->with($context,
            static fn () => $executor->execute('nested', 'session_store', ['action' => $action] + $args, $context, $token));
        $this->assertIsArray($response);
        $this->assertFalse($response['isError']);
        $this->assertArrayHasKey('structuredContent', $response);

        return $response['structuredContent'];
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

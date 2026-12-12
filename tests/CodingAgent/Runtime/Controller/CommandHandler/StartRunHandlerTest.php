<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\CommandHandler;

use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\CodingAgent\Runtime\Controller\CommandHandler\StartRunHandler;
use Ineersa\CodingAgent\Runtime\Controller\Event\ControllerCommandEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeCommand;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;

final class StartRunHandlerTest extends IsolatedKernelTestCase
{
    public function testDirectStartRejectsAnUnavailableModelBeforeAllocatingASession(): void
    {
        $container = self::getContainer();
        $runner = $this->createMock(AgentRunnerInterface::class);
        $runner->expects($this->never())->method('start');
        $container->set(AgentRunnerInterface::class, $runner);
        $store = $container->get(HatfieldSessionStore::class);
        $before = $store->listSessions();
        $command = new RuntimeCommand('start', 'start_run', payload: ['prompt' => 'hello', 'model' => 'llama_cpp_test/missing']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Model "llama_cpp_test/missing" is not available.');
        try {
            $container->get(StartRunHandler::class)(new ControllerCommandEvent($command, static fn () => $this->fail('Unexpected run start.')));
        } finally {
            $this->assertSame($before, $store->listSessions());
        }
    }
}

<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\CommandHandler;

use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\CodingAgent\Runtime\Controller\CommandHandler\StartRunHandler;
use Ineersa\CodingAgent\Runtime\Controller\Event\ControllerCommandEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeCommand;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class StartRunHandlerTest extends PerMethodIsolatedKernelTestCase
{
    /** @param class-string<\Throwable> $exception */
    #[TestWith(['model', 'llama_cpp_test/missing', \RuntimeException::class, 'Model "llama_cpp_test/missing" is not available.'])]
    #[TestWith(['reasoning', 'invalid', \InvalidArgumentException::class, 'Invalid reasoning level "invalid". Valid levels: '])]
    public function testDirectStartRejectsInvalidSelectionBeforeAllocatingASession(string $field, string $value, string $exception, string $message): void
    {
        $container = self::getContainer();
        $runner = $this->createMock(AgentRunnerInterface::class);
        $runner->expects($this->never())->method('start');
        $container->set(AgentRunnerInterface::class, $runner);
        $store = $container->get(HatfieldSessionStore::class);
        $before = $store->listSessions();
        $command = new RuntimeCommand('start', 'start_run', payload: ['prompt' => 'hello', $field => $value]);
        $this->expectException($exception);
        $this->expectExceptionMessage($message);
        try {
            $container->get(StartRunHandler::class)(new ControllerCommandEvent($command, fn () => $this->fail('Unexpected run start.')));
        } finally {
            $this->assertSame($before, $store->listSessions());
        }
    }
}

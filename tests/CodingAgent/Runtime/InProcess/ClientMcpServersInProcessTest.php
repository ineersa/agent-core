<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\InProcess;

use Ineersa\CodingAgent\Mcp\Message\McpInitializeSessionCommand;
use Ineersa\CodingAgent\Runtime\Controller\CommandHandler\StartRunHandler;
use Ineersa\CodingAgent\Runtime\Controller\Event\ControllerCommandEvent;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeCommand;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;

/**
 * The MCP servers a client gives a session reach the MCP of the controller's session as the controller starts or
 * attaches it: its start handler reads them from the command it was given, and the in-process client hands them to
 * the initialize command of that run. The MCP bus is in memory here, so the command is read as it was sent.
 */
final class ClientMcpServersInProcessTest extends PerMethodIsolatedKernelTestCase
{
    private const array ECHO = [
        'name' => 'echo',
        'command' => 'php',
        'args' => ['server.php'],
        'env' => ['TOKEN' => 'the-clients-token'],
    ];

    public function testAStartRunGivenServersInitializesTheSessionWithThem(): void
    {
        $runId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('Read notes.txt');
        $handler = new StartRunHandler(
            self::getContainer()->get(InProcessAgentSessionClient::class),
            self::getContainer()->get(HatfieldSessionStore::class),
        );

        $handler(new ControllerCommandEvent(
            new RuntimeCommand(id: 'cmd-start', type: 'start_run', runId: $runId, payload: [
                'prompt' => 'Read notes.txt',
                'cwd' => (string) getcwd(),
                'mcp_servers' => [self::ECHO],
            ]),
            static function (RuntimeEvent $event): void {},
        ));

        $command = $this->initializeCommandSent();
        $this->assertSame($runId, $command->runId);
        $this->assertSame('start_run', $command->reason);
        $this->assertSame([self::ECHO], $command->clientServers);
    }

    public function testAnAttachGivenServersInitializesTheSessionWithThem(): void
    {
        $runId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('Read notes.txt');

        self::getContainer()->get(InProcessAgentSessionClient::class)->attach($runId, null, [self::ECHO]);

        $command = $this->initializeCommandSent();
        $this->assertSame($runId, $command->runId);
        $this->assertSame('attach', $command->reason);
        $this->assertSame([self::ECHO], $command->clientServers);
    }

    private function initializeCommandSent(): McpInitializeSessionCommand
    {
        $sent = iterator_to_array(self::getContainer()->get('messenger.transport.mcp')->get());
        $this->assertNotEmpty($sent, 'No MCP session was initialized.');
        $command = end($sent)->getMessage();
        $this->assertInstanceOf(McpInitializeSessionCommand::class, $command);

        return $command;
    }
}

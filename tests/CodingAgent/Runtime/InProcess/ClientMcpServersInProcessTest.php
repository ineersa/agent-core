<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\InProcess;

use Ineersa\CodingAgent\Mcp\Message\McpInitializeSessionCommand;
use Ineersa\CodingAgent\Runtime\Controller\CommandHandler\ResumeHandler;
use Ineersa\CodingAgent\Runtime\Controller\Event\ControllerCommandEvent;
use Ineersa\CodingAgent\Runtime\Controller\SessionBootstrapDelivery;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeCommand;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;

/**
 * A resume that attaches a session carries the MCP servers a client gave it to the MCP of the run: the resume
 * handler reads them from the command it was given, and the in-process client hands them to the initialize command
 * of that run. The MCP bus is in memory here, so the command is read as it was sent.
 *
 * The start of a run is walked with them by the process scenario of `AcpCommandTest`, through a real controller.
 */
final class ClientMcpServersInProcessTest extends PerMethodIsolatedKernelTestCase
{
    private const array NOTES = [
        'name' => 'notes',
        'url' => 'https://example.test/mcp',
        'headers' => ['Authorization' => 'Bearer the-clients-header'],
    ];

    public function testAResumeGivenTheServersAClientGaveInitializesTheRunWithThem(): void
    {
        $runId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('Read notes.txt');

        (new ResumeHandler(
            self::getContainer()->get(InProcessAgentSessionClient::class),
            self::getContainer()->get(SessionBootstrapDelivery::class),
        ))(new ControllerCommandEvent(new RuntimeCommand(
            id: 'cmd-resume',
            type: 'resume',
            runId: $runId,
            payload: ['mcp_servers' => [self::NOTES]],
        ), static function (RuntimeEvent $event): void {}));

        $sent = iterator_to_array(self::getContainer()->get('messenger.transport.mcp')->get());
        $this->assertCount(1, $sent, 'The run was not initialized with its MCP once.');
        $command = $sent[0]->getMessage();
        $this->assertInstanceOf(McpInitializeSessionCommand::class, $command);
        $this->assertSame([$runId, 'attach', [self::NOTES]], [$command->runId, $command->reason, $command->clientServers]);
    }
}

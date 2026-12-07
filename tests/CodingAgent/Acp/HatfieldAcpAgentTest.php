<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Schema\AgentCapabilities;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationFormCapabilities;
use Ineersa\AcpSdk\Schema\Implementation;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\CodingAgent\Acp\HatfieldAcpAgent;
use Ineersa\CodingAgent\Tests\Acp\Support\RecordingAcpTransport;
use Ineersa\CodingAgent\Tests\Acp\Support\UncalledAcpAgent;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\AskHumanTool;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Psr\Log\NullLogger;

/**
 * What the agent decides when the client initializes: the capabilities it answers, and what a client
 * that cannot show a form implies for the tools of every run of the connection.
 *
 * One kernel per test: the tool filter it configures is the state of the container.
 */
final class HatfieldAcpAgentTest extends PerMethodIsolatedKernelTestCase
{
    public function testInitializeAnswersTheProtocolAndAdvertisesOnlyWhatTheAgentHas(): void
    {
        $this->agent()->bind($this->connection(), '9.9.9');

        $response = $this->agent()->initialize(new InitializeRequest(1));

        $this->assertSame(1, $response->protocolVersion);
        $this->assertEquals(new AgentCapabilities(loadSession: true), $response->agentCapabilities);
        $this->assertNull($response->authMethods);
        $this->assertEquals(new Implementation(name: 'hatfield', version: '9.9.9'), $response->agentInfo);
    }

    public function testAClientWithFormsKeepsAskHuman(): void
    {
        $this->agent()->initialize(new InitializeRequest(1, new ClientCapabilities(
            elicitation: new ElicitationCapabilities(form: new ElicitationFormCapabilities()),
        )));

        $this->assertNotNull($this->toolRegistry()->toolDefinition(AskHumanTool::NAME));
        $this->assertNotContains(AskHumanTool::NAME, $this->excludedTools());
    }

    public function testAClientWithoutFormsHidesAskHumanFromEveryRunOfTheConnection(): void
    {
        $this->agent()->initialize(new InitializeRequest(1, new ClientCapabilities()));

        // Hidden from the registry, and named in what the controller of each session and its child runs inherit.
        $this->assertNull($this->toolRegistry()->toolDefinition(AskHumanTool::NAME));
        $this->assertContains(AskHumanTool::NAME, $this->excludedTools());
        $this->assertSame(implode(',', $this->excludedTools()), $this->toolFilter()->processEnv()['HATFIELD_TOOLS_EXCLUDED']);
    }

    private function agent(): HatfieldAcpAgent
    {
        return self::getContainer()->get(HatfieldAcpAgent::class);
    }

    private function connection(): AgentConnection
    {
        return new AgentConnection(
            static fn () => new UncalledAcpAgent(),
            new RecordingAcpTransport(),
            new NullLogger(),
        );
    }

    private function toolRegistry(): ToolRegistryInterface
    {
        return self::getContainer()->get(ToolRegistryInterface::class);
    }

    private function toolFilter(): ToolFilterRuntimeConfig
    {
        return self::getContainer()->get(ToolFilterRuntimeConfig::class);
    }

    /** @return list<string> The tools the controller of a session does not offer, as its argv names them */
    private function excludedTools(): array
    {
        foreach ($this->toolFilter()->controllerArgs() as $argument) {
            if (str_starts_with($argument, '--tools-excluded=')) {
                return ToolFilterRuntimeConfig::parseToolNameList(substr($argument, \strlen('--tools-excluded=')));
            }
        }

        return $this->fail('The controller arguments name no excluded tools.');
    }
}

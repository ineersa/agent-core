<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Client;

use Ineersa\CodingAgent\Mcp\Auth\McpAuthenticatorFactory;
use Ineersa\CodingAgent\Mcp\Auth\McpOAuthDiagnostic;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpTransportTypeEnum;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Mcp\Client\Auth\AuthorizationHandlerInterface;
use Mcp\Client\Client as SdkClient;
use Mcp\Client\Transport\HttpTransport;
use Mcp\Client\Transport\StdioTransport;
use Mcp\Client\Transport\TransportInterface;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\Psr18Client;

/**
 * Creates MCP client adapters from typed server definitions.
 *
 * This factory isolates SDK class imports to the Mcp\Client namespace.
 * It constructs the appropriate transport (STDIO or HTTP) and builds
 * a ready-to-connect {@see McpSdkClientAdapter} wrapping the SDK.
 *
 * This factory is NOT called during normal app boot in Phase 0.
 * It is ready for Phase 1 when the broker starts connecting to servers.
 */
final class McpSdkClientFactory
{
    public const int INTERACTIVE_TIMEOUT_SECONDS = 300;
    /**
     * Client name reported during MCP initialization.
     * Phase 1+ can wire the real app/package version from runtime configuration.
     */
    private const CLIENT_NAME = 'hatfield';

    /**
     * Client version reported during MCP initialization.
     * Phase 1+ can wire the real app/package version from runtime configuration.
     */
    private const CLIENT_VERSION = '0.1.0';

    public function __construct(private readonly McpAuthenticatorFactory $authenticatorFactory)
    {
    }

    /**
     * Create a client adapter for the given server definition.
     *
     * The returned adapter is NOT connected — callers must invoke
     * {@see McpSdkClientAdapter::connect()} when ready.
     *
     * @param McpServerDefinitionDTO $server Resolved server definition with interpolated values
     */
    public function create(McpServerDefinitionDTO $server, ?AuthorizationHandlerInterface $handler = null): McpSdkClientAdapter
    {
        $diagnostic = new McpOAuthDiagnostic();
        $diagnostic->observeClientSecret($server->oauth?->clientId, $server->oauth?->clientSecret);
        $transport = $this->createTransport($server, $handler, $diagnostic);
        $client = $this->createSdkClient($server, null !== $handler);

        return new McpSdkClientAdapter($client, $transport, McpTransportTypeEnum::HTTP === $server->transportType && !McpAuthenticatorFactory::hasAuthorizationHeader($server) ? $diagnostic : null, $server->timeoutMs / 1000);
    }

    private function createTransport(McpServerDefinitionDTO $server, ?AuthorizationHandlerInterface $handler, McpOAuthDiagnostic $diagnostic): TransportInterface
    {
        if (null === $server->transportType) {
            throw new \RuntimeException(\sprintf('MCP server "%s": cannot create transport — no transport type resolved.', $server->name));
        }

        if (McpTransportTypeEnum::STDIO === $server->transportType) {
            return new StdioTransport(
                command: $server->command ?? throw new \RuntimeException('STDIO transport requires a command.'),
                args: $server->args,
                cwd: $server->cwd,
                // A server's own env replaces the environment; otherwise it
                // inherits ours without the session's internal variables.
                env: [] !== $server->env ? $server->env : RuntimeProcessConfig::userProcessEnvironment(),
            );
        }

        // Avoid Amp auto-discovery: the SDK can resume an Amp I/O suspension with an MCP timeout error.
        $timeout = min($server->startupTimeoutMs, $server->timeoutMs) / 1000;
        $oauthHttp = new Psr18Client(new CurlHttpClient(['timeout' => $timeout, 'max_duration' => $timeout]));

        return new HttpTransport(
            endpoint: $server->url ?? throw new \RuntimeException('HTTP transport requires a URL.'),
            headers: $server->headers,
            httpClient: new Psr18Client(new CurlHttpClient()),
            auth: $this->authenticatorFactory->create($server, $oauthHttp, $handler, $diagnostic),
        );
    }

    private function createSdkClient(McpServerDefinitionDTO $server, bool $interactive): SdkClient
    {
        // Use SDK builder's setClientInfo() which internally creates Implementation and ClientCapabilities objects.
        // Only interactive MCP calls get additional callback time; OAuth HTTP bounds are unchanged.
        $callbackAllowance = $interactive ? self::INTERACTIVE_TIMEOUT_SECONDS : 0;

        return SdkClient::builder()
            ->setClientInfo(self::CLIENT_NAME, self::CLIENT_VERSION)
            ->setInitTimeout($callbackAllowance + max(1, (int) ($server->startupTimeoutMs / 1000)))
            ->setRequestTimeout($callbackAllowance + max(1, (int) ($server->timeoutMs / 1000)))
            ->build();
    }
}

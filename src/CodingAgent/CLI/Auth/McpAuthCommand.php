<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\CLI\Auth;

use Ineersa\CodingAgent\Mcp\Auth\McpAuthenticatorFactory;
use Ineersa\CodingAgent\Mcp\Auth\McpOAuthDiagnostic;
use Ineersa\CodingAgent\Mcp\Auth\McpObservedAuthorizationHandler;
use Ineersa\CodingAgent\Mcp\Client\McpSdkClientFactory;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Config\McpTransportTypeEnum;
use Mcp\Client\Auth\AuthorizationServerMetadata;
use Mcp\Client\Auth\LoopbackAuthorizationHandler;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'mcp:auth', description: 'Authorize an HTTP MCP server using OAuth')]
final readonly class McpAuthCommand
{
    public function __construct(private McpConfigLoader $config, private McpSdkClientFactory $clients, private LoggerInterface $logger)
    {
    }

    public function __invoke(
        #[Argument(description: 'MCP server name')]
        string $server,
        OutputInterface $output,
        #[Option(description: 'Print the authorization URL without opening a browser')]
        bool $noBrowser = false,
        #[Option(description: 'Emit authorization URL and result as JSON Lines on stdout')]
        bool $machineOutput = false,
    ): int {
        $label = McpOAuthDiagnostic::terminalText($server);
        $definition = null;
        try {
            $definition = $this->config->load()->servers[$server] ?? null;
            if (null === $definition) {
                self::result($output, $machineOutput, false, 'Unknown or disabled MCP server: '.$label);

                return Command::FAILURE;
            }
            if (McpTransportTypeEnum::HTTP !== $definition->transportType || McpAuthenticatorFactory::hasAuthorizationHeader($definition)) {
                self::result($output, $machineOutput, false, 'Server must use HTTP without a configured Authorization header.');

                return Command::FAILURE;
            }

            $emitUrl = static function (string $url) use ($output): void {
                if (!AuthorizationServerMetadata::isTransportSecure($url)) {
                    throw new \RuntimeException('The authorization URL must use HTTPS or HTTP on a loopback address.');
                }
                self::event($output, ['type' => 'authorization_url', 'url' => $url]);
            };
            $handler = new McpObservedAuthorizationHandler(new LoopbackAuthorizationHandler(
                openBrowser: $noBrowser ? ($machineOutput ? $emitUrl : static fn (string $url) => $output->writeln($url, OutputInterface::OUTPUT_RAW)) : null,
                timeout: McpSdkClientFactory::INTERACTIVE_TIMEOUT_SECONDS,
            ), new McpOAuthDiagnostic(), $machineOutput && !$noBrowser ? $emitUrl : null);
            $client = $this->clients->create($definition, $handler);
            try {
                $client->connect();
                $client->listTools();
            } finally {
                $client->disconnect();
            }
        } catch (\Throwable $e) {
            $message = McpOAuthDiagnostic::sanitize($e->getMessage(), $definition);
            $this->logger->warning('MCP authorization failed', ['component' => 'mcp', 'event_type' => 'oauth.authorization_failed', 'error_class' => $e::class, 'error_message' => $message]);
            self::result($output, $machineOutput, false, McpOAuthDiagnostic::terminalText($message));

            return Command::FAILURE;
        }

        self::result($output, $machineOutput, true, ($handler->receivedCode() ? 'Authenticated MCP server: ' : 'No authentication challenge required a browser login for MCP server: ').$label);

        return Command::SUCCESS;
    }

    private static function result(OutputInterface $output, bool $machine, bool $success, string $message): void
    {
        if ($machine) {
            self::event($output, ['type' => 'result', 'success' => $success, 'message' => $message]);
        } else {
            $output->writeln($message, OutputInterface::OUTPUT_RAW);
        }
    }

    /** @param array<string, string|bool> $event */
    private static function event(OutputInterface $output, array $event): void
    {
        $output->writeln(json_encode($event, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
    }
}

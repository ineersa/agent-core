<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\CLI\Auth;

use Ineersa\CodingAgent\Mcp\Auth\McpAuthenticatorFactory;
use Ineersa\CodingAgent\Mcp\Auth\McpOAuthDiagnostic;
use Ineersa\CodingAgent\Mcp\Auth\McpObservedAuthorizationHandler;
use Ineersa\CodingAgent\Mcp\Client\McpSdkClientFactory;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Config\McpTransportTypeEnum;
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
    ): int {
        $label = McpOAuthDiagnostic::terminalText($server);
        $definition = null;
        try {
            $definition = $this->config->load()->servers[$server] ?? null;
            if (null === $definition) {
                $output->writeln('Unknown or disabled MCP server: '.$label, OutputInterface::OUTPUT_RAW);

                return Command::FAILURE;
            }
            if (McpTransportTypeEnum::HTTP !== $definition->transportType || McpAuthenticatorFactory::hasAuthorizationHeader($definition)) {
                $output->writeln('Server must use HTTP without a configured Authorization header.', OutputInterface::OUTPUT_RAW);

                return Command::FAILURE;
            }

            $handler = new McpObservedAuthorizationHandler(new LoopbackAuthorizationHandler(
                openBrowser: $noBrowser ? static fn (string $url) => $output->writeln($url, OutputInterface::OUTPUT_RAW) : null,
                timeout: McpSdkClientFactory::INTERACTIVE_TIMEOUT_SECONDS,
            ), new McpOAuthDiagnostic());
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
            $output->writeln(McpOAuthDiagnostic::terminalText($message), OutputInterface::OUTPUT_RAW);

            return Command::FAILURE;
        }

        $output->writeln(($handler->receivedCode() ? 'Authenticated MCP server: ' : 'No authentication challenge required a browser login for MCP server: ').$label, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}

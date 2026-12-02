<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\CLI\Auth;

use Ineersa\CodingAgent\Mcp\Auth\McpCredentialStorage;
use Ineersa\CodingAgent\Mcp\Auth\McpOAuthDiagnostic;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Config\McpTransportTypeEnum;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'mcp:logout', description: 'Delete local OAuth credentials for an HTTP MCP server')]
final readonly class McpLogoutCommand
{
    public function __construct(private McpConfigLoader $config, private McpCredentialStorage $storage, private LoggerInterface $logger)
    {
    }

    public function __invoke(#[Argument(description: 'MCP server name')] string $server, OutputInterface $output): int
    {
        $label = McpOAuthDiagnostic::terminalText($server);
        $definition = null;
        try {
            $definition = $this->config->load()->servers[$server] ?? null;
            if (null === $definition || McpTransportTypeEnum::HTTP !== $definition->transportType) {
                $output->writeln('Unknown, disabled or non-HTTP MCP server: '.$label, OutputInterface::OUTPUT_RAW);

                return Command::FAILURE;
            }

            $this->storage->remove($definition);
        } catch (\Throwable $e) {
            $message = McpOAuthDiagnostic::sanitize($e->getMessage(), $definition);
            $this->logger->warning('MCP logout failed', ['component' => 'mcp', 'event_type' => 'oauth.logout_failed', 'error_class' => $e::class, 'error_message' => $message]);
            $output->writeln(McpOAuthDiagnostic::terminalText($message), OutputInterface::OUTPUT_RAW);

            return Command::FAILURE;
        }
        $output->writeln('Cleared MCP credentials for: '.$label, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}

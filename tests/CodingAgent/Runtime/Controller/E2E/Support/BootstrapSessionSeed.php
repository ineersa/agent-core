<?php

declare(strict_types=1);
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Handler\McpInitializeSessionHandler;
use Ineersa\CodingAgent\Mcp\Message\McpInitializeSessionCommand;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Ineersa\CodingAgent\Session\FileRunSequenceAllocator;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionRunEventStore;

require $argv[1].'/vendor/autoload.php';

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
($container->get(StartupDatabaseMigrator::class))();
$sessions = $container->get(HatfieldSessionStore::class);
$runId = $sessions->createSession('bootstrap fixture');
if ('mcp' === ($argv[2] ?? null)) {
    $sessions->updateMetadata($runId, ['model' => 'llama_cpp/flash']);
    ($container->get(McpInitializeSessionHandler::class))(new McpInitializeSessionCommand($runId));
    $server = $container->get(McpToolCatalogStoreInterface::class)->read($runId)?->servers['fixture'] ?? null;
    if (McpServerCatalogStatusEnum::CONNECTED !== $server?->status || !in_array('fixture_reverse', array_column($server->tools, 'hatfieldName'), true)) {
        throw new RuntimeException('The isolated session did not publish the real MCP fixture catalog: '.($server?->errorMessage ?? 'missing catalog or reverse tool'));
    }
    echo json_encode(['run_id' => $runId], \JSON_THROW_ON_ERROR)."\n";
    $kernel->shutdown();

    return;
}
$sessions->updateMetadata($runId, ['model' => 'llama_cpp_test/test']);
$events = [
    RunEvent::forAppend($runId, 0, 'run_started', ['step_id' => 'seed', 'payload' => [
        'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => str_repeat('old ', 512000)]]]],
        'metadata' => ['model' => 'llama_cpp_test/test', 'session' => []],
    ]]),
    RunEvent::forAppend($runId, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'seed']),
    RunEvent::forAppend($runId, 1, 'agent_end', ['reason' => 'completed']),
];
PreparedEventStoreSeeder::appendMany($container->get(SessionRunEventStore::class), $events);
$path = $sessions->resolveSessionsBasePath().'/'.$runId.'/events.jsonl';
file_put_contents(FileRunSequenceAllocator::counterPathForEventsLog($path), '100');
echo json_encode(['run_id' => $runId, 'path' => $path], \JSON_THROW_ON_ERROR)."\n";
$kernel->shutdown();

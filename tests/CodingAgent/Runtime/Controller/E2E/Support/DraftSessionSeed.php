<?php

declare(strict_types=1);

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Entity\HatfieldSession;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\Tui\Application\InteractiveMode;
use Ineersa\Tui\Application\SessionInitializer;
use Ineersa\Tui\Picker\ModelPickerController;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemeRegistry;
use Revolt\EventLoop;

require $argv[1].'/vendor/autoload.php';

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
($container->get(StartupDatabaseMigrator::class))();
if (isset($argv[2])) {
    $sessions = $container->get(EntityManagerInterface::class)->getRepository(HatfieldSession::class);
    $store = $container->get(HatfieldSessionStore::class);
    $signal = 'SIGTERM' === $argv[2] ? \SIGTERM : \SIGINT;
    // The loop only runs once InteractiveMode has installed its handlers and allocated the row.
    EventLoop::queue(static function () use ($sessions, $store, $signal): void {
        $draft = $sessions->findOneBy(['draft' => true]) ?? throw new RuntimeException('Expected a live draft before signalling.');
        $id = (string) $draft->id;
        register_shutdown_function(static function () use ($store, $id): void {
            if (null === $store->findSession($id) && !is_dir($store->resolveSessionsBasePath().'/'.$id)) {
                echo "Draft discarded after signal.\n";
            }
        });
        if (0 === posix_geteuid() || false !== getenv('HATFIELD_SESSION_ID') || !posix_kill(getmypid(), $signal)) {
            throw new RuntimeException('Cannot signal an unsafe or unavailable QA fixture.');
        }
    });
    $container->get(InteractiveMode::class)->run($container->get(AgentSessionClient::class));
    throw new RuntimeException('Interactive mode returned without handling the signal.');
}

$state = $container->get(SessionInitializer::class)->initializeDraft(new StartRunRequest('', model: 'selected_provider/chosen', reasoning: 'high'));
$store = $container->get(HatfieldSessionStore::class);
$items = ModelPickerController::buildItemsStatic($container->get(ModelSelectionService::class), $state, new DefaultTheme($container->get(ThemeRegistry::class)->getOrThrow('cyberpunk')));
$store->promoteDraft($state->sessionId, 'Check selection.', null);
echo json_encode(['id' => $state->sessionId, 'items' => array_column($items, 'label'), 'model' => $store->findSession($state->sessionId)?->model], \JSON_THROW_ON_ERROR)."\n";
$kernel->shutdown();

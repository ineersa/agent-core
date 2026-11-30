<?php

declare(strict_types=1);

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Events;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Entity\HatfieldSession;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\Tui\Application\InteractiveMode;
use Ineersa\Tui\Application\SessionInitializer;
use Ineersa\Tui\Listener\FooterStateInitializer;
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
    $em = $container->get(EntityManagerInterface::class);
    $store = $container->get(HatfieldSessionStore::class);
    $signal = 'SIGTERM' === $argv[2] ? \SIGTERM : \SIGINT;
    $id = null;
    $send = static function (HatfieldSession $draft) use ($signal, &$id): void {
        $id = (string) $draft->id;
        if (0 === posix_geteuid() || false !== getenv('HATFIELD_SESSION_ID') || !posix_kill(getmypid(), $signal)) {
            throw new RuntimeException('Cannot signal an unsafe or unavailable QA fixture.');
        }
    };
    if (\SIGTERM === $signal) {
        // An insert has occurred, but flush and initializeDraft have not returned.
        $em->getEventManager()->addEventListener([Events::postPersist], new class($send) {
            public function __construct(private Closure $send)
            {
            }

            public function postPersist(PostPersistEventArgs $event): void
            {
                $draft = $event->getObject();
                if ($draft instanceof HatfieldSession && $draft->draft) {
                    ($this->send)($draft);
                }
            }
        });
    } else {
        EventLoop::queue(static function () use ($em, $send): void {
            $draft = $em->getRepository(HatfieldSession::class)->findOneBy(['draft' => true]);
            $send($draft ?? throw new RuntimeException('Expected a live draft before signalling.'));
        });
    }
    $container->get(InteractiveMode::class)->run($container->get(AgentSessionClient::class));
    if (null === $id || null !== $store->findSession($id) || is_dir($store->resolveSessionsBasePath().'/'.$id)) {
        throw new RuntimeException('Interactive mode failed to discard its draft after signal.');
    }
    echo "Draft discarded after signal.\n";
    $kernel->shutdown();

    return;
}

$state = $container->get(SessionInitializer::class)->initializeDraft(new StartRunRequest('', model: 'selected_provider/chosen', reasoning: 'high'));
$store = $container->get(HatfieldSessionStore::class);
$items = ModelPickerController::buildItemsStatic($container->get(ModelSelectionService::class), $state, new DefaultTheme($container->get(ThemeRegistry::class)->getOrThrow('cyberpunk')));
$container->get(FooterStateInitializer::class)->initialize($state);
$reasoning = $store->findSession($state->sessionId)?->reasoning;
$store->promoteDraft($state->sessionId, 'Check selection.', null);
echo json_encode(['id' => $state->sessionId, 'items' => array_column($items, 'label'), 'model' => $store->findSession($state->sessionId)?->model, 'reasoning' => $reasoning, 'footerReasoning' => $state->footerReasoning], \JSON_THROW_ON_ERROR)."\n";
$kernel->shutdown();

<?php

declare(strict_types=1);

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Events;
use Ineersa\CodingAgent\Entity\HatfieldSession;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\Tui\Application\InteractiveMode;
use Revolt\EventLoop;

require $argv[1].'/vendor/autoload.php';

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
($container->get(StartupDatabaseMigrator::class))();
$em = $container->get(EntityManagerInterface::class);
$store = $container->get(HatfieldSessionStore::class);
$signal = match ($argv[2]) {
    'SIGTERM' => \SIGTERM,
    'SIGHUP' => \SIGHUP,
    default => \SIGINT,
};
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

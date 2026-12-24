<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Messenger;

use Revolt\EventLoop;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

/**
 * Owns session-broker process-group isolation and supervised controller lifetime.
 *
 * Runs inside the actual `sqlite-queue:broker` process before BrokerCommand
 * creates Amp storage workers:
 * - posix_setsid() isolates the broker/helper group without an external setsid binary
 * - for controller-supervised launches only, a Revolt stdin watch treats controller
 *   hard-death EOF as SIGTERM so durable queue lifetime locks release
 *
 * Supervised ownership is detected from the existing session queue env published
 * by SessionSqliteQueueEnv. Standalone `sqlite-queue:broker --database=...` keeps
 * normal vendor stdin behavior (including /dev/null). Final vendor BrokerCommand
 * remains untouched.
 *
 * The scheduler consumer is stopped here too. The other consumers end with their
 * broker, but this one never uses it, so it would outlive a killed controller and
 * keep the session owner lock it inherited.
 */
final class SessionSqliteQueueBrokerOwnerSubscriber implements EventSubscriberInterface
{
    private static bool $ownerWatchArmed = false;

    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::COMMAND => ['onConsoleCommand', 0],
            WorkerRunningEvent::class => 'onWorkerRunning',
        ];
    }

    public function onWorkerRunning(WorkerRunningEvent $event): void
    {
        // Given by the controller: a worker that is still starting when it is killed cannot tell who its parent was.
        $controllerPid = (int) getenv('HATFIELD_CONTROLLER_PID');
        if ($controllerPid > 0 && !posix_kill($controllerPid, 0) && ['scheduler_default'] === $event->getWorker()->getMetadata()->getTransportNames()) {
            $event->getWorker()->stop();
        }
    }

    public function onConsoleCommand(ConsoleCommandEvent $event): void
    {
        $command = $event->getCommand();
        if (null === $command || 'sqlite-queue:broker' !== $command->getName()) {
            return;
        }

        $this->isolateOwnedProcessGroup();
        if ($this->isControllerSupervisedLaunch()) {
            $this->armOwnerStdinWatch();
        }
    }

    private function isolateOwnedProcessGroup(): void
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            return;
        }

        $pid = posix_getpid();
        $pgid = posix_getpgid($pid);
        if (false !== $pgid && $pgid === $pid) {
            return;
        }

        if (posix_setsid() < 0) {
            throw new \RuntimeException('Session sqlite-queue broker failed to create an isolated process group with posix_setsid().');
        }
    }

    private function isControllerSupervisedLaunch(): bool
    {
        $database = $_SERVER[SessionSqliteQueueEnv::DATABASE_PATH]
            ?? $_ENV[SessionSqliteQueueEnv::DATABASE_PATH]
            ?? getenv(SessionSqliteQueueEnv::DATABASE_PATH);
        $endpoint = $_SERVER[SessionSqliteQueueEnv::ENDPOINT_PATH]
            ?? $_ENV[SessionSqliteQueueEnv::ENDPOINT_PATH]
            ?? getenv(SessionSqliteQueueEnv::ENDPOINT_PATH);

        return \is_string($database) && '' !== $database
            && \is_string($endpoint) && '' !== $endpoint;
    }

    private function armOwnerStdinWatch(): void
    {
        if (self::$ownerWatchArmed) {
            return;
        }
        if (!\defined('STDIN') || !\is_resource(\STDIN)) {
            throw new \RuntimeException('Controller-supervised sqlite-queue broker requires an open STDIN pipe owned by the controller.');
        }

        stream_set_blocking(\STDIN, false);
        self::$ownerWatchArmed = true;

        EventLoop::onReadable(\STDIN, static function (string $watcherId, mixed $stream): void {
            if (!\is_resource($stream)) {
                EventLoop::cancel($watcherId);
                self::requestOwnedShutdown();

                return;
            }

            $chunk = @fread($stream, 8192);
            if (false === $chunk || '' === $chunk) {
                EventLoop::cancel($watcherId);
                self::requestOwnedShutdown();
            }
        });
    }

    private static function requestOwnedShutdown(): void
    {
        @posix_kill(posix_getpid(), \SIGTERM);
    }
}

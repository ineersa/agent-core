<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Fixtures\PHPStan\SilentCatch;

use Psr\Log\LoggerInterface;

final class SilentCatchFixture
{
    public function __construct(
        private LoggerInterface $logger,
        private ?LoggerInterface $optionalLogger,
        private Notifier $notifier,
    ) {
    }

    public function rethrows(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            throw $e;
        }
    }

    public function throwsNew(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            throw new \LogicException('Wrapped.', 0, $e);
        }
    }

    public function throwExpression(): ?string
    {
        try {
            return $this->value();
        } catch (\RuntimeException $e) {
            return $this->value() ?? throw $e;
        }
    }

    public function logs(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->logger->warning('work.failed', ['exception_class' => $e::class, 'error' => $e->getMessage()]);
        }
    }

    public function logsThroughNullsafeLogger(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->optionalLogger?->warning('work.failed', ['exception' => $e]);
        }
    }

    public function logsInOnlyOneBranch(bool $verbose): ?string
    {
        try {
            return $this->value();
        } catch (\RuntimeException $e) {
            if ($verbose) {
                $this->logger->debug('work.failed', ['error' => $e->getMessage()]);
            }

            return null;
        }
    }

    public function returnsTypedRefusal(): FailureResult
    {
        try {
            $this->work();

            return new FailureResult('ok');
        } catch (\RuntimeException $e) {
            return new FailureResult($e->getMessage());
        }
    }

    public function returnsFactoryResult(): FailureResult
    {
        try {
            $this->work();

            return new FailureResult('ok');
        } catch (\RuntimeException $e) {
            return FailureResult::fromThrowable($e);
        }
    }

    public function passesToPrivateLogHelper(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->logFailure($e);
        }
    }

    public function passesToFailureCallback(\Closure $onFailure): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $onFailure($e);
        }
    }

    public function storesResultBuiltFromFailure(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->notifier->setResult(new FailureResult($e->getMessage()));
        }
    }

    public function notifiesUserWithMessage(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->notifier->error('Work failed: '.$e->getMessage());
        }
    }

    public function empty(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException) {
        }
    }

    public function returnsNull(): ?string
    {
        try {
            return $this->value();
        } catch (\RuntimeException) {
            return null;
        }
    }

    public function returnsFalse(): bool
    {
        try {
            $this->work();

            return true;
        } catch (\RuntimeException) {
            return false;
        }
    }

    /** @return list<string> */
    public function returnsEmptyArray(): array
    {
        try {
            $this->work();

            return ['ok'];
        } catch (\RuntimeException) {
            return [];
        }
    }

    public function returnsMagicString(): string
    {
        try {
            $this->work();

            return 'ok';
        } catch (\RuntimeException $e) {
            return 'error: '.$e->getMessage();
        }
    }

    public function returnsObjectNotBuiltFromFailure(): FailureResult
    {
        try {
            $this->work();

            return new FailureResult('ok');
        } catch (\RuntimeException) {
            return new FailureResult('unavailable');
        }
    }

    public function notifiesWithoutTheException(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->notifier->error('Work failed.');
        }
    }

    public function discardsMessage(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $e->getMessage();
        }
    }

    public function bareReturn(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            return;
        }
    }

    public function continuesLoop(): void
    {
        foreach ([1, 2] as $ignored) {
            try {
                $this->work();
            } catch (\RuntimeException $e) {
                continue;
            }
        }
    }

    public function throwsOnlyInsideClosure(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->defer(static function () use ($e): never {
                throw $e;
            });
        }
    }

    public function nestedTryCatch(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $outer) {
            try {
                $this->work();
            } catch (\LogicException) {
            }
            $this->logger->error('outer.failed', ['error' => $outer->getMessage()]);
        }
    }

    public function multipleCatchesJudgedSeparately(): void
    {
        try {
            $this->work();
        } catch (\LogicException $e) {
            throw $e;
        } catch (\RuntimeException) {
        }
    }

    public function logsSanitizedMessage(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->logger->warning('work.failed', ['error' => trim($e->getMessage())]);
        }
    }

    public function logsStoredMessage(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
            $this->logger->warning('work.failed', ['error' => $message]);
        }
    }

    public function logsCollectedMessages(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $messages = [];
            for ($cause = $e; null !== $cause; $cause = $cause->getPrevious()) {
                $messages[] = $cause->getMessage();
            }
            $this->logger->warning('work.failed', ['errors' => $messages]);
        }
    }

    public function logsOnlyTheClass(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->logger->warning('work.failed', ['exception_class' => $e::class]);
        }
    }

    public function logsOnlyTheClassFromAFunction(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->logger->warning('work.failed', ['exception_class' => $e::class]);
        }
    }

    public function logsOnlyTheCode(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->logger->warning('work.failed', ['code' => $e->getCode()]);
        }
    }

    public function logsOnlyAStoredClass(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $class = $e::class;
            $this->logger->warning('work.failed', ['exception_class' => $class]);
        }
    }

    public function passesOnlyTheClassToACall(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->notifier->error('Work failed: '.$e::class);
        }
    }

    public function logsFixedTextWithoutAVariable(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException) {
            $this->logger->warning('work.failed');
        }
    }

    public function logsClassAndMessageAndRethrows(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->logger->warning('work.failed', ['exception_class' => $e::class, 'error' => $e->getMessage()]);

            throw $e;
        }
    }

    public function logsAStoredContextAndRethrows(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $context = ['exception_class' => $e::class, 'error' => $e->getMessage()];
            $this->logger->warning('work.failed', $context);

            throw $e;
        }
    }

    public function logsProgressAndRethrows(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->logger->info('work.cleanup_started');

            throw $e;
        }
    }

    public function namesTheClassOutsideALogAndRethrows(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->notifier->error('Work failed: '.$e::class);

            throw $e;
        }
    }

    public function logsTheClassInAClosureAndRethrows(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->defer(function () use ($e): void {
                $this->logger->warning('work.failed', ['exception_class' => $e::class]);
            });

            throw $e;
        }
    }

    public function logsTheClassAndRethrows(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->logger->warning('work.failed', ['exception_class' => $e::class]);

            throw $e;
        }
    }

    public function logsTheClassAndPassesTheException(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->logger->warning('work.failed', ['exception_class' => $e::class]);
            $this->logFailure($e);
        }
    }

    public function logsAStoredClassAndRethrows(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $class = get_debug_type($e);
            $this->optionalLogger?->warning('work.failed', ['exception_class' => $class]);

            throw $e;
        }
    }

    public function logsTheMessageOnlyInASecondRecord(): void
    {
        try {
            $this->work();
        } catch (\RuntimeException $e) {
            $this->logger->warning('work.failed', ['exception_class' => $e::class]);
            $this->logger->warning('work.detail', ['error' => $e->getMessage()]);
        }
    }

    private function logFailure(\Throwable $exception): void
    {
    }

    private function work(): void
    {
    }

    private function defer(\Closure $callback): void
    {
    }

    private function value(): ?string
    {
        return null;
    }
}

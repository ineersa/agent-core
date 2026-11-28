<?php

declare(strict_types=1);

namespace Ineersa\Hatfield\ExtensionApi\Lifecycle;

/** Runs on startup of the controller's shared tool worker, not per child run. */
interface SessionToolWorkerStartHookInterface
{
    public function onSessionToolWorkerStart(AfterSessionStartHookContextDTO $context): void;
}

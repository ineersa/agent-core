<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Config;

use Symfony\Component\Serializer\Attribute\SerializedName;

/**
 * Background process settings resolved from Hatfield config.
 *
 * Immutable value object. Contains the storage directory for background
 * process state/logs, stop grace period for process termination, and log tail
 * character cap.
 *
 * Only the log-tail budget is hydrated from tools.background_process settings.
 * Stop grace is internal policy; AppConfig derives storage from canonical cwd.
 */
final readonly class BackgroundProcessConfig
{
    public const string STORAGE_PATH = '.hatfield/tmp/bg';

    public function __construct(
        #[SerializedName('path')]
        public string $storageDir = self::STORAGE_PATH,

        public int $stopGraceSeconds = 5,

        public int $logTailChars = 5000,
    ) {
    }
}

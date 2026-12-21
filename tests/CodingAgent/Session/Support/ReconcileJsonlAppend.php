<?php

declare(strict_types=1);
use Ineersa\CodingAgent\Session\JsonlAppendJournal;

require dirname(__DIR__, 4).'/vendor/autoload.php';

$journal = new JsonlAppendJournal();
$journal->finalizeVerified($argv[1], $journal->verifiedPending($argv[1])->identity, true);
fwrite(\STDOUT, "reconciled\n");

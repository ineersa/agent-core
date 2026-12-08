<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session;

use Ineersa\CodingAgent\Repository\RunRelationshipReaderInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The model's per-session scratch directory under the system temp directory.
 *
 * A convention, not a boundary: nothing restricts the model to it. Subagents
 * use their root's directory. Every use re-checks it, so a directory cleared
 * by a reboot is recreated empty. A path another user could have prepared
 * (symlink, non-directory, foreign owner) is refused, and the session goes on
 * without a scratch directory. Ordinary sessions never remove it; temporary
 * root sessions remove it on deletion (HatfieldSessionStore).
 */
final readonly class SessionScratchDirectory
{
    public const string ENV = 'HATFIELD_SCRATCH_DIR';

    public function __construct(
        private HatfieldSessionStore $sessions,
        private RunRelationshipReaderInterface $relationships,
        private LoggerInterface $logger,
        private Filesystem $filesystem = new Filesystem(),
    ) {
    }

    /**
     * Launch variables for a command run on behalf of $runId: the scratch
     * variable, or none when the directory is refused.
     *
     * @return array<string, string>
     */
    public function environment(string $runId): array
    {
        // A missing relationship is reported like a refused path: the command
        // itself must still run.
        try {
            return [self::ENV => $this->ensure($this->relationships->readParentRunId($runId) ?? $runId)];
        } catch (\RuntimeException $exception) {
            $this->logRefusal($runId, $exception);

            return [];
        }
    }

    /** One generated-context message telling the model where the directory of $rootRunId is, or why there is none. */
    public function context(string $rootRunId): string
    {
        try {
            $path = $this->ensure($rootRunId);
        } catch (\RuntimeException $exception) {
            $this->logRefusal($rootRunId, $exception);

            return '<scratch_directory>Unavailable for this session: '.$exception->getMessage().'</scratch_directory>';
        }

        return '<scratch_directory>Scratch directory for working files: '.$path.' (also in $'.self::ENV.' for bash and code mode). Its files are temporary and may disappear, for example after a reboot.</scratch_directory>';
    }

    /** @throws \RuntimeException with the reason the path cannot be used */
    private function ensure(string $rootRunId): string
    {
        $path = $this->sessions->resolveScratchDirectory($rootRunId);
        if (!is_link($path) && !file_exists($path)) {
            $this->filesystem->mkdir($path, 0700);
        }
        // Checked after creation as well: the temp directory is world-writable,
        // so another user may have created the path first.
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new \RuntimeException(\sprintf('Scratch directory "%s" is a symbolic link.', $path));
        }
        if (!is_dir($path)) {
            throw new \RuntimeException(\sprintf('Scratch directory "%s" exists and is not a directory.', $path));
        }
        if (fileowner($path) !== posix_geteuid()) {
            throw new \RuntimeException(\sprintf('Scratch directory "%s" is not owned by the current user.', $path));
        }
        $this->filesystem->chmod($path, 0700);

        return $path;
    }

    private function logRefusal(string $rootRunId, \RuntimeException $exception): void
    {
        // Intentional local degradation: the session continues without a
        // scratch directory, and the model is told the reason.
        $this->logger->warning('scratch_directory.refused', [
            'component' => 'session.scratch',
            'event_type' => 'scratch_directory.refused',
            'run_id' => $rootRunId,
            'session_id' => $rootRunId,
            'exception' => $exception,
        ]);
    }
}

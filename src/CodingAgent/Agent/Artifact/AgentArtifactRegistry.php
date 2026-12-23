<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Artifact;

use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Ineersa\CodingAgent\Utility\AtomicFileWriter;
use Ineersa\CodingAgent\Utility\AtomicFileWriterException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Uid\UuidV7;

use function Amp\delay;

/**
 * The files kept for a parent's children besides their event logs, under
 * .hatfield/sessions/<parentRunId>/artifacts/agents/:
 *
 *   lifetimes.json                     which children the current parent lifetime launched or continued
 *   <artifactId>/handoffs/<uuid>.md    one immutable handoff per invocation
 *
 * The children themselves, their agent_id and their outcomes are database rows, see DeferredSubagentChildRepository.
 */
final class AgentArtifactRegistry
{
    public function __construct(
        private readonly SessionAgentArtifactPathResolver $pathResolver,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Writes the handoff of an invocation once. A repetition keeps the first text, which is returned. */
    public function storeHandoff(string $parentRunId, string $artifactId, string $handoffId, string $content): string
    {
        $path = $this->handoffPath($parentRunId, $artifactId, $handoffId);
        if (is_file($path)) {
            return $this->readHandoff($parentRunId, $artifactId, $handoffId);
        }
        try {
            AtomicFileWriter::write($path, $content, fileMode: SessionAgentArtifactPathResolver::FILE_PERMISSIONS);
        } catch (AtomicFileWriterException $exception) {
            throw new \RuntimeException(\sprintf('Failed to write handoff "%s" for artifact "%s" parent "%s": %s', $handoffId, $artifactId, $parentRunId, $exception->getMessage()), previous: $exception);
        }

        return $content;
    }

    /**
     * @throws \InvalidArgumentException when the handoff does not exist or an ID is not a plain path component
     * @throws \RuntimeException         when the handoff file is unreadable
     */
    public function readHandoff(string $parentRunId, string $artifactId, string $handoffId): string
    {
        $path = $this->handoffPath($parentRunId, $artifactId, $handoffId);
        if (!is_file($path)) {
            throw new \InvalidArgumentException(\sprintf('No handoff "%s" for artifact "%s".', $handoffId, $artifactId));
        }
        $content = is_readable($path) ? file_get_contents($path) : false;

        return false !== $content ? $content
            : throw new \RuntimeException(\sprintf('Handoff "%s" for artifact "%s" parent "%s" is not readable.', $handoffId, $artifactId, $parentRunId));
    }

    /**
     * Starts a new parent invocation lifetime without touching persistent artifacts.
     *
     * New artifacts are bound to this lifetime; cancellation and steering accept
     * only matching bindings, while agent_resume and agent_retrieve reach every
     * artifact of the same parent. A continuation that agent_resume starts here is
     * bound on start (see bindToCurrentParentLifetime); other children keep theirs.
     */
    public function beginParentLifetime(string $parentRunId): void
    {
        $this->changeLifetimes($parentRunId, static fn (array $lifetimes): array => ['current_id' => UuidV7::v7()->toRfc4122()] + $lifetimes);
    }

    /**
     * Binds one existing artifact to the current parent lifetime, under the parent lock the
     * other lifetime writes take.
     *
     * Used where a continuation of this parent's own child starts in this lifetime, so the
     * live controls (cancellation, steering, child notices) apply to that continuation as to
     * any child launched here. It grants nothing to earlier activities: their batch lifecycle
     * and origin checks stay with the callers, and other children keep their binding.
     *
     * @throws \RuntimeException when the lifetimes cannot be read or written: an unbound child could not be controlled
     */
    public function bindToCurrentParentLifetime(string $parentRunId, string $artifactId): void
    {
        $this->pathResolver->validatePathComponent($artifactId, 'artifactId');
        $this->changeLifetimes($parentRunId, static function (array $lifetimes) use ($artifactId): array {
            $lifetimes['current_id'] ??= UuidV7::v7()->toRfc4122();
            $lifetimes['artifact_lifetimes'][$artifactId] = $lifetimes['current_id'];

            return $lifetimes;
        }, required: true);
    }

    /**
     * True only when the artifact was launched, or continued, in the current parent invocation.
     * False also when the lifetime evidence is unknown.
     */
    public function belongsToCurrentParentLifetime(string $parentRunId, string $artifactId): bool
    {
        $lifetimes = $this->readLifetimes($parentRunId);

        return null !== ($lifetimes['current_id'] ?? null) && $lifetimes['current_id'] === ($lifetimes['artifact_lifetimes'][$artifactId] ?? null);
    }

    private function handoffPath(string $parentRunId, string $artifactId, string $handoffId): string
    {
        $this->pathResolver->validatePathComponent($handoffId, 'handoffId');

        return $this->pathResolver->resolveArtifactDir($parentRunId, $artifactId)."/handoffs/{$handoffId}.md";
    }

    /** @param \Closure(array{current_id: ?string, artifact_lifetimes: array<string, string>}): array{current_id: ?string, artifact_lifetimes: array<string, string>} $change */
    private function changeLifetimes(string $parentRunId, \Closure $change, bool $required = false): void
    {
        $lock = $this->lockFactory->createLock("hatfield-agent-artifacts-{$parentRunId}");
        while (!$lock->acquire()) {
            delay(0.02);
        }
        try {
            $lifetimes = $this->readLifetimes($parentRunId, $required);
            if (null === $lifetimes) {
                // Writing now would replace lifetimes nobody has seen. A binding has thrown by now; a session
                // start goes on without a new lifetime, because the session itself must still open.
                return;
            }
            AtomicFileWriter::write(
                $this->lifetimesPath($parentRunId),
                json_encode($change($lifetimes), \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT)."\n",
                fileMode: SessionAgentArtifactPathResolver::FILE_PERMISSIONS,
            );
        } catch (AtomicFileWriterException|\JsonException $exception) {
            throw new \RuntimeException(\sprintf('Failed to write agent parent lifetime for "%s": %s', $parentRunId, $exception->getMessage()), previous: $exception);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{current_id: ?string, artifact_lifetimes: array<string, string>}|null null when the file exists and cannot be read
     *
     * @throws IOException instead of null when $required
     */
    private function readLifetimes(string $parentRunId, bool $required = false): ?array
    {
        $path = $this->lifetimesPath($parentRunId);
        $stored = [];
        if (is_file($path)) {
            try {
                $stored = json_decode((new Filesystem())->readFile($path), true, 512, \JSON_THROW_ON_ERROR);
            } catch (IOException|\JsonException $exception) {
                if ($required && $exception instanceof IOException) {
                    throw $exception;
                }
                // Unknown lifetimes refuse the controls that need one; the session itself must still open.
                $this->logger->warning('agent_artifacts.lifetimes_unreadable', [
                    'run_id' => $parentRunId, 'component' => 'agent.artifact', 'event_type' => 'agent_artifacts.lifetimes_unreadable',
                    'exception_class' => $exception::class, 'error' => $exception->getMessage(),
                ]);
                if ($exception instanceof IOException) {
                    return null;
                }
            }
        }
        $id = static fn (mixed $value): bool => \is_string($value) && '' !== $value;
        $current = $stored['current_id'] ?? null;

        return [
            'current_id' => $id($current) ? $current : null,
            'artifact_lifetimes' => array_filter((array) ($stored['artifact_lifetimes'] ?? []), $id),
        ];
    }

    private function lifetimesPath(string $parentRunId): string
    {
        return $this->pathResolver->resolveArtifactsBasePath($parentRunId).'/lifetimes.json';
    }
}

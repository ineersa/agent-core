<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\ObservationalMemory\Agy;

use Ineersa\Hatfield\ExtensionApi\Exec\ExecInterface;
use Ineersa\HatfieldExt\ObservationalMemory\Claude\ClaudeOmSettingsProvider;
use Ineersa\HatfieldExt\ObservationalMemory\Claude\ClaudeProjectRootPolicy;
use Ineersa\HatfieldExt\ObservationalMemory\Claude\ClaudeTranscriptLineCounter;
use Ineersa\HatfieldExt\ObservationalMemory\DTO\AgyHookInputDTO;
use Ineersa\HatfieldExt\ObservationalMemory\DTO\LibrarianSettingsDTO;
use Ineersa\HatfieldExt\ObservationalMemory\Librarian\LibrarianOmClient;
use Ineersa\HatfieldExt\ObservationalMemory\Librarian\LibrarianProjectPolicy;
use Psr\Log\LoggerInterface;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * AGY Stop hook: one content-free observe signal to Librarian.
 *
 * Librarian locates and reads the AGY transcript itself under AGY_BRAIN_PATH,
 * so the hook sends only the conversation UUID and the incremental complete
 * line count. Because AGY runs Stop hooks synchronously without SessionEnd,
 * the HTTP timeout is capped tightly and stale cursors are pruned periodically.
 */
final readonly class AgyObserveHook
{
    private const int CURSOR_MAX_AGE_SECONDS = 30 * 86_400;
    private const int PRUNE_INTERVAL_SECONDS = 86_400;
    private const int MAX_HOOK_TIMEOUT_SECONDS = 5;

    public function __construct(
        private ClaudeOmSettingsProvider $settings,
        private ClaudeTranscriptLineCounter $lines,
        private ExecInterface $exec,
        private LoggerInterface $logger,
        private ?HttpClientInterface $httpClient = null,
    ) {
    }

    public function handle(string $input): void
    {
        $sessionId = null;
        try {
            $hook = (new Serializer([new ObjectNormalizer(propertyTypeExtractor: new ReflectionExtractor())], [new JsonEncoder()]))
                ->deserialize($input, AgyHookInputDTO::class, 'json');
            if (0 !== \count(Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($hook))) {
                throw new \UnexpectedValueException('Invalid AGY hook input.');
            }
            $sessionId = $hook->conversationId;
            // Subagent conversations report a distinct rootConversationId; never observe them as top-level sessions.
            if ('' !== $hook->rootConversationId && $hook->rootConversationId !== $sessionId) {
                return;
            }
            $root = realpath($hook->cwd);
            if (false === $root || !is_dir($root)) {
                return;
            }
            $settings = $this->settings->settings($root);
            if (null === $settings || !ClaudeProjectRootPolicy::allows($root)) {
                return;
            }
            $transcriptPath = $this->resolveTranscriptPath($hook->transcriptPath, $sessionId);
            if (null === $transcriptPath) {
                $this->logger->warning('om.agy.transcript_path_mismatch', [
                    'component' => 'observational_memory',
                    'event_type' => 'om.agy.transcript_path_mismatch',
                    'run_id' => $sessionId,
                    'session_id' => $sessionId,
                ]);

                return;
            }
            if (!is_file($transcriptPath) || !(new LibrarianProjectPolicy($this->exec, $this->logger))->allows($root)) {
                return;
            }
            $endSeq = $this->lines->completeLines($sessionId, $transcriptPath);
            if (0 !== $endSeq) {
                $bounded = new LibrarianSettingsDTO(
                    $settings->librarian->url,
                    min($settings->librarian->timeoutSeconds, self::MAX_HOOK_TIMEOUT_SECONDS),
                    $settings->librarian->token,
                );
                (new LibrarianOmClient($bounded, $root, $this->logger, $this->httpClient))->observeAgy($sessionId, $endSeq);
            }
            // AGY has no SessionEnd hook, so prune abandoned cursors at most once per day on Stop.
            $this->lines->pruneIfStale(self::CURSOR_MAX_AGE_SECONDS, self::PRUNE_INTERVAL_SECONDS);
        } catch (\Throwable $error) {
            // Intentional local degradation: the next turn's signal covers this one.
            // A settings parser error may quote the Librarian token, so only the class is logged.
            $this->logger->warning('om.agy.observe_hook_failed', [
                'component' => 'observational_memory',
                'event_type' => 'om.agy.observe_hook_failed',
                'run_id' => $sessionId,
                'session_id' => $sessionId,
                'exception_class' => $error::class,
            ]);
        }
    }

    /**
     * Verifies `<brain>/<conversationId>/.system_generated/logs/{transcript,transcript_full}.jsonl`
     * and prefers the adjacent `transcript.jsonl` when present so end_seq matches Librarian's reader.
     */
    private function resolveTranscriptPath(string $reportedPath, string $sessionId): ?string
    {
        $file = basename($reportedPath);
        if (!\in_array($file, ['transcript.jsonl', 'transcript_full.jsonl'], true)) {
            return null;
        }
        $logsDir = \dirname($reportedPath);
        $systemDir = \dirname($logsDir);
        $sessionDir = \dirname($systemDir);
        if ('logs' !== basename($logsDir) || '.system_generated' !== basename($systemDir) || basename($sessionDir) !== $sessionId) {
            return null;
        }
        if ('transcript_full.jsonl' === $file && is_file($logsDir.'/transcript.jsonl')) {
            return $logsDir.'/transcript.jsonl';
        }

        return $reportedPath;
    }
}

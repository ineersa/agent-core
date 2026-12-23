<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension;

use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\CodingAgent\Compaction\CompactionHookResultDTO;
use Ineersa\Hatfield\ExtensionApi\Compaction\BeforeCompactionHookContextDTO;
use Ineersa\Hatfield\ExtensionApi\Compaction\BeforeCompactionHookResultDTO;
use Psr\Log\LoggerInterface;

/**
 * Aggregates public ExtensionApi before-compaction hooks for CompactRun.
 *
 * Aggregation rules:
 *  - cancel: first hook that cancels wins; remaining hooks are skipped.
 *  - replacement summary: first non-empty replacement summary wins. Metadata
 *    and additional instructions from later hooks still merge.
 *  - additional instructions: each hook's instructions are appended in order.
 *  - metadata: shallow-merged in order (later keys overwrite earlier), then
 *    sanitised to JSON-safe values before it reaches event payloads.
 *
 * Hooks fail closed: an exception is converted to an actionable cancel so
 * CompactRun never silently falls through to summary-mode LLM compaction
 * after an extension failure.
 */
final readonly class ExtensionCompactionHookDispatcher
{
    public function __construct(
        private ExtensionHookRegistry $hookRegistry,
        private LoggerInterface $logger,
        private ?ChildRunExtensionAllowlistReaderInterface $extensionAllowlistReader = null,
    ) {
    }

    /**
     * Dispatch the run's allowed extension hooks and return the merged result
     * with JSON-safe metadata.
     */
    public function dispatchForCompactRun(BeforeCompactionHookContextDTO $context): CompactionHookResultDTO
    {
        $merged = $this->dispatchHooks($context);
        $merged->metadata = $this->sanitiseMetadata($merged->metadata);

        return $merged;
    }

    private function dispatchHooks(BeforeCompactionHookContextDTO $context): CompactionHookResultDTO
    {
        $merged = new CompactionHookResultDTO();
        $allowed = $this->extensionAllowlistReader?->readAllowedExtensions($context->runId);

        foreach ($this->hookRegistry->beforeCompactionHooks($allowed) as $hook) {
            try {
                $result = $hook->beforeCompaction($context);
                $this->mergePublicResult($merged, $result);
                if ($merged->cancels()) {
                    return $merged;
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Public before-compaction extension hook failed closed.', [
                    'component' => 'compaction',
                    'event_type' => 'compaction.extension_hook.error',
                    'run_id' => $context->runId,
                    'turn_no' => $context->turnNo,
                    'hook_class' => $hook::class,
                    'exception_class' => $e::class,
                    'error' => DiagnosticMessageSanitizer::sanitize($e->getMessage()),
                ]);

                $merged->cancelReason = 'extension_hook_failed: '.$hook::class;
                $merged->metadata = [
                    ...$merged->metadata,
                    'extension_hook_error' => true,
                    'extension_hook_class' => $hook::class,
                ];

                return $merged;
            }
        }

        return $merged;
    }

    private function mergePublicResult(CompactionHookResultDTO $merged, BeforeCompactionHookResultDTO $result): void
    {
        if ($result->cancels()) {
            $merged->cancelReason = $result->cancelReason;
            $merged->metadata = [...$merged->metadata, ...$result->metadata];

            return;
        }

        if (null === $merged->replacementSummary && $result->hasReplacementSummary()) {
            $merged->replacementSummary = $result->replacementSummary;
        }

        if ($result->hasAdditionalInstructions()) {
            $merged->additionalInstructions = null !== $merged->additionalInstructions
                ? $merged->additionalInstructions."\n".$result->additionalInstructions
                : $result->additionalInstructions;
        }

        $merged->metadata = [...$merged->metadata, ...$result->metadata];
    }

    /**
     * Keep only JSON-safe metadata: null, scalars and arrays of them, recursing
     * into nested arrays. Objects, resources and closures are dropped, as are
     * non-string top-level keys, since event payloads expect string-keyed maps.
     * Hook results expose metadata as a mutable property, so constructor
     * validation alone does not guarantee this.
     *
     * @param array<array-key, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    private function sanitiseMetadata(array $metadata): array
    {
        $safe = [];
        foreach ($metadata as $key => $value) {
            if (\is_string($key) && $this->isJsonSafe($value)) {
                $safe[$key] = \is_array($value) ? $this->sanitiseMetadataArray($value) : $value;
            }
        }

        return $safe;
    }

    /**
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private function sanitiseMetadataArray(array $value): array
    {
        $safe = [];
        foreach ($value as $key => $item) {
            if ($this->isJsonSafe($item)) {
                $safe[$key] = \is_array($item) ? $this->sanitiseMetadataArray($item) : $item;
            }
        }

        return $safe;
    }

    private function isJsonSafe(mixed $value): bool
    {
        return null === $value || \is_scalar($value) || \is_array($value);
    }
}

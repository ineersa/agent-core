<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension\Builtin\SafeGuard\Classifier;

use Ineersa\CodingAgent\Extension\Builtin\SafeGuard\Policy\SafeGuardDecision;
use Ineersa\CodingAgent\Extension\Builtin\SafeGuard\Policy\SafeGuardDecisionKind;
use Ineersa\CodingAgent\Extension\Builtin\SafeGuard\Policy\SafeGuardPolicy;
use Ineersa\CodingAgent\Extension\Builtin\SafeGuard\SafeGuardConfig;

/**
 * Main SafeGuard classifier — decides whether a tool call should be
 * allowed, blocked, or flagged for confirmation.
 *
 * Tool names are configurable from SafeGuardConfig (defaults: bash, write,
 * edit, read). This avoids hardcoded tool name strings.
 *
 * Delegates to SafeGuardCommandMatcher for bash commands and
 * SafeGuardPathMatcher for file path checks.
 *
 * This is a pure domain layer — no tool execution, no hooks, no DI.
 */
final class SafeGuardClassifier
{
    /**
     * @param string $bashToolName  Tool name that triggers bash classification (from config)
     * @param string $writeToolName Tool name that triggers write classification (from config)
     * @param string $editToolName  Tool name that triggers write classification (from config)
     * @param string $readToolName  Tool name that triggers read classification (from config)
     */
    public function __construct(
        private readonly string $bashToolName,
        private readonly string $writeToolName,
        private readonly string $editToolName,
        private readonly string $readToolName,
        private readonly SafeGuardCommandMatcher $commandMatcher = new SafeGuardCommandMatcher(),
        private readonly SafeGuardPathMatcher $pathMatcher = new SafeGuardPathMatcher(),
    ) {
    }

    /**
     * Build a classifier from SafeGuardConfig.
     */
    public static function fromConfig(SafeGuardConfig $config): self
    {
        return new self(
            bashToolName: $config->bashToolName,
            writeToolName: $config->writeToolName,
            editToolName: $config->editToolName,
            readToolName: $config->readToolName,
        );
    }

    /**
     * Classify a tool call against the active policy.
     *
     * The classifier does not sniff argument shapes.
     *
     * @param string               $toolName  e.g., "bash", "write", "edit", "read"
     * @param array<string, mixed> $arguments Tool-specific decoded arguments
     * @param string               $cwd       Current working directory
     * @param SafeGuardPolicy      $policy    Loaded policy for this invocation
     */
    public function classify(
        string $toolName,
        array $arguments,
        string $cwd,
        SafeGuardPolicy $policy,
    ): SafeGuardDecision {
        if ($toolName === $this->bashToolName) {
            return $this->classifyBash($arguments, $policy);
        }

        if ($toolName === $this->writeToolName || $toolName === $this->editToolName) {
            return $this->classifyWrite($arguments, $cwd, $policy);
        }

        if ($toolName === $this->readToolName) {
            return $this->classifyRead($arguments, $cwd, $policy);
        }

        return SafeGuardDecision::allow($toolName);
    }

    /**
     * Classify a bash tool call.
     *
     *   1. Extract command string from arguments
     *   2. Classify the whole command — if allow, allow
     *   3. HardBlock → block; the allowlist never applies to it
     *   4. Classify what is left outside the allowlisted commands — if allow, allow
     *   5. Otherwise → flagged with the decision for the whole command, whose
     *      match offsets refer to the exact input
     *
     * @param array<string, mixed> $arguments
     */
    private function classifyBash(array $arguments, SafeGuardPolicy $policy): SafeGuardDecision
    {
        $command = (string) ($arguments['command'] ?? '');

        if ('' === $command) {
            return SafeGuardDecision::allow($this->bashToolName);
        }

        $decision = $this->commandMatcher->classify(
            command: $command,
            dangerousCommandPatterns: $policy->dangerousCommandPatterns,
        );

        if (!$decision->isAllowed() && SafeGuardDecisionKind::HardBlock !== $decision->kind && [] !== $policy->allowCommandPatterns) {
            $remaining = $this->commandMatcher->classify(
                command: $this->commandMatcher->withoutAllowedCommands($policy->allowCommandPatterns, $command),
                dangerousCommandPatterns: $policy->dangerousCommandPatterns,
            );
            if ($remaining->isAllowed()) {
                $decision = $remaining;
            }
        }

        if ($decision->isAllowed()) {
            return SafeGuardDecision::allow($this->bashToolName);
        }

        // Carry forward the command matcher's decision, but ensure toolName is set
        return SafeGuardDecision::block(
            kind: $decision->kind,
            reason: $decision->reason,
            toolName: $this->bashToolName,
            triggerInput: $decision->triggerInput,
            matchSpans: $decision->matchSpans,
        );
    }

    /**
     * Classify a write/edit tool call.
     *
     * Flow mirrors Pi's safe-guard.ts write/edit handler:
     *   1. Extract path, strip leading @
     *   2. If inside CWD → allow
     *   3. If in write path allowlist → allow
     *   4. Otherwise → flagged (WriteOutsideCwd)
     *
     * @param array<string, mixed> $arguments
     */
    private function classifyWrite(
        array $arguments,
        string $cwd,
        SafeGuardPolicy $policy,
    ): SafeGuardDecision {
        $rawPath = (string) ($arguments['path'] ?? '');

        // Strip leading @ (editor-style file references like @src/foo.php)
        if (str_starts_with($rawPath, '@')) {
            $rawPath = substr($rawPath, 1);
        }

        if ('' === $rawPath) {
            return SafeGuardDecision::allow($this->writeToolName);
        }

        // Inside CWD → always allowed
        if ($this->pathMatcher->isInsideCwd($cwd, $rawPath)) {
            return SafeGuardDecision::allow($this->writeToolName);
        }

        // Check path allowlist
        if ($this->pathMatcher->isPathInList($policy->allowWriteOutsideCwd, $rawPath)) {
            return SafeGuardDecision::allow($this->writeToolName);
        }

        return SafeGuardDecision::block(
            kind: SafeGuardDecisionKind::WriteOutsideCwd,
            reason: \sprintf('Write outside working directory: %s', $rawPath),
            toolName: $this->writeToolName,
            triggerInput: $rawPath,
        );
    }

    /**
     * Classify a read tool call.
     *
     * Flow mirrors Pi's safe-guard.ts read handler:
     *   1. Extract path, strip leading @
     *   2. If not protected → allow
     *   3. Otherwise → flagged (ProtectedRead)
     *
     * @param array<string, mixed> $arguments
     */
    private function classifyRead(
        array $arguments,
        string $cwd,
        SafeGuardPolicy $policy,
    ): SafeGuardDecision {
        $rawPath = (string) ($arguments['path'] ?? '');

        // Strip leading @
        if (str_starts_with($rawPath, '@')) {
            $rawPath = substr($rawPath, 1);
        }

        if ('' === $rawPath) {
            return SafeGuardDecision::allow($this->readToolName);
        }

        if (!$this->pathMatcher->isProtectedReadPath($policy, $rawPath)) {
            return SafeGuardDecision::allow($this->readToolName);
        }

        return SafeGuardDecision::block(
            kind: SafeGuardDecisionKind::ProtectedRead,
            reason: \sprintf('Protected file — may contain secrets: %s', $rawPath),
            toolName: $this->readToolName,
            triggerInput: $rawPath,
        );
    }
}

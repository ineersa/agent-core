<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension\Builtin\SafeGuard\Classifier;

use Ineersa\CodingAgent\Extension\Builtin\SafeGuard\Policy\SafeGuardDecision;
use Ineersa\CodingAgent\Extension\Builtin\SafeGuard\Policy\SafeGuardDecisionKind;

use function Symfony\Component\String\u;

/**
 * Faithful PHP port of Pi's classify.ts bash command classification.
 *
 * Returns SafeGuardDecision directly (BashClassification is eliminated).
 *
 * Classification order (mirrors Pi). SafeGuardClassifier applies the allowlist,
 * which can exempt everything but the hard block:
 *   1. Hard block: sudo (never allowlisted)
 *   2. Built-in destructive
 *   3. Built-in dangerous git
 *   4. Sensitive info exposure
 *   5. User-defined custom dangerous patterns
 *   6. Allow
 */
final class SafeGuardCommandMatcher
{
    /**
     * Hard-block: sudo is never negotiable. Mirrors Pi's SUDO_RE.
     */
    private const SUDO_PATTERN = '/\bsudo\b/';

    /**
     * Destructive command patterns. Mirrors Pi's DESTRUCTIVE_RES.
     *
     * @var list<string>
     */
    private const DESTRUCTIVE_PATTERNS = [
        '/\brm\b/',
        '/\brmdir\b/',
        '/\bgit\s+clean\b/',
        '/\bgit\s+reset\b.*--hard/',
        '/\bgit\s+checkout\b.*--\s*\.\s*$/',
        '/\bmkfs\b/',
        '/\bdd\s+if=/',
        '/\bchmod\s+[0-7]{3,4}\b/',
        '/\bchown\s+-[rR]\b/',
        '/\bmv\b.*\/dev\/null/',
    ];

    /**
     * Dangerous git command patterns. Mirrors Pi's DANGEROUS_GIT_RES.
     *
     * @var list<string>
     */
    private const DANGEROUS_GIT_PATTERNS = [
        '/\bgit\s+push\b.*(-f\b|--force\b)/',
        '/\bgit\s+branch\s+-[dD]\b/',
        '/\bgit\s+tag\s+-d\b/',
        '/\bgit\s+rebase\b/',
        '/\bgit\s+reflog\s+expire/',
    ];

    /**
     * Sensitive info exposure patterns. Mirrors Pi's SENSITIVE_INFO_RES.
     *
     * @var list<string>
     */
    private const SENSITIVE_INFO_PATTERNS = [
        '/^\s*env\b/',
        '/^\s*printenv\b/',
        '/\benv\s*\|/',
        '/\bprintenv\s*\|/',
    ];

    /**
     * What ends one command of a command line: ; & && | || newlines,
     * parentheses, and command, process and function substitution. The last one,
     * ${ command; }, differs from a variable by the whitespace after the brace.
     */
    private const SEPARATOR_PATTERN = '/([$<>]?\(|\$\{(?=\s)|[;&|)`\n])/';

    /**
     * Classify a bash command. Mirrors Pi's classifyBash().
     *
     * @param list<string> $dangerousCommandPatterns User-defined dangerous substrings from policy
     */
    public function classify(string $command, array $dangerousCommandPatterns = []): SafeGuardDecision
    {
        // 1. Hard block: sudo — never allowlisted, never asked
        if ([] !== $spans = $this->matchSpans($command, [self::SUDO_PATTERN])) {
            return SafeGuardDecision::block(
                kind: SafeGuardDecisionKind::HardBlock,
                reason: 'sudo commands are not allowed',
                toolName: '',
                triggerInput: $command,
                matchSpans: $spans,
            );
        }

        // 2. Built-in destructive patterns
        if ([] !== $spans = $this->matchSpans($command, self::DESTRUCTIVE_PATTERNS)) {
            return SafeGuardDecision::block(
                kind: SafeGuardDecisionKind::Destructive,
                reason: 'Destructive command',
                toolName: '',
                triggerInput: $command,
                matchSpans: $spans,
            );
        }

        // 3. Built-in dangerous git patterns
        if ([] !== $spans = $this->matchSpans($command, self::DANGEROUS_GIT_PATTERNS)) {
            return SafeGuardDecision::block(
                kind: SafeGuardDecisionKind::DangerousGit,
                reason: 'Dangerous git operation',
                toolName: '',
                triggerInput: $command,
                matchSpans: $spans,
            );
        }

        // 4. Sensitive info exposure (env, printenv)
        if ([] !== $spans = $this->matchSpans($command, self::SENSITIVE_INFO_PATTERNS)) {
            return SafeGuardDecision::block(
                kind: SafeGuardDecisionKind::SensitiveInfo,
                reason: 'Exposes environment variables',
                toolName: '',
                triggerInput: $command,
                matchSpans: $spans,
            );
        }

        // 5. User-defined dangerous patterns remain normalized substring rules,
        // not regex rules, so they carry the exact input without regex spans.
        $normalized = $this->normalizeCommand($command);
        foreach ($dangerousCommandPatterns as $pattern) {
            $normalizedPattern = $this->normalizeCommand($pattern);
            if ('' === $normalizedPattern || u($normalized)->containsAny($normalizedPattern)) {
                return SafeGuardDecision::block(
                    kind: SafeGuardDecisionKind::CustomDangerous,
                    reason: 'Matched custom dangerous pattern',
                    toolName: '',
                    triggerInput: $command,
                );
            }
        }

        return SafeGuardDecision::allow('');
    }

    /**
     * Return the command with every part that a qualifying allowlist entry
     * touches replaced by a separator, so that only the rest is left to classify.
     *
     * Parts are what lies between separators; separators inside quotes split as
     * well, which can only lead to an additional prompt. Entries match as
     * normalized literal prefixes at the start of a part (leading whitespace
     * allowed); the space inside an entry never matches a newline, because a
     * newline separates commands. An entry containing separators can still cover
     * the following parts once it begins at a part start. An empty entry exempts nothing.
     *
     * @param list<string> $allowCommandPatterns
     */
    public function withoutAllowedCommands(array $allowCommandPatterns, string $command): string
    {
        $parts = preg_split(self::SEPARATOR_PATTERN, $command, flags: \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_OFFSET_CAPTURE);
        if (false === $parts) {
            return $command;
        }

        $commandStarts = [];
        foreach ($parts as $index => [$text, $start]) {
            if (0 === $index % 2 && 1 === preg_match('/^\s*(?=\S)/u', $text, $leading)) {
                $commandStarts[$start + \strlen($leading[0])] = true;
            }
        }

        $occurrences = [];
        foreach ($allowCommandPatterns as $pattern) {
            $regex = $this->allowPatternRegex($pattern);
            if (null === $regex || false === preg_match_all($regex, $command, $matches, \PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($matches[1] as [$match, $offset]) {
                if (isset($commandStarts[$offset])) {
                    $occurrences[] = [$offset, $offset + \strlen($match)];
                }
            }
        }

        $remaining = '';
        foreach ($parts as $index => [$text, $start]) {
            $end = $start + \strlen($text);
            // Odd entries are the captured separators; they always stay.
            $exempt = 0 === $index % 2
                && array_any($occurrences, static fn (array $occurrence): bool => $occurrence[0] < $end && $occurrence[1] > $start);
            // A separator, not whitespace: the text around the removed part must
            // neither join nor move to the start of the command.
            $remaining .= $exempt ? ';' : $text;
        }

        return $remaining;
    }

    /**
     * The lookahead also finds occurrences that overlap.
     */
    private function allowPatternRegex(string $pattern): ?string
    {
        $pattern = u($pattern)->trim()->toString();
        if ('' === $pattern) {
            return null;
        }

        $tokens = preg_split('/(\s+)/u', $pattern, flags: \PREG_SPLIT_DELIM_CAPTURE);
        if (false === $tokens) {
            return null;
        }

        $regex = '';
        foreach ($tokens as $index => $token) {
            $regex .= match (true) {
                0 === $index % 2 => preg_quote($token, '/'),
                str_contains($token, "\n") => '\s*\n\s*',
                default => '[^\S\n]+',
            };
        }

        return '/(?=('.$regex.'))/iu';
    }

    /**
     * Return all regex matches, including repeats and matches from every rule
     * in the selected decision category. Offsets are byte offsets into the
     * exact command, which keeps slicing deterministic for UTF-8 input.
     *
     * @param list<string> $patterns
     *
     * @return list<array{start: int, length: int}>
     */
    private function matchSpans(string $command, array $patterns): array
    {
        $spans = [];

        foreach ($patterns as $pattern) {
            $matches = [];
            if (false === preg_match_all($pattern, $command, $matches, \PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($matches[0] as [$match, $offset]) {
                if ('' !== $match) {
                    $spans[] = ['start' => $offset, 'length' => \strlen($match)];
                }
            }
        }

        usort($spans, static fn (array $left, array $right): int => [$left['start'], $left['length']] <=> [$right['start'], $right['length']]);

        $merged = [];
        foreach ($spans as $span) {
            $last = array_key_last($merged);
            if (null === $last || $span['start'] > $merged[$last]['start'] + $merged[$last]['length']) {
                $merged[] = $span;
                continue;
            }

            $merged[$last]['length'] = max(
                $merged[$last]['length'],
                $span['start'] + $span['length'] - $merged[$last]['start'],
            );
        }

        return $merged;
    }

    /**
     * Normalize a command: lowercase, collapse whitespace.
     *
     * Mirrors Pi's normalize() helper.
     */
    private function normalizeCommand(string $command): string
    {
        return u($command)
            ->replaceMatches('/\s+/', ' ')
            ->trim()
            ->lower()
            ->toString();
    }
}

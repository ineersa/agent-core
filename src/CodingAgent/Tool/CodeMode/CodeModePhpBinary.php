<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\CodeMode;

use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\CodeModeConfig;
use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\ExecutableFinder;

/**
 * The PHP CLI that runs code_mode scripts, and the effective code mode setting.
 *
 * A source or PHAR install runs scripts with the interpreter that runs Hatfield.
 * A fused binary has no separate interpreter, so scripts need `php` on PATH.
 * Without one, code mode stays off: the normal tool surface is kept and a
 * warning is logged, instead of advertising a tool that cannot run.
 */
final class CodeModePhpBinary
{
    private ?string $path = null;

    private bool $resolved = false;

    public function __construct(
        private readonly AppExecutableLocator $locator,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function path(): ?string
    {
        if (!$this->resolved) {
            $this->resolved = true;
            $command = $this->locator->command();
            $this->path = \count($command) >= 2 && '' !== $command[0]
                ? $command[0]
                : (new ExecutableFinder())->find('php');
        }

        return $this->path;
    }

    /**
     * DI factory for {@see CodeModeConfig}: the settings value, turned off when
     * code mode is enabled but no PHP CLI can run its scripts.
     */
    public function effectiveConfig(AppConfig $appConfig): CodeModeConfig
    {
        $configured = $appConfig->tools->codeMode;
        if (!$configured->enabled || null !== $this->path()) {
            return $configured;
        }
        $this->logger->warning('code_mode is enabled but no PHP CLI is available; keeping the normal tool surface', [
            'component' => 'code_mode',
            'event_type' => 'code_mode.php_unavailable',
        ]);

        return new CodeModeConfig(enabled: false);
    }

    /** Whether settings enable code mode but no PHP CLI can run it. */
    public function unavailableWhileEnabled(AppConfig $appConfig): bool
    {
        return $appConfig->tools->codeMode->enabled && null === $this->path();
    }
}

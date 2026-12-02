<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Exec;

use Ineersa\Hatfield\ExtensionApi\Exec\ExecInterface;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecOptionsDTO;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecResultDTO;
use Ineersa\HatfieldExt\TaskWorkflow\Tool\InvocationControl;

/** Foreign checkout discovery must never use target cwd for executable lookup. */
final readonly class TaskProjectExecutor implements ExecInterface
{
    public function __construct(private ExecInterface $exec, private string $callerRoot, private ?InvocationControl $control = null)
    {
    }

    public function exec(string $command, array $args = [], ?ExecOptionsDTO $options = null): ExecResultDTO
    {
        if (null !== $this->control?->interrupted()) {
            throw new \RuntimeException('Target project operation interrupted before execution.');
        }
        if ('git' === $command) {
            // ExecInterface exposes string overrides, not environment unsets. Refuse
            // inherited repository overrides rather than discover the wrong board.
            foreach (['GIT_DIR', 'GIT_WORK_TREE', 'GIT_COMMON_DIR', 'GIT_CONFIG', 'GIT_CONFIG_COUNT', 'GIT_CONFIG_PARAMETERS'] as $variable) {
                if ('' !== (string) getenv($variable) || '' !== (string) ($_ENV[$variable] ?? '') || '' !== (string) ($_SERVER[$variable] ?? '')) {
                    throw new \RuntimeException('Unset '.$variable.' before cross-project task discovery.');
                }
            }
            $args = ['-C', $options->cwd ?? $this->callerRoot, ...$args];
        }

        return $this->exec->exec($command, $args, new ExecOptionsDTO(
            cwd: $this->callerRoot,
            timeout: $this->control?->remainingTimeoutSeconds($options->timeout ?? 120.0) ?? $options?->timeout,
            env: 'git' === $command ? [...($options->env ?? []), 'LC_ALL' => 'C'] : ($options->env ?? []),
            cancellationToken: $this->control->cancellationToken ?? $options?->cancellationToken,
        ));
    }
}

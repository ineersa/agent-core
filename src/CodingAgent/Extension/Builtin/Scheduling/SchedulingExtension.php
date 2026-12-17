<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension\Builtin\Scheduling;

use Ineersa\CodingAgent\Extension\Builtin\Scheduling\DTO\SessionScheduleDTO;
use Ineersa\Hatfield\ExtensionApi\Agent\ExtensionAgentJobHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Command\CommandDefinitionDTO;
use Ineersa\Hatfield\ExtensionApi\ConfigurableExtensionInterface;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionStartHookContextDTO;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionStartHookInterface;
use Ineersa\Hatfield\ExtensionApi\Scheduler\RecurringJobDTO;
use Ineersa\Hatfield\ExtensionApi\Scheduler\RecurringJobSourceInterface;
use Ineersa\Hatfield\ExtensionApi\Session\OwnerNotificationDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ContextualExtensionToolHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolInvocationContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolInvocationRequestDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;
use Ineersa\Hatfield\ExtensionApi\Tui\TuiExtensionContextInterface;
use Ineersa\Hatfield\ExtensionApi\Tui\TuiExtensionInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validation;

/** Optional, live-controller recurring work using public host capabilities. */
final class SchedulingExtension implements ConfigurableExtensionInterface, TuiExtensionInterface, ContextualExtensionToolHandlerInterface, AfterSessionStartHookInterface, RecurringJobSourceInterface, ExtensionAgentJobHandlerInterface
{
    private const string HANDLER = 'scheduling.execute';
    private SessionScheduleRepository $schedules;
    private SchedulePicker $picker;

    public function __invoke(array $arguments, ToolInvocationContextDTO $context): mixed
    {
        $validator = Validation::createValidator();
        $violations = $validator->validate($arguments, new Assert\Collection([
            'action' => [new Assert\NotBlank(), new Assert\Choice(choices: ['create', 'list', 'cancel'])],
            'tool' => new Assert\Optional(new Assert\Choice(choices: ['bash'])),
            'arguments' => new Assert\Optional(new Assert\Sequentially([
                new Assert\NotNull(),
                new Assert\Type('array'),
                new Assert\Callback(static function (array $input, ExecutionContextInterface $context): void {
                    if ([] !== $input && array_is_list($input)) {
                        $context->buildViolation('Expected an arguments object.')->addViolation();
                    }
                    if (true === ($input['backgrounded'] ?? false)) {
                        $context->buildViolation('Scheduled work cannot detach.')->atPath('[backgrounded]')->addViolation();
                    }
                }),
            ])),
            'every' => new Assert\Optional(new Assert\Sequentially([new Assert\Type('string'), new Assert\NotBlank(normalizer: 'trim')])),
            'for_seconds' => new Assert\Optional(new Assert\Sequentially([new Assert\Type('integer'), new Assert\Positive()])),
            'id' => new Assert\Optional(new Assert\Sequentially([new Assert\Type('string'), new Assert\NotBlank(normalizer: 'trim')])),
        ]));
        if (0 !== $violations->count()) {
            throw new ValidationFailedException($arguments, $violations);
        }
        $action = $arguments['action'];
        $required = match ($action) {
            'create' => ['tool', 'every'],
            'cancel' => ['id'],
            default => [],
        };
        foreach ($required as $field) {
            $violations->addAll($validator->startContext()->atPath('['.$field.']')->validate($arguments[$field] ?? null, new Assert\NotBlank())->getViolations());
        }
        if (0 !== $violations->count()) {
            throw new ValidationFailedException($arguments, $violations);
        }
        $controllerId = $this->schedules->controllerId($context->runId);
        if (null === $controllerId) {
            throw new \RuntimeException('Scheduling requires a live main controller.');
        }
        if ('cancel' === $action) {
            $this->schedules->cancel($context->runId, $arguments['id']);
        } elseif ('create' === $action) {
            $tool = $arguments['tool'] ?? null;
            $input = $arguments['arguments'] ?? [];
            // A compact interval stands for its long form, which is what is stored, so timing, persistence and display all match it.
            $every = self::expandCompactInterval($arguments['every']);
            $lifetime = $arguments['for_seconds'] ?? null;
            $now = new \DateTimeImmutable();
            $definition = new SessionScheduleDTO(bin2hex(random_bytes(16)), $context->runId, $controllerId, $tool, $input, $every, $now, null === $lifetime ? null : $now->modify('+'.$lifetime.' seconds'));
            try {
                $this->schedules->recurring($definition)->getTrigger()->getNextRunDate($now);
            } catch (\InvalidArgumentException $exception) {
                $violations = $validator->startContext()->atPath('[every]')->validate(false, new Assert\IsTrue(message: $exception->getMessage()))->getViolations();
                throw new ValidationFailedException($arguments, $violations);
            }
            $this->schedules->save($definition);
        }

        return ['schedules' => array_values(array_map(fn (SessionScheduleDTO $row): array => [
            'id' => $row->id, 'tool' => $row->tool, 'arguments' => $row->arguments, 'every' => $row->every,
            'next' => $this->schedules->recurring($row)->getTrigger()->getNextRunDate(new \DateTimeImmutable())?->format(\DateTimeInterface::ATOM),
            'expires_at' => $row->expiresAt?->format(\DateTimeInterface::ATOM),
        ], $this->schedules->all($context->runId)))];
    }

    public function getConfiguration(): ConfigurationInterface
    {
        return new SchedulingConfiguration();
    }

    public function register(ExtensionApiInterface $api): void
    {
        $path = $api->getCwd().'/.hatfield/cache';
        $this->schedules = new SessionScheduleRepository(new FilesystemAdapter('session-schedules', 0, $path), new LockFactory(new FlockStore()));
        $this->picker = new SchedulePicker($this->schedules, $api->session());
        $api->registerTool(new ToolRegistrationDTO(
            name: 'schedule',
            description: 'Create, list or cancel recurring work in this live main session. The first run is immediately eligible; next identifies the next recurring occurrence. Every execution reports its result. Cancellation stops future runs only. Scheduled work cannot background, request human input or perform approval-required actions. Schedules end when Hatfield closes.',
            parametersJsonSchema: ['type' => 'object', 'properties' => [
                'action' => ['type' => 'string', 'enum' => ['create', 'list', 'cancel']],
                'tool' => ['type' => 'string', 'enum' => ['bash'], 'description' => 'Execution tool; required for create.'],
                'arguments' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'Execution arguments for create. Default {}.'],
                'every' => ['type' => 'string', 'description' => 'Duration: human-readable (5 minutes), ISO 8601 (PT5M) or compact (5m, 30s, 2h); required for create.'],
                'for_seconds' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Schedule lifetime in seconds, for create.'],
                'id' => ['type' => 'string', 'description' => 'Schedule ID; required for cancel.'],
            ], 'required' => ['action'], 'additionalProperties' => false],
            handler: $this,
            promptSummary: 'schedule action [tool] [arguments] [every] [for_seconds] [id] — create, list, or cancel recurring work',
            mainOnly: true,
        ));
        $api->registerCommand(new CommandDefinitionDTO('schedule', [], 'List and cancel recurring work', '/schedule', false), $this->picker);
        $api->registerSessionStartHook($this);
        $api->registerExtensionAgentJobHandler(self::HANDLER, $this);
        $api->registerRecurringJobSource('scheduling', $this);
    }

    public function registerTui(TuiExtensionContextInterface $context): void
    {
        $this->picker->wire($context);
    }

    public function onAfterSessionStart(AfterSessionStartHookContextDTO $context): void
    {
        $this->schedules->activate($context->runId);
        $this->schedules->clear($context->runId);
    }

    public function jobs(string $runId): iterable
    {
        foreach ($this->schedules->all($runId) as $definition) {
            yield new RecurringJobDTO($definition->id, self::HANDLER, ['run_id' => $runId, 'id' => $definition->id, 'controller_id' => $definition->controllerId], $definition->every, $definition->createdAt, $definition->expiresAt);
        }
    }

    public function handle(ExtensionApiInterface $api, array $payload, ?string $jobId, ?string $correlationId): void
    {
        $runId = $payload['run_id'] ?? '';
        $definition = $this->schedules->all($runId)[$payload['id'] ?? ''] ?? null;
        if (null === $definition || $definition->controllerId !== ($payload['controller_id'] ?? null) || (null !== $definition->expiresAt && $definition->expiresAt <= new \DateTimeImmutable())) {
            return;
        }
        $result = $api->tools()->invoke(new ToolInvocationRequestDTO($runId, $jobId ?? bin2hex(random_bytes(16)), $definition->tool, $definition->arguments, true));
        // Like a model tool result: text first, structured JSON only without text.
        $text = '' !== $result->text || null === $result->structuredContent
            ? $result->text
            : json_encode([] === $result->structuredContent ? new \stdClass() : $result->structuredContent, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR);
        $api->notifyOwner(new OwnerNotificationDTO($runId, 'schedule:'.$result->invocationId, \sprintf("Scheduled %s result [%s]:\n%s", $definition->tool, $definition->id, $text), $result->cancelled));
    }

    /** `30s`, `1m` and `2h` become `30 seconds`, `1 minute` and `2 hours`; anything else is returned unchanged for the interval parser to accept or reject. */
    private static function expandCompactInterval(string $every): string
    {
        if (1 === preg_match('/^(\d+)([smh])$/D', $every, $match)) {
            return $match[1].' '.['s' => 'second', 'm' => 'minute', 'h' => 'hour'][$match[2]].('1' === $match[1] ? '' : 's');
        }

        return $every;
    }
}

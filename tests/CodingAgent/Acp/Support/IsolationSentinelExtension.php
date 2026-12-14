<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Support;

use Ineersa\Hatfield\ExtensionApi\Agent\AgentCallRequestDTO;
use Ineersa\Hatfield\ExtensionApi\DTO\AfterSessionDeletedHookContextDTO;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionDeletedHookInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionStartHookContextDTO;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionStartHookInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterTurnCommitHookContextDTO;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterTurnCommitHookInterface;
use Ineersa\Hatfield\ExtensionApi\Prompt\PromptContributorInterface;
use Ineersa\Hatfield\ExtensionApi\Session\Event\SessionSelectedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * An extension that adds what an extension can add to a session, each part marked with a sentinel: a prompt
 * contributor, a skill, an after-turn hook that makes a model request about the run, a session-start hook, a deletion
 * hook and, in the process of the ACP agent, a listener of the session events. Each leaves a trace a test can read: the sentinel in a
 * provider request, or a file in the project named after the session.
 */
final class IsolationSentinelExtension implements HatfieldExtensionInterface, PromptContributorInterface, AfterTurnCommitHookInterface, AfterSessionStartHookInterface, AfterSessionDeletedHookInterface, EventSubscriberInterface
{
    public const string CONTRIBUTOR = 'SENTINEL-EXTENSION-CONTRIBUTOR';
    public const string SKILL_DIRECTORY = 'sentinel-extension-skill';
    public const string HOOK_INPUT = 'SENTINEL-EXTENSION-AFTER-TURN for run ';

    private ExtensionApiInterface $api;

    public static function getSubscribedEvents(): array
    {
        return [SessionSelectedEvent::class => 'onSessionSelected'];
    }

    public function register(ExtensionApiInterface $api): void
    {
        $this->api = $api;
        $api->registerPromptContributor($this);
        $api->registerSkill($api->getCwd().'/'.self::SKILL_DIRECTORY);
        $api->registerAfterTurnCommitHook($this);
        $api->registerSessionStartHook($this);
        $api->registerSessionDeletedHook($this);
    }

    public function contribute(): string
    {
        return self::CONTRIBUTOR;
    }

    public function onAfterTurnCommit(AfterTurnCommitHookContextDTO $context): void
    {
        // A model request about the run: the provider records it, with the id of the run.
        $this->api->agent()->run(new AgentCallRequestDTO(
            model: 'llama_cpp_test/test',
            sessionId: $context->runId,
            instructions: 'SENTINEL-EXTENSION-INSTRUCTIONS',
            input: self::HOOK_INPUT.$context->runId,
        ));
    }

    public function onAfterSessionStart(AfterSessionStartHookContextDTO $context): void
    {
        self::mark($this->api->getCwd(), 'session-start', $context->runId);
    }

    public function onAfterSessionDeleted(AfterSessionDeletedHookContextDTO $context): void
    {
        self::mark($this->api->getCwd(), 'deleted', $context->runId);
    }

    public function onSessionSelected(SessionSelectedEvent $event): void
    {
        self::mark($this->api->getCwd(), 'selected', $event->sessionId);
    }

    /** The file whose presence says that the extension saw the session at that point. */
    public static function markerPath(string $project, string $what, string $sessionId): string
    {
        return $project.'/sentinel-extension-'.$what.'-'.$sessionId;
    }

    private static function mark(string $project, string $what, string $sessionId): void
    {
        file_put_contents(self::markerPath($project, $what, $sessionId), $sessionId);
    }
}

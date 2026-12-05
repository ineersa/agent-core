<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\Tui\Layout\InputPriority;
use Ineersa\Tui\Picker\PickerListLabelFormatter;
use Ineersa\Tui\Picker\PickerOverlay;
use Ineersa\Tui\Runtime\TuiRuntimeContext;
use Ineersa\Tui\Widget\SelectListKeybindings;
use Symfony\Component\Tui\Event\InputEvent;
use Symfony\Component\Tui\Event\SelectEvent;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Widget\SelectListWidget;
use Symfony\Component\Tui\Widget\TextWidget;

final readonly class BackgroundBashInputListener implements TuiListenerRegistrar
{
    public function register(TuiRuntimeContext $context): void
    {
        $overlay = new PickerOverlay();
        $close = static function () use ($overlay, $context): void {
            $overlay->close();
            $context->tui->setFocus($context->screen->editorWidget());
        };
        $context->tui->addListener(static function (InputEvent $event) use ($context, $overlay, $close): void {
            if ($context->sessionServices->questionCoordinator->actionRequired() || $context->sessionServices->questionController->isOpen()) {
                $overlay->close();

                return;
            }
            $parser = $context->screen->editorWidget()->getKeybindings()->getParser();
            $data = $event->getData();
            if ($overlay->isOpen() && $context->screen->editorWidget()->getKeybindings()->matches($data, 'toggle_subagent_live')) {
                $close();

                return;
            }
            if ($overlay->isOpen() && $context->tui->getFocus() !== $overlay->listWidget()) {
                $overlay->close();
            }
            if ($parser->isKeyRelease($data) || !$parser->matches($data, Key::ctrl('b'))) {
                return;
            }

            if ($overlay->isOpen()) {
                if ($context->tui->getFocus() !== $overlay->listWidget()) {
                    return;
                }

                $event->stopPropagation();
                $overlay->listWidget()?->handleInput("\r");

                return;
            }
            if ($context->screen->hasInputOverlay() || $context->tui->getFocus() !== $context->screen->editorWidget()) {
                return;
            }

            $runId = $context->state->visibleQuestionOwnerRunId();
            $candidates = [];
            foreach ($context->client->foregroundBash($runId) as $candidate) {
                $candidates[] = [
                    'label' => \sprintf('Bash %s (PID %d)', $candidate->toolCallId, $candidate->pid),
                    'command' => new UserCommand(UserCommandTypeEnum::BackgroundBash, payload: ['record_id' => $candidate->id, 'tool_call_id' => $candidate->toolCallId]),
                ];
            }
            foreach ($context->client->foregroundChildren($runId) as $candidate) {
                $candidates[] = [
                    'label' => $candidate->label,
                    'command' => new UserCommand(UserCommandTypeEnum::BackgroundChild, payload: ['lifecycle_id' => $candidate->lifecycleId, 'tool_call_id' => $candidate->toolCallId]),
                ];
            }
            foreach ($context->client->backgroundWork($runId)->codeMode as $candidate) {
                $candidates[] = ['label' => $candidate->label, 'command' => new UserCommand(UserCommandTypeEnum::BackgroundCodeMode, payload: ['deferred_id' => $candidate->lifecycleId, 'tool_call_id' => $candidate->toolCallId])];
            }
            if ([] === $candidates) {
                return;
            }
            $event->stopPropagation();
            $choose = static function (int $index) use ($context, $runId, $candidates, $overlay, $close): void {
                if ($context->sessionServices->questionCoordinator->actionRequired() || $context->sessionServices->questionController->isOpen()
                    || ($overlay->isOpen() && $context->tui->getFocus() !== $overlay->listWidget())) {
                    return;
                }
                $candidate = $candidates[$index];
                $close();
                if ($context->state->visibleQuestionOwnerRunId() !== $runId) {
                    return;
                }
                $context->client->send($runId, $candidate['command']);
            };
            if (1 === \count($candidates)) {
                $choose(0);

                return;
            }

            $items = [];
            foreach ($candidates as $index => $option) {
                $items[] = ['label' => $option['label'], 'value' => (string) $index];
            }
            $items = PickerListLabelFormatter::formatItems($items, $context->tui->getTerminal()->getColumns());
            $list = new SelectListWidget(items: $items, maxVisible: SelectListKeybindings::MAX_VISIBLE);
            $list->onSelect(static function (SelectEvent $event) use ($choose): void {
                $choose((int) $event->getItem()['value']);
            });
            $list->onCancel($close);
            $overlay->mount($context->tui, $context->screen, $list, new TextWidget(text: 'Background invocation: select a tool, Enter or Ctrl+B confirms, Esc cancels'));
        }, priority: InputPriority::COMPLETION_SUBAGENT + 1);
    }
}

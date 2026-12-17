<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension\Builtin\Scheduling;

use Ineersa\Hatfield\ExtensionApi\Command\CommandContextInterface;
use Ineersa\Hatfield\ExtensionApi\Command\ExtensionCommandHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Session\SessionContextInterface;
use Ineersa\Hatfield\ExtensionApi\Tui\TuiExtensionContextInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Event\SelectEvent;
use Symfony\Component\Tui\Event\SelectionChangeEvent;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\SelectListWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\Tui\Widget\Util\StringUtils;

final class SchedulePicker implements ExtensionCommandHandlerInterface
{
    private ?TuiExtensionContextInterface $tui = null;
    private ?ContainerWidget $overlay = null;
    private ?string $pending = null;

    public function __construct(private readonly SessionScheduleRepository $schedules, private readonly SessionContextInterface $session)
    {
    }

    public function wire(TuiExtensionContextInterface $context): void
    {
        $this->tui = $context;
    }

    public function handle(string $args, CommandContextInterface $context): void
    {
        $tui = $this->tui;
        if (null === $tui || null !== $this->overlay) {
            return;
        }
        $runId = $this->session->getSessionId();
        $zone = \IntlTimeZone::createDefault()->toDateTimeZone();
        $now = Clock::get()->now()->setTimezone($zone);
        $local = static function (\DateTimeImmutable $time) use ($zone, $now): string {
            $time = $time->setTimezone($zone);

            return $time->format($now->format('Y-m-d') === $time->format('Y-m-d') ? 'H:i:s' : 'Y-m-d H:i:s');
        };
        $items = $details = [];
        foreach ($this->schedules->all($runId) as $row) {
            if (null !== $row->expiresAt && $row->expiresAt <= $now) {
                continue;
            }
            $command = $row->arguments['command'] ?? '';
            $command = self::plain(\is_string($command) ? $command : '');
            $next = $this->schedules->recurring($row)->getTrigger()->getNextRunDate($now);
            $time = null === $next ? 'No repeat' : $local($next);
            $label = $time.'  '.('' === $command ? $row->tool : $command);
            $items[] = ['value' => $row->id, 'label' => AnsiUtils::truncateToWidth($label, 38, '…')];
            $until = null === $row->expiresAt ? 'session close' : $local($row->expiresAt);
            $details[$row->id] = '$ '.self::preview($command)."\n"
                .$tui->formatMuted('Every '.self::plain($row->every).' · until '.$until.' · #'.substr($row->id, 0, 8));
        }
        if ([] === $items) {
            $context->notify('No schedules in this live session.');

            return;
        }
        $title = 'Schedules · next runs as of '.$now->format('H:i:s');
        $header = new TextWidget($title);
        $list = new SelectListWidget(items: $items, maxVisible: 6);
        $detail = new TextWidget($details[$items[0]['value']]);
        $controls = $tui->formatMuted('↑↓ Inspect   Enter Cancel…   Esc Close');
        $hint = new TextWidget($controls);
        $close = function () use ($tui): void {
            if (null !== $this->overlay) {
                $tui->removeOverlay($this->overlay);
                $this->overlay = null;
                $this->pending = null;
            }
            $tui->requestRender();
        };
        $list->onSelectionChange(function (SelectionChangeEvent $event) use ($details, $detail): void {
            if (null === $this->pending) {
                $detail->setText($details[$event->getValue()]);
            }
        });
        $restore = function () use ($list, $items, $header, $title, $hint, $controls): void {
            $index = array_search($this->pending, array_column($items, 'value'), true);
            $this->pending = null;
            $list->setItems($items)->setSelectedIndex((int) $index);
            $header->setText($title);
            $hint->setText($controls);
        };
        $list->onCancel(function () use ($restore, $close): void {
            null === $this->pending ? $close() : $restore();
        });
        $list->onSelect(function (SelectEvent $event) use ($runId, $tui, $list, $header, $hint, $restore, $close): void {
            if ($this->session->getSessionId() !== $runId) {
                $close();

                return;
            }
            if (null === $this->pending) {
                $this->pending = $event->getValue();
                $header->setText('Cancel future runs? Running work continues.');
                $hint->setText('');
                $list->setItems([['value' => 'no', 'label' => 'No'], ['value' => 'yes', 'label' => 'Yes']]);

                return;
            }
            if ('yes' !== $event->getValue()) {
                $restore();

                return;
            }
            $id = $this->pending;
            $close();
            $current = $this->schedules->all($runId)[$id] ?? null;
            if (null === $current || (null !== $current->expiresAt && $current->expiresAt <= Clock::get()->now())) {
                $tui->setTransientStatus('scheduling', 'Schedule is no longer active.');
            } else {
                $this->schedules->cancel($runId, $id);
                $tui->setTransientStatus('scheduling', 'Schedule cancelled. Running work is unchanged.');
            }
            $tui->requestRender();
        });
        $this->overlay = (new ContainerWidget())->add($header)->add($list)->add($detail)->add($hint);
        $tui->insertOverlayAfterEditor($this->overlay);
        $tui->setFocus($list);
        $tui->requestRender();
    }

    private static function plain(string $text): string
    {
        return StringUtils::stripControlBytes(StringUtils::sanitizeUtf8(str_replace(["\r", "\n", "\t"], ' ', $text)));
    }

    private static function preview(string $command): string
    {
        $width = AnsiUtils::visibleWidth($command);

        return $width <= 96 ? $command : AnsiUtils::sliceByColumn($command, 0, 60).' … '.AnsiUtils::sliceByColumn($command, $width - 33, 33, strict: true);
    }
}

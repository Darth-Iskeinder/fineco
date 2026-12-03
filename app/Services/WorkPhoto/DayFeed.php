<?php

namespace App\Services\WorkPhoto;

use App\Models\WorkClockSegment;
use App\Models\WorkGapLabel;

/**
 * Как день выглядит на экране: лента по времени, полоса «День по часам», раскладки по клиентам
 * и группам БП. Считает только из уже загруженных отрезков, в базу не ходит.
 *
 * Договорённости (01.12.2026):
 *  - между задачами строка «Не учтено», если пробел от 5 минут, мельче лента зарябит;
 *  - короткие задачи подряд (меньше 2 минут: «Старт» и сразу «Завершить») идут одной строкой
 *    «Быстрые закрытия», на полосе их не рисуем. В Fineco таких большинство;
 *  - таймер, остановленный системой, в ленте с пометкой, на полосе бледный, в раскладки не идёт;
 *  - полоса с 9:00 до 18:00 и шире, если человек начал раньше или закончил позже.
 */
class DayFeed
{
    public const FAST_SECONDS = 120;

    public const GAP_SECONDS = 300;

    private const DAY_FROM_HOUR = 9;

    private const DAY_TO_HOUR = 18;

    /** Сдвиг Бишкека от UTC в этот день: форматировать время без Carbon на каждую строку. */
    private readonly int $offset;

    /**
     * @param array      $pieces   отрезки дня: start, end (метки времени), reason, task (key, name, client, url, group, adhoc)
     * @param int        $dayStart полночь дня по Бишкеку, метка времени
     * @param int[]|null $hours    [с, до] часов для полосы. Экран команды задаёт общий диапазон,
     *                             чтобы часы у всех людей стояли друг под другом
     * @param array      $labels   подписи пробелов (DayPhoto::labels): start, end, label
     * @param array|null $frame    рамка рабочего дня (DayPhoto::frame): пробел от её начала до
     *                             первого старта и от последней остановки до её конца тоже
     *                             показывается и подписывается
     */
    public function __construct(
        private readonly array $pieces,
        private readonly int $dayStart,
        private readonly ?array $hours = null,
        private readonly array $labels = [],
        private readonly ?array $frame = null,
    ) {
        $this->offset = (new \DateTimeZone(DayPhoto::TIMEZONE))->getOffset(new \DateTimeImmutable('@' . $dayStart));
    }

    public function build(): array
    {
        return $this->compute(true);
    }

    /** Только полоса: экрану команды лента и раскладки каждого человека не нужны. */
    public function bar(): array
    {
        return $this->compute(false)['bar'];
    }

    /**
     * Только раскладки по группам и клиентам: неделе и месяцу (этап 3а) лента не нужна.
     * Отрезки могут быть за много дней, время дня здесь не важно.
     */
    public function shares(): array
    {
        $worked = array_filter($this->pieces, fn ($p) => !$this->isStopped($p));

        return [
            'byClient' => $this->share($worked, fn ($p) => ['name' => $p['task']['client'] ?? 'Без клиента', 'color' => null]),
            'byGroup'  => $this->share($worked, fn ($p) => GroupColors::for($p['task']['group'] ?? null)),
        ];
    }

    private function compute(bool $full): array
    {
        $pieces = $this->pieces;
        usort($pieces, fn ($a, $b) => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]);

        // Строка задачи нужна и ленте, и полосе: считаем один раз
        foreach ($pieces as &$p) {
            $p['row'] = $this->taskRow($p);
        }
        unset($p);

        $feed = $this->feed($pieces);

        if (!$full) {
            return ['bar' => $this->drawBar($pieces, $feed)];
        }

        $worked = array_filter($pieces, fn ($p) => !$this->isStopped($p));

        // Подписанные пробелы, кроме обеда, тоже «на что ушло время»: звонки, совещания
        $signed = [];
        foreach ($feed as $row) {
            if ($row['type'] === 'gap' && $row['label'] !== null && !WorkGapLabel::isLunch($row['label'])) {
                $signed[] = ['start' => $row['start'], 'end' => $row['end'], 'name' => $row['labelName']];
            }
        }

        return [
            'feed'     => $feed,
            'bar'      => $this->drawBar($pieces, $feed),
            'byClient' => $this->share($worked, fn ($p) => ['name' => $p['task']['client'] ?? 'Без клиента', 'color' => null]),
            'byGroup'  => $this->share(array_merge($worked, $signed),
                fn ($p) => isset($p['name']) ? ['name' => $p['name'], 'color' => WorkGapLabel::OTHER_COLOR] : ['name' => $p['row']['group'], 'color' => $p['row']['color']]),
        ];
    }

    /** Лента: задачи по времени, пробелы между ними и склеенные быстрые закрытия. */
    private function feed(array $pieces): array
    {
        $rows   = [];
        $fast   = [];
        $cursor = $this->frame[0] ?? null; // утром пробел от начала рабочего дня до первого старта

        $flush = function () use (&$rows, &$fast) {
            if (count($fast) === 1) {
                $rows[] = $fast[0];
            } elseif ($fast) {
                $rows[] = [
                    'type'    => 'fast',
                    'from'    => $this->clock($fast[0]['start']),
                    'to'      => $this->clock(end($fast)['end']),
                    'count'   => count($fast),
                    'seconds' => array_sum(array_column($fast, 'seconds')),
                    'items'   => $fast,
                ];
            }
            $fast = [];
        };

        foreach ($pieces as $p) {
            // Пробел только внутри рамки: после её конца (вечер после 18:00) время личное
            $gapEnd = $this->frame !== null ? min($p['start'], $this->frame[1]) : $p['start'];

            if ($cursor !== null && $gapEnd - $cursor >= self::GAP_SECONDS) {
                $flush();
                $rows[] = $this->gapRow($cursor, $gapEnd);
            }

            $row = $p['row'];

            if ($this->isFast($p)) {
                $fast[] = $row;
            } else {
                $flush();
                $rows[] = $row;
            }

            // У забытого таймера конец поставила система: дальше него человек не работал
            $cursor = max($cursor ?? 0, $this->isStopped($p) ? $p['start'] : $p['end']);
        }

        $flush();

        // Вечером пробел от последней остановки до конца рабочего дня (сегодня до этой минуты).
        // После забытого таймера его нет: на полосе он лёг бы поверх бледного куска, а в цифру
        // «не учтено» это время и так входит (она от нормы).
        $endsStopped = $pieces && $this->isStopped(end($pieces));
        if ($this->frame !== null && $cursor !== null && !$endsStopped && $this->frame[1] - $cursor >= self::GAP_SECONDS) {
            $rows[] = $this->gapRow($cursor, $this->frame[1]);
        }

        return $rows;
    }

    private function gapRow(int $start, int $end): array
    {
        $label = $this->labelFor($start, $end);

        return ['type' => 'gap', 'start' => $start, 'end' => $end,
            'from' => $this->clock($start), 'to' => $this->clock($end), 'seconds' => $end - $start,
            'label' => $label, 'labelName' => $label !== null ? WorkGapLabel::LABELS[$label] ?? $label : null];
    }

    private function taskRow(array $p): array
    {
        $group = GroupColors::for($p['task']['group'] ?? null);

        return [
            'type'    => 'task',
            'start'   => $p['start'],
            'end'     => $p['end'],
            'from'    => $this->clock($p['start']),
            'to'      => $p['reason'] === DayPhoto::RUNNING ? 'сейчас' : $this->clock($p['end']),
            'seconds' => $p['end'] - $p['start'],
            'name'    => $p['task']['name'],
            'client'  => $p['task']['client'] ?? null,
            'url'     => $p['task']['url'] ?? null,
            'adhoc'   => $p['task']['adhoc'] ?? false,
            'group'   => $group['name'],
            'color'   => $group['color'],
            'running' => $p['reason'] === DayPhoto::RUNNING,
            'stopped' => $this->isStopped($p),
        ];
    }

    /** Полоса «День по часам»: куски задач, штриховка пробелов, часы под полосой. */
    private function drawBar(array $pieces, array $feed): array
    {
        [$fromHour, $toHour] = $this->hours ?? self::hourRange($pieces, $this->dayStart);

        $from = $this->dayStart + $fromHour * 3600;
        $to   = $this->dayStart + $toHour * 3600;
        $span = $to - $from;

        $place = function (int $start, int $end) use ($from, $to, $span) {
            $start = max($start, $from);
            $end   = min($end, $to);

            return $end > $start
                ? ['left' => round(($start - $from) / $span * 100, 2), 'width' => round(($end - $start) / $span * 100, 2)]
                : null;
        };

        $blocks = [];

        foreach ($feed as $row) {
            if ($row['type'] === 'gap' && ($at = $place($row['start'], $row['end']))) {
                $lunch    = $row['label'] !== null && WorkGapLabel::isLunch($row['label']);
                $blocks[] = $at + match (true) {
                    $row['label'] === null => ['kind' => 'gap', 'color' => null, 'title' => 'Не учтено ' . $row['from'] . '–' . $row['to']],
                    $lunch                 => ['kind' => 'lunch', 'color' => WorkGapLabel::LUNCH_COLOR, 'title' => $row['labelName'] . ' ' . $row['from'] . '–' . $row['to']],
                    default                => ['kind' => 'other', 'color' => WorkGapLabel::OTHER_COLOR, 'title' => $row['labelName'] . ' ' . $row['from'] . '–' . $row['to']],
                };
            }
        }

        foreach ($pieces as $p) {
            if ($this->isFast($p) || !($at = $place($p['start'], $p['end']))) {
                continue;
            }

            $row      = $p['row'];
            $blocks[] = $at + [
                'kind'  => $row['stopped'] ? 'stopped' : 'task',
                'color' => $row['color'],
                'title' => $row['from'] . '–' . $row['to'] . ' · ' . $row['group'] . ' · '
                    . ($row['client'] ? $row['client'] . ' · ' : '') . $row['name']
                    . ($row['stopped'] ? ' (остановлен системой, не засчитано)' : ''),
            ];
        }

        return [
            'blocks'  => $blocks,
            'hours'   => array_map(fn ($h) => sprintf('%02d:00', $h), range($fromHour, $toHour)),
            'gaps'    => (bool) array_filter($blocks, fn ($b) => $b['kind'] === 'gap'),
            'lunch'   => (bool) array_filter($blocks, fn ($b) => $b['kind'] === 'lunch'),
            'other'   => (bool) array_filter($blocks, fn ($b) => $b['kind'] === 'other'),
            'stopped' => (bool) array_filter($blocks, fn ($b) => $b['kind'] === 'stopped'),
        ];
    }

    /**
     * Часы полосы: с 9 до 18, шире, если работали раньше или позже. У забытого таймера в счёт
     * идёт только начало: до 20:00 его дотянула система.
     *
     * @return int[] [с, до]
     */
    public static function hourRange(array $pieces, int $dayStart): array
    {
        $fromHour = self::DAY_FROM_HOUR;
        $toHour   = self::DAY_TO_HOUR;

        foreach ($pieces as $p) {
            $end      = $p['reason'] === WorkClockSegment::END_AUTO_STOP ? $p['start'] : $p['end'];
            $fromHour = min($fromHour, intdiv($p['start'] - $dayStart, 3600));
            $toHour   = max($toHour, min(24, (int) ceil(($end - $dayStart) / 3600)));
        }

        return [$fromHour, $toHour];
    }

    /** Сколько времени на что ушло, от большего к меньшему; pct от самого большого. */
    private function share(array $pieces, callable $label): array
    {
        $totals = [];

        foreach ($pieces as $p) {
            $l = $label($p);
            $totals[$l['name']] ??= ['name' => $l['name'], 'color' => $l['color'], 'seconds' => 0];
            $totals[$l['name']]['seconds'] += $p['end'] - $p['start'];
        }

        usort($totals, fn ($a, $b) => [$b['seconds'], $a['name']] <=> [$a['seconds'], $b['name']]);
        $max = $totals ? max(1, $totals[0]['seconds']) : 1;

        return array_map(fn ($t) => $t + ['pct' => round($t['seconds'] / $max * 100, 1)], $totals);
    }

    /** Подпись пробела: та, что перекрывает его больше всех, или никакой. */
    private function labelFor(int $start, int $end): ?string
    {
        $best = null;
        $most = 0;

        foreach ($this->labels as $l) {
            $overlap = min($end, $l['end']) - max($start, $l['start']);

            if ($overlap > $most) {
                [$best, $most] = [$l['label'], $overlap];
            }
        }

        return $best;
    }

    private function isFast(array $p): bool
    {
        return $p['reason'] !== DayPhoto::RUNNING && !$this->isStopped($p)
            && $p['end'] - $p['start'] < self::FAST_SECONDS;
    }

    private function isStopped(array $p): bool
    {
        return $p['reason'] === WorkClockSegment::END_AUTO_STOP;
    }

    private function clock(int $ts): string
    {
        return gmdate('H:i', $ts + $this->offset);
    }
}

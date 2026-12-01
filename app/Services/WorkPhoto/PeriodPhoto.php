<?php

namespace App\Services\WorkPhoto;

use App\Models\Employee;
use Carbon\CarbonImmutable;

/**
 * Неделя и месяц одного человека на «Фото рабочего дня» (этап 3а, 01.12.2026): итоги за
 * период, доля от нормы, строка на каждый день и раскладки по группам и клиентам.
 *
 * Каждый день считается тем же кодом, что страница дня (DayPhoto::summarize), поэтому цифра
 * дня в неделе всегда совпадает с самим днём. Запросов три, как у дня: отрезки за весь период
 * одним разом и две таблицы задач.
 */
class PeriodPhoto
{
    public const WEEK = 'week';

    public const MONTH = 'month';

    public function __construct(private readonly CarbonImmutable $now)
    {
    }

    /** Первый день недели (пн) или месяца, где лежит $day. */
    public static function start(string $period, CarbonImmutable $day): CarbonImmutable
    {
        $day = DayPhoto::dayStart($day);

        return $period === self::MONTH ? $day->startOfMonth() : $day->startOfWeek(CarbonImmutable::MONDAY);
    }

    /** Полночь после последнего дня периода. */
    public static function end(string $period, CarbonImmutable $start): CarbonImmutable
    {
        return $period === self::MONTH ? $start->addMonthNoOverflow() : $start->addWeek();
    }

    public function build(Employee $employee, string $period, CarbonImmutable $day): array
    {
        $start = self::start($period, $day);
        $end   = self::end($period, $start);
        $first = CarbonImmutable::parse(DayPhoto::FIRST_DAY, DayPhoto::TIMEZONE);
        $today = DayPhoto::dayStart($this->now);

        // Грузим только дни, где запись уже есть и которые наступили
        $from = $start->max($first);
        $to   = $end->min($today->addDay());

        $photo  = new DayPhoto($this->now);
        $hired  = WorkNorm::employment($employee);
        $pieces = $from->lt($to) ? $photo->load([(int) $employee->id], $from, $to)[$employee->id] ?? [] : [];
        $labels = $from->lt($to) ? $photo->labels([(int) $employee->id], $from, $to)[$employee->id] ?? [] : [];
        $byDay  = self::byDay($pieces, $from, $to);

        // Часы полос общие на весь период, чтобы дни стояли друг под другом
        $hours = [24, 0];
        foreach ($byDay as $ts => $list) {
            [$a, $b] = DayFeed::hourRange($list, $ts);
            $hours   = [min($hours[0], $a), max($hours[1], $b)];
        }
        $hours = $byDay ? $hours : null;

        $days   = [];
        $totals = ['recorded' => 0, 'unrecorded' => 0, 'stopped' => 0, 'stoppedCount' => 0, 'norm' => 0, 'running' => false, 'worked' => 0, 'other' => 0, 'lunch' => 0];

        for ($d = $from; $d->lt($to); $d = $d->addDay()) {
            $list = $byDay[$d->getTimestamp()] ?? [];
            $norm = WorkNorm::forDay($d, $this->now, $hired);

            $totals['norm'] += $norm;

            if (!$list) {
                // Будний день без таймера показываем, выходной без работы нет
                // «Не учтено» у такого дня вся норма: таймер не включали вовсе
                if ($norm > 0 || $d->equalTo($today)) {
                    $days[] = ['day' => $d, 'empty' => true, 'norm' => $norm, 'unrecorded' => $norm, 'isToday' => $d->equalTo($today)];
                }
                $totals['unrecorded'] += $norm;
                continue;
            }

            $sum = $photo->summarize($list, $d, withRows: false, labels: $labels, norm: $norm);

            $days[] = [
                'day'        => $d,
                'empty'      => false,
                'isToday'    => $d->equalTo($today),
                'recorded'   => $sum['recorded'],
                'unrecorded' => $sum['unrecorded'],
                'stopped'    => $sum['stopped'],
                'running'    => $sum['running'],
                'first'      => $sum['first'],
                'last'       => $sum['last'],
                'norm'       => $norm,
                'percent'    => WorkNorm::percent($sum['recorded'] + $sum['other'], $norm),
                'other'      => $sum['other'],
                'lunch'      => $sum['lunch'],
                'bar'        => (new DayFeed($list, $d->getTimestamp(), $hours, $labels, $sum['frame']))->bar(),
            ];

            $totals['recorded']     += $sum['recorded'];
            $totals['unrecorded']   += $sum['unrecorded'];
            $totals['other']        += $sum['other'];
            $totals['lunch']        += $sum['lunch'];
            $totals['stopped']      += $sum['stopped'];
            $totals['stoppedCount'] += $sum['stoppedCount'];
            $totals['running']       = $totals['running'] || $sum['running'];
            $totals['worked']++;
        }

        return $totals + [
            'period'  => $period,
            'start'   => $start,
            'lastDay' => $end->subDay(),
            'percent' => WorkNorm::percent($totals['recorded'] + $totals['other'], $totals['norm']),
            'days'    => $days,
            'hours'   => $hours ? array_map(fn ($h) => sprintf('%02d:00', $h), range($hours[0], $hours[1])) : [],
        ] + (new DayFeed($pieces, $from->getTimestamp()))->shares();
    }

    /**
     * Отрезки по дням: полночь дня => отрезки, обрезанные по его границам. Бишкек живёт без
     * перехода на летнее время, поэтому сутки всегда 86 400 секунд.
     */
    public static function byDay(array $pieces, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $first = $from->getTimestamp();
        $last  = $to->getTimestamp();
        $days  = [];

        foreach ($pieces as $p) {
            for ($day = $first + intdiv($p['start'] - $first, 86400) * 86400; $day < $p['end'] && $day < $last; $day += 86400) {
                $start = max($p['start'], $day);
                $end   = min($p['end'], $day + 86400);

                if ($end > $start) {
                    $days[$day][] = ['start' => $start, 'end' => $end] + $p;
                }
            }
        }

        return $days;
    }
}

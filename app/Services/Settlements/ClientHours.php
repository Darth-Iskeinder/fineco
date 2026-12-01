<?php

namespace App\Services\Settlements;

use App\Models\Client;
use App\Models\Employee;
use App\Models\WorkClockSegment;
use App\Services\WorkPhoto\DayPhoto;
use Carbon\CarbonImmutable;

/**
 * Честные часы по клиентам за месяц для окупаемости (этап 7 «Фото рабочего дня», 01.12.2026).
 *
 * Берутся из отрезков таймера (work_clock_segments), а не из общего времени задачи:
 *  - считается месяц, в котором работали, а не месяц задачи. Задачу за ноябрь доделали
 *    3 декабря, эти часы в декабре;
 *  - забытый таймер (остановлен системой) не считается, как и на «Фото рабочего дня»;
 *  - подписанные пробелы («прочая работа») к клиенту не относятся и сюда не идут.
 *
 * Отрезки пишутся с 28.11.2026, поэтому так считаются месяцы с декабря 2026. Раньше остаётся
 * прежний расчёт по задачам. Отрезок через полночь на границе месяца целиком в месяце начала:
 * это минуты, а запрос остаётся одним группированным.
 */
class ClientHours
{
    /** С этого месяца часы из отрезков. */
    public const FROM = '2026-12-01';

    /** Можно ли считать месяц по отрезкам. */
    public static function covers(CarbonImmutable $month): bool
    {
        return $month->format('Y-m') >= substr(self::FROM, 0, 7);
    }

    /**
     * @return array<int, array{seconds: int, adhoc: int, people: list<array{name: string, seconds: int}>, name: ?string}>
     *         клиент => часы, из них внеплановые, кто сколько работал
     */
    public function month(CarbonImmutable $month): array
    {
        $from = CarbonImmutable::create($month->year, $month->month, 1, 0, 0, 0, DayPhoto::TIMEZONE);
        $to   = $from->addMonthNoOverflow();

        // Один запрос: суммы по клиенту, человеку и типу задачи
        $rows = WorkClockSegment::query()
            ->whereNotNull('client_id')
            ->where('started_at', '>=', $from->utc())
            ->where('started_at', '<', $to->utc())
            ->where('end_reason', '!=', WorkClockSegment::END_AUTO_STOP)
            ->groupBy('client_id', 'employee_id', 'task_type')
            ->selectRaw('client_id, employee_id, task_type, SUM(seconds) as total')
            ->toBase()
            ->get();

        $names   = Employee::withTrashed()->whereIn('id', $rows->pluck('employee_id')->unique())->pluck('full_name', 'id');
        $clients = Client::whereIn('id', $rows->pluck('client_id')->unique())->pluck('name', 'id');
        $out     = [];

        foreach ($rows as $r) {
            $id      = (int) $r->client_id;
            $seconds = (int) $r->total;

            $out[$id] ??= ['seconds' => 0, 'adhoc' => 0, 'byPerson' => [], 'name' => $clients[$id] ?? null];
            $out[$id]['seconds'] += $seconds;
            $out[$id]['byPerson'][(int) $r->employee_id] = ($out[$id]['byPerson'][(int) $r->employee_id] ?? 0) + $seconds;

            if ($r->task_type === WorkClockSegment::TYPE_ADHOC) {
                $out[$id]['adhoc'] += $seconds;
            }
        }

        foreach ($out as &$c) {
            arsort($c['byPerson']);
            $c['people'] = [];
            foreach ($c['byPerson'] as $employeeId => $seconds) {
                $c['people'][] = ['name' => $names[$employeeId] ?? 'Сотрудник удалён', 'seconds' => $seconds];
            }
            unset($c['byPerson']);
        }
        unset($c);

        return $out;
    }
}

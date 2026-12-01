<?php

namespace App\Services\WorkPhoto;

use App\Models\Employee;
use Carbon\CarbonImmutable;

/**
 * «Команда за день» на «Фото рабочего дня» (этап 5а, 01.12.2026): у каждого человека из круга
 * (PeopleCircle) полоса дня и три цифры, внизу «Сейчас в работе».
 *
 * Итоги команды за день (этап 5б): куда ушло время по группам БП и самые тяжёлые клиенты.
 * Считаются из тех же отрезков, без новых запросов. Забытый таймер в итоги не идёт, как и
 * в «Записано».
 *
 * Запросов четыре на любое число людей: отрезки дня, плановые и внеплановые задачи
 * (DayPhoto::load), список людей. Полоса каждого считается тем же кодом, что день одного
 * человека, поэтому цифры у руководителя и у самого бухгалтера всегда совпадают.
 */
class TeamDay
{
    /** Сколько клиентов в «Самые тяжёлые клиенты». */
    public const HEAVY_CLIENTS = TeamTotals::HEAVY_CLIENTS;

    public function __construct(private readonly CarbonImmutable $now)
    {
    }

    /** @param int[]|null $circle чьи дни; null значит вся фирма */
    public function build(?array $circle, CarbonImmutable $day): array
    {
        $photo  = new DayPhoto($this->now);
        $from   = DayPhoto::dayStart($day);
        $pieces = $photo->load($circle, $from);
        $labels = $photo->labels($circle, $from);

        $people = self::people($circle, array_keys($pieces));
        $hours  = DayFeed::hourRange(array_merge([], ...array_values($pieces)), $from->getTimestamp());
        $rows   = [];
        $idle   = [];
        $now    = [];
        $totals = new TeamTotals();

        foreach ($people as $person) {
            $mine = $pieces[$person->id] ?? [];

            if (!$mine) {
                $idle[] = $person;
                continue;
            }

            $signs = $labels[$person->id] ?? [];
            $norm  = WorkNorm::forDay($from, $this->now, WorkNorm::employment($person));
            $sum   = $photo->summarize($mine, $from, withRows: false, labels: $signs, norm: $norm);
            $bar   = (new DayFeed($mine, $from->getTimestamp(), $hours, $signs, $sum['frame']))->bar();

            $rows[] = [
                'employee'   => $person,
                'recorded'   => $sum['recorded'],
                'unrecorded' => $sum['unrecorded'],
                'other'      => $sum['other'],
                'lunch'      => $sum['lunch'],
                'first'      => $sum['first'],
                'last'       => $sum['last'],
                'running'    => $sum['running'],
                'stopped'    => $sum['stopped'],
                'bar'        => $bar,
            ];

            $totals->add($person->id, TeamTotals::tally($mine));

            foreach ($mine as $p) {
                if ($p['reason'] === DayPhoto::RUNNING) {
                    $now[] = [
                        'employee' => $person,
                        'task'     => $p['task'],
                        'since'    => gmdate('H:i', $p['task']['running_since'] + $from->getOffset()),
                        'seconds'  => $p['end'] - $p['start'],
                    ];
                }
            }
        }

        usort($rows, fn ($a, $b) => [$b['recorded'], $a['employee']->full_name] <=> [$a['recorded'], $b['employee']->full_name]);
        usort($now, fn ($a, $b) => $a['since'] <=> $b['since']);

        return ['rows' => $rows, 'idle' => $idle, 'now' => $now,
            'hours' => array_map(fn ($h) => sprintf('%02d:00', $h), range($hours[0], $hours[1])),
            'total' => array_sum(array_column($rows, 'recorded')),
        ] + $totals->result();
    }

    /**
     * Люди круга: работающие сейчас и все, у кого в этот день есть отрезки (даже если потом
     * уволены). Роль подтягиваем в том же запросе.
     */
    public static function people(?array $circle, array $withTime)
    {
        return Employee::withTrashed()
            ->leftJoin('roles', 'roles.id', '=', 'employees.role_id')
            ->where(function ($q) use ($circle, $withTime) {
                $q->where(fn ($w) => $w->assignable()
                    ->whereNull('employees.deleted_at')
                    ->when($circle !== null, fn ($c) => $c->whereIn('employees.id', $circle)));

                if ($withTime) {
                    $q->orWhereIn('employees.id', $withTime);
                }
            })
            ->orderBy('employees.full_name')
            ->get(['employees.id', 'employees.full_name', 'employees.created_at', 'employees.deleted_at', 'roles.display_name as role_name']);
    }
}

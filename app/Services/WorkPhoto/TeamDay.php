<?php

namespace App\Services\WorkPhoto;

use App\Models\Employee;
use App\Models\WorkClockSegment;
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
    public const HEAVY_CLIENTS = 5;

    public function __construct(private readonly CarbonImmutable $now)
    {
    }

    /** @param int[]|null $circle чьи дни; null значит вся фирма */
    public function build(?array $circle, CarbonImmutable $day): array
    {
        $photo  = new DayPhoto($this->now);
        $from   = DayPhoto::dayStart($day);
        $pieces = $photo->load($circle, $from);

        $people = $this->people($circle, array_keys($pieces));
        $hours  = DayFeed::hourRange(array_merge([], ...array_values($pieces)), $from->getTimestamp());
        $rows   = [];
        $idle   = [];
        $now    = [];
        $groups  = [];
        $clients = [];
        $workers = []; // клиент => кто над ним работал

        foreach ($people as $person) {
            $mine = $pieces[$person->id] ?? [];

            if (!$mine) {
                $idle[] = $person;
                continue;
            }

            $sum = $photo->summarize($mine, $from, withRows: false);
            $bar = (new DayFeed($mine, $from->getTimestamp(), $hours))->bar();

            $rows[] = [
                'employee'   => $person,
                'recorded'   => $sum['recorded'],
                'unrecorded' => $sum['unrecorded'],
                'first'      => $sum['first'],
                'last'       => $sum['last'],
                'running'    => $sum['running'],
                'stopped'    => $sum['stopped'],
                'bar'        => $bar,
            ];

            // Номер вне цикла: $person->id у модели идёт через магию, на тысячах отрезков это 4 мс
            $id = $person->id;

            foreach ($mine as $p) {
                if ($p['reason'] !== WorkClockSegment::END_AUTO_STOP) {
                    $seconds = $p['end'] - $p['start'];
                    $group   = (string) $p['task']['group'];
                    $groups[$group] = ($groups[$group] ?? 0) + $seconds;

                    if (($client = $p['task']['client']) !== null) {
                        $clients[$client] = ($clients[$client] ?? 0) + $seconds;
                        $workers[$client][$id] = true;
                    }
                }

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
            'hours'   => array_map(fn ($h) => sprintf('%02d:00', $h), range($hours[0], $hours[1])),
            'total'   => array_sum(array_column($rows, 'recorded')),
            'byGroup' => self::ranked($this->groups($groups)),
            'heavy'   => array_slice(self::ranked(array_map(
                fn ($name, $seconds) => ['name' => (string) $name, 'seconds' => $seconds, 'people' => count($workers[$name])],
                array_keys($clients), $clients)), 0, self::HEAVY_CLIENTS)];
    }

    /** Секунды по группам в строки с цветом. Пустая и из одних пробелов сходятся в «Без группы». */
    private function groups(array $seconds): array
    {
        $rows = [];

        foreach ($seconds as $raw => $sec) {
            $g = GroupColors::for((string) $raw);
            $rows[$g['name']] ??= $g + ['seconds' => 0];
            $rows[$g['name']]['seconds'] += $sec;
        }

        return $rows;
    }

    /** От большего к меньшему; pct для полоски от самого большого, part доля от суммы. */
    private static function ranked(array $items): array
    {
        $items = array_values($items);
        usort($items, fn ($a, $b) => [$b['seconds'], $a['name']] <=> [$a['seconds'], $b['name']]);

        $max = max(1, $items[0]['seconds'] ?? 1);
        $sum = max(1, array_sum(array_column($items, 'seconds')));

        return array_map(fn ($i) => $i + [
            'pct'  => round($i['seconds'] / $max * 100, 1),
            'part' => (int) round($i['seconds'] / $sum * 100),
        ], $items);
    }

    /**
     * Люди круга: работающие сейчас и все, у кого в этот день есть отрезки (даже если потом
     * уволены). Роль подтягиваем в том же запросе.
     */
    private function people(?array $circle, array $withTime)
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
            ->get(['employees.id', 'employees.full_name', 'roles.display_name as role_name']);
    }
}

<?php

namespace App\Services\WorkPhoto;

use App\Models\WorkClockSegment;

/**
 * Итоги команды: «Куда уходит время» по группам БП и «Самые тяжёлые клиенты» (этап 5б,
 * общий для дня и периода с этапа 3б). Забытый таймер в итоги не идёт, как и в «Записано».
 *
 * Сначала отрезки человека за день сводятся в суммы по названиям (tally), потом суммы
 * складываются (add). Так период может сложить готовые дни, не перебирая отрезки заново.
 */
final class TeamTotals
{
    /** Сколько клиентов в «Самые тяжёлые клиенты». */
    public const HEAVY_CLIENTS = 5;

    private array $groups = [];

    private array $clients = [];

    /** клиент => кто над ним работал */
    private array $workers = [];

    /**
     * Секунды по группам (как в БП, пустая строка без группы) и по клиентам из отрезков.
     *
     * @return array{groups: array<string, int>, clients: array<string, int>}
     */
    public static function tally(array $pieces): array
    {
        $groups  = [];
        $clients = [];

        // Только суммы по названиям: на тысячах отрезков массивы на каждый заметны
        foreach ($pieces as $p) {
            if ($p['reason'] === WorkClockSegment::END_AUTO_STOP) {
                continue;
            }

            $seconds = $p['end'] - $p['start'];
            $group   = (string) $p['task']['group'];
            $groups[$group] = ($groups[$group] ?? 0) + $seconds;

            if (($client = $p['task']['client']) !== null) {
                $clients[$client] = ($clients[$client] ?? 0) + $seconds;
            }
        }

        return ['groups' => $groups, 'clients' => $clients];
    }

    /** Добавить суммы человека (из tally). */
    public function add(int $employeeId, array $tally): void
    {
        foreach ($tally['groups'] as $group => $seconds) {
            $this->groups[$group] = ($this->groups[$group] ?? 0) + $seconds;
        }

        foreach ($tally['clients'] as $client => $seconds) {
            $this->clients[$client] = ($this->clients[$client] ?? 0) + $seconds;
            $this->workers[$client][$employeeId] = true;
        }
    }

    /** @return array{byGroup: array, heavy: array} */
    public function result(): array
    {
        $groups = [];

        // Пустая группа и из одних пробелов сходятся в «Без группы»
        foreach ($this->groups as $raw => $seconds) {
            $g = GroupColors::for((string) $raw);
            $groups[$g['name']] ??= $g + ['seconds' => 0];
            $groups[$g['name']]['seconds'] += $seconds;
        }

        $clients = [];
        foreach ($this->clients as $name => $seconds) {
            $clients[] = ['name' => (string) $name, 'seconds' => $seconds, 'people' => count($this->workers[$name])];
        }

        return [
            'byGroup' => self::ranked($groups),
            'heavy'   => array_slice(self::ranked($clients), 0, self::HEAVY_CLIENTS),
        ];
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
}

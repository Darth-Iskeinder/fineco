<?php

namespace App\Services\WorkPhoto;

use App\Models\BuhAdhocTask;
use App\Models\BuhTaskLog;
use App\Models\Employee;
use App\Models\WorkClockSegment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * «Фото рабочего дня», один день одного человека: сколько записано таймером, с какого до
 * какого часа, сколько между ними не записано, и по каким задачам.
 *
 * Источник только отрезки таймера (work_clock_segments, пишутся с 28.11.2026). Плюс идущий
 * сейчас таймер: его отрезка ещё нет, он появится при паузе.
 *
 * Правила (01.12.2026):
 *  - день по Бишкеку, отрезок через полночь делится между днями;
 *  - таймер, остановленный системой (20:00, 03:00), в «Записано» не идёт: человек его забыл,
 *    это не работа. Показываем отдельно;
 *  - сброшенное время (reset_at) считаем: эти минуты человек правда работал;
 *  - «Не учтено» это промежуток между первым стартом и последней остановкой, где таймер не
 *    шёл. Пробел в записи, а не нарушение.
 *
 * Производительность: не больше трёх запросов, сколько бы ни было отрезков. Отрезки дня по
 * индексу (tenant_id, employee_id, started_at), затем плановые и внеплановые задачи со
 * своими клиентами и группами БП, каждые одним запросом. Идущий таймер ищется в тех же двух
 * запросах. Лента и полоса (DayFeed) считаются из загруженного, в базу не ходят.
 */
class DayPhoto
{
    public const TIMEZONE = 'Asia/Bishkek';

    /** С этого дня пишутся отрезки, раньше смотреть нечего. */
    public const FIRST_DAY = '2026-11-28';

    /** Причина у идущего сейчас таймера. В базе такой нет, отрезок ещё не записан. */
    public const RUNNING = 'running';

    public function __construct(private readonly CarbonImmutable $now)
    {
    }

    /**
     * @param CarbonImmutable $day любой момент нужного дня, по Бишкеку
     */
    public function build(Employee $employee, CarbonImmutable $day): array
    {
        $from = $day->setTimezone(self::TIMEZONE)->startOfDay();
        $to   = $from->addDay();

        $fromUtc = $from->utc();
        $toUtc   = $to->utc();
        $isToday = $this->now->gte($fromUtc) && $this->now->lt($toUtc);

        // Нижняя граница по началу держит поиск в индексе. Отрезок длиннее суток невозможен:
        // ночная команда останавливает всё, что идёт дольше.
        $segments = WorkClockSegment::query()
            ->where('employee_id', $employee->id)
            ->where('started_at', '>=', $fromUtc->subDay())
            ->where('started_at', '<', $toUtc)
            ->where('ended_at', '>', $fromUtc)
            ->orderBy('started_at')
            ->toBase() // без моделей и Carbon на каждую строку: на 150 отрезках это заметно
            ->get(['task_type', 'task_id', 'started_at', 'ended_at', 'end_reason']);

        $ids = [
            WorkClockSegment::TYPE_PLANNED => $segments->where('task_type', WorkClockSegment::TYPE_PLANNED)->pluck('task_id')->unique()->values()->all(),
            WorkClockSegment::TYPE_ADHOC   => $segments->where('task_type', WorkClockSegment::TYPE_ADHOC)->pluck('task_id')->unique()->values()->all(),
        ];

        $tasks = $this->plannedTasks($ids[WorkClockSegment::TYPE_PLANNED], $employee, $isToday)
            ->concat($this->adhocTasks($ids[WorkClockSegment::TYPE_ADHOC], $employee, $isToday))
            ->keyBy('key');

        // Отрезки, обрезанные по границам дня
        // В базе время UTC без пояса (app.timezone = UTC)
        $pieces = [];
        foreach ($segments as $s) {
            $start = max(strtotime($s->started_at . ' UTC'), $fromUtc->getTimestamp());
            $end   = min(strtotime($s->ended_at . ' UTC'), $toUtc->getTimestamp());

            if ($end > $start) {
                $pieces[] = ['key' => $s->task_type . '-' . $s->task_id, 'start' => $start, 'end' => $end, 'reason' => $s->end_reason];
            }
        }

        // Идущий таймер дорисовываем до текущей минуты
        if ($isToday) {
            foreach ($tasks as $task) {
                if ($task['running_since'] !== null) {
                    $start = max($task['running_since'], $fromUtc->getTimestamp());
                    $end   = $this->now->getTimestamp();

                    if ($end > $start) {
                        $pieces[] = ['key' => $task['key'], 'start' => $start, 'end' => $end, 'reason' => self::RUNNING];
                    }
                }
            }
        }

        // Задача у каждого отрезка: ленте и полосе нужны название, клиент и группа
        foreach ($pieces as &$p) {
            $p['task'] = $tasks[$p['key']] ?? ['key' => $p['key'], 'name' => 'Задача удалена', 'client' => null, 'url' => null, 'group' => null, 'adhoc' => false];
        }
        unset($p);

        return $this->summarize($pieces, $from)
            + (new DayFeed($pieces, $from->getTimestamp()))->build();
    }

    /** Итог дня из обрезанных отрезков. */
    private function summarize(array $pieces, CarbonImmutable $from): array
    {
        $worked  = array_values(array_filter($pieces, fn ($p) => $p['reason'] !== WorkClockSegment::END_AUTO_STOP));
        $stopped = array_values(array_filter($pieces, fn ($p) => $p['reason'] === WorkClockSegment::END_AUTO_STOP));

        $recorded = $this->unionSeconds($worked);

        // Рамка дня: первый старт и последний настоящий конец. У забытого таймера конец
        // поставила система, поэтому в рамку идёт только его начало.
        $starts = array_column($pieces, 'start');
        $ends   = array_merge(array_column($worked, 'end'), array_column($stopped, 'start'));

        $first = $starts ? min($starts) : null;
        $last  = $ends ? max($ends) : null;
        $span  = $first !== null && $last > $first ? $last - $first : 0;

        $rows = [];
        foreach ($pieces as $p) {
            $row = $rows[$p['key']] ?? [
                'task'     => $p['task'],
                'seconds'  => 0,
                'stopped'  => 0,
                'visits'   => 0,
                'running'  => false,
                'first'    => $p['start'],
                'last_end' => null,
            ];

            $row['visits']++;
            $row['first'] = min($row['first'], $p['start']);

            if ($p['reason'] === WorkClockSegment::END_AUTO_STOP) {
                $row['stopped'] += $p['end'] - $p['start'];
            } else {
                $row['seconds'] += $p['end'] - $p['start'];
                $row['last_end'] = max($row['last_end'] ?? 0, $p['end']);
            }

            $row['running'] = $row['running'] || $p['reason'] === self::RUNNING;
            $row['reason']  = $p['reason'];
            $rows[$p['key']] = $row;
        }

        usort($rows, fn ($a, $b) => [$b['seconds'], $a['first']] <=> [$a['seconds'], $b['first']]);

        $at = fn (?int $ts) => $ts === null ? null : CarbonImmutable::createFromTimestamp($ts, self::TIMEZONE);

        return [
            'day'          => $from,
            'recorded'     => $recorded,
            'first'        => $at($first),
            'last'         => $at($last),
            'unrecorded'   => max(0, $span - $this->unionSeconds($worked, $first, $last)),
            'stopped'      => array_sum(array_map(fn ($p) => $p['end'] - $p['start'], $stopped)),
            'stoppedCount' => count($stopped),
            'running'      => (bool) array_filter($pieces, fn ($p) => $p['reason'] === self::RUNNING),
            'rows'         => array_map(fn ($r) => $r + ['firstAt' => $at($r['first'])], $rows),
        ];
    }

    /**
     * Длина объединения отрезков, по желанию внутри рамки. Два таймера сразу запустить
     * нельзя, но старые данные и гонки бывают: одну минуту не считаем дважды.
     */
    private function unionSeconds(array $pieces, ?int $min = null, ?int $max = null): int
    {
        usort($pieces, fn ($a, $b) => $a['start'] <=> $b['start']);

        $total = 0;
        $edge  = null;

        foreach ($pieces as $p) {
            $start = $min === null ? $p['start'] : max($p['start'], $min);
            $end   = $max === null ? $p['end'] : min($p['end'], $max);

            if ($edge !== null) {
                $start = max($start, $edge);
            }

            if ($end > $start) {
                $total += $end - $start;
            }

            $edge = max($edge ?? $end, $end);
        }

        return $total;
    }

    /** Плановые задачи дня и идущая сейчас, одним запросом вместе с клиентом, названием и группой БП. */
    private function plannedTasks(array $ids, Employee $employee, bool $withRunning): Collection
    {
        if (!$ids && !$withRunning) {
            return collect();
        }

        return BuhTaskLog::query()
            ->leftJoin('estimate_items', 'estimate_items.id', '=', 'buh_task_logs.estimate_item_id')
            ->leftJoin('services', 'services.id', '=', 'estimate_items.service_id')
            ->leftJoin('clients', 'clients.id', '=', 'buh_task_logs.client_id')
            ->where(function ($q) use ($ids, $employee, $withRunning) {
                $q->whereIn('buh_task_logs.id', $ids ?: [0]);

                if ($withRunning) {
                    $q->orWhere(fn ($r) => $r->where('buh_task_logs.employee_id', $employee->id)
                        ->where('buh_task_logs.status', 'running'));
                }
            })
            ->toBase()
            ->get([
                'buh_task_logs.id', 'buh_task_logs.status', 'buh_task_logs.resumed_at',
                'buh_task_logs.employee_id', 'estimate_items.name as task_name', 'clients.name as client_name',
                'services.service_group',
            ])
            ->map(fn ($t) => $this->task(WorkClockSegment::TYPE_PLANNED, $t, $t->task_name ?? 'Задача', $employee));
    }

    /** Внеплановые задачи дня и идущая сейчас, одним запросом вместе с клиентом и группой БП. */
    private function adhocTasks(array $ids, Employee $employee, bool $withRunning): Collection
    {
        if (!$ids && !$withRunning) {
            return collect();
        }

        return BuhAdhocTask::query()
            ->leftJoin('services', 'services.id', '=', 'buh_adhoc_tasks.service_id')
            ->leftJoin('clients', 'clients.id', '=', 'buh_adhoc_tasks.client_id')
            ->where(function ($q) use ($ids, $employee, $withRunning) {
                $q->whereIn('buh_adhoc_tasks.id', $ids ?: [0]);

                if ($withRunning) {
                    $q->orWhere(fn ($r) => $r->where('buh_adhoc_tasks.employee_id', $employee->id)
                        ->where('buh_adhoc_tasks.status', 'running'));
                }
            })
            ->toBase()
            ->get([
                'buh_adhoc_tasks.id', 'buh_adhoc_tasks.status', 'buh_adhoc_tasks.resumed_at',
                'buh_adhoc_tasks.employee_id', 'buh_adhoc_tasks.name as task_name', 'clients.name as client_name',
                'services.service_group',
            ])
            ->map(fn ($t) => $this->task(WorkClockSegment::TYPE_ADHOC, $t, $t->task_name ?? 'Задача', $employee));
    }

    private function task(string $type, object $t, string $name, Employee $employee): array
    {
        // Идёт сейчас и именно у этого человека: задачу могли передать, а таймер остался чужим
        $running = $t->status === 'running' && $t->resumed_at && (int) $t->employee_id === $employee->id;

        return [
            'key'           => $type . '-' . $t->id,
            'name'          => $name,
            'client'        => $t->client_name,
            'url'           => route('buhtasks.index', ['open' => $type . '-' . $t->id]),
            'group'         => $t->service_group,
            'adhoc'         => $type === WorkClockSegment::TYPE_ADHOC,
            'running_since' => $running ? CarbonImmutable::parse($t->resumed_at, 'UTC')->getTimestamp() : null,
        ];
    }
}

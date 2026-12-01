<?php

namespace App\Services\WorkPhoto;

use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Команда за неделю или месяц на «Фото рабочего дня» (этап 3б, 01.12.2026): у каждого из
 * круга (PeopleCircle) клетка на каждый день, записанное, доля от нормы, неучтённое; сверху
 * итоги команды за период; в месяце доля нормы прошлого месяца.
 *
 * Каждый день человека считается тем же DayPhoto::summarize, что его страница, поэтому цифры
 * совпадают с его днём, неделей и месяцем. Итоги прошедших дней запоминаются (см. days), так
 * что месяц фирмы считает заново только вчера и сегодня.
 */
class TeamPeriod
{
    /** Сравнение с прошлым месяцем, только если тот целиком записан (с января 2027). */
    public const COMPARE_FROM = '2027-01-01';

    /**
     * Сколько хранится итог прошедшего дня. Отрезки прошлых дней не меняются, а вот название
     * клиента или группа БП могут: такая правка дойдёт до итогов не позже чем через неделю.
     */
    private const CACHE_TTL = 7 * 24 * 3600;

    public function __construct(private readonly CarbonImmutable $now)
    {
    }

    /** @param int[]|null $circle чьи дни; null значит вся фирма */
    public function build(?array $circle, string $period, CarbonImmutable $day): array
    {
        $start = PeriodPhoto::start($period, $day);
        $end   = PeriodPhoto::end($period, $start);
        [$from, $to] = $this->window($start, $end);

        $days   = $this->days($circle, $from, $to);
        $people = TeamDay::people($circle, array_keys($days));
        $totals = new TeamTotals();

        // В месяце сравниваем с прошлым, когда прошлый записан целиком
        $prevStart = $start->subMonthNoOverflow();
        $compare   = $period === PeriodPhoto::MONTH && self::comparable($start)
            ? $this->previousMonth($circle, $start)
            : null;

        $calendar = [];
        for ($d = $from; $d->lt($to); $d = $d->addDay()) {
            $calendar[$d->getTimestamp()] = $d;
        }

        $rows = [];
        $idle = [];

        foreach ($people as $person) {
            $mine  = $days[$person->id] ?? [];
            $hired = WorkNorm::employment($person);
            $row   = ['employee' => $person, 'recorded' => 0, 'unrecorded' => 0, 'other' => 0, 'lunch' => 0, 'stopped' => 0,
                'stoppedCount' => 0, 'norm' => 0, 'worked' => 0, 'running' => false, 'cells' => []];

            foreach ($calendar as $ts => $d) {
                $norm = WorkNorm::forDay($d, $this->now, $hired);
                $s    = $mine[$ts] ?? null;

                $row['norm']   += $norm;
                $row['cells'][] = $this->cell($d, $s, $norm);

                if ($s !== null) {
                    $row['recorded']     += $s['recorded'];
                    $row['unrecorded']   += $s['unrecorded'];
                    $row['other']        += $s['other'];
                    $row['lunch']        += $s['lunch'];
                    $row['stopped']      += $s['stopped'];
                    $row['stoppedCount'] += $s['stoppedCount'];
                    $row['running']       = $row['running'] || $s['running'];
                    $row['worked']++;
                    $totals->add($person->id, $s);
                }
            }

            if ($row['worked'] === 0) {
                $idle[] = $person;
                continue;
            }

            $row['percent'] = WorkNorm::percent($row['recorded'] + $row['other'], $row['norm']);
            $row['trust']   = self::trust($row);
            $row['before']  = $compare !== null ? ($compare[$person->id] ?? null) : null;
            $rows[]         = $row;
        }

        usort($rows, fn ($a, $b) => [$b['recorded'], $a['employee']->full_name] <=> [$a['recorded'], $b['employee']->full_name]);

        $recorded = array_sum(array_column($rows, 'recorded'));
        $other    = array_sum(array_column($rows, 'other'));
        $norm     = array_sum(array_column($rows, 'norm'));

        return [
            'period'   => $period,
            'start'    => $start,
            'lastDay'  => $end->subDay(),
            'rows'     => $rows,
            'idle'     => $idle,
            'total'    => $recorded,
            'other'    => $other,
            'percent'  => WorkNorm::percent($recorded + $other, $norm),
            'trust'    => self::trust(['recorded' => $recorded, 'other' => $other, 'unrecorded' => array_sum(array_column($rows, 'unrecorded'))]),
            'before'   => $compare !== null ? WorkNorm::percent(array_sum(array_column($compare, 'recorded')), array_sum(array_column($compare, 'norm'))) : null,
            'compare'  => $compare !== null,
            'prevStart' => $prevStart,
        ] + $totals->result();
    }

    /** Есть ли с чем сравнить месяц: прошлый записан целиком. */
    public static function comparable(CarbonImmutable $monthStart): bool
    {
        return $monthStart->gte(CarbonImmutable::parse(self::COMPARE_FROM, DayPhoto::TIMEZONE));
    }

    /**
     * Записано, норма и доля каждого за прошлый месяц. Нужна и экрану команды, и месяцу
     * одного человека.
     *
     * @return array<int, array{recorded: int, norm: int, percent: ?int}>
     */
    public function previousMonth(?array $circle, CarbonImmutable $monthStart): array
    {
        return $this->percents($circle, $monthStart->subMonthNoOverflow(), $monthStart);
    }

    /** Наступившие дни периода с записью: [с, до). */
    private function window(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $first = CarbonImmutable::parse(DayPhoto::FIRST_DAY, DayPhoto::TIMEZONE);

        return [$start->max($first), $end->min(DayPhoto::dayStart($this->now)->addDay())];
    }

    /**
     * Итог каждого дня каждого человека: сотрудник => полночь дня => цифры дня и суммы по
     * группам и клиентам (TeamTotals::tally).
     *
     * Прошедшие дни берутся из кэша: позавчера и раньше день уже не меняется (ночная
     * остановка в 03:00 дописывает только во вчера). Кэш на всю фирму, круг отбирается после,
     * поэтому главбух и руководитель пользуются одними и теми же днями. Заново считаются
     * вчера, сегодня и дни, которых в кэше нет; они грузятся одним разом.
     *
     * @return array<int, array<int, array>>
     */
    private function days(?array $circle, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (!$from->lt($to)) {
            return [];
        }

        $settled = DayPhoto::dayStart($this->now)->subDay(); // до этой полуночи дни окончательные
        $keys    = [];

        for ($d = $from; $d->lt($to) && $d->lt($settled); $d = $d->addDay()) {
            $keys[$d->getTimestamp()] = self::cacheKey($d);
        }

        $cached = $keys ? Cache::many(array_values($keys)) : [];
        $start  = null;

        foreach ($keys as $ts => $key) {
            if ($cached[$key] === null) {
                $start = $ts;
                break;
            }
        }

        // Считаем с первого дня без кэша, иначе только живые дни
        $computeFrom = $start !== null
            ? CarbonImmutable::createFromTimestamp($start, DayPhoto::TIMEZONE)
            : $settled->max($from);
        $fresh = $computeFrom->lt($to) ? $this->compute($computeFrom, $to) : [];

        $store = [];
        foreach ($keys as $ts => $key) {
            if ($cached[$key] === null) {
                $store[$key] = $fresh[$ts] ?? []; // пустой день тоже запоминаем
            }
        }
        if ($store) {
            Cache::putMany($store, self::CACHE_TTL);
        }

        $out = [];
        for ($d = $from; $d->lt($to); $d = $d->addDay()) {
            $ts = $d->getTimestamp();

            foreach ($fresh[$ts] ?? $cached[$keys[$ts] ?? ''] ?? [] as $employeeId => $summary) {
                if ($circle === null || in_array($employeeId, $circle, true)) {
                    $out[$employeeId][$ts] = $summary;
                }
            }
        }

        return $out;
    }

    /** Итоги дней всей фирмы из отрезков: полночь дня => сотрудник => цифры. */
    private function compute(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $photo  = new DayPhoto($this->now);
        $labels = $photo->labels(null, $from, $to);
        $out    = [];

        foreach ($photo->load(null, $from, $to) as $employeeId => $pieces) {
            foreach (PeriodPhoto::byDay($pieces, $from, $to) as $ts => $list) {
                $sum = $photo->summarize($list, $from, withRows: false, labels: $labels[$employeeId] ?? []);

                $out[$ts][(int) $employeeId] = [
                    'recorded'     => $sum['recorded'],
                    'unrecorded'   => $sum['unrecorded'],
                    'other'        => $sum['other'],
                    'lunch'        => $sum['lunch'],
                    'stopped'      => $sum['stopped'],
                    'stoppedCount' => $sum['stoppedCount'],
                    'running'      => $sum['running'],
                ] + TeamTotals::tally($list);
            }
        }

        return $out;
    }

    /** Ключ итогов дня фирмы. Версию сменить, если поменяется состав итога (v2: подписи пробелов). */
    public static function forget(CarbonImmutable $day): void
    {
        Cache::forget(self::cacheKey(DayPhoto::dayStart($day)));
    }

    /** Ключ итогов дня фирмы. */
    private static function cacheKey(CarbonImmutable $day): string
    {
        return 'work-photo:day:v2:' . TenantContext::id() . ':' . $day->format('Y-m-d');
    }

    /**
     * Записано (таймер и прочая работа) и норма каждого за прошлый период, для сравнения.
     *
     * @return array<int, array{recorded: int, norm: int, percent: ?int}>
     */
    private function percents(?array $circle, CarbonImmutable $start, CarbonImmutable $end): array
    {
        [$from, $to] = $this->window($start, $end);
        $days = $this->days($circle, $from, $to);
        $out  = [];

        foreach (TeamDay::people($circle, array_keys($days)) as $person) {
            $hired = WorkNorm::employment($person);
            $norm  = 0;

            for ($d = $from; $d->lt($to); $d = $d->addDay()) {
                $norm += WorkNorm::forDay($d, $this->now, $hired);
            }

            $recorded = array_sum(array_column($days[$person->id] ?? [], 'recorded'))
                + array_sum(array_column($days[$person->id] ?? [], 'other'));
            $out[$person->id] = ['recorded' => $recorded, 'norm' => $norm, 'percent' => WorkNorm::percent($recorded, $norm)];
        }

        return $out;
    }

    /**
     * «Насколько верить цифрам»: какая часть рабочего промежутка чем-то объяснена, таймером
     * или подписью. Обед не в счёт ни туда, ни сюда. null, если промежутка не было.
     */
    public static function trust(array $s): ?int
    {
        $explained = $s['recorded'] + $s['other'];
        $whole     = $explained + $s['unrecorded'];

        return $whole > 0 ? (int) round($explained / $whole * 100) : null;
    }

    /** Клетка дня в строке человека: насколько день записан. */
    private function cell(CarbonImmutable $day, ?array $s, int $norm): array
    {
        $percent = $s !== null ? WorkNorm::percent($s['recorded'] + $s['other'], $norm) : null;

        $level = match (true) {
            $s === null && $norm === 0 => 'off',      // выходной или ещё не работал
            $s === null                => 'none',     // будний без таймера
            $percent === null          => 'extra',    // работа в выходной
            $percent < 50              => 'low',
            $percent < 80              => 'mid',
            default                    => 'high',
        };

        return ['day' => $day, 'level' => $level, 'percent' => $percent, 'recorded' => $s['recorded'] ?? 0];
    }
}

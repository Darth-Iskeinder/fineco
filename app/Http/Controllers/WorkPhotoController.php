<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Tenant;
use App\Models\WorkGapLabel;
use App\Services\WorkPhoto\DayPhoto;
use App\Services\WorkPhoto\PeopleCircle;
use App\Services\WorkPhoto\PeriodPhoto;
use App\Services\WorkPhoto\TeamDay;
use App\Services\WorkPhoto\TeamPeriod;
use App\Services\WorkPhoto\WorkNorm;
use App\Support\Impersonation;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * «Фото рабочего дня»: человек видит свой день по таймеру БухЗадачника.
 *
 * Этап 2а (01.12.2026): один день, три цифры. Этап 2б: полоса «День по часам», лента дня,
 * раскладки по группам БП и клиентам (DayFeed). Этап 5а: «Команда за день» (TeamDay) у тех,
 * кто видит не только себя (PeopleCircle), щелчок по человеку открывает его день
 * (?employee=, только из своего круга). Этап 3а: неделя и месяц человека (?period=week|month,
 * PeriodPhoto) и доля от нормы (WorkNorm). Этап 3б: команда за неделю и месяц (TeamPeriod),
 * в месяце сравнение с прошлым, когда тот записан целиком. Вендор, зашедший в фирму, видит всю фирму. Сотрудникам
 * страница открывается флагом фирмы (work-photo:access --on), Fineco открыта 01.12.2026.
 */
class WorkPhotoController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless(self::visible(), 404);

        $now   = CarbonImmutable::now();
        $today = $now->setTimezone(DayPhoto::TIMEZONE)->startOfDay();
        $day   = $this->day($request, $today);

        $me     = auth('employee')->user();
        $circle = PeopleCircle::of($me, Impersonation::isActive());

        // Чужой день только из своего круга, иначе свой. Команда по умолчанию у тех, у кого она есть
        $asked    = (int) $request->query('employee');
        $employee = $me;

        if ($asked && $asked !== $me->id && PeopleCircle::includes($circle, $asked)) {
            $employee = Employee::withTrashed()->with('role:id,display_name')->find($asked) ?? $me;
        }

        $hasTeam = PeopleCircle::hasTeam($circle);
        $view    = match (true) {
            $employee->id !== $me->id                         => 'person',
            $hasTeam && $request->query('view') !== 'me'      => 'team',
            default                                           => 'me',
        };

        $period = $this->period($request);
        [$prev, $next] = $this->neighbours($period, $day, $today);

        $range = $view !== 'team' && $period !== 'day' ? (new PeriodPhoto($now))->build($employee, $period, $day) : null;

        // Месяц человека: доля нормы прошлого месяца рядом, когда тот записан целиком
        if ($range && $period === PeriodPhoto::MONTH && TeamPeriod::comparable($range['start'])) {
            $range['before'] = (new TeamPeriod($now))->previousMonth([(int) $employee->id], $range['start'])[$employee->id]['percent'] ?? null;
            $range['prevStart'] = $range['start']->subMonthNoOverflow();
        }

        return view('work-photo.index', [
            'view'     => $view,
            'hasTeam'  => $hasTeam,
            'period'   => $period,
            'team'     => $view === 'team' && $period === 'day' ? (new TeamDay($now))->build($circle, $day) : null,
            'teamRange'=> $view === 'team' && $period !== 'day' ? (new TeamPeriod($now))->build($circle, $period, $day) : null,
            'photo'    => $view !== 'team' && $period === 'day' ? (new DayPhoto($now))->build($employee, $day) : null,
            'range'    => $range,
            'norm'     => WorkNorm::forDay($day, $now, WorkNorm::employment($employee)),
            'employee' => $employee,
            'canLabel' => $employee->id === $me->id,
            'day'      => $day,
            'isToday'  => $day->equalTo($today),
            'hasToday' => $period === 'day' ? $day->equalTo($today) : PeriodPhoto::start($period, $day)->equalTo(PeriodPhoto::start($period, $today)),
            'prev'     => $prev,
            'next'     => $next,
        ]);
    }

    /**
     * Подписать пробел своего дня кнопкой (этап 4) или снять подпись (пустой label).
     *
     * Только свой день: руководитель подпись видит, но поставить за человека не может. Пробел
     * сверяется с пересчитанным днём, подделать промежуток нельзя. Итог дня в кэше команды
     * сбрасывается, чтобы неделя и месяц сразу показали подпись.
     */
    public function label(Request $request): RedirectResponse
    {
        abort_unless(self::visible(), 404);

        $data = $request->validate([
            'date'  => ['required', 'date_format:Y-m-d'],
            'start' => ['required', 'integer'],
            'end'   => ['required', 'integer', 'gt:start'],
            'label' => ['nullable', Rule::in(array_keys(WorkGapLabel::LABELS))],
        ]);

        $me    = auth('employee')->user();
        $now   = CarbonImmutable::now();
        $today = $now->setTimezone(DayPhoto::TIMEZONE)->startOfDay();
        $day   = $this->day(new Request(['date' => $data['date']]), $today);
        $start = (int) $data['start'];
        $end   = (int) $data['end'];

        // Промежуток с экрана должен лежать внутри настоящего пробела, точного совпадения не
        // ждём: сегодня последний пробел тянется до «сейчас» и, пока человек выбирал кнопку,
        // стал длиннее (Аделя, Fineco, 03.12.2026: каждое нажатие давало 422). Подписываем
        // то, что было на экране. Если там уже шёл таймер, пробела нет: просим обновить.
        $gap = collect((new DayPhoto($now))->build($me, $day)['feed'])
            ->first(fn ($row) => $row['type'] === 'gap' && $row['start'] <= $start && $end <= $row['end']);

        if ($gap === null) {
            return redirect()->to(url()->previous())
                ->with('error', 'Этот промежуток изменился, пока страница была открыта. Обновите страницу и выберите ещё раз.');
        }

        DB::transaction(function () use ($me, $start, $end, $data) {
            // Подписи не накладываются: прежняя на этом промежутке уходит
            WorkGapLabel::where('employee_id', $me->id)
                ->where('started_at', '<', CarbonImmutable::createFromTimestampUTC($end))
                ->where('ended_at', '>', CarbonImmutable::createFromTimestampUTC($start))
                ->delete();

            if ($data['label'] ?? null) {
                WorkGapLabel::create([
                    'employee_id' => $me->id,
                    'started_at'  => CarbonImmutable::createFromTimestampUTC($start),
                    'ended_at'    => CarbonImmutable::createFromTimestampUTC($end),
                    'label'       => $data['label'],
                ]);
            }
        });

        TeamPeriod::forget($day);

        return redirect()->to(url()->previous() . '#gap-' . $start);
    }

    /** ?period=week|month, иначе день. */
    private function period(Request $request): string
    {
        return in_array($request->query('period'), [PeriodPhoto::WEEK, PeriodPhoto::MONTH], true)
            ? $request->query('period')
            : 'day';
    }

    /**
     * Соседние день, неделя или месяц для стрелок. Неделя и месяц адресуются своим первым днём.
     * Назад можно, пока в периоде есть дни записи, вперёд, пока период уже начался.
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    private function neighbours(string $period, CarbonImmutable $day, CarbonImmutable $today): array
    {
        $first = CarbonImmutable::parse(DayPhoto::FIRST_DAY, DayPhoto::TIMEZONE);

        if ($period === 'day') {
            return [$day->subDay()->gte($first) ? $day->subDay() : null, $day->addDay()->lte($today) ? $day->addDay() : null];
        }

        $start = PeriodPhoto::start($period, $day);
        $prev  = $period === PeriodPhoto::MONTH ? $start->subMonthNoOverflow() : $start->subWeek();
        $next  = PeriodPhoto::end($period, $start);

        // Неделя 23–29 ноября адресуется 28.11: раньше начала записи дату страница не примет
        return [PeriodPhoto::end($period, $prev)->gt($first) ? $prev->max($first) : null, $next->lte($today) ? $next : null];
    }

    /** «неделя 1–7 декабря», «неделя 30 ноября – 6 декабря», «декабрь 2026». */
    public static function periodTitle(array $range): string
    {
        [$a, $b] = [$range['start'], $range['lastDay']];

        if ($range['period'] === PeriodPhoto::MONTH) {
            return self::MONTHS[$a->month] . ' ' . $a->year;
        }

        return 'неделя ' . ($a->month === $b->month
            ? $a->day . '–' . $b->day . ' ' . self::MONTHS_GEN[$b->month]
            : $a->day . ' ' . self::MONTHS_GEN[$a->month] . ' – ' . $b->day . ' ' . self::MONTHS_GEN[$b->month]);
    }

    public const MONTHS = [1 => 'январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'];

    /** «в ноябре 62%»: сравнение с прошлым месяцем. */
    public const MONTHS_PREP = [1 => 'в январе', 'в феврале', 'в марте', 'в апреле', 'в мае', 'в июне', 'в июле', 'в августе', 'в сентябре', 'в октябре', 'в ноябре', 'в декабре'];

    public const WEEKDAYS_SHORT = [1 => 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];

    /**
     * Видна ли страница. Вендору всегда. Сотрудникам при включённом флаге фирмы и доступе к
     * БухЗадачнику: таймер живёт там, без него страница пустая. Зовётся из меню на каждой
     * странице, поэтому ответ запоминается на запрос.
     */
    public static function visible(): bool
    {
        if (Impersonation::isActive()) {
            return true;
        }

        $employee = auth('employee')->user();
        if (!$employee) {
            return false;
        }

        $attributes = request()->attributes;
        $key        = 'work-photo.visible.' . $employee->id;

        if (!$attributes->has($key)) {
            $attributes->set($key, $employee->hasAccessToModule('buhtasks')
                && (bool) Tenant::find(TenantContext::id())?->workPhotoEnabled());
        }

        return $attributes->get($key);
    }

    /** «2 ч 05 мин», «35 мин», «меньше минуты». */
    public static function duration(int $seconds): string
    {
        $minutes = intdiv($seconds, 60);

        if ($minutes === 0) {
            return $seconds > 0 ? 'меньше минуты' : '0 мин';
        }

        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return $h > 0 ? sprintf('%d ч %02d мин', $h, $m) : $m . ' мин';
    }

    public const WEEKDAYS = [1 => 'понедельник', 'вторник', 'среда', 'четверг', 'пятница', 'суббота', 'воскресенье'];

    public const MONTHS_GEN = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];

    /** «1 декабря, вторник». */
    public static function dayTitle(CarbonImmutable $day): string
    {
        return $day->day . ' ' . self::MONTHS_GEN[$day->month] . ', ' . self::WEEKDAYS[$day->dayOfWeekIso];
    }

    /** Выбранный день (?date=2026-12-01): не раньше начала записи и не в будущем. */
    private function day(Request $request, CarbonImmutable $today): CarbonImmutable
    {
        $raw = (string) $request->query('date');

        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $today;
        }

        $day   = CarbonImmutable::createFromFormat('!Y-m-d', $raw, DayPhoto::TIMEZONE);
        $first = CarbonImmutable::parse(DayPhoto::FIRST_DAY, DayPhoto::TIMEZONE);

        return $day->lt($first) || $day->gt($today) ? $today : $day;
    }
}

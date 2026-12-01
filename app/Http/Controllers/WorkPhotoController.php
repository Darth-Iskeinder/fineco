<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Tenant;
use App\Services\WorkPhoto\DayPhoto;
use App\Services\WorkPhoto\PeopleCircle;
use App\Services\WorkPhoto\TeamDay;
use App\Support\Impersonation;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * «Фото рабочего дня»: человек видит свой день по таймеру БухЗадачника.
 *
 * Этап 2а (01.12.2026): один день, три цифры. Этап 2б: полоса «День по часам», лента дня,
 * раскладки по группам БП и клиентам (DayFeed). Этап 5а: «Команда за день» (TeamDay) у тех,
 * кто видит не только себя (PeopleCircle), щелчок по человеку открывает его день
 * (?employee=, только из своего круга). Вендор, зашедший в фирму, видит всю фирму. Сотрудникам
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

        $first = CarbonImmutable::parse(DayPhoto::FIRST_DAY, DayPhoto::TIMEZONE);
        $prev  = $day->subDay();
        $next  = $day->addDay();

        return view('work-photo.index', [
            'view'     => $view,
            'hasTeam'  => $hasTeam,
            'team'     => $view === 'team' ? (new TeamDay($now))->build($circle, $day) : null,
            'photo'    => $view === 'team' ? null : (new DayPhoto($now))->build($employee, $day),
            'employee' => $employee,
            'day'      => $day,
            'isToday'  => $day->equalTo($today),
            'prev'     => $prev->gte($first) ? $prev : null,
            'next'     => $next->lte($today) ? $next : null,
        ]);
    }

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

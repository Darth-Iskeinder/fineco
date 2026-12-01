@extends('layouts.app')
@section('title', 'Фото рабочего дня')
@section('page-title', 'Фото рабочего дня')

@section('content')
@php
    use App\Http\Controllers\WorkPhotoController as Page;

    // Адрес с тем же человеком, вкладкой и периодом, меняется только то, что передали
    $url = fn (array $change) => route('work-photo.index', array_filter(array_merge([
        'date'     => $isToday ? null : $day->format('Y-m-d'),
        'employee' => $view === 'person' ? $employee->id : null,
        'view'     => $view === 'me' && $hasTeam ? 'me' : null,
        'period'   => $period === 'day' ? null : $period,
    ], $change), fn ($v) => $v !== null));

    $span  = $range ?? $teamRange; // неделя или месяц, человека или команды
    $title = match (true) {
        $teamRange !== null => 'Команда · ' . Page::periodTitle($teamRange),
        $view === 'team'   => 'Команда · ' . Page::dayTitle($day),
        $range !== null    => $employee->full_name . ' · ' . Page::periodTitle($range),
        default            => $employee->full_name . ' · ' . Page::dayTitle($day),
    };

    $navLabel = match ($period) {
        'week'  => $span['start']->format('d.m') . '–' . $span['lastDay']->format('d.m'),
        'month' => mb_convert_case(Page::MONTHS[$span['start']->month], MB_CASE_TITLE) . ' ' . $span['start']->year,
        default => $day->format('d.m.Y'),
    };
@endphp

<div class="space-y-4">

    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            @if ($view === 'person')
                <a href="{{ $url(['employee' => null, 'view' => null]) }}" class="text-sm text-indigo-600 hover:text-indigo-800" data-back>← Команда</a>
            @endif
            <h2 class="text-lg font-semibold text-slate-900">{{ $title }}</h2>
            <p class="text-sm text-slate-500">
                Время по таймеру БухЗадачника. Пробелы между задачами не упрёк: таймер включают не на всё.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            {{-- День, неделя, месяц: дата остаётся, меняется только размах --}}
            <div class="inline-flex rounded-lg border border-slate-200 bg-white p-0.5 text-sm" data-periods>
                @foreach (['day' => 'День', 'week' => 'Неделя', 'month' => 'Месяц'] as $key => $label)
                    <a href="{{ $url(['period' => $key === 'day' ? null : $key]) }}"
                       @class(['rounded-md px-2.5 py-1 font-medium',
                               'bg-slate-900 text-white' => $period === $key,
                               'text-slate-600 hover:bg-slate-50' => $period !== $key])>{{ $label }}</a>
                @endforeach
            </div>

            @unless ($hasToday)
                <a href="{{ $url(['date' => null]) }}" class="rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-sm text-slate-700 hover:bg-slate-50">Сегодня</a>
            @endunless

            <div class="inline-flex items-center rounded-lg border border-slate-200 bg-white text-sm" data-day-nav>
                @if ($prev)
                    <a href="{{ $url(['date' => $prev->format('Y-m-d')]) }}" class="px-2.5 py-1.5 text-slate-500 hover:text-slate-900" aria-label="Назад">‹</a>
                @else
                    <span class="px-2.5 py-1.5 text-slate-300" aria-hidden="true">‹</span>
                @endif
                <span class="px-2 py-1.5 font-medium text-slate-800">{{ $navLabel }}</span>
                @if ($next)
                    <a href="{{ $url(['date' => $next->format('Y-m-d')]) }}" class="px-2.5 py-1.5 text-slate-500 hover:text-slate-900" aria-label="Вперёд">›</a>
                @else
                    <span class="px-2.5 py-1.5 text-slate-300" aria-hidden="true">›</span>
                @endif
            </div>
        </div>
    </div>

    @if ($hasTeam && $view !== 'person')
        {{-- Вкладки у того, кто видит не только себя --}}
        <div class="flex flex-wrap gap-2" data-tabs>
            @foreach (['team' => 'Команда', 'me' => 'Мой день'] as $key => $label)
                <a href="{{ $url(['view' => $key === 'me' ? 'me' : null]) }}"
                   @class(['rounded-full border px-4 py-1.5 text-sm font-medium transition-colors',
                           'border-slate-900 bg-slate-900 text-white' => $view === $key,
                           'border-slate-200 bg-white text-slate-700 hover:bg-slate-50' => $view !== $key])>{{ $label }}</a>
            @endforeach
        </div>
    @endif

    @if ($teamRange !== null)
        @include('work-photo._team_period', ['teamRange' => $teamRange, 'url' => $url])
    @elseif ($view === 'team')
        @include('work-photo._team', ['team' => $team, 'isToday' => $isToday, 'url' => $url])
    @elseif ($range !== null)
        @include('work-photo._period', ['range' => $range, 'url' => $url])
    @else
        @include('work-photo._day', ['photo' => $photo, 'isToday' => $isToday, 'norm' => $norm])
    @endif
</div>
@endsection

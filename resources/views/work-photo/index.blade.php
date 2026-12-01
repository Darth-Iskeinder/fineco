@extends('layouts.app')
@section('title', 'Фото рабочего дня')
@section('page-title', 'Фото рабочего дня')

@section('content')
@php
    use App\Http\Controllers\WorkPhotoController as Page;

    // Адрес с тем же человеком и вкладкой, меняется только то, что передали
    $url = fn (array $change) => route('work-photo.index', array_filter(array_merge([
        'date'     => $isToday ? null : $day->format('Y-m-d'),
        'employee' => $view === 'person' ? $employee->id : null,
        'view'     => $view === 'me' && $hasTeam ? 'me' : null,
    ], $change), fn ($v) => $v !== null));
@endphp

<div class="space-y-4">

    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            @if ($view === 'person')
                <a href="{{ $url(['employee' => null, 'view' => null]) }}" class="text-sm text-indigo-600 hover:text-indigo-800" data-back>← Команда</a>
            @endif
            <h2 class="text-lg font-semibold text-slate-900">
                {{ $view === 'team' ? 'Команда' : $employee->full_name }} · {{ Page::dayTitle($day) }}
            </h2>
            <p class="text-sm text-slate-500">
                Время по таймеру БухЗадачника. Пробелы между задачами не упрёк: таймер включают не на всё.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @unless ($isToday)
                <a href="{{ $url(['date' => null]) }}" class="rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-sm text-slate-700 hover:bg-slate-50">Сегодня</a>
            @endunless

            <div class="inline-flex items-center rounded-lg border border-slate-200 bg-white text-sm" data-day-nav>
                @if ($prev)
                    <a href="{{ $url(['date' => $prev->format('Y-m-d')]) }}" class="px-2.5 py-1.5 text-slate-500 hover:text-slate-900" aria-label="Предыдущий день">‹</a>
                @else
                    <span class="px-2.5 py-1.5 text-slate-300" aria-hidden="true">‹</span>
                @endif
                <span class="px-2 py-1.5 font-medium text-slate-800">{{ $day->format('d.m.Y') }}</span>
                @if ($next)
                    <a href="{{ $url(['date' => $next->format('Y-m-d')]) }}" class="px-2.5 py-1.5 text-slate-500 hover:text-slate-900" aria-label="Следующий день">›</a>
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

    @if ($view === 'team')
        @include('work-photo._team', ['team' => $team, 'isToday' => $isToday, 'url' => $url])
    @else
        @include('work-photo._day', ['photo' => $photo, 'isToday' => $isToday])
    @endif
</div>
@endsection

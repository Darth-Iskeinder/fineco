@extends('layouts.app')
@section('title', 'Фото рабочего дня')
@section('page-title', 'Фото рабочего дня')

@section('content')
@php
    use App\Http\Controllers\WorkPhotoController as Page;
    use App\Http\Controllers\MicroworldController as Words;

    $url = fn (array $change) => route('work-photo.index', array_filter(array_merge([
        'date'     => $isToday ? null : $day->format('Y-m-d'),
        'employee' => $vendor ? $employee->id : null,
    ], $change), fn ($v) => $v !== null));

    $rows = $photo['rows'];
@endphp

<div class="space-y-4">

    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 class="text-lg font-semibold text-slate-900">{{ $employee->full_name }} · {{ Page::dayTitle($day) }}</h2>
            <p class="text-sm text-slate-500">
                Время по таймеру БухЗадачника. Пробелы между задачами не упрёк: таймер включают не на всё.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($vendor)
                {{-- Вендор смотрит день выбранного сотрудника --}}
                <form method="get" action="{{ route('work-photo.index') }}">
                    @unless ($isToday)
                        <input type="hidden" name="date" value="{{ $day->format('Y-m-d') }}">
                    @endunless
                    <select name="employee" onchange="this.form.submit()"
                            class="rounded-lg border border-slate-200 bg-white px-2 py-1.5 text-sm text-slate-700">
                        @foreach ($choices as $c)
                            <option value="{{ $c->id }}" @selected($c->id === $employee->id)>{{ $c->full_name }}{{ $c->role ? ' · ' . $c->role->display_name : '' }}</option>
                        @endforeach
                    </select>
                </form>
            @endif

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

    <div class="rounded-2xl border border-slate-200 bg-white p-5" data-day-card>
        @if (count($rows) === 0)
            <p class="text-sm text-slate-500" data-empty>
                @if ($isToday)
                    Сегодня таймер ещё не запускали.
                @else
                    В этот день таймер не запускали.
                @endif
            </p>
        @else
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3" data-counters>
                <div class="rounded-xl bg-emerald-50 px-3 py-2">
                    <p class="text-xs text-emerald-700">Записано по таймеру</p>
                    <p class="text-xl font-semibold text-emerald-700" data-recorded>{{ Page::duration($photo['recorded']) }}</p>
                    @if ($photo['running'])
                        <p class="text-xs text-emerald-700">таймер идёт сейчас</p>
                    @endif
                </div>
                <div class="rounded-xl bg-slate-50 px-3 py-2">
                    <p class="text-xs text-slate-600">Первый старт и последняя остановка</p>
                    <p class="text-xl font-semibold text-slate-700" data-span>
                        с {{ $photo['first']->format('H:i') }} до {{ $photo['running'] ? 'сейчас' : $photo['last']->format('H:i') }}
                    </p>
                </div>
                <div class="rounded-xl bg-slate-50 px-3 py-2">
                    <p class="text-xs text-slate-600">Не учтено между ними</p>
                    <p class="text-xl font-semibold text-slate-700" data-unrecorded>{{ Page::duration($photo['unrecorded']) }}</p>
                    <p class="text-xs text-slate-400">обед, звонки, то, что без таймера</p>
                </div>
            </div>

            @if ($photo['stoppedCount'] > 0)
                <p class="mt-3 rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-700" data-stopped>
                    Таймер забыли выключить {{ Words::plural($photo['stoppedCount'], ['раз', 'раза', 'раз']) }}, его остановила система.
                    Эти {{ Page::duration($photo['stopped']) }} в «Записано» не вошли.
                </p>
            @endif
        @endif
    </div>

    @if (count($rows) > 0)
        <div class="rounded-2xl border border-slate-200 bg-white p-5" data-tasks x-data="{ all: false }">
            <p class="text-sm font-medium text-slate-700">
                Задачи за день
                <span class="ml-1 rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-600">{{ count($rows) }}</span>
            </p>

            <div class="mt-3 overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-left text-xs text-slate-400">
                            <th class="py-2 pr-3 font-medium">Задача</th>
                            <th class="py-2 pr-3 font-medium">Клиент</th>
                            <th class="py-2 pr-3 font-medium">Начало</th>
                            <th class="py-2 pr-3 text-right font-medium">Заходов</th>
                            <th class="py-2 text-right font-medium">Время</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($rows as $r)
                            <tr @if ($loop->index >= 30) x-show="all" x-cloak @endif data-row>
                                <td class="py-2 pr-3 text-slate-800">
                                    @if ($r['task']['url'])
                                        <a href="{{ $r['task']['url'] }}" class="hover:text-indigo-600">{{ $r['task']['name'] }}</a>
                                    @else
                                        {{ $r['task']['name'] }}
                                    @endif
                                    @if ($r['running'])
                                        <span class="ml-1 rounded bg-emerald-50 px-1.5 py-0.5 text-xs text-emerald-700">идёт</span>
                                    @endif
                                    @if ($r['stopped'] > 0)
                                        <span class="ml-1 rounded bg-amber-50 px-1.5 py-0.5 text-xs text-amber-700"
                                              title="Таймер остановила система, это время не засчитано">остановлен системой, {{ Page::duration($r['stopped']) }}</span>
                                    @endif
                                </td>
                                <td class="py-2 pr-3 text-slate-600">{{ $r['task']['client'] }}</td>
                                <td class="py-2 pr-3 whitespace-nowrap text-slate-600">{{ $r['firstAt']->format('H:i') }}</td>
                                <td class="py-2 pr-3 text-right text-slate-600">{{ $r['visits'] }}</td>
                                <td class="py-2 text-right whitespace-nowrap font-semibold text-slate-800">{{ Page::duration($r['seconds']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if (count($rows) > 30)
                <button type="button" class="mt-2 text-sm text-indigo-600 hover:text-indigo-800"
                        x-show="!all" @click="all = true">Показать все {{ count($rows) }}</button>
            @endif
        </div>
    @endif
</div>
@endsection

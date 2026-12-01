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
        @php
            $bar   = $photo['bar'];
            $hatch = 'background: repeating-linear-gradient(135deg, #FDBA74 0 6px, #FFEDD5 6px 12px)';
        @endphp

        {{-- День по часам: куски по группам БП, штриховка там, где таймер не шёл --}}
        <div class="rounded-2xl border border-slate-200 bg-white p-5" data-bar>
            <p class="text-sm font-medium text-slate-700">День по часам</p>
            <div class="relative mt-3 h-10 overflow-hidden rounded-lg bg-slate-100">
                @foreach ($bar['blocks'] as $b)
                    <div class="absolute inset-y-0" title="{{ $b['title'] }}" data-block="{{ $b['kind'] }}"
                         style="left: {{ $b['left'] }}%; width: {{ $b['width'] }}%; border-right: 1px solid #fff;
                                {{ $b['kind'] === 'gap' ? $hatch : 'background: ' . $b['color'] }};
                                {{ $b['kind'] === 'stopped' ? 'opacity: .3' : '' }}"></div>
                @endforeach
            </div>
            <div class="mt-1 flex justify-between text-xs text-slate-400">
                @foreach ($bar['hours'] as $h)<span>{{ $h }}</span>@endforeach
            </div>
            <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-600" data-legend>
                @foreach ($photo['byGroup'] as $g)
                    <span class="inline-flex items-center gap-1.5"><span class="inline-block h-3 w-3 rounded" style="background: {{ $g['color'] }}"></span>{{ $g['name'] }}</span>
                @endforeach
                @if ($bar['gaps'])
                    <span class="inline-flex items-center gap-1.5"><span class="inline-block h-3 w-3 rounded" style="{{ $hatch }}"></span>Не учтено</span>
                @endif
                @if ($bar['stopped'])
                    <span class="inline-flex items-center gap-1.5"><span class="inline-block h-3 w-3 rounded bg-slate-400" style="opacity: .3"></span>Остановлен системой</span>
                @endif
            </div>
            <p class="mt-2 text-xs text-slate-400">Задачи короче 2 минут на полосе не видны, они в ленте строкой «Быстрые закрытия».</p>
        </div>

        <div class="flex flex-col gap-4 lg:flex-row lg:items-start">

            {{-- Лента дня --}}
            <div class="min-w-0 flex-1 rounded-2xl border border-slate-200 bg-white py-2" data-feed>
                <p class="px-5 pb-2 pt-3 text-sm font-medium text-slate-700">Лента дня</p>
                @foreach ($photo['feed'] as $row)
                    @if ($row['type'] === 'gap')
                        <div class="flex gap-3 border-t border-slate-100 bg-orange-50 px-5 py-2.5 text-sm" data-feed-gap>
                            <span class="w-24 shrink-0 tabular-nums text-slate-500">{{ $row['from'] }}–{{ $row['to'] }}</span>
                            <span class="w-1 shrink-0 self-stretch rounded" style="background: #FB923C"></span>
                            <span class="flex-1 text-orange-800">Не учтено</span>
                            <span class="shrink-0 tabular-nums text-orange-800">{{ Page::duration($row['seconds']) }}</span>
                        </div>
                    @elseif ($row['type'] === 'fast')
                        <div class="border-t border-slate-100" x-data="{ open: false }" data-feed-fast>
                            <button type="button" @click="open = !open" class="flex w-full gap-3 px-5 py-3 text-left text-sm hover:bg-slate-50">
                                <span class="w-24 shrink-0 tabular-nums text-slate-500">{{ $row['from'] }}–{{ $row['to'] }}</span>
                                <span class="w-1 shrink-0 self-stretch rounded bg-slate-300"></span>
                                <span class="flex-1 text-slate-800">
                                    Быстрые закрытия: {{ Words::plural($row['count'], ['задача', 'задачи', 'задач']) }}
                                    <span class="text-indigo-600" x-text="open ? 'скрыть' : 'показать'"></span>
                                </span>
                                <span class="shrink-0 font-semibold tabular-nums text-slate-800">{{ Page::duration($row['seconds']) }}</span>
                            </button>
                            <div x-show="open" x-cloak class="pb-2">
                                @foreach ($row['items'] as $it)
                                    @include('work-photo._task', ['row' => $it, 'compact' => true])
                                @endforeach
                            </div>
                        </div>
                    @else
                        <div class="border-t border-slate-100">
                            @include('work-photo._task', ['row' => $row, 'compact' => false])
                        </div>
                    @endif
                @endforeach
            </div>

            {{-- Раскладки --}}
            <div class="flex w-full flex-col gap-4 lg:w-80 lg:shrink-0">
                @foreach (['byGroup' => 'На что ушло время', 'byClient' => 'По клиентам'] as $key => $title)
                    <div class="rounded-2xl border border-slate-200 bg-white p-5" data-share="{{ $key }}">
                        <p class="text-sm font-medium text-slate-700">{{ $title }}</p>
                        <div class="mt-3 space-y-3">
                            @forelse ($photo[$key] as $s)
                                <div>
                                    <div class="flex justify-between gap-3 text-sm">
                                        <span class="text-slate-700">{{ $s['name'] }}</span>
                                        <span class="shrink-0 font-semibold tabular-nums text-slate-800">{{ Page::duration($s['seconds']) }}</span>
                                    </div>
                                    <div class="mt-1 h-2 overflow-hidden rounded-full bg-slate-100">
                                        <div class="h-full rounded-full" style="width: {{ $s['pct'] }}%; background: {{ $s['color'] ?? '#4F46E5' }}"></div>
                                    </div>
                                </div>
                            @empty
                                <p class="text-sm text-slate-500">Засчитанного времени нет.</p>
                            @endforelse
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    @endif
</div>
@endsection

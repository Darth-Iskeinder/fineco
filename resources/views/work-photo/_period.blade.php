{{-- Неделя или месяц одного человека: итоги, доля от нормы, строка на день, раскладки.
     Ждёт: $range (PeriodPhoto), $url (адрес страницы с заменой параметров). --}}
@php
    use App\Http\Controllers\WorkPhotoController as Page;
    use App\Http\Controllers\MicroworldController as Words;

    $isWeek = $range['period'] === 'week';
    $hatch  = 'background: repeating-linear-gradient(135deg, #FDBA74 0 4px, #FFEDD5 4px 8px)';
    $short  = [1 => 'янв', 'фев', 'мар', 'апр', 'мая', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек'];
@endphp

<div class="rounded-2xl border border-slate-200 bg-white p-5" data-period-card>
    @if ($range['worked'] === 0)
        <p class="text-sm text-slate-500" data-empty>
            {{ $isWeek ? 'На этой неделе таймер не запускали.' : 'В этом месяце таймер не запускали.' }}
        </p>
    @else
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4" data-counters>
            <div class="rounded-xl bg-emerald-50 px-3 py-2">
                <p class="text-xs text-emerald-700">Записано по таймеру</p>
                <p class="text-xl font-semibold text-emerald-700" data-recorded>{{ Page::duration($range['recorded']) }}</p>
                @if ($range['running'])
                    <p class="text-xs text-emerald-700">таймер идёт сейчас</p>
                @endif
            </div>
            <div class="rounded-xl bg-slate-50 px-3 py-2" data-norm>
                <p class="text-xs text-slate-600">Доля от нормы</p>
                @if ($range['percent'] !== null)
                    <p class="text-xl font-semibold text-slate-700">{{ $range['percent'] }}%</p>
                    <p class="text-xs text-slate-400">из {{ Page::duration($range['norm']) }}</p>
                    @if (array_key_exists('before', $range))
                        <p class="text-xs text-slate-500" data-before>
                            {{ Page::MONTHS_PREP[$range['prevStart']->month] }} {{ $range['before'] !== null ? $range['before'] . '%' : 'нормы не было' }}
                        </p>
                    @endif
                @else
                    <p class="text-xl font-semibold text-slate-400">нет нормы</p>
                    <p class="text-xs text-slate-400">будних дней с записью таймера нет</p>
                @endif
            </div>
            <div class="rounded-xl bg-slate-50 px-3 py-2">
                <p class="text-xs text-slate-600">Не учтено</p>
                <p class="text-xl font-semibold text-slate-700" data-unrecorded>{{ Page::duration($range['unrecorded']) }}</p>
                <p class="text-xs text-slate-400">между первым стартом и последней остановкой</p>
            </div>
            <div class="rounded-xl bg-slate-50 px-3 py-2">
                <p class="text-xs text-slate-600">В среднем за день с таймером</p>
                <p class="text-xl font-semibold text-slate-700">{{ Page::duration(intdiv($range['recorded'], $range['worked'])) }}</p>
                <p class="text-xs text-slate-400">{{ Words::plural($range['worked'], ['день', 'дня', 'дней']) }} с таймером</p>
            </div>
        </div>

        @if ($range['stoppedCount'] > 0)
            <p class="mt-3 rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-700" data-stopped>
                Таймер забыли выключить {{ Words::plural($range['stoppedCount'], ['раз', 'раза', 'раз']) }}, его остановила система.
                Эти {{ Page::duration($range['stopped']) }} в «Записано» не вошли.
            </p>
        @endif

        <p class="mt-3 text-xs text-slate-400">
            Норма 8 ч в будни, сегодня считается до текущего часа. Таймер включают не на всё, поэтому это доля записанного, а не сколько человек работал.
        </p>
    @endif
</div>

@if ($range['worked'] > 0)
    <div class="flex flex-col gap-4 lg:flex-row lg:items-start">

        {{-- Строка на каждый день: будни всегда, выходные, только если работали --}}
        <div class="min-w-0 flex-1 rounded-2xl border border-slate-200 bg-white py-2" data-days>
            <div class="flex items-baseline justify-between gap-3 px-5 pb-2 pt-3">
                <p class="text-sm font-medium text-slate-700">{{ $isWeek ? 'Дни недели' : 'Дни месяца' }}</p>
                <p class="text-xs text-slate-400">{{ $range['hours'][0] ?? '' }}–{{ end($range['hours']) }}</p>
            </div>
            @foreach ($range['days'] as $d)
                @php $href = $url(['date' => $d['day']->format('Y-m-d'), 'period' => null]); @endphp
                <a href="{{ $href }}" @class(['flex items-center gap-4 border-t border-slate-100 px-5 py-2.5 text-sm hover:bg-slate-50',
                                              'bg-indigo-50/40' => $d['isToday']]) data-day="{{ $d['day']->format('Y-m-d') }}">
                    <span class="w-20 shrink-0 text-slate-700">
                        <span class="font-medium">{{ Page::WEEKDAYS_SHORT[$d['day']->dayOfWeekIso] }}, {{ $d['day']->day }} {{ $short[$d['day']->month] }}</span>
                        @if ($d['isToday'])
                            <span class="block text-xs text-indigo-600">сегодня</span>
                        @endif
                    </span>

                    @if ($d['empty'])
                        <span class="flex-1 text-slate-400">{{ $d['isToday'] ? 'таймер ещё не запускали' : 'таймер не включали' }}</span>
                    @else
                        <span class="relative block h-5 min-w-0 flex-1 overflow-hidden rounded bg-slate-100">
                            @foreach ($d['bar']['blocks'] as $b)
                                <span class="absolute inset-y-0" title="{{ $b['title'] }}"
                                      style="left: {{ $b['left'] }}%; width: {{ $b['width'] }}%;
                                             {{ $b['kind'] === 'gap' ? $hatch : 'background: ' . $b['color'] }};
                                             {{ $b['kind'] === 'stopped' ? 'opacity: .3' : '' }}"></span>
                            @endforeach
                        </span>
                        <span class="w-24 shrink-0 text-right">
                            <span class="block font-semibold tabular-nums text-slate-800">{{ Page::duration($d['recorded']) }}</span>
                            <span class="block text-xs text-slate-400">
                                @if ($d['percent'] !== null)
                                    {{ $d['percent'] }}% нормы
                                @elseif ($d['running'])
                                    идёт
                                @else
                                    выходной
                                @endif
                            </span>
                        </span>
                        <span class="w-24 shrink-0 text-right tabular-nums text-slate-500" title="Не учтено">
                            <span class="block">{{ Page::duration($d['unrecorded']) }}</span>
                            <span class="block text-xs text-slate-400">не учтено</span>
                        </span>
                    @endif
                </a>
            @endforeach
        </div>

        <div class="flex w-full flex-col gap-4 lg:w-80 lg:shrink-0">
            @include('work-photo._shares', ['data' => $range, 'suffix' => $isWeek ? ' за неделю' : ' за месяц'])
        </div>
    </div>
@endif

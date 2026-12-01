{{-- День одного человека: цифры, полоса, лента, раскладки.
     Ждёт: $photo, $isToday, $norm (секунды нормы), $canLabel (свой день: можно подписывать пробелы). --}}
@php
    use App\Http\Controllers\WorkPhotoController as Page;
    use App\Http\Controllers\MicroworldController as Words;

    $rows    = $photo['rows'];
    $percent = \App\Services\WorkPhoto\WorkNorm::percent($photo['recorded'] + $photo['other'], $norm);
    $labels  = \App\Models\WorkGapLabel::LABELS;
@endphp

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
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4" data-counters>
            <div class="rounded-xl bg-emerald-50 px-3 py-2">
                <p class="text-xs text-emerald-700">Записано по таймеру</p>
                <p class="text-xl font-semibold text-emerald-700" data-recorded>{{ Page::duration($photo['recorded']) }}</p>
                @if ($photo['running'])
                    <p class="text-xs text-emerald-700">таймер идёт сейчас</p>
                @endif
            </div>
            <div class="rounded-xl bg-slate-50 px-3 py-2" data-other>
                <p class="text-xs text-slate-600">Прочая работа</p>
                <p class="text-xl font-semibold text-slate-700">{{ Page::duration($photo['other']) }}</p>
                <p class="text-xs text-slate-400">
                    {{ $photo['other'] === 0 && $canLabel ? 'подпишите пробелы в ленте ниже' : 'звонки, совещания, ожидание' }}
                </p>
            </div>
            <div class="rounded-xl bg-slate-50 px-3 py-2" data-norm>
                <p class="text-xs text-slate-600">Доля от нормы</p>
                @if ($percent !== null)
                    <p class="text-xl font-semibold text-slate-700">{{ $percent }}%</p>
                    <p class="text-xs text-slate-400">
                        {{ $isToday && $norm < \App\Services\WorkPhoto\WorkNorm::DAY_SECONDS ? 'из ' . Page::duration($norm) . ' к этому часу' : 'из 8 ч' }}
                    </p>
                @else
                    <p class="text-xl font-semibold text-slate-400">нет нормы</p>
                    <p class="text-xs text-slate-400">{{ $photo['day']->isWeekend() ? 'выходной' : 'рабочий день ещё не начался' }}</p>
                @endif
            </div>
            <div class="rounded-xl bg-slate-50 px-3 py-2">
                <p class="text-xs text-slate-600">Не учтено</p>
                <p class="text-xl font-semibold text-slate-700" data-unrecorded>{{ Page::duration($photo['unrecorded']) }}</p>
                <p class="text-xs text-slate-400" data-span>
                    {{ $norm > 0 ? 'от нормы, ' : '' }}таймер с {{ $photo['first']->format('H:i') }} до {{ $photo['running'] ? 'сейчас' : $photo['last']->format('H:i') }}@if ($photo['lunch'] > 0), обед {{ Page::duration($photo['lunch']) }}@endif
                </p>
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
                @continue(in_array($g['name'], $labels, true)) {{-- подписи пробелов ниже одной строкой «Прочая работа» --}}
                <span class="inline-flex items-center gap-1.5"><span class="inline-block h-3 w-3 rounded" style="background: {{ $g['color'] }}"></span>{{ $g['name'] }}</span>
            @endforeach
            @if ($bar['other'])
                <span class="inline-flex items-center gap-1.5"><span class="inline-block h-3 w-3 rounded" style="background: {{ \App\Models\WorkGapLabel::OTHER_COLOR }}"></span>Прочая работа</span>
            @endif
            @if ($bar['lunch'])
                <span class="inline-flex items-center gap-1.5"><span class="inline-block h-3 w-3 rounded" style="background: {{ \App\Models\WorkGapLabel::LUNCH_COLOR }}"></span>Обед</span>
            @endif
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
                    @php
                        $signed = $row['label'] !== null;
                        $lunch  = $signed && \App\Models\WorkGapLabel::isLunch($row['label']);
                        $stripe = $signed ? ($lunch ? \App\Models\WorkGapLabel::LUNCH_COLOR : \App\Models\WorkGapLabel::OTHER_COLOR) : '#FB923C';
                    @endphp
                    <div id="gap-{{ $row['start'] }}" @class(['flex gap-3 border-t border-slate-100 px-5 py-2.5 text-sm', 'bg-orange-50' => !$signed])
                         data-feed-gap="{{ $row['label'] ?? '' }}">
                        <span class="w-24 shrink-0 tabular-nums text-slate-500">{{ $row['from'] }}–{{ $row['to'] }}</span>
                        <span class="w-1 shrink-0 self-stretch rounded" style="background: {{ $stripe }}"></span>
                        <div class="min-w-0 flex-1">
                            <p @class(['text-orange-800' => !$signed, 'text-slate-800' => $signed]) x-data>
                                {{ $signed ? $row['labelName'] : ($canLabel ? 'Не учтено. Чем вы были заняты?' : 'Не учтено') }}
                                @if ($signed && $canLabel)
                                    <button type="button" class="ml-2 text-xs text-indigo-600 hover:text-indigo-800"
                                            @click="$el.closest('[data-feed-gap]').querySelector('[data-gap-buttons]').classList.toggle('hidden')">изменить</button>
                                @endif
                            </p>
                            @if ($canLabel)
                                {{-- Подпись кнопкой, повторный щелчок снимает. Свободного текста нет. У подписанного
                                     пробела кнопки спрятаны за «изменить», чтобы лента читалась. --}}
                                <form method="POST" action="{{ route('work-photo.label') }}" @class(['mt-1.5 flex flex-wrap gap-1.5', 'hidden' => $signed]) data-gap-buttons>
                                    @csrf
                                    <input type="hidden" name="date" value="{{ $photo['day']->format('Y-m-d') }}">
                                    <input type="hidden" name="start" value="{{ $row['start'] }}">
                                    <input type="hidden" name="end" value="{{ $row['end'] }}">
                                    @foreach ($labels as $key => $name)
                                        <button type="submit" name="label" value="{{ $row['label'] === $key ? '' : $key }}"
                                                @class(['rounded-full border px-3 py-1 text-xs font-medium transition-colors',
                                                        'border-indigo-600 bg-indigo-600 text-white' => $row['label'] === $key,
                                                        'border-slate-300 bg-white text-slate-700 hover:bg-slate-50' => $row['label'] !== $key])>{{ $name }}</button>
                                    @endforeach
                                </form>
                            @endif
                        </div>
                        <span @class(['shrink-0 tabular-nums', 'text-orange-800' => !$signed, 'text-slate-700' => $signed])>{{ Page::duration($row['seconds']) }}</span>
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
            @include('work-photo._shares', ['data' => $photo, 'suffix' => ''])
        </div>
    </div>
@endif

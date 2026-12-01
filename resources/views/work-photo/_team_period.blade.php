{{-- Команда за неделю или месяц: итоги, у каждого клетка на день, записано, доля нормы, не учтено.
     Ждёт: $teamRange (TeamPeriod), $url (адрес страницы с заменой параметров). --}}
@php
    use App\Http\Controllers\WorkPhotoController as Page;
    use App\Http\Controllers\MicroworldController as Words;

    $isWeek = $teamRange['period'] === 'week';
    $short  = [1 => 'янв', 'фев', 'мар', 'апр', 'мая', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек'];
    $prev   = $teamRange['compare'] ? Page::MONTHS_PREP[$teamRange['prevStart']->month] : null;

    // Цвет клетки: насколько день записан от нормы
    $cellStyle = [
        'off'   => 'background: #FFFFFF; box-shadow: inset 0 0 0 1px #E2E8F0',
        'none'  => 'background: repeating-linear-gradient(135deg, #FDBA74 0 3px, #FFEDD5 3px 6px)',
        'low'   => 'background: #A7F3D0',
        'mid'   => 'background: #34D399',
        'high'  => 'background: #047857',
        'extra' => 'background: #93C5FD',
    ];
    $cellTitle = fn ($c) => Page::WEEKDAYS_SHORT[$c['day']->dayOfWeekIso] . ', ' . $c['day']->day . ' ' . $short[$c['day']->month] . ': '
        . match ($c['level']) {
            'off'   => 'выходной',
            'none'  => 'таймер не включали',
            'extra' => Page::duration($c['recorded']) . ', выходной',
            default => Page::duration($c['recorded']) . ', ' . $c['percent'] . '% нормы',
        };
    $cellW = $isWeek ? 'width: 18px' : 'width: 9px';
@endphp

@if (count($teamRange['rows']) > 0)
    @include('work-photo._team_totals', ['totals' => $teamRange, 'suffix' => $isWeek ? ' за неделю' : ' за месяц'])
@endif

<div class="rounded-2xl border border-slate-200 bg-white py-2" data-team-period>
    @if (count($teamRange['rows']) === 0)
        <p class="px-5 py-3 text-sm text-slate-500" data-empty>
            {{ $isWeek ? 'На этой неделе таймер никто не запускал.' : 'В этом месяце таймер никто не запускал.' }}
        </p>
    @else
        <div class="flex flex-wrap items-baseline justify-between gap-3 px-5 pb-2 pt-3">
            <p class="text-sm font-medium text-slate-700">{{ $isWeek ? 'Кто чем был занят на неделе' : 'Нагрузка за месяц' }}</p>
            @if ($teamRange['percent'] !== null)
                <p class="text-sm text-slate-600" data-team-percent>
                    Команда записала <span class="font-semibold text-slate-800">{{ $teamRange['percent'] }}%</span> нормы
                    @if ($teamRange['before'] !== null)
                        <span class="text-slate-400">· {{ $prev }} {{ $teamRange['before'] }}%</span>
                    @endif
                    @if ($teamRange['trust'] !== null)
                        <span class="text-slate-400">·</span>
                        <span title="Какая часть рабочего времени объяснена таймером или подписью пробела. Обед не в счёт." data-trust>
                            объяснено <span class="font-semibold text-slate-800">{{ $teamRange['trust'] }}%</span> рабочего времени
                        </span>
                    @endif
                </p>
            @endif
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-xs text-slate-400">
                        <th class="px-5 py-2 font-medium">Сотрудник</th>
                        <th class="py-2 pr-4 font-medium">{{ $isWeek ? 'Дни' : 'Дни месяца' }}</th>
                        <th class="py-2 pr-4 text-right font-medium">Записано</th>
                        <th class="py-2 pr-4 text-right font-medium">Доля нормы</th>
                        <th class="py-2 pr-4 text-right font-medium">Не учтено</th>
                        <th class="py-2 pr-4 text-right font-medium">Объяснено</th>
                        <th class="py-2 pr-5 text-right font-medium">Дней с таймером</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($teamRange['rows'] as $r)
                        @php $href = $url(['employee' => $r['employee']->id, 'view' => null]); @endphp
                        <tr class="hover:bg-slate-50" data-person="{{ $r['employee']->id }}">
                            <td class="px-5 py-2.5">
                                <a href="{{ $href }}" class="font-medium text-slate-800 hover:text-indigo-600">{{ $r['employee']->full_name }}</a>
                                <p class="text-xs text-slate-400">{{ $r['employee']->role_name }}</p>
                            </td>
                            <td class="py-2.5 pr-4">
                                <a href="{{ $href }}" class="flex gap-0.5" aria-label="Дни: {{ $r['employee']->full_name }}">
                                    @foreach ($r['cells'] as $c)
                                        <span class="block h-5 shrink-0 rounded-sm" title="{{ $cellTitle($c) }}" data-cell="{{ $c['level'] }}"
                                              style="{{ $cellW }}; {{ $cellStyle[$c['level']] }}"></span>
                                    @endforeach
                                </a>
                            </td>
                            <td class="py-2.5 pr-4 text-right whitespace-nowrap">
                                <p class="font-semibold tabular-nums text-slate-800">{{ Page::duration($r['recorded']) }}</p>
                                @if ($r['other'] > 0)
                                    <p class="text-xs text-slate-500" data-other>прочая {{ Page::duration($r['other']) }}</p>
                                @endif
                                @if ($r['running'])
                                    <span class="rounded bg-emerald-50 px-1.5 py-0.5 text-xs text-emerald-700">идёт</span>
                                @endif
                                @if ($r['stoppedCount'] > 0)
                                    <span class="rounded bg-amber-50 px-1.5 py-0.5 text-xs text-amber-700"
                                          title="Таймер забыли выключить {{ Words::plural($r['stoppedCount'], ['раз', 'раза', 'раз']) }}. {{ Page::duration($r['stopped']) }} не засчитано">забыл таймер</span>
                                @endif
                            </td>
                            <td class="py-2.5 pr-4 text-right whitespace-nowrap tabular-nums">
                                <p class="text-slate-700">{{ $r['percent'] !== null ? $r['percent'] . '%' : 'нет нормы' }}</p>
                                @if ($teamRange['compare'])
                                    <p class="text-xs text-slate-400" data-before>
                                        {{ $prev }} {{ isset($r['before']['percent']) ? $r['before']['percent'] . '%' : 'нормы не было' }}
                                    </p>
                                @endif
                            </td>
                            <td class="py-2.5 pr-4 text-right whitespace-nowrap tabular-nums text-slate-600">{{ Page::duration($r['unrecorded']) }}</td>
                            <td class="py-2.5 pr-4 text-right whitespace-nowrap tabular-nums text-slate-600"
                                title="Какая часть рабочего времени объяснена таймером или подписью пробела">{{ $r['trust'] !== null ? $r['trust'] . '%' : '' }}</td>
                            <td class="py-2.5 pr-5 text-right whitespace-nowrap tabular-nums text-slate-600">{{ $r['worked'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="mt-1 flex flex-wrap gap-x-4 gap-y-1 border-t border-slate-100 px-5 pb-2 pt-3 text-xs text-slate-500" data-cells-legend>
            @foreach (['high' => 'от 80% нормы', 'mid' => '50–79%', 'low' => 'меньше 50%', 'none' => 'будний без таймера', 'extra' => 'работа в выходной', 'off' => 'выходной'] as $level => $label)
                <span class="inline-flex items-center gap-1.5">
                    <span class="inline-block h-3 w-3 rounded-sm" style="{{ $cellStyle[$level] }}"></span>{{ $label }}
                </span>
            @endforeach
        </div>
    @endif

    @if (count($teamRange['idle']) > 0)
        <p class="border-t border-slate-100 px-5 pt-3 pb-2 text-sm text-slate-500" data-idle>
            Таймер {{ $isWeek ? 'за неделю' : 'за месяц' }} не включали: {{ collect($teamRange['idle'])->pluck('full_name')->join(', ') }}.
        </p>
    @endif
</div>

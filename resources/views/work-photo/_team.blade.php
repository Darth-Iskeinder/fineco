{{-- Команда за день: итоги по группам и клиентам, люди с полосой дня и цифрами, кто не включал таймер, сейчас в работе.
     Ждёт: $team (TeamDay), $isToday, $url (адрес страницы с заменой параметров). --}}
@php
    use App\Http\Controllers\WorkPhotoController as Page;

    $hatch = 'background: repeating-linear-gradient(135deg, #FDBA74 0 4px, #FFEDD5 4px 8px)';
@endphp

@if (count($team['rows']) > 0)
    @include('work-photo._team_totals', ['totals' => $team, 'suffix' => ''])
@endif

<div class="rounded-2xl border border-slate-200 bg-white py-2" data-team>
    @if (count($team['rows']) === 0)
        <p class="px-5 py-3 text-sm text-slate-500" data-empty>
            {{ $isToday ? 'Сегодня таймер ещё никто не запускал.' : 'В этот день таймер никто не запускал.' }}
        </p>
    @else
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-xs text-slate-400">
                        <th class="px-5 py-2 font-medium">Сотрудник</th>
                        <th class="py-2 pr-4 font-medium" style="min-width: 200px; width: 34%">
                            <div class="flex justify-between">
                                <span>{{ $team['hours'][0] }}</span><span>{{ end($team['hours']) }}</span>
                            </div>
                        </th>
                        <th class="py-2 pr-4 text-right font-medium">Записано</th>
                        <th class="py-2 pr-4 text-right font-medium">Не учтено</th>
                        <th class="py-2 pr-5 text-right font-medium">Работал</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($team['rows'] as $r)
                        <tr class="hover:bg-slate-50" data-person="{{ $r['employee']->id }}">
                            <td class="px-5 py-2.5">
                                <a href="{{ $url(['employee' => $r['employee']->id, 'view' => null]) }}" class="font-medium text-slate-800 hover:text-indigo-600">{{ $r['employee']->full_name }}</a>
                                <p class="text-xs text-slate-400">{{ $r['employee']->role_name }}</p>
                            </td>
                            <td class="py-2.5 pr-4">
                                <a href="{{ $url(['employee' => $r['employee']->id, 'view' => null]) }}" class="relative block h-5 overflow-hidden rounded bg-slate-100" aria-label="День: {{ $r['employee']->full_name }}">
                                    @foreach ($r['bar']['blocks'] as $b)
                                        <span class="absolute inset-y-0" title="{{ $b['title'] }}"
                                              style="left: {{ $b['left'] }}%; width: {{ $b['width'] }}%;
                                                     {{ $b['kind'] === 'gap' ? $hatch : 'background: ' . $b['color'] }};
                                                     {{ $b['kind'] === 'stopped' ? 'opacity: .3' : '' }}"></span>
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
                                @if ($r['stopped'] > 0)
                                    <span class="rounded bg-amber-50 px-1.5 py-0.5 text-xs text-amber-700"
                                          title="Таймер забыли выключить, система остановила его. {{ Page::duration($r['stopped']) }} не засчитано">забыл таймер</span>
                                @endif
                            </td>
                            <td class="py-2.5 pr-4 text-right whitespace-nowrap tabular-nums text-slate-600">{{ Page::duration($r['unrecorded']) }}</td>
                            <td class="py-2.5 pr-5 text-right whitespace-nowrap tabular-nums text-slate-600">
                                {{ $r['first']->format('H:i') }}–{{ $r['running'] ? 'сейчас' : $r['last']->format('H:i') }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if (count($team['idle']) > 0)
        <p class="border-t border-slate-100 px-5 pt-3 pb-2 text-sm text-slate-500" data-idle>
            Таймер не включали: {{ collect($team['idle'])->pluck('full_name')->join(', ') }}.
        </p>
    @endif
</div>

@if ($isToday)
    {{-- Сейчас в работе: идущие таймеры, внизу, как договорились 28.11 --}}
    <div class="rounded-2xl border border-slate-200 bg-white p-5" data-now>
        <p class="text-sm font-medium text-slate-700">Сейчас в работе</p>
        @if (count($team['now']) === 0)
            <p class="mt-2 text-sm text-slate-500">Сейчас ни у кого таймер не идёт.</p>
        @else
            <div class="mt-2 divide-y divide-slate-100">
                @foreach ($team['now'] as $n)
                    <a href="{{ $url(['employee' => $n['employee']->id, 'view' => null]) }}" class="flex flex-wrap items-center gap-x-4 gap-y-1 py-2 text-sm hover:bg-slate-50">
                        <span class="inline-flex w-56 items-center gap-2 font-medium text-slate-800">
                            <span class="h-2 w-2 rounded-full bg-emerald-500"></span>{{ $n['employee']->full_name }}
                        </span>
                        <span class="min-w-0 flex-1 text-slate-600">
                            {{ $n['task']['client'] ? $n['task']['client'] . ' · ' : '' }}{{ $n['task']['name'] }}
                        </span>
                        <span class="whitespace-nowrap tabular-nums text-slate-500">с {{ $n['since'] }}, {{ Page::duration($n['seconds']) }}</span>
                    </a>
                @endforeach
            </div>
        @endif
    </div>
@endif

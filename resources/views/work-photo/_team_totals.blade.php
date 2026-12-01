{{-- Итоги команды: «Куда уходит время» по группам БП и «Самые тяжёлые клиенты» (этапы 5б и 3б).
     Ждёт: $totals (total, byGroup, heavy из TeamTotals), $suffix («», « за неделю»). --}}
@php
    use App\Http\Controllers\WorkPhotoController as Page;
    use App\Http\Controllers\MicroworldController as Words;
@endphp

<div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
    <div class="rounded-2xl border border-slate-200 bg-white p-5" data-team-groups>
        <div class="flex items-baseline justify-between gap-3">
            <p class="text-sm font-medium text-slate-700">Куда уходит время{{ $suffix }}</p>
            <p class="text-xs text-slate-400">всего записано {{ Page::duration($totals['total']) }}</p>
        </div>
        <div class="mt-3 space-y-3">
            @forelse ($totals['byGroup'] as $g)
                <div>
                    <div class="flex justify-between gap-3 text-sm">
                        <span class="text-slate-700">{{ $g['name'] }}</span>
                        <span class="shrink-0 tabular-nums text-slate-800">
                            <span class="font-semibold">{{ Page::duration($g['seconds']) }}</span>
                            <span class="text-xs text-slate-400">{{ $g['part'] }}%</span>
                        </span>
                    </div>
                    <div class="mt-1 h-2 overflow-hidden rounded-full bg-slate-100">
                        <div class="h-full rounded-full" style="width: {{ $g['pct'] }}%; background: {{ $g['color'] }}"></div>
                    </div>
                </div>
            @empty
                <p class="text-sm text-slate-500">Засчитанного времени нет.</p>
            @endforelse
        </div>
    </div>

    <div class="rounded-2xl border border-slate-200 bg-white p-5" data-team-heavy>
        <p class="text-sm font-medium text-slate-700">Самые тяжёлые клиенты{{ $suffix }}</p>
        <div class="mt-3 space-y-3">
            @forelse ($totals['heavy'] as $c)
                <div>
                    <div class="flex justify-between gap-3 text-sm">
                        <span class="min-w-0 truncate text-slate-700" title="{{ $c['name'] }}">{{ $c['name'] }}</span>
                        <span class="shrink-0 tabular-nums text-slate-800">
                            <span class="font-semibold">{{ Page::duration($c['seconds']) }}</span>
                            <span class="text-xs text-slate-400">{{ Words::plural($c['people'], ['человек', 'человека', 'человек']) }}</span>
                        </span>
                    </div>
                    <div class="mt-1 h-2 overflow-hidden rounded-full bg-slate-100">
                        <div class="h-full rounded-full" style="width: {{ $c['pct'] }}%; background: #4F46E5"></div>
                    </div>
                </div>
            @empty
                <p class="text-sm text-slate-500">Засчитанного времени по клиентам нет.</p>
            @endforelse
        </div>
    </div>
</div>

{{-- Строка задачи в ленте дня. Ждёт: $row (строка task из DayFeed), $compact (внутри «Быстрых закрытий»). --}}
@php
    use App\Http\Controllers\WorkPhotoController as Page;
@endphp

<div @class(['flex gap-3 px-5 text-sm', 'py-3' => !$compact, 'py-1.5' => $compact]) data-feed-task>
    <span class="w-24 shrink-0 tabular-nums text-slate-500">{{ $row['from'] }}–{{ $row['to'] }}</span>
    <span class="w-1 shrink-0 self-stretch rounded" style="background: {{ $row['color'] }}; {{ $row['stopped'] ? 'opacity: .3' : '' }}"></span>
    <div class="min-w-0 flex-1">
        @if ($row['client'])
            <p @class(['text-slate-800', 'font-semibold' => !$compact])>{{ $row['client'] }}</p>
        @endif
        <p class="text-slate-600">
            @if ($row['url'])
                <a href="{{ $row['url'] }}" class="hover:text-indigo-600">{{ $row['name'] }}</a>
            @else
                {{ $row['name'] }}
            @endif
        </p>
        @unless ($compact)
            <p class="text-xs text-slate-400">{{ $row['group'] }}{{ $row['adhoc'] ? ' · внеплановая' : '' }}</p>
        @endunless
    </div>
    <div class="flex shrink-0 flex-col items-end gap-1">
        @if ($row['stopped'])
            <span class="tabular-nums text-slate-400 line-through">{{ Page::duration($row['seconds']) }}</span>
            <span class="rounded bg-amber-50 px-1.5 py-0.5 text-xs text-amber-700"
                  title="Таймер забыли выключить, его остановила система. Это время не засчитано">остановлен системой</span>
        @else
            <span class="font-semibold tabular-nums text-slate-800">{{ Page::duration($row['seconds']) }}</span>
        @endif
        @if ($row['running'])
            <span class="rounded bg-emerald-50 px-1.5 py-0.5 text-xs text-emerald-700">идёт</span>
        @endif
    </div>
</div>

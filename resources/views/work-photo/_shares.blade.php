{{-- Раскладки «На что ушло время» и «По клиентам». Ждёт: $data (byGroup, byClient), $suffix («», « за неделю»). --}}
@php
    use App\Http\Controllers\WorkPhotoController as Page;
@endphp

@foreach (['byGroup' => 'На что ушло время' . $suffix, 'byClient' => 'По клиентам' . $suffix] as $key => $title)
    <div class="rounded-2xl border border-slate-200 bg-white p-5" data-share="{{ $key }}">
        <p class="text-sm font-medium text-slate-700">{{ $title }}</p>
        <div class="mt-3 space-y-3">
            @forelse ($data[$key] as $s)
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

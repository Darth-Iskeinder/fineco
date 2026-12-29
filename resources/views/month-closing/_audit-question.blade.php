{{-- Один вопрос автоаудита в карточке месяца (09.12.2026): что не сошлось, что ответил
     бухгалтер, файлы сверки и, если ход руководителя, кнопки решения.

     Файл открывается в окне просмотра на этой же странице: клик ловит monthClosingPage по
     data-doc. Ctrl-клик и средняя кнопка открывают вкладку, как у обычной ссылки.

     Ждёт $issue, $links, $canDecide, $keep (data-keep-* для возврата на место после решения). --}}
@php
    use App\Models\AutoAuditFindingMessage;
    use App\Models\AutoAuditResult;
    use App\Services\AutoAudit\AutoAuditClientBoard as AuditBoard;
    use App\Services\AutoAudit\AutoAuditRunner;
    use App\Services\AutoAudit\AutoAuditSources;

    $result  = $issue['result'];
    $finding = $issue['finding'];
    $last    = $finding?->messages->last();
    $answer  = $finding?->messages->whereIn('kind', [AutoAuditFindingMessage::EXPLAINED, AutoAuditFindingMessage::FIXED])->last();
    $chief   = $issue['turn'] === AuditBoard::TURN_CHIEF;
    $money   = fn ($v) => $v === null ? '—' : number_format((float) $v, 2, ',', ' ');
    $days    = fn (int $n) => AuditBoard::count($n, ['день', 'дня', 'дней']);
    $when    = fn ($m) => $m->created_at->copy()->setTimezone(config('app.display_timezone'))->format('d.m');

    // Файлы, которые читала проверка. Заменённый после проверки файл: показываем текущие.
    $docs = [];
    foreach ($result->sources ?? [] as $source) {
        $label = $source['label'] ?? (($source['side'] ?? null) === 'osv' ? 'ОСВ' : 'Отчёт');

        if ($url = $links->url($source)) {
            $docs[] = ['label' => $label, 'name' => $source['name'], 'url' => $url, 'replaced' => false];
        } else {
            foreach ($links->current($source) as $doc) {
                $docs[] = ['label' => $label, 'name' => $doc['name'], 'url' => $doc['url'], 'replaced' => true];
            }
        }
    }
@endphp
<li class="rounded-lg border border-slate-200 bg-white px-3 py-2.5 space-y-1.5 text-sm" data-question="{{ $result->id }}">
    @foreach ($result->ruleNumbers() as $number)
        <div class="font-medium text-slate-900">№{{ $number }} {{ AutoAuditRunner::RULES[$number]['name'] ?? '' }}</div>
    @endforeach

    @if ($result->outcome === AutoAuditResult::MISMATCH && !$result->sheetOnly())
        <div class="text-[13px] text-slate-500">
            {{ $result->leftTitle() }} <b class="font-semibold tabular-nums whitespace-nowrap text-slate-900">{{ $money($result->left_value) }}</b>,
            {{ $result->rightTitle() }} <b class="font-semibold tabular-nums whitespace-nowrap text-slate-900">{{ $money($result->right_value) }}</b>,
            разница <b class="font-semibold tabular-nums whitespace-nowrap text-slate-900">{{ $money($result->difference) }}</b>
        </div>
    @else
        <div class="text-[13px] text-slate-500">{{ AutoAuditResult::LABELS[$result->outcome] ?? $result->outcome }}@if ($result->reason): {{ $result->reason }}@endif</div>
    @endif

    <div class="rounded-md bg-slate-50 px-2.5 py-1.5 text-[13px] text-slate-700 space-y-0.5">
        @if ($chief)
            <div><span class="font-semibold text-violet-700">Ждёт вашего решения</span>, висит {{ $days($issue['days']) }}</div>
            @if ($answer)
                <div><b class="font-semibold">{{ AutoAuditSources::shortName($answer->authorName()) }}</b>, {{ $when($answer) }}: «{{ $answer->body ?: AutoAuditFindingMessage::LABELS[$answer->kind] }}»</div>
            @endif
        @else
            <div><span class="font-semibold text-amber-700">Ждёт ответа бухгалтера</span>, висит {{ $days($issue['days']) }}</div>
            @if ($last?->kind === AutoAuditFindingMessage::REJECTED)
                <div>Ответ не принят, {{ AutoAuditSources::shortName($last->authorName()) }}, {{ $when($last) }}: «{{ $last->body }}»</div>
            @endif
        @endif
    </div>

    @if ($docs)
        <div class="flex flex-wrap gap-x-3 gap-y-1 text-[13px]">
            @foreach ($docs as $doc)
                <span>
                    <span class="text-slate-400">{{ $doc['label'] }}@if ($doc['replaced']), заменён@endif:</span>
                    <a href="{{ $doc['url'] }}" target="_blank" data-doc="{{ json_encode(['name' => $doc['name'], 'url' => $doc['url']]) }}"
                       class="text-indigo-600 hover:underline">{{ $doc['name'] }}</a>
                </span>
            @endforeach
        </div>
    @endif

    @if ($chief && $canDecide && $finding)
        @include('auto-audit._decide', ['finding' => $finding, 'result' => $result, 'keep' => $keep])
    @endif
</li>

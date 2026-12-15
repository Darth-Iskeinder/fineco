<?php

namespace App\Http\Controllers;

use App\Models\AutoAuditDocumentRead;
use App\Models\Client;
use App\Models\Tenant;
use App\Services\AutoAudit\AutoAuditQuestions;
use App\Services\AutoAudit\AutoAuditSources;
use App\Services\AutoAudit\SourceDocumentLinks;
use App\Services\MonthClosing\MonthClosingBoard;
use App\Support\Impersonation;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * «Закрытие месяца»: закрыт ли месяц каждого клиента, по фирме и по главбухам.
 *
 * Первый шаг (10.11.2026): только чтение, из того, что уже есть. Видят вендор, зашедший в
 * фирму, и руководитель, если фирме открыли страницу (month-closing:access --on).
 * С 14.12.2026 главбух (--chiefs-on): только клиенты, где он главбух выбранного месяца,
 * и своя плитка; без плитки фирмы, чипов и решений. Остальным 404. Карточка клиента приходит отдельным запросом по клику.
 */
class MonthClosingController extends Controller
{
    /** Цвета клеток: как на макете, сплошная заливка с белым знаком. */
    public const STYLES = [
        MonthClosingBoard::CLOSED  => ['cell' => 'bg-emerald-600 text-white',                           'dot' => 'bg-emerald-600', 'badge' => 'bg-emerald-50 text-emerald-700'],
        MonthClosingBoard::OVERDUE => ['cell' => 'bg-red-600 text-white',                               'dot' => 'bg-red-600',     'badge' => 'bg-red-50 text-red-700'],
        MonthClosingBoard::CHIEF   => ['cell' => 'bg-violet-600 text-white',                            'dot' => 'bg-violet-600',  'badge' => 'bg-violet-50 text-violet-700'],
        MonthClosingBoard::OPEN    => ['cell' => 'border border-dashed border-slate-300 text-slate-400', 'dot' => 'border border-dashed border-slate-400', 'badge' => 'bg-slate-100 text-slate-600'],
        MonthClosingBoard::NONE    => ['cell' => 'text-slate-200',                                       'dot' => 'bg-slate-200',   'badge' => 'bg-slate-50 text-slate-400'],
    ];

    public const MONTHS = [1 => 'Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь', 'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь'];

    public function index(Request $request): View
    {
        $this->allowedOnly();

        $today  = CarbonImmutable::now()->startOfDay();
        $focus  = $this->focus($request, $today);
        $months = MonthClosingBoard::window($focus, $today);
        $data   = (new MonthClosingBoard($today))->build($months);
        $key    = $focus->format('Y-m');

        $employees = $data['employees'];
        $name      = fn (?int $id) => $id ? ($employees[$id] ?? 'сотрудник удалён') : 'без главбуха';
        $rows      = collect($data['rows']);

        // Главбух видит только себя: его отбор стоит всегда, адрес его не меняет.
        $own   = self::ownChief();
        $chief = $own !== null ? (string) $own : ((string) $request->query('chief') ?: null);
        $chief = in_array($chief, ['none', 'unknown'], true) || ctype_digit((string) $chief) ? $chief : null;

        // Главбух строки за выбранный месяц: кто вёл клиента в срок закрытия, а не нынешний
        // ответственный (см. MonthClosingBoard::monthChief). 'unknown' = пришёл позже срока.
        $keyOf = fn (array $r) => $r['cells'][$key]['chiefUnknown'] ? 'unknown' : (string) ($r['cells'][$key]['chief'] ?? 'none');
        $label = fn (string $k) => match ($k) {
            'none'    => 'Без главбуха',
            'unknown' => 'Не определён',
            default   => AutoAuditSources::shortName($name((int) $k)),
        };

        // Плитки считаются до фильтра: чип выбирает строки, а не меняет итоги.
        // Главбух без клиентов с задачами в выбранном месяце не показывается: «0 из 0» только
        // мешает. Так уходят уволенные, на которых остались остановленные клиенты (Жусупова,
        // 10.11.2026). Выбранный чип остаётся, иначе его не снять.
        $firm   = $own === null ? $this->tally($rows, $key) : null;
        $chiefs = $rows
            ->groupBy($keyOf)
            ->map(fn ($group, $k) => ['key' => (string) $k, 'id' => ctype_digit((string) $k) ? (int) $k : null, 'name' => $label((string) $k)] + $this->tally($group, $key, true))
            ->filter(fn (array $c) => $own === null ? ($c['total'] > 0 || $c['key'] === $chief) : $c['key'] === $chief)
            ->sortBy(fn (array $c) => [$c['id'] === null ? 1 : 0, mb_strtolower($c['name'])])
            ->values();

        // «Ждут моего решения»: клиенты, у которых хоть в одном месяце таблицы ответ бухгалтера
        // ждёт руководителя. Замена списка с вкладки автоаудита (09.12.2026), решают в карточке.
        $canDecide = $data['autoAudit'] && self::canDecide();
        $waits     = fn (array $r) => collect($r['cells'])->contains(fn (array $c) => $c['chiefWaits']);
        $wait      = $canDecide && $request->boolean('wait');

        $filtered = $rows
            ->filter(fn (array $r) => $chief === null || $keyOf($r) === $chief)
            ->filter(fn (array $r) => !$wait || $waits($r))
            ->sortBy(fn (array $r) => [ctype_digit($keyOf($r)) ? 0 : 1, mb_strtolower($label($keyOf($r))), mb_strtolower($r['client']->name)])
            ->values();

        return view('month-closing.index', [
            'months'    => $months,
            'focus'     => $focus,
            'key'       => $key,
            'prev'      => $focus->subMonth(),
            'next'      => $focus->addMonth()->lte(MonthClosingBoard::latest($today)) ? $focus->addMonth() : null,
            'rows'      => $filtered,
            'firm'      => $firm,
            'chiefs'    => $chiefs,
            'chief'     => $chief,
            'name'      => $name,
            'keyOf'     => $keyOf,
            'label'     => $label,
            'autoAudit' => $data['autoAudit'],
            'firmName'  => Tenant::find(TenantContext::id())?->name,
            'canDecide' => $canDecide,
            'wait'      => $wait,
            'waitCount' => $canDecide ? $rows->filter($waits)->count() : 0,
            'own'       => $own,
        ]);
    }

    /** Карточка клиента за месяц: отдельный запрос по клику, отдаёт кусок страницы. */
    public function card(Request $request, Client $client): View
    {
        $this->allowedOnly();

        $today  = CarbonImmutable::now()->startOfDay();
        $focus  = $this->focus($request, $today);
        $months = MonthClosingBoard::window($focus, $today);
        $data   = (new MonthClosingBoard($today))->build($months, $client->id);
        $row    = $data['rows'][0] ?? null;

        abort_unless($row, 404);

        // Главбуху только его клиент: он главбух хоть одного месяца в окне карточки.
        $own = self::ownChief();
        abort_unless($own === null || collect($row['cells'])->contains(fn (array $c) => $c['chief'] === $own), 404);

        $employees = $data['employees'];
        $cell      = $row['cells'][$focus->format('Y-m')];

        // Какой период система прочитала из каждого файла автоаудита. Нужен, когда сверка не
        // сложилась: так видно, что ОСВ «за август 2026» на деле за август 2025. Раньше это
        // показывала только вкладка «По клиентам», с 15.12.2026 она скрыта.
        $documentIds = collect($cell['audit']['tasks'] ?? [])->flatMap(fn (array $t) => $t['log']?->documents?->pluck('id') ?? [])->all();

        return view('month-closing.card', [
            'row'       => $row,
            'months'    => $months,
            'focus'     => $focus,
            'cell'      => $cell,
            // Файлы, которые читала проверка: открываются в окне просмотра прямо на странице.
            'links'     => SourceDocumentLinks::for(array_column($cell['audit']['issues'] ?? [], 'result')),
            'canDecide' => $data['autoAudit'] && self::canDecide(),
            'name'      => fn (?int $id) => $id ? ($employees[$id] ?? 'сотрудник удалён') : 'не назначен',
            'today'     => $today,
            'autoAudit' => $data['autoAudit'],
            'taxes'     => $data['taxes'],
            'auditLink' => AutoAuditController::visible(),
            'reads'     => $documentIds ? AutoAuditDocumentRead::whereIn('document_id', $documentIds)->get()->keyBy('document_id') : collect(),
        ]);
    }

    /**
     * Сколько клиентов закрыли месяц из тех, у кого в нём есть задачи.
     *
     * $chiefDone: плитка главбуха. Месяц, который ждёт только руководителя, ему засчитан:
     * со своей стороны он всё сделал (09.12.2026). Фирме не засчитан, месяц не закрыт.
     */
    private function tally($rows, string $key, bool $chiefDone = false): array
    {
        $statuses = $rows->map(fn (array $r) => $r['cells'][$key]['status'])->reject(fn (string $s) => $s === MonthClosingBoard::NONE);
        $total    = $statuses->count();
        $waiting  = $statuses->filter(fn (string $s) => $s === MonthClosingBoard::CHIEF)->count();
        $closed   = $statuses->filter(fn (string $s) => $s === MonthClosingBoard::CLOSED)->count() + ($chiefDone ? $waiting : 0);

        return [
            'clients' => $rows->count(),
            'total'   => $total,
            'closed'  => $closed,
            'chief'   => $waiting,
            'chiefDone' => $chiefDone,
            'overdue' => $statuses->filter(fn (string $s) => $s === MonthClosingBoard::OVERDUE)->count(),
            'open'    => $statuses->filter(fn (string $s) => $s === MonthClosingBoard::OPEN)->count(),
            'pct'     => $total ? (int) round($closed * 100 / $total) : null,
        ];
    }

    /**
     * Может ли смотрящий принимать и возвращать ответы бухгалтеров. Те же условия, что у
     * кнопок на «Все сверки» (AutoAuditController::decidersOnly), иначе кнопка дала бы 404.
     */
    public static function canDecide(): bool
    {
        return AutoAuditQuestions::enabled()
            && (Impersonation::isActive() || (bool) auth('employee')->user()?->canSeeAutoAudit());
    }

    /** Выбранный месяц из адреса, «2026-09». Кривой или слишком поздний даёт месяц по умолчанию. */
    private function focus(Request $request, CarbonImmutable $today): CarbonImmutable
    {
        $month = $request->query('month');

        if (is_string($month) && preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month, $m)) {
            $focus = CarbonImmutable::create((int) $m[1], (int) $m[2], 1);

            if ($focus->lte(MonthClosingBoard::latest($today)) && $focus->year >= 2020) {
                return $focus;
            }
        }

        return MonthClosingBoard::defaultFocus($today);
    }

    private function allowedOnly(): void
    {
        abort_unless(self::visible(), 404);
    }

    /**
     * Видна ли страница: вендору всегда, руководителю по флагу фирмы, главбуху по второму
     * флагу, который действует только вместе с первым.
     */
    public static function visible(): bool
    {
        if (Impersonation::isActive()) {
            return true;
        }

        $employee = auth('employee')->user();
        $tenant   = Tenant::find(TenantContext::id());

        return ((bool) $employee?->isManager() && (bool) $tenant?->monthClosingEnabled())
            || self::ownChief() !== null;
    }

    /**
     * id главбуха, который смотрит страницу как главбух: видит только своих клиентов.
     * null для вендора и руководителя (видят всех) и для тех, кому страница не открыта.
     */
    public static function ownChief(): ?int
    {
        if (Impersonation::isActive()) {
            return null;
        }

        $employee = auth('employee')->user();

        return $employee?->isHeadAccountant() && Tenant::find(TenantContext::id())?->monthClosingChiefsEnabled()
            ? (int) $employee->id
            : null;
    }
}

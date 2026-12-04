<?php

namespace App\Services\Settlements;

use App\Models\ClientInvoice;
use Carbon\CarbonImmutable;

/**
 * Окупаемость клиентов за месяц для страницы «Руководитель» (договорились 06.11.2026).
 *
 * Деньги: выставленный счёт за месяц, вместе с доп. услугами. Оплачен он или нет, не важно.
 * Часы: таймеры задач клиента этого месяца (по смете, внеплановые, переданные). Их
 * считает дашборд, сюда они приходят готовыми, чтобы два экрана не расходились.
 * Долга здесь нет (убрали 09.11.2026): он на сегодня и от месяца не зависит, а блок про
 * месяц. Долги смотрят в «Расчётах с клиентами».
 *
 * Сом за час не считаем, если таймер был меньше чем у половины начатых задач:
 * часов тогда сильно меньше правды, и клиент выглядел бы выгоднее, чем есть.
 *
 * Этап 7 «Фото рабочего дня» (01.12.2026): с декабря 2026 часы берутся из отрезков таймера
 * (ClientHours): по месяцу, когда работали, без забытого таймера, с разбивкой по людям и
 * внеплановым. Руководитель вводит одну стоимость часа на фирму, тогда у клиента видно,
 * во сколько обошлась работа и в плюс он или в минус (решение Искендера 01.12.2026).
 */
class ClientPayback
{
    /** Ниже этой доли задач с таймером сом за час не показываем. */
    public const MIN_TIMED_SHARE = 50;

    /**
     * @param  array<int, array{name: string, elapsed: int, total: int, pending: int, with_time: int}>  $companies
     *         разрез дашборда по компаниям за этот месяц, ключ client_id (0 = без компании)
     * @return array{summary: array, rated: list<array>, weak: list<array>, unbilled: list<array>}
     */
    /**
     * @param array|null $hours    часы из отрезков (ClientHours::month); null = месяц до декабря 2026,
     *                             часы из разреза дашборда
     * @param int|null   $hourCost стоимость часа фирмы; null = не введена, результата нет
     */
    public function build(array $companies, CarbonImmutable $period, ?array $hours = null, ?int $hourCost = null): array
    {
        unset($companies[0]);

        $invoices = ClientInvoice::query()
            ->with('client:id,name')
            ->where('period', $period->startOfMonth()->toDateString())
            ->whereNotNull('number')
            ->get(['id', 'client_id', 'total'])
            ->keyBy('client_id');

        $rows = [];
        foreach (array_unique([...array_keys($companies), ...$invoices->keys()->all(), ...array_keys($hours ?? [])]) as $id) {
            $c       = $companies[$id] ?? null;
            $invoice = $invoices->get($id);
            $h       = $hours[$id] ?? null;

            $elapsed = $hours !== null ? (int) ($h['seconds'] ?? 0) : (int) ($c['elapsed'] ?? 0);
            $started = $c ? $c['total'] - $c['pending'] : 0;
            $timed   = min($started, (int) ($c['with_time'] ?? 0));
            $sum     = $invoice ? (float) $invoice->total : null;

            // Нечего сказать: ни счёта, ни часов. Без счёта, но с часами остаётся:
            // это «работали, счёта нет», забыли выставить.
            if ($sum === null && $elapsed === 0) {
                continue;
            }

            $share = $started > 0 ? (int) round($timed / $started * 100) : null;
            $cost  = $hourCost !== null ? (int) round($elapsed / 3600 * $hourCost) : null;

            $rows[] = [
                'name'    => $c['name'] ?? $invoice?->client?->name ?? $h['name'] ?? '—',
                'cost'    => $cost,
                'people'  => $h['people'] ?? [],
                'adhoc'   => (int) ($h['adhoc'] ?? 0),
                'sum'     => $sum,
                'elapsed' => $elapsed,
                'time'    => self::duration($elapsed),
                'started' => $started,
                'timed'   => $timed,
                'share'   => $share,
                // Задач месяца нет, а часы из отрезков есть (доделывали прошлое): часы честные
                'rate'    => ($sum !== null && $elapsed > 0 && ($share === null ? $hours !== null : $share >= self::MIN_TIMED_SHARE))
                    ? (int) round($sum / ($elapsed / 3600))
                    : null,
            ];
        }

        $rated    = array_values(array_filter($rows, fn ($r) => $r['rate'] !== null));
        $weak     = array_values(array_filter($rows, fn ($r) => $r['rate'] === null && $r['sum'] !== null));
        $unbilled = array_values(array_filter($rows, fn ($r) => $r['sum'] === null));

        $ratedSeconds = array_sum(array_column($rated, 'elapsed'));
        $avg = $ratedSeconds > 0
            ? (int) round(array_sum(array_column($rated, 'sum')) / ($ratedSeconds / 3600))
            : null;

        // Результат: счёт минус работа. У «мало данных» часов меньше правды, результат врал
        // бы в плюс, поэтому его там нет. Без счёта вся работа в минус.
        foreach ($rated as &$r) {
            $r['result'] = $r['cost'] !== null ? (int) round($r['sum']) - $r['cost'] : null;
        }
        unset($r);
        foreach ($unbilled as &$r) {
            $r['result'] = $r['cost'] !== null ? -$r['cost'] : null;
        }
        unset($r);
        foreach ($weak as &$r) {
            $r['result'] = null;
        }
        unset($r);

        foreach ($rated as &$r) {
            $r['tier'] = match (true) {
                $avg === null         => 'above',
                $r['rate'] < $avg / 2 => 'worst',
                $r['rate'] < $avg     => 'below',
                default               => 'above',
            };
        }
        unset($r);

        // Самые невыгодные сверху: по результату, когда знаем стоимость часа, иначе по сом за час
        usort($rated, fn ($x, $y) => $hourCost !== null
            ? [$x['result'], $x['name']] <=> [$y['result'], $y['name']]
            : [$x['rate'], $x['name']] <=> [$y['rate'], $y['name']]);
        $byName = fn ($x, $y) => strcmp($x['name'], $y['name']);
        usort($weak, $byName);
        usort($unbilled, $byName);

        $started = array_sum(array_column($rows, 'started'));
        $timed   = array_sum(array_column($rows, 'timed'));

        return [
            'summary' => [
                'billed'       => (float) $invoices->sum('total'),
                'billedCount'  => $invoices->count(),
                'avg'          => $avg,
                'ratedCount'   => count($rated),
                'timedShare'   => $started > 0 ? (int) round($timed / $started * 100) : null,
                // Шкала полосок, шаблон делит на неё. Не меньше 1: счёт на 0 сом даёт ставку 0,
                // и деление на ноль роняло всю страницу «Руководитель» (КЛВ, 04.12.2026).
                'max'          => max(1, ...[$avg ?? 0, ...array_column($rated, 'rate')]) * 1.08,
                'hourCost'     => $hourCost,
                'cost'         => $hourCost !== null ? array_sum(array_column([...$rated, ...$unbilled], 'cost')) : null,
                'result'       => $hourCost !== null ? array_sum(array_column([...$rated, ...$unbilled], 'result')) : null,
                'segments'     => $hours !== null,
            ],
            'rated'    => $rated,
            'weak'     => $weak,
            'unbilled' => $unbilled,
        ];
    }

    /** «16ч 50м», как остальное время на дашборде. */
    public static function duration(int $seconds): string
    {
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);

        return $seconds === 0 ? '—' : ($h > 0 ? $h . 'ч ' . $m . 'м' : $m . 'м');
    }
}

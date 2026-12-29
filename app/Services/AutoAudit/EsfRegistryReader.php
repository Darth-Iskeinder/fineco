<?php

namespace App\Services\AutoAudit;

use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

/**
 * Чтение реестра ЭСФ, выгрузки из информационной системы ЭСФ налоговой (проверка №13).
 *
 * Файл стандартный, две вкладки: «Приложение 01» (информация по поставкам, это продажи) и
 * «Приложение 02» (покупки, нам не нужна). Как его читать, объяснил Искендер 21.12.2026:
 *
 *   - в шапке поставок стоит «Количество операций», это число продаж, N;
 *   - продажи это первые N строк таблицы. Ниже могут идти строки ДП, авансы. Они всегда
 *     внизу, и в сумму их не берём: это ещё не выручка (№13). В отчёт по НДС авансы входят,
 *     поэтому для №16 есть отдельное число, salesWithAdvances;
 *   - складываем колонку «Стоимость без НДС». Минус в строке нормален (корректировка),
 *     складываем со знаком.
 *
 * Периода в шапке нет. Берём его по датам поставки, а не выписки: в реестре Метакома за
 * сентябрь фактура выписана 2 октября на поставку 29 сентября, и выручка в учёте лежит в
 * сентябре. Все поставки в одном месяце: реестр за месяц. Покрывают первый и последний месяц
 * одного квартала: реестр за квартал. Иначе это не реестр за отчётный период.
 *
 * Читалка проверяет себя, прежде чем отдать число, как отчёт по ЕН и форма 161:
 *   - строк продаж не меньше, чем «Количество операций»;
 *   - в каждой строке «без НДС + НДС = с НДС».
 * Не сошлось, значит файл обрезан или правлен руками. Отвечаем «документ не тот» с
 * причиной, где прямо названо, что и на сколько не сошлось: бухгалтер получает вопрос и
 * выгружает реестр заново. Общее «не удалось проверить» тут читалось бы как поломка системы.
 *
 * ИНН продавца в выгрузке нет, только ИНН покупателей. Поэтому чужой реестр, приложенный не
 * к тому клиенту, эта читалка поймать не может.
 */
class EsfRegistryReader
{
    /** Сколько первых строк листа просматриваем в поисках заголовка и шапки. */
    private const HEADER_SCAN_ROWS = 10;

    /** Копейки складываются из разных колонок, float может дать хвост. */
    private const TOLERANCE = 0.05;

    /** Заголовок вкладки продаж. По нему узнаём реестр, имя листа не важно. */
    private const SALES_TITLE = 'информация по поставкам';

    /** Ключ раскладки: сколько из суммы авансы, см. salesWithAdvances. */
    public const ADVANCES = 'advances';

    /** Подписи колонок шапки, в нижнем регистре. */
    private const COLUMNS = [
        'date'  => 'дата поставки',
        'cost'  => 'стоимость без ндс',
        'vat'   => 'сумма ндс',
        'total' => 'общая стоимость',
    ];

    /** Разобранные реестры: путь к файлу => разбор или отказ. */
    private array $registries = [];

    /** Сумма авансов в разобранном реестре: путь к файлу => сумма. */
    private array $advances = [];

    /** Забыть разобранное: между прогонами и фирмами память не копится (21.12.2026). */
    public function reset(): void
    {
        $this->registries = [];
        $this->advances   = [];
    }

    /** Сумма продаж без НДС за период реестра, без авансов. */
    public function sales(string $path): DocumentValue
    {
        return $this->registries[$path] ??= $this->parse($path);
    }

    /**
     * Продажи вместе с авансами, для сверки с отчётом по НДС (№16).
     *
     * Авансы стоят строками под продажами, в колонке «вид ДПБУ» у них «АВАНС-1». Когда товар
     * отдали, аванс снимают строкой с минусом. Знак не учитываем, любой аванс прибавляем: так
     * решил заказчик 29.12.2026. На боевых файлах Fineco
     * (29.12.2026) отчёт по НДС сошёлся с такой суммой до копейки, а без авансов нет.
     */
    public function salesWithAdvances(string $path): DocumentValue
    {
        $sales    = $this->sales($path);
        $advances = $this->advances[$path] ?? 0.0;

        if (!$sales->isFound() || $advances === 0.0) {
            return $sales;
        }

        return DocumentValue::found(
            round($sales->value + $advances, 2),
            $sales->trace + ['авансы' => $this->money($advances)],
            $sales->period,
            null,
            [self::ADVANCES => $advances],
        );
    }

    private function parse(string $path): DocumentValue
    {
        if (!in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['xls', 'xlsx'], true)) {
            return DocumentValue::wrongDocument('Реестр ЭСФ читаем из Excel: приложите выгрузку из ИС ЭСФ в xls или xlsx');
        }

        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $book = $reader->load($path);
        } catch (Throwable $e) {
            return DocumentValue::unreadable('Файл не открылся как таблица: ' . $e->getMessage());
        }

        foreach ($book->getWorksheetIterator() as $sheet) {
            $rows = $sheet->toArray(null, false, false, false);

            if ($this->isSalesSheet($rows)) {
                $value = $this->readSales($rows, $sheet->getTitle());

                if ($value->isFound()) {
                    $this->advances[$path] = $this->advancesBelow($rows, (int) $value->trace['операций']);
                }

                return $value;
            }
        }

        return DocumentValue::wrongDocument('Это не реестр ЭСФ: нет вкладки «Информация по поставкам» (приложение 01)');
    }

    private function isSalesSheet(array $rows): bool
    {
        foreach (array_slice($rows, 0, 3) as $row) {
            foreach ($row as $cell) {
                if (str_contains(mb_strtolower((string) $cell), self::SALES_TITLE)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function readSales(array $rows, string $sheetTitle): DocumentValue
    {
        $count = $this->operationsCount($rows);

        if ($count === null) {
            return DocumentValue::wrongDocument('В реестре ЭСФ не нашли «Количество операций» в шапке поставок');
        }

        $columns = $this->columns($rows);

        if ($missing = array_diff_key(self::COLUMNS, $columns)) {
            return DocumentValue::wrongDocument(
                'В реестре ЭСФ не нашли колонки: ' . implode(', ', array_map(fn (string $label) => "«{$label}»", $missing)),
            );
        }

        $first = $this->firstDataRow($rows, $columns);
        $trace = ['лист' => $sheetTitle, 'операций' => $count, 'колонка' => 'Стоимость без НДС'];

        // Продаж не было: сумма ноль, а месяц из дат не узнать. Его поставит сверка по задаче.
        if ($count === 0) {
            return DocumentValue::found(0.0, $trace);
        }

        $sum    = 0.0;
        $months = [];

        for ($r = $first, $last = $first + $count - 1; $r <= $last; $r++) {
            $row   = $rows[$r] ?? [];
            $cost  = CellNumber::parse($row[$columns['cost']] ?? null);
            $date  = $this->date($row[$columns['date']] ?? null);
            $line  = $r + 1;

            if ($cost === null || $date === null) {
                return DocumentValue::wrongDocument(sprintf(
                    'Реестр ЭСФ неполный: в шапке «Количество операций» %d, а продаж с суммой и датой поставки %d (строка %d пустая или без даты)',
                    $count,
                    $r - $first,
                    $line,
                ));
            }

            $vat   = CellNumber::parse($row[$columns['vat']] ?? null) ?? 0.0;
            $total = CellNumber::parse($row[$columns['total']] ?? null);

            if ($total !== null && abs($cost + $vat - $total) > self::TOLERANCE) {
                return DocumentValue::wrongDocument(sprintf(
                    'Реестр ЭСФ не сходится в строке %d: без НДС %s плюс НДС %s не равно стоимости с НДС %s',
                    $line,
                    $this->money($cost),
                    $this->money($vat),
                    $this->money($total),
                ));
            }

            $sum += $cost;
            $months[$date->format('Y-m')] = $date->startOfMonth();
        }

        $period = $this->period($months);

        if ($period === null) {
            ksort($months);

            return DocumentValue::wrongDocument(
                'В реестре ЭСФ поставки за ' . implode(', ', array_map(
                    fn (CarbonImmutable $m) => $m->locale('ru')->isoFormat('MMMM YYYY'),
                    $months,
                )) . ': нужен реестр за один месяц или за квартал',
            );
        }

        return DocumentValue::found(round($sum, 2), $trace + [
            'строки' => $first + 1 . '-' . ($first + $count),
            'период' => $period->label(),
            'сумма'  => $this->money($sum),
        ], $period);
    }

    /**
     * Сумма авансов без учёта знака: строки ниже продаж, у которых заполнен «вид ДПБУ». Строку без вида не
     * берём: это может быть чья-то приписка или итог, сделанный руками.
     */
    private function advancesBelow(array $rows, int $count): float
    {
        $columns = $this->columns($rows);
        $kind    = $this->kindColumn($rows);
        $sum     = 0.0;

        if ($kind === null) {
            return 0.0;
        }

        foreach (array_slice($rows, $this->firstDataRow($rows, $columns) + $count) as $row) {
            if (trim((string) ($row[$kind] ?? '')) !== '') {
                $sum += abs(CellNumber::parse($row[$columns['cost']] ?? null) ?? 0.0);
            }
        }

        return round($sum, 2);
    }

    private function kindColumn(array $rows): ?int
    {
        foreach (array_slice($rows, 0, self::HEADER_SCAN_ROWS) as $row) {
            foreach (array_values($row) as $i => $cell) {
                if (str_starts_with(mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $cell))), 'вид дпбу')) {
                    return $i;
                }
            }
        }

        return null;
    }

    /** Число справа от «Количество операций» в первых строках листа. */
    private function operationsCount(array $rows): ?int
    {
        foreach (array_slice($rows, 0, 3) as $row) {
            $row = array_values($row);

            foreach ($row as $i => $cell) {
                if (!str_contains(mb_strtolower((string) $cell), 'количество операций')) {
                    continue;
                }

                for ($j = $i + 1; $j < count($row); $j++) {
                    $value = CellNumber::parse($row[$j]);

                    if ($value !== null) {
                        return $value >= 0 && floor($value) === $value ? (int) $value : null;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Номера колонок по подписям шапки. Шапка двухуровневая, в объединённых ячейках, поэтому
     * ищем каждую подпись во всех первых строках, а не в одной.
     *
     * @return array<string, int>
     */
    private function columns(array $rows): array
    {
        $found = [];

        foreach (array_slice($rows, 0, self::HEADER_SCAN_ROWS) as $row) {
            foreach (array_values($row) as $i => $cell) {
                $text = mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $cell)));

                foreach (self::COLUMNS as $key => $label) {
                    if (!isset($found[$key]) && str_starts_with($text, $label)) {
                        $found[$key] = $i;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * Первая строка с продажей. Под шапкой выгрузка печатает строку с номерами колонок
     * («1», «2», … «14»), данные идут сразу под ней. Если её нет, берём первую строку ниже
     * шапки, где в колонке даты стоит дата.
     */
    private function firstDataRow(array $rows, array $columns): int
    {
        foreach (array_slice($rows, 0, self::HEADER_SCAN_ROWS, true) as $r => $row) {
            $row = array_values($row);

            if (trim((string) ($row[0] ?? '')) === '1' && trim((string) ($row[1] ?? '')) === '2') {
                return $r + 1;
            }
        }

        foreach ($rows as $r => $row) {
            if ($r > 0 && $this->date(array_values($row)[$columns['date']] ?? null)) {
                return $r;
            }
        }

        return count($rows);
    }

    /** Дата из ячейки: число Excel или строка «29.09.2026». Американскую запись не гадаем. */
    private function date(mixed $raw): ?CarbonImmutable
    {
        if (is_int($raw) || is_float($raw)) {
            // Номер дня Excel: годы 2000-2100 лежат примерно между 36 500 и 73 000.
            if ($raw < 36500 || $raw > 73000) {
                return null;
            }

            return CarbonImmutable::instance(ExcelDate::excelToDateTimeObject($raw))->startOfDay();
        }

        $text = trim((string) $raw);

        if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})/', $text, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return CarbonImmutable::create((int) $m[3], (int) $m[2], (int) $m[1]);
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $text, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3]);
        }

        return null;
    }

    /**
     * Период реестра по месяцам поставок: один месяц, или квартал, если поставки есть в его
     * первом и последнем месяце. Иначе null.
     *
     * @param array<string, CarbonImmutable> $months
     */
    private function period(array $months): ?DocumentPeriod
    {
        ksort($months);
        $first = reset($months);
        $last  = end($months);

        if (count($months) === 1) {
            return DocumentPeriod::of($first->year, $first->month);
        }

        $quarterStart = $first->month % 3 === 1;
        $sameQuarter  = $first->year === $last->year && $last->month === $first->month + 2;

        if ($quarterStart && $sameQuarter) {
            return new DocumentPeriod($first, $last->endOfMonth()->startOfDay());
        }

        return null;
    }

    private function money(float $value): string
    {
        return number_format($value, 2, ',', ' ');
    }
}

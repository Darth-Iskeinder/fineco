<?php

namespace App\Services\AutoAudit;

use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;

/**
 * Чтение оборотно-сальдовой ведомости (ОСВ) из выгрузки 1С.
 *
 * Читаем сами, без ИИ: файл не покидает сервер, токены не тратятся, а два прогона по
 * одному файлу всегда дают одно и то же число. Отдавать таблицу модели незачем — она
 * уже разложена по строкам и колонкам.
 *
 * Форматов два. Половина бухгалтеров прикладывает выгрузку в Excel, половина — печать
 * в PDF, и запрещать второе значило бы менять людям привычки ради удобства проверки.
 * Разбор при этом общий: PDF сводится к той же таблице, потому что 1С печатает шапку
 * текстом, а положение слов «Дебет» и «Кредит» в ней и задаёт границы колонок. Дальше
 * работает одна и та же логика, и ловушки ниже одинаково важны для обоих форматов.
 *
 * Три вещи, на которых легко ошибиться, и как они здесь решены:
 *
 * 1. Под каждым счётом идут подстроки по валютам (RUB, USD, сом), а под ними — строка
 *    «Вал.» с суммой в самой валюте, а не в сомах. Схватить её вместо строки счёта
 *    значит получить бессмысленное число без всякой ошибки. Отличаем по двум признакам
 *    сразу: в первой колонке стоит код счёта, во второй — «БУ».
 *
 * 2. «Кредит» в шапке встречается трижды: под сальдо на начало, под оборотами за период
 *    и под сальдо на конец. Ищем не слово, а пару «верхний заголовок + нижний», иначе
 *    промах гарантирован.
 *
 * 3. Шапка двухуровневая и в объединённых ячейках: «Обороты за период» стоит в первой
 *    ячейке диапазона, остальные пустые. Поэтому верхний заголовок «растягиваем»
 *    вправо до следующего непустого.
 *
 * Прежде чем что-то считать, убеждаемся, что это вообще ОСВ, и вытаскиваем из заголовка
 * период. Период именно читаем, а не сверяем с месяцем задачи: месяц задачи — это когда
 * работу делали, а не за какой период отчитались. Сверять периоды двух документов между
 * собой будет уже сама проверка.
 */
class BalanceSheetReader
{
    public function __construct(private readonly PdfTextLayer $pdf) {}

    /** Сколько первых строк просматриваем в поисках заголовка и шапки. */
    private const HEADER_SCAN_ROWS = 12;

    /** Разброс высоты, внутри которого слова PDF считаются одной строкой. */
    private const LINE_TOLERANCE = 3.0;

    /** На сколько строк ниже верхнего уровня шапки может стоять нижний. */
    private const HEADER_LEVEL_GAP = 4;

    /** Сколько последних дней месяца ведомость может не захватить и всё равно считаться месячной. */
    private const SHORT_MONTH_DAYS = 3;

    /**
     * Корни названий месяцев для поиска в заголовке ведомости.
     *
     * Корни, а не полные слова, потому что 1С пишет то «за Июль 2026 г.», то «за Июля».
     * Май задан как «ма[йя]»: голое «ма» поймало бы и март.
     */
    private const MONTHS = [
        1 => 'январ',  2 => 'феврал', 3  => 'март',    4  => 'апрел',
        5 => 'ма[йя]', 6 => 'июн',    7  => 'июл',     8  => 'август',
        9 => 'сентябр', 10 => 'октябр', 11 => 'ноябр', 12 => 'декабр',
    ];

    /** Поле для AutoAuditSources::read: не номер счёта, а остатки на конец, см. closingIssues. */
    public const CLOSING_ISSUES = 'closing';

    /** Счета денег: касса и банк. Их сальдо на конец не бывает меньше нуля. */
    private const MONEY_ACCOUNTS = ['1110', '1120', '1210', '1220'];

    /** Остаток до сома включительно ошибкой не считаем, как и разницу в остальных проверках. */
    private const BALANCE_TOLERANCE = 1.00;

    /** Разобранные ведомости: путь к файлу => строки листа или отказ. */
    private array $tables = [];

    /** Путь к файлу => в PDF есть страницы без текста, то есть прочитали мы его не целиком. */
    private array $partial = [];

    /** Забыть разобранное: между прогонами и фирмами память не копится (21.12.2026). */
    public function reset(): void
    {
        $this->tables  = [];
        $this->partial = [];
    }

    /**
     * Оборот по счёту за период ведомости.
     *
     * @param string $path    путь к файлу на диске
     * @param string $account номер счёта, например «3210»
     * @param string $side    'credit' или 'debit'
     */
    public function turnover(string $path, string $account, string $side = 'credit'): DocumentValue
    {
        $sheet = $this->sheet($path);

        if ($sheet instanceof DocumentValue) {
            return $sheet;
        }

        [$rows, $period] = $sheet;

        $column = $this->findTurnoverColumn($rows, $side);

        if ($column === null) {
            return DocumentValue::wrongDocument(
                'В шапке не нашли колонку «Обороты за период / ' . $this->sideLabel($side) . '»'
            );
        }

        $found = $this->findAccountRows($rows, $account);

        if (!$found) {
            if ($this->partial[$path] ?? false) {
                return DocumentValue::uncertain(
                    "Счёта {$account} на прочитанных страницах нет, но часть страниц без текста: что на них, неизвестно",
                    ['период' => $period->label(), 'счёт' => $account],
                    $period,
                );
            }

            return DocumentValue::notFound("В ведомости нет счёта {$account}", [], $period);
        }

        // Счёт напечатан несколькими строками, например по подразделениям. Сложить их или
        // взять одну, мы не знаем, а молчаливый выбор первой давал бы неполную сумму.
        if (count($found) > 1) {
            $lines = implode(', ', array_map(fn (int $r) => $r + 1, $found));

            return DocumentValue::uncertain(
                "В ведомости несколько строк счёта {$account}: строки {$lines}. Какую брать, непонятно",
                ['период' => $period->label(), 'счёт' => $account, 'строки' => $lines],
                $period,
            );
        }

        $row = $found[0];

        $raw   = $rows[$row][$column] ?? null;
        $cell  = $this->columnLetter($column) . ($row + 1);
        $trace = [
            'период'  => $period->label(),
            'счёт'    => $account,
            'колонка' => 'Обороты за период / ' . $this->sideLabel($side),
            'строка'  => $row + 1,
            'ячейка'  => $cell,
            'сырое'   => (string) $raw,
        ];

        // Ячейка пустая: оборот не напечатан. Нулевые обороты 1С не печатает, поэтому это то
        // же самое, что отсутствующая строка счёта, и решает это один и тот же код сверки.
        if ($raw === null || trim((string) $raw) === '') {
            return DocumentValue::notFound(
                "Оборот по счёту {$account} не напечатан: ячейка {$cell} пустая",
                $trace,
                $period,
            );
        }

        $number = $this->toNumber($raw);

        // Содержимое есть, а числа из него не вышло. Про оборот мы не знаем ничего, и ноль
        // тут был бы выдумкой: сверка выписала бы по нему вердикт.
        if ($number === null) {
            return DocumentValue::uncertain(
                "Не разобрали оборот по счёту {$account}: в ячейке {$cell} «" . trim((string) $raw) . '»',
                $trace,
                $period,
            );
        }

        return DocumentValue::found($number, $trace, $period);
    }

    /**
     * Остатки на конец периода, которых в ведомости быть не должно (проверка №14):
     *   - 0000, вспомогательный счёт: любой остаток, по дебету или по кредиту;
     *   - касса и банк (1110, 1120, 1210, 1220): отрицательный остаток. 1С печатает его
     *     минусом в дебете или остатком в кредите, считаем оба вида;
     *   - счета доходов и расходов, 6000-9999: любой остаток, месяц закрывает их в ноль.
     *
     * Сальдо на начало не смотрим: если счёт к концу месяца закрыт, исправлять уже нечего.
     *
     * Значение: сумма найденных остатков без знака, ноль если ведомость чистая. По ней
     * прогон замечает, что остатки стали другими. Сами остатки словами в trace['остатки'].
     */
    public function closingIssues(string $path): DocumentValue
    {
        $sheet = $this->sheet($path);

        if ($sheet instanceof DocumentValue) {
            return $sheet;
        }

        [$rows, $period] = $sheet;

        $trace   = ['период' => $period->label()];
        $columns = $this->findClosingColumns($rows);

        if ($columns === null) {
            return DocumentValue::uncertain('В шапке ведомости не нашли колонки «Сальдо на конец периода»', $trace, $period);
        }

        $indicators = $this->hasIndicatorColumn($rows);
        $accounts   = 0;
        $total      = 0.0;
        $issues     = [];
        $unclear    = [];

        foreach ($rows as $r => $row) {
            $account = $this->accountCode($row);

            if ($account === null || ($indicators && !$this->isAccountingRow($row))) {
                continue;
            }

            $accounts++;
            $isMoney = in_array($account, self::MONEY_ACCOUNTS, true);

            if (!$isMoney && $account !== '0000' && !preg_match('/^[6-9]/', $account)) {
                continue;
            }

            $balance = [];

            foreach ($columns as $side => $column) {
                $raw            = trim((string) ($row[$column] ?? ''));
                $balance[$side] = $raw === '' ? 0.0 : $this->toNumber($row[$column]);

                // Содержимое есть, а числа не вышло: нулём его не считаем.
                if ($balance[$side] === null) {
                    $unclear[] = "Не разобрали сальдо на конец по счёту {$account}: в ячейке "
                        . $this->columnLetter($column) . ($r + 1) . " «{$raw}»";
                }
            }

            if (in_array(null, $balance, true)) {
                continue;
            }

            if ($isMoney) {
                $net = round($balance['debit'] - $balance['credit'], 2);

                if ($net < -self::BALANCE_TOLERANCE) {
                    $issues[] = "{$account}: отрицательный остаток " . $this->money($net);
                    $total   += abs($net);
                }

                continue;
            }

            foreach (['debit' => 'по дебету', 'credit' => 'по кредиту'] as $side => $label) {
                if (abs($balance[$side]) > self::BALANCE_TOLERANCE) {
                    $issues[] = "{$account}: остаток " . $this->money($balance[$side]) . " {$label}";
                    $total   += abs($balance[$side]);
                }
            }
        }

        // Ошибок не нашли, но и ведомость прочли не всю: «чисто» было бы выдумкой. Когда
        // ошибка найдена, она остаётся ошибкой, что бы ни стояло в непрочитанном.
        if (!$issues) {
            if ($this->partial[$path] ?? false) {
                $unclear[] = 'Часть страниц ведомости без текста: какие на них остатки, неизвестно';
            }

            if (!$accounts) {
                $unclear[] = 'В ведомости не нашли ни одного счёта';
            }

            if ($unclear) {
                return DocumentValue::uncertain(implode('. ', $unclear), $trace, $period);
            }
        }

        return DocumentValue::found(round($total, 2), $trace + ['остатки' => $issues, 'не разобрано' => $unclear], $period);
    }

    /**
     * Строки ведомости и её период, или отказ: не та форма, не разобрали период, не открылся.
     *
     * @return array{0: array, 1: DocumentPeriod}|DocumentValue
     */
    private function sheet(string $path): array|DocumentValue
    {
        $rows = $this->table($path);

        if ($rows instanceof DocumentValue) {
            return $rows;
        }

        $head = $this->header($rows);

        if (!str_contains($head, 'оборотно-сальдовая ведомость')) {
            return DocumentValue::wrongDocument('Это не оборотно-сальдовая ведомость');
        }

        $period = $this->period($head);

        if (!$period) {
            // Годовая ведомость вместо месячной: период понятен, просто он не тот. Так и
            // пишем, иначе человек читает «не разобрали» и думает, что сломалась система.
            // На бою 24.09.2026 к сентябрьской задаче приложили ведомость за 2024 год.
            if (preg_match('/ведомость\s+за\s+(\d{4})\s*г/u', $head, $m)) {
                return DocumentValue::wrongDocument("Ведомость за {$m[1]} год, а нужна за месяц");
            }

            return DocumentValue::wrongDocument('В заголовке ведомости не разобрали период');
        }

        return [$rows, $period];
    }

    /**
     * Строки ведомости, разобранные один раз на файл, или отказ.
     *
     * Проверки берут из одной ведомости обороты по нескольким счетам. Без запоминания файл
     * разбирался заново на каждый счёт, и на боевой фирме прогон упёрся в ограничение
     * времени запроса.
     */
    private function table(string $path): array|DocumentValue
    {
        return $this->tables[$path] ??= $this->loadTable($path);
    }

    private function loadTable(string $path): array|DocumentValue
    {
        try {
            if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'pdf') {
                // Все страницы, а не первая: полная ведомость на одну не влезает, и счета
                // со второй и дальше раньше просто не находились. Разбор файла от этого не
                // дорожает: PdfTextLayer и так разбирал его целиком, а отдавал одну страницу.
                $pages    = $this->pdf->pages($path);
                $withText = array_filter($pages);

                // Текста нет вовсе: скан или фото, сохранённое в PDF. Документ может быть
                // и тем, просто прочитать его нечем, поэтому это не «не та форма».
                if (!$withText) {
                    return DocumentValue::scan('В PDF нет текста, это скан или фото');
                }

                // Часть страниц без текста: к распечатке подшит скан. Что на этих страницах,
                // мы не знаем, и сказать потом «такого счёта в ведомости нет» будет нечестно.
                $this->partial[$path] = count($withText) < count($pages);

                return $this->rowsFromPdfPages($pages);
            }

            return $this->rowsFromSpreadsheet($path);
        } catch (Throwable $e) {
            return DocumentValue::unreadable('Файл не открылся как ведомость: ' . $e->getMessage());
        }
    }

    /** Лист Excel как есть: строки и колонки уже разложены за нас. */
    private function rowsFromSpreadsheet(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(false);

        return $reader->load($path)->getActiveSheet()->toArray(null, true, false, false);
    }

    /**
     * Печать ведомости в PDF, сведённая к такой же таблице, как из Excel.
     *
     * Колонки не выдумываем: их границы задаёт нижний уровень шапки. Строка с «БУ»,
     * «Дебет» и «Кредит» стоит ровно над своими колонками, и её слова дают начало каждой.
     * Всё, что левее «БУ», — это первая колонка с номером счёта.
     *
     * Числа в ведомости прижаты вправо, поэтому начало числа всегда правее начала своей
     * колонки, и попадание однозначно. Дальше таблица уходит в общую логику, и разбираться,
     * из какого формата она пришла, никому не нужно.
     */
    private function rowsFromPdfPages(array $pages): array
    {
        $table  = [];
        $starts = [];

        foreach ($pages as $words) {
            if (!$words) {
                continue;
            }

            // Строки собираем внутри страницы. Высота на каждой странице отсчитывается
            // заново, поэтому в общей куче слов строка с середины первой страницы слиплась
            // бы со строкой с середины второй: у них близкие координаты.
            $lines = $this->groupByLine($words);
            $own   = $this->columnStarts($lines);

            // Шапка у 1С обычно повторяется на каждой странице, но не всегда. Своей нет,
            // берём колонки последней страницы, где она была.
            if ($own) {
                $starts = $own;
            }

            if (!$starts) {
                // Шапки не было ни здесь, ни раньше: без неё мы не знаем, где чьи колонки,
                // а гадать тут нельзя. Дальше проверка формы скажет «это не ведомость».
                continue;
            }

            foreach ($lines as $cells) {
                $row = array_fill(0, count($starts) + 1, null);

                foreach ($cells as [$left, $text]) {
                    $row[$this->columnAt($left, $starts)] = $text;
                }

                $table[] = $row;
            }
        }

        return $table;
    }

    /**
     * Начала колонок 1..N по нижнему уровню шапки.
     *
     * Опознаём её по «Дебету» и «Кредиту»: в ведомости они встречаются трижды, парами под
     * сальдо на начало, оборотами и сальдо на конец. Меньше четырёх — значит перед нами
     * не шапка ведомости.
     *
     * @return float[] пусто, если шапку не нашли
     */
    private function columnStarts(array $lines): array
    {
        foreach ($lines as $cells) {
            $sides = array_filter(
                $cells,
                fn ($c) => in_array(mb_strtolower(trim($c[1])), ['дебет', 'кредит'], true),
            );

            if (count($sides) >= 4) {
                return array_column($cells, 0);
            }
        }

        return [];
    }

    /** В какую колонку попадает слово: 0 — всё, что левее первой; дальше по её началу. */
    private function columnAt(float $left, array $starts): int
    {
        $index = 0;

        foreach ($starts as $i => $start) {
            // Полторы точки допуска: у «БУ» подстроки строка сдвинута на волосок.
            if ($left >= $start - 1.5) {
                $index = $i + 1;
            }
        }

        return $index;
    }

    /**
     * Слова, собранные в строки по высоте.
     *
     * @param PdfWord[] $words
     * @return array<int, array<int, array{0: float, 1: string}>>
     */
    private function groupByLine(array $words): array
    {
        $lines = [];

        foreach ($words as $word) {
            $key = null;

            foreach (array_keys($lines) as $existing) {
                if (abs($existing - $word->top) <= self::LINE_TOLERANCE) {
                    $key = $existing;

                    break;
                }
            }

            $lines[$key ?? (string) $word->top][] = [$word->left, $word->text];
        }

        uksort($lines, fn ($a, $b) => (float) $a <=> (float) $b);

        foreach ($lines as &$cells) {
            usort($cells, fn ($a, $b) => $a[0] <=> $b[0]);
        }

        return array_values($lines);
    }

    /** Верхние строки листа одной строкой: там лежат название фирмы, форма и период. */
    private function header(array $rows): string
    {
        $head = '';

        foreach (array_slice($rows, 0, self::HEADER_SCAN_ROWS) as $row) {
            $head .= ' ' . implode(' ', array_map(fn ($c) => (string) $c, $row));
        }

        return mb_strtolower($head);
    }

    /**
     * Период ведомости из её заголовка.
     *
     * 1С пишет его словами («за Июль 2026 г.»), словами от месяца до месяца («за Ноябрь
     * 2025 г. - Ноябрь 2026 г.») и датами («за 01.07.2026 - 31.07.2026»). Понимаем все
     * три, и не понимаем — так и говорим:
     * догадка о периоде хуже отказа, потому что дальше по нему подбирают пару.
     */
    private function period(string $head): ?DocumentPeriod
    {
        // Раньше одного месяца: иначе от «за Ноябрь 2025 г. - Ноябрь 2026 г.» оставался бы
        // ноябрь 2025, а ведомость за два месяца сошла бы за месячную.
        $month = '(' . implode('|', self::MONTHS) . ')[а-яё]*';

        if (preg_match('/за\s+' . $month . '(?:\s+(\d{4}))?(?:\s*г(?:\.|ода?)?)?\s*[-–—]\s*' . $month . '\s+(\d{4})/u', $head, $m)) {
            // «за Январь - Сентябрь 2026 г.»: год один на оба месяца.
            $from = DocumentPeriod::of((int) ($m[2] ?: $m[4]), $this->monthNumber($m[1]));
            $to   = DocumentPeriod::of((int) $m[4], $this->monthNumber($m[3]));

            // Конец раньше начала: опечатка в шапке, гадать не станем.
            return $from->from->lessThanOrEqualTo($to->from) ? new DocumentPeriod($from->from, $to->to) : null;
        }

        foreach (self::MONTHS as $number => $stem) {
            // «за Июль 2026», «за Июля 2026 г.» — год обязателен, иначе это не период.
            if (preg_match('/за\s+' . $stem . '[а-яё]*\s+(\d{4})/u', $head, $m)) {
                return DocumentPeriod::of((int) $m[1], $number);
            }
        }

        if (preg_match('/(\d{2})\.(\d{2})\.(\d{4})\s*[-–—]\s*(\d{2})\.(\d{2})\.(\d{4})/u', $head, $m)) {
            $from = CarbonImmutable::createFromFormat('!d.m.Y', "{$m[1]}.{$m[2]}.{$m[3]}");
            $to   = CarbonImmutable::createFromFormat('!d.m.Y', "{$m[4]}.{$m[5]}.{$m[6]}");

            if ($from && $to && $from->lessThanOrEqualTo($to)) {
                return $this->wholeMonth($from, $to) ?? new DocumentPeriod($from, $to);
            }
        }

        return null;
    }

    /** Номер месяца по его корню в нижнем регистре: «ноябр» => 11. */
    private function monthNumber(string $stem): int
    {
        foreach (self::MONTHS as $number => $pattern) {
            if (preg_match('/^' . $pattern . '$/u', $stem)) {
                return $number;
            }
        }

        throw new \LogicException("Неизвестный месяц «{$stem}»");
    }

    /**
     * Ведомость с 1-го числа почти до конца месяца считаем ведомостью за месяц.
     *
     * На бою 09.10.2026 у Сан Планет Интернешэнл ОСВ за июль и август сформированы по 30-е,
     * а форма 161 по 31-е. Период не совпадал день в день, пары не было, и настоящее
     * расхождение по зарплате пропало молча. Напечатанный конец храним в printedTo, чтобы
     * сверка могла о нём сказать. С 1 по 15-е это уже не забытый день, такую не трогаем.
     */
    private function wholeMonth(CarbonImmutable $from, CarbonImmutable $to): ?DocumentPeriod
    {
        $end = $from->endOfMonth()->startOfDay();

        if ($from->day !== 1 || !$to->isSameMonth($from) || $to->equalTo($end) || $to->day < $end->day - self::SHORT_MONTH_DAYS) {
            return null;
        }

        return new DocumentPeriod($from, $end, $to);
    }

    /**
     * Колонка «Обороты за период» → «Дебет»/«Кредит».
     *
     * Верхний заголовок тянем вправо: он стоит в объединённых ячейках, и во всех, кроме
     * первой, пусто. Пара «верх + низ» — единственный надёжный признак, потому что
     * «Кредит» сам по себе есть ещё у сальдо на начало и на конец.
     */
    private function findTurnoverColumn(array $rows, string $side): ?int
    {
        $needle = $side === 'debit' ? 'дебет' : 'кредит';

        foreach (array_slice($rows, 0, self::HEADER_SCAN_ROWS, true) as $r => $top) {
            $carried = '';
            foreach ($top as $c => $cell) {
                $text = mb_strtolower(trim((string) $cell));

                if ($text !== '') {
                    $carried = $text;
                }

                if (!str_contains($carried, 'обороты за период')) {
                    continue;
                }

                // Нижний уровень шапки ищем на нескольких строках ниже, а не строго на
                // следующей: при печати в PDF слово «Показатели» переносится, и между
                // уровнями шапки оказываются строки-обрывки вроде «-» и «тели».
                for ($below = $r + 1; $below <= $r + self::HEADER_LEVEL_GAP; $below++) {
                    if (mb_strtolower(trim((string) ($rows[$below][$c] ?? ''))) === $needle) {
                        return $c;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Колонки «Сальдо на конец периода»: дебет и кредит.
     *
     * Дебет ищем первым, кредит только правее него. В PDF заголовок может начаться чуть
     * левее своей колонки и накрыть «Кредит» оборотов: тогда первым под ним стоял бы он.
     *
     * @return array{debit: int, credit: int}|null
     */
    private function findClosingColumns(array $rows): ?array
    {
        foreach (array_slice($rows, 0, self::HEADER_SCAN_ROWS, true) as $r => $top) {
            $carried = '';
            $debit   = null;

            foreach ($top as $c => $cell) {
                $text = mb_strtolower(trim((string) $cell));

                if ($text !== '') {
                    $carried = $text;
                }

                if (!str_contains($carried, 'сальдо на конец')) {
                    continue;
                }

                for ($below = $r + 1; $below <= $r + self::HEADER_LEVEL_GAP; $below++) {
                    $lower = mb_strtolower(trim((string) ($rows[$below][$c] ?? '')));

                    if ($debit === null && $lower === 'дебет') {
                        $debit = $c;
                    } elseif ($debit !== null && $lower === 'кредит') {
                        return ['debit' => $debit, 'credit' => $c];
                    }
                }
            }
        }

        return null;
    }

    /**
     * Четырёхзначный счёт строки, или null: подстрока, субсчёт, итог, шапка. Субсчета не
     * берём, их остатки уже в строке счёта.
     *
     * Вспомогательный счёт в Excel бывает числом, и от «0000» остаётся ноль: он тоже «0000».
     */
    private function accountCode(array $row): ?string
    {
        $first = trim((string) ($row[0] ?? ''));

        if (preg_match('/^0+(?=[,\s]|$)/u', $first)) {
            return '0000';
        }

        return preg_match('/^\d{4}(?=[,\s]|$)/u', $first, $m) ? $m[0] : null;
    }

    private function money(float $value): string
    {
        return number_format($value, 2, ',', ' ');
    }

    /**
     * Строки самого счёта: не его валютной подстроки и не его субсчёта.
     *
     * В первой колонке у счёта стоит «3210, Авансы покупателей...», у подстроки — «RUB»
     * или «сом», а у строки «Вал.» первая колонка вообще пуста. Плюс требуем «БУ» во
     * второй колонке: строка «Вал.» несёт сумму в валюте, и брать её нельзя.
     *
     * После номера счёта должна идти запятая, пробел или конец строки. Раньше здесь стояла
     * граница слова, а она срабатывает и перед точкой, поэтому под счёт 3210 подходили
     * «3210.1» и «3210-1». Брали при этом первую подходящую строку сверху, и если субсчёт
     * напечатан выше самого счёта, в сверку уходил оборот субсчёта вместо оборота счёта.
     * Число выглядело настоящим, и выходило «Совпало» по чужой сумме.
     *
     * Возвращаем все совпадения, а не первое: решать, что делать с несколькими строками
     * одного счёта, должен вызывающий, а не этот поиск втихую.
     *
     * Колонки «Показатели» в ведомости может не быть вовсе: тогда «БУ» напечатано один раз
     * в шапке («Выводимые данные: БУ»), а строки счетов идут без пометки. Требовать её там
     * значит не найти ни одного счёта и считать ведомость пустой (ИП Айткеева, 28.10.2026).
     * Валютных строк «Вал.» без этой колонки нет, подстроки отсекает номер счёта.
     *
     * @return int[] номера строк
     */
    private function findAccountRows(array $rows, string $account): array
    {
        $found      = [];
        $indicators = $this->hasIndicatorColumn($rows);

        foreach ($rows as $r => $row) {
            $first = trim((string) ($row[0] ?? ''));

            if ($first === '' || !preg_match('/^' . preg_quote($account, '/') . '(?=[,\s]|$)/u', $first)) {
                continue;
            }

            if ($indicators && !$this->isAccountingRow($row)) {
                continue;
            }

            $found[] = $r;
        }

        return $found;
    }

    /** Есть ли колонка «Показатели»: хоть одна строка с «БУ» во второй колонке. */
    private function hasIndicatorColumn(array $rows): bool
    {
        foreach ($rows as $row) {
            if ($this->isAccountingRow($row)) {
                return true;
            }
        }

        return false;
    }

    private function isAccountingRow(array $row): bool
    {
        return mb_strtolower(trim((string) ($row[1] ?? ''))) === 'бу';
    }

    /** Число из ячейки, или null, если это не число. Правила разбора в CellNumber. */
    private function toNumber(mixed $raw): ?float
    {
        return CellNumber::parse($raw);
    }

    private function sideLabel(string $side): string
    {
        return $side === 'debit' ? 'Дебет' : 'Кредит';
    }

    /** Номер столбца → буква, чтобы человек мог открыть файл и увидеть ту же ячейку. */
    private function columnLetter(int $index): string
    {
        $letter = '';

        for ($i = $index; $i >= 0; $i = intdiv($i, 26) - 1) {
            $letter = chr(65 + $i % 26) . $letter;
        }

        return $letter;
    }
}

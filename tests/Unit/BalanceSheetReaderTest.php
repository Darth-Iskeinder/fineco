<?php

namespace Tests\Unit;

use App\Services\AutoAudit\BalanceSheetReader;
use App\Services\AutoAudit\DocumentValue;
use App\Services\AutoAudit\PdfTextLayer;
use App\Services\AutoAudit\PdfWord;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;

/**
 * Разбор оборотно-сальдовой ведомости.
 *
 * Ведомость собираем синтетическую, а не кладём боевую в репозиторий: в настоящей
 * лежат обороты живого клиента. Зато повторяем в ней ровно те особенности выгрузки 1С,
 * на которых разбор и спотыкается:
 *
 *   - двухуровневая шапка, где «Кредит» встречается трижды (сальдо на начало,
 *     обороты, сальдо на конец);
 *   - верхний уровень шапки в объединённых ячейках, то есть пустой во всех, кроме первой;
 *   - под счётом идут валютные подстроки, а под ними строка «Вал.» с суммой в валюте.
 *
 * Числа взяты такими, чтобы промах было видно: у строки счёта, у подстроки RUB и у
 * строки «Вал.» они разные.
 */
class BalanceSheetReaderTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = $this->writeBalanceSheet();
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function reader(array $pdfWords = []): BalanceSheetReader
    {
        return $this->readerWithPages($pdfWords ? [1 => $pdfWords] : []);
    }

    /**
     * Читалка с многостраничным PDF: номер страницы => слова на ней.
     *
     * Подменяем и words(), и pages(): так тест одинаково честен и к старому разбору первой
     * страницы, и к новому разбору всех.
     *
     * @param array<int, PdfWord[]> $pages
     */
    private function readerWithPages(array $pages): BalanceSheetReader
    {
        $layer = new class($pages) extends PdfTextLayer {
            public function __construct(private array $pages) {}

            public function words(string $path, int $page = 1): array
            {
                return $this->pages[$page] ?? [];
            }

            public function pages(string $path): array
            {
                return $this->pages;
            }
        };

        return new BalanceSheetReader($layer);
    }

    /**
     * Ведомость в том же виде, в каком её отдаёт 1С.
     *
     * @param string $title заголовок во второй строке — им подменяем форму и период
     */
    private function writeBalanceSheet(
        string $title = 'Оборотно-сальдовая ведомость за Июль 2026 г.',
        mixed $rawTurnover = null,
    ): string {
        $book  = new Spreadsheet();
        $sheet = $book->getActiveSheet();

        $sheet->setCellValue('A1', 'Общество с ограниченной ответственностью "Тест"');
        $sheet->setCellValue('A2', $title);

        // Шапка: верхний уровень объединён, нижний — по одной ячейке.
        $sheet->setCellValue('A4', 'Счет, Наименование счета');
        $sheet->setCellValue('B4', 'Показатели');
        $sheet->setCellValue('C4', 'Сальдо на начало периода');
        $sheet->setCellValue('E4', 'Обороты за период');
        $sheet->setCellValue('H4', 'Сальдо на конец периода');
        $sheet->mergeCells('C4:D4');
        $sheet->mergeCells('E4:G4');
        $sheet->mergeCells('H4:I4');

        $sheet->setCellValue('B5', 'БУ');
        $sheet->setCellValue('C5', 'Дебет');
        $sheet->setCellValue('D5', 'Кредит');
        $sheet->setCellValue('E5', 'Дебет');
        $sheet->setCellValue('F5', 'Кредит');
        $sheet->setCellValue('H5', 'Дебет');
        $sheet->setCellValue('I5', 'Кредит');

        // Соседний счёт — чтобы поиск не хватал первую попавшуюся строку.
        $sheet->setCellValue('A6', '3110, Счета к оплате за товары и услуги');
        $sheet->setCellValue('B6', 'БУ');
        $sheet->setCellValue('F6', 111.11);

        // Искомый счёт: его собственная строка.
        $sheet->setCellValue('A7', '3210, Авансы покупателей и заказчиков');
        $sheet->setCellValue('B7', 'БУ');
        $sheet->setCellValue('D7', 1676987.22);   // сальдо на начало по кредиту — не оно
        $sheet->setCellValue('E7', 419652.47);    // оборот по дебету
        // Оборот по кредиту, тот самый. $rawTurnover подменяет его строкой из выгрузки:
        // так проверяем, что читалка делает с разделителями разрядов и с нечислами.
        $sheet->setCellValue('F7', $rawTurnover ?? 87513.60);
        $sheet->setCellValue('I7', 1344848.35);   // сальдо на конец по кредиту — не оно

        // Валютная подстрока и «Вал.» под ней: обе не должны попасться.
        $sheet->setCellValue('A8', 'RUB');
        $sheet->setCellValue('B8', 'БУ');
        $sheet->setCellValue('F8', 55555.55);
        $sheet->setCellValue('B9', 'Вал.');
        $sheet->setCellValue('F9', 76800);

        // Счёт с нулевым оборотом: 1С печатает пустую ячейку, а не ноль.
        $sheet->setCellValue('A10', '3420, Подоходный налог на доходы сотрудников');
        $sheet->setCellValue('B10', 'БУ');

        $path = tempnam(sys_get_temp_dir(), 'osv') . '.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    /**
     * Ведомость с произвольным списком строк счетов: ['3210, Авансы' => 87513.60].
     *
     * Шапка и заголовок те же, что в writeBalanceSheet, а вот строки счетов задаёт тест:
     * порядок строк тут и есть предмет проверки.
     */
    private function writeSheetWithAccountRows(array $accountRows): string
    {
        $book  = new Spreadsheet();
        $sheet = $book->getActiveSheet();

        $sheet->setCellValue('A1', 'Общество с ограниченной ответственностью "Тест"');
        $sheet->setCellValue('A2', 'Оборотно-сальдовая ведомость за Июль 2026 г.');

        $sheet->setCellValue('A4', 'Счет, Наименование счета');
        $sheet->setCellValue('B4', 'Показатели');
        $sheet->setCellValue('C4', 'Сальдо на начало периода');
        $sheet->setCellValue('E4', 'Обороты за период');
        $sheet->setCellValue('H4', 'Сальдо на конец периода');
        $sheet->mergeCells('C4:D4');
        $sheet->mergeCells('E4:G4');
        $sheet->mergeCells('H4:I4');

        $sheet->setCellValue('B5', 'БУ');
        $sheet->setCellValue('C5', 'Дебет');
        $sheet->setCellValue('D5', 'Кредит');
        $sheet->setCellValue('E5', 'Дебет');
        $sheet->setCellValue('F5', 'Кредит');
        $sheet->setCellValue('H5', 'Дебет');
        $sheet->setCellValue('I5', 'Кредит');

        $row = 6;

        foreach ($accountRows as $first => $credit) {
            $sheet->setCellValue("A{$row}", (string) $first);
            $sheet->setCellValue("B{$row}", 'БУ');
            $sheet->setCellValue("F{$row}", $credit);
            $row++;
        }

        $path = tempnam(sys_get_temp_dir(), 'osv') . '.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    public function test_reads_credit_turnover_of_the_account(): void
    {
        $result = $this->reader()->turnover($this->file, '3210', 'credit');

        $this->assertTrue($result->isFound(), $result->reason ?? '');
        $this->assertSame(87513.60, $result->value);
    }

    /** Дебет и кредит стоят рядом: перепутать их — получить правдоподобное, но чужое число. */
    public function test_reads_debit_turnover_of_the_account(): void
    {
        $result = $this->reader()->turnover($this->file, '3210', 'debit');

        $this->assertSame(419652.47, $result->value);
    }

    /**
     * Ключевая ловушка: «Кредит» в шапке трижды.
     *
     * Если зацепиться за слово, а не за пару «Обороты за период + Кредит», ответом
     * станет сальдо — число того же порядка, и подмену никто не заметит.
     */
    public function test_does_not_take_opening_or_closing_balance(): void
    {
        $value = $this->reader()->turnover($this->file, '3210', 'credit')->value;

        $this->assertNotSame(1676987.22, $value, 'взяли сальдо на начало');
        $this->assertNotSame(1344848.35, $value, 'взяли сальдо на конец');
    }

    /** Вторая ловушка: под счётом идут его валютные подстроки, суммы там другие. */
    public function test_does_not_take_currency_sub_rows(): void
    {
        $value = $this->reader()->turnover($this->file, '3210', 'credit')->value;

        $this->assertNotSame(55555.55, $value, 'взяли подстроку RUB');
        $this->assertNotSame(76800.0, $value, 'взяли строку «Вал.» — это сумма в валюте, а не в сомах');
    }

    /**
     * Пустая ячейка означает, что оборот не напечатан: нулевые обороты 1С не печатает.
     *
     * Раньше читалка отдавала здесь уверенный 0.0 со статусом «прочитано», и рядом с нулём
     * в отчёте это давало зелёное «Совпало» из двух чисел, которых никто не видел. Теперь
     * это то же самое, что отсутствующая строка счёта, и решение принимает сверка.
     */
    public function test_empty_cell_means_no_turnover(): void
    {
        $result = $this->reader()->turnover($this->file, '3420', 'credit');

        $this->assertSame(DocumentValue::NOT_FOUND, $result->status);
        $this->assertNull($result->value);
        $this->assertStringContainsString('F10', $result->reason);
        // Форма опознана, значит период известен: без него строка не встанет в пару.
        $this->assertSame('01.07.2026 – 31.07.2026', $result->period?->label());
    }

    /**
     * Разделители разрядов, какие встречаются в выгрузках и в печати.
     *
     * Раньше тут стояло приведение к float, а оно обрезает строку по первому непонятному
     * знаку: «87 513,60» с узким неразрывным пробелом превращалось в 87, а перенос строки
     * внутри ячейки съедал копейки. Число при этом выглядело прочитанным.
     */
    public function test_reads_numbers_with_any_thousand_separator(): void
    {
        foreach ([
            'обычный пробел'        => '87 513,60',
            'неразрывный'           => "87\u{00A0}513,60",
            'узкий неразрывный'     => "87\u{202F}513,60",
            'тонкий'                => "87\u{2009}513,60",
            'перенос внутри ячейки' => "87 513,\n60",
        ] as $name => $raw) {
            $result = $this->reader()->turnover($this->writeBalanceSheet(rawTurnover: $raw), '3210', 'credit');

            $this->assertTrue($result->isFound(), "{$name}: " . ($result->reason ?? ''));
            $this->assertSame(87513.60, $result->value, $name);
        }
    }

    /** Настоящий знак «минус» вместо дефиса: раньше давал 0.0 со статусом «прочитано». */
    public function test_reads_negative_turnover_written_with_a_minus_sign(): void
    {
        $result = $this->reader()->turnover($this->writeBalanceSheet(rawTurnover: "\u{2212}87513,60"), '3210', 'credit');

        $this->assertTrue($result->isFound(), $result->reason ?? '');
        $this->assertSame(-87513.60, $result->value);
    }

    /**
     * Всё, что на число не похоже, это отказ, а не догадка.
     *
     * Раньше каждая из этих ячеек молча превращалась в число: «1.234.567,89» в 1.234, сумма
     * в скобках и слово в ноль. По такому числу сверка выносила вердикт.
     */
    public function test_refuses_a_cell_that_is_not_a_number(): void
    {
        foreach ([
            'точка как разделитель разрядов' => '1.234.567,89',
            'минус скобками'                 => '(87 513,60)',
            'прочерк'                        => '-',
            'слова вместо суммы'             => 'нет данных',
            'звёздочки'                      => '***',
        ] as $name => $raw) {
            $result = $this->reader()->turnover($this->writeBalanceSheet(rawTurnover: $raw), '3210', 'credit');

            $this->assertSame(DocumentValue::UNCERTAIN, $result->status, $name);
            $this->assertNull($result->value, $name);
            // В причине видно саму ячейку и её содержимое: человек откроет файл и посмотрит.
            $this->assertStringContainsString('F7', $result->reason, $name);
            $this->assertStringContainsString(trim($raw), $result->reason, $name);
            // Период есть: строка попадёт на страницу, а не пропадёт молча.
            $this->assertSame('01.07.2026 – 31.07.2026', $result->period?->label(), $name);
        }
    }

    /** Счёта нет — это не ошибка сверки: у клиента может просто не быть таких операций. */
    public function test_missing_account_is_not_found(): void
    {
        $result = $this->reader()->turnover($this->file, '9999', 'credit');

        $this->assertSame(DocumentValue::NOT_FOUND, $result->status);
        // Форма опознана, значит период известен: сверке он нужен, чтобы поставить ведомость в пару.
        $this->assertSame('01.07.2026 – 31.07.2026', $result->period?->label());
    }

    /**
     * Субсчёт напечатан выше самого счёта.
     *
     * Раньше строка счёта искалась по границе слова, а она срабатывает и перед точкой:
     * «3210.1» считалось строкой счёта 3210. Брали первую подходящую сверху, то есть
     * субсчёт, и его оборот уходил в сверку как оборот всего счёта.
     */
    public function test_subaccount_above_the_account_is_not_taken(): void
    {
        $file = $this->writeSheetWithAccountRows([
            '3210.1, Авансы покупателей в сомах'    => 11.11,
            '3210.2, Авансы покупателей в валюте'   => 22.22,
            '3210, Авансы покупателей и заказчиков' => 87513.60,
        ]);

        $result = $this->reader()->turnover($file, '3210', 'credit');

        $this->assertTrue($result->isFound(), $result->reason ?? '');
        $this->assertSame(87513.60, $result->value);
    }

    /** Разделитель субсчёта бывает разный, и ни один из них не делает субсчёт счётом. */
    public function test_subaccount_separators_are_all_skipped(): void
    {
        foreach (['3210.1, Аванс', '3210.01, Аванс', '3210-1, Аванс', '3210/1, Аванс'] as $first) {
            $file = $this->writeSheetWithAccountRows([$first => 11.11, '3210, Авансы' => 87513.60]);

            $this->assertSame(87513.60, $this->reader()->turnover($file, '3210', 'credit')->value, $first);
        }
    }

    /** Субсчета есть, а строки самого счёта нет: складывать их на догадку мы не станем. */
    public function test_only_subaccounts_without_the_account_is_not_found(): void
    {
        $file = $this->writeSheetWithAccountRows([
            '3210.1, Авансы покупателей в сомах'  => 11.11,
            '3210.2, Авансы покупателей в валюте' => 22.22,
        ]);

        $result = $this->reader()->turnover($file, '3210', 'credit');

        $this->assertSame(DocumentValue::NOT_FOUND, $result->status);
        $this->assertNull($result->value);
    }

    /** Счёт с более длинным номером счётом не считался и раньше: это регресс. */
    public function test_account_with_a_longer_number_is_not_confused(): void
    {
        $file = $this->writeSheetWithAccountRows([
            '32101, Совсем другой счёт' => 11.11,
            '3210, Авансы'              => 87513.60,
        ]);

        $this->assertSame(87513.60, $this->reader()->turnover($file, '3210', 'credit')->value);
    }

    /** Счёт напечатан двумя строками: какую брать, непонятно, и втихую мы не выбираем. */
    public function test_two_rows_of_one_account_are_refused(): void
    {
        $file = $this->writeSheetWithAccountRows([
            '3410, Единый налог, Бишкек' => 1000.00,
            '3410, Единый налог, Ош'     => 2000.00,
        ]);

        $result = $this->reader()->turnover($file, '3410', 'credit');

        $this->assertSame(DocumentValue::UNCERTAIN, $result->status);
        $this->assertNull($result->value);
        $this->assertStringContainsString('строки 6, 7', $result->reason);
        $this->assertSame('01.07.2026 – 31.07.2026', $result->period?->label());
    }

    /**
     * Период читаем из самой ведомости, а не сверяем с месяцем задачи.
     *
     * Месяц задачи — это когда работу делали, а не за какой период отчитались: на боевом
     * сервере июльская ведомость висит на августовской задаче. Сверять периоды двух
     * документов между собой будет сама проверка.
     */
    public function test_reads_period_from_the_header(): void
    {
        $result = $this->reader()->turnover($this->file, '3210', 'credit');

        $this->assertSame('01.07.2026 – 31.07.2026', $result->period->label());
    }

    /** 1С пишет месяц то в именительном, то в родительном падеже. */
    public function test_reads_period_written_in_genitive(): void
    {
        $other = $this->writeBalanceSheet('Оборотно-сальдовая ведомость за Июля 2026 г.');

        $result = $this->reader()->turnover($other, '3210', 'credit');

        @unlink($other);
        $this->assertSame('01.07.2026 – 31.07.2026', $result->period->label());
    }

    /** Второй вид заголовка: период не словами, а датами. */
    public function test_reads_period_written_as_dates(): void
    {
        $other = $this->writeBalanceSheet('Оборотно-сальдовая ведомость за 01.04.2026 - 30.06.2026');

        $result = $this->reader()->turnover($other, '3210', 'credit');

        @unlink($other);
        $this->assertSame('01.04.2026 – 30.06.2026', $result->period->label());
        $this->assertCount(3, $result->period->months());
    }

    /**
     * Ведомость по 30-е августа считается августовской, иначе она не встанет в пару с
     * формой 161 за август. Так было на бою у Сан Планет Интернешэнл 09.10.2026.
     */
    public function test_month_without_its_last_day_is_the_whole_month(): void
    {
        $other = $this->writeBalanceSheet('Оборотно-сальдовая ведомость за 01.08.2026 - 30.08.2026');

        $result = $this->reader()->turnover($other, '3210', 'credit');

        @unlink($other);
        $this->assertSame('01.08.2026 – 31.08.2026', $result->period->label());
        $this->assertSame('2026-08-30', $result->period->printedTo?->toDateString());
    }

    /** С 1 по 15-е это не забытый последний день: период остаётся как напечатан. */
    public function test_half_a_month_stays_as_printed(): void
    {
        $other = $this->writeBalanceSheet('Оборотно-сальдовая ведомость за 01.08.2026 - 15.08.2026');

        $result = $this->reader()->turnover($other, '3210', 'credit');

        @unlink($other);
        $this->assertSame('01.08.2026 – 15.08.2026', $result->period->label());
        $this->assertNull($result->period->printedTo);
    }

    /** Полный месяц датами: напечатанный конец и есть конец, отдельно его не помним. */
    public function test_full_month_in_dates_has_no_printed_end(): void
    {
        $other = $this->writeBalanceSheet('Оборотно-сальдовая ведомость за 01.08.2026 - 31.08.2026');

        $result = $this->reader()->turnover($other, '3210', 'credit');

        @unlink($other);
        $this->assertSame('01.08.2026 – 31.08.2026', $result->period->label());
        $this->assertNull($result->period->printedTo);
    }

    /**
     * Период от месяца до месяца. Так было у Дипмаркета 30.12.2026: ведомость за 13 месяцев
     * читалась как ноябрь 2025, а «Ноябрь - Декабрь» сошла бы за один ноябрь.
     */
    public function test_reads_range_of_months(): void
    {
        $cases = [
            'за Ноябрь 2025 г. - Ноябрь 2026 г.'  => '01.11.2025 – 30.11.2026',
            'за Ноябрь 2026 г. - Декабрь 2026 г.' => '01.11.2026 – 31.12.2026',
            'за Январь - Сентябрь 2026 г.'        => '01.01.2026 – 30.09.2026',
            'за Март 2026 — Май 2026'             => '01.03.2026 – 31.05.2026',
            'за Ноябрь 2026 г. - Ноябрь 2026 г.'  => '01.11.2026 – 30.11.2026',
        ];

        foreach ($cases as $title => $expected) {
            $other  = $this->writeBalanceSheet("Оборотно-сальдовая ведомость {$title}");
            $result = $this->reader()->turnover($other, '3210', 'credit');
            @unlink($other);

            $this->assertSame($expected, $result->period?->label(), $title);
        }
    }

    /** Конец раньше начала: не гадаем, какой месяц имели в виду. */
    public function test_reversed_range_of_months_is_refused(): void
    {
        $other = $this->writeBalanceSheet('Оборотно-сальдовая ведомость за Ноябрь 2026 г. - Ноябрь 2025 г.');

        $result = $this->reader()->turnover($other, '3210', 'credit');

        @unlink($other);
        $this->assertSame(DocumentValue::WRONG_DOC, $result->status);
        $this->assertNull($result->period);
    }

    /** Май не должен путаться с мартом: у них общее начало. */
    public function test_may_is_not_confused_with_march(): void
    {
        $other = $this->writeBalanceSheet('Оборотно-сальдовая ведомость за Май 2026 г.');

        $result = $this->reader()->turnover($other, '3210', 'credit');

        @unlink($other);
        $this->assertSame('01.05.2026 – 31.05.2026', $result->period->label());
    }

    /**
     * Период не разобрали — отказываемся.
     *
     * Догадка тут хуже отказа: по периоду дальше подбирают вторую половину пары, и
     * ошибка увела бы сверку на документы за другой месяц.
     */
    public function test_rejects_balance_sheet_without_a_period(): void
    {
        $other = $this->writeBalanceSheet('Оборотно-сальдовая ведомость');

        $result = $this->reader()->turnover($other, '3210', 'credit');

        @unlink($other);
        $this->assertSame(DocumentValue::WRONG_DOC, $result->status);
        $this->assertStringContainsString('период', $result->reason);
    }

    /** Ведомость за год вместо месяца: отказ с понятной причиной, а не «не разобрали период». */
    public function test_yearly_balance_sheet_is_named_as_such(): void
    {
        $yearly = $this->writeBalanceSheet('Оборотно-сальдовая ведомость за 2024 г.');

        $result = $this->reader()->turnover($yearly, '3210', 'credit');

        @unlink($yearly);
        $this->assertSame(DocumentValue::WRONG_DOC, $result->status);
        $this->assertSame('Ведомость за 2024 год, а нужна за месяц', $result->reason);
    }

    /** Квартал словами годом не считается: «за 2 квартал 2026 г.» не превращается в «за 2026 год». */
    public function test_quarter_in_words_is_not_taken_for_a_year(): void
    {
        $quarter = $this->writeBalanceSheet('Оборотно-сальдовая ведомость за 2 квартал 2026 г.');

        $result = $this->reader()->turnover($quarter, '3210', 'credit');

        @unlink($quarter);
        $this->assertSame('В заголовке ведомости не разобрали период', $result->reason);
    }

    /**
     * Таблица читается, но это не ведомость.
     *
     * Главная защита от подмены: без неё разбор пошёл бы искать счёт в чужом документе
     * и с какой-то вероятностью что-нибудь да нашёл.
     */
    public function test_other_spreadsheet_is_rejected(): void
    {
        $other = $this->writeBalanceSheet('Реестр электронных счетов-фактур за Июль 2026 г.');

        $result = $this->reader()->turnover($other, '3210', 'credit');

        @unlink($other);
        $this->assertSame(DocumentValue::WRONG_DOC, $result->status);
        $this->assertStringContainsString('не оборотно-сальдовая', $result->reason);
    }

    /**
     * Текстовый файл PhpSpreadsheet открывает как csv, и он проходит дальше.
     *
     * Отбивает его уже проверка формы — и это ровно то, что нужно: важно не то, на каком
     * шаге мы отказались, а то, что числа из чужого файла наружу не ушли.
     */
    public function test_text_file_is_rejected_as_not_a_balance_sheet(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'notxls');
        file_put_contents($path, "просто текст\nвторая строка");

        $result = $this->reader()->turnover($path, '3210', 'credit');

        @unlink($path);
        $this->assertSame(DocumentValue::WRONG_DOC, $result->status);
    }

    /**
     * Битый PDF: разборщик до текста не доберётся.
     *
     * Здесь берём настоящий разборщик, а не подставной: проверяем именно то, что файл
     * не открылся, а этого с подставным не увидеть.
     */
    public function test_unreadable_file(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'broken') . '.pdf';
        file_put_contents($path, "%PDF-1.7\nни оглавления, ни объектов");

        $result = (new BalanceSheetReader(new PdfTextLayer()))->turnover($path, '3210', 'credit');

        @unlink($path);
        $this->assertSame(DocumentValue::UNREADABLE, $result->status);
    }

    /** След нужен, чтобы человек открыл файл и увидел ту же ячейку. */
    public function test_trace_points_at_the_cell(): void
    {
        $result = $this->reader()->turnover($this->file, '3210', 'credit');

        $this->assertSame('F7', $result->trace['ячейка']);
        $this->assertSame('Обороты за период / Кредит', $result->trace['колонка']);
    }

    // ---------------------------------------------------------------------
    // Печать ведомости в PDF: тот же разбор, другой способ получить таблицу
    // ---------------------------------------------------------------------

    /** Координаты взяты с боевых ведомостей: у всех трёх, что смотрели, шапка совпала. */
    private const PDF_COLUMNS = [
        'счёт'         => 59.0,
        'показатели'   => 100.0,
        'сальдо_нач_д' => 136.0,
        'сальдо_нач_к' => 208.0,
        'оборот_д'     => 281.0,
        'оборот_к'     => 353.0,
        'сальдо_кон_д' => 425.0,
        'сальдо_кон_к' => 497.0,
    ];

    /**
     * Ведомость, напечатанная в PDF.
     *
     * Воспроизведены две особенности живых файлов: слово «Показатели» переносится и
     * оставляет между уровнями шапки строки-обрывки, а числа прижаты вправо, поэтому
     * начинаются заметно правее начала своей колонки.
     *
     * @return PdfWord[]
     */
    private function pdfBalanceSheet(string $title = 'Оборотно-сальдовая ведомость за Июль 2026 г.'): array
    {
        $c = self::PDF_COLUMNS;
        $w = [];
        $at = function (float $column, float $top, string $text) use (&$w) {
            // Число прижато вправо: сдвигаем начало внутрь колонки, как в настоящем файле.
            $w[] = new PdfWord($column + (is_numeric(str_replace([' ', ','], ['', '.'], $text)) ? 25.0 : 0.0), $top, $text);
        };

        $at($c['счёт'], -804, 'ип "Тестовый"');
        $at($c['счёт'], -791, $title);

        $at($c['счёт'], -777, 'Счет');
        $at($c['показатели'], -777, 'Показа');
        $at($c['сальдо_нач_д'], -777, 'Сальдо на начало периода');
        $at($c['оборот_д'], -777, 'Обороты за период');
        $at($c['сальдо_кон_д'], -777, 'Сальдо на конец периода');

        // Обрывки переносимого «Показателя» — из-за них нижний уровень шапки не соседняя строка.
        $at($c['показатели'], -767, '-');
        $at($c['показатели'], -757, 'тели');

        $at($c['показатели'], -745, 'БУ');
        $at($c['сальдо_нач_д'], -745, 'Дебет');
        $at($c['сальдо_нач_к'], -745, 'Кредит');
        $at($c['оборот_д'], -745, 'Дебет');
        $at($c['оборот_к'], -745, 'Кредит');
        $at($c['сальдо_кон_д'], -745, 'Дебет');
        $at($c['сальдо_кон_к'], -745, 'Кредит');

        // Соседний счёт — чтобы поиск не хватал первую попавшуюся строку.
        $at($c['счёт'], -600, '3110');
        $at($c['показатели'], -600, 'БУ');
        $at($c['оборот_к'], -600, '111,11');

        // Искомый счёт: заполнены все четыре колонки, числа разные.
        $at($c['счёт'], -586, '3210');
        $at($c['показатели'], -586, 'БУ');
        $at($c['сальдо_нач_к'], -586, '1 676 987,22');
        $at($c['оборот_д'], -586, '419 652,47');
        $at($c['оборот_к'], -586, '87 513,60');
        $at($c['сальдо_кон_к'], -586, '1 344 848,35');

        // Валютная подстрока и «Вал.» под ней: обе не должны попасться.
        $at($c['счёт'], -575, 'KGS');
        $at($c['показатели'], -575, 'БУ');
        $at($c['оборот_к'], -575, '55 555,55');
        $at($c['показатели'], -565, 'Вал.');
        $at($c['оборот_к'], -565, '76 800,00');

        $at($c['счёт'], -463, 'Итого');
        $at($c['показатели'], -463, 'БУ');
        $at($c['оборот_к'], -463, '999 999,99');

        return $w;
    }

    /**
     * Следующая страница печати: своя шапка (1С обычно её повторяет) и строки счетов.
     *
     * Высота по умолчанию та же, что у счёта 3210 на первой странице: на каждой странице
     * координаты отсчитываются заново, и строки разных страниц не должны слипаться.
     *
     * @param array<string, string> $accountRows номер счёта => оборот по кредиту
     * @return PdfWord[]
     */
    private function pdfNextPage(array $accountRows, bool $withHeader = true, float $top = -586.0): array
    {
        $c  = self::PDF_COLUMNS;
        $w  = [];
        $at = function (float $column, float $line, string $text) use (&$w) {
            $w[] = new PdfWord($column + (is_numeric(str_replace([' ', ','], ['', '.'], $text)) ? 25.0 : 0.0), $line, $text);
        };

        if ($withHeader) {
            $at($c['счёт'], -777, 'Счет');
            $at($c['показатели'], -777, 'Показа');
            $at($c['сальдо_нач_д'], -777, 'Сальдо на начало периода');
            $at($c['оборот_д'], -777, 'Обороты за период');
            $at($c['сальдо_кон_д'], -777, 'Сальдо на конец периода');

            $at($c['показатели'], -745, 'БУ');
            $at($c['сальдо_нач_д'], -745, 'Дебет');
            $at($c['сальдо_нач_к'], -745, 'Кредит');
            $at($c['оборот_д'], -745, 'Дебет');
            $at($c['оборот_к'], -745, 'Кредит');
            $at($c['сальдо_кон_д'], -745, 'Дебет');
            $at($c['сальдо_кон_к'], -745, 'Кредит');
        }

        foreach ($accountRows as $account => $credit) {
            $at($c['счёт'], $top, (string) $account);
            $at($c['показатели'], $top, 'БУ');
            $at($c['оборот_к'], $top, $credit);
            $top -= 14.0;
        }

        return $w;
    }

    /** Счёт со второй страницы находится: полная ведомость на одну страницу не влезает. */
    public function test_pdf_account_on_the_second_page_is_found(): void
    {
        $reader = $this->readerWithPages([
            1 => $this->pdfBalanceSheet(),
            2 => $this->pdfNextPage(['3534' => '500,00'], top: -700.0),
        ]);

        $result = $reader->turnover('осв.pdf', '3534', 'credit');

        $this->assertTrue($result->isFound(), $result->reason ?? '');
        $this->assertSame(500.0, $result->value);
        $this->assertSame('01.07.2026 – 31.07.2026', $result->period?->label());
    }

    /** Строки разных страниц не слипаются, даже если стоят на одной высоте. */
    public function test_pdf_rows_of_different_pages_do_not_merge(): void
    {
        $reader = $this->readerWithPages([
            1 => $this->pdfBalanceSheet(),
            2 => $this->pdfNextPage(['3534' => '500,00']),
        ]);

        $this->assertSame(500.0, $reader->turnover('осв.pdf', '3534', 'credit')->value);
        $this->assertSame(87513.60, $reader->turnover('осв.pdf', '3210', 'credit')->value);
    }

    /** Своей шапки на странице нет: берём колонки той страницы, где она была. */
    public function test_pdf_page_without_its_own_header_uses_columns_of_the_first(): void
    {
        $reader = $this->readerWithPages([
            1 => $this->pdfBalanceSheet(),
            2 => $this->pdfNextPage(['3534' => '500,00'], withHeader: false, top: -700.0),
        ]);

        $this->assertSame(500.0, $reader->turnover('осв.pdf', '3534', 'credit')->value);
    }

    /**
     * Часть страниц без текста: к распечатке подшит скан.
     *
     * Сказать «такого счёта в ведомости нет» мы не вправе: что на нечитаемых страницах,
     * неизвестно. Счета с прочитанных страниц при этом читаются как обычно.
     */
    public function test_pdf_with_a_scanned_page_does_not_claim_the_account_is_missing(): void
    {
        $reader = $this->readerWithPages([1 => $this->pdfBalanceSheet(), 2 => []]);

        $result = $reader->turnover('осв.pdf', '9999', 'credit');

        $this->assertSame(DocumentValue::UNCERTAIN, $result->status);
        $this->assertStringContainsString('без текста', $result->reason);
        $this->assertSame(87513.60, $reader->turnover('осв.pdf', '3210', 'credit')->value);
    }

    public function test_reads_credit_turnover_from_pdf(): void
    {
        $result = $this->reader($this->pdfBalanceSheet())->turnover('осв.pdf', '3210', 'credit');

        $this->assertTrue($result->isFound(), $result->reason ?? '');
        $this->assertSame(87513.60, $result->value);
        $this->assertSame('01.07.2026 – 31.07.2026', $result->period->label());
    }

    public function test_reads_debit_turnover_from_pdf(): void
    {
        $result = $this->reader($this->pdfBalanceSheet())->turnover('осв.pdf', '3210', 'debit');

        $this->assertSame(419652.47, $result->value);
    }

    /** Та же ловушка, что и в Excel: «Кредит» в шапке трижды. */
    public function test_pdf_does_not_take_balance_columns(): void
    {
        $value = $this->reader($this->pdfBalanceSheet())->turnover('осв.pdf', '3210', 'credit')->value;

        $this->assertNotSame(1676987.22, $value, 'взяли сальдо на начало');
        $this->assertNotSame(1344848.35, $value, 'взяли сальдо на конец');
    }

    /** И вторая: под счётом идут валютные подстроки. */
    public function test_pdf_does_not_take_currency_sub_rows(): void
    {
        $value = $this->reader($this->pdfBalanceSheet())->turnover('осв.pdf', '3210', 'credit')->value;

        $this->assertNotSame(55555.55, $value, 'взяли подстроку KGS');
        $this->assertNotSame(76800.0, $value, 'взяли строку «Вал.»');
    }

    /**
     * Ведомость без колонки «Показатели»: «БУ» один раз в шапке, у строк счетов пометки
     * нет. Так выгружены ведомости ИП Айткеевой, и читались они как пустые (28.10.2026).
     */
    public function test_pdf_without_indicator_column_is_read(): void
    {
        $c  = self::PDF_COLUMNS;
        $w  = [];
        $at = function (string $column, float $top, string $text) use ($c, &$w) {
            $w[] = new PdfWord($c[$column] + (is_numeric(str_replace([' ', ','], ['', '.'], $text)) ? 25.0 : 0.0), $top, $text);
        };

        $at('счёт', -804, 'ИП Айткеева');
        $at('счёт', -791, 'Оборотно-сальдовая ведомость за Август 2026 г.');
        $at('счёт', -780, 'Выводимые данные: БУ (данные бухгалтерского учета)');
        $at('счёт', -767, 'Счет, Наименование счета');
        $at('сальдо_нач_д', -767, 'Сальдо на начало периода');
        $at('оборот_д', -767, 'Обороты за период');
        $at('сальдо_кон_д', -767, 'Сальдо на конец периода');
        foreach (['сальдо_нач_д' => 'Дебет', 'сальдо_нач_к' => 'Кредит', 'оборот_д' => 'Дебет', 'оборот_к' => 'Кредит', 'сальдо_кон_д' => 'Дебет', 'сальдо_кон_к' => 'Кредит'] as $column => $text) {
            $at($column, -755, $text);
        }
        $at('счёт', -600, '3410, Налог на прибыль к оплате');
        $at('сальдо_нач_к', -600, '24 000,00');
        $at('оборот_д', -600, '76 000,00');
        $at('оборот_к', -600, '52 000,00');
        $at('счёт', -586, 'KGS');
        $at('оборот_к', -586, '55 555,55');
        $at('счёт', -463, 'Итого');
        $at('оборот_к', -463, '999 999,99');

        $reader = $this->reader($w);

        $this->assertSame(52000.0, $reader->turnover('осв.pdf', '3410', 'credit')->value);
        $this->assertSame(76000.0, $reader->turnover('осв.pdf', '3410', 'debit')->value);
        $this->assertSame('В ведомости нет счёта 3210', $reader->turnover('осв.pdf', '3210', 'credit')->reason);
    }

    /** Чужой PDF: без шапки ведомости колонок не найти, и гадать нельзя. */
    /** Разбор у Excel и PDF общий, поэтому субсчёт не должен подменять счёт и здесь. */
    public function test_pdf_subaccount_above_the_account_is_not_taken(): void
    {
        $c     = self::PDF_COLUMNS;
        $words = array_merge($this->pdfBalanceSheet(), [
            new PdfWord($c['счёт'], -595.0, '3210.1'),
            new PdfWord($c['показатели'], -595.0, 'БУ'),
            new PdfWord($c['оборот_к'] + 25.0, -595.0, '11,11'),
        ]);

        $result = $this->reader($words)->turnover('осв.pdf', '3210', 'credit');

        $this->assertTrue($result->isFound(), $result->reason ?? '');
        $this->assertSame(87513.60, $result->value);
    }

    public function test_pdf_without_balance_sheet_header_is_rejected(): void
    {
        $words = [new PdfWord(59.0, -100.0, 'Счет на оплату № 12'), new PdfWord(59.0, -120.0, '1 000,00')];

        $result = $this->reader($words)->turnover('счёт.pdf', '3210', 'credit');

        $this->assertSame(DocumentValue::WRONG_DOC, $result->status);
    }

    /**
     * Скан, сохранённый в PDF: текста нет вовсе. Документ может быть и тем, поэтому это
     * не «не та форма», а отдельный ответ.
     */
    public function test_pdf_without_text_is_a_scan(): void
    {
        $result = $this->reader([])->turnover('скан.pdf', '3210', 'credit');

        $this->assertSame(DocumentValue::SCAN, $result->status);
    }

    /**
     * Проверки берут из одной ведомости обороты по нескольким счетам. Файл разбираем один
     * раз: разбор на каждый счёт упёрся на бою в ограничение времени запроса.
     */
    public function test_pdf_is_parsed_once_for_several_accounts(): void
    {
        $layer = new class($this->pdfBalanceSheet()) extends PdfTextLayer {
            public int $calls = 0;

            public function __construct(private array $words) {}

            public function words(string $path, int $page = 1): array
            {
                $this->calls++;

                return $this->words;
            }

            public function pages(string $path): array
            {
                $this->calls++;

                return [1 => $this->words];
            }
        };

        $reader = new BalanceSheetReader($layer);

        $this->assertTrue($reader->turnover('осв.pdf', '3210', 'credit')->isFound());
        $this->assertTrue($reader->turnover('осв.pdf', '3210', 'debit')->isFound());
        $this->assertSame(DocumentValue::NOT_FOUND, $reader->turnover('осв.pdf', '9999', 'credit')->status);

        $this->assertSame(1, $layer->calls);
    }

    // --- Остатки на конец периода, проверка №14 ------------------------------------------

    /**
     * Ведомость с сальдо: счёт => [дебет на начало, дебет на конец, кредит на конец].
     */
    private function closing(array $accounts, bool $withClosingColumns = true): DocumentValue
    {
        $book  = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->fromArray([
            ['Общество "Тест"'],
            ['Оборотно-сальдовая ведомость за Декабрь 2026 г.'],
            [],
            ['Счет', 'Показатели', 'Сальдо на начало периода', null, 'Обороты за период', null, null, $withClosingColumns ? 'Сальдо на конец периода' : null],
            [null, 'БУ', 'Дебет', 'Кредит', 'Дебет', 'Кредит', null, 'Дебет', 'Кредит'],
        ]);

        $r = 6;

        foreach ($accounts as $name => [$opening, $debit, $credit]) {
            $sheet->setCellValueExplicit("A{$r}", (string) $name, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValue("B{$r}", $name === 'Вал.' ? 'Вал.' : 'БУ');
            $sheet->setCellValue("C{$r}", $opening);
            $sheet->setCellValue("E{$r}", 700);
            $sheet->setCellValue("F{$r}", 700);
            $sheet->setCellValue("H{$r}", $debit);
            $sheet->setCellValue("I{$r}", $credit);
            $r++;
        }

        $path = tempnam(sys_get_temp_dir(), 'osv') . '.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        try {
            return $this->reader()->closingIssues($path);
        } finally {
            unlink($path);
        }
    }

    public function test_clean_closing_balances(): void
    {
        $value = $this->closing([
            '0000, Вспомогательный' => [500, null, null],   // на начало был, к концу закрыт
            '1110, Касса'           => [null, 100, null],
            '3410, Единый налог'    => [null, null, -8101.68],   // не из списка
            '6110, Выручка'         => [300, null, null],
            '8010, Зарплата'        => [null, 0.5, null],   // меньше сома
            'Итого'                 => [null, 999, 999],
        ]);

        $this->assertTrue($value->isFound());
        $this->assertSame(0.0, $value->value);
        $this->assertSame([], $value->trace['остатки']);
    }

    public function test_closing_balance_on_auxiliary_account_on_either_side(): void
    {
        $this->assertSame(['0000: остаток 323 943,59 по дебету'], $this->closing(['0000, Вспомогательный' => [null, 323943.59, null]])->trace['остатки']);
        $this->assertSame(['0000: остаток 4 087,89 по кредиту'], $this->closing(['0000' => [null, null, 4087.89]])->trace['остатки']);
        $this->assertSame(['0000: остаток -20,00 по дебету'], $this->closing(['0000' => [null, -20, null]])->trace['остатки']);
    }

    public function test_negative_money_is_found_in_both_printed_forms(): void
    {
        $value = $this->closing([
            '1110, Касса'    => [null, -5000, null],
            '1120, Валюта'   => [null, 10, null],
            'USD'            => [null, -77, null],   // валютная подстрока, не счёт
            '1210, Банк'     => [null, null, 250.5],
            '1210.1, Субсчёт' => [null, -9, null],
            '1410, Дебиторы' => [null, -9, null],
        ]);

        $this->assertSame(['1110: отрицательный остаток -5 000,00', '1210: отрицательный остаток -250,50'], $value->trace['остатки']);
        $this->assertSame(5250.5, $value->value);
    }

    public function test_income_and_expense_accounts_must_be_closed(): void
    {
        $value = $this->closing([
            '5999, Свод'    => [null, 5, null],
            '6110, Выручка' => [null, null, 100],
            '7110, Затраты' => [null, 40, null],
            '8010, Расходы' => [null, 3, null],
            '9910, Налог'   => [null, 2, null],
        ]);

        $this->assertSame(['6110', '7110', '8010', '9910'], array_map(fn ($i) => substr($i, 0, 4), $value->trace['остатки']));
    }

    public function test_unreadable_closing_balance_is_never_clean(): void
    {
        $this->assertSame(DocumentValue::UNCERTAIN, $this->closing(['0000' => [null, 'см. ниже', null]])->status);
        $this->assertSame(DocumentValue::UNCERTAIN, $this->closing(['0000' => [null, null, null]], false)->status);
        $this->assertSame(DocumentValue::UNCERTAIN, $this->closing(['Итого' => [null, 1, 1]])->status);

        // Найденная ошибка остаётся ошибкой, непонятное дописано рядом.
        $mixed = $this->closing(['0000' => [null, 50, null], '6110' => [null, '?', null]]);
        $this->assertTrue($mixed->isFound());
        $this->assertCount(1, $mixed->trace['не разобрано']);
    }
}

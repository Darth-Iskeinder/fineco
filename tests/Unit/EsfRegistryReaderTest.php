<?php

namespace Tests\Unit;

use App\Services\AutoAudit\DocumentValue;
use App\Services\AutoAudit\EsfRegistryReader;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;

/**
 * Разбор реестра ЭСФ (проверка №13).
 *
 * Реестр собираем синтетический по образцу боевой выгрузки «Реестр ЭСФ из ИС»: вкладка
 * «Приложение 01» с шапкой в объединённых ячейках, строкой номеров колонок 1-14 и датами
 * числами Excel; рядом «Приложение 02» с покупками, которое читать нельзя. Боевой файл в
 * репозиторий не кладём: в нём продажи живого клиента.
 */
class EsfRegistryReaderTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function test_sums_first_rows_by_operations_count_and_skips_advances_below(): void
    {
        $file = $this->registry(3, [
            ['2026-09-05', '2026-09-05', 1000.00, 120.00],
            ['2026-09-10', '2026-09-10', 2500.50, 300.06],
            ['2026-09-20', '2026-09-20', -400.00, -48.00],   // корректировка: минус нормален
            ['2026-09-25', '2026-09-25', 99999.00, 0.00],    // ДП, аванс: не считается
        ]);

        $value = (new EsfRegistryReader())->sales($file);

        $this->assertSame(DocumentValue::FOUND, $value->status);
        $this->assertSame(3100.50, $value->value);
        $this->assertSame('сентябрь 2026', $value->period->title());
    }

    /** Для №16: авансы под продажами прибавляются, даже если они с минусом, строка без вида не аванс. */
    public function test_sales_with_advances(): void
    {
        $file = $this->registry(1, [
            ['2026-09-05', '2026-09-05', 1000.00, 120.00],
            ['2026-09-25', '2026-09-25', 500.00, 60.00, null, 'АВАНС-1'],
            ['2026-09-26', '2026-09-26', -200.00, -24.00, null, 'АВАНС-1'],
            ['2026-09-27', '2026-09-27', 99999.00, 0.00],
        ]);

        $reader = new EsfRegistryReader();
        $value  = $reader->salesWithAdvances($file);

        $this->assertSame(1700.00, $value->value);
        $this->assertSame([EsfRegistryReader::ADVANCES => 700.00], $value->parts);
        $this->assertSame('сентябрь 2026', $value->period->title());
        $this->assertSame(1000.00, $reader->sales($file)->value);
        $this->assertSame([], $reader->sales($file)->parts);
    }

    public function test_registry_with_advances_only(): void
    {
        $file = $this->registry(0, [['2026-09-25', '2026-09-25', 92105.27, 11052.63, null, 'АВАНС-1']]);

        $reader = new EsfRegistryReader();

        $this->assertSame(0.0, $reader->sales($file)->value);
        $this->assertSame(92105.27, $reader->salesWithAdvances($file)->value);
    }

    public function test_period_is_taken_by_delivery_date_not_issue_date(): void
    {
        // Как в реестре Метакома за сентябрь: выписана 2 октября на поставку 29 сентября.
        $file = $this->registry(1, [['2026-10-02', '2026-09-29', 13295746.49, 1595489.58]]);

        $value = (new EsfRegistryReader())->sales($file);

        $this->assertSame(13295746.49, $value->value);
        $this->assertSame('сентябрь 2026', $value->period->title());
    }

    public function test_quarter_registry_gets_quarter_period(): void
    {
        $file = $this->registry(2, [
            ['2026-07-03', '2026-07-03', 100.00, 0.00],
            ['2026-09-28', '2026-09-28', 200.00, 0.00],
        ]);

        $value = (new EsfRegistryReader())->sales($file);

        $this->assertSame(300.00, $value->value);
        $this->assertSame('3 квартал 2026', $value->period->title());
    }

    public function test_deliveries_of_two_unrelated_months_are_named(): void
    {
        $file = $this->registry(2, [
            ['2026-08-30', '2026-08-30', 100.00, 0.00],
            ['2026-09-02', '2026-09-02', 200.00, 0.00],
        ]);

        $value = (new EsfRegistryReader())->sales($file);

        $this->assertSame(DocumentValue::WRONG_DOC, $value->status);
        $this->assertStringContainsString('август 2026, сентябрь 2026', $value->reason);
    }

    public function test_empty_registry_is_zero_without_period(): void
    {
        $value = (new EsfRegistryReader())->sales($this->registry(0, []));

        $this->assertSame(DocumentValue::FOUND, $value->status);
        $this->assertSame(0.0, $value->value);
        $this->assertNull($value->period);
    }

    public function test_fewer_rows_than_operations_count_says_registry_is_incomplete(): void
    {
        $file = $this->registry(4, [
            ['2026-09-05', '2026-09-05', 1000.00, 120.00],
            ['2026-09-06', '2026-09-06', 1000.00, 120.00],
        ]);

        $value = (new EsfRegistryReader())->sales($file);

        $this->assertSame(DocumentValue::WRONG_DOC, $value->status);
        $this->assertStringContainsString('Реестр ЭСФ неполный: в шапке «Количество операций» 4, а продаж с суммой и датой поставки 2', $value->reason);
    }

    public function test_row_that_does_not_add_up_is_named_with_numbers(): void
    {
        $file = $this->registry(1, [['2026-09-05', '2026-09-05', 1000.00, 120.00, 1500.00]]);

        $value = (new EsfRegistryReader())->sales($file);

        $this->assertSame(DocumentValue::WRONG_DOC, $value->status);
        $this->assertSame(
            'Реестр ЭСФ не сходится в строке 5: без НДС 1 000,00 плюс НДС 120,00 не равно стоимости с НДС 1 500,00',
            $value->reason,
        );
    }

    public function test_workbook_without_sales_sheet_is_not_a_registry(): void
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->setCellValue('A1', 'Оборотно-сальдовая ведомость за Сентябрь 2026 г.');

        $value = (new EsfRegistryReader())->sales($this->save($book));

        $this->assertSame(DocumentValue::WRONG_DOC, $value->status);
        $this->assertStringContainsString('Это не реестр ЭСФ', $value->reason);
    }

    public function test_pdf_is_asked_to_be_replaced_by_excel(): void
    {
        $value = (new EsfRegistryReader())->sales('/tmp/registry.pdf');

        $this->assertSame(DocumentValue::WRONG_DOC, $value->status);
        $this->assertStringContainsString('из Excel', $value->reason);
    }

    /**
     * Реестр по образцу выгрузки. Строка: [дата выписки, дата поставки, без НДС, НДС, с НДС?].
     * С НДС по умолчанию сумма двух первых.
     */
    private function registry(int $count, array $lines): string
    {
        $book = new Spreadsheet();

        // Покупки первой вкладкой: читалка должна найти продажи по заголовку, а не по месту.
        $purchases = $book->getActiveSheet()->setTitle('Приложение 02');
        $purchases->fromArray([
            ['ИНФОРМАЦИЯ ПО ПРИОБРЕТЕННЫМ МАТЕРИАЛЬНЫМ РЕСУРСАМ', null, null, null, null, null, '203  ', 'Количество операций', null, null, 1],
            ['№ Счета-фактуры/ДПБУ', 'вид ДПБУ', 'Поставщик', null, null, 'Дата поставки', 'Стоимость без НДС', 'Сумма НДС'],
            ['1', '2', '3', '4', '5', '6', '7', '8'],
            ['0002026-001-1', null, 'Поставщик', '01605202210412', '001', $this->excelDate('2026-09-18'), 777777.00, 0],
        ]);

        $sales = $book->createSheet()->setTitle('Приложение 01');
        $sales->fromArray([
            ['ИНФОРМАЦИЯ ПО ПОСТАВКАМ', null, null, null, null, null, null, null, '203  ', 'Количество операций', null, null, $count],
            ['Дата выписки', '№ Счета-фактуры/ДПБУ', 'вид ДПБУ', "Код\nпостав\n-ки", 'Покупатель', null, null, 'Дата поставки', 'Стоимость без НДС', 'Сумма НДС', 'Общая стоимость с НДС', 'Корректир сч/ф', null, "Тип\nкорректир\n сч/ф"],
            [null, null, null, null, 'Наименование (ФИО)', 'ИНН', 'Код НО/страны', null, null, null, null, '№', 'серия'],
            ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12', '13', '14'],
        ], null, 'A1', true);   // строго: иначе «0 операций» запишется пустой ячейкой
        $sales->mergeCells('A1:H1');
        $sales->mergeCells('E2:G2');

        foreach ($lines as $i => [$issued, $delivered, $cost, $vat]) {
            $total = $lines[$i][4] ?? round($cost + $vat, 2);
            $sales->fromArray([[
                $this->excelDate($issued), '0002026-003-' . $i, $lines[$i][5] ?? null, '100', 'Покупатель ' . $i, '02707200610121', '002',
                $this->excelDate($delivered), $cost, $vat, $total,
            ]], null, 'A' . (5 + $i));
        }

        return $this->save($book);
    }

    private function excelDate(string $date): float
    {
        return (float) ExcelDate::PHPToExcel(new \DateTimeImmutable($date));
    }

    private function save(Spreadsheet $book): string
    {
        $file = tempnam(sys_get_temp_dir(), 'esf') . '.xlsx';
        (new Xlsx($book))->save($file);
        $this->files[] = $file;

        return $file;
    }
}

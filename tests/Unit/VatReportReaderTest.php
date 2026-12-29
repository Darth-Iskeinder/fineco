<?php

namespace Tests\Unit;

use App\Services\AutoAudit\DocumentValue;
use App\Services\AutoAudit\PdfTextLayer;
use App\Services\AutoAudit\PdfWord;
use App\Services\AutoAudit\VatReportReader;
use PHPUnit\Framework\TestCase;

/**
 * Разбор отчёта по НДС (проверка №16).
 *
 * Координаты взяты из боевого отчёта «Мета Ком» за сентябрь 2026. Сам PDF в репозиторий не
 * кладём: в нём данные клиента, поэтому слой текста подменён.
 */
class VatReportReaderTest extends TestCase
{
    private const INN = '02011202310027';

    public function test_total_of_appendix_is_read(): void
    {
        $value = $this->read([1 => $this->front(), 2 => $this->appendix([13295746.49])]);

        $this->assertTrue($value->isFound(), (string) $value->reason);
        $this->assertSame(13295746.49, $value->value);
        $this->assertSame('сентябрь 2026', $value->period->title());
        $this->assertSame(self::INN, $value->inn);
    }

    /** Освобождённые поставки входят в итог: с реестром сравниваем все продажи, а не облагаемые. */
    public function test_exempt_and_zero_rated_sales_are_in_the_total(): void
    {
        $value = $this->read([
            1 => $this->front(['050' => 1000.0, '051' => 200.0, '053' => 300.0, '054' => 1500.0]),
            2 => $this->appendix([1000.0, 200.0, 300.0], [1500.0, 1000.0, 0.0, 200.0, 0.0, 300.0]),
        ]);

        $this->assertSame(1500.0, $value->value);
    }

    public function test_appendix_on_several_pages(): void
    {
        $value = $this->read([
            1 => $this->front(['050' => 600.0, '054' => 600.0]),
            2 => $this->appendix([100.0, 200.0], []),
            3 => $this->appendix([300.0], [600.0, 600.0, 0.0, 0.0, 0.0, 0.0]),
        ]);

        $this->assertSame(600.0, $value->value);
        $this->assertSame(3, $value->trace['поставок']);
    }

    /** Сумма НДС из Приложения 02 стоит почти там же, где стоимость в Приложении 01. */
    public function test_purchases_appendix_is_not_mixed_in(): void
    {
        $purchases = [
            new PdfWord(532.7, -434.66, '138761,06'),
            new PdfWord(598.47, -434.66, '16651,33'),
            new PdfWord(598.47, -233.41, '1582601,30'),
        ];

        $value = $this->read([1 => $this->front(), 2 => $this->appendix([13295746.49]), 3 => $purchases]);

        $this->assertSame(13295746.49, $value->value);
    }

    public function test_front_page_and_appendix_disagree(): void
    {
        $value = $this->read([
            1 => $this->front(['050' => 500.0, '054' => 500.0]),
            2 => $this->appendix([400.0]),
        ]);

        $this->assertSame(DocumentValue::WRONG_DOC, $value->status);
        $this->assertStringContainsString('всего по реестру 400,00', $value->reason);
        $this->assertStringContainsString('(поле 054) 500,00', $value->reason);
    }

    public function test_front_page_does_not_add_up(): void
    {
        $value = $this->read([1 => $this->front(['054' => 5.0]), 2 => $this->appendix([13295746.49])]);

        $this->assertSame(DocumentValue::WRONG_DOC, $value->status);
        $this->assertStringContainsString('(054) 5,00', $value->reason);
    }

    public function test_no_sales_and_no_appendix_is_zero(): void
    {
        $value = $this->read([1 => $this->front(['050' => 0.0, '054' => 0.0]), 2 => [new PdfWord(684.0, -535.0, 'НОМЕР ТЕКУЩЕГО ЛИСТА 2')]]);

        $this->assertTrue($value->isFound());
        $this->assertSame(0.0, $value->value);
    }

    public function test_front_page_alone_uses_field_054(): void
    {
        $this->assertSame(13295746.49, $this->read([1 => $this->front()])->value);
    }

    /** Итоги не на своём месте: число не гадаем, но строку с периодом показываем. */
    public function test_missing_totals_are_uncertain(): void
    {
        $value = $this->read([1 => $this->front(), 2 => [new PdfWord(500.0, -300.0, '13295746,49')]]);

        $this->assertSame(DocumentValue::UNCERTAIN, $value->status);
        $this->assertNotNull($value->period);
    }

    public function test_other_blank_scan_and_excel(): void
    {
        $other = array_filter($this->front(), fn (PdfWord $w) => $w->top < -590.0);

        $this->assertStringStartsWith('Это не отчёт по НДС', $this->read([1 => $other])->reason);
        $this->assertSame(DocumentValue::SCAN, $this->read([1 => []])->status);
        $this->assertSame(DocumentValue::WRONG_DOC, $this->read([1 => $this->front()], 'report.xlsx')->status);
    }

    // ---------------------------------------------------------------------------------

    /** @param array<int, PdfWord[]> $pages */
    private function read(array $pages, string $file = 'report.pdf'): DocumentValue
    {
        $layer = new class($pages) extends PdfTextLayer {
            public function __construct(private array $fake) {}

            public function pages(string $path): array
            {
                return $this->fake;
            }
        };

        return (new VatReportReader($layer))->sales($file);
    }

    /** @return PdfWord[] первая страница: ИНН, период и поля 050-058 */
    private function front(array $fields = []): array
    {
        $fields += ['050' => 13295746.49, '051' => 0.0, '052' => 0.0, '053' => 0.0, '054' => 13295746.49,
            '055' => 42198398.68, '056' => 0.0, '057' => 0.0, '058' => 42198398.68];
        $places = ['050' => [320.56, -538.85], '051' => [340.78, -520.14], '052' => [340.78, -501.43],
            '053' => [340.78, -482.16], '054' => [473.15, -464.58], '055' => [320.59, -447.29],
            '056' => [340.81, -427.16], '057' => [340.81, -407.94], '058' => [474.34, -387.65]];

        $words = [];

        foreach ($fields as $field => $value) {
            $words[] = new PdfWord($places[$field][0], $places[$field][1], $this->text($value));
        }

        foreach (str_split(self::INN) as $i => $digit) {
            $words[] = new PdfWord(75.68 + $i * 13.89, -702.88, $digit);
        }

        foreach (str_split('0109202630092026') as $i => $digit) {
            $words[] = new PdfWord(193.46 + $i * 18, $i < 4 ? -595.16 : -596.01, $digit);
        }

        return $words;
    }

    /**
     * Страница Приложения 01: строки поставок и под ними шесть итогов.
     *
     * @return PdfWord[]
     */
    private function appendix(array $sales, ?array $totals = null): array
    {
        $sum    = array_sum($sales);
        $totals ??= [$sum, $sum, 0.0, 0.0, 0.0, 0.0];
        $words  = [];
        $top    = -376.56;

        foreach ($sales as $sale) {
            $words[] = new PdfWord(594.21, $top, $this->text($sale));
            $words[] = new PdfWord(636.73, $top, '12,5');
            $top += 25.0;
        }

        foreach ($totals as $total) {
            $words[] = new PdfWord(593.65, $top, $this->text($total));
            $top += 17.0;
        }

        return $words;
    }

    private function text(float $value): string
    {
        return str_replace('.', ',', (string) $value);
    }
}

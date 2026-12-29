<?php

namespace App\Services\AutoAudit;

use RuntimeException;
use Throwable;

/**
 * Чтение отчёта по НДС, форма STI-062 (проверка №16).
 *
 * Берём одно число: продажи без НДС за период, строку «Всего по реестру» Приложения 01,
 * графа 9. Там все поставки: облагаемые, нулевые и освобождённые. Реестр ЭСФ складывает их
 * так же, поэтому сравнивать надо с общим итогом, а не с облагаемыми поставками.
 *
 * Бланк устроен как отчёт по единому налогу: форма нарисована картинкой, текстом лежат
 * только заполненные клетки. Числа ловим по месту, а верим им, только если сходится:
 *
 *   - первая страница: 054 = 050 + 051 + 053 (поставки), 058 = 055 + 056 (покупки);
 *   - Приложение 01: всего = облагаемые + нулевые + освобождённые;
 *   - «Всего по реестру» Приложения 01 = поле 054 первой страницы.
 *
 * Клетки первой страницы ищем по расстоянию от строки периода, а не от края листа: сдвинется
 * бланк целиком, расстояния останутся. Замеры по отчёту «Мета Ком» за сентябрь 2026.
 *
 * Приложение 02 (покупки) стоит следом за Приложением 01 и похоже на него. Отличаем по
 * левому краю графы: стоимость без НДС в Приложении 01 на 593,65, а в Приложении 02 рядом,
 * на 598,47, стоит уже сумма НДС.
 */
class VatReportReader
{
    /**
     * Клетки первой страницы: расстояние вниз от строки периода и границы левого края числа.
     * Строки бланка идут не чаще чем через 16 точек, числа в них стоят по центру клетки.
     */
    private const CELLS = [
        '050' => [56.7, 300.0, 400.0],
        '051' => [75.4, 300.0, 400.0],
        '053' => [113.4, 300.0, 400.0],
        '054' => [131.0, 440.0, 560.0],
        '055' => [148.3, 300.0, 400.0],
        '056' => [168.4, 300.0, 400.0],
        '058' => [207.9, 440.0, 560.0],
    ];

    /** На сколько число может отойти от своей строки по высоте. */
    private const CELL_SHIFT = 7.0;

    /** Левый край графы 9 «Стоимость без НДС» в Приложении 01. */
    private const COST_COLUMN = [591.0, 596.5];

    /**
     * Последние шесть чисел графы 9: всего, облагаемые, из них с кодом 102, нулевые, из них
     * в ЕАЭС, освобождённые. Выше них строки самих поставок.
     */
    private const TOTAL_ROWS = 6;

    /** Копейки складываются из разбора текста, float может дать хвост. */
    private const TOLERANCE = 0.05;

    /**
     * Начало причины «бланк тот, а суммы в нём не сходятся». По нему AutoAuditSources понимает,
     * что форма опознана и искать, чей это бланк, не надо.
     */
    public const BROKEN = 'Отчёт по НДС не сходится';

    /** Разобранные отчёты: путь к файлу => разбор или отказ. */
    private array $reports = [];

    public function __construct(private readonly PdfTextLayer $pdf) {}

    /** Забыть разобранное: между прогонами и фирмами память не копится. */
    public function reset(): void
    {
        $this->reports = [];
    }

    /** Продажи без НДС за период отчёта. */
    public function sales(string $path): DocumentValue
    {
        return $this->reports[$path] ??= $this->parse($path);
    }

    private function parse(string $path): DocumentValue
    {
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'pdf') {
            return DocumentValue::wrongDocument('Отчёт по НДС читаем из PDF: приложите отчёт из кабинета налогоплательщика');
        }

        try {
            $pages = $this->pdf->pages($path);
        } catch (RuntimeException $e) {
            return DocumentValue::unreadable($e->getMessage());
        } catch (Throwable $e) {
            return DocumentValue::unreadable('Не удалось прочитать PDF: ' . $e->getMessage());
        }

        if (empty($pages[1])) {
            // Документ может быть и тем, просто прочитать его нечем: это не «не та форма».
            return DocumentValue::scan('В PDF нет текста, это скан или фото');
        }

        $rows = PdfBlank::rows($pages[1]);

        [$period, $periodRow] = PdfBlank::period($rows);

        if (!$period) {
            return DocumentValue::wrongDocument('Это не отчёт по НДС: не нашли строку отчётного периода');
        }

        $cells = $this->cells($pages[1], (float) $periodRow);

        if (array_diff_key(self::CELLS, $cells)) {
            return DocumentValue::wrongDocument('Это не отчёт по НДС: не нашли поля поставок и покупок (050-058)');
        }

        if (!$this->same($cells['054'], $cells['050'] + $cells['051'] + $cells['053'])) {
            return DocumentValue::wrongDocument(sprintf(
                self::BROKEN . ': общая стоимость поставок (054) %s, а сумма полей 050, 051 и 053 %s',
                $this->money($cells['054']),
                $this->money($cells['050'] + $cells['051'] + $cells['053']),
            ));
        }

        if (!$this->same($cells['058'], $cells['055'] + $cells['056'])) {
            return DocumentValue::wrongDocument(sprintf(
                self::BROKEN . ': общая стоимость покупок (058) %s, а сумма полей 055 и 056 %s',
                $this->money($cells['058']),
                $this->money($cells['055'] + $cells['056']),
            ));
        }

        $inn   = PdfBlank::inn($rows);
        $costs = $this->costs(array_slice($pages, 1));
        $trace = ['период' => $period->label(), 'поле 054' => $this->money($cells['054'])];

        // Приложения 01 в файле нет: приложили одну первую страницу или продаж не было. Поле
        // 054 по бланку то же самое число, берём его.
        if (!$costs && (count(array_filter($pages)) === 1 || $this->same($cells['054'], 0.0))) {
            return DocumentValue::found(
                $cells['054'],
                $trace + ['откуда' => 'поле 054 первой страницы, Приложения 01 в файле нет'],
                $period,
                $inn,
            );
        }

        // Страницы есть, а итогов Приложения 01 на своём месте нет. Гадать нельзя, но форма
        // опознана: строку показываем с периодом, пусть посмотрит человек.
        if (count($costs) < self::TOTAL_ROWS) {
            return DocumentValue::uncertain('В отчёте по НДС не нашли итоги Приложения 01', $trace, $period, $inn);
        }

        [$total, $taxable, , $zero, , $exempt] = array_slice($costs, -self::TOTAL_ROWS);

        if (!$this->same($total, $taxable + $zero + $exempt)) {
            return DocumentValue::uncertain(sprintf(
                'Приложение 01 отчёта по НДС прочитано неуверенно: всего %s, а облагаемые, нулевые и освобождённые вместе %s',
                $this->money($total),
                $this->money($taxable + $zero + $exempt),
            ), $trace, $period, $inn);
        }

        if (!$this->same($total, $cells['054'])) {
            return DocumentValue::wrongDocument(sprintf(
                self::BROKEN . ': в Приложении 01 всего по реестру %s, а на первой странице (поле 054) %s',
                $this->money($total),
                $this->money($cells['054']),
            ));
        }

        $sales = array_slice($costs, 0, -self::TOTAL_ROWS);

        return DocumentValue::found($total, $trace + [
            'поле'        => 'Приложение 01, всего по реестру, стоимость без НДС',
            'поставок'    => count($sales),
            // Только для разбора: сходятся ли строки с итогом, когда в отчёте есть авансы.
            'сумма строк' => $this->money(array_sum($sales)),
        ], $period, $inn);
    }

    /**
     * Числа из клеток первой страницы. Клетки, где числа нет, в ответе нет.
     *
     * @param PdfWord[] $words
     * @return array<string, float>
     */
    private function cells(array $words, float $periodRow): array
    {
        $found = [];

        foreach (self::CELLS as $field => [$down, $from, $to]) {
            $best = self::CELL_SHIFT;

            foreach ($words as $word) {
                $shift = abs($word->top - $periodRow - $down);

                if ($word->left < $from || $word->left > $to || $shift > $best) {
                    continue;
                }

                $value = PdfBlank::number($word->text);

                if ($value !== null) {
                    $found[$field] = $value;
                    $best = $shift;
                }
            }
        }

        return $found;
    }

    /**
     * Графа 9 Приложения 01 сверху вниз по всем его страницам.
     *
     * @param array<int, PdfWord[]> $pages страницы после первой
     * @return float[]
     */
    private function costs(array $pages): array
    {
        $costs = [];

        foreach ($pages as $words) {
            usort($words, fn (PdfWord $a, PdfWord $b) => $a->top <=> $b->top);

            foreach ($words as $word) {
                if ($word->left < self::COST_COLUMN[0] || $word->left > self::COST_COLUMN[1]) {
                    continue;
                }

                $value = PdfBlank::number($word->text);

                if ($value !== null) {
                    $costs[] = $value;
                }
            }
        }

        return $costs;
    }

    private function same(float $a, float $b): bool
    {
        return abs($a - $b) <= self::TOLERANCE;
    }

    private function money(float $value): string
    {
        return number_format($value, 2, ',', ' ');
    }
}

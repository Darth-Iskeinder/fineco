<?php

namespace App\Services\AutoAudit;

use App\Models\BuhTaskDocument;
use App\Models\BuhTaskLog;
use App\Models\Client;
use App\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Откуда автоаудит берёт числа: задачи и документы клиента по эталонным БП, чтение файла
 * читалкой со сверкой ИНН, и запись «откуда взято» для страницы.
 *
 * Вынесено из AutoAuditRunner 28.09.2026 без смены поведения, чтобы сбор источников и
 * сверка менялись отдельно. Сверку (пары, филиалы, вердикт) ведёт AutoAuditRunner.
 *
 * Один экземпляр на прогон: разбор файла запоминается, чтобы читать файл один раз на
 * каждое число. reset() в начале прогона. Между прогонами разбор хранит FileReadCache.
 */
class AutoAuditSources
{
    /**
     * Документы, из которых берутся числа. Ключ: сторона сверки.
     *
     * ref:      эталонный номер БП, к задачам которого документ прикладывают;
     * label:    как подписать файл на странице;
     * genitive: «нет …» в причине;
     * probe:    чем проверить, что файл вообще нужная форма. Форму и период читалка
     *           проверяет до того, как искать число, поэтому годится любое поле;
     * has_inn:  есть ли в шапке формы ИНН организации. У ведомости его нет по природе, и без
     *           этого признака требование «сверь ИНН» выключило бы автоаудит целиком. У
     *           реестра ЭСФ тоже нет: там ИНН покупателей, а не самого клиента;
     * name:     как назвать документ, когда в задаче лежит он, а нужен другой;
     * quarterly: бывает ли документ за квартал. Квартальный сверяется с суммой трёх ведомостей.
     */
    public const SIDES = [
        'vat'  => ['ref' => AutoAuditRunner::REF_VAT_REPORT,    'label' => 'Отчёт по НДС', 'genitive' => 'отчёта по НДС',               'probe' => 'sales',  'has_inn' => true,  'name' => 'отчёт по НДС',                 'quarterly' => false],
        'osv'  => ['ref' => AutoAuditRunner::REF_BALANCE_SHEET, 'label' => 'ОСВ',         'genitive' => 'оборотно-сальдовой ведомости', 'probe' => '3210',   'has_inn' => false, 'name' => 'оборотно-сальдовая ведомость', 'quarterly' => false],
        'tax'  => ['ref' => AutoAuditRunner::REF_TAX_REPORT,    'label' => 'Отчёт по ЕН', 'genitive' => 'отчёта по единому налогу',     'probe' => 'base',   'has_inn' => true,  'name' => 'отчёт по единому налогу',      'quarterly' => true],
        'f161' => ['ref' => AutoAuditRunner::REF_FORM_161,      'label' => 'Форма 161',   'genitive' => 'формы 161',                    'probe' => 'income', 'has_inn' => true,  'name' => 'форма 161',                    'quarterly' => false],
        'esf'  => ['ref' => AutoAuditRunner::REF_ESF_REGISTRY,  'label' => 'Реестр ЭСФ',  'genitive' => 'реестра ЭСФ',                  'probe' => 'sales',  'has_inn' => false, 'name' => 'реестр ЭСФ',                   'quarterly' => true],
    ];

    /** Начало причины «документ чужой». Собираем и узнаём её в одном месте, чтобы не разошлись. */
    public const INN_MISMATCH = 'ИНН не совпадает';

    /** Картинки вместо PDF или Excel: скан или фото, без распознавания прочитать нечем. */
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'tif', 'tiff', 'webp', 'heic'];

    /** Задачи, документам которых верим: работа закрыта или сдана на проверку. */
    public const DONE_STATUSES = ['completed', 'review'];

    /** Прочитанное за прогон: один файл разбираем один раз на каждое число. */
    private array $cache = [];

    public function __construct(
        private readonly BalanceSheetReader $balanceSheet,
        private readonly SingleTaxReportReader $taxReport,
        private readonly Form161Reader $form161,
        private readonly EsfRegistryReader $esfRegistry,
        private readonly VatReportReader $vatReport,
        private readonly FileReadCache $fileReads,
    ) {}

    /**
     * Забыть прочитанное: файлы могли поменяться с прошлого прогона. Читалки тоже забывают
     * свои разборы, иначе ночь по всем фирмам копила бы в памяти файлы каждой.
     *
     * @param bool $persist запоминать новые разборы файлов (пробный прогон не запоминает)
     * @param bool $verify  разбирать каждый файл заново и сравнивать с запомненным
     */
    public function reset(bool $persist = true, bool $verify = false): void
    {
        $this->cache = [];
        $this->balanceSheet->reset();
        $this->form161->reset();
        $this->esfRegistry->reset();
        $this->vatReport->reset();
        $this->fileReads->reset($persist, $verify);
    }

    /** Запомненные разборы файлов: итог сверки и чистка старых версий. */
    public function fileReads(): FileReadCache
    {
        return $this->fileReads;
    }

    /**
     * Что прогон узнал о каждом прочитанном файле: сторона и исход чтения. Один файл читается
     * на несколько чисел; берём то чтение, где опознан период, он у всех чисел файла один.
     * Нужно наблюдению (AutoAuditWatch): по периоду видно, какие месяцы задел файл.
     *
     * @return array<int, array{side: string, value: DocumentValue}> id документа => прочитанное
     */
    public function documentReads(): array
    {
        $reads = [];

        foreach ($this->cache as $key => $value) {
            [$side, , $id] = explode(':', $key);
            $id = (int) $id;

            if (!isset($reads[$id]) || ($reads[$id]['value']->period === null && $value->period !== null)) {
                $reads[$id] = ['side' => $side, 'value' => $value];
            }
        }

        return $reads;
    }

    /**
     * Документы закрытых задач клиента по одному БП, последние загруженные первыми.
     *
     * @return Collection<int, array{0: BuhTaskLog, 1: BuhTaskDocument}>
     */
    public function documents(Client $client, Service $service): Collection
    {
        return BuhTaskLog::where('client_id', $client->id)
            ->whereIn('status', self::DONE_STATUSES)
            ->whereHas('estimateItem', fn ($q) => $q->where('service_id', $service->id))
            ->with(['documents', 'employee:id,full_name'])
            ->get()
            ->flatMap(fn (BuhTaskLog $log) => $log->documents->map(fn (BuhTaskDocument $document) => [$log, $document]))
            ->sortByDesc(fn (array $pair) => $pair[1]->id)
            ->values();
    }

    /**
     * Принудительно закрытые без файла задачи, где бухгалтер выбрал «Нулевой» или
     * «Освобождён»: документа нет, потому что по нему ноль. Такую задачу сверка берёт
     * нулём и сравнивает со второй стороной по факту (Искендер, 28.09.2026).
     *
     * «Раз в квартал», «Другое» и старые задачи без выбора сюда не попадают: там ноль не
     * заявлен. Квартал проверит квартальный отчёт, а про «Другое» мы не знаем ничего.
     */
    public function forcedZeros(Client $client, Service $service): Collection
    {
        return BuhTaskLog::where('client_id', $client->id)
            ->whereIn('status', self::DONE_STATUSES)
            ->where('force_closed', true)
            ->whereIn('force_close_reason', [BuhTaskLog::FORCE_ZERO, BuhTaskLog::FORCE_EXEMPT])
            ->whereHas('estimateItem', fn ($q) => $q->where('service_id', $service->id))
            ->whereDoesntHave('documents')
            ->with('employee:id,full_name')
            ->orderBy('year')->orderBy('month')
            ->get();
    }

    /**
     * Период принудительно закрытой задачи: месяц перед месяцем задачи, как у задачи без
     * файла. Файла нет, прочитать период больше неоткуда.
     */
    public static function periodOfTask(BuhTaskLog $log): DocumentPeriod
    {
        // С первого числа, иначе «31 августа минус месяц» перельётся мимо июля.
        $month = CarbonImmutable::create($log->year, $log->month, 1)->subMonth();

        return DocumentPeriod::of($month->year, $month->month);
    }

    /** Источник «закрыта принудительно: нулевой». Число 0, файла нет, видно чья задача. */
    public function forcedSource(string $side, BuhTaskLog $log): array
    {
        return array_merge($this->missingSource($side, $log), [
            'status' => AutoAuditRunner::SOURCE_FORCED_ZERO,
            'value'  => 0.0,
            'reason' => 'закрыта принудительно: «'
                . (BuhTaskLog::FORCE_REASONS[$log->force_close_reason][1] ?? 'Нулевой') . '»',
        ]);
    }

    /** Все задачи клиента по БП в любом статусе: по ним считаем, от скольких филиалов ждать документ. */
    public function taskLogs(Client $client, Service $service): Collection
    {
        return BuhTaskLog::where('client_id', $client->id)
            ->whereHas('estimateItem', fn ($q) => $q->where('service_id', $service->id))
            ->get(['id', 'estimate_item_id', 'year', 'month', 'force_closed', 'force_close_reason']);
    }

    /**
     * Закрытые или сданные на проверку задачи клиента по БП, где нет ни одного файла.
     *
     * Принудительно закрытые не берём: человек записал причину, почему файла не будет.
     */
    public function closedWithoutFiles(Client $client, Service $service): Collection
    {
        return BuhTaskLog::where('client_id', $client->id)
            ->whereIn('status', self::DONE_STATUSES)
            ->where(fn ($q) => $q->where('force_closed', false)->orWhereNull('force_closed'))
            ->whereHas('estimateItem', fn ($q) => $q->where('service_id', $service->id))
            ->whereDoesntHave('documents')
            ->with('employee:id,full_name')
            ->orderBy('year')->orderBy('month')
            ->get();
    }

    /**
     * Источник «задача закрыта без файла». Файла нет, поэтому document_id и name пустые,
     * а status missing. Страница по нему пишет, чья задача, а исполнитель получает вопрос.
     */
    public function missingSource(string $side, BuhTaskLog $log): array
    {
        return [
            'side'        => $side,
            'label'       => self::SIDES[$side]['label'],
            'log_id'      => $log->id,
            'branch_id'   => $log->estimate_item_id,
            'task_month'  => sprintf('%02d.%d', $log->month, $log->year),
            'employee'    => self::shortName($log->employee?->full_name),
            'document_id' => null,
            'name'        => null,
            'status'      => AutoAuditRunner::SOURCE_MISSING,
            'value'       => null,
            'reason'      => 'файл не приложен',
        ];
    }

    /**
     * Одно число из документа клиента.
     *
     * @param string $field для ОСВ номер счёта или BalanceSheetReader::CLOSING_ISSUES, для второго документа его поле
     */
    public function read(Client $client, string $side, string $field, BuhTaskDocument $document): DocumentValue
    {
        return $this->cache["{$side}:{$field}:{$document->id}"] ??= $this->checkInn(
            $client,
            $side,
            $this->withTaskPeriod($this->readFile($side, $field, $document), $document),
        );
    }

    /**
     * Пустой реестр ЭСФ (продаж ноль) прочитан, а дат поставки в нём нет, и месяц из файла не
     * узнать. Берём его по задаче, как у задачи без файла: работу за июль делают в августе.
     * Без периода нулевой реестр не встал бы в пару, и «продаж нет, а в учёте выручка»
     * прошло бы мимо.
     */
    private function withTaskPeriod(DocumentValue $value, BuhTaskDocument $document): DocumentValue
    {
        if (!$value->isFound() || $value->period !== null) {
            return $value;
        }

        $log = $document->documentable;

        if (!$log instanceof BuhTaskLog) {
            return $value;
        }

        return DocumentValue::found(
            (float) $value->value,
            $value->trace + ['период' => 'по месяцу задачи: в реестре нет продаж и дат'],
            self::periodOfTask($log),
            null,
            $value->parts,
        );
    }

    /**
     * Оборот ведомости по счетам проверки. Один счёт читаем как раньше, несколько
     * складываем (DocumentValue::sum): так фирма задаёт свои счета вместо общего.
     *
     * @param string[] $accounts
     */
    public function readAccounts(Client $client, array $accounts, BuhTaskDocument $document): DocumentValue
    {
        if (count($accounts) === 1) {
            return $this->read($client, 'osv', reset($accounts), $document);
        }

        $values = [];

        foreach ($accounts as $account) {
            $values[$account] = $this->read($client, 'osv', $account, $document);
        }

        return DocumentValue::sum($values);
    }

    /**
     * ИНН в шапке документа против ИНН в карточке клиента.
     *
     * Без этой проверки чужая форма дала бы «не совпало» по числам, и расхождение искали бы
     * в учёте, хотя перепутан файл. Так нашлась форма 161 «Нова Трек» у «Нова трек плюс».
     *
     * Кто ошибся, документ или карточка, мы не знаем: у ИНАМ отчёт и форма 161 показывают
     * один и тот же ИНН, а в карточке записан другой. Поэтому причину пишем без обвинения.
     *
     * Раньше сверка молча выключалась в трёх случаях: ИНН не прочитался из документа, в
     * карточке не 14 цифр, в карточке заглушка вроде «00000000000003» (клиентов заводили,
     * пока ИНН не знали). Во всех трёх чужой документ проходил как свой, а строка выглядела
     * проверенной. Теперь это «не удалось проверить»: защиты не было, и делать вид, что она
     * сработала, нельзя. Настоящий ИНН не начинается с пяти нулей: у организации там ноль и
     * дата регистрации, у человека единица или двойка.
     *
     * В ведомости ИНН нет вовсе, а у скана, чужого бланка и битого файла есть свой, более
     * точный исход. И то, и другое проходит мимо сверки нетронутым.
     */
    private function checkInn(Client $client, string $side, DocumentValue $value): DocumentValue
    {
        // Период читалка отдаёт, только когда форма опознана: это и есть признак, что перед
        // нами нужный бланк и разговор про его ИНН вообще имеет смысл.
        if (!self::SIDES[$side]['has_inn'] || $value->period === null) {
            return $value;
        }

        $clientInn = preg_replace('/\D+/', '', (string) $client->inn);
        $cardIsOk  = strlen($clientInn) === 14 && !str_starts_with($clientInn, '00000');

        if ($value->inn !== null && $cardIsOk) {
            return $value->inn === $clientInn ? $value : DocumentValue::wrongDocument(sprintf(
                '%s: в документе %s, в карточке клиента %s. Документ чужой или ошибка в карточке',
                self::INN_MISMATCH,
                $value->inn,
                $clientInn,
            ));
        }

        // Число и так не прочитано: своя причина у строки точнее нашей.
        if ($value->status === DocumentValue::UNCERTAIN) {
            return $value;
        }

        return DocumentValue::uncertain(
            $value->inn === null
                ? 'ИНН в документе не прочитан: проверить, что документ принадлежит этому клиенту, нельзя'
                : "В карточке клиента нет ИНН из 14 цифр (записано «{$client->inn}»): сверить документ с клиентом не с чем",
            $value->trace,
            $value->period,
            $value->inn,
        );
    }

    private function readFile(string $side, string $field, BuhTaskDocument $document): DocumentValue
    {
        $path = Storage::disk('local')->path($document->path);

        if (!is_readable($path)) {
            // Файл, до которого нет прав, снаружи выглядит так же, как удалённый. Но это
            // поломка запуска, а не документа: прогон не от того пользователя честно записал бы
            // всем «Файл не открылся» и стёр настоящие результаты. Так было на бою 23.09.2026.
            if ($this->accessDenied($path)) {
                throw new RuntimeException(
                    "Нет прав на чтение файлов документов (первый: «{$document->name}»). "
                    . 'Запускайте проверку от пользователя веб-сервера (www-data). Прошлые результаты не тронуты',
                );
            }

            return DocumentValue::unreadable('Файла нет на диске');
        }

        // Картинку не открыть ни как таблицу, ни как PDF. Документ на ней может быть и тем,
        // просто прочитать его без распознавания нечем.
        if (in_array(strtolower(pathinfo($document->path, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true)) {
            return DocumentValue::scan('Это картинка, а не PDF или Excel');
        }

        return $this->fileReads->remember($side, $field, $path, "«{$document->name}» #{$document->id}", fn () => $this->parseFile($side, $field, $path));
    }

    /**
     * Разбор файла читалкой. Зависит только от файла, стороны и поля, поэтому его можно
     * запомнить (FileReadCache).
     *
     * @return array{0: DocumentValue, 1: bool} разбор и можно ли его запомнить
     */
    private function parseFile(string $side, string $field, string $path): array
    {
        try {
            $value = match ($side) {
                'osv'  => $field === BalanceSheetReader::CLOSING_ISSUES
                    ? $this->balanceSheet->closingIssues($path)
                    : $this->balanceSheet->turnover($path, $field, 'credit'),
                'tax'  => $field === 'tax' ? $this->taxReport->totalTax($path) : $this->taxReport->taxableBase($path),
                'f161' => $this->form161->read($path, $field),
                'esf'  => $field === 'sales_advances'
                    ? $this->esfRegistry->salesWithAdvances($path)
                    : $this->esfRegistry->sales($path),
                'vat'  => $this->vatReport->sales($path),
            };
        } catch (Throwable $e) {
            // Один кривой файл не должен ронять проверку всей фирмы.
            return [DocumentValue::unreadable(class_basename($e) . ': ' . $e->getMessage()), false];
        }

        if ($value->status !== DocumentValue::WRONG_DOC) {
            return [$value, true];
        }

        // Отчёт по НДС опознан, но не сходится сам с собой. Чужой его не назовём: читалка ЕН
        // узнаёт бланк НДС как свой, и точная причина сменилась бы на ложную.
        if ($side === 'vat' && str_starts_with((string) $value->reason, VatReportReader::BROKEN)) {
            return [$value, true];
        }

        [$other, $certain] = $this->otherForm($side, $path);

        return [$other ?? $value, $certain];
    }

    /**
     * Не та форма, но какая именно: отчёт по ЕН и форму 161 путают местами.
     *
     * КЛВ, 13.10.2026: нулевая форма 161 лежала в задаче по ЕН у Гринстона и Мейды, отчёт по
     * ЕН в задаче на 161 у Сахно. Читалка своей формы писала «не нашли итоговую строку», и
     * бухгалтер искал беду в отчёте, а не в том, куда его положил. Так же реестр ЭСФ и ОСВ:
     * обе выгрузки в Excel, их легко приложить не к той задаче.
     *
     * Период чужой формы наружу не отдаём: форма 161 за сентябрь в задаче по ЕН за сентябрь
     * иначе сошла бы за отчёт нужного периода. Только называем её в причине.
     */
    /**
     * @return array{0: ?DocumentValue, 1: bool} чужая форма и уверены ли мы в ответе: если
     *     какая-то читалка упала или файл ей не открылся, это мог быть и случайный сбой
     */
    private function otherForm(string $side, string $path): array
    {
        $candidates = match ($side) {
            'tax'   => ['f161' => fn () => $this->form161->income($path)],
            'f161'  => ['tax' => fn () => $this->taxReport->taxableBase($path)],
            'osv'   => ['esf' => fn () => $this->esfRegistry->sales($path)],
            // Каждой читалке только её форматы. Отчёт по ЕН и форма 161 бывают только в PDF,
            // ведомость в Excel или PDF. Иначе разбор зря тратит время: XML-выгрузку ЭСФ
            // (Тайтакеев, 21.12.2026) читалка таблиц открывала как HTML и сыпала предупреждениями.
            // Отчёт по НДС первым: читалка ЕН находит в нём период и приняла бы за свой.
            'esf'   => array_intersect_key([
                'vat'  => fn () => $this->vatReport->sales($path),
                'osv'  => fn () => $this->balanceSheet->turnover($path, '6110'),
                'tax'  => fn () => $this->taxReport->taxableBase($path),
                'f161' => fn () => $this->form161->income($path),
            ], match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
                'pdf'         => ['osv' => true, 'tax' => true, 'f161' => true, 'vat' => true],
                'xls', 'xlsx' => ['osv' => true],
                default       => [],
            }),
            'vat'   => array_intersect_key([
                'esf'  => fn () => $this->esfRegistry->sales($path),
                'tax'  => fn () => $this->taxReport->taxableBase($path),
                'f161' => fn () => $this->form161->income($path),
                'osv'  => fn () => $this->balanceSheet->turnover($path, '6110'),
            ], match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
                'pdf'         => ['tax' => true, 'f161' => true, 'osv' => true],
                'xls', 'xlsx' => ['esf' => true, 'osv' => true],
                default       => [],
            }),
            default => [],
        };

        $certain = true;

        foreach ($candidates as $other => $read) {
            try {
                $value = $read();
            } catch (Throwable) {
                $certain = false;

                continue;
            }

            if ($value->period !== null) {
                return [DocumentValue::wrongDocument(sprintf(
                    'Это %s за %s, а не %s',
                    self::SIDES[$other]['name'],
                    $value->period->title(),
                    self::SIDES[$side]['name'],
                )), true];
            }

            $certain = $certain && $value->status !== DocumentValue::UNREADABLE;
        }

        return [null, $certain];
    }

    /**
     * Файл не читается из-за прав, а не потому, что его нет.
     *
     * Сам файл в закрытой папке не виден вовсе, поэтому идём вверх до первой папки, которая
     * существует. Войти в неё нельзя, значит, дело в правах. Можно, значит, файла и правда нет.
     */
    private function accessDenied(string $path): bool
    {
        if (file_exists($path)) {
            return true;
        }

        $dir = dirname($path);

        while (!file_exists($dir) && dirname($dir) !== $dir) {
            $dir = dirname($dir);
        }

        return !is_executable($dir);
    }

    /** Откуда взято число: по этому человек откроет файл и проверит вывод сам. */
    public function source(string $side, BuhTaskLog $log, BuhTaskDocument $document, DocumentValue $value): array
    {
        $source = [
            'side'        => $side,
            'label'       => self::SIDES[$side]['label'],
            'log_id'      => $log->id,
            // Филиал: у филиального БП своя строка сметы на каждый налоговый орган. По ней
            // сверка понимает, кто из филиалов сдал, а кто нет.
            'branch_id'   => $log->estimate_item_id,
            'task_month'  => sprintf('%02d.%d', $log->month, $log->year),
            'employee'    => self::shortName($log->employee?->full_name),
            'document_id' => $document->id,
            'name'        => $document->name,
            'status'      => $value->status,
            'value'       => $value->value,
            'reason'      => $value->reason,
        ];

        // Раскладку пишем только там, где счетов несколько: у остальных источник остаётся
        // ровно прежним, и прогон не примет его за изменившийся итог.
        if ($value->parts) {
            $source['parts'] = $value->parts;
        }

        // ОСВ без последних дней месяца засчитана месячной: сверка пишет, по какое число она.
        // Тоже только там, где это есть, по той же причине.
        if ($value->period?->printedTo) {
            $source['printed_to'] = $value->period->printedTo->toDateString();
        }

        return $source;
    }

    /**
     * Исполнитель задачи коротко: «Обозова Айзада Алмасбековна» становится «Обозова А. А.».
     * Полные ФИО раздувают колонку с документами.
     */
    public static function shortName(?string $fullName): ?string
    {
        $parts = preg_split('/\s+/u', trim((string) $fullName), -1, PREG_SPLIT_NO_EMPTY);

        if (!$parts) {
            return null;
        }

        $initials = array_map(fn (string $part) => mb_strtoupper(mb_substr($part, 0, 1)) . '.', array_slice($parts, 1));

        return trim($parts[0] . ' ' . implode(' ', $initials));
    }
}

<?php

namespace App\Services\AutoAudit;

use App\Models\AutoAuditResult;
use App\Models\AutoAuditWatchRun;
use App\Models\BuhTaskDocument;
use App\Models\BuhTaskLog;
use App\Models\Client;
use App\Models\Service;
use App\Models\Tenant;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Автоаудит: ОСВ против отчёта по единому налогу, формы 161 и реестра ЭСФ.
 *
 * Правила зашиты здесь же, списком. Это сознательно топорно: цель увидеть на боевых
 * документах, совпадают числа или нет. Каталог правил, допуски и переключатели появятся
 * потом, когда станет понятно, как выглядит настоящее расхождение.
 *
 * Как идёт сверка у одного клиента:
 *   1. берём документы закрытых задач эталонных БП: ведомость и второй документ проверки;
 *   2. читаем каждый и узнаём период из самого документа, а не из месяца задачи;
 *   3. ИНН в шапке документа сверяем с карточкой клиента: чужая организация, чужой файл;
 *   4. ставим в пару ведомость и документы за один и тот же период. Ведомость всегда
 *      помесячная, а отчёт бывает квартальным: тогда складываем ведомости трёх месяцев;
 *   5. документы филиалов за период складываем и сравниваем с ведомостью до копейки.
 *
 * Какие строки пишем:
 *   - совпало или не совпало, когда пару удалось сравнить. Пары нет вовсе или документа
 *     одного из филиалов не хватает: такую строку не пишем, чтобы не засорять страницу;
 *   - нет документа: задача закрыта без файла, или у квартального отчёта нет ведомости за
 *     какой-то месяц. Одна строка на клиента и период, в ней проверки, которые это ломает;
 *   - беда с документом: не тот документ, скан или файл не открылся. Стоит под каждой
 *     проверкой клиента, которая берёт числа из этого документа.
 *
 * Принудительно закрытые задачи «нет документа» не дают: человек записал причину. Если он
 * выбрал «Нулевой» (или «Освобождён» для налога), задача встаёт в пару нулём и сверяется со
 * второй стороной по факту: там цифры, значит «Не совпало»; там тоже ноль, значит «Совпало».
 * «Раз в квартал», «Другое» и старые задачи без выбора в сверку не идут, как раньше.
 *
 * Работа поделена на три класса (с 28.09.2026): AutoAuditSources находит задачи и документы
 * и читает числа, здесь пары и вердикт, AutoAuditStore записывает итог и вопросы.
 *
 * Прогон проверяет всех клиентов, но прошлое не стирает, а сравнивает с ним (AutoAuditStore).
 * Новая строка появляется, только когда итог стал другим, прежняя остаётся историей.
 *
 * Проверять только изменившихся клиентов долго не решались. Итог зависит от многого:
 * задачи, файлы, ИНН, метод учёта, смета, тип обслуживания. Забыть что-то одно значило бы
 * молча оставить на странице устаревший вердикт. С 08.10.2026 после прогона AutoAuditWatch
 * записывал, кого можно было бы пропустить и не ошибся бы снимок: 74 ночи без тревог.
 *
 * С 22.12.2026 (шаг 2) у фирмы с флагом autoaudit:access --skip-on прогон проверяет только
 * тех, у кого снимок поменялся (AutoAuditWatch::plan), строки остальных не трогает. Ночь на
 * воскресенье и --full проверяют всех: так тревога «снимок прежний, итог другой» видна не
 * реже раза в неделю.
 */
class AutoAuditRunner
{
    public const REF_VAT_REPORT    = 1;
    public const REF_TAX_REPORT    = 3;
    public const REF_FORM_161      = 7;
    public const REF_BALANCE_SHEET = 11;
    public const REF_ESF_REGISTRY  = 13;

    /** Статус источника «задача закрыта без файла», см. AutoAuditSources::missingSource. */
    public const SOURCE_MISSING = 'missing';

    /** Статус источника «задача закрыта принудительно как нулевая»: файла нет, число 0. */
    public const SOURCE_FORCED_ZERO = 'forced_zero';

    /**
     * Проверки.
     *
     * Ключ: номер проверки, он же номер строки в таблице правил (колонка A). Номер не
     * меняем и не переиспользуем: по нему связаны результаты и фильтр на странице.
     *
     * name:      название для людей: страница, фильтр, вопрос бухгалтеру, справка. Взято
     *            из таблицы правил Искендера (колонка «Название») 29.09.2026;
     * hint:      подсказка при наведении на название (колонка «Подсказка при наведении»),
     *            со счётом: бухгалтер ищет строку в ведомости по номеру;
     * account:   счёт в ОСВ по умолчанию, берём оборот за период по кредиту. Фирма может
 *            задать вместо него свои счета, их обороты складываются (accountsFor);
     * document:  сторона второго документа, см. AutoAuditSources::SIDES;
     * field:     число из него: 'base' и 'tax' у отчёта по налогу; 'income', 'income_tax',
     *            'contributions' и 'pension' у формы 161;
     * method:    метод учёта клиента из карточки, null = любой. Клиент с незаполненным
     *            методом проверки с методом не проходит. Полное обслуживание нужно всем.
     * from:      первый отчётный период ('2026-09'), который проверка смотрит; null = все.
     *            Новая проверка не лезет в прошлое: иначе в день выкатки бухгалтеры получают
     *            вопросы про давно сданные месяцы. Так было с №2 29.09.2026: два вопроса из
     *            трёх пришли про июнь. Периоды берём из документа, квартал по первому месяцу.
     *            У №13, №14 и №16 ноябрь 2026 у всех фирм: так решил Искендер 30.12.2026.
     *            Старт фирмы (Tenant::autoAuditFrom) сдвигает его ещё позже, но не раньше.
     * tax_systems: коды режимов налогообложения из карточки клиента, при которых проверка
     *            идёт; нет ключа = любой режим. Клиент без режима такую проверку не проходит.
     *
     * Проверки с парой документов берут обороты, поэтому ведомости за квартал складываются.
     * У проверок по сальдо так нельзя.
     *
     * Проверка внутри одной ведомости (№14): document = 'osv', account = null. Второго
     * документа и своих счетов у неё нет, см. sheetOnly и checkSheet.
     *
     * left:      левая сторона сверки, нет ключа = ведомость. У №16 это отчёт по НДС: он
     *            помесячный, как ведомость, и для квартала так же складывается по месяцам;
     * left_field: число из неё, если это не ведомость (у ведомости число задают счета);
     * serves:    тип обслуживания, которого достаточно. Нет ключа = нужно полное. 'tax':
     *            проверка идёт и у клиента, где ведём налоговый учёт без остального;
     * advice:    что проверить при расхождении, для вопроса бухгалтеру.
     *
     * У №4 в таблице правил стоит счёт 3510, но в ведомостях фирм его нет вовсе: зарплата
     * на 3520 «Начисленная заработная плата». На боевых парах за июль 2026 оборот 3520
     * сошёлся с доходом формы 161 у всех, у кого форма своя.
     */
    public const RULES = [
        1 => [
            'name'      => 'Доход в отчёте по ЕН = полученные деньги',
            'hint'      => 'ОСВ: 3210 полученные деньги, оборот по кредиту ↔ Отчёт по ЕН: налогооблагаемая база (кассовый метод)',
            'account'   => '3210',
            'document'  => 'tax',
            'field'     => 'base',
            'method'    => Client::ACCOUNTING_CASH,
            'from'      => null,
        ],
        2 => [
            'name'      => 'Доход в отчёте по ЕН = выручка в учёте',
            'hint'      => 'ОСВ: 6110 выручка, оборот по кредиту ↔ Отчёт по ЕН: налогооблагаемая база (метод начисления)',
            'account'   => '6110',
            'document'  => 'tax',
            'field'     => 'base',
            'method'    => Client::ACCOUNTING_ACCRUAL,
            'from'      => '2026-09',
        ],
        3 => [
            'name'      => 'Единый налог в отчёте = начислен в учёте',
            'hint'      => 'ОСВ: 3410 единый налог, оборот по кредиту ↔ Отчёт по ЕН: сумма налога',
            'account'   => '3410',
            'document'  => 'tax',
            'field'     => 'tax',
            'method'    => null,
            'from'      => null,
        ],
        4 => [
            'name'      => 'Зарплата в Форме 161 = начислена в учёте',
            'hint'      => 'ОСВ: 3520 начисленная зарплата, оборот по кредиту ↔ Форма 161: начисленный доход',
            'account'   => '3520',
            'document'  => 'f161',
            'field'     => 'income',
            'method'    => null,
            'from'      => null,
        ],
        5 => [
            'name'      => 'Подоходный налог в Форме 161 = в учёте',
            'hint'      => 'ОСВ: 3420 подоходный налог, оборот по кредиту ↔ Форма 161: ПН к уплате',
            'account'   => '3420',
            'document'  => 'f161',
            'field'     => 'income_tax',
            'method'    => null,
            'from'      => null,
        ],
        6 => [
            'name'      => 'Соцвзносы в Форме 161 = в учёте',
            'hint'      => 'ОСВ: 3531 страховые взносы, оборот по кредиту ↔ Форма 161: начисленные взносы',
            'account'   => '3531',
            'document'  => 'f161',
            'field'     => 'contributions',
            'method'    => null,
            'from'      => null,
        ],
        7 => [
            'name'      => 'Взносы ГНПФ в Форме 161 = в учёте',
            'hint'      => 'ОСВ: 3534 ГНПФ, оборот по кредиту ↔ Форма 161: взносы ГНПФ',
            'account'   => '3534',
            'document'  => 'f161',
            'field'     => 'pension',
            'method'    => null,
            'from'      => null,
        ],
        // Строка 13 таблицы правил, 21.12.2026. Только кредит 6110, как в формуле таблицы:
        // возвраты через дебет 6110 не вычитаем. Фирма может задать свои счета, например
        // 6110 и 6111. Режимы УСН и ОСН (решил Искендер): реестр ЭСФ сверяют у них.
        13 => [
            'name'        => 'Продажи в реестре ЭСФ совпадают с выручкой в учёте',
            'hint'        => 'ОСВ: 6110 выручка, оборот по кредиту ↔ Реестр ЭСФ (приложение 01): стоимость поставок без НДС, первые строки по «Количеству операций», авансы ДП не считаются',
            'account'     => '6110',
            'document'    => 'esf',
            'field'       => 'sales',
            'method'      => null,
            'from'        => '2026-11',
            'tax_systems' => self::TAX_SYSTEMS_USN_OSN,
        ],
        // Строка 14 таблицы правил, 24.12.2026. Только сальдо на конец периода (решил
        // Искендер), на начало не смотрим. Режим любой: ведомость есть, значит учёт ведут.
        14 => [
            'name'      => 'В учёте нет необъяснённых остатков и отрицательных денег',
            'hint'      => 'ОСВ, сальдо на конец периода: на 0000 нет остатка ни по дебету, ни по кредиту; касса 1110, 1120 и банк 1210, 1220 не в минусе; счета доходов и расходов 6000-9999 закрыты в ноль',
            'account'   => null,
            'document'  => 'osv',
            'field'     => BalanceSheetReader::CLOSING_ISSUES,
            'method'    => null,
            'from'      => '2026-11',
        ],
        // Строка 16 таблицы правил, 29.12.2026. Ведомость не участвует: отчёт по НДС против
        // реестра ЭСФ. Покупки (приложение 02) и сам НДС не сверяем. Авансы считаем, в отличие
        // от №13: в отчёт по НДС они входят, а выручкой в учёте ещё не стали.
        16 => [
            'name'        => 'Продажи без НДС в отчёте по НДС совпадают с реестром ЭСФ',
            'hint'        => 'Отчёт по НДС, приложение 01: всего по реестру, стоимость без НДС ↔ Реестр ЭСФ (приложение 01): стоимость поставок без НДС вместе с авансами',
            'account'     => null,
            'left'        => 'vat',
            'left_field'  => 'sales',
            'document'    => 'esf',
            'field'       => 'sales_advances',
            'method'      => null,
            'from'        => '2026-11',
            'tax_systems' => self::TAX_SYSTEMS_OSN,
            'serves'      => 'tax',
            'advice'      => 'Проверьте корректировки, отмены, авансы и даты поставки',
        ],
    ];

    /** Левая сторона сверки: ведомость, у №16 отчёт по НДС. */
    public static function leftSide(int $rule): string
    {
        return self::RULES[$rule]['left'] ?? 'osv';
    }

    /**
     * Стороны, без которых проверка не идёт: одна у проверки внутри ведомости, иначе две.
     *
     * @return string[]
     */
    public static function sidesOf(int $rule): array
    {
        return array_values(array_unique([self::leftSide($rule), self::RULES[$rule]['document']]));
    }

    /** Берёт ли проверка числа со счетов ведомости: только таким фирма может задать свои счета. */
    public static function hasAccounts(int $rule): bool
    {
        return self::RULES[$rule]['account'] !== null;
    }

    /**
     * Подходит ли проверка клиенту по типу обслуживания и режиму налогообложения. Метод
     * учёта здесь не смотрим, он нужен только самой сверке.
     */
    private static function suits(array $rule, Client $client): bool
    {
        $serves = $client->servesEverything()
            || (isset($rule['serves']) && in_array($rule['serves'], $client->serviceTypeKeys(), true));

        return $serves
            && (!isset($rule['tax_systems']) || in_array($client->taxSystem?->code, $rule['tax_systems'], true));
    }

    /**
     * Документы, которые автоаудит смотрит у клиента. На полном обслуживании все, как было
     * всегда. У остальных только те, что нужны их проверкам (№16 при налоговом учёте).
     *
     * @return string[]
     */
    public static function sidesFor(Client $client): array
    {
        if ($client->servesEverything()) {
            return array_keys(AutoAuditSources::SIDES);
        }

        $sides = [];

        foreach (self::RULES as $number => $rule) {
            if (self::suits($rule, $client)) {
                array_push($sides, ...self::sidesOf($number));
            }
        }

        return array_values(array_unique($sides));
    }

    /** Проверка внутри одной ведомости: второго документа нет, сравнивать не с чем. */
    public static function sheetOnly(int $rule): bool
    {
        return (self::RULES[$rule]['document'] ?? null) === 'osv';
    }

    /**
     * Коды режимов УСН и ОСН в справочнике режимов (tax_systems.code). Справочник общий для
     * всех фирм. Коды сверены с боем 21.12.2026: «УСН ЕН» usn_en, «ОСН» osno. ПКИ, ПВТ,
     * Патент и СЭЗ сюда не входят.
     */
    public const TAX_SYSTEMS_USN_OSN = ['usn_en', 'osno'];

    /** Отчёт по НДС сдают плательщики НДС: только ОСН. */
    public const TAX_SYSTEMS_OSN = ['osno'];

    /**
     * Допуск на округление, в сомах. Разница до него включительно считается совпадением.
     *
     * До 24.09.2026 сравнивали до копейки, и на бою две строки стали красными из-за 0,01 и
     * 0,02: 1С и налоговая форма округляют по-разному. Руководитель, увидев красное из-за
     * копеек, перестал бы верить странице. Сом выбрал Искендер.
     */
    private const TOLERANCE = 1.00;

    /**
     * С какого отчётного месяца ловим документ не за тот период. Новая проверка не лезет в
     * прошлое: начали с августа 2026 (задачи сентября), так решил Искендер 09.10.2026.
     */
    private const WRONG_PERIOD_FROM = '2026-08';

    /**
     * Счета ОСВ, которые проверка берёт в этой фирме: свои, если фирме их задали, иначе
     * общий счёт правила.
     *
     * У проверки внутри одной ведомости набор счетов зашит в читалке, а №16 ведомость не
     * берёт вовсе: пустой список.
     *
     * @return string[]
     */
    public static function accountsFor(int $rule, ?Tenant $tenant): array
    {
        if (!self::hasAccounts($rule)) {
            return [];
        }

        return $tenant?->autoAuditAccounts()[$rule]['accounts'] ?? [self::RULES[$rule]['account']];
    }

    /**
     * Подсказка проверки со счетами этой фирмы. Бухгалтер ищет строку в ведомости по
     * номеру, и подсказка с общим счётом отправила бы его не туда.
     */
    public static function hintFor(int $rule, ?Tenant $tenant): string
    {
        $default = self::RULES[$rule]['account'];

        if ($default === null) {
            return self::RULES[$rule]['hint'];
        }

        return str_replace(
            'ОСВ: ' . $default,
            'ОСВ: ' . implode(' + ', self::accountsFor($rule, $tenant)),
            self::RULES[$rule]['hint'],
        );
    }

    /** Что изменил последний прогон, см. AutoAuditStore::store. */
    private array $changes = [];

    /** Что прогон сделал с находками, см. AutoAuditStore::syncFindings. */
    private array $findingChanges = [];

    /** Итог еженедельной сверки запомненных разборов, см. run(). */
    private ?array $fileReadsVerified = null;

    /** Сколько клиентов проверил прогон с пропуском, см. skipped(). */
    private ?array $skipped = null;

    public function __construct(
        private readonly AutoAuditSources $sources,
        private readonly AutoAuditStore $store,
        private readonly AutoAuditWatch $watch,
    ) {}

    /**
     * Прогнать проверку по текущей фирме и записать результат.
     *
     * @param string $trigger         кто запустил, для журнала наблюдения: ночь или команда
     * @param bool   $verifyFileReads разобрать все файлы заново, без запомненного, и сверить
     *                                с ним (раз в неделю). Строки считаются по свежему разбору
     * @param bool   $full            проверить всех, даже если фирма пропускает клиентов без
     *                                изменений. Сверка разборов тоже проверяет всех
     * @return array<string, int> сколько действующих строк с каким исходом
     */
    public function run(string $trigger = AutoAuditWatchRun::COMMAND, bool $verifyFileReads = false, bool $full = false): array
    {
        $this->requireTenant();

        $started = microtime(true);
        $this->fileReadsVerified = null;
        $plan    = $this->plan();
        $only    = $plan && !$full && !$verifyFileReads && Tenant::find(TenantContext::id())?->autoAuditSkip() ? $plan['check'] : null;
        $this->skipped = $only === null ? null : ['checked' => count($only), 'clients' => $plan['clients']];
        $rows    = $this->collect(verify: $verifyFileReads, only: $only);
        $before  = AutoAuditResult::current()->get();

        // Одна транзакция на весь прогон: либо записалось всё, либо ничего, и половинчатой
        // страницы не бывает. Находки в той же: без неё строка и её находка могли бы разойтись.
        $this->changes = DB::transaction(function () use ($rows, $only) {
            $changes = $this->store->store($rows, $only);
            $this->findingChanges = $this->store->syncFindings();

            return $changes;
        });

        $this->watch($rows, $before, $trigger, $started, $plan, $only);

        try {
            $this->sources->fileReads()->prune();

            if ($verifyFileReads) {
                $this->reportFileReadDifferences();
            }
        } catch (Throwable $e) {
            report($e);
        }

        // По всем действующим строкам, а не по строкам прогона: при пропуске прогон считал
        // не всех. При полном прогоне это одно и то же.
        return AutoAuditResult::current()
            ->selectRaw('outcome, count(*) as total')
            ->groupBy('outcome')
            ->pluck('total', 'outcome')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /**
     * Кого проверять, до прогона. Не посчиталось: проверяем всех, а сбой в журнал сбоев.
     * Ошибка здесь стоит только скорости, а не строк.
     */
    private function plan(): ?array
    {
        try {
            return $this->watch->plan();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Сколько клиентов проверил последний прогон, если он пропускал клиентов без изменений.
     * null: проверял всех.
     *
     * @return array{checked: int, clients: int}|null
     */
    public function skipped(): ?array
    {
        return $this->skipped;
    }

    /**
     * Сколько клиентов проверил бы прогон с пропуском, ничего не записывая.
     *
     * @return array{checked: int, clients: int}
     */
    public function skipPreview(): array
    {
        $this->requireTenant();
        $plan = $this->watch->plan();

        return ['checked' => count($plan['check']), 'clients' => $plan['clients']];
    }

    /** Без фирмы в контексте запись после сбора снесла бы результаты всех фирм разом. */
    private function requireTenant(): void
    {
        if (!TenantContext::has()) {
            throw new RuntimeException('Автоаудит запускается только внутри фирмы');
        }
    }

    /**
     * Наблюдение пишем после сверок и отдельно от них. Упало: сбой в журнал сбоев, а
     * сверки уже записаны. Наблюдение не должно стоить прогону ни одной строки.
     */
    private function watch(array $rows, $before, string $trigger, float $started, ?array $plan, ?array $only): void
    {
        try {
            $this->watch->record($rows, $before, $this->sources->documentReads(), $trigger, microtime(true) - $started, $plan, $only);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Итог еженедельной сверки запомненных разборов, или null, если сверки в прогоне не было.
     *
     * @return array{same: int, absent: int, differ: array}|null
     */
    public function fileReadsVerified(): ?array
    {
        return $this->fileReadsVerified;
    }

    /**
     * Запомненный разбор разошёлся с разбором заново: так быть не должно. Сообщаем в журнал
     * сбоев и удаляем неверные записи, чтобы ночи не брали их дальше. Строки этого прогона
     * посчитаны по свежему разбору и верны.
     */
    private function reportFileReadDifferences(): void
    {
        $fileReads = $this->sources->fileReads();
        $this->fileReadsVerified = $fileReads->verified();
        $differ    = $this->fileReadsVerified['differ'];

        if (!$differ) {
            return;
        }

        $fileReads->forgetDiffering();

        report(new RuntimeException(sprintf(
            'Автоаудит, фирма %d: запомненный разбор разошёлся с разбором заново у %d файлов. Первый: %s, в таблице «%s», заново «%s». Записи удалены. Если повторится, выключить AUTO_AUDIT_FILE_CACHE',
            TenantContext::id(),
            count($differ),
            $differ[0]['label'],
            $differ[0]['cached'],
            $differ[0]['fresh'],
        )));
    }

    /**
     * Пробный прогон: посчитать всё как обычно и ничего не записать.
     *
     * Сверяет строки прогона с действующими по тем же ключу и вердикту, что store, и
     * отдаёт только разницу. Нужен, чтобы увидеть на боевых данных, что поменяет правка
     * правил, до того как строки и вопросы увидят люди.
     *
     * @return array{
     *     added: array<int, array>,
     *     changed: array<int, array{0: AutoAuditResult, 1: array}>,
     *     gone: array<int, AutoAuditResult>,
     *     kept: int
     * }
     */
    public function preview(): array
    {
        return $this->store->preview($this->collect(persist: false));
    }

    /**
     * Сверка запомненных разборов: каждый файл разбирается заново и сравнивается с тем, что
     * лежит в таблице. Ничего не пишет. Расхождений должно быть 0, иначе запоминание
     * выключить (config app.auto_audit_file_cache) и разбираться.
     *
     * @return array{same: int, absent: int, differ: array<int, array{label: string, cached: string, fresh: string}>}
     */
    public function verifyFileReads(): array
    {
        $this->collect(persist: false, verify: true);

        return $this->sources->fileReads()->verified();
    }

    /**
     * Строки прогона по текущей фирме, без записи.
     *
     * @param int[]|null $only только эти клиенты; null: все
     * @return array<int, array>
     */
    private function collect(bool $persist = true, bool $verify = false, ?array $only = null): array
    {
        $this->requireTenant();

        $this->sources->reset($persist, $verify);

        $byRef    = Service::whereIn('reference_id', array_column(AutoAuditSources::SIDES, 'ref'))->get()->keyBy('reference_id');
        $services = [];   // сторона => БП этой фирмы

        foreach (AutoAuditSources::SIDES as $side => $definition) {
            if ($byRef->has($definition['ref'])) {
                $services[$side] = $byRef[$definition['ref']];
            }
        }

        // Проверка работает, только если в фирме размечены оба её БП.
        $rules = array_filter(
            self::RULES,
            fn (int $number) => !array_diff(self::sidesOf($number), array_keys($services)),
            ARRAY_FILTER_USE_KEY,
        );

        // Ни одна проверка не работает: в фирме не размечены эталонные БП. Это ошибка
        // разметки, а не пустой результат, и останавливаемся мы до записи. Раньше прогон
        // шёл дальше, стирал все прошлые строки фирмы и записывал ноль, а страница после
        // этого писала «Проверки ещё не было»: потерю было не отличить от чистой фирмы.
        if (!$rules) {
            throw new RuntimeException(
                'В фирме не размечены эталонные БП, проверять нечего. Результаты прошлого прогона не тронуты',
            );
        }

        $tenant = Tenant::find(TenantContext::id());

        // Выключенную в фирме проверку не считаем вовсе. Её прежние строки уходят в историю,
        // вопросы закрываются (store, syncFindings), а из общих строк «4,5,6,7» уходит её номер.
        $rules = array_diff_key($rules, $tenant?->autoAuditOff() ?? []);

        // Страница не даёт выключить последнюю проверку, но всё могло совпасть с неразмеченными
        // БП. Пустой прогон стёр бы строки фирмы, поэтому останавливаемся до записи.
        if (!$rules) {
            throw new RuntimeException(
                'В фирме выключены все проверки, которые могут идти. Результаты прошлого прогона не тронуты',
            );
        }

        // У фирмы свой старт: проверка смотрит с того месяца, что позже, её или фирмы.
        // Строки 'ГГГГ-ММ' сравниваются как числа.
        $start = $tenant?->autoAuditFrom();

        if ($start) {
            $rules = array_map(fn (array $rule) => array_merge($rule, ['from' => max($rule['from'] ?? '', $start)]), $rules);
        }

        foreach (array_keys($rules) as $number) {
            $rules[$number]['accounts'] = self::accountsFor($number, $tenant);
        }

        $rows = [];

        $clients = Client::with('taxSystem:id,code')->orderBy('name');

        // whereIn по списку id упёрся бы в предел параметров на большой фирме: фильтруем в PHP.
        $only = $only === null ? null : array_flip($only);

        foreach ($clients->get() as $client) {
            if ($only !== null && !isset($only[$client->id])) {
                continue;
            }

            array_push($rows, ...$this->checkClient($client, $services, $rules));
        }

        return $rows;
    }

    /**
     * Что изменил последний прогон: сколько строк осталось как было, сколько сменилось
     * новым итогом, сколько появилось впервые и сколько ушло.
     *
     * @return array{kept: int, changed: int, added: int, gone: int}
     */
    public function changes(): array
    {
        return $this->changes;
    }

    /**
     * Что последний прогон сделал с находками: сколько открыл, сколько закрыл и сколько
     * открытых осталось всего.
     *
     * @return array{opened: int, closed: int, open: int}
     */
    public function findingChanges(): array
    {
        return $this->findingChanges;
    }

    /**
     * @param array<string, Service> $services сторона => БП
     * @param array<int, array>      $rules    проверки, для которых в фирме есть оба БП
     */
    private function checkClient(Client $client, array $services, array $rules): array
    {
        // Ведём не всё: ведомость или отчёт может делать кто-то другой, сверка ни о чём.
        // Остаются только проверки, которым хватает того, что ведём (serves).
        $rules = array_filter(
            $rules,
            fn (array $rule) => ($rule['method'] === null || $client->accounting_method === $rule['method'])
                && self::suits($rule, $client),
        );

        // Ни одна проверка клиенту не подходит: читать его документы незачем.
        if (!$rules) {
            return [];
        }

        // Читаем только документы, которые нужны проверкам этого клиента, ведомость первой.
        $documents = [];

        foreach (array_keys($this->numbersBySide($rules)) as $side) {
            $documents[$side] = $this->sources->documents($client, $services[$side]);
        }

        // Принудительно закрытые как нулевые: документа нет, число 0, см. forcedZeros.
        $forced = [];

        foreach (array_keys($documents) as $side) {
            $forced[$side] = $this->sources->forcedZeros($client, $services[$side]);
        }

        $rows = $this->missingDocuments($client, $services, $documents, $rules, $forced);

        // Проверяем по отдельности: ключи у обоих одни (osv, tax), и слияние их затёрло бы.
        $isEmpty = fn (Collection $found) => $found->isEmpty();

        if (collect($documents)->every($isEmpty) && collect($forced)->every($isEmpty)) {
            return $this->withoutEarlyPeriods($rows, $rules);
        }

        // Беда с документом ломает каждую проверку, которая берёт из него число. Строка одна,
        // в ней номера этих проверок, как у «нет документа». Раньше строка повторялась под
        // каждой проверкой, и одна неверная форма 161 на бою давала шесть красных строк.
        // Второй стороны может не быть вовсе: беда от этого не пропадает.
        $bySide = $this->numbersBySide($rules);

        foreach ($documents as $side => $found) {
            $numbers = $bySide[$side];

            foreach ($this->documentProblems($client, $side, $found) as $row) {
                $rows[] = array_merge($row, ['rule' => implode(',', $numbers)]);
            }

            // Файл не за тот период в пары не ставим: ОСВ за август 2025 в задаче 2026 года
            // встала бы к чужим отчётам. О нём уже сказала строка «Не тот период».
            $documents[$side] = $found
                ->reject(fn (array $pair) => $this->periodMismatch($pair[0], $side, $this->probe($client, $side, $pair[1])) !== null)
                ->values();
        }

        $logs = [];

        foreach ($rules as $number => $rule) {
            if (self::sheetOnly($number)) {
                array_push($rows, ...$this->checkSheet($client, $number, $rule, $documents['osv']));

                continue;
            }

            $side = $rule['document'];
            $left = self::leftSide($number);

            $logs[$side] ??= $this->sources->taskLogs($client, $services[$side]);

            array_push($rows, ...$this->checkRule(
                $client, $number, $rule, $documents[$left], $documents[$side], $logs[$side], $forced[$left], $forced[$side],
            ));
        }

        return $this->withoutEarlyPeriods($rows, $rules);
    }

    /**
     * Какие проверки берут числа из какого документа: сторона => номера. Левые стороны
     * первыми: в таком порядке документы стоят в строке.
     *
     * @return array<string, int[]>
     */
    private function numbersBySide(array $rules): array
    {
        $numbers = [];

        foreach (array_keys($rules) as $number) {
            $numbers[self::leftSide($number)][] = $number;
        }

        foreach ($rules as $number => $rule) {
            if ($rule['document'] !== self::leftSide($number)) {
                $numbers[$rule['document']][] = $number;
            }
        }

        return $numbers;
    }

    /**
     * Убрать из строк проверки, чей период раньше их «from». Строка с несколькими номерами
     * («2,3») теряет только лишний номер, строка без номеров уходит целиком.
     */
    private function withoutEarlyPeriods(array $rows, array $rules): array
    {
        $result = [];

        foreach ($rows as $row) {
            $month   = substr($row['period_from'], 0, 7);
            $numbers = array_filter(
                explode(',', (string) $row['rule']),
                fn (string $number) => ($rules[(int) $number]['from'] ?? null) === null || $month >= $rules[(int) $number]['from'],
            );

            if ($numbers) {
                $result[] = array_merge($row, ['rule' => implode(',', $numbers)]);
            }
        }

        return $result;
    }

    /**
     * Файлы закрытых задач на ведомость за этот месяц, которые ведомостью за него не
     * прочитались: в задаче за июль лежит форма 161 или ведомость за август. Без них вопрос
     * «нет ведомости» не знал, какую задачу чинить, и заменить файл было негде (Fineco, 28.10.2026).
     *
     * gap отличает такой файл от просто показанных рядом: по нему вопрос ищет задачу.
     *
     * @param array<int, array{0: BuhTaskLog, 1: \App\Models\BuhTaskDocument}> $sheets
     */
    private function sheetsInPlaceOf(Client $client, string $side, iterable $sheets, DocumentPeriod $month): array
    {
        $result = [];

        foreach ($sheets as [$log, $document]) {
            if (AutoAuditSources::periodOfTask($log)->label() !== $month->label()) {
                continue;
            }

            $value = $this->probe($client, $side, $document);
            $name  = $side === 'osv' ? 'ведомость' : AutoAuditSources::SIDES[$side]['name'];

            $result[] = array_merge($this->sources->source($side, $log, $document, $value), [
                'value'  => null,
                'gap'    => true,
                'reason' => $value->period ? "это {$name} за " . $value->period->title() : ($value->reason ?? "не прочитано как {$name}"),
            ]);
        }

        return $result;
    }

    /**
     * Нет документа: одна строка на период, в ней проверки, которые это ломает.
     *
     * Два случая:
     *   - задача закрыта (или сдана на проверку), а файла в ней нет. Работу отметили
     *     сделанной, а подтверждения нет. Незакрытые задачи не трогаем: это обычная работа
     *     или просрочка, её уже показывает БухЗадачник. Период берём месяцем перед задачей;
     *   - отчёт квартальный, а ведомости за какой-то месяц квартала нет. Нет ни одной
     *     ведомости за квартал: пары нет вовсе, строку не пишем. Период берём из отчёта.
     *
     * Нет ведомости, значит сломаны все проверки клиента. Нет второго документа, значит
     * только те, что берут из него число.
     *
     * Числа в такой строке не показываем: строка общая для проверок, а числа у них разные.
     */
    private function missingDocuments(Client $client, array $services, array $documents, array $rules, array $forced): array
    {
        $affects = $this->numbersBySide($rules);

        // Пары сторон, которые сверяются: левая => второй документ => номера проверок.
        $pairs = [];

        foreach ($rules as $number => $rule) {
            if (!self::sheetOnly($number)) {
                $pairs[self::leftSide($number)][$rule['document']][] = $number;
            }
        }

        // Опознанные документы: сторона => подпись периода => период и источники.
        $recognized = [];

        foreach ($documents as $side => $found) {
            foreach ($found as [$log, $document]) {
                $value = $this->sources->read($client, $side, AutoAuditSources::SIDES[$side]['probe'], $document);

                if (!$value->period) {
                    continue;
                }

                $label = $value->period->label();
                $recognized[$side][$label]['period']    = $value->period;
                $recognized[$side][$label]['sources'][] = array_merge($this->sources->source($side, $log, $document, $value), ['value' => null]);
            }
        }

        // Ведомость, закрытая как нулевая, закрывает свой месяц в квартале: оборот ноль.
        // «Освобождён» у отчёта по НДС ноль не заявляет, как и в самой сверке (addForcedZeros).
        foreach (array_unique(array_map(self::leftSide(...), array_keys($rules))) as $left) {
            foreach ($forced[$left] as $log) {
                if ($left !== 'osv' && $log->force_close_reason === BuhTaskLog::FORCE_EXEMPT) {
                    continue;
                }

                $period = AutoAuditSources::periodOfTask($log);
                $label  = $period->label();

                $recognized[$left][$label]['period']    ??= $period;
                $recognized[$left][$label]['sources'][] = array_merge($this->sources->forcedSource($left, $log), ['value' => null]);
            }
        }

        // Подпись периода => период, номера проверок, причины и файлы, найденные сверх опознанных.
        $rows = [];

        foreach (array_keys($documents) as $side) {
            foreach ($this->sources->closedWithoutFiles($client, $services[$side]) as $log) {
                // С первого числа, иначе «31 августа минус месяц» перельётся мимо июля.
                $month  = CarbonImmutable::create($log->year, $log->month, 1)->subMonth();
                $period = DocumentPeriod::of($month->year, $month->month);
                $label  = $period->label();

                $rows[$label] ??= ['period' => $period, 'numbers' => [], 'notes' => [], 'extra' => []];
                array_push($rows[$label]['numbers'], ...$affects[$side]);
                $rows[$label]['notes'][] = $this->closedWithoutFileNote($log, $services[$side]);
                // Сама задача без файла: по ней видно, с кого спросить и куда приложить файл.
                $rows[$label]['extra'][] = $this->sources->missingSource($side, $log);
            }
        }

        foreach ($pairs as $left => $seconds) {
            foreach ($seconds as $side => $numbers) {
                foreach ($recognized[$side] ?? [] as $label => $report) {
                    // Документ месячный, или ведомость ровно за его период есть: сверка идёт обычным путём.
                    if (count($report['period']->months()) === 1 || isset($recognized[$left][$label])) {
                        continue;
                    }

                    $present = [];
                    $missing = [];
                    $gaps    = [];

                    foreach ($report['period']->months() as [$year, $month]) {
                        $monthPeriod = DocumentPeriod::of($year, $month);

                        if (isset($recognized[$left][$monthPeriod->label()])) {
                            array_push($present, ...$recognized[$left][$monthPeriod->label()]['sources']);
                        } else {
                            $missing[] = $monthPeriod->title();
                            array_push($gaps, ...$this->sheetsInPlaceOf($client, $left, $documents[$left] ?? [], $monthPeriod));
                        }
                    }

                    if (!$missing || !$present) {
                        continue;
                    }

                    $rows[$label] ??= ['period' => $report['period'], 'numbers' => [], 'notes' => [], 'extra' => []];
                    array_push($rows[$label]['numbers'], ...$numbers);
                    // Задача пропущенного месяца первой: по ней видно, с кого спросить и что заменить.
                    array_push($rows[$label]['extra'], ...$gaps, ...$present);
                    $rows[$label]['notes'][] = ($left === 'osv' ? 'Нет ведомости за ' : 'Нет ' . AutoAuditSources::SIDES[$left]['genitive'] . ' за ')
                        . implode(', ', $missing)
                        . implode('', array_map(fn (array $s) => ". В задаче за {$s['task_month']} вместо " . ($left === 'osv' ? 'неё' : 'него') . " «{$s['name']}»", $gaps));
                }
            }
        }

        $result = [];

        foreach ($rows as $label => $row) {
            $numbers = array_values(array_unique($row['numbers']));
            sort($numbers);

            // Рядом видны уже приложенные документы этих проверок за тот же период.
            $sources = $row['extra'];

            foreach (array_keys($this->numbersBySide(array_intersect_key($rules, array_flip($numbers)))) as $side) {
                array_push($sources, ...($recognized[$side][$label]['sources'] ?? []));
            }

            $result[] = [
                'client_id'   => $client->id,
                'rule'        => implode(',', $numbers),
                'period_from' => $row['period']->from->toDateString(),
                'period_to'   => $row['period']->to->toDateString(),
                'outcome'     => AutoAuditResult::MISSING_DOCUMENT,
                'left_value'  => null,
                'right_value' => null,
                'difference'  => null,
                'reason'      => implode('. ', $row['notes']),
                // У задачи без файла document_id пустой: такие различаем по задаче, иначе
                // две задачи без файла слились бы в одну.
                'sources'     => collect($sources)->unique(fn (array $s) => $s['document_id'] ?? 'log:' . $s['log_id'])->values()->all(),
            ];
        }

        return $result;
    }

    /** «Задача «Закрытие месяца и ОСВ» за 08.2026: исполнитель Иванова А., закрыта 05.08.2026 без файла». */
    private function closedWithoutFileNote(BuhTaskLog $log, Service $service): string
    {
        $parts = [];

        if ($log->employee) {
            $parts[] = 'исполнитель ' . $log->employee->full_name;
        }

        $parts[] = $log->status === 'review'
            ? 'сдана на проверку без файла'
            : trim('закрыта ' . ($log->completed_at?->format('d.m.Y') ?? '')) . ' без файла';

        return sprintf('Задача «%s» за %02d.%d: %s', $service->name, $log->month, $log->year, implode(', ', $parts));
    }

    /**
     * Задачи, где файлы приложены, но нужную форму среди них прочитать не удалось.
     *
     * Смотрим задачу целиком, а не каждый файл: рядом с отчётом часто лежит квитанция об
     * оплате, и сама по себе она не ошибка.
     *
     * Причину называем уверенно, только когда можем:
     *   - среди файлов есть скан или фото: нужный документ может быть как раз им, поэтому
     *     «скан», а не «не тот документ»;
     *   - какой-то файл не открылся: по той же причине «файл не открылся»;
     *   - все файлы открылись и прочитались, но это другие формы или другая организация:
     *     вот тогда «не тот документ».
     *
     * Форма опознана, но ни один файл задачи не за тот месяц, что нужен по задаче: «не тот
     * период» (см. periodMismatch). Если хоть один файл за нужный месяц, вопроса нет.
     *
     * Отчётный период из такого файла не прочитать, а на странице строки выбираются по
     * периоду. Берём месяц перед месяцем задачи: отчёт за июль сдают в августовской задаче.
     */
    private function documentProblems(Client $client, string $side, Collection $documents): array
    {
        $rows = [];

        foreach ($documents->groupBy(fn (array $pair) => $pair[0]->id) as $pairs) {
            $sources    = [];
            $recognized = false;
            $inPeriod   = false;
            $mismatches = [];

            foreach ($pairs as [$log, $document]) {
                $value = $this->probe($client, $side, $document);

                // Период читалка отдаёт, только когда форма опознана.
                $recognized = $recognized || $value->period !== null;
                $sources[]  = $this->sources->source($side, $log, $document, $value);

                if ($value->period !== null) {
                    $mismatch = $this->periodMismatch($log, $side, $value);
                    $inPeriod = $inPeriod || $mismatch === null;

                    if ($mismatch !== null) {
                        $mismatches[] = sprintf('файл «%s» за %s', $document->name, $mismatch);
                    }
                }
            }

            if ($recognized && $inPeriod) {
                continue;
            }

            $statuses = array_column($sources, 'status');

            [$outcome, $reason] = match (true) {
                $recognized => [
                    AutoAuditResult::WRONG_PERIOD,
                    sprintf(
                        'В задаче за %02d.%d %s, а нужен за %s%s',
                        $log->month,
                        $log->year,
                        implode(', ', $mismatches),
                        $this->expectedMonth($log)->title(),
                        AutoAuditSources::SIDES[$side]['quarterly'] ? ' или за квартал' : '',
                    ),
                ],
                in_array(DocumentValue::SCAN, $statuses, true) => [
                    AutoAuditResult::SCAN,
                    'Документ отсканирован или сфотографирован, прочитать его пока нельзя',
                ],
                in_array(DocumentValue::UNREADABLE, $statuses, true) => [
                    AutoAuditResult::UNREADABLE,
                    'Файл не открылся',
                ],
                default => [
                    AutoAuditResult::WRONG_DOCUMENT,
                    // Причину берём из самого файла: чужой ИНН, ведомость за год, форма не
                    // сходится внутри. Иначе человек читает «нет формы 161» и идёт искать
                    // файл, который лежит на месте. Общие слова только когда файлов несколько
                    // и беды у них разные.
                    $this->innMismatchReason($sources)
                        ?? $this->commonReason($sources)
                        ?? 'Среди файлов задачи нет ' . AutoAuditSources::SIDES[$side]['genitive'],
                ],
            };

            // Число из файла не того периода только путает: рядом с именем файла в вопросе
            // бухгалтеру стоял бы оборот по 3210 из чужого месяца.
            if ($outcome === AutoAuditResult::WRONG_PERIOD) {
                $sources = array_map(fn (array $source) => array_merge($source, ['value' => null]), $sources);
            }

            $period = $this->expectedMonth($log);

            $rows[] = [
                'client_id'   => $client->id,
                'rule'        => null,
                'period_from' => $period->from->toDateString(),
                'period_to'   => $period->to->toDateString(),
                'outcome'     => $outcome,
                'left_value'  => null,
                'right_value' => null,
                'difference'  => null,
                'reason'      => $reason,
                'sources'     => $sources,
            ];
        }

        return $rows;
    }

    /** Файл, прочитанный ради периода: тем же числом, что и documentProblems, из кеша. */
    private function probe(Client $client, string $side, BuhTaskDocument $document): DocumentValue
    {
        return $this->sources->read($client, $side, AutoAuditSources::SIDES[$side]['probe'], $document);
    }

    /** Отчётный месяц задачи: работу за июль делают в августе. */
    private function expectedMonth(BuhTaskLog $log): DocumentPeriod
    {
        // С первого числа, иначе «31 августа минус месяц» перельётся мимо июля.
        $month = CarbonImmutable::create($log->year, $log->month, 1)->subMonth();

        return DocumentPeriod::of($month->year, $month->month);
    }

    /**
     * За какой период файл, если не за тот, что нужен по задаче, иначе null.
     *
     * Месячный документ должен быть ровно за месяц перед задачей. Квартальный (отчёт по ЕН,
     * реестр ЭСФ) сдают не всегда сразу: годится квартал, который кончился в одном из трёх месяцев перед
     * задачей. Всё остальное не тот период: ОСВ за август 2025 в задаче 2026 года (Дипмаркет,
     * 09.10.2026), ОСВ за год, ОСВ с 1 по 15 число. Файл без периода сюда не попадает, о нём
     * говорят другие исходы.
     */
    private function periodMismatch(BuhTaskLog $log, string $side, DocumentValue $value): ?string
    {
        $period   = $value->period;
        $expected = $this->expectedMonth($log);

        if ($period === null || $expected->from->format('Y-m') < self::WRONG_PERIOD_FROM || $period->equals($expected)) {
            return null;
        }

        $months  = count($period->months());
        $quarter = AutoAuditSources::SIDES[$side]['quarterly']
            && $months === 3
            && $period->from->day === 1
            && $period->to->isSameDay($period->to->endOfMonth())
            && $period->to->startOfMonth()->betweenIncluded($expected->from->subMonths(2), $expected->from);

        return $quarter ? null : $period->title();
    }

    /** Причина про чужой ИНН среди файлов задачи, если она там есть. */
    private function innMismatchReason(array $sources): ?string
    {
        foreach ($sources as $source) {
            if (str_starts_with((string) ($source['reason'] ?? ''), AutoAuditSources::INN_MISMATCH)) {
                return $source['reason'];
            }
        }

        return null;
    }

    /** Причина, общая для всех файлов задачи, если она у них одна. */
    private function commonReason(array $sources): ?string
    {
        $reasons = array_unique(array_filter(array_map(fn (array $source) => $source['reason'] ?? null, $sources)));

        return count($reasons) === 1 ? reset($reasons) : null;
    }

    /**
     * Проверка внутри одной ведомости (№14): строка на каждый месяц, за который она есть.
     *
     * left_value это сумма ошибочных остатков, у чистой ведомости ноль. Второго числа и
     * разницы нет. Сумма нужна не только человеку: по ней прогон видит, что остатки стали
     * другими, и принятое объяснение прошлых остатков новые не прикроет (sameVerdict).
     *
     * Ведомость, закрытая как нулевая, сюда не попадает: ноль заявлен по оборотам, а
     * остатков без файла не видно.
     */
    private function checkSheet(Client $client, int $number, array $rule, Collection $documents): array
    {
        $periods = [];   // подпись периода => период, прочитанное и источники, последний файл первым

        foreach ($documents as [$log, $document]) {
            $value = $this->sources->read($client, 'osv', $rule['field'], $document);

            if (!$value->period) {
                continue;
            }

            $label = $value->period->label();
            $periods[$label]['period']    = $value->period;
            $periods[$label]['values'][]  = $value;
            // Сумма остатков рядом с именем файла читалась бы как оборот: не показываем.
            $periods[$label]['sources'][] = array_merge(
                $this->sources->source('osv', $log, $document, $value),
                ['value' => null, 'reason' => null],
            );
        }

        $rows = [];

        foreach ($periods as $entry) {
            $value  = $entry['values'][0];
            $issues = $value->trace['остатки'] ?? [];
            $notes  = [...$issues, ...($value->trace['не разобрано'] ?? [])];

            if (count($entry['values']) > 1) {
                $notes[] = sprintf('Ведомостей за %s: %d, взята последняя', $entry['period']->title(), count($entry['values']));
            }

            if ($value->period->printedTo) {
                $notes[] = sprintf(
                    'ОСВ за %s сформирована по %s, а не до конца месяца',
                    $entry['period']->title(),
                    $value->period->printedTo->format('d.m.Y'),
                );
            }

            [$outcome, $reason] = match (true) {
                !$value->isFound() => [AutoAuditResult::UNVERIFIED, 'Не удалось проверить: ' . $value->reason],
                (bool) $issues     => [AutoAuditResult::MISMATCH, implode('. ', $notes)],
                default            => [AutoAuditResult::MATCHED, $notes ? implode('. ', $notes) : null],
            };

            $rows[] = [
                'client_id'   => $client->id,
                'rule'        => (string) $number,
                'period_from' => $entry['period']->from->toDateString(),
                'period_to'   => $entry['period']->to->toDateString(),
                'outcome'     => $outcome,
                'left_value'  => $value->isFound() ? $value->value : null,
                'right_value' => null,
                'difference'  => null,
                'reason'      => $reason,
                'sources'     => $entry['sources'],
            ];
        }

        return $rows;
    }

    private function checkRule(
        Client $client,
        int $number,
        array $rule,
        Collection $leftDocuments,
        Collection $reportDocuments,
        Collection $reportLogs,
        Collection $leftForced,
        Collection $reportForced,
    ): array {
        $left    = self::leftSide($number);
        $periods = [];   // подпись периода => ['period' => DocumentPeriod, 'left' => [...], 'report' => [...]]

        foreach (['left' => $leftDocuments, 'report' => $reportDocuments] as $slot => $documents) {
            $side = $slot === 'left' ? $left : $rule['document'];

            foreach ($documents as [$log, $document]) {
                $value = $side === 'osv'
                    ? $this->sources->readAccounts($client, $rule['accounts'], $document)
                    : $this->sources->read($client, $side, $rule[$slot === 'left' ? 'left_field' : 'field'], $document);

                // Не тот документ, скан или не открылся: в пару его не поставить.
                if (!$value->period) {
                    continue;
                }

                $label = $value->period->label();
                $periods[$label]['period'] = $value->period;
                $periods[$label][$slot][]  = $this->sources->source($side, $log, $document, $value);
            }
        }

        $this->addForcedZeros($periods, 'left', $left, $leftForced, false);
        // «Освобождён» заявляет ноль только по налогу: выручка у селлера ВБ есть, отчёта нет.
        $this->addForcedZeros($periods, 'report', $rule['document'], $reportForced, $rule['field'] === 'tax');

        $rows = [];

        foreach ($periods as $entry) {
            $own     = $entry['left'] ?? [];
            $reports = $entry['report'] ?? [];

            // Документ за несколько месяцев, а ведомости за тот же период нет: ведомости у нас
            // помесячные, собираем их по месяцам документа.
            $sheets = !$own && $reports && count($entry['period']->months()) > 1
                ? $this->sheetsByMonth($entry['period'], $periods)
                : [$entry['period']->title() => $own];

            $row = $this->compare($client, $number, $rule, $entry['period'], $sheets, $reports, $reportLogs);

            if ($row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Принудительно закрытые как нулевые задачи встают в пары нулём.
     *
     * Если за тот же период от той же строки сметы (филиала) есть настоящий документ, верим
     * документу: ноль нужен там, где сравнивать иначе не с чем.
     *
     * @param bool $exemptCounts «Освобождён» тоже ноль (только налог), иначе только «Нулевой»
     */
    private function addForcedZeros(array &$periods, string $slot, string $side, Collection $logs, bool $exemptCounts): void
    {
        foreach ($logs as $log) {
            if ($log->force_close_reason === BuhTaskLog::FORCE_EXEMPT && !$exemptCounts) {
                continue;
            }

            $period = AutoAuditSources::periodOfTask($log);
            $label  = $period->label();
            $filed  = array_column($periods[$label][$slot] ?? [], 'branch_id');

            if (in_array($log->estimate_item_id, $filed)) {
                continue;
            }

            $periods[$label]['period'] ??= $period;
            $periods[$label][$slot][]    = $this->sources->forcedSource($side, $log);
        }
    }

    /**
     * Ведомости за каждый месяц периода, ключ «май 2026». Пустой список, если за месяц
     * ведомости нет.
     */
    private function sheetsByMonth(DocumentPeriod $period, array $periods): array
    {
        $sheets = [];

        foreach ($period->months() as [$year, $month]) {
            $monthPeriod = DocumentPeriod::of($year, $month);
            $sheets[$monthPeriod->title()] = $periods[$monthPeriod->label()]['left'] ?? [];
        }

        return $sheets;
    }

    /**
     * Строка результата, или null, если сравнивать не с чем.
     *
     * @param array<string, array> $sheets ведомости по месяцам периода: «июль 2026» => источники
     */
    private function compare(
        Client $client,
        int $number,
        array $rule,
        DocumentPeriod $period,
        array $sheets,
        array $reports,
        Collection $reportLogs,
    ): ?array {
        // Документы только с одной стороны: пары нет.
        if (!$reports || !array_filter($sheets)) {
            return null;
        }

        // Квартал без ведомости за какой-то месяц: сумма двух месяцев дала бы ложное красное.
        // Строку «нет документа» об этом пишет missingDocuments().
        if (count(array_filter($sheets)) < count($sheets)) {
            return null;
        }

        [$left, $sources, $unknown, $assumedZero, $notes] = $this->sheetTotal($sheets, $rule['accounts'], self::leftSide($number));
        $sheetZero = $assumedZero;   // только то, чего нет в ведомости: о документе ниже отдельно

        // Ноль, который заявил человек, закрыв задачу как нулевую. С ним «ноль против нуля»
        // уже проверенный итог, а не два нуля из пустых ячеек.
        $forced = [];

        foreach ([...$sources, ...$reports] as $source) {
            if ($source['status'] === self::SOURCE_FORCED_ZERO) {
                $forced[] = "{$source['label']}: задача {$source['reason']}";
            }
        }

        foreach ($reports as $report) {
            if ($report['status'] === DocumentValue::UNCERTAIN) {
                $unknown[] = $report['reason'];
            } elseif ($report['status'] === DocumentValue::NOT_FOUND) {
                $assumedZero[] = sprintf('в документе «%s» нет показателя', $report['name']);
            }
        }

        [$branchUnknown, $branchNotes, $crowded] = $this->branchIssues($reportLogs, $period, $reports);
        array_push($unknown, ...$branchUnknown);
        array_push($notes, ...$branchNotes);

        $left  = round($left, 2);
        $right = round((float) array_sum(array_column($reports, 'value')), 2);

        // Несколько файлов у одного филиала: сумму берём, только если всё остальное в
        // порядке, каждый файл прочитан и не нулевой, и сумма сошлась с учётом до копейки.
        // Иначе «Не удалось проверить», как раньше. Совентус, август 2026: в смете одна
        // строка формы 161, а в задаче отчёты двух филиалов, Нарын и Первомайский.
        if ($crowded) {
            $crowdedOk = !$unknown && $this->crowdedSumHolds($crowded, $left, $right);

            if ($crowdedOk) {
                foreach ($crowded as $files) {
                    $notes[] = 'У одного филиала несколько файлов, их сумма сошлась с '
                        . (self::leftSide($number) === 'osv' ? 'ОСВ' : 'отчётом по НДС') . ' до копейки: '
                        . implode(' + ', array_map(fn (array $r) => $r['name'] . ' ' . self::money((float) $r['value']), $files));
                }
            } else {
                foreach ($crowded as $files) {
                    $unknown[] = sprintf('у одного филиала несколько документов за период (%s)', implode(', ', array_map(fn (array $r) => $r['name'] ?? $r['reason'], $files)));
                }
            }
        }

        $row = [
            'client_id'   => $client->id,
            'rule'        => (string) $number,
            'period_from' => $period->from->toDateString(),
            'period_to'   => $period->to->toDateString(),
            'sources'     => array_merge($sources, $reports),
        ];

        // Числа нет: вердикт не выносим ни в какую сторону. Строку всё равно пишем, иначе
        // клиент пропал бы со страницы, а это выглядит как «у него всё в порядке».
        if ($unknown) {
            return $row + [
                'outcome'     => AutoAuditResult::UNVERIFIED,
                'left_value'  => null,
                'right_value' => null,
                'difference'  => null,
                'reason'      => 'Не удалось проверить: ' . implode('. ', array_unique(array_filter($unknown))),
            ];
        }

        $difference = round($left - $right, 2);
        $matched    = abs($difference) <= self::TOLERANCE;

        // В ведомости оборота нет, а в документе прочитан ровно ноль: операций не было, это
        // «Совпало». 18.09.2026 такие строки ушли в «Не удалось проверить»: читалки тогда
        // подставляли ноль и там, где число просто не нашли, и зелёное собиралось из двух
        // пустых мест. Теперь «нет строки счёта» и «не разобрали число» разные исходы, а
        // форма 161 сверяет итог со списком сотрудников, так что ноль прочитан, а не
        // придуман. Решение пересмотрел Искендер 09.10.2026: одиннадцать одинаковых «?» в
        // месяц у ИП без работников глазами никто не смотрит.
        $reportsRead = $reports && !array_filter($reports, fn (array $r) => $r['status'] !== DocumentValue::FOUND);
        $onlySheet   = $reportsRead && $sheetZero && count($assumedZero) === count($sheetZero);
        $bothEmpty   = $onlySheet && $left === 0.0 && $right === 0.0;

        // Сошлось около нуля, а ноль с одной стороны не прочитан, а взят из пустоты. Остаётся
        // один такой случай: в документе нет показателя. Число из документа мы не знаем,
        // вердикт не выносим.
        //
        // Пустая ведомость против прочитанного документа сюда не попадает. До 10.12.2026
        // «в учёте пусто, в отчёте 0,02» тоже было «Не удалось проверить», с текстом «второе
        // число тоже нулевое». Искендер решил считать это совпадением: оба числа известны,
        // разница меньше допуска, как у любой другой сверки (Элакса Трейд). Квартал, где
        // пустые только некоторые месяцы, а суммы ненулевые, тоже «Совпало» (Шумская).
        //
        // Расхождение остаётся расхождением: ненапечатанный оборот почти наверняка нулевой,
        // и красное по ненулевому документу это настоящая находка.
        $nearZero = abs($left) <= self::TOLERANCE && abs($right) <= self::TOLERANCE;

        if ($matched && $nearZero && $assumedZero && !$forced && !$onlySheet) {
            return $row + [
                'outcome'     => AutoAuditResult::UNVERIFIED,
                'left_value'  => null,
                'right_value' => null,
                'difference'  => null,
                'reason'      => 'Не удалось проверить: ' . implode(', ', array_unique($assumedZero))
                    . sprintf('. Совпадение держится на этом: в учёте %s, в документе %s', self::money($left), self::money($right)),
            ];
        }

        array_push($notes, ...array_unique($forced));

        // Авансы в сумме реестра (№16) называем всегда: в самом реестре их строки стоят ниже
        // продаж. Сошлось бы без них, значит в отчёт они не попали, так прямо и пишем.
        $advances = round(array_sum(array_map(fn (array $r) => $r['parts'][EsfRegistryReader::ADVANCES] ?? 0.0, $reports)), 2);

        if ($advances !== 0.0) {
            $notes[] = !$matched && abs($difference + $advances) <= self::TOLERANCE
                ? 'В отчёт по НДС не вошли авансы на ' . self::money($advances) . ', без них суммы сходятся'
                : 'В сумме реестра ЭСФ авансы на ' . self::money($advances);
        }

        if ($bothEmpty) {
            $notes[] = 'Оборота нет ни в учёте, ни в документе: ' . implode(', ', array_unique($sheetZero));
        } elseif ($onlySheet && $left === 0.0 && $matched) {
            // В учёте пусто весь период, в документе копейки. Пишем одной фразой, чтобы было
            // видно: совпадение это ноль против мелочи, а не две сошедшиеся суммы.
            $notes[] = 'Оборота нет в учёте: ' . implode(', ', array_unique($sheetZero))
                . '. В документе ' . self::money($right) . ', это меньше сома, считаем совпадением';
        } else {
            foreach (array_unique($assumedZero) as $note) {
                $notes[] = mb_strtoupper(mb_substr($note, 0, 1)) . mb_substr($note, 1) . ', считаем его нулевым';
            }
        }

        // Совпало в пределах допуска, но не до копейки: разницу не прячем. Для «пусто против
        // копеек» она уже названа выше.
        if ($matched && $difference != 0.0 && !($onlySheet && $left === 0.0)) {
            $notes[] = 'Разница ' . self::money(abs($difference)) . ' на округлении';
        }

        return $row + [
            'outcome'     => $matched ? AutoAuditResult::MATCHED : AutoAuditResult::MISMATCH,
            'left_value'  => $left,
            'right_value' => $right,
            'difference'  => $difference,
            'reason'      => $notes ? implode('. ', $notes) : null,
        ];
    }

    /** Сумма для текста строки: 1 234,50. */
    private static function money(float $value): string
    {
        return number_format($value, 2, ',', ' ');
    }

    /**
     * Левая сторона сверки: оборот по ведомостям всех месяцев периода.
     *
     * Ведомость за месяц одна; приложили несколько, берём последнюю загруженную. Когда
     * счетов у проверки несколько, пишем раскладку суммы по ним: без неё бухгалтер не
     * поймёт, откуда взялось число, которого нет ни в одной строке ведомости.
     *
     * @param array<string, array> $sheets   ведомости по месяцам периода
     * @param string[]             $accounts счета проверки в этой фирме, у отчёта по НДС пусто
     * @param string               $side     левая сторона: ведомость или отчёт по НДС
     * @return array{0: float, 1: array, 2: string[], 3: string[], 4: string[]}
     *         сумма, источники, непрочитанное, взятое нулём, пометки
     */
    private function sheetTotal(array $sheets, array $accounts, string $side = 'osv'): array
    {
        $left        = 0.0;
        $sources     = [];
        $unknown     = [];   // числа, которые прочитать не удалось
        $assumedZero = [];   // обороты, которых в ведомости нет и которые взяты нулём
        $notes       = [];
        $parts       = array_fill_keys($accounts, 0.0);

        foreach ($sheets as $month => $osv) {
            if (count($osv) > 1) {
                $notes[] = $side === 'osv'
                    ? sprintf('Ведомостей за %s: %d, взята последняя', $month, count($osv))
                    : sprintf('%s за %s: файлов %d, взят последний', AutoAuditSources::SIDES[$side]['label'], $month, count($osv));
            }

            if (!empty($osv[0]['printed_to'])) {
                $notes[] = sprintf(
                    'ОСВ за %s сформирована по %s, а не до конца месяца',
                    $month,
                    CarbonImmutable::parse($osv[0]['printed_to'])->format('d.m.Y'),
                );
            }

            if ($osv[0]['status'] === DocumentValue::UNCERTAIN) {
                $unknown[] = $osv[0]['reason'];
            } elseif ($osv[0]['status'] === DocumentValue::NOT_FOUND) {
                // В ОСВ 1С не печатает счета без оборотов и сальдо: нет строки, значит ноль.
                $assumedZero[] = count($accounts) > 1
                    ? "в ведомости за {$month} нет оборота по счетам " . implode(', ', $accounts)
                    : "в ведомости за {$month} нет оборота по счёту {$accounts[0]}";
            }

            foreach ($osv[0]['parts'] ?? [] as $account => $value) {
                $parts[$account] = ($parts[$account] ?? 0.0) + $value;
            }

            $left += (float) ($osv[0]['value'] ?? 0);
            array_push($sources, ...$osv);
        }

        if (count($accounts) > 1 && !$unknown && !$assumedZero) {
            $notes[] = 'Счета ОСВ: ' . implode('; ', array_map(
                fn (string $account) => $account . ': ' . number_format($parts[$account], 2, ',', ' '),
                array_keys($parts),
            ));
        }

        return [$left, $sources, $unknown, $assumedZero, $notes];
    }

    /**
     * Все ли филиалы сдали отчёт за период и нет ли у кого лишнего.
     *
     * Филиалы считаем множествами, а не числами. Раньше сравнивалось количество файлов с
     * количеством филиалов, и два файла от одного филиала закрывали дыру за второй: суммы
     * складывались, выходило «Совпало» по половине оборота, и ни одной пометки рядом.
     *
     * Задача, закрытая как нулевая, тоже сдача: её ноль стоит среди отчётов. Принудительно
     * закрытая с прочитанным файлом тоже: сверяем по файлу и пишем об этом пометку.
     *
     * Несколько файлов у одного филиала сюда в причины не идут, их возвращаем отдельно
     * (третье значение): compare() решает сам, можно ли их сложить (crowdedSumHolds).
     *
     * @return array{0: string[], 1: string[], 2: array<int, array[]>} почему число неизвестно, пометки к строке,
     *         и филиалы с несколькими файлами: их отчёты
     */
    private function branchIssues(Collection $reportLogs, DocumentPeriod $period, array $reports): array
    {
        // Принудительно закрытая задача, к которой всё же приложили прочитанный файл: верим
        // файлу, филиал сдал. Иначе единственный такой филиал не ждали бы ни от кого, и
        // сверка уходила в «не нашли задачу» (Вектор Лоджик, 10.10.2026: «Нулевой» и форма 161).
        $forcedLogs = $reportLogs->where('force_closed', true)->keyBy('id');
        $withFile   = array_filter(
            $reports,
            fn (array $report) => $report['status'] !== self::SOURCE_FORCED_ZERO && $forcedLogs->has($report['log_id'] ?? 0),
        );
        $counted  = array_column(
            array_filter($reports, fn (array $report) => $report['status'] === self::SOURCE_FORCED_ZERO),
            'log_id',
        );
        $expected = $this->expectedBranches($reportLogs, $period, [...$counted, ...array_column($withFile, 'log_id')]);
        $filed    = [];
        $unknown  = [];
        $notes    = [];

        foreach ($reports as $report) {
            $filed[(int) $report['branch_id']][] = $report;
        }

        if (!$expected) {
            $unknown[] = 'не нашли задачу за этот период, и сколько филиалов должны были сдать, неизвестно';
        } elseif ($missing = array_diff($expected, array_keys($filed))) {
            $unknown[] = sprintf(
                'отчёт сдали не все филиалы, %d из %d',
                count($expected) - count($missing),
                count($expected),
            );
        }

        $crowded = array_values(array_filter($filed, fn (array $files) => count($files) > 1));

        foreach (array_unique(array_column($withFile, 'log_id')) as $logId) {
            $reason  = BuhTaskLog::FORCE_REASONS[$forcedLogs[$logId]->force_close_reason][1] ?? null;
            $notes[] = 'Задача закрыта принудительно' . ($reason ? " («{$reason}»)" : '') . ', но файл приложен: сверили по файлу';
        }

        return [$unknown, $notes, $crowded];
    }

    /**
     * Можно ли сложить несколько файлов одного филиала. Строго (15.12.2026):
     *   - каждый файл прочитан и число в нём не нулевое. Пустой или нулевой отчёт рядом
     *     с настоящим остаётся «Не удалось проверить»: лишний файл в задаче надо увидеть;
     *   - суммы файлов одного филиала разные. Две одинаковые суммы похожи на один отчёт,
     *     приложенный дважды: если второй филиал платит столько же и не сдал отчёт, дубль
     *     сошёлся бы с учётом и закрыл дыру за него;
     *   - сумма всех отчётов равна учёту до копейки, без допуска на округление.
     * Тот же отчёт дважды при обычном учёте даёт двойную сумму, старый и исправленный тоже
     * не сойдутся. Отсутствие другого филиала ловит не это правило, а
     * «сдали не все филиалы», и оно по-прежнему не даёт вердикта.
     *
     * @param array<int, array[]> $crowded
     */
    private function crowdedSumHolds(array $crowded, float $left, float $right): bool
    {
        foreach ($crowded as $files) {
            $values = [];

            foreach ($files as $file) {
                $value = round((float) ($file['value'] ?? 0), 2);

                if ($file['status'] !== DocumentValue::FOUND || $value === 0.0 || in_array($value, $values, true)) {
                    return false;
                }

                $values[] = $value;
            }
        }

        return round($left - $right, 2) === 0.0;
    }

    /**
     * Филиалы, от которых ждём документ за период: по строке сметы на каждый.
     *
     * Задача идёт следом за периодом: отчёт за июль сдают в августовской задаче. У
     * квартального отчёта окно шире, три месяца после квартала: квартал сдают не день в
     * день, и привязка к одному месяцу отсекала бы задачу, заведённую позже. Раньше окно
     * считалось как «месяц задачи минус один внутри периода», и для квартала оно сходилось
     * только на июльской задаче; на августовской не находилось ни одной, счёт филиалов
     * откатывался на единицу, и недостающий филиал переставал замечаться.
     *
     * Принудительно закрытую задачу не считаем: человек записал, почему документа не будет
     * («только один район», «ежеквартально»). Кроме закрытых как нулевые, которые встали в
     * сверку нулём ($counted): они сдали свой ноль.
     *
     * @return int[] номера строк сметы
     */
    private function expectedBranches(Collection $logs, DocumentPeriod $period, array $counted = []): array
    {
        $months = [];
        $end    = $period->to->startOfMonth();

        for ($i = 1, $length = count($period->months()); $i <= $length; $i++) {
            $months[] = $end->addMonths($i)->format('Y-m');
        }

        return $logs
            ->reject(fn (BuhTaskLog $log) => $log->force_closed && !in_array($log->id, $counted))
            ->filter(fn (BuhTaskLog $log) => in_array(
                CarbonImmutable::create($log->year, $log->month, 1)->format('Y-m'),
                $months,
                true,
            ))
            ->pluck('estimate_item_id')
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }
}

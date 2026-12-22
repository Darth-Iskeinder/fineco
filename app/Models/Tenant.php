<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

/**
 * Аккаунт — бухфирма, которая пользуется системой. В интерфейсе так и зовём,
 * «аккаунт»: слово «компания» занято, им UI называет обслуживаемого клиента.
 *
 * Пока аккаунт один и разделения данных ещё нет — оно включается следующим
 * этапом. Сейчас модель нужна, чтобы было к чему привязывать строки.
 */
class Tenant extends Model
{
    use SoftDeletes;

    public const STATUS_TRIAL     = 'trial';
    public const STATUS_ACTIVE    = 'active';
    public const STATUS_SUSPENDED = 'suspended';

    /** Служебный аккаунт-образец: в него не входят, из него копируют. */
    public const STATUS_TEMPLATE = 'template';

    /** Ключ в settings: страница автоаудита открыта руководителю фирмы. */
    public const SETTING_AUTO_AUDIT = 'auto_audit';

    /** Ключ в settings: руководитель фирмы видит ответы по находкам автоаудита. */
    public const SETTING_AUTO_AUDIT_FINDINGS = 'auto_audit_findings';

    /** Ключ в settings: руководитель фирмы видит вкладку автоаудита «По клиентам». */
    // НА УДАЛЕНИЕ (15.12.2026): флаг вкладки «По клиентам».
    // public const SETTING_AUTO_AUDIT_CLIENTS = 'auto_audit_clients';

    /** Ключ в settings: первый отчётный месяц, который автоаудит проверяет в фирме, '2026-09'. */
    public const SETTING_AUTO_AUDIT_FROM = 'auto_audit_from';

    /** Ключ в settings: фирма идёт в ночной прогон автоаудита (autoaudit:run --all). */
    public const SETTING_AUTO_AUDIT_NIGHTLY = 'auto_audit_nightly';

    /** Ключ в settings: прогон автоаудита пропускает клиентов, у которых ничего не поменялось. */
    public const SETTING_AUTO_AUDIT_SKIP = 'auto_audit_skip';

    /** Ключ в settings: свои счета ОСВ у проверок автоаудита, см. autoAuditAccounts(). */
    public const SETTING_AUTO_AUDIT_ACCOUNTS = 'auto_audit_accounts';

    /** Ключ в settings: выключенные в фирме проверки автоаудита, см. autoAuditOff(). */
    public const SETTING_AUTO_AUDIT_OFF = 'auto_audit_off';

    /** Ключ в settings: раздел «Расчёты с клиентами» открыт руководителю фирмы. */
    public const SETTING_SETTLEMENTS = 'settlements';

    /** Ключ в settings: страница «Закрытие месяца» открыта руководителю фирмы. */
    public const SETTING_MONTH_CLOSING = 'month_closing';
    public const SETTING_MONTH_CLOSING_TAXES = 'month_closing_taxes';
    /** Главбухи видят на «Закрытии месяца» своих клиентов (14.12.2026). Работает только вместе с month_closing. */
    public const SETTING_MONTH_CLOSING_CHIEFS = 'month_closing_chiefs';

    /** Ключ в settings: сотрудникам фирмы открыт «Микромир». */
    public const SETTING_MICROWORLD = 'microworld';

    /** «Фото рабочего дня» видят сотрудники фирмы (work-photo:access). */
    public const SETTING_WORK_PHOTO = 'work_photo';

    /** Стоимость часа работы фирмы в сомах, для окупаемости клиентов (вводит руководитель). */
    public const SETTING_HOUR_COST = 'hour_cost';

    protected $fillable = [
        'name', 'slug', 'status', 'plan', 'settings', 'is_template',
        // Профиль фирмы: правится в настройках, уходит в акты и сметы.
        'legal_name', 'logo_path', 'inn', 'address', 'phone', 'email',
        'director_name', 'bank_name', 'bank_account', 'bank_bik',
    ];

    protected $casts = [
        'settings'    => 'array',
        'is_template' => 'boolean',
    ];

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    public function clients(): HasMany
    {
        return $this->hasMany(Client::class);
    }

    /** Сбои фирмы из журнала. Без фильтра по фирме: журнал общий, его читает вендор. */
    public function errorReports(): HasMany
    {
        return $this->hasMany(ErrorReport::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * Ссылка на логотип фирмы; null — фирма его не загрузила.
     *
     * Файл лежит на закрытом диске и отдаётся маршрутом, а не из public: так
     * логотип не зависит от symlink «storage» и не виден посторонним. В хвосте
     * метка времени — иначе браузер продолжит показывать прежнюю картинку.
     */
    public function logoUrl(): ?string
    {
        if (!$this->logo_path) {
            return null;
        }

        return route('company.logo', ['v' => $this->updated_at?->timestamp ?? 1]);
    }

    /**
     * Буква для значка-заглушки, пока фирма не загрузила логотип.
     *
     * Так делают все многофирменные системы: чужой логотип показывать нельзя,
     * пустое место выглядит поломкой, а инициал сразу отвечает «где я».
     */
    public function initial(): string
    {
        $name = trim((string) $this->name);

        return $name === '' ? '?' : mb_strtoupper(mb_substr($name, 0, 1));
    }

    /** Название для документов: полное юридическое, если заполнено. */
    public function documentName(): string
    {
        return $this->legal_name ?: $this->name;
    }

    /**
     * Видит ли руководитель фирмы страницу автоаудита.
     *
     * Канарейка: открываем фирмам по одной, начиная с Fineco. Включает и выключает
     * вендор командой autoaudit:access, без выкатки кода.
     */
    public function autoAuditEnabled(): bool
    {
        return (bool) ($this->settings[self::SETTING_AUTO_AUDIT] ?? false);
    }

    /**
     * Меняем только свой ключ: в settings могут лежать и другие настройки фирмы,
     * их нельзя затереть.
     */
    public function setAutoAuditEnabled(bool $enabled): void
    {
        $this->settings = array_merge($this->settings ?? [], [self::SETTING_AUTO_AUDIT => $enabled]);
        $this->save();
    }

    /**
     * Видит ли руководитель фирмы ответы по находкам автоаудита и кнопки «Принять» и
     * «Не принято». Включаем вместе с тем, как бухгалтеры начнут отвечать, чтобы
     * руководитель не смотрел на пустую колонку. Вендору, зашедшему в фирму, видно всегда.
     */
    public function autoAuditFindingsEnabled(): bool
    {
        return (bool) ($this->settings[self::SETTING_AUTO_AUDIT_FINDINGS] ?? false);
    }

    public function setAutoAuditFindingsEnabled(bool $enabled): void
    {
        $this->settings = array_merge($this->settings ?? [], [self::SETTING_AUTO_AUDIT_FINDINGS => $enabled]);
        $this->save();
    }

    // НА УДАЛЕНИЕ (15.12.2026): флаг вкладки «По клиентам», вкладка отключена. Ключ
    // auto_audit_clients в settings фирм остаётся, он ни на что не влияет.
    // /**
    //  * Видит ли руководитель фирмы вкладку «По клиентам»: клиенты по месяцам и за кем ход.
    //  * Без открытой страницы автоаудита (autoAuditEnabled) от флага толку нет. Вендору,
    //  * зашедшему в фирму, вкладка видна всегда.
    //  */
    // public function autoAuditClientsEnabled(): bool
    // {
    //     return (bool) ($this->settings[self::SETTING_AUTO_AUDIT_CLIENTS] ?? false);
    // }
    //
    // public function setAutoAuditClientsEnabled(bool $enabled): void
    // {
    //     $this->settings = array_merge($this->settings ?? [], [self::SETTING_AUTO_AUDIT_CLIENTS => $enabled]);
    //     $this->save();
    // }

    /**
     * Видит ли руководитель фирмы раздел «Расчёты с клиентами» (settlements:access).
     * Вендору, зашедшему в фирму, раздел виден всегда.
     */
    public function settlementsEnabled(): bool
    {
        return (bool) ($this->settings[self::SETTING_SETTLEMENTS] ?? false);
    }

    public function setSettlementsEnabled(bool $enabled): void
    {
        $this->settings = array_merge($this->settings ?? [], [self::SETTING_SETTLEMENTS => $enabled]);
        $this->save();
    }

    /**
     * Видят ли сотрудники фирмы «Фото рабочего дня» (work-photo:access). С 01.12.2026 закрыто
     * всем фирмам, страницу смотрит только вендор. Вендору видна всегда.
     */
    public function workPhotoEnabled(): bool
    {
        return (bool) ($this->settings[self::SETTING_WORK_PHOTO] ?? false);
    }

    public function setWorkPhotoEnabled(bool $enabled): void
    {
        $this->settings = array_merge($this->settings ?? [], [self::SETTING_WORK_PHOTO => $enabled]);
        $this->save();
    }

    /** Стоимость часа работы в сомах; null, пока руководитель её не ввёл. */
    public function hourCost(): ?int
    {
        $cost = $this->settings[self::SETTING_HOUR_COST] ?? null;

        return $cost ? (int) $cost : null;
    }

    public function setHourCost(?int $cost): void
    {
        $this->settings = array_merge($this->settings ?? [], [self::SETTING_HOUR_COST => $cost ?: null]);
        $this->save();
    }

    /**
     * Видит ли руководитель фирмы страницу «Закрытие месяца» (month-closing:access).
     * Вендору, зашедшему в фирму, страница видна всегда.
     */
    public function monthClosingEnabled(): bool
    {
        return (bool) ($this->settings[self::SETTING_MONTH_CLOSING] ?? false);
    }

    public function setMonthClosingEnabled(bool $enabled): void
    {
        $this->settings = array_merge($this->settings ?? [], [self::SETTING_MONTH_CLOSING => $enabled]);
        $this->save();
    }

    /**
     * Показывает ли «Закрытие месяца» строку «Налоги и отчетность» (month-closing:access
     * --taxes-on). Пока пробуем только у Fineco (11.11.2026), отсюда отдельный флаг.
     */
    public function monthClosingTaxesEnabled(): bool
    {
        return (bool) ($this->settings[self::SETTING_MONTH_CLOSING_TAXES] ?? false);
    }

    public function setMonthClosingTaxesEnabled(bool $enabled): void
    {
        $this->settings = array_merge($this->settings ?? [], [self::SETTING_MONTH_CLOSING_TAXES => $enabled]);
        $this->save();
    }

    /**
     * Видят ли главбухи «Закрытие месяца» со своими клиентами (month-closing:access
     * --chiefs-on). Только если страница открыта и руководителю: без него флаг ничего не даёт.
     */
    public function monthClosingChiefsEnabled(): bool
    {
        return $this->monthClosingEnabled() && (bool) ($this->settings[self::SETTING_MONTH_CLOSING_CHIEFS] ?? false);
    }

    public function setMonthClosingChiefsEnabled(bool $enabled): void
    {
        $this->settings = array_merge($this->settings ?? [], [self::SETTING_MONTH_CLOSING_CHIEFS => $enabled]);
        $this->save();
    }

    /**
     * Видят ли сотрудники фирмы «Микромир» (microworld:access). Открыт всем фирмам
     * 20.11.2026, новой фирме включать при запуске. Вендору, зашедшему в фирму, страница видна всегда.
     */
    public function microworldEnabled(): bool
    {
        return (bool) ($this->settings[self::SETTING_MICROWORLD] ?? false);
    }

    public function setMicroworldEnabled(bool $enabled): void
    {
        $this->settings = array_merge($this->settings ?? [], [self::SETTING_MICROWORLD => $enabled]);
        $this->save();
    }

    /**
     * С какого отчётного месяца автоаудит проверяет фирму, '2026-09'; null = все месяцы.
     *
     * Фирма, подключённая позже, не получает в первый же день вопросы бухгалтерам за полгода
     * назад. У Fineco не задан: там автоаудит с самого начала.
     */
    public function autoAuditFrom(): ?string
    {
        return $this->settings[self::SETTING_AUTO_AUDIT_FROM] ?? null;
    }

    public function setAutoAuditFrom(?string $month): void
    {
        $this->settings = array_merge($this->settings ?? [], [self::SETTING_AUTO_AUDIT_FROM => $month]);
        $this->save();
    }

    /**
     * Идёт ли фирма в ночной прогон автоаудита.
     *
     * Отдельный флаг, а не «размечены эталонные БП»: разметка ещё не значит, что фирма готова.
     * Без старта (autoAuditFrom) первый же прогон прошёл бы по всем её прошлым месяцам.
     */
    public function autoAuditNightly(): bool
    {
        return (bool) ($this->settings[self::SETTING_AUTO_AUDIT_NIGHTLY] ?? false);
    }

    public function setAutoAuditNightly(bool $enabled): void
    {
        $this->settings = array_merge($this->settings ?? [], [self::SETTING_AUTO_AUDIT_NIGHTLY => $enabled]);
        $this->save();
    }

    /**
     * Пропускает ли прогон автоаудита клиентов, у которых ничего не поменялось (22.12.2026).
     * Ночь на воскресенье и autoaudit:run --full всё равно проверяют всех.
     */
    public function autoAuditSkip(): bool
    {
        return (bool) ($this->settings[self::SETTING_AUTO_AUDIT_SKIP] ?? false);
    }

    public function setAutoAuditSkip(bool $enabled): void
    {
        $this->settings = array_merge($this->settings ?? [], [self::SETTING_AUTO_AUDIT_SKIP => $enabled]);
        $this->save();
    }

    /**
     * Свои счета ОСВ у проверок автоаудита: номер проверки => счета, кто и когда задал.
     *
     * Проверки нет в списке, значит она берёт общий счёт (AutoAuditRunner::RULES). Так у
     * всех фирм, пока им ничего не задали, и поэтому настройка ничего не меняет молча.
     *
     * @return array<int, array{accounts: string[], by: ?string, at: ?string}>
     */
    public function autoAuditAccounts(): array
    {
        $saved = $this->settings[self::SETTING_AUTO_AUDIT_ACCOUNTS] ?? [];
        $rules = [];

        foreach (is_array($saved) ? $saved : [] as $rule => $entry) {
            $accounts = array_values(array_filter(array_map('strval', $entry['accounts'] ?? [])));

            if ($accounts) {
                $rules[(int) $rule] = [
                    'accounts' => $accounts,
                    'by'       => $entry['by'] ?? null,
                    'at'       => $entry['at'] ?? null,
                ];
            }
        }

        return $rules;
    }

    /**
     * Задать проверке свои счета; null или пустой список возвращает общий счёт.
     *
     * Меняем только свою проверку: остальные ключи settings и счета других проверок
     * остаются как были.
     *
     * @param string[]|null $accounts
     */
    public function setAutoAuditAccounts(int $rule, ?array $accounts, ?string $by): void
    {
        $saved = $this->settings[self::SETTING_AUTO_AUDIT_ACCOUNTS] ?? [];
        $saved = is_array($saved) ? $saved : [];

        if ($accounts) {
            $saved[(string) $rule] = [
                'accounts' => array_values($accounts),
                'by'       => $by,
                'at'       => now()->toDateString(),
            ];
        } else {
            unset($saved[(string) $rule]);
        }

        $this->settings = array_merge($this->settings ?? [], [self::SETTING_AUTO_AUDIT_ACCOUNTS => $saved]);
        $this->save();
    }

    /**
     * Выключенные в фирме проверки: номер => кто и когда выключил.
     *
     * Нет в списке, значит проверка идёт. Так у всех фирм, пока им ничего не выключали.
     *
     * @return array<int, array{by: ?string, at: ?string}>
     */
    public function autoAuditOff(): array
    {
        $saved = $this->settings[self::SETTING_AUTO_AUDIT_OFF] ?? [];
        $rules = [];

        foreach (is_array($saved) ? $saved : [] as $rule => $entry) {
            $rules[(int) $rule] = ['by' => $entry['by'] ?? null, 'at' => $entry['at'] ?? null];
        }

        return $rules;
    }

    /** Включить или выключить проверку в фирме. Остальные ключи settings не трогаем. */
    public function setAutoAuditRuleEnabled(int $rule, bool $enabled, ?string $by): void
    {
        $saved = $this->settings[self::SETTING_AUTO_AUDIT_OFF] ?? [];
        $saved = is_array($saved) ? $saved : [];

        if ($enabled) {
            unset($saved[(string) $rule]);
        } else {
            $saved[(string) $rule] = ['by' => $by, 'at' => now()->toDateString()];
        }

        $this->settings = array_merge($this->settings ?? [], [self::SETTING_AUTO_AUDIT_OFF => $saved]);
        $this->save();
    }

    /**
     * Фирмы ночного прогона, по порядку номера. Образец и приостановленные не берём, даже
     * с флагом: в образце работы нет, приостановленную никто не смотрит.
     *
     * Флаг отбираем в PHP, а не запросом к JSON: фирм единицы, а запрос к полю settings
     * пишется в MySQL (тесты) и PostgreSQL (бой) по-разному.
     *
     * @return Collection<int, self>
     */
    public static function forNightlyAutoAudit(): Collection
    {
        return self::whereNotIn('status', [self::STATUS_TEMPLATE, self::STATUS_SUSPENDED])
            ->orderBy('id')
            ->get()
            ->filter(fn (self $tenant) => $tenant->autoAuditNightly() && !$tenant->isTemplate())
            ->values();
    }

    /** Образец, из которого новые аккаунты получают стартовый набор. */
    public function isTemplate(): bool
    {
        return (bool) $this->is_template;
    }

    /** Аккаунт-образец. Он один; если их окажется больше — это ошибка данных. */
    public function scopeTemplate($query)
    {
        return $query->where('is_template', true);
    }

    /** Живые аккаунты фирм — всё, кроме образца. */
    public function scopeReal($query)
    {
        return $query->where('is_template', false);
    }

    /** Доступ закрыт: не заплатили или нарушение. Данные при этом остаются на месте. */
    public function isSuspended(): bool
    {
        return $this->status === self::STATUS_SUSPENDED;
    }
}

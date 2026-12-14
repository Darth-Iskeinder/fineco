<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;

/**
 * Открыть или закрыть страницу «Закрытие месяца» руководителю фирмы, а вслед за ним главбухам.
 *
 * Без --on и --off только показывает, как сейчас: случайный запуск ничего не трогает.
 * Вендору, зашедшему в фирму, страница видна всегда, флаг его не касается.
 */
class MonthClosingAccess extends Command
{
    protected $signature = 'month-closing:access
        {--tenant= : Фирма (id)}
        {--on : Открыть страницу руководителю}
        {--off : Закрыть страницу руководителю}
        {--taxes-on : Показывать строку «Налоги и отчетность»}
        {--taxes-off : Скрыть строку «Налоги и отчетность»}
        {--chiefs-on : Открыть страницу главбухам (каждый видит своих клиентов)}
        {--chiefs-off : Закрыть страницу главбухам}';

    protected $description = 'Показать или поменять, видит ли руководитель фирмы «Закрытие месяца»';

    public function handle(): int
    {
        $id = (int) $this->option('tenant');

        if (!$id) {
            $this->error('Укажите фирму: --tenant=1');

            return self::FAILURE;
        }

        if ($this->option('on') && $this->option('off')) {
            $this->error('Выберите что-то одно: --on или --off');

            return self::FAILURE;
        }

        if ($this->option('taxes-on') && $this->option('taxes-off')) {
            $this->error('Выберите что-то одно: --taxes-on или --taxes-off');

            return self::FAILURE;
        }

        if ($this->option('chiefs-on') && $this->option('chiefs-off')) {
            $this->error('Выберите что-то одно: --chiefs-on или --chiefs-off');

            return self::FAILURE;
        }

        $tenant = Tenant::find($id);

        if (!$tenant) {
            $this->error("Фирмы {$id} нет");

            return self::FAILURE;
        }

        if ($this->option('on') || $this->option('off')) {
            $tenant->setMonthClosingEnabled((bool) $this->option('on'));
        }

        if ($this->option('taxes-on') || $this->option('taxes-off')) {
            $tenant->setMonthClosingTaxesEnabled((bool) $this->option('taxes-on'));
        }

        if ($this->option('chiefs-on') || $this->option('chiefs-off')) {
            $tenant->setMonthClosingChiefsEnabled((bool) $this->option('chiefs-on'));
        }

        $this->line(sprintf(
            'Фирма %d «%s»: «Закрытие месяца» руководителю %s, главбухам %s, строка «Налоги и отчетность» %s',
            $tenant->id,
            $tenant->name,
            $tenant->monthClosingEnabled() ? 'открыто' : 'закрыто',
            $tenant->monthClosingChiefsEnabled() ? 'открыто' : 'закрыто',
            $tenant->monthClosingTaxesEnabled() ? 'показана' : 'скрыта',
        ));

        // Флаг главбухов стоит, но руководителю страница закрыта: главбухи её не увидят.
        if (($tenant->settings[Tenant::SETTING_MONTH_CLOSING_CHIEFS] ?? false) && !$tenant->monthClosingEnabled()) {
            $this->warn('Главбухи увидят страницу, только когда её откроют руководителю (--on).');
        }

        return self::SUCCESS;
    }
}

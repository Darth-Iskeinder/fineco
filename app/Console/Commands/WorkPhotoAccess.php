<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;

/**
 * Открыть или закрыть «Фото рабочего дня» сотрудникам фирмы.
 *
 * Без --on и --off только показывает, как сейчас: случайный запуск ничего не трогает.
 * Вендору, зашедшему в фирму, страница видна всегда, флаг его не касается.
 */
class WorkPhotoAccess extends Command
{
    protected $signature = 'work-photo:access
        {--tenant= : Фирма (id)}
        {--on : Открыть страницу сотрудникам}
        {--off : Закрыть страницу сотрудникам}';

    protected $description = 'Показать или поменять, видят ли сотрудники фирмы «Фото рабочего дня»';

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

        $tenant = Tenant::find($id);

        if (!$tenant) {
            $this->error("Фирмы {$id} нет");

            return self::FAILURE;
        }

        if ($this->option('on') || $this->option('off')) {
            $tenant->setWorkPhotoEnabled((bool) $this->option('on'));
        }

        $this->line(sprintf(
            'Фирма %d «%s»: «Фото рабочего дня» сотрудникам %s',
            $tenant->id,
            $tenant->name,
            $tenant->workPhotoEnabled() ? 'открыто' : 'закрыто',
        ));

        return self::SUCCESS;
    }
}

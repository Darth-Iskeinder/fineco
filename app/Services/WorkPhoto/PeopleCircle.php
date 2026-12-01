<?php

namespace App\Services\WorkPhoto;

use App\Models\Client;
use App\Models\Employee;
use App\Models\Estimate;
use App\Models\EstimateItem;

/**
 * Чьи дни человек видит на «Фото рабочего дня» (этап 5, 01.12.2026).
 *
 *  - вендор, руководитель, админ: вся фирма;
 *  - главбух: он сам и исполнители по сметам его клиентов, как «команда на моих клиентах»
 *    в Микромире. День такого человека виден целиком, с работой по чужим клиентам: тайных
 *    экранов нет, главбух видит то же, что человек о себе (решено 28.11.2026);
 *  - остальные: только себя.
 */
class PeopleCircle
{
    /** @return int[]|null null значит вся фирма */
    public static function of(Employee $viewer, bool $vendor): ?array
    {
        $role = $viewer->role;

        if ($vendor || $role?->isManager() || $role?->isAdmin()) {
            return null;
        }

        if ($role?->isHeadAccountant()) {
            // Одним запросом: подзапросы на клиентов и сметы
            $team = EstimateItem::whereIn('estimate_id', Estimate::whereIn('client_id',
                Client::where('responsible_employee_id', $viewer->id)->select('id'))->select('id'))
                ->whereNotNull('assignee_id')
                ->distinct()
                ->pluck('assignee_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            return array_values(array_unique([(int) $viewer->id, ...$team]));
        }

        return [(int) $viewer->id];
    }

    /** Видит ли человек кого-то кроме себя: тогда у него есть экран команды. */
    public static function hasTeam(?array $circle): bool
    {
        return $circle === null || count($circle) > 1;
    }

    public static function includes(?array $circle, int $employeeId): bool
    {
        return $circle === null || in_array($employeeId, $circle, true);
    }
}

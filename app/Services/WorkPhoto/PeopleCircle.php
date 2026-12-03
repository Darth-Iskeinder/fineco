<?php

namespace App\Services\WorkPhoto;

use App\Models\Client;
use App\Models\Employee;
use App\Models\Estimate;
use App\Models\EstimateItem;
use App\Models\Role;

/**
 * Чьи дни человек видит на «Фото рабочего дня» (этап 5, 01.12.2026).
 *
 *  - вендор, руководитель, админ: вся фирма;
 *  - главбух: он сам и исполнители живых позиций в сметах его клиентов. День такого
 *    человека виден целиком, с работой по чужим клиентам: тайных экранов нет, главбух видит
 *    то же, что человек о себе (решено 28.11.2026).
 *    С 03.12.2026 только живые позиции (не закрыта, клиент активен) и без других главбухов,
 *    руководителей и админов. Повод: у Азизы (Fineco) в команде были двое с закрытыми
 *    позициями и главбух Карина с зарплатой одного её клиента: у Карины своя команда, и её
 *    день коллеге не показываем. Только эта страница, Микромир считает команду по-своему;
 *  - остальные: только себя.
 */
class PeopleCircle
{
    /** Эти роли ведут свою команду или всю фирму: в чужую команду главбуха не входят. */
    private const NOT_TEAM_ROLES = [Role::HEAD_ACCOUNTANT, Role::MANAGER, Role::ADMIN];

    /** @return int[]|null null значит вся фирма */
    public static function of(Employee $viewer, bool $vendor): ?array
    {
        $role = $viewer->role;

        if ($vendor || $role?->isManager() || $role?->isAdmin()) {
            return null;
        }

        if ($role?->isHeadAccountant()) {
            // Одним запросом: подзапросы на клиентов, сметы и роли
            $clients = Client::active()->where('responsible_employee_id', $viewer->id)->select('id');
            // Уволенных не отсекаем: их прошлые дни команды остаются видны, как раньше.
            $leaders = Employee::withTrashed()->whereHas('role', fn ($q) => $q->whereIn('name', self::NOT_TEAM_ROLES))->select('id');

            $team = EstimateItem::whereIn('estimate_id', Estimate::whereIn('client_id', $clients)->select('id'))
                ->whereNotNull('assignee_id')
                // Закрытая позиция ещё даёт задачи до своей даты (обычно конец месяца закрытия).
                ->where(fn ($q) => $q->whereNull('tasks_end_at')->orWhereDate('tasks_end_at', '>=', now()->toDateString()))
                ->whereNotIn('assignee_id', $leaders)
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

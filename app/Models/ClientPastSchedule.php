<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Прежний срок БП у клиента: действовал до valid_to включительно.
 *
 * Пишет ClientScheduleOverride::save при смене срока, читает Service::duesForClient.
 * from_catalog значит, что клиент тогда шёл по каталогу: сроки берутся из истории
 * каталога, а записанный здесь срок остаётся для справки.
 */
class ClientPastSchedule extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'client_id',
        'service_id',
        'periodicity',
        'start_month',
        'start_day',
        'valid_to',
        'changed_by',
        'from_catalog',
    ];

    protected $casts = [
        'start_month' => 'array',
        'start_day'   => 'array',
        'valid_to'    => 'immutable_date',
        'from_catalog' => 'boolean',
    ];

    /** @return array{periodicity: ?string, months: int[], days: int[]} */
    public function resolved(): array
    {
        return Service::resolveScheduleRaw(
            $this->only(['periodicity', 'start_month', 'start_day']), null, null, null,
        );
    }
}

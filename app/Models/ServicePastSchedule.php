<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Прежний срок БП в каталоге: действовал до valid_to включительно.
 * Пишет сама модель Service при смене срока, читает Service::duesForClient.
 */
class ServicePastSchedule extends Model
{
    use BelongsToTenant;

    protected $fillable = ['service_id', 'periodicity', 'start_month', 'start_day', 'valid_to', 'changed_by'];

    protected $casts = [
        'start_month' => 'array',
        'start_day'   => 'array',
        'valid_to'    => 'immutable_date',
    ];

    /** @return array{periodicity: ?string, months: int[], days: int[]} */
    public function resolved(): array
    {
        return Service::resolveScheduleRaw(
            $this->only(['periodicity', 'start_month', 'start_day']), null, null, null,
        );
    }
}

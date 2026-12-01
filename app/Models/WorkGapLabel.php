<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Подпись пробела на «Фото рабочего дня» (этап 4): чем человек был занят, пока таймер не шёл.
 *
 * Подписи кнопками, свободного текста нет (решено 27.11.2026). Обед в норму не идёт, всё
 * остальное это «Прочая работа» и идёт в долю нормы вместе с таймером.
 */
class WorkGapLabel extends Model
{
    use BelongsToTenant;

    public const LUNCH = 'lunch';

    /** Кнопки в порядке показа. */
    public const LABELS = [
        self::LUNCH => 'Обед',
        'calls'     => 'Звонки и переписка',
        'meeting'   => 'Совещание',
        'waiting'   => 'Ждал документы',
        'other'     => 'Другое',
    ];

    /** Цвет на полосе: обед светлее, прочая работа серая. */
    public const LUNCH_COLOR = '#CBD5E1';

    public const OTHER_COLOR = '#64748B';

    protected $fillable = ['employee_id', 'started_at', 'ended_at', 'label'];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at'   => 'datetime',
    ];

    public static function isLunch(string $label): bool
    {
        return $label === self::LUNCH;
    }
}

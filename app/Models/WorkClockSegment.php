<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Один отрезок работы по таймеру: кто, над какой задачей, с какого момента и до какого.
 *
 * Пишется сам при сохранении задачи (HasWorkClock), когда к её накопленному времени
 * прибавились секунды. Кнопки и команды про отрезки не знают. Читать будет «Фото
 * рабочего дня»; пока таблицу только копим.
 *
 * Сумма отрезков задачи (без reset_at) равна её paused_seconds, если задачу начали после
 * выкатки. Сверка: buhtasks:check-clock-segments.
 */
class WorkClockSegment extends Model
{
    use BelongsToTenant;

    public const TYPE_PLANNED = 'planned';
    public const TYPE_ADHOC   = 'adhoc';

    /** Таймер остановила ночная команда: человек забыл нажать паузу. */
    public const END_AUTO_STOP = 'auto_stop';

    protected $fillable = [
        'employee_id', 'task_type', 'task_id', 'client_id',
        'started_at', 'ended_at', 'seconds', 'end_reason', 'reset_at',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at'   => 'datetime',
        'reset_at'   => 'datetime',
        'seconds'    => 'integer',
    ];

    /**
     * Смотрит, что изменилось в только что сохранённой задаче, и пишет отрезок.
     *
     * Отрезок есть, когда задача шла (была running с resumed_at) и её накопленное время
     * выросло: начало = прежний resumed_at, длина = прибавка. Время сбросили в ноль
     * (кнопка «Сбросить», возврат аудитором): прежние отрезки не удаляем, человек это время
     * правда работал, а помечаем reset_at.
     *
     * Сбой записи не должен ломать таймер: работа идёт в своей точке сохранения, ошибка
     * уходит в журнал, а пауза или закрытие задачи проходят как раньше.
     */
    public static function recordFrom(BuhTaskLog|BuhAdhocTask $task): void
    {
        if (!config('app.work_clock_segments', true)) {
            return;
        }

        $before = (int) $task->getOriginal('paused_seconds');
        $after  = (int) $task->paused_seconds;

        $wasRunning = $task->getOriginal('status') === 'running';
        $resumed    = $task->getOriginal('resumed_at');

        $grew  = $wasRunning && $resumed && $after > $before;
        $reset = $before > 0 && $after === 0;

        if (!$grew && !$reset) {
            return;
        }

        $type = $task instanceof BuhTaskLog ? self::TYPE_PLANNED : self::TYPE_ADHOC;

        try {
            DB::transaction(function () use ($task, $type, $grew, $before, $after, $resumed) {
                if ($grew) {
                    $started = $resumed->copy();

                    (new self())->forceFill([
                        'tenant_id'   => $task->tenant_id,
                        'employee_id' => $task->getOriginal('employee_id') ?? $task->employee_id,
                        'task_type'   => $type,
                        'task_id'     => $task->getKey(),
                        'client_id'   => $task->client_id,
                        'started_at'  => $started,
                        'ended_at'    => $started->copy()->addSeconds($after - $before),
                        'seconds'     => $after - $before,
                        'end_reason'  => self::endReason($task),
                    ])->save();

                    return;
                }

                self::acrossTenants()
                    ->where('tenant_id', $task->tenant_id)
                    ->where('task_type', $type)
                    ->where('task_id', $task->getKey())
                    ->whereNull('reset_at')
                    ->update(['reset_at' => now()]);
            });
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function endReason(BuhTaskLog|BuhAdhocTask $task): string
    {
        if ($task->status === 'paused' && $task->clockStoppedBySystem) {
            return self::END_AUTO_STOP;
        }

        return (string) $task->status; // paused | completed | review | handed
    }
}

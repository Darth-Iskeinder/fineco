<?php

namespace App\Console\Commands;

use App\Models\BuhAdhocTask;
use App\Models\BuhTaskLog;
use App\Models\Tenant;
use App\Models\WorkClockSegment;
use App\Support\TenantContext;
use Illuminate\Console\Command;

/**
 * Сверка отрезков таймера с временем задач. Ничего не меняет.
 *
 * У задачи, которую начали после выкатки записи, сумма отрезков (без сброшенных) должна
 * совпасть с paused_seconds секунда в секунду. Задача, по которой время шло и до выкатки,
 * даёт сумму меньше: это не ошибка, а «до начала записи», её считаем отдельно.
 * Всё остальное (больше, чем у задачи, или меньше у новой задачи) печатаем списком.
 */
class CheckClockSegments extends Command
{
    protected $signature = 'buhtasks:check-clock-segments
                            {--tenant= : Только одна фирма (id); по умолчанию все}';

    protected $description = 'Сверить отрезки таймера («Фото рабочего дня») с временем задач, только показывает';

    public function handle(): int
    {
        $tenants = Tenant::real()
            ->when($this->option('tenant'), fn ($q) => $q->whereKey((int) $this->option('tenant')))
            ->orderBy('id')
            ->get();

        $bad = 0;
        foreach ($tenants as $tenant) {
            $bad += TenantContext::for($tenant, fn () => $this->checkTenant($tenant));
        }

        return $bad === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function checkTenant(Tenant $tenant): int
    {
        $firstAt = WorkClockSegment::min('started_at');
        if (!$firstAt) {
            $this->line("[{$tenant->name}] отрезков пока нет");

            return 0;
        }

        $ok = $before = 0;
        $bad = [];

        foreach ([WorkClockSegment::TYPE_PLANNED => BuhTaskLog::class, WorkClockSegment::TYPE_ADHOC => BuhAdhocTask::class] as $type => $model) {
            $sums = WorkClockSegment::where('task_type', $type)
                ->whereNull('reset_at')
                ->groupBy('task_id')
                ->selectRaw('task_id, sum(seconds) as seconds')
                ->pluck('seconds', 'task_id');

            foreach ($sums->keys()->chunk(500) as $ids) {
                $tasks = $model::whereIn('id', $ids->all())->get(['id', 'paused_seconds', 'started_at']);

                foreach ($tasks as $task) {
                    $sum   = (int) $sums[$task->id];
                    $total = (int) $task->paused_seconds;

                    if ($sum === $total) {
                        $ok++;
                    } elseif ($sum < $total && $task->started_at && $task->started_at->lessThan($firstAt)) {
                        $before++;
                    } else {
                        $bad[] = sprintf('  %s #%d: отрезки %d с, у задачи %d с', $type === WorkClockSegment::TYPE_PLANNED ? 'плановая' : 'внеплановая', $task->id, $sum, $total);
                    }
                }
            }
        }

        $this->line(sprintf('[%s] совпало: %d, начаты до записи: %d, расхождений: %d', $tenant->name, $ok, $before, count($bad)));
        foreach ($bad as $line) {
            $this->line($line);
        }

        return count($bad);
    }
}

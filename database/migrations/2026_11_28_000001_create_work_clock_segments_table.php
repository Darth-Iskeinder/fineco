<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Отрезки работы по таймеру (28.11.2026), основа «Фото рабочего дня».
 *
 * До этого у задачи хранилась только сумма (paused_seconds), и разложить время по дням было
 * нельзя. Теперь каждый «Старт → Пауза / Завершить / передача / ночная остановка» пишется
 * отдельной строкой. Пишет HasWorkClock при сохранении задачи. Прошлое не восстанавливаем.
 * Только добавление таблицы, старые данные не трогаются.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_clock_segments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('employee_id');
            $table->string('task_type', 10); // planned | adhoc
            $table->unsignedBigInteger('task_id');
            $table->unsignedBigInteger('client_id')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('ended_at');
            $table->unsignedInteger('seconds');
            $table->string('end_reason', 20); // paused | auto_stop | completed | review | handed
            $table->timestamp('reset_at')->nullable(); // время задачи потом сбросили в ноль
            $table->timestamps();

            $table->index(['tenant_id', 'employee_id', 'started_at']);
            $table->index(['task_type', 'task_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_clock_segments');
    }
};

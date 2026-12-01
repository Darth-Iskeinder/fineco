<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Подписи пробелов на «Фото рабочего дня» (этап 4, 01.12.2026): человек отмечает, чем был
 * занят, пока таймер не шёл (обед, звонки, совещание, ждал документы, другое).
 *
 * Хранится промежуток, а не ссылка на пробел: пробелы вычисляются из отрезков и могут
 * сдвинуться. В счёт идёт пересечение подписи с настоящим пробелом.
 * Только добавление таблицы, старые данные не трогаются.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_gap_labels', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('employee_id');
            $table->timestamp('started_at');
            $table->timestamp('ended_at');
            $table->string('label', 20); // lunch | calls | meeting | waiting | other
            $table->timestamps();

            $table->index(['tenant_id', 'employee_id', 'started_at']);
            $table->index(['tenant_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_gap_labels');
    }
};

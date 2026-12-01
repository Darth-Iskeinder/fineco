<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Индекс «фирма + начало» для экрана команды в «Фото рабочего дня» (01.12.2026).
 *
 * Прежний индекс (фирма, сотрудник, начало) хорош для дня одного человека. День всей фирмы
 * по нему перебирал бы все отрезки фирмы за всё время, а это около 50 тысяч строк в год.
 * Только добавление индекса, данные не трогаются.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_clock_segments', function (Blueprint $table) {
            $table->index(['tenant_id', 'started_at'], 'work_clock_segments_tenant_started_index');
        });
    }

    public function down(): void
    {
        Schema::table('work_clock_segments', function (Blueprint $table) {
            $table->dropIndex('work_clock_segments_tenant_started_index');
        });
    }
};

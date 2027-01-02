<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Прежние сроки БП у клиента (02.01.2027).
 *
 * Список задач каждый раз считается заново, назад на полгода. Пока помнили только
 * сегодняшний срок, переход с квартала на месяц задним числом выдавал просрочку за
 * месяцы, которых по старому сроку не было (Полезный туризм, 01.01.2027).
 *
 * Строка значит «до valid_to включительно действовал этот срок». Нынешний срок лежит,
 * где и лежал: в client_service_schedules или в каталоге. Строк нет: всё как раньше.
 * Только добавление таблицы, старые данные не трогаются.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_past_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->string('periodicity')->nullable();
            $table->json('start_month')->nullable();
            $table->json('start_day')->nullable();
            $table->date('valid_to');
            $table->foreignId('changed_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamps();

            $table->unique(['client_id', 'service_id', 'valid_to'], 'client_past_schedules_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_past_schedules');
    }
};

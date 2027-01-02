<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Прежние сроки БП в каталоге (02.01.2027), то же правило, что у срока клиента:
 * смена срока работает со следующего месяца, прошлое не меняется.
 *
 * from_catalog у клиента: «до этой даты клиент шёл по каталогу». Тогда его прошлое
 * берётся из прежних сроков каталога, а не из одного снимка.
 * Только добавление, старые данные не трогаются.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_past_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->string('periodicity')->nullable();
            $table->json('start_month')->nullable();
            $table->json('start_day')->nullable();
            $table->date('valid_to');
            $table->foreignId('changed_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamps();

            $table->unique(['service_id', 'valid_to'], 'service_past_schedules_unique');
        });

        Schema::table('client_past_schedules', function (Blueprint $table) {
            $table->boolean('from_catalog')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('client_past_schedules', function (Blueprint $table) {
            $table->dropColumn('from_catalog');
        });

        Schema::dropIfExists('service_past_schedules');
    }
};

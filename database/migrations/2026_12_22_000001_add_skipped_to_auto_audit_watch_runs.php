<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Сколько клиентов прогон не проверял, потому что у них ничего не поменялось (22.12.2026).
 *
 * Раньше журнал наблюдения только считал, кого можно было бы пропустить. Теперь у фирм с
 * флагом autoaudit:access --skip-on прогон действительно их пропускает, и по журналу
 * должно быть видно, какая ночь шла с пропуском, а какая целиком. 0 значит проверены все.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auto_audit_watch_runs', function (Blueprint $table) {
            $table->unsignedInteger('skipped')->default(0)->after('alarms_by_month');
        });
    }

    public function down(): void
    {
        Schema::table('auto_audit_watch_runs', function (Blueprint $table) {
            $table->dropColumn('skipped');
        });
    }
};

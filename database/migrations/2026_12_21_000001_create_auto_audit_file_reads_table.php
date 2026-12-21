<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Запомненный разбор файлов автоаудита (FileReadCache, 21.12.2026).
 *
 * Одна строка = один файл, прочитанный на одно число одной версией читалок. Ключ: отпечаток
 * содержимого (sha256; имя и размер файла в него не входят), расширение, сторона и поле. Ночь берёт отсюда готовый ответ, а не разбирает
 * файл заново. Вердикты здесь не хранятся: удалить таблицу целиком безопасно, файлы просто
 * разберутся заново.
 *
 * result хранится текстом, а не json: json-колонка в базе переписывает числа по-своему, а
 * ответ должен вернуться один в один.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auto_audit_file_reads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            // sha256 в шестнадцатеричном виде.
            $table->char('read_key', 64);
            $table->char('version', 64);
            $table->mediumText('result');
            $table->timestamp('created_at')->nullable();

            // По нему прогон загружает записи фирмы с текущей версией и не даёт дублей.
            $table->unique(['tenant_id', 'version', 'read_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auto_audit_file_reads');
    }
};

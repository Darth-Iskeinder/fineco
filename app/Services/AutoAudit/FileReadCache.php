<?php

namespace App\Services\AutoAudit;

use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;
use Throwable;

/**
 * Запомненный разбор файлов: один и тот же файл ночью не разбирается заново (21.12.2026).
 *
 * Раньше каждую ночь каждый файл всех лет разбирался с нуля, и это была главная статья
 * времени прогона (Fineco 93 с, КЛВ 99 с на 20.12.2026). Ответ читалки зависит только от
 * содержимого файла, его расширения, того, что спросили (сторона и поле), и кода читалок.
 * Всё это и есть ключ записи:
 *  - отпечаток содержимого (sha256): заменили файл, хоть одну цифру, ключ другой. Имя,
 *    размер и дата файла в ключ не входят. sha256, а не sha1: для sha1 известен способ
 *    нарочно сделать два разных файла с одним отпечатком, для sha256 нет;
 *  - версия (version()): код автоаудита, версии библиотек и PHP. Поправили читалку или
 *    обновили библиотеку, и все записи разом не подходят, файлы читаются заново.
 *
 * Сверка ИНН с карточкой, период по задаче, пары и вердикт сюда не входят: они зависят от
 * клиента и задачи и считаются каждую ночь, как раньше.
 *
 * Не запоминаем:
 *  - «файл не открылся» и «нет на диске»: это бывает и случайным сбоем;
 *  - разбор, при котором угадывание чужой формы споткнулось (тоже может быть сбоем);
 *  - файл, который поменялся, пока его читали;
 *  - ответ, который не восстанавливается из записи один в один.
 *
 * Раз в неделю ночной прогон разбирает всё заново и сравнивает с записями (режим сверки):
 * расхождение уходит в журнал сбоев, а разошедшаяся запись удаляется.
 *
 * Записи разделены по фирмам. Пробный прогон берёт записи, но не пишет. Нет таблицы
 * (выкатили без миграции) или выключено в config/app.php: работает как раньше.
 */
class FileReadCache
{
    public const TABLE = 'auto_audit_file_reads';

    /** Меняется, если поменялся сам вид записи (toArray). */
    private const FORMAT = 2;

    private static ?string $version = null;

    private static ?bool $tableExists = null;

    /** Записи текущей фирмы с текущей версией: ключ => JSON. Загружаются один раз на прогон. */
    private ?array $stored = null;

    private ?int $storedTenant = null;

    /** Путь => отпечаток, чтобы файл с несколькими числами хешировать один раз. */
    private array $hashes = [];

    private bool $persist = true;

    private bool $verify = false;

    /** Итог сверки: сколько совпало, сколько не было в таблице, расхождения. */
    private array $verified = ['same' => 0, 'absent' => 0, 'differ' => []];

    /**
     * Начало прогона: забыть отпечатки (файлы могли поменяться) и записи прошлой фирмы.
     *
     * @param bool $persist писать новые разборы в таблицу (пробный прогон не пишет)
     * @param bool $verify  разбирать каждый файл заново и сравнивать с запомненным
     */
    public function reset(bool $persist = true, bool $verify = false): void
    {
        $this->stored   = null;
        $this->hashes   = [];
        $this->persist  = $persist;
        $this->verify   = $verify;
        $this->verified = ['same' => 0, 'absent' => 0, 'differ' => []];
    }

    /**
     * Разбор файла: из таблицы, если этот файл этой версией уже разбирали, иначе $parse.
     *
     * @param callable(): array{0: DocumentValue, 1: bool} $parse разбор и можно ли его запомнить
     * @param string $label как назвать файл в отчёте сверки
     */
    public function remember(string $side, string $field, string $path, string $label, callable $parse): DocumentValue
    {
        if (!$this->enabled()) {
            return $parse()[0];
        }

        $hash = $this->hashes[$path] ??= (string) hash_file('sha256', $path);
        $key  = hash('sha256', implode('|', [$hash, strtolower(pathinfo($path, PATHINFO_EXTENSION)), $side, $field]));
        $json = $this->stored()[$key] ?? null;

        if ($json !== null && !$this->verify) {
            $cached = $this->restore($json);

            if ($cached !== null) {
                return $cached;
            }
        }

        [$value, $cacheable] = $parse();

        if ($this->verify && $json !== null) {
            $this->compare($key, $json, $value, "{$label} ({$side}:{$field})");

            return $value;
        }

        if ($this->verify) {
            $this->verified['absent']++;
        }

        // Файл поменялся, пока его читали: прочитано уже не то, что под этим отпечатком.
        if ($cacheable && $this->persist && $value->status !== DocumentValue::UNREADABLE && hash_file('sha256', $path) === $hash) {
            $this->store($key, $value);
        }

        return $value;
    }

    /** Итог режима сверки. */
    public function verified(): array
    {
        return $this->verified;
    }

    /**
     * Удалить записи, которые сверка нашла неверными: следующий прогон разберёт эти файлы
     * заново. Только при записывающем прогоне.
     */
    public function forgetDiffering(): void
    {
        $keys = array_column($this->verified['differ'], 'key');

        if (!$keys || !$this->persist || !$this->enabled()) {
            return;
        }

        DB::table(self::TABLE)
            ->where('tenant_id', TenantContext::id())
            ->where('version', self::version())
            ->whereIn('read_key', $keys)
            ->delete();
    }

    /**
     * Удалить записи старых версий текущей фирмы: после правки читалок они больше не
     * подойдут никогда. Только после настоящего прогона, пробный ничего не трогает.
     */
    public function prune(): void
    {
        if (!$this->enabled() || !$this->persist) {
            return;
        }

        DB::table(self::TABLE)
            ->where('tenant_id', TenantContext::id())
            ->where('version', '!=', self::version())
            ->delete();
    }

    /**
     * Версия читалок: код автоаудита (без экрана, вопросов, записи и наблюдения, как у
     * отпечатка наблюдения), установленные библиотеки (PhpSpreadsheet, разбор PDF) и PHP.
     * Лишний раз перечитать не страшно, пропустить правку нельзя.
     */
    public static function version(): string
    {
        $libraries = base_path('vendor/composer/installed.json');

        return self::$version ??= hash('sha256', implode('|', [
            self::FORMAT,
            AutoAuditWatch::codeHash(),
            is_readable($libraries) ? sha1_file($libraries) : 'no-libraries',
            PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
        ]));
    }

    private function enabled(): bool
    {
        return config('app.auto_audit_file_cache', true)
            && TenantContext::has()
            && (self::$tableExists ??= Schema::hasTable(self::TABLE));
    }

    private function stored(): array
    {
        if ($this->stored === null || $this->storedTenant !== TenantContext::id()) {
            $this->storedTenant = TenantContext::id();
            $this->stored       = DB::table(self::TABLE)
                ->where('tenant_id', $this->storedTenant)
                ->where('version', self::version())
                ->pluck('result', 'read_key')
                ->all();
        }

        return $this->stored;
    }

    private function store(string $key, DocumentValue $value): void
    {
        try {
            $json = json_encode($value->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            return;   // не кодируется (битые символы из PDF): просто не запоминаем
        }

        // Запоминаем, только если из записи вернётся ровно то же, что выдала читалка.
        if ($this->restore($json)?->toArray() !== $value->toArray()) {
            return;
        }

        try {
            DB::table(self::TABLE)->insertOrIgnore([
                'tenant_id'  => TenantContext::id(),
                'read_key'   => $key,
                'version'    => self::version(),
                'result'     => $json,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            // Не записалось: прогон от этого не страдает, файл разберут в следующий раз.
            report($e);

            return;
        }

        $this->stored[$key] = $json;
    }

    private function restore(string $json): ?DocumentValue
    {
        try {
            return DocumentValue::fromArray(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            return null;
        }
    }

    private function compare(string $key, string $json, DocumentValue $fresh, string $label): void
    {
        $cached = $this->restore($json);

        if ($cached !== null && $cached->toArray() === $fresh->toArray()) {
            $this->verified['same']++;

            return;
        }

        $this->verified['differ'][] = [
            'key'    => $key,
            'label'  => $label,
            'cached' => $cached ? self::brief($cached) : 'запись не читается',
            'fresh'  => self::brief($fresh),
        ];
    }

    /** «found 1 234,50, июль 2026» или «wrong_doc: причина». */
    private static function brief(DocumentValue $value): string
    {
        return $value->status
            . ($value->value !== null ? ' ' . number_format($value->value, 2, ',', ' ') : '')
            . ($value->period ? ', ' . $value->period->title() : '')
            . ($value->reason ? ': ' . $value->reason : '');
    }
}

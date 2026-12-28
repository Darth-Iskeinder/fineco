<?php

namespace App\Services\Dashboard;

use App\Models\BuhTaskLog;
use DateTimeInterface;

/**
 * Какая запись главная, когда у одного слота задачи (месяц, позиция сметы) их несколько.
 *
 * Так бывает после переназначения: прежний исполнитель закрыл задачу, а у нового осталась
 * своя запись на паузе. Правило одно на БухЗадачник и на общий обход задач (страница
 * руководителя, «Микромир») и на «Закрытие месяца», чтобы экраны не расходились.
 * 04.12.2026 разошлись: обход брал последнюю созданную запись, и выполненная задача считалась просроченной.
 *
 * Порядок: самый продвинутый статус, при равенстве закрытая раньше (настоящая работа, а не
 * повторное закрытие), затем меньший id. Сравнение по сырым полям, без Carbon: обход
 * проходит тысячи записей на слабом процессоре боя.
 */
final class SlotLog
{
    public const STATUS_RANK = [
        'completed' => 5,
        'review'    => 4,
        'rework'    => 3,
        'running'   => 2,
        'paused'    => 2,
        'pending'   => 1,
    ];

    /** $a главнее $b. */
    public static function better(BuhTaskLog $a, BuhTaskLog $b): bool
    {
        return self::betterRow($a->getAttributes(), $b->getAttributes());
    }

    /** То же для строк без модели («Закрытие месяца»): нужны id, status и completed_at. */
    public static function betterRow(array $ra, array $rb): bool
    {
        $rank = (self::STATUS_RANK[$rb['status'] ?? ''] ?? 0) <=> (self::STATUS_RANK[$ra['status'] ?? ''] ?? 0);
        if ($rank !== 0) {
            return $rank < 0;
        }

        // Пустая дата закрытия идёт после любой: строка «~» больше любой цифры
        $da = self::date($ra['completed_at'] ?? null);
        $db = self::date($rb['completed_at'] ?? null);
        if ($da !== $db) {
            return $da < $db;
        }

        return (int) ($ra['id'] ?? 0) < (int) ($rb['id'] ?? 0);
    }

    private static function date(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return $value === null || $value === '' ? '~' : substr((string) $value, 0, 19);
    }
}

<?php

namespace App\Services\WorkPhoto;

use Carbon\CarbonImmutable;

/**
 * Норма рабочего времени для «Фото рабочего дня» (этап 3а, 01.12.2026).
 *
 * Договорились так:
 *  - 8 часов в будни, пн–пт. Суббота и воскресенье без нормы: работа в выходной засчитывается
 *    в «Записано», но норму не поднимает;
 *  - праздников в системе нет, пока они считаются будними днями;
 *  - сегодня норма растёт вместе с рабочим днём: с 9:00 до 18:00 равномерно до 8 часов. Так
 *    в обед доля не прыгает и не надо гадать, когда у фирмы перерыв;
 *  - будущие дни и дни до начала записи (DayPhoto::FIRST_DAY) без нормы: сравнивать не с чем;
 *  - до дня, когда человека завели в системе, и с дня увольнения нормы нет (этап 3б): иначе
 *    новичок с середины месяца выглядел бы недорабатывающим.
 */
class WorkNorm
{
    public const DAY_SECONDS = 8 * 3600;

    private const FROM_HOUR = 9;

    private const TO_HOUR = 18;

    /**
     * С какой полуночи по какую (не включая) человек работает в фирме. Считается раз на
     * человека, дальше forDay сравнивает числа.
     *
     * @return array{0: int, 1: ?int}
     */
    public static function employment(object $employee): array
    {
        $day = fn ($at) => $at ? DayPhoto::dayStart(CarbonImmutable::parse($at))->getTimestamp() : null;

        return [$day($employee->created_at) ?? 0, $day($employee->deleted_at ?? null)];
    }

    /**
     * @param CarbonImmutable $dayStart полночь дня по Бишкеку
     * @param array|null      $employment из employment(): без него норма как у работающего
     */
    public static function forDay(CarbonImmutable $dayStart, CarbonImmutable $now, ?array $employment = null): int
    {
        if ($employment !== null && ($dayStart->getTimestamp() < $employment[0]
                || ($employment[1] !== null && $dayStart->getTimestamp() >= $employment[1]))) {
            return 0;
        }

        // Первый день записи как число: на месяце фирмы forDay зовут сотни раз
        static $first = null;
        $first ??= CarbonImmutable::parse(DayPhoto::FIRST_DAY, DayPhoto::TIMEZONE)->getTimestamp();

        if ($dayStart->getTimestamp() < $first || $dayStart->isWeekend()) {
            return 0;
        }

        $from = $dayStart->getTimestamp() + self::FROM_HOUR * 3600;
        $to   = $dayStart->getTimestamp() + self::TO_HOUR * 3600;
        $at   = $now->getTimestamp();

        if ($at >= $to) {
            return self::DAY_SECONDS;
        }

        return $at <= $from ? 0 : intdiv(self::DAY_SECONDS * ($at - $from), $to - $from);
    }

    /** Доля записанного от нормы в процентах; null, если нормы нет (выходной, утро). */
    public static function percent(int $recorded, int $norm): ?int
    {
        return $norm > 0 ? (int) round($recorded / $norm * 100) : null;
    }
}

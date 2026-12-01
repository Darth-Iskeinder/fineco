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
 *  - будущие дни и дни до начала записи (DayPhoto::FIRST_DAY) без нормы: сравнивать не с чем.
 */
class WorkNorm
{
    public const DAY_SECONDS = 8 * 3600;

    private const FROM_HOUR = 9;

    private const TO_HOUR = 18;

    /** @param CarbonImmutable $dayStart полночь дня по Бишкеку */
    public static function forDay(CarbonImmutable $dayStart, CarbonImmutable $now): int
    {
        if ($dayStart->isWeekend() || $dayStart->lt(CarbonImmutable::parse(DayPhoto::FIRST_DAY, DayPhoto::TIMEZONE))) {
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

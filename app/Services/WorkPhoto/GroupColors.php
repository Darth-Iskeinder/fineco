<?php

namespace App\Services\WorkPhoto;

/**
 * Цвет группы БП на «Фото рабочего дня».
 *
 * Группы у фирм одни и те же, шесть штук (проверено на бою 01.12.2026), поэтому цвет у каждой
 * постоянный: «Банк» синий в любой день и у любой фирмы. Буквы «ё» и «е», а также латинская
 * «c» в «1С» считаются одинаковыми: у Fineco «отчетность», у КЛВ «отчётность».
 *
 * Группа, которой нет в списке, получает запасной цвет по названию: ничего не ломается, просто
 * цвет не из основных. Цвета заданы прямо в стиле, а не классами Tailwind, чтобы новый цвет
 * не требовал сборки.
 */
class GroupColors
{
    public const NONE = 'Без группы';

    public const NONE_COLOR = '#94A3B8';

    private const KNOWN = [
        'сбор и первичка'      => '#1D4ED8',
        'банк, касса, платежи' => '#0F766E',
        'налоги и отчетность'  => '#C2410C',
        'зп, кадры, соцфонд'   => '#7C3AED',
        'закрытие 1с'          => '#15803D',
        'контроль и аудит'     => '#B45309',
    ];

    /** Запасные цвета для групп не из списка. Совпадения возможны, их снимает подпись цвета. */
    private const SPARE = ['#DB2777', '#0891B2', '#4D7C0F', '#9333EA', '#BE123C', '#0369A1', '#A16207', '#475569', '#065F46', '#6D28D9'];

    /** @var array<string, array{name: string, color: string}> */
    private static array $memo = [];

    /** @return array{name: string, color: string} */
    public static function for(?string $group): array
    {
        return self::$memo[(string) $group] ??= self::pick($group);
    }

    private static function pick(?string $group): array
    {
        $name = trim((string) $group);

        if ($name === '') {
            return ['name' => self::NONE, 'color' => self::NONE_COLOR];
        }

        $key = str_replace(['ё', 'c'], ['е', 'с'], mb_strtolower($name));

        return [
            'name'  => $name,
            'color' => self::KNOWN[$key] ?? self::SPARE[crc32($key) % count(self::SPARE)],
        ];
    }
}

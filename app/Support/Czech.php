<?php

namespace App\Support;

/**
 * Czech agreement after a number: 1 / 2–4 / 0 and 5+. The forms are given by
 * the caller, so it works for any noun or verb.
 *
 *     Czech::count(3, 'osoba', 'osoby', 'osob')                      // "3 osoby"
 *     Czech::form(3, 'čeká', 'čekají', 'čeká')                       // "čekají"
 */
final class Czech
{
    public static function form(int $number, string $one, string $few, string $many): string
    {
        return match (true) {
            $number === 1 => $one,
            $number >= 2 && $number <= 4 => $few,
            default => $many,
        };
    }

    public static function count(int $number, string $one, string $few, string $many): string
    {
        return $number.' '.self::form($number, $one, $few, $many);
    }

    /** "Právě čekají 3 osoby" */
    public static function waiting(int $number): string
    {
        return $number === 0
            ? 'Nikdo nečeká'
            : self::form($number, 'čeká', 'čekají', 'čeká').' '.self::count($number, 'osoba', 'osoby', 'osob');
    }

    /** Sentence for a confirmation dialog before waiting tickets are cancelled. */
    public static function cancelledTickets(int $number): string
    {
        return $number === 0
            ? 'Nikdo nečeká.'
            : 'Zruší se '.self::count($number, 'čekající lístek', 'čekající lístky', 'čekajících lístků').'.';
    }
}

<?php

namespace App\Support;

/**
 * Reasons offered in the confirmation dialog of an action that stops, cancels
 * or removes something. "Jiný důvod" lets people type their own; one of the
 * two is always required.
 */
final class Reasons
{
    public const int MAX_LENGTH = 500;

    public const array VISITOR_CANCEL = ['Změna plánů', 'Musím odejít', 'Nutně na toaletu', 'Nevolnost'];

    public const array CANCEL_TICKET = ['Na žádost návštěvníka', 'Chybně vydaný lístek', 'Návštěvník odešel', 'Nevolnost návštěvníka'];

    public const array NO_SHOW = ['Nedostavil se k přepážce', 'Odešel z budovy', 'Nereagoval na vyzvání'];

    public const array PAUSE_RUN = ['Přestávka na oběd', 'Technická závada', 'Nedostatek obsluhy', 'Mimořádná událost'];

    public const array CLOSE_RUN = ['Konec provozní doby', 'Technická závada', 'Nedostupná obsluha', 'Mimořádná událost'];

    public const array REMOVE_QUEUE = ['Akce skončila', 'Fronta se už nepoužívá', 'Vytvořeno omylem', 'Duplicitní fronta'];

    public const array PAUSE_SERVICE_POINT = ['Přestávka', 'Konec směny', 'Nemoc pracovníka', 'Technická závada'];

    public const array REMOVE_SERVICE_POINT = ['Místo se už nepoužívá', 'Vytvořeno omylem', 'Duplicitní záznam', 'Reorganizace pracoviště'];

    public const array ACCESS = ['Změna směny', 'Odchod pracovníka', 'Přiděleno omylem', 'Změna odpovědné osoby'];

    public const array ACCOUNT = ['Ukončení spolupráce', 'Bezpečnostní důvod', 'Vytvořeno omylem', 'Duplicitní účet'];

    /**
     * The submitted reason, or null when it is missing or too long.
     */
    public static function clean(string $reason): ?string
    {
        $reason = trim($reason);

        return $reason !== '' && mb_strlen($reason) <= self::MAX_LENGTH ? $reason : null;
    }
}

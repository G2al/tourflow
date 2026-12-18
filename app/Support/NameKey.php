<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Chiave di confronto per nomi scritti a mano (hotel, camere): ignora
 * maiuscole, accenti, spazi e separatori, ma non le parole.
 */
final class NameKey
{
    public static function of(string $name): string
    {
        $name = Str::lower(Str::ascii(str_replace('&', ' and ', $name)));

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $name));
    }
}

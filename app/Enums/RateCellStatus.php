<?php

namespace App\Enums;

/**
 * Stato di una cella tariffaria del listino: un importo, gratuito,
 * non disponibile o lasciata vuota dall'hotel.
 */
enum RateCellStatus: string
{
    case Price = 'price';
    case Free = 'free';
    case NotAvailable = 'na';
    case Empty = 'empty';

    public function label(): string
    {
        return match ($this) {
            self::Price => 'Prezzo',
            self::Free => 'FREE',
            self::NotAvailable => 'N/A',
            self::Empty => '—',
        };
    }
}

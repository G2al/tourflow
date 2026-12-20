<?php

namespace App\Support;

use App\Enums\BookingMode;
use App\Models\Package;

/**
 * Regole che dipendono dal tipo di prodotti nel carrello.
 */
class CartItems
{
    /**
     * Il carrello contiene un pacchetto volo + hotel? (modalità esplicita
     * oppure quella predefinita del pacchetto)
     *
     * @param  array<int, mixed>  $items
     */
    public static function hasFlightPackage(array $items): bool
    {
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $mode = $item['mode'] ?? null;
            if ($mode === null && isset($item['package_id'])) {
                $modes = Package::find($item['package_id'])?->bookingModes() ?? [];
                $mode = ($modes[0] ?? null)?->value;
            }
            if ($mode === BookingMode::FlightHotel->value) {
                return true;
            }
        }

        return false;
    }
}

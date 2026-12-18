<?php

namespace App\Models;

use App\Enums\RateCellStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Number;

/**
 * Fascia tariffaria di una camera del listino: quote a persona a notte
 * SGL/DBL/TPL e tre colonne bambini (1° bambino, 2° bambino in due fasce
 * d'età), ognuna con stato (prezzo, FREE, N/A, vuota) e importo.
 */
class HotelRateSheetBand extends Model
{
    public const PRICES = ['sgl', 'dbl', 'tpl', 'chd1', 'chd2', 'chd3'];

    protected $fillable = [
        'hotel_rate_sheet_room_id',
        'season',
        'stay_from',
        'stay_to',
        'release_days',
        'sgl_status', 'sgl_amount',
        'dbl_status', 'dbl_amount',
        'tpl_status', 'tpl_amount',
        'chd1_status', 'chd1_amount',
        'chd2_status', 'chd2_amount',
        'chd3_status', 'chd3_amount',
    ];

    protected function casts(): array
    {
        $casts = ['stay_from' => 'date', 'stay_to' => 'date', 'release_days' => 'integer'];
        foreach (self::PRICES as $price) {
            $casts[$price.'_status'] = RateCellStatus::class;
            $casts[$price.'_amount'] = 'decimal:2';
        }

        return $casts;
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(HotelRateSheetRoom::class, 'hotel_rate_sheet_room_id');
    }

    /** Cella leggibile: importo nella valuta del listino oppure FREE / N/A / —. */
    public function cell(string $price, ?string $currency): string
    {
        $status = $this->{$price.'_status'};

        return $status === RateCellStatus::Price
            ? (string) Number::currency((float) $this->{$price.'_amount'}, $currency ?? 'EUR', 'it')
            : $status->label();
    }
}

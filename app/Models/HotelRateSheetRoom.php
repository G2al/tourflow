<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Camera di un listino: l'assegnazione contrattuale (allotment) vale per
 * tutto il soggiorno del listino, una volta sola, qualunque sia il numero
 * di fasce tariffarie.
 */
class HotelRateSheetRoom extends Model
{
    protected $fillable = [
        'hotel_rate_sheet_id',
        'room_type_id',
        'source_name',
        'allotment',
        'capacity',
        'occupancy',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'occupancy' => 'array',
        ];
    }

    public function rateSheet(): BelongsTo
    {
        return $this->belongsTo(HotelRateSheet::class, 'hotel_rate_sheet_id');
    }

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(RoomType::class);
    }

    public function bands(): HasMany
    {
        return $this->hasMany(HotelRateSheetBand::class)->orderBy('stay_from');
    }
}

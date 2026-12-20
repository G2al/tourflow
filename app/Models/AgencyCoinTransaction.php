<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Movimento del wallet Queen Coins di un'agenzia (oggi solo accrediti:
 * 1 coin per ogni pratica saldata, una sola volta per pratica).
 */
class AgencyCoinTransaction extends Model
{
    public const COINS_PER_PAID_BOOKING = 1;

    protected $fillable = ['agency_id', 'booking_id', 'amount', 'reason'];

    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }
}

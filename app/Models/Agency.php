<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Agency extends Model
{
    protected $fillable = [
        'user_id',
        'company_name',
        'vat_number',
        'tax_code',
        'address',
        'city',
        'zip_code',
        'province',
        'country',
        'phone',
        'email',
        'pec',
        'sdi_code',
        'contact_person',
        'license_number',
        'fee_percent',
        'deposit_percent',
        'max_daily_bookings',
    ];

    protected function casts(): array
    {
        return [
            'fee_percent' => 'decimal:2',
            'deposit_percent' => 'decimal:2',
            'max_daily_bookings' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function coinTransactions(): HasMany
    {
        return $this->hasMany(AgencyCoinTransaction::class);
    }

    /** Saldo Queen Coins: 1 coin = 1 €, accumulati con le pratiche saldate. */
    public function coinsBalance(): int
    {
        return (int) $this->coinTransactions()->sum('amount');
    }

    /**
     * Acconto richiesto all'agenzia sui pacchetti: quello personalizzato o
     * il valore predefinito delle impostazioni.
     */
    public function depositPercent(): float
    {
        return $this->deposit_percent !== null
            ? (float) $this->deposit_percent
            : Setting::float('deposit_percent');
    }

    /** P.IVA o, in mancanza, codice fiscale, già etichettato. */
    public function fiscalId(): string
    {
        return $this->vat_number ? "P.IVA {$this->vat_number}" : "C.F. {$this->tax_code}";
    }

    /**
     * Fee dell'agenzia in percentuale: quella personalizzata o il valore
     * predefinito delle impostazioni.
     */
    public function feePercent(): float
    {
        return $this->fee_percent !== null
            ? (float) $this->fee_percent
            : Setting::float('default_agency_fee_percent');
    }

    public function fullAddress(): string
    {
        return trim("{$this->address}, {$this->zip_code} {$this->city}".($this->province ? " ({$this->province})" : ''));
    }
}

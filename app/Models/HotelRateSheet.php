<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Listino contrattuale importato da PDF per un hotel. Solo consultazione:
 * non alimenta inventario, pacchetti né prezzi di vendita.
 */
class HotelRateSheet extends Model
{
    protected $fillable = [
        'hotel_id',
        'source_hotel_name',
        'city',
        'board',
        'currency',
        'sale_from',
        'sale_to',
        'stay_from',
        'stay_to',
        'child_bands',
        'conditions',
        'anomalies',
        'original_filename',
        'file_path',
        'file_hash',
        'file_size',
        'imported_by',
        'imported_at',
        'published_at',
        'rules',
    ];

    protected function casts(): array
    {
        return [
            'sale_from' => 'date',
            'sale_to' => 'date',
            'stay_from' => 'date',
            'stay_to' => 'date',
            'child_bands' => 'array',
            'conditions' => 'array',
            'anomalies' => 'array',
            'imported_at' => 'datetime',
            'published_at' => 'datetime',
            'rules' => 'array',
        ];
    }

    public function hotel(): BelongsTo
    {
        return $this->belongsTo(Hotel::class);
    }

    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(HotelRateSheetRoom::class)->orderBy('sort_order');
    }

    /** Pacchetto Solo Land che vende questo listino. */
    public function package(): HasOne
    {
        return $this->hasOne(Package::class);
    }

    public function isPublished(): bool
    {
        return $this->published_at !== null;
    }

    /** Regole commerciali del listino, con i default provvisori per le chiavi mancanti. */
    public function effectiveRules(): array
    {
        return array_replace(config('rate_sheets.default_rules'), $this->rules ?? []);
    }

    public function bands(): HasManyThrough
    {
        return $this->hasManyThrough(HotelRateSheetBand::class, HotelRateSheetRoom::class);
    }
}

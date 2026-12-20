<?php

namespace App\Models;

use App\Enums\AgeCategory;
use App\Enums\DocumentType;
use App\Enums\Gender;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BookingPassenger extends Model
{
    protected $fillable = [
        'booking_id',
        'position',
        'is_lead',
        'first_name',
        'last_name',
        'birth_date',
        'age',
        'birth_place',
        'birth_place_code',
        'gender',
        'tax_code',
        'nationality',
        'document_type',
        'document_number',
        'document_expiry',
        'residence_address',
        'residence_city',
        'residence_zip',
        'age_category',
    ];

    protected function casts(): array
    {
        return [
            'is_lead' => 'boolean',
            'birth_date' => 'date',
            'age' => 'integer',
            'document_expiry' => 'date',
            'gender' => Gender::class,
            'document_type' => DocumentType::class,
            'age_category' => AgeCategory::class,
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /** Età al primo servizio: dalla data di nascita o, nel Solo Land, quella indicata. */
    public function ageLabel(): ?string
    {
        return $this->birth_date?->format('d/m/Y') ?? ($this->age !== null ? "{$this->age} anni" : null);
    }

    public function fullName(): string
    {
        return trim("{$this->first_name} {$this->last_name}") ?: "Passeggero {$this->position}";
    }
}

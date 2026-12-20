<?php

namespace App\Http\Requests\Api;

use App\Enums\DocumentType;
use App\Enums\Gender;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Passaggio di una pratica a opzione o conferma: accettazione delle condizioni
 * ed eventuale completamento dei dati dei passeggeri.
 */
class AdvanceBookingRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'terms_accepted' => ['required', 'accepted'],
            'passengers' => ['nullable', 'array'],
            'passengers.*.birth_date' => ['nullable', 'date_format:Y-m-d'],
            'passengers.*.age' => ['nullable', 'integer', 'min:0', 'max:120'],
            'passengers.*.birth_place_code' => ['nullable', 'string', 'size:4'],
            'passengers.*.residence_address' => ['nullable', 'string', 'max:255'],
            'passengers.*.residence_city' => ['nullable', 'string', 'max:255'],
            'passengers.*.residence_zip' => ['nullable', 'string', 'max:10'],
            'passengers.*.first_name' => ['nullable', 'string', 'max:100'],
            'passengers.*.last_name' => ['nullable', 'string', 'max:100'],
            'passengers.*.gender' => ['nullable', Rule::enum(Gender::class)],
            'passengers.*.tax_code' => ['nullable', 'string', 'max:20'],
            'passengers.*.nationality' => ['nullable', 'string', 'max:50'],
            'passengers.*.document_type' => ['nullable', Rule::enum(DocumentType::class)],
            'passengers.*.document_number' => ['nullable', 'string', 'max:50'],
            'passengers.*.document_expiry' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * I dati validati vengono ricostruiti regola per regola: se un campo
     * c'è solo su alcuni passeggeri (es. l'età dei bambini) l'ordine delle
     * chiavi cambia. La posizione del passeggero è la chiave: la ripristino.
     *
     * @return mixed
     */
    public function validated($key = null, $default = null)
    {
        $data = parent::validated();
        if (isset($data['passengers']) && is_array($data['passengers'])) {
            ksort($data['passengers']);
        }

        return data_get($data, $key, $default);
    }

    public function attributes(): array
    {
        return [
            'terms_accepted' => 'accettazione delle condizioni',
            'passengers.*.birth_date' => 'data di nascita',
        ];
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Enums\Gender;
use App\Http\Controllers\Controller;
use App\Services\TaxCodes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Codice fiscale automatico per il 1° adulto dei pacchetti con volo:
 * ricerca del luogo di nascita (comuni italiani e stati esteri) e calcolo.
 */
class TaxCodeController extends Controller
{
    public function places(Request $request, TaxCodes $taxCodes): JsonResponse
    {
        $data = $request->validate(['search' => ['required', 'string', 'min:2', 'max:60']]);

        return response()->json(['data' => $taxCodes->searchPlaces($data['search'])]);
    }

    public function calculate(Request $request, TaxCodes $taxCodes): JsonResponse
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'birth_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'gender' => ['required', Rule::enum(Gender::class)],
            'birth_place_code' => ['required', 'string', 'size:4'],
        ]);

        $place = $taxCodes->placeName($data['birth_place_code'])
            ?? throw ValidationException::withMessages(['birth_place_code' => 'Luogo di nascita non riconosciuto.']);
        $code = $taxCodes->generate($data['first_name'], $data['last_name'], $data['birth_date'], $data['gender'], $data['birth_place_code'])
            ?? throw ValidationException::withMessages(['birth_place_code' => 'Impossibile calcolare il codice fiscale con questi dati.']);

        return response()->json(['data' => ['taxCode' => $code, 'birthPlace' => $place]]);
    }
}

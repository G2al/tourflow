<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RateSheets\StaySearch;
use App\Support\AgePolicy;
use App\Support\CamelKeys;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StaySearchController extends Controller
{
    /**
     * Ricerca Solo Land da listino: destination (slug, facoltativo),
     * check_in, check_out, rooms[i][adults], rooms[i][children][] (età al
     * check-in oppure data di nascita Y-m-d). Non impegna disponibilità:
     * per prenotare si usa il carrello (cart/quote, bookings).
     */
    public function __invoke(Request $request, StaySearch $search): JsonResponse
    {
        $data = $request->validate([
            'destination' => ['nullable', 'string', 'max:255'],
            'check_in' => ['required', 'date_format:Y-m-d', 'after:today'],
            'check_out' => ['required', 'date_format:Y-m-d', 'after:check_in', 'before_or_equal:'.CarbonImmutable::parse($request->input('check_in', 'today'))->addDays(StaySearch::MAX_NIGHTS)->toDateString()],
            'rooms' => ['required', 'array', 'min:1', 'max:'.StaySearch::MAX_ROOMS],
            'rooms.*.adults' => ['required', 'integer', 'min:1', 'max:'.StaySearch::MAX_ADULTS_PER_ROOM],
            'rooms.*.children' => ['nullable', 'array', 'max:'.StaySearch::MAX_CHILDREN_PER_ROOM],
            'rooms.*.children.*' => ['regex:/^(\d{1,2}|\d{4}-\d{2}-\d{2})$/'],
            'stars' => ['nullable', 'integer', 'min:1', 'max:5'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $checkIn = CarbonImmutable::parse($data['check_in']);
        $checkOut = CarbonImmutable::parse($data['check_out']);
        $rooms = array_map(fn (array $room) => [
            'adults' => (int) $room['adults'],
            'children_ages' => array_map(
                fn (string $child) => strlen($child) > 2 ? AgePolicy::ageAt(CarbonImmutable::parse($child), $checkIn) : (int) $child,
                array_map('strval', $room['children'] ?? []),
            ),
        ], array_values($data['rooms']));

        return response()->json([
            'data' => CamelKeys::convert($search->search($data['destination'] ?? null, $checkIn, $checkOut, $rooms, $data['stars'] ?? null, $data['search'] ?? null)),
            'meta' => ['checkIn' => $checkIn->toDateString(), 'checkOut' => $checkOut->toDateString(), 'nights' => (int) $checkIn->diffInDays($checkOut)],
        ]);
    }

    /**
     * Prima della ricerca: limiti, età da chiedere e date prenotabili per
     * destinazione e hotel (destination facoltativa).
     */
    public function rules(Request $request, StaySearch $search): JsonResponse
    {
        $data = $request->validate(['destination' => ['nullable', 'string', 'max:255']]);

        return response()->json(['data' => CamelKeys::convert($search->rules($data['destination'] ?? null))]);
    }
}

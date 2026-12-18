<?php

namespace App\Http\Resources;

use App\Models\HotelRateSheetRoom;
use App\Models\Package;
use App\Services\RateSheets\RateSheetPricer;
use App\Support\AgePolicy;
use App\Support\CamelKeys;
use App\Support\Media;
use Illuminate\Http\Request;

/**
 * Dettaglio del pacchetto: tutti i campi della card più galleria, hotel con
 * tipologie di camera, voli disponibili, listino e condizioni.
 *
 * @mixin Package
 */
class PackageResource extends PackageCardResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'gallery' => Media::urls($this->gallery),
            'hotel' => $this->hotel ? new HotelResource($this->hotel->setRelation('roomTypes', $this->saleRoomTypes())) : null,
            'pricing' => $this->usesRateSheet() ? 'rate_sheet' : 'periods',
            'rateSheet' => $this->usesRateSheet() ? $this->rateSheetInfo() : null,
            'flights' => $this->flight_hotel_enabled ? FlightResource::collection($this->bookableFlights) : [],
            'transfer' => [
                'included' => $this->transfer_included,
                'price' => $this->transfer_included || $this->transfer_price === null ? null : (float) $this->transfer_price,
            ],
            'registrationFee' => (float) $this->registration_fee,
            'ageRanges' => AgePolicy::ranges(),
            'cancellationPolicy' => $this->cancellation_policy,
            'notes' => $this->notes,
            'periods' => PackagePeriodResource::collection($this->upcomingPeriods()),
        ];
    }

    /**
     * Solo Land: regole d'età del listino e combinazioni di ospiti ammesse
     * per ogni tipologia (A = adulto per il listino, C = bambino).
     *
     * @return array<string, mixed>
     */
    private function rateSheetInfo(): array
    {
        $pricer = app(RateSheetPricer::class);

        return CamelKeys::convert([
            'rules' => $pricer->publicRules($this->rateSheet),
            'room_types' => $this->rateSheet->rooms
                ->filter(fn (HotelRateSheetRoom $room) => $room->roomType?->is_active)
                ->map(fn (HotelRateSheetRoom $room) => [
                    'room_type_id' => $room->room_type_id,
                    'occupancies' => $pricer->occupancySummary($room)['codes'],
                    'occupancy_text' => $pricer->occupancySummary($room)['text'],
                ])->values()->all(),
        ]);
    }
}

<?php

namespace App\Services\RateSheets;

use App\Enums\PackageOffer;
use App\Models\HotelRateSheetRoom;
use App\Models\Package;
use App\Services\Inventory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Ricerca Solo Land sui listini pubblicati: per ogni hotel e camera
 * compatibile con l'occupazione richiesta, prezzo, stato e disponibilità
 * residua. Stesse regole di carrello e prenotazione (RateSheetPricer).
 */
class StaySearch
{
    /** Età convenzionale di un adulto: conta solo che superi la soglia del listino. */
    private const ADULT_AGE = 30;

    /** Limiti della ricerca, pubblicati da GET /stays/rules. */
    public const MAX_ROOMS = 4;

    private const STATUS_ORDER = [RateSheetPricer::AVAILABLE => 0, RateSheetPricer::ON_REQUEST => 1, RateSheetPricer::UNAVAILABLE => 2];

    public const MAX_ADULTS_PER_ROOM = 4;

    public const MAX_CHILDREN_PER_ROOM = 4;

    public const MIN_NIGHTS = 1;

    public const MAX_NIGHTS = 30;

    /** Chi ha da 18 anni in su va indicato come adulto; i minori con l'età. */
    public const GUEST_ADULT_AGE = 18;

    public function __construct(
        private RateSheetPricer $pricer,
        private Inventory $inventory,
    ) {}

    /**
     * @param  list<array{adults: int, children_ages: list<int>}>  $rooms
     * @return list<array<string, mixed>>
     */
    public function search(?string $destination, CarbonImmutable $checkIn, CarbonImmutable $checkOut, array $rooms, ?int $minStars = null, ?string $hotelName = null): array
    {
        $packages = $this->packages($destination)
            ->when($minStars, fn ($query) => $query->whereHas('hotel', fn ($q) => $q->where('stars', '>=', $minStars)))
            ->when($hotelName, fn ($query) => $query->whereHas('hotel', fn ($q) => $q->where('name', 'like', '%'.addcslashes($hotelName, '%_\\').'%')))
            ->with(['destination', 'hotel', 'rateSheet.rooms.bands', 'rateSheet.rooms.roomType.allotments', 'rateSheet.rooms.rateSheet'])
            ->orderBy('sort_order')
            ->get();

        return $packages->map(fn (Package $package) => $this->hotelResult($package, $checkIn, $checkOut, $rooms))->values()->all();
    }

    /**
     * Regole e date prenotabili prima della ricerca: limiti, età e, per
     * destinazione e hotel, il periodo di soggiorno vendibile oggi.
     *
     * @return array<string, mixed>
     */
    public function rules(?string $destination): array
    {
        $today = CarbonImmutable::today();
        $hotels = $this->packages($destination)
            ->with(['destination', 'hotel', 'rateSheet'])
            ->get()
            ->filter(fn (Package $package) => $today->between($package->rateSheet->sale_from, $package->rateSheet->sale_to)
                && $package->rateSheet->stay_to->gt($today))
            ->map(fn (Package $package) => [
                'destination' => ['slug' => $package->destination->slug, 'name' => $package->destination->name],
                'hotel' => ['id' => $package->hotel->id, 'name' => $package->hotel->name, 'slug' => $package->hotel->slug, 'stars' => $package->hotel->stars],
                'package_slug' => $package->slug,
                // Primo arrivo possibile: domani, se il listino parte prima.
                'check_in_from' => max($package->rateSheet->stay_from, $today->addDay())->toDateString(),
                'check_out_to' => $package->rateSheet->stay_to->addDay()->toDateString(),
                'rules' => $this->pricer->publicRules($package->rateSheet),
            ]);

        return [
            'limits' => [
                'max_rooms' => self::MAX_ROOMS,
                'max_adults_per_room' => self::MAX_ADULTS_PER_ROOM,
                'max_children_per_room' => self::MAX_CHILDREN_PER_ROOM,
                'min_nights' => self::MIN_NIGHTS,
                'max_nights' => self::MAX_NIGHTS,
            ],
            'guest_ages' => ['adult_from_age' => self::GUEST_ADULT_AGE, 'child_max_age' => self::GUEST_ADULT_AGE - 1],
            'destinations' => $hotels->groupBy('destination.slug')->map(fn ($items) => [
                ...$items->first()['destination'],
                'check_in_from' => $items->min('check_in_from'),
                'check_out_to' => $items->max('check_out_to'),
            ])->values()->all(),
            'hotels' => $hotels->values()->all(),
        ];
    }

    /** @return Builder<Package> */
    private function packages(?string $destination): Builder
    {
        return Package::published()
            ->where('offer', PackageOffer::HotelOnly)
            ->whereNotNull('hotel_rate_sheet_id')
            ->when($destination, fn ($query) => $query->whereHas('destination', fn ($q) => $q->where('slug', $destination)));
    }

    private function hotelResult(Package $package, CarbonImmutable $checkIn, CarbonImmutable $checkOut, array $rooms): array
    {
        $sheet = $package->rateSheet;
        $result = [
            'hotel' => ['id' => $package->hotel->id, 'name' => $package->hotel->name, 'slug' => $package->hotel->slug, 'stars' => $package->hotel->stars],
            'destination' => ['name' => $package->destination->name, 'slug' => $package->destination->slug],
            'package_id' => $package->id,
            'package_slug' => $package->slug,
            'rate_sheet_id' => $sheet->id,
            'board' => $sheet->board,
            'currency' => $sheet->currency,
            'rules' => $this->pricer->publicRules($sheet),
            'rooms' => [],
        ];

        if ($problem = $this->pricer->commercialProblem($sheet, $checkIn, $checkOut)) {
            return [...$result, 'status' => RateSheetPricer::UNAVAILABLE, 'reasons' => [$problem], 'total' => null];
        }

        foreach ($rooms as $index => $request) {
            $ages = [...array_fill(0, $request['adults'], self::ADULT_AGE), ...$request['children_ages']];
            $options = $sheet->rooms
                ->filter(fn (HotelRateSheetRoom $room) => $room->roomType?->is_active)
                ->map(fn (HotelRateSheetRoom $room) => $this->option($room, $checkIn, $checkOut, $ages))
                // Prima le disponibili, poi su richiesta, poi le non prenotabili (con il motivo).
                ->sortBy([
                    fn (array $a, array $b) => self::STATUS_ORDER[$a['status']] <=> self::STATUS_ORDER[$b['status']],
                    fn (array $a, array $b) => ($a['total'] ?? PHP_FLOAT_MAX) <=> ($b['total'] ?? PHP_FLOAT_MAX),
                ])
                ->values()
                ->all();

            $result['rooms'][] = ['index' => $index, 'adults' => $request['adults'], 'children_ages' => $request['children_ages'], 'options' => $options];
        }

        // Totale indicativo: la camera disponibile più economica per ogni richiesta.
        $best = array_map(fn (array $room) => collect($room['options'])->where('status', RateSheetPricer::AVAILABLE)->min('total'), $result['rooms']);
        $statuses = collect($result['rooms'])->map(fn (array $room) => collect($room['options'])->pluck('status'));

        return [
            ...$result,
            'status' => match (true) {
                ! in_array(null, $best, true) => RateSheetPricer::AVAILABLE,
                $statuses->every(fn ($s) => $s->contains(RateSheetPricer::AVAILABLE) || $s->contains(RateSheetPricer::ON_REQUEST)) => RateSheetPricer::ON_REQUEST,
                default => RateSheetPricer::UNAVAILABLE,
            },
            'reasons' => collect($result['rooms'])->contains(fn (array $room) => collect($room['options'])->every(fn (array $option) => $option['reason_code'] === 'occupancy'))
                ? ['Nessuna camera compatibile con l\'occupazione richiesta.']
                : [],
            'total' => in_array(null, $best, true) ? null : round(array_sum($best), 2),
        ];
    }

    private function option(HotelRateSheetRoom $room, CarbonImmutable $checkIn, CarbonImmutable $checkOut, array $ages): array
    {
        $price = $this->pricer->priceRoom($room, $checkIn, $checkOut, $ages);
        $occupancy = $this->pricer->occupancySummary($room);

        $free = $this->inventory->roomsAvailable($room->roomType, $checkIn, $checkOut);
        if ($free === 0 && $price['status'] !== RateSheetPricer::UNAVAILABLE) {
            $price['status'] = RateSheetPricer::UNAVAILABLE;
            $price['reasons'] = ['Nessuna camera libera per tutte le notti richieste.', ...$price['reasons']];
        }

        unset($price['rules'], $price['lines'], $price['occupants']);

        return [
            ...$price,
            'reason_code' => $price['reason_code'] ?? null,
            'name' => $price['room_type'],
            'available_rooms' => $free,
            'occupancies' => $occupancy['codes'],
        ];
    }
}

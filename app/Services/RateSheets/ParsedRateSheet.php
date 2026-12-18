<?php

namespace App\Services\RateSheets;

/**
 * Listino letto dal PDF, non ancora salvato. Date in formato Y-m-d.
 *
 * @phpstan-type Band array{season: ?string, stay_from: string, stay_to: string, release_days: int, ...}
 * @phpstan-type Room array{name: string, allotment: int, capacity: int, occupancy: array<string, string>, bands: list<Band>}
 */
final readonly class ParsedRateSheet
{
    /**
     * @param  array<string, string>  $childBands  etichette delle colonne CHD (chd1, chd2, chd3)
     * @param  list<Room>  $rooms
     * @param  array<string, mixed>  $conditions
     * @param  list<string>  $anomalies
     */
    public function __construct(
        public string $hotelName,
        public ?string $city,
        public ?string $board,
        public ?string $currency,
        public string $saleFrom,
        public string $saleTo,
        public string $stayFrom,
        public string $stayTo,
        public array $childBands,
        public array $rooms,
        public array $conditions,
        public array $anomalies,
    ) {}

    public function bandCount(): int
    {
        return array_sum(array_map(fn (array $room) => count($room['bands']), $this->rooms));
    }
}

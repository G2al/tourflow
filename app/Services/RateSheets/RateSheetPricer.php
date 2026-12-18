<?php

namespace App\Services\RateSheets;

use App\Enums\RateCellStatus;
use App\Models\HotelRateSheet;
use App\Models\HotelRateSheetBand;
use App\Models\HotelRateSheetRoom;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;

/**
 * Prezzo di una camera da listino hotel: per ogni notte (check-in incluso,
 * check-out escluso) la fascia che la copre, quote a persona a notte
 * SGL/DBL/TPL per gli adulti e colonne CHD per i bambini secondo le regole
 * del listino; supplementi (cene) per persona; release e penali.
 *
 * Non tocca l'inventario: la disponibilità è verificata da Inventory.
 * Importi in centesimi per evitare errori di arrotondamento.
 */
class RateSheetPricer
{
    public const AVAILABLE = 'available';

    public const ON_REQUEST = 'on_request';

    public const UNAVAILABLE = 'unavailable';

    private const ADULT_COLUMNS = [1 => 'sgl', 2 => 'dbl', 3 => 'tpl'];

    /**
     * Motivo per cui il listino non è vendibile oggi per queste date
     * (non pubblicato, fuori finestra di vendita o di soggiorno).
     */
    public function commercialProblem(HotelRateSheet $sheet, CarbonImmutable $checkIn, CarbonImmutable $checkOut): ?string
    {
        $today = CarbonImmutable::today();

        return match (true) {
            ! $sheet->isPublished() => 'Listino non pubblicato.',
            $today->lt($sheet->sale_from) || $today->gt($sheet->sale_to) => 'Listino fuori dal periodo di vendita ('.$sheet->sale_from->format('d/m/Y').'–'.$sheet->sale_to->format('d/m/Y').').',
            $checkIn->lt($sheet->stay_from) || $checkOut->subDay()->gt($sheet->stay_to) => 'Soggiorno fuori dal periodo del listino ('.$sheet->stay_from->format('d/m/Y').'–'.$sheet->stay_to->format('d/m/Y').').',
            default => null,
        };
    }

    /**
     * Combinazioni di occupazione ammesse dalla tabella del listino.
     *
     * @return list<array{adults: int, children: int}> massimo bambini per numero di adulti
     */
    public function occupancies(HotelRateSheetRoom $room): array
    {
        $combos = [];
        foreach (array_filter($room->occupancy ?? []) as $text) {
            foreach (preg_split('/\bOR\b/i', $text) as $part) {
                if (preg_match('/(\d+)\s*ADT(?:\s*\+\s*(\d+)\s*CHD)?/i', $part, $m)) {
                    $combos[] = ['adults' => (int) $m[1], 'children' => (int) ($m[2] ?? 0)];
                } elseif (preg_match('/^\s*(\d+)\s*$/', $part, $m)) {
                    $combos[] = ['adults' => (int) $m[1], 'children' => 0];
                }
            }
        }

        return $combos;
    }

    /**
     * Occupazioni ammesse per numero di adulti (età del listino), con
     * codici leggibili: 1A, 1A+1C, 1A+2C, 2A…
     *
     * @return array{combos: list<array{adults: int, max_children: int}>, codes: list<string>, text: string}
     */
    public function occupancySummary(HotelRateSheetRoom $room): array
    {
        $maxChildren = [];
        foreach ($this->occupancies($room) as $combo) {
            if (isset(self::ADULT_COLUMNS[$combo['adults']])) {
                $maxChildren[$combo['adults']] = max($maxChildren[$combo['adults']] ?? 0, $combo['children']);
            }
        }
        ksort($maxChildren);

        $combos = $codes = $text = [];
        foreach ($maxChildren as $adults => $children) {
            $combos[] = ['adults' => $adults, 'max_children' => $children];
            foreach (range(0, $children) as $count) {
                $codes[] = $adults.'A'.($count ? "+{$count}C" : '');
            }
            $text[] = $adults.($adults === 1 ? ' adulto' : ' adulti').($children ? ' + fino a '.$children.($children === 1 ? ' bambino' : ' bambini') : '');
        }

        return ['combos' => $combos, 'codes' => $codes, 'text' => implode(', ', $text)];
    }

    /**
     * Regole del listino in forma pubblica (età adulti, fasce bambini).
     *
     * @return array<string, mixed>
     */
    public function publicRules(HotelRateSheet $sheet): array
    {
        $rules = $sheet->effectiveRules();

        return [
            'adult_from_age' => $rules['adult_from_age'],
            'child_max_age' => $rules['adult_from_age'] - 1,
            'children' => collect($rules['children'])->map(fn (array $bands, $position) => [
                'position' => (int) $position,
                'age_bands' => array_map(fn (array $band) => ['min_age' => $band['min_age'], 'max_age' => $band['max_age']], $bands),
            ])->values()->all(),
            'provisional' => (bool) ($rules['provisional'] ?? false),
        ];
    }

    /**
     * @param  array<int, int>  $ages  posizione passeggero => età al check-in
     * @param  list<string>  $optional  date (Y-m-d) dei supplementi facoltativi scelti
     * @return array<string, mixed>
     */
    public function priceRoom(HotelRateSheetRoom $room, CarbonImmutable $checkIn, CarbonImmutable $checkOut, array $ages, array $optional = []): array
    {
        $sheet = $room->rateSheet;
        $rules = $sheet->effectiveRules();
        $state = new RateSheetPriceState;

        arsort($ages);
        $adults = array_filter($ages, fn (int $age) => $age >= $rules['adult_from_age']);
        $children = array_diff_key($ages, $adults);

        $base = [
            'rate_sheet_id' => $sheet->id,
            'rate_sheet_room_id' => $room->id,
            'room_type_id' => $room->room_type_id,
            'room_type' => $room->roomType?->name ?? $room->source_name,
            'board' => $sheet->board,
            'currency' => $sheet->currency,
            'adults' => count($adults),
            'children_ages' => array_values($children),
            'rules' => $rules,
        ];

        if (! $this->occupancyAllowed($room, count($adults), count($children))) {
            $summary = $this->occupancySummary($room);
            $reason = $summary['text'] === ''
                ? 'Occupazione non prevista dal listino per questa camera.'
                : "Questa camera ospita {$summary['text']} (adulti da {$rules['adult_from_age']} anni).";

            return [...$base, 'status' => self::UNAVAILABLE, 'reason_code' => 'occupancy', 'reasons' => [$reason], 'lines' => [], 'total' => null];
        }

        $nights = [];
        $perPerson = array_fill_keys(array_keys($ages), 0);
        $occupants = [];
        $firstBand = null;

        foreach (CarbonPeriod::create($checkIn, '1 day', $checkOut)->excludeEndDate() as $night) {
            $band = $room->bands->first(fn (HotelRateSheetBand $band) => $night->between($band->stay_from, $band->stay_to));
            if ($band === null) {
                return [...$base, 'status' => self::UNAVAILABLE, 'reason_code' => 'coverage', 'reasons' => ['Notte del '.$night->format('d/m/Y').' non coperta dal listino.'], 'lines' => [], 'total' => null];
            }
            $firstBand ??= $band;
            $amounts = [];

            $column = self::ADULT_COLUMNS[count($adults)];
            foreach (array_keys($adults) as $position) {
                $amounts[$position] = $this->cell($band, $column, $state);
                $occupants[$position] = ['age' => $ages[$position], 'rate' => $column];
            }

            $index = 0;
            foreach ($children as $position => $age) {
                $column = $this->childColumn($rules, ++$index, $age);
                if ($column === null) {
                    $state->onRequest("Nessuna regola del listino per il {$index}° bambino di {$age} anni.");
                    $amounts[$position] = 0;
                } else {
                    $amounts[$position] = $this->cell($band, $column, $state);
                }
                $occupants[$position] = ['age' => $age, 'rate' => $column, 'child_position' => $index];
            }

            foreach ($amounts as $position => $cents) {
                $perPerson[$position] += $cents;
            }
            $nights[] = ['date' => $night->toDateString(), 'band_id' => $band->id, 'season' => $band->season, 'amounts' => array_map(fn (int $c) => $c / 100.0, $amounts), 'total' => array_sum($amounts) / 100.0];
        }

        $releaseDate = $this->releaseDate($firstBand, $checkIn);
        if (CarbonImmutable::today()->gte($releaseDate)) {
            $state->onRequest('Release superato ('.$firstBand->release_days.' giorni prima dell\'arrivo, dal '.$releaseDate->format('d/m/Y').'): disponibilità su richiesta.');
        }

        $count = count($nights);
        $lines = [];
        foreach ($perPerson as $position => $cents) {
            $occupant = $occupants[$position];
            $label = isset($occupant['child_position'])
                ? "Quota {$occupant['child_position']}° bambino ({$occupant['age']} anni, {$count} notti)"
                : 'Quota adulto '.strtoupper($occupant['rate'])." ({$count} notti)";
            $lines[] = ['passenger' => $position, 'label' => $label, 'amount' => $cents / 100.0, 'kind' => isset($occupant['child_position']) ? 'child' : 'adult'];
        }

        [$mandatory, $available] = $this->supplements($sheet, $checkIn, $checkOut, $ages, $rules, $state);
        $chosen = array_values(array_filter($available, fn (array $supplement) => in_array($supplement['date'], $optional, true)));
        foreach ([...$mandatory, ...$chosen] as $supplement) {
            foreach ($supplement['per_person'] as $position => $cents) {
                $lines[] = ['passenger' => $position, 'label' => $supplement['label'], 'amount' => $cents / 100.0, 'kind' => 'supplement'];
            }
        }

        $hotelCents = array_sum($perPerson);
        $sum = fn (string $kind) => round(array_sum(array_column(array_filter($lines, fn ($line) => $line['kind'] === $kind), 'amount')), 2);

        return [
            ...$base,
            'status' => $state->status(),
            'reason_code' => null,
            'reasons' => $state->reasons(),
            'occupants' => $occupants,
            'nights' => $nights,
            'lines' => $lines,
            'adults_total' => $sum('adult'),
            'children_total' => $sum('child'),
            'supplements_total' => $sum('supplement'),
            'mandatory_supplements' => array_map($this->publicSupplement(...), $mandatory),
            'optional_supplements' => array_map(fn ($s) => [...$this->publicSupplement($s), 'selected' => in_array($s, $chosen, true)], $available),
            'total' => round(array_sum(array_column($lines, 'amount')), 2),
            'release_date' => $releaseDate->toDateString(),
            'cancellation' => $this->cancellation($nights, $hotelCents, $releaseDate, $checkIn, $mandatory !== [] || $chosen !== [], $rules),
        ];
    }

    /**
     * Regola di release (isolata): giorni prima del check-in presi dalla
     * fascia d'arrivo. Dal giorno di release la camera è su richiesta.
     */
    public function releaseDate(HotelRateSheetBand $arrivalBand, CarbonImmutable $checkIn): CarbonImmutable
    {
        return $checkIn->subDays($arrivalBand->release_days);
    }

    private function occupancyAllowed(HotelRateSheetRoom $room, int $adults, int $children): bool
    {
        if (! isset(self::ADULT_COLUMNS[$adults])) {
            return false;
        }

        foreach ($this->occupancies($room) as $combo) {
            if ($combo['adults'] === $adults && $children <= $combo['children']) {
                return true;
            }
        }

        return false;
    }

    private function childColumn(array $rules, int $position, int $age): ?string
    {
        foreach ($rules['children'][$position] ?? [] as $rule) {
            if ($age >= $rule['min_age'] && $age <= $rule['max_age']) {
                return $rule['column'];
            }
        }

        return null;
    }

    /** Importo in centesimi di una cella; FREE = 0, N/A e vuoto = su richiesta. */
    private function cell(HotelRateSheetBand $band, string $column, RateSheetPriceState $state): int
    {
        $status = $band->{$column.'_status'};

        if ($status === RateCellStatus::Price) {
            return (int) round((float) $band->{$column.'_amount'} * 100);
        }
        if ($status !== RateCellStatus::Free) {
            $state->onRequest('Tariffa '.strtoupper($column).' '.($status === RateCellStatus::Empty ? 'mancante' : 'non applicabile (N/A)')
                .' nel listino dal '.$band->stay_from->format('d/m/Y').' al '.$band->stay_to->format('d/m/Y').': prezzo da confermare.');
        }

        return 0;
    }

    /**
     * Cene e supplementi del listino la cui notte cade nel soggiorno, una
     * volta per persona: obbligatori e facoltativi.
     *
     * @return array{0: list<array>, 1: list<array>}
     */
    private function supplements(HotelRateSheet $sheet, CarbonImmutable $checkIn, CarbonImmutable $checkOut, array $ages, array $rules, RateSheetPriceState $state): array
    {
        $mandatory = [];
        $optional = [];
        $childAges = $rules['supplement_child_ages'];

        foreach ($sheet->conditions['dinners'] ?? [] as $dinner) {
            if (empty($dinner['date']) || $dinner['date'] < $checkIn->toDateString() || $dinner['date'] >= $checkOut->toDateString()) {
                continue;
            }

            // Nome scelto dall'operatore nel pannello, altrimenti quello del listino.
            $label = trim((string) ($dinner['name'] ?? '')) ?: $dinner['label'];
            $perPerson = [];
            foreach ($ages as $position => $age) {
                $price = $age > $childAges['max'] ? $dinner['adult'] : $dinner['child'];
                if ($age < $childAges['min']) {
                    $state->onRequest("{$label}: quota per bambino di {$age} anni non indicata dal listino, da confermare.");
                    $price = null;
                } elseif ($price === null) {
                    $state->onRequest("{$label}: importo mancante nel listino.");
                }
                $perPerson[$position] = $price ? (int) round((float) $price['amount'] * 100) : 0;
            }

            $supplement = ['date' => $dinner['date'], 'label' => $label, 'label_en' => trim((string) ($dinner['name_en'] ?? '')) ?: null, 'original_label' => $dinner['label'], 'per_person' => $perPerson];
            ($dinner['adult']['mandatory'] ?? $dinner['child']['mandatory'] ?? false) ? $mandatory[] = $supplement : $optional[] = $supplement;
        }

        return [$mandatory, $optional];
    }

    private function publicSupplement(array $supplement): array
    {
        return [
            'date' => $supplement['date'],
            'label' => $supplement['label'],
            'label_en' => $supplement['label_en'],
            'original_label' => $supplement['original_label'],
            'per_person' => array_map(fn (int $cents) => $cents / 100.0, $supplement['per_person']),
            'total' => array_sum($supplement['per_person']) / 100.0,
        ];
    }

    /**
     * Penali da listino per i casi determinabili; gli altri (meno notti di
     * quelle di penale, tariffe diverse, supplementi) vanno verificati a mano.
     */
    private function cancellation(array $nights, int $hotelCents, CarbonImmutable $releaseDate, CarbonImmutable $checkIn, bool $withSupplements, array $rules): array
    {
        $penaltyNights = (int) $rules['cancellation']['release_penalty_nights'];
        $first = array_slice(array_column($nights, 'total'), 0, $penaltyNights);
        $determinable = count($nights) >= $penaltyNights && count(array_unique($first)) === 1;

        return [
            ['from' => null, 'to' => $releaseDate->subDay()->toDateString(), 'label' => 'Cancellazione gratuita', 'penalty' => 0.0, 'manual_review' => false],
            ['from' => $releaseDate->toDateString(), 'to' => $checkIn->subDay()->toDateString(), 'label' => "Penale {$penaltyNights} notti",
                'penalty' => $determinable ? round(array_sum($first), 2) : null, 'manual_review' => ! $determinable || $withSupplements],
            ['from' => $checkIn->toDateString(), 'to' => null, 'label' => 'Giorno di arrivo o no-show: intero soggiorno',
                'penalty' => $hotelCents / 100.0, 'manual_review' => $withSupplements],
        ];
    }
}

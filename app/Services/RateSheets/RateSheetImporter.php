<?php

namespace App\Services\RateSheets;

use App\Models\Destination;
use App\Models\Hotel;
use App\Models\HotelRateSheet;
use App\Models\RoomType;
use App\Models\User;
use App\Support\NameKey;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Importa un listino PDF nell'hotel: verifica l'hotel, abbina o crea
 * (inattive) le tipologie di camera e salva listino, camere e fasce in
 * un'unica transazione. Non scrive allotment, pacchetti né prezzi.
 */
class RateSheetImporter
{
    public const DISK = 'local';

    public function __construct(private RateSheetPdfReader $reader) {}

    /** Import nell'hotel scelto: il listino deve essere di quell'hotel. */
    public function import(Hotel $hotel, string $path, string $originalName, ?User $user): RateSheetImportResult
    {
        return $this->run($path, $originalName, $user, function (ParsedRateSheet $parsed) use ($hotel) {
            if ($this->hotelKey($parsed->hotelName) !== $this->hotelKey($hotel->name)) {
                throw new RateSheetImportException("Il listino è dell'hotel «{$parsed->hotelName}», non di «{$hotel->name}».");
            }

            return [$hotel, false, false];
        });
    }

    /**
     * Import dall'elenco hotel: usa l'hotel del listino se esiste già,
     * altrimenti lo crea (con la destinazione, se manca) non attivo.
     */
    public function importCreatingHotel(string $path, string $originalName, ?User $user): RateSheetImportResult
    {
        return $this->run($path, $originalName, $user, fn (ParsedRateSheet $parsed) => $this->resolveHotel($parsed));
    }

    /**
     * @param  callable(ParsedRateSheet): array{0: Hotel, 1: bool, 2: bool}  $hotelFor  hotel, creato?, destinazione creata?
     */
    private function run(string $path, string $originalName, ?User $user, callable $hotelFor): RateSheetImportResult
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RateSheetImportException('File non leggibile.');
        }

        $hash = hash_file('sha256', $path);
        $parsed = $this->reader->read($path);
        $storedPath = null;

        try {
            return DB::transaction(function () use ($hotelFor, $path, $originalName, $user, $hash, $parsed, &$storedPath) {
                [$hotel, $hotelCreated, $destinationCreated] = $hotelFor($parsed);
                Hotel::whereKey($hotel->id)->lockForUpdate()->firstOrFail();

                $existing = HotelRateSheet::where('hotel_id', $hotel->id)->where('file_hash', $hash)->first();
                if ($existing) {
                    return new RateSheetImportResult($existing, duplicate: true);
                }

                [$roomTypes, $created] = $this->roomTypes($hotel, $parsed);

                $storedPath = Storage::disk(self::DISK)->putFileAs("rate-sheets/{$hotel->id}", new File($path), "{$hash}.pdf");
                if ($storedPath === false) {
                    throw new RateSheetImportException('Impossibile archiviare il file.');
                }

                $sheet = HotelRateSheet::create([
                    'hotel_id' => $hotel->id,
                    'source_hotel_name' => $parsed->hotelName,
                    'city' => $parsed->city,
                    'board' => $parsed->board,
                    'currency' => $parsed->currency,
                    'sale_from' => $parsed->saleFrom,
                    'sale_to' => $parsed->saleTo,
                    'stay_from' => $parsed->stayFrom,
                    'stay_to' => $parsed->stayTo,
                    'child_bands' => $parsed->childBands,
                    'conditions' => $parsed->conditions,
                    'anomalies' => $parsed->anomalies,
                    'original_filename' => mb_substr($originalName, 0, 255),
                    'file_path' => $storedPath,
                    'file_hash' => $hash,
                    'file_size' => filesize($path),
                    'imported_by' => $user?->id,
                    'imported_at' => now(),
                ]);

                foreach ($parsed->rooms as $position => $room) {
                    $sheet->rooms()->create([
                        'room_type_id' => $roomTypes[$position]->id,
                        'source_name' => $room['name'],
                        'allotment' => $room['allotment'],
                        'capacity' => $room['capacity'],
                        'occupancy' => $room['occupancy'],
                        'sort_order' => $position,
                    ])->bands()->createMany($room['bands']);
                }

                return new RateSheetImportResult($sheet, duplicate: false, createdRoomTypes: $created, bands: $parsed->bandCount(),
                    createdHotel: $hotelCreated, createdDestination: $destinationCreated);
            });
        } catch (Throwable $e) {
            if (is_string($storedPath)) {
                Storage::disk(self::DISK)->delete($storedPath);
            }

            throw $e;
        }
    }

    /**
     * Tipologia per ogni camera del listino, abbinata per nome normalizzato
     * univoco nello stesso hotel; le mancanti sono create inattive.
     *
     * @return array{0: list<RoomType>, 1: int}
     */
    private function roomTypes(Hotel $hotel, ParsedRateSheet $parsed): array
    {
        $existing = $hotel->roomTypes()->get()->groupBy(fn (RoomType $type) => NameKey::of($type->name));
        $sortOrder = (int) $hotel->roomTypes()->max('sort_order');
        $result = [];
        $created = 0;

        foreach ($parsed->rooms as $position => $room) {
            $matches = $existing->get(NameKey::of($room['name']), collect());
            if ($matches->count() > 1) {
                throw new RateSheetImportException("Più tipologie dell'hotel corrispondono a «{$room['name']}»: rinominale prima di importare.");
            }

            $result[$position] = $matches->first() ?? RoomType::create([
                'hotel_id' => $hotel->id,
                'name' => $room['name'],
                'max_occupancy' => $room['capacity'],
                'supplement' => 0,
                'is_active' => false,
                'rate_sheet_only' => true,
                'sort_order' => $sortOrder + (++$created),
            ]);
        }

        return [$result, $created];
    }

    /**
     * Hotel del listino cercato per nome normalizzato in tutto il catalogo;
     * se manca lo crea non attivo nella destinazione della città del listino
     * (paese da config/destinations.php, vuoto se la città non è censita).
     *
     * @return array{0: Hotel, 1: bool, 2: bool}
     */
    private function resolveHotel(ParsedRateSheet $parsed): array
    {
        $key = $this->hotelKey($parsed->hotelName);
        $matches = Hotel::all()->filter(fn (Hotel $hotel) => $this->hotelKey($hotel->name) === $key);
        if ($matches->count() > 1) {
            throw new RateSheetImportException("Più hotel corrispondono a «{$parsed->hotelName}»: importa dalla scheda dell'hotel giusto.");
        }
        if ($matches->isNotEmpty()) {
            return [$matches->first(), false, false];
        }

        if (blank($parsed->city)) {
            throw new RateSheetImportException('Città mancante nel listino: crea prima l\'hotel e importa dalla sua scheda.');
        }

        $cityKey = NameKey::of($parsed->city);
        $destinations = Destination::all()->filter(fn (Destination $destination) => NameKey::of($destination->name) === $cityKey);
        if ($destinations->count() > 1) {
            throw new RateSheetImportException("Più destinazioni corrispondono a «{$parsed->city}».");
        }

        $destination = $destinations->first() ?? Destination::create([
            'name' => Str::title(Str::lower($parsed->city)),
            'country' => config('destinations.city_countries.'.$cityKey, ''),
            'is_active' => false,
        ]);

        $hotel = Hotel::create([
            'destination_id' => $destination->id,
            'name' => trim(preg_replace('/^\s*SPO\s+/i', '', $parsed->hotelName)),
            'is_active' => false,
        ]);

        return [$hotel, true, $destination->wasRecentlyCreated];
    }

    /** Nome hotel confrontabile: senza prefisso SPO e differenze tipografiche. */
    private function hotelKey(string $name): string
    {
        return preg_replace('/^spo\s+/', '', NameKey::of($name));
    }
}

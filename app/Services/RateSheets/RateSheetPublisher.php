<?php

namespace App\Services\RateSheets;

use App\Enums\BookingStatus;
use App\Enums\PackageOffer;
use App\Models\Destination;
use App\Models\Hotel;
use App\Models\HotelRateSheet;
use App\Models\HotelRateSheetRoom;
use App\Models\Package;
use App\Models\RoomAllotment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Pubblica un listino importato come Solo Land: attiva destinazione, hotel
 * e camere, collega (o crea) il pacchetto hotel_only e rende operative le
 * quantità del listino come allotment con provenienza tracciata.
 *
 * Idempotente: ripubblicare aggiorna gli stessi record. Gli allotment di
 * altra provenienza (manuali o di altri listini) non vengono mai sommati né
 * toccati: un sovrapposto è segnalato come conflitto e la camera resta
 * senza quantità importata.
 */
class RateSheetPublisher
{
    /**
     * @return list<string> conflitti di inventario (camere non caricate)
     */
    public function publish(HotelRateSheet $sheet): array
    {
        return DB::transaction(function () use ($sheet) {
            $hotel = Hotel::whereKey($sheet->hotel_id)->lockForUpdate()->firstOrFail();

            $other = HotelRateSheet::where('hotel_id', $hotel->id)->whereKeyNot($sheet->id)->whereNotNull('published_at')->first();
            if ($other) {
                throw new RateSheetImportException("È già pubblicato il listino «{$other->original_filename}» di questo hotel: ritiralo prima di pubblicarne un altro.");
            }

            $sheet->load('rooms.roomType');
            Destination::whereKey($hotel->destination_id)->update(['is_active' => true]);
            $hotel->update(['is_active' => true]);

            $conflicts = [];
            foreach ($sheet->rooms as $room) {
                $room->roomType?->update(['is_active' => true]);
                if ($conflict = $this->syncAllotment($sheet, $room)) {
                    $conflicts[] = $conflict;
                }
            }

            $this->syncPackage($sheet, $hotel);

            $sheet->update([
                'published_at' => $sheet->published_at ?? now(),
                'rules' => $sheet->rules ?? config('rate_sheets.default_rules'),
            ]);

            return $conflicts;
        });
    }

    /**
     * Ritira il listino: pacchetto disattivato e quantità importate tolte.
     * Pratiche esistenti, camere e allotment manuali restano invariati.
     */
    public function unpublish(HotelRateSheet $sheet): void
    {
        DB::transaction(function () use ($sheet) {
            Hotel::whereKey($sheet->hotel_id)->lockForUpdate()->firstOrFail();

            $sheet->package()->update(['is_active' => false]);
            RoomAllotment::whereIn('hotel_rate_sheet_room_id', $sheet->rooms()->pluck('id'))->delete();
            $sheet->update(['published_at' => null]);
        });
    }

    /**
     * Elimina un listino importato: lo ritira dalla vendita, cancella quote e
     * PDF salvato. Il pacchetto Solo Land passa a un altro listino dello
     * stesso hotel (non pubblicato) oppure va nel cestino. Hotel, camere e
     * pratiche esistenti restano. Rifiutato se ci sono opzioni attive.
     */
    public function delete(HotelRateSheet $sheet): void
    {
        DB::transaction(function () use ($sheet) {
            Hotel::whereKey($sheet->hotel_id)->lockForUpdate()->firstOrFail();

            $package = $sheet->package()->first();
            $activeOptions = $package?->bookingItems()
                ->whereHas('booking', fn ($query) => $query->where('status', BookingStatus::Option)->where('option_expires_at', '>', now()))
                ->exists();
            if ($activeOptions) {
                throw new RateSheetImportException('Ci sono opzioni attive su questo listino: confermale o annullale prima di eliminarlo.');
            }

            $this->unpublish($sheet);

            if ($package) {
                $other = HotelRateSheet::where('hotel_id', $sheet->hotel_id)->whereKeyNot($sheet->id)->latest('imported_at')->first();
                $other ? $package->update(['hotel_rate_sheet_id' => $other->id]) : $package->delete();
            }

            $path = $sheet->file_path;
            $sheet->delete();
            DB::afterCommit(fn () => Storage::disk('local')->delete($path));
        });
    }

    private function syncAllotment(HotelRateSheet $sheet, HotelRateSheetRoom $room): ?string
    {
        $values = ['start_date' => $sheet->stay_from, 'end_date' => $sheet->stay_to, 'rooms' => $room->allotment];
        $own = RoomAllotment::where('hotel_rate_sheet_room_id', $room->id)->first();

        $overlapping = RoomAllotment::where('room_type_id', $room->room_type_id)
            ->when($own, fn ($query) => $query->whereKeyNot($own->id))
            ->whereDate('start_date', '<=', $sheet->stay_to)
            ->whereDate('end_date', '>=', $sheet->stay_from)
            ->exists();

        if ($overlapping) {
            $own?->delete();

            return "{$room->source_name}: esistono già allotment nel periodo del listino, quantità importata non caricata.";
        }

        $own
            ? $own->update($values)
            : RoomAllotment::create([...$values, 'room_type_id' => $room->room_type_id, 'hotel_rate_sheet_room_id' => $room->id, 'notes' => 'Da listino '.$sheet->original_filename]);

        return null;
    }

    private function syncPackage(HotelRateSheet $sheet, Hotel $hotel): Package
    {
        $package = Package::withTrashed()
            ->where('hotel_id', $hotel->id)
            ->whereIn('hotel_rate_sheet_id', HotelRateSheet::where('hotel_id', $hotel->id)->select('id'))
            ->first() ?? new Package(['offer' => PackageOffer::HotelOnly, 'destination_id' => $hotel->destination_id, 'hotel_id' => $hotel->id]);

        $package->fill([
            'hotel_rate_sheet_id' => $sheet->id,
            'board' => $sheet->board,
            'valid_from' => $sheet->stay_from,
            'valid_to' => $sheet->stay_to,
            'cancellation_policy' => collect($sheet->conditions['cancellation'] ?? [])
                ->map(fn (array $rule) => collect([$rule['from'], $rule['to']])->filter()->implode(' → ').': '.$rule['charge'])
                ->implode("\n") ?: null,
            'is_active' => true,
        ]);
        $package->deleted_at = null;
        $package->save();

        return $package;
    }
}

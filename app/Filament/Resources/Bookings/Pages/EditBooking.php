<?php

namespace App\Filament\Resources\Bookings\Pages;

use App\Filament\Resources\Bookings\BookingResource;
use App\Services\BookingService;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditBooking extends EditRecord
{
    protected static string $resource = BookingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    /**
     * Salvataggio con controllo di disponibilità quando la pratica torna a
     * impegnare camere o posti volo.
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return app(BookingService::class)->adminUpdate($record, $data);
        } catch (ValidationException $e) {
            Notification::make()->danger()->title('Modifica non salvata')->body(collect($e->errors())->flatten()->implode(' '))->persistent()->send();

            $this->halt();
        }
    }
}

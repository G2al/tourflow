<?php

namespace App\Filament\Resources\SoloLand\Pages;

use App\Filament\Resources\SoloLand\Actions\ImportRatesAction;
use App\Filament\Resources\SoloLand\SoloLandResource;
use Filament\Resources\Pages\ListRecords;

class ListSoloLand extends ListRecords
{
    protected static string $resource = SoloLandResource::class;

    protected ?string $subheading = 'Carica il PDF del fornitore: destinazione, hotel, camere e quote si creano da soli. Controlla e poi pubblica.';

    protected function getHeaderActions(): array
    {
        return [
            ImportRatesAction::make(),
        ];
    }
}

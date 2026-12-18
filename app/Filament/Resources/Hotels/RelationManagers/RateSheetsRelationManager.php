<?php

namespace App\Filament\Resources\Hotels\RelationManagers;

use App\Models\HotelRateSheet;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Listini importati da PDF: solo consultazione. Il dettaglio mostra una
 * riga per camera e periodo con quote, release, allotment e condizioni.
 */
class RateSheetsRelationManager extends RelationManager
{
    protected static string $relationship = 'rateSheets';

    protected static ?string $title = 'Listini importati';

    protected static ?string $modelLabel = 'listino';

    protected static ?string $pluralModelLabel = 'listini';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('original_filename')
            ->modifyQueryUsing(fn ($query) => $query->with('importer')->withCount(['rooms', 'bands']))
            ->columns([
                TextColumn::make('original_filename')
                    ->label('File')
                    ->description(fn (HotelRateSheet $record) => 'Importato il '.$record->imported_at->format('d/m/Y H:i').' da '.($record->importer?->name ?? '—')),
                TextColumn::make('sale_from')
                    ->label('Vendita')
                    ->state(fn (HotelRateSheet $record) => $record->sale_from->format('d/m/Y').' – '.$record->sale_to->format('d/m/Y')),
                TextColumn::make('stay_from')
                    ->label('Soggiorno')
                    ->state(fn (HotelRateSheet $record) => $record->stay_from->format('d/m/Y').' – '.$record->stay_to->format('d/m/Y')),
                TextColumn::make('board')
                    ->label('Trattamento')
                    ->description(fn (HotelRateSheet $record) => $record->currency),
                TextColumn::make('rooms_count')
                    ->label('Camere'),
                TextColumn::make('bands_count')
                    ->label('Fasce'),
                TextColumn::make('anomalies')
                    ->label('Anomalie')
                    ->state(fn (HotelRateSheet $record) => count($record->anomalies ?? []))
                    ->badge()
                    ->color(fn (int $state) => $state > 0 ? 'warning' : 'success'),
                TextColumn::make('status')
                    ->label('Stato')
                    ->state('Non pubblicato')
                    ->badge()
                    ->color('gray'),
            ])
            ->recordActions([
                Action::make('rates')
                    ->label('Quote')
                    ->icon('heroicon-o-table-cells')
                    ->modalHeading(fn (HotelRateSheet $record) => 'Listino '.$record->source_hotel_name)
                    ->modalWidth('7xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Chiudi')
                    ->modalContent(fn (HotelRateSheet $record) => view('filament.hotels.rate-sheet', [
                        'sheet' => $record->load('rooms.bands', 'rooms.roomType'),
                    ])),
            ]);
    }
}

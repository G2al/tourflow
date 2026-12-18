<?php

namespace App\Filament\Resources\SoloLand\Tables;

use App\Filament\Resources\Hotels\Pages\EditHotel;
use App\Models\HotelRateSheet;
use App\Services\RateSheets\RateSheetImportException;
use App\Services\RateSheets\RateSheetPublisher;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class SoloLandTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['hotel.destination', 'importer'])->withCount(['rooms', 'bands']))
            ->defaultSort('imported_at', 'desc')
            ->emptyStateHeading('Nessun listino')
            ->emptyStateDescription('Clicca «Importa quote» e carica il PDF del fornitore.')
            ->columns([
                TextColumn::make('hotel.name')
                    ->label('Hotel')
                    ->weight('bold')
                    ->searchable()
                    ->sortable()
                    ->description(fn (HotelRateSheet $record) => collect([$record->hotel?->destination?->name, $record->hotel?->destination?->country])->filter()->implode(', ')),
                TextColumn::make('stay_from')
                    ->label('Soggiorni')
                    ->state(fn (HotelRateSheet $record) => $record->stay_from->format('d/m/Y').' – '.$record->stay_to->format('d/m/Y'))
                    ->description(fn (HotelRateSheet $record) => 'Vendibile '.$record->sale_from->format('d/m/Y').' – '.$record->sale_to->format('d/m/Y')),
                TextColumn::make('board')
                    ->label('Trattamento')
                    ->description(fn (HotelRateSheet $record) => $record->rooms_count.' camere · '.$record->bands_count.' fasce'),
                TextColumn::make('anomalies')
                    ->label('Anomalie')
                    ->state(fn (HotelRateSheet $record) => count($record->anomalies ?? []))
                    ->badge()
                    ->color(fn (int $state) => $state > 0 ? 'warning' : 'success')
                    ->tooltip(fn (HotelRateSheet $record) => $record->anomalies ? '• '.implode("\n• ", $record->anomalies) : 'Nessuna anomalia'),
                TextColumn::make('published_at')
                    ->label('Stato')
                    ->state(fn (HotelRateSheet $record) => $record->isPublished() ? 'In vendita' : 'Non pubblicato')
                    ->description(fn (HotelRateSheet $record) => $record->published_at ? 'dal '.$record->published_at->format('d/m/Y H:i') : null)
                    ->badge()
                    ->color(fn (HotelRateSheet $record) => $record->isPublished() ? 'success' : 'gray'),
                TextColumn::make('original_filename')
                    ->label('File')
                    ->limit(28)
                    ->tooltip(fn (HotelRateSheet $record) => $record->original_filename)
                    ->description(fn (HotelRateSheet $record) => 'Importato il '.$record->imported_at->format('d/m/Y H:i').' da '.($record->importer?->name ?? '—'))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('published_at')
                    ->label('Stato')
                    ->nullable()
                    ->trueLabel('In vendita')
                    ->falseLabel('Non pubblicati'),
            ])
            ->recordActions([
                Action::make('rates')
                    ->label('Quote')
                    ->icon(Heroicon::OutlinedTableCells)
                    ->modalHeading(fn (HotelRateSheet $record) => 'Listino '.$record->source_hotel_name)
                    ->modalDescription(fn (HotelRateSheet $record) => 'File: '.$record->original_filename)
                    ->modalWidth('7xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Chiudi')
                    ->modalContent(fn (HotelRateSheet $record) => view('filament.hotels.rate-sheet', [
                        'sheet' => $record->load('rooms.bands', 'rooms.roomType'),
                    ])),
                Action::make('publish')
                    ->label(fn (HotelRateSheet $record) => $record->isPublished() ? 'Aggiorna' : 'Pubblica')
                    ->icon(Heroicon::OutlinedRocketLaunch)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Pubblica Solo Land')
                    ->modalDescription('Attiva destinazione, hotel e camere del listino, crea o aggiorna il pacchetto Solo soggiorno e carica le quantità del listino come allotment. Le regole bambini, release e penali sono provvisorie (config/rate_sheets.php).')
                    ->action(function (HotelRateSheet $record, RateSheetPublisher $publisher): void {
                        try {
                            $conflicts = $publisher->publish($record);
                        } catch (RateSheetImportException $e) {
                            Notification::make()->danger()->title('Pubblicazione non eseguita')->body($e->getMessage())->persistent()->send();

                            return;
                        }

                        Notification::make()
                            ->title('Solo Land pubblicato')
                            ->body($conflicts ? 'Conflitti di inventario: '.implode(' · ', $conflicts) : 'Tariffe e disponibilità del listino sono in vendita.')
                            ->{$conflicts ? 'warning' : 'success'}()
                            ->persistent()
                            ->send();
                    }),
                ActionGroup::make([
                    Action::make('supplementNames')
                        ->label('Nomi dei supplementi')
                        ->icon(Heroicon::OutlinedPencilSquare)
                        ->visible(fn (HotelRateSheet $record) => ! empty($record->conditions['dinners']))
                        ->modalHeading('Nomi dei supplementi mostrati al cliente')
                        ->modalDescription('Lascia vuoto per usare il testo del listino. Prezzi e date non cambiano.')
                        ->schema(fn (HotelRateSheet $record) => collect($record->conditions['dinners'] ?? [])->map(fn (array $dinner, int $i) => Grid::make(2)->schema([
                            TextInput::make("dinners.{$i}.name")
                                ->label('Nome italiano')
                                ->placeholder($dinner['label'])
                                ->helperText(($dinner['date'] ? Carbon::parse($dinner['date'])->format('d/m/Y').' · ' : '').'listino: '.$dinner['label'])
                                ->maxLength(100),
                            TextInput::make("dinners.{$i}.name_en")
                                ->label('Nome inglese')
                                ->maxLength(100),
                        ]))->all())
                        ->fillForm(fn (HotelRateSheet $record) => ['dinners' => collect($record->conditions['dinners'] ?? [])
                            ->map(fn (array $dinner) => ['name' => $dinner['name'] ?? null, 'name_en' => $dinner['name_en'] ?? null])->all()])
                        ->action(function (HotelRateSheet $record, array $data): void {
                            $conditions = $record->conditions;
                            foreach ($conditions['dinners'] ?? [] as $i => $dinner) {
                                $conditions['dinners'][$i]['name'] = trim((string) ($data['dinners'][$i]['name'] ?? '')) ?: null;
                                $conditions['dinners'][$i]['name_en'] = trim((string) ($data['dinners'][$i]['name_en'] ?? '')) ?: null;
                            }
                            $record->update(['conditions' => $conditions]);
                            Notification::make()->success()->title('Nomi dei supplementi salvati')->send();
                        }),
                    Action::make('hotel')
                        ->label('Scheda hotel (foto, descrizione, camere)')
                        ->icon(Heroicon::OutlinedBuildingOffice2)
                        ->url(fn (HotelRateSheet $record) => EditHotel::getUrl(['record' => $record->hotel_id])),
                    Action::make('unpublish')
                        ->label('Ritira dalla vendita')
                        ->icon(Heroicon::OutlinedPauseCircle)
                        ->color('danger')
                        ->visible(fn (HotelRateSheet $record) => $record->isPublished())
                        ->requiresConfirmation()
                        ->modalDescription('Il pacchetto viene disattivato e le quantità importate tolte dall\'inventario. Le pratiche già fatte restano valide.')
                        ->action(function (HotelRateSheet $record, RateSheetPublisher $publisher): void {
                            $publisher->unpublish($record);
                            Notification::make()->success()->title('Listino ritirato dalla vendita')->send();
                        }),
                    Action::make('delete')
                        ->label('Elimina listino')
                        ->icon(Heroicon::OutlinedTrash)
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading(fn (HotelRateSheet $record) => 'Eliminare il listino di '.$record->hotel?->name.'?')
                        ->modalDescription('Il listino viene ritirato dalla vendita e cancellato con tutte le sue quote e il PDF. Hotel, destinazione, camere e pratiche già fatte restano. Potrai reimportare lo stesso PDF.')
                        ->modalSubmitActionLabel('Elimina')
                        ->action(function (HotelRateSheet $record, RateSheetPublisher $publisher): void {
                            try {
                                $publisher->delete($record);
                            } catch (RateSheetImportException $e) {
                                Notification::make()->danger()->title('Listino non eliminato')->body($e->getMessage())->persistent()->send();

                                return;
                            }
                            Notification::make()->success()->title('Listino eliminato')->send();
                        }),
                ]),
            ]);
    }
}

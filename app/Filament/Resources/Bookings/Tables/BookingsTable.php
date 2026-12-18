<?php

namespace App\Filament\Resources\Bookings\Tables;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\BookingItem;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class BookingsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['items.hotel', 'agency'])
                ->withCount('passengers')
                ->withMin('items as first_service_date', 'start_date'))
            ->defaultSort('created_at', 'desc')
            ->recordUrl(fn (Booking $record) => route('filament.admin.resources.bookings.view', $record))
            ->columns([
                TextColumn::make('code')
                    ->label('Pratica')
                    ->searchable()
                    ->weight('bold')
                    ->copyable()
                    ->description(fn (Booking $record) => $record->created_at->format('d/m/Y H:i')),
                // Servizio principale in chiaro (hotel o titolo), tipo e date sotto.
                TextColumn::make('services')
                    ->label('Servizio')
                    ->state(fn (Booking $record) => static::serviceName($record->items->first()))
                    ->description(fn (Booking $record) => static::serviceDetails($record))
                    ->weight('medium')
                    ->wrap()
                    ->extraAttributes(['style' => 'min-width:220px;max-width:300px']),
                TextColumn::make('first_service_date')
                    ->label('Arrivo')
                    ->date('d/m/Y')
                    ->description(fn (Booking $record) => ($nights = $record->items->first()?->nights) ? $nights.' notti' : null)
                    ->sortable(),
                TextColumn::make('contact_last_name')
                    ->label('Referente')
                    ->formatStateUsing(fn (Booking $record) => $record->contactFullName())
                    ->description(fn (Booking $record) => $record->contact_phone)
                    ->searchable(['contact_first_name', 'contact_last_name', 'contact_email', 'contact_phone']),
                TextColumn::make('agency.company_name')
                    ->label('Agenzia')
                    ->placeholder('Cliente diretto')
                    ->searchable(),
                TextColumn::make('passengers_count')
                    ->label('Pax')
                    ->alignCenter(),
                TextColumn::make('total')
                    ->label('Totale')
                    ->money('EUR')
                    ->description(fn (Booking $record) => $record->isAgencyBooking() ? 'dovuto € '.number_format((float) $record->amount_due, 2, ',', '.') : null)
                    ->sortable(),
                TextColumn::make('status')
                    ->label('Stato')
                    ->badge()
                    ->description(fn (Booking $record) => $record->status === BookingStatus::Option && $record->option_expires_at
                        ? ($record->isOptionExpired() ? 'scaduta' : 'scade '.$record->option_expires_at->diffForHumans())
                        : null),
                IconColumn::make('proforma_viewed_at')
                    ->label('Proforma letta')
                    ->state(fn (Booking $record) => $record->isAgencyBooking() ? $record->proforma_viewed_at !== null : null)
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Stato')
                    ->multiple()
                    ->options(BookingStatus::class),
                TernaryFilter::make('agency')
                    ->label('Provenienza')
                    ->trueLabel('Agenzie')
                    ->falseLabel('Clienti diretti')
                    ->queries(
                        true: fn (Builder $query) => $query->whereNotNull('agency_id'),
                        false: fn (Builder $query) => $query->whereNull('agency_id'),
                    ),
                Filter::make('first_service_date')
                    ->label('Partenza')
                    ->schema([
                        DatePicker::make('from')->label('Partenza dal'),
                        DatePicker::make('until')->label('Partenza al'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $date) => $q->whereHas('items', fn ($i) => $i->whereDate('start_date', '>=', $date)))
                        ->when($data['until'] ?? null, fn ($q, $date) => $q->whereHas('items', fn ($i) => $i->whereDate('start_date', '<=', $date)))),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }

    private static function serviceName(?BookingItem $item): string
    {
        if ($item === null) {
            return '—';
        }

        return $item->hotel?->name ?? $item->title;
    }

    /** Tipo di servizio, destinazione/periodo e numero di servizi aggiuntivi. */
    private static function serviceDetails(Booking $record): ?string
    {
        $item = $record->items->first();
        if ($item === null) {
            return null;
        }

        $dates = $item->start_date?->format('d/m').($item->end_date && ! $item->end_date->equalTo($item->start_date) ? '–'.$item->end_date->format('d/m/Y') : '');
        $others = $record->items->count() - 1;

        return collect([
            $item->mode->getLabel(),
            $dates,
            $others > 0 ? '+'.$others.($others === 1 ? ' altro servizio' : ' altri servizi') : null,
        ])->filter()->implode(' · ');
    }
}

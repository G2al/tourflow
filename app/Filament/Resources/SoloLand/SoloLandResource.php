<?php

namespace App\Filament\Resources\SoloLand;

use App\Filament\Resources\SoloLand\Pages\ListSoloLand;
use App\Filament\Resources\SoloLand\Tables\SoloLandTable;
use App\Models\HotelRateSheet;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Solo Land: listini hotel importati da PDF. Da qui si importa, si
 * controllano le quote e si pubblica; hotel, destinazione e camere
 * vengono creati dall'import e restano nel Catalogo come archivio comune.
 */
class SoloLandResource extends Resource
{
    protected static ?string $model = HotelRateSheet::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSun;

    protected static string|UnitEnum|null $navigationGroup = 'Solo Land';

    protected static ?string $navigationLabel = 'Listini quote';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'listino Solo Land';

    protected static ?string $pluralModelLabel = 'Solo Land';

    protected static ?string $slug = 'solo-land';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return SoloLandTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSoloLand::route('/'),
        ];
    }
}

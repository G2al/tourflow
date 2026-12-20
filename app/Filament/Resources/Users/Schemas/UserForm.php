<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Enums\UserRole;
use App\Models\Setting;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Account')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('name')
                            ->label('Nome e cognome (operatore)')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('email')
                            ->label('Email')
                            ->email()
                            ->required()
                            ->unique(ignoreRecord: true)
                            ->maxLength(255),
                        TextInput::make('phone')
                            ->label('Telefono')
                            ->tel()
                            ->maxLength(30),
                        Select::make('role')
                            ->label('Ruolo')
                            ->options(UserRole::class)
                            ->default(UserRole::Agency)
                            ->required()
                            ->live(),
                        TextInput::make('password')
                            ->label('Password')
                            ->password()
                            ->revealable()
                            ->minLength(8)
                            ->required(fn (string $operation) => $operation === 'create')
                            ->dehydrated(fn (?string $state) => filled($state))
                            ->helperText(fn (string $operation) => $operation === 'edit' ? 'Lascia vuoto per non modificarla.' : null),
                        Toggle::make('is_active')
                            ->label('Attivo')
                            ->helperText('Un utente disattivato non può accedere.')
                            ->default(true)
                            ->inline(false),
                    ]),
                Section::make('Dati agenzia')
                    ->relationship('agency')
                    ->visible(fn (Get $get) => self::isAgency($get('role')))
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('fee_percent')
                            ->label('Fee agenzia')
                            ->helperText(fn () => 'Lascia vuoto per usare la fee predefinita ('.Setting::get('default_agency_fee_percent').'%).')
                            ->suffix('%')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(100),
                        TextInput::make('deposit_percent')
                            ->label('Acconto sui pacchetti')
                            ->helperText(fn () => 'Lascia vuoto per usare l\'acconto predefinito ('.Setting::get('deposit_percent').'%).')
                            ->suffix('%')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(100),
                        TextInput::make('max_daily_bookings')
                            ->label('Massimo pratiche al giorno')
                            ->helperText('Opzioni e conferme che bloccano disponibilità. Vuoto = nessun limite.')
                            ->integer()
                            ->minValue(1),
                        TextEntry::make('coins')
                            ->label('Queen Coins')
                            ->state(fn ($record) => $record ? $record->coinsBalance().' coin (1 coin = 1 €, +1 per ogni pratica saldata)' : '—'),
                        TextInput::make('company_name')
                            ->label('Ragione sociale')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('vat_number')
                            ->label('Partita IVA')
                            ->helperText('Partita IVA oppure codice fiscale.')
                            ->requiredWithout('tax_code')
                            ->unique(ignoreRecord: true)
                            ->maxLength(20),
                        TextInput::make('tax_code')
                            ->label('Codice fiscale')
                            ->requiredWithout('vat_number')
                            ->maxLength(20),
                        TextInput::make('license_number')
                            ->label('Licenza / autorizzazione')
                            ->maxLength(255),
                        TextInput::make('address')
                            ->label('Indirizzo')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),
                        TextInput::make('city')
                            ->label('Città')
                            ->required(),
                        TextInput::make('zip_code')
                            ->label('CAP')
                            ->required()
                            ->maxLength(10),
                        TextInput::make('province')
                            ->label('Provincia')
                            ->required()
                            ->maxLength(5),
                        TextInput::make('country')
                            ->label('Nazione (ISO)')
                            ->default('IT')
                            ->length(2),
                        TextInput::make('phone')
                            ->label('Telefono agenzia')
                            ->required()
                            ->tel(),
                        TextInput::make('email')
                            ->label('Email agenzia')
                            ->required()
                            ->email(),
                        TextInput::make('pec')
                            ->label('PEC')
                            ->email(),
                        TextInput::make('sdi_code')
                            ->label('Codice SDI')
                            ->maxLength(10),
                        TextInput::make('contact_person')
                            ->label('Referente')
                            ->maxLength(255),
                    ]),
            ]);
    }

    private static function isAgency(mixed $role): bool
    {
        return ($role instanceof UserRole ? $role : UserRole::tryFrom((string) $role)) === UserRole::Agency;
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Nome azienda: sostituisce solo i vecchi valori "TourFlow" salvati nelle
 * impostazioni. Valori personalizzati diversi restano invariati.
 */
return new class extends Migration
{
    private const OLD = ['TourFlow', 'TourFlow Viaggi', 'TourFlow Viaggi Srl'];

    public function up(): void
    {
        DB::table('settings')->whereIn('key', ['company_name', 'bank_beneficiary'])->whereIn('value', self::OLD)->update(['value' => 'Queen Travel']);
        Cache::forget('settings');
    }

    public function down(): void
    {
        // Irreversibile di proposito: non si torna al vecchio nome.
    }
};

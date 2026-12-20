<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Richieste Queen Travel (dicembre 2026), solo modifiche additive:
 * - passeggeri: data di nascita facoltativa (Solo Land: basta l'età dei
 *   bambini), luogo di nascita e residenza del 1° adulto dei pacchetti;
 * - agenzie: P.IVA oppure codice fiscale, acconto e limite giornaliero
 *   personalizzati;
 * - Queen Coins: 1 coin per ogni pratica saldata da un'agenzia;
 * - validità preventivo: 0 = nessuna scadenza.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_passengers', function (Blueprint $table) {
            $table->date('birth_date')->nullable()->change();
            $table->unsignedTinyInteger('age')->nullable()->after('birth_date');
            $table->string('birth_place')->nullable()->after('age');
            $table->string('birth_place_code', 4)->nullable()->after('birth_place');
            $table->string('residence_address')->nullable()->after('document_expiry');
            $table->string('residence_city')->nullable()->after('residence_address');
            $table->string('residence_zip', 10)->nullable()->after('residence_city');
        });

        Schema::table('agencies', function (Blueprint $table) {
            $table->string('vat_number', 20)->nullable()->change();
            $table->decimal('deposit_percent', 5, 2)->nullable()->after('fee_percent');
            $table->unsignedSmallInteger('max_daily_bookings')->nullable()->after('deposit_percent');
        });

        Schema::create('agency_coin_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->integer('amount');
            $table->string('reason');
            $table->timestamps();
        });

        // Il vecchio predefinito (7 giorni) diventa 0 = il preventivo non scade.
        DB::table('settings')->where('key', 'quote_validity_days')->where('value', '7')->update(['value' => '0']);
        Cache::forget('settings');
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_coin_transactions');

        Schema::table('agencies', function (Blueprint $table) {
            $table->dropColumn(['deposit_percent', 'max_daily_bookings']);
        });

        Schema::table('booking_passengers', function (Blueprint $table) {
            $table->dropColumn(['age', 'birth_place', 'birth_place_code', 'residence_address', 'residence_city', 'residence_zip']);
        });
    }
};

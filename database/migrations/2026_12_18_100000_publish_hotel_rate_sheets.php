<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pubblicazione dei listini importati come Solo Land:
 * - il listino ha data di pubblicazione e regole commerciali provvisorie;
 * - il pacchetto può prendere le tariffe dal listino invece che dai periodi;
 * - gli allotment ricordano da quale camera di listino provengono;
 * - le tipologie create dall'import non entrano nei pacchetti manuali.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hotel_rate_sheets', function (Blueprint $table) {
            $table->timestamp('published_at')->nullable()->after('imported_at');
            $table->json('rules')->nullable()->after('anomalies');
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->foreignId('hotel_rate_sheet_id')->nullable()->after('hotel_id')->constrained()->nullOnDelete();
        });

        Schema::table('room_allotments', function (Blueprint $table) {
            $table->foreignId('hotel_rate_sheet_room_id')->nullable()->after('room_type_id')->constrained()->cascadeOnDelete();
        });

        Schema::table('room_types', function (Blueprint $table) {
            $table->boolean('rate_sheet_only')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('room_types', fn (Blueprint $table) => $table->dropColumn('rate_sheet_only'));
        Schema::table('room_allotments', fn (Blueprint $table) => $table->dropConstrainedForeignId('hotel_rate_sheet_room_id'));
        Schema::table('packages', fn (Blueprint $table) => $table->dropConstrainedForeignId('hotel_rate_sheet_id'));
        Schema::table('hotel_rate_sheets', fn (Blueprint $table) => $table->dropColumn(['published_at', 'rules']));
    }
};

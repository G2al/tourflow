<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Listini contrattuali importati per hotel: testata con finestre di vendita
 * e soggiorno, una riga per camera (con l'unica assegnazione contrattuale)
 * e le fasce tariffarie della camera. Non toccano allotment né pacchetti.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hotel_rate_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hotel_id')->constrained()->cascadeOnDelete();
            $table->string('source_hotel_name');
            $table->string('city')->nullable();
            $table->string('board')->nullable();
            $table->string('currency', 8)->nullable();
            $table->date('sale_from');
            $table->date('sale_to');
            $table->date('stay_from');
            $table->date('stay_to');
            $table->json('child_bands')->nullable();
            $table->json('conditions')->nullable();
            $table->json('anomalies')->nullable();
            $table->string('original_filename');
            $table->string('file_path');
            $table->char('file_hash', 64);
            $table->unsignedInteger('file_size');
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('imported_at');
            $table->timestamps();

            $table->unique(['hotel_id', 'file_hash']);
        });

        Schema::create('hotel_rate_sheet_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hotel_rate_sheet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('room_type_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source_name');
            $table->unsignedSmallInteger('allotment');
            $table->unsignedTinyInteger('capacity');
            $table->json('occupancy')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['hotel_rate_sheet_id', 'room_type_id']);
        });

        Schema::create('hotel_rate_sheet_bands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hotel_rate_sheet_room_id')->constrained()->cascadeOnDelete();
            $table->string('season')->nullable();
            $table->date('stay_from');
            $table->date('stay_to');
            $table->unsignedSmallInteger('release_days');
            foreach (['sgl', 'dbl', 'tpl', 'chd1', 'chd2', 'chd3'] as $column) {
                $table->string($column.'_status', 8);
                $table->decimal($column.'_amount', 10, 2)->nullable();
            }
            $table->timestamps();

            $table->index(['hotel_rate_sheet_room_id', 'stay_from', 'stay_to'], 'rate_bands_room_stay_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hotel_rate_sheet_bands');
        Schema::dropIfExists('hotel_rate_sheet_rooms');
        Schema::dropIfExists('hotel_rate_sheets');
    }
};

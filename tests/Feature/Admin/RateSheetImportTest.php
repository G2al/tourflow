<?php

namespace Tests\Feature\Admin;

use App\Enums\RateCellStatus;
use App\Filament\Resources\Hotels\Pages\EditHotel;
use App\Filament\Resources\Hotels\Pages\ListHotels;
use App\Filament\Resources\Hotels\RelationManagers\RateSheetsRelationManager;
use App\Models\Destination;
use App\Models\Hotel;
use App\Models\HotelRateSheet;
use App\Models\HotelRateSheetBand;
use App\Models\RoomType;
use App\Services\Inventory;
use App\Services\RateSheets\ParsedRateSheet;
use App\Services\RateSheets\RateSheetImporter;
use App\Services\RateSheets\RateSheetImportException;
use App\Services\RateSheets\RateSheetPdfReader;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;

/**
 * Import del listino reale (listino.pdf, privato e fuori da Git): se il
 * file non c'è i test sono saltati.
 */
class RateSheetImportTest extends AdminTestCase
{
    private string $pdf;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pdf = base_path('listino.pdf');
        if (! is_file($this->pdf)) {
            $this->markTestSkipped('listino.pdf non presente.');
        }

        Storage::fake(RateSheetImporter::DISK);
    }

    public function test_parser_reads_the_sample_price_list(): void
    {
        $sheet = app(RateSheetPdfReader::class)->read($this->pdf);

        $this->assertSame('SPO Sunny Days El Palacio Resort & Spa', $sheet->hotelName);
        $this->assertSame(['2026-12-01', '2026-12-20', '2026-12-01', '2027-10-31'], [$sheet->saleFrom, $sheet->saleTo, $sheet->stayFrom, $sheet->stayTo]);
        $this->assertSame(['ALL INCLUSIVE', 'EUR'], [$sheet->board, $sheet->currency]);
        $this->assertCount(5, $sheet->rooms);
        $this->assertSame(60, $sheet->bandCount());
        $this->assertSame([7, 1, 1, 1, 1], array_column($sheet->rooms, 'allotment'));
        $this->assertSame([12, 12, 12, 12, 12], array_map(fn ($room) => count($room['bands']), $sheet->rooms));

        $first = $sheet->rooms[0]['bands'][0];
        $this->assertSame('Standard Room Lagoon - pool view', $sheet->rooms[0]['name']);
        $this->assertSame([7, '66.00', '41.00', '39.00'], [$first['release_days'], $first['sgl_amount'], $first['dbl_amount'], $first['tpl_amount']]);
        $this->assertSame(['free', 'free', 'price', '21.00'], [$first['chd1_status'], $first['chd2_status'], $first['chd3_status'], $first['chd3_amount']]);

        $august = collect($sheet->rooms[2]['bands'])->firstWhere('stay_from', '2027-08-01');
        $this->assertSame(['empty', 'empty', 'price', '31.00'], [$august['chd1_status'], $august['chd2_status'], $august['chd3_status'], $august['chd3_amount']]);
        $this->assertSame('Summer', $august['season']);

        foreach ($sheet->rooms[4]['bands'] as $band) {
            $this->assertSame(['na', 'na', 'na', 'na'], [$band['tpl_status'], $band['chd1_status'], $band['chd2_status'], $band['chd3_status']]);
        }

        // Sea View Standard e Deluxe hanno prezzi uguali ma restano camere distinte.
        $this->assertSame(array_column($sheet->rooms[1]['bands'], 'dbl_amount'), array_column($sheet->rooms[3]['bands'], 'dbl_amount'));
        $this->assertNotSame($sheet->rooms[1]['name'], $sheet->rooms[3]['name']);

        $this->assertCount(3, $sheet->conditions['dinners']);
        $this->assertSame(['2026-12-24', true, '120.00', false], [
            $sheet->conditions['dinners'][0]['date'],
            $sheet->conditions['dinners'][1]['adult']['mandatory'],
            $sheet->conditions['dinners'][1]['adult']['amount'],
            $sheet->conditions['dinners'][2]['adult']['mandatory'],
        ]);
        $this->assertCount(3, $sheet->conditions['cancellation']);
        $this->assertCount(5, $sheet->conditions['children']['rules']);
        $this->assertNotEmpty($sheet->conditions['beds']);
        $this->assertStringContainsString('Children from 06', $sheet->conditions['original_text']);
        $this->assertNotEmpty(preg_grep('/celle vuote/', $sheet->anomalies));
        $this->assertNotEmpty(preg_grep('/Età bambini/', $sheet->anomalies));
    }

    public function test_import_saves_the_price_list_without_touching_inventory_or_packages(): void
    {
        $hotel = $this->hotel();
        $existing = $hotel->roomTypes()->create(['name' => 'Standard Room - Sea view', 'supplement' => 15, 'max_occupancy' => 4, 'is_active' => true]);
        $existing->allotments()->create(['start_date' => '2026-12-01', 'end_date' => '2027-10-31', 'rooms' => 4]);
        $before = $this->operationalSnapshot();
        $available = app(Inventory::class)->roomsAvailable($existing, Carbon::parse('2027-01-10'), Carbon::parse('2027-01-11'));

        $result = $this->importer()->import($hotel, $this->pdf, 'listino.pdf', $this->admin());

        $this->assertFalse($result->duplicate);
        $this->assertSame(4, $result->createdRoomTypes);
        $this->assertSame(60, $result->sheet->bands()->count());
        $this->assertSame([7, 1, 1, 1, 1], $result->sheet->rooms->pluck('allotment')->all());
        $this->assertSame($this->admin()->id, $result->sheet->imported_by);
        $this->assertSame(hash_file('sha256', $this->pdf), $result->sheet->file_hash);
        Storage::disk(RateSheetImporter::DISK)->assertExists($result->sheet->file_path);

        // Tipologia esistente abbinata e non alterata; le altre create inattive.
        $existing->refresh();
        $this->assertSame([true, '15.00', 4], [$existing->is_active, $existing->supplement, $existing->max_occupancy]);
        $this->assertSame($existing->id, $result->sheet->rooms[1]->room_type_id);
        $created = RoomType::where('hotel_id', $hotel->id)->whereKeyNot($existing->id)->get();
        $this->assertCount(4, $created);
        $this->assertTrue($created->every(fn (RoomType $type) => ! $type->is_active && (float) $type->supplement === 0.0));
        $this->assertSame(2, $created->firstWhere('name', 'Elite Room')->max_occupancy);

        $band = HotelRateSheetBand::whereDate('stay_from', '2027-08-01')->where('chd1_status', RateCellStatus::Empty)->sole();
        $this->assertSame('31.00', $band->chd3_amount);

        $this->assertEquals($before, $this->operationalSnapshot());
        $this->assertSame($available, app(Inventory::class)->roomsAvailable($existing, Carbon::parse('2027-01-10'), Carbon::parse('2027-01-11')));
    }

    public function test_reimport_of_the_same_file_is_a_no_op_and_a_different_file_is_a_separate_sheet(): void
    {
        $hotel = $this->hotel();
        $first = $this->importer()->import($hotel, $this->pdf, 'listino.pdf', $this->admin());

        $renamed = $this->importer()->import($hotel, $this->pdf, 'copia rinominata.pdf', $this->admin());
        $this->assertTrue($renamed->duplicate);
        $this->assertTrue($renamed->sheet->is($first->sheet));
        $this->assertSame(1, HotelRateSheet::count());
        $this->assertSame(5, RoomType::where('hotel_id', $hotel->id)->count());

        $copy = tempnam(sys_get_temp_dir(), 'rate').'.pdf';
        file_put_contents($copy, file_get_contents($this->pdf)."\n% revisione\n");
        try {
            $second = $this->importer()->import($hotel, $copy, 'listino v2.pdf', $this->admin());
        } finally {
            @unlink($copy);
        }

        $this->assertFalse($second->duplicate);
        $this->assertSame(0, $second->createdRoomTypes);
        $this->assertSame(2, HotelRateSheet::count());
        $this->assertSame(5, RoomType::where('hotel_id', $hotel->id)->count());
        $this->assertSame([7, 1, 1, 1, 1], $first->sheet->rooms()->pluck('allotment')->all());
        $this->assertSame([7, 1, 1, 1, 1], $second->sheet->rooms()->pluck('allotment')->all());
    }

    public function test_price_list_of_another_hotel_is_rejected(): void
    {
        $hotel = Hotel::where('name', 'Red Sea Paradise Resort')->firstOrFail();
        $types = RoomType::count();

        try {
            $this->importer()->import($hotel, $this->pdf, 'listino.pdf', $this->admin());
            $this->fail('Import accettato su hotel errato.');
        } catch (RateSheetImportException $e) {
            $this->assertStringContainsString('Sunny Days', $e->getMessage());
        }

        $this->assertSame(0, HotelRateSheet::count());
        $this->assertSame($types, RoomType::count());
    }

    public function test_ambiguous_room_types_stop_the_import(): void
    {
        $hotel = $this->hotel();
        $hotel->roomTypes()->createMany([['name' => 'Elite Room'], ['name' => 'ELITE-ROOM']]);

        $this->expectException(RateSheetImportException::class);
        $this->expectExceptionMessage('Più tipologie');

        $this->importer()->import($hotel, $this->pdf, 'listino.pdf', $this->admin());
    }

    public function test_failure_while_saving_rolls_everything_back(): void
    {
        $hotel = $this->hotel();
        $this->app->instance(RateSheetPdfReader::class, new class extends RateSheetPdfReader
        {
            public function read(string $path): ParsedRateSheet
            {
                $sheet = parent::read($path);
                $rooms = $sheet->rooms;
                $rooms[4]['bands'][11]['release_days'] = null; // viola NOT NULL dopo aver creato camere e fasce

                return new ParsedRateSheet($sheet->hotelName, $sheet->city, $sheet->board, $sheet->currency, $sheet->saleFrom, $sheet->saleTo,
                    $sheet->stayFrom, $sheet->stayTo, $sheet->childBands, $rooms, $sheet->conditions, $sheet->anomalies);
            }
        });

        try {
            $this->importer()->import($hotel, $this->pdf, 'listino.pdf', $this->admin());
            $this->fail('Import riuscito nonostante il guasto.');
        } catch (RuntimeException|QueryException) {
        }

        $this->assertSame(0, HotelRateSheet::count());
        $this->assertSame(0, DB::table('hotel_rate_sheet_bands')->count());
        $this->assertSame(0, RoomType::where('hotel_id', $hotel->id)->count());
        $this->assertSame([], Storage::disk(RateSheetImporter::DISK)->allFiles());
    }

    public function test_unreadable_file_is_rejected(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'rate');
        file_put_contents($file, 'non un pdf');

        try {
            $this->expectException(RateSheetImportException::class);
            $this->importer()->import($this->hotel(), $file, 'finto.pdf', $this->admin());
        } finally {
            @unlink($file);
        }
    }

    public function test_admin_imports_from_the_hotel_page(): void
    {
        $this->actingAs($this->admin());
        $hotel = $this->hotel();

        Livewire::test(EditHotel::class, ['record' => $hotel->id])
            ->callAction('importRates', ['file' => UploadedFile::fake()->createWithContent('listino.pdf', file_get_contents($this->pdf))])
            ->assertHasNoActionErrors()
            ->assertNotified('Listino importato, non pubblicato');

        $this->assertSame(1, $hotel->rateSheets()->count());

        Livewire::test(RateSheetsRelationManager::class, ['ownerRecord' => $hotel, 'pageClass' => EditHotel::class])
            ->assertCanSeeTableRecords($hotel->rateSheets)
            ->mountAction(TestAction::make('rates')->table($hotel->rateSheets()->first()))
            ->assertActionMounted(TestAction::make('rates')->table($hotel->rateSheets()->first()));

        $html = view('filament.hotels.rate-sheet', ['sheet' => $hotel->rateSheets()->first()->load('rooms.bands', 'rooms.roomType')])->render();
        foreach (['Standard Room Lagoon - pool view', '66,00', 'FREE', 'N/A', 'Xmas', 'Free Cancelation', 'non pubblicato', '(inattiva)'] as $text) {
            $this->assertStringContainsString($text, $html);
        }

        $this->get(EditHotel::getUrl(['record' => $hotel]))->assertOk();
    }

    public function test_import_from_the_hotel_list_creates_destination_and_hotel_inactive(): void
    {
        $this->actingAs($this->admin());
        $upload = fn () => UploadedFile::fake()->createWithContent('listino.pdf', file_get_contents($this->pdf));

        Livewire::test(ListHotels::class)
            ->callAction('importRates', ['file' => $upload()])
            ->assertHasNoActionErrors()
            ->assertNotified('Listino importato, non pubblicato');

        $hotel = Hotel::where('name', 'Sunny Days El Palacio Resort & Spa')->sole();
        $this->assertFalse($hotel->is_active);
        $this->assertSame('Hurghada', $hotel->destination->name);
        $this->assertSame(1, Destination::where('name', 'Hurghada')->count()); // destinazione esistente riusata
        $this->assertSame(5, $hotel->roomTypes()->count());
        $this->assertSame(60, $hotel->rateSheets()->sole()->bands()->count());

        Livewire::test(ListHotels::class)
            ->callAction('importRates', ['file' => $upload()])
            ->assertNotified('Listino già importato');
        $this->assertSame(1, Hotel::where('name', 'like', '%Palacio%')->count());
    }

    public function test_import_from_the_list_creates_a_missing_destination(): void
    {
        Destination::where('name', 'Hurghada')->update(['name' => 'Mar Rosso']);

        $result = $this->importer()->importCreatingHotel($this->pdf, 'listino.pdf', $this->admin());

        $this->assertTrue($result->createdHotel && $result->createdDestination);
        $destination = $result->sheet->hotel->destination;
        $this->assertSame(['Hurghada', 'Egitto', false], [$destination->name, $destination->country, $destination->is_active]);
    }

    public function test_import_from_the_list_uses_the_existing_hotel(): void
    {
        $hotel = $this->hotel();

        $result = $this->importer()->importCreatingHotel($this->pdf, 'listino.pdf', $this->admin());

        $this->assertFalse($result->createdHotel);
        $this->assertTrue($result->sheet->hotel->is($hotel));
    }

    private function importer(): RateSheetImporter
    {
        return app(RateSheetImporter::class);
    }

    private function hotel(): Hotel
    {
        return Hotel::create([
            'destination_id' => Destination::where('name', 'Hurghada')->value('id'),
            'name' => 'Sunny Days El Palacio Resort and Spa',
            'stars' => 5,
        ]);
    }

    /** Inventario operativo e pacchetti, che l'import non deve toccare. */
    private function operationalSnapshot(): array
    {
        return [
            DB::table('room_allotments')->orderBy('id')->get()->toArray(),
            DB::table('package_periods')->orderBy('id')->get()->toArray(),
            DB::table('packages')->orderBy('id')->get()->toArray(),
        ];
    }
}

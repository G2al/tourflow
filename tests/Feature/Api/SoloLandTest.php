<?php

namespace Tests\Feature\Api;

use App\Enums\BookingStatus;
use App\Filament\Resources\Packages\Pages\ListPackages;
use App\Filament\Resources\SoloLand\Pages\ListSoloLand;
use App\Mail\BookingMail;
use App\Models\Booking;
use App\Models\Hotel;
use App\Models\HotelRateSheet;
use App\Models\HotelRateSheetBand;
use App\Models\Package;
use App\Models\RoomAllotment;
use App\Models\RoomType;
use App\Models\User;
use App\Services\BookingService;
use App\Services\Inventory;
use App\Services\RateSheets\RateSheetImporter;
use App\Services\RateSheets\RateSheetImportException;
use App\Services\RateSheets\RateSheetPublisher;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * Solo Land da listino El Palacio (listino.pdf reale, privato: test
 * saltati se manca). Data di prenotazione simulata: 15/12/2026.
 */
class SoloLandTest extends ApiTestCase
{
    private const ADULT = '1980-01-01';

    private HotelRateSheet $sheet;

    protected function setUp(): void
    {
        parent::setUp();

        if (! is_file(base_path('listino.pdf'))) {
            $this->markTestSkipped('listino.pdf non presente.');
        }

        Storage::fake(RateSheetImporter::DISK);
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $admin = User::where('role', 'admin')->firstOrFail();
        $this->sheet = app(RateSheetImporter::class)->importCreatingHotel(base_path('listino.pdf'), 'listino.pdf', $admin)->sheet;
        app(RateSheetPublisher::class)->publish($this->sheet);
    }

    public function test_publication_activates_catalog_and_is_idempotent(): void
    {
        $package = $this->package();
        $hotel = $this->sheet->hotel;

        $this->assertTrue($hotel->is_active && $hotel->destination->is_active && $package->is_active);
        $this->assertSame(['hotel_only', 'ALL INCLUSIVE', '2026-12-01', '2027-10-31'], [$package->offer->value, $package->board, $package->valid_from->toDateString(), $package->valid_to->toDateString()]);
        $this->assertTrue($hotel->roomTypes->every->is_active);
        $this->assertNotNull($this->sheet->fresh()->published_at);
        $this->assertSame([7, 1, 1, 1, 1], $this->importedAllotments());

        app(RateSheetPublisher::class)->publish($this->sheet->fresh());

        $this->assertSame(1, Package::where('hotel_id', $hotel->id)->count());
        $this->assertSame([7, 1, 1, 1, 1], $this->importedAllotments());
        $this->assertSame(7, app(Inventory::class)->roomsAvailable($this->type('Standard Room Lagoon - pool view'), Carbon::parse('2027-01-10'), Carbon::parse('2027-01-17')));
    }

    public function test_unpublish_removes_imported_quantities_only_and_republish_restores_them(): void
    {
        $type = $this->type('Elite Room');
        RoomAllotment::create(['room_type_id' => $type->id, 'start_date' => '2028-01-01', 'end_date' => '2028-01-31', 'rooms' => 2]);

        app(RateSheetPublisher::class)->unpublish($this->sheet);

        $this->assertFalse($this->package()->is_active);
        $this->assertSame([], $this->importedAllotments());
        $this->assertSame(1, RoomAllotment::where('room_type_id', $type->id)->count(), 'allotment manuale intatto');

        app(RateSheetPublisher::class)->publish($this->sheet->fresh());
        $this->assertSame([7, 1, 1, 1, 1], $this->importedAllotments());
    }

    public function test_existing_manual_allotments_are_not_summed_but_reported(): void
    {
        app(RateSheetPublisher::class)->unpublish($this->sheet);
        RoomAllotment::create(['room_type_id' => $this->type('Elite Room')->id, 'start_date' => '2027-01-01', 'end_date' => '2027-01-31', 'rooms' => 3]);

        $conflicts = app(RateSheetPublisher::class)->publish($this->sheet->fresh());

        $this->assertCount(1, $conflicts);
        $this->assertSame([7, 1, 1, 1], $this->importedAllotments());
        $this->assertSame(3, app(Inventory::class)->roomsAvailable($this->type('Elite Room'), Carbon::parse('2027-01-10'), Carbon::parse('2027-01-11')));
    }

    public function test_a_second_sheet_cannot_be_published_while_the_first_is_on_sale(): void
    {
        $copy = tempnam(sys_get_temp_dir(), 'rate').'.pdf';
        file_put_contents($copy, file_get_contents(base_path('listino.pdf'))."\n% v2\n");
        $second = app(RateSheetImporter::class)->import($this->sheet->hotel, $copy, 'v2.pdf', null)->sheet;
        @unlink($copy);

        $this->expectException(RateSheetImportException::class);
        app(RateSheetPublisher::class)->publish($second);
    }

    /**
     * Prezzi attesi della specifica (Standard Lagoon, senza costi esterni).
     */
    public function test_stay_prices_follow_the_price_list(): void
    {
        $cases = [
            ['2027-01-10', '2027-01-17', [], 1, 462.0],
            ['2027-01-10', '2027-01-17', [], 2, 574.0],
            ['2027-01-10', '2027-01-17', [], 3, 819.0],
            ['2027-01-10', '2027-01-17', ['2018-06-01'], 2, 574.0],
            ['2027-01-10', '2027-01-17', ['2021-06-01', '2016-06-01'], 2, 574.0],
            ['2027-01-10', '2027-01-17', ['2018-06-01', '2016-06-01'], 2, 721.0],
            ['2027-08-10', '2027-08-17', [], 2, 784.0],
            ['2027-08-10', '2027-08-17', ['2019-01-01', '2016-01-01'], 2, 980.0],
            ['2026-12-22', '2026-12-26', [], 2, 500.0],
            ['2026-12-22', '2026-12-26', ['2018-06-01'], 2, 530.0],
            ['2026-12-30', '2027-01-07', [], 2, 1000.0],
        ];

        foreach ($cases as [$in, $out, $children, $adults, $expected]) {
            $item = $this->quote($in, $out, $adults, $children)['items'][0];
            $this->assertSame($expected, $item['total'], "{$in}→{$out}, {$adults} adulti, bambini ".implode(',', $children));
        }

        $item = $this->quote('2026-12-30', '2027-01-07', 2, [], ['2027-01-06'])['items'][0];
        $this->assertSame(1120.0, $item['total']);
        $room = $item['rooms'][0];
        $this->assertSame([240.0, 120.0], [$room['mandatory_supplements'][0]['total'], $room['optional_supplements'][0]['total']]);
        $this->assertSame($this->sheet->id, $room['rate_sheet_id']);
        $this->assertCount(8, $room['nights']);
    }

    public function test_children_and_prices_breakdown(): void
    {
        $room = $this->quote('2027-01-10', '2027-01-17', 2, ['2018-06-01', '2016-06-01'])['items'][0]['rooms'][0];

        $this->assertSame(['adults' => 2, 'children_ages' => [10, 8]], ['adults' => $room['adults'], 'children_ages' => $room['children_ages']]);
        $this->assertSame([574.0, 147.0, 0.0], [$room['adults_total'], $room['children_total'], $room['supplements_total']]);
        $this->assertSame(['chd1', 'chd3'], array_values(array_column(array_filter($room['occupants'], fn ($o) => isset($o['child_position'])), 'rate')));
        $this->assertSame('2026-12-31', $room['release_date']);
        $this->assertSame([0.0, '2026-12-30'], [$room['cancellation'][0]['penalty'], $room['cancellation'][0]['to']]);
        $this->assertSame([206.0, false], [$room['cancellation'][1]['penalty'], $room['cancellation'][1]['manual_review']]);
        $this->assertSame(721.0, $room['cancellation'][2]['penalty']);
    }

    public function test_combinations_without_price_are_on_request_and_invalid_occupancy_is_refused(): void
    {
        $elite = $this->type('Elite Room');
        $pricing = $this->quote('2027-01-10', '2027-01-17', 1, ['2018-06-01'], [], $elite->id);
        $this->assertSame('on_request', $pricing['status']);
        $this->assertStringContainsString('non applicabile', implode(' ', $pricing['availability_problems']));

        $this->expectException(ValidationException::class);
        $this->quote('2027-01-10', '2027-01-17', 3, ['2018-06-01']);
    }

    public function test_release_reached_is_on_request_and_cannot_be_optioned(): void
    {
        $pricing = $this->quote('2026-12-22', '2026-12-26', 2);
        $this->assertSame('on_request', $pricing['status']);
        $this->assertStringContainsString('Release superato', implode(' ', $pricing['availability_problems']));

        $cart = $this->cart('2026-12-22', '2026-12-26', 2);
        $this->postJson('/api/v1/bookings', $this->booking('option', $cart))->assertUnprocessable();
        $this->postJson('/api/v1/bookings', $this->booking('quote', $cart))->assertCreated();
        $this->assertSame(0, Booking::whereIn('status', BookingStatus::holdingInventory())->count());
    }

    public function test_price_list_outside_sale_window_is_not_sellable(): void
    {
        $this->travelTo(Carbon::parse('2026-12-21 09:00:00'));

        $this->postJson('/api/v1/cart/quote', $this->cart('2027-01-10', '2027-01-17', 2))
            ->assertUnprocessable()
            ->assertJsonFragment(['Listino fuori dal periodo di vendita (01/12/2026–20/12/2026).']);
    }

    public function test_one_night_without_availability_blocks_the_stay(): void
    {
        $seaView = $this->type('Standard Room Sea View');
        $this->postJson('/api/v1/bookings', $this->booking('option', $this->cart('2027-01-12', '2027-01-13', 2, [], [], $seaView->id)))->assertCreated();

        $pricing = $this->quote('2027-01-10', '2027-01-17', 2, [], [], $seaView->id);
        $this->assertSame('unavailable', $pricing['status']);
        $this->assertStringContainsString('12/01/2027', implode(' ', $pricing['availability_problems']));
        $this->postJson('/api/v1/bookings', $this->booking('option', $this->cart('2027-01-10', '2027-01-17', 2, [], [], $seaView->id)))->assertUnprocessable();
    }

    public function test_option_confirm_cancel_and_expiry_use_inventory_once(): void
    {
        $type = $this->type('Standard Room Lagoon - pool view');
        $free = fn () => app(Inventory::class)->roomsAvailable($type, Carbon::parse('2027-01-10'), Carbon::parse('2027-01-17'));

        $code = $this->postJson('/api/v1/bookings', $this->booking('quote', $this->cart('2027-01-10', '2027-01-17', 2)))->assertCreated()->json('data.code');
        $token = '?token='.Booking::where('code', $code)->value('access_token');
        $this->assertSame(7, $free(), 'il preventivo non impegna');

        $this->postJson("/api/v1/bookings/{$code}/option{$token}", ['terms_accepted' => true])->assertOk();
        $this->assertSame(6, $free());
        $booking = Booking::where('code', $code)->sole();
        $this->assertSame($this->sheet->id, $booking->price_breakdown['items'][0]['rooms'][0]['rate_sheet_id']);

        $this->postJson("/api/v1/bookings/{$code}/confirm{$token}", ['terms_accepted' => true])->assertOk();
        $this->assertSame(6, $free(), 'la conferma non scala due volte');
        $this->assertSame(574.0, (float) $booking->fresh()->items_total);

        $option = $this->postJson('/api/v1/bookings', $this->booking('option', $this->cart('2027-01-10', '2027-01-17', 2)))->json('data');
        $this->assertSame(5, $free());
        $this->postJson("/api/v1/bookings/{$option['code']}/cancel?token={$option['accessToken']}")->assertOk();
        $this->assertSame(6, $free());

        $option = $this->postJson('/api/v1/bookings', $this->booking('option', $this->cart('2027-01-10', '2027-01-17', 2)))->json('data.code');
        $this->travel(7)->hours();
        app(BookingService::class)->expireOptions();
        $this->assertSame(BookingStatus::Expired, Booking::where('code', $option)->sole()->status);
        $this->assertSame(6, $free());
    }

    public function test_api_cannot_bypass_rate_sheet_rules(): void
    {
        // Camera di un altro hotel, modalità volo+hotel, listino ritirato.
        $other = RoomType::whereHas('hotel', fn ($q) => $q->where('name', 'Red Sea Paradise Resort'))->firstOrFail();
        $this->postJson('/api/v1/cart/quote', $this->cart('2027-01-10', '2027-01-17', 2, [], [], $other->id))->assertUnprocessable();

        $cart = $this->cart('2027-01-10', '2027-01-17', 2);
        $cart['items'][0]['mode'] = 'flight_hotel';
        $this->postJson('/api/v1/cart/quote', $cart)->assertUnprocessable();

        app(RateSheetPublisher::class)->unpublish($this->sheet);
        $this->postJson('/api/v1/cart/quote', $this->cart('2027-01-10', '2027-01-17', 2))->assertUnprocessable();
    }

    public function test_manual_packages_do_not_sell_rate_sheet_rooms(): void
    {
        $manual = Package::create([
            'offer' => 'hotel_only', 'destination_id' => $this->sheet->hotel->destination_id, 'hotel_id' => $this->sheet->hotel_id,
            'valid_from' => '2026-12-01', 'valid_to' => '2027-10-31', 'is_active' => true,
        ]);

        $this->assertCount(0, $manual->saleRoomTypes());
        $this->assertCount(5, $this->package()->saleRoomTypes());
        $this->getJson('/api/v1/packages/'.$this->package()->slug)->assertOk()->assertJsonCount(5, 'data.hotel.roomTypes')->assertJsonPath('data.pricing', 'rate_sheet');
    }

    public function test_search_returns_hotels_rooms_prices_and_status(): void
    {
        $response = $this->getJson('/api/v1/stays/search?'.http_build_query([
            'destination' => $this->sheet->hotel->destination->slug,
            'check_in' => '2027-01-10',
            'check_out' => '2027-01-17',
            'rooms' => [['adults' => 2, 'children' => ['2018-06-01', 10]]],
        ]))->assertOk();

        $hotel = $response->json('data.0');
        $this->assertSame(['available', 'ALL INCLUSIVE', 'EUR'], [$hotel['status'], $hotel['board'], $hotel['currency']]);
        $options = collect($hotel['rooms'][0]['options']);
        $this->assertSame(5, $options->count());
        // Elite non accetta 2 adulti + 2 bambini: resta in fondo, non prenotabile, con il motivo.
        $elite = $options->last();
        $this->assertSame(['Elite Room', 'unavailable', 'occupancy', null], [$elite['name'], $elite['status'], $elite['reasonCode'], $elite['total']]);
        $this->assertStringContainsString('Questa camera ospita 1 adulto + fino a 1 bambino, 2 adulti', $elite['reasons'][0]);
        $this->assertSame(['1A', '1A+1C', '2A'], $elite['occupancies']);
        $this->assertSame(13, $hotel['rules']['adultFromAge']);
        $lagoon = $options->firstWhere('name', 'Standard Room Lagoon - pool view');
        $this->assertEquals([721, 574, 147, 7, 'available'], [$lagoon['total'], $lagoon['adultsTotal'], $lagoon['childrenTotal'], $lagoon['availableRooms'], $lagoon['status']]);
        $this->assertSame([10, 8], $lagoon['childrenAges']);
        $this->assertEquals(721, $hotel['total']);

        // Natale: cenone obbligatorio, release superato = su richiesta.
        $xmas = $this->getJson('/api/v1/stays/search?'.http_build_query(['check_in' => '2026-12-22', 'check_out' => '2026-12-26', 'rooms' => [['adults' => 2]]]))
            ->json('data.0.rooms.0.options');
        $lagoon = collect($xmas)->firstWhere('name', 'Standard Room Lagoon - pool view');
        $this->assertEquals(['on_request', 500, 120], [$lagoon['status'], $lagoon['total'], $lagoon['mandatorySupplements'][0]['total']]);

        // Fuori finestra di vendita: hotel indisponibile con motivo.
        $this->travelTo(Carbon::parse('2026-12-21'));
        $this->getJson('/api/v1/stays/search?'.http_build_query(['check_in' => '2027-01-10', 'check_out' => '2027-01-17', 'rooms' => [['adults' => 2]]]))
            ->assertJsonPath('data.0.status', 'unavailable');
    }

    public function test_search_validates_input(): void
    {
        $this->getJson('/api/v1/stays/search?'.http_build_query(['check_in' => '2027-01-10', 'check_out' => '2027-03-10', 'rooms' => [['adults' => 2, 'children' => ['x']]]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['check_out', 'rooms.0.children.0']);
    }

    public function test_admin_cannot_reactivate_a_booking_without_availability(): void
    {
        $seaView = $this->type('Standard Room Sea View');
        $first = $this->postJson('/api/v1/bookings', $this->booking('option', $this->cart('2027-01-10', '2027-01-17', 2, [], [], $seaView->id)))->json('data.code');
        $this->travel(7)->hours();
        app(BookingService::class)->expireOptions();
        $this->postJson('/api/v1/bookings', $this->booking('option', $this->cart('2027-01-12', '2027-01-14', 2, [], [], $seaView->id)))->assertCreated();

        $expired = Booking::where('code', $first)->sole();
        try {
            app(BookingService::class)->adminUpdate($expired, ['status' => BookingStatus::Confirmed]);
            $this->fail('Riattivazione consentita senza disponibilità.');
        } catch (ValidationException) {
        }
        $this->assertSame(BookingStatus::Expired, $expired->fresh()->status);

        app(BookingService::class)->adminUpdate($expired->fresh(), ['admin_notes' => 'ok']);
        $this->assertSame('ok', $expired->fresh()->admin_notes);
    }

    public function test_publish_from_solo_land(): void
    {
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        app(RateSheetPublisher::class)->unpublish($this->sheet);

        Livewire::test(ListSoloLand::class)
            ->callAction(TestAction::make('publish')->table($this->sheet))
            ->assertNotified('Solo Land pubblicato');

        $this->assertTrue($this->sheet->fresh()->isPublished());
        $this->assertTrue($this->package()->is_active);

        // Il contenitore Solo Land non compare tra i pacchetti del catalogo.
        Livewire::test(ListPackages::class)->assertCanNotSeeTableRecords([$this->package()]);
    }

    public function test_searches_and_cart_quotes_do_not_exhaust_the_booking_limit(): void
    {
        $search = '/api/v1/stays/search?'.http_build_query(['check_in' => '2027-01-10', 'check_out' => '2027-01-17', 'rooms' => [['adults' => 2]]]);
        foreach (range(1, 15) as $i) {
            $this->getJson($search)->assertOk();
            $this->postJson('/api/v1/cart/quote', $this->cart('2027-01-10', '2027-01-17', 2))->assertOk();
        }

        $this->postJson('/api/v1/bookings', $this->booking('quote', $this->cart('2027-01-10', '2027-01-17', 2)))->assertCreated();
    }

    public function test_on_request_quote_notifies_the_operator(): void
    {
        config(['tourflow.notification_email' => 'operatore@example.com']);
        Mail::fake();

        $this->postJson('/api/v1/bookings', $this->booking('quote', $this->cart('2027-01-10', '2027-01-17', 2)))->assertCreated();
        Mail::assertNotSent(BookingMail::class, fn ($mail) => $mail->hasTo('operatore@example.com'));

        $this->postJson('/api/v1/bookings', $this->booking('quote', $this->cart('2026-12-22', '2026-12-26', 2)))->assertCreated();
        Mail::assertSent(BookingMail::class, fn ($mail) => $mail->hasTo('operatore@example.com')
            && $mail->event === 'quote_on_request'
            && str_contains($mail->render(), 'Release superato'));
    }

    public function test_quote_and_booking_work_with_names_and_children_ages_only(): void
    {
        // 13–20/01/2027, 2 adulti + bambini di 11 e 5 anni: bambini gratis, 41 € DBL × 2 × 7 = 574 €.
        $cart = $this->cart('2027-01-13', '2027-01-20', 2, ['2015-06-01', '2021-06-01']);
        $cart['passengers'] = [['age' => 40], ['age' => 38], ['age' => 11], ['age' => 5]];

        $quote = $this->postJson('/api/v1/cart/quote', $cart)->assertOk();
        $this->assertEquals(574, $quote->json('data.totals.total'));
        $this->assertSame([40, 38, 11, 5], array_column($quote->json('data.passengers'), 'age'));
        $this->assertNull($quote->json('data.passengers.0.birthDate'));

        // Un ragazzo di 15 anni è adulto per questo listino: quota tripla, 39 € × 3 × 7 = 819 €.
        $cart['passengers'] = [['age' => 40], ['age' => 38], ['age' => 15]];
        $cart['items'][0]['rooms'][0]['passengers'] = [0, 1, 2];
        $this->assertEquals(819, $this->postJson('/api/v1/cart/quote', $cart)->assertOk()->json('data.totals.total'));

        // Solo Land: adulti con solo nome e cognome, bambini con l'età. Niente date di nascita.
        $cart = $this->cart('2027-01-13', '2027-01-20', 2, ['2015-06-01', '2021-06-01']);
        $cart['passengers'] = [
            ['first_name' => 'Luca', 'last_name' => 'Rossi'],
            ['first_name' => 'Anna', 'last_name' => 'Rossi'],
            ['first_name' => 'Marco', 'last_name' => 'Rossi', 'age' => 11],
            ['first_name' => 'Sara', 'last_name' => 'Rossi', 'age' => 5],
        ];
        $this->assertEquals(574, $this->postJson('/api/v1/cart/quote', $cart)->assertOk()->json('data.totals.total'));

        $this->postJson('/api/v1/bookings', $this->booking('confirm', $cart))
            ->assertCreated()
            ->assertJsonPath('data.totals.total', 574)
            ->assertJsonPath('data.payment.type', 'full')
            ->assertJsonPath('data.passengers.0.birthDate', null)
            ->assertJsonPath('data.passengers.0.firstName', 'Luca')
            ->assertJsonPath('data.passengers.0.ageCategory', 'adult')
            ->assertJsonPath('data.passengers.2.age', 11);
    }

    public function test_search_counts_teenagers_as_adults_and_filters_hotels(): void
    {
        $query = fn (array $extra = []) => '/api/v1/stays/search?'.http_build_query([
            'check_in' => '2027-01-13', 'check_out' => '2027-01-20', 'rooms' => [['adults' => 2, 'children' => [15]]], ...$extra,
        ]);

        $lagoon = collect($this->getJson($query())->json('data.0.rooms.0.options'))->firstWhere('name', 'Standard Room Lagoon - pool view');
        $this->assertEquals([819, 3], [$lagoon['total'], $lagoon['adults']]);

        $this->assertCount(1, $this->getJson($query(['search' => 'palacio']))->json('data'));
        $this->assertCount(0, $this->getJson($query(['search' => 'altro hotel']))->json('data'));
        $this->assertCount(0, $this->getJson($query(['stars' => 4]))->json('data')); // stelle non compilate
        $this->sheet->hotel->update(['stars' => 5]);
        $this->assertCount(1, $this->getJson($query(['stars' => 4]))->json('data'));
    }

    public function test_rules_endpoint_and_room_occupancies(): void
    {
        $rules = $this->getJson('/api/v1/stays/rules')->assertOk()->json('data');
        $this->assertSame(['maxRooms' => 4, 'maxAdultsPerRoom' => 4, 'maxChildrenPerRoom' => 4, 'minNights' => 1, 'maxNights' => 30], $rules['limits']);
        $this->assertSame(['adultFromAge' => 18, 'childMaxAge' => 17], $rules['guestAges']);
        $this->assertSame(['slug' => 'hurghada', 'name' => 'Hurghada', 'checkInFrom' => '2026-12-16', 'checkOutTo' => '2027-11-01'], $rules['destinations'][0]);
        $this->assertSame([13, 12], [$rules['hotels'][0]['rules']['adultFromAge'], $rules['hotels'][0]['rules']['childMaxAge']]);
        $this->assertCount(0, $this->getJson('/api/v1/stays/rules?destination=altrove')->json('data.hotels'));

        $detail = $this->getJson('/api/v1/packages/'.$this->package()->slug)->assertOk()->json('data.rateSheet');
        $rooms = collect($detail['roomTypes'])->keyBy('roomTypeId');
        $standard = $this->sheet->rooms->first(fn ($room) => $room->source_name === 'Standard Room Lagoon - pool view');
        $this->assertSame(['1A', '1A+1C', '1A+2C', '2A', '2A+1C', '2A+2C', '3A'], $rooms[$standard->room_type_id]['occupancies']);
        $this->assertSame(13, $detail['rules']['adultFromAge']);
    }

    public function test_supplement_names_can_be_renamed_from_the_panel(): void
    {
        $this->actingAs(User::where('role', 'admin')->firstOrFail());

        Livewire::test(ListSoloLand::class)
            ->callAction(TestAction::make('supplementNames')->table($this->sheet), ['dinners' => [['name' => 'Cenone di Natale', 'name_en' => 'Christmas Eve dinner']]])
            ->assertNotified('Nomi dei supplementi salvati');

        $supplement = collect($this->getJson('/api/v1/stays/search?'.http_build_query(['check_in' => '2026-12-22', 'check_out' => '2026-12-26', 'rooms' => [['adults' => 2]]]))
            ->json('data.0.rooms.0.options'))->firstWhere('name', 'Standard Room Lagoon - pool view')['mandatorySupplements'][0];
        $this->assertSame(['Cenone di Natale', 'Christmas Eve dinner'], [$supplement['label'], $supplement['labelEn']]);
        $this->assertStringContainsString('Xmas', $supplement['originalLabel']);
        $this->assertEquals(120, $supplement['total']);
    }

    public function test_admin_deletes_a_rate_sheet(): void
    {
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $package = $this->package();

        // Con un'opzione attiva l'eliminazione è rifiutata.
        $this->postJson('/api/v1/bookings', $this->booking('option', $this->cart('2027-01-10', '2027-01-17', 2)))->assertCreated();
        Livewire::test(ListSoloLand::class)
            ->callAction(TestAction::make('delete')->table($this->sheet))
            ->assertNotified('Listino non eliminato');
        $this->assertNotNull($this->sheet->fresh());

        Booking::query()->update(['status' => BookingStatus::Cancelled]);
        $path = $this->sheet->file_path;
        $this->assertTrue(Storage::disk('local')->exists($path));

        Livewire::test(ListSoloLand::class)
            ->callAction(TestAction::make('delete')->table($this->sheet))
            ->assertNotified('Listino eliminato');

        $this->assertNull($this->sheet->fresh());
        $this->assertSame([], $this->importedAllotments());
        $this->assertSoftDeleted($package);
        $this->assertFalse(Storage::disk('local')->exists($path));
        $this->assertSame(0, HotelRateSheetBand::count());

        // Lo stesso PDF si può reimportare e ripubblicare.
        $result = app(RateSheetImporter::class)->importCreatingHotel(base_path('listino.pdf'), 'listino.pdf', User::where('role', 'admin')->first());
        $this->assertFalse($result->duplicate);
        app(RateSheetPublisher::class)->publish($result->sheet);
        $this->assertTrue($result->sheet->package()->sole()->is_active);
    }

    private function package(): Package
    {
        return Package::where('hotel_rate_sheet_id', $this->sheet->id)->sole();
    }

    private function type(string $name): RoomType
    {
        return RoomType::where('hotel_id', $this->sheet->hotel_id)->where('name', $name)->sole();
    }

    private function importedAllotments(): array
    {
        return RoomAllotment::whereNotNull('hotel_rate_sheet_room_id')->orderBy('hotel_rate_sheet_room_id')->pluck('rooms')->all();
    }

    private function cart(string $in, string $out, int $adults, array $children = [], array $optional = [], ?int $roomTypeId = null): array
    {
        $names = ['Luca', 'Anna', 'Paolo', 'Giulia', 'Sara'];
        $passengers = [];
        foreach ([...array_fill(0, $adults, self::ADULT), ...$children] as $i => $birth) {
            $passengers[] = ['first_name' => $names[$i], 'last_name' => 'Rossi', 'birth_date' => $birth, 'gender' => 'F'];
        }

        return [
            'passengers' => $passengers,
            'items' => [[
                'package_id' => $this->package()->id,
                'mode' => 'hotel_only',
                'check_in' => $in,
                'check_out' => $out,
                'optional_supplements' => $optional,
                'rooms' => [['room_type_id' => $roomTypeId ?? $this->type('Standard Room Lagoon - pool view')->id, 'passengers' => array_keys($passengers)]],
            ]],
        ];
    }

    private function quote(string $in, string $out, int $adults, array $children = [], array $optional = [], ?int $roomTypeId = null): array
    {
        return app(BookingService::class)->quote($this->cart($in, $out, $adults, $children, $optional, $roomTypeId));
    }
}

<?php

namespace Tests\Feature\Api;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\User;
use App\Services\BookingService;

/**
 * Richieste Queen Travel: documenti per stato, Queen Coins,
 * limite giornaliero delle agenzie, codice fiscale e luoghi di nascita.
 */
class QueenTravelTest extends ApiTestCase
{
    private function paid(Booking $booking): Booking
    {
        app(BookingService::class)->changeStatus($booking, BookingStatus::Paid);

        return $booking->refresh();
    }

    public function test_private_customer_gets_prefattura_after_confirmation_and_voucher_when_paid(): void
    {
        $data = $this->postJson('/api/v1/bookings', $this->booking('quote'))->assertCreated()->json('data');
        $this->assertSame('Preventivo', $data['documents']['title']);
        $this->assertNull($data['documents']['proformaUrl']);
        $this->assertNull($data['documents']['voucherUrl']);

        $data = $this->postJson("/api/v1/bookings/{$data['code']}/confirm?token={$data['accessToken']}", ['terms_accepted' => true])
            ->assertOk()->json('data');
        $this->assertSame('Conferma di prenotazione', $data['documents']['title']);
        $this->get($data['documents']['proformaUrl'])->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get($data['documents']['quotePdfUrl'])->assertOk();
        $this->assertNull($data['documents']['voucherUrl']);
        $this->get("/api/v1/bookings/{$data['code']}/voucher.pdf?token={$data['accessToken']}")->assertNotFound();

        // La prefattura del privato non cambia lo stato della pratica.
        $booking = Booking::where('code', $data['code'])->firstOrFail();
        $this->assertSame(BookingStatus::Confirmed, $booking->status);

        $this->paid($booking);
        $voucherUrl = $this->getJson("/api/v1/bookings/{$data['code']}?token={$data['accessToken']}")->json('data.documents.voucherUrl');
        $this->get($voucherUrl)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get("/api/v1/bookings/{$data['code']}/voucher.pdf?token=sbagliato")->assertNotFound();
    }

    public function test_agency_earns_one_queen_coin_per_paid_booking(): void
    {
        $token = $this->agencyToken();
        $code = $this->withToken($token)->postJson('/api/v1/bookings', $this->booking('confirm'))->json('data.code');
        $booking = Booking::where('code', $code)->firstOrFail();

        $this->withToken($token)->getJson('/api/v1/agency/coins')->assertOk()->assertJsonPath('data.balance', 0);

        $this->paid($booking);
        // Ripetere il cambio stato non assegna un secondo coin.
        app(BookingService::class)->changeStatus($booking, BookingStatus::DepositReceived);
        $this->paid($booking);

        $this->withToken($token)->getJson('/api/v1/agency/coins')
            ->assertOk()
            ->assertJsonPath('data.name', 'Queen Coins')
            ->assertJsonPath('data.balance', 1)
            ->assertJsonPath('data.canSpend', false)
            ->assertJsonPath('data.transactions.0.bookingCode', $code);

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertJsonPath('data.agency.coins.balance', 1);
    }

    public function test_private_customers_do_not_earn_coins_and_cannot_open_the_wallet(): void
    {
        $code = $this->postJson('/api/v1/bookings', $this->booking('confirm'))->json('data.code');
        $this->paid(Booking::where('code', $code)->firstOrFail());

        $this->assertDatabaseCount('agency_coin_transactions', 0);
        $this->getJson('/api/v1/agency/coins')->assertUnauthorized();
    }

    public function test_agency_daily_limit_counts_bookings_that_hold_availability(): void
    {
        $agency = User::where('email', 'agenzia@tourflow.test')->firstOrFail()->agency;
        $agency->update(['max_daily_bookings' => 1]);
        $token = $this->agencyToken();

        // I preventivi non contano.
        $this->withToken($token)->postJson('/api/v1/bookings', $this->booking('quote'))->assertCreated();
        $this->withToken($token)->postJson('/api/v1/bookings', $this->booking('confirm'))->assertCreated();
        $this->withToken($token)->postJson('/api/v1/bookings', $this->booking('option'))
            ->assertUnprocessable()->assertJsonValidationErrors('limit');

        // Il giorno dopo si riparte; senza limite nessun blocco.
        $this->travel(1)->days();
        $this->withToken($token)->postJson('/api/v1/bookings', $this->booking('option'))->assertCreated();
        $agency->update(['max_daily_bookings' => null]);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/bookings', $this->booking('confirm'))->assertCreated();
    }

    public function test_birth_places_and_tax_code_calculation(): void
    {
        $this->getJson('/api/v1/birth-places?search=napoli')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'F839')
            ->assertJsonPath('data.0.type', 'municipality');

        $this->postJson('/api/v1/tax-code', [
            'first_name' => 'Mario', 'last_name' => 'Rossi', 'birth_date' => '1985-04-15', 'gender' => 'M', 'birth_place_code' => 'H501',
        ])->assertOk()->assertJsonPath('data.taxCode', 'RSSMRA85D15H501T');

        $this->postJson('/api/v1/tax-code', ['first_name' => 'Mario'])->assertUnprocessable();
    }
}

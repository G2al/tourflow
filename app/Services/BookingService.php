<?php

namespace App\Services;

use App\Enums\BookingAction;
use App\Enums\BookingStatus;
use App\Models\Agency;
use App\Models\Booking;
use App\Models\Flight;
use App\Models\LegalPage;
use App\Models\RoomType;
use App\Models\Setting;
use App\Models\User;
use App\Support\CartItems;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ciclo di vita delle pratiche: creazione dal carrello (preventivo, opzione o
 * conferma), passaggi successivi, annullamento, scadenza delle opzioni e
 * apertura della proforma da parte dell'agenzia.
 */
class BookingService
{
    private const PASSENGER_FIELDS = [
        'first_name', 'last_name', 'birth_date', 'age', 'birth_place', 'birth_place_code', 'gender', 'tax_code', 'nationality',
        'document_type', 'document_number', 'document_expiry', 'residence_address', 'residence_city', 'residence_zip',
    ];

    /** Dati che determinano il prezzo: non cambiano dopo il preventivo. */
    private const PRICE_FIELDS = ['birth_date', 'age'];

    public function __construct(
        private CartPricer $pricer,
        private BookingNotifier $notifier,
        private Inventory $inventory,
        private TaxCodes $taxCodes,
    ) {}

    /**
     * Prezzo del carrello senza salvare nulla.
     *
     * @param  array<string, mixed>  $cart
     * @return array<string, mixed>
     */
    public function quote(array $cart, ?User $user = null): array
    {
        return $this->pricer->price($cart, $this->agencyOf($user));
    }

    /**
     * @param  array<string, mixed>  $data  dati validati da StoreBookingRequest
     */
    public function create(array $data, BookingAction $action, ?User $user = null, ?string $ip = null): Booking
    {
        $agency = $this->agencyOf($user);
        $hasFlight = CartItems::hasFlightPackage($data['items']);
        $passengers = $this->completeLeadPassenger(array_values($data['passengers']), $hasFlight);

        if ($action->holdsInventory()) {
            $this->assertPassengersComplete($passengers, $hasFlight);
        }

        $booking = DB::transaction(function () use ($data, $action, $user, $agency, $ip, $passengers) {
            if ($action->holdsInventory()) {
                $this->assertDailyLimit($agency);
            }
            $this->lockInventory($data['items']);

            $pricing = $this->pricer->price($data, $agency);
            if ($action->holdsInventory()) {
                $this->assertAvailable($pricing);
            }

            $booking = Booking::create([
                'user_id' => $user?->id,
                'agency_id' => $agency?->id,
                'status' => BookingStatus::Quote,
                'contact_first_name' => $data['contact']['first_name'],
                'contact_last_name' => $data['contact']['last_name'],
                'contact_email' => $data['contact']['email'],
                'contact_phone' => $data['contact']['phone'],
                'agency_reference' => $agency ? ($data['agency_reference'] ?? null) : null,
                'notes' => $data['notes'] ?? null,
                ...$this->amounts($pricing, $this->cartRequest($data)),
            ]);

            foreach ($passengers as $position => $passenger) {
                $booking->passengers()->create([
                    ...Arr::only($passenger, self::PASSENGER_FIELDS),
                    'position' => $position,
                    'is_lead' => $position === 0,
                    'age_category' => $pricing['passengers'][$position]['age_category'],
                ]);
            }

            $this->storeLines($booking, $pricing);
            $this->apply($booking, $action, $ip);

            return $booking;
        })->load($this->relations());

        $this->notifier->bookingSaved($booking, $action);

        return $booking;
    }

    /**
     * Passaggio successivo: preventivo → opzione/conferma, opzione → conferma.
     * Senza "blocca prezzo" il prezzo viene ricalcolato con il listino attuale.
     *
     * @param  array<string, mixed>  $data  passeggeri (facoltativi, per completare i dati)
     */
    public function advance(Booking $booking, BookingAction $action, array $data = [], ?string $ip = null): Booking
    {
        $allowed = match ($booking->status) {
            BookingStatus::Quote => [BookingAction::Option, BookingAction::Confirm],
            BookingStatus::Option => $booking->isOptionExpired() ? [] : [BookingAction::Confirm],
            default => [],
        };

        if (! in_array($action, $allowed, true)) {
            throw ValidationException::withMessages([
                'status' => "Operazione non consentita: la pratica è \"{$booking->status->getLabel()}\"".($booking->isOptionExpired() ? ' (opzione scaduta)' : '').'.',
            ]);
        }

        $hasFlight = CartItems::hasFlightPackage($booking->price_breakdown['request']['items'] ?? []);

        if (! empty($data['passengers'])) {
            $this->updatePassengers($booking, $this->completeLeadPassenger(array_values($data['passengers']), $hasFlight, $booking));
        }

        $this->assertPassengersComplete($booking->passengers()->orderBy('position')->get()
            ->map(fn ($passenger) => [...$passenger->only(self::PASSENGER_FIELDS), 'birth_date' => $passenger->birth_date?->toDateString()])->all(), $hasFlight);

        $booking = DB::transaction(function () use ($booking, $action, $ip) {
            $this->assertDailyLimit($booking->agency, $booking->id);
            $request = $booking->price_breakdown['request'];
            $this->lockInventory($request['items']);

            $pricing = $this->pricer->price($request, $booking->agency, $booking->id);
            $this->assertAvailable($pricing);

            if (! $booking->price_lock) {
                $booking->update($this->amounts($pricing, $request));
                $booking->items()->delete();
                $booking->insurances()->delete();
                $this->storeLines($booking, $pricing);
            }

            $this->apply($booking, $action, $ip);

            return $booking;
        })->load($this->relations());

        $this->notifier->bookingSaved($booking, $action);

        return $booking;
    }

    /**
     * Annullamento da parte del cliente o dell'agenzia: solo preventivi e opzioni.
     */
    public function cancel(Booking $booking): Booking
    {
        if (! in_array($booking->status, [BookingStatus::Quote, BookingStatus::Option], true)) {
            throw ValidationException::withMessages([
                'status' => 'Solo preventivi e opzioni possono essere annullati online. Contatta il tour operator.',
            ]);
        }

        $booking->update(['status' => BookingStatus::Cancelled, 'cancelled_at' => now()]);

        return $booking->load($this->relations());
    }

    /**
     * Opzioni scadute → stato "scaduta" (la disponibilità è già libera).
     */
    public function expireOptions(): int
    {
        $expired = Booking::query()
            ->where('status', BookingStatus::Option)
            ->where('option_expires_at', '<=', now())
            ->get();

        foreach ($expired as $booking) {
            $this->expire($booking);
        }

        return $expired->count();
    }

    /**
     * Segna scaduta un'opzione oltre il limite e avvisa il cliente/agenzia.
     */
    public function expire(Booking $booking): void
    {
        $updated = Booking::whereKey($booking->id)
            ->where('status', BookingStatus::Option)
            ->update(['status' => BookingStatus::Expired, 'updated_at' => now()]);

        if ($updated) {
            $booking->refresh();
            $this->notifier->optionExpired($booking);
        }
    }

    /**
     * Promemoria prima della scadenza delle opzioni (config tourflow.option_reminders).
     */
    public function sendOptionReminders(): int
    {
        $sent = 0;
        $options = Booking::query()
            ->where('status', BookingStatus::Option)
            ->where('option_expires_at', '>', now())
            ->where('option_expires_at', '<=', now()->addHours(max(config('tourflow.option_reminders.agency'))))
            ->get();

        foreach ($options as $booking) {
            $hoursLeft = now()->diffInMinutes($booking->option_expires_at) / 60;
            $already = $booking->option_reminders_sent ?? [];
            $due = collect(config('tourflow.option_reminders.'.($booking->isAgencyBooking() ? 'agency' : 'guest')))
                ->filter(fn (int $hours) => $hoursLeft <= $hours && ! in_array($hours, $already, true))
                ->sort();

            if ($due->isEmpty()) {
                continue;
            }

            // Un solo promemoria per giro: quello più vicino alla scadenza.
            $booking->update(['option_reminders_sent' => [...$already, ...$due->values()->all()]]);
            $this->notifier->optionReminder($booking, max(1, (int) ceil($hoursLeft)));
            $sent++;
        }

        return $sent;
    }

    /**
     * L'agenzia ha aperto la proforma: la prenotazione diventa definitiva.
     */
    public function markProformaViewed(Booking $booking): void
    {
        $updated = Booking::whereKey($booking->id)
            ->where('status', BookingStatus::ProformaSent)
            ->update(['status' => BookingStatus::ProformaViewed, 'proforma_viewed_at' => now(), 'updated_at' => now()]);

        if ($updated) {
            $this->notifier->proformaViewed($booking->refresh());
        }
    }

    /**
     * Cambio di stato dal pannello (acconto, saldo, annullamento) con avviso.
     */
    public function changeStatus(Booking $booking, BookingStatus $status): void
    {
        $booking->update([
            'status' => $status,
            ...($status === BookingStatus::Cancelled ? ['cancelled_at' => now()] : []),
        ]);

        $this->notifier->statusChanged($booking, $status);
    }

    /**
     * Modifica dal pannello (stato, scadenza opzione, note). Se la pratica
     * torna a impegnare disponibilità (es. scaduta → confermata, opzione
     * prolungata) l'inventario è verificato sotto lock: niente overbooking.
     *
     * @param  array<string, mixed>  $data
     */
    public function adminUpdate(Booking $booking, array $data): Booking
    {
        return DB::transaction(function () use ($booking, $data) {
            $booking->loadMissing('items.rooms');
            $wasHolding = Booking::whereKey($booking->id)->holdingInventory()->exists();
            $booking->fill($data);

            $willHold = $booking->status->holdsInventory()
                && ($booking->status !== BookingStatus::Option || $booking->option_expires_at?->isFuture());

            if ($willHold && ! $wasHolding) {
                $rooms = $booking->items->flatMap->rooms;
                RoomType::whereIn('id', $rooms->pluck('room_type_id')->unique())->lockForUpdate()->get();
                Flight::whereIn('id', $booking->items->pluck('flight_id')->filter()->unique())->lockForUpdate()->get();

                $problems = $this->inventory->problems(
                    $rooms->map(fn ($room) => ['key' => "rooms.{$room->id}", 'room_type_id' => $room->room_type_id, 'check_in' => $room->check_in->toImmutable(), 'check_out' => $room->check_out->toImmutable()])->all(),
                    $booking->items->filter(fn ($item) => $item->flight_id && $item->seats > 0)
                        ->map(fn ($item) => ['key' => "items.{$item->id}.flight", 'flight_id' => $item->flight_id, 'seats' => $item->seats])->values()->all(),
                    $booking->id,
                );
                if ($problems) {
                    throw ValidationException::withMessages(['status' => 'Disponibilità insufficiente per riattivare la pratica: '.implode(' ', $problems)]);
                }
            }

            $booking->save();

            return $booking;
        });
    }

    /**
     * @return array<int, string>
     */
    public function relations(): array
    {
        return ['passengers', 'items.rooms.roomType', 'items.flight', 'items.hotel', 'items.package', 'insurances', 'agency', 'user'];
    }

    private function agencyOf(?User $user): ?Agency
    {
        return $user?->isAgency() ? $user->agency : null;
    }

    private function apply(Booking $booking, BookingAction $action, ?string $ip): void
    {
        $attributes = match ($action) {
            BookingAction::Quote => [
                'status' => BookingStatus::Quote,
                // 0 = il preventivo non scade.
                'quote_valid_until' => Setting::int('quote_validity_days') > 0 ? today()->addDays(Setting::int('quote_validity_days')) : null,
            ],
            BookingAction::Option => [
                'status' => BookingStatus::Option,
                'option_expires_at' => now()->addHours(Setting::int($booking->isAgencyBooking() ? 'option_hours_agency' : 'option_hours_guest')),
                'option_reminders_sent' => null,
            ],
            BookingAction::Confirm => $booking->isAgencyBooking()
                ? ['status' => BookingStatus::ProformaSent, 'confirmed_at' => now(), 'proforma_sent_at' => now(), 'option_expires_at' => null]
                : ['status' => BookingStatus::Confirmed, 'confirmed_at' => now(), 'option_expires_at' => null],
        };

        if ($action->holdsInventory()) {
            $attributes += [
                'terms_accepted_at' => now(),
                'terms_accepted_ip' => $ip,
                'accepted_legal_pages' => LegalPage::active()->where('requires_acceptance', true)->get()
                    ->map(fn (LegalPage $page) => ['id' => $page->id, 'slug' => $page->slug, 'title' => $page->title, 'version' => $page->updated_at?->toIso8601String()])
                    ->all(),
            ];
        }

        $booking->update($attributes);
    }

    /**
     * @param  array<string, mixed>  $pricing
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function amounts(array $pricing, array $request): array
    {
        $totals = $pricing['totals'];

        return [
            'items_total' => $totals['items'],
            'insurances_total' => $totals['insurances'],
            'price_lock' => $pricing['price_lock']['selected'],
            'price_lock_amount' => $totals['price_lock'],
            'total' => $totals['total'],
            'fee_percent' => $totals['fee_percent'],
            'fee_amount' => $totals['fee_amount'],
            'amount_due' => $totals['amount_due'],
            'deposit_percent' => $totals['deposit_percent'],
            'deposit_amount' => $totals['deposit_amount'],
            'price_breakdown' => [...Arr::except($pricing, ['availability_problems']), 'request' => $request],
        ];
    }

    /**
     * Salva prodotti, camere e assicurazioni calcolati.
     *
     * @param  array<string, mixed>  $pricing
     */
    private function storeLines(Booking $booking, array $pricing): void
    {
        foreach ($pricing['items'] as $item) {
            $bookingItem = $booking->items()->create([
                'package_id' => $item['package_id'],
                'mode' => $item['mode'],
                'hotel_id' => $item['hotel']['id'] ?? null,
                'flight_id' => $item['flight']['id'] ?? null,
                'title' => $item['title'],
                'start_date' => $item['start_date'],
                'end_date' => $item['end_date'],
                'nights' => $item['nights'],
                'seats' => $item['flight']['seats'] ?? 0,
                'passenger_positions' => $item['passengers'],
                'total' => $item['total'],
                'breakdown' => $item,
            ]);

            foreach ($item['rooms'] as $room) {
                $bookingItem->rooms()->create([
                    'room_type_id' => $room['room_type_id'],
                    'check_in' => $item['start_date'],
                    'check_out' => $item['end_date'],
                    'passenger_positions' => $room['passengers'],
                    'total' => $room['total'],
                ]);
            }
        }

        foreach ($pricing['insurances'] as $insurance) {
            $booking->insurances()->create([
                'insurance_id' => $insurance['id'],
                'name' => $insurance['name'],
                'unit_price' => $insurance['unit_price'],
                'quantity' => $insurance['quantity'],
                'total' => $insurance['total'],
            ]);
        }
    }

    /**
     * Struttura del carrello conservata nella pratica per ricalcolare il
     * prezzo nei passaggi successivi.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function cartRequest(array $data): array
    {
        return [
            'passengers' => array_map(fn (array $p) => ['birth_date' => $p['birth_date'] ?? null, 'age' => $p['age'] ?? null], array_values($data['passengers'])),
            'items' => array_values($data['items']),
            'insurance_ids' => array_values($data['insurance_ids'] ?? []),
            'price_lock' => (bool) ($data['price_lock'] ?? false),
        ];
    }

    /**
     * Blocca le righe di inventario coinvolte per evitare doppie vendite
     * in caso di richieste simultanee.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function lockInventory(array $items): void
    {
        $roomTypeIds = collect($items)->pluck('rooms')->flatten(1)->pluck('room_type_id')->filter()->unique()->all();
        $flightIds = collect($items)->pluck('flight_id')->filter()->unique()->all();

        if ($roomTypeIds) {
            RoomType::whereIn('id', $roomTypeIds)->lockForUpdate()->get();
        }
        if ($flightIds) {
            Flight::whereIn('id', $flightIds)->lockForUpdate()->get();
        }
    }

    /**
     * @param  array<string, mixed>  $pricing
     */
    private function assertAvailable(array $pricing): void
    {
        if (! $pricing['available']) {
            throw ValidationException::withMessages($pricing['availability_problems']);
        }
    }

    /**
     * Per bloccare disponibilità servono nome e cognome di ogni passeggero.
     * Pacchetti con volo: anche il sesso e, per il 1° adulto, data e luogo
     * di nascita, codice fiscale e residenza.
     *
     * @param  array<int, array<string, mixed>>  $passengers
     */
    private function assertPassengersComplete(array $passengers, bool $hasFlight): void
    {
        $required = ['first_name' => 'nome', 'last_name' => 'cognome', ...($hasFlight ? ['gender' => 'sesso'] : [])];
        $lead = $hasFlight ? [
            'birth_place_code' => 'luogo di nascita',
            'tax_code' => 'codice fiscale',
            'residence_address' => 'indirizzo di residenza',
            'residence_city' => 'città di residenza',
            'residence_zip' => 'CAP di residenza',
        ] : [];

        $errors = [];
        foreach (array_values($passengers) as $position => $passenger) {
            foreach ($position === 0 ? [...$required, ...$lead] : $required as $field => $label) {
                if (blank($passenger[$field] ?? null)) {
                    $errors["passengers.{$position}.{$field}"] = $position === 0 && isset($lead[$field])
                        ? "Il campo {$label} del 1° adulto è obbligatorio per i pacchetti con volo."
                        : "Il campo {$label} è obbligatorio per bloccare la pratica.";
                }
            }
            if (filled($passenger['tax_code'] ?? null) && ! $this->taxCodes->isWellFormed($passenger['tax_code'])) {
                $errors["passengers.{$position}.tax_code"] = 'Codice fiscale non valido.';
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * 1° adulto dei pacchetti con volo: nome del luogo di nascita dal codice
     * e codice fiscale calcolato se non indicato.
     *
     * @param  array<int, array<string, mixed>>  $passengers
     * @return array<int, array<string, mixed>>
     */
    private function completeLeadPassenger(array $passengers, bool $hasFlight, ?Booking $booking = null): array
    {
        if (! isset($passengers[0])) {
            return $passengers;
        }

        $lead = &$passengers[0];
        if (filled($lead['birth_place_code'] ?? null)) {
            $lead['birth_place_code'] = mb_strtoupper($lead['birth_place_code']);
            $lead['birth_place'] = $this->taxCodes->placeName($lead['birth_place_code'])
                ?? throw ValidationException::withMessages(['passengers.0.birth_place_code' => 'Luogo di nascita non riconosciuto.']);
        }

        if ($hasFlight && blank($lead['tax_code'] ?? null)) {
            $birthDate = $lead['birth_date'] ?? $booking?->passengers()->where('position', 0)->value('birth_date');
            $lead['tax_code'] = $this->taxCodes->generate($lead['first_name'] ?? null, $lead['last_name'] ?? null, $birthDate ? (string) $birthDate : null, $lead['gender'] ?? null, $lead['birth_place_code'] ?? null);
        }
        if (filled($lead['tax_code'] ?? null)) {
            $lead['tax_code'] = mb_strtoupper(trim($lead['tax_code']));
        }

        return $passengers;
    }

    /**
     * Limite giornaliero dell'agenzia: pratiche che bloccano disponibilità
     * (opzioni e conferme) create o confermate oggi.
     */
    private function assertDailyLimit(?Agency $agency, ?int $excludeBookingId = null): void
    {
        if (! $agency?->max_daily_bookings) {
            return;
        }

        $today = Booking::query()
            ->where('agency_id', $agency->id)
            ->when($excludeBookingId, fn ($query) => $query->whereKeyNot($excludeBookingId))
            ->holdingInventory()
            ->where(fn ($query) => $query->where('created_at', '>=', today())->orWhere('confirmed_at', '>=', today()))
            ->count();

        if ($today >= $agency->max_daily_bookings) {
            throw ValidationException::withMessages([
                'limit' => "Limite giornaliero raggiunto: la tua agenzia può bloccare al massimo {$agency->max_daily_bookings} pratiche al giorno. Riprova domani o contatta il tour operator.",
            ]);
        }
    }

    /**
     * Completa i dati anagrafici: stesso numero di passeggeri e stesse date
     * di nascita (che determinano il prezzo).
     *
     * @param  array<int, array<string, mixed>>  $passengers
     */
    private function updatePassengers(Booking $booking, array $passengers): void
    {
        $existing = $booking->passengers()->get();

        if (count($passengers) !== $existing->count()) {
            throw ValidationException::withMessages(['passengers' => 'Il numero di passeggeri non può cambiare.']);
        }

        foreach ($existing as $passenger) {
            $data = $passengers[$passenger->position];

            if (filled($data['birth_date'] ?? null) && $passenger->birth_date && $data['birth_date'] !== $passenger->birth_date->toDateString()) {
                throw ValidationException::withMessages([
                    "passengers.{$passenger->position}.birth_date" => 'La data di nascita non può cambiare: crea un nuovo preventivo.',
                ]);
            }
            if (isset($data['age']) && $passenger->age !== null && (int) $data['age'] !== $passenger->age) {
                throw ValidationException::withMessages([
                    "passengers.{$passenger->position}.age" => 'L\'età non può cambiare: crea un nuovo preventivo.',
                ]);
            }

            $passenger->update(Arr::except(Arr::only($data, self::PASSENGER_FIELDS), self::PRICE_FIELDS));
        }
    }
}

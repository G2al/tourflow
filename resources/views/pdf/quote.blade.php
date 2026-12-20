@extends('pdf.layout')

{{-- Documento della pratica: il titolo e il riquadro finale seguono lo stato. --}}
@section('title', $booking->documentTitle())

@section('header-extra')
    @if ($booking->status === \App\Enums\BookingStatus::Quote && $booking->quote_valid_until)
        <div class="muted">Valido fino al {{ $booking->quote_valid_until->format('d/m/Y') }}</div>
    @elseif ($booking->status === \App\Enums\BookingStatus::Option && $booking->option_expires_at)
        <div class="muted">Opzione valida fino al {{ $booking->option_expires_at->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</div>
    @elseif ($booking->confirmed_at)
        <div class="muted">Confermata il {{ $booking->confirmed_at->format('d/m/Y H:i') }}</div>
    @endif
    <div class="muted">Stato: {{ $booking->status->getLabel() }}</div>
@endsection

@section('conditions')
    @include('pdf.partials.conditions')
@endsection

@section('footer')
    <div class="highlight">
        @switch(true)
            @case($booking->status === \App\Enums\BookingStatus::Quote)
                Questo preventivo <strong>non blocca la disponibilità</strong>.
                @if ($booking->price_lock)
                    Il prezzo è garantito grazie all'opzione "Blocca prezzo".
                @else
                    Prezzi e disponibilità saranno verificati al momento della conferma.
                @endif
                @break
            @case($booking->status === \App\Enums\BookingStatus::Option)
                Le camere sono <strong>bloccate fino alla scadenza dell'opzione</strong>. Per non perderle conferma la pratica entro la scadenza.
                @break
            @case($booking->isConfirmed())
                Prenotazione <strong>confermata</strong>.
                @if ($booking->status === \App\Enums\BookingStatus::Paid)
                    Pratica saldata: il voucher per l'hotel è disponibile.
                @else
                    Il pagamento avviene con bonifico: i dati sono nella prefattura. A saldo ricevuto riceverai il voucher da presentare all'hotel.
                @endif
                @break
            @default
                Questa pratica non è più attiva.
        @endswitch
    </div>
@endsection

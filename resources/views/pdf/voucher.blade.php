{{-- Voucher da presentare all'hotel: riepilogo ordinato della prenotazione saldata. --}}
@php
    $passengers = $booking->passengers->keyBy('position');
    $guest = fn ($position) => $passengers[$position] ?? null;
    $guestLabel = function ($passenger) {
        if (! $passenger) {
            return '';
        }
        $extra = $passenger->age !== null ? " ({$passenger->age} anni)" : ($passenger->birth_date && $passenger->age_category->value !== 'adult' ? ' (nato il '.$passenger->birth_date->format('d/m/Y').')' : '');

        return $passenger->fullName().$extra;
    };
@endphp
<!doctype html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <title>Voucher {{ $booking->code }}</title>
    <style>
        @page { margin: 28px 34px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1f2937; }
        h1 { font-size: 22px; margin: 0; letter-spacing: 1px; }
        h2 { font-size: 12px; margin: 18px 0 6px; padding-bottom: 3px; border-bottom: 1px solid #d6c7b0; color: #9a3412; text-transform: uppercase; letter-spacing: .5px; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 5px 6px; vertical-align: top; }
        th { text-align: left; background: #faf5ee; font-size: 9.5px; text-transform: uppercase; color: #78716c; }
        .lines td { border-bottom: 1px solid #eee6da; }
        .muted { color: #78716c; }
        .code { font-size: 20px; font-weight: bold; letter-spacing: 2px; }
        .stamp { border: 2px solid #15803d; color: #15803d; border-radius: 6px; padding: 6px 10px; display: inline-block; font-weight: bold; text-transform: uppercase; }
        .box { border: 1px solid #e7dccb; border-radius: 6px; padding: 10px 12px; }
        .label { font-size: 9px; text-transform: uppercase; color: #78716c; letter-spacing: .5px; }
        .big { font-size: 13px; font-weight: bold; }
    </style>
</head>
<body>
<table>
    <tr>
        <td style="padding-left: 0;">
            @if (! empty($logo))<img src="{{ $logo }}" alt="{{ $company['company_name'] }}" style="height: 48px;"><br>@endif
            <div class="muted" style="margin-top: 4px;">
                {{ $company['company_name'] }} · {{ $company['address'] }}<br>
                {{ $company['contact_email'] }} @if ($company['contact_phone']) · {{ $company['contact_phone'] }} @endif
            </div>
        </td>
        <td style="text-align: right; padding-right: 0;">
            <h1>VOUCHER</h1>
            <div class="code">{{ $booking->code }}</div>
            <div style="margin-top: 6px;"><span class="stamp">Saldata</span></div>
        </td>
    </tr>
</table>

<p style="margin: 14px 0 0;">
    Si prega di fornire i servizi indicati ai clienti sotto elencati. Il presente voucher attesta che la prenotazione è <strong>confermata e interamente pagata</strong>
    a {{ $company['company_name'] }}.
</p>

@foreach ($booking->items as $item)
    @php
        $rooms = $item->breakdown['rooms'] ?? [];
        $board = collect($rooms)->pluck('board')->filter()->first() ?? $item->package?->board;
    @endphp
    <h2>{{ $item->mode->getLabel() }}</h2>
    <table>
        <tr>
            <td style="width: 50%; padding-left: 0;">
                <div class="box">
                    <div class="label">Hotel / servizio</div>
                    <div class="big">{{ $item->hotel?->name ?? $item->title }}</div>
                    @if ($item->hotel?->address)<div>{{ $item->hotel->address }}</div>@endif
                    @if ($item->hotel?->destination)<div class="muted">{{ $item->hotel->destination->name }}</div>@endif
                    @if ($board)<div style="margin-top: 4px;">Trattamento: <strong>{{ $board }}</strong></div>@endif
                </div>
            </td>
            <td style="width: 50%; padding-right: 0;">
                <div class="box">
                    <table>
                        <tr>
                            <td style="padding: 0;"><div class="label">{{ $item->nights ? 'Arrivo' : 'Data' }}</div><div class="big">{{ $item->start_date->format('d/m/Y') }}</div></td>
                            @if ($item->nights)
                                <td style="padding: 0;"><div class="label">Partenza</div><div class="big">{{ $item->end_date->format('d/m/Y') }}</div></td>
                                <td style="padding: 0;"><div class="label">Notti</div><div class="big">{{ $item->nights }}</div></td>
                            @endif
                        </tr>
                    </table>
                </div>
            </td>
        </tr>
    </table>

    @if ($item->flight)
        <p style="margin: 8px 0 0;">
            <strong>Volo</strong> da {{ $item->flight->departure_airport->getLabel() }}
            @if ($item->flight->carrier) · {{ $item->flight->carrier }} @endif
            @if ($item->flight->outbound_details)<br>Andata: {{ $item->flight->outbound_details }} @endif
            @if ($item->flight->return_details)<br>Ritorno: {{ $item->flight->return_details }} @endif
        </p>
    @endif

    @if ($rooms)
        <table class="lines" style="margin-top: 8px;">
            <tr><th style="width: 30px;">#</th><th>Camera</th><th>Ospiti</th></tr>
            @foreach ($rooms as $room)
                <tr>
                    <td>{{ $room['index'] + 1 }}</td>
                    <td><strong>{{ $room['room_type'] }}</strong></td>
                    <td>{!! collect($room['passengers'])->map(fn ($p) => e($guestLabel($guest($p))))->implode('<br>') !!}</td>
                </tr>
            @endforeach
        </table>
    @elseif (! empty($item->passenger_positions))
        <table class="lines" style="margin-top: 8px;">
            <tr><th>Partecipanti</th></tr>
            @foreach ($item->passenger_positions as $p)
                <tr><td>{{ $guestLabel($guest($p)) }}</td></tr>
            @endforeach
        </table>
    @endif

    @php
        $supplements = collect($rooms)->flatMap(fn ($room) => [...($room['mandatory_supplements'] ?? []), ...collect($room['optional_supplements'] ?? [])->where('selected', true)->all()])
            ->unique(fn ($s) => $s['date'].$s['label']);
    @endphp
    @if ($supplements->isNotEmpty())
        <p style="margin: 8px 0 0;"><strong>Servizi inclusi:</strong>
            {{ $supplements->map(fn ($s) => $s['label'].' ('.\Illuminate\Support\Carbon::parse($s['date'])->format('d/m/Y').')')->implode(', ') }}
        </p>
    @endif
@endforeach

<h2>Riferimenti</h2>
<table>
    <tr>
        <td style="width: 50%; padding-left: 0;">
            <div class="label">Referente</div>
            {{ $booking->contactFullName() }} · {{ $booking->contact_phone }}
        </td>
        <td style="width: 50%;">
            @if ($booking->agency)
                <div class="label">Agenzia</div>
                {{ $booking->agency->company_name }} · {{ $booking->agency->phone }}
                @if ($booking->agency_reference)<br>Rif. pratica agenzia: {{ $booking->agency_reference }}@endif
            @endif
        </td>
    </tr>
</table>

@if ($booking->notes)
    <p style="margin-top: 10px;"><span class="label">Note</span><br>{{ $booking->notes }}</p>
@endif

<p class="muted" style="margin-top: 24px; font-size: 9px;">
    Voucher emesso il {{ now()->format('d/m/Y') }} da {{ $company['company_name'] }}. Eventuali servizi non indicati sono a carico del cliente.
    In caso di necessità contattare {{ $company['contact_phone'] ?: $company['contact_email'] }}.
</p>
</body>
</html>

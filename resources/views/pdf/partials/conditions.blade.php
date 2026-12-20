{{-- Condizioni complete della pratica: penali per servizio, pagamento, condizioni accettate. --}}
@php
    $money = fn ($value) => "€ ".number_format((float) $value, 2, ",", ".");
    $fmt = fn ($date) => $date ? \Illuminate\Support\Carbon::parse($date)->format('d/m/Y') : null;
@endphp
<h2>Condizioni</h2>
@foreach ($booking->items as $item)
    @php
        $rateSheetRoom = collect($item->breakdown['rooms'] ?? [])->first(fn ($room) => ! empty($room['cancellation']));
    @endphp
    <p style="margin: 6px 0 2px;"><strong>Cancellazione — {{ $item->title }}</strong></p>
    @if ($rateSheetRoom)
        <table class="lines">
            @foreach ($rateSheetRoom['cancellation'] as $rule)
                <tr>
                    <td style="width: 45%;">
                        @if ($rule['from'] && $rule['to']) Dal {{ $fmt($rule['from']) }} al {{ $fmt($rule['to']) }}
                        @elseif ($rule['to']) Fino al {{ $fmt($rule['to']) }}
                        @else Dal {{ $fmt($rule['from']) }} @endif
                    </td>
                    <td>{{ $rule['label'] }}@if (! empty($rule['manual_review'])) <span class="muted">(importo da verificare con l'operatore)</span>@endif</td>
                    <td class="right" style="width: 90px;">@if ($rule['penalty'] !== null){{ $money($rule['penalty']) }}@endif</td>
                </tr>
            @endforeach
        </table>
        @if (! empty($rateSheetRoom['release_date']))
            <p class="small muted">Penali calcolate sulla prima camera; le altre camere seguono le stesse regole sul proprio importo.</p>
        @endif
    @elseif ($item->package?->cancellation_policy)
        <div class="small" style="white-space: pre-line;">{{ $item->package->cancellation_policy }}</div>
    @else
        <div class="small muted">Secondo le condizioni generali di vendita.</div>
    @endif
@endforeach

<p style="margin: 10px 0 2px;"><strong>Pagamento</strong></p>
<div class="small">
    @if ((float) $booking->deposit_percent >= 100)
        Saldo dell'intero importo ({{ $money($booking->amount_due) }}) con bonifico bancario dopo la conferma.
    @else
        Acconto del {{ rtrim(rtrim(number_format((float) $booking->deposit_percent, 2, ',', '.'), '0'), ',') }}% ({{ $money($booking->deposit_amount) }}) con bonifico alla conferma; saldo di {{ $money((float) $booking->amount_due - (float) $booking->deposit_amount) }} prima della partenza.
    @endif
</div>

@if ($booking->terms_accepted_at && ! empty($booking->accepted_legal_pages))
    <p style="margin: 10px 0 2px;"><strong>Condizioni accettate</strong></p>
    <div class="small">
        Il {{ $booking->terms_accepted_at->format('d/m/Y H:i') }}:
        {{ collect($booking->accepted_legal_pages)->pluck('title')->implode(', ') }}.
    </div>
@endif

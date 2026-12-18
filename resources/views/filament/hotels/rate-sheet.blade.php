{{-- Dettaglio listino importato: riepilogo, anomalie, una scheda per camera, regole e condizioni. --}}
@php
    $conditions = $sheet->conditions ?? [];
    $rules = $sheet->effectiveRules();
    $money = fn ($amount) => number_format((float) $amount, 0, ',', '.').' €';

    // Intestazioni bambini in chiaro, ricavate dalle stesse regole usate per il calcolo.
    $childLabels = [];
    foreach ($rules['children'] ?? [] as $position => $bands) {
        foreach ($bands as $band) {
            $childLabels[$band['column']] = $position.'° bambino<br><span style="font-weight:400;opacity:.7;">'.$band['min_age'].'–'.$band['max_age'].' anni</span>';
        }
    }
    $columns = ['sgl' => 'Singola', 'dbl' => 'Doppia', 'tpl' => 'Tripla'] + $childLabels;

    $muted = 'opacity:.65;';
    $card = 'border:1px solid rgba(127,127,127,.25);border-radius:12px;padding:16px;';
    $th = 'padding:8px 10px;text-align:left;font-size:12px;font-weight:600;border-bottom:1px solid rgba(127,127,127,.3);white-space:nowrap;vertical-align:bottom;';
    $td = 'padding:7px 10px;border-bottom:1px solid rgba(127,127,127,.12);white-space:nowrap;';
    $h = 'font-size:15px;font-weight:600;margin:0 0 10px;';
    $pill = fn ($bg, $fg) => "display:inline-block;padding:2px 10px;border-radius:999px;font-size:12px;font-weight:600;background:{$bg};color:{$fg};";
@endphp

<div style="display:flex;flex-direction:column;gap:20px;font-size:13px;line-height:1.5;">

    {{-- Riepilogo --}}
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;">
        @foreach ([
            'Trattamento' => $sheet->board,
            'Valuta' => $sheet->currency,
            'Vendibile' => $sheet->sale_from->format('d/m/Y').' – '.$sheet->sale_to->format('d/m/Y'),
            'Soggiorni' => $sheet->stay_from->format('d/m/Y').' – '.$sheet->stay_to->format('d/m/Y'),
        ] as $label => $value)
            <div style="{{ $card }}padding:12px 14px;">
                <div style="font-size:11px;text-transform:uppercase;letter-spacing:.04em;{{ $muted }}">{{ $label }}</div>
                <div style="font-weight:600;font-size:14px;">{{ $value }}</div>
            </div>
        @endforeach
        <div style="{{ $card }}padding:12px 14px;">
            <div style="font-size:11px;text-transform:uppercase;letter-spacing:.04em;{{ $muted }}">Stato</div>
            @if ($sheet->isPublished())
                <span style="{{ $pill('rgba(34,197,94,.18)', '#22c55e') }}">Pubblicato {{ $sheet->published_at->format('d/m/Y') }}</span>
            @else
                <span style="{{ $pill('rgba(127,127,127,.2)', 'inherit') }}">Non pubblicato</span>
            @endif
        </div>
    </div>

    {{-- Anomalie: in alto, perché vanno controllate prima di pubblicare --}}
    @if (! empty($sheet->anomalies))
        <div style="{{ $card }}border-color:rgba(245,158,11,.5);background:rgba(245,158,11,.08);">
            <p style="{{ $h }}color:#f59e0b;">⚠ {{ count($sheet->anomalies) }} punti da controllare sul PDF</p>
            <p style="margin:0 0 8px;{{ $muted }}">Il listino è stato importato comunque. Sono incongruenze del PDF del fornitore: verificale prima di pubblicare.</p>
            <ul style="list-style:disc;padding-left:20px;margin:0;">
                @foreach ($sheet->anomalies as $anomaly)<li>{{ $anomaly }}</li>@endforeach
            </ul>
        </div>
    @endif

    {{-- Una scheda per camera --}}
    <div>
        <p style="{{ $h }}">Prezzi per camera <span style="font-weight:400;font-size:12px;{{ $muted }}">a persona a notte, come sul listino</span></p>
        <div style="display:flex;flex-direction:column;gap:14px;">
            @foreach ($sheet->rooms as $room)
                <div style="{{ $card }}padding:0;overflow:hidden;">
                    <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;padding:12px 16px;background:rgba(127,127,127,.08);">
                        <div>
                            <span style="font-weight:600;font-size:14px;">{{ $room->roomType?->name ?? $room->source_name }}</span>
                            @if ($room->roomType && ! $room->roomType->is_active)
                                <span style="{{ $pill('rgba(127,127,127,.2)', 'inherit') }}margin-left:6px;">non attiva</span>
                            @endif
                            <div style="font-size:12px;{{ $muted }}">
                                {{ collect($room->occupancy)->map(fn ($text, $key) => strtoupper($key).': '.($text ?? '—'))->implode(' · ') }}
                            </div>
                        </div>
                        <div style="display:flex;gap:16px;font-size:12px;">
                            <span><span style="{{ $muted }}">Camere in allotment</span> <strong>{{ $room->allotment }}</strong></span>
                            <span><span style="{{ $muted }}">Max persone</span> <strong>{{ $room->capacity }}</strong></span>
                        </div>
                    </div>
                    <div style="overflow-x:auto;">
                        <table style="width:100%;border-collapse:collapse;">
                            <thead>
                                <tr>
                                    <th style="{{ $th }}">Periodo</th>
                                    <th style="{{ $th }}">Release</th>
                                    @foreach ($columns as $label)
                                        <th style="{{ $th }}text-align:right;">{!! $label !!}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($room->bands as $band)
                                    <tr>
                                        <td style="{{ $td }}">
                                            {{ $band->stay_from->format('d/m/Y') }} – {{ $band->stay_to->format('d/m/Y') }}
                                            @if ($band->season)<span style="font-size:11px;{{ $muted }}"> · {{ $band->season }}</span>@endif
                                        </td>
                                        <td style="{{ $td }}{{ $muted }}">{{ $band->release_days }} gg</td>
                                        @foreach (array_keys($columns) as $key)
                                            @php($value = $band->cell($key, $sheet->currency))
                                            <td style="{{ $td }}text-align:right;{{ in_array($value, ['FREE', 'N/A', '—'], true) ? $muted : 'font-weight:600;' }}">
                                                {{ $value === 'FREE' ? 'Gratis' : ($value === 'N/A' ? 'n.d.' : $value) }}
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endforeach
        </div>
    </div>

    {{-- Regole usate per il calcolo, in chiaro --}}
    <div style="{{ $card }}">
        <p style="{{ $h }}">
            Come calcola il sistema
            @if ($rules['provisional'] ?? false)
                <span style="{{ $pill('rgba(245,158,11,.18)', '#f59e0b') }}margin-left:6px;">regole provvisorie</span>
            @endif
        </p>
        <ul style="list-style:disc;padding-left:20px;margin:0;">
            <li>Adulto da <strong>{{ $rules['adult_from_age'] }} anni</strong>.</li>
            @foreach ($rules['children'] ?? [] as $position => $bands)
                <li>{{ $position }}° bambino: {{ collect($bands)->map(fn ($b) => $b['min_age'].'–'.$b['max_age'].' anni')->implode(' oppure ') }} (prezzo nella colonna corrispondente).</li>
            @endforeach
            <li>Cene: tariffa bambino da {{ $rules['supplement_child_ages']['min'] }} a {{ $rules['supplement_child_ages']['max'] }} anni; sotto i {{ $rules['supplement_child_ages']['min'] }} anni la camera va <strong>su richiesta</strong> (prezzo non indicato dal listino).</li>
            <li>Release contato dalla <strong>data di arrivo</strong>: superato il release la camera è su richiesta.</li>
            <li>Penale durante il release: <strong>{{ $rules['cancellation']['release_penalty_nights'] }} notti</strong>.</li>
        </ul>
    </div>

    {{-- Condizioni del fornitore --}}
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:14px;">
        @if (! empty($conditions['dinners']))
            <div style="{{ $card }}">
                <p style="{{ $h }}">Cene di gala</p>
                <table style="width:100%;border-collapse:collapse;">
                    <thead><tr><th style="{{ $th }}">Cena</th><th style="{{ $th }}text-align:right;">Adulto</th><th style="{{ $th }}text-align:right;">Bambino</th><th style="{{ $th }}">Tipo</th></tr></thead>
                    <tbody>
                        @foreach ($conditions['dinners'] as $dinner)
                            @php($mandatory = $dinner['adult']['mandatory'] ?? $dinner['child']['mandatory'] ?? false)
                            <tr>
                                <td style="{{ $td }}">
                                    {{ $dinner['date'] ? \Illuminate\Support\Carbon::parse($dinner['date'])->format('d/m/Y') : '' }}
                                    @if (! empty($dinner['name']))<div style="font-weight:600;">{{ $dinner['name'] }}@if (! empty($dinner['name_en'])) <span style="font-weight:400;{{ $muted }}">/ {{ $dinner['name_en'] }}</span>@endif</div>@endif
                                    <div style="font-size:11px;{{ $muted }}">{{ $dinner['label'] }}</div>
                                </td>
                                <td style="{{ $td }}text-align:right;font-weight:600;">{{ isset($dinner['adult']['amount']) ? $money($dinner['adult']['amount']) : '—' }}</td>
                                <td style="{{ $td }}text-align:right;font-weight:600;">{{ isset($dinner['child']['amount']) ? $money($dinner['child']['amount']) : '—' }}</td>
                                <td style="{{ $td }}">
                                    <span style="{{ $mandatory ? $pill('rgba(239,68,68,.15)', '#ef4444') : $pill('rgba(127,127,127,.2)', 'inherit') }}">{{ $mandatory ? 'Obbligatoria' : 'Facoltativa' }}</span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if (! empty($conditions['cancellation']))
            <div style="{{ $card }}">
                <p style="{{ $h }}">Penali di cancellazione</p>
                <table style="width:100%;border-collapse:collapse;">
                    <thead><tr><th style="{{ $th }}">Quando</th><th style="{{ $th }}">Penale</th></tr></thead>
                    <tbody>
                        @foreach ($conditions['cancellation'] as $rule)
                            <tr>
                                <td style="{{ $td }}white-space:normal;">{{ collect([$rule['from'], $rule['to']])->filter()->implode(' → ') }}</td>
                                <td style="{{ $td }}white-space:normal;">{{ $rule['charge'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    @if (! empty($conditions['children']['rules']) || ! empty($conditions['children']['notes']))
        <div style="{{ $card }}">
            <p style="{{ $h }}">Bambini e letti <span style="font-weight:400;font-size:12px;{{ $muted }}">testo del fornitore</span></p>
            <ul style="list-style:disc;padding-left:20px;margin:0;">
                @foreach ([...($conditions['children']['rules'] ?? []), ...($conditions['children']['notes'] ?? [])] as $rule)<li>{{ $rule }}</li>@endforeach
            </ul>
        </div>
    @endif

    @if (! empty($conditions['original_text']))
        <details style="{{ $card }}">
            <summary style="cursor:pointer;font-weight:600;">Testo originale del PDF</summary>
            <pre style="white-space:pre-wrap;font-size:12px;margin:10px 0 0;{{ $muted }}">{{ $conditions['original_text'] }}</pre>
        </details>
    @endif
</div>

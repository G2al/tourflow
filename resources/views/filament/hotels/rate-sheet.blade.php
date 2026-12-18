{{-- Dettaglio listino importato: una riga per camera e periodo, poi condizioni e anomalie. --}}
@php
    $conditions = $sheet->conditions ?? [];
    $labels = ['sgl' => 'SGL', 'dbl' => 'DBL', 'tpl' => 'TPL', 'chd1' => 'CHD 1°', 'chd2' => 'CHD 2°', 'chd3' => 'CHD 2°'];
    $cell = 'padding:4px 8px;border-bottom:1px solid rgba(127,127,127,.2);white-space:nowrap;';
@endphp

<div style="display:flex;flex-direction:column;gap:16px;font-size:13px;">
    <p>
        <strong>{{ $sheet->board }}</strong> · {{ $sheet->currency }} ·
        vendita {{ $sheet->sale_from->format('d/m/Y') }}–{{ $sheet->sale_to->format('d/m/Y') }} ·
        soggiorno {{ $sheet->stay_from->format('d/m/Y') }}–{{ $sheet->stay_to->format('d/m/Y') }} ·
        <em>non pubblicato</em>. Quote a persona a notte, come stampate sul listino.
    </p>

    <div style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;">
            <thead>
                <tr style="text-align:left;">
                    <th style="{{ $cell }}">Camera</th>
                    <th style="{{ $cell }}">Allotment</th>
                    <th style="{{ $cell }}">Capacità</th>
                    <th style="{{ $cell }}">Periodo</th>
                    <th style="{{ $cell }}">Release</th>
                    @foreach ($labels as $key => $label)
                        <th style="{{ $cell }}" title="{{ $sheet->child_bands[$key] ?? '' }}">
                            {{ $label }}
                            @if (isset($sheet->child_bands[$key]))<br><small style="font-weight:normal;">{{ $sheet->child_bands[$key] }}</small>@endif
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($sheet->rooms as $room)
                    @foreach ($room->bands as $band)
                        <tr>
                            <td style="{{ $cell }}">
                                @if ($loop->first)
                                    <strong>{{ $room->roomType?->name ?? $room->source_name }}</strong>
                                    @if ($room->roomType && ! $room->roomType->is_active)<small>(inattiva)</small>@endif
                                @endif
                            </td>
                            <td style="{{ $cell }}">{{ $loop->first ? $room->allotment : '' }}</td>
                            <td style="{{ $cell }}">
                                @if ($loop->first)
                                    {{ $room->capacity }}
                                    <br><small>{{ collect($room->occupancy)->map(fn ($text, $key) => strtoupper($key).': '.($text ?? '—'))->implode(' · ') }}</small>
                                @endif
                            </td>
                            <td style="{{ $cell }}">
                                {{ $band->stay_from->format('d/m/Y') }}–{{ $band->stay_to->format('d/m/Y') }}
                                @if ($band->season)<small>({{ $band->season }})</small>@endif
                            </td>
                            <td style="{{ $cell }}">{{ $band->release_days }} gg</td>
                            @foreach (array_keys($labels) as $key)
                                <td style="{{ $cell }}">{{ $band->cell($key, $sheet->currency) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </table>
    </div>

    @if (! empty($sheet->anomalies))
        <div>
            <strong>Anomalie</strong>
            <ul style="list-style:disc;padding-left:20px;">
                @foreach ($sheet->anomalies as $anomaly)<li>{{ $anomaly }}</li>@endforeach
            </ul>
        </div>
    @endif

    @if (! empty($conditions['children']['rules']) || ! empty($conditions['children']['notes']))
        <div>
            <strong>Bambini e letti</strong>
            <ul style="list-style:disc;padding-left:20px;">
                @foreach ([...($conditions['children']['rules'] ?? []), ...($conditions['children']['notes'] ?? [])] as $rule)<li>{{ $rule }}</li>@endforeach
            </ul>
        </div>
    @endif

    @if (! empty($conditions['dinners']))
        <div>
            <strong>Cene</strong>
            <ul style="list-style:disc;padding-left:20px;">
                @foreach ($conditions['dinners'] as $dinner)
                    <li>
                        {{ $dinner['label'] }}{{ $dinner['date'] ? ' ('.\Illuminate\Support\Carbon::parse($dinner['date'])->format('d/m/Y').')' : '' }}:
                        adulto {{ $dinner['adult']['text'] ?? '—' }}, bambino {{ $dinner['child']['text'] ?? '—' }}
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if (! empty($conditions['cancellation']))
        <div>
            <strong>Penali</strong>
            <ul style="list-style:disc;padding-left:20px;">
                @foreach ($conditions['cancellation'] as $rule)
                    <li>{{ collect([$rule['from'], $rule['to']])->filter()->implode(' → ') }}: {{ $rule['charge'] }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if (! empty($conditions['original_text']))
        <details>
            <summary style="cursor:pointer;">Testo originale delle condizioni</summary>
            <pre style="white-space:pre-wrap;font-size:12px;">{{ $conditions['original_text'] }}</pre>
        </details>
    @endif
</div>

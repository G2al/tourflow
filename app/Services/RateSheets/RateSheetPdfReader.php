<?php

namespace App\Services\RateSheets;

use App\Enums\RateCellStatus;
use App\Models\HotelRateSheetBand;
use App\Support\NameKey;
use Carbon\CarbonImmutable;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Legge un listino hotel esportato da Excel in PDF (tabelle tariffe per
 * camera, tabella allotment/occupazioni, note e penali).
 *
 * Il testo è ricostruito per coordinate: ogni riga del foglio è un insieme
 * di frammenti con la stessa y, ogni frammento va nella colonna
 * dell'intestazione più vicina. Così le celle vuote restano vuote invece
 * di far scorrere i valori a sinistra.
 */
class RateSheetPdfReader
{
    /** Distanza verticale massima (pt) tra frammenti della stessa riga. */
    private const LINE_TOLERANCE = 2.0;

    private const DATE = '\d{2}\/\d{2}\/\d{4}';

    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
        'gen' => 1, 'mag' => 5, 'giu' => 6, 'lug' => 7, 'ago' => 8, 'set' => 9, 'ott' => 10, 'dic' => 12];

    /** @var list<string> */
    private array $anomalies = [];

    public function read(string $path): ParsedRateSheet
    {
        $this->anomalies = [];
        $lines = $this->lines($path);

        $hotel = $this->labelValue($lines, 'HOTEL') ?? throw new RateSheetImportException('Nome hotel non trovato nel listino.');
        [$saleFrom, $saleTo] = $this->window($lines, '(?:prenotazione|booking|sale)') ?? throw new RateSheetImportException('Periodo di prenotazione non trovato.');
        [$stayFrom, $stayTo] = $this->window($lines, '(?:soggiorno|stay)') ?? throw new RateSheetImportException('Periodo di soggiorno non trovato.');

        [$rooms, $childBands, $allocationLine] = $this->rateTables($lines);
        [$rooms, $conditionsStart] = $this->allocations($lines, $allocationLine, $rooms);

        foreach ($rooms as $room) {
            $this->checkRoom($room, $stayFrom, $stayTo);
        }

        $conditions = $this->conditions(array_slice($lines, $conditionsStart), $stayFrom, $stayTo);
        $this->checkChildAges($childBands, $conditions);

        return new ParsedRateSheet(
            hotelName: $hotel,
            city: $this->labelValue($lines, 'CITY'),
            board: $this->labelValue($lines, 'MEAL PLAN'),
            currency: $this->currency($this->labelValue($lines, 'CURRENCY')),
            saleFrom: $saleFrom,
            saleTo: $saleTo,
            stayFrom: $stayFrom,
            stayTo: $stayTo,
            childBands: $childBands,
            rooms: array_values($rooms),
            conditions: $conditions,
            anomalies: $this->anomalies,
        );
    }

    /**
     * Righe di testo della pagina, dall'alto in basso, ognuna con i suoi
     * frammenti ordinati per x.
     *
     * @return list<array{y: float, text: string, items: list<array{x: float, text: string}>}>
     */
    private function lines(string $path): array
    {
        try {
            $pages = (new Parser)->parseFile($path)->getPages();
        } catch (Throwable) {
            throw new RateSheetImportException('Il file PDF non è leggibile.');
        }

        $lines = [];
        foreach ($pages as $page) {
            $items = [];
            foreach ($page->getDataTm() as [$matrix, $text]) {
                $text = trim(preg_replace(['/[\p{Co}\p{Cc}\x{FEFF}]/u', '/\s+/u'], ['', ' '], (string) $text));
                if ($text !== '') {
                    $items[] = ['x' => (float) $matrix[4], 'y' => (float) $matrix[5], 'text' => $text];
                }
            }
            usort($items, fn ($a, $b) => [$b['y'], $a['x']] <=> [$a['y'], $b['x']]);

            $current = [];
            foreach ($items as $item) {
                if ($current !== [] && end($current)['y'] - $item['y'] > self::LINE_TOLERANCE) {
                    $lines[] = $this->line($current);
                    $current = [];
                }
                $current[] = $item;
            }
            if ($current !== []) {
                $lines[] = $this->line($current);
            }
        }

        if ($lines === []) {
            throw new RateSheetImportException('Il PDF non contiene testo leggibile (scansioni non supportate).');
        }

        return $lines;
    }

    private function line(array $items): array
    {
        $y = max(array_column($items, 'y'));
        usort($items, fn ($a, $b) => $a['x'] <=> $b['x']);
        $items = array_map(fn ($item) => ['x' => $item['x'], 'text' => $item['text']], $items);

        return ['y' => $y, 'text' => implode(' ', array_column($items, 'text')), 'items' => $items];
    }

    /** Valore a destra di un'etichetta dell'intestazione (HOTEL, CITY...). */
    private function labelValue(array $lines, string $label): ?string
    {
        foreach ($lines as $line) {
            foreach ($line['items'] as $item) {
                if (strcasecmp($item['text'], $label) === 0) {
                    $value = implode(' ', array_column(array_filter($line['items'], fn ($other) => $other['x'] > $item['x']), 'text'));

                    return $value === '' ? null : $value;
                }
            }
        }

        return null;
    }

    /** @return array{0: string, 1: string}|null */
    private function window(array $lines, string $keyword): ?array
    {
        foreach ($lines as $line) {
            if (preg_match('/'.$keyword.'\D*('.self::DATE.')\D+('.self::DATE.')/i', $line['text'], $m)) {
                return $this->range($m[1], $m[2], $line['text']);
            }
        }

        return null;
    }

    private function currency(?string $value): ?string
    {
        return match (strtoupper(trim((string) $value))) {
            '' => null,
            'EURO', 'EUR', '€' => 'EUR',
            'USD', 'DOLLAR', 'US DOLLAR', '$' => 'USD',
            default => strtoupper(trim($value)),
        };
    }

    /**
     * Tabelle tariffe: ogni intestazione ROOM TYPE/IN/OUT apre un blocco
     * che termina alla successiva o alla tabella allotment.
     *
     * @return array{0: array<string, array>, 1: array<string, string>, 2: int}
     */
    private function rateTables(array $lines): array
    {
        $headers = [];
        $allocationLine = null;
        foreach ($lines as $index => $line) {
            $texts = array_map('strtoupper', array_column($line['items'], 'text'));
            if (in_array('ROOM TYPE', $texts, true) && in_array('IN', $texts, true) && in_array('OUT', $texts, true)) {
                $headers[] = $index;
            } elseif ($allocationLine === null && preg_grep('/ALLOCATION/i', $texts)) {
                $allocationLine = $index;
            }
        }

        if ($headers === []) {
            throw new RateSheetImportException('Nessuna tabella tariffe trovata (intestazione ROOM TYPE / IN / OUT).');
        }
        if ($allocationLine === null) {
            throw new RateSheetImportException('Tabella allotment (N. OF ALLOCATION) non trovata.');
        }

        $rooms = [];
        $childBands = [];
        foreach ($headers as $position => $headerIndex) {
            $columns = $this->rateColumns($lines[$headerIndex]);
            $end = $headers[$position + 1] ?? $allocationLine;

            $bands = $this->childBandLabels($lines, $headerIndex, $columns);
            if ($childBands === []) {
                $childBands = $bands;
            } elseif ($bands !== $childBands) {
                $this->anomaly('Etichette delle colonne bambini diverse tra le tabelle: '.implode(' / ', $bands));
            }

            $this->rateRows(array_slice($lines, $headerIndex + 1, $end - $headerIndex - 1), $columns, $rooms);
        }

        if ($rooms === []) {
            throw new RateSheetImportException('Nessuna riga tariffaria trovata.');
        }

        return [$rooms, $childBands, $allocationLine];
    }

    /** @return array<string, float> colonna => x dell'intestazione */
    private function rateColumns(array $header): array
    {
        $columns = [];
        $children = 0;
        foreach ($header['items'] as $item) {
            $key = match (true) {
                strcasecmp($item['text'], 'ROOM TYPE') === 0 => 'room',
                strcasecmp($item['text'], 'IN') === 0 => 'in',
                strcasecmp($item['text'], 'OUT') === 0 => 'out',
                (bool) preg_match('/release/i', $item['text']) => 'release',
                in_array(strtoupper($item['text']), ['SGL', 'DBL', 'TPL'], true) => strtolower($item['text']),
                strcasecmp($item['text'], 'CHD') === 0 => 'chd'.(++$children),
                default => null,
            };
            if ($key !== null) {
                $columns[$key] = $item['x'];
            }
        }

        $missing = array_diff(['room', 'in', 'out', 'release', ...HotelRateSheetBand::PRICES], array_keys($columns));
        if ($missing !== [] || $children !== 3) {
            throw new RateSheetImportException('Intestazione tabella tariffe incompleta: '.$header['text']);
        }

        return $columns;
    }

    /** Etichette delle colonne CHD, scritte nelle due righe sopra l'intestazione. */
    private function childBandLabels(array $lines, int $headerIndex, array $columns): array
    {
        $labels = ['chd1' => [], 'chd2' => [], 'chd3' => []];
        foreach (array_slice($lines, max(0, $headerIndex - 2), min(2, $headerIndex)) as $line) {
            foreach ($line['items'] as $item) {
                $column = $this->nearest($item['x'], $columns);
                if (isset($labels[$column])) {
                    $labels[$column][] = $item['text'];
                }
            }
        }

        return array_map(fn (array $parts) => implode(' ', $parts), $labels);
    }

    /** Righe di un blocco tariffe: fasce (con date) ed etichette di stagione. */
    private function rateRows(array $lines, array $columns, array &$rooms): void
    {
        $roomKey = null;
        $season = null;

        foreach ($lines as $line) {
            $cells = $this->cells($line, $columns);

            if (! preg_match('/'.self::DATE.'/', $line['text'])) {
                // Riga senza date: solo un'etichetta nella colonna camera (es. "Summer") apre una stagione.
                if ($roomKey !== null && array_keys($cells) === ['room'] && NameKey::of($cells['room']) !== $roomKey) {
                    $season = $cells['room'];
                }

                continue;
            }

            if (($cells['room'] ?? '') !== '') {
                $key = NameKey::of($cells['room']);
                if (! isset($rooms[$key])) {
                    $rooms[$key] = ['name' => $cells['room'], 'allotment' => 0, 'capacity' => 0, 'occupancy' => [], 'bands' => []];
                } elseif ($rooms[$key]['name'] !== $cells['room']) {
                    $this->anomaly('Camera scritta in modo diverso: «'.$rooms[$key]['name'].'» / «'.$cells['room'].'»');
                }
                if ($roomKey !== null && $key !== $roomKey) {
                    $season = null;
                }
                $roomKey = $key;
            }

            if ($roomKey === null) {
                throw new RateSheetImportException('Riga tariffaria senza camera: '.$line['text']);
            }

            $rooms[$roomKey]['bands'][] = $this->band($cells, $season, $line['text']);
        }
    }

    private function band(array $cells, ?string $season, string $text): array
    {
        if (! preg_match('/^'.self::DATE.'$/', $cells['in'] ?? '') || ! preg_match('/^'.self::DATE.'$/', $cells['out'] ?? '')) {
            throw new RateSheetImportException('Date della riga non allineate: '.$text);
        }
        if (! preg_match('/^\d+$/', $cells['release'] ?? '')) {
            throw new RateSheetImportException('Release mancante o non numerico: '.$text);
        }

        [$from, $to] = $this->range($cells['in'], $cells['out'], $text);
        $band = ['season' => $season, 'stay_from' => $from, 'stay_to' => $to, 'release_days' => (int) $cells['release']];

        foreach (HotelRateSheetBand::PRICES as $key) {
            [$band[$key.'_status'], $band[$key.'_amount']] = $this->price($cells[$key] ?? '', $text);
        }

        return $band;
    }

    /** @return array{0: string, 1: ?string} stato e importo */
    private function price(string $value, string $text): array
    {
        $value = strtoupper(trim(str_replace('€', '', $value)));

        return match (true) {
            $value === '' => [RateCellStatus::Empty->value, null],
            $value === 'FREE' => [RateCellStatus::Free->value, null],
            in_array($value, ['N/A', 'NA', 'N.A.', 'N.A'], true) => [RateCellStatus::NotAvailable->value, null],
            (bool) preg_match('/^\d+(?:[.,]\d{1,2})?$/', $value) => [RateCellStatus::Price->value, number_format((float) str_replace(',', '.', $value), 2, '.', '')],
            default => throw new RateSheetImportException("Valore «{$value}» non riconosciuto nella riga: {$text}"),
        };
    }

    /**
     * Tabella allotment: una riga per camera con quantità, capacità e
     * occupazioni. Ogni camera delle tariffe deve comparire una volta sola.
     *
     * @return array{0: array<string, array>, 1: int} camere e indice della prima riga successiva
     */
    private function allocations(array $lines, int $headerIndex, array $rooms): array
    {
        $header = $lines[$headerIndex];
        $sub = $lines[$headerIndex + 1] ?? ['items' => []];
        $columns = [];
        foreach ([...$header['items'], ...$sub['items']] as $item) {
            $key = match (true) {
                (bool) preg_match('/ALLOCATION/i', $item['text']) => 'allotment',
                (bool) preg_match('/CAPACITY/i', $item['text']) => 'capacity',
                in_array(strtoupper($item['text']), ['SGL', 'DBL', 'TPL'], true) => strtolower($item['text']),
                default => null,
            };
            if ($key !== null) {
                $columns[$key] ??= $item['x'];
            }
        }
        if (count($columns) !== 5) {
            throw new RateSheetImportException('Intestazione tabella allotment incompleta.');
        }

        $seen = [];
        $index = $headerIndex + 2;
        for (; $index < count($lines); $index++) {
            $line = $lines[$index];
            $name = implode(' ', array_column(array_filter($line['items'], fn ($item) => $item['x'] < $columns['allotment']), 'text'));
            if ($name === '') {
                break;
            }
            $cells = $this->cells(['items' => array_filter($line['items'], fn ($item) => $item['x'] >= $columns['allotment'])], $columns);
            if (! preg_match('/^\d+$/', $cells['allotment'] ?? '') || ! preg_match('/^\d+$/', $cells['capacity'] ?? '')) {
                throw new RateSheetImportException('Riga allotment non leggibile: '.$line['text']);
            }

            $key = NameKey::of($name);
            if (! isset($rooms[$key])) {
                throw new RateSheetImportException("La camera «{$name}» della tabella allotment non ha tariffe.");
            }
            if (isset($seen[$key])) {
                throw new RateSheetImportException("La camera «{$name}» compare più volte nella tabella allotment.");
            }
            $seen[$key] = true;

            $rooms[$key]['allotment'] = (int) $cells['allotment'];
            $rooms[$key]['capacity'] = (int) $cells['capacity'];
            $rooms[$key]['occupancy'] = ['sgl' => $cells['sgl'] ?? null, 'dbl' => $cells['dbl'] ?? null, 'tpl' => $cells['tpl'] ?? null];
        }

        if ($missing = array_diff_key($rooms, $seen)) {
            throw new RateSheetImportException('Camere senza allotment: '.implode(', ', array_column($missing, 'name')));
        }

        return [$rooms, $index];
    }

    /** Fasce sovrapposte, buchi, fuori soggiorno, celle vuote, bambini ammessi senza prezzo. */
    private function checkRoom(array $room, string $stayFrom, string $stayTo): void
    {
        $bands = $room['bands'];
        usort($bands, fn ($a, $b) => $a['stay_from'] <=> $b['stay_from']);
        $name = $room['name'];

        foreach ($bands as $i => $band) {
            $period = $this->period($band);
            if ($band['stay_from'] < $stayFrom || $band['stay_to'] > $stayTo) {
                $this->anomaly("{$name} {$period}: fascia fuori dal periodo di soggiorno.");
            }
            $empty = array_filter(HotelRateSheetBand::PRICES, fn ($key) => $band[$key.'_status'] === RateCellStatus::Empty->value);
            if ($empty !== []) {
                $this->anomaly("{$name} {$period}: celle vuote ".strtoupper(implode(', ', $empty)).'.');
            }
            $previous = $bands[$i - 1] ?? null;
            if ($previous && $band['stay_from'] <= $previous['stay_to']) {
                $this->anomaly("{$name} {$period}: fascia sovrapposta alla precedente.");
            } elseif ($previous && CarbonImmutable::parse($previous['stay_to'])->addDay()->toDateString() < $band['stay_from']) {
                $this->anomaly("{$name}: date scoperte prima del {$this->period($band)}.");
            }
        }

        if ($bands[0]['stay_from'] > $stayFrom || end($bands)['stay_to'] < $stayTo) {
            $this->anomaly("{$name}: le fasce non coprono tutto il periodo di soggiorno.");
        }

        $childPrices = array_merge(...array_map(fn ($band) => [$band['chd1_status'], $band['chd2_status'], $band['chd3_status']], $bands));
        if (preg_grep('/\bCHD\b/i', array_filter($room['occupancy'])) && array_unique($childPrices) === [RateCellStatus::NotAvailable->value]) {
            $this->anomaly("{$name}: l'occupazione ammette bambini ma tutte le quote CHD sono N/A.");
        }
    }

    /** Età dei bambini in note/regole diverse da quelle delle colonne CHD. */
    private function checkChildAges(array $childBands, array $conditions): void
    {
        $columnRanges = array_merge(...array_values(array_map($this->ageRanges(...), $childBands)));
        $texts = [...$conditions['children']['rules'], ...$conditions['children']['notes']];

        foreach ($texts as $text) {
            foreach ($this->ageRanges($text) as [$from, $to]) {
                foreach ($columnRanges as [$columnFrom, $columnTo]) {
                    if ($to === $columnTo && $from !== $columnFrom) {
                        $this->anomaly("Età bambini incongruenti: «{$text}» rispetto alla colonna {$columnFrom}–{$columnTo}.99 anni.");
                    }
                }
            }
        }
    }

    /** @return list<array{0: int, 1: int}> */
    private function ageRanges(string $text): array
    {
        preg_match_all('/(\d{1,2})(?:\.\d+)?\s*(?:–|—|-|~|to)\s*(\d{1,2})(?:\.\d+)?/iu', $text, $matches, PREG_SET_ORDER);

        return array_map(fn ($m) => [(int) $m[1], (int) $m[2]], $matches);
    }

    /**
     * Note dopo le tabelle: regole bambini numerate, cene obbligatorie o
     * facoltative, penali; più il testo originale per tutto il resto.
     */
    private function conditions(array $lines, string $stayFrom, string $stayTo): array
    {
        $rules = [];
        $dinners = [];
        $cancellation = [];
        $notes = [];

        $ruleX = null;
        foreach ($lines as $line) {
            foreach ($line['items'] as $item) {
                if (preg_match('/^\d+\s*\)/', $item['text'])) {
                    $ruleX = $item['x'];
                    break 2;
                }
            }
        }

        $dinnerColumns = null;
        $inCancellation = false;
        foreach ($lines as $line) {
            $items = $line['items'];

            // Le regole numerate occupano righe consecutive allineate alla stessa x.
            $ruleItems = $ruleX === null ? [] : array_filter($items, fn ($item) => abs($item['x'] - $ruleX) < 1);
            if ($ruleItems !== []) {
                $rules[] = implode(' ', array_column($ruleItems, 'text'));
                $items = array_values(array_diff_key($items, $ruleItems));
            } elseif ($rules !== []) {
                $ruleX = null;
            }

            if (preg_match('/cancell?ation policy/i', $line['text'])) {
                $inCancellation = true;

                continue;
            }
            if ($inCancellation && count($items) >= 2 && ! preg_match('/^from to$/i', $line['text'])) {
                $parts = array_column($items, 'text');
                $charge = array_pop($parts);
                $cancellation[] = ['from' => $parts[0], 'to' => $parts[1] ?? null, 'charge' => $charge];

                continue;
            }
            if ($inCancellation && preg_match('/^from to$/i', $line['text'])) {
                continue;
            }

            $rates = array_filter($items, fn ($item) => preg_match('/^rate per/i', $item['text']));
            if (count($rates) >= 2) {
                foreach ($rates as $item) {
                    $dinnerColumns[preg_match('/CHD|CHILD/i', $item['text']) ? 'child' : 'adult'] = $item['x'];
                }

                continue;
            }

            $amounts = array_filter($items, fn ($item) => $this->amount($item['text']) !== null);
            if ($dinnerColumns !== null && $amounts !== []) {
                $label = $this->cleanLabel(implode(' ', array_column(array_diff_key($items, $amounts), 'text')));
                $dinner = ['label' => $label, 'date' => $this->dinnerDate($label, $stayFrom, $stayTo), 'adult' => null, 'child' => null];
                foreach ($amounts as $item) {
                    $dinner[$this->nearest($item['x'], $dinnerColumns)] = $this->amount($item['text']);
                }
                if ($dinner['date'] === null) {
                    $this->anomaly("Cena «{$label}»: data non riconosciuta.");
                }
                $dinners[] = $dinner;

                continue;
            }

            if ($items !== []) {
                $notes[] = $this->cleanLabel(implode(' ', array_column($items, 'text')));
            }
        }

        $rules = $this->splitRules(implode(' ', $rules));

        return [
            'children' => [
                'rules' => $rules,
                'notes' => array_values(preg_grep('/child|chd|bambin/i', $notes)),
            ],
            'beds' => array_values(preg_grep('/\bbeds?\b|lett[oi]/i', $rules)),
            'dinners' => $dinners,
            'cancellation' => $cancellation,
            'original_text' => implode("\n", array_column($lines, 'text')),
        ];
    }

    /** @return list<string> */
    private function splitRules(string $text): array
    {
        $parts = preg_split('/(?:^|\s)\d+\s*\)\s*/', trim($text), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter(array_map('trim', $parts)));
    }

    /** @return array{amount: string, currency: ?string, mandatory: ?bool, text: string}|null */
    private function amount(string $text): ?array
    {
        if (! preg_match('/^(\d+(?:[.,]\d+)?)\s*(EURO|EUR|€|USD|\$)?\s*(?:\(\s*([a-z]+)\s*\))?$/i', $text, $m) || (empty($m[2]) && empty($m[3]))) {
            return null;
        }
        $obligation = strtolower($m[3] ?? '');

        return [
            'amount' => number_format((float) str_replace(',', '.', $m[1]), 2, '.', ''),
            'currency' => empty($m[2]) ? null : $this->currency($m[2]),
            'mandatory' => match (true) {
                in_array($obligation, ['compulsory', 'mandatory', 'obbligatorio', 'obbligatoria'], true) => true,
                in_array($obligation, ['optional', 'facoltativo', 'facoltativa'], true) => false,
                default => null,
            },
            'text' => $text,
        ];
    }

    /** Data di una cena ("Xmas – Dec 24th"), nell'anno che cade nel soggiorno. */
    private function dinnerDate(string $label, string $stayFrom, string $stayTo): ?string
    {
        if (! preg_match('/\b('.implode('|', array_keys(self::MONTHS)).')[a-z]*\b/i', $label, $month)
            || ! preg_match('/\b(\d{1,2})(?:st|nd|rd|th)?\b/i', $label, $day)) {
            return null;
        }

        foreach (range((int) substr($stayFrom, 0, 4), (int) substr($stayTo, 0, 4)) as $year) {
            if (checkdate($monthNumber = self::MONTHS[strtolower(substr($month[1], 0, 3))], (int) $day[1], $year)) {
                $date = sprintf('%04d-%02d-%02d', $year, $monthNumber, $day[1]);
                if ($date >= $stayFrom && $date <= $stayTo) {
                    return $date;
                }
            }
        }

        return null;
    }

    private function cleanLabel(string $text): string
    {
        return trim(preg_replace(['/(\d)\s+(st|nd|rd|th)\b/i', '/\s+([,.])/'], ['$1$2', '$1'], $text));
    }

    /** @return array<string, string> colonna => testo, solo celle non vuote */
    private function cells(array $line, array $columns): array
    {
        $cells = [];
        foreach ($line['items'] as $item) {
            $column = $this->nearest($item['x'], $columns);
            $cells[$column] = isset($cells[$column]) ? $cells[$column].' '.$item['text'] : $item['text'];
        }

        return $cells;
    }

    private function nearest(float $x, array $columns): string
    {
        $best = null;
        foreach ($columns as $key => $columnX) {
            if ($best === null || abs($x - $columnX) < abs($x - $columns[$best])) {
                $best = $key;
            }
        }

        return $best;
    }

    /** @return array{0: string, 1: string} */
    private function range(string $from, string $to, string $text): array
    {
        $dates = [];
        foreach ([$from, $to] as $value) {
            $date = CarbonImmutable::createFromFormat('!d/m/Y', $value);
            if ($date === null || $date->format('d/m/Y') !== $value) {
                throw new RateSheetImportException("Data «{$value}» non valida: {$text}");
            }
            $dates[] = $date->toDateString();
        }
        if ($dates[0] > $dates[1]) {
            throw new RateSheetImportException("Periodo invertito: {$text}");
        }

        return $dates;
    }

    private function period(array $band): string
    {
        return CarbonImmutable::parse($band['stay_from'])->format('d/m/Y').'–'.CarbonImmutable::parse($band['stay_to'])->format('d/m/Y');
    }

    private function anomaly(string $message): void
    {
        if (! in_array($message, $this->anomalies, true)) {
            $this->anomalies[] = $message;
        }
    }
}

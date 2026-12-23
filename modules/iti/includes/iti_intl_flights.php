<?php
/**
 * iti_intl_flights.php — the guests' international arrival / departure flights of a program (1 Dec 2026).
 *
 * Stored as text in iti_program_booking.arrival_details / departure_details: written by the final from the
 * Calc (Calc arrival / departure cells, e.g. "ET 867 ADD-JRO 21DEC 15:45-18:05", "ET 814 JRO-ADD 26DEC 19:10")
 * and by the Agent API iti_update_program (fields.arrival / fields.departure). Parsed here when possible; the
 * raw text is always kept. The guests buy them (never a voucher of their own): the vouchers put them on the
 * airport transfers (voucher_program.php), the documents on the first / last day (iti_doc_data()), the API in
 * iti_program.
 */

require_once __DIR__ . '/../../../includes/flight_times.php';   // AM / PM, full dates

const ITI_IF_MONTHS = 'JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC';

/** Airline names by IATA code (only to print "Ethiopian Airlines ET 867"); unknown code → the flight number alone. */
const ITI_IF_AIRLINES = [
    'ET' => 'Ethiopian Airlines', 'QR' => 'Qatar Airways', 'TK' => 'Turkish Airlines', 'KL' => 'KLM', 'AF' => 'Air France',
    'EK' => 'Emirates', 'KQ' => 'Kenya Airways', 'TC' => 'Air Tanzania', 'PW' => 'Precision Air', 'LX' => 'Swiss',
    'LH' => 'Lufthansa', 'SN' => 'Brussels Airlines', 'WB' => 'RwandAir', 'FZ' => 'flydubai', 'MS' => 'EgyptAir',
    'WY' => 'Oman Air', 'AZ' => 'ITA Airways', 'IB' => 'Iberia', 'UX' => 'Air Europa', 'BA' => 'British Airways',
    'EY' => 'Etihad Airways', 'SA' => 'South African Airways', 'OS' => 'Austrian Airlines', 'TP' => 'TAP Air Portugal',
    'NO' => 'Neos', 'XY' => 'flynas', 'G9' => 'Air Arabia', '5H' => 'Fly540', 'B5' => 'Flightlink',
];

/** Cities / airports by IATA code for the codes not in iti_destinations (that table wins: JRO, ZNZ, DAR, NBO…). */
const ITI_IF_CITIES = [
    'ADD' => 'Addis Ababa', 'DOH' => 'Doha', 'DXB' => 'Dubai', 'AUH' => 'Abu Dhabi', 'IST' => 'Istanbul', 'AMS' => 'Amsterdam',
    'CDG' => 'Paris', 'FRA' => 'Frankfurt', 'MUC' => 'Munich', 'ZRH' => 'Zurich', 'GVA' => 'Geneva', 'VIE' => 'Vienna',
    'BRU' => 'Brussels', 'LHR' => 'London', 'LGW' => 'London', 'MAD' => 'Madrid', 'BCN' => 'Barcelona', 'LIS' => 'Lisbon',
    'FCO' => 'Rome', 'MXP' => 'Milan', 'LIN' => 'Milan', 'BGY' => 'Bergamo', 'VCE' => 'Venice', 'BLQ' => 'Bologna',
    'NAP' => 'Naples', 'TRN' => 'Turin', 'PSA' => 'Pisa', 'FLR' => 'Florence', 'VRN' => 'Verona', 'CTA' => 'Catania',
    'PMO' => 'Palermo', 'BRI' => 'Bari', 'CAI' => 'Cairo', 'MCT' => 'Muscat', 'JNB' => 'Johannesburg', 'KGL' => 'Kigali',
    'MBA' => 'Mombasa', 'JED' => 'Jeddah', 'RUH' => 'Riyadh', 'BAH' => 'Bahrain', 'KWI' => 'Kuwait',
];

/**
 * "ET 867 ADD-JRO 21DEC 15:45-18:05" → ['raw', 'flight_no' => 'ET 867', 'airline' => 'Ethiopian Airlines',
 * 'from_code', 'to_code', 'date' (Y-m-d|null), 'dep_time', 'arr_time' ('' when not given), 'parsed' => bool,
 * 'warning' => string|null (AM / PM on one of the two times only: the other is kept as written)].
 * $kind 'arrival' | 'departure': with one time only, an arrival's is its landing time, a departure's its take-off.
 * $startDate (Y-m-d) gives the year: a date more than 6 months before it is in the next year.
 * Several legs ("ET 815 FCO-ADD … / ET 867 ADD-JRO …"): the leg that lands in (arrival) / leaves (departure)
 * Tanzania-side, i.e. the last leg of the arrival and the first of the departure. Null for an empty text.
 * Times in 24 or 12 hours ("07.10 PM" = 19:10); the date after the route or before the flight number, 25SEP or
 * 25.09.2027 (23 Dec 2026, request 2727). An arrival's date is the day it lands.
 */
function iti_if_parse(string $raw, string $kind, string $startDate = ''): ?array {
    $raw = trim($raw);
    if ($raw === '') return null;
    $out = ['raw' => $raw, 'flight_no' => '', 'airline' => '', 'from_code' => '', 'to_code' => '', 'date' => null,
            'dep_time' => '', 'arr_time' => '', 'parsed' => false, 'warning' => null];
    // Legs: "<airline><number> <FROM>-<TO>", each leg's text running to the next one (or to the next one's date).
    $up = strtoupper(str_replace("\xC2\xA0", ' ', $raw));
    if (!preg_match_all('/\b([A-Z][A-Z0-9]|[0-9][A-Z])\s?(\d{1,4})\s+([A-Z]{3})\s*[-\/–]\s*([A-Z]{3})\b/u', $up, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return $out;
    $legs = []; $prevEnd = 0;
    foreach ($m as $k => $x) {
        $start = $x[0][1];
        $nl = strrpos(substr($up, 0, $start), "\n");
        $line = $nl === false ? 0 : $nl + 1;
        // A date before the flight number is this leg's when the leg opens its line; after another leg on the same line
        // ("… JRO-ADD 26DEC / ET 736 …") only when that one has its date in front too.
        $own = $line >= $prevEnd;
        $lead = null; $from = $start;
        if ($own || $legs[$k - 1]['lead']) {
            $from = max($line, $prevEnd);
            $lead = iti_if_lead_date(substr($up, $from, $start - $from), $own, $startDate);
            $from = $lead ? $from + $lead['pos'] : $start;
        }
        if ($k) $legs[$k - 1]['tail'] = substr($up, $prevEnd, $from - $prevEnd);
        $prevEnd = $start + strlen($x[0][0]);
        $legs[] = ['code' => $x[1][0], 'no' => $x[2][0], 'from' => $x[3][0], 'to' => $x[4][0], 'lead' => $lead, 'tail' => substr($up, $prevEnd)];
    }
    $leg = $kind === 'departure' ? $legs[0] : $legs[count($legs) - 1];
    $tail = $leg['tail'];
    $out['flight_no'] = $leg['code'] . ' ' . (ltrim($leg['no'], '0') ?: '0');
    $out['airline'] = ITI_IF_AIRLINES[$leg['code']] ?? '';
    $out['from_code'] = $leg['from']; $out['to_code'] = $leg['to'];
    $after = null;   // the date after the route
    if (preg_match('/\b(\d{1,2})\s?(' . ITI_IF_MONTHS . ')\b/', $tail, $d)) $after = iti_if_date((int)$d[1], $d[2], '', $startDate);
    elseif (preg_match('/' . FLT_DATE_RE . '/', $tail, $d)) $after = iti_if_date((int)$d['d'], $d['m'], $d['y'], $startDate);
    $lead = $leg['lead']['date'] ?? null;
    $out['date'] = $lead ?? $after;
    // An arrival counts on the day it lands: "21FEB TK570 IST-JRO 17:10-00:15 (arr. 22FEB)" (program 587).
    $landing = $kind === 'arrival' && $lead !== null && $after !== null && $after === date('Y-m-d', strtotime($lead . ' +1 day'));
    if ($landing) $out['date'] = $after;

    if (preg_match_all('/\b([01]?\d|2[0-3])[:.]([0-5]\d)(?!\d)' . FLT_AMPM_RE . '/', flt_blank_dates($tail), $t, PREG_SET_ORDER)) {
        $t = array_slice($t, 0, 2);
        $times = array_map(function ($x) { return flt_time_24h((int)$x[1], $x[2], $x[3] ?? ''); }, $t);
        if (count($times) === 2) { $out['dep_time'] = $times[0]; $out['arr_time'] = $times[1]; }
        elseif ($kind === 'arrival') $out['arr_time'] = $times[0];
        else $out['dep_time'] = $times[0];
        // "7:10-9:30 PM": the marker may be meant for both. Never guessed (00:xx and 13:00+ are clear without it).
        $marked = array_filter($t, function ($x) { return ($x[3] ?? '') !== ''; });
        foreach ($t as $i => $x) {
            if ($marked && !isset($marked[$i]) && (int)$x[1] >= 1 && (int)$x[1] <= 12) {
                $out['warning'] = $out['flight_no'] . ': AM / PM is written on one of the two times only. ' . $times[$i]
                                . ' was kept as written: check it and write both times in 24 hours (e.g. 19:10-21:30).';
            }
        }
    }
    // Landing after midnight with the take-off date only: the next day (as the Operations extractor, mxResolve()).
    if ($kind === 'arrival' && !$landing && $out['date'] !== null && $out['warning'] === null && $out['dep_time'] !== '' && $out['arr_time'] < $out['dep_time']) {
        $out['date'] = date('Y-m-d', strtotime($out['date'] . ' +1 day'));
    }
    $out['parsed'] = true;
    return $out;
}

/** Day + month ('SEP' | '09') + year ('' = from $startDate) → Y-m-d, null when it is no date. */
function iti_if_date(int $day, string $month, string $year, string $startDate): ?string {
    $mon = ctype_digit($month) ? (int)$month : array_search($month, explode('|', ITI_IF_MONTHS), true) + 1;
    $y = $year !== '' ? (int)$year + (strlen($year) === 2 ? 2000 : 0)
                      : (preg_match('/^\d{4}/', $startDate) ? (int)substr($startDate, 0, 4) : (int)date('Y'));
    if (!checkdate($mon, $day, $y)) return null;
    $iso = sprintf('%04d-%02d-%02d', $y, $mon, $day);
    if ($year === '' && $startDate !== '' && strtotime($iso) < strtotime($startDate . ' -6 months')) $iso = sprintf('%04d-%02d-%02d', $y + 1, $mon, $day);
    return $iso;
}

/**
 * The date just before a flight number ("25.09.2027 ET 814 …", "Departure: 25SEP ET 814 …"): ['date', 'pos' in $prefix], or null.
 * $words: words are allowed between the date and the flight ("25SEP by ET 814"), never digits (a time there = another leg's).
 */
function iti_if_lead_date(string $prefix, bool $words, string $startDate): ?array {
    $gap = $words ? '[^\d]*$' : '[\s,;:\/–-]*$';
    if (preg_match('/' . FLT_DATE_RE . $gap . '/', $prefix, $d, PREG_OFFSET_CAPTURE)) {
        $iso = iti_if_date((int)$d['d'][0], $d['m'][0], $d['y'][0], $startDate);
    } elseif (preg_match('/\b(\d{1,2})\s?(' . ITI_IF_MONTHS . ')(?:\s?(20\d{2}))?\b' . $gap . '/', $prefix, $d, PREG_OFFSET_CAPTURE)) {
        $iso = iti_if_date((int)$d[1][0], $d[2][0], $d[3][0] ?? '', $startDate);
    } else {
        return null;
    }
    return $iso !== null ? ['date' => $iso, 'pos' => $d[0][1]] : null;
}

/** Warnings on the times of a Calc's arrival / departure texts (calc_read_file()). */
function iti_if_calc_warnings(string $arrival, string $departure): array {
    $out = [];
    foreach (['arrival' => $arrival, 'departure' => $departure] as $kind => $text) {
        $f = iti_if_parse($text, $kind);
        if ($f && $f['warning'] !== null) $out[] = ucfirst($kind) . ' flight ' . $f['warning'];
    }
    return $out;
}

/** The program's flights: ['arrival' => iti_if_parse()|null, 'departure' => …]. Never throws (no booking table → nulls). */
function iti_if_program(PDO $db, int $pid, string $startDate = ''): array {
    $row = [];
    try {
        $st = $db->prepare('SELECT arrival_details, departure_details FROM iti_program_booking WHERE program_id = ?');
        $st->execute([$pid]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (PDOException $e) { /* no booking table yet */ }
    return ['arrival'   => iti_if_parse((string)($row['arrival_details'] ?? ''), 'arrival', $startDate),
            'departure' => iti_if_parse((string)($row['departure_details'] ?? ''), 'departure', $startDate)];
}

/** Airport / city of a code: the destination's name in $lang (short form: "Kilimanjaro Airport"), else the city list, else the code. */
function iti_if_place(PDO $db, string $code, string $lang = 'en', bool $short = true): string {
    static $byCode = null;
    if ($byCode === null) {
        $byCode = [];
        try {
            foreach ($db->query("SELECT * FROM iti_destinations WHERE region IN ('Airports', 'Airstrips', 'International')")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $byCode[strtoupper((string)$r['code'])] = $r;
            }
        } catch (PDOException $e) { /* no table: the list below */ }
    }
    $code = strtoupper(trim($code));
    if (isset($byCode[$code])) {
        $n = trim((string)($byCode[$code]['name_' . $lang] ?? '')) ?: trim((string)$byCode[$code]['name_en']);
        if ($short && function_exists('iti_tr_short_name')) $n = iti_tr_short_name($n, $lang);
        if ($n !== '') return $n;
    }
    return ITI_IF_CITIES[$code] ?? $code;
}

/** One line for the documents / API: "Addis Ababa → Kilimanjaro Airport · Ethiopian Airlines ET 867 · 15:45–18:05"; the raw text when not parsed. */
function iti_if_line(PDO $db, ?array $f, string $lang = 'en'): string {
    if (!$f) return '';
    if (!$f['parsed']) return $f['raw'];
    $time = trim($f['dep_time'] . ($f['arr_time'] !== '' ? '–' . $f['arr_time'] : ''), '–');
    return implode(' · ', array_filter([
        iti_if_place($db, $f['from_code'], $lang) . ' → ' . iti_if_place($db, $f['to_code'], $lang),
        trim($f['airline'] . ' ' . $f['flight_no']),
        $time,
    ], 'strlen'));
}

/**
 * Write the program's arrival / departure texts (Agent API iti_update_program fields.arrival / fields.departure).
 * $vals: ['arrival_details' => text|null, 'departure_details' => …] (only the keys given). Upsert of iti_program_booking.
 */
function iti_if_save(PDO $db, int $pid, array $vals): void {
    $vals = array_intersect_key($vals, ['arrival_details' => 1, 'departure_details' => 1]);
    if (!$vals) return;
    $cols = array_keys($vals);
    $upd = implode(', ', array_map(function ($c) { return '`' . $c . '` = VALUES(`' . $c . '`)'; }, $cols));
    $db->prepare('INSERT INTO iti_program_booking (program_id, `' . implode('`, `', $cols) . '`) VALUES (?' . str_repeat(', ?', count($cols)) . ')
                  ON DUPLICATE KEY UPDATE ' . $upd)->execute(array_merge([$pid], array_values($vals)));
}

<?php
/**
 * modules/iti/includes/voucher_program.php
 *
 * Vouchers of an ITI program (personal / built from the Calc), from the Hub data instead of
 * the WeTu files: one accommodation voucher per stay (consecutive nights in one lodge, own
 * arrangements left out), one per flight and one per transfer. Same model and renderers as
 * vouchers.php (voucher_lib.php); own-arrangement stays (iti_oa_day()) get none. Used by the "Vouchers" button of the program editor and by
 * the Agent API (iti_vouchers).
 *
 * 1 Dec 2026 (program 180): meal basis night by night (iti_night_basis(), not "Full Board" from the check-in day's
 * road lunch); transfers from the catalogue route (pick-up = last night's lodge / the airport, drop-off = tonight's
 * lodge / the airport; consecutive routes of a day = one transfer); the guests' international flights
 * (iti_intl_flights.php) on the airport transfers with a suggested pick-up time; "Your Ref no." only when given.
 *
 * Vouchers are in English, like the WeTu ones.
 */
require_once __DIR__ . '/iti_functions.php';
require_once __DIR__ . '/voucher_lib.php';
require_once __DIR__ . '/iti_intl_flights.php';

/** Time to be at the airport before an international departure (minutes), for the suggested pick-up time. */
const VOUCHER_AIRPORT_BEFORE_MIN = 180;

/** "Arusha Airport [ARK]", for the transfer notes and the flight headline. */
function voucher_prog_airport(?string $name, ?string $code): string
{
    $name = trim((string)$name); $code = strtoupper(trim((string)$code));
    return $code !== '' && strpos($name, '[') === false ? trim($name . ' [' . $code . ']') : $name;
}

/** Is this transfer end an airport / airstrip? ("Zanzibar Airport", "Aeroporto di Arusha", "Seronera airstrip") */
function voucher_prog_is_airport(string $place): bool
{
    return (bool)preg_match('/\b(airport|aeroporto|a[ée]roport|aeropuerto|flughafen|airstrip|pista)\b|\[[A-Z]{3}\]/iu', $place);
}

/**
 * Free transfer text → [from, to, places] (to = '' when not split). The duration ("1 ora di trasferimento",
 * "about 2 hours") is never part of a place; "Karatu-Arusha-Kilimanjaro" splits on the hyphens (iti_tr_split_places()).
 */
function voucher_prog_split_transfer(string $txt): array
{
    $places = iti_tr_split_places(iti_tr_clean_text($txt));
    if (count($places) >= 2) return [$places[0], $places[count($places) - 1], $places];
    $t = $places[0] ?? trim($txt);
    return [$t, '', [$t]];
}

/** "HH:MM" minus $min minutes ("" when $hhmm is not a time). */
function voucher_prog_time_minus(string $hhmm, int $min): string
{
    if (!preg_match('/^(\d{1,2}):(\d{2})$/', $hhmm, $m)) return '';
    $t = ((int)$m[1] * 60 + (int)$m[2] - $min) % 1440;
    if ($t < 0) $t += 1440;
    return sprintf('%02d:%02d', intdiv($t, 60), $t % 60);
}

/** Meal line of a stay: one basis → its label; nights that differ → "Full Board (nights of 22–23 Dec); Half Board (night of 25 Dec)". */
function voucher_prog_meal_text(array $nights): string
{
    $groups = [];
    foreach ($nights as $n) {
        $k = count($groups) - 1;
        if ($k >= 0 && $groups[$k]['code'] === $n['code']) { $groups[$k]['to'] = $n['date']; $groups[$k]['n']++; continue; }
        $groups[] = ['code' => $n['code'], 'from' => $n['date'], 'to' => $n['date'], 'n' => 1];
    }
    if (count($groups) === 1) return voucher_meal_label($groups[0]['code']);
    $out = [];
    foreach ($groups as $g) {
        $d = date('j M', strtotime($g['from'])) . ($g['n'] > 1 ? '–' . date('j M', strtotime($g['to'])) : '');
        $out[] = voucher_meal_label($g['code']) . ' (' . ($g['n'] > 1 ? 'nights of ' : 'night of ') . $d . ')';
    }
    return implode('; ', $out);
}

/**
 * Areas of the beach ground handler (Iddi, VOUCHER_CONTACTS['beach']): destinations of the iti_destinations region
 * 'Zanzibar' (Zanzibar, Stone Town, Pemba Island…) + these codes (towns / airports filed elsewhere). Mafia not included
 * (Roberto, 1 Dec 2026: Zanzibar, Dar es Salaam and Pemba).
 */
const VOUCHER_BEACH_REGIONS = ['Zanzibar'];
const VOUCHER_BEACH_CODES   = ['ZNZB', 'STO', 'PMB', 'ZNZ', 'PMA', 'DRSM', 'DAR'];

/**
 * Does program $pid go to Zanzibar, Dar es Salaam or Pemba? (header line "Zanzibar, Dar es Salaam & Pemba transfers")
 * Checked on the whole program, so every voucher has the same header: a night's lodge destination (or the day's
 * destination when the lodge has none), a transfer route's from / via / to, an internal flight's airports, and the
 * free texts (own hotel, unlinked transfer / flight) naming those places. Own-arrangement rows count too (we may still
 * do the transfer to that hotel). Never throws (true on a DB error).
 */
function iti_voucher_beach_contact_needed(PDO $db, int $pid): bool
{
    try {
        $ids = [];
        $codes = array_flip(VOUCHER_BEACH_CODES);
        foreach (iti_tr_dests($db) as $id => $d) {
            if (in_array((string)($d['region'] ?? ''), VOUCHER_BEACH_REGIONS, true) || isset($codes[strtoupper((string)($d['code'] ?? ''))])) $ids[] = (int)$id;
        }
        if (!$ids) return false;
        $in = implode(',', $ids);
        $st = $db->prepare("SELECT 1 FROM iti_program_days d LEFT JOIN iti_lodges l ON l.id = d.end_lodge_id
                             WHERE d.program_id = ? AND (l.destination_id IN ($in) OR (d.end_lodge_id IS NOT NULL AND l.destination_id IS NULL AND d.destination_id IN ($in))) LIMIT 1");
        $st->execute([$pid]);
        if ($st->fetchColumn()) return true;
        $st = $db->prepare("SELECT 1 FROM iti_day_transfers t JOIN iti_program_days d ON d.id = t.program_day_id
                              JOIN iti_transfer_routes r ON r.id = t.transfer_route_id
                             WHERE d.program_id = ? AND (r.from_destination IN ($in) OR r.to_destination IN ($in) OR r.via_destination IN ($in)) LIMIT 1");
        $st->execute([$pid]);
        if ($st->fetchColumn()) return true;
        $air = implode(',', array_map([$db, 'quote'], array_values(array_filter(VOUCHER_BEACH_CODES, function ($c) { return strlen($c) === 3; }))));
        $st = $db->prepare("SELECT 1 FROM iti_day_flights f JOIN iti_program_days d ON d.id = f.program_day_id
                              JOIN iti_flight_routes r ON r.id = f.flight_route_id
                             WHERE d.program_id = ? AND (UPPER(r.from_code) IN ($air) OR UPPER(r.to_code) IN ($air)) LIMIT 1");
        $st->execute([$pid]);
        if ($st->fetchColumn()) return true;
        // Free texts (no catalogue link): a night's own hotel text, a transfer / flight text naming the places.
        $re = '/\b(zanzibar|stone town|nungwi|kendwa|kiwengwa|paje|jambiani|matemwe|michamvi|pemba|dar es salaam)\b/i';
        $st = $db->prepare('SELECT d.end_lodge_custom AS t FROM iti_program_days d WHERE d.program_id = ?
                            UNION ALL SELECT t.description FROM iti_day_transfers t JOIN iti_program_days d ON d.id = t.program_day_id WHERE d.program_id = ? AND t.transfer_route_id IS NULL
                            UNION ALL SELECT f.flight_custom FROM iti_day_flights f JOIN iti_program_days d ON d.id = f.program_day_id WHERE d.program_id = ? AND f.flight_route_id IS NULL');
        $st->execute([$pid, $pid, $pid]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $t) if (preg_match($re, (string)$t)) return true;
    } catch (Throwable $e) {
        error_log('iti_voucher_beach_contact_needed #' . $pid . ': ' . $e->getMessage());
        return true;   // not known: better one line too many than no number on a Zanzibar trip
    }
    return false;
}

/**
 * The voucher model of program $pid (same shape as voucher_build_model()), plus 'warnings'
 * (what to check before sending: no phone / GPS, transfer text not split, no guests…), 'activities'
 * (no voucher; for the master voucher / API) and 'intl_flights'.
 * $opts: your_ref = the agency's reference ("Your Ref no." line; hidden when empty).
 * InvalidArgumentException: program not found / no start date.
 */
function voucher_model_from_program(PDO $db, int $pid, array $opts = []): array
{
    if (function_exists('iti_ensure_doc_columns')) iti_ensure_doc_columns();   // room_type, pax_teens
    $p = iti_get_program($pid);
    if (!$p) throw new InvalidArgumentException('Program ' . $pid . ' not found');
    if (empty($p['start_date']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$p['start_date'])) {
        throw new InvalidArgumentException('Program ' . $pid . ' has no start date — set it first (the vouchers need the dates)');
    }
    $date = function (int $dayNo) use ($p): string { return date('Y-m-d', strtotime($p['start_date'] . ' +' . ($dayNo - 1) . ' days')); };
    $warn = [];

    $booking = [];
    try {
        $st = $db->prepare('SELECT * FROM iti_program_booking WHERE program_id = ?');
        $st->execute([$pid]);
        $booking = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (PDOException $e) { /* no booking table: a proposal */ }

    // Travellers: the guests (Calc), else the client name of the Hub request.
    $travellers = [];
    try {
        $st = $db->prepare('SELECT title, full_name, country FROM iti_program_guests WHERE program_id = ? ORDER BY sort_order, id');
        $st->execute([$pid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
            if (trim((string)$g['full_name']) === '') continue;
            $travellers[] = ['title' => voucher_title_case((string)$g['title']), 'name' => trim((string)$g['full_name']), 'country' => (string)$g['country']];
        }
    } catch (PDOException $e) { /* no guests table */ }
    if (!$travellers && !empty($p['lead_request_id'])) {
        $st = $db->prepare('SELECT customer_name FROM requests WHERE id = ?');
        $st->execute([(int)$p['lead_request_id']]);
        if (($n = trim((string)$st->fetchColumn())) !== '') $travellers[] = ['title' => '', 'name' => $n, 'country' => ''];
    }
    if (!$travellers) $warn[] = 'No guest names: the "Travellers" line is empty.';

    $a = (int)$p['pax_adults']; $t = (int)($p['pax_teens'] ?? 0); $c = (int)$p['pax_children'];
    $pax = 'Adults ' . $a . ($t ? ', Teenagers ' . $t . ' (under 16)' : '') . ($c ? ', Children ' . $c . ' (under 12)' : '');

    $days = array_values(iti_get_days($pid));
    $lodgeIds = [];
    foreach ($days as $d) if (!empty($d['end_lodge_id'])) $lodgeIds[(int)$d['end_lodge_id']] = true;
    $lodges = [];
    if ($lodgeIds) {
        $in = implode(',', array_map('intval', array_keys($lodgeIds)));
        foreach ($db->query("SELECT l.*, d.name_en AS dest_name FROM iti_lodges l LEFT JOIN iti_destinations d ON d.id = l.destination_id WHERE l.id IN ($in)")->fetchAll(PDO::FETCH_ASSOC) as $r) $lodges[(int)$r['id']] = $r;
    }
    // Where the guests sleep each night (also own arrangements: we pick them up there): name or ''.
    $nightName = [];
    foreach ($days as $i => $d) {
        $nightName[$i] = !empty($d['end_lodge_id']) ? (string)($lodges[(int)$d['end_lodge_id']]['name'] ?? '')
                       : (iti_oa_day($d) ? iti_oa_hotel_name((string)$d['end_lodge_custom']) : trim((string)($d['end_lodge_custom'] ?? '')));
    }

    // ── Stays: consecutive nights in the same lodge (own arrangements skipped) ──
    $dir = voucher_lodge_dir($db);
    $accommodations = []; $prevKey = null; $prevLodgeKey = null; $mealNights = [];
    foreach ($days as $i => $d) {
        $custom = trim((string)($d['end_lodge_custom'] ?? ''));
        // Booked by the agency / clients: no voucher (and so no phone / GPS warning). The day flag, else the
        // hotel text for programs made before it (iti_oa_day()). Transfers to / from that hotel stay (we do them).
        $own = iti_oa_day($d);
        $key = !empty($d['end_lodge_id']) ? 'L' . (int)$d['end_lodge_id'] : ($custom !== '' && !$own ? 'C' . strtolower($custom) : null);
        $room = voucher_room_label(iti_room_label($d['room_category'] ?? '', trim((string)($d['room_type'] ?? '')) ?: trim((string)($booking['room_config'] ?? ''))));
        $n = count($accommodations) - 1;
        if ($key === null || $own) { $prevKey = null; $prevLodgeKey = null; continue; }
        // The night's basis: dinner tonight, breakfast / lunch of the next day (iti_night_basis()).
        $night = ['date' => $date((int)$d['day_number']), 'code' => iti_night_basis($d, $days[$i + 1] ?? null, $key === $prevLodgeKey)];
        $prevLodgeKey = $key;
        if ($key === $prevKey && $accommodations[$n]['room'] === $room) {
            $accommodations[$n]['checkout'] = $date((int)$d['day_number'] + 1);
            $accommodations[$n]['nights']++;
            $mealNights[$n][] = $night;
            continue;
        }
        $l = !empty($d['end_lodge_id']) ? ($lodges[(int)$d['end_lodge_id']] ?? []) : [];
        $name = $l['name'] ?? $custom;
        $gps = (!empty($l['latitude']) && !empty($l['longitude'])) ? round((float)$l['latitude'], 6) . ', ' . round((float)$l['longitude'], 6) : '';
        $acc = [
            'lodge' => $name, 'dest' => (string)($l['dest_name'] ?? ''),
            'checkin' => $date((int)$d['day_number']), 'checkout' => $date((int)$d['day_number'] + 1), 'nights' => 1,
            'meal' => '', 'room' => $room,
            'provider_name' => $name,
            'provider_phone' => trim((string)($l['phone'] ?? '')) ?: trim((string)($l['emergency_phone'] ?? '')),
            'provider_address' => trim((string)($l['address'] ?? '')),
            'gps' => $gps, 'gps_missing' => false,
        ];
        // Missing phone / address / GPS: the voucher lodge directory (as in vouchers.php).
        if (($hit = voucher_lodge_match($dir, $name)) !== null) {
            if ($acc['gps'] === '')              $acc['gps'] = (string)($hit['gps'] ?? '');
            if ($acc['provider_phone'] === '')   $acc['provider_phone'] = (string)($hit['phone'] ?? '');
            if ($acc['provider_address'] === '') $acc['provider_address'] = (string)($hit['address'] ?? '');
        }
        $accommodations[] = $acc;
        $mealNights[$n + 1] = [$night];
        $prevKey = $key;
    }
    foreach ($accommodations as $k => &$acc) {
        $acc['meal'] = voucher_prog_meal_text($mealNights[$k]);
        $acc['meal_nights'] = $mealNights[$k];   // [{date, code AI|FB|HB|BB|DB|RO}] for the API / master voucher
        $acc['gps_missing'] = $acc['gps'] === '';
        $miss = array_keys(array_filter(['phone' => $acc['provider_phone'] === '', 'GPS' => $acc['gps'] === '', 'room' => $acc['room'] === '']));
        if ($miss) $warn[] = $acc['lodge'] . ': no ' . implode(', ', $miss) . ' (ITI → Lodges, or the room on the day).';
    }
    unset($acc);

    // ── International flights of the guests (Calc arrival / departure; no voucher of their own) ──
    $intl = iti_if_program($db, $pid, (string)$p['start_date']);
    $lastDate = $days ? $date((int)$days[count($days) - 1]['day_number']) : (string)$p['start_date'];
    $arrDate = $intl['arrival'] ? ($intl['arrival']['date'] ?: (string)$p['start_date']) : null;
    $depDate = $intl['departure'] ? ($intl['departure']['date'] ?: $lastDate) : null;
    $arrUsed = false; $depUsed = false;

    // ── Flights and transfers, day by day ──
    $flights = []; $transfers = [];
    $fltSt = $db->prepare('SELECT f.*, r.from_airport, r.from_code, r.to_airport, r.to_code, r.operator
                             FROM iti_day_flights f LEFT JOIN iti_flight_routes r ON r.id = f.flight_route_id
                            WHERE f.program_day_id = ? ORDER BY f.sort_order, f.id');
    $routes = iti_tr_routes($db);
    $dests = iti_tr_dests($db);
    $isAirportDest = function (int $id) use ($dests): bool { return in_array($dests[$id]['region'] ?? '', ['Airports', 'Airstrips', 'International'], true); };
    $destLabel = function (int $id) use ($dests, $isAirportDest): string {
        $n = trim((string)($dests[$id]['name_en'] ?? ''));
        return $isAirportDest($id) ? voucher_prog_airport($n, (string)($dests[$id]['code'] ?? '')) : $n;
    };
    foreach ($days as $i => $d) {
        $day = $date((int)$d['day_number']);
        $fltSt->execute([(int)$d['id']]);
        foreach ($fltSt->fetchAll(PDO::FETCH_ASSOC) as $f) {
            if (!empty($f['own_arrangement'])) continue;   // booked by the clients: no voucher
            $dep = voucher_prog_airport($f['from_airport'] ?? '', $f['from_code'] ?? '');
            $arr = voucher_prog_airport($f['to_airport'] ?? '', $f['to_code'] ?? '');
            if (!$f['flight_route_id']) { list($dep, $arr) = voucher_prog_split_transfer((string)$f['flight_custom']); }
            $flights[] = [
                'date' => $day, 'no' => trim((string)($f['flight_no'] ?? '')), 'airline' => trim((string)($f['airline_company'] ?: ($f['operator'] ?? ''))),
                'dep_airport' => $dep, 'dep_code' => voucher_airport_code($dep), 'dep_time' => substr((string)$f['departure_time'], 0, 5),
                'arr_airport' => $arr, 'arr_code' => voucher_airport_code($arr), 'arr_time' => substr((string)$f['arrival_time'], 0, 5),
            ];
        }
        $dayFlights = array_values(array_filter($flights, function ($f) use ($day) { return $f['date'] === $day; }));
        $hasFlight = (bool)$dayFlights;

        // Transfer groups: consecutive catalogue routes that follow each other (Arusha → Tarangire + Tarangire →
        // Karatu) are one drive, one voucher; a free text is a group of its own.
        $groups = [];
        foreach (iti_get_day_transfers((int)$d['id']) as $tr) {
            if (!empty($tr['own_arrangement'])) continue;   // booked by the clients: no voucher
            $rid = (int)($tr['transfer_route_id'] ?? 0);
            if ($rid && isset($routes[$rid])) {
                $r = $routes[$rid]; $g = count($groups) - 1;
                if ($g >= 0 && $groups[$g]['type'] === 'route' && (int)end($groups[$g]['routes'])['to_destination'] === (int)$r['from_destination']) {
                    $groups[$g]['routes'][] = $r;
                } else {
                    $groups[] = ['type' => 'route', 'routes' => [$r]];
                }
                continue;
            }
            $txt = trim((string)($tr['description_en'] ?? '')) ?: trim((string)$tr['description']);
            if ($txt !== '') $groups[] = ['type' => 'text', 'text' => $txt];
        }
        $G = count($groups);
        foreach ($groups as $gi => $g) {
            $dur = 0; $fromAir = null; $toAir = null;
            if ($g['type'] === 'route') {
                $ids = [(int)$g['routes'][0]['from_destination']];
                foreach ($g['routes'] as $r) {
                    if (!empty($r['via_destination'])) $ids[] = (int)$r['via_destination'];
                    $ids[] = (int)$r['to_destination'];
                    $dur += (int)$r['duration_min'];
                }
                $ids = array_values(array_filter($ids, function ($x, $k) use ($ids) { return $k === 0 || $ids[$k - 1] !== $x; }, ARRAY_FILTER_USE_BOTH));
                $title = implode(' – ', array_map(function ($id) use ($dests) { return iti_tr_short_name((string)($dests[$id]['name_en'] ?? ''), 'en'); }, $ids));
                $fId = $ids[0]; $tId = $ids[count($ids) - 1];
                $fromAir = $isAirportDest($fId) ? strtoupper((string)($dests[$fId]['code'] ?? '')) : null;
                $toAir   = $isAirportDest($tId) ? strtoupper((string)($dests[$tId]['code'] ?? '')) : null;
                // Pick-up: the airport, else last night's lodge (first drive of the day); drop-off: the airport, else tonight's lodge (last drive).
                $from = $fromAir !== null ? $destLabel($fId) : ($gi === 0 && $i > 0 && $nightName[$i - 1] !== '' ? $nightName[$i - 1] : $destLabel($fId));
                $to   = $toAir !== null ? $destLabel($tId) : ($gi === $G - 1 && $nightName[$i] !== '' ? $nightName[$i] : $destLabel($tId));
            } else {
                list($from, $to, $places) = voucher_prog_split_transfer($g['text']);
                $title = implode(' – ', $places);
                if ($to === '') $warn[] = voucher_fmt_date($day) . ': transfer "' . $g['text'] . '" — pick-up and drop-off not separated (link the day\'s transfer to a catalogue route).';
                else $warn[] = voucher_fmt_date($day) . ': transfer "' . $g['text'] . '" is free text — link it to a catalogue route for the lodge names and the times.';
                if (voucher_prog_is_airport($from)) $fromAir = '';
                if ($to !== '' && voucher_prog_is_airport($to)) $toAir = '';
            }
            $item = ['date' => $day, 'title' => $title, 'from' => $from, 'to' => $to, 'flight_no' => '', 'flight_time' => '', 'pickup_time' => '',
                     'duration_min' => $dur ?: null, 'notes' => $to !== '' ? voucher_zanzibar_note($to, $hasFlight) : '', 'hotel_missing' => false];
            // The day's internal flight: from the airport = the flight landing (last), to the airport = the one leaving (first).
            if ($dayFlights) {
                if ($fromAir !== null)   { $f = end($dayFlights); $item['flight_no'] = $f['no']; $item['flight_time'] = $f['arr_time']; }
                elseif ($toAir !== null) { $f = $dayFlights[0];   $item['flight_no'] = $f['no']; $item['flight_time'] = $f['dep_time']; }
            }
            // The guests' international flight on the airport transfer of its day (same airport when the code is known).
            $A = $intl['arrival']; $D = $intl['departure'];
            if ($A && !$arrUsed && $item['flight_no'] === '' && $fromAir !== null && $day === $arrDate && ($fromAir === '' || $A['to_code'] === '' || $A['to_code'] === $fromAir)) {
                $arrUsed = true;
                if ($A['parsed']) { $item['flight_no'] = $A['flight_no']; $item['flight_time'] = $A['arr_time']; }
                else $item['notes'] = trim('Arrival flight: ' . $A['raw'] . '. ' . $item['notes']);
            } elseif ($D && !$depUsed && $item['flight_no'] === '' && $toAir !== null && $day === $depDate && ($toAir === '' || $D['from_code'] === '' || $D['from_code'] === $toAir)) {
                $depUsed = true;
                if ($D['parsed']) {
                    $item['flight_no'] = $D['flight_no']; $item['flight_time'] = $D['dep_time'];
                    // Suggested pick-up: at the airport 3 h before the flight, minus the drive. Zanzibar has its own rule (the note).
                    if ($item['notes'] === '' && $D['dep_time'] !== '' && $dur > 0) {
                        $item['pickup_time'] = voucher_prog_time_minus($D['dep_time'], VOUCHER_AIRPORT_BEFORE_MIN + $dur);
                        $item['notes'] = 'Suggested pick-up time ' . $item['pickup_time'] . ' (3 hours at the airport before the flight + the drive), to be reconfirmed by the guide.';
                    }
                } else {
                    $item['notes'] = trim('Departure flight: ' . $D['raw'] . '. ' . $item['notes']);
                }
            }
            $transfers[] = $item;
        }
    }
    if ($intl['arrival'] && !$arrUsed)   $warn[] = 'Arrival flight "' . $intl['arrival']['raw'] . '" is on no airport transfer (no transfer from the airport on ' . voucher_fmt_date($arrDate) . ').';
    if ($intl['departure'] && !$depUsed) $warn[] = 'Departure flight "' . $intl['departure']['raw'] . '" is on no airport transfer (no transfer to the airport on ' . voucher_fmt_date($depDate) . ').';
    foreach ([['arrival', 'arrival_details'], ['departure', 'departure_details']] as $x) {
        if ($intl[$x[0]] && !$intl[$x[0]]['parsed']) $warn[] = ucfirst($x[0]) . ' flight "' . $intl[$x[0]]['raw'] . '" not readable (expected e.g. "ET 867 ADD-JRO 21DEC 15:45-18:05"): shown as text.';
        elseif ($intl[$x[0]] && $intl[$x[0]]['warning'] !== null) $warn[] = ucfirst($x[0]) . ' flight ' . $intl[$x[0]]['warning'];
    }
    if (!$intl['arrival'] && $transfers && $transfers[0]['date'] === (string)$p['start_date'] && voucher_prog_is_airport($transfers[0]['from'])) {
        $warn[] = 'No arrival flight: the airport pick-up has no time (iti_update_program fields.arrival).';
    }

    // Activities: no voucher; listed for the master voucher / API.
    $activities = [];
    try {
        $st = $db->prepare('SELECT da.activity_custom, a.name_en, a.name_it FROM iti_day_activities da LEFT JOIN iti_activities a ON a.id = da.activity_id
                             WHERE da.program_day_id = ? ORDER BY da.sort_order, da.id');
        foreach ($days as $d) {
            $st->execute([(int)$d['id']]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $n = trim((string)($r['name_en'] ?? '')) ?: trim((string)($r['activity_custom'] ?? '')) ?: trim((string)($r['name_it'] ?? ''));
                if ($n !== '') $activities[] = ['date' => $date((int)$d['day_number']), 'name' => $n];
            }
        }
    } catch (PDOException $e) { /* no activities table */ }

    return [
        'ref'            => trim((string)($p['ref_number'] ?? '')) ?: trim((string)($p['title_en'] ?: $p['title_it'])),
        'your_ref'       => trim((string)($opts['your_ref'] ?? '')),
        'consultant'     => ['name' => 'Roberto', 'phone' => voucher_contacts()['office'], 'email' => voucher_contacts()['email']],
        // Header line "Zanzibar, Dar es Salaam & Pemba transfers": only when the trip goes there, same on every voucher.
        'beach_contact'  => iti_voucher_beach_contact_needed($db, $pid),
        'travellers'     => $travellers,
        'adults'         => $a,
        'pax_line'       => $pax,
        'dietary'        => trim((string)($booking['extra_details'] ?? '')),
        'accommodations' => $accommodations,
        'flights'        => $flights,
        'transfers'      => $transfers,
        'intl_flights'   => $intl,
        'activities'     => $activities,
        'lodge_check'    => ['applicable' => false, 'ok' => true],
        'warnings'       => $warn,
    ];
}

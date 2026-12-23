<?php
/**
 * booking_check.php — data for the "booking check" of a confirmed safari: what
 * the booking team had to book (the Calc, grouped into services) and the
 * evidence they saved in Dropbox (invoices/, bookings/).
 *
 * The matching itself (reading invoices in any format, one invoice covering
 * several services) is done by the Cowork skill booking-check, which reads the
 * files from the local Dropbox and writes booking-check.html into the folder.
 *
 *   bc_services()  Calc days → services (accommodation blocks, flights, transfers, activities)
 *   bc_evidence()  files in invoices/ and bookings/ of the folder (and of its GRP folder)
 *   bc_request()   both for a Hub request (Agent API booking_check)
 *
 * Needs calc_reader.php, dropbox_helper.php, booking_service.php (req_folder_path)
 * and calc_service.php (calc_dbx_download). Keep PHP-7 style (no match / arrow functions).
 */
require_once __DIR__ . '/calc_reader.php';

/** Hotel texts of The Orangi Collection lodges: booked in ResRequest, evidence = the "SV" file. */
const BC_OWN_LODGES = '/\b(orangi|marera|kifaru|arusha explorers?)\b/i';

/**
 * ACTIVITY DESC items handled in-house, not booked with a supplier: Maasai visits, Napuro / Napuru
 * waterfalls (paid on the spot) and Lake Eyasi activities are arranged by the safari guide, Olduvai is paid
 * with the Ngorongoro permit. Hampers (anywhere in the item, e.g. "Christmas hampers") need no voucher
 * or invoice (Roberto, 28 Nov 2026), also written "Humpers" as the office does (Gaveglio, 23 Dec 2026). A WMA fee on its own ("WMA", "Burunge WMA fees") is paid by the office like a park fee:
 * no booking or receipt (Roberto, 7 Dec 2026, Sandeman); a WMA walk / night drive stays a supplier activity.
 * Guide / driver accommodation ("guide accommodation TSL 2 nights") is paid by the guide on the spot (Roberto, 22 Dec 2026).
 * A free day written "Relax" and a hot lunch (also misspelt, "Hot Liunch at Safari lodge") need none (KateGreen, 23 Dec 2026).
 */
const BC_INTERNAL = '/^((\w+ )?wma( (conservation |entry )?fees?)?\s*$|emergency|medi ?vac|amref|lunch ?box|hot l\w{0,2}nch\b|(day |time )?(of |for |to )?relax(ing|ation)?( (day|time|morning|afternoon))?\s*$|picnic|gates?\b|paid\b|maa?sai|olduvai|oldupai|napur[ou]|(lake )?eyasi|(cathedral )?church visit|(short )?city tour|(driver|guide)s?([ \/&-]+guides?)? acc?omm?odations?\b|ok$|-+$)|\bh[au]mpers?\b/i';

// BC_GUIDE_ACTIVITY: activities organised by the safari guide (town tour, bomas, Mto wa Mbu, Materuni, Eyasi…), shared
// with the Booking follow-up. BC_TREK_CAMP: Kilimanjaro / Meru camps and huts, not booked.
require_once __DIR__ . '/guide_activities.php';

/** Activities run by our own lodges ("Natural Walk" = Marera Walking and Iraqw families): no supplier booking. */
const BC_OWN_ACTIVITY = '/\b(orangi|marera|kifaru|arusha explorers?)\b|natural walk/i';

/** Hotel text that is not a stay (e.g. the departure day's note). */
const BC_NOT_STAY = '/^(transfer|day ?room|n\/?a|-+)\b/i';

/** Hotel text the client arranges himself ("Pemba own arrangement", "self arranged"): no supplier, no invoice to check. */
const BC_OWN_ARRANGEMENT = '/\b(own|self)[\s-]*arr/i';

/** Lower-case letters/digits only: "Orangi -FB" and "Orangi-FB" are the same hotel. */
function bc_key(string $s): string {
    return preg_replace('/[^a-z0-9]+/', '', strtolower($s));
}

/**
 * Pax of a day when the Calc says in words that only some of the guests are there (FastFamily, 4 Dec 2026: 2 of 6 arrive
 * the day before — "Kili-Arusha: John & Esther only (2 pax), …"). PARK/OVERNIGHT label: needs "only" / "solo" next to
 * "N pax" ("only 2 pax", "John & Esther only (2 pax)", "only John & Esther (2 pax)", "2 pax only"); a plain "(4 pax)" there
 * is who lands on that flight, the others may be at the lodge already. Service text ($own): "(2 pax)" is enough. null = everybody.
 */
function bc_part_pax(string $label, string $own = ''): ?int {
    if (preg_match('/\(\s*(\d{1,2})\s*pax\s*\)/i', $own, $m)) return (int)$m[1];
    foreach ([$own, $label] as $t) {
        if (preg_match('/\b(?:only|solo)\b(?:\W{0,3}|[^0-9;.()]{0,40}\(\s*)(\d{1,2})\s*pax\b/iu', $t, $m)
            || preg_match('/\b(\d{1,2})\s*pax\W{0,3}(?:only|solo)\b/iu', $t, $m)) return (int)$m[1];
    }
    return null;
}

/**
 * Nights of the tour leaders only (Davide Rossi, request 2838, 22 Dec 2026: "Moyoni Airport (1 DBL BB - 2 TL)", day "TL
 * pre-night"). $tl = the Calc's TLs (pax.tl); 0 = never. Words: "TL pre-night" / "TL extra night" / "TL only" / "only 2 TL" in the
 * hotel or PARK/OVERNIGHT text, or a bracket "(<rooms> - N TL)" whose rooms hold exactly N: "(3 DBL - 1 TL)" is the whole
 * group with its TL, "+ 1 TL" too. -> how many TLs, null = not a TL-only night.
 */
function bc_tl_only_pax(string $label, string $hotel, int $tl): ?int {
    if ($tl <= 0) return null;
    $who = '(?:TLs?|tour\s*leaders?)';
    foreach ([$hotel, $label] as $t) {
        if (preg_match('/(?:(?<![\d+])(\d{1,2})\s*)?\b' . $who . '\s*(?:(?:pre|post|extra)[\s-]*nights?|only|solo)\b/iu', $t, $m)
            || preg_match('/\b(?:only|solo)\s+(?:the\s+)?(?:(\d{1,2})\s*)?' . $who . '\b/iu', $t, $m)) {
            // "15 pax + TL only …" is still the whole group.
            if (preg_match('/\+\s*(?:\d{1,2}\s*)?' . $who . '\b/iu', $t)) continue;
            $n = ($m[1] ?? '') !== '' ? (int)$m[1] : $tl;
            return ($n >= 1 && $n <= $tl) ? $n : null;
        }
    }
    if (preg_match('/\(([^()]*?)\s*[-–:]\s*(\d{1,2})\s*' . $who . '\s*\)/iu', $hotel, $m)) {
        $n = (int)$m[2]; $beds = 0;
        preg_match_all('/(\d{1,2})\s*(?:x\s*)?(sgl|single|dbl|double|twn|twin|tpl|triple)/i', $m[1], $rooms, PREG_SET_ORDER);
        foreach ($rooms as $r) {
            $k = strtolower($r[2]);
            $beds += (int)$r[1] * (in_array($k, ['sgl', 'single'], true) ? 1 : (in_array($k, ['tpl', 'triple'], true) ? 3 : 2));
        }
        if ($n >= 1 && $n <= $tl && $beds === $n) return $n;
    }
    return null;
}

/**
 * Calc data (calc_read_file()) → services, in date order. Each service:
 *   accommodation: name, check_in, check_out, nights, own (Orangi Collection → ResRequest),
 *                  calc_invoice (INVOICE cells of the block), calc_checked (CHECKED cells), rows
 *   flight:        date, route (PARK/OVERNIGHT label), cost (flight cost column)
 *   transfer / activity: date, text (one ACTIVITY DESC item), route
 *   part_pax on a stay / activity: only these pax (bc_part_pax()); nights with other pax are another stay
 *   part_tl on a stay:  true = those pax are the tour leaders alone (bc_tl_only_pax())
 * An INVOICE cell sits on the first row of a block; one supplier invoice may cover
 * several services (e.g. "ARUSHA, MARERA & KIFARU - SV").
 */
function bc_services(array $calc): array {
    $out = [];
    $days = $calc['days'];
    $n = count($days);
    $stay = null;
    $close = function () use (&$stay, &$out) {
        if ($stay === null) return;
        $stay['check_out'] = $stay['last'] ? date('Y-m-d', strtotime($stay['last'] . ' +1 day')) : null;
        unset($stay['last'], $stay['key']);
        $out[] = $stay;
        $stay = null;
    };
    foreach ($days as $i => $d) {
        // Accommodation: consecutive nights with the same hotel text. The last day is departure.
        $hotel = trim($d['hotel_text']);
        $isStay = $hotel !== '' && $i < $n - 1 && !preg_match(BC_NOT_STAY, $hotel) && !preg_match(BC_OWN_ARRANGEMENT, $hotel)
                  && !preg_match(BC_TREK_CAMP, $hotel);   // Kilimanjaro / Meru camps and huts: not booked
        $part = $isStay ? bc_part_pax((string)$d['label'], $hotel) : null;
        $tlOnly = $isStay ? bc_tl_only_pax((string)$d['label'], $hotel, (int)($calc['pax']['tl'] ?? 0)) : null;
        if ($part === null) $part = $tlOnly;
        $key = $isStay ? bc_key($hotel) . '|' . $part : '';
        if ($stay !== null && $key !== $stay['key']) $close();
        if ($isStay) {
            if ($stay === null) {
                $stay = ['type' => 'accommodation', 'name' => $hotel, 'check_in' => $d['date'], 'nights' => 0,
                         'own' => (bool)preg_match(BC_OWN_LODGES, $hotel), 'calc_invoice' => [], 'calc_checked' => [],
                         'rows' => [], 'cost' => null, 'key' => $key, 'last' => null];
                if ($part !== null) $stay['part_pax'] = $part;
                if ($tlOnly !== null && $part === $tlOnly) $stay['part_tl'] = true;
            }
            $stay['nights']++;
            $stay['last']   = $d['date'];
            $stay['rows'][] = $d['row'];
            if (isset($d['stay_cost']) && $d['stay_cost'] !== null) $stay['cost'] = ($stay['cost'] ?? 0) + $d['stay_cost'];   // column J, summed over the block
            if ($d['invoice'] !== '') $stay['calc_invoice'][] = $d['invoice'];
            if ($d['checked'] !== '') $stay['calc_checked'][] = $d['checked'];
        }
        // Flight: a cost in the FLIGHTS column (0 = included in another leg, still a flight).
        if ($d['flight_cost'] !== null) {
            $out[] = ['type' => 'flight', 'date' => $d['date'], 'route' => $d['label'], 'cost' => $d['flight_cost'], 'rows' => [$d['row']]];
        }
        // Transfers / activities: each "+"-separated ACTIVITY DESC item, in-house items skipped.
        $actCostUsed = false;
        $prevTransfer = null;   // the transfer item just before, in the same cell
        foreach (bc_activity_items((string)$d['activity_desc']) as $item) {
            $item = trim($item);
            $leg = $prevTransfer !== null ? bc_transfer_leg($prevTransfer, $item, (string)$d['date']) : null;
            if ($leg !== null) {
                $out[] = ['type' => 'transfer', 'date' => $leg['date'], 'text' => $leg['text'], 'route' => $d['label'], 'rows' => [$d['row']]];
                continue;
            }
            $prevTransfer = preg_match('/transfer/i', $item) ? $item : null;
            if ($item === '' || preg_match(BC_INTERNAL, $item)) continue;
            $isTransfer = (bool)preg_match('/transfer/i', $item);
            if (!$isTransfer && preg_match(BC_GUIDE_ACTIVITY, $item)) continue;
            $svc = ['type' => $isTransfer ? 'transfer' : 'activity', 'date' => $d['date'],
                    'text' => $item, 'route' => $d['label'], 'rows' => [$d['row']]];
            if (!$isTransfer) {
                $svc['own'] = (bool)preg_match(BC_OWN_ACTIVITY, $item);
                // Column H holds the row's activities cost: on the first supplier activity of the row only.
                $svc['cost'] = (!$actCostUsed && !$svc['own'] && isset($d['act_cost'])) ? $d['act_cost'] : null;
                if (!$svc['own']) $actCostUsed = true;
                $part = bc_part_pax((string)$d['label'], $item);
                if ($part !== null) $svc['part_pax'] = $part;
            }
            $out[] = $svc;
        }
    }
    $close();
    // A day room on the departure day ("Arusha Explorers HB day room (Marioni)") is booked with the lodge as one more night:
    // kept on the stay ending that day (day_room = the text), so that the booking gate accepts the extra night.
    $lastDay = $n ? $days[$n - 1] : null;
    if ($lastDay && preg_match('/day[\s-]*room/i', (string)$lastDay['hotel_text'])) {
        foreach ($out as &$o) if ($o['type'] === 'accommodation' && $o['check_out'] === $lastDay['date']) $o['day_room'] = trim((string)$lastDay['hotel_text']);
        unset($o);
    }
    bc_attach_annotations($out, $calc['skipped_rows'] ?? []);
    usort($out, function ($a, $b) {
        $da = $a['type'] === 'accommodation' ? $a['check_in'] : $a['date'];
        $db = $b['type'] === 'accommodation' ? $b['check_in'] : $b['date'];
        return strcmp((string)$da, (string)$db) ?: $a['rows'][0] <=> $b['rows'][0];
    });
    return $out;
}

/**
 * The other leg of the transfer written just before it in the same cell (Di Mattia, request 3589, 22 Dec 2026):
 * "ZNZ transfers Gold: arrival 07/08 + departure 19/08 (60+60)" = two transfers, the second on 19 Aug — not an activity
 * "departure 19/08" on 7 Aug. A leg starts with arrival / departure / return (Italian too) and is not a flight; its own
 * dd/mm (outside brackets, on or after the row's date) is its date, else the row's. -> ['date', 'text'] or null.
 */
function bc_transfer_leg(string $prev, string $item, string $rowDate): ?array {
    if (!preg_match('/^(arrival|departure|return|back|arrivo|partenza|ritorno|rientro)\b/i', $item) || preg_match('/flight|volo/i', $item)) return null;
    $date = $rowDate;
    $ts = strtotime($rowDate);
    if ($ts && preg_match('/(?<!\d)(\d{1,2})[\/.](\d{1,2})(?!\d)/', preg_replace('/\([^)]*\)/', '', $item), $m)) {
        $y = (int)date('Y', $ts);
        foreach ([$y, $y + 1] as $yy) {
            if (!checkdate((int)$m[2], (int)$m[1], $yy)) continue;
            $x = sprintf('%04d-%02d-%02d', $yy, (int)$m[2], (int)$m[1]);
            // On or after the row's day, and not months later (a date typed wrong keeps the row's date).
            if ($x >= $rowDate && strtotime($x) - $ts <= 60 * 86400) { $date = $x; break; }
        }
    }
    $head = strpos($prev, ':') !== false ? trim(substr($prev, 0, strpos($prev, ':'))) : 'transfer';
    return ['date' => $date, 'text' => $head . ': ' . $item];
}

/**
 * The guide activities of the Calc (ACTIVITY DESC items matching BC_GUIDE_ACTIVITY, transfers excepted), skipped by
 * bc_services(): [['date' => Y-m-d, 'text' => item]]. The booking gate uses them so that a supplier confirmation of
 * such an activity on that day (GiadaSandrini, 24 Nov 2026: Mto wa Mbu visit 18 Jun booked with Nickson) is not
 * "Booked service not in the Calc".
 */
function bc_guide_activities(array $calc): array {
    $out = [];
    foreach ($calc['days'] ?? [] as $d) {
        foreach (bc_activity_items((string)($d['activity_desc'] ?? '')) as $item) {
            $item = trim($item);
            if ($item === '' || preg_match('/transfer/i', $item) || !preg_match(BC_GUIDE_ACTIVITY, $item)) continue;
            $out[] = ['date' => $d['date'], 'text' => $item];
        }
    }
    return $out;
}

/**
 * The "+"-separated items of a Calc ACTIVITY DESC cell. A "+" inside brackets is a note, not a new service
 * (JessicaBonfante, 27 Nov 2026: "… + ZNZ airport transfers A/R (60+60, return 26/01 RIU Palace Swahili - ZNZ airport)"
 * gave a fake activity "60, return 26/01 …" that blocked the gate).
 */
function bc_activity_items(string $desc): array {
    return preg_split('/\s*\+\s*(?![^()]*\))/', $desc);
}

/** Supplier words that name an airline / a flight (a Calc annotation row "Flight link" belongs to a flight). */
const BC_FLIGHT_WORDS = '/\b(flight|flights|air|airline|airlines|airways|aviation|auric|coastal|flightlink|flight ?link|precision|regional|safarilink|as ?salaam|air ?tanzania|zanair|tropical)\b/i';

/**
 * Calc annotation rows (13 Nov 2026, Cavalli row 22): the booking team sometimes writes the supplier and its invoice
 * on an extra row under the day rows — text in the HOTEL column, INVOICE / CHECKED marks, no date, no cost. Such a
 * row is a note on the service it names, not a service: its marks are attached to that service (flight words →
 * the nearest flight above it; else a stay / activity whose name shares a word; else the nearest service above),
 * and the service gets 'annotations' [{row, text, invoice, checked}] for the info note "move INVOICE / CHECKED to the
 * service row". Rows with a date or a cost are left alone (calc_read_file() reports them as skipped rows).
 */
function bc_attach_annotations(array &$services, array $skipped): void {
    foreach ($skipped as $sk) {
        $hotel = trim((string)($sk['hotel'] ?? ''));
        $inv = trim((string)($sk['invoice'] ?? '')); $chk = trim((string)($sk['checked'] ?? ''));
        // calc_skipped_kind(): the shared rule (calc_reader.php) — trip-wide items (MEDIVAC…) are not services either.
        if (($sk['kind'] ?? calc_skipped_kind($sk)) !== 'annotation' || !empty($sk['dated'])) continue;
        $row = (int)$sk['row'];
        $best = null; $bestDist = PHP_INT_MAX;
        $isFlight = (bool)preg_match(BC_FLIGHT_WORDS, $hotel);
        $words = array_filter(preg_split('/[^a-z0-9]+/', strtolower($hotel)), function ($w) { return strlen($w) > 2; });
        foreach ($services as $i => $s) {
            $sRow = (int)max($s['rows']);
            $dist = $row >= $sRow ? $row - $sRow : 1000 + ($sRow - $row);   // above the annotation first
            if ($isFlight) {
                if ($s['type'] !== 'flight') continue;
            } else {
                $name = strtolower((string)($s['name'] ?? $s['text'] ?? ''));
                $hit = false;
                foreach ($words as $w) if (strpos($name, $w) !== false) $hit = true;
                if (!$hit) $dist += 5000;   // no shared word: only as the last resort (nearest service)
            }
            if ($dist < $bestDist) { $bestDist = $dist; $best = $i; }
        }
        if ($best === null) continue;
        $note = ['row' => $row, 'text' => $hotel, 'invoice' => $inv, 'checked' => $chk];
        $services[$best]['annotations'][] = $note;
        if ($inv !== '') $services[$best]['calc_invoice'][] = $inv;
        if ($chk !== '') $services[$best]['calc_checked'][] = $chk;
    }
}

/**
 * Files saved as evidence in invoices/ and bookings/ (any depth) of $dir; with
 * $groupDir (a GRP member) those of the group folder too, scope 'group'.
 * Each: scope, path (relative to its folder), name, ext, size, old (inside an "old…" sub-folder).
 */
function bc_evidence(string $token, string $dir, string $groupDir = ''): array {
    $out = [];
    $dirs = ['own' => $dir];
    if ($groupDir !== '' && strcasecmp($groupDir, $dir) !== 0) $dirs['group'] = $groupDir;
    foreach ($dirs as $scope => $d) {
        try {
            $list = dropbox_list_recursive($token, $d);
        } catch (RuntimeException $e) {
            continue;
        }
        foreach ($list as $e) {
            if ($e['tag'] !== 'file') continue;
            $parts = explode('/', $e['path']);
            $top = strtolower($parts[0]);
            if (count($parts) < 2 || ($top !== 'invoices' && $top !== 'bookings')) continue;
            $name = (string)end($parts);
            $old = false;
            foreach (array_slice($parts, 1, -1) as $p) { if (stripos($p, 'old') === 0) $old = true; }
            $out[] = ['scope' => $scope, 'path' => $e['path'], 'name' => $name,
                      'ext' => strtolower(pathinfo($name, PATHINFO_EXTENSION)), 'size' => $e['size'], 'old' => $old,
                      'hash' => (string)($e['hash'] ?? '')];   // Dropbox content_hash: the booking gate's cache key
        }
    }
    usort($out, function ($a, $b) { return strcmp($a['scope'] . $a['path'], $b['scope'] . $b['path']); });
    return $out;
}

/**
 * Booking-check data of a Hub request: its Calc (a group calc is read on RECAP
 * unless $sheet is given), the services and the evidence files.
 * $wholeGroup (booking gate on a GRP member, 24 Nov 2026): the folder is the one holding the Calc — the group parent — and
 * its invoices/ + bookings/ are the evidence (scope own), with no separate group scope.
 * @throws InvalidArgumentException (no folder / no Calc / Calc not finalised) | RuntimeException (Dropbox)
 */
function bc_request(PDO $db, int $requestId, string $file = '', string $sheet = '', bool $wholeGroup = false): array {
    try {
        $calc = calc_read_request($db, $requestId, $file, $sheet);
    } catch (InvalidArgumentException $e) {
        if ($sheet !== '' || stripos($e->getMessage(), 'RECAP') === false) throw $e;
        $calc = calc_read_request($db, $requestId, $file, 'RECAP');
    }
    $st = $db->prepare('SELECT id, customer_name, practice_code, group_folder, status, payment_status FROM requests WHERE id = ?');
    $st->execute([$requestId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);

    $dir = $wholeGroup ? (string)($calc['calc_folder'] ?? $calc['folder']) : $calc['folder'];
    $groupDir = (!$wholeGroup && !empty($r['group_folder']) && trim($r['group_folder']) !== trim((string)$r['practice_code'])) ? dirname($dir) : '';
    $services = bc_services($calc);
    $evidence = bc_evidence(dropbox_get_access_token(), $dir, $groupDir);

    $count = [];
    foreach ($services as $s) $count[$s['type']] = ($count[$s['type']] ?? 0) + 1;
    $noMark = [];
    $notes = [];
    foreach ($services as $s) {
        if ($s['type'] === 'accommodation' && !$s['calc_invoice'] && !$s['calc_checked']) {
            $noMark[] = $s['name'] . ' (' . $s['check_in'] . ')';
        }
        foreach ($s['annotations'] ?? [] as $a) {
            $notes[] = 'Calc row ' . $a['row'] . ' "' . trim($a['text'] . ' | ' . $a['invoice'] . ' | ' . $a['checked'], ' |')
                     . '" is a note on the ' . ($s['type'] === 'accommodation' ? 'stay ' . $s['name'] : $s['type'] . ' of ' . $s['date'])
                     . ' (row ' . $s['rows'][0] . '): move INVOICE / CHECKED to the service row.';
        }
    }
    if ($notes) $calc['warnings'] = array_merge($calc['warnings'] ?? [], $notes);
    $guide = bc_guide_activities($calc);
    unset($calc['days']);   // replaced by the services
    return [
        'request_id'    => (int)$requestId,
        'customer'      => $r['customer_name'] ?? '',
        'status'        => $r['status'] ?? '',
        'payment'       => $r['payment_status'] ?? '',
        'folder'        => $dir,
        'group_folder'  => $groupDir,
        'local_folder'  => 'C:\\Dropbox' . str_replace('/', '\\', $dir),
        'calc'          => $calc,
        'services'      => $services,
        'guide_activities' => $guide,
        'evidence'      => $evidence,
        'summary'       => ['services' => $count, 'evidence_files' => count($evidence),
                            'stays_without_invoice_or_checked' => $noMark],
    ];
}

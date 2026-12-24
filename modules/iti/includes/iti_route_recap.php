<?php
/**
 * iti_route_recap.php — "Route" tab of program_edit.php (24 Dec 2026): the whole trip on one page, read only.
 * Everything comes from the days as saved (nothing of its own is stored); changes are made in the Days tab.
 *
 *   iti_route_rows()  one row per day: where it starts, destination, transfers / flights, driving time, activities,
 *                     overnight, and what does not fit ('warnings').
 *
 * Needs iti_functions.php and iti_final.php (iti_final_lodge_spot(), iti_final_routes(): same areas as the final from the Calc).
 */

if (!defined('ITI_ROUTE_LONG_DRIVE_MIN')) define('ITI_ROUTE_LONG_DRIVE_MIN', 360);   // more than this in one day = "long drive"

/** 150 → "2 h 30", 45 → "45 min", 0 → "". */
function iti_route_time(int $min): string {
    if ($min <= 0) return '';
    if ($min < 60) return $min . ' min';
    return intdiv($min, 60) . ' h' . ($min % 60 ? sprintf(' %02d', $min % 60) : '');
}

/**
 * Driving time and km written in a free transfer text, any language: "circa 1 ora e mezza" → 90, "3 h 30 min" → 210,
 * "2 heures 30" → 150, "circa 6-7 ore" → 420 (the longer one); several legs are added up, "per tratta" counts twice.
 * A train or boat is no driving. → [minutes, km], 0 = not written.
 */
function iti_route_text_drive(string $text): array {
    if (preg_match('~^\s*(?:treno|train|barca|boat|bateau|traghetto|ferry)\b~iu', $text)) return [0, 0];
    $text = preg_replace(['~\bmezz[\'’]\s*ora\b|\bhalf an hour\b|\bune demi-heure\b|\bmedia hora\b~iu', '~\bun[\'’]\s*ora\b|\b(?:an|one) hour\b|\bune heure\b|\buna hora\b|\beine Stunde\b~iu'],
                         ['30 min', '1 h'], $text);
    $num = function (string $n): float { return (float)str_replace(',', '.', $n); };
    $min = 0;
    $rest = preg_replace_callback('~(?<![\d:.,/])(?:\d+(?:[.,]\d+)?\s*[-–]\s*)?(\d+(?:[.,]\d+)?)\s*(?:hours?|hrs?|heures?|horas?|or[ae]|stunden?|std\.?|h)(?!\p{L})'
        . '(?:\s*(?:(?:e|y|and|et|und)\s+)?(?:(mezz[ao]|media|demie|a half)\b|(\d{1,2})\s*min|(\d{2})(?![\d.,:/]|\s*(?:km|h|or[ae]|[-–]\s*\d))))?~iu',
        function ($m) use (&$min, $num) {
            $min += (int)round($num($m[1]) * 60) + (!empty($m[2]) ? 30 : (int)(($m[3] ?? '') ?: ($m[4] ?? 0)));
            return ' ; ';
        }, $text);
    if (preg_match_all('~(?<![\d:.,/])(\d{1,3})\s*min(?:ut\p{L}*)?(?!\p{L})~iu', $rest, $m)) $min += array_sum($m[1]);
    $km = preg_match_all('~(?<![\d.,])(\d{1,4})\s*km\b~iu', $text, $m) ? array_sum($m[1]) : 0;
    $twice = preg_match('~\bper tratta\b|\beach way\b|\bpar trajet\b|\bpor trayecto\b|\bpro strecke\b~iu', $text) ? 2 : 1;
    return [$min * $twice, $km * $twice];
}

/** "Arusha – Tarangire" for a catalogue route (English, short names; no duration: it has its own column). */
function iti_route_name(PDO $db, array $route): string {
    $dests = iti_tr_dests($db);
    $out = [];
    foreach (['from_destination', 'via_destination', 'to_destination'] as $k) {
        $n = trim((string)($dests[(int)($route[$k] ?? 0)]['name_en'] ?? ''));
        if ($n !== '') $out[] = iti_tr_short_name($n, 'en');
    }
    return implode(' – ', $out);
}

/**
 * $bundles = [day id => ['acts', 'flights', 'transfers']] as loaded by program_edit.php, $days = iti_get_program_days().
 * → [['id', 'label', 'title', 'date', 'from', 'destination', 'moves' => [['type' => road|flight, 'text', 'own' => bool]], 'drive_min',
 *     'km', 'drive_partial' (a transfer without a known time), 'activities' => [text], 'overnight', 'basis', 'stop' (number
 *     on the map or null), 'end' (last day: where the trip ends), 'warnings' => [text]]].
 */
function iti_route_rows(PDO $db, array $days, array $bundles, ?string $startDate): array {
    $days = array_values($days);
    $routes = iti_tr_routes($db);
    $dests  = iti_tr_dests($db);
    $stops  = iti_get_program_map_points($days);
    $rows = [];
    $offset = 0;
    $prev = null; $prevSpot = null; $prevName = '';
    foreach ($days as $i => $d) {
        $last = $i === count($days) - 1;
        $b    = $bundles[(int)$d['id']] ?? [];
        $tr   = array_values($b['transfers'] ?? []);
        $fl   = array_values($b['flights'] ?? []);
        $oa   = !empty($d['own_arrangement']);
        $oaN  = $oa ? max(1, (int)($d['own_arrangement_nights'] ?? 1)) : 1;
        $ymd  = $startDate ? date('Y-m-d', strtotime($startDate . ' +' . $offset . ' days')) : null;
        $warn = [];

        // Transfers and flights
        $moves = []; $min = 0; $km = 0; $partial = false;
        foreach ($tr as $t) {
            $own = !empty($t['own_arrangement']);
            $r = $routes[(int)($t['transfer_route_id'] ?? 0)] ?? null;
            if ($r) {
                $text = iti_route_name($db, $r) . (!empty($t['game_drive']) ? ', with game drive' : '');
                if (!$own) {
                    $min += (int)$r['duration_min'];
                    $km  += (int)($r['distance_km'] ?? 0);
                    if (!(int)$r['duration_min']) $partial = true;
                }
            } else {
                $text = trim((string)($t['description_en'] ?? '')) ?: trim((string)($t['description'] ?? ''));
                if ($text === '') continue;
                if (!$own) {
                    list($tm, $tk) = iti_route_text_drive($text);
                    if (!$tm) list($tm, $tk) = iti_route_text_drive((string)($t['description'] ?? ''));   // time only in the original
                    $min += $tm; $km += $tk;
                    if (!$tm) $partial = true;
                }
            }
            $moves[] = ['type' => 'road', 'text' => $text, 'own' => $own];
        }
        foreach ($fl as $f) {
            $time = substr((string)($f['departure_time'] ?? ''), 0, 5);
            $moves[] = ['type' => 'flight', 'own' => !empty($f['own_arrangement']),
                        'text' => trim(($f['flight_label'] ?: 'Flight') . ' ' . trim((string)($f['flight_no'] ?? ''))) . ($time !== '' ? ', ' . $time : '')];
        }

        // The flights come first when the first transfer starts from the airport they land at.
        $origin = $tr ? iti_dest_airport($dests[(int)($routes[(int)($tr[0]['transfer_route_id'] ?? 0)]['from_destination'] ?? 0)] ?? null) : null;
        if ($fl && $origin && $origin['code'] !== null && iti_flight_touches($fl[count($fl) - 1], 'to', $origin['code'])) {
            $isFlight = function ($m) { return $m['type'] === 'flight'; };
            $moves = array_merge(array_values(array_filter($moves, $isFlight)), array_values(array_filter($moves, function ($m) use ($isFlight) { return !$isFlight($m); })));
        }

        // Where the guests sleep
        $lodge = trim((string)($d['end_lodge_name'] ?? '')) ?: trim((string)($d['end_lodge_custom'] ?? ''));
        if ($oa && ($lodge === '' || strcasecmp($lodge, 'own arrangement') === 0)) $lodge = 'Own arrangement';
        $lodgeId = (int)($d['end_lodge_id'] ?? 0);
        $spot = $lodgeId ? iti_final_lodge_spot($db, $lodgeId, $ymd) : null;
        if ($lodge === '' && !$last) $warn[] = 'No lodge for this night.';

        // Where the day starts: last night's lodge; on day 1 the starting point of the day, else its first transfer / flight.
        $firstRoute = $tr ? ($routes[(int)($tr[0]['transfer_route_id'] ?? 0)] ?? null) : null;
        if ($i === 0) {
            $air  = iti_day_airport($d, 'from');
            $from = iti_start_display_name($d) ?: ($air['name'] ?? '') ?: ($firstRoute ? (string)($dests[(int)$firstRoute['from_destination']]['name_en'] ?? '') : '');
            if ($from === '') $warn[] = 'Starting point of the trip missing.';
        } else {
            $from = $prevName;
            $sid = (int)($d['start_lodge_id'] ?? 0);
            if ($sid && !empty($prev['end_lodge_id']) && $sid !== (int)$prev['end_lodge_id']) {
                $warn[] = 'The day starts from ' . $d['start_lodge_name'] . ', but the guests slept at ' . $prevName . '.';
            }
            // Same limits as iti_final_check_starts(): a flight day or an island is left alone.
            $island = ($prevSpot && in_array($prevSpot['area'], ITI_FINAL_BEACH_AREAS, true)) || ($spot && in_array($spot['area'], ITI_FINAL_BEACH_AREAS, true));
            if ($prevSpot && !$fl && !$island) {
                $catalogue = $firstRoute ? (iti_final_routes($db)[(int)$tr[0]['transfer_route_id']] ?? null) : null;
                if ($catalogue && !iti_final_spots_near($catalogue['from'], $prevSpot)) {
                    $warn[] = 'The transfer starts from ' . $catalogue['from']['name'] . ', but the guests slept at ' . $prevName . ' (' . $prevSpot['area'] . ').';
                } elseif (!$moves && $spot && !iti_final_spots_near($prevSpot, $spot)) {
                    $warn[] = 'No transfer from ' . $prevSpot['area'] . ' to ' . $spot['area'] . '.';
                }
            }
        }
        if ($min > ITI_ROUTE_LONG_DRIVE_MIN) $warn[] = 'Long drive: ' . iti_route_time($min) . ' in one day.';

        // Where the trip ends
        $end = null;
        if ($last && $lodge === '') {
            $air = iti_day_airport($d, 'to');
            $lastRoute = $tr ? ($routes[(int)($tr[count($tr) - 1]['transfer_route_id'] ?? 0)] ?? null) : null;
            $end = ($air['name'] ?? '') ?: ($lastRoute ? (string)($dests[(int)$lastRoute['to_destination']]['name_en'] ?? '') : '') ?: (string)($d['destination_name_en'] ?? '');
            if ($end === '') $warn[] = 'End of the trip missing.';
        }

        // Number of the pin on the map (consecutive nights in one place share it)
        $stop = null;
        if (iti_get_program_map_points([$d])) {
            foreach ($stops as $k => $s) if ($s['day'] <= (int)$d['day_number']) $stop = $k + 1;
        }

        $acts = [];
        foreach ($b['acts'] ?? [] as $a) if (($n = trim((string)($a['name_en'] ?? '')) ?: trim((string)($a['activity_custom'] ?? ''))) !== '') $acts[] = $n;
        $same = $prev && $lodgeId && $lodgeId === (int)($prev['end_lodge_id'] ?? 0);
        $rows[] = [
            'id' => (int)$d['id'], 'label' => 'Day ' . $d['day_number'] . ($oaN > 1 ? '–' . ($d['day_number'] + $oaN - 1) : ''),
            'title' => trim((string)($d['day_title_en'] ?? '')), 'date' => $ymd,
            'from' => $from, 'destination' => (string)($d['destination_name_en'] ?? ''),
            'moves' => $moves, 'drive_min' => $min, 'km' => $km, 'drive_partial' => $partial,
            'activities' => $acts, 'overnight' => $lodge,
            'basis' => $lodgeId ? iti_night_basis($d, $days[$i + 1] ?? null, (bool)$same) : '',
            'stop' => $stop, 'end' => $end, 'warnings' => $warn,
        ];
        $offset += $oaN;
        $prev = $d; $prevSpot = $spot; $prevName = $lodge;
    }
    return $rows;
}

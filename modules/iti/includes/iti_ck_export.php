<?php
/**
 * iti_ck_export.php — the ITI programme of a confirmed booking, in the shape SafariCheck
 * reads from a Wetu Word (safariagent core_model.WordData), for the CK runner:
 * modules/leads/ck_agent_api.php ?action=iti.
 *
 * Which programmes count as the booking's: the personal programmes linked to the folder's
 * Hub requests (iti_programs.lead_request_id), not cancelled, not superseded, with a start
 * date, that are either
 *   - 'final': an active final programme generated from a Calc in 001_Safari, i.e. after the
 *     booking was confirmed (source_calc_path contains /001_Safari/; the folder itself is
 *     not compared, it is renamed as its tags change — the runner compares the Calc file
 *     name), or
 *   - 'confirmed': marked Confirmed by hand in ITI (programmes not built from the Calc).
 * A request with a confirmed program (iti_confirmed_service.php, 2 Dec 2026) counts that one only.
 * The others are returned as 'skipped' with the reason, for the report. The runner picks
 * among them by the Calc it checks (safariagent iti_program.choose()).
 * 'documents': the skipped ones with a start date, with their full data — the runner uses one
 * only when its own file (doc_names: <ref_number>.pdf / .docx saved by ITI, PDF for a direct
 * client) is in the booking folder, i.e. it is the document sent to the client.
 * GRP folder: per client request, with that client's sub-folder (requests.practice_code).
 *
 * Night of day N = its end lodge (the last day has no night). Meal basis of the night
 * from the day's flags: dinner + lunch = FB, dinner = HB, breakfast next morning = BB,
 * all inclusive = AI (iti_final_meals() writes them the same way from the Calc).
 */
require_once __DIR__ . '/iti_functions.php';

// Confirmed bookings' Dropbox folder (CK_BASE in ck_lib.php), as it appears in source_calc_path.
const CK_ITI_BOOKING_DIR = '/001_Safari/';

/** ['programs' => usable programmes, newest first, 'skipped' => [{id, …, reason}]] of a 001_Safari folder. */
function iti_ck_programs(PDO $db, string $folder): array {
    iti_ensure_final_schema();
    $st = $db->prepare("SELECT id, practice_code, group_folder FROM requests
                         WHERE (practice_code = ? AND (group_folder IS NULL OR group_folder = '')) OR group_folder = ?");
    $st->execute([$folder, $folder]);
    $reqs = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $sub = trim((string)$r['practice_code']);
        $reqs[(int)$r['id']] = (string)$r['group_folder'] !== '' && $sub !== $folder ? $sub : '';
    }
    $out = ['programs' => [], 'skipped' => [], 'documents' => []];
    if (!$reqs) return $out;

    require_once __DIR__ . '/iti_confirmed_service.php';
    foreach (array_keys($reqs) as $rid) iti_conf_heal_superseded($db, $rid);   // older finals of a renamed Calc path
    $in = implode(',', array_fill(0, count($reqs), '?'));
    $st = $db->prepare("SELECT * FROM iti_programs WHERE lead_request_id IN ($in)
                          AND program_type = 'personal' AND status <> 'cancelled' ORDER BY id DESC");
    $st->execute(array_keys($reqs));
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    // A request with a confirmed program (iti_confirmed_service.php): that one only, the others are skipped.
    $confOf = [];
    foreach ($rows as $p) {
        if (($p['status'] ?? '') === 'confirmed' && empty($p['superseded_by']) && !isset($confOf[(int)$p['lead_request_id']])) $confOf[(int)$p['lead_request_id']] = (int)$p['id'];
    }
    foreach ($rows as $p) {
        if (!empty($p['superseded_by'])) continue;        // an older version of a final programme
        $rid   = (int)$p['lead_request_id'];
        $final = ($p['stage'] ?? '') === 'final';
        $calc  = (string)($p['source_calc_path'] ?? '');
        $fromBooking = $final && stripos($calc, CK_ITI_BOOKING_DIR) !== false;
        $confirmed   = ($p['status'] ?? '') === 'confirmed';
        $reason = null;
        if (empty($p['start_date']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$p['start_date'])) {
            $reason = 'no start date';
        } elseif (isset($confOf[$rid]) && $confOf[$rid] !== (int)$p['id']) {
            $reason = 'not the confirmed program of the request (#' . $confOf[$rid] . ')';
        } elseif (!$fromBooking && !$confirmed) {
            $reason = $final ? 'final program generated before the booking was confirmed (Calc ' . $calc . '), not marked Confirmed'
                             : 'proposal, not marked Confirmed';
        }
        if ($reason !== null) {
            $out['skipped'][] = ['id' => (int)$p['id'], 'request_id' => $rid, 'client_folder' => $reqs[$rid],
                                 'title' => iti_ck_pick($p, 'title_', (string)($p['display_language'] ?? 'it')),
                                 'stage' => $p['stage'] ?? 'proposal', 'status' => $p['status'] ?? '', 'reason' => $reason,
                                 'link' => ITI_MODULE_URL . '/program_edit.php?id=' . (int)$p['id']];
            if ($reason !== 'no start date') {
                $out['documents'][] = iti_ck_program_data($db, $p, $rid, $reqs[$rid]) + ['chosen_by' => 'document', 'reason' => $reason];
            }
            continue;
        }
        $out['programs'][] = iti_ck_program_data($db, $p, $rid, $reqs[$rid]) + ['chosen_by' => $fromBooking ? 'final' : 'confirmed'];
    }
    return $out;
}

/** Basis of the night after a day: its meal flags and the next morning's breakfast. */
function iti_ck_basis(array $d, ?array $next): ?string {
    if (!empty($d['meal_all_inclusive'])) return 'AI';
    if (!empty($d['meal_dinner'])) return !empty($d['meal_lunch']) ? 'FB' : 'HB';
    if ($next !== null && !empty($next['meal_breakfast'])) return 'BB';
    return null;
}

/** Localised text with fallback lang → en → it → any. */
function iti_ck_pick(array $row, string $prefix, string $lang): string {
    foreach (array_merge([$lang, 'en', 'it'], ITI_LANGUAGES) as $l) {
        $v = trim((string)($row[$prefix . $l] ?? ''));
        if ($v !== '') return $v;
    }
    return '';
}

/**
 * One programme as SafariCheck WordData: dates, pax, adult / teen price (USD rows of the
 * price table), stays, internal flights, excluded items, and the file names an ITI export
 * of it gets (so the runner knows a .docx in the folder is this programme, not a Wetu Word).
 */
function iti_ck_program_data(PDO $db, array $p, int $requestId, string $clientFolder): array {
    $id   = (int)$p['id'];
    $lang = in_array($p['display_language'] ?? '', ITI_LANGUAGES, true) ? $p['display_language'] : 'it';
    $days = iti_get_days($id);
    $n    = count($days);
    $date = function (array $d) use ($p) {
        return date('Y-m-d', strtotime($p['start_date'] . ' +' . ((int)$d['day_number'] - 1) . ' days'));
    };

    // Stays: consecutive nights in the same lodge with the same room type.
    $stays = [];
    for ($i = 0; $i < $n - 1; $i++) {
        $d = $days[$i];
        $lodge = trim((string)($d['end_lodge_name'] ?? '')) ?: trim((string)($d['end_lodge_custom'] ?? ''));
        if ($lodge === '') continue;
        $night = $date($d);
        $room  = iti_room_label($d['room_category'] ?? '', $d['room_type'] ?? '');   // "Junior Suite (1 DBL)"
        $basis = iti_ck_basis($d, $days[$i + 1]);
        $k = count($stays) - 1;
        if ($k >= 0 && $stays[$k]['lodge'] === $lodge && $stays[$k]['room'] === $room && $stays[$k]['end'] === $night) {
            $stays[$k]['end'] = date('Y-m-d', strtotime($night . ' +1 day'));
            $stays[$k]['nights']++;
            $stays[$k]['night_bases'][] = $basis;
            continue;
        }
        $stays[] = ['lodge' => $lodge, 'destination' => trim((string)($d['destination_name_en'] ?? '')),
                    'start' => $night, 'end' => date('Y-m-d', strtotime($night . ' +1 day')), 'nights' => 1,
                    'room' => $room, 'night_bases' => [$basis],
                    'own_arrangement' => iti_oa_day($d)];   // booked by the agency / clients (no voucher, not ours to confirm)
    }
    foreach ($stays as &$s) {
        $s['basis'] = null;
        foreach ($s['night_bases'] as $b) if ($b !== null) { $s['basis'] = $b; break; }
        if ($s['room'] === '') $s['room'] = null;
    }
    unset($s);

    // Internal flights, dated by their day.
    $flights = [];
    $st = $db->prepare('SELECT f.*, r.from_airport, r.to_airport, r.operator FROM iti_day_flights f
                          LEFT JOIN iti_flight_routes r ON r.id = f.flight_route_id WHERE f.program_day_id = ? ORDER BY f.sort_order, f.id');
    foreach ($days as $d) {
        $st->execute([(int)$d['id']]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $from = trim((string)($f['from_airport'] ?? '')) ?: trim((string)($f['flight_custom'] ?? ''));
            $to   = trim((string)($f['to_airport'] ?? ''));
            if ($from === '' && $to === '') continue;
            $flights[] = ['date' => $date($d), 'airline' => trim((string)($f['airline_company'] ?? '')) ?: trim((string)($f['operator'] ?? '')),
                          'from' => $from, 'to' => $to, 'own_arrangement' => !empty($f['own_arrangement'])];   // booked by the clients
        }
    }

    // Not included (an own-arrangement flight listed there is not a missing one).
    $excluded = [];
    $st = $db->prepare("SELECT pi.*, si.text_en AS s_en, si.text_it AS s_it, si.text_fr AS s_fr, si.text_es AS s_es, si.text_de AS s_de
                          FROM iti_program_inclusions pi LEFT JOIN iti_standard_inclusions si ON si.id = pi.standard_inclusion_id
                         WHERE pi.program_id = ? AND pi.item_type = 'exclusion' ORDER BY pi.sort_order, pi.id");
    $st->execute([$id]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $t = iti_ck_pick($r, 'text_', $lang) ?: iti_ck_pick($r, 's_', $lang);
        if ($t !== '') $excluded[] = $t;
    }

    // Prices: the USD rows of the client's price table; totals, children and supplements skipped.
    // A "total per person" row is the adult price: the first row is then only a part of it
    // (safari + flight + supplements), and the Calc's price per person is that total.
    $adult = null; $teen = null; $adultTotal = null;
    $rows = json_decode((string)($p['price_table_json'] ?? ''), true);
    foreach (is_array($rows) ? $rows : [] as $r) {
        if (!is_array($r) || !isset($r['price']) || !is_numeric($r['price']) || ($r['currency'] ?? 'USD') !== 'USD') continue;
        $l = mb_strtolower((string)($r['label'] ?? ''));
        if ($adultTotal === null && preg_match('/\b(total|totale|gesamt)/u', $l)
            && preg_match('/per person|per persona|a persona|par personne|por persona|pro person/u', $l)
            && !preg_match('/teen|ragazz|adolesc|jugend|child|bambin|enfant|niñ|kind|chd/u', $l)) $adultTotal = (float)$r['price'];
        if (!empty($r['bold']) || preg_match('/\b(total|totale|gesamt)/u', $l)) continue;
        if (preg_match('/teen|ragazz|adolesc|jugend/u', $l)) { if ($teen === null) $teen = (float)$r['price']; continue; }
        if (preg_match('/child|bambin|enfant|niñ|kind|chd|suppl|single|singol|sconto|discount|riduzion/u', $l)) continue;
        if ($adult === null) $adult = (float)$r['price'];
    }
    if ($adultTotal !== null) $adult = $adultTotal;

    // File names of this programme's document: saved to Dropbox by ITI / the API (<ref_number>.docx / .pdf,
    // iti_ps_document_name()) or downloaded (<Title>_<LANG>.docx / .pdf, iti_export_file()).
    $names = [];
    foreach (['docx', 'pdf'] as $ext) {
        if (trim((string)($p['ref_number'] ?? '')) !== '') $names[] = trim((string)$p['ref_number']) . '.' . $ext;
        foreach (ITI_LANGUAGES as $l) {
            $t = trim((string)($p['title_' . $l] ?? ''));
            if ($t !== '') $names[] = (trim(preg_replace('/[^A-Za-z0-9]+/', '_', $t), '_') ?: 'Program') . '_' . strtoupper($l) . '.' . $ext;
        }
    }

    $end = $n ? $date($days[$n - 1]) : $p['start_date'];
    return [
        'id' => $id, 'request_id' => $requestId, 'client_folder' => $clientFolder,
        'stage' => $p['stage'] ?? 'proposal', 'status' => $p['status'] ?? '',
        'title' => iti_ck_pick($p, 'title_', $lang), 'language' => strtoupper($lang),
        'ref_number' => trim((string)($p['ref_number'] ?? '')) ?: null,
        'source_calc' => !empty($p['source_calc_path']) ? basename((string)$p['source_calc_path']) : null,
        'generated_at' => $p['generated_at'] ?? null, 'updated_at' => $p['updated_at'] ?? null,
        'start' => $p['start_date'], 'end' => $end,
        'pax' => (int)($p['pax_adults'] ?? 0) + (int)($p['pax_teens'] ?? 0) + (int)($p['pax_children'] ?? 0),
        'price_adult' => $adult, 'price_teen' => $teen,
        'stays' => $stays, 'flights' => $flights, 'excluded' => $excluded,
        'doc_names' => array_values(array_unique($names)),
        'link' => ITI_MODULE_URL . '/program_edit.php?id=' . $id,
    ];
}

<?php
/**
 * modules/iti/program_edit.php
 * Costruttore itinerario — giorno per giorno
 */
require_once __DIR__ . '/../../includes/auth.php';
require_login();
require_once __DIR__ . '/includes/iti_functions.php';
require_once __DIR__ . '/includes/iti_program_service.php';   // client price table (same rules as the Agent API)
require_once __DIR__ . '/includes/iti_ai_service.php';
iti_ps_schema();

$db   = db();
$_cu  = current_user();
$id   = (int)($_GET['id'] ?? 0);

if (!$id) { iti_flash_set('error','No program specified.'); iti_redirect('programs.php'); }

$program = iti_get_program($id);
if (!$program) { iti_flash_set('error','Program not found.'); iti_redirect('programs.php'); }
// A sample is the base of every client program built from it: only an admin changes it (16 Nov 2026).
// The staff open it read-only and work on their personal copy.
$sampleLocked = $program['program_type'] === 'sample' && !iti_can_edit_shared();
if ($sampleLocked && $_SERVER['REQUEST_METHOD'] === 'POST') {
    iti_flash_set('error', 'Samples are changed by Roberto only: every client program is built from them. Nothing was saved — ask him, or work on your personal copy.');
    iti_redirect("program_edit.php?id={$id}");
}

// ── AJAX: search Hub leads requests by id / customer name ──
if (($_GET['ajax'] ?? '') === 'lead_search') {
    header('Content-Type: application/json');
    $q = trim($_GET['q'] ?? '');
    $out = [];
    if ($q !== '') {
        $st = $db->prepare('SELECT id, customer_name, period, pax FROM requests WHERE id = ? OR customer_name LIKE ? ORDER BY id DESC LIMIT 15');
        $st->execute([(int)$q, '%' . $q . '%']);
        $out = $st->fetchAll();
    }
    echo json_encode($out);
    exit;
}
iti_ensure_lead_link();
iti_ensure_doc_columns();   // iti_day_flights.flight_no, room_type…

if ($_SERVER['REQUEST_METHOD'] !== 'POST') unset($_SESSION['iti_loc_msgs'][$id]);   // locality messages of the last save (already in its flash)

// ── SALVA GIORNO (POST) ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sub = $_POST['_sub'] ?? '';

    // ── Salva header programma ──
    if ($sub === 'header') {
        $paxLabels = [];
        if (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest') {   // saved after the days: keep a subtitle they swapped
            foreach (ITI_LANGUAGES as $l) $_POST['subtitle_' . $l] = iti_loc_keep(trim($_POST['subtitle_' . $l] ?? ''), (string)($program['subtitle_' . $l] ?? ''));
        }
        try {
            $refNum = iti_ps_ref_check($_POST['ref_number'] ?? '');   // also the programme file name
            foreach (ITI_PS_LANGS as $l) if (isset($_POST['pax_label_' . $l])) $paxLabels['pax_label_' . $l] = iti_ps_pax_label_check($_POST['pax_label_' . $l]);
        }
        catch (InvalidArgumentException $e) {
            iti_flash_set('error', 'Program header not saved — ' . $e->getMessage());
            iti_redirect("program_edit.php?id={$id}&tab=info");
        }
        $db->prepare(
            'UPDATE iti_programs SET
             ref_number=?,
             title_en=?,title_it=?,title_fr=?,title_es=?,title_de=?,
             subtitle_en=?,subtitle_it=?,subtitle_fr=?,subtitle_es=?,subtitle_de=?,
             start_date=?,pax_adults=?,pax_children=?,flights_included=?,
             display_language=?,display_currency=?,terms_id=?,status=?
             WHERE id=?'
        )->execute([
            $refNum,
            trim($_POST['title_en']),trim($_POST['title_it']),trim($_POST['title_fr']),
            trim($_POST['title_es']),trim($_POST['title_de']),
            trim($_POST['subtitle_en']),trim($_POST['subtitle_it']),trim($_POST['subtitle_fr']),
            trim($_POST['subtitle_es']),trim($_POST['subtitle_de']),
            ($_POST['start_date'] ?? '') ?: null,
            max(1,(int)$_POST['pax_adults']),
            max(0,(int)$_POST['pax_children']),
            isset($_POST['flights_included'])?1:0,
            $_POST['display_language']??'en',
            $_POST['display_currency']??'USD',
            ($_POST['terms_id']!==''?(int)$_POST['terms_id']:null),
            $_POST['status']??'draft',
            $id,
        ]);
        if (isset($_POST['pax_teens'])) {   // column from iti_ps_schema()
            $db->prepare('UPDATE iti_programs SET pax_teens=? WHERE id=?')->execute([max(0, (int)$_POST['pax_teens']), $id]);
        }
        if ($paxLabels) {   // documents: wording instead of the number of participants
            $db->prepare('UPDATE iti_programs SET `' . implode('`=?, `', array_keys($paxLabels)) . '`=? WHERE id=?')->execute(array_merge(array_values($paxLabels), [$id]));
        }
        $trekSwap = null;   // to / from a trek: tip note + the tip line of "not included" follow (iti_trek_sync_inclusions())
        if (isset($_POST['safari_type']) && in_array($_POST['safari_type'], ITI_SAFARI_TYPES, true)) {   // cover + facts of the documents
            $oldType = iti_safari_type($program);
            if (($oldType === 'trekking') !== ($_POST['safari_type'] === 'trekking')) $trekSwap = $_POST['safari_type'];
            $db->prepare('UPDATE iti_programs SET safari_type=? WHERE id=?')->execute([$_POST['safari_type'], $id]);
        }
        if ($trekSwap !== null && array_key_exists('show_tip_note', $program)) {   // the checkbox was set for the old type
            $db->prepare('UPDATE iti_programs SET show_tip_note=? WHERE id=?')->execute([$trekSwap === 'trekking' ? 0 : 1, $id]);
        } elseif (isset($_POST['show_tip_note'])) {   // tip note on the last safari day (iti_doc_tip_note())
            $db->prepare('UPDATE iti_programs SET show_tip_note=? WHERE id=?')->execute([$_POST['show_tip_note'] === '1' ? 1 : 0, $id]);
        }
        if ($trekSwap !== null) {
            $inc = iti_trek_sync_inclusions($db, $id, true);
            $msg = [];
            if ($inc['removed']) $msg[] = 'removed "' . implode('", "', $inc['removed']) . '"';
            if ($inc['added']) $msg[] = 'added "' . implode('", "', $inc['added']) . '"';
            $trekNote = ($trekSwap === 'trekking' ? 'Trek: tip note off' : 'Tip note on') . ($msg ? '; not included: ' . implode(', ', $msg) : '') . '.';
        }
        if (array_key_exists('cover_photo', $_POST) && array_key_exists('cover_photo', $program)) {   // cover of the documents; "" = automatic
            $cv = trim((string)$_POST['cover_photo']);
            if ($cv === '' || preg_match('~^https://\S{1,250}$~i', $cv)) {
                $db->prepare('UPDATE iti_programs SET cover_photo=? WHERE id=?')->execute([$cv === '' ? null : $cv, $id]);
            }
        }
        if (isset($_POST['dates_indicative'])) {   // documents: period + "indicative dates", no date day by day
            $db->prepare('UPDATE iti_programs SET dates_indicative=? WHERE id=?')->execute([$_POST['dates_indicative'] === '1' ? 1 : 0, $id]);
        }
        // Hub leads request link (personal programs)
        if (isset($_POST['lead_request_id'])) {
            iti_ensure_lead_link();
            $lead_id = (int)preg_replace('/\D/', '', (string)$_POST['lead_request_id']);
            if ($lead_id && !iti_get_lead_request($lead_id)) {
                iti_flash_set('error', "Program header saved, but Hub request #{$lead_id} does not exist: link not changed.");
                iti_redirect("program_edit.php?id={$id}&tab=info");
            }
            $oldLead = (int)($db->query('SELECT lead_request_id FROM iti_programs WHERE id = ' . (int)$id)->fetchColumn() ?: 0);
            $db->prepare('UPDATE iti_programs SET lead_request_id=? WHERE id=?')->execute([$lead_id ?: null, $id]);
            if ($lead_id && $lead_id !== $oldLead) {   // new request → its channel's T&C (direct 60 days / agency 45)
                require_once __DIR__ . '/includes/iti_terms.php';
                $tApplied = iti_terms_apply($db, $id);
                if ($tApplied && $tApplied['changed']) $tMsg = ' T&C set to "' . $tApplied['name'] . '" (' . $tApplied['variant'] . ' client of the linked request).';
            }
            // Linked to a request with no Ref. Number: the programme Word copy_program put in the
            // request folder ("01_Name(Agency-Agent)_PumbaSafari"). None / several → left empty.
            if ($lead_id && $refNum === null) {
                require_once __DIR__ . '/../leads/dropbox_constants.php';
                try {
                    $ref = iti_ps_ref_from_request($db, $lead_id)['ref_number'];
                    $db->prepare('UPDATE iti_programs SET ref_number=? WHERE id=?')->execute([$ref, $id]);
                } catch (ItiRefException $e) {
                    $tMsg = ($tMsg ?? '') . ' Ref. Number left empty: ' . (!empty($e->data['word_candidates'])
                          ? 'several programme Words in the folder (' . implode(', ', $e->data['word_candidates']) . ') — type it.'
                          : 'no programme Word from Copy Programs in the folder — type it.');
                }
            }
        }
        // Status Confirmed on a client program: the confirmed one of its request, the others unmarked (iti_confirmed_service.php).
        $confLead = (int)($db->query('SELECT lead_request_id FROM iti_programs WHERE id = ' . (int)$id)->fetchColumn() ?: 0);
        if (($_POST['status'] ?? '') === 'confirmed' && $confLead && $program['program_type'] === 'personal') {
            require_once __DIR__ . '/includes/iti_confirmed_service.php';
            try {
                $cr = iti_conf_set($db, $confLead, $id, $program['status'] === 'confirmed' ? 'hub' : 'editor');
                if ($cr['unmarked']) $tMsg = ($tMsg ?? '') . ' Confirmed program of request #' . $confLead . '; no longer confirmed: #' . implode(', #', $cr['unmarked']) . '.';
            } catch (InvalidArgumentException $e) { $tMsg = ($tMsg ?? '') . ' ' . $e->getMessage() . '.'; }
        }
        // One program per number + programme (01_…_Duma) in the request: Ref. Number or request link may have changed.
        if ($confLead && $program['program_type'] === 'personal') {
            require_once __DIR__ . '/includes/iti_confirmed_service.php';
            $sup = iti_conf_after_change($db, $id);
            if (in_array($id, $sup, true)) $tMsg = ($tMsg ?? '') . ' Another program of request #' . $confLead . ' has the same number and program: this one is now an older version.';
            elseif ($sup) $tMsg = ($tMsg ?? '') . ' Same number and program as #' . implode(', #', $sup) . ': ' . (count($sup) > 1 ? 'they are' : 'it is') . ' now an older version.';
        }
        // Language changed on a client program: the texts it does not have in the new language, translated with AI (30 Nov 2026).
        $newLang = (string)($_POST['display_language'] ?? '');
        $trMsg = '';
        if ($program['program_type'] === 'personal' && $newLang !== (string)($program['display_language'] ?? '') && in_array($newLang, ITI_LANGS, true)) {
            require_once __DIR__ . '/includes/iti_translate.php';
            $trMsg = iti_translate_fill($id, $newLang)['message'];
        }
        iti_flash_set('success','Program header saved.' . ($tMsg ?? '') . (isset($trekNote) ? ' ' . $trekNote : '') . ($trMsg !== '' ? ' ' . $trMsg : ''));
        iti_redirect("program_edit.php?id={$id}&tab=info");
    }

    // ── Translate the texts still missing in the program's language (retry of the automatic step) ──
    if ($sub === 'translate_missing') {
        $trLang = in_array($program['display_language'] ?? '', ITI_LANGS, true) ? $program['display_language'] : 'it';
        require_once __DIR__ . '/includes/iti_translate.php';
        $tr = iti_translate_fill($id, $trLang);
        iti_flash_set($tr['missing'] ? 'error' : 'success', $tr['message'] !== '' ? $tr['message'] : 'Nothing to translate: every text is in ' . strtoupper($trLang) . '.');
        iti_redirect("program_edit.php?id={$id}&tab=info");
    }

    // ── Salva override T&C dedicato al programma ──
    if ($sub === 'terms_override') {   // iti_terms_override_save(): same as the Agent API iti_terms_override
        require_once __DIR__ . '/includes/iti_terms.php';
        $opt = ['name' => $_POST['ovr_version'] ?? ''];
        foreach (ITI_TERMS_LANGS as $l) $opt['content_' . $l] = (string)($_POST['ovr_text_' . $l] ?? '');
        try {
            $r = iti_terms_override_save($db, $id, $opt, true);
            iti_flash_set('success', 'Dedicated T&C saved and applied to this program.'
                . ($r['deposit_pct']['to'] !== null ? ' Deposit ' . $r['deposit_pct']['to'] . '%.' : ''));
        } catch (InvalidArgumentException $e) {
            iti_flash_set('error', 'Dedicated T&C not saved — ' . $e->getMessage());
        }
        iti_redirect("program_edit.php?id={$id}&tab=info");
    }

    // ── Rimuovi override T&C dedicato ──
    if ($sub === 'terms_override_remove') {   // back to the linked request's T&C (agency's own / channel variant)
        require_once __DIR__ . '/includes/iti_terms.php';
        $r = iti_terms_override_remove($db, $id, true);
        iti_flash_set('success', 'Dedicated T&C removed.' . (!empty($r['then']['name'])
            ? ' Now "' . $r['then']['name'] . '" (from the linked request).' : ' You can select a standard version instead.'));
        iti_redirect("program_edit.php?id={$id}&tab=info");
    }

    // ── Salva giorno ──
    if ($sub === 'day') {
        $day_id = (int)($_POST['day_id'] ?? 0);
        if ($day_id) {
            $start_raw      = trim($_POST['start_lodge_id'] ?? '');
            $start_lodge_id = null; $start_dest_id = null; $start_txt = null;
            if (str_starts_with($start_raw, 'lodge_'))     $start_lodge_id = (int)substr($start_raw, 6) ?: null;
            elseif (str_starts_with($start_raw, 'dest_'))  $start_dest_id  = (int)substr($start_raw, 5) ?: null;
            else                                            $start_txt      = trim($_POST['start_lodge_custom'] ?? '') ?: null;

            $dest_id  = ($_POST['destination_id']  !== '' ? (int)$_POST['destination_id']  : null);
            $dest_txt = ($dest_id  === null ? trim($_POST['destination_custom']  ?? '') : null) ?: null;
            $end_raw  = trim($_POST['end_lodge_id'] ?? '');
            if ($end_raw === 'own') {
                $end_id  = null;
                $end_txt = 'Own Arrangement';
            } else {
                $end_id  = ($end_raw !== '' ? (int)$end_raw : null);
                $end_txt = ($end_id  === null ? trim($_POST['end_lodge_custom'] ?? '') : null) ?: null;
            }

            $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
            $dq = $db->prepare('SELECT * FROM iti_program_days WHERE id = ? AND program_id = ?');
            $dq->execute([$day_id, $id]);
            $dayBefore = $dq->fetch(PDO::FETCH_ASSOC) ?: [];
            if ($isAjax && $dayBefore) {   // Save all days: a title swapped by an earlier day of this save stays (iti_loc_keep())
                foreach (ITI_LANGUAGES as $l) $_POST['day_title_' . $l] = iti_loc_keep(trim($_POST['day_title_' . $l] ?? ''), (string)($dayBefore['day_title_' . $l] ?? ''));
            }

            try {
                // Own-arrangement stay (iti_oa_day()): the tick, or "Own Arrangement" picked as the lodge.
                $own_arr        = (isset($_POST['own_arrangement']) || $end_raw === 'own') ? 1 : 0;
                $own_arr_nights = $own_arr ? max(1, (int)($_POST['own_arrangement_nights'] ?? 1)) : 0;
                // When own_arrangement is on but no lodge selected, mark as Own Arrangement text
                if ($own_arr && $end_id === null && empty($end_txt)) {
                    $end_txt = 'Own Arrangement';
                }

                $db->prepare(
                    'UPDATE iti_program_days SET
                     day_title_en=?,day_title_it=?,day_title_fr=?,day_title_es=?,day_title_de=?,
                     start_lodge_id=?,start_destination_id=?,start_custom=?,
                     destination_id=?,destination_custom=?,
                     narrative_en=?,narrative_it=?,narrative_fr=?,narrative_es=?,narrative_de=?,
                     end_lodge_id=?,end_lodge_custom=?,
                     meal_breakfast=?,meal_lunch=?,meal_dinner=?,
                     meal_all_inclusive=?,meal_game_package=?
                     WHERE id=? AND program_id=?'
                )->execute([
                    trim($_POST['day_title_en']),trim($_POST['day_title_it']),
                    trim($_POST['day_title_fr']),trim($_POST['day_title_es']),trim($_POST['day_title_de']),
                    $start_lodge_id, $start_dest_id, $start_txt,
                    $dest_id, $dest_txt,
                    trim($_POST['narrative_en']),trim($_POST['narrative_it']),
                    trim($_POST['narrative_fr']),trim($_POST['narrative_es']),trim($_POST['narrative_de']),
                    $end_id, $end_txt,
                    isset($_POST['meal_breakfast'])?1:0,
                    isset($_POST['meal_lunch'])?1:0,
                    isset($_POST['meal_dinner'])?1:0,
                    isset($_POST['meal_all_inclusive'])?1:0,
                    isset($_POST['meal_game_package'])?1:0,
                    $day_id, $id,
                ]);

                // OA columns — separate update in case ALTER TABLE not yet run on live DB
                try {
                    $db->prepare(
                        'UPDATE iti_program_days SET own_arrangement=?,own_arrangement_nights=? WHERE id=?'
                    )->execute([$own_arr, $own_arr_nights, $day_id]);
                } catch (\PDOException $oa_e) { /* columns not yet in DB — skip silently */ }

                // Room type of the night (column added by iti_ps_schema()); only with an overnight.
                if (isset($_POST['room_type'])) {
                    $room = mb_substr(trim($_POST['room_type']), 0, 100);
                    $db->prepare('UPDATE iti_program_days SET room_type=? WHERE id=?')
                       ->execute([($end_id !== null || $end_txt !== null) && $room !== '' ? $room : null, $day_id]);
                }
                // Room category of the night ("Junior Suite Sea View", column from iti_rooms_schema()); only with an overnight.
                if (isset($_POST['room_category'])) {
                    $rcat = mb_substr(trim(preg_replace('/\s+/u', ' ', $_POST['room_category'])), 0, ITI_ROOM_CATEGORY_MAX);
                    $db->prepare('UPDATE iti_program_days SET room_category=? WHERE id=?')
                       ->execute([($end_id !== null || $end_txt !== null) && $rcat !== '' ? $rcat : null, $day_id]);
                }

                // ── Transfers: re-insert from array (unchanged free texts keep their translations) ──
                // transfer_route_id[] (same rows): "<route>" / "<route>:g" = from the transfer list, '' = free text.
                $tr_items = [];
                $tr_rids  = array_values((array)($_POST['transfer_route_id'] ?? []));
                $tr_oa    = array_values((array)($_POST['transfer_oa'] ?? []));   // "Own arr." (0|1), same rows
                foreach (array_values((array)($_POST['transfer_desc'] ?? [])) as $i => $txt) {
                    $rid = trim((string)($tr_rids[$i] ?? ''));
                    $oa  = !empty($tr_oa[$i]) ? 1 : 0;
                    if (preg_match('/^(\d+)(:g)?$/', $rid, $rm) && isset(iti_tr_routes($db)[(int)$rm[1]])) $tr_items[] = ['route' => (int)$rm[1], 'game_drive' => !empty($rm[2]) ? 1 : 0, 'own_arrangement' => $oa];
                    else $tr_items[] = $oa ? ['description' => (string)$txt, 'own_arrangement' => 1] : (string)$txt;
                }
                iti_transfers_replace($db, $day_id, $tr_items);

                // ── Activities: delete all then re-insert from array ──
                // The form has no field for the per-language texts (custom_note_it…): keep them,
                // matching each saved row to an old one with the same activity / custom text.
                $act_noteCols = array_values(array_filter(iti_table_columns('iti_day_activities'), function ($c) { return strpos($c, 'custom_note_') === 0; }));
                $act_old = [];
                if ($act_noteCols) {
                    $q = $db->prepare('SELECT * FROM iti_day_activities WHERE program_day_id=? ORDER BY sort_order, id');
                    $q->execute([$day_id]);
                    $act_old = $q->fetchAll(PDO::FETCH_ASSOC);
                }
                $db->prepare('DELETE FROM iti_day_activities WHERE program_day_id=?')->execute([$day_id]);
                $act_ids     = $_POST['activity_id']     ?? [];
                $act_customs = $_POST['activity_custom'] ?? [];
                foreach (array_values($act_ids) as $i => $aid) {
                    $aid  = (int)$aid;
                    $cust = trim($act_customs[$i] ?? '');
                    if (!$aid && $cust === '') continue;
                    $notes = [];
                    foreach ($act_old as $k => $o) {
                        if ((int)$o['activity_id'] === $aid && ($aid || trim((string)$o['activity_custom']) === $cust)) {
                            foreach ($act_noteCols as $c) if ((string)$o[$c] !== '') $notes[$c] = $o[$c];
                            unset($act_old[$k]);
                            break;
                        }
                    }
                    $cols = array_merge(['program_day_id','activity_id','activity_custom','sort_order'], array_keys($notes));
                    $db->prepare('INSERT INTO iti_day_activities (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
                       ->execute(array_merge([$day_id, $aid ?: null, $cust ?: null, $i+1], array_values($notes)));
                }

                // ── Flights: delete all then re-insert from array ──
                // The form has no field for the per-language notes (note_it…, written by Cowork): keep them,
                // matching each saved row to an old one with the same route / custom text.
                $fl_noteCols = array_values(array_filter(iti_table_columns('iti_day_flights'), function ($c) { return strpos($c, 'note_') === 0; }));
                $fl_old = [];
                if ($fl_noteCols) {
                    $q = $db->prepare('SELECT * FROM iti_day_flights WHERE program_day_id=? ORDER BY sort_order, id');
                    $q->execute([$day_id]);
                    $fl_old = $q->fetchAll(PDO::FETCH_ASSOC);
                }
                $db->prepare('DELETE FROM iti_day_flights WHERE program_day_id=?')->execute([$day_id]);
                $fl_routes  = $_POST['flight_route_id']  ?? [];
                $fl_customs = $_POST['flight_custom']    ?? [];
                $fl_airline = $_POST['airline_company']  ?? [];
                $fl_no      = $_POST['flight_no']        ?? [];
                $fl_dep_h   = $_POST['dep_h']            ?? [];
                $fl_dep_m   = $_POST['dep_m']            ?? [];
                $fl_arr_h   = $_POST['arr_h']            ?? [];
                $fl_arr_m   = $_POST['arr_m']            ?? [];
                $fl_oa      = array_values((array)($_POST['flight_oa'] ?? []));   // "Own arr." (0|1); column from iti_tr_schema() (transfers above)
                foreach (array_values($fl_routes) as $i => $fid) {
                    $fid  = (int)$fid;
                    $cust = trim($fl_customs[$i] ?? '');
                    if (!$fid && $cust === '') continue;
                    $dh = $fl_dep_h[$i] ?? ''; $dm = $fl_dep_m[$i] ?? '';
                    $ah = $fl_arr_h[$i] ?? ''; $am = $fl_arr_m[$i] ?? '';
                    $dep = ($dh !== '' && $dm !== '') ? "{$dh}:{$dm}" : null;
                    $arr = ($ah !== '' && $am !== '') ? "{$ah}:{$am}" : null;
                    $notes = [];
                    foreach ($fl_old as $k => $o) {
                        if ((int)$o['flight_route_id'] === $fid && ($fid || trim((string)$o['flight_custom']) === $cust)) {
                            foreach ($fl_noteCols as $c) if ((string)$o[$c] !== '') $notes[$c] = $o[$c];
                            unset($fl_old[$k]);
                            break;
                        }
                    }
                    $cols = array_merge(['program_day_id','flight_route_id','flight_custom','airline_company','flight_no','departure_time','arrival_time','sort_order','own_arrangement'], array_keys($notes));
                    $db->prepare('INSERT INTO iti_day_flights (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_merge([
                        $day_id, $fid ?: null, $cust ?: null,
                        trim($fl_airline[$i] ?? '') ?: null,
                        mb_substr(strtoupper(trim($fl_no[$i] ?? '')), 0, 20) ?: null,
                        $dep, $arr, $i+1, !empty($fl_oa[$i]) ? 1 : 0,
                    ], array_values($notes)));
                }

                // Lodge changed (Mvuvi, Kiwengwa → The Z Hotel, Nungwi): the locality in the titles and subtitle follows.
                if ($dayBefore && ((int)$dayBefore['end_lodge_id'] !== (int)$end_id || (string)$dayBefore['end_lodge_custom'] !== (string)$end_txt)) {
                    $locMsg = iti_loc_message(iti_loc_sync($db, $id, [iti_loc_night($db, $dayBefore['end_lodge_id'], $dayBefore['end_lodge_custom'])]));
                    if ($locMsg !== '') $_SESSION['iti_loc_msgs'][$id][$day_id] = $locMsg;   // all the days of one save, shown together
                }
                iti_flash_set('success', trim('Day saved. ' . implode(' ', array_unique($_SESSION['iti_loc_msgs'][$id] ?? []))));
            } catch (\PDOException $e) {
                iti_flash_set('error', 'Save failed: ' . $e->getMessage());
            }
        } else {
            iti_flash_set('error', 'Save failed: day_id missing.');
        }
        // AJAX (Save All from header): respond with JSON, no redirect
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            while (ob_get_level() > 0) ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(['ok' => true, 'day_id' => $day_id]);
            exit;
        }
        iti_redirect("program_edit.php?id={$id}&tab=days&day={$day_id}");
    }

    // ── Aggiungi attività ──
    if ($sub === 'add_activity') {
        $day_id         = (int)($_POST['day_id']          ?? 0);
        $activity_id    = ($_POST['activity_id'] !== '' ? (int)$_POST['activity_id'] : 0);
        $activity_custom = trim($_POST['activity_custom'] ?? '');
        if ($day_id && ($activity_id || $activity_custom !== '')) {
            $ms = $db->prepare('SELECT COALESCE(MAX(sort_order),0) FROM iti_day_activities WHERE program_day_id=?');
            $ms->execute([$day_id]); $max_sort = (int)$ms->fetchColumn();
            $db->prepare('INSERT INTO iti_day_activities (program_day_id,activity_id,activity_custom,sort_order) VALUES (?,?,?,?)')->execute([
                $day_id, $activity_id ?: 0, $activity_custom ?: null, $max_sort+1
            ]);
        }
        iti_redirect("program_edit.php?id={$id}&day={$day_id}");
    }

    // ── Rimuovi attività ──
    if ($sub === 'remove_activity') {
        $da_id  = (int)($_POST['da_id']  ?? 0);
        $day_id = (int)($_POST['day_id'] ?? 0);
        if ($da_id) $db->prepare('DELETE FROM iti_day_activities WHERE id=?')->execute([$da_id]);
        iti_redirect("program_edit.php?id={$id}&day={$day_id}");
    }

    // ── Aggiungi transfer ──
    if ($sub === 'add_transfer') {
        $day_id = (int)($_POST['day_id'] ?? 0);
        $desc   = trim($_POST['transfer_desc'] ?? '');
        if ($day_id && $desc !== '') {
            $ms = $db->prepare('SELECT COALESCE(MAX(sort_order),0) FROM iti_day_transfers WHERE program_day_id=?');
            $ms->execute([$day_id]);
            $db->prepare('INSERT INTO iti_day_transfers (program_day_id,description,sort_order) VALUES (?,?,?)')->execute([$day_id, $desc, (int)$ms->fetchColumn()+1]);
        }
        iti_redirect("program_edit.php?id={$id}&day={$day_id}");
    }

    // ── Rimuovi transfer ──
    if ($sub === 'remove_transfer') {
        $tr_id  = (int)($_POST['tr_id']  ?? 0);
        $day_id = (int)($_POST['day_id'] ?? 0);
        if ($tr_id) $db->prepare('DELETE FROM iti_day_transfers WHERE id=?')->execute([$tr_id]);
        iti_redirect("program_edit.php?id={$id}&day={$day_id}");
    }


    // ── Aggiungi giorno ──
    if ($sub === 'add_day') {
        try {
            $last_st = $db->prepare(
                'SELECT day_number, own_arrangement_nights FROM iti_program_days
                  WHERE program_id=? ORDER BY day_number DESC LIMIT 1'
            );
            $last_st->execute([$id]);
            $last_row = $last_st->fetch();
            if ($last_row) {
                $oa_extra = (int)($last_row['own_arrangement_nights'] ?? 0);
                $new_num  = (int)$last_row['day_number'] + max(1, $oa_extra);
            } else {
                $new_num = 1;
            }
        } catch (\PDOException $e) {
            // own_arrangement_nights column not yet in DB — fall back to MAX+1
            $max_st = $db->prepare('SELECT COALESCE(MAX(day_number),0) FROM iti_program_days WHERE program_id=?');
            $max_st->execute([$id]);
            $new_num = (int)$max_st->fetchColumn() + 1;
        }
        $db->prepare('INSERT INTO iti_program_days (program_id, day_number) VALUES (?,?)')->execute([$id, $new_num]);
        $new_day_id = (int)$db->lastInsertId();
        $db->prepare('UPDATE iti_programs SET duration_days=? WHERE id=?')->execute([$new_num, $id]);
        iti_flash_set('success', "Day {$new_num} added.");
        iti_redirect("program_edit.php?id={$id}&tab=days&day={$new_day_id}#day-anchor-{$new_day_id}");
    }

    // ── Cancella giorno ──
    if ($sub === 'delete_day') {
        $day_id = (int)($_POST['day_id'] ?? 0);
        if ($day_id) {
            $db->prepare('DELETE FROM iti_program_days WHERE id=?')->execute([$day_id]);
            // Renumber: first set negatives (guaranteed no collision), then set final values
            $remaining = $db->prepare('SELECT id FROM iti_program_days WHERE program_id=? ORDER BY day_number');
            $remaining->execute([$id]);
            $rows = $remaining->fetchAll();
            foreach ($rows as $i => $r)
                $db->prepare('UPDATE iti_program_days SET day_number=? WHERE id=?')->execute([-(($i) + 1), $r['id']]);
            foreach ($rows as $i => $r)
                $db->prepare('UPDATE iti_program_days SET day_number=? WHERE id=?')->execute([$i + 1, $r['id']]);
            $new_count = count($rows);
            $db->prepare('UPDATE iti_programs SET duration_days=? WHERE id=?')->execute([$new_count, $id]);
            iti_flash_set('success', 'Day deleted and days renumbered.');
        }
        iti_redirect("program_edit.php?id={$id}&tab=days");
    }

    // ── Sposta giorno su / giù ──
    if ($sub === 'move_day') {
        $day_id    = (int)($_POST['day_id']    ?? 0);
        $direction = $_POST['direction'] ?? 'up';
        if ($day_id) {
            // Get all days ordered by day_number to find the positional neighbour
            $all_st = $db->prepare('SELECT id, day_number FROM iti_program_days WHERE program_id=? ORDER BY day_number');
            $all_st->execute([$id]);
            $all_rows = $all_st->fetchAll();
            $pos = null;
            foreach ($all_rows as $i => $r) {
                if ((int)$r['id'] === $day_id) { $pos = $i; break; }
            }
            if ($pos !== null) {
                $swap_pos = $direction === 'up' ? $pos - 1 : $pos + 1;
                if (isset($all_rows[$swap_pos])) {
                    $cur_num  = (int)$all_rows[$pos]['day_number'];
                    $swap_id  = (int)$all_rows[$swap_pos]['id'];
                    $swap_num = (int)$all_rows[$swap_pos]['day_number'];
                    // Use negative temp to avoid duplicate key during swap
                    $db->prepare('UPDATE iti_program_days SET day_number=-1 WHERE id=?')->execute([$day_id]);
                    $db->prepare('UPDATE iti_program_days SET day_number=? WHERE id=?')->execute([$cur_num, $swap_id]);
                    $db->prepare('UPDATE iti_program_days SET day_number=? WHERE id=?')->execute([$swap_num, $day_id]);
                }
            }
        }
        iti_redirect("program_edit.php?id={$id}&tab=days");
    }

    // ── Reorder giorni via drag & drop (AJAX, returns JSON) ──
    if ($sub === 'reorder_days') {
        header('Content-Type: application/json');
        $order = $_POST['order'] ?? []; // array of day ids in new order
        if ($order && is_array($order)) {
            // Get current day_numbers ordered by position
            $cur_st = $db->prepare('SELECT id, day_number, own_arrangement_nights FROM iti_program_days WHERE program_id=? ORDER BY day_number');
            $cur_st->execute([$id]);
            $cur_rows = $cur_st->fetchAll();
            // Build the sequence of day_numbers to assign (respecting OA gaps)
            $day_nums = [];
            $n = 1;
            foreach ($cur_rows as $r) {
                $day_nums[] = $n;
                $oa = (int)($r['own_arrangement_nights'] ?? 0);
                $n += max(1, $oa ?: 1);
            }
            // Map submitted id order to day_numbers using temp negatives then final
            foreach ($order as $pos => $rid) {
                $rid = (int)$rid;
                if (isset($day_nums[$pos]))
                    $db->prepare('UPDATE iti_program_days SET day_number=? WHERE id=? AND program_id=?')
                       ->execute([-($pos+1), $rid, $id]);
            }
            foreach ($order as $pos => $rid) {
                $rid = (int)$rid;
                if (isset($day_nums[$pos]))
                    $db->prepare('UPDATE iti_program_days SET day_number=? WHERE id=? AND program_id=?')
                       ->execute([$day_nums[$pos], $rid, $id]);
            }
        }
        echo json_encode(['ok' => true]);
        exit;
    }

    // ── Aggiungi volo ──
    if ($sub === 'add_flight') {
        $day_id          = (int)($_POST['day_id']            ?? 0);
        $flight_route_id = ($_POST['flight_route_id'] !== '' ? (int)$_POST['flight_route_id'] : 0);
        $flight_custom   = trim($_POST['flight_custom'] ?? '');
        if ($day_id && ($flight_route_id || $flight_custom !== '')) {
            $ms = $db->prepare('SELECT COALESCE(MAX(sort_order),0) FROM iti_day_flights WHERE program_day_id=?');
            $ms->execute([$day_id]); $max_sort = (int)$ms->fetchColumn();
            $db->prepare('INSERT INTO iti_day_flights (program_day_id,flight_route_id,flight_custom,airline_company,flight_no,departure_time,arrival_time,sort_order) VALUES (?,?,?,?,?,?,?,?)')->execute([
                $day_id, $flight_route_id ?: 0, $flight_custom ?: null,
                trim($_POST['airline_company'] ?? '') ?: null,
                mb_substr(strtoupper(trim($_POST['flight_no'] ?? '')), 0, 20) ?: null,
                ($_POST['departure_time']??'')?:null,
                ($_POST['arrival_time']??'')?:null,
                $max_sort+1,
            ]);
        }
        iti_redirect("program_edit.php?id={$id}&day={$day_id}");
    }

    // ── Rimuovi volo ──
    if ($sub === 'remove_flight') {
        $df_id  = (int)($_POST['df_id']  ?? 0);
        $day_id = (int)($_POST['day_id'] ?? 0);
        if ($df_id) $db->prepare('DELETE FROM iti_day_flights WHERE id=?')->execute([$df_id]);
        iti_redirect("program_edit.php?id={$id}&day={$day_id}");
    }

    // ── Salva prezzi ──
    if ($sub === 'prices') {
        foreach (array_keys(ITI_PRICE_CATEGORIES) as $cat) {
            if (!isset($_POST["price_{$cat}"])) continue;
            $pp_usd  = $_POST["pp_usd_{$cat}"]  !== '' ? (float)$_POST["pp_usd_{$cat}"]  : null;
            $pp_eur  = $_POST["pp_eur_{$cat}"]  !== '' ? (float)$_POST["pp_eur_{$cat}"]  : null;
            $ss_usd  = $_POST["ss_usd_{$cat}"]  !== '' ? (float)$_POST["ss_usd_{$cat}"]  : null;
            $ss_eur  = $_POST["ss_eur_{$cat}"]  !== '' ? (float)$_POST["ss_eur_{$cat}"]  : null;
            $ch_usd  = $_POST["ch_usd_{$cat}"]  !== '' ? (float)$_POST["ch_usd_{$cat}"]  : null;
            $ch_eur  = $_POST["ch_eur_{$cat}"]  !== '' ? (float)$_POST["ch_eur_{$cat}"]  : null;

            // UPSERT
            $existing = $db->prepare('SELECT id FROM iti_program_prices WHERE program_id=? AND price_category=?');
            $existing->execute([$id,$cat]);
            if ($existing->fetchColumn()) {
                $db->prepare('UPDATE iti_program_prices SET price_per_pax_usd=?,price_per_pax_eur=?,single_suppl_usd=?,single_suppl_eur=?,child_price_usd=?,child_price_eur=? WHERE program_id=? AND price_category=?')
                   ->execute([$pp_usd,$pp_eur,$ss_usd,$ss_eur,$ch_usd,$ch_eur,$id,$cat]);
            } else {
                $db->prepare('INSERT INTO iti_program_prices (program_id,price_category,price_per_pax_usd,price_per_pax_eur,single_suppl_usd,single_suppl_eur,child_price_usd,child_price_eur) VALUES (?,?,?,?,?,?,?,?)')
                   ->execute([$id,$cat,$pp_usd,$pp_eur,$ss_usd,$ss_eur,$ch_usd,$ch_eur]);
            }
        }
        iti_flash_set('success','Prices saved.');
        iti_redirect("program_edit.php?id={$id}&tab=prices");
    }

    // ── Price table of the client document ("Quote per persona") + notes ──
    if ($sub === 'doc_prices') {
        $rows = [];
        $labels = $_POST['dp_label'] ?? [];
        foreach ($labels as $i => $label) {
            $label = trim((string)$label);
            if ($label === '') continue;
            $row   = ['label' => $label, 'bold' => ($_POST['dp_bold'][$i] ?? '0') === '1'];
            $price = str_replace([' ', ','], ['', '.'], trim((string)($_POST['dp_price'][$i] ?? '')));
            if ($price !== '' && is_numeric($price)) {
                $row['price']    = (float)$price;
                $row['currency'] = ($_POST['dp_currency'][$i] ?? 'USD') === 'EUR' ? 'EUR' : 'USD';
            }
            $rows[] = $row;
        }
        $fields = ['price_table_json' => $rows];
        foreach (ITI_PS_LANGS as $l) {
            if (isset($_POST['dp_notes_' . $l])) $fields['price_notes_' . $l] = (string)$_POST['dp_notes_' . $l];
        }
        try {
            $vals = iti_ps_header_values(array_intersect_key($fields, array_flip(iti_ps_header_fields())));
            foreach ($vals as $k => $v) if ($v === '') $vals[$k] = null;
            if ($vals) {
                $db->prepare('UPDATE iti_programs SET `' . implode('`=?, `', array_keys($vals)) . '`=? WHERE id=?')
                   ->execute(array_merge(array_values($vals), [$id]));
            }
            iti_flash_set('success', 'Client price table saved.');
        } catch (Exception $e) {
            iti_flash_set('error', 'Price table not saved: ' . $e->getMessage());
        }
        iti_redirect("program_edit.php?id={$id}&tab=prices");
    }

    // ── Salva inclusi ──
    if ($sub === 'inclusions') {
        $items   = $_POST['inc_type'] ?? [];
        $std_ids = $_POST['inc_std']  ?? [];
        $texts   = [];
        foreach (ITI_LANGUAGES as $l) $texts[$l] = $_POST['inc_' . $l] ?? [];

        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM iti_program_inclusions WHERE program_id=?')->execute([$id]);
            $ins = $db->prepare('INSERT INTO iti_program_inclusions (program_id,item_type,standard_inclusion_id,text_en,text_it,text_fr,text_es,text_de,sort_order) VALUES (?,?,?,?,?,?,?,?,?)');
            $n = 0;
            foreach ($items as $i => $type) {
                $type   = $type === 'exclusion' ? 'exclusion' : 'inclusion';
                $std_id = (int)($std_ids[$i] ?? 0) ?: null;   // '' → NULL (INT FK, strict mode)
                $row    = [];
                $has    = $std_id !== null;
                foreach (ITI_LANGUAGES as $l) {
                    $row[$l] = trim($texts[$l][$i] ?? '');
                    if ($row[$l] !== '') $has = true;
                    $row[$l] = $row[$l] === '' ? null : mb_substr($row[$l], 0, 255);
                }
                if (!$has) continue;   // empty row
                $ins->execute([$id, $type, $std_id, $row['en'], $row['it'], $row['fr'], $row['es'], $row['de'], ++$n]);
            }
            $db->commit();
            iti_flash_set('success','Inclusions saved.');
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('ITI save inclusions program #' . $id . ': ' . $e->getMessage());
            iti_flash_set('error','Inclusions NOT saved (nothing was changed): ' . $e->getMessage());
        }
        iti_redirect("program_edit.php?id={$id}&tab=inclusions");
    }

    // ── Pubblica / genera token ──
    if ($sub === 'publish') {
        $db->prepare("UPDATE iti_programs SET is_published=1, public_token=COALESCE(public_token,UUID()), published_at=NOW(), status=IF(status='confirmed','confirmed','sent') WHERE id=?")->execute([$id]);   // the confirmed program stays confirmed
        iti_flash_set('success','Program published. Public link is now active.');
        iti_redirect("program_edit.php?id={$id}&tab=info");
    }
    if ($sub === 'unpublish') {
        $db->prepare("UPDATE iti_programs SET is_published=0 WHERE id=?")->execute([$id]);
        iti_flash_set('success','Program unpublished.');
        iti_redirect("program_edit.php?id={$id}&tab=info");
    }
    // ── Client document into the request's Dropbox folder, as Generate does (program_final.php) ──
    // <Ref. Number>.pdf for a direct client, .docx for an agency, replacing the previous one: after editing a
    // generated program the staff used the download buttons (named after the title) and lost the 01_ name.
    if ($sub === 'save_dropbox') {
        $tab = preg_replace('/[^a-z_]/', '', (string)($_POST['tab'] ?? 'days')) ?: 'days';
        try {
            if (($program['program_type'] ?? '') !== 'personal') throw new RuntimeException('Only personal programs are saved in a booking folder.');
            if ($program['status'] === 'cancelled') throw new RuntimeException('The program is cancelled.');
            $sv = iti_ps_save_client_document($db, $id);
            iti_flash_set('success', ($sv['format'] === 'docx' ? 'Word' : 'PDF') . ' saved in Dropbox: ' . $sv['path']
                . ($sv['overwritten'] ? ' (replaced the previous file; Dropbox keeps the old version)' : '') . '.');
        } catch (Throwable $e) {
            iti_flash_set('error', 'Document NOT saved in Dropbox: ' . $e->getMessage());
        }
        iti_redirect("program_edit.php?id={$id}&tab={$tab}");
    }
    if ($sub === 'cancel_program') {
        $db->prepare("UPDATE iti_programs SET status='cancelled', is_published=0 WHERE id=?")->execute([$id]);
        iti_flash_set('success','Program cancelled.');
        iti_redirect("programs.php?type={$program['program_type']}");
    }
    if ($sub === 'hard_delete_program') {
        $chk = $db->prepare("SELECT status FROM iti_programs WHERE id=?");
        $chk->execute([$id]);
        $row = $chk->fetch();
        if ($row && $row['status'] === 'cancelled') {
            $db->prepare("DELETE FROM iti_programs WHERE id=?")->execute([$id]);
            iti_flash_set('success','Program permanently deleted.');
            iti_redirect("programs.php?type={$program['program_type']}");
        } else {
            iti_flash_set('error','Only cancelled programs can be permanently deleted.');
            iti_redirect("program_edit.php?id={$id}&tab=info");
        }
    }
}

// ── Dati per la pagina ───────────────────────────────────────
$program  = iti_get_program($id); // ricarica dopo eventuali update
$days     = iti_get_program_days($id);
$prices   = iti_get_program_prices($id);
$inclusions = iti_get_program_inclusions($id);
$terms    = iti_get_terms();

// Per-program T&C override (program_id = this program), if any
$terms_override = null;
try {
    $sto = $db->prepare('SELECT * FROM iti_terms_conditions WHERE program_id = ? LIMIT 1');
    $sto->execute([$id]);
    $terms_override = $sto->fetch() ?: null;
} catch (Exception $e) {}

// Quale tab / giorno
$active_tab = $_GET['tab']  ?? 'days';
$active_day = (int)($_GET['day'] ?? ($days[0]['id'] ?? 0));

// Dati per dropdown
$lodges_grouped  = iti_lodges_grouped();
$destinations_list = iti_get_destinations();
$transfer_map    = iti_transfer_routes_map();
$flight_map      = iti_flight_routes_map();
// Transfer list of the day editor: catalogue routes labelled in the programme language (iti_transfer_service.php).
$tr_lang = in_array($program['display_language'] ?? '', ITI_LANGS, true) ? $program['display_language'] : 'it';
// Texts of a client program still missing in its language (they print in another one): notice + "Translate missing texts".
$tr_missing = 0;
if ($program['program_type'] === 'personal') {
    require_once __DIR__ . '/includes/iti_translate.php';
    $tr_missing = iti_translate_missing($id, $tr_lang);
}

/** "Own arr." box of a transfer / flight row: a hidden <name> (0|1) kept on the same row index as the other arrays. */
function iti_oa_toggle(string $name, bool $on): string {
    return '<label class="oa-tog" title="Own arrangement: booked by the clients. Printed as &quot;own arrangement, not included — our services resume on arrival&quot;; no voucher."'
         . ' style="display:inline-flex;align-items:center;gap:4px;font-size:.72rem;color:var(--grey-dk);white-space:nowrap;cursor:pointer;">'
         . '<input type="checkbox"' . ($on ? ' checked' : '') . ' onchange="this.nextElementSibling.value=this.checked?\'1\':\'0\'" style="accent-color:var(--red);">'
         . '<input type="hidden" name="' . h($name) . '" value="' . ($on ? '1' : '0') . '">Own arr.</label>';
}
$tr_route_opts = [];
foreach (iti_tr_routes_list($db) as $_r) {
    $_lab = $_r['labels'][$tr_lang] ?: ($_r['from_name'] . ' – ' . $_r['to_name']);
    $tr_route_opts[] = ['id' => (string)$_r['id'], 'label' => $_lab, 'group' => 'Transfer list'];
    if (iti_tr_is_park_route($db, iti_tr_routes($db)[$_r['id']])) {
        $_g = iti_tr_label($db, $_r['id'], $tr_lang, true)['text'];
        if ($_g !== '') $tr_route_opts[] = ['id' => $_r['id'] . ':g', 'label' => $_g, 'group' => 'Transfer list — with a game drive on the way'];
    }
}
// Distinct airline operators from flight routes for combo suggestions
$airline_opts = [];
try {
    // Try iti_airlines table first (preferred)
    $ao = db()->query("SELECT name FROM iti_airlines WHERE is_active=1 ORDER BY type, name");
    foreach ($ao->fetchAll() as $_r) $airline_opts[] = ['id'=>$_r['name'], 'label'=>$_r['name'], 'group'=>'Airlines'];
} catch (Exception $e) {
    // Fallback: distinct operators from flight routes
    try {
        $ao = db()->query("SELECT DISTINCT operator FROM iti_flight_routes WHERE operator IS NOT NULL AND operator <> '' ORDER BY operator");
        foreach ($ao->fetchAll() as $_r) $airline_opts[] = ['id'=>'', 'label'=>$_r['operator'], 'group'=>'Known operators'];
    } catch (Exception $e2) {}
}
$activities_list = iti_get_activities();

// Attività, voli e transfer del giorno corrente
// Load data for ALL days (for sequential scroll view)
$all_days_data = [];
foreach ($days as $_day) {
    $all_days_data[(int)$_day['id']] = [
        'day'       => $_day,
        'acts'      => iti_get_day_activities((int)$_day['id']),
        'flights'   => iti_get_day_flights((int)$_day['id']),
        'transfers' => iti_get_day_transfers((int)$_day['id']),
    ];
}
// Keep legacy vars for any remaining references
$current_day_data  = $days[0] ?? null;
$current_acts      = $all_days_data[(int)($days[0]['id'] ?? 0)]['acts']      ?? [];
$current_flights   = $all_days_data[(int)($days[0]['id'] ?? 0)]['flights']   ?? [];
$current_transfers = $all_days_data[(int)($days[0]['id'] ?? 0)]['transfers'] ?? [];

$is_personal = ($program['program_type'] ?? '') === 'personal';
$public_url = iti_public_url($program);   // personal: always on (token made on first use), no Publish step; sample: once published
$agency_url = iti_agency_url($program);   // personal only: the same page without prices, T&C and office contacts
$client_tip = 'Direct clients only: shows our price. For agencies use the agency link.';
$agency_tip = 'For the agency to forward to its client: no prices, no T&C, emergency contact only.';

// Room field suggestions: rooms already typed in this programme, the Calc's room line (final
// programme), then the usual room types in the programme's language.
$room_suggestions = [];
foreach ($days as $_d) if (trim((string)($_d['room_type'] ?? '')) !== '') $room_suggestions[] = trim($_d['room_type']);
try {
    $_rc = $db->prepare('SELECT room_config FROM iti_program_booking WHERE program_id = ?');
    $_rc->execute([$id]);
    if (($_v = trim((string)$_rc->fetchColumn())) !== '') $room_suggestions[] = $_v;
} catch (\PDOException $e) { /* no booking table yet */ }
$_rooms = [
    'en' => ['Double Room', 'Twin Room', 'Single Room', 'Triple Room', 'Family Room', 'Suite'],
    'it' => ['Camera matrimoniale', 'Camera doppia (letti separati)', 'Camera singola', 'Camera tripla', 'Camera familiare', 'Suite'],
    'fr' => ['Chambre double', 'Chambre twin', 'Chambre individuelle', 'Chambre triple', 'Chambre familiale', 'Suite'],
    'es' => ['Habitación doble', 'Habitación twin', 'Habitación individual', 'Habitación triple', 'Habitación familiar', 'Suite'],
    'de' => ['Doppelzimmer', 'Zweibettzimmer', 'Einzelzimmer', 'Dreibettzimmer', 'Familienzimmer', 'Suite'],
];
$room_suggestions = array_values(array_unique(array_merge($room_suggestions, $_rooms[$program['display_language'] ?? 'en'] ?? $_rooms['en'])));
// Room categories of each lodge (Lodges page), offered in the day's Room category for the chosen lodge.
$room_cat_map = [];
foreach ($lodges_grouped as $_ls) foreach ($_ls as $_l) if ($_rc = iti_room_categories_list($_l['room_categories'] ?? '')) $room_cat_map[(int)$_l['id']] = $_rc;
// A personal programme is for one client in one language: only that language is shown
// (the other languages are posted back unchanged in hidden fields).
$one_lang   = $program['program_type'] === 'personal' && in_array($program['display_language'] ?? '', ITI_LANGS, true) ? $program['display_language'] : null;
$edit_langs = $one_lang ? [$one_lang] : ITI_LANGS;
$inc_langs  = $one_lang ? [$one_lang] : ['en', 'it'];

$page_title = 'Edit: ' . $program['title_en'] . ' — ITI Builder';
$extra_css = iti_extra_css();
include __DIR__ . '/../../includes/layout_header.php';
?>

<style>
.day-nav { display:flex; gap:4px; flex-wrap:wrap; margin-bottom:20px; }
.day-btn { padding:6px 14px; border-radius:6px; font-size:.78rem; font-weight:700;
           text-decoration:none; border:1.5px solid var(--grey-lt); background:var(--white); color:var(--grey-dk);
           transition:all .15s; }
.day-btn:hover  { border-color:var(--grey-mid); }
.day-btn.active { background:var(--red); border-color:var(--red); color:var(--white); }
.day-btn.filled { border-color:var(--green); color:var(--green); }
.day-btn.active.filled { background:var(--green); border-color:var(--green); color:var(--white); }
.iti-tabs { display:flex; gap:0; border-bottom:2px solid var(--grey-lt); margin-bottom:24px; }
.iti-tab  { padding:10px 20px; font-size:.8rem; font-weight:700; text-decoration:none; color:var(--grey-mid);
            border-bottom:2px solid transparent; margin-bottom:-2px; transition:color .15s; }
.iti-tab.active { color:var(--red); border-bottom-color:var(--red); }
.meal-check { display:inline-flex; align-items:center; gap:6px; font-size:.82rem; font-weight:600; cursor:pointer; }
.act-row { display:flex; align-items:center; gap:10px; padding:10px 14px;
           border-radius:8px; background:var(--off-white); margin-bottom:8px; }
.act-row .act-info { flex:1; }
.lang-tabs { display:flex; gap:0; border-bottom:1px solid var(--grey-lt); margin-bottom:12px; }
.lang-tab  { padding:6px 14px; font-size:.75rem; font-weight:700; cursor:pointer;
             border-bottom:2px solid transparent; margin-bottom:-1px; color:var(--grey-mid); }
.lang-tab.active { color:var(--red); border-bottom-color:var(--red); }
.lang-panel { display:none; }
.lang-panel.active { display:block; }
.iti-combo { position:relative; max-width:480px; }
.iti-combo-inner { display:flex; border:1.5px solid var(--grey-lt); border-radius:6px; background:#fff; overflow:hidden; }
.iti-combo-inner:focus-within { border-color:var(--red); }
.iti-combo-text { flex:1; border:none; outline:none; padding:8px 10px; font-size:.85rem; background:transparent; color:var(--black,#1a1a1a); font-family:inherit; }
.iti-combo-text::placeholder { color:var(--grey-mid); }
.iti-combo-arrow { border:none; background:var(--off-white,#f7f6f3); padding:0 10px; cursor:pointer; font-size:.75rem; color:var(--grey-mid); border-left:1px solid var(--grey-lt); }
.iti-combo-arrow:hover { background:var(--grey-lt); }
.iti-combo-drop { display:none; position:absolute; left:0; right:0; top:calc(100% + 2px); background:#fff; border:1.5px solid var(--grey-lt); border-radius:6px; z-index:200; max-height:220px; overflow-y:auto; box-shadow:0 4px 12px rgba(0,0,0,.08); }
.iti-combo-drop.open { display:block; }
.iti-combo-group { font-size:.65rem; font-weight:700; text-transform:uppercase; letter-spacing:.08em; color:var(--grey-mid); padding:7px 12px 3px; }
.iti-combo-opt { padding:7px 14px; font-size:.83rem; cursor:pointer; color:var(--grey-dk,#333); }
.iti-combo-opt:hover, .iti-combo-opt.focused { background:var(--red-lt,#fdf0f0); color:var(--red); }
.iti-combo-opt.custom-hint { color:var(--amber,#b87c00); font-style:italic; }
</style>

<main>
<?php iti_nav('Edit Program', [
    ['label' => ($program['program_type']==='sample'?'Samples':'Personal'), 'url' => ITI_MODULE_URL.'/programs.php?type='.$program['program_type']],
]); ?>
<?php iti_flash_render(); ?>
<?php if ($sampleLocked): ?>
<div class="form-card" style="border-left:4px solid #f0ad00;margin-bottom:16px;font-size:.85rem;">
  🔒 Sample — read only: every client program is built from it, so only Roberto changes it. Saving here does nothing.
  To change one trip, use “Duplicate as Personal” in Programs or build it from the booking's Calc.
</div>
<?php endif; ?>

<!-- Page header -->
<div class="page-header" style="margin-bottom:16px;">
  <div>
    <h2><?= h(($one_lang && trim((string)($program['title_' . $one_lang] ?? '')) !== '') ? $program['title_' . $one_lang] : $program['title_en']) ?> <a href="#prog-details-wrap" onclick="editProgTitle();return false;" title="Edit title" style="font-size:.75rem;font-weight:400;color:var(--grey-mid);text-decoration:none;vertical-align:middle;">✏️</a></h2>
    <div class="sub">
      <?= $program['program_type']==='sample'?'Sample':'Personal' ?>
      &nbsp;·&nbsp; <?= iti_duration_label((int)$program['duration_days']) ?>
      <?php if ($program['program_type'] === 'personal'): ?>
      &nbsp;·&nbsp; <?= $program['pax_adults'] ?>A<?= !empty($program['pax_teens'])?'+'.$program['pax_teens'].'T':'' ?><?= $program['pax_children']?'+'.$program['pax_children'].'C':'' ?>
      <?php endif; ?>
      &nbsp;·&nbsp; <span class="badge <?= ITI_PROGRAM_STATUS_BADGE[$program['status']] ?? '' ?>"><?= h($program['status']) ?></span>
      <?php if (!empty($program['ref_number'])): ?>
      &nbsp;·&nbsp; <span style="font-family:monospace;font-size:.8rem;font-weight:700;color:var(--grey-dk);"><?= h($program['ref_number']) ?></span>
      <?php endif; ?>
      <?php if ($program['flights_included']): ?>&nbsp;·&nbsp; ✈️ Flights included<?php else: ?>&nbsp;·&nbsp; <span style="color:var(--amber);">✈️ Flights extra</span><?php endif; ?>
    </div>
  </div>
  <div class="gap-8">
    <?php if ($active_tab === 'days'): ?>
    <button type="button" id="btn-save-current" onclick="saveCurrentDay()" class="btn btn-red btn-sm">💾 Save</button>
    <?php endif; ?>
    <a href="program_doc.php?id=<?= $id ?>" class="btn btn-outline btn-sm" target="_blank" title="The program as the client sees it">👁 Preview</a>
    <?php if ($public_url !== ''): ?>
    <a href="<?= h($public_url) ?>" target="_blank" class="btn btn-green btn-sm"<?= $is_personal ? ' title="' . h($client_tip) . '"' : '' ?>>🔗 <?= $is_personal ? 'Client link (with prices)' : 'Public Link' ?></a>
    <button type="button" class="btn btn-outline btn-sm" onclick="navigator.clipboard.writeText(<?= h(json_encode($public_url)) ?>).then(()=>{this.textContent='✔ Copiato'})">📋 Copy link</button>
    <?php endif; ?>
    <?php if ($agency_url !== ''): ?>
    <a href="<?= h($agency_url) ?>" target="_blank" class="btn btn-green btn-sm" title="<?= h($agency_tip) ?>">🔗 Agency link (no prices)</a>
    <button type="button" class="btn btn-outline btn-sm" title="<?= h($agency_tip) ?>" onclick="navigator.clipboard.writeText(<?= h(json_encode($agency_url)) ?>).then(()=>{this.textContent='✔ Copiato'})">📋 Copy agency link</button>
    <?php endif; ?>
    <?php if ($is_personal): /* no Publish / Unpublish: the link is always on until the program is cancelled */ ?>
    <?php elseif ($program['is_published']): ?>
    <form method="POST" action="program_edit.php?id=<?= $id ?>" style="display:inline;">
      <input type="hidden" name="_sub" value="unpublish">
      <button class="btn btn-outline btn-sm">Unpublish</button>
    </form>
    <?php else: ?>
    <form method="POST" action="program_edit.php?id=<?= $id ?>" style="display:inline;">
      <input type="hidden" name="_sub" value="publish">
      <button class="btn btn-red btn-sm">🚀 Publish</button>
    </form>
    <?php endif; ?>
    <?php if ($is_personal && (int)($program['lead_request_id'] ?? 0) > 0 && $program['status'] !== 'cancelled'):
        require_once __DIR__ . '/includes/iti_terms.php';
        $saveFmt = iti_terms_variant_for_request($db, (int)$program['lead_request_id']) === 'direct' ? 'PDF' : 'Word';
        $saveRef = trim((string)($program['ref_number'] ?? '')); ?>
    <form method="POST" action="program_edit.php?id=<?= $id ?>" style="display:inline;"
          <?= $active_tab === 'days' ? 'onsubmit="return itiSaveDbxOk()"' : '' ?>>
      <input type="hidden" name="_sub" value="save_dropbox">
      <input type="hidden" name="tab" value="<?= h($active_tab) ?>">
      <button class="btn btn-green btn-sm" <?= $saveRef === '' ? 'disabled' : '' ?>
              title="<?= $saveRef === '' ? 'Set the Ref. Number in Program Details first (it is the file name)'
                       : h('Saves this program as it is now in the booking folder as ' . $saveRef . '.' . ($saveFmt === 'PDF' ? 'pdf' : 'docx') . ' (replaces the previous one; Dropbox keeps the old version). The download buttons name the file after the title.') ?>">💾 Save <?= $saveFmt ?> to Dropbox</button>
    </form>
    <?php endif; ?>
    <a href="export_mag_word.php?id=<?= $id ?>" class="btn btn-outline btn-sm">⬇ Word</a>
    <a href="export_mag_word.php?id=<?= $id ?>&format=pdf" class="btn btn-outline btn-sm">📕 PDF</a>
    <a href="export_mag_word.php?id=<?= $id ?>&format=pdf&no_prices=1" class="btn btn-outline btn-sm" title="Same program without the price-per-person table (inclusions, exclusions and terms stay)">📕 PDF senza prezzi</a>
    <a href="export_mag_word.php?id=<?= $id ?>&no_prices=1" class="btn btn-outline btn-sm" title="Same program as Word without the price-per-person table (inclusions, exclusions and terms stay)">⬇ Word senza prezzi</a>
    <a href="export_mag_word.php?id=<?= $id ?>&format=pdf&neutral=1" class="btn btn-outline btn-sm" title="PDF the agency can send to its own client: no prices, no Savannah logo, footer, contacts or T&amp;C, Savannah names and links taken out of the texts. Inclusions / exclusions stay. File named after the title.">📄 PDF neutro (cliente agenzia)</a>
    <?php if (($program['program_type'] ?? '') === 'personal'): ?>
    <a href="export_mag_word.php?id=<?= $id ?>&format=guide_docx" class="btn btn-outline btn-sm" title="Word for the safari guide, editable: safari days only (no Zanzibar / beach), arrival flight, transfers and accommodation, no photos / intro / prices">🧭 Guide Word</a>
    <a href="vouchers.php?program_id=<?= $id ?>" class="btn btn-outline btn-sm" title="Accommodation, flight and transfer vouchers of this program (PDF, English) — needs the start date">🎟 Vouchers</a>
    <?php endif; ?>
    <?php if ($program['status'] !== 'cancelled'): ?>
    <form method="POST" action="program_edit.php?id=<?= $id ?>" style="display:inline;"
          onsubmit="return confirm('Cancel this program?')">
      <input type="hidden" name="_sub" value="cancel_program">
      <button class="btn btn-danger btn-sm" style="color:#fff;">🗑 Cancel</button>
    </form>
    <?php else: ?>
    <form method="POST" action="program_edit.php?id=<?= $id ?>" style="display:inline;"
          onsubmit="return confirm('PERMANENTLY delete this program? This cannot be undone.')">
      <input type="hidden" name="_sub" value="hard_delete_program">
      <button class="btn btn-danger btn-sm" style="background:#7b1010;border-color:#7b1010;color:#fff;">🗑 Delete permanently</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<?php iti_ai_panel('program'); ?>

<?php if ($tr_missing): ?>
<div class="form-card" id="tr-missing-card" style="margin-bottom:16px;border-left:4px solid var(--red);display:flex;gap:12px;align-items:center;flex-wrap:wrap;">
  <span style="flex:1;min-width:240px;font-size:.88rem;">
    <b><?= $tr_missing ?> text<?= $tr_missing > 1 ? 's' : '' ?> not in <?= h(ITI_LANG_LABELS[$tr_lang] ?? strtoupper($tr_lang)) ?></b> —
    the sample does not have them in this language, so the documents show them in another one.
  </span>
  <form method="POST" action="program_edit.php?id=<?= $id ?>&tab=info" style="margin:0;"
        onsubmit="var b=this.querySelector('button');b.disabled=true;b.textContent='Translating… (up to a minute)';">
    <input type="hidden" name="_sub" value="translate_missing">
    <button type="submit" class="btn btn-red btn-sm">Translate missing texts</button>
  </form>
</div>
<?php endif; ?>

<!-- Main tabs -->
<!-- ── Program Details collapsible panel ── -->
<div id="prog-details-wrap" style="margin-bottom:16px;border:1.5px solid var(--grey-lt);border-radius:10px;background:var(--white);overflow:hidden;">
  <button type="button" onclick="toggleProgDetails()"
          style="width:100%;display:flex;align-items:center;justify-content:space-between;
                 padding:12px 18px;border:none;background:none;cursor:pointer;text-align:left;">
    <span style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.1em;color:var(--grey-mid);">⚙️ Program Details</span>
    <span id="prog-details-arrow" style="font-size:.75rem;color:var(--grey-mid);">▼</span>
  </button>
  <div id="prog-details-body" style="display:none;padding:0 18px 18px;border-top:1px solid var(--grey-lt);">
  <form method="POST" action="program_edit.php?id=<?= $id ?>&tab=<?= h($active_tab) ?>" id="prog-details-form">
  <input type="hidden" name="_sub" value="header">

    <div class="form-section-title" style="margin-top:16px;font-size:.75rem;">✏️ Title &amp; Subtitle</div>
    <div class="form-grid" style="margin-bottom:8px;">
      <?php foreach (ITI_LANGS as $lang): ?>
      <?php if (!in_array($lang, $edit_langs, true)): ?><input type="hidden" name="title_<?= $lang ?>" value="<?= h($program["title_{$lang}"] ?? '') ?>"><?php continue; endif; ?>
      <div class="form-group">
        <label><?= ITI_LANG_LABELS[$lang] ?><?= $lang==='en'?' <span style="color:var(--red)">*</span>':'' ?></label>
        <input type="text" name="title_<?= $lang ?>" maxlength="200"
               value="<?= h($program["title_{$lang}"] ?? '') ?>"
               <?= $lang==='en'?'style="font-weight:600;"':'' ?>>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="form-grid" style="margin-bottom:16px;">
      <?php foreach (ITI_LANGS as $lang): ?>
      <?php if (!in_array($lang, $edit_langs, true)): ?><input type="hidden" name="subtitle_<?= $lang ?>" value="<?= h($program["subtitle_{$lang}"] ?? '') ?>"><?php continue; endif; ?>
      <div class="form-group">
        <label style="color:var(--grey-mid);"><?= ITI_LANG_LABELS[$lang] ?> subtitle</label>
        <input type="text" name="subtitle_<?= $lang ?>" maxlength="255"
               value="<?= h($program["subtitle_{$lang}"] ?? '') ?>">
      </div>
      <?php endforeach; ?>
    </div>

    <div class="form-section-title">Program Settings</div>
    <div class="form-grid">
      <div class="form-group">
        <label>Ref. Number</label>
        <input type="text" name="ref_number" maxlength="120"
               placeholder="e.g. 01_Name(Agency-Agent)_PumbaSafari"
               title="Name of the programme Word in the booking folder (no extension) — also the file name of the Word / PDF saved there"
               value="<?= h($program['ref_number'] ?? '') ?>">
      </div>
      <?php $lead = iti_get_lead_request((int)($program['lead_request_id'] ?? 0)); ?>
      <div class="form-group">
        <label>Hub Request</label>
        <input type="text" name="lead_request_id" id="lead-req-input" list="lead-req-list" autocomplete="off"
               placeholder="Request # or customer name"
               value="<?= $lead ? (int)$lead['id'] : '' ?>">
        <datalist id="lead-req-list"></datalist>
        <span class="form-hint" id="lead-req-hint">
          <?php if ($lead): ?>
            <a href="<?= h(BASE_URL) ?>/modules/leads/request_view.php?id=<?= (int)$lead['id'] ?>" target="_blank">#<?= (int)$lead['id'] ?> <?= h($lead['customer_name']) ?></a>
          <?php else: ?>Not linked<?php endif; ?>
        </span>
      </div>
      <div class="form-group">
        <label>Start Date</label>
        <input type="date" name="start_date" value="<?= h($program['start_date'] ?? '') ?>">
        <span class="form-hint">End date calculated automatically</span>
        <?php if (array_key_exists('dates_indicative', $program)): ?>
        <input type="hidden" name="dates_indicative" value="0">
        <label class="check-label" style="margin-top:8px;"><input type="checkbox" name="dates_indicative" value="1" <?= (int)$program['dates_indicative'] === 1 ? 'checked' : '' ?>> Indicative dates</label>
        <span class="form-hint">Documents show the period marked "indicative dates", with no date day by day.</span>
        <?php endif; ?>
      </div>
      <div class="form-group">
        <label>Status</label>
        <select name="status"><?= iti_options(ITI_PROGRAM_STATUSES, $program['status']) ?></select>
      </div>
      <div class="form-group">
        <label>Display Language</label>
        <select name="display_language"><?= iti_options(ITI_LANG_LABELS, $program['display_language']) ?></select>
      </div>
      <div class="form-group">
        <label>Display Currency</label>
        <select name="display_currency">
          <option value="USD" <?= $program['display_currency']==='USD'?'selected':'' ?>>USD — $</option>
          <option value="EUR" <?= $program['display_currency']==='EUR'?'selected':'' ?>>EUR — €</option>
        </select>
      </div>
      <?php if (array_key_exists('safari_type', $program)): ?>
      <div class="form-group">
        <label>Safari Type</label>
        <select name="safari_type">
          <option value="private" <?= iti_safari_type($program)==='private'?'selected':'' ?>>Private safari</option>
          <option value="group" <?= iti_safari_type($program)==='group'?'selected':'' ?>>Group safari (shared jeep)</option>
          <option value="beach" <?= iti_safari_type($program)==='beach'?'selected':'' ?>>Beach stay (no safari)</option>
          <option value="trekking" <?= iti_safari_type($program)==='trekking'?'selected':'' ?>>Trekking (Kilimanjaro / Meru)</option>
        </select>
        <span class="form-hint">Cover and facts line of the program: "Safari privato…", "Safari di gruppo…" or "Trekking privato…". To / from Trekking also switches the tip note and the tips line of "not included" (safari guide ↔ trekking crew).</span>
      </div>
      <?php endif; ?>
      <?php if (array_key_exists('cover_photo', $program)):
          // Photos of the program's destinations and lodges (days' destination, lodge, lodge area), in day order.
          $coverOpts = []; $coverSeen = [];
          $cvDays = iti_get_days($id);
          $cvDest = []; $cvLodge = [];
          foreach ($cvDays as $cd) {
              if (!empty($cd['destination_id'])) $cvDest[(int)$cd['destination_id']] = true;
              if (!empty($cd['end_lodge_id'])) $cvLodge[(int)$cd['end_lodge_id']] = true;
          }
          if ($cvLodge) {
              foreach ($db->query('SELECT id, name, photos, destination_id FROM iti_lodges WHERE id IN (' . implode(',', array_keys($cvLodge)) . ')')->fetchAll() as $lr) {
                  if (!empty($lr['destination_id'])) $cvDest[(int)$lr['destination_id']] = true;
                  foreach (iti_photos_decode($lr['photos'] ?? null) as $k => $u) $coverOpts[] = [$u, $lr['name'] . ' · photo ' . ($k + 1)];
              }
          }
          if ($cvDest) {
              $destOpts = [];
              foreach ($db->query('SELECT * FROM iti_destinations WHERE id IN (' . implode(',', array_keys($cvDest)) . ')')->fetchAll() as $dr) {
                  foreach (iti_dest_photos($dr) as $k => $u) $destOpts[] = [$u, $dr['name_en'] . ' · photo ' . ($k + 1)];
              }
              $coverOpts = array_merge($destOpts, $coverOpts);   // destinations first
          }
          $curCover = (string)($program['cover_photo'] ?? '');
      ?>
      <div class="form-group">
        <label>Cover photo</label>
        <select name="cover_photo" id="cover-photo-sel" onchange="var i=document.getElementById('cover-photo-prev');if(this.value){i.src=this.value;i.style.display='block';}else{i.style.display='none';}">
          <option value="">Automatic (park of most days, else place of most nights)</option>
          <?php foreach ($coverOpts as $o): if (isset($coverSeen[$o[0]])) continue; $coverSeen[$o[0]] = true; ?>
            <option value="<?= h($o[0]) ?>" <?= $curCover === $o[0] ? 'selected' : '' ?>><?= h($o[1]) ?></option>
          <?php endforeach; ?>
          <?php if ($curCover !== '' && !isset($coverSeen[$curCover])): ?><option value="<?= h($curCover) ?>" selected>Other: <?= h(basename(parse_url($curCover, PHP_URL_PATH) ?: $curCover)) ?></option><?php endif; ?>
        </select>
        <img id="cover-photo-prev" src="<?= h($curCover) ?>" alt="" style="<?= $curCover === '' ? 'display:none;' : '' ?>margin-top:6px;max-width:220px;max-height:120px;border-radius:4px;object-fit:cover;">
        <span class="form-hint">Cover of the web page, PDF and Word. Copied to the programs made from this one.</span>
      </div>
      <?php endif; ?>
      <?php if (array_key_exists('show_tip_note', $program)):
          $tipDay = iti_doc_last_safari_day($db, iti_get_days($id)); ?>
      <div class="form-group">
        <label>Tip note</label>
        <input type="hidden" name="show_tip_note" value="0">
        <label class="check-label" style="margin-top:8px;"><input type="checkbox" name="show_tip_note" value="1" <?= (int)$program['show_tip_note'] === 1 ? 'checked' : '' ?>> Show tip note</label>
        <span class="form-hint"><?= $tipDay !== null ? 'On day ' . $tipDay . ' (last safari day)' : 'No safari day in this program: no note' ?> of the web page, PDF and Word — not the guide sheet. Text: ITI Settings → Tip note.</span>
      </div>
      <?php endif; ?>
      <div class="form-group">
        <label>Terms &amp; Conditions</label>
        <select name="terms_id" <?= $terms_override ? 'disabled' : '' ?>>
          <option value="">— None —</option>
          <?php foreach ($terms as $t): ?>
          <option value="<?= $t['id'] ?>" <?= (int)($program['terms_id']??0)===$t['id']?'selected':'' ?>><?= h($t['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <?php if ($terms_override): ?>
          <div style="font-size:.72rem;color:var(--grey-mid);margin-top:4px;">
            This program uses <strong>dedicated T&amp;C</strong> — the standard selection is overridden.
          </div>
        <?php endif; ?>
      </div>
      <?php ob_start();   // dedicated T&C editors: printed after the box and quill.min.js (they did not start when run here, 30 Nov 2026) ?>
      <script>
      (function(){
        if (typeof Quill === 'undefined' || !document.getElementById('ovr_quill_en')) return;
        var tabs  = document.querySelectorAll('.ovr-lang-tab');
        var panes = document.querySelectorAll('.ovr-lang-pane');
        for (var i=0;i<tabs.length;i++){
          tabs[i].addEventListener('click', function(){
            var lang = this.getAttribute('data-lang');
            for (var j=0;j<tabs.length;j++){ tabs[j].style.background='#f0f0ef'; tabs[j].style.color='#333'; }
            this.style.background='var(--grey-dk)'; this.style.color='#fff';
            for (var k=0;k<panes.length;k++){
              panes[k].style.display = (panes[k].getAttribute('data-lang')===lang) ? 'block' : 'none';
            }
          });
        }

        // One Quill editor per language
        var LANGS = ['en','it','fr','es','de'];
        var editors = {};
        var toolbar = [
          ['bold','italic','underline'],
          [{'list':'ordered'},{'list':'bullet'}],
          ['link','clean'],
          [{'color':[]},{'background':[]}],
          [{'align':[]}]
        ];
        for (var n=0;n<LANGS.length;n++){
          var code = LANGS[n];
          editors[code] = new Quill('#ovr_quill_'+code, { theme:'snow', modules:{ toolbar: toolbar } });
        }

        // Sync editors into hidden textareas before submit
        var ovrForm = document.getElementById('ovr-form');
        if (ovrForm){
          ovrForm.addEventListener('submit', function(){
            for (var n=0;n<LANGS.length;n++){
              var code = LANGS[n];
              var html = editors[code].root.innerHTML;
              if (html === '<p><br></p>') html = '';
              document.getElementById('ovr_ta_'+code).value = html;
            }
          });
        }

        // Pre-fill from a standard version via embedded map
        var prefill = document.getElementById('ovr-prefill');
        var TERMS = <?php
            $map = [];
            foreach ($terms as $t) {
                $map[$t['id']] = [
                    'en'=>$t['content_en']??'', 'it'=>$t['content_it']??'',
                    'fr'=>$t['content_fr']??'', 'es'=>$t['content_es']??'', 'de'=>$t['content_de']??'',
                ];
            }
            echo json_encode($map, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP);
        ?>;
        if (prefill){
          prefill.addEventListener('change', function(){
            var t = TERMS[this.value];
            if (!t) return;
            for (var i=0;i<LANGS.length;i++){
              var code = LANGS[i];
              var ed = editors[code];
              // Only fill if the editor is currently empty
              var cur = ed.root.innerHTML;
              if (cur === '' || cur === '<p><br></p>'){
                ed.root.innerHTML = '';
                if (t[code]) ed.clipboard.dangerouslyPasteHTML(0, t[code]);
              }
            }
          });
        }
      })();
      </script>
      <?php $ovrScript = ob_get_clean(); ?>
      <?php if ($program['program_type'] === 'personal'): ?>
      <div class="form-group">
        <label>Adults <span style="font-weight:400;color:var(--grey-mid);">(pax)</span></label>
        <input type="number" name="pax_adults" min="1" value="<?= (int)$program['pax_adults'] ?>">
      </div>
      <div class="form-group">
        <label>Teenagers <span style="font-weight:400;color:var(--grey-mid);">(under 16)</span></label>
        <input type="number" name="pax_teens" min="0" value="<?= (int)($program['pax_teens'] ?? 0) ?>">
      </div>
      <div class="form-group">
        <label>Children <span style="font-weight:400;color:var(--grey-mid);">(under 12)</span></label>
        <input type="number" name="pax_children" min="0" value="<?= (int)$program['pax_children'] ?>">
      </div>
      <?php if (array_key_exists('pax_label_it', $program)):
          $paxLang = in_array($program['display_language'], ITI_PS_LANGS, true) ? $program['display_language'] : 'it'; ?>
      <div class="form-group" style="grid-column:span 2;">
        <label>Dicitura partecipanti <span style="font-weight:400;color:var(--grey-mid);">(<?= strtoupper($paxLang) ?>)</span></label>
        <input type="text" name="pax_label_<?= $paxLang ?>" maxlength="200" value="<?= h($program['pax_label_' . $paxLang] ?? '') ?>" placeholder="da 4 a 6 partecipanti + 1 accompagnatore">
        <span class="form-hint">Replaces the number of participants on the cover, recap, web page, PDF, Word and guide. Empty = the number of participants.</span>
        <details style="margin-top:6px;">
          <summary style="cursor:pointer;font-size:.8rem;color:var(--grey-mid);">Other languages</summary>
          <?php foreach (array_diff(ITI_PS_LANGS, [$paxLang]) as $l): ?>
          <label style="margin-top:8px;"><?= strtoupper($l) ?></label>
          <input type="text" name="pax_label_<?= $l ?>" maxlength="200" value="<?= h($program['pax_label_' . $l] ?? '') ?>">
          <?php endforeach; ?>
        </details>
      </div>
      <?php endif; ?>
      <?php else: ?>
      <input type="hidden" name="pax_adults"   value="<?= (int)$program['pax_adults'] ?>">
      <input type="hidden" name="pax_teens"    value="<?= (int)($program['pax_teens'] ?? 0) ?>">
      <input type="hidden" name="pax_children" value="<?= (int)$program['pax_children'] ?>">
      <?php endif; ?>
      <div class="form-group" style="flex-direction:row;align-items:center;gap:10px;align-self:flex-end;">
        <input type="checkbox" name="flights_included" value="1" id="fi_panel"
               <?= $program['flights_included']?'checked':'' ?>
               style="width:16px;height:16px;accent-color:var(--red);">
        <label for="fi_panel" style="margin:0;text-transform:none;font-size:.85rem;">Flights included in price</label>
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" class="btn btn-red">💾 Save</button>
      <?php if ($public_url !== ''): ?>
      <div style="margin-left:auto;display:flex;flex-direction:column;align-items:flex-end;gap:8px;">
      <div style="display:flex;align-items:center;gap:8px;"<?= $is_personal ? ' title="' . h($client_tip) . '"' : '' ?>>
        <span style="font-size:.78rem;color:var(--green);font-weight:700;">🟢 <?= $is_personal ? 'Client link (with prices)' : 'Published' ?></span>
        <input type="text" readonly value="<?= h($public_url) ?>" onclick="this.select()" style="width:360px;font-size:.75rem;">
        <button type="button" class="btn btn-outline btn-sm" onclick="navigator.clipboard.writeText(<?= h(json_encode($public_url)) ?>).then(()=>{this.textContent='✔ Copiato'})">📋 Copy</button>
        <a href="<?= h($public_url) ?>" target="_blank" class="btn btn-green btn-sm"><?= $is_personal ? 'Open' : 'Open public link' ?></a>
      </div>
      <?php if ($agency_url !== ''): ?>
      <div style="display:flex;align-items:center;gap:8px;" title="<?= h($agency_tip) ?>">
        <span style="font-size:.78rem;color:var(--green);font-weight:700;">🟢 Agency link (no prices)</span>
        <input type="text" readonly value="<?= h($agency_url) ?>" onclick="this.select()" style="width:360px;font-size:.75rem;">
        <button type="button" class="btn btn-outline btn-sm" onclick="navigator.clipboard.writeText(<?= h(json_encode($agency_url)) ?>).then(()=>{this.textContent='✔ Copiato'})">📋 Copy</button>
        <a href="<?= h($agency_url) ?>" target="_blank" class="btn btn-green btn-sm">Open</a>
      </div>
      <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
  </form>
  <div style="margin-top:16px;">
      <div class="form-group" style="grid-column:1/-1;">
        <details <?= $terms_override ? 'open' : '' ?> style="border:1px solid var(--grey-lt);border-radius:8px;padding:0;">
          <summary style="cursor:pointer;padding:10px 14px;font-weight:600;font-size:.82rem;background:#f7f7f6;border-radius:8px;">
            📜 Dedicated T&amp;C for this program <?= $terms_override ? '— active' : '(optional override)' ?>
          </summary>
          <div style="padding:14px;">
            <p style="font-size:.76rem;color:var(--grey-mid);margin:0 0 10px;">
              Create T&amp;C that apply <strong>only to this program</strong>. This does not change the standard library.
              <?php if (!$terms_override): ?> Pre-fill from a standard version below if you wish, then edit.<?php endif; ?>
            </p>
            <form method="POST" action="program_edit.php?id=<?= $id ?>" id="ovr-form">
              <input type="hidden" name="_sub" value="terms_override">
              <input type="hidden" name="ovr_version" value="<?= h($terms_override['name'] ?? '') ?>">

              <?php if (!$terms_override): ?>
              <div class="form-group">
                <label>Pre-fill from standard version</label>
                <select id="ovr-prefill">
                  <option value="">— start blank —</option>
                  <?php foreach ($terms as $t): ?>
                  <option value="<?= $t['id'] ?>"><?= h($t['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <?php endif; ?>

              <div class="lang-tabs" style="display:flex;gap:4px;margin-bottom:8px;flex-wrap:wrap;">
                <?php $i=0; foreach (['en'=>'English','it'=>'Italiano','fr'=>'Français','es'=>'Español','de'=>'Deutsch'] as $code=>$name): ?>
                  <button type="button" class="ovr-lang-tab" data-lang="<?= $code ?>" style="padding:5px 12px;border-radius:6px;font-size:.74rem;font-weight:600;background:<?= $i===0?'var(--grey-dk);color:#fff':'#f0f0ef;color:#333' ?>;border:none;cursor:pointer;"><?= $name ?></button>
                <?php $i++; endforeach; ?>
              </div>
              <?php $i=0; foreach (['en','it','fr','es','de'] as $code): ?>
                <div class="ovr-lang-pane" data-lang="<?= $code ?>" style="display:<?= $i===0?'block':'none' ?>;">
                  <div class="ovr-quill" id="ovr_quill_<?= $code ?>" style="background:#fff;min-height:200px;"><?= $terms_override['content_'.$code] ?? '' ?></div>
                  <textarea name="ovr_text_<?= $code ?>" id="ovr_ta_<?= $code ?>" style="display:none;"></textarea>
                </div>
              <?php $i++; endforeach; ?>

              <div style="margin-top:12px;display:flex;gap:8px;">
                <button type="submit" class="btn btn-red btn-sm">💾 Save dedicated T&amp;C</button>
              </div>
            </form>
            <?php if ($terms_override): ?>
            <form method="POST" action="program_edit.php?id=<?= $id ?>" style="margin-top:8px;"
                  onsubmit="return confirm('Remove the dedicated T&C for this program? You can then pick a standard version.');">
              <input type="hidden" name="_sub" value="terms_override_remove">
              <button type="submit" style="background:none;border:none;color:var(--red);cursor:pointer;font-size:.76rem;text-decoration:underline;padding:0;">Remove dedicated T&amp;C</button>
            </form>
            <?php endif; ?>
          </div>
        </details>
      </div>
      <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/quill/1.3.7/quill.snow.css">
      <script src="https://cdnjs.cloudflare.com/ajax/libs/quill/1.3.7/quill.min.js"></script>
      <?= $ovrScript ?>
  </div>
  </div>
</div>

<nav class="iti-tabs">
  <a class="iti-tab <?= $active_tab==='days'?'active':'' ?>"       href="program_edit.php?id=<?= $id ?>&tab=days">📅 Days</a>
  <a class="iti-tab <?= $active_tab==='prices'?'active':'' ?>"     href="program_edit.php?id=<?= $id ?>&tab=prices">💰 Prices</a>
  <a class="iti-tab <?= $active_tab==='inclusions'?'active':'' ?>" href="program_edit.php?id=<?= $id ?>&tab=inclusions">✅ Inclusions</a>
</nav>

<?php if ($active_tab === 'days'): ?>
<!-- ═══════════ TAB DAYS ═══════════ -->
<div id="days-grid" style="display:grid;grid-template-columns:220px 1fr;gap:24px;align-items:start;position:relative;">

  <!-- Day navigator -->
  <div id="day-nav-panel" style="position:sticky;top:72px;max-height:calc(100vh - 90px);overflow-y:auto;overflow-x:hidden;padding-right:2px;">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px;">
      <div style="font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.1em;color:var(--grey-mid);">Days</div>
      <button type="button" id="nav-toggle-btn" onclick="toggleDayNav()"
              title="Collapse day list"
              style="border:none;background:none;cursor:pointer;font-size:.8rem;color:var(--grey-mid);
                     padding:2px 6px;border-radius:4px;line-height:1;">◀</button>
    </div>
    <?php
      $start_date = !empty($program['start_date']) ? new DateTime($program['start_date']) : null;
      $total_days = count($days);
      // Calculate total nights — safe fallback if OA columns not yet in DB
      $total_nights = 0;
      foreach ($days as $_d) {
          $oa_n = (int)(isset($_d['own_arrangement_nights']) ? $_d['own_arrangement_nights'] : 0);
          $total_nights += max(1, $oa_n ?: 1);
      }
      $total_nights = max(0, $total_nights - 1);
    ?>
    <?php if ($start_date): ?>
    <div class="nav-hide-when-collapsed" style="font-size:.72rem;color:var(--grey-mid);margin-bottom:10px;padding:6px 10px;background:var(--off-white);border-radius:6px;">
      📅 <?= $start_date->format('d M Y') ?><br>
      <?php $end = clone $start_date; $end->modify("+{$total_nights} days"); ?>
      → <?= $end->format('d M Y') ?><br>
      <strong><?= $total_days ?> days / <?= $total_nights ?> nights</strong>
    </div>
    <?php else: ?>
    <div class="nav-hide-when-collapsed" style="font-size:.72rem;color:var(--amber);margin-bottom:10px;">
      ⚠ Set start date in Settings
    </div>
    <?php endif; ?>
    <?php
      // Build a date map: day_id → actual calendar date
      $day_date_map = [];
      if ($start_date) {
          $cur_date = clone $start_date;
          foreach ($days as $_d) {
              $day_date_map[(int)$_d['id']] = clone $cur_date;
              $oa_n = (int)(isset($_d['own_arrangement_nights']) ? $_d['own_arrangement_nights'] : 0);
              $cur_date->modify('+'.max(1, $oa_n ?: 1).' days');
          }
      }
    ?>
    <div class="nav-hide-when-collapsed">
    <div id="day-sort-list" style="margin-bottom:4px;">
    <?php foreach ($days as $d_idx => $d): ?>
    <?php $has_lodge = !empty($d['start_lodge_id']) || !empty($d['end_lodge_id']); ?>
    <?php
      $d_is_oa = !empty($d['own_arrangement'] ?? 0);
      $d_oa_n  = (int)(isset($d['own_arrangement_nights']) ? $d['own_arrangement_nights'] : 0);
    ?>
    <div class="day-sort-item" data-id="<?= $d['id'] ?>" style="display:flex;gap:3px;align-items:stretch;margin-bottom:6px;cursor:default;">
      <div class="day-drag-handle" title="Drag to reorder"
           style="display:flex;align-items:center;padding:0 4px;color:var(--grey-mid);cursor:grab;font-size:.9rem;user-select:none;">⠿</div>
      <a href="#day-anchor-<?= $d['id'] ?>"
         class="day-btn<?= $has_lodge?' filled':'' ?>"
         id="day-nav-<?= $d['id'] ?>"
         onclick="scrollToDay(<?= $d['id'] ?>); return false;"
         style="flex:1;display:block;text-align:center;">
        Day <?= $d['day_number'] ?><?= ($d_is_oa && $d_oa_n > 1) ? '–'.($d['day_number']+$d_oa_n-1) : '' ?>
        <?php if ($d_is_oa): ?>
          <div style="font-size:.62rem;font-weight:700;color:#7A4F01;background:#fff8e1;border-radius:3px;padding:1px 4px;margin-top:2px;">🏨 OA ×<?= $d_oa_n ?>n</div>
        <?php elseif ($d['day_title_en']): ?>
          <div style="font-size:.68rem;font-weight:400;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= h(mb_substr($d['day_title_en'],0,20)) ?></div>
        <?php endif; ?>
        <?php if (isset($day_date_map[(int)$d['id']])): ?>
          <div style="font-size:.62rem;color:var(--grey-mid);margin-top:1px;"><?= $day_date_map[(int)$d['id']]->format('d M') ?></div>
        <?php endif; ?>
      </a>
      <form method="POST" action="program_edit.php?id=<?= $id ?>&tab=days" style="margin:0;"
            onsubmit="return confirm('Delete Day <?= $d['day_number'] ?>?')">
        <input type="hidden" name="_sub" value="delete_day">
        <input type="hidden" name="day_id" value="<?= $d['id'] ?>">
        <button title="Delete day" style="height:100%;padding:2px 6px;font-size:.65rem;border:1px solid var(--red-lt);border-radius:4px;background:var(--red-lt);color:var(--red-dk);cursor:pointer;">✕</button>
      </form>
    </div>
    <?php endforeach; ?>
    </div><!-- end day-sort-list -->
    <form method="POST" action="program_edit.php?id=<?= $id ?>&tab=days" style="margin-top:10px;">
      <input type="hidden" name="_sub" value="add_day">
      <button class="btn btn-red" style="width:100%;font-size:.75rem;">+ Add Day</button>
    </form>
    </div><!-- end nav-hide-when-collapsed -->
  </div><!-- end day-nav-panel -->

  <!-- Day editor — sequential scroll view -->
  <div id="days-scroll-container" style="max-height:calc(100vh - 120px);overflow-y:auto;overflow-x:hidden;padding-right:4px;">
  <?php foreach ($all_days_data as $_day_id => $_day_bundle):
    $current_day_data  = $_day_bundle['day'];
    $current_acts      = $_day_bundle['acts'];
    $current_flights   = $_day_bundle['flights'];
    $current_transfers = $_day_bundle['transfers'];
  ?>
  <div id="day-anchor-<?= $current_day_data['id'] ?>" class="day-editor-block" style="margin-bottom:32px;scroll-margin-top:80px;">
  <!-- Form for this day -->
  <form id="day-save-form-<?= $current_day_data['id'] ?>"
        method="POST"
        action="program_edit.php?id=<?= $id ?>&tab=days&day=<?= $current_day_data['id'] ?>">
    <input type="hidden" name="_sub"   value="day">
    <input type="hidden" name="day_id" value="<?= $current_day_data['id'] ?>">

    <div style="margin-bottom:16px;display:flex;align-items:center;gap:12px;">
      <div style="font-family:'Merriweather',serif;font-size:1rem;font-weight:700;">Day <?= $current_day_data['day_number'] ?></div>
      <?php if (!empty($current_day_data['day_title_en'])): ?>
      <div style="font-size:.85rem;color:var(--grey-mid);"><?= h($current_day_data['day_title_en']) ?></div>
      <?php endif; ?>
    </div>

    <!-- ── BLOCCHI SEQUENZIALI DEL GIORNO ── -->

    <?php
    // Prev day lodge per "inherited" starting point
    $prev_lodge_name = null;
    foreach ($days as $_d) {
        if ((int)$_d['day_number'] === (int)$current_day_data['day_number'] - 1) {
            $prev_lodge_name = !empty($_d['end_lodge_name']) ? $_d['end_lodge_name']
                             : (!empty($_d['start_lodge_name']) ? $_d['start_lodge_name'] : null);
            break;
        }
    }
    $start_is_inherited = empty($current_day_data['start_lodge_id']) && $prev_lodge_name;
    ?>

    <div class="form-card" style="margin-bottom:16px;padding:0;overflow:hidden;">

      <!-- 1. STARTING POINT -->
      <div style="padding:14px 20px;border-bottom:1px solid var(--grey-lt);">
        <div style="font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--grey-mid);margin-bottom:8px;">📍 Starting point</div>
        <?php
        // Determine current display value for starting point
        $start_display = '';
        if (!empty($current_day_data['start_lodge_id'])) {
            foreach ($lodges_grouped as $_d => $_ls)
                foreach ($_ls as $_l)
                    if ((int)$_l['id'] === (int)$current_day_data['start_lodge_id'])
                        $start_display = $_l['name'];
        } elseif (!empty($current_day_data['start_destination_id'])) {
            foreach ($destinations_list as $_d)
                if ((int)$_d['id'] === (int)$current_day_data['start_destination_id'])
                    $start_display = $_d['name_en'];
        } elseif (!empty($current_day_data['start_custom'])) {
            $start_display = $current_day_data['start_custom'];
        } elseif ($prev_lodge_name) {
            $start_display = '↖ Inherited — ' . $prev_lodge_name;
        }
        // Determine current hidden id value (prefixed)
        $start_hidden_id = '';
        if (!empty($current_day_data['start_lodge_id']))
            $start_hidden_id = 'lodge_' . $current_day_data['start_lodge_id'];
        elseif (!empty($current_day_data['start_destination_id']))
            $start_hidden_id = 'dest_' . $current_day_data['start_destination_id'];
        // Build options JSON for JS
        $start_opts = [];
        if ($prev_lodge_name) $start_opts[] = ['id'=>'', 'label'=>'↖ Inherited — '.$prev_lodge_name, 'group'=>'Inherited'];
        // Destinations first (cities, airports, hubs)
        foreach ($destinations_list as $_d)
            $start_opts[] = ['id'=>'dest_'.(string)$_d['id'], 'label'=>$_d['name_en'], 'group'=>'Destinations'];
        // Then lodges grouped by destination
        foreach ($lodges_grouped as $_dname => $_ls)
            foreach ($_ls as $_l)
                $start_opts[] = ['id'=>'lodge_'.(string)$_l['id'], 'label'=>$_l['name'], 'group'=>$_dname];
        ?>
        <div class="iti-combo" data-field="start_lodge">
          <div class="iti-combo-inner">
            <input type="text" class="iti-combo-text" autocomplete="off"
                   placeholder="Type or choose from list…"
                   value="<?= h($start_display) ?>">
            <button type="button" class="iti-combo-arrow" tabindex="-1">▾</button>
          </div>
          <input type="hidden" name="start_lodge_id"     value="<?= h($start_hidden_id) ?>">
          <input type="hidden" name="start_lodge_custom" value="<?= h($current_day_data['start_custom'] ?? '') ?>">
          <div class="iti-combo-drop" data-opts='<?= json_encode($start_opts, JSON_HEX_APOS) ?>'></div>
        </div>
      </div>

      <!-- 2. TRANSFER (multi-line, optional) -->
      <div style="background:var(--off-white,#f7f6f3);border-bottom:1px dashed var(--grey-lt);padding:12px 20px;">
        <div style="font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--grey-mid);margin-bottom:10px;">🚌 Transfer <span style="font-weight:400;">(optional)</span></div>

        <?php
        // Catalogue routes (labels in the programme language, printed in every language): id "<route>" or
        // "<route>:g" (with a game drive on the way). Free text stays possible (no id: translated per language).
        $tr_opts_json = json_encode($tr_route_opts, JSON_HEX_APOS);
        ?>

        <div id="transfer-rows-<?= $current_day_data['id'] ?>">
        <?php foreach ($current_transfers as $tr):
            $_rid = !empty($tr['transfer_route_id']) ? (int)$tr['transfer_route_id'] . (!empty($tr['game_drive']) ? ':g' : '') : '';
            $_txt = $_rid !== '' ? (iti_tr_label($db, (int)$tr['transfer_route_id'], $tr_lang, !empty($tr['game_drive']))['text'] ?: $tr['description']) : $tr['description']; ?>
        <div class="array-row" style="display:flex;gap:8px;align-items:center;margin-bottom:6px;">
          <div class="iti-combo" style="flex:1;max-width:none;">
            <div class="iti-combo-inner">
              <input type="text" name="transfer_desc[]" class="iti-combo-text" autocomplete="off"
                     value="<?= h($_txt) ?>"
                     placeholder="Choose a route from the list, or type a free text">
              <button type="button" class="iti-combo-arrow" tabindex="-1">▾</button>
            </div>
            <input type="hidden" name="transfer_route_id[]" class="tr-route-id" value="<?= h($_rid) ?>">
            <div class="iti-combo-drop" data-opts='<?= $tr_opts_json ?>' data-no-clear="1"></div>
          </div>
          <span class="tr-kind" title="<?= $_rid !== '' ? 'From the transfer list: printed in every language' : 'Free text: needs a translation for each language' ?>" style="font-size:.7rem;color:var(--grey-mid);white-space:nowrap;"><?= $_rid !== '' ? '📋 list' : '✎ free text' ?></span>
          <?= iti_oa_toggle('transfer_oa[]', !empty($tr['own_arrangement'])) ?>
          <button type="button" class="btn btn-danger btn-sm" onclick="this.closest('.array-row').remove()">✕</button>
        </div>
        <?php endforeach; ?>
        </div>
        <button type="button" class="btn btn-outline btn-sm" style="margin-top:6px;"
                onclick="addTransferRow(<?= $current_day_data['id'] ?>)">+ Add Transfer</button>
      </div>

      <!-- 3. MAIN DESTINATION -->
      <div style="padding:14px 20px;border-bottom:1px solid var(--grey-lt);">
        <div style="font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--grey-mid);margin-bottom:8px;">🗺️ Main destination</div>
        <?php
        $dest_display = '';
        if (!empty($current_day_data['destination_id']))
            foreach ($destinations_list as $_d)
                if ((int)$_d['id'] === (int)$current_day_data['destination_id'])
                    $dest_display = $_d['name_en'];
        if (!$dest_display && !empty($current_day_data['destination_custom']))
            $dest_display = $current_day_data['destination_custom'];
        $dest_opts = [];
        foreach ($destinations_list as $_d)
            $dest_opts[] = ['id'=>(string)$_d['id'], 'label'=>$_d['name_en'], 'group'=>$_d['region'] ?? ''];
        ?>
        <div class="iti-combo" data-field="destination">
          <div class="iti-combo-inner">
            <input type="text" class="iti-combo-text" autocomplete="off"
                   placeholder="Type or choose from list…"
                   value="<?= h($dest_display) ?>">
            <button type="button" class="iti-combo-arrow" tabindex="-1">▾</button>
          </div>
          <input type="hidden" name="destination_id"     value="<?= h($current_day_data['destination_id'] ?? '') ?>">
          <input type="hidden" name="destination_custom" value="<?= h($current_day_data['destination_custom'] ?? '') ?>">
          <div class="iti-combo-drop" data-opts='<?= json_encode($dest_opts, JSON_HEX_APOS) ?>'></div>
        </div>
      </div>

      <!-- 4. DAY TITLE & DESCRIPTION -->
      <div style="padding:14px 20px;border-bottom:1px solid var(--grey-lt);">
        <div style="font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--grey-mid);margin-bottom:10px;">📝 Day title &amp; description</div>
        <?php if (count($edit_langs) > 1): ?>
        <div class="lang-tabs" id="narr-tabs">
          <?php foreach ($edit_langs as $i => $lang): ?>
          <div class="lang-tab <?= $i===0?'active':'' ?>" onclick="switchLang('narr','<?= $lang ?>')"><?= strtoupper($lang) ?></div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php foreach (ITI_LANGS as $lang): ?>
        <?php if (!in_array($lang, $edit_langs, true)): ?>
          <input type="hidden" name="day_title_<?= $lang ?>" value="<?= h($current_day_data["day_title_{$lang}"] ?? '') ?>">
          <textarea name="narrative_<?= $lang ?>" style="display:none;"><?= h($current_day_data["narrative_{$lang}"] ?? '') ?></textarea>
          <?php continue; endif; $i = array_search($lang, $edit_langs, true); ?>
        <div class="lang-panel <?= $i===0?'active':'' ?>" id="narr-<?= $lang ?>">
          <div class="form-group" style="margin-bottom:10px;">
            <label style="font-size:.75rem;"><?= ITI_LANG_LABELS[$lang] ?> — Title</label>
            <input type="text" name="day_title_<?= $lang ?>" maxlength="200"
                   placeholder="e.g. Arrival in Arusha…"
                  
                   value="<?= h($current_day_data["day_title_{$lang}"] ?? '') ?>">
          </div>
          <div class="form-group">
            <label style="font-size:.75rem;"><?= ITI_LANG_LABELS[$lang] ?> — Narrative</label>
            <textarea name="narrative_<?= $lang ?>" class="tall" style="min-height:120px;"><?= h($current_day_data["narrative_{$lang}"] ?? '') ?></textarea>
          </div>
        </div>
        <?php endforeach; ?>
      </div>

      <!-- 5. ACCOMMODATION / OVERNIGHT -->
      <div style="padding:14px 20px;border-bottom:1px solid var(--grey-lt);">
        <div style="font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--grey-mid);margin-bottom:8px;">🏕️ Accommodation / overnight</div>

        <!-- Own Arrangement toggle -->
        <?php $is_oa = !empty($current_day_data['own_arrangement']); ?>
        <label style="display:flex;align-items:center;gap:8px;margin-bottom:10px;cursor:pointer;">
          <input type="checkbox" name="own_arrangement" value="1" id="oa-check"
                 <?= $is_oa ? 'checked' : '' ?>
                 style="width:16px;height:16px;accent-color:var(--red);"
                 onchange="toggleOA(this.checked)">
          <span style="font-size:.85rem;font-weight:600;">🏨 Own Arrangement</span>
          <span style="font-size:.72rem;color:var(--grey-mid);">— hotel booked by the agency / clients: no voucher, no meals or room in the documents (type the hotel name below)</span>
        </label>
        <div id="oa-nights-wrap" style="margin-bottom:10px;<?= $is_oa ? '' : 'display:none;' ?>">
          <label style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--grey-dk);display:block;margin-bottom:4px;">Own Arrangement Nights</label>
          <input type="number" name="own_arrangement_nights" id="oa-nights"
                 min="0" max="30" value="<?= (int)($current_day_data['own_arrangement_nights'] ?? 1) ?>"
                 style="width:100px;padding:7px 10px;border:1.5px solid var(--grey-lt);border-radius:6px;font-size:.9rem;">
          <span style="font-size:.75rem;color:var(--grey-mid);margin-left:8px;">nights in own accommodation</span>
        </div>

        <?php
        $acc_display = '';
        if (!empty($current_day_data['end_lodge_id']))
            foreach ($lodges_grouped as $_d => $_ls)
                foreach ($_ls as $_l)
                    if ((int)$_l['id'] === (int)$current_day_data['end_lodge_id'])
                        $acc_display = $_l['name'];
        if (!$acc_display && !empty($current_day_data['end_lodge_custom'])) {
            $acc_display = $current_day_data['end_lodge_custom'];
        }
        // Map back Own Arrangement to the special 'own' id for the combo
        $acc_hidden_id = $current_day_data['end_lodge_id'] ?? '';
        if (strcasecmp(trim($current_day_data['end_lodge_custom'] ?? ''), 'own arrangement') === 0 && !$acc_hidden_id) {
            $acc_hidden_id = 'own';
            $acc_display   = '🏨 Own Arrangement';
        }
        $acc_opts = [
            ['id'=>'', 'label'=>'— No overnight —', 'group'=>''],
            ['id'=>'own', 'label'=>'🏨 Own Arrangement', 'group'=>'Special'],
        ];
        foreach ($lodges_grouped as $_dname => $_ls)
            foreach ($_ls as $_l)
                $acc_opts[] = ['id'=>(string)$_l['id'], 'label'=>$_l['name'], 'group'=>$_dname];
        ?>
        <div id="oa-lodge-wrap">
        <div style="font-size:.72rem;color:var(--grey-mid);margin-bottom:6px;font-style:italic;">Lodge (optional — leave blank if fully independent)</div>
        <div class="iti-combo" data-field="end_lodge">
          <div class="iti-combo-inner">
            <input type="text" class="iti-combo-text" autocomplete="off"
                   placeholder="Type or choose from list…"
                   value="<?= h($acc_display) ?>">
            <button type="button" class="iti-combo-arrow" tabindex="-1">▾</button>
          </div>
          <input type="hidden" name="end_lodge_id"     value="<?= h($acc_hidden_id) ?>">
          <input type="hidden" name="end_lodge_custom" value="<?= h($current_day_data['end_lodge_custom'] ?? '') ?>">
          <div class="iti-combo-drop" data-opts='<?= json_encode($acc_opts, JSON_HEX_APOS) ?>'></div>
        </div>
        <div style="margin-top:10px;max-width:480px;">
          <label style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--grey-dk);display:block;margin-bottom:4px;">Room</label>
          <input type="text" name="room_type" maxlength="100" list="room-type-list"
                 value="<?= h($current_day_data['room_type'] ?? '') ?>"
                 placeholder="e.g. 1 Double + 1 Twin — shown next to the lodge"
                 style="width:100%;padding:7px 10px;border:1.5px solid var(--grey-lt);border-radius:6px;font-size:.85rem;">
          <datalist id="room-type-list">
            <?php foreach ($room_suggestions as $_r): ?><option value="<?= h($_r) ?>"><?php endforeach; ?>
          </datalist>
        </div>
        <div style="margin-top:10px;max-width:480px;">
          <label style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--grey-dk);display:block;margin-bottom:4px;">Room category</label>
          <?php $_rcl = 'room-cat-list-' . (int)$current_day_data['id']; ?>
          <input type="text" name="room_category" class="room-cat-input" maxlength="<?= ITI_ROOM_CATEGORY_MAX ?>" list="<?= $_rcl ?>" autocomplete="off"
                 value="<?= h($current_day_data['room_category'] ?? '') ?>"
                 placeholder="e.g. Junior Suite Sea View — beach hotels, Meliá…; empty = not shown"
                 style="width:100%;padding:7px 10px;border:1.5px solid var(--grey-lt);border-radius:6px;font-size:.85rem;">
          <datalist id="<?= $_rcl ?>">
            <?php foreach ($room_cat_map[(int)($current_day_data['end_lodge_id'] ?? 0)] ?? [] as $_r): ?><option value="<?= h($_r) ?>"><?php endforeach; ?>
          </datalist>
          <div style="font-size:.72rem;color:var(--grey-mid);margin-top:3px;">Printed as written, before the room: "Junior Suite Sea View (1 Double Room)". The list comes from the lodge (Lodges page).</div>
        </div>
        </div>
      </div>

      <!-- 6. INCLUDED -->
      <div style="padding:12px 20px;background:var(--off-white,#f7f6f3);">
        <div style="font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--grey-mid);margin-bottom:8px;">🍽️ Included</div>
        <div style="display:flex;gap:20px;flex-wrap:wrap;">
          <label class="meal-check"><input type="checkbox" name="meal_breakfast" value="1" <?= $current_day_data['meal_breakfast']?'checked':'' ?> style="accent-color:var(--red);"> Breakfast</label>
          <label class="meal-check"><input type="checkbox" name="meal_lunch"     value="1" <?= $current_day_data['meal_lunch']?'checked':'' ?>     style="accent-color:var(--red);"> Lunch</label>
          <label class="meal-check"><input type="checkbox" name="meal_dinner"    value="1" <?= $current_day_data['meal_dinner']?'checked':'' ?>    style="accent-color:var(--red);"> Dinner</label>
          <label class="meal-check"><input type="checkbox" name="meal_all_inclusive" value="1" <?= ($current_day_data['meal_all_inclusive']??0)?'checked':'' ?> style="accent-color:var(--red);"> All Inclusive</label>
          <label class="meal-check"><input type="checkbox" name="meal_game_package"  value="1" <?= ($current_day_data['meal_game_package']??0)?'checked':'' ?>  style="accent-color:var(--red);"> Game Package</label>
        </div>
      </div>

    </div><!-- end blocchi giorno -->

  <!-- Activities -->
  <div class="form-card" style="margin-top:16px;padding:20px 24px;">
    <div style="font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--grey-mid);margin-bottom:14px;">🦁 Activities</div>

    <?php
    $act_opts = [];
    foreach ($activities_list as $a)
        $act_opts[] = ['id'=>(string)$a['id'], 'label'=>($a['name_en']).(($a['dest_name_en']??'') ? ' — '.$a['dest_name_en'] : ''), 'group'=>ITI_ACTIVITY_TYPES[$a['activity_type']] ?? 'Other'];
    $act_opts_json = json_encode($act_opts, JSON_HEX_APOS);
    ?>

    <div id="activity-rows-<?= $current_day_data['id'] ?>">
    <?php foreach ($current_acts as $a): ?>
    <div class="act-row array-row">
      <div style="font-size:1.1rem;"><?= !empty($a['activity_type']) ? (ITI_ACTIVITY_ICONS[$a['activity_type']] ?? '🎯') : '🎯' ?></div>
      <div class="act-info" style="flex:1;">
        <div class="iti-combo" style="max-width:none;">
          <div class="iti-combo-inner">
            <input type="text" class="iti-combo-text" autocomplete="off"
                   value="<?= h(!empty($a['activity_id']) ? ($a['name_en'] ?? '') : (($a['name_' . $tr_lang] ?? '') ?: ($a['activity_custom'] ?? ''))) ?>"
                   placeholder="Type or choose activity…"><?php /* free text: shown in the program language (custom_note_<lang>); the hidden activity_custom keeps the stored text, so the save still matches the row and keeps its translations */ ?>
            <button type="button" class="iti-combo-arrow" tabindex="-1">▾</button>
          </div>
          <input type="hidden" name="activity_id[]"     value="<?= h($a['activity_id'] ?? '') ?>">
          <input type="hidden" name="activity_custom[]" value="<?= h($a['activity_custom'] ?? '') ?>">
          <div class="iti-combo-drop" data-opts='<?= $act_opts_json ?>'></div>
        </div>
      </div>
      <button type="button" class="btn btn-danger btn-sm" onclick="this.closest('.array-row').remove()">✕</button>
    </div>
    <?php endforeach; ?>
    </div>
    <button type="button" class="btn btn-outline btn-sm" style="margin-top:8px;"
            onclick="addActivityRow(<?= $current_day_data['id'] ?>)">+ Add Activity</button>
  </div>

  <!-- Flights -->
  <div class="form-card" style="margin-top:16px;padding:20px 24px;">
    <div style="font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--grey-mid);margin-bottom:14px;">✈️ Flights</div>

    <?php
    $fl_opts = [];
    foreach ($flight_map as $_fid => $_fl)
        $fl_opts[] = ['id'=>(string)$_fid, 'label'=>($_fl['from_airport']??'').' → '.($_fl['to_airport']??''), 'group'=>'Flight routes'];
    $fl_opts_json = json_encode($fl_opts, JSON_HEX_APOS);
    ?>

    <div id="flight-rows-<?= $current_day_data['id'] ?>">
    <?php foreach ($current_flights as $fl): ?>
    <div class="act-row array-row">
      <div style="font-size:1.1rem;">✈️</div>
      <div class="act-info" style="flex:1;display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;">
        <div class="iti-combo" style="flex:2;min-width:180px;max-width:none;">
          <div class="iti-combo-inner">
            <input type="text" class="iti-combo-text" autocomplete="off"
                   value="<?= h(!empty($fl['flight_route_id']) ? (($fl['from_airport']??'').' → '.($fl['to_airport']??'')) : ($fl['flight_custom']??'')) ?>"
                   placeholder="Route or custom flight…">
            <button type="button" class="iti-combo-arrow" tabindex="-1">▾</button>
          </div>
          <input type="hidden" name="flight_route_id[]"  value="<?= h($fl['flight_route_id'] ?? '') ?>">
          <input type="hidden" name="flight_custom[]"    value="<?= h($fl['flight_custom'] ?? '') ?>">
          <div class="iti-combo-drop" data-opts='<?= $fl_opts_json ?>'></div>
        </div>
        <div class="iti-combo" style="min-width:160px;max-width:200px;">
          <div class="iti-combo-inner">
            <input type="text" class="iti-combo-text" autocomplete="off"
                   name="airline_company[]"
                   value="<?= h($fl['airline_company'] ?? $fl['operator'] ?? '') ?>"
                   placeholder="Airline…">
            <button type="button" class="iti-combo-arrow" tabindex="-1">▾</button>
          </div>
          <div class="iti-combo-drop" data-opts='<?= json_encode($airline_opts, JSON_HEX_APOS) ?>' data-no-clear="1"></div>
        </div>
        <input type="text" name="flight_no[]" value="<?= h($fl['flight_no'] ?? '') ?>" placeholder="Flight no." maxlength="20" title="Flight number, e.g. UI 403 (vouchers, guide)"
               style="padding:7px 10px;border:1.5px solid var(--grey-lt);border-radius:6px;font-size:.82rem;width:96px;text-transform:uppercase;">
        <?php
        // Helper: parse HH:MM from stored value
        $dep_parts = explode(':', $fl['departure_time'] ?? '');
        $arr_parts = explode(':', $fl['arrival_time']   ?? '');
        $dep_h = $dep_parts[0] ?? ''; $dep_m = $dep_parts[1] ?? '';
        $arr_h = $arr_parts[0] ?? ''; $arr_m = $arr_parts[1] ?? '';
        // HH options 00-23, MM options 00-59 step 5
        $hours = array_map(fn($h)=>str_pad($h,2,'0',STR_PAD_LEFT), range(0,23));
        $mins  = array_map(fn($m)=>str_pad($m,2,'0',STR_PAD_LEFT), range(0,59,5));
        // A time saved elsewhere (Cowork: 07:42) keeps its minutes on the next save.
        foreach ([$dep_m, $arr_m] as $_m) if ($_m !== '' && !in_array($_m, $mins, true)) $mins[] = $_m;
        sort($mins);
        ?>
        <div style="display:flex;align-items:center;gap:3px;">
          <select name="dep_h[]" style="padding:6px 4px;border:1.5px solid var(--grey-lt);border-radius:6px;font-size:.82rem;width:58px;">
            <option value="">HH</option>
            <?php foreach ($hours as $h): ?><option value="<?= $h ?>" <?= $dep_h===$h?'selected':'' ?>><?= $h ?></option><?php endforeach; ?>
          </select>
          <span style="color:var(--grey-mid);font-weight:700;">:</span>
          <select name="dep_m[]" style="padding:6px 4px;border:1.5px solid var(--grey-lt);border-radius:6px;font-size:.82rem;width:58px;">
            <option value="">MM</option>
            <?php foreach ($mins as $m): ?><option value="<?= $m ?>" <?= $dep_m===$m?'selected':'' ?>><?= $m ?></option><?php endforeach; ?>
          </select>
          <span style="color:var(--grey-mid);font-size:.7rem;margin:0 4px;">→</span>
          <select name="arr_h[]" style="padding:6px 4px;border:1.5px solid var(--grey-lt);border-radius:6px;font-size:.82rem;width:58px;">
            <option value="">HH</option>
            <?php foreach ($hours as $h): ?><option value="<?= $h ?>" <?= $arr_h===$h?'selected':'' ?>><?= $h ?></option><?php endforeach; ?>
          </select>
          <span style="color:var(--grey-mid);font-weight:700;">:</span>
          <select name="arr_m[]" style="padding:6px 4px;border:1.5px solid var(--grey-lt);border-radius:6px;font-size:.82rem;width:58px;">
            <option value="">MM</option>
            <?php foreach ($mins as $m): ?><option value="<?= $m ?>" <?= $arr_m===$m?'selected':'' ?>><?= $m ?></option><?php endforeach; ?>
          </select>
        </div>
        <?= iti_oa_toggle('flight_oa[]', !empty($fl['own_arrangement'])) ?>
      </div>
      <button type="button" class="btn btn-danger btn-sm" onclick="this.closest('.array-row').remove()">✕</button>
    </div>
    <?php endforeach; ?>
    </div>
    <button type="button" class="btn btn-outline btn-sm" style="margin-top:8px;"
            onclick="addFlightRow(<?= $current_day_data['id'] ?>)">+ Add Flight</button>
  </div>

  <div style="margin-top:16px;">
    <button type="submit"
            class="btn btn-red" style="width:100%;padding:12px;font-size:.95rem;box-shadow:0 2px 8px rgba(0,0,0,.2);">
      💾 Save
    </button>
  </div>

  </form><!-- end day-save-form-{id} -->
  </div><!-- end day-anchor -->
  <?php endforeach; ?>
  <?php if (empty($all_days_data)): ?>
  <div class="empty-state"><div class="icon">📅</div><p>No days yet. Add your first day!</p></div>
  <?php endif; ?>
  </div><!-- end days-scroll-container -->
</div><!-- end grid -->

<?php elseif ($active_tab === 'prices'): ?>
<!-- ═══════════ TAB PRICES ═══════════ -->
<?php
  // Client price table ("Quote per persona" in Preview / Magazine / Word / PDF).
  $dp_rows = json_decode((string)($program['price_table_json'] ?? ''), true);
  if (!is_array($dp_rows)) $dp_rows = [];
  $dp_lang  = in_array($program['display_language'] ?? '', ITI_PS_LANGS, true) ? $program['display_language'] : 'it';
  $dp_langs = array_merge([$dp_lang], array_values(array_diff(ITI_PS_LANGS, [$dp_lang])));
  $dp_cur   = ($program['display_currency'] ?? 'USD') === 'EUR' ? 'EUR' : 'USD';
?>
<form method="POST" action="program_edit.php?id=<?= $id ?>&tab=prices" style="margin-bottom:24px;">
<input type="hidden" name="_sub" value="doc_prices">
<div class="form-card">
  <div class="form-section-title" style="margin-top:0;">Client price table (Quote per persona)</div>
  <p class="form-hint" style="margin:0 0 12px;">Shown in Preview, Magazine, Word and PDF. A row without a price is printed as a text line. No rows = no price section.</p>
  <table style="width:100%;max-width:820px;border-collapse:collapse;">
    <thead>
      <tr style="font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.1em;color:var(--grey-mid);">
        <th style="padding:8px 6px;text-align:left;">Item</th>
        <th style="padding:8px 6px;text-align:right;width:130px;">Per person</th>
        <th style="padding:8px 6px;width:80px;">Currency</th>
        <th style="width:110px;"></th>
      </tr>
    </thead>
    <tbody id="dp-rows">
    <?php foreach ($dp_rows ?: [[]] as $r): $dp_b = $r && iti_doc_price_bold($r); ?>
      <tr class="dp-row" style="border-top:1px solid var(--grey-lt);">
        <td style="padding:6px;"><input type="text" name="dp_label[]" maxlength="300" value="<?= h($r['label'] ?? '') ?>" placeholder="e.g. Pumba Safari" style="width:100%;<?= $dp_b ? 'font-weight:700;' : '' ?>">
          <input type="hidden" name="dp_bold[]" value="<?= $dp_b ? '1' : '0' ?>"></td>
        <td style="padding:6px;"><input type="number" name="dp_price[]" step="0.01" min="0" value="<?= isset($r['price']) ? h((string)$r['price']) : '' ?>" style="width:120px;text-align:right;"></td>
        <td style="padding:6px;"><select name="dp_currency[]"><?php foreach (['USD','EUR'] as $c): ?><option<?= ($r['currency'] ?? $dp_cur) === $c ? ' selected' : '' ?>><?= $c ?></option><?php endforeach; ?></select></td>
        <td style="padding:6px;white-space:nowrap;">
          <button type="button" class="btn btn-outline btn-sm" onclick="dpBold(this)" title="Bold row (e.g. Totale pratica)" style="font-weight:700;">B</button>
          <button type="button" class="btn btn-outline btn-sm" onclick="dpMove(this,-1)" title="Up">↑</button>
          <button type="button" class="btn btn-outline btn-sm" onclick="dpMove(this,1)" title="Down">↓</button>
          <button type="button" class="btn btn-outline btn-sm" onclick="dpDel(this)" title="Remove">✕</button>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <button type="button" class="btn btn-outline btn-sm" style="margin-top:8px;" onclick="dpAdd()">+ Add row</button>

  <div class="form-group" style="margin-top:18px;max-width:820px;">
    <label>Notes under the table (<?= strtoupper($dp_lang) ?>)</label>
    <textarea name="dp_notes_<?= $dp_lang ?>" rows="4" style="width:100%;"><?= h($program['price_notes_' . $dp_lang] ?? '') ?></textarea>
  </div>
  <details style="max-width:820px;">
    <summary style="cursor:pointer;font-size:.8rem;color:var(--grey-mid);">Notes in other languages</summary>
    <?php foreach (array_slice($dp_langs, 1) as $l): ?>
    <div class="form-group" style="margin-top:10px;">
      <label><?= strtoupper($l) ?></label>
      <textarea name="dp_notes_<?= $l ?>" rows="3" style="width:100%;"><?= h($program['price_notes_' . $l] ?? '') ?></textarea>
    </div>
    <?php endforeach; ?>
  </details>

  <div class="form-actions">
    <button type="submit" class="btn btn-red">💾 Save price table</button>
  </div>
</div>
</form>
<script>
function dpAdd() {
  var tb = document.getElementById('dp-rows'), tr = tb.querySelector('.dp-row').cloneNode(true);
  tr.querySelectorAll('input').forEach(function (i) { i.value = ''; });
  dpSetBold(tr, false);
  tr.querySelector('select').value = <?= json_encode($dp_cur) ?>;
  tb.appendChild(tr);
  tr.querySelector('input').focus();
}
function dpDel(b) {
  var tr = b.closest('tr'), tb = tr.parentNode;
  if (tb.querySelectorAll('.dp-row').length > 1) tr.remove();
  else { tr.querySelectorAll('input').forEach(function (i) { i.value = ''; }); dpSetBold(tr, false); }
}
function dpSetBold(tr, on) {
  tr.querySelector('input[name="dp_bold[]"]').value = on ? '1' : '0';
  tr.querySelector('input[name="dp_label[]"]').style.fontWeight = on ? '700' : '';
}
function dpBold(b) {
  var tr = b.closest('tr');
  dpSetBold(tr, tr.querySelector('input[name="dp_bold[]"]').value !== '1');
}
function dpMove(b, d) {
  var tr = b.closest('tr'), sib = d < 0 ? tr.previousElementSibling : tr.nextElementSibling;
  if (sib) tr.parentNode.insertBefore(tr, d < 0 ? sib : sib.nextSibling);
}
</script>

<form method="POST" action="program_edit.php?id=<?= $id ?>&tab=prices">
<input type="hidden" name="_sub" value="prices">
<div class="form-card">
  <div class="form-section-title" style="margin-top:0;">Rack / STO rates per person <span style="font-weight:400;text-transform:none;letter-spacing:0;">— internal, not printed in the client document</span></div>
  <div style="overflow-x:auto;">
  <table style="width:100%;border-collapse:collapse;">
    <thead>
      <tr style="font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.1em;color:var(--grey-mid);">
        <th style="padding:10px 12px;text-align:left;"></th>
        <th style="padding:10px 12px;text-align:right;">Price/Pax USD</th>
        <th style="padding:10px 12px;text-align:right;">Price/Pax EUR</th>
        <th style="padding:10px 12px;text-align:right;">Single Suppl USD</th>
        <th style="padding:10px 12px;text-align:right;">Single Suppl EUR</th>
        <th style="padding:10px 12px;text-align:right;">Child USD</th>
        <th style="padding:10px 12px;text-align:right;">Child EUR</th>
        <th style="padding:10px 12px;text-align:center;">Include</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach (ITI_PRICE_CATEGORIES as $cat => $cat_label): ?>
    <?php $p = $prices[$cat] ?? []; ?>
    <tr style="border-top:1px solid var(--grey-lt);">
      <td style="padding:12px;font-weight:700;font-size:.85rem;"><?= h($cat_label) ?></td>
      <?php foreach (['pp_usd','pp_eur','ss_usd','ss_eur','ch_usd','ch_eur'] as $col): ?>
      <?php
        $field_map = ['pp_usd'=>'price_per_pax_usd','pp_eur'=>'price_per_pax_eur','ss_usd'=>'single_suppl_usd','ss_eur'=>'single_suppl_eur','ch_usd'=>'child_price_usd','ch_eur'=>'child_price_eur'];
        $db_col = $field_map[$col];
      ?>
      <td style="padding:8px 12px;">
        <input type="number" name="<?= $col ?>_<?= $cat ?>" step="0.01" min="0"
               style="width:100px;padding:6px 10px;border:1.5px solid var(--grey-lt);border-radius:6px;font-size:.82rem;text-align:right;"
               value="<?= $p[$db_col] ?? '' ?>">
      </td>
      <?php endforeach; ?>
      <td style="padding:8px 12px;text-align:center;">
        <input type="checkbox" name="price_<?= $cat ?>" value="1"
               <?= !empty($p)?'checked':'' ?>
               style="width:16px;height:16px;accent-color:var(--red);">
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <div class="form-actions">
    <button type="submit" class="btn btn-red">💾 Save Prices</button>
  </div>
</div>
</form>

<?php elseif ($active_tab === 'inclusions'): ?>
<!-- ═══════════ TAB INCLUSIONS ═══════════ -->
<div class="form-card">
<form method="POST" action="program_edit.php?id=<?= $id ?>&tab=inclusions">
<input type="hidden" name="_sub" value="inclusions">

<?php foreach (['inclusion' => '✅ Included','exclusion' => '❌ Excluded'] as $type => $label): ?>
<div class="form-section-title" style="<?= $type==='exclusion'?'margin-top:28px;':'' ?>"><?= $label ?></div>
<div id="inc-list-<?= $type ?>">
<?php foreach ($inclusions as $inc): if ($inc['item_type'] !== $type) continue; ?>
<?php /* Values = this program's own text; placeholder = linked standard text (used when the field is left empty). FR/ES/DE are kept in hidden fields. */ ?>
<div style="display:flex;gap:8px;align-items:center;margin-bottom:8px;" class="inc-row">
  <input type="hidden" name="inc_type[]"  value="<?= $type ?>">
  <input type="hidden" name="inc_std[]"   value="<?= (int)($inc['standard_inclusion_id'] ?? 0) ?: '' ?>">
  <?php foreach (ITI_LANGS as $l): ?>
  <?php if (in_array($l, $inc_langs, true)): ?>
  <input type="text"   name="inc_<?= $l ?>[]" value="<?= h($inc['text_' . $l] ?? '') ?>"
         style="flex:1;padding:8px 11px;border:1.5px solid var(--grey-lt);border-radius:6px;font-size:.83rem;"
         placeholder="<?= h(($inc['std_' . $l] ?? '') !== '' ? $inc['std_' . $l] : ITI_LANG_LABELS[$l]) ?>">
  <?php else: ?>
  <input type="hidden" name="inc_<?= $l ?>[]" value="<?= h($inc['text_' . $l] ?? '') ?>">
  <?php endif; ?>
  <?php endforeach; ?>
  <button type="button" onclick="this.closest('.inc-row').remove()" class="btn btn-danger btn-sm">✕</button>
</div>
<?php endforeach; ?>
</div>
<button type="button" class="btn btn-outline btn-sm" style="margin-top:4px;"
        onclick="addIncRow('<?= $type ?>')">+ Add <?= $type === 'inclusion' ? 'inclusion' : 'exclusion' ?></button>
<?php endforeach; ?>

<div class="form-actions">
  <button type="submit" class="btn btn-red">💾 Save Inclusions</button>
</div>
</form>
</div>

<?php endif; ?>
</main>

<script>
// Pencil next to the title: open Program Details and put the cursor in the title.
function editProgTitle() {
    var body = document.getElementById('prog-details-body');
    if (body.style.display === 'none') toggleProgDetails();
    var f = body.querySelector('input[name^="title_"]:not([type="hidden"])');
    if (f) { f.scrollIntoView({block: 'center'}); f.focus(); f.select(); }
}
function toggleProgDetails() {
    var body  = document.getElementById('prog-details-body');
    var arrow = document.getElementById('prog-details-arrow');
    var open  = body.style.display === 'none';
    body.style.display  = open ? '' : 'none';
    arrow.textContent   = open ? '▲' : '▼';
    try { localStorage.setItem('iti_prog_details_open', open ? '1' : '0'); } catch(e) {}
}
// Restore state
(function() {
    try {
        if (localStorage.getItem('iti_prog_details_open') === '1') {
            document.getElementById('prog-details-body').style.display = '';
            document.getElementById('prog-details-arrow').textContent  = '▲';
        }
    } catch(e) {}
})();

function switchLang(prefix, lang) {
  document.querySelectorAll(`[id^="${prefix}-"]`).forEach(el => el.classList.remove('active'));
  document.querySelectorAll(`#${prefix}-tabs .lang-tab`).forEach(el => el.classList.remove('active'));
  document.getElementById(`${prefix}-${lang}`).classList.add('active');
  event.target.classList.add('active');
}
// Hub Request field: suggest leads requests while typing (value = request id)
(function () {
  var input = document.getElementById('lead-req-input');
  var list  = document.getElementById('lead-req-list');
  if (!input || !list) return;
  var timer = null;
  input.addEventListener('input', function () {
    clearTimeout(timer);
    var q = input.value.trim();
    if (q.length < 2) return;
    timer = setTimeout(function () {
      fetch('program_edit.php?id=<?= $id ?>&ajax=lead_search&q=' + encodeURIComponent(q), {credentials: 'same-origin'})
        .then(function (r) { return r.json(); })
        .then(function (rows) {
          var html = '';
          for (var i = 0; i < rows.length; i++) {
            var label = '#' + rows[i].id + ' ' + rows[i].customer_name + (rows[i].period ? ' (' + rows[i].period + ')' : '');
            html += '<option value="' + rows[i].id + '" label="' + label.replace(/"/g, '&quot;') + '">' + label.replace(/</g, '&lt;') + '</option>';
          }
          list.innerHTML = html;
        })
        .catch(function () {});
    }, 250);
  });
})();

var INC_LANGS = <?= json_encode($inc_langs) ?>, INC_LANGS_ALL = <?= json_encode(ITI_LANGS) ?>, INC_LABELS = <?= json_encode(ITI_LANG_LABELS, JSON_UNESCAPED_UNICODE) ?>;
function addIncRow(type) {
  var list = document.getElementById('inc-list-' + type);
  var div  = document.createElement('div');
  var inp  = 'flex:1;padding:8px 11px;border:1.5px solid var(--grey-lt);border-radius:6px;font-size:.83rem;';
  div.className = 'inc-row';
  div.style.cssText = 'display:flex;gap:8px;align-items:center;margin-bottom:8px;';
  div.innerHTML = '<input type="hidden" name="inc_type[]" value="' + type + '">'
    + '<input type="hidden" name="inc_std[]" value="">'
    + INC_LANGS_ALL.map(function (l) {
        return INC_LANGS.indexOf(l) >= 0
          ? '<input type="text" name="inc_' + l + '[]" style="' + inp + '" placeholder="' + INC_LABELS[l] + '">'
          : '<input type="hidden" name="inc_' + l + '[]" value="">';
      }).join('')
    + '<button type="button" onclick="this.closest(\'.inc-row\').remove()" class="btn btn-danger btn-sm">✕</button>';
  list.appendChild(div);
}

// ── ITI Combo field ──────────────────────────────────────────
document.querySelectorAll('.iti-combo').forEach(function(combo) {
    var input  = combo.querySelector('.iti-combo-text');
    var drop   = combo.querySelector('.iti-combo-drop');
    var hidId  = combo.querySelector('input[name$="_id"]') || combo.querySelector('input.tr-route-id');   // transfer rows: route id of the list
    var hidTxt = combo.querySelector('input[name$="_custom"]');
    if (!input || !drop) return;
    var opts   = JSON.parse(drop.dataset.opts || '[]');

    function renderDrop(q) {
        drop.innerHTML = '';
        var words = q.toLowerCase().trim().split(/\s+/).filter(Boolean);
        var q2 = q.toLowerCase();
        var lastGroup = null;
        var shown = 0;
        opts.forEach(function(o) {
            var label = o.label.toLowerCase();
            // Multi-word: ALL words must appear somewhere in the label
            if (words.length > 1) {
                if (!words.every(function(w){ return label.includes(w); })) return;
            } else if (words.length === 1) {
                if (!label.includes(words[0])) return;
            }
            if (o.group && o.group !== lastGroup) {
                var g = document.createElement('div');
                g.className = 'iti-combo-group';
                g.textContent = o.group;
                drop.appendChild(g);
                lastGroup = o.group;
            }
            var d = document.createElement('div');
            d.className = 'iti-combo-opt';
            d.textContent = o.label;
            d.dataset.id  = o.id;
            d.addEventListener('mousedown', function(e) {
                e.preventDefault();
                input.value = o.label;
                if (hidId)  hidId.value  = o.id;
                if (hidTxt) hidTxt.value = '';
                closeDrop();
            });
            drop.appendChild(d);
            shown++;
        });
        if (words.length > 0 && shown === 0) {
            var hint = document.createElement('div');
            hint.className = 'iti-combo-opt custom-hint';
            hint.textContent = '✎ Save as custom: "' + q + '"';
            hint.addEventListener('mousedown', function(e) {
                e.preventDefault();
                if (hidId)  hidId.value  = '';
                if (hidTxt) hidTxt.value = q;
                closeDrop();
            });
            drop.appendChild(hint);
        }
    }

    function openDrop() {
        renderDrop(input.value);
        drop.classList.add('open');
        // Flip upward if not enough space below
        var rect = combo.getBoundingClientRect();
        var spaceBelow = window.innerHeight - rect.bottom;
        var spaceAbove = rect.top;
        if (spaceBelow < 240 && spaceAbove > spaceBelow) {
            drop.style.top  = 'auto';
            drop.style.bottom = 'calc(100% + 2px)';
        } else {
            drop.style.top  = 'calc(100% + 2px)';
            drop.style.bottom = 'auto';
        }
    }
    function closeDrop() { drop.classList.remove('open'); }

    input.addEventListener('focus', function() { openDrop(); });
    input.addEventListener('input', function() {
        if (hidId)  hidId.value  = '';
        if (hidTxt) hidTxt.value = this.value;
        renderDrop(this.value);
        drop.classList.add('open');
    });
    input.addEventListener('blur', function() { setTimeout(closeDrop, 150); });
    combo.querySelector('.iti-combo-arrow').addEventListener('click', function() {
        if (drop.classList.contains('open')) { closeDrop(); } else { input.focus(); openDrop(); }
    });
});
</script>

<?php if ($current_day_data): ?>
<script>
var trOptsJson   = <?= json_encode($tr_route_opts) ?>;   // catalogue routes (id "<route>" / "<route>:g"), labels in the programme language
var actOptsJson  = <?= json_encode(array_map(fn($a)=>['id'=>(string)$a['id'],'label'=>$a['name_en'].(($a['dest_name_en']??'')?' — '.($a['dest_name_en']??''):''),'group'=>ITI_ACTIVITY_TYPES[$a['activity_type']]??'Other'], $activities_list)) ?>;
var flOptsJson   = <?= json_encode(array_map(fn($_fl)=>['id'=>(string)array_search($_fl,$flight_map),'label'=>($_fl['from_airport']??'').' → '.($_fl['to_airport']??''),'group'=>'Flight routes'], array_values($flight_map))) ?>;
var airlineOptsJson = <?= json_encode($airline_opts) ?>;

function makeCombo(inputAttrs, hiddenName, hiddenVal, opts, noId, routeIdName) {
    var wrap = document.createElement('div');
    wrap.className = 'iti-combo';
    wrap.style.cssText = 'flex:1;max-width:none;';
    var inner = document.createElement('div');
    inner.className = 'iti-combo-inner';
    var inp = document.createElement('input');
    inp.type = 'text'; inp.className = 'iti-combo-text'; inp.autocomplete = 'off';
    Object.assign(inp, inputAttrs);
    var arrow = document.createElement('button');
    arrow.type = 'button'; arrow.className = 'iti-combo-arrow'; arrow.tabIndex = -1; arrow.textContent = '▾';
    inner.appendChild(inp); inner.appendChild(arrow); wrap.appendChild(inner);
    if (!noId) {
        var hid = document.createElement('input');
        hid.type = 'hidden'; hid.name = hiddenName; hid.value = hiddenVal || '';
        wrap.appendChild(hid);
    }
    if (routeIdName) {   // transfer rows: the catalogue route id of the pick
        var rid = document.createElement('input');
        rid.type = 'hidden'; rid.name = routeIdName; rid.className = 'tr-route-id'; rid.value = '';
        wrap.appendChild(rid);
    }
    var drop = document.createElement('div');
    drop.className = 'iti-combo-drop';
    drop.dataset.opts = JSON.stringify(opts);
    if (inputAttrs.name && inputAttrs.name.indexOf('transfer') > -1) drop.dataset.noClear = '1';
    wrap.appendChild(drop);
    // Init combo behaviour
    initCombo(wrap);
    return wrap;
}

// "Own arr." box of a new transfer / flight row (same markup as iti_oa_toggle() in PHP).
function makeOaToggle(name) {
    var lab = document.createElement('label');
    lab.className = 'oa-tog';
    lab.title = 'Own arrangement: booked by the clients. Printed as "own arrangement, not included — our services resume on arrival"; no voucher.';
    lab.style.cssText = 'display:inline-flex;align-items:center;gap:4px;font-size:.72rem;color:var(--grey-dk);white-space:nowrap;cursor:pointer;';
    var cb = document.createElement('input'); cb.type = 'checkbox'; cb.style.accentColor = 'var(--red)';
    var hid = document.createElement('input'); hid.type = 'hidden'; hid.name = name; hid.value = '0';
    cb.onchange = function(){ hid.value = cb.checked ? '1' : '0'; };
    lab.appendChild(cb); lab.appendChild(hid); lab.appendChild(document.createTextNode('Own arr.'));
    return lab;
}

function addTransferRow(dayId) {
    var row = document.createElement('div');
    row.className = 'array-row';
    row.style.cssText = 'display:flex;gap:8px;align-items:center;margin-bottom:6px;';
    // Hidden transfer_route_id[] ('' = free text): a pick from the list sets it, typing clears it.
    var combo = makeCombo({name:'transfer_desc[]', placeholder:'Choose a route from the list, or type a free text'}, '', '', trOptsJson, true, 'transfer_route_id[]');
    combo.style.flex = '1';
    var kind = document.createElement('span');
    kind.className = 'tr-kind'; kind.style.cssText = 'font-size:.7rem;color:var(--grey-mid);white-space:nowrap;';
    var btn = document.createElement('button');
    btn.type = 'button'; btn.className = 'btn btn-danger btn-sm'; btn.textContent = '✕';
    btn.onclick = function(){ this.closest('.array-row').remove(); };
    row.appendChild(combo); row.appendChild(kind); row.appendChild(makeOaToggle('transfer_oa[]')); row.appendChild(btn);
    document.getElementById('transfer-rows-' + dayId).appendChild(row);
    row.querySelector('.iti-combo-text').focus();
}

function addActivityRow(dayId) {
    var row = document.createElement('div');
    row.className = 'act-row array-row';
    var icon = document.createElement('div'); icon.style.fontSize='1.1rem'; icon.textContent='🎯';
    var info = document.createElement('div'); info.className='act-info'; info.style.flex='1';
    var combo = makeCombo({placeholder:'Type or choose activity…'}, 'activity_id[]', '', actOptsJson, false);
    // rename hidden inputs for activity
    var hids = combo.querySelectorAll('input[type=hidden]');
    if (hids[0]) hids[0].name = 'activity_id[]';
    // add activity_custom hidden
    var hc = document.createElement('input'); hc.type='hidden'; hc.name='activity_custom[]'; hc.value='';
    combo.appendChild(hc);
    combo.style.maxWidth='none';
    info.appendChild(combo);
    var btn = document.createElement('button');
    btn.type='button'; btn.className='btn btn-danger btn-sm'; btn.textContent='✕';
    btn.onclick=function(){ this.closest('.array-row').remove(); };
    row.appendChild(icon); row.appendChild(info); row.appendChild(btn);
    document.getElementById('activity-rows-' + dayId).appendChild(row);
    row.querySelector('.iti-combo-text').focus();
}

function addFlightRow(dayId) {
    var row = document.createElement('div');
    row.className = 'act-row array-row';
    var icon = document.createElement('div'); icon.style.fontSize='1.1rem'; icon.textContent='✈️';
    var info = document.createElement('div'); info.className='act-info';
    info.style.cssText = 'flex:1;display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;';
    var combo = makeCombo({placeholder:'Route or custom flight…'}, 'flight_route_id[]', '', flOptsJson, false);
    var hids = combo.querySelectorAll('input[type=hidden]');
    if (hids[0]) hids[0].name = 'flight_route_id[]';
    var hc = document.createElement('input'); hc.type='hidden'; hc.name='flight_custom[]'; hc.value='';
    combo.appendChild(hc);
    combo.style.cssText = 'flex:2;min-width:180px;max-width:none;';
    var mkInput = function(name, type, placeholder) {
        var i = document.createElement('input');
        i.type=type; i.name=name; i.placeholder=placeholder||'';
        i.style.cssText='padding:7px 10px;border:1.5px solid var(--grey-lt);border-radius:6px;font-size:.82rem;'+(type==='text'?'min-width:130px;':'');
        return i;
    };
    info.appendChild(combo);
    var airlineCombo = makeCombo({placeholder:'Airline…', name:'airline_company[]'}, '', '', airlineOptsJson, true);
    airlineCombo.style.cssText = 'min-width:160px;max-width:200px;';
    info.appendChild(airlineCombo);
    var fno = mkInput('flight_no[]', 'text', 'Flight no.');
    fno.maxLength = 20; fno.title = 'Flight number, e.g. UI 403 (vouchers, guide)';
    fno.style.minWidth = ''; fno.style.width = '96px'; fno.style.textTransform = 'uppercase';
    info.appendChild(fno);
    // Time selects HH:MM dep → arr
    var hours = [], mins = [];
    for(var h=0;h<24;h++) hours.push((h<10?'0':'')+h);
    for(var m=0;m<60;m+=5) mins.push((m<10?'0':'')+m);
    function mkTimeSelects(nameH, nameM) {
        var wrap = document.createElement('div');
        wrap.style.cssText='display:flex;align-items:center;gap:3px;';
        var sh=document.createElement('select'); sh.name=nameH;
        sh.style.cssText='padding:6px 4px;border:1.5px solid var(--grey-lt);border-radius:6px;font-size:.82rem;width:58px;';
        sh.innerHTML='<option value="">HH</option>'+hours.map(function(v){return'<option value="'+v+'">'+v+'</option>';}).join('');
        var sep=document.createElement('span'); sep.textContent=':'; sep.style.cssText='color:var(--grey-mid);font-weight:700;';
        var sm=document.createElement('select'); sm.name=nameM;
        sm.style.cssText='padding:6px 4px;border:1.5px solid var(--grey-lt);border-radius:6px;font-size:.82rem;width:58px;';
        sm.innerHTML='<option value="">MM</option>'+mins.map(function(v){return'<option value="'+v+'">'+v+'</option>';}).join('');
        wrap.appendChild(sh); wrap.appendChild(sep); wrap.appendChild(sm);
        return wrap;
    }
    var depWrap = mkTimeSelects('dep_h[]','dep_m[]');
    var arrow = document.createElement('span'); arrow.textContent='→'; arrow.style.cssText='color:var(--grey-mid);font-size:.7rem;margin:0 4px;';
    var arrWrap = mkTimeSelects('arr_h[]','arr_m[]');
    var timeWrap = document.createElement('div'); timeWrap.style.cssText='display:flex;align-items:center;gap:3px;';
    timeWrap.appendChild(depWrap); timeWrap.appendChild(arrow); timeWrap.appendChild(arrWrap);
    info.appendChild(timeWrap);
    info.appendChild(makeOaToggle('flight_oa[]'));
    var btn = document.createElement('button');
    btn.type='button'; btn.className='btn btn-danger btn-sm'; btn.textContent='✕';
    btn.onclick=function(){ this.closest('.array-row').remove(); };
    row.appendChild(icon); row.appendChild(info); row.appendChild(btn);
    document.getElementById('flight-rows-' + dayId).appendChild(row);
    row.querySelector('.iti-combo-text').focus();
}

// Wire up combo selection to update hidden id/custom fields
function initCombo(combo) {
    var input = combo.querySelector('.iti-combo-text');
    var drop  = combo.querySelector('.iti-combo-drop');
    if (!input || !drop) return;
    var hidId  = combo.querySelector('input[name$="_id[]"], input[name$="_id"]');
    var hidTxt = combo.querySelector('input[name*="custom"]');
    var opts   = [];
    try { opts = JSON.parse(drop.dataset.opts || '[]'); } catch(e){}
    var filtered = [], focusIdx = -1;
    function renderDrop(q) {
        q = (q||'').trim();
        var words = q.toLowerCase().split(/\s+/).filter(Boolean);
        filtered = words.length ? opts.filter(function(o){
            var label = o.label.toLowerCase();
            return words.every(function(w){ return label.includes(w); });
        }) : opts;
        drop.innerHTML = '';
        var groups = {};
        filtered.forEach(function(o){ if(!groups[o.group]) groups[o.group]=[]; groups[o.group].push(o); });
        Object.keys(groups).forEach(function(g){
            var gh=document.createElement('div'); gh.className='iti-combo-group'; gh.textContent=g; drop.appendChild(gh);
            groups[g].forEach(function(o){
                var el=document.createElement('div'); el.className='iti-combo-opt'; el.textContent=o.label;
                el.addEventListener('mousedown',function(e){
                    e.preventDefault();
                    input.value = o.label;
                    if (hidId)  hidId.value  = o.id || '';
                    if (hidTxt) hidTxt.value = o.id ? '' : o.label;
                    closeDrop();
                });
                drop.appendChild(el);
            });
        });
        focusIdx = -1;
        drop.classList.toggle('open', filtered.length > 0);
        // Flip upward if near bottom
        var rect = combo.getBoundingClientRect();
        if (window.innerHeight - rect.bottom < 240 && rect.top > window.innerHeight - rect.bottom) {
            drop.style.top = 'auto'; drop.style.bottom = 'calc(100% + 2px)';
        } else {
            drop.style.top = 'calc(100% + 2px)'; drop.style.bottom = 'auto';
        }
    }
    function closeDrop(){ drop.classList.remove('open'); }
    input.addEventListener('input', function(){ renderDrop(this.value); if(hidId) hidId.value=''; if(hidTxt) hidTxt.value=this.value; });
    input.addEventListener('focus', function(){ renderDrop(this.value); });
    input.addEventListener('blur',  function(){ setTimeout(closeDrop, 150); });
    combo.querySelector('.iti-combo-arrow').addEventListener('click', function(){
        if(drop.classList.contains('open')){ closeDrop(); } else { input.focus(); renderDrop(input.value); }
    });
}

function toggleOA(checked) {
    document.getElementById('oa-nights-wrap').style.display = checked ? '' : 'none';
    var n = document.getElementById('oa-nights');
    if (n) n.value = checked ? (n.value > 0 ? n.value : '1') : '0';
}

// ── Program Details: unsaved changes ──
// The header SAVE saves the days AND the Program Details panel when it was changed;
// leaving the page with unsaved details asks first.
var progDetailsDirty = false;
// Open day changed since the page loaded (typed, picked, or a button pressed inside its form):
// only then "Save PDF to Dropbox" asks first — the document is built from what is saved.
var dayDirty = false;
(function() {
    var mark = function(e) {
        if (e.target && e.target.closest && e.target.closest('[id^="day-save-form-"]')) dayDirty = true;
    };
    document.addEventListener('input', mark, true);
    document.addEventListener('change', mark, true);
    document.addEventListener('click', function(e) {
        if (e.target && e.target.closest && e.target.closest('[id^="day-save-form-"] button')) mark(e);
    }, true);
})();
function itiSaveDbxOk() {
    if (!dayDirty && !progDetailsDirty) return true;
    var ok = confirm('You changed ' + (dayDirty ? 'the open day' : 'Program Details') + ' without saving: those changes are NOT in the document. '
                   + 'Cancel, press 💾 Save, then Save to Dropbox again — or OK to save the document without them.');
    if (ok) progDetailsDirty = false;   // already answered: no second "leave page?" prompt
    return ok;
}
(function() {
    var f = document.getElementById('prog-details-form');
    if (!f) return;
    var mark = function() { progDetailsDirty = true; };
    f.addEventListener('input', mark);
    f.addEventListener('change', mark);
    f.addEventListener('submit', function() { progDetailsDirty = false; });
    window.addEventListener('beforeunload', function(e) {
        if (!progDetailsDirty) return;
        e.preventDefault();
        e.returnValue = '';
    });
})();

// ── Save current visible day from header button ──
function saveCurrentDay() {
    var btn = document.getElementById('btn-save-current');
    var forms = Array.prototype.slice.call(document.querySelectorAll('[id^="day-save-form-"]'));
    var details = document.getElementById('prog-details-form');
    if (progDetailsDirty && details) forms.push(details);   // Program Details changed: save it too
    if (!forms.length) return;
    if (btn) { btn.disabled = true; btn.textContent = '💾 Saving…'; }

    var i = 0;
    function saveNext() {
        if (i >= forms.length) {
            // All saved — reload to reflect changes
            progDetailsDirty = false;
            window.location.reload();
            return;
        }
        var form = forms[i];
        i++;
        var fd = new FormData(form);
        fetch(form.getAttribute('action'), {
            method: 'POST',
            body: fd,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function(r){
            return r.text();
        }).then(function(){
            saveNext();
        }).catch(function(err){
            if (btn) { btn.disabled = false; btn.textContent = '💾 Save'; }
            alert('Save failed for one of the days. Please try again.\n' + err);
        });
    }
    saveNext();
}

// ── Day nav collapse/expand ──
function toggleDayNav() {
    var grid = document.getElementById('days-grid');
    var btn  = document.getElementById('nav-toggle-btn');
    var collapsed = grid.classList.toggle('nav-collapsed');
    btn.textContent = collapsed ? '▶' : '◀';
    btn.title = collapsed ? 'Expand day list' : 'Collapse day list';
    try { localStorage.setItem('iti_nav_collapsed', collapsed ? '1' : '0'); } catch(e){}
}
// Restore collapse state
(function() {
    try {
        if (localStorage.getItem('iti_nav_collapsed') === '1') {
            document.getElementById('days-grid').classList.add('nav-collapsed');
            var btn = document.getElementById('nav-toggle-btn');
            if (btn) { btn.textContent = '▶'; btn.title = 'Expand day list'; }
        }
    } catch(e){}
})();

// ── Scroll-to-day and active highlight ──
function scrollToDay(dayId) {
    var el = document.getElementById('day-anchor-' + dayId);
    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
    setActiveNav(dayId);
}
function setActiveNav(dayId) {
    document.querySelectorAll('.day-btn').forEach(function(a) {
        a.classList.remove('active');
    });
    var nav = document.getElementById('day-nav-' + dayId);
    if (nav) nav.classList.add('active');
}

// IntersectionObserver: highlight nav as user scrolls
(function() {
    var blocks = document.querySelectorAll('.day-editor-block');
    if (!blocks.length) return;
    // Set first active on load
    var firstId = blocks[0].id.replace('day-anchor-', '');
    setActiveNav(firstId);
    var observer = new IntersectionObserver(function(entries) {
        entries.forEach(function(entry) {
            if (entry.isIntersecting) {
                var id = entry.target.id.replace('day-anchor-', '');
                setActiveNav(id);
                // Scroll nav item into view if needed
                var navBtn = document.getElementById('day-nav-' + id);
                if (navBtn) navBtn.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
        });
    }, { threshold: 0.25, rootMargin: '-60px 0px -60% 0px' });
    blocks.forEach(function(b) { observer.observe(b); });
})();

// ── Ctrl+S to save focused day ──
document.addEventListener('keydown', function(e) {
    if ((e.ctrlKey || e.metaKey) && e.key === 's') {
        e.preventDefault();
        var active = document.querySelector('.day-btn.active');
        if (active) {
            var id = active.id.replace('day-nav-', '');
            var form = document.getElementById('day-save-form-' + id);
            if (form) form.submit();
        }
    }
});

// Scroll to URL anchor day on load
(function() {
    var hash = window.location.hash;
    if (hash && hash.startsWith('#day-anchor-')) {
        var el = document.getElementById(hash.substring(1));
        if (el) setTimeout(function() { el.scrollIntoView({ behavior: 'smooth', block: 'start' }); }, 200);
    }
})();

// ── Drag & drop day reorder via SortableJS ──
(function() {
    var list = document.getElementById('day-sort-list');
    if (!list) return;
    var script = document.createElement('script');
    script.src = 'https://cdnjs.cloudflare.com/ajax/libs/Sortable/1.15.2/Sortable.min.js';
    script.onload = function() {
        Sortable.create(list, {
            handle: '.day-drag-handle',
            animation: 150,
            ghostClass: 'day-sort-ghost',
            onEnd: function() {
                var ids = Array.from(list.querySelectorAll('.day-sort-item'))
                              .map(function(el){ return el.dataset.id; });
                var fd = new FormData();
                fd.append('_sub', 'reorder_days');
                ids.forEach(function(id){ fd.append('order[]', id); });
                fetch('program_edit.php?id=<?= $id ?>', { method:'POST', body: fd })
                    .then(function(r){ return r.json(); })
                    .then(function(){ window.location.reload(); })
                    .catch(function(){ window.location.reload(); });
            }
        });
    };
    document.head.appendChild(script);
})();
</script>
<script>
// Room category: the suggestions follow the lodge chosen in the same day form (it may change without a reload).
(function () {
    var cats = <?= json_encode((object)$room_cat_map, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
    document.querySelectorAll('.room-cat-input').forEach(function (inp) {
        inp.addEventListener('focus', function () {
            var form = inp.form, list = document.getElementById(inp.getAttribute('list'));
            if (!form || !list) return;
            var lid = form.querySelector('input[name="end_lodge_id"]');
            var opts = cats[lid ? lid.value : ''] || [];
            list.innerHTML = '';
            opts.forEach(function (c) { var o = document.createElement('option'); o.value = c; list.appendChild(o); });
        });
    });
})();
</script>
<style>
.day-sort-ghost  { opacity:.4; background:var(--red-lt,#fde8e8); }
.day-drag-handle { touch-action:none; }

/* Day nav collapsed state */
#days-grid.nav-collapsed { grid-template-columns:36px 1fr; gap:12px; }
#days-grid.nav-collapsed #day-nav-panel .nav-hide-when-collapsed { display:none; }
#days-grid.nav-collapsed #day-nav-panel { padding:0; overflow:hidden; }
#days-grid.nav-collapsed #nav-toggle-btn {
    width:32px; height:32px; border:1.5px solid var(--grey-lt) !important;
    background:var(--off-white); border-radius:6px; float:none;
    display:flex; align-items:center; justify-content:center;
    margin:0 auto;
}
</style>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/layout_footer.php'; ?>

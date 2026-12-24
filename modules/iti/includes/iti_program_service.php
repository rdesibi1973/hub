<?php
/**
 * iti_program_service.php — personal programmes for the Agent API (Cowork):
 * create from a sample (proposal), generate the final programme from the
 * booking's Calc, edit header / days, map unknown Calc texts, publish and
 * return the client link (magazine layout).
 *
 * Writes are plans unless $go ("confirm": true in the API). Only personal
 * programmes are changed here; samples stay on the Hub pages.
 * Needs iti_functions.php (+ iti_final.php and the leads Dropbox / Calc
 * services for the Calc actions) — see agent_iti_lib() in agent_api.php.
 */
require_once __DIR__ . '/iti_functions.php';
require_once __DIR__ . '/iti_doc.php';
require_once __DIR__ . '/iti_program_build.php';   // days, inclusions, master data, save as sample

const ITI_PS_LANGS = ['en', 'it', 'fr', 'es', 'de'];

/** ref_number cannot be derived from the request folder: carries the candidates for the API reply (409). */
class ItiRefException extends InvalidArgumentException {
    public $data = [];
    public function __construct(string $msg, array $data = []) { parent::__construct($msg); $this->data = $data; }
}

/** An action reserved to an admin on the Hub (Agent API → 403). */
class ItiForbiddenException extends InvalidArgumentException {}
/** A standard T&C asked on a programme with its own dedicated T&C (409: remove the override first). */
class ItiTermsConflictException extends InvalidArgumentException {}

/** Max length of iti_programs.ref_number (read once from the column, 60 if unknown). */
function iti_ps_ref_max(): int {
    static $max = null;
    if ($max === null) {
        $max = 60;
        try {
            $c = db()->query("SHOW COLUMNS FROM iti_programs LIKE 'ref_number'")->fetch(PDO::FETCH_ASSOC);
            if ($c && preg_match('/\((\d+)\)/', (string)$c['Type'], $m)) $max = (int)$m[1];
        } catch (Throwable $e) {}
    }
    return $max;
}

/**
 * Validate a ref_number (it is also the name of the programme files in the booking folder):
 * trimmed, '' → null, no \ / : * ? " < > |, at most the column length.
 */
function iti_ps_ref_check($v): ?string {
    if ($v === null) return null;
    $v = trim((string)$v);
    if ($v === '') return null;
    if (preg_match('#[\\\\/:*?"<>|]#', $v)) throw new InvalidArgumentException('ref_number: \\ / : * ? " < > | are not allowed (it becomes a file name)');
    if (mb_strlen($v) > iti_ps_ref_max()) throw new InvalidArgumentException('ref_number: max ' . iti_ps_ref_max() . ' characters (' . mb_strlen($v) . ' given)');
    return $v;
}

/** Free wording of the participants line: one line, '' → null, at most 200 characters (the column). */
function iti_ps_pax_label_check($v): ?string {
    if ($v === null) return null;
    $v = trim((string)preg_replace('/\s+/u', ' ', (string)$v));
    if ($v === '') return null;
    if (mb_strlen($v) > 200) throw new InvalidArgumentException('pax_label: max 200 characters (' . mb_strlen($v) . ' given)');
    return $v;
}

/**
 * ref_number of a client programme = the name of the programme Word copy_program put in the
 * request folder, without extension ("01_MarcoCiaolo(OceanoPoint-Roberto)_PumbaSafari").
 * Exactly one copied Word → its name; with $calcFile → the Word of that Calc (same NN_ and
 * programme). None / several → ItiRefException listing the candidates: never guessed.
 * No Word in the folder (copy_program copies the Calc only since 9 Dec 2026) and $calcFallback:
 * the Calc's name without "_Calc.xlsx" — $calcFile when it is an NN_ Calc of the folder, else the
 * single NN_…_Calc.xlsx there ("01_Luxury2paxOct27(6Degree-Roberto)_LUXSimba").
 * Returns ['ref_number', 'source' => 'word'|'calc_file'|'calc', 'file'].
 */
function iti_ps_ref_from_request(PDO $db, int $rid, string $calcFile = '', bool $calcFallback = true): array {
    require_once __DIR__ . '/../../leads/includes/booking_service.php';   // bs_copied_programs, req_folder_path
    require_once __DIR__ . '/../../leads/dropbox_helper.php';
    $st = $db->prepare('SELECT id, practice_code, group_folder, dropbox_url FROM requests WHERE id = ?');
    $st->execute([$rid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $hint = 'Pass fields.ref_number, or calc_file (the Calc of the programme: same NN_ and programme as its Word).';
    if (!$r || trim((string)$r['practice_code']) === '') throw new ItiRefException('ref_number: request ' . $rid . ' has no folder — ' . $hint, ['request_id' => $rid, 'hint' => $hint]);
    $token = null;
    try {
        require_once __DIR__ . '/../../leads/includes/folder_link_service.php';
        $token = dropbox_get_access_token();
        $r = folder_heal($db, $token, $r);   // folder moved outside the Hub: re-linked by its Dropbox id
    } catch (Throwable $e) { /* the listing below reports it */ }
    $folder = trim((string)$r['practice_code']);
    $dir = req_folder_path($r);
    try { $files = dropbox_list_files($token ?? dropbox_get_access_token(), $dir); }
    catch (Throwable $e) { throw new ItiRefException('ref_number: cannot read ' . $dir . ' (' . $e->getMessage() . ') — ' . $hint, ['request_id' => $rid, 'folder' => $dir, 'hint' => $hint]); }

    $progs = bs_copied_programs($files, $folder);
    $words = []; $calcs = [];
    foreach ($progs as $pr) if ($pr['word_present']) $words[] = $pr['word'];
    foreach ($files as $fn) if (sc_is_calc_name($fn)) $calcs[] = $fn;   // *_Calc.xlsx / *_Calc_FIXED.xlsx
    $allCalcs = $calcs;
    $calcs = sc_calc_prefer_fixed($calcs)['names'];                   // FIXED beats the plain one of the same number
    $data = ['request_id' => $rid, 'folder' => $dir, 'word_candidates' => $words, 'calc_files' => $calcs, 'hint' => $hint];

    // Programme Calcs of the folder (NN_…_Calc.xlsx): the ref when no programme Word is there.
    $isNn = function ($fn) { return (bool)preg_match('/^\d{1,3}_.+_calc(_fixed)?\.xlsx$/i', $fn); };
    $nnCalcs = array_values(array_filter($calcs, $isNn));
    $nnAll   = array_values(array_filter($allCalcs, $isNn));   // an explicit calc_file may be the superseded plain one

    $calcFile = basename(trim($calcFile));
    if ($calcFile !== '') {
        $pick = null;
        foreach ($progs as $pr) if ($pr['calc'] !== null && strcasecmp($pr['calc'], $calcFile) === 0) $pick = $pr;
        if ($pick && $pick['word'] !== null && $pick['word_present']) {
            $file = $pick['word']; $source = 'calc_file';
        } elseif ($calcFallback && ($i = array_search(strtolower($calcFile), array_map('strtolower', $nnAll), true)) !== false) {
            $file = $nnAll[$i]; $source = 'calc_file';       // no Word next to it: the Calc's own name
        } elseif ($pick && $pick['word'] !== null) {
            $file = $pick['word']; $source = 'calc_file';    // expected Word name (as before 9 Dec 2026)
        } else {
            throw new ItiRefException('ref_number: calc_file "' . $calcFile . '" is not a programme Calc copied by copy_program in this folder', $data);
        }
    } elseif (count($words) === 1) {
        $file = $words[0]; $source = 'word';
    } elseif (!$words && $calcFallback && count($nnCalcs) === 1) {
        $file = $nnCalcs[0]; $source = 'calc';
    } else {
        throw new ItiRefException('ref_number: ' . (count($words) ? count($words) . ' programme Words' : 'no programme Word')
                                  . ($calcFallback && !$words && $nnCalcs ? ' and ' . count($nnCalcs) . ' programme Calcs' : '')
                                  . ' copied by copy_program in ' . $dir . ' — ' . $hint, $data);
    }
    $ref = preg_replace('/(_calc(_fixed)?\.xlsx|\.docx?)$/i', '', $file);
    try { $ref = iti_ps_ref_check($ref); }
    catch (InvalidArgumentException $e) { throw new ItiRefException($e->getMessage() . ' — derived from ' . $file . '. ' . $hint, $data); }
    return ['ref_number' => $ref, 'source' => $source, 'file' => $file];
}

/**
 * File name of a programme document saved by the API: <ref_number>.docx / .pdf, guide sheet
 * <ref_number>_Guida.pdf / .docx. Null when the programme has no ref_number.
 * $noPrices (iti_export_file() no_prices): <ref_number>_SenzaPrezzi.pdf / .docx — fixed Italian suffix in every
 * language (internal folder name), so the file with prices is never overwritten. Ignored for the guide.
 */
function iti_ps_document_name(array $p, string $format, bool $noPrices = false): ?string {
    $ref = trim((string)($p['ref_number'] ?? ''));
    if ($ref === '') return null;
    $format = strtolower(trim($format));
    if ($format === 'guide') return $ref . '_Guida.pdf';
    if ($format === 'guide_docx' || $format === 'guide_word') return $ref . '_Guida.docx';
    return $ref . ($noPrices ? '_SenzaPrezzi' : '') . '.' . ($format === 'docx' || $format === 'word' ? 'docx' : 'pdf');
}

/** A programme file not saved to Dropbox: HTTP code and data for the API reply. */
class ItiSaveException extends RuntimeException {
    public $http = 400;
    public $data = [];
    public function __construct(string $msg, int $http = 400, array $data = []) { parent::__construct($msg); $this->http = $http; $this->data = $data; }
}

/**
 * Upload a generated programme file ($f from iti_export_file() / voucher_render_file(): name, format, content)
 * to Dropbox, by default into the folder of the programme's request. Shared by the Agent API
 * (iti_document / iti_vouchers with save / request_id / folder_path) and iti_ps_save_client_document().
 * $opt: folder_path (full Dropbox path), request_id (that request's folder), save_as (file name), overwrite.
 * An existing file is kept unless overwrite (409); Dropbox keeps the replaced version in its history.
 * Logged on the request timeline. Returns ['path', 'name', 'overwritten', 'request_id'].
 */
function iti_ps_save_file(PDO $db, int $pid, array $f, array $opt = array()): array {
    require_once __DIR__ . '/../../leads/dropbox_constants.php';   // DROPBOX_* keys: not every caller loads them (program_edit.php)
    require_once __DIR__ . '/../../leads/dropbox_helper.php';
    require_once __DIR__ . '/../../leads/includes/booking_service.php';   // req_folder_path(), timeline_log()
    $p   = iti_get_program($pid);
    $dir = rtrim(trim((string)($opt['folder_path'] ?? '')), '/');
    $rid = (int)($opt['request_id'] ?? 0);
    if ($dir === '' && $rid <= 0) {
        $rid = (int)($p['lead_request_id'] ?? 0);
        if ($rid <= 0) throw new ItiSaveException('Program ' . $pid . ' has no linked Hub request — pass request_id or folder_path', 409);
    }
    $token = dropbox_get_access_token();
    if ($dir !== '') {
        if ($dir[0] !== '/') throw new ItiSaveException('folder_path must be a full Dropbox path starting with /');
        if (!dropbox_path_exists($token, $dir)) throw new ItiSaveException('folder_path ' . $dir . ' not found in Dropbox', 404);
    } else {
        $st = $db->prepare('SELECT id, practice_code, group_folder, dropbox_url FROM requests WHERE id = ?');
        $st->execute([$rid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new ItiSaveException('Request ' . $rid . ' not found', 404);
        if (trim((string)$r['practice_code']) === '') throw new ItiSaveException('Request ' . $rid . ' has no folder — pass folder_path', 409);
        // Moved outside the Hub: re-linked by its Dropbox id; no id stored yet: searched by folder name.
        require_once __DIR__ . '/../../leads/includes/folder_link_service.php';
        $r   = folder_heal($db, $token, $r);
        $fl  = $r['_folder'];
        if ($fl['state'] === 'deleted') throw new ItiSaveException($fl['error'] . ' — pass folder_path', 404);
        $dir = (string)($fl['path'] ?? '');
        if ($dir === '') {
            $dir = (string)dropbox_find_folder($token, $r['practice_code']);
            if ($dir === '') throw new ItiSaveException('Folder ' . $r['practice_code'] . ' not found in Dropbox — pass folder_path', 404);
        }
    }
    $name = trim((string)($opt['save_as'] ?? '')) ?: $f['name'];
    $name = trim(str_replace(array('/', '\\', ':', '*', '?', '"', '<', '>', '|'), '_', $name));
    if (!preg_match('/\.' . preg_quote($f['format'], '/') . '$/i', $name)) $name .= '.' . $f['format'];
    $path      = $dir . '/' . $name;
    $overwrite = !empty($opt['overwrite']);
    $exists    = dropbox_path_exists($token, $path);
    if ($exists && !$overwrite) {
        throw new ItiSaveException('File already exists: ' . $path, 409,
            array('path' => $path, 'hint' => 'Use save_as for another name, or "overwrite": true (Dropbox keeps the old version).'));
    }
    try {
        $meta = dropbox_upload_text($token, $path, $f['content'], $overwrite ? 'overwrite' : 'add');
    } catch (RuntimeException $e) {
        throw new ItiSaveException($e->getMessage(), 502, array('path' => $path));
    }
    $saved = $meta['path_display'] ?? $path;
    $tlRid = (int)($p['lead_request_id'] ?? 0) ?: $rid;
    if ($tlRid > 0) {
        timeline_log($tlRid, 'program_update', 'Program file saved: ' . $name,
                     array('refs' => array('program_id' => $pid, 'dropbox_path' => $saved)));
    }
    return array('path' => $saved, 'name' => $name, 'overwritten' => $exists, 'request_id' => $tlRid ?: null);
}

/**
 * The client document of a personal programme into its request's Dropbox folder, as <Ref. Number>.pdf for a
 * direct client (folder "(…-Drct)") or <Ref. Number>.docx for an agency (the editable copy). Replaces a file
 * of the same name (Dropbox keeps the old version). Called by program_final.php after Generate / Regenerate and by
 * program_edit.php "Save PDF / Word to Dropbox" (after the program was edited by hand).
 * Throws on a missing request / Ref. Number, supplier names in an imported programme, or Dropbox errors.
 * Returns iti_ps_save_file()'s array + 'format' (pdf / docx) and 'variant' (direct / agency).
 */
function iti_ps_save_client_document(PDO $db, int $pid): array {
    require_once __DIR__ . '/iti_terms.php';
    require_once __DIR__ . '/iti_import_service.php';   // supplier guard on imported programmes
    require_once __DIR__ . '/iti_export.php';
    $p = iti_get_program($pid);
    if (!$p) throw new InvalidArgumentException('Program ' . $pid . ' not found');
    $rid = (int)($p['lead_request_id'] ?? 0);
    if ($rid <= 0) throw new ItiSaveException('Program ' . $pid . ' is not linked to a Hub request', 409);
    $variant = iti_terms_variant_for_request($db, $rid) === 'direct' ? 'direct' : 'agency';
    $format  = $variant === 'direct' ? 'pdf' : 'docx';
    $name    = iti_ps_document_name($p, $format);
    if ($name === null) throw new ItiSaveException('Program ' . $pid . ' has no Ref. Number (the file name) — set it in Program Details', 409);
    iti_im_guard_document($db, $pid, '');
    $f = iti_export_file($pid, '', $format);
    $f['name'] = $name;
    return iti_ps_save_file($db, $pid, $f, array('overwrite' => true)) + array('format' => $format, 'variant' => $variant);
}

/** Public / internal links of a programme ($lang = display language). */
function iti_ps_links(array $p, string $lang = ''): array {
    $lang = $lang !== '' ? $lang : (string)($p['display_language'] ?? 'it');
    $base = ITI_MODULE_URL;
    $out = [
        'preview' => $base . '/program_doc.php?id=' . (int)$p['id'] . '&lang=' . $lang,
        'edit'    => $base . '/program_edit.php?id=' . (int)$p['id'],
        'word'    => $base . '/export_mag_word.php?id=' . (int)$p['id'] . '&lang=' . $lang,
        'pdf'     => $base . '/export_mag_word.php?id=' . (int)$p['id'] . '&lang=' . $lang . '&format=pdf',
        'guide'   => ($p['program_type'] ?? '') === 'personal' ? $base . '/export_mag_word.php?id=' . (int)$p['id'] . '&lang=' . $lang . '&format=guide' : null,
        'guide_word' => ($p['program_type'] ?? '') === 'personal' ? $base . '/export_mag_word.php?id=' . (int)$p['id'] . '&lang=' . $lang . '&format=guide_docx' : null,
        'public'  => null,
        'agency'  => null,
    ];
    if (($pub = iti_public_url($p)) !== '') $out['public'] = $pub . '&lang=' . $lang;   // personal: always (token on first use)
    if (($ag = iti_agency_url($p)) !== '') $out['agency'] = $ag . '&lang=' . $lang;    // personal: the same page without prices, for agencies
    return $out;
}

/** Compact programme for the API: header, links and the days as the client sees them. */
function iti_ps_program_out(PDO $db, int $id, string $lang = ''): array {
    $p = iti_get_program($id);
    if (!$p) throw new InvalidArgumentException('Program ' . $id . ' not found');
    $lang = in_array($lang, ITI_PS_LANGS, true) ? $lang : (in_array($p['display_language'] ?? '', ITI_PS_LANGS, true) ? $p['display_language'] : 'it');
    $D = iti_doc_data($id, $lang);
    $paxLabels = [];
    foreach (ITI_PS_LANGS as $l) $paxLabels['pax_label_' . $l] = $p['pax_label_' . $l] ?? null;
    $days = [];
    foreach ($D['days'] as $d) {
        $days[] = ['day' => $d['n'], 'date' => $d['date'] ?? null, 'title' => $d['title'], 'destination' => $d['dest'], 'lodge' => $d['lodge'], 'room' => $d['room'],
                   'lodge_kind' => ($d['lodge_kind'] ?? '') !== '' ? $d['lodge_kind'] : null,   // "Rifugio" for a hut night
                   'room_category' => $d['room_category'] ?? '', 'meals' => $d['meals'], 'flights' => $d['flights'] ?? [], 'transfers' => $d['transfers'], 'activities' => $d['activities'],
                   'narrative' => $d['narrative'], 'lodge_photos' => count($d['lodge_photos']), 'dest_photo' => $d['dest_photo'] !== ''];
    }
    return [
        'id' => (int)$p['id'], 'type' => $p['program_type'], 'stage' => $p['stage'] ?? null, 'status' => $p['status'],
        'ref_number' => isset($p['ref_number']) && $p['ref_number'] !== '' ? $p['ref_number'] : null,
        'safari_type' => $D['safari_type'],
        // Cover: the one chosen for the programme (null = automatic), and the photo the documents use.
        'cover_photo' => !empty($p['cover_photo']) ? $p['cover_photo'] : null,
        'cover' => !empty($p['cover_photo']) ? $p['cover_photo'] : ($D['cover'] !== '' ? $D['cover'] : null),
        // Tip note: switched on for the programme, and the day it lands on in this language (null = none) — check before iti_document.
        'show_tip_note' => (int)($p['show_tip_note'] ?? 1), 'tip_note_day' => $D['tip_note_day'],
        'country' => $D['country'],   // own column, else from the destinations
        // Imported from a partner's text: internal only, never printed (the supplier guard checks the texts).
        'source' => !empty($p['source_supplier']) ? ['supplier' => $p['source_supplier'], 'file' => $p['source_file'] ?? null] : null,
        'sample_id' => $p['sample_program_id'] ? (int)$p['sample_program_id'] : null,
        'lead_request_id' => isset($p['lead_request_id']) && $p['lead_request_id'] ? (int)$p['lead_request_id'] : null,
        'title' => $D['title'], 'subtitle' => $D['subtitle'], 'intro' => $D['intro'], 'language' => $lang,
        'currency' => $p['display_currency'] ?? null, 'start_date' => $p['start_date'] ?? null,
        'dates_indicative' => (int)($p['dates_indicative'] ?? 0),
        'pax_open' => (int)($p['pax_open'] ?? 0),   // participants not fixed: no number and no total on the documents
        'pax_label' => $D['pax_label'] !== '' ? $D['pax_label'] : null,   // wording printed in this language instead of the number
        'pax_adults' => (int)($p['pax_adults'] ?? 0), 'pax_teens' => (int)($p['pax_teens'] ?? 0), 'pax_children' => (int)($p['pax_children'] ?? 0),
        'duration' => $D['duration'], 'published' => iti_program_is_public($p),   // personal: always, until cancelled
        'prices' => $D['prices'], 'price_notes' => $D['price_notes'],
        // The guests' international flights (Calc / fields.arrival / departure): raw text + parsed (flight_no, codes,
        // date, times, day it is printed on); null = not given. Also a line in that day's flights.
        'arrival' => $D['intl_flights']['arrival'] ?? null, 'departure' => $D['intl_flights']['departure'] ?? null,
        'included' => $D['incl'], 'excluded' => $D['excl'], 'terms' => iti_ps_terms_out($db, $p), 'days' => $days,
        // Activity / lodge / destination texts missing in this language: the documents leave them out, never English.
        'missing_texts' => $D['missing_texts'],
        'structure' => iti_pb_days_raw($db, $id),   // the days as stored (ids), same shape iti_set_days takes
        'links' => iti_ps_links($p, $lang),
    ] + $paxLabels;
}

/** Samples Cowork can start from: id, Calc code, titles, days, route. */
function iti_ps_samples(PDO $db, string $q = ''): array {
    iti_ensure_doc_columns();   // safari_type
    $sql = "SELECT id, hub_program_code, title_it, title_en, subtitle_it, subtitle_en, display_language, duration_days, safari_type
              FROM iti_programs WHERE program_type = 'sample' AND status <> 'cancelled'";
    $args = [];
    if ($q !== '') { $sql .= ' AND (title_it LIKE ? OR title_en LIKE ? OR hub_program_code LIKE ?)'; $l = "%$q%"; array_push($args, $l, $l, $l); }
    $st = $db->prepare($sql . ' ORDER BY title_it, title_en');
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = ['id' => (int)$r['id'], 'code' => $r['hub_program_code'], 'title' => $r['title_it'] ?: $r['title_en'],
                  'route' => $r['subtitle_it'] ?: $r['subtitle_en'], 'language' => $r['display_language'], 'days' => (int)$r['duration_days'],
                  'safari_type' => iti_safari_type($r)];   // trekking = the Kilimanjaro / Meru climbs
    }
    return $out;
}

/** Price table + notes of the programme document and the room type of each night (read by iti_doc_data()), added once if missing. */
function iti_ps_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        iti_add_column('iti_programs', 'price_table_json', 'TEXT NULL DEFAULT NULL');
        foreach (ITI_PS_LANGS as $l) iti_add_column('iti_programs', 'price_notes_' . $l, 'TEXT NULL DEFAULT NULL');
        iti_ensure_doc_columns();   // pax_teens, room_type
        iti_ensure_country_schema();   // country, source_supplier (imported programmes)
        iti_transfers_schema(db());   // day transfers: translations + catalogue link (DDL, before any transaction)
    } catch (PDOException $e) {
        error_log('iti_ps_schema: ' . $e->getMessage());
    }
}

/** Header fields an agent may set, limited to the columns the live table really has. */
function iti_ps_header_fields(): array {
    iti_ps_schema();
    iti_ensure_trek_schema();   // cover_photo
    $f = ['ref_number', 'safari_type', 'show_tip_note', 'cover_photo', 'country', 'display_language', 'display_currency', 'start_date', 'dates_indicative', 'pax_open', 'pax_adults', 'pax_teens', 'pax_children', 'price_table_json', 'price_notes'];
    foreach (ITI_PS_LANGS as $l) foreach (['title', 'subtitle', 'intro', 'price_notes', 'pax_label'] as $k) $f[] = $k . '_' . $l;
    return array_values(array_intersect($f, iti_table_columns('iti_programs')));
}

/** Normalise / validate header values; returns [column => value]. */
function iti_ps_header_values(array $fields): array {
    unset($fields['terms_variant']);   // handled by iti_ps_update_program()
    $allowed = iti_ps_header_fields();
    $bad = array_values(array_diff(array_keys($fields), $allowed));
    if ($bad) throw new InvalidArgumentException('Not editable: ' . implode(', ', $bad) . ' — allowed: ' . implode(', ', $allowed));
    $out = [];
    foreach ($fields as $k => $v) {
        if ($k === 'display_language' && !in_array($v, ITI_PS_LANGS, true)) throw new InvalidArgumentException('display_language: en|it|fr|es|de');
        if ($k === 'display_currency' && !in_array($v, ['USD', 'EUR'], true)) throw new InvalidArgumentException('display_currency: USD|EUR');
        if ($k === 'safari_type' && !in_array($v, ITI_SAFARI_TYPES, true)) throw new InvalidArgumentException('safari_type: ' . implode(' | ', ITI_SAFARI_TYPES));
        if ($k === 'cover_photo') { $out[$k] = iti_ps_cover_photo($v); continue; }
        if ($k === 'start_date') {
            if ($v !== null && $v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v)) throw new InvalidArgumentException('start_date: YYYY-MM-DD');
            $v = $v === '' ? null : $v;
        }
        if ($k === 'ref_number') { $out[$k] = iti_ps_ref_check($v); continue; }
        if (strpos($k, 'pax_label_') === 0) { $out[$k] = iti_ps_pax_label_check($v); continue; }
        if ($k === 'country') {   // "KE", "TZ+KE"; null / "" = from the destinations
            $out[$k] = ($v === null || trim((string)$v) === '') ? null : implode('+', iti_country_list($v));
            continue;
        }
        if ($k === 'pax_adults' || $k === 'pax_teens' || $k === 'pax_children') $v = max(0, min(60, (int)$v));
        if ($k === 'show_tip_note' || $k === 'dates_indicative' || $k === 'pax_open') {   // tip note on the last safari day / dates only indicative / participants not fixed on the client documents
            if (!in_array($v, [0, 1, true, false, '0', '1'], true)) throw new InvalidArgumentException($k . ': 0 | 1');
            $v = (int)(bool)$v;
        }
        if ($k === 'price_table_json') {
            // [{"label": "2 partecipanti", "price": 2905, "currency": "USD"}, …]
            if (is_string($v)) $v = json_decode($v, true);
            if ($v !== null && !is_array($v)) throw new InvalidArgumentException('price_table_json: list of {label, price, currency}');
            $v = $v ? json_encode(array_values($v), JSON_UNESCAPED_UNICODE) : null;
        }
        if (is_string($v)) $v = trim($v);
        $out[$k] = $v;
    }
    return $out;
}

/**
 * Cover photo of a programme: null / "" = automatic (the park of most days, else the destination of most
 * nights); "destination:21" / "lodge:154" = that row's first photo ("destination:21:3" = its 3rd); else an
 * https URL. Returns the URL or null.
 */
function iti_ps_cover_photo($v): ?string {
    $v = trim((string)($v ?? ''));
    if ($v === '') return null;
    if (preg_match('/^(destination|lodge):(\d+)(?::(\d+))?$/', $v, $m)) {
        $st = db()->prepare($m[1] === 'lodge' ? 'SELECT * FROM iti_lodges WHERE id = ?' : 'SELECT * FROM iti_destinations WHERE id = ?');
        $st->execute([(int)$m[2]]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new InvalidArgumentException('cover_photo: ' . $m[1] . ' ' . $m[2] . ' not found');
        $photos = $m[1] === 'lodge' ? iti_photos_decode($r['photos'] ?? null) : iti_dest_photos($r);
        $n = max(1, (int)($m[3] ?? 1));
        if (!isset($photos[$n - 1])) throw new InvalidArgumentException('cover_photo: ' . $m[1] . ' ' . $m[2] . ' has ' . count($photos) . ' photo(s)');
        return $photos[$n - 1];
    }
    if (!preg_match('~^https://\S+$~i', $v) || mb_strlen($v) > 255) throw new InvalidArgumentException('cover_photo: an https URL (max 255), "destination:<id>[:<n>]", "lodge:<id>[:<n>]", or null for automatic');
    return $v;
}

/** A personal programme row, or an error (samples are not changed through the API). */
function iti_ps_personal(int $id): array {
    $p = iti_get_program($id);
    if (!$p) throw new InvalidArgumentException('Program ' . $id . ' not found');
    if ($p['program_type'] !== 'personal') throw new InvalidArgumentException('Program ' . $id . ' is a sample — duplicate it with iti_create_personal first');
    return $p;
}

/**
 * A programme whose content the API may edit: personal, or a sample (templates for new
 * programmes: texts, days, inclusions — no client data, see iti_ps_sample_client_fields()).
 */
function iti_ps_editable(int $id): array {
    $p = iti_get_program($id);
    if (!$p) throw new InvalidArgumentException('Program ' . $id . ' not found');
    if (!in_array($p['program_type'], ['personal', 'sample'], true)) throw new InvalidArgumentException('Program ' . $id . ' is not a personal programme or a sample');
    return $p;
}

/** Header fields that belong to a client trip: not set on a sample. */
function iti_ps_sample_client_fields(array $keys): array {
    return array_values(array_filter($keys, function ($k) {
        return in_array($k, ['ref_number', 'start_date', 'dates_indicative', 'pax_open', 'pax_adults', 'pax_teens', 'pax_children',
                             'price_table_json', 'price_notes', 'lead_request_id', 'terms_variant', 'terms_id'], true)
            || strpos($k, 'price_notes_') === 0 || strpos($k, 'pax_label_') === 0;
    }));
}

/**
 * Proposal for a client: a copy of a sample, or a blank programme (no sample_id) for trips with
 * no matching sample. $in: sample_id?, lead_request_id?, calc_file?, fields? {ref_number, title_<lang>, subtitle_<lang>,
 * intro_<lang>, safari_type (private | group | beach | trekking; default from the sample / climb route / GRP tags), show_tip_note (0 | 1; default from the sample, else 0 for a trek, else 1), cover_photo, start_date, pax_adults, pax_teens (under 16), pax_children (under 12), pax_open (0 | 1), pax_label_<lang>, display_language, display_currency,
 * price_table_json, price_notes_<lang>}, days? [day items, see iti_program_build.php] (replace
 * the sample's days), price_level? (rack | sto | stospec | custom + custom_markup | none; default the request's level:
 * per-person prices 2–6 pax + notes from the sample's Calc template, iti_price_service.php).
 * Blank programme: title_<display_language> and days[] are required.
 */
function iti_ps_create_personal(PDO $db, array $in, string $who, bool $go): array {
    iti_ps_schema();          // before anything caches the column list
    iti_ensure_final_schema();
    $sid = (int)($in['sample_id'] ?? 0);
    $s = $sid ? iti_get_program($sid) : null;
    if ($sid && (!$s || $s['program_type'] !== 'sample')) throw new InvalidArgumentException('sample_id: not a sample program (see iti_samples)');
    $tv = isset($in['fields']['terms_variant']) ? strtolower(trim((string)$in['fields']['terms_variant'])) : 'auto';
    if (!in_array($tv, ['direct', 'agency', 'auto'], true)) throw new InvalidArgumentException('terms_variant: direct | agency | auto');
    $set = iti_ps_header_values(isset($in['fields']) && is_array($in['fields']) ? $in['fields'] : []);
    $set['stage'] = 'proposal';
    if (!empty($in['lead_request_id'])) {
        $st = $db->prepare('SELECT id, customer_name FROM requests WHERE id = ?');
        $st->execute([(int)$in['lead_request_id']]);
        $req = $st->fetch(PDO::FETCH_ASSOC);
        if (!$req) throw new InvalidArgumentException('lead_request_id ' . (int)$in['lead_request_id'] . ' not found');
        $set['lead_request_id'] = (int)$req['id'];
    }
    // Ref. number = the programme Word copy_program put in the request folder (fields.ref_number wins),
    // never the sample's. Not derivable → ItiRefException (409 with the candidates).
    $ref = ['ref_number' => $set['ref_number'] ?? null, 'source' => isset($set['ref_number']) ? 'fields' : null];
    if ($ref['ref_number'] === null && isset($set['lead_request_id'])) {
        $ref = iti_ps_ref_from_request($db, $set['lead_request_id'], (string)($in['calc_file'] ?? ''));
    }
    $set['ref_number'] = $ref['ref_number'];
    $days = isset($in['days']) && is_array($in['days']) ? array_values($in['days']) : null;
    $items = [];
    foreach ((array)$days as $i => $d) {   // validate now, so a dry run reports the errors
        try { $items[] = iti_pb_day_item($db, (array)$d); }
        catch (InvalidArgumentException $e) { throw new InvalidArgumentException('days[' . $i . '] (day ' . ($i + 1) . '): ' . $e->getMessage()); }
    }
    if ($s) {
        $lang = $set['display_language'] ?? $s['display_language'];
        // A copy keeps the sample's title unless one is given ("(copy)" is for the Hub button only).
        foreach (ITI_PS_LANGS as $l) if (!array_key_exists('title_' . $l, $set)) $set['title_' . $l] = $s['title_' . $l];
        $plan = ['sample' => ['id' => $sid, 'title' => iti_doc_pick($s, 'title', $lang), 'days' => (int)$s['duration_days']], 'set' => $set];
    } else {
        $lang = $set['display_language'] ?? 'it';
        $set['display_language'] = $lang;
        if (trim((string)($set['title_' . $lang] ?? '')) === '') throw new InvalidArgumentException('Blank program: fields.title_' . $lang . ' is required');
        if (!$items) throw new InvalidArgumentException('Blank program: days[] is required');
        foreach (ITI_PS_LANGS as $l) if (!isset($set['title_' . $l]) || $set['title_' . $l] === '') $set['title_' . $l] = $set['title_' . $lang];   // NOT NULL columns
        if (!isset($set['safari_type'])) $set['safari_type'] = iti_safari_type_auto($db, $set);   // GRP in ref / request folder → group
        $plan = ['sample' => null, 'set' => $set];
    }
    if ($days !== null) $plan['days'] = count($items);
    $plan['ref_number'] = $ref['ref_number'];
    // private | group | beach | trekking: given, else from the sample, the climb routes and the GRP tags (iti_duplicate_program() applies the same rule).
    $plan['safari_type'] = $set['safari_type'] ?? iti_safari_type_auto($db, $set, $s);
    // A trek: no safari-guide tip note (unless given); a copy of a safari sample swaps the tip line of "not included".
    if ($plan['safari_type'] === 'trekking' && !array_key_exists('show_tip_note', $set)) $set['show_tip_note'] = 0;
    $trekSwap = $s && (($plan['safari_type'] === 'trekking') !== (iti_safari_type($s) === 'trekking'));
    if ($trekSwap) $plan['excluded_standard'] = iti_trek_sync_inclusions($db, $sid, false, $plan['safari_type']);   // what changes on the copy
    $plan['ref_source'] = $ref['source'] !== null ? $ref['source'] . (isset($ref['file']) ? ': ' . $ref['file'] : '') : null;
    // T&C of the linked request's channel: direct client (Drct) 60 days, agency 45 days.
    $plan['terms_variant'] = $tv !== 'auto' ? $tv : (isset($set['lead_request_id']) ? iti_terms_variant_for_request($db, $set['lead_request_id']) : null);
    if ($tv === 'auto' && isset($set['lead_request_id'])) {   // the agency's own version first (agencies.iti_terms_id)
        $fr = iti_terms_for_request($db, $set['lead_request_id']);
        $plan['terms_name'] = $fr['row']['name'] ?? null;
        $plan['terms_source'] = $fr['source'];
    }
    // Price table at a price level (iti_price_service.php): price_level given (rack | sto | stospec | custom + custom_markup),
    // else the linked request's (direct client → rack, else its agency's); "none" or fields.price_table_json = no automatic table.
    if ($s && !array_key_exists('price_table_json', $set)) {
        require_once __DIR__ . '/iti_price_service.php';
        $lvlIn = isset($in['price_level']) ? strtolower(trim((string)$in['price_level'])) : null;
        $pp = iti_price_plan($db, $s, $lvlIn, $in['custom_markup'] ?? null, isset($set['lead_request_id']) ? (int)$set['lead_request_id'] : null, $lang);
        if ($pp !== null) {
            $plan['prices'] = array_diff_key($pp, ['notes' => 1]) + ['notes' => $pp['notes'][$lang] ?? null];
            $cols = iti_table_columns('iti_programs');
            foreach (iti_price_set($pp) as $k => $v) if (in_array($k, $cols, true) && !array_key_exists($k, $set)) $set[$k] = $v;   // given notes win
        }
    }
    if (!$go) return $plan;

    try {
        if ($s) {                                            // iti_duplicate_program / iti_pb_set_days: own transactions
            $id = iti_duplicate_program($sid, 'personal', $who, $set);
            if ($days !== null) iti_pb_set_days($db, $id, $days, true);
            if ($trekSwap) iti_trek_sync_inclusions($db, $id, true);   // the copy's tip line of "not included"
        } else {
            $db->beginTransaction();
            $id = iti_ps_insert_blank($db, $set, $items, $who);
            $db->commit();
        }
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    if ($tv !== 'auto' || !empty($set['lead_request_id'])) iti_terms_apply($db, $id, $tv !== 'auto' ? $tv : null);
    // A copy in a language the sample does not have (most samples: no Spanish / German): fill it with AI (30 Nov 2026).
    $translation = null;
    if ($s) {
        require_once __DIR__ . '/iti_translate.php';
        $translation = iti_translate_fill($id, $lang, ['request_id' => $set['lead_request_id'] ?? null, 'user' => ['id' => null, 'username' => $who]]);
    }
    if (!empty($set['lead_request_id'])) {
        require_once __DIR__ . '/../../leads/includes/timeline_service.php';
        timeline_log((int)$set['lead_request_id'], 'program_update', 'Personal program created (#' . $id . ')',
                     ['body' => $s ? 'From sample #' . $sid . ': ' . iti_doc_pick($s, 'title', $lang) : 'Built day by day (' . count($items) . ' days)',
                      'refs' => ['program_id' => $id]]);
        require_once __DIR__ . '/iti_confirmed_service.php';
        iti_conf_after_change($db, $id);   // one program per number (01, 02…) in the request
    }
    $out = iti_ps_program_out($db, $id, $lang);
    // Sample transfers still free text after the copy (iti_duplicate_program() links the certain ones): to link by hand.
    $unlinked = $s ? iti_tr_link_free_texts($db, $id, false)['unlinked'] : [];
    // program_id + links at the top too: callers looked for them there and found null.
    return $plan + ['program_id' => $id, 'links' => $out['links'], 'terms' => $out['terms'], 'translation' => $translation,
                    'transfers_unlinked' => $unlinked, 'program' => $out];
}

/**
 * Insert a blank personal programme: header $set (validated columns) + the days ($items from
 * iti_pb_day_item()). The caller holds the transaction. Returns the new id.
 */
function iti_ps_insert_blank(PDO $db, array $set, array $items, string $who): int {
    $row = $set + ['program_type' => 'personal', 'status' => 'draft', 'created_by' => $who, 'duration_days' => count($items),
                   'is_published' => 0, 'brand' => 'savannah_explorers'];
    $row = array_intersect_key($row, array_flip(iti_table_columns('iti_programs')));
    $db->prepare('INSERT INTO iti_programs (`' . implode('`,`', array_keys($row)) . '`) VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')
       ->execute(array_values($row));
    $id = (int)$db->lastInsertId();
    foreach ($items as $i => $it) {
        $db->prepare('INSERT INTO iti_program_days (program_id, day_number) VALUES (?, ?)')->execute([$id, $i + 1]);
        iti_pb_day_write($db, (int)$db->lastInsertId(), $it);
    }
    iti_pb_renumber($db, $id);
    return $id;
}

/**
 * Change header fields of a personal programme; returns the diff. Besides the columns,
 * fields.terms_variant = direct | agency | auto (auto = from the linked request: its agency's own
 * version first) picks the standard T&C version, or fields.terms_id = one active standard version
 * (iti_terms_list); not both, and neither with a dedicated T&C override (ItiTermsConflictException → 409).
 */
function iti_ps_update_program(PDO $db, int $id, array $fields, bool $go): array {
    $p = iti_ps_editable($id);
    if ($p['program_type'] === 'sample' && ($bad = iti_ps_sample_client_fields(array_keys($fields)))) {
        throw new InvalidArgumentException('Program ' . $id . ' is a sample — client fields not set on a sample: ' . implode(', ', $bad));
    }
    require_once __DIR__ . '/iti_terms.php';
    $variant = null;
    if (array_key_exists('terms_variant', $fields) && array_key_exists('terms_id', $fields)) {
        throw new InvalidArgumentException('terms_variant and terms_id: give one of them, not both');
    }
    if (array_key_exists('terms_variant', $fields)) {
        $variant = strtolower(trim((string)$fields['terms_variant']));
        if (!in_array($variant, ['direct', 'agency', 'auto'], true)) throw new InvalidArgumentException('terms_variant: direct | agency | auto');
        unset($fields['terms_variant']);
    }
    $termsId = null;   // a specific standard version (iti_terms_list), 30 Nov 2026
    if (array_key_exists('terms_id', $fields)) {
        $termsId = (int)$fields['terms_id'];
        unset($fields['terms_id']);
        if (!iti_terms_standard_row($db, $termsId)) throw new InvalidArgumentException('terms_id ' . $termsId . ': not an active standard T&C version (see iti_terms_list)');
        if (iti_terms_has_override($db, $id)) throw new ItiTermsConflictException('Program ' . $id . ' has its own dedicated T&C: remove it first (iti_terms_override with "remove": true)');
    }
    $lead = false;   // false = not asked; null = remove the link
    if (array_key_exists('lead_request_id', $fields)) {
        iti_ensure_lead_link();
        $lead = (int)$fields['lead_request_id'] ?: null;
        unset($fields['lead_request_id']);
        if ($lead && !iti_get_lead_request($lead)) throw new InvalidArgumentException('lead_request_id ' . $lead . ' not found');
    }
    // The guests' international flights (1 Dec 2026): fields.arrival / fields.departure = the text as in the Calc
    // ("ET 867 ADD-JRO 21DEC 15:45-18:05"; '' / null = remove) → iti_program_booking, read by the vouchers and documents.
    $flt = [];
    foreach (['arrival' => 'arrival_details', 'departure' => 'departure_details'] as $k => $col) {
        if (!array_key_exists($k, $fields)) continue;
        if ($p['program_type'] === 'sample') throw new InvalidArgumentException('Program ' . $id . ' is a sample — no ' . $k . ' flight on a sample');
        $v = trim((string)$fields[$k]);
        $flt[$col] = $v !== '' ? mb_substr($v, 0, 500) : null;
        unset($fields[$k]);
    }
    $vals = iti_ps_header_values($fields);
    $changes = [];
    foreach ($vals as $k => $v) {
        $cur = $p[$k] ?? null;
        if ((string)$cur !== (string)$v) $changes[$k] = ['from' => $cur, 'to' => $v];
    }
    $fltChanges = [];
    if ($flt) {
        require_once __DIR__ . '/iti_intl_flights.php';
        iti_ensure_final_schema();   // iti_program_booking
        $cur = iti_if_program($db, $id);
        foreach ($flt as $col => $v) {
            $kind = $col === 'arrival_details' ? 'arrival' : 'departure';
            $from = $cur[$kind]['raw'] ?? null;
            if ((string)$from === (string)$v) continue;
            $parsed = $v !== null ? iti_if_parse($v, $kind, (string)($p['start_date'] ?? '')) : null;
            $fltChanges[$col] = $v;
            $changes[$kind] = ['from' => $from, 'to' => $v, 'parsed' => $parsed];
            if ($parsed && !$parsed['parsed']) $changes[$kind]['warning'] = 'Not readable as "<flight> <FROM>-<TO> <DDMON> <HH:MM>[-<HH:MM>]": kept and shown as text.';
            elseif ($parsed && $parsed['warning'] !== null) $changes[$kind]['warning'] = $parsed['warning'];
        }
    }
    if ($lead !== false && (int)($p['lead_request_id'] ?? 0) !== (int)$lead) {
        $changes['lead_request_id'] = ['from' => $p['lead_request_id'] ?? null, 'to' => $lead];
    }
    if ($variant !== null) {
        if (iti_terms_has_override($db, $id)) throw new ItiTermsConflictException('Program ' . $id . ' has its own dedicated T&C: remove it first (iti_terms_override with "remove": true)');
        $country = iti_terms_program_country($db, $id);   // a Kenya programme: the KENYA version first
        if ($variant === 'auto') {   // the linked request's: the country's version, else its agency's own version (agencies.iti_terms_id)
            $fr = iti_terms_for_request($db, (int)($p['lead_request_id'] ?? 0), $country);
            $want = $fr['variant']; $tr = $fr['row'];
        } else {
            $want = $variant; $tr = iti_terms_row_for_variant($db, $want, $country);
        }
        if ($want === null) throw new InvalidArgumentException('terms_variant auto: the program has no linked request with a folder — use direct or agency');
        if (!$tr) throw new InvalidArgumentException('No active standard T&C named for "' . $want . '" (Hub → ITI Settings → T&C)');
        if ((int)$p['terms_id'] !== (int)$tr['id']) {
            $from = iti_terms_resolve($db, $p);
            $changes['terms_id'] = ['from' => $p['terms_id'] !== null ? (int)$p['terms_id'] : null, 'to' => (int)$tr['id'],
                                    'variant_from' => $from['variant'], 'variant_to' => $want, 'name' => $tr['name']];
        }
    }
    if ($termsId !== null && (int)$p['terms_id'] !== $termsId) {
        $tr = iti_terms_standard_row($db, $termsId);
        $from = iti_terms_resolve($db, $p);
        $changes['terms_id'] = ['from' => $p['terms_id'] !== null ? (int)$p['terms_id'] : null, 'to' => $termsId,
                                'name_from' => $from['row']['name'] ?? null, 'name' => $tr['name']];
    }
    // To / from a trek: the tip note follows (a trek has none; unless given), and the tip line of
    // "not included" swaps — safari guide ↔ trekking crew (iti_trek_sync_inclusions(), shown in the dry run).
    $trekSwap = isset($changes['safari_type']) && ($changes['safari_type']['to'] === 'trekking' || $changes['safari_type']['from'] === 'trekking');
    if ($trekSwap && !array_key_exists('show_tip_note', $vals) && array_key_exists('show_tip_note', $p)) {
        $tip = $changes['safari_type']['to'] === 'trekking' ? 0 : 1;
        if ((int)$p['show_tip_note'] !== $tip) $changes['show_tip_note'] = ['from' => (int)$p['show_tip_note'], 'to' => $tip];
    }
    if ($go && $fltChanges) iti_if_save($db, $id, $fltChanges);
    $hdrChanges = array_diff_key($changes, ['arrival' => 1, 'departure' => 1]);
    if ($go && $hdrChanges) {
        $sets = []; $args = [];
        foreach ($hdrChanges as $k => $c) { $sets[] = '`' . $k . '` = ?'; $args[] = $c['to']; }
        $args[] = $id;
        $db->prepare('UPDATE iti_programs SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($args);
    }
    // A new country (Kenya trip, 8 Dec 2026): the T&C follow it ("STANDARD AGENTS KENYA"), unless chosen in this call / dedicated.
    if ($go && isset($changes['country']) && $variant === null && $termsId === null && !empty($p['lead_request_id'])) {
        $ta = iti_terms_apply($db, $id);
        if ($ta && $ta['changed']) $changes['terms_id'] = ['from' => $p['terms_id'] !== null ? (int)$p['terms_id'] : null, 'to' => $ta['terms_id'], 'name' => $ta['name'], 'why' => 'country'];
    }
    if ($trekSwap) {
        $inc = iti_trek_sync_inclusions($db, $id, $go, $changes['safari_type']['to']);   // dry run: what it would do with the new type
        if ($inc['removed'] || $inc['added']) $changes['excluded_standard'] = $inc;
    }
    $linked = $lead && isset($changes['lead_request_id']);
    if ($linked && $go) {   // same as the Hub editor: T&C of the request's channel, and a line in its timeline
        require_once __DIR__ . '/iti_terms.php';
        if ($variant === null && $termsId === null) iti_terms_apply($db, $id);
        require_once __DIR__ . '/../../leads/includes/timeline_service.php';
        timeline_log($lead, 'program_update', 'Personal program linked (#' . $id . ')', ['refs' => ['program_id' => $id]]);
    }
    if ($go && ($linked || isset($changes['ref_number']))) {   // one program per number (01, 02…) in the request
        require_once __DIR__ . '/iti_confirmed_service.php';
        $sup = iti_conf_after_change($db, $id);
        if ($sup) $changes['superseded'] = ['older_versions' => $sup];
    }
    if ($linked) {
        require_once __DIR__ . '/iti_terms.php';
        return ['id' => $id, 'changes' => $changes, 'terms_variant_of_request' => iti_terms_variant_for_request($db, $lead)];
    }
    return ['id' => $id, 'changes' => $changes];
}

/**
 * Delete a leftover draft (21 Nov 2026: programme 390, the source of sample 391): a personal programme with
 * no linked request, never published (is_published), not a final programme. Refused for samples. The
 * programmes copied from it keep everything (sample_program_id → NULL). Days, prices, inclusions… go with it.
 */
function iti_ps_delete_draft(PDO $db, int $id, bool $go): array {
    $p = iti_get_program($id);
    if (!$p) throw new InvalidArgumentException('Program ' . $id . ' not found');
    if ($p['program_type'] !== 'personal') throw new InvalidArgumentException('Program ' . $id . ' is a ' . $p['program_type'] . ' — only a personal draft can be deleted (cancel a sample in the Hub)');
    if (!empty($p['lead_request_id'])) throw new InvalidArgumentException('Program ' . $id . ' is linked to request #' . (int)$p['lead_request_id'] . ' — not deleted');
    if (!empty($p['is_published'])) throw new InvalidArgumentException('Program ' . $id . ' was published — not deleted');
    if (($p['stage'] ?? '') === 'final') throw new InvalidArgumentException('Program ' . $id . ' is a final program — not deleted');
    $st = $db->prepare('SELECT id, program_type, title_it, title_en FROM iti_programs WHERE sample_program_id = ?');
    $st->execute([$id]);
    $copies = array_map(function ($r) { return ['id' => (int)$r['id'], 'type' => $r['program_type'], 'title' => $r['title_it'] ?: $r['title_en']]; }, $st->fetchAll(PDO::FETCH_ASSOC));
    $st = $db->prepare('SELECT COUNT(*) FROM iti_program_days WHERE program_id = ?');
    $st->execute([$id]);
    $plan = ['program_id' => $id, 'title' => $p['title_it'] ?: $p['title_en'], 'status' => $p['status'], 'ref_number' => $p['ref_number'] ?? null,
             'days' => (int)$st->fetchColumn(), 'created_by' => $p['created_by'] ?? null, 'created_at' => $p['created_at'] ?? null,
             'copies' => $copies];   // keep their content; only their link to this one is cleared
    if (!$go) return $plan;
    $db->prepare('DELETE FROM iti_programs WHERE id = ? AND program_type = ? AND lead_request_id IS NULL')->execute([$id, 'personal']);
    return $plan + ['deleted' => true];
}

/**
 * Which T&C a programme prints: variant (direct | agency | custom), version id / name, deposit % (EN text), and why
 * (program | agency | request | default); expected = what the linked request's agency / channel gives (agency's own
 * version first), so a caller sees a programme printing another version.
 */
function iti_ps_terms_out(PDO $db, array $p): array {
    $r = iti_terms_resolve($db, $p);
    $rid = (int)($p['lead_request_id'] ?? 0);
    $exp = iti_terms_for_request($db, $rid, iti_terms_program_country($db, (int)($p['id'] ?? 0)));
    return ['variant' => $r['variant'], 'terms_id' => $r['row'] ? (int)$r['row']['id'] : null,
            'name' => $r['row']['name'] ?? null, 'source' => $r['source'],
            'deposit_pct' => $r['row'] ? iti_terms_deposit_pct((string)($r['row']['content_en'] ?? '')) : null,
            'request_variant' => $exp['variant'],
            'expected' => $exp['row'] ? ['terms_id' => (int)$exp['row']['id'], 'name' => $exp['row']['name'], 'source' => $exp['source']] : null];
}

/**
 * Agent API iti_terms_override: create / update (from_terms_id + replace, or content_<lang>) or remove a personal
 * programme's dedicated T&C (iti_terms.php, same as program_edit.php). Never on a sample.
 */
function iti_ps_terms_override(PDO $db, array $in, bool $go): array {
    require_once __DIR__ . '/iti_terms.php';
    $pid = (int)($in['program_id'] ?? 0);
    $p = iti_get_program($pid);
    if (!$p) throw new InvalidArgumentException('Program ' . $pid . ' not found');
    if ($p['program_type'] !== 'personal') throw new InvalidArgumentException('Program ' . $pid . ' is a ' . $p['program_type'] . ' — dedicated T&C only on a personal (client) program');
    if (!empty($in['remove'])) {
        $r = iti_terms_override_remove($db, $pid, $go);
    } else {
        $opt = array_intersect_key($in, array_flip(['name', 'from_terms_id', 'replace', 'content_en', 'content_it', 'content_fr', 'content_es', 'content_de']));
        if (empty($opt['from_terms_id']) && !array_filter(array_keys($opt), function ($k) { return strpos($k, 'content_') === 0; })
            && empty($opt['replace']) && !iti_terms_override_row($db, $pid)) {
            throw new InvalidArgumentException('Give from_terms_id (+ replace) or content_<lang> — or remove: true');
        }
        $r = iti_terms_override_save($db, $pid, $opt, $go);
    }
    if ($go) $r['terms'] = iti_ps_terms_out($db, iti_get_program($pid));
    return $r;
}

/**
 * Change one day of a personal programme: any day item key (see iti_program_build.php) —
 * texts, lodge, destination, meals, transfer route, and the transfers / activities / flights
 * lists (each one given replaces the day's list). Returns the column diff and the lists replaced.
 */
function iti_ps_update_day(PDO $db, int $pid, int $dayNo, array $fields, bool $go): array {
    iti_ps_editable($pid);
    $st = $db->prepare('SELECT * FROM iti_program_days WHERE program_id = ? AND day_number = ?');
    $st->execute([$pid, $dayNo]);
    $day = $st->fetch(PDO::FETCH_ASSOC);
    if (!$day) throw new InvalidArgumentException('Day ' . $dayNo . ' not found in program ' . $pid);
    $item = iti_pb_day_item($db, $fields);
    $changes = [];
    foreach ($item['cols'] as $k => $v) {
        if ((string)($day[$k] ?? '') !== (string)$v) $changes[$k] = ['from' => $day[$k] ?? null, 'to' => $v];
    }
    $item['cols'] = array_intersect_key($item['cols'], $changes);
    $lists = [];
    foreach (['transfers', 'activities', 'flights'] as $k) if ($item[$k] !== null) $lists[$k] = count($item[$k]);
    if ($go && ($item['cols'] || $lists)) {
        $db->beginTransaction();
        try { iti_pb_day_write($db, (int)$day['id'], $item); $db->commit(); }
        catch (Throwable $e) { $db->rollBack(); throw $e; }
    }
    $out = ['program_id' => $pid, 'day' => $dayNo, 'changes' => $changes, 'lists_replaced' => $lists];
    // Another lodge: its locality in the titles / subtitle of the program (iti_locality.php).
    if (isset($changes['end_lodge_id']) || isset($changes['end_lodge_custom'])) {
        $loc = iti_loc_sync($db, $pid, [iti_loc_night($db, $day['end_lodge_id'], $day['end_lodge_custom'])], $go, [$day['id'] => $item['cols']]);
        if ($loc['swaps'] || $loc['check']) $out['locality'] = array_intersect_key($loc, array_flip(['swaps', 'titles', 'check'])) + ['subtitle' => (bool)$loc['program']];
    }
    return $out;
}

/** Publish (token + public link) or unpublish a personal programme. */
function iti_ps_publish(PDO $db, int $id, bool $publish, bool $go): array {
    $p = iti_ps_personal($id);
    if ($go) {
        if ($publish) $db->prepare("UPDATE iti_programs SET is_published = 1, public_token = COALESCE(public_token, UUID()), published_at = NOW(),
                                     status = IF(status = 'draft', 'sent', status) WHERE id = ?")->execute([$id]);
        else          $db->prepare('UPDATE iti_programs SET is_published = 0 WHERE id = ?')->execute([$id]);
        $p = iti_get_program($id);
        if (!empty($p['lead_request_id'])) {
            require_once __DIR__ . '/../../leads/includes/timeline_service.php';
            timeline_log((int)$p['lead_request_id'], 'program_update', ($publish ? 'Program published' : 'Program unpublished') . ' (#' . $id . ')',
                         ['refs' => ['program_id' => $id]]);
        }
    }
    return ['id' => $id, 'published' => $go ? (bool)$p['is_published'] : $publish, 'links' => iti_ps_links($p)];
}

/** Calc of a Hub request → plan (sample, nights, what is not mapped yet). */
function iti_ps_calc_plan(PDO $db, int $rid, array $in): array {
    iti_ensure_final_schema();
    // price_sheets: pax sheets whose prices go in the price table (quote for 10 / 11 / 12 pax), list or "a,b"
    $ps = $in['price_sheets'] ?? [];
    if (is_string($ps)) $ps = explode(',', $ps);
    $ps = is_array($ps) ? array_values(array_filter(array_map('trim', array_map('strval', $ps)), 'strlen')) : [];
    $calc = calc_read_request($db, $rid, (string)($in['file'] ?? ''), (string)($in['sheet'] ?? ''), $ps);
    $calc['dates_indicative'] = in_array($in['dates_indicative'] ?? 0, [1, true, '1'], true);   // the Calc does not say: asked, as on the Hub page
    $calc['group_open'] = in_array($in['group_open'] ?? 0, [1, true, '1'], true);               // group departure: participants and rooms not final yet
    $calc['promo_pp'] = in_array($in['promo_ongaro'] ?? 0, [1, true, '1'], true) ? ITI_FINAL_PROMO_PP : 0;   // Eleonora Ongaro discount (iti_final_price_table())
    $calc['request_id'] = $rid;   // the staff's pending mappings for this booking count as mapped (iti_alias_lookup())
    $lang = in_array($in['lang'] ?? '', ITI_PS_LANGS, true) ? $in['lang'] : 'it';
    $code = iti_final_code_from_calc($calc['file']);
    // The sample is chosen from the Calc content (iti_final_pick_sample(), as on the Hub page); sample_id = this booking only.
    $req = $db->prepare('SELECT group_folder FROM requests WHERE id = ?'); $req->execute([$rid]);
    $pick = iti_final_pick_sample($db, $calc, iti_final_plan($db, $calc, 0)['days'], $code, $lang, trim((string)$req->fetchColumn()) !== '');
    $auto = $pick['sample'];
    $sample = !empty($in['sample_id']) ? iti_get_program((int)$in['sample_id']) : $auto;
    if ($sample && $sample['program_type'] !== 'sample') throw new InvalidArgumentException('sample_id is not a sample');
    $byHand = $sample && (!$auto || (int)$auto['id'] !== (int)$sample['id']);
    $plan = iti_final_plan($db, $calc, $sample ? (int)$sample['id'] : 0);
    $nights = [];
    foreach ($plan['days'] as $d) {
        $nights[] = ['date' => $d['date'] ?? null, 'label' => $d['label'] ?? '', 'hotel' => $d['hotel_text'] ?? '',
                     'lodge' => ($d['lodge_name'] ?? '') !== '' ? $d['lodge_name'] : ($d['lodge_custom'] ?? null), 'lodge_state' => $d['lodge_state'] ?? null,
                     'own_arrangement' => !empty($d['own_arrangement']),   // booked by the agency / clients (lodge_state 'own'): no voucher, meals, room
                     'meal' => $d['meal'] ?? null, 'meal_from' => $d['meal_from'] ?? null, 'room_category' => $d['room_category'] ?? null,
                     'activities' => array_map(function ($a) { return $a['text'] . ' [' . $a['state'] . ']'; }, $d['acts'] ?? []),
                     'from_sample_day' => $d['sample_index'] !== null ? $d['sample_index'] + 1 : null,
                     'sample_text_used' => $d['sample_index'] !== null && empty($d['start_clash']),   // false: added, or the sample day starts elsewhere
                     'start_area' => $d['start_area'] ?? null, 'flags' => $d['flags'] ?? []];
    }
    return ['calc' => ['file' => $calc['file'], 'files' => $calc['candidates'] ?? [], 'rev' => $calc['calc_rev'] ?? null, 'pax' => $calc['pax'] ?? null,
                       'sheet' => $calc['sheet'] ?? null, 'sheets' => $calc['sheets'] ?? [], 'warnings' => $calc['warnings'] ?? [],
                       'days' => count($calc['days'] ?? []), 'nights' => (int)($calc['nights'] ?? 0),   // = the program's duration
                       'price_options' => $calc['price_options'] ?? [], 'price_table' => iti_final_price_table($calc, $lang)],
            'code' => $code, 'sample' => $sample ? ['id' => (int)$sample['id'], 'title' => iti_doc_pick($sample, 'title', $lang),
                                                    'chosen' => $byHand ? 'by hand (sample_id, this booking only)' : ($pick['how'] === 'code' ? 'Calc name (content not decisive)' : 'Calc content'),
                                                    'why' => $byHand ? null : $pick['why']] : null,
            'sample_choice' => ['auto' => $auto ? (int)$auto['id'] : null, 'how' => $pick['how'], 'why' => $pick['why'], 'reliable' => $pick['reliable'],
                                'hotels_mapped' => $pick['mapped'] . '/' . $pick['nights'], 'ranking' => $pick['ranking']],
            'review' => iti_final_calc_review($calc),   // pax, rooms, dates required (errors); total vs prices and supplements (warnings)
            'seller' => iti_final_request_seller($db, $rid),   // default owner of the program (pass "seller" for another one)
            'nights' => $nights, 'unmapped' => $plan['unmapped'], 'blocking' => $plan['blocking'], 'flags' => $plan['flags'],
            'mapped_for_this_booking_only' => $plan['local'],   // staff mappings waiting for approval (iti_alias_proposals)
            'existing_finals' => array_map(function ($f) { return ['id' => (int)$f['id'], 'calc_file' => $f['source_calc_path'] ? basename($f['source_calc_path']) : null,
                                                                   'superseded_by' => $f['superseded_by'] ? (int)$f['superseded_by'] : null]; }, iti_final_list($db, $rid)),
            '_calc' => $calc, '_sample_id' => $sample ? (int)$sample['id'] : 0, '_auto' => (bool)$auto, '_ranking' => $pick['ranking'], '_rid' => $rid, '_lang' => $lang, '_dates_given' => array_key_exists('dates_indicative', $in), '_seller' => trim((string)($in['seller'] ?? ''))];
}

/**
 * Tag a sample with a Calc code — from the Agent API a dry run only (what would change). Since 16 Nov 2026 the tag
 * is set by an admin on the Hub page, because it applies to every booking: with confirm the call is refused (403)
 * and Roberto gets a memo. For one booking pass sample_id to iti_final_from_calc instead.
 * The code is given, or read from the Calc of request_id (file? for one of several Calc files).
 */
function iti_ps_tag_sample(PDO $db, array $in, bool $go, string $who = ''): array {
    iti_ensure_final_schema();
    $sid = (int)($in['sample_id'] ?? 0);
    if (!$sid) throw new InvalidArgumentException('sample_id is required');
    $code = trim((string)($in['code'] ?? ''));
    if ($code === '' && !empty($in['request_id'])) {
        $calc = calc_read_request($db, (int)$in['request_id'], (string)($in['file'] ?? ''), '');
        $code = iti_final_code_from_calc($calc['file']);
    }
    if ($code === '') throw new InvalidArgumentException('code or request_id is required');
    if ($go) {
        iti_final_sample_code_memo($db, $code, $sid, !empty($in['request_id']) ? (int)$in['request_id'] : null, $who ?: 'The agent', 'asked (Agent API) to tag');
        throw new ItiForbiddenException('Tagging a sample with a Calc code applies to every booking: only an admin does it, on the Hub ITI program page. '
            . 'Roberto has a memo. For this booking, pass "sample_id": ' . $sid . ' to iti_final_from_calc.');
    }
    $plan = iti_final_tag_sample($db, $code, $sid, false, true);
    return $plan + ['note' => 'Dry run only: an admin tags samples on the Hub ITI program page.'];
}

/** Generate the final programme (replaces an older final built from the same Calc file). */
function iti_ps_calc_generate(PDO $db, int $rid, array $plan, array $who): array {
    if (empty($plan['_dates_given'])) throw new InvalidArgumentException('dates_indicative is required: 0 = the Calc dates are exact, 1 = only indicative');
    if (!$plan['_sample_id']) throw new InvalidArgumentException('No sample is close enough to this Calc (see sample_choice.ranking) — pass sample_id for this booking');
    if ($plan['blocking']) throw new InvalidArgumentException('Map these Calc texts first (iti_save_alias): ' . implode(' ', $plan['blocking']));
    $res = iti_final_generate($db, $rid, $plan['_calc'], $plan['_sample_id'], $plan['_lang'], $who + ['seller' => $plan['_seller'] ?? '']);
    if (empty($plan['_auto'])) {   // no sample close enough to the Calc: probably a sample is missing
        iti_final_nofit_memo($db, (string)$plan['_calc']['file'], (int)$plan['_sample_id'], $rid, (string)($who['username'] ?? 'The agent'), $plan['_ranking'] ?? []);
    }
    return ['program_id' => (int)$res['program_id'], 'superseded' => $res['superseded'],   // older programs it replaces, never itself
            'superseded_by' => $res['superseded_by'], 'warning' => $res['warning'],       // set when the new program did not stay active
            'calc' => ['file' => $plan['_calc']['file'], 'warnings' => $plan['_calc']['warnings'] ?? []],   // as in the plan
            'locality' => $res['locality'] ?? '',   // beach place swapped in titles / subtitle, texts to check (iti_locality.php)
            'translation' => $res['translation'] ?? null,   // texts the sample lacked in the language, translated with AI
            'transfers_unlinked' => $res['transfers_unlinked'] ?? [],   // free-text transfers with no catalogue route (vouchers can't split them)
            'program' => iti_ps_program_out($db, (int)$res['program_id'], $plan['_lang'])];
}

/** Map a Calc text to master data (lodge / activity / transfer / flight route). */
function iti_ps_save_alias(array $in, string $who): array {
    $type = (string)($in['type'] ?? '');
    if (!in_array($type, ['lodge', 'activity', 'route'], true)) throw new InvalidArgumentException('type: lodge | activity | route');
    $text = trim((string)($in['text'] ?? ''));
    if ($text === '') throw new InvalidArgumentException('text is required (the Calc text, as in unmapped)');
    $ids = ['lodge_id' => (int)($in['lodge_id'] ?? 0), 'activity_id' => (int)($in['activity_id'] ?? 0),
            'transfer_route_id' => (int)($in['transfer_route_id'] ?? 0), 'flight_route_id' => (int)($in['flight_route_id'] ?? 0)];
    $meal = isset($in['meal_basis']) && $in['meal_basis'] !== '' ? strtoupper((string)$in['meal_basis']) : null;
    if ($meal !== null && !in_array($meal, ['BB', 'HB', 'FB', 'AI'], true)) throw new InvalidArgumentException('meal_basis: BB|HB|FB|AI');
    iti_alias_save($type, $text, $ids, $meal, $who);
    return ['alias' => iti_alias_norm($text), 'type' => $type, 'ids' => array_filter($ids), 'meal_basis' => $meal];
}

/** Staff mappings for one booking (iti_alias_proposals). $in: status (pending default | approved | rejected | all), request_id, user, limit. */
function iti_ps_alias_proposals(PDO $db, array $in): array {
    $status = (string)($in['status'] ?? 'pending');
    if (!in_array($status, ['pending', 'approved', 'rejected', 'all'], true)) throw new InvalidArgumentException('status: pending | approved | rejected | all');
    $rows = iti_sh_proposals($db, ['status' => $status, 'request_id' => (int)($in['request_id'] ?? 0), 'user' => (string)($in['user'] ?? ''),
                                   'limit' => (int)($in['limit'] ?? 100)]);
    $out = [];
    foreach ($rows as $r) {
        $out[] = ['id' => (int)$r['id'], 'type' => $r['type'], 'text' => $r['alias'], 'target' => $r['target'],
                  'lodge_id' => $r['lodge_id'] ? (int)$r['lodge_id'] : null, 'meal_basis' => $r['meal_basis'],
                  'activity_id' => $r['activity_id'] ? (int)$r['activity_id'] : null,
                  'transfer_route_id' => $r['transfer_route_id'] ? (int)$r['transfer_route_id'] : null,
                  'flight_route_id' => $r['flight_route_id'] ? (int)$r['flight_route_id'] : null,
                  'request_id' => (int)$r['request_id'], 'customer' => $r['customer_name'], 'status' => $r['status'],
                  'proposed_by' => $r['proposed_by'], 'proposed_at' => $r['proposed_at'],
                  'decided_by' => $r['decided_by'], 'decided_at' => $r['decided_at'], 'decision_note' => $r['decision_note'],
                  'alias_for_everyone_now' => $r['global'] ? ['created_by' => $r['global']['created_by'], 'created_at' => $r['global']['created_at']] : null];
    }
    return ['count' => count($out), 'proposals' => $out];
}

/**
 * Approve (as the alias for every program, optionally corrected) or reject one staff mapping — Roberto's decision.
 * $in: proposal_id, decision (approve|reject), note?, and to correct: lodge_id (+ meal_basis) | activity_id | transfer_route_id / flight_route_id.
 */
function iti_ps_alias_decide(PDO $db, array $in, bool $go): array {
    $id = (int)($in['proposal_id'] ?? 0);
    $decision = (string)($in['decision'] ?? '');
    if (!$id || !in_array($decision, ['approve', 'reject'], true)) throw new InvalidArgumentException('proposal_id and decision (approve | reject) are required');
    $st = $db->prepare('SELECT * FROM iti_alias_proposals WHERE id = ?');
    $st->execute([$id]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) throw new InvalidArgumentException('Proposal ' . $id . ' not found');
    if ($p['status'] !== 'pending') throw new InvalidArgumentException('Proposal ' . $id . ' was already ' . $p['status']);
    $correct = false;
    foreach (ITI_SH_TARGET_COLS[$p['type']] as $c) if (array_key_exists($c, $in)) $correct = true;
    if (array_key_exists('meal_basis', $in)) $correct = true;
    $targets = null;
    if ($decision === 'approve' && $correct) {
        $merged = array_merge($p, $in);
        $meal = isset($merged['meal_basis']) && $merged['meal_basis'] !== '' ? strtoupper((string)$merged['meal_basis']) : null;
        $targets = iti_sh_targets($p['type'], $merged, $meal);
        iti_sh_check_targets($db, $targets);
    }
    if (!$go) {
        return ['would' => $decision, 'proposal' => iti_ps_alias_proposals($db, ['status' => 'pending', 'request_id' => (int)$p['request_id']])['proposals'],
                'targets' => $targets ?? iti_sh_targets($p['type'], $p, $p['meal_basis']),
                'note' => $decision === 'approve' ? 'Saved as the alias for every program.' : 'The text is asked again for booking #' . (int)$p['request_id'] . '.'];
    }
    return iti_sh_decide($db, $id, $decision, $targets, trim((string)($in['note'] ?? '')), 'iti_alias_save');
}

/** History of the shared ITI data. $in: entity, entity_id, user, q, since (YYYY-MM-DD), limit. Changed fields only. */
function iti_ps_change_log(PDO $db, array $in): array {
    $out = [];
    foreach (iti_sh_log_rows($db, $in) as $r) {
        $b = $r['before_json'] !== null ? json_decode($r['before_json'], true) : null;
        $a = $r['after_json'] !== null ? json_decode($r['after_json'], true) : null;
        $diff = [];
        foreach (iti_sh_diff($b, $a) as $k => $v) $diff[$k] = ['from' => is_string($v[0]) ? mb_substr($v[0], 0, 300) : $v[0], 'to' => is_string($v[1]) ? mb_substr($v[1], 0, 300) : $v[1]];
        $out[] = ['id' => (int)$r['id'], 'entity' => $r['entity'], 'entity_id' => $r['entity_id'] ? (int)$r['entity_id'] : null, 'label' => $r['label'],
                  'action' => $r['action'], 'changed_by' => $r['changed_by'], 'changed_at' => $r['changed_at'], 'source' => $r['source'], 'note' => $r['note'],
                  'restored' => $r['restored_at'] ? ['by' => $r['restored_by'], 'at' => $r['restored_at']] : null, 'changes' => $diff];
    }
    return ['count' => count($out), 'changes' => $out];
}

/** Read only, for the review of the mappings. $in: type (lodge|activity|route, default all), since (YYYY-MM-DD), q. */
function iti_ps_aliases(PDO $db, array $in): array {
    iti_ensure_final_schema();
    $type  = trim((string)($in['type'] ?? ''));
    $since = trim((string)($in['since'] ?? ''));
    if ($type !== '' && !array_key_exists($type, ITI_ALIAS_TYPES)) throw new InvalidArgumentException('type: lodge | activity | route');
    if ($since !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $since)) throw new InvalidArgumentException('since: YYYY-MM-DD');
    $idCols = ['lodge_id', 'activity_id', 'transfer_route_id', 'flight_route_id'];
    $out = []; $counts = [];
    foreach ($type !== '' ? [$type] : array_keys(ITI_ALIAS_TYPES) as $t) {
        $rows = iti_alias_rows($db, $t, trim((string)($in['q'] ?? '')), 0, $since);
        $counts[$t] = ['total' => count($rows), 'maps_to_nothing' => 0];
        foreach ($rows as $r) {
            $ids = [];
            foreach ($idCols as $c) if (!empty($r[$c])) $ids[$c] = (int)$r[$c];
            if (!$ids) $counts[$t]['maps_to_nothing']++;
            $out[] = ['type' => $t, 'alias' => $r['alias'], 'target' => $r['target'], 'target_detail' => $r['target_sub'], 'ids' => (object)$ids,
                      'meal_basis' => $r['meal_basis'] ?? null, 'maps_to_nothing' => !$ids, 'changed_by' => $r['created_by'], 'changed_at' => $r['created_at']];
        }
    }
    return ['counts' => $counts, 'aliases' => $out];
}

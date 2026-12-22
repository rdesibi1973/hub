<?php
/**
 * calc_service.php — rates + server-side Calc Excel filling for the Agent API.
 *
 *   calc_rates()        get_rates: program prices (from the Calc template's pax
 *                       sheets: H9 rack, H10 sto, H11 single, H13/H14 discounts),
 *                       flight routes and activities/transfers (cost + sale).
 *   calc_fill()         fill_calc: fills the booking's *_Calc.xlsx with Roberto's
 *                       rules, recalculates, uploads (rev-checked), re-verifies.
 *
 * Requires config.php, dropbox_helper.php, includes/safari_check.php and
 * includes/booking_service.php. PhpSpreadsheet (Composer, vendor/) is loaded lazily.
 * Keep PHP-7 style (no match / arrow functions / str_contains).
 */

require_once __DIR__ . '/calc_reader.php';   // calc_pick_file(), shared Calc reader
require_once __DIR__ . '/calc_details_service.php';   // fill_calc with only arrival / departure
require_once __DIR__ . '/calc_search.php';   // calc_search_where(): get_rates q / search

/** Load PhpSpreadsheet or throw a clear error. */
function calc_require_spreadsheet(): void {
    if (class_exists('\PhpOffice\PhpSpreadsheet\Spreadsheet')) return;
    $auto = __DIR__ . '/../../../vendor/autoload.php';
    if (is_file($auto)) require_once $auto;
    if (!class_exists('\PhpOffice\PhpSpreadsheet\Spreadsheet')) {
        throw new RuntimeException('PhpSpreadsheet is not installed on the server (composer: phpoffice/phpspreadsheet ^1.29).');
    }
}

/** Sale-price columns next to the cost rates (created lazily, like the rest of the Hub). */
function calc_rates_schema(PDO $db): void {
    static $done = false;
    if ($done) return;
    // rate_pax / rate are COSTS (the quote module adds the markup on them); the
    // sale price sits next to them. (Early phase-2 builds named these cost_pax / cost.)
    try { $db->exec("ALTER TABLE flight_routes  CHANGE COLUMN cost_pax sale_pax DECIMAL(10,2) NULL DEFAULT NULL"); } catch (PDOException $ignored) {}
    try { $db->exec("ALTER TABLE activity_rates CHANGE COLUMN cost     sale     DECIMAL(10,2) NULL DEFAULT NULL"); } catch (PDOException $ignored) {}
    try { $db->exec("ALTER TABLE flight_routes  ADD COLUMN sale_pax DECIMAL(10,2) NULL DEFAULT NULL AFTER rate_pax"); } catch (PDOException $ignored) {}
    try { $db->exec("ALTER TABLE activity_rates ADD COLUMN sale     DECIMAL(10,2) NULL DEFAULT NULL AFTER rate"); } catch (PDOException $ignored) {}
    $done = true;
}

// ════════════════════════════════════════════════════════════════════════════
//  Rates
// ════════════════════════════════════════════════════════════════════════════

/** Rows valid on $date (Y-m-d): valid_from <= date and (valid_to null or >= date). */
function calc_valid_sql(): string {
    return "active = 1 AND valid_from <= ? AND (valid_to IS NULL OR valid_to >= ?)";
}

function calc_flight_rates(PDO $db, string $q, string $date): array {
    calc_rates_schema($db);
    $sql  = "SELECT id, route_name, origin, destination, airline, valid_from, valid_to, rate_pax, sale_pax, notes
             FROM flight_routes WHERE " . calc_valid_sql();
    $args = [$date, $date];
    list($w, $wa) = calc_search_where($q, ['route_name', 'origin', 'destination', 'airline']);   // every word must match
    if ($w !== '') { $sql .= ' AND ' . $w; $args = array_merge($args, $wa); }
    $st = $db->prepare($sql . " ORDER BY route_name, airline, valid_from DESC");
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = ['id' => (int)$r['id'], 'route' => $r['route_name'], 'origin' => $r['origin'],
                  'destination' => $r['destination'], 'airline' => $r['airline'],
                  'cost_pp' => $r['rate_pax'] !== null ? (float)$r['rate_pax'] : null,
                  'sale_pp' => $r['sale_pax'] !== null ? (float)$r['sale_pax'] : null,
                  'valid_from' => $r['valid_from'], 'valid_to' => $r['valid_to'], 'notes' => $r['notes']];
    }
    return $out;
}

function calc_activity_rates(PDO $db, string $q, string $date): array {
    calc_rates_schema($db);
    $sql  = "SELECT id, name, category, item_type, valid_from, valid_to, rate, sale, notes
             FROM activity_rates WHERE " . calc_valid_sql();
    $args = [$date, $date];
    list($w, $wa) = calc_search_where($q, ['name', 'category', 'notes']);
    if ($w !== '') { $sql .= ' AND ' . $w; $args = array_merge($args, $wa); }
    $st = $db->prepare($sql . " ORDER BY category, name, valid_from DESC");
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'category' => $r['category'],
                  'per' => $r['item_type'] === 'pax' ? 'pax' : 'fixed',
                  'cost' => $r['rate'] !== null ? (float)$r['rate'] : null,
                  'sale' => $r['sale'] !== null ? (float)$r['sale'] : null,
                  'valid_from' => $r['valid_from'], 'valid_to' => $r['valid_to'], 'notes' => $r['notes']];
    }
    return $out;
}

/** Exactly one rate by id or name/route; throws with the candidates otherwise. */
function calc_pick_rate(array $rows, $key, string $nameField, string $what): array {
    if (is_int($key) || ctype_digit((string)$key)) {
        foreach ($rows as $r) if ($r['id'] === (int)$key) return $r;
        throw new InvalidArgumentException($what . ' id ' . $key . ' not found (or not valid on that date).');
    }
    $exact = []; $like = [];
    foreach ($rows as $r) {
        if (strcasecmp($r[$nameField], (string)$key) === 0) $exact[] = $r;
        elseif (stripos($r[$nameField], (string)$key) !== false) $like[] = $r;
    }
    $c = $exact ?: $like;
    if (count($c) === 1) return $c[0];
    $names = [];
    foreach (array_slice($c ?: $rows, 0, 12) as $r) $names[] = $r['id'] . ': ' . $r[$nameField];
    throw new InvalidArgumentException($what . ' "' . $key . '" ' . ($c ? 'is ambiguous' : 'not found')
        . ' — use an id. Candidates: ' . implode('; ', $names));
}

/** Template Calc (Dropbox path) of a standard program label, or null. */
function calc_template_path(string $program): ?string {
    foreach (bs_std_programs() as $progs) {
        foreach ($progs as $label => $files) {
            if (strcasecmp($label, $program) !== 0) continue;
            foreach ($files as $f) { if (preg_match('/\.xlsx?$/i', $f['dst'])) return $f['src']; }
        }
    }
    return null;
}

// Season folder of the Calc templates the prices are read from (the price list of the season, Roberto 10 Nov 2026).
if (!defined('CALC_PRICE_SEASON_DIR')) define('CALC_PRICE_SEASON_DIR', '/itineraries/SafariClassic/it/Agenzia/2026-27/');

/**
 * Template candidates for prices, best first: the season folder's copy, then the standard template.
 * $program = a standard program label ("Kiboko", "MigrationSummer") or a sample's Calc code (the
 * code a copied Calc ends with: "Kiboko", "MigrazioneEstate", "Simba3").
 */
function calc_price_template_candidates(string $program): array {
    $p = trim($program);
    $src = calc_template_path($p);
    if ($src === null) {
        foreach (bs_std_programs() as $progs) foreach ($progs as $files) foreach ($files as $f) {
            if (!preg_match('/\.xlsx?$/i', $f['dst'])) continue;
            $codes = [preg_replace('/_Calc\.xlsx?$/i', '', basename($f['src']))];
            foreach (bs_program_dst_names($f) as $d) $codes[] = preg_replace('/_Calc\.xlsx?$/i', '', $d);   // incl. earlier names (Faru_Calc → "Faru")
            foreach ($codes as $c) if (strcasecmp($c, $p) === 0) { $src = $f['src']; break 4; }
        }
    }
    $out = [];
    if ($src !== null) {
        if (strpos($src, '/Gruppi/') === false) $out[] = CALC_PRICE_SEASON_DIR . basename($src);
        $out[] = $src;
    } elseif (preg_match('/^[A-Za-z0-9_-]+$/', $p)) {   // a code with no standard program: <code>_Calc.xlsx
        $out[] = CALC_PRICE_SEASON_DIR . $p . '_Calc.xlsx';
        $out[] = '/itineraries/SafariClassic/it/' . $p . '_Calc.xlsx';
    }
    return array_values(array_unique($out));
}

/**
 * Program prices per pax sheet from the program's Calc template:
 * [['sheet','pax','rack','sto','single_suppl','teen_discount','child_discount',
 *   'cost' (B6:B8: bank commission + costs + camping extras), 'pax_total' (B1),
 *   'stospec' (cost × 1.14 ÷ pax, up to 5 USD; 1.16 on GRP files), 'sto_formula' (the same at the sheet's
 *   D2), 'sto_check' (sto_formula = the typed STO H10: the cost behind the price is the one in the Calc)], …].
 * The season folder's template wins over the standard one (CALC_PRICE_SEASON_DIR).
 */
function calc_program_prices(string $token, string $program): array {
    $cands = calc_price_template_candidates($program);
    if (!$cands) throw new InvalidArgumentException('Unknown program "' . $program . '" — see list_standard_programs (or a sample\'s Calc code).');
    $bytes = null; $src = null;
    foreach ($cands as $c) { $bytes = dropbox_download_text($token, $c); if ($bytes !== null) { $src = $c; break; } }
    if ($bytes === null) throw new RuntimeException('Template not found in Dropbox: ' . implode(' / ', $cands));
    require_once __DIR__ . '/price_level_service.php';
    $grp = (bool)preg_match('/GRP|\/Gruppi\//', $src);
    $tmp = tempnam(sys_get_temp_dir(), 'calctpl_');
    file_put_contents($tmp, $bytes);
    try {
        calc_require_spreadsheet();
        $ss  = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp);
        $out = [];
        foreach ($ss->getWorksheetIterator() as $ws) {
            $name = trim($ws->getTitle());
            if (stripos($name, 'PAX') === false) continue;
            $num = function ($ref) use ($ws) {
                try { $v = $ws->getCell($ref)->getCalculatedValue(); } catch (Throwable $e) { return null; }
                return is_numeric($v) ? round((float)$v, 2) : null;
            };
            $cost = 0.0; $haveCost = false;
            foreach (['B6', 'B7', 'B8'] as $ref) { $v = $num($ref); if ($v !== null) { $cost += $v; $haveCost = true; } }
            $paxTotal = (int)$num('B1');
            // Single supplement / teen / child reductions: the H cell next to their label in column I. The single
            // supplement is in row 11 (Duma, DumaShort, ZNZDumaShort…) or 12 (Pumba, Simba, Kiboko…); teen 13, child 14.
            $byLabel = ['single' => null, 'teen' => null, 'child' => null];
            for ($r = 5; $r <= 15; $r++) {
                $lab = strtolower(trim((string)$ws->getCell('I' . $r)->getValue()));
                if ($lab === '' || strpos($lab, 'price') !== false) continue;   // "Teenager price" / "Child price" rows
                foreach (['single' => 'singl', 'teen' => 'teen', 'child' => 'child'] as $k => $pat) {
                    if ($byLabel[$k] === null && strpos($lab, $pat) !== false) $byLabel[$k] = 'H' . $r;
                }
            }
            $row = ['sheet' => $ws->getTitle(), 'pax' => $paxTotal ?: (int)preg_replace('/\D/', '', $name),
                    'rack' => $num('H9'), 'sto' => $num('H10'), 'single_suppl' => $num($byLabel['single'] ?: 'H11'),
                    'teen_discount' => $num($byLabel['teen'] ?: 'H13'), 'child_discount' => $num($byLabel['child'] ?: 'H14'),
                    'cost' => $haveCost ? round($cost, 2) : null, 'pax_total' => $paxTotal ?: null];
            $row['stospec'] = price_level_sheet_price($row, 'stospec', null, $grp);
            $d2 = $num('D2');
            $row['sto_formula'] = ($haveCost && $paxTotal && $d2 !== null) ? price_level_roundup5($cost * (1 + $d2) / $paxTotal) : null;
            $row['sto_check'] = $row['sto_formula'] !== null && $row['sto'] !== null ? ((int)$row['sto_formula'] === (int)round($row['sto'])) : null;
            $out[] = $row;
        }
        // STOSPEC already published (Roberto, 10 Nov 2026): the STOSPEC Calc of the season, when there is one, wins over the
        // computed price — its "Price to customer" (F9) per pax sheet. The computed one stays in stospec_formula.
        $spec = $grp ? null : calc_stospec_prices($token, $src);
        foreach ($out as $i => $row) {
            $out[$i]['stospec_formula'] = $row['stospec'];
            $out[$i]['stospec_source'] = 'formula';
            if ($spec && isset($spec['prices'][(int)$row['pax']])) {
                $out[$i]['stospec'] = $spec['prices'][(int)$row['pax']];
                $out[$i]['stospec_source'] = 'stospec_calc';
            }
        }
        return ['template' => $src, 'grp' => $grp, 'stospec_markup' => price_level_markup('stospec', null, $grp),
                'stospec_template' => $spec ? $spec['template'] : null, 'sheets' => $out];
    } finally {
        @unlink($tmp);
    }
}

// Folder of the published STOSPEC Calcs (F9 = the STOSPEC price per person of each pax sheet).
if (!defined('CALC_STOSPEC_DIR')) define('CALC_STOSPEC_DIR', CALC_PRICE_SEASON_DIR . 'STOSPEC/');

/**
 * Published STOSPEC prices of a template: the STOSPEC Calc with the same name ("Pumba_Calc.xlsx"), or
 * "<Name>_CalcSTOSPEC.xlsx" / "<Name>STOSPEC_Calc.xlsx" (Duma, Simba), in CALC_STOSPEC_DIR.
 * Returns ['template', 'prices' => [pax => F9]] or null (none, or unreadable: the computed price is used).
 */
function calc_stospec_prices(string $token, string $templatePath): ?array {
    $base = basename($templatePath);
    $name = preg_replace('/_Calc\.xlsx?$/i', '', $base);
    foreach ([$base, $name . '_CalcSTOSPEC.xlsx', $name . 'STOSPEC_Calc.xlsx'] as $cand) {
        try { $bytes = dropbox_download_text($token, CALC_STOSPEC_DIR . $cand); } catch (Throwable $e) { return null; }
        if ($bytes === null) continue;
        $tmp = tempnam(sys_get_temp_dir(), 'calcspec_');
        file_put_contents($tmp, $bytes);
        try {
            $ss = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp);
            $prices = [];
            foreach ($ss->getWorksheetIterator() as $ws) {
                $title = trim($ws->getTitle());
                if (stripos($title, 'PAX') === false) continue;
                try { $v = $ws->getCell('F9')->getCalculatedValue(); } catch (Throwable $e) { $v = null; }
                $pax = (int)preg_replace('/\D/', '', $title);
                if ($pax > 0 && is_numeric($v) && $v > 0 && !isset($prices[$pax])) $prices[$pax] = (int)round((float)$v);
            }
            return $prices ? ['template' => CALC_STOSPEC_DIR . $cand, 'prices' => $prices] : null;
        } catch (Throwable $e) {
            error_log('calc_stospec_prices ' . $cand . ': ' . $e->getMessage());
            return null;
        } finally {
            @unlink($tmp);
        }
    }
    return null;
}

// ════════════════════════════════════════════════════════════════════════════
//  Dropbox: download with rev / rev-checked upload
// ════════════════════════════════════════════════════════════════════════════

/** ['bytes'=>string, 'rev'=>string] or null if not found. */
function calc_dbx_download(string $token, string $path): ?array {
    $hdrs = [];
    $ch = curl_init('https://content.dropboxapi.com/2/files/download');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'Dropbox-API-Arg: ' . json_encode(['path' => $path])],
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$hdrs) {
            $p = strpos($line, ':');
            if ($p !== false) $hdrs[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
            return strlen($line);
        },
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code === 409) return null;
    if ($code !== 200) throw new RuntimeException("Dropbox download failed (HTTP $code): $body");
    $meta = json_decode($hdrs['dropbox-api-result'] ?? '{}', true) ?: [];
    return ['bytes' => $body, 'rev' => (string)($meta['rev'] ?? '')];
}

/** Upload only if the file is still at $rev (Dropbox mode=update). Returns metadata. */
function calc_dbx_upload_update(string $token, string $path, string $bytes, string $rev): array {
    $ch = curl_init('https://content.dropboxapi.com/2/files/upload');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/octet-stream',
            'Dropbox-API-Arg: ' . json_encode([
                'path' => $path, 'mode' => ['.tag' => 'update', 'update' => $rev],
                'autorename' => false, 'mute' => false,
            ]),
        ],
        CURLOPT_POSTFIELDS => $bytes,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code === 409 && stripos((string)$body, 'conflict') !== false) {
        throw new RuntimeException('The Calc changed in Dropbox since it was read (someone saved it, e.g. from Excel) — nothing written. Retry.');
    }
    if ($code !== 200) throw new RuntimeException("Dropbox upload failed (HTTP $code): $body");
    return json_decode($body, true) ?: [];
}

// ════════════════════════════════════════════════════════════════════════════
//  fill_calc
// ════════════════════════════════════════════════════════════════════════════

/** First row (from $from) whose column-A text contains all $needles, or 0. */
function calc_find_row($ws, array $needles, int $from = 1, int $to = 120): int {
    for ($r = $from; $r <= $to; $r++) {
        $t = strtoupper((string)$ws->getCell('A' . $r)->getValue());
        if ($t === '') continue;
        $all = true;
        foreach ($needles as $n) { if (strpos($t, strtoupper($n)) === false) { $all = false; break; } }
        if ($all) return $r;
    }
    return 0;
}

/** A number or throw. */
function calc_num($v, string $what): float {
    if (!is_numeric($v)) throw new InvalidArgumentException($what . ' must be a number.');
    return (float)$v;
}

/**
 * One price_components item for F9: a number, or arithmetic on numbers only ("90/6", "258*5",
 * "(250+71)/2"; a leading "=" is dropped). Returns ['text' => formula part, 'value' => float|null
 * (null for an expression)].
 */
function calc_price_component($c): array {
    if (is_int($c) || is_float($c) || (is_string($c) && is_numeric(trim($c)))) {
        $n = (float)$c;
        return ['text' => calc_fmt_num($n), 'value' => $n];
    }
    $s = is_string($c) ? str_replace(' ', '', ltrim(trim($c), '=')) : '';
    $ok = $s !== '' && preg_match('/^[0-9.+\-*\/()]+$/', $s) && preg_match('/\d/', $s)
       && !preg_match('/[+\-*\/]$|^[*\/]|[*\/][*\/+]|\(\)|\.\d*\./', $s);
    $depth = 0;
    if ($ok) foreach (str_split($s) as $ch) {
        if ($ch === '(') $depth++;
        elseif ($ch === ')' && --$depth < 0) break;
    }
    if (!$ok || $depth !== 0) {
        throw new InvalidArgumentException('price_components item ' . json_encode($c) . ' must be a number or arithmetic on numbers, e.g. 124, "90/6", "258*5".');
    }
    return ['text' => $s, 'value' => null];
}

/** 1625.0 → "1625", 12.5 → "12.5" (for formulas). */
function calc_fmt_num(float $n): string {
    return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
}

/** August supplement, USD per person per safari night (1–25 August). */
const CALC_AUG_SUPPL_PPPN = 35;

/**
 * A cost cell value from days[] (accommodation J, park_fees F): a number, or a
 * formula on numbers and cell refs ("=279", "=(250+71)*$B$1"). null clears the cell.
 */
function calc_cell_amount($val, string $what) {
    if ($val === null) return null;
    if (is_int($val) || is_float($val) || (is_string($val) && is_numeric(trim($val)))) return (float)$val;
    $s = trim((string)$val);
    if (preg_match('/^=[0-9A-Z$.+\-*\/() ]+$/i', $s)) return $s;
    throw new InvalidArgumentException($what . ' must be a number or a formula like "=279" or "=(250+71)*$B$1".');
}

/** Cell as shown in fill_calc's rows[]: value, or "formula → value" (saved value if $cached). */
function calc_cell_show($ws, string $ref, bool $cached) {
    $c = $ws->getCell($ref);
    $raw = $c->getValue();
    if (is_object($raw)) $raw = (string)$raw;   // RichText
    if ($raw === null || $raw === '') return null;
    if (is_string($raw) && strpos($raw, '=') === 0) {
        try { $val = $cached ? $c->getOldCalculatedValue() : $c->getCalculatedValue(); } catch (Throwable $e) { $val = '#ERR'; }
        if (is_float($val)) $val = round($val, 2);
        return $raw . ' → ' . ($val === null || $val === '' ? '?' : $val);
    }
    return is_float($raw) ? round($raw, 2) : $raw;
}

/** Day text (label + hotel) at the beach: Zanzibar / Pemba / Mafia / Kenya coast. */
function calc_is_beach_text(string $text): bool {
    foreach (sc_place_hits($text) as $h) { if ($h[2] === 'znz') return true; }
    return (bool)preg_match('/\b(mafia|diani|watamu|malindi|mombasa|lamu|kilifi|ukunda|beach)\b/i', $text);
}

/**
 * Fill a booking's Calc. $in (see docs/AGENT_API.md → fill_calc):
 *   request_id, file?, pax_sheet?, adults?, teens?, children?, start_date (Y-m-d),
 *   price_components[] (numbers or arithmetic on numbers → F9 "=a+b/6+c*5"), days[] {row_offset?, label?,
 *   flight? (route id/name), flight_cost_pp?, jeep? (D), drinks? (E), activity? {amount?|rate?, desc?},
 *   park_fees? (F), park_fees_desc? (G), accommodation? (J), hotel? (K), repeat?} — a field given as null
 *   empties its cell(s), an absent field keeps the template —, keep_extra_rows? (else the template day
 *   rows after the last day are emptied A–K: cleared_rows[]), no_jeep? (clears D and E on every row),
 *   total_price? (F10), total_price_note? (G10), notes[]? (M1…), guests[] {name,title,country?}, room_type?,
 *   adults_teen_chd?, arrival?, departure?, mid_date? (first beach night), august_supplement?, confirm?
 * Only arrival / departure (+ request_id, file, pax_sheet, confirm) → calc_fill_details(): those cells and nothing else.
 * $commit false → everything is built and verified on a temp copy, nothing uploaded.
 * The result lists every day row (B–K, "formula → value") with the columns this call changed.
 */
function calc_fill(PDO $db, array $in, bool $commit): array {
    if (calc_details_only($in)) return calc_fill_details($db, $in, $commit);
    calc_require_spreadsheet();
    $warnings = [];

    // ── Request + Calc file ──────────────────────────────────────────────────
    $st = $db->prepare("SELECT * FROM requests WHERE id = ?");
    $st->execute([(int)($in['request_id'] ?? 0)]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new InvalidArgumentException('Request not found.');
    $token = dropbox_get_access_token();
    $loc   = calc_locate_request($token, $r, (string)($in['file'] ?? ''));   // GRP member: else the group folder
    $dir   = $loc['dir'];
    $pick  = $loc['pick'];
    $file  = $pick['file'];
    $warnings = array_merge($warnings, $pick['warnings']);
    if ($loc['in_group']) $warnings[] = 'No Calc in the client folder — this is the group Calc ' . $dir . '/' . $file . '.';
    $path = $dir . '/' . $file;
    $dl = calc_dbx_download($token, $path);
    if ($dl === null) throw new RuntimeException('Could not download ' . $path);

    $tmpIn  = tempnam(sys_get_temp_dir(), 'calcin_');
    $tmpOut = tempnam(sys_get_temp_dir(), 'calcout_');
    file_put_contents($tmpIn, $dl['bytes']);

    try {
        $ss = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpIn);

        // ── 1) Keep only the confirmed pax sheet ─────────────────────────────
        $adults   = isset($in['adults'])   ? (int)$in['adults']   : null;
        $teens    = isset($in['teens'])    ? (int)$in['teens']    : 0;
        $children = isset($in['children']) ? (int)$in['children'] : 0;
        $want = trim((string)($in['pax_sheet'] ?? ''));
        if ($want === '') {
            $n = $adults !== null ? $adults + $teens + $children : (int)($r['pax'] ?? 0);
            if ($n <= 0) throw new InvalidArgumentException('Give pax_sheet (e.g. "2PAX") or adults.');
            $want = $n . 'PAX';
        }
        $keep = null;
        foreach ($ss->getSheetNames() as $i => $nm) { if (strcasecmp(trim($nm), $want) === 0) { $keep = $nm; break; } }
        if ($keep === null) throw new InvalidArgumentException('Sheet "' . $want . '" not in the Calc. Sheets: ' . implode(', ', $ss->getSheetNames()));

        // Only the other pax sheets go. RECAP and every non-pax sheet stay (GRP quotes keep
        // their RECAP). In a group calc a pax sheet is a bare "3PAX"; client sheets like
        // "1PAX Cacioli" stay. keep_sheets[] saves more (trailing spaces / case ignored).
        $names = $ss->getSheetNames();
        $group = sc_has_recap($names);
        $keepWant = isset($in['keep_sheets']) ? (array)$in['keep_sheets'] : [];
        foreach ($keepWant as $w) {
            $found = false;
            foreach ($names as $nm) { if (strcasecmp(trim($nm), trim((string)$w)) === 0) { $found = true; break; } }
            if (!$found) throw new InvalidArgumentException('keep_sheets: "' . $w . '" not in the Calc. Sheets: ' . implode(', ', $names));
        }
        $extra = []; $removed = [];
        foreach ($names as $nm) {
            if ($nm === $keep) continue;
            $t = trim($nm);
            $isPax = $group ? (bool)preg_match('/^\d+\s*PAX$/i', $t) : stripos($t, 'PAX') !== false;
            foreach ($keepWant as $w) { if (strcasecmp($t, trim((string)$w)) === 0) { $isPax = false; break; } }
            if ($isPax) $removed[] = $nm; else $extra[] = $nm;
        }

        // Kept sheets whose formulas point at a removed sheet would show #REF!.
        if ($removed && $extra) {
            $pats = [];
            foreach ($removed as $nm) {
                $pats[] = "'" . preg_quote(str_replace("'", "''", $nm), '/') . "'!";
                if (preg_match('/^[A-Za-z0-9_.]+$/', $nm)) $pats[] = '(?<![A-Za-z0-9_.\'])' . preg_quote($nm, '/') . '!';
            }
            $re = '/' . implode('|', $pats) . '/i';
            foreach ($extra as $nm) {
                $xs = $ss->getSheetByName($nm);
                $bad = [];
                foreach ($xs->getCoordinates() as $coord) {
                    $f = $xs->getCell($coord)->getValue();
                    if (is_string($f) && strpos($f, '=') === 0 && preg_match($re, $f)) $bad[] = $coord;
                }
                if ($bad) $warnings[] = 'Sheet "' . trim($nm) . '": ' . count($bad) . ' formula(s) refer to removed sheets (e.g. '
                                      . implode(', ', array_slice($bad, 0, 5)) . ') and will show #REF! — add those sheets to keep_sheets if they are needed.';
            }
        }

        foreach (array_reverse($ss->getSheetNames(), true) as $i => $nm) {
            if (in_array($nm, $removed, true)) $ss->removeSheetByIndex($i);
        }
        $ws = $ss->getSheetByName($keep);
        $ss->setActiveSheetIndex($ss->getIndex($ws));

        if ($adults !== null) {
            $ws->setCellValue('B2', $adults); $ws->setCellValue('B3', $teens); $ws->setCellValue('B4', $children);
        }
        $paxTot = (int)$ws->getCell('B1')->getCalculatedValue();
        if ($adults === null) $adults = (int)$ws->getCell('B2')->getCalculatedValue();

        // ── 2) Clear H6:I14 ──────────────────────────────────────────────────
        foreach (['H', 'I'] as $col) for ($row = 6; $row <= 14; $row++) $ws->setCellValue($col . $row, null);

        // ── 3) F9 = formula of the price components (written after the days:
        //       the August supplement is computed from them) ─────────────────
        $comps = isset($in['price_components']) && is_array($in['price_components']) ? $in['price_components'] : [];
        if (!$comps) throw new InvalidArgumentException('price_components is required, e.g. [1625, 255, 70] (see get_rates).');
        $parts = []; $compVals = [];
        foreach ($comps as $c) {
            $p = calc_price_component($c);
            $parts[] = $p['text'];
            if ($p['value'] !== null) $compVals[] = $p['value'];   // plain numbers: August double-count check
        }

        // ── 4) Dates + days ──────────────────────────────────────────────────
        $start = (string)($in['start_date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) throw new InvalidArgumentException('start_date must be YYYY-MM-DD.');
        $hdr = calc_find_row($ws, ['DATE'], 1, 40);
        if (!$hdr) $hdr = 16;
        $first = $hdr + 1;
        $totals = calc_find_row($ws, ['TOTAL'], $first, $first + 40);
        if (!$totals) throw new RuntimeException('Could not find the Totals row of the itinerary.');
        $maxRow = $totals - 1;

        $ws->setCellValue('A' . $first, \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(new DateTime($start)));

        // Last day row already in the template (date or cascade formula in col A).
        $lastTpl = $first;
        for ($row = $first + 1; $row <= $maxRow; $row++) {
            $a = $ws->getCell('A' . $row)->getValue();
            if (is_string($a) && strpos($a, '=') === 0) $lastTpl = $row;
        }

        // Template values of B–K before any change (rows[].changed, hotel-change warning).
        $dayCols = ['B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K'];
        $before = []; $tplJ = [];
        for ($row = $first; $row <= $maxRow; $row++) {
            foreach ($dayCols as $col) $before[$row][$col] = $ws->getCell($col . $row)->getValue();
            $tplJ[$row] = calc_cell_show($ws, 'J' . $row, true);
        }

        // Beach-only stay on a safari template: no jeep, no drinks (days[].jeep / drinks still win).
        if (!empty($in['no_jeep'])) {
            for ($row = $first; $row <= $maxRow; $row++) { $ws->setCellValue('D' . $row, null); $ws->setCellValue('E' . $row, null); }
        }

        $flights = null; $acts = null;
        $cursor = $first;
        $lastRow = $lastTpl;
        $lastDay = 0;   // last row written by days[] (0 = no days given)
        foreach ((isset($in['days']) && is_array($in['days']) ? $in['days'] : []) as $k => $d) {
            if (isset($d['row_offset'])) $cursor = $first + (int)$d['row_offset'];
            $rep = max(1, (int)($d['repeat'] ?? 1));
            // Cost cells are validated once per entry and copied to every repeated row.
            // A key present with null = empty cell; a key absent = template left as is.
            $accom = array_key_exists('accommodation', $d) ? calc_cell_amount($d['accommodation'], 'days[' . $k . '].accommodation') : false;
            $fees  = array_key_exists('park_fees', $d)     ? calc_cell_amount($d['park_fees'], 'days[' . $k . '].park_fees') : false;
            $jeep  = array_key_exists('jeep', $d)          ? calc_cell_amount($d['jeep'], 'days[' . $k . '].jeep') : false;
            $drink = array_key_exists('drinks', $d)        ? calc_cell_amount($d['drinks'], 'days[' . $k . '].drinks') : false;
            // Flight cleared: "flight": null (and no flight_cost_pp), or "flight_cost_pp": null / 0 (and no flight).
            $flightClear = (array_key_exists('flight', $d) && ($d['flight'] === null || $d['flight'] === '') && !isset($d['flight_cost_pp']))
                        || (array_key_exists('flight_cost_pp', $d) && ($d['flight_cost_pp'] === null || (is_numeric($d['flight_cost_pp']) && (float)$d['flight_cost_pp'] == 0.0)) && empty($d['flight']));
            $actClear = array_key_exists('activity', $d) && ($d['activity'] === null || $d['activity'] === [] || $d['activity'] === '');
            if (array_key_exists('activity', $d) && !$actClear && !is_array($d['activity'])) {
                throw new InvalidArgumentException('days[' . $k . '].activity must be {amount|rate, desc} or null.');
            }
            for ($j = 0; $j < $rep; $j++, $cursor++) {
                $row = $cursor;
                if ($row > $maxRow) throw new InvalidArgumentException('Too many days: row ' . $row . ' is past the itinerary table (last row ' . $maxRow . ').');
                if ($row > $lastDay) $lastDay = $row;
                if (array_key_exists('label', $d)) {
                    $lbl = $d['label'] === null ? '' : trim((string)$d['label']);
                    $ws->setCellValue('B' . $row, $lbl === '' ? null : $lbl);
                }

                // Jeep (D), drinks (E).
                if ($jeep !== false) $ws->setCellValue('D' . $row, $jeep);
                if ($drink !== false) $ws->setCellValue('E' . $row, $drink);

                // Park fees (F) + description (G); accommodation cost (J).
                if ($fees !== false) $ws->setCellValue('F' . $row, $fees);
                if (array_key_exists('park_fees_desc', $d)) $ws->setCellValue('G' . $row, $d['park_fees_desc'] === null ? null : (string)$d['park_fees_desc']);
                if ($accom !== false) $ws->setCellValue('J' . $row, $accom);

                // Flight: cost from the rate table (route) — never guessed.
                if ($flightClear) {
                    $ws->setCellValue('C' . $row, null);
                } elseif (!empty($d['flight']) || isset($d['flight_cost_pp'])) {
                    $cost = null;
                    if (!empty($d['flight'])) {
                        if ($flights === null) $flights = calc_flight_rates($db, '', date('Y-m-d', strtotime($start . ' +' . ($row - $first) . ' days')));
                        $fr = calc_pick_rate($flights, $d['flight'], 'route', 'Flight route');
                        if ($fr['cost_pp'] === null) throw new InvalidArgumentException('Flight route "' . $fr['route'] . '" has no cost in the rate table — add it in Pricing → Flight Routes.');
                        $cost = $fr['cost_pp'];
                        if (isset($d['flight_cost_pp']) && (float)$d['flight_cost_pp'] !== $cost) {
                            $warnings[] = 'Row ' . $row . ': flight_cost_pp ' . $d['flight_cost_pp'] . ' ≠ rate table ' . $cost . ' (' . $fr['route'] . ') — used the rate table.';
                        }
                    } else {
                        $cost = calc_num($d['flight_cost_pp'], 'flight_cost_pp');
                        $known = bs_known_flight_costs();
                        if ($known !== null && !in_array($cost, $known, true)) {
                            $warnings[] = 'Row ' . $row . ': flight cost ' . $cost . ' pp is not in the flight rate table — pass "flight" (route) instead.';
                        }
                    }
                    $ws->setCellValue('C' . $row, '=' . calc_fmt_num($cost) . '*$B$1');
                }

                // Activity / transfer: amount (cost) in H, description in I. null → both empty.
                if ($actClear) {
                    $ws->setCellValue('H' . $row, null);
                    $ws->setCellValue('I' . $row, null);
                } elseif (!empty($d['activity']) && is_array($d['activity'])) {
                    $a = $d['activity'];
                    $amount = null; $desc = (string)($a['desc'] ?? '');
                    if (!empty($a['rate'])) {
                        if ($acts === null) $acts = calc_activity_rates($db, '', $start);
                        $ar = calc_pick_rate($acts, $a['rate'], 'name', 'Activity rate');
                        if ($ar['cost'] === null) throw new InvalidArgumentException('Activity "' . $ar['name'] . '" has no cost in the rate table.');
                        $amount = $ar['cost'];
                        if ($desc === '') $desc = $ar['name'];
                    } else {
                        $amount = calc_cell_amount($a['amount'] ?? null, 'activity.amount');
                        if ($amount === null) throw new InvalidArgumentException('activity.amount must be a number or a formula like "=279" or "=(250+71)*$B$1".');
                    }
                    $ws->setCellValue('H' . $row, $amount);
                    $ws->setCellValue('I' . $row, $desc === '' ? null : $desc);
                }

                if (array_key_exists('hotel', $d)) {
                    $newK = $d['hotel'] === null ? '' : trim((string)$d['hotel']);
                    $oldK = trim((string)$before[$row]['K']);
                    if ($accom === false && $oldK !== '' && $newK !== '' && strcasecmp($oldK, $newK) !== 0) {
                        $warnings[] = 'Row ' . $row . ': hotel changed (' . $oldK . ' → ' . $newK . '), J cost left from the template ('
                                    . $oldK . ' ' . ($tplJ[$row] === null ? 'empty' : $tplJ[$row]) . ') — pass "accommodation".';
                    }
                    $ws->setCellValue('K' . $row, $newK === '' ? null : $newK);
                }
                if ($row > $lastRow) $lastRow = $row;
            }
        }

        // Template day rows after the last day of days[] (up to the Totals row): A–K emptied
        // (date cascade, label, costs, descriptions, hotel), formatting and Totals untouched —
        // else the parser reads the trip on to the template's last day. keep_extra_rows: true keeps them.
        $clearedRows = [];
        if ($lastDay && empty($in['keep_extra_rows'])) {
            for ($row = $lastDay + 1; $row <= $maxRow; $row++) {
                $had = false;
                foreach (array_merge(['A'], $dayCols) as $col) {
                    $v = $ws->getCell($col . $row)->getValue();
                    if ($v !== null && !(is_string($v) && trim($v) === '')) $had = true;
                    if ($v !== null) $ws->setCellValue($col . $row, null);
                }
                if ($had) $clearedRows[] = $row;
            }
            $lastRow = $lastDay;
        }

        // Date cascade A{first+1}..A{lastRow}: =SUM(A{n-1}+1), same format as A{first+1}.
        $fmtRef = 'A' . ($first + 1);
        for ($row = $first + 1; $row <= $lastRow; $row++) {
            $a = $ws->getCell('A' . $row)->getValue();
            if (!(is_string($a) && strpos($a, '=') === 0)) {
                $ws->setCellValue('A' . $row, '=SUM(A' . ($row - 1) . '+1)');
                $ws->duplicateStyle($ws->getStyle($fmtRef), 'A' . $row);
            }
        }
        $nDays = $lastRow - $first + 1;
        $endExpected = date('Y-m-d', strtotime($start . ' +' . ($nDays - 1) . ' days'));
        $midDate = isset($in['mid_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$in['mid_date']) ? (string)$in['mid_date'] : null;

        // August supplement: safari nights (not beach: from mid_date, else by place
        // name in B/K) between 1 and 25 August, CALC_AUG_SUPPL_PPPN pp each.
        $augDates = [];
        for ($row = $first; $row < $lastRow; $row++) {
            $date = date('Y-m-d', strtotime($start . ' +' . ($row - $first) . ' days'));
            if (substr($date, 5, 2) !== '08' || (int)substr($date, 8, 2) > 25) continue;
            $beach = $midDate !== null ? $date >= $midDate
                   : calc_is_beach_text($ws->getCell('B' . $row)->getValue() . ' ' . $ws->getCell('K' . $row)->getValue());
            if (!$beach) $augDates[] = $date;
        }
        $augAmount = CALC_AUG_SUPPL_PPPN * count($augDates);
        $augCheck  = null;
        if (!empty($in['august_supplement'])) {
            if ($augDates) {
                if (in_array((float)$augAmount, $compVals, true)) $warnings[] = 'price_components already has ' . $augAmount . ' — check the August supplement is not counted twice.';
                $parts[] = calc_fmt_num($augAmount);
            } else {
                $warnings[] = 'august_supplement: no safari night between 1 and 25 August — nothing added.';
            }
        } elseif ($augDates && !array_key_exists('august_supplement', $in) && !in_array((float)$augAmount, $compVals, true)) {
            $augCheck = ['level' => 'warn', 'msg' => count($augDates) . ' safari night(s) between 1 and 25 August ('
                        . implode(', ', array_map('sc_fmt', $augDates)) . ') but no August supplement (' . CALC_AUG_SUPPL_PPPN . ' pp × '
                        . count($augDates) . ' = ' . $augAmount . ') in price_components — pass "august_supplement": true (or false if it does not apply).'];
        }
        $ws->setCellValue('F9', '=' . implode('+', $parts));
        try { $f9v = $ws->getCell('F9')->getCalculatedValue(); } catch (Throwable $e) { $f9v = null; }
        if (!is_numeric($f9v)) throw new InvalidArgumentException('price_components give F9 = ' . '=' . implode('+', $parts) . ', which does not compute to a number.');

        // F10 / G10: per-car transfers added after the per-person total ("=F9*$B$1+100", "Inc Dar transfers").
        if (isset($in['total_price'])) {
            $ws->setCellValue('F10', calc_cell_amount($in['total_price'], 'total_price'));
        }
        if (array_key_exists('total_price_note', $in)) {
            $ws->setCellValue('G10', $in['total_price_note'] === null ? null : (string)$in['total_price_note']);
        }

        // Price notes (quotes given to the agency): column M from M1 down to the row above the
        // day-table header — never EXTRA DETAILS (client data for the staff) nor L–O of the
        // Totals row (they enter B7/B8). notes: [] empties that area; absent = left as is.
        $notesOut = null;
        if (array_key_exists('notes', $in)) {
            $notes = $in['notes'] === null ? [] : (array)$in['notes'];
            $notes = array_values(array_filter(array_map(function ($n) { return trim((string)$n); }, $notes), 'strlen'));
            $room = $hdr - 1;
            if (count($notes) > $room) throw new InvalidArgumentException('notes: at most ' . $room . ' lines (M1:M' . $room . ').');
            for ($row = 1; $row <= $room; $row++) {
                $cur = $ws->getCell('M' . $row)->getValue();
                if (is_string($cur) && strpos($cur, '=') === 0) throw new InvalidArgumentException('notes: M' . $row . ' holds a formula (' . $cur . ') — not a notes area in this Calc.');
                $ws->setCellValue('M' . $row, $notes[$row - 1] ?? null);
            }
            $notesOut = $notes;
        }

        // ── 5) Guests, room type, pax text, flights ──────────────────────────
        $guests = isset($in['guests']) && is_array($in['guests']) ? $in['guests'] : [];
        $gRow = calc_find_row($ws, ['NAME', 'FIRST'], $totals, $totals + 40);
        $gRow = $gRow ? $gRow + 1 : 43;
        // Promoservice / Lamprati / Elena agencies (folder "(Agency-PS-Agent)") are Italian.
        $agType = preg_match('/-(PS|LAM|ELE)-/i', (string)$r['practice_code']) ? 'it' : '';
        $titles = [];
        foreach ($guests as $i => $g) {
            $row = $gRow + $i;
            $name = strtoupper(trim((string)($g['name'] ?? '')));
            if ($name === '') continue;
            $title = strtoupper(trim((string)($g['title'] ?? '')));
            $country = strtoupper(trim((string)($g['country'] ?? '')));
            if ($country === '' && $agType === 'it') { $country = 'ITALY'; $warnings[] = 'Country of ' . $name . ' inferred as ITALY (Italian agency).'; }
            $ws->setCellValue('A' . $row, $name);
            $ws->setCellValue('B' . $row, $title !== '' ? $title : null);
            $ws->setCellValue('F' . $row, $country !== '' ? $country : null);
            $titles[] = $title;
        }

        $roomType = trim((string)($in['room_type'] ?? ''));
        if ($roomType === '' && count($titles) === 2) {
            sort($titles);
            if ($titles === ['MR', 'MRS'] || $titles === ['MR', 'MS']) $roomType = '1 DBL';
        }
        $rtRow = calc_find_row($ws, ['ROOMS TYPE'], $totals, $totals + 40);
        if ($roomType !== '' && $rtRow) $ws->setCellValue('A' . ($rtRow + 1), $roomType);
        elseif ($roomType === '') $warnings[] = 'room_type not given and not inferable — A' . ($rtRow ? $rtRow + 1 : 37) . ' left as is.';

        $atc = trim((string)($in['adults_teen_chd'] ?? ''));
        if ($atc === '') {
            $atc = $adults . ' adults';
            if ($teens)    $atc .= ', ' . $teens . ' teen' . ($teens > 1 ? 's' : '');
            if ($children) $atc .= ', ' . $children . ' child' . ($children > 1 ? 'ren' : '');
        }
        $atRow = calc_find_row($ws, ['ADULTS/TEEN'], $totals, $totals + 40);
        if ($atRow) $ws->setCellValue('A' . ($atRow + 1), $atc);

        $arrRow = calc_find_row($ws, ['ARRIVAL', 'DETAIL'], $totals, $totals + 60);
        $depRow = calc_find_row($ws, ['DEPARTURE', 'DETAIL'], $totals, $totals + 60);
        if (!empty($in['arrival'])   && $arrRow) $ws->setCellValue('A' . ($arrRow + 1), (string)$in['arrival']);
        if (!empty($in['departure']) && $depRow) $ws->setCellValue('A' . ($depRow + 1), (string)$in['departure']);

        // ── 6) Recalculate + save (cached values written for the Hub parser) ──
        \PhpOffice\PhpSpreadsheet\Calculation\Calculation::getInstance($ss)->clearCalculationCache();
        $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($ss, 'Xlsx');
        $writer->setPreCalculateFormulas(true);
        $writer->save($tmpOut);
        $bytes = (string)file_get_contents($tmpOut);

        // Day rows as written (B–K, formulas with their value) + what this call changed.
        $rows = [];
        for ($row = $first; $row <= $lastRow; $row++) {
            $cells = []; $changed = [];
            foreach ($dayCols as $col) {
                $show = calc_cell_show($ws, $col . $row, false);
                if ($show !== null) $cells[$col] = $show;
                $old = $before[$row][$col] ?? null;
                $new = $ws->getCell($col . $row)->getValue();
                if ((string)$old !== (string)$new) $changed[] = $col;
            }
            $rows[] = ['row' => $row, 'date' => date('Y-m-d', strtotime($start . ' +' . ($row - $first) . ' days')),
                       'cells' => $cells, 'changed' => $changed];
        }

        $expect = ['start' => $start, 'end' => $endExpected, 'mid' => $midDate, 'sheet' => $keep, 'extra_checks' => $augCheck ? [$augCheck] : []];
        $result = [
            'ok'        => true,
            'dry_run'   => !$commit,
            'file'      => $path,
            'sheet'     => $keep,
            'kept_sheets'    => array_map('trim', $ss->getSheetNames()),
            'removed_sheets' => $removed,
            'days'      => $nDays,
            'start'     => $start,
            'end'       => $endExpected,
            'f9'        => '=' . implode('+', $parts),
            'f10'       => calc_cell_show($ws, 'F10', false),
            'august_supplement' => ['safari_nights' => $augDates, 'pp_per_night' => CALC_AUG_SUPPL_PPPN, 'amount_pp' => $augAmount,
                                    'added' => !empty($in['august_supplement']) && $augDates ? true : false],
            'rows'      => $rows,
            'cleared_rows' => $clearedRows,
            'warnings'  => $warnings,
        ];
        if ($notesOut !== null) $result['notes'] = $notesOut;

        if (!$commit) {
            $result['verify'] = calc_verify($tmpOut, $expect);
            $result['message'] = 'Dry run — Calc built and verified on a copy, nothing uploaded. Resend with "confirm": true to write it.';
            return $result;
        }

        // ── 7) Upload (only if unchanged since read) + re-download + verify ──
        $meta = calc_dbx_upload_update($token, $path, $bytes, $dl['rev']);
        $back = calc_dbx_download($token, $path);
        file_put_contents($tmpOut, $back ? $back['bytes'] : '');
        $result['rev']     = (string)($meta['rev'] ?? '');
        $result['verify']  = calc_verify($tmpOut, $expect);
        $result['message'] = 'Calc written to Dropbox and re-verified.';
        if (function_exists('timeline_log')) {
            $vf = $result['verify'];
            timeline_log((int)$in['request_id'], 'calc_update', 'Calc filled — ' . (is_array($keep) ? implode('/', $keep) : (string)$keep) . ', ' . $nDays . ' days from ' . $start,
                ['body' => 'Total ' . ($vf['total_price'] !== null ? number_format($vf['total_price'], 2) : '?')
                           . ($vf['to_price_pp'] !== null ? ' · TO price pp ' . number_format($vf['to_price_pp'], 2) : '')
                           . ($vf['passed'] ? '' : "\nVerification found errors."),
                 'refs' => ['calc_file' => basename($path), 'price_total' => $vf['total_price'], 'currency' => 'USD']]);
        }
        return $result;
    } finally {
        @unlink($tmpIn); @unlink($tmpOut);
    }
}

/**
 * fill_calc with only arrival / departure: the guests' flights of a booking already priced (calc_details_service.php).
 * No price, date, pax or sheet is touched. Checked on the local copy before the upload, and again on the file read back.
 * @throws DomainException (several pax sheets, title not found: 422) | InvalidArgumentException | RuntimeException
 */
function calc_fill_details(PDO $db, array $in, bool $commit): array {
    $st = $db->prepare("SELECT * FROM requests WHERE id = ?");
    $st->execute([(int)($in['request_id'] ?? 0)]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new InvalidArgumentException('Request not found.');
    $token = dropbox_get_access_token();
    $loc  = calc_locate_request($token, $r, (string)($in['file'] ?? ''));   // GRP member: else the group folder
    $path = $loc['dir'] . '/' . $loc['pick']['file'];
    $warnings = $loc['pick']['warnings'];
    if ($loc['in_group']) $warnings[] = 'No Calc in the client folder — this is the group Calc ' . $path . '.';
    $dl = calc_dbx_download($token, $path);
    if ($dl === null) throw new RuntimeException('Could not download ' . $path);

    $tmpIn  = tempnam(sys_get_temp_dir(), 'calcin_');
    $tmpOut = tempnam(sys_get_temp_dir(), 'calcout_');
    try {
        file_put_contents($tmpIn, $dl['bytes']);
        $b = calc_details_build($tmpIn, $tmpOut, $in, ['flight_costs' => bs_known_flight_costs(), 'hotel_cost' => 'error']);
        $result = ['ok' => true, 'dry_run' => !$commit, 'mode' => 'details', 'file' => $path, 'sheet' => $b['sheet'], 'changes' => $b['changes'],
                   'warnings' => array_merge($warnings, $b['warnings']), 'verify' => $b['verify']];
        if (!$b['changes']) {
            $result['message'] = 'The Calc already holds these details — nothing to write.';
            return $result;
        }
        if (!$b['verify']['passed']) {
            $result['message'] = 'Check failed on the copy — nothing uploaded.';
            return $result;
        }
        if (!$commit) {
            $result['message'] = 'Dry run — only the cells in changes[] would be written. Resend with "confirm": true to write them.';
            return $result;
        }
        $meta = calc_dbx_upload_update($token, $path, (string)file_get_contents($tmpOut), $dl['rev']);
        $result['rev'] = (string)($meta['rev'] ?? '');
        $back = calc_dbx_download($token, $path);
        file_put_contents($tmpOut, $back ? $back['bytes'] : '');
        $result['verify']  = calc_details_verify($tmpIn, $tmpOut, $b['sheet'], array_column($b['changes'], 'to', 'cell'));
        $result['message'] = 'Calc written to Dropbox and re-verified: only the cells in changes[].';
        if (function_exists('timeline_log')) {
            $body = [];
            foreach ($b['changes'] as $c) $body[] = ucfirst($c['field']) . ' (' . $c['cell'] . '): ' . $c['to'];
            timeline_log((int)$r['id'], 'calc_update', 'Flights updated in the Calc', ['body' => implode("\n", $body), 'refs' => ['calc_file' => basename($path)]]);
        }
        return $result;
    } finally {
        @unlink($tmpIn); @unlink($tmpOut);
    }
}

/**
 * Post-write verification of a Calc file, read the way the Hub reads it (saved
 * values only): house rules + dates seen by the parser + key figures.
 */
function calc_verify(string $path, array $expect): array {
    $sheet = $expect['sheet'] ?? null;
    $checks = sc_calc_rule_checks($path, ['mid' => $expect['mid'] ?? null, 'flight_costs' => bs_known_flight_costs(), 'hotel_cost' => 'error', 'sheet' => $sheet]);
    foreach ($expect['extra_checks'] ?? [] as $c) $checks[] = $c;
    $v = sc_xlsx_cells($path, $sheet);
    $trip = sc_trip_dates($v);
    if ($trip['start'] === $expect['start'] && $trip['end'] === $expect['end']) {
        $checks[] = ['level' => 'ok', 'msg' => 'Hub parser reads ' . sc_fmt($trip['start']) . ' → ' . sc_fmt($trip['end']) . '.'];
    } else {
        $checks[] = ['level' => 'error', 'msg' => 'Hub parser reads ' . sc_fmt($trip['start']) . ' → ' . sc_fmt($trip['end'])
                     . ', expected ' . sc_fmt($expect['start']) . ' → ' . sc_fmt($expect['end']) . '.'];
    }
    $num = function ($ref) use ($v) { return isset($v[$ref]) && is_numeric($v[$ref]) ? round((float)$v[$ref], 2) : null; };
    $errors = 0;
    foreach ($checks as $c) if ($c['level'] === 'error') $errors++;
    return [
        'passed'            => $errors === 0,
        'checks'            => $checks,
        'price_to_customer' => $num('F9'),
        'total_price'       => $num('F10'),
        'total_costs'       => $num('B7'),
        'margin'            => $num('B10'),
        'to_price_pp'       => $num('D10'),
    ];
}

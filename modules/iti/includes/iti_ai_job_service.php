<?php
/**
 * iti_ai_job_service.php — "Create Program with AI" (Roberto, 29 Nov 2026).
 *
 * The seller picks a Calc template on the request page and lists the changes (pax, rooms, lodges to change,
 * activities with day, nights to add / remove, beach extension). The request goes in a queue
 * (iti_ai_program_jobs); the AI worker on Roberto's PC (tools/ai_program_worker.php → Claude Code, skill
 * docs/skills/ai-program.md) claims it through the Agent API, copies the template into the request folder (or starts
 * from a Calc the seller already made in the folder, spec base_calc — 30 Nov 2026),
 * fills the Calc (fill_calc), builds the programme from the Calc (iti_final_from_calc) and closes the job.
 * Missing information → the worker asks the seller (needs_info, mail); the seller answers on the page and the
 * job goes back to the queue. A finished job is "done" until the seller validates the Calc (price check):
 * the seller is responsible for the price, as when the Calc was filled by hand.
 *
 * Lodge costs are not in the Hub: the worker reads them in the contracts (/000_Contracts) and records each one
 * in iti_lodge_costs with its source (proposed); the seller's validation confirms the costs of that job, and
 * the worker reuses confirmed costs next time (still naming the source). Roberto can approve / reject any row.
 *
 * Partner trips (8 Dec 2026; Kenya with BTG): one local partner does every service. The seller uploads the Calc, the
 * partner's program and the partner's price — BTG writes it in the mail, not in the program nor the invoice: a mail file or
 * the mail text pasted, or an invoice (spec.partner, aij_partner_*): no template days / lodge changes; the worker writes
 * the days from the partner's program and the cost from the price.
 *
 * Shared by modules/iti/program_ai.php (form, status, answer, validate) and the Agent API (ai_program_*,
 * lodge_costs, lodge_cost_propose). Statuses: queued → working → needs_info / done → validated; failed; cancelled.
 */

const AIJ_STATUSES = [
    'queued'     => ['label' => 'In queue',            'color' => '#6b7280'],
    'working'    => ['label' => 'AI working',          'color' => '#1565c0'],
    'needs_info' => ['label' => 'Needs your answer',   'color' => '#e65100'],
    'done'       => ['label' => 'Ready — check the Calc', 'color' => '#6a1b9a'],
    'validated'  => ['label' => 'Validated',           'color' => '#2e7d32'],
    'failed'     => ['label' => 'Failed',              'color' => '#c62828'],
    'cancelled'  => ['label' => 'Cancelled',           'color' => '#9ca3af'],
];
const AIJ_OPEN       = ['queued', 'working', 'needs_info'];
// Steps of a working job shown on program_ai.php; the worker sends `phase` with its heartbeats (ai_program_update).
const AIJ_PHASES     = ['read' => 'Reading the request', 'calc' => 'Filling the Calc', 'program' => 'Building the program', 'texts' => 'Writing the days'];
const AIJ_STALE_MIN  = 45;   // a "working" job with no heartbeat for this long goes back to the queue
const AIJ_MAX_TRIES  = 3;    // claims before a job is failed
const AIJ_LANGS      = ['it', 'en', 'fr', 'es', 'de'];
const AIJ_ROOM_TYPES = ['double' => 'Double', 'twin' => 'Twin', 'triple' => 'Triple', 'single' => 'Single', 'family' => 'Family', 'quad' => 'Quad'];
const AIJ_COST_BASIS = ['pppn' => 'per person per night (sharing)', 'room' => 'per room per night', 'pp_stay' => 'per person per stay', 'other' => 'other (see extras)'];
const AIJ_COST_STATUS = ['proposed', 'confirmed', 'approved', 'rejected'];
const AIJ_PAGE_URL   = 'https://hub.savannahexplorers.com/modules/iti/program_ai.php';
// Partner trips: where the uploads go in the request folder, what is accepted.
const AIJ_PARTNER_DIR      = 'partner';    // the partner's program and price (mail / invoice) — a price mail is not an invoice: not in invoices/
const AIJ_PARTNER_DOC_EXT  = ['pdf', 'docx', 'doc'];
const AIJ_PARTNER_PRICE_EXT = ['eml', 'msg', 'txt', 'pdf', 'docx', 'doc', 'xlsx', 'jpg', 'jpeg', 'png'];
const AIJ_PARTNER_TEXT_MAX = 20000;        // pasted mail text, characters
const AIJ_PARTNER_MIN_MARKUP = 0.18;       // price to the client ≥ partner's net cost × 1.18 (Roberto, 8 Dec 2026), checked by the worker
const AIJ_PARTNER_MAX      = 20 * 1024 * 1024;
const AIJ_PARTNER_DESTS    = ['Kenya', 'Uganda', 'Rwanda'];

// ── Schema ───────────────────────────────────────────────────────────────────

function aij_schema(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    // Same DDL as migrations/090_iti_ai_program_jobs.sql
    $db->exec("CREATE TABLE IF NOT EXISTS iti_ai_program_jobs (
        id INT AUTO_INCREMENT PRIMARY KEY, request_id INT NOT NULL, requested_by VARCHAR(60) NOT NULL,
        mode VARCHAR(20) NOT NULL DEFAULT 'calc_template', program VARCHAR(60) NOT NULL, spec_json MEDIUMTEXT NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'queued', messages_json MEDIUMTEXT DEFAULT NULL, result_json MEDIUMTEXT DEFAULT NULL,
        error VARCHAR(1000) DEFAULT NULL, claimed_by VARCHAR(80) DEFAULT NULL, claimed_at DATETIME DEFAULT NULL,
        heartbeat_at DATETIME DEFAULT NULL, attempts INT NOT NULL DEFAULT 0, validated_by VARCHAR(60) DEFAULT NULL,
        validated_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, finished_at DATETIME DEFAULT NULL,
        KEY idx_status (status, id), KEY idx_request (request_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS iti_lodge_costs (
        id INT AUTO_INCREMENT PRIMARY KEY, lodge_id INT DEFAULT NULL, lodge_name VARCHAR(160) NOT NULL,
        valid_from DATE NOT NULL, valid_to DATE NOT NULL, basis VARCHAR(20) NOT NULL, meal_basis VARCHAR(4) DEFAULT NULL,
        room_type VARCHAR(40) DEFAULT NULL, amount DECIMAL(10,2) NOT NULL, currency VARCHAR(3) NOT NULL DEFAULT 'USD',
        extras VARCHAR(500) DEFAULT NULL, source_path VARCHAR(500) NOT NULL, source_page VARCHAR(40) DEFAULT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'proposed', job_id INT DEFAULT NULL, proposed_by VARCHAR(60) NOT NULL,
        proposed_at DATETIME NOT NULL, decided_by VARCHAR(60) DEFAULT NULL, decided_at DATETIME DEFAULT NULL, note VARCHAR(500) DEFAULT NULL,
        KEY idx_lodge (lodge_id, valid_from), KEY idx_status (status), KEY idx_job (job_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // The PCs running the worker: one row per worker name, touched at every queue check (who is alive).
    $db->exec("CREATE TABLE IF NOT EXISTS iti_ai_workers (
        name VARCHAR(80) NOT NULL PRIMARY KEY, last_seen DATETIME NOT NULL, last_claim DATETIME DEFAULT NULL,
        info VARCHAR(200) DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** A worker checked the queue (ai_program_queued) or claimed a job. */
function aij_worker_seen(PDO $db, string $name, string $info = '', bool $claim = false): void {
    $name = mb_substr(trim($name), 0, 80);
    if ($name === '') return;
    aij_schema($db);
    $now = aij_now();
    $db->prepare('INSERT INTO iti_ai_workers (name, last_seen, last_claim, info) VALUES (?, ?, ?, ?)
                  ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen), info = COALESCE(VALUES(info), info)'
                  . ($claim ? ', last_claim = VALUES(last_claim)' : ''))
       ->execute([$name, $now, $claim ? $now : null, mb_substr($info, 0, 200) ?: null]);
}

/** Workers with their state: online = seen in the last AIJ_CLOUD_PC_IDLE_MIN minutes, or working a job now (a busy PC does not check the queue). */
function aij_workers(PDO $db): array {
    aij_schema($db);
    $rows = $db->query('SELECT * FROM iti_ai_workers ORDER BY last_seen DESC')->fetchAll(PDO::FETCH_ASSOC);
    $lim = date('Y-m-d H:i:s', strtotime('-' . AIJ_CLOUD_PC_IDLE_MIN . ' minutes'));
    $busy = $db->query("SELECT DISTINCT claimed_by FROM iti_ai_program_jobs WHERE status = 'working' AND claimed_by IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($rows as &$r) $r['online'] = $r['last_seen'] >= $lim || in_array($r['name'], $busy, true);
    unset($r);
    return $rows;
}

function aij_now(): string { return date('Y-m-d H:i:s'); }

// ── Templates ────────────────────────────────────────────────────────────────

/** Calc templates the seller can start from: group => [label => Calc file name]. GRP and switched-off ones left out. */
function aij_programs(): array {
    require_once __DIR__ . '/../../leads/includes/booking_service.php';
    $off = bs_std_programs_disabled();
    $out = [];
    foreach (bs_std_programs() as $group => $progs) {
        foreach ($progs as $label => $files) {
            if (isset($off[$label]) || stripos($label, 'GRP') !== false) continue;
            foreach ($files as $f) {
                if (preg_match('/\.xlsx?$/i', $f['dst'])) { $out[$group][$label] = basename($f['src']); break; }
            }
        }
    }
    return $out;
}

function aij_program_ok(string $label): bool {
    foreach (aij_programs() as $progs) if (isset($progs[$label])) return true;
    return false;
}

/**
 * The template's days as the form shows them (first pax sheet of the season's copy):
 * ['template' => path, 'sheet', 'days' => [{n, label, hotel, activity}]]. Cached in the session per template rev.
 */
function aij_template_days(string $label): array {
    if (!aij_program_ok($label)) throw new InvalidArgumentException('Unknown Calc template "' . $label . '".');
    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['aij_tpl'][$label]) && $_SESSION['aij_tpl'][$label]['at'] > time() - 3600) {
        return $_SESSION['aij_tpl'][$label]['data'];
    }
    require_once __DIR__ . '/../../leads/dropbox_helper.php';
    require_once __DIR__ . '/../../leads/includes/safari_check.php';
    require_once __DIR__ . '/../../leads/includes/calc_service.php';
    $token = dropbox_get_access_token();
    $bytes = null; $src = null;
    foreach (calc_price_template_candidates($label) as $c) {
        $bytes = dropbox_download_text($token, $c);
        if ($bytes !== null) { $src = $c; break; }
    }
    if ($bytes === null) throw new RuntimeException('Calc template of "' . $label . '" not found in Dropbox.');
    $data = ['program' => $label, 'template' => $src] + aij_calc_days_from_bytes($bytes);
    if (session_status() === PHP_SESSION_ACTIVE) $_SESSION['aij_tpl'][$label] = ['at' => time(), 'data' => $data];
    return $data;
}

/** Days of a Calc (its first visible pax sheet) → ['sheet', 'pax_sheets' => [..], 'days' => [{n, label, hotel, activity}]]. */
function aij_calc_days_from_bytes(string $bytes, string $wantSheet = ''): array {
    $tmp = tempnam(sys_get_temp_dir(), 'aijcalc_') . '.xlsx';
    file_put_contents($tmp, $bytes);
    try {
        $paxSheets = [];
        foreach (sc_xlsx_sheets($tmp) as $s) { if (stripos($s, 'PAX') !== false) $paxSheets[] = trim($s); }
        $sheet = $wantSheet !== '' && in_array($wantSheet, $paxSheets, true) ? $wantSheet : ($paxSheets[0] ?? '');
        $calc = calc_read_file($tmp, $sheet);
    } finally {
        @unlink($tmp);
    }
    $days = [];
    foreach ($calc['days'] as $i => $d) {
        $days[] = ['n' => $i + 1, 'label' => $d['label'], 'hotel' => $d['hotel_text'], 'activity' => $d['activity_desc']];
    }
    return ['sheet' => $sheet, 'pax_sheets' => $paxSheets, 'days' => $days];
}

/**
 * Calc files already in the request folder (made by the seller by hand or with copy_program, before asking the AI):
 * [{name, path, modified}], highest NN_ first. The seller can start the AI job from one of them instead of a template.
 * Dropbox errors throw.
 */
function aij_folder_calcs(PDO $db, int $rid): array {
    require_once __DIR__ . '/../../leads/dropbox_constants.php';
    require_once __DIR__ . '/../../leads/dropbox_helper.php';
    require_once __DIR__ . '/../../leads/includes/booking_service.php';
    require_once __DIR__ . '/../../leads/includes/folder_link_service.php';
    $st = $db->prepare('SELECT * FROM requests WHERE id = ?');
    $st->execute([$rid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || trim((string)$r['practice_code']) === '') return [];
    $token = dropbox_get_access_token();
    try { $r = folder_heal($db, $token, $r); } catch (Throwable $e) { /* listing below with the stored path */ }
    $out = [];
    foreach (dropbox_list_file_entries($token, req_folder_path($r)) ?? [] as $f) {
        if (!preg_match('/_calc[^\\/]*\.xlsx$/i', $f['name']) || strpos($f['name'], '~$') === 0
            || stripos($f['name'], 'conflicted copy') !== false) continue;
        $out[] = ['name' => $f['name'], 'path' => $f['path'], 'modified' => $f['modified']];
    }
    usort($out, function ($a, $b) { return strnatcasecmp($b['name'], $a['name']); });
    return $out;
}

/** Days of a Calc already in the request folder (form of program_ai.php). */
function aij_folder_calc_days(PDO $db, int $rid, string $name): array {
    $name = basename(trim($name));
    foreach (aij_folder_calcs($db, $rid) as $c) {
        if (strcasecmp($c['name'], $name) !== 0) continue;
        require_once __DIR__ . '/../../leads/includes/safari_check.php';
        require_once __DIR__ . '/../../leads/includes/calc_service.php';
        $bytes = dropbox_download_text(dropbox_get_access_token(), $c['path']);
        if ($bytes === null) throw new RuntimeException('Calc "' . $name . '" not readable in Dropbox.');
        return ['base_calc' => $c['name'], 'program' => aij_program_from_name($c['name'])] + aij_calc_days_from_bytes($bytes);
    }
    throw new InvalidArgumentException('Calc "' . $name . '" is not in the folder of this request.');
}

/** The Calc template a file name was made from (longest template label in the name), '' when none. */
function aij_program_from_name(string $file): string {
    $best = '';
    foreach (aij_programs() as $progs) {
        foreach (array_keys($progs) as $label) {
            if (strlen($label) > strlen($best) && stripos($file, $label) !== false) $best = $label;
        }
    }
    return $best;
}

// ── Spec (the seller's form) ─────────────────────────────────────────────────

function aij_int($v, int $min = 0, int $max = 99): int {
    $n = is_numeric($v) ? (int)$v : 0;
    return max($min, min($max, $n));
}

function aij_str($v, int $max = 300): string {
    return mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$v)), 0, $max);
}

/** Lodge / activity reference from the form: id (0 = not in the Hub) + the text the seller typed. */
function aij_ref(PDO $db, string $table, $id, $text): array {
    $id = (int)$id;
    $text = aij_str($text, 200);
    if ($id > 0) {
        $col = $table === 'iti_lodges' ? 'name' : 'name_en';
        $st = $db->prepare("SELECT $col FROM $table WHERE id = ?");
        $st->execute([$id]);
        $name = $st->fetchColumn();
        if ($name === false) $id = 0; else $text = (string)$name;
    }
    return ['id' => $id ?: null, 'name' => $text];
}

/**
 * Normalises and checks the form. $in = the posted fields (arrays as the form sends them).
 * → ['spec' => array, 'errors' => string[]]. $dayCount = days of the template / base Calc (0 = not known: day numbers
 * not checked). $base_calc (a Calc already in the request folder) replaces the template: the day numbers are its days.
 * $folderCalcs = names of the Calcs in the folder (null = not checked).
 */
function aij_spec_from_input(PDO $db, array $in, int $dayCount = 0, ?array $folderCalcs = null): array {
    $e = [];
    $partner = ($in['kind'] ?? '') === 'partner';
    // The partner's program decides the days: the template-day fields (hidden on the page, still posted) are not read.
    if ($partner) unset($in['lodge_day'], $in['remove_days'], $in['add_after'], $in['act_day'], $in['beach_on']);
    $base = basename(aij_str($in['base_calc'] ?? '', 200));
    if ($base !== '') {
        if (!preg_match('/_calc[^\\/]*\.xlsx$/i', $base)) { $e[] = 'The Calc to start from is not a Calc file.'; $base = ''; }
        elseif ($folderCalcs !== null && !in_array(strtolower($base), array_map('strtolower', $folderCalcs), true)) $e[] = 'The Calc "' . $base . '" is no longer in the folder: reload the page.';
    }
    $program = aij_str($in['program'] ?? '', 60);
    if ($partner) $program = '';   // the seller's own Calc (uploaded or in the folder): no template
    elseif ($base !== '') { if (!aij_program_ok($program)) $program = aij_program_from_name($base); }
    elseif ($program === '' || !aij_program_ok($program)) $e[] = 'Choose the Calc template.';
    $date = (string)($in['start_date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { $e[] = 'Start date is required.'; $date = ''; }
    elseif ($date < date('Y-m-d')) $e[] = 'The start date is in the past.';
    $lang = in_array($in['lang'] ?? '', AIJ_LANGS, true) ? $in['lang'] : 'it';

    $pax = ['adults' => aij_int($in['adults'] ?? 0), 'teens' => aij_int($in['teens'] ?? 0), 'children' => aij_int($in['children'] ?? 0)];
    if ($pax['adults'] < 1) $e[] = 'At least one adult.';
    $ages = function ($list, int $n, string $what, int $lo, int $hi) use (&$e) {
        $out = [];
        foreach (array_slice((array)$list, 0, $n) as $a) if ($a !== '' && $a !== null) $out[] = aij_int($a, 0, 17);
        if (count($out) !== $n) $e[] = 'Give the age of every ' . $what . '.';
        $plural = $what === 'child' ? 'children' : $what . 's';
        foreach ($out as $a) if ($a < $lo || $a > $hi) { $e[] = ucfirst($what) . ' age ' . $a . ': ' . $plural . ' are ' . $lo . '–' . $hi . ' (move them to the right box).'; break; }
        return $out;
    };
    $pax['teen_ages']  = $pax['teens'] ? $ages($in['teen_ages'] ?? [], $pax['teens'], 'teen', 12, 17) : [];
    $pax['child_ages'] = $pax['children'] ? $ages($in['child_ages'] ?? [], $pax['children'], 'child', 0, 11) : [];

    $rooms = [];
    foreach (AIJ_ROOM_TYPES as $k => $lbl) { $n = aij_int($in['rooms'][$k] ?? 0, 0, 30); if ($n) $rooms[$k] = $n; }
    if (!$rooms) $e[] = 'Give the rooms (how many of each type).';

    $dayOk = function (int $d) use ($dayCount) { return $d >= 1 && ($dayCount === 0 || $d <= $dayCount); };

    $lodges = [];
    foreach ((array)($in['lodge_day'] ?? []) as $i => $d) {
        $d = (int)$d;
        $ref = aij_ref($db, 'iti_lodges', $in['lodge_id'][$i] ?? 0, $in['lodge_text'][$i] ?? '');
        if ($ref['name'] === '') continue;   // empty = the template's lodge stays (every template night has a field)
        if (!$dayOk($d)) { $e[] = 'Lodge change "' . $ref['name'] . '": the night is not a day of the template.'; continue; }
        $lodges[] = ['day' => $d, 'lodge' => $ref];
    }

    $remove = [];
    foreach ((array)($in['remove_days'] ?? []) as $d) { $d = (int)$d; if ($dayOk($d)) $remove[$d] = $d; }
    $remove = array_values($remove);
    sort($remove);

    $add = [];
    foreach ((array)($in['add_after'] ?? []) as $i => $d) {
        $d = (int)$d;
        $n = aij_int($in['add_nights'][$i] ?? 0, 0, 30);
        $where = aij_str($in['add_where'][$i] ?? '', 120);
        $ref = aij_ref($db, 'iti_lodges', $in['add_lodge_id'][$i] ?? 0, $in['add_lodge_text'][$i] ?? '');
        if (!$n && $where === '' && $ref['name'] === '') continue;
        if (!$dayOk($d) && $d !== 0) { $e[] = 'Nights to add: choose after which day.'; continue; }
        if ($n < 1) { $e[] = 'Nights to add after day ' . $d . ': how many nights?'; continue; }
        if ($where === '' && $ref['name'] === '') { $e[] = 'Nights to add after day ' . $d . ': where (park / area) or which lodge?'; continue; }
        $add[] = ['after_day' => $d, 'nights' => $n, 'where' => $where, 'lodge' => $ref];
    }

    $acts = [];
    foreach ((array)($in['act_day'] ?? []) as $i => $d) {
        $d = (int)$d;
        $ref = aij_ref($db, 'iti_activities', $in['act_id'][$i] ?? 0, $in['act_text'][$i] ?? '');
        $when = aij_str($in['act_when'][$i] ?? '', 120);
        if ($ref['name'] === '' && !$d) continue;
        if (!$dayOk($d)) { $e[] = 'Activity "' . $ref['name'] . '": choose the day.'; continue; }
        if ($ref['name'] === '') { $e[] = 'Activity on day ' . $d . ': which activity?'; continue; }
        $acts[] = ['day' => $d, 'activity' => $ref, 'where_when' => $when];
    }

    $beach = null;
    if (!empty($in['beach_on'])) {
        $own = !empty($in['beach_own']);
        $ref = aij_ref($db, 'iti_lodges', $in['beach_lodge_id'] ?? 0, $in['beach_lodge_text'] ?? '');
        $beach = [
            'destination' => aij_str($in['beach_where'] ?? '', 80),
            'nights'      => aij_int($in['beach_nights'] ?? 0, 0, 30),
            'own_arrangement' => $own,
            'hotel'       => $own ? null : $ref,
            'meal_basis'  => in_array($in['beach_meal'] ?? '', ['BB', 'HB', 'FB', 'AI'], true) ? $in['beach_meal'] : null,
            'flight'      => !empty($in['beach_flight']),
            'transfer'    => !empty($in['beach_transfer']),
        ];
        if ($beach['destination'] === '') $e[] = 'Beach extension: where (Zanzibar, Pemba, Mafia…)?';
        if ($beach['nights'] < 1) $e[] = 'Beach extension: how many nights?';
        if (!$own && $ref['name'] === '') $e[] = 'Beach extension: choose the hotel, or tick "own arrangement".';
    }

    $partnerSpec = null;
    if ($partner) {
        $dest = aij_str($in['partner_dest'] ?? '', 60);
        $name = aij_str($in['partner_name'] ?? '', 80);
        if ($dest === '') $e[] = 'Partner trip: which country (Kenya…)?';
        if ($name === '') $e[] = 'Partner trip: the partner\'s name (e.g. BTG).';
        $partnerSpec = ['destination' => $dest, 'name' => $name, 'program_doc' => null, 'price_doc' => null, 'calc_uploaded' => null,
                        // the partner's price mail pasted on the form: saved as a .txt by aij_partner_store(), then dropped from the spec
                        'price_text' => mb_substr(trim(str_replace("\r\n", "\n", (string)($in['partner_price_text'] ?? ''))), 0, AIJ_PARTNER_TEXT_MAX)];
    }

    $spec = [
        'program' => $program, 'base_calc' => $base !== '' ? $base : null, 'start_date' => $date, 'dates_indicative' => !empty($in['dates_indicative']), 'lang' => $lang,
        'pax' => $pax, 'rooms' => $rooms, 'lodge_changes' => $lodges, 'remove_days' => $remove, 'add_nights' => $add,
        'activities' => $acts, 'beach' => $beach, 'notes' => mb_substr(trim((string)($in['notes'] ?? '')), 0, 3000),
        'partner' => $partnerSpec,
    ];
    return ['spec' => $spec, 'errors' => array_values(array_unique($e))];
}

// ── Partner trips (Kenya: one partner does every service) ───────────────────

/**
 * The uploads of a partner request, checked (no Dropbox yet): $files = $_FILES with the fields partner_calc, partner_program,
 * partner_price. → ['files' => [kind => {name, tmp, size, ext}], 'errors' => string[]]. The Calc is required unless the spec
 * starts from a Calc already in the folder; the program is required; the price (the partner's mail as .eml / .msg / PDF, or
 * an invoice; or the mail text pasted, spec.partner.price_text) is optional: without it the cost is the Calc's.
 * The Calc must be readable as a Calc (aij_calc_days_from_bytes()).
 */
function aij_partner_uploads(array $files, array $spec): array {
    $out = []; $e = [];
    $want = ['partner_calc' => ['calc', ['xlsx']], 'partner_program' => ['program', AIJ_PARTNER_DOC_EXT], 'partner_price' => ['price', AIJ_PARTNER_PRICE_EXT]];
    $label = ['calc' => 'the Calc', 'program' => 'the partner\'s program', 'price' => 'the partner\'s price (mail / invoice)'];
    foreach ($want as $field => [$kind, $exts]) {
        $f = $files[$field] ?? null;
        $err = is_array($f) ? (int)($f['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_NO_FILE) continue;
        if (in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) { $e[] = ucfirst($label[$kind]) . ': file too large for the Hub — save it smaller, or put it in the folder by hand and say so in "Anything else".'; continue; }
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) { $e[] = ucfirst($label[$kind]) . ': upload failed (error ' . $err . '), choose the file again.'; continue; }
        $name = aij_partner_safe_name((string)$f['name']);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, $exts, true)) { $e[] = ucfirst($label[$kind]) . ': only ' . implode(', ', $exts) . ' files (this one is "' . $name . '").'; continue; }
        if ((int)$f['size'] > AIJ_PARTNER_MAX) { $e[] = ucfirst($label[$kind]) . ': larger than ' . (AIJ_PARTNER_MAX >> 20) . ' MB.'; continue; }
        $out[$kind] = ['name' => $name, 'tmp' => (string)$f['tmp_name'], 'size' => (int)$f['size'], 'ext' => $ext];
    }
    if (empty($out['calc']) && empty($spec['base_calc'])) $e[] = 'Partner trip: upload the Calc (Excel), or choose the Calc already in the folder.';
    if (empty($out['program'])) $e[] = 'Partner trip: upload the partner\'s program (PDF / Word): the days are written from it.';
    if (!empty($out['calc'])) {
        $bytes = (string)file_get_contents($out['calc']['tmp']);
        if (substr($bytes, 0, 2) !== 'PK') $e[] = 'The Calc is not an .xlsx file.';
        else {
            require_once __DIR__ . '/../../leads/includes/safari_check.php';
            require_once __DIR__ . '/../../leads/includes/calc_service.php';
            try {
                $d = aij_calc_days_from_bytes($bytes);
                if (!$d['days']) $e[] = 'The Calc has no day rows under DATE: is it the right file?';
            } catch (Throwable $ex) {
                $e[] = 'The Calc cannot be read: ' . $ex->getMessage();
            }
        }
    }
    return ['files' => $out, 'errors' => $e];
}

/** A file name safe for Dropbox: no path, no control / reserved characters, at most 150 characters. */
function aij_partner_safe_name(string $name): string {
    $name = basename(str_replace('\\', '/', $name));
    $name = preg_replace('/[\x00-\x1f<>:"\/\\\\|?*]+/u', ' ', $name);
    $name = trim(preg_replace('/\s+/u', ' ', $name), " .");
    if (mb_strlen($name) > 150) {
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $name = rtrim(mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 140)) . ($ext !== '' ? '.' . $ext : '');
    }
    return $name !== '' ? $name : 'file';
}

/** Uploads $bytes as $dir/$name without overwriting: "name (2).ext", "(3)"… when taken. → the name used. */
function aij_partner_put(string $token, string $dir, string $name, string $bytes): string {
    $stem = pathinfo($name, PATHINFO_FILENAME);
    $ext  = pathinfo($name, PATHINFO_EXTENSION);
    for ($i = 1; $i <= 9; $i++) {
        $try = $i === 1 ? $name : $stem . ' (' . $i . ')' . ($ext !== '' ? '.' . $ext : '');
        try {
            dropbox_upload_text($token, $dir . '/' . $try, $bytes, 'add');
            return $try;
        } catch (RuntimeException $ex) {
            if (strpos($ex->getMessage(), 'HTTP 409') === false) throw $ex;   // 409 = name taken: next one
        }
    }
    throw new RuntimeException('Dropbox: "' . $name . '" and its numbered copies are all taken in ' . $dir . '.');
}

/**
 * Puts the checked uploads (aij_partner_uploads()) in the request folder and returns the spec with their names:
 * the Calc as "NN_<Customer>_<Country>_Calc.xlsx" (next free number, never over another file) → spec.base_calc;
 * the program and the price in partner/ — a pasted price mail as "<Partner> price mail <date>.txt" (paths relative to the
 * request folder in spec.partner; price_text is dropped once saved).
 * Throws on a Dropbox error; what was already saved is in the message.
 */
function aij_partner_store(PDO $db, int $rid, array $spec, array $files): array {
    require_once __DIR__ . '/../../leads/dropbox_constants.php';
    require_once __DIR__ . '/../../leads/dropbox_helper.php';
    require_once __DIR__ . '/../../leads/includes/booking_service.php';
    require_once __DIR__ . '/../../leads/includes/folder_link_service.php';
    $st = $db->prepare('SELECT * FROM requests WHERE id = ?');
    $st->execute([$rid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || trim((string)$r['practice_code']) === '') throw new RuntimeException('This request has no Dropbox folder yet.');
    $token = dropbox_get_access_token();
    try { $r = folder_heal($db, $token, $r); } catch (Throwable $e) { /* stored path */ }
    $dir = rtrim(req_folder_path($r), '/');
    $saved = [];
    try {
        if (!empty($files['calc'])) {
            $country = preg_replace('/[^A-Za-z0-9]+/', '', (string)$spec['partner']['destination']) ?: 'Partner';
            $name = bs_program_file_name(bs_next_prognum($token, $dir), basename($dir), $country . '_Calc.xlsx');
            dropbox_upload_text($token, $dir . '/' . $name, (string)file_get_contents($files['calc']['tmp']), 'add');
            $saved[] = $name;
            $spec['base_calc'] = $name;
            $spec['partner']['calc_uploaded'] = $files['calc']['name'];
        }
        if (!empty($files['program'])) {
            $n = aij_partner_put($token, $dir . '/' . AIJ_PARTNER_DIR, $files['program']['name'], (string)file_get_contents($files['program']['tmp']));
            $saved[] = $spec['partner']['program_doc'] = AIJ_PARTNER_DIR . '/' . $n;
        }
        if (!empty($files['price'])) {
            $n = aij_partner_put($token, $dir . '/' . AIJ_PARTNER_DIR, $files['price']['name'], (string)file_get_contents($files['price']['tmp']));
            $saved[] = $spec['partner']['price_doc'] = AIJ_PARTNER_DIR . '/' . $n;
        } elseif (($spec['partner']['price_text'] ?? '') !== '') {
            $n = aij_partner_put($token, $dir . '/' . AIJ_PARTNER_DIR,
                aij_partner_safe_name($spec['partner']['name'] . ' price mail ' . date('Y-m-d') . '.txt'), $spec['partner']['price_text'] . "\n");
            $saved[] = $spec['partner']['price_doc'] = AIJ_PARTNER_DIR . '/' . $n;
        }
        unset($spec['partner']['price_text']);
    } catch (Throwable $e) {
        throw new RuntimeException('Saving the files in Dropbox failed: ' . $e->getMessage()
            . ($saved ? ' — already saved in the folder: ' . implode(', ', $saved) . '.' : ''));
    }
    return $spec;
}

/** The spec in plain lines (page, mails, worker prompt). */
function aij_spec_lines(array $s): array {
    $l = [];
    if ($p = ($s['partner'] ?? null)) {
        $l[] = 'Partner trip — ' . $p['destination'] . ', every service by ' . $p['name'] . ': days written from the partner\'s program'
             . (!empty($p['program_doc']) ? ' (' . $p['program_doc'] . ')' : '');
        $l[] = !empty($p['price_doc']) ? 'Partner\'s price: ' . $p['price_doc'] . ' — the cost of the Calc comes from it'
                                       : 'No partner\'s price attached: the cost is the one in the Calc';
        if (!empty($p['calc_uploaded'])) $l[] = 'Calc uploaded by the seller ("' . $p['calc_uploaded'] . '"), saved as ' . $s['base_calc'];
    }
    if (!empty($s['base_calc']) && empty($s['partner']['calc_uploaded'])) $l[] = 'Start from the Calc already in the folder: ' . $s['base_calc'] . ($s['program'] !== '' ? ' (template ' . $s['program'] . ')' : '') . ' — day numbers = its days';
    elseif (empty($s['partner'])) $l[] = 'Calc template: ' . $s['program'];
    $l[] = 'Start: ' . $s['start_date'] . (!empty($s['dates_indicative']) ? ' (indicative)' : '') . ' — programme language ' . strtoupper($s['lang']);
    $p = $s['pax'];
    $px = $p['adults'] . ' adult' . ($p['adults'] > 1 ? 's' : '');
    if ($p['teens'])    $px .= ', ' . $p['teens'] . ' teen (' . implode(', ', $p['teen_ages']) . ' y.o.)';
    if ($p['children']) $px .= ', ' . $p['children'] . ' child (' . implode(', ', $p['child_ages']) . ' y.o.)';
    $l[] = 'Pax: ' . $px;
    $r = [];
    foreach ($s['rooms'] as $k => $n) $r[] = $n . ' ' . strtolower(AIJ_ROOM_TYPES[$k] ?? $k);
    $l[] = 'Rooms: ' . implode(' + ', $r);
    foreach ($s['lodge_changes'] as $c) $l[] = 'Day ' . $c['day'] . ': lodge → ' . $c['lodge']['name'] . ($c['lodge']['id'] ? '' : ' (not in the Hub)');
    if ($s['remove_days']) $l[] = 'Remove day(s): ' . implode(', ', $s['remove_days']);
    foreach ($s['add_nights'] as $a) $l[] = '+' . $a['nights'] . ' night(s) after day ' . $a['after_day'] . ($a['where'] !== '' ? ' at ' . $a['where'] : '') . ($a['lodge']['name'] !== '' ? ', lodge ' . $a['lodge']['name'] : '');
    foreach ($s['activities'] as $a) $l[] = 'Day ' . $a['day'] . ': add ' . $a['activity']['name'] . ($a['where_when'] !== '' ? ' (' . $a['where_when'] . ')' : '');
    if ($b = $s['beach']) {
        $l[] = 'Beach: ' . $b['nights'] . ' night(s) ' . $b['destination'] . ', '
             . ($b['own_arrangement'] ? 'own arrangement (no hotel by us)' : 'hotel ' . $b['hotel']['name'] . ($b['meal_basis'] ? ' ' . $b['meal_basis'] : ''))
             . ', flight ' . ($b['flight'] ? 'yes' : 'no') . ', transfer ' . ($b['transfer'] ? 'yes' : 'no');
    }
    if (trim($s['notes']) !== '') $l[] = 'Notes: ' . $s['notes'];
    return $l;
}

// ── Jobs ─────────────────────────────────────────────────────────────────────

function aij_decode(array $j): array {
    $j['spec']     = json_decode((string)$j['spec_json'], true) ?: [];
    $j['messages'] = json_decode((string)($j['messages_json'] ?? ''), true) ?: [];
    $j['result']   = json_decode((string)($j['result_json'] ?? ''), true) ?: null;
    unset($j['spec_json'], $j['messages_json'], $j['result_json']);
    $j['id'] = (int)$j['id'];
    $j['request_id'] = (int)$j['request_id'];
    return $j;
}

function aij_get(PDO $db, int $id): ?array {
    aij_schema($db);
    $st = $db->prepare('SELECT * FROM iti_ai_program_jobs WHERE id = ?');
    $st->execute([$id]);
    $j = $st->fetch(PDO::FETCH_ASSOC);
    return $j ? aij_decode($j) : null;
}

function aij_jobs_for_request(PDO $db, int $rid): array {
    aij_schema($db);
    $st = $db->prepare('SELECT * FROM iti_ai_program_jobs WHERE request_id = ? ORDER BY id DESC LIMIT 20');
    $st->execute([$rid]);
    return array_map('aij_decode', $st->fetchAll(PDO::FETCH_ASSOC));
}

/** Queue overview (admin page, Agent API ai_program_jobs). $status '' = open + last 7 days. */
function aij_list(PDO $db, string $status = '', int $limit = 100): array {
    aij_schema($db);
    if ($status !== '' && isset(AIJ_STATUSES[$status])) {
        $st = $db->prepare('SELECT j.*, r.customer_name, r.practice_code FROM iti_ai_program_jobs j LEFT JOIN requests r ON r.id = j.request_id WHERE j.status = ? ORDER BY j.id LIMIT ' . (int)$limit);
        $st->execute([$status]);
    } else {
        $st = $db->prepare("SELECT j.*, r.customer_name, r.practice_code FROM iti_ai_program_jobs j LEFT JOIN requests r ON r.id = j.request_id
                            WHERE j.status IN ('queued','working','needs_info') OR j.updated_at >= ? ORDER BY j.id DESC LIMIT " . (int)$limit);
        $st->execute([date('Y-m-d H:i:s', strtotime('-7 days'))]);
    }
    return array_map('aij_decode', $st->fetchAll(PDO::FETCH_ASSOC));
}

/** Periods of the "Use per seller" table: key => label. */
const AIJ_USAGE_PERIODS = ['week' => 'This week', 'lastweek' => 'Last week', '30d' => 'Last 30 days', 'all' => 'Since the start'];

/** [from, to) of a period ('' = no bound). Weeks start on Monday (EAT). */
function aij_usage_range(string $period): array {
    $mon = date('Y-m-d', strtotime('monday this week'));
    switch ($period) {
        case 'lastweek': return [date('Y-m-d', strtotime($mon . ' -7 days')) . ' 00:00:00', $mon . ' 00:00:00'];
        case '30d':      return [date('Y-m-d', strtotime('-30 days')) . ' 00:00:00', ''];
        case 'all':      return ['', ''];
        default:         return [$mon . ' 00:00:00', ''];
    }
}

/**
 * AI use per seller in a period (queue page, Agent API ai_program_usage):
 * Program with AI jobs by status + distinct requests, and the ITI AI buttons (iti_ai_usage calls / cost, iti_ai_chats).
 * Every active seller (users.agent_id) is listed, also with nothing. Rows sorted by jobs, then button calls.
 */
function aij_usage_by_seller(PDO $db, string $period = 'week'): array {
    aij_schema($db);
    if (!isset(AIJ_USAGE_PERIODS[$period])) $period = 'week';
    [$from, $to] = aij_usage_range($period);
    $where = function (string $col) use ($from, $to): array {
        $w = []; $p = [];
        if ($from !== '') { $w[] = "$col >= ?"; $p[] = $from; }
        if ($to !== '')   { $w[] = "$col < ?";  $p[] = $to; }
        return [$w ? ' WHERE ' . implode(' AND ', $w) : '', $p];
    };
    $blank = ['jobs' => 0, 'requests' => 0, 'validated' => 0, 'done' => 0, 'open' => 0, 'needs_info' => 0, 'failed' => 0,
              'cancelled' => 0, 'last_job' => null, 'ai_calls' => 0, 'ai_cost' => 0.0, 'chats' => 0];
    $rows = [];
    $names = [];
    // Sellers = active users whose agent owns requests created in the last 90 days (listed also with nothing);
    // operations staff have an agent too but own no requests.
    $sellers = [];
    try {
        $st = $db->prepare('SELECT DISTINCT agent_id FROM requests WHERE agent_id IS NOT NULL AND created_at >= ?');
        $st->execute([date('Y-m-d', strtotime('-90 days'))]);
        $sellers = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
    } catch (Throwable $e) { /* no zero rows */ }
    foreach ($db->query('SELECT username, full_name, agent_id FROM users WHERE is_active = 1')->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $names[$u['username']] = $u['full_name'] ?: $u['username'];
        if ($u['agent_id'] !== null && isset($sellers[(int)$u['agent_id']])) $rows[$u['username']] = $blank;
    }

    [$w, $p] = $where('created_at');
    $st = $db->prepare("SELECT requested_by AS u, status, COUNT(*) AS n, MAX(created_at) AS last
                        FROM iti_ai_program_jobs$w GROUP BY requested_by, status");
    $st->execute($p);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) {
        $u = (string)$x['u'];
        $rows[$u] = $rows[$u] ?? $blank;
        $n = (int)$x['n'];
        $rows[$u]['jobs'] += $n;
        $k = in_array($x['status'], ['queued', 'working'], true) ? 'open' : $x['status'];
        if (isset($rows[$u][$k])) $rows[$u][$k] += $n;
        if ($x['last'] > ($rows[$u]['last_job'] ?? '')) $rows[$u]['last_job'] = $x['last'];
    }
    $st = $db->prepare("SELECT requested_by AS u, COUNT(DISTINCT request_id) AS r FROM iti_ai_program_jobs$w GROUP BY requested_by");
    $st->execute($p);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) {
        $u = (string)$x['u'];
        $rows[$u] = $rows[$u] ?? $blank;
        $rows[$u]['requests'] = (int)$x['r'];
    }

    try {   // ITI AI buttons (table made by iti_ai_service.php on first use)
        $st = $db->prepare("SELECT username AS u, COUNT(*) AS n, SUM(cost_usd) AS c FROM iti_ai_usage$w" . ($w ? ' AND' : ' WHERE') . " status = 'ok' GROUP BY username");
        $st->execute($p);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $u = (string)$x['u'];
            $rows[$u] = $rows[$u] ?? $blank;
            $rows[$u]['ai_calls'] = (int)$x['n'];
            $rows[$u]['ai_cost'] = round((float)$x['c'], 2);
        }
    } catch (Throwable $e) { /* no table yet */ }
    try {
        $st = $db->prepare("SELECT username AS u, COUNT(*) AS n FROM iti_ai_chats$w GROUP BY username");
        $st->execute($p);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $u = (string)$x['u'];
            $rows[$u] = $rows[$u] ?? $blank;
            $rows[$u]['chats'] = (int)$x['n'];
        }
    } catch (Throwable $e) { /* no table yet */ }

    // Automatic calls (booking gate worker, the Agent API user, no user) are not a person: kept apart, out of the total.
    $out = [];
    $system = ['ai_calls' => 0, 'ai_cost' => 0.0, 'who' => []];
    foreach ($rows as $u => $r) {
        $u = (string)$u;
        if (!isset($names[$u]) || (defined('AGENT_API_USER') && $u === AGENT_API_USER)) {
            $system['ai_calls'] += $r['ai_calls'];
            $system['ai_cost'] += $r['ai_cost'];
            $system['who'][] = $u === '' ? '?' : (isset($names[$u]) ? $names[$u] : $u);
            if (!$r['jobs'] && !$r['chats']) continue;
            $r['ai_calls'] = 0; $r['ai_cost'] = 0.0;   // already in $system
        }
        $out[] = ['username' => $u, 'name' => $names[$u] ?? ($u === '' ? '?' : $u)] + $r;
    }
    $system['ai_cost'] = round($system['ai_cost'], 2);
    usort($out, fn($a, $b) => [$b['jobs'], $b['ai_calls'], $a['name']] <=> [$a['jobs'], $a['ai_calls'], $b['name']]);
    $tot = $blank;
    foreach ($out as $r) foreach ($blank as $k => $_) {
        if ($k === 'last_job') { if ($r[$k] > ($tot[$k] ?? '')) $tot[$k] = $r[$k]; } else $tot[$k] += $r[$k];
    }
    $tot['ai_cost'] = round($tot['ai_cost'], 2);
    return ['period' => $period, 'label' => AIJ_USAGE_PERIODS[$period], 'from' => $from ?: null, 'to' => $to ?: null,
            'rows' => $out, 'total' => $tot, 'system' => $system];
}

function aij_create(PDO $db, int $rid, string $user, array $spec): int {
    aij_schema($db);
    $now = aij_now();
    $msg = [['at' => $now, 'from' => 'seller', 'user' => $user, 'text' => 'Request sent']];
    $st = $db->prepare('INSERT INTO iti_ai_program_jobs (request_id, requested_by, mode, program, spec_json, status, messages_json, created_at, updated_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $base = (string)($spec['base_calc'] ?? '');
    $label = !empty($spec['partner']) ? $spec['partner']['destination'] . ' (' . $spec['partner']['name'] . ')'
           : ($spec['program'] !== '' ? $spec['program'] : $base);
    $st->execute([$rid, $user, $base !== '' ? 'calc_folder' : 'calc_template',
                  mb_substr($label, 0, 60), json_encode($spec, JSON_UNESCAPED_UNICODE), 'queued',
                  json_encode($msg, JSON_UNESCAPED_UNICODE), $now, $now]);
    return (int)$db->lastInsertId();
}

function aij_push_message(array $j, string $from, string $user, string $text, string $phase = ''): string {
    $m = $j['messages'];
    $row = ['at' => aij_now(), 'from' => $from, 'user' => $user, 'text' => mb_substr($text, 0, 4000)];
    if ($phase !== '') $row['phase'] = $phase;
    $m[] = $row;
    return json_encode($m, JSON_UNESCAPED_UNICODE);
}

/**
 * Where a queued / working job stands, for the "still working" panel of program_ai.php (1 Dec 2026).
 * Phase = the last `phase` the worker sent with a heartbeat; for notes without one (older worker runs), guessed from the words.
 * Only the notes of the current run count (after the seller's last answer / retry: the worker starts again from step 1).
 * → ['phase', 'index' (0 = none yet), 'run_msgs' (worker notes of this run), 'earlier' (the messages before it),
 *    'last' (last worker note|null), 'started' (unix: claim or creation), 'heartbeat' (unix|null), 'quiet_min', 'queue_pos'].
 */
function aij_progress(array $j, ?PDO $db = null): array {
    $msgs = array_values(array_filter($j['messages'], function ($m) { return ($m['text'] ?? '') !== 'Request sent'; }));
    $cut = 0;
    foreach ($msgs as $i => $m) if (($m['from'] ?? '') !== 'worker') $cut = $i + 1;
    $run = array_slice($msgs, $cut);
    $earlier = array_slice($msgs, 0, $cut);
    $keys = array_keys(AIJ_PHASES);
    $idx = 0;
    foreach ($run as $m) {
        $p = (string)($m['phase'] ?? '') ?: aij_guess_phase((string)($m['text'] ?? ''));
        $n = $p !== '' ? array_search($p, $keys, true) + 1 : 0;
        if ($n > $idx) $idx = $n;   // never goes back
    }
    if ($j['status'] === 'working' && $idx === 0) $idx = 1;   // claimed = reading the request
    $hb = $j['heartbeat_at'] ?? ($j['claimed_at'] ?? null);
    $hbTs = $hb ? strtotime((string)$hb) : null;
    $pos = null;
    if ($j['status'] === 'queued' && $db) {
        $st = $db->prepare("SELECT COUNT(*) FROM iti_ai_program_jobs WHERE status IN ('queued','working') AND id < ?");
        $st->execute([$j['id']]);
        $pos = (int)$st->fetchColumn() + 1;
    }
    return [
        'phase'     => $idx ? $keys[$idx - 1] : '',
        'index'     => $idx,
        'run_msgs'  => $run,
        'earlier'   => $earlier,
        'last'      => $run ? end($run) : null,
        'started'   => strtotime((string)($j['status'] === 'working' && !empty($j['claimed_at']) ? $j['claimed_at'] : $j['created_at'])),
        'heartbeat' => $hbTs,
        'quiet_min' => $hbTs ? (int)floor((time() - $hbTs) / 60) : null,
        'queue_pos' => $pos,
    ];
}

/** Phase of a worker note without a `phase` (keywords of the skill's steps; '' = no idea). */
function aij_guess_phase(string $t): string {
    $t = mb_strtolower($t);
    if (preg_match('/translat|rewrit|day text|days? \d|narrative|5 lang|languages|checking the program/', $t)) return 'texts';
    if (preg_match('/sample|generat|programm?e?\b|iti_final|calc_plan|plan clean|alias|mapp/', $t)) return 'program';
    if (preg_match('/calc|fill|cost|contract|rate|price|f9|jeep|copying/', $t)) return 'calc';
    if (preg_match('/claim|spec|reading|info/', $t)) return 'read';
    return '';
}

/** Seller's answer to the worker's question: back in the queue. */
function aij_answer(PDO $db, int $id, string $user, string $text): void {
    $j = aij_get($db, $id);
    if (!$j) throw new InvalidArgumentException('Job not found.');
    if ($j['status'] !== 'needs_info') throw new RuntimeException('This job is not waiting for an answer.');
    $text = trim($text);
    if ($text === '') throw new InvalidArgumentException('Write the answer.');
    $st = $db->prepare("UPDATE iti_ai_program_jobs SET status = 'queued', messages_json = ?, updated_at = ? WHERE id = ? AND status = 'needs_info'");
    $st->execute([aij_push_message($j, 'seller', $user, $text), aij_now(), $id]);
}

function aij_cancel(PDO $db, int $id, string $user): void {
    $j = aij_get($db, $id);
    if (!$j) throw new InvalidArgumentException('Job not found.');
    if (!in_array($j['status'], ['queued', 'needs_info', 'failed'], true)) throw new RuntimeException('Only a job in the queue, waiting for an answer or failed can be cancelled.');
    $st = $db->prepare("UPDATE iti_ai_program_jobs SET status = 'cancelled', messages_json = ?, updated_at = ?, finished_at = ? WHERE id = ?");
    $st->execute([aij_push_message($j, 'seller', $user, 'Cancelled'), aij_now(), aij_now(), $id]);
}

/** A failed job back in the queue (seller or admin), attempts reset. */
function aij_retry(PDO $db, int $id, string $user, string $text = ''): void {
    $j = aij_get($db, $id);
    if (!$j) throw new InvalidArgumentException('Job not found.');
    if ($j['status'] !== 'failed') throw new RuntimeException('Only a failed job can be retried.');
    $st = $db->prepare("UPDATE iti_ai_program_jobs SET status = 'queued', attempts = 0, error = NULL, messages_json = ?, updated_at = ?, finished_at = NULL WHERE id = ?");
    $st->execute([aij_push_message($j, 'seller', $user, 'Retry' . (trim($text) !== '' ? ': ' . trim($text) : '')), aij_now(), $id]);
}

/**
 * The seller checked the Calc (price) and the programme: validated. The lodge costs the worker proposed for this
 * job become "confirmed" (the worker reuses them, Roberto can still approve / reject).
 */
/**
 * "Calc checked": the job is validated, its proposed lodge costs confirmed, and the client document saved into the request
 * folder (1 Dec 2026: PDF for a direct client, Word for an agency — iti_ps_save_client_document(), as program_final.php
 * Generate). The worker's program was generated through the Agent API, which saves nothing to Dropbox, and its days are
 * rewritten after: the seller's check is the moment the document is final. A Dropbox error never undoes the validation.
 * → ['costs' => n confirmed, 'doc' => save result|null, 'doc_error' => string|null].
 */
function aij_validate(PDO $db, int $id, string $user, string $note = ''): array {
    $j = aij_get($db, $id);
    if (!$j) throw new InvalidArgumentException('Job not found.');
    if ($j['status'] !== 'done') throw new RuntimeException('Only a finished job can be validated.');
    $now = aij_now();
    $db->prepare("UPDATE iti_ai_program_jobs SET status = 'validated', validated_by = ?, validated_at = ?, messages_json = ?, updated_at = ? WHERE id = ?")
       ->execute([$user, $now, aij_push_message($j, 'seller', $user, 'Calc and programme validated' . (trim($note) !== '' ? ': ' . trim($note) : '')), $now, $id]);
    $st = $db->prepare("UPDATE iti_lodge_costs SET status = 'confirmed', decided_by = ?, decided_at = ? WHERE job_id = ? AND status = 'proposed'");
    $st->execute([$user, $now, $id]);
    $out = ['costs' => $st->rowCount(), 'doc' => null, 'doc_error' => null];
    $pid = (int)($j['result']['program_id'] ?? 0);
    if ($pid <= 0) { $out['doc_error'] = 'the job has no program'; return $out; }
    try {
        require_once __DIR__ . '/iti_program_service.php';
        $out['doc'] = iti_ps_save_client_document($db, $pid);
    } catch (Throwable $e) {
        $out['doc_error'] = $e->getMessage();
    }
    return $out;
}

/** Stale "working" jobs back in the queue (or failed after AIJ_MAX_TRIES). → number of jobs touched. */
function aij_requeue_stale(PDO $db): int {
    aij_schema($db);
    $lim = date('Y-m-d H:i:s', strtotime('-' . AIJ_STALE_MIN . ' minutes'));
    $n = $db->prepare("UPDATE iti_ai_program_jobs SET status = 'failed', error = ?, finished_at = ?, updated_at = ?
                       WHERE status = 'working' AND COALESCE(heartbeat_at, claimed_at) < ? AND attempts >= ?");
    $n->execute(['The worker stopped answering ' . AIJ_MAX_TRIES . ' times.', aij_now(), aij_now(), $lim, AIJ_MAX_TRIES]);
    $q = $db->prepare("UPDATE iti_ai_program_jobs SET status = 'queued', updated_at = ? WHERE status = 'working' AND COALESCE(heartbeat_at, claimed_at) < ?");
    $q->execute([aij_now(), $lim]);
    return $n->rowCount() + $q->rowCount();
}

/** Number of queued jobs (the worker's cheap check before starting Claude). */
function aij_queued_count(PDO $db): int {
    aij_schema($db);
    aij_requeue_stale($db);
    return (int)$db->query("SELECT COUNT(*) FROM iti_ai_program_jobs WHERE status = 'queued'")->fetchColumn();
}

// ── Cloud fallback (5 Dec 2026) ──────────────────────────────────────────────
// When neither of Roberto's PCs is online, GitHub Actions (.github/workflows/ai_program_cloud.yml → tools/ai_program_cloud.sh)
// runs the same skill with Claude Code on the Anthropic API credits (100 USD / month, shared with the ITI AI buttons).
// It asks aij_cloud_gate() and works one job only when: a job has waited AIJ_CLOUD_WAIT_MIN in the queue, no PC worker
// was seen for AIJ_CLOUD_PC_IDLE_MIN (the PCs check every minute since 22 Dec 2026; a PC busy on a job does not check, so
// a second job goes to the cloud: Roberto, 22 Dec 2026), and this month's cloud cost is under the cap. Each run's real cost
// (Claude Code total_cost_usd) is recorded in iti_ai_cloud_runs and counted against the cap.
const AIJ_CLOUD_WORKER      = 'cloud';   // worker names starting with this are the cloud, not a PC
const AIJ_CLOUD_WAIT_MIN    = 5;    // 20 until 22 Dec 2026
const AIJ_CLOUD_PC_IDLE_MIN = 5;    // 15 until 22 Dec 2026 (PCs checked every 5 min)
const AIJ_CLOUD_CAP_USD     = 50;        // per calendar month; AI_PROGRAM_CLOUD_CAP in includes/config.php overrides, 0 = off

function aij_cloud_schema(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db->exec("CREATE TABLE IF NOT EXISTS iti_ai_cloud_runs (
        id INT AUTO_INCREMENT PRIMARY KEY, job_id INT DEFAULT NULL, started_at DATETIME NOT NULL, finished_at DATETIME DEFAULT NULL,
        cost_usd DECIMAL(10,4) NOT NULL DEFAULT 0, turns INT NOT NULL DEFAULT 0, model VARCHAR(60) DEFAULT NULL,
        outcome VARCHAR(40) DEFAULT NULL, run_url VARCHAR(300) DEFAULT NULL, note VARCHAR(500) DEFAULT NULL,
        KEY idx_started (started_at), KEY idx_job (job_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function aij_cloud_cap(): float {
    return defined('AI_PROGRAM_CLOUD_CAP') ? (float)AI_PROGRAM_CLOUD_CAP : (float)AIJ_CLOUD_CAP_USD;
}

/** Cloud cost of the current month (EAT) and the runs count. */
function aij_cloud_month(PDO $db): array {
    aij_cloud_schema($db);
    $st = $db->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(cost_usd), 0) AS c FROM iti_ai_cloud_runs WHERE started_at >= ?');
    $st->execute([date('Y-m-01 00:00:00')]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['n' => 0, 'c' => 0];
    return ['runs' => (int)$r['n'], 'cost_usd' => round((float)$r['c'], 2), 'cap_usd' => aij_cloud_cap()];
}

/**
 * Should the cloud work a job now? → {go, reason, job_id, waited_min, pcs_online[], month {runs, cost_usd, cap_usd}}.
 * Read only (besides putting stale jobs back in the queue, as every queue check does).
 */
function aij_cloud_gate(PDO $db): array {
    aij_schema($db);
    aij_requeue_stale($db);
    $month = aij_cloud_month($db);
    $out = ['go' => false, 'reason' => '', 'job_id' => null, 'waited_min' => null, 'pcs_online' => [], 'month' => $month];
    $lim = date('Y-m-d H:i:s', strtotime('-' . AIJ_CLOUD_PC_IDLE_MIN . ' minutes'));
    foreach (aij_workers($db) as $w) {
        if (stripos($w['name'], AIJ_CLOUD_WORKER) !== 0 && $w['last_seen'] >= $lim) $out['pcs_online'][] = $w['name'];
    }
    $busy = (int)$db->query("SELECT COUNT(*) FROM iti_ai_program_jobs WHERE status = 'working' AND claimed_by LIKE '" . AIJ_CLOUD_WORKER . "%'")->fetchColumn();
    // Oldest queued job; "waited" counts from when it (re-)entered the queue: updated_at (an answer or a requeue bumps it).
    $j = $db->query("SELECT id, updated_at FROM iti_ai_program_jobs WHERE status = 'queued' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($j) {
        $out['job_id'] = (int)$j['id'];
        $out['waited_min'] = (int)floor((time() - strtotime($j['updated_at'])) / 60);
    }
    if ($month['cap_usd'] <= 0)                          $out['reason'] = 'Cloud fallback off (cap 0).';
    elseif (!$j)                                         $out['reason'] = 'Queue empty.';
    elseif ($busy)                                       $out['reason'] = 'A cloud run is already working.';
    elseif ($out['pcs_online'])                          $out['reason'] = 'A PC is online: ' . implode(', ', $out['pcs_online']) . '.';
    elseif ($out['waited_min'] < AIJ_CLOUD_WAIT_MIN)     $out['reason'] = 'Job #' . $j['id'] . ' waited ' . $out['waited_min'] . ' min (cloud after ' . AIJ_CLOUD_WAIT_MIN . ').';
    elseif ($month['cost_usd'] >= $month['cap_usd'])     $out['reason'] = 'Monthly cloud cap reached ($' . $month['cost_usd'] . ' of $' . $month['cap_usd'] . ').';
    else { $out['go'] = true; $out['reason'] = 'Job #' . $j['id'] . ' waited ' . $out['waited_min'] . ' min, no PC online.'; }
    return $out;
}

/** A cloud run ended: its real cost (Claude Code total_cost_usd), turns, outcome, the GitHub run link. */
function aij_cloud_record(PDO $db, array $in): array {
    aij_cloud_schema($db);
    $cost = (float)($in['cost_usd'] ?? 0);
    if ($cost < 0 || $cost > 100) throw new InvalidArgumentException('cost_usd: 0–100');
    $jobId = (int)($in['job_id'] ?? 0) ?: null;
    $now = aij_now();
    $started = (string)($in['started_at'] ?? '');
    if ($started === '' || strtotime($started) === false) $started = $now;
    $db->prepare('INSERT INTO iti_ai_cloud_runs (job_id, started_at, finished_at, cost_usd, turns, model, outcome, run_url, note)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
       ->execute([$jobId, date('Y-m-d H:i:s', strtotime($started)), $now, round($cost, 4), (int)($in['turns'] ?? 0),
                  mb_substr((string)($in['model'] ?? ''), 0, 60) ?: null, mb_substr((string)($in['outcome'] ?? ''), 0, 40) ?: null,
                  mb_substr((string)($in['run_url'] ?? ''), 0, 300) ?: null, mb_substr((string)($in['note'] ?? ''), 0, 500) ?: null]);
    return ['id' => (int)$db->lastInsertId(), 'month' => aij_cloud_month($db)];
}

/** The last cloud runs (queue page). */
function aij_cloud_runs(PDO $db, int $limit = 10): array {
    aij_cloud_schema($db);
    return $db->query('SELECT * FROM iti_ai_cloud_runs ORDER BY id DESC LIMIT ' . (int)$limit)->fetchAll(PDO::FETCH_ASSOC);
}

// ── Cloud fallback started by the Hub (12 Dec 2026) ─────────────────────────
// GitHub's own `schedule` trigger is best-effort: the 15-min cron of ai_program_cloud.yml ran only every 8–16 h, so job #33
// waited 1 h 20 with both PCs off. The Hub now starts the workflow itself (workflow_dispatch) when aij_cloud_gate() says go:
// from cron_booking_gate.php (every minute, 22 Dec 2026), ck_cron.php (every run) and from the program_ai.php poll while a seller's page is open. At most one dispatch per
// AIJ_CLOUD_DISPATCH_GAP_MIN (a run needs a few minutes to start and claim the job; once it claims, the gate says busy).
// Server-only settings in includes/config.php: AI_PROGRAM_GITHUB_TOKEN (fine-grained, "Actions: read and write" on the hub
// repository; without it CK_GITHUB_TOKEN is tried, if that token also covers the hub repository), AI_PROGRAM_GITHUB_REPO
// (default rdesibi1973/hub). Not configured → only GitHub's own schedule, as before.
const AIJ_CLOUD_DISPATCH_GAP_MIN = 10;
const AIJ_CLOUD_WORKFLOW         = 'ai_program_cloud.yml';

function aij_cloud_github(): array {
    $token = defined('AI_PROGRAM_GITHUB_TOKEN') ? (string)AI_PROGRAM_GITHUB_TOKEN : (defined('CK_GITHUB_TOKEN') ? (string)CK_GITHUB_TOKEN : '');
    $repo  = defined('AI_PROGRAM_GITHUB_REPO') ? (string)AI_PROGRAM_GITHUB_REPO : 'rdesibi1973/hub';
    return ['token' => trim($token), 'repo' => trim($repo)];
}

function aij_cloud_dispatch_configured(): bool {
    $g = aij_cloud_github();
    return $g['token'] !== '' && $g['repo'] !== '' && aij_cloud_cap() > 0;
}

/** Small key → value store of the AI program jobs (last dispatch). */
function aij_meta(PDO $db, string $k, ?string $set = null): ?string {
    static $schema = false;
    if (!$schema) {
        $db->exec("CREATE TABLE IF NOT EXISTS iti_ai_meta (k VARCHAR(40) PRIMARY KEY, v VARCHAR(500) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $schema = true;
    }
    if ($set !== null) {
        $db->prepare('INSERT INTO iti_ai_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([$k, mb_substr($set, 0, 500)]);
        return $set;
    }
    $st = $db->prepare('SELECT v FROM iti_ai_meta WHERE k = ?');
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string)$v;
}

/**
 * Start the cloud worker on GitHub when the gate says go (and no dispatch in the last AIJ_CLOUD_DISPATCH_GAP_MIN).
 * $from = who asks (ck_cron / page), for the log. → {dispatched: bool, msg}. Never throws.
 */
function aij_cloud_dispatch(PDO $db, string $from = ''): array {
    try {
        if (!aij_cloud_dispatch_configured()) return ['dispatched' => false, 'msg' => 'cloud dispatch: not configured'];
        $gate = aij_cloud_gate($db);
        if (!$gate['go']) return ['dispatched' => false, 'msg' => 'cloud dispatch: ' . $gate['reason']];
        $last = aij_meta($db, 'cloud_dispatch_at');
        if ($last && strtotime($last) > time() - AIJ_CLOUD_DISPATCH_GAP_MIN * 60) {
            return ['dispatched' => false, 'msg' => 'cloud dispatch: already started ' . substr($last, 11, 5) . ', waiting for the run'];
        }
        // Taken before the call, so two callers at the same moment do not both dispatch.
        $now = aij_now();
        $st = $db->prepare("INSERT INTO iti_ai_meta (k, v) VALUES ('cloud_dispatch_at', ?) ON DUPLICATE KEY UPDATE v = IF(v = ?, ?, v)");
        $st->execute([$now, (string)$last, $now]);
        if (aij_meta($db, 'cloud_dispatch_at') !== $now) return ['dispatched' => false, 'msg' => 'cloud dispatch: started by another call'];

        $g = aij_cloud_github();
        $ch = curl_init('https://api.github.com/repos/' . $g['repo'] . '/actions/workflows/' . AIJ_CLOUD_WORKFLOW . '/dispatches');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $g['token'], 'Accept: application/vnd.github+json',
                                   'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: SavannahHub-AIProgram', 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['ref' => 'main']),
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($code === 204) {
            $msg = 'cloud dispatch: started for job #' . $gate['job_id'] . ' (waited ' . $gate['waited_min'] . ' min' . ($from !== '' ? ', from ' . $from : '') . ')';
            aij_meta($db, 'cloud_dispatch_last', $now . ' ' . $msg);
            return ['dispatched' => true, 'msg' => $msg];
        }
        $msg = 'cloud dispatch failed: HTTP ' . $code . ' ' . ($err !== '' ? $err . ' ' : '') . substr((string)$body, 0, 200);
        aij_meta($db, 'cloud_dispatch_last', $now . ' ' . $msg);   // retried after the gap, not on every poll (a bad token)
        error_log('aij ' . $msg);
        return ['dispatched' => false, 'msg' => $msg];
    } catch (Throwable $e) {
        return ['dispatched' => false, 'msg' => 'cloud dispatch error: ' . $e->getMessage()];
    }
}

/** The worker takes the oldest queued job (or $jobId). null = nothing to do. */
function aij_claim(PDO $db, string $worker, int $jobId = 0): ?array {
    aij_requeue_stale($db);
    for ($try = 0; $try < 3; $try++) {
        if ($jobId) { $id = $jobId; }
        else { $id = (int)$db->query("SELECT id FROM iti_ai_program_jobs WHERE status = 'queued' ORDER BY id LIMIT 1")->fetchColumn(); }
        if (!$id) return null;
        $now = aij_now();
        $st = $db->prepare("UPDATE iti_ai_program_jobs SET status = 'working', claimed_by = ?, claimed_at = ?, heartbeat_at = ?, attempts = attempts + 1, updated_at = ?
                            WHERE id = ? AND status = 'queued'");
        $st->execute([mb_substr($worker, 0, 80), $now, $now, $now, $id]);
        if ($st->rowCount() === 1) { aij_worker_seen($db, $worker, '', true); return aij_get($db, $id); }
        if ($jobId) throw new RuntimeException('Job #' . $jobId . ' is not in the queue.');
    }
    return null;
}

/** What the worker needs besides the spec: request, folder, seller, price level, known lodge costs. */
function aij_context(PDO $db, array $j): array {
    $st = $db->prepare('SELECT r.*, a.name AS agent_name FROM requests r LEFT JOIN agents a ON a.id = r.agent_id WHERE r.id = ?');
    $st->execute([$j['request_id']]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $out = ['request' => [
        'id' => (int)($r['id'] ?? 0), 'customer_name' => $r['customer_name'] ?? null, 'status' => $r['status'] ?? null,
        'folder' => $r['practice_code'] ?? null, 'seller' => $r['agent_name'] ?? null,
        'dropbox_path' => function_exists('req_folder_path') && $r ? req_folder_path($r) : null,
        'channel' => $r['channel'] ?? null, 'group_folder' => $r['group_folder'] ?? null,
    ]];
    if (is_file(__DIR__ . '/../../leads/includes/price_level_service.php')) {
        require_once __DIR__ . '/../../leads/includes/price_level_service.php';
        try { $out['price_level'] = price_level_for_request($db, $j['request_id']); } catch (Throwable $e) { $out['price_level'] = ['error' => $e->getMessage()]; }
    }
    // Partner trip: full Dropbox paths of the uploads (PC: C:\Dropbox + path; cloud: ai_files area partner).
    if (!empty($j['spec']['partner']) && !empty($out['request']['dropbox_path'])) {
        $p = $j['spec']['partner'];
        $dir = rtrim($out['request']['dropbox_path'], '/');
        $out['partner_files'] = ['program' => !empty($p['program_doc']) ? $dir . '/' . $p['program_doc'] : null,
                                 'price' => !empty($p['price_doc']) ? $dir . '/' . $p['price_doc'] : null];
        $out['partner_min_markup'] = AIJ_PARTNER_MIN_MARKUP;
    }
    $u = aij_user($db, $j['requested_by']);
    $out['requested_by'] = ['username' => $j['requested_by'], 'name' => $u['full_name'] ?? $j['requested_by']];
    // Known costs of the lodges in the spec (confirmed / approved first)
    $ids = []; $names = [];
    $s = $j['spec'];
    foreach ($s['lodge_changes'] ?? [] as $c) { if ($c['lodge']['id']) $ids[] = (int)$c['lodge']['id']; else $names[] = $c['lodge']['name']; }
    foreach ($s['add_nights'] ?? [] as $a) { if (!empty($a['lodge']['id'])) $ids[] = (int)$a['lodge']['id']; elseif (!empty($a['lodge']['name'])) $names[] = $a['lodge']['name']; }
    if (!empty($s['beach']['hotel'])) { if ($s['beach']['hotel']['id']) $ids[] = (int)$s['beach']['hotel']['id']; else $names[] = $s['beach']['hotel']['name']; }
    $out['lodge_costs'] = ($ids || $names) ? aij_lodge_costs($db, ['lodge_ids' => $ids, 'names' => $names, 'date' => $s['start_date'] ?? '']) : [];
    return $out;
}

/**
 * Worker update. $in['status']: working (heartbeat, optional note) | needs_info (question) | done (result) | failed (error).
 * $commit false = only checked (dry run). → ['job' => …, 'mail' => …].
 */
function aij_update(PDO $db, int $id, string $worker, array $in, bool $commit): array {
    $j = aij_get($db, $id);
    if (!$j) throw new InvalidArgumentException('Job not found.');
    $to = (string)($in['status'] ?? '');
    if (!in_array($to, ['working', 'needs_info', 'done', 'failed'], true)) throw new InvalidArgumentException('status: working | needs_info | done | failed');
    if ($j['status'] !== 'working') throw new RuntimeException('Job #' . $id . ' is "' . $j['status'] . '", not working: claim it first.');
    $now = aij_now();
    $set = ['updated_at' => $now, 'heartbeat_at' => $now];
    $msg = null;
    $phase = (string)($in['phase'] ?? '');
    if ($phase !== '' && !isset(AIJ_PHASES[$phase])) throw new InvalidArgumentException('phase: ' . implode(' | ', array_keys(AIJ_PHASES)));
    if ($to === 'working') {
        if (trim((string)($in['note'] ?? '')) !== '' || $phase !== '') $msg = ['worker', trim((string)($in['note'] ?? '')) ?: AIJ_PHASES[$phase]];
    } elseif ($to === 'needs_info') {
        $q = trim((string)($in['question'] ?? ''));
        if ($q === '') throw new InvalidArgumentException('question is required with needs_info');
        $msg = ['worker', $q];
        $set['status'] = 'needs_info';
    } elseif ($to === 'done') {
        $res = $in['result'] ?? null;
        if (!is_array($res)) throw new InvalidArgumentException('result is required with done: {calc_file, program_id, price_pp, …}');
        if (empty($res['calc_file']) || empty($res['program_id'])) throw new InvalidArgumentException('result.calc_file and result.program_id are required');
        $set['status'] = 'done';
        $set['result_json'] = json_encode($res, JSON_UNESCAPED_UNICODE);
        $set['finished_at'] = $now;
        $msg = ['worker', trim((string)($res['summary'] ?? 'Calc and programme ready.'))];
    } else {
        $err = trim((string)($in['error'] ?? ''));
        if ($err === '') throw new InvalidArgumentException('error is required with failed');
        $set['status'] = 'failed';
        $set['error'] = mb_substr($err, 0, 1000);
        $set['finished_at'] = $now;
        $msg = ['worker', 'Failed: ' . $err];
    }
    if ($msg) $set['messages_json'] = aij_push_message($j, $msg[0], $worker, $msg[1], $to === 'working' ? $phase : '');
    $mail = null;
    if (in_array($to, ['needs_info', 'done', 'failed'], true)) $mail = aij_mail_preview($db, $j, $to, $in);
    if (!$commit) return ['job' => $j, 'would_set' => array_diff_key($set, ['messages_json' => 1]), 'mail' => $mail];
    $cols = []; $vals = [];
    foreach ($set as $k => $v) { $cols[] = "$k = ?"; $vals[] = $v; }
    $vals[] = $id;
    $db->prepare('UPDATE iti_ai_program_jobs SET ' . implode(', ', $cols) . " WHERE id = ? AND status = 'working'")->execute($vals);
    if ($mail) $mail['sent'] = aij_mail_send($mail);
    return ['job' => aij_get($db, $id), 'mail' => $mail];
}

// ── Mail ─────────────────────────────────────────────────────────────────────

function aij_user(PDO $db, string $username): ?array {
    $st = $db->prepare('SELECT id, username, full_name, email, agent_id FROM users WHERE username = ?');
    $st->execute([$username]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** To: who asked; Cc: the request's seller when someone else; failed → also Roberto (memo owner). */
function aij_mail_preview(PDO $db, array $j, string $kind, array $in): array {
    $to = []; $cc = [];
    $u = aij_user($db, $j['requested_by']);
    if ($u && filter_var($u['email'], FILTER_VALIDATE_EMAIL)) $to[] = $u['email'];
    $st = $db->prepare('SELECT r.customer_name, r.practice_code, u.email FROM requests r LEFT JOIN users u ON u.agent_id = r.agent_id AND u.is_active = 1 WHERE r.id = ? LIMIT 1');
    $st->execute([$j['request_id']]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    if (!empty($r['email']) && filter_var($r['email'], FILTER_VALIDATE_EMAIL) && !in_array($r['email'], $to, true)) $cc[] = $r['email'];
    if ($kind === 'failed' && is_file(__DIR__ . '/../../memo/memo_lib.php')) {
        require_once __DIR__ . '/../../memo/memo_lib.php';
        $o = function_exists('memo_owner') ? memo_owner($db) : null;
        if ($o && filter_var($o['email'], FILTER_VALIDATE_EMAIL) && !in_array($o['email'], $to, true)) $cc[] = $o['email'];
    }
    if (!$to) { $to = $cc; $cc = []; }
    $who  = trim(($r['customer_name'] ?? '') . ($r['practice_code'] ? ' — ' . $r['practice_code'] : ''));
    $link = AIJ_PAGE_URL . '?request_id=' . $j['request_id'] . '#job' . $j['id'];
    $lines = [];
    if ($kind === 'needs_info') {
        $subject = 'Program with AI: a question on ' . ($r['customer_name'] ?? 'request #' . $j['request_id']);
        $lines[] = 'The AI needs an answer before it can build the Calc and the programme for ' . $who . ':';
        $lines[] = '';
        $lines[] = trim((string)$in['question']);
        $lines[] = '';
        $lines[] = 'Answer on the Hub (the job goes back to the queue as soon as you answer):';
        $lines[] = $link;
    } elseif ($kind === 'done') {
        $res = $in['result'];
        $subject = 'Program with AI ready: ' . ($r['customer_name'] ?? 'request #' . $j['request_id']) . ' — check the Calc';
        $lines[] = 'Calc and programme are ready for ' . $who . '.';
        $lines[] = '';
        $lines[] = 'Calc: ' . $res['calc_file'];
        if (isset($res['price_pp'])) $lines[] = 'Price per person: ' . $res['price_pp'] . ' USD' . (!empty($res['price_level']) ? ' (' . $res['price_level'] . ')' : '') . (isset($res['pax_base']) ? ', base ' . $res['pax_base'] . ' pax' : '');
        if (isset($res['margin'])) $lines[] = 'Margin: ' . $res['margin'] . ' USD';
        foreach ((array)($res['lodge_costs'] ?? []) as $c) {
            $lines[] = 'Lodge cost: ' . ($c['lodge'] ?? '') . ' ' . ($c['amount'] ?? '') . ' ' . ($c['basis'] ?? '') . ' — from ' . ($c['source'] ?? '?') . (!empty($c['confirmed']) ? ' (already confirmed)' : ' (CHECK)');
        }
        foreach ((array)($res['warnings'] ?? []) as $w) $lines[] = 'To check: ' . $w;
        $lines[] = '';
        $lines[] = 'Programme: https://hub.savannahexplorers.com/modules/iti/program_edit.php?id=' . (int)$res['program_id'];
        $lines[] = '';
        $lines[] = 'Please check the Calc (prices, lodges, costs taken from the contracts) and the programme, then press "Calc checked" on the Hub:';
        $lines[] = $link;
        $lines[] = 'Nothing has been sent to the agency or the client.';
    } else {
        $subject = 'Program with AI failed: ' . ($r['customer_name'] ?? 'request #' . $j['request_id']);
        $lines[] = 'The AI could not build the Calc and the programme for ' . $who . ':';
        $lines[] = '';
        $lines[] = trim((string)$in['error']);
        $lines[] = '';
        $lines[] = 'You can retry from the Hub, or build them by hand:';
        $lines[] = $link;
    }
    return ['to' => $to, 'cc' => $cc, 'subject' => $subject, 'body' => implode("\n", $lines)];
}

function aij_mail_send(array $m): bool {
    if (!$m['to'] || !function_exists('bs_send_mail')) return false;
    try { $r = bs_send_mail($m['to'], $m['cc'], $m['subject'], $m['body'], 0); return !empty($r['success']); }
    catch (Throwable $e) { return false; }
}

// ── Lodge costs ──────────────────────────────────────────────────────────────

/**
 * Costs on file: $f lodge_ids[] / names[] / lodge_id / q, date (valid on), status (default: not rejected).
 * Confirmed / approved first, then proposed; newest first.
 */
function aij_lodge_costs(PDO $db, array $f): array {
    aij_schema($db);
    $w = []; $p = [];
    $ors = [];
    $ids = array_values(array_filter(array_map('intval', array_merge((array)($f['lodge_ids'] ?? []), [(int)($f['lodge_id'] ?? 0)]))));
    if ($ids) { $ors[] = 'lodge_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'; $p = array_merge($p, $ids); }
    foreach (array_filter(array_merge((array)($f['names'] ?? []), [trim((string)($f['q'] ?? ''))])) as $n) { $ors[] = 'lodge_name LIKE ?'; $p[] = '%' . $n . '%'; }
    if ($ors) $w[] = '(' . implode(' OR ', $ors) . ')';
    $date = (string)($f['date'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { $w[] = '? BETWEEN valid_from AND valid_to'; $p[] = $date; }
    $status = (string)($f['status'] ?? '');
    if (in_array($status, AIJ_COST_STATUS, true)) { $w[] = 'status = ?'; $p[] = $status; } else { $w[] = "status <> 'rejected'"; }
    $sql = 'SELECT * FROM iti_lodge_costs' . ($w ? ' WHERE ' . implode(' AND ', $w) : '')
         . " ORDER BY FIELD(status, 'approved', 'confirmed', 'proposed', 'rejected'), valid_from DESC, id DESC LIMIT 200";
    $st = $db->prepare($sql);
    $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['amount'] = (float)$r['amount']; $r['lodge_id'] = $r['lodge_id'] ? (int)$r['lodge_id'] : null; }
    return $rows;
}

/**
 * Costs the worker read in a contract. rows[] {lodge_id?, lodge_name, valid_from, valid_to, basis, amount, currency?,
 * meal_basis?, room_type?, extras?, source_path, source_page?}. Same lodge + period + basis + room + meal + amount
 * already on file (not rejected) → skipped. → ['added' => [...], 'skipped' => [...]].
 */
function aij_lodge_cost_propose(PDO $db, array $rows, ?int $jobId, string $who, bool $commit): array {
    aij_schema($db);
    $added = []; $skipped = [];
    foreach (array_values($rows) as $i => $r) {
        $at = 'rows[' . $i . ']';
        $name = aij_str($r['lodge_name'] ?? '', 160);
        $lid  = (int)($r['lodge_id'] ?? 0);
        if ($lid) {
            $st = $db->prepare('SELECT name FROM iti_lodges WHERE id = ?'); $st->execute([$lid]);
            $n = $st->fetchColumn();
            if ($n === false) throw new InvalidArgumentException("$at: lodge_id $lid not found");
            if ($name === '') $name = (string)$n;
        }
        if ($name === '') throw new InvalidArgumentException("$at: lodge_name (or lodge_id) is required");
        foreach (['valid_from', 'valid_to'] as $k) if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($r[$k] ?? ''))) throw new InvalidArgumentException("$at: $k must be YYYY-MM-DD");
        if ($r['valid_to'] < $r['valid_from']) throw new InvalidArgumentException("$at: valid_to before valid_from");
        if (!isset(AIJ_COST_BASIS[$r['basis'] ?? ''])) throw new InvalidArgumentException("$at: basis = " . implode(' | ', array_keys(AIJ_COST_BASIS)));
        if (!isset($r['amount']) || !is_numeric($r['amount']) || (float)$r['amount'] <= 0) throw new InvalidArgumentException("$at: amount must be a number > 0");
        $src = aij_str($r['source_path'] ?? '', 500);
        if ($src === '') throw new InvalidArgumentException("$at: source_path is required (the contract the cost comes from)");
        $meal = isset($r['meal_basis']) && in_array(strtoupper((string)$r['meal_basis']), ['BB', 'HB', 'FB', 'AI', 'GP'], true) ? strtoupper((string)$r['meal_basis']) : null;
        $row = [$lid ?: null, $name, $r['valid_from'], $r['valid_to'], $r['basis'], $meal, aij_str($r['room_type'] ?? '', 40) ?: null,
                round((float)$r['amount'], 2), strtoupper(aij_str($r['currency'] ?? 'USD', 3)) ?: 'USD', aij_str($r['extras'] ?? '', 500) ?: null,
                $src, aij_str($r['source_page'] ?? '', 40) ?: null];
        $dup = $db->prepare("SELECT id FROM iti_lodge_costs WHERE lodge_name = ? AND valid_from = ? AND valid_to = ? AND basis = ? AND amount = ?
                             AND COALESCE(room_type, '') = ? AND COALESCE(meal_basis, '') = ? AND status <> 'rejected' LIMIT 1");
        $dup->execute([$name, $r['valid_from'], $r['valid_to'], $r['basis'], $row[7], (string)$row[6], (string)$meal]);
        if ($d = $dup->fetchColumn()) { $skipped[] = ['row' => $i, 'existing_id' => (int)$d]; continue; }
        if ($commit) {
            $db->prepare('INSERT INTO iti_lodge_costs (lodge_id, lodge_name, valid_from, valid_to, basis, meal_basis, room_type, amount, currency, extras,
                          source_path, source_page, status, job_id, proposed_by, proposed_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
               ->execute(array_merge($row, ['proposed', $jobId ?: null, $who, aij_now()]));
            $added[] = ['row' => $i, 'id' => (int)$db->lastInsertId(), 'lodge' => $name];
        } else {
            $added[] = ['row' => $i, 'id' => null, 'lodge' => $name];
        }
    }
    return ['added' => $added, 'skipped' => $skipped];
}

/** Roberto approves / rejects a cost row (admin page). */
function aij_lodge_cost_decide(PDO $db, int $id, string $status, string $who, string $note = ''): void {
    aij_schema($db);
    if (!in_array($status, ['approved', 'rejected'], true)) throw new InvalidArgumentException('approved | rejected');
    $st = $db->prepare('UPDATE iti_lodge_costs SET status = ?, decided_by = ?, decided_at = ?, note = ? WHERE id = ?');
    $st->execute([$status, $who, aij_now(), mb_substr(trim($note), 0, 500) ?: null, $id]);
    if (!$st->rowCount()) throw new InvalidArgumentException('Cost #' . $id . ' not found.');
}

/** Public shape of a job for the API. */
function aij_out(array $j): array {
    return ['id' => $j['id'], 'request_id' => $j['request_id'], 'customer_name' => $j['customer_name'] ?? null, 'folder' => $j['practice_code'] ?? null,
            'status' => $j['status'], 'program' => $j['program'], 'requested_by' => $j['requested_by'], 'spec' => $j['spec'],
            'spec_lines' => $j['spec'] ? aij_spec_lines($j['spec']) : [], 'messages' => $j['messages'], 'result' => $j['result'],
            'error' => $j['error'], 'attempts' => (int)$j['attempts'], 'claimed_by' => $j['claimed_by'], 'created_at' => $j['created_at'],
            'updated_at' => $j['updated_at'], 'validated_by' => $j['validated_by'], 'validated_at' => $j['validated_at']];
}

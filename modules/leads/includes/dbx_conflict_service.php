<?php
/**
 * dbx_conflict_service.php — Dropbox "conflicted copies" in /001_Safari: mostly the *_Calc.xlsx kept open in Excel on
 * one PC while another PC (same Dropbox account) or the Hub saves it. Shared by the nightly run (ck_cron.php / conflicts_cron.php),
 * the page dropbox_conflicts.php and the Agent API dropbox_conflicts / dropbox_conflicts_run.
 *
 * Each conflicted copy C ("X (Savannah Explorers's conflicted copy 2026-10-22[ 1]).xlsx", "X (Copia in conflitto di …
 * 2026-10-16).xlsx") is compared with its original O (same name without the bracket); sub-folders old/ and the
 * top-level 00_… folders (archive of past years) are left out. Found by Dropbox search, then only those folders listed:
 *   identical    same content (hash) or same cells as O                                   → C to the Dropbox trash
 *   old_version  same as an earlier revision of O (Dropbox version history)                → trash
 *   already_in   every cell C changed (vs its base A, a revision of O) already has that value in O → trash
 *   merged       C and O changed different cells, C empties no cell, C at most 30 days old: C's cells are written
 *                into O (.xlsx only; the rewritten file is
 *                read back and must differ from O in those cells only, before and after the rev-checked upload) → trash
 *   conflict     the same cell changed differently in both, sheets added / removed, too many changes (rows moved),
 *                not an .xlsx, or the rewrite would change other cells                     → the owner fixes it by hand
 *   lone_copy    no original next to it (moved to old/ or deleted by hand) and no other Excel of the same program
 *                number in the folder: the copy IS the Calc → renamed to the original name (rev-checked)
 *   no_original  no original, but another Excel of the same program number is there (original renamed?)  → the owner
 *   not_excel / no_history / error                                                       → the owner
 * Cells are compared as written (formula text, not its result), on every sheet. A = the revision of O saved before C
 * that is closest to C. The owner is the booking's CK owner (ck_owners_resolve(): the seller in the folder tag).
 *
 * Until DBX_CONFLICTS_LIVE is true (server config) the nightly run only analyses: nothing is moved, written, memoed or
 * mailed, and the page shows what it would do. Live: one memo per booking on the owner's Memo Board (rewritten each
 * night, closed when the copies are gone) and one mail per owner per night with the new ones. Copies of trips ended
 * more than DBXC_PAST_DAYS days ago are ignored: not analysed, not resolved, not shown.
 *
 * Requires config.php, dropbox_helper.php, includes/calc_service.php (download / rev-checked upload, PhpSpreadsheet),
 * includes/ck_lib.php, ../memo/memo_lib.php and includes/mail_helper.php (loaded here).
 */

require_once __DIR__ . '/../dropbox_helper.php';
require_once __DIR__ . '/calc_service.php';
require_once __DIR__ . '/folder_parser.php';
require_once __DIR__ . '/ck_lib.php';
require_once __DIR__ . '/timeline_service.php';
require_once __DIR__ . '/../../memo/memo_lib.php';
require_once __DIR__ . '/../../../includes/mail_helper.php';

const DBXC_MAX_REVS   = 8;     // earlier revisions of O read to find C's base
const DBXC_MAX_MERGE  = 40;    // more changed cells than this = rows inserted / moved: not merged
const DBXC_MERGE_DAYS = 30;    // older copies are not merged (Dropbox keeps ~30 days of versions)
const DBXC_PAST_DAYS  = 7;     // trips ended longer ago: ignored
const DBXC_NIGHT_FROM = 1;     // nightly window, EAT hours [from, to)
const DBXC_NIGHT_TO   = 7;
const DBXC_PAGE_URL   = 'https://hub.savannahexplorers.com/modules/leads/dropbox_conflicts.php';

/** outcome => [label, resolved automatically] */
const DBXC_OUTCOMES = [
    'identical'   => ['Same as the original', true],
    'old_version' => ['Older version of the original', true],
    'already_in'  => ['Its changes are already in the original', true],
    'merged'      => ['Changes merged into the original', true],
    'lone_copy'   => ['Only copy left in the folder: renamed to the original name', true],
    'conflict'    => ['Needs a person: both files changed', false],
    'no_original' => ['Original file not found', false],
    'not_excel'   => ['Not an Excel file: compare by hand', false],
    'no_history'  => ['No earlier version to compare with', false],
    'error'       => ['Error', false],
];

/** Why a conflict could not be merged. */
const DBXC_REASONS = [
    'same_cells' => 'the same cells were changed in both files',
    'structure'  => 'sheets were added, removed or renamed',
    'too_many'   => 'too many cells changed (rows inserted or moved?)',
    'cleared'    => 'the copy empties cells that the original still has',
    'too_old'    => 'the copy is more than ' . DBXC_MERGE_DAYS . ' days old',
    'not_xlsx'   => 'only .xlsx files are merged automatically',
    'rewrite'    => 'the Hub cannot rewrite this file without changing other cells',
];

function dbxc_live(): bool {
    return defined('DBX_CONFLICTS_LIVE') && DBX_CONFLICTS_LIVE;
}

function dbxc_schema(PDO $db): void {
    static $done = false;
    if ($done) return;
    // file_id: Dropbox file id of the copy (kept when the booking folder is renamed _DEPOSIT → _BALANCE …),
    // compared exactly (migration 100): with ids equal except for letter case the save would overwrite the other copy's row.
    $db->exec("CREATE TABLE IF NOT EXISTS dbx_conflicts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        file_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
        path VARCHAR(1000) NOT NULL,
        original_path VARCHAR(1000) NOT NULL,
        folder VARCHAR(255) NOT NULL,
        request_id INT NULL,
        owner_user_id INT NULL,
        trip_end DATE NULL,
        c_rev VARCHAR(64) NOT NULL,
        o_rev VARCHAR(64) NULL,
        c_saved_at DATETIME NULL,
        outcome VARCHAR(20) NOT NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'open',
        action VARCHAR(10) NULL,
        detail MEDIUMTEXT NULL,
        first_seen_at DATETIME NOT NULL,
        last_seen_at DATETIME NOT NULL,
        checked_at DATETIME NOT NULL,
        resolved_at DATETIME NULL,
        mailed_at DATETIME NULL,
        UNIQUE KEY uq_dbxc_file (file_id),
        KEY idx_dbxc_status (status, owner_user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS dbx_conflict_meta (
        k VARCHAR(40) PRIMARY KEY,
        v TEXT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ck_schema_case($db, 'dbx_conflicts', 'file_id');
    $done = true;
}

function dbxc_meta(PDO $db, string $k): ?string {
    $st = $db->prepare("SELECT v FROM dbx_conflict_meta WHERE k = ?");
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string)$v;
}

function dbxc_meta_set(PDO $db, string $k, string $v): void {
    $db->prepare("INSERT INTO dbx_conflict_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([$k, $v]);
}

// ── Names ────────────────────────────────────────────────────────────────────

/**
 * A conflicted copy's name → ['original' => name without the bracket, 'date' => Y-m-d], or null. Both Dropbox
 * languages, with or without the PC / account name and the " 1" Dropbox adds to a second copy of the same day.
 */
function dbxc_parse_name(string $name): ?array {
    $re = '/^(.+?) \((?:[^()]*\'s conflicted copy|conflicted copy|Copia in conflitto di [^()]*|Copia in conflitto) (\d{4}-\d{2}-\d{2})(?: \d+)?\)(\.[A-Za-z0-9]{1,6})?$/u';
    if (!preg_match($re, $name, $m)) return null;
    return ['original' => $m[1] . ($m[3] ?? ''), 'date' => $m[2]];
}

/**
 * Paths below CK_BASE left out: an old/ sub-folder (copies already archived by hand) and any top-level folder that is
 * not a booking folder, as on the CK tracker (ck_is_booking_folder(): 00_2025 / 2022 archives, 00_CANCELED, 99_office…).
 */
function dbxc_skip_path(string $lowerPath): bool {
    $parts = explode('/', trim(substr($lowerPath, strlen(CK_BASE)), '/'));
    array_pop($parts);   // the file name
    return in_array('old', $parts, true) || !$parts || !ck_is_booking_folder($parts[0]);
}

// ── Dropbox ──────────────────────────────────────────────────────────────────

/** POST a Dropbox RPC endpoint → [http code, decoded body]. */
function dbxc_api(string $token, string $endpoint, array $payload): array {
    dbxc_keepalive();
    $ch = curl_init('https://api.dropboxapi.com/2/' . $endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload),
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, json_decode((string)$body, true) ?: ['raw' => (string)$body]];
}

/**
 * Keep the MySQL connection alive during long Dropbox / Excel work (BlueHost drops a connection idle for about two
 * minutes: "MySQL server has gone away"). dbxc_keepalive($db) at the start of a run, dbxc_keepalive() between steps.
 */
function dbxc_keepalive(?PDO $set = null): void {
    static $db = null, $last = 0;
    if ($set) { $db = $set; $last = time(); return; }
    if ($db && time() - $last >= 20) {
        $db->query("SELECT 1");
        $last = time();
    }
}

/** Dropbox file entry → the fields used here. */
function dbxc_entry(array $e): array {
    return [
        'id'     => (string)($e['id'] ?? ''),
        'path'   => (string)$e['path_display'],
        'lower'  => (string)$e['path_lower'],
        'name'   => (string)$e['name'],
        'rev'    => (string)($e['rev'] ?? ''),
        'hash'   => (string)($e['content_hash'] ?? ''),
        'saved'  => isset($e['client_modified']) ? strtotime($e['client_modified']) : null,   // when the PC saved it
        'server' => isset($e['server_modified']) ? strtotime($e['server_modified']) : null,
    ];
}

/**
 * The folders below CK_BASE (outside old/) holding a conflicted copy, by Dropbox search on the file name: a full
 * recursive listing of /001_Safari is 56,000 files and two minutes. → [path_display of the folder => true]
 */
function dbxc_search_dirs(string $token): array {
    $dirs = [];
    foreach (['conflicted copy', 'Copia in conflitto'] as $q) {
        [$code, $data] = dbxc_api($token, 'files/search_v2', ['query' => $q,
            'options' => ['path' => CK_BASE, 'filename_only' => true, 'max_results' => 1000, 'file_status' => 'active']]);
        while (true) {
            if ($code !== 200) throw new RuntimeException("Dropbox search failed (HTTP $code): " . json_encode($data));
            foreach ($data['matches'] ?? [] as $m) {
                $e = $m['metadata']['metadata'] ?? [];
                if (($e['.tag'] ?? '') !== 'file' || dbxc_skip_path((string)$e['path_lower']) || !dbxc_parse_name((string)$e['name'])) continue;
                $dirs[dirname((string)$e['path_display'])] = true;
            }
            if (empty($data['has_more'])) break;
            dbxc_keepalive();
            [$code, $data] = dbxc_api($token, 'files/search/continue_v2', ['cursor' => $data['cursor']]);
        }
    }
    return $dirs;
}

/**
 * The files of these folders (not recursive, several at once): [path_lower => dbxc_entry()]. A folder gone or
 * renamed since is skipped (its copies are found again under the new name by dbxc_search_dirs()).
 */
function dbxc_list_dirs(string $token, array $dirs, int $concurrency = 8): array {
    $out = [];
    $queue = array_values($dirs);
    $mh = curl_multi_init();
    $live = [];
    $start = function (string $endpoint, array $payload) use ($token, $mh, &$live) {
        $ch = curl_init('https://api.dropboxapi.com/2/' . $endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload),
        ]);
        curl_multi_add_handle($mh, $ch);
        $live[(int)$ch] = $ch;
    };
    $next = function () use (&$queue, $start) {
        if ($queue) $start('files/list_folder', ['path' => array_shift($queue), 'recursive' => false, 'limit' => 2000]);
    };
    for ($i = 0; $i < $concurrency; $i++) $next();
    do {
        curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 1.0);
        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle'];
            unset($live[(int)$ch]);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $data = json_decode((string)curl_multi_getcontent($ch), true) ?: [];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            if ($code === 200) {
                foreach ($data['entries'] ?? [] as $e) {
                    if (($e['.tag'] ?? '') === 'file') $out[(string)$e['path_lower']] = dbxc_entry($e);
                }
                if (!empty($data['has_more'])) { $start('files/list_folder/continue', ['cursor' => $data['cursor']]); continue; }
            } elseif ($code !== 409) {
                throw new RuntimeException("Dropbox list_folder failed (HTTP $code): " . json_encode($data));
            }
            $next();
        }
        dbxc_keepalive();
    } while ($running || $live);
    curl_multi_close($mh);
    return $out;
}

/** Revisions of a file, newest first (dbxc_entry() shape). */
function dbxc_revisions(string $token, string $path, int $limit = 30): array {
    [$code, $data] = dbxc_api($token, 'files/list_revisions', ['path' => $path, 'mode' => 'path', 'limit' => $limit]);
    if ($code !== 200) throw new RuntimeException("Dropbox list_revisions failed (HTTP $code): " . json_encode($data));
    return array_map('dbxc_entry', $data['entries'] ?? []);
}

/** Move a file to the Dropbox trash, only if it is still at $rev (restorable from Deleted files / version history). */
function dbxc_trash(string $token, string $path, string $rev): void {
    [$code, $data] = dbxc_api($token, 'files/delete_v2', ['path' => $path, 'parent_rev' => $rev]);
    if ($code !== 200) throw new RuntimeException("Dropbox delete failed (HTTP $code): " . ($data['error_summary'] ?? json_encode($data)));
}

/** Rename a file in place, only if it is still at $rev and the new name is free. → the new entry (dbxc_entry()). */
function dbxc_rename(string $token, string $path, string $rev, string $newPath): array {
    [$code, $data] = dbxc_api($token, 'files/get_metadata', ['path' => $path]);
    if ($code !== 200) throw new RuntimeException("Dropbox get_metadata failed (HTTP $code): " . ($data['error_summary'] ?? json_encode($data)));
    if ((string)($data['rev'] ?? '') !== $rev) throw new RuntimeException('The copy changed since it was read: not renamed.');
    [$code, $data] = dbxc_api($token, 'files/move_v2', ['from_path' => $path, 'to_path' => $newPath, 'autorename' => false]);
    if ($code !== 200) throw new RuntimeException("Dropbox rename failed (HTTP $code): " . ($data['error_summary'] ?? json_encode($data)));
    return dbxc_entry($data['metadata'] ?? []);
}

/**
 * Whether the folder still holds another Excel of the same program as the original name (same "01_" prefix; no
 * prefix = any other Excel): then the original was probably renamed and a person compares. $siblings = names of the
 * other files of the folder (conflicted copies excluded). Pure.
 */
function dbxc_has_sibling_calc(string $original, array $siblings): bool {
    $num = preg_match('/^(\d{1,3})_/', $original, $m) ? $m[1] : null;
    foreach ($siblings as $n) {
        if (!preg_match('/\.(xlsx|xlsm|xls)$/i', $n) || strpos($n, '~$') === 0) continue;
        if ($num === null || preg_match('/^0*' . (int)$num . '_/', $n)) return true;
    }
    return false;
}

/** Bytes of an earlier revision, or null when Dropbox no longer serves it (listed by list_revisions all the same). */
function dbxc_bytes(string $token, string $rev): ?string {
    dbxc_keepalive();
    $dl = calc_dbx_download($token, 'rev:' . $rev);
    return $dl === null ? null : $dl['bytes'];
}

/** Bytes of a file as listed (dbxc_entry()): by path, and only if it is still at that rev. */
function dbxc_current(string $token, array $e): string {
    dbxc_keepalive();
    $dl = calc_dbx_download($token, $e['path']);
    if ($dl === null) throw new RuntimeException('File gone since the listing: ' . $e['name']);
    if ($dl['rev'] !== $e['rev']) throw new RuntimeException('File changed during the run: ' . $e['name'] . ' — next run.');
    return $dl['bytes'];
}

// ── Cells ────────────────────────────────────────────────────────────────────

/** A cell value as compared: "n:12.5", "s:text", "f:=SUM(A1:A3)", "b:1"; null = empty. */
function dbxc_norm($v): ?string {
    if ($v instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) $v = $v->getPlainText();
    if ($v === null || $v === '') return null;
    if (is_bool($v)) return 'b:' . ($v ? 1 : 0);
    if (is_int($v) || is_float($v)) {
        $n = is_float($v) ? rtrim(rtrim(sprintf('%.10F', $v), '0'), '.') : (string)$v;
        return 'n:' . ($n === '-0' ? '0' : $n);
    }
    $s = (string)$v;
    return ($s[0] === '=' ? 'f:' : 's:') . $s;
}

/**
 * A dbxc_norm() value as shown to people. $date: the cell has a date number format → a number is shown as 2026-12-22
 * (never as the Excel serial).
 */
function dbxc_show(?string $v, bool $date = false): string {
    if ($v === null) return '(empty)';
    $s = substr($v, 2);
    if ($v[0] === 'b') $s = $s === '1' ? 'TRUE' : 'FALSE';
    if ($v[0] === 'n' && $date && ($d = dbxc_serial_date((float)$s)) !== null) return $d;
    return mb_strlen($s) > 60 ? mb_substr($s, 0, 57) . '…' : $s;
}

/** Excel serial (1900 system) → 'Y-m-d' (+ ' H:i' when it has a time), null when out of the plausible range. */
function dbxc_serial_date(float $n): ?string {
    if ($n < 1 || $n >= 2958466) return null;
    $ts = (int)round(($n - 25569) * 86400);
    return gmdate(fmod($n, 1.0) > 0.0001 ? 'Y-m-d H:i' : 'Y-m-d', $ts);
}

/**
 * Text that is only a date ("Thursday, December 22, 2026", "22-Dec-2026", "22/12/2026", "2026-12-22"): a date stored
 * as text, which sorts, adds and parses wrongly (strtotime() of the first one is 22 December whatever the weekday).
 * Whole cell only: a note that mentions a date is not one.
 */
function dbxc_text_date(?string $v): bool {
    if ($v === null || $v[0] !== 's') return false;
    $s = trim(substr($v, 2));
    $mon = '(?:jan|feb|mar|apr|may|jun|jul|aug|sep|sept|oct|nov|dec|gen|mag|giu|lug|ago|set|ott|dic)[a-z]*\.?';
    $day = '(?:(?:mon|tue|wed|thu|fri|sat|sun|lun|mar|mer|gio|ven|sab|dom)[a-zì]*,?\s+)?';
    return (bool)preg_match('/^' . $day . '(?:' . $mon . '\s+\d{1,2}(?:st|nd|rd|th)?,?\s+\d{4}'           // (Thursday,) December 22, 2026
                           . '|\d{1,2}(?:st|nd|rd|th)?[\s\-\/.]+' . $mon . '[\s\-\/.,]+\d{2,4}'          // 22-Dec-2026, 22 dicembre 2026
                           . '|\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2,4}'                                        // 22/12/2026
                           . '|\d{4}-\d{2}-\d{2})$/iu', $s);
}

/** Same content (sheets and cells; the date formats are display only). */
function dbxc_same(array $a, array $b): bool {
    return $a['sheets'] === $b['sheets'] && $a['cells'] === $b['cells'];
}

/**
 * An Excel file's content: ['sheets' => [titles], 'cells' => ['Sheet!B7' => norm], 'dates' => ['Sheet!A17' => true]]
 * ('dates' = numeric cells with a date number format, for display; compare files with dbxc_same()). Styles are read
 * for the formats; a file whose styles PhpSpreadsheet cannot read is read data-only (no 'dates').
 */
function dbxc_cells(string $bytes, string $ext): array {
    calc_require_spreadsheet();
    $tmp = tempnam(sys_get_temp_dir(), 'dbxc');
    file_put_contents($tmp, $bytes);
    try {
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader($ext === 'xls' ? 'Xls' : 'Xlsx');
        $styles = true;
        try {
            $ss = $reader->load($tmp);
        } catch (Throwable $e) {
            $styles = false;
            $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader($ext === 'xls' ? 'Xls' : 'Xlsx');
            $reader->setReadDataOnly(true);
            $ss = $reader->load($tmp);
        }
        $out = ['sheets' => [], 'cells' => [], 'dates' => []];
        foreach ($ss->getWorksheetIterator() as $ws) {
            $title = $ws->getTitle();
            $out['sheets'][] = $title;
            foreach ($ws->getCellCollection()->getCoordinates() as $coord) {
                $cell = $ws->getCell($coord);
                $v = dbxc_norm($cell->getValue());
                if ($v === null) continue;
                $out['cells'][$title . '!' . $coord] = $v;
                if ($styles && $v[0] === 'n') {
                    try {
                        if (\PhpOffice\PhpSpreadsheet\Shared\Date::isDateTime($cell)) $out['dates'][$title . '!' . $coord] = true;
                    } catch (Throwable $e) { /* format not understood: shown as a number */ }
                }
            }
        }
        $ss->disconnectWorksheets();
        ksort($out['cells']);   // so two files compare with dbxc_same()
        return $out;
    } finally {
        @unlink($tmp);
    }
}

/** Keys whose value differs between two cell maps. */
function dbxc_diff(array $a, array $b): array {
    $out = [];
    foreach ($a + $b as $k => $_) {
        if (($a[$k] ?? null) !== ($b[$k] ?? null)) $out[] = $k;
    }
    return $out;
}

/**
 * The decision once C's base A is known (dbxc_cells() shapes). → ['outcome' => already_in | merged | conflict,
 * 'reason' => DBXC_REASONS key|null, 'keys' => the cells to write into O (C's changes not yet in O), 'both' => the
 * cells O changed too, to another value, 'original' => the cells only O changed (C still has A's value): kept as
 * they are, shown so a person sees what the copy would undo]. Pure: no Dropbox, testable alone.
 * Never merged: a copy that empties cells the original has (a wrong base would delete data), a copy older than
 * DBXC_MERGE_DAYS ($recent false: its changes are likely stale and its real base may be out of the history).
 */
function dbxc_decide(array $a, array $o, array $c, string $ext, bool $recent = true): array {
    $missing = [];
    $cChanged = dbxc_diff($a['cells'], $c['cells']);
    foreach ($cChanged as $k) {
        if (($o['cells'][$k] ?? null) !== ($c['cells'][$k] ?? null)) $missing[] = $k;
    }
    $origOnly = [];
    $cSet = array_flip($cChanged);
    foreach (dbxc_diff($a['cells'], $o['cells']) as $k) {
        if (!isset($cSet[$k])) $origOnly[] = $k;
    }
    sort($origOnly);
    $res = ['outcome' => 'already_in', 'reason' => null, 'keys' => $missing, 'both' => [], 'original' => $origOnly];
    if (!$missing) return $res;
    foreach ($missing as $k) {
        if (($o['cells'][$k] ?? null) !== ($a['cells'][$k] ?? null)) $res['both'][] = $k;
    }
    $sheetGone = false;
    foreach ($missing as $k) {
        if (!in_array(substr($k, 0, strrpos($k, '!')), $o['sheets'], true)) $sheetGone = true;
    }
    $cleared = false;
    foreach ($missing as $k) {
        if (!isset($c['cells'][$k]) && isset($o['cells'][$k])) $cleared = true;
    }
    $res['outcome'] = 'conflict';
    if ($a['sheets'] !== $c['sheets'] || $sheetGone)          $res['reason'] = 'structure';
    elseif ($res['both'])                                     $res['reason'] = 'same_cells';
    elseif ($cleared)                                         $res['reason'] = 'cleared';
    elseif (count($missing) > DBXC_MAX_MERGE)                 $res['reason'] = 'too_many';
    elseif (!$recent)                                         $res['reason'] = 'too_old';
    elseif ($ext !== 'xlsx')                                  $res['reason'] = 'not_xlsx';
    else                                                      $res['outcome'] = 'merged';
    return $res;
}

/** Write one dbxc_norm() value into a PhpSpreadsheet cell. */
function dbxc_set_cell($cell, ?string $v): void {
    $T = '\PhpOffice\PhpSpreadsheet\Cell\DataType';
    if ($v === null) { $cell->setValue(null); return; }
    $s = substr($v, 2);
    switch ($v[0]) {
        case 'f': $cell->setValueExplicit($s, constant($T . '::TYPE_FORMULA')); break;
        case 'n': $cell->setValueExplicit((float)$s, constant($T . '::TYPE_NUMERIC')); break;
        case 'b': $cell->setValueExplicit($s === '1', constant($T . '::TYPE_BOOL')); break;
        default:  $cell->setValueExplicit($s, constant($T . '::TYPE_STRING'));
    }
}

/** O's cells with C's values written in $keys: what O must contain after a merge. */
function dbxc_expected(array $o, array $c, array $keys): array {
    $cells = $o['cells'];
    foreach ($keys as $k) {
        if (isset($c['cells'][$k])) $cells[$k] = $c['cells'][$k];
        else unset($cells[$k]);
    }
    ksort($cells);
    return ['sheets' => $o['sheets'], 'cells' => $cells];
}

/**
 * Write C's cells $keys into O (dbxc_entry $o at $o['rev'], cells $O), recalculate and read the rewritten file back:
 * it must equal dbxc_expected(), else nothing is uploaded and 'other' lists the cells the rewrite would change.
 * $upload: rev-checked upload (O unchanged since the listing), then read back again from Dropbox.
 * → ['ok' => bool, 'rev' => new rev | null, 'other' => [cells]]. Throws on Dropbox errors.
 */
function dbxc_merge(string $token, array $o, array $O, array $C, array $keys, bool $upload): array {
    calc_require_spreadsheet();
    $bytes = dbxc_current($token, $o);
    $expect = dbxc_expected($O, $C, $keys);
    $tmpIn = tempnam(sys_get_temp_dir(), 'dbxi');
    $tmpOut = tempnam(sys_get_temp_dir(), 'dbxo') . '.xlsx';
    file_put_contents($tmpIn, $bytes);
    try {
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx');
        $reader->setIncludeCharts(true);
        $ss = $reader->load($tmpIn);
        foreach ($keys as $k) {
            $p = strrpos($k, '!');
            $ws = $ss->getSheetByName(substr($k, 0, $p));
            if (!$ws) throw new RuntimeException('Sheet missing in the original: ' . substr($k, 0, $p));
            dbxc_set_cell($ws->getCell(substr($k, $p + 1)), $C['cells'][$k] ?? null);
        }
        \PhpOffice\PhpSpreadsheet\Calculation\Calculation::getInstance($ss)->clearCalculationCache();
        $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($ss, 'Xlsx');
        $writer->setIncludeCharts(true);
        $writer->setPreCalculateFormulas(true);   // cached values for the Hub parser, as fill_calc
        $writer->save($tmpOut);
        $ss->disconnectWorksheets();
        $out = (string)file_get_contents($tmpOut);
    } finally {
        @unlink($tmpIn); @unlink($tmpOut);
    }
    $built = dbxc_cells($out, 'xlsx');
    if (!dbxc_same($built, $expect)) {
        return ['ok' => false, 'rev' => null, 'other' => $built['sheets'] !== $expect['sheets'] ? ['(sheets)'] : dbxc_diff($expect['cells'], $built['cells'])];
    }
    if (!$upload) return ['ok' => true, 'rev' => null, 'other' => []];
    $meta = calc_dbx_upload_update($token, $o['path'], $out, $o['rev']);
    $newRev = (string)($meta['rev'] ?? '');
    $back = dbxc_cells(dbxc_current($token, ['rev' => $newRev] + $o), 'xlsx');
    if (!dbxc_same($back, $expect)) {
        throw new RuntimeException('Merged, but the original reads back different in ' . implode(', ', array_slice(dbxc_diff($expect['cells'], $back['cells']), 0, 10))
                                   . ' — check it (its previous version is in the Dropbox history).');
    }
    return ['ok' => true, 'rev' => $newRev, 'other' => []];
}

// ── One conflicted copy ──────────────────────────────────────────────────────

/** Passport columns of the guest list: ['Sheet!E' => header row] for every header cell "PASSPORT (NO.)" / "PASSAPORTO" (short, no digits). */
function dbxc_passport_cols(array ...$files): array {
    $cols = [];
    foreach ($files as $f) {
        foreach ($f['cells'] ?? [] as $k => $v) {
            if (!preg_match('/^s:\W*PASS(PORT|APORTO|EPORT)\b[^0-9]{0,15}$/i', $v)) continue;
            if (!preg_match('/^(.*)!([A-Z]+)(\d+)$/', $k, $m)) continue;
            $key = $m[1] . '!' . $m[2];
            $cols[$key] = min($cols[$key] ?? PHP_INT_MAX, (int)$m[3]);
        }
    }
    return $cols;
}

/**
 * A dbxc_show() value without passport numbers: a cell below a passport header → "(hidden)"; in any other text, a
 * document-like token (6–10 letters and digits, at least one letter and five digits: "YA1234567") → "[hidden]".
 * $date: date number format (dbxc_show()).
 */
function dbxc_private(string $k, ?string $v, array $pcols, bool $date = false): string {
    if ($v !== null && preg_match('/^(.*)!([A-Z]+)(\d+)$/', $k, $m) && isset($pcols[$m[1] . '!' . $m[2]]) && (int)$m[3] > $pcols[$m[1] . '!' . $m[2]]) {
        return '(hidden)';
    }
    if ($v !== null && $v[0] === 's') $v = (string)preg_replace('/\b(?=[A-Z0-9]*[A-Z])(?=(?:[A-Z]*\d){5})[A-Z0-9]{6,10}\b/i', '[hidden]', $v);
    return dbxc_show($v, $date);
}

/**
 * The cells to show for a copy: [{cell, side, base, original, copy, both, text_date}], passport numbers hidden
 * (dbxc_private()), date cells as 2026-12-22. side: copy (only the copy changed it) | both (changed in both, to
 * different values) | original (only the original changed it: kept). $keys = the copy-side cells (dbxc_decide() keys),
 * $origKeys = the original-only ones; at most DBXC_MAX_MERGE of each. text_date: the files ('base', 'original', 'copy')
 * where the cell is a date stored as text (dbxc_text_date()).
 */
function dbxc_cell_rows(array $keys, ?array $a, array $o, array $c, array $both, array $origKeys = []): array {
    $pcols = dbxc_passport_cols($o, $c, $a ?? []);
    $rows = [];
    $one = function (string $k, string $side) use ($a, $o, $c, $pcols): array {
        $files = ['base' => $a, 'original' => $o, 'copy' => $c];
        $row = ['cell' => $k, 'side' => $side];
        $td = [];
        foreach ($files as $name => $f) {
            if (!$f) { $row[$name] = null; continue; }
            $v = $f['cells'][$k] ?? null;
            $row[$name] = dbxc_private($k, $v, $pcols, isset($f['dates'][$k]));
            if (dbxc_text_date($v)) $td[] = $name;
        }
        $row['both'] = $side === 'both';
        $row['text_date'] = $td;
        return $row;
    };
    foreach (array_slice($keys, 0, DBXC_MAX_MERGE) as $k) $rows[] = $one($k, in_array($k, $both, true) ? 'both' : 'copy');
    foreach (array_slice($origKeys, 0, DBXC_MAX_MERGE) as $k) $rows[] = $one($k, 'original');
    return $rows;
}

/** "45 min", "2h19", "3 days": how much later one file was saved. */
function dbxc_gap(int $seconds): string {
    $m = (int)round(abs($seconds) / 60);
    if ($m < 60) return $m . ' min';
    if ($m < 48 * 60) return intdiv($m, 60) . 'h' . str_pad((string)($m % 60), 2, '0', STR_PAD_LEFT);
    return (int)round($m / 1440) . ' days';
}

/**
 * A hint for a person, from a row's detail and the copy's save time (Y-m-d H:i[:s], EAT), or null. Pure.
 * E.g. "Original is newer (saved 2h19 later) and also changed 6 cells → the copy is probably outdated".
 */
function dbxc_hint(array $d, ?string $cSaved): ?string {
    $parts = [];
    $nO = (int)($d['n_cells_original'] ?? 0);
    $copyRows = array_values(array_filter($d['cells'] ?? [], fn($x) => ($x['side'] ?? 'copy') !== 'original'));
    $onlyClears = $copyRows && count($copyRows) === (int)($d['n_cells'] ?? -1)
                  && !array_filter($copyRows, fn($x) => ($x['copy'] ?? '') !== '(empty)');
    $oT = !empty($d['original_saved']) ? strtotime($d['original_saved']) : false;
    $cT = $cSaved ? strtotime($cSaved) : false;
    if ($oT && $cT && abs($oT - $cT) >= 60) {
        $gap = dbxc_gap($oT - $cT);
        $cells = $nO . ' cell' . ($nO === 1 ? '' : 's');
        if ($oT > $cT && $nO && $onlyClears) {
            $parts[] = "Original is newer (saved $gap later) and also changed $cells → the copy is probably outdated";
        } elseif ($oT > $cT && $nO) {
            $parts[] = "Original is newer (saved $gap later) and also changed $cells → check each change of the copy against it";
        } elseif ($oT > $cT) {
            $parts[] = "Original is newer (saved $gap later)";
        } else {
            $parts[] = "Copy is newer (saved $gap later)" . ($nO ? ", but the original also changed $cells" : '');
        }
    }
    $td = 0;
    foreach ($d['cells'] ?? [] as $x) if (!empty($x['text_date'])) $td++;
    if ($td) $parts[] = '⚠ ' . $td . ' cell' . ($td === 1 ? '' : 's') . ' with a date stored as text';
    return $parts ? implode('. ', $parts) : null;
}

/**
 * Analyse a conflicted copy $c against its original $o (dbxc_entry(), null = not found) and, when $live, resolve it.
 * $siblings = names of the other files in the copy's folder (conflicted copies excluded), for a copy without original.
 * → ['outcome', 'action' => trashed|merged|renamed|null, 'o_rev', 'detail' => [...]]
 */
function dbxc_process(string $token, array $c, ?array $o, bool $live, array $siblings = []): array {
    $r = ['outcome' => 'error', 'action' => null, 'o_rev' => $o['rev'] ?? null, 'detail' => []];
    if (!$o) {
        // The copy is alone (the original was moved to old/ or deleted): it is the Calc people work on → give it
        // back the original name. Another Excel of the same program in the folder = the original was renamed: a person.
        $orig = dbxc_parse_name($c['name'])['original'] ?? '';
        if ($orig === '' || dbxc_has_sibling_calc($orig, $siblings)) {
            $r['outcome'] = 'no_original';
            return $r;
        }
        $r['outcome'] = 'lone_copy';
        $r['detail'] = ['renamed_to' => $orig];
        if ($live) {
            dbxc_rename($token, $c['path'], $c['rev'], dirname($c['path']) . '/' . $orig);
            $r['action'] = 'renamed';
        }
        return $r;
    }
    $finish = function (string $outcome, array $detail = []) use (&$r, $token, $c, $live) {
        $r['outcome'] = $outcome;
        $r['detail'] = $detail + $r['detail'];
        if ($live && DBXC_OUTCOMES[$outcome][1] && $outcome !== 'merged') {
            dbxc_trash($token, $c['path'], $c['rev']);
            $r['action'] = 'trashed';
        }
        return $r;
    };
    if ($c['hash'] !== '' && $c['hash'] === $o['hash']) return $finish('identical');

    $ext = strtolower(pathinfo($o['name'], PATHINFO_EXTENSION));
    $revs = dbxc_revisions($token, $o['path']);
    foreach ($revs as $rv) {
        if ($rv['hash'] === $c['hash'] && $rv['rev'] !== $o['rev']) return $finish('old_version', ['base_saved' => date('Y-m-d H:i', $rv['server'])]);
    }
    if (!in_array($ext, ['xlsx', 'xlsm', 'xls'], true)) return $finish('not_excel');

    $C = dbxc_cells(dbxc_current($token, $c), $ext);
    $O = dbxc_cells(dbxc_current($token, $o), $ext);
    if (dbxc_same($C, $O)) return $finish('identical');

    // C's base: of the revisions of O saved before C (a few minutes' margin, O itself included), the one closest to C.
    // Revisions Dropbox no longer serves are skipped.
    $best = null;
    $n = 0;
    foreach ($revs as $rv) {
        if ($rv['server'] === null || ($c['saved'] && $rv['server'] > $c['saved'] + 300)) continue;
        if ($n >= DBXC_MAX_REVS) break;
        if ($rv['rev'] === $o['rev']) {
            $R = $O;
        } else {
            $bytes = dbxc_bytes($token, $rv['rev']);
            if ($bytes === null) continue;
            $R = dbxc_cells($bytes, $ext);
        }
        $n++;
        if (dbxc_same($R, $C)) return $finish('old_version', ['base_saved' => date('Y-m-d H:i', $rv['server'])]);
        $d = count(dbxc_diff($R['cells'], $C['cells']));
        if ($best === null || $d < $best['d']) $best = ['d' => $d, 'cells' => $R, 'saved' => $rv['server']];
    }
    if ($best === null) {
        $keys = dbxc_diff($O['cells'], $C['cells']);
        return $finish('no_history', ['cells' => dbxc_cell_rows($keys, null, $O, $C, []), 'n_cells' => count($keys),
                                      'original_saved' => $o['saved'] ? date('Y-m-d H:i:s', $o['saved']) : null]);
    }
    $dec = dbxc_decide($best['cells'], $O, $C, $ext, $c['saved'] && $c['saved'] >= time() - DBXC_MERGE_DAYS * 86400);
    // Original-side changes only for a person (conflict): what the copy would undo if it were kept.
    $orig = $dec['outcome'] === 'conflict' ? $dec['original'] : [];
    $detail = ['base_saved' => date('Y-m-d H:i', $best['saved']), 'original_saved' => $o['saved'] ? date('Y-m-d H:i:s', $o['saved']) : null,
               'n_cells' => count($dec['keys']), 'n_cells_original' => count($orig), 'reason' => $dec['reason'],
               'cells' => dbxc_cell_rows($dec['keys'], $best['cells'], $O, $C, $dec['both'], $orig)];
    if ($dec['outcome'] !== 'merged') return $finish($dec['outcome'], $detail);
    // Not live: the merge is still built and read back (not uploaded), so the page shows what will really happen.
    $m = dbxc_merge($token, $o, $O, $C, $dec['keys'], $live);
    if (!$m['ok']) {
        $detail['n_cells_original'] = count($dec['original']);
        $detail['cells'] = dbxc_cell_rows($dec['keys'], $best['cells'], $O, $C, $dec['both'], $dec['original']);
        return $finish('conflict', ['reason' => 'rewrite', 'other_cells' => array_slice($m['other'], 0, 10)] + $detail);
    }
    $r['outcome'] = 'merged';
    $r['detail'] = $detail;
    if ($live) {
        $r['o_rev'] = $m['rev'];
        dbxc_trash($token, $c['path'], $c['rev']);
        $r['action'] = 'merged';
    }
    return $r;
}

// ── Booking: folder, request, owner ──────────────────────────────────────────

/** Top folder below CK_BASE of a path ("/001_Safari/<folder>/…"). */
function dbxc_folder(string $path): string {
    return (string)explode('/', trim(substr($path, strlen(CK_BASE)), '/'))[0];
}

/** ['request_id', 'owner_user_id', 'trip_end'] of a top folder (CK tracker row; else the seller in its tag; else the fallback). */
function dbxc_folder_info(PDO $db, string $folder): array {
    static $rows = null;
    if ($rows === null) {
        $rows = [];
        foreach (ck_tracker_rows($db) as $r) $rows[mb_strtolower($r['folder_name'])] = $r;
    }
    $row = $rows[mb_strtolower($folder)] ?? null;
    if ($row) {
        $o = ck_owners_resolve($db, $row);
        return ['request_id' => $row['reqs'] ? min(array_map(fn($q) => (int)$q['id'], $row['reqs'])) : null,
                'owner_user_id' => $o['ck_owner']['user_id'] ?? null, 'trip_end' => $row['end_date'] ?: null];
    }
    $u = null;
    foreach (ck_seller_names($folder) as $n) if ($u = ck_seller_user($db, $n)) break;
    $u = $u ?: ck_user_find($db, CK_OWNER_FALLBACK);
    return ['request_id' => null, 'owner_user_id' => $u ? (int)$u['id'] : null, 'trip_end' => parse_folder_dates($folder)['end_date']];
}

/** Copies of trips that ended before this date are ignored. */
function dbxc_past_date(): string {
    return date('Y-m-d', strtotime('-' . DBXC_PAST_DAYS . ' days'));
}

// ── Run ──────────────────────────────────────────────────────────────────────

/**
 * Find and process the conflicted copies. $opt: live (default DBX_CONFLICTS_LIVE), budget (seconds, default 240),
 * notify (memos + mails once nothing is left to check; default = live). Copies are checked again when C or O
 * changed, when a planned action can now be done (live), or after an error (once a day). Copies gone since the
 * last run are marked gone (someone fixed them). Copies of past trips (dbxc_past_date()) are skipped and their
 * rows deleted. → summary.
 */
function dbxc_run(PDO $db, array $opt = []): array {
    dbxc_schema($db);
    $live   = $opt['live'] ?? dbxc_live();
    $notify = $opt['notify'] ?? $live;
    $until  = time() + (int)($opt['budget'] ?? 240);
    $now    = date('Y-m-d H:i:s');
    $past   = dbxc_past_date();
    $sum    = ['live' => $live, 'conflicts' => 0, 'checked' => 0, 'left' => 0, 'gone' => 0, 'past' => 0, 'outcomes' => [], 'errors' => [], 'notified' => null];
    if (!$db->query("SELECT GET_LOCK('dbxc_run', 0)")->fetchColumn()) return ['ok' => false, 'msg' => 'Another run is in progress.'] + $sum;
    try {
        @ini_set('memory_limit', '512M');
        dbxc_keepalive($db);
        $db->prepare("DELETE FROM dbx_conflicts WHERE trip_end < ?")->execute([$past]);
        $rows = [];
        foreach ($db->query("SELECT * FROM dbx_conflicts")->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[$r['file_id']] = $r;
        // Folders to list: those the search finds now + those of the copies still open (to see the ones fixed by hand).
        $token = dropbox_get_access_token();
        $dirs = dbxc_search_dirs($token);
        foreach ($rows as $r) if ($r['status'] === 'open') $dirs[dirname($r['path'])] = true;
        $files = dbxc_list_dirs($token, array_keys($dirs));
        $found = [];
        $names = [];   // dir (lower) => names of its files that are not conflicted copies
        foreach ($files as $lower => $f) {
            if (!dbxc_parse_name($f['name'])) $names[dirname($lower)][] = $f['name'];
        }
        foreach ($files as $lower => $f) {
            $p = dbxc_parse_name($f['name']);
            if (!$p || $f['id'] === '' || dbxc_skip_path($lower)) continue;
            $info = dbxc_folder_info($db, dbxc_folder($f['path']));
            if ($info['trip_end'] && $info['trip_end'] < $past) { $sum['past']++; continue; }
            $oLower = mb_strtolower(dirname($f['path']) . '/' . $p['original']);
            $found[$f['id']] = ['c' => $f, 'o' => $files[$oLower] ?? null, 'o_lower' => $oLower, 'info' => $info,
                                'siblings' => $names[dirname($lower)] ?? []];
        }
        $sum['conflicts'] = count($found);

        $gone = $db->prepare("UPDATE dbx_conflicts SET status = 'gone', resolved_at = ? WHERE id = ?");
        foreach ($rows as $h => $r) {
            if ($r['status'] === 'open' && !isset($found[$h])) { $gone->execute([$now, $r['id']]); $sum['gone']++; }
        }
        $seen = $db->prepare("UPDATE dbx_conflicts SET last_seen_at = ? WHERE id = ?");
        $pending = [];
        foreach ($found as $h => $x) {
            $r = $rows[$h] ?? null;
            if ($r) $seen->execute([$now, $r['id']]);
            $due = !$r || $r['status'] !== 'open' || $r['c_rev'] !== $x['c']['rev'] || $r['o_rev'] !== ($x['o']['rev'] ?? null)
                || ($live && DBXC_OUTCOMES[$r['outcome']][1] && $r['action'] === null)
                || ($r['outcome'] === 'error' && substr($r['checked_at'], 0, 10) < date('Y-m-d'))
                || in_array($r['outcome'], ['no_original', 'lone_copy'], true);   // cheap (no download): the folder may have changed
            if ($due) $pending[$h] = $x;
        }
        uasort($pending, fn($a, $b) => [$a['c']['path'], $a['c']['saved']] <=> [$b['c']['path'], $b['c']['saved']]);

        $save = $db->prepare("INSERT INTO dbx_conflicts (file_id, path, original_path, folder, request_id, owner_user_id, trip_end, c_rev, o_rev,
                                  c_saved_at, outcome, status, action, detail, first_seen_at, last_seen_at, checked_at, resolved_at)
                              VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                              ON DUPLICATE KEY UPDATE mailed_at = IF(status = 'open', mailed_at, NULL), path = VALUES(path), original_path = VALUES(original_path), folder = VALUES(folder),
                                  request_id = VALUES(request_id), owner_user_id = VALUES(owner_user_id), trip_end = VALUES(trip_end),
                                  c_rev = VALUES(c_rev), o_rev = VALUES(o_rev), c_saved_at = VALUES(c_saved_at), outcome = VALUES(outcome),
                                  status = VALUES(status), action = VALUES(action), detail = VALUES(detail), last_seen_at = VALUES(last_seen_at),
                                  checked_at = VALUES(checked_at), resolved_at = VALUES(resolved_at)");
        // (mailed_at first: MySQL applies the assignments in order, so it still sees the old status — a copy that
        //  comes back after being resolved is mailed again.)
        $merged = [];   // originals rewritten in this run: their other copies wait for the next run (fresh rev)
        foreach ($pending as $h => $x) {
            $c = $x['c'];
            $o = $x['o'];
            // (a copy renamed to the original name in this run: the other copies of that file are compared with it next run)
            if (time() >= $until || isset($merged[$o['lower'] ?? $x['o_lower']])) { $sum['left']++; continue; }
            try {
                $res = dbxc_process($token, $c, $o, $live, $x['siblings']);
            } catch (Throwable $e) {
                $res = ['outcome' => 'error', 'action' => null, 'o_rev' => $o['rev'] ?? null, 'detail' => ['error' => mb_substr($e->getMessage(), 0, 500)]];
                $sum['errors'][] = $c['path'] . ': ' . $e->getMessage();
            }
            if ($res['action'] === 'merged') $merged[$o['lower']] = true;
            if ($res['action'] === 'renamed') $merged[$x['o_lower']] = true;
            $folder = dbxc_folder($c['path']);
            $info = $x['info'];
            $done = $res['action'] !== null;
            $save->execute([$h, $c['path'], dirname($c['path']) . '/' . (dbxc_parse_name($c['name'])['original'] ?? ''), $folder,
                            $info['request_id'], $info['owner_user_id'], $info['trip_end'], $c['rev'], $res['o_rev'],
                            $c['saved'] ? date('Y-m-d H:i:s', $c['saved']) : null, $res['outcome'], $done ? 'resolved' : 'open', $res['action'],
                            json_encode($res['detail'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                            $rows[$h]['first_seen_at'] ?? $now, $now, $now, $done ? $now : null]);
            $sum['checked']++;
            $sum['outcomes'][$res['outcome']] = ($sum['outcomes'][$res['outcome']] ?? 0) + 1;
            if ($done && $info['request_id']) {
                if ($res['action'] === 'renamed') {
                    timeline_log((int)$info['request_id'], 'calc_update', 'Conflicted copy renamed to ' . $res['detail']['renamed_to'],
                        ['body' => 'The original was no longer in the folder (moved to old/ or deleted): the copy "' . $c['name']
                                   . '" was the only version left and got the original name back.']);
                } else {
                    timeline_log((int)$info['request_id'], 'calc_update', $res['action'] === 'merged'
                        ? 'Conflicted copy merged into ' . basename($o['path']) : 'Conflicted copy removed: ' . $c['name'],
                        ['body' => $res['action'] === 'merged'
                            ? 'Cells copied from the conflicted copy: ' . implode(', ', array_column($res['detail']['cells'], 'cell'))
                            : DBXC_OUTCOMES[$res['outcome']][0] . '. The copy is in the Dropbox trash (Deleted files).']);
                }
            }
        }
        if ($sum['left'] === 0 && $notify) $sum['notified'] = dbxc_notify($db);
        $sum['ok'] = true;
        $sum['done'] = $sum['left'] === 0;
        dbxc_meta_set($db, 'last_run', json_encode(['at' => $now] + $sum, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $sum;
    } finally {
        $db->query("SELECT RELEASE_LOCK('dbxc_run')");
    }
}

/**
 * Nightly entry point (ck_cron.php every 30 min, or conflicts_cron.php): inside DBXC_NIGHT_FROM–DBXC_NIGHT_TO EAT, until the day's
 * run is complete (each call continues where the last one stopped).
 */
function dbxc_nightly(PDO $db): string {
    dbxc_schema($db);
    $h = (int)date('G');
    if ($h < DBXC_NIGHT_FROM || $h >= DBXC_NIGHT_TO) return 'outside the night window (' . DBXC_NIGHT_FROM . ':00–' . DBXC_NIGHT_TO . ':00 EAT)';
    if (dbxc_meta($db, 'last_done') === date('Y-m-d')) return 'already done today';
    $s = dbxc_run($db);
    if (empty($s['ok'])) return $s['msg'];
    if ($s['done']) dbxc_meta_set($db, 'last_done', date('Y-m-d'));
    $o = [];
    foreach ($s['outcomes'] as $k => $n) $o[] = "$k $n";
    return ($s['live'] ? 'live' : 'dry run') . ": {$s['conflicts']} conflicted copies, {$s['checked']} checked (" . implode(', ', $o) . ")"
         . ", {$s['gone']} gone, {$s['left']} left" . ($s['errors'] ? ', ' . count($s['errors']) . ' errors' : '');
}

// ── Owners: memos + mail ─────────────────────────────────────────────────────

/** Dropbox web link of a folder. */
function dbxc_dropbox_url(string $path): string {
    return 'https://www.dropbox.com/home' . implode('/', array_map('rawurlencode', explode('/', $path)));
}

/** Open copies the owners must fix (trips not ended long ago), grouped [owner_user_id][folder] => rows. */
function dbxc_open_by_owner(PDO $db): array {
    $st = $db->prepare("SELECT * FROM dbx_conflicts WHERE status = 'open' AND outcome NOT IN ('identical','old_version','already_in','merged','lone_copy')
                          AND (trip_end IS NULL OR trip_end >= ?) ORDER BY folder, path");
    $st->execute([dbxc_past_date()]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $uid = (int)($r['owner_user_id'] ?: (ck_user_find($db, CK_OWNER_FALLBACK)['id'] ?? 0));
        if ($uid) $out[$uid][$r['folder']][] = $r;
    }
    return $out;
}

/** What to do with one copy, in plain words (memo and mail). */
function dbxc_explain(array $r): array {
    $d = json_decode((string)$r['detail'], true) ?: [];
    $why = DBXC_OUTCOMES[$r['outcome']][0];
    if ($r['outcome'] === 'conflict' && !empty($d['reason'])) $why .= ' (' . DBXC_REASONS[$d['reason']] . ')';
    if ($r['outcome'] === 'error' && !empty($d['error'])) $why .= ': ' . $d['error'];
    $cells = [];
    $orig = [];
    foreach ($d['cells'] ?? [] as $x) {
        $flag = !empty($x['text_date']) ? '  ⚠ date stored as text' : '';
        if (($x['side'] ?? '') === 'original') {
            $orig[] = $x['cell'] . ' — original: ' . $x['original'] . ' / copy: ' . $x['copy'] . $flag;
            continue;
        }
        $cells[] = $x['cell'] . ' — original: ' . $x['original'] . ' / copy: ' . $x['copy'] . ($x['both'] ? '  ← changed in both' : '') . $flag;
    }
    if (($d['n_cells'] ?? 0) > count($cells)) $cells[] = '… ' . ($d['n_cells'] - count($cells)) . ' more cells';
    if ($orig) {
        $nO = (int)($d['n_cells_original'] ?? count($orig));
        $cells[] = 'Changed only in the original (kept): ' . $nO . ' cell' . ($nO === 1 ? '' : 's');
        foreach ($orig as $line) $cells[] = '  ' . $line;
        if ($nO > count($orig)) $cells[] = '  … ' . ($nO - count($orig)) . ' more cells';
    }
    $hint = dbxc_hint($d, $r['c_saved_at'] ?? null);
    if ($hint) $why .= '. ' . $hint;
    return ['why' => $why, 'cells' => $cells];
}

/** Memo body (HTML) of one booking's copies. */
function dbxc_memo_html(string $folder, array $list): string {
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $html = '<p>Dropbox kept two versions of these files (Excel open on two PCs). Open the original and the conflicted copy, '
          . 'copy into the original what is only in the copy, save it and delete the copy. This memo closes by itself the night after.</p>';
    foreach ($list as $r) {
        $x = dbxc_explain($r);
        $html .= '<p><b>' . $e(basename($r['path'])) . '</b><br>' . $e($x['why']) . '</p>';
        if ($x['cells']) $html .= '<p>' . implode('<br>', array_map($e, $x['cells'])) . '</p>';
    }
    $html .= '<p><a href="' . $e(dbxc_dropbox_url(CK_BASE . '/' . $folder)) . '">Open the folder in Dropbox</a> · <a href="' . DBXC_PAGE_URL . '">Conflicted copies in the Hub</a></p>';
    return $html;
}

/**
 * Owners' memos and mails (live runs, once the night's check is complete): one memo per owner and booking
 * (ext_key dbxc:<folder hash>, rewritten each night, closed when its copies are gone) and one mail per owner
 * with the copies not mailed yet plus the ones the Hub resolved on their bookings since the last mail.
 */
function dbxc_notify(PDO $db): array {
    memo_schema($db);
    $now = date('Y-m-d H:i:s');
    $groups = dbxc_open_by_owner($db);
    $res = ['memos_open' => 0, 'memos_closed' => 0, 'mails' => 0];

    $memos = [];
    foreach ($db->query("SELECT id, user_id, ext_key FROM memos WHERE source = 'dropbox' AND ext_key LIKE 'dbxc:%'
                         AND deleted_at IS NULL AND status NOT IN ('done','archived')")->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $memos[$m['user_id'] . '|' . $m['ext_key']] = (int)$m['id'];
    }
    $upd = $db->prepare("UPDATE memos SET title = ?, body = ?, request_id = ?, updated_at = ? WHERE id = ?");
    $ins = $db->prepare("INSERT INTO memos (user_id, title, body, type, status, priority, pinned, color, due_date, reminder_at, reminder_emails,
                             reminder_sent, recur_rule, sort_order, request_id, source, ext_key, created_at, updated_at)
                         VALUES (?, ?, ?, 'todo', 'open', 'high', 0, NULL, ?, NULL, NULL, 0, 'none', 0, ?, 'dropbox', ?, ?, ?)");
    $keep = [];
    foreach ($groups as $uid => $folders) {
        foreach ($folders as $folder => $list) {
            $key = 'dbxc:' . substr(sha1(mb_strtolower($folder)), 0, 30);
            $title = 'Conflicted copies in Dropbox: ' . mb_substr($folder, 0, 180);
            $rid = $list[0]['request_id'] ? (int)$list[0]['request_id'] : null;
            $html = dbxc_memo_html($folder, $list);
            if (isset($memos[$uid . '|' . $key])) {
                $upd->execute([$title, $html, $rid, $now, $memos[$uid . '|' . $key]]);
            } else {
                $ins->execute([$uid, $title, $html, date('Y-m-d'), $rid, $key, $now, $now]);
                $memos[$uid . '|' . $key] = (int)$db->lastInsertId();
            }
            $keep[$uid . '|' . $key] = true;
            $res['memos_open']++;
        }
    }
    foreach ($memos as $k => $id) {
        if (isset($keep[$k])) continue;
        memo_close($db, $id, 'The conflicted copies are gone — closed automatically.');
        $res['memos_closed']++;
    }

    // Mail: new copies to fix + what the Hub resolved on the owner's bookings since its last mail.
    $users = ck_users($db);
    $since = dbxc_meta($db, 'last_mail') ?? date('Y-m-d H:i:s', strtotime('-1 day'));
    $st = $db->prepare("SELECT * FROM dbx_conflicts WHERE status = 'resolved' AND resolved_at >= ? AND (trip_end IS NULL OR trip_end >= ?)");
    $st->execute([$since, dbxc_past_date()]);
    $auto = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $auto[(int)$r['owner_user_id']][] = $r;
    $mark = $db->prepare("UPDATE dbx_conflicts SET mailed_at = ? WHERE id = ?");
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    foreach (array_unique(array_merge(array_keys($groups), array_keys($auto))) as $uid) {
        $new = [];
        foreach ($groups[$uid] ?? [] as $list) foreach ($list as $r) if (!$r['mailed_at']) $new[] = $r;
        $u = $users[$uid] ?? null;
        if ((!$new && empty($auto[$uid])) || !$u || !filter_var($u['email'], FILTER_VALIDATE_EMAIL)) continue;
        $first = strtok((string)($u['full_name'] ?: $u['username']), ' ');
        $html = '<p>Dear ' . $e($first) . ',</p>';
        $text = "Dear $first,\n\n";
        if ($new) {
            $html .= '<p>Dropbox kept two versions of these files (Excel open on two PCs) and the Hub could not merge them. '
                   . 'Please open the original and the conflicted copy, copy into the original what is only in the copy, save it and delete the copy. '
                   . 'You also have a memo for each booking on your Memo Board.</p>';
            $text .= "Dropbox kept two versions of these files (Excel open on two PCs) and the Hub could not merge them. Please open the original "
                   . "and the conflicted copy, copy into the original what is only in the copy, save it and delete the copy. You also have a memo "
                   . "for each booking on your Memo Board.\n";
            foreach ($new as $r) {
                $x = dbxc_explain($r);
                $html .= '<h3 style="font-size:14px;margin:16px 0 4px">' . $e($r['folder']) . '</h3><p style="margin:0"><b>' . $e(basename($r['path']))
                       . '</b> — ' . $e($x['why']) . ' · <a href="' . $e(dbxc_dropbox_url(dirname($r['path']))) . '">Dropbox</a></p>';
                if ($x['cells']) $html .= '<p style="margin:4px 0;font-size:12px;color:#444">' . implode('<br>', array_map($e, $x['cells'])) . '</p>';
                $text .= "\n" . $r['folder'] . "\n" . basename($r['path']) . ' — ' . $x['why'] . "\n" . ($x['cells'] ? implode("\n", $x['cells']) . "\n" : '');
            }
        }
        if (!empty($auto[$uid])) {
            $html .= '<p>' . ($new ? 'Resolved by the Hub, nothing to do:' : 'The Hub resolved these conflicted copies on your bookings, nothing to do:') . '</p><ul>';
            $text .= "\n" . ($new ? 'Resolved by the Hub, nothing to do:' : 'The Hub resolved these conflicted copies on your bookings, nothing to do:') . "\n";
            foreach ($auto[$uid] as $r) {
                $html .= '<li>' . $e(basename($r['path'])) . ' — ' . $e(DBXC_OUTCOMES[$r['outcome']][0]) . '</li>';
                $text .= '- ' . basename($r['path']) . ' — ' . DBXC_OUTCOMES[$r['outcome']][0] . "\n";
            }
            $html .= '</ul>';
        }
        $html .= '<p><a href="' . DBXC_PAGE_URL . '">Conflicted copies in the Hub</a></p><p>Savannah Explorers Hub</p>';
        $text .= "\nConflicted copies: " . DBXC_PAGE_URL . "\n";
        $n = count($new);
        $subject = $n ? 'Dropbox: ' . $n . ' conflicted cop' . ($n === 1 ? 'y' : 'ies') . ' to fix' : 'Dropbox: conflicted copies resolved by the Hub';
        if (send_hub_email($u['email'], $subject, '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#222;line-height:1.4">' . $html . '</div>',
                           'Savannah Explorers Hub', 'noreply@savannahexplorers.com', '', $text)) {
            foreach ($new as $r) $mark->execute([$now, $r['id']]);
            $res['mails']++;
        }
    }
    dbxc_meta_set($db, 'last_mail', $now);
    return $res;
}

// ── Report (page + Agent API) ────────────────────────────────────────────────

/** Public shape of a dbx_conflicts row. */
function dbxc_row_out(array $r, array $users): array {
    $d = json_decode((string)$r['detail'], true) ?: [];
    $u = $users[(int)$r['owner_user_id']] ?? null;
    return [
        'id' => (int)$r['id'], 'path' => $r['path'], 'file' => basename($r['path']), 'original' => basename($r['original_path']),
        'folder' => $r['folder'], 'request_id' => $r['request_id'] ? (int)$r['request_id'] : null,
        'owner' => $u ? ($u['full_name'] ?: $u['username']) : null, 'owner_user_id' => $r['owner_user_id'] ? (int)$r['owner_user_id'] : null,
        'trip_end' => $r['trip_end'], 'saved_at' => $r['c_saved_at'], 'outcome' => $r['outcome'], 'outcome_label' => DBXC_OUTCOMES[$r['outcome']][0] ?? $r['outcome'],
        'auto' => DBXC_OUTCOMES[$r['outcome']][1] ?? false, 'status' => $r['status'], 'action' => $r['action'],
        'reason' => isset($d['reason']) ? (DBXC_REASONS[$d['reason']] ?? $d['reason']) : null, 'error' => $d['error'] ?? null,
        'base_saved' => $d['base_saved'] ?? null, 'original_saved' => $d['original_saved'] ?? null,
        'n_cells' => $d['n_cells'] ?? null, 'n_cells_original' => $d['n_cells_original'] ?? null,
        'cells' => array_map(fn($x) => $x + ['side' => !empty($x['both']) ? 'both' : 'copy', 'text_date' => []], $d['cells'] ?? []),
        'hint' => (DBXC_OUTCOMES[$r['outcome']][1] ?? false) ? null : dbxc_hint($d, $r['c_saved_at']),   // only for a person's rows
        'first_seen_at' => $r['first_seen_at'], 'checked_at' => $r['checked_at'], 'resolved_at' => $r['resolved_at'], 'mailed_at' => $r['mailed_at'],
        'dropbox_url' => dbxc_dropbox_url(dirname($r['path'])),
    ];
}

/**
 * Open copies (to fix, or planned when not live) and the ones resolved / gone in the last $days days, past trips
 * left out. $ownerId: only that owner's. → ['live', 'last_run', 'last_done', 'open' => [...], 'closed' => [...]]
 */
function dbxc_report(PDO $db, ?int $ownerId = null, int $days = 30): array {
    dbxc_schema($db);
    $users = ck_users($db);
    $w = ' AND (trip_end IS NULL OR trip_end >= ' . $db->quote(dbxc_past_date()) . ')' . ($ownerId ? ' AND owner_user_id = ' . (int)$ownerId : '');
    $open = $db->query("SELECT * FROM dbx_conflicts WHERE status = 'open'$w ORDER BY folder, path")->fetchAll(PDO::FETCH_ASSOC);
    $st = $db->prepare("SELECT * FROM dbx_conflicts WHERE status <> 'open' AND resolved_at >= ?$w ORDER BY resolved_at DESC LIMIT 300");
    $st->execute([date('Y-m-d', strtotime("-$days days"))]);
    return [
        'live' => dbxc_live(),
        'last_run' => json_decode((string)dbxc_meta($db, 'last_run'), true),
        'last_done' => dbxc_meta($db, 'last_done'),
        'open' => array_map(fn($r) => dbxc_row_out($r, $users), $open),
        'closed' => array_map(fn($r) => dbxc_row_out($r, $users), $st->fetchAll(PDO::FETCH_ASSOC)),
    ];
}

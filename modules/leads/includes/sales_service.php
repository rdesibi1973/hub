<?php
/**
 * sales_service.php — what counts as SOLD in the sales reports (6 Dec 2026, Roberto).
 *
 * A booking can be Booked only to open its folder and hold the rooms, with no real confirmation from the client:
 * its folder is then tagged _PROVISIONAL. Those bookings are NOT sold: the reports (reports.php Sales / Travel /
 * Sales Team, PDF export, dashboard.php), the Agent API (sales_report, find_requests "provisional") and the
 * commissions (comm_report(), commission ledger) leave them out by default and show them apart.
 *
 * Provisional booking (sales_is_provisional() — sales_prov_sql() is the same rule in SQL, keep both in step):
 *   - status Booked and its own folder name (requests.practice_code) tagged _PROVISIONAL, or a GRP member without a
 *     payment tag of its own whose group parent (requests.group_folder) is tagged _PROVISIONAL;
 *   - status Provisional (set by the Hub's free rename / Back-office when a folder gets _PROVISIONAL; the Agent API
 *     update_folder_status keeps Booked), unless the folder is _CANCELLED.
 *   - (7 Dec 2026, Roberto) a booking that was _PROVISIONAL and went to _PROGRESS (or lost the tag) is still not
 *     confirmed: provisional until its folder gets a payment tag (DEPOSIT, BALANCE, BALANCE-CASH, PAID). Needs the
 *     folder history (sales_prov_history()), so sales_is_provisional() / sales_prov_sql() take the PDO: a caller
 *     without it falls back to $GLOBALS['db'], else to the folder-name rule only.
 * The folder name is the authority (folder_parser.php), not payment_status: a PROVISIONAL / PROGRESS tag clears it.
 * PROGRESS (never provisional), DEPOSIT, BALANCE, BALANCE-CASH, PAID stay sold.
 *
 * Sale date (sales_sale_date()): a booking that was provisional counts as sold on the day its folder got a payment tag
 * after its last _PROVISIONAL (from the request timeline "old\n→ new" folder bodies and the CK tracker renames, which
 * also see renames done outside the Hub; the day it left _PROVISIONAL when that rename is not logged); otherwise its
 * confirmation date. A group received in November and confirmed in March is March.
 */

/** Payment tags that make a GRP member sold whatever its group parent says. */
const SALES_PAY_TAG_RE = '/_(DEPOSIT|BALANCE[-_]CASH|BALANCE|PAID)(?=_|$)/i';

/** Folder name tagged _PROVISIONAL (the tag is never followed by _CK: ck_pipeline.php). */
function sales_name_is_prov(?string $name): bool {
    return (bool)preg_match('/_PROVISIONAL(?=_|$)/i', basename(str_replace('\\', '/', trim((string)$name))));
}

function sales_name_is_cancelled(?string $name): bool {
    return (bool)preg_match('/_CANCELL?ED(?=_|$)/i', basename(str_replace('\\', '/', trim((string)$name))));
}

/** Folder name with a payment tag (DEPOSIT, BALANCE, BALANCE-CASH, PAID). */
function sales_name_has_pay(?string $name): bool {
    return (bool)preg_match(SALES_PAY_TAG_RE, basename(str_replace('\\', '/', trim((string)$name))));
}

/** The PDO for the history rule: the one given, else the page's / Agent API's global $db, else null (name rule only). */
function sales_db(?PDO $db): ?PDO {
    if ($db) return $db;
    return (isset($GLOBALS['db']) && $GLOBALS['db'] instanceof PDO) ? $GLOBALS['db'] : null;
}

/**
 * Is this request a provisional booking? $r needs status, practice_code, group_folder (+ id for the history rule).
 * $db: for the "left _PROVISIONAL but no payment tag yet" rule (sales_prov_pending()); null → global $db.
 */
function sales_is_provisional(array $r, ?PDO $db = null): bool {
    $st  = (string)($r['status'] ?? '');
    $own = (string)($r['practice_code'] ?? '');
    if ($st === 'Provisional') return !sales_name_is_cancelled($own);
    if ($st !== 'Booked') return false;
    if (sales_name_is_prov($own)) return true;
    $grp = trim((string)($r['group_folder'] ?? ''));
    if ($grp !== '' && sales_name_is_prov($grp) && !sales_name_has_pay($own)) return true;
    $db = sales_db($db);
    return $db ? sales_prov_pending($r, sales_prov_history($db)) : false;
}

/**
 * Booked, not tagged _PROVISIONAL any more, but its folder has had no payment tag since it left _PROVISIONAL and has
 * none now (own folder, or the group parent for a GRP member without a tag of its own): still provisional.
 * $hist = sales_prov_history().
 */
function sales_prov_pending(array $r, array $hist): bool {
    $h = $hist[(int)($r['id'] ?? 0)] ?? null;
    if (!$h || $h['paid'] !== null || ($r['status'] ?? '') !== 'Booked') return false;
    $own = trim((string)($r['practice_code'] ?? ''));
    $grp = trim((string)($r['group_folder'] ?? ''));
    if (sales_name_is_cancelled($own) || sales_name_has_pay($own)) return false;
    if ($grp !== '' && (sales_name_has_pay($grp) || sales_name_is_cancelled($grp))) return false;
    return true;
}

/** Ids of the Booked requests sales_prov_pending() holds as provisional (for the SQL rule). */
function sales_prov_pending_ids(PDO $db): array {
    $hist = sales_prov_history($db);
    $ids = array_keys(array_filter($hist, fn($h) => $h['paid'] === null));
    if (!$ids) return [];
    $out = [];
    try {
        $st = $db->query("SELECT id, status, practice_code, group_folder FROM requests
                          WHERE status = 'Booked' AND id IN (" . implode(',', array_map('intval', $ids)) . ")");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (sales_prov_pending($r, $hist)) $out[] = (int)$r['id'];
    } catch (Throwable $e) { error_log('sales_prov_pending_ids: ' . $e->getMessage()); }
    return $out;
}

/**
 * SQL condition of sales_is_provisional() on table alias $a (MySQL 5.7 REGEXP, case-insensitive collation).
 * $db (null → global $db): adds the requests still provisional by their folder history (sales_prov_pending_ids()).
 */
function sales_prov_sql(string $a = 'r', ?PDO $db = null): string {
    $pc = "COALESCE($a.practice_code,'')";
    $gf = "COALESCE($a.group_folder,'')";
    $db = sales_db($db);
    $ids = $db ? sales_prov_pending_ids($db) : [];
    return "(($a.status = 'Provisional' AND $pc NOT REGEXP '_CANCELL?ED(_|$)')"
         . " OR ($a.status = 'Booked' AND ($pc REGEXP '_PROVISIONAL(_|$)'"
         . " OR ($gf REGEXP '_PROVISIONAL(_|$)' AND $pc NOT REGEXP '_(DEPOSIT|BALANCE|BALANCE-CASH|BALANCE_CASH|PAID)(_|$)')"
         . ($ids ? " OR $a.id IN (" . implode(',', $ids) . ")" : '') . ")))";
}

/** SQL condition "sold" (Booked, not provisional) — for the pages that still aggregate in SQL. */
function sales_sold_sql(string $a = 'r', ?PDO $db = null): string {
    return "($a.status = 'Booked' AND NOT " . sales_prov_sql($a, $db) . ")";
}

/**
 * Folder history of the requests that were _PROVISIONAL: [request_id => ['exit' => 'Y-m-d' last day it left
 * _PROVISIONAL, 'paid' => 'Y-m-d' first day its folder had a payment tag on or after that exit | null]].
 * Sources: timeline status_change bodies ("old name\n→ new name", invoice_service req_update_folder_status() and
 * folder_service fs_rename_record(), group renames logged on every member) and ck_events renames of /001_Safari
 * folders (scan included), matched to the requests by Dropbox id, folder name or group folder. The same rename seen
 * twice (timeline + tracker) counts once. A move to _CANCELLED is not an exit. Cached per run; $fresh re-reads
 * (after a rename in the same run).
 */
function sales_prov_history(PDO $db, bool $fresh = false): array {
    static $cache = null;
    if ($cache !== null && !$fresh) return $cache;
    $ev = [];   // rid => [[at, old, new], ...]
    $add = function (int $rid, string $at, string $old, string $new) use (&$ev) {
        if ($rid > 0 && $at !== '' && $old !== '' && $new !== '') $ev[$rid][] = [$at, $old, $new];
    };
    $tagLike = fn(string $c) => "($c LIKE '%PROVISIONAL%' OR $c LIKE '%DEPOSIT%' OR $c LIKE '%BALANCE%' OR $c LIKE '%PAID%')";
    try {
        $st = $db->query("SELECT request_id, event_at, body FROM request_timeline
                          WHERE event_type = 'status_change' AND " . $tagLike('body'));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $lines = explode("\n", str_replace("\r", '', (string)$t['body']));
            if (count($lines) < 2 || strpos($lines[1], '→') !== 0) continue;
            $add((int)$t['request_id'], (string)$t['event_at'], trim($lines[0]), trim(substr($lines[1], strlen('→'))));
        }
    } catch (Throwable $e) { error_log('sales_prov_history timeline: ' . $e->getMessage()); }
    try {
        $ce = $db->query("SELECT e.created_at, e.from_value, e.to_value, f.dropbox_id, f.folder_name
                          FROM ck_events e JOIN ck_folders f ON f.id = e.ck_folder_id
                          WHERE e.event = 'renamed' AND (e.from_value LIKE '%PROVISIONAL%' OR " . $tagLike('e.to_value') . ")")
                 ->fetchAll(PDO::FETCH_ASSOC);
        if ($ce) {
            $byId = $byName = [];
            $rq = $db->query("SELECT id, dropbox_id, practice_code, group_folder FROM requests WHERE status IN ('Booked','Provisional')");
            foreach ($rq->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (!empty($r['dropbox_id'])) $byId[(string)$r['dropbox_id']][] = (int)$r['id'];
                foreach (['practice_code', 'group_folder'] as $k) {
                    $n = strtolower(trim((string)($r[$k] ?? '')));
                    if ($n !== '') $byName[$n][] = (int)$r['id'];
                }
            }
            foreach ($ce as $e) {
                $rids = array_merge($byId[(string)$e['dropbox_id']] ?? [],
                                    $byName[strtolower((string)$e['folder_name'])] ?? [],
                                    $byName[strtolower((string)$e['to_value'])] ?? []);
                foreach (array_unique($rids) as $rid) $add($rid, (string)$e['created_at'], trim((string)$e['from_value']), trim((string)$e['to_value']));
            }
        }
    } catch (Throwable $e) { error_log('sales_prov_history ck_events: ' . $e->getMessage()); }
    return $cache = sales_prov_history_walk($ev);
}

/** sales_prov_history() on a list of renames per request: [rid => [[at, old, new], ...]] (any order). */
function sales_prov_history_walk(array $ev): array {
    $out = [];
    foreach ($ev as $rid => $list) {
        usort($list, fn($a, $b) => strcmp($a[0], $b[0]));
        $seen = [];
        $exit = $paid = null;
        foreach ($list as [$at, $old, $new]) {
            $key = mb_strtolower(basename(str_replace('\\', '/', $old)) . '|' . basename(str_replace('\\', '/', $new)));
            if (isset($seen[$key])) continue;   // the same rename from the other source
            $seen[$key] = true;
            $d = substr($at, 0, 10);
            if (sales_name_is_prov($old) && !sales_name_is_prov($new) && !sales_name_is_cancelled($new)) {
                $exit = $d;
                $paid = sales_name_has_pay($new) ? $d : null;
            } elseif ($exit !== null && $paid === null && !sales_name_is_prov($new) && sales_name_has_pay($new)) {
                $paid = $d;
            }
        }
        if ($exit !== null) $out[(int)$rid] = ['exit' => $exit, 'paid' => $paid];
    }
    return $out;
}

/**
 * Sale date of a row of sales_rows(): for a booking that was provisional, the day its folder got a payment tag after
 * its last _PROVISIONAL (else the day it left _PROVISIONAL), when later than the confirmation; else confirmation date.
 */
function sales_sale_date(array $r, array $hist): ?string {
    $conf = !empty($r['confirmation_date']) ? substr((string)$r['confirmation_date'], 0, 10) : null;
    if (!empty($r['provisional'])) return $conf;
    $h = $hist[(int)$r['id']] ?? null;
    if ($h === null) return $conf;
    $sold = $h['paid'] ?? $h['exit'];
    return ($conf === null || $sold > $conf) ? $sold : $conf;
}

/**
 * Every Booked / Provisional request that is not STAFF (the reports' universe), with agency name / type and the
 * computed 'provisional' (bool), 'sale_date' (Y-m-d|null), 'net' (savannah | promoservice | lamprati | elena | '':
 * agencies.type, agencies only). Status Provisional rows with a cancelled folder are left out.
 */
function sales_rows(PDO $db): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $st = $db->query("SELECT r.id, r.agent_id, r.status, r.value_usd, r.pax, r.confirmation_date, r.start_date, r.date_received,
                             r.channel, r.agency_id, r.practice_code, r.group_folder, r.customer_name, r.destination,
                             a.nome AS agency_name, a.type AS agency_type
                      FROM requests r LEFT JOIN agencies a ON a.id = r.agency_id
                      WHERE r.status IN ('Booked','Provisional')
                        AND (r.practice_code NOT LIKE '%-STAFF%' OR r.practice_code IS NULL)");
    $hist = sales_prov_history($db);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r['provisional'] = sales_is_provisional($r, $db);
        if ($r['status'] !== 'Booked' && !$r['provisional']) continue;
        $r['sale_date'] = sales_sale_date($r, $hist);
        $r['left_provisional'] = !$r['provisional'] && isset($hist[(int)$r['id']]) ? $r['sale_date'] : null;
        $r['net'] = ($r['channel'] ?? '') === 'agency' ? (string)($r['agency_type'] ?? '') : '';
        $rows[] = $r;
    }
    return $cache = $rows;
}

/**
 * Rows of one period: ['sold' => [...], 'prov' => [...]].
 * $basis 'sale' = sold by sale date, provisional by confirmation date; 'travel' = both by start date.
 * $includeProv: the provisional rows also count as sold ('prov' still lists them, to show "of which provisional").
 * $who: null = every request, else a callback(row) → bool (seller filter).
 */
function sales_period(PDO $db, string $from, string $to, string $basis = 'sale', bool $includeProv = false, ?callable $who = null): array {
    $out = ['sold' => [], 'prov' => []];
    foreach (sales_rows($db) as $r) {
        if ($who && !$who($r)) continue;
        $d = $basis === 'travel' ? (!empty($r['start_date']) ? substr((string)$r['start_date'], 0, 10) : null)
                                 : ($r['provisional'] ? (!empty($r['confirmation_date']) ? substr((string)$r['confirmation_date'], 0, 10) : null) : $r['sale_date']);
        if ($d === null || $d < $from || $d > $to) continue;
        if ($r['provisional']) {
            $out['prov'][] = $r;
            if ($includeProv) $out['sold'][] = $r;
        } else {
            $out['sold'][] = $r;
        }
    }
    return $out;
}

/** Count / USD / pax of a list of rows. */
function sales_sum(array $rows): array {
    $t = ['n' => 0, 'sales' => 0.0, 'pax' => 0];
    foreach ($rows as $r) { $t['n']++; $t['sales'] += (float)($r['value_usd'] ?? 0); $t['pax'] += (int)($r['pax'] ?? 0); }
    return $t;
}

/**
 * Channel and network tallies of a list of rows (Sales report "Sales by network / channel", Agent API sales_report):
 * [channels, networks], each value {n, sales, pax}. channels: agency, direct, sb, '' (not classified),
 * direct_all (direct + SB: SB counts as direct). networks: savannah (direct clients, SB, agencies without a type
 * or of type savannah) with sav_direct / sav_agency, promoservice, lamprati, elena (agencies.type).
 */
function sales_tally(array $rows): array {
    $blank = ['n' => 0, 'sales' => 0.0, 'pax' => 0];
    $add = function (array &$t, array $r) { $t['n']++; $t['sales'] += (float)($r['value_usd'] ?? 0); $t['pax'] += (int)($r['pax'] ?? 0); };
    $ch  = ['agency' => $blank, 'direct' => $blank, 'sb' => $blank, '' => $blank];
    $net = ['savannah' => $blank, 'sav_direct' => $blank, 'sav_agency' => $blank, 'promoservice' => $blank, 'lamprati' => $blank, 'elena' => $blank];
    foreach ($rows as $r) {
        $c = (string)($r['channel'] ?? '');
        $add($ch[isset($ch[$c]) ? $c : ''], $r);
        if ($c === 'agency' && in_array($r['net'] ?? '', ['promoservice', 'lamprati', 'elena'], true)) {
            $add($net[$r['net']], $r);
        } else {
            $add($net['savannah'], $r);
            $add($net[$c === 'agency' ? 'sav_agency' : 'sav_direct'], $r);
        }
    }
    $ch['direct_all'] = ['n'     => $ch['direct']['n'] + $ch['sb']['n'],
                         'sales' => $ch['direct']['sales'] + $ch['sb']['sales'],
                         'pax'   => $ch['direct']['pax'] + $ch['sb']['pax']];
    return [$ch, $net];
}

/**
 * Sales of a period for the Agent API (sales_report), same rule as reports.php.
 * $opt: from / to (Y-m-d, default 1 Jan → today), basis sale (sale date) | travel (start date),
 *       include_provisional (bool), agent_id (int), agency_id (int).
 * Returns totals {sold, provisional}, by_seller[], by_network{}, by_channel{}, by_agency[] (each with sold + provisional),
 * provisional[] (the bookings left out), moved[] (sold on the day they left _PROVISIONAL, not on their confirmation).
 */
function sales_report(PDO $db, array $opt): array {
    $from  = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($opt['from'] ?? '')) ? $opt['from'] : date('Y') . '-01-01';
    $to    = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($opt['to'] ?? '')) ? $opt['to'] : date('Y-m-d');
    $basis = ($opt['basis'] ?? 'sale') === 'travel' ? 'travel' : 'sale';
    $inc   = !empty($opt['include_provisional']);
    $aid   = (int)($opt['agent_id'] ?? 0);
    $agy   = (int)($opt['agency_id'] ?? 0);
    $who   = ($aid || $agy) ? function ($r) use ($aid, $agy) {
        return (!$aid || (int)$r['agent_id'] === $aid) && (!$agy || ((int)$r['agency_id'] === $agy && ($r['channel'] ?? '') === 'agency'));
    } : null;
    $per = sales_period($db, $from, $to, $basis, $inc, $who);
    $r2  = fn($t) => ['n' => $t['n'], 'sales' => round($t['sales'], 2), 'pax' => $t['pax']];
    $both = function (array $sold, array $prov) use ($r2) { return ['sold' => $r2(sales_sum($sold)), 'provisional' => $r2(sales_sum($prov))]; };

    $agents = [];
    foreach ($db->query("SELECT id, name FROM agents")->fetchAll(PDO::FETCH_ASSOC) as $a) $agents[(int)$a['id']] = $a['name'];
    $bySeller = [];
    $sg = sales_group($per['sold'], fn($r) => (int)$r['agent_id']);
    $pg = sales_group($per['prov'], fn($r) => (int)$r['agent_id']);
    foreach (array_unique(array_merge(array_keys($sg), array_keys($pg))) as $k) {
        $bySeller[] = ['agent_id' => $k ?: null, 'agent' => $k ? ($agents[$k] ?? '#' . $k) : 'Unassigned'] + $both($sg[$k] ?? [], $pg[$k] ?? []);
    }
    usort($bySeller, fn($a, $b) => $b['sold']['sales'] <=> $a['sold']['sales']);

    [$ch, $net]   = sales_tally($per['sold']);
    [$pch, $pnet] = sales_tally($per['prov']);
    $byNet = $byCh = [];
    foreach ($net as $k => $t) $byNet[$k] = ['sold' => $r2($t), 'provisional' => $r2($pnet[$k])];
    foreach (['agency' => 'agency', 'direct' => 'direct_all', 'sb' => 'sb', 'not_classified' => ''] as $k => $src) {
        $byCh[$k] = ['sold' => $r2($ch[$src]), 'provisional' => $r2($pch[$src])];
    }

    $isAg = fn($r) => ($r['channel'] ?? '') === 'agency';
    $ag  = sales_group(array_filter($per['sold'], $isAg), fn($r) => (int)$r['agency_id']);
    $agp = sales_group(array_filter($per['prov'], $isAg), fn($r) => (int)$r['agency_id']);
    $byAgency = [];
    foreach (array_unique(array_merge(array_keys($ag), array_keys($agp))) as $k) {
        $any = ($ag[$k] ?? $agp[$k])[0];
        $byAgency[] = ['agency_id' => $k ?: null, 'agency' => $any['agency_name'], 'network' => $any['net'] ?: 'savannah'] + $both($ag[$k] ?? [], $agp[$k] ?? []);
    }
    usort($byAgency, fn($a, $b) => [$b['sold']['sales'], $b['provisional']['sales']] <=> [$a['sold']['sales'], $a['provisional']['sales']]);

    $brief = fn($r) => ['request_id' => (int)$r['id'], 'folder' => $r['practice_code'], 'customer' => $r['customer_name'],
                        'agency' => $r['agency_name'], 'agent' => $r['agent_id'] ? ($agents[(int)$r['agent_id']] ?? null) : null,
                        'status' => $r['status'], 'value_usd' => $r['value_usd'] !== null ? (float)$r['value_usd'] : null,
                        'pax' => $r['pax'] !== null ? (int)$r['pax'] : null, 'confirmation_date' => $r['confirmation_date'],
                        'start_date' => $r['start_date']];
    $moved = [];
    if ($basis === 'sale') {
        foreach ($per['sold'] as $r) {
            if (!empty($r['left_provisional']) && $r['sale_date'] !== substr((string)$r['confirmation_date'], 0, 10)) {
                $moved[] = $brief($r) + ['left_provisional' => $r['left_provisional'], 'sale_date' => $r['sale_date']];
            }
        }
    }
    return ['from' => $from, 'to' => $to, 'basis' => $basis, 'include_provisional' => $inc,
            'rule' => 'Provisional = Booked with folder _PROVISIONAL (or status Provisional), or left _PROVISIONAL with no payment tag since '
                    . '(e.g. _PROGRESS): not sold unless include_provisional. '
                    . ($basis === 'sale' ? 'Sold by sale date: the day the folder got DEPOSIT / BALANCE / PAID after _PROVISIONAL, else confirmation date; provisional by confirmation date.'
                                         : 'By start date.'),
            'totals' => $both($per['sold'], $per['prov']),
            'by_seller' => $bySeller, 'by_network' => $byNet, 'by_channel' => $byCh, 'by_agency' => $byAgency,
            'provisional' => array_map($brief, $per['prov']), 'moved' => $moved];
}

/** Rows grouped by a key callback: [key => rows]. */
function sales_group(array $rows, callable $key): array {
    $g = [];
    foreach ($rows as $r) $g[$key($r)][] = $r;
    return $g;
}

/** The "Include provisional" switch of the report pages: ?prov=1. */
function sales_include_prov_param(): bool {
    return (string)($_GET['prov'] ?? '') === '1';
}

/**
 * Bookings born provisional, still _PROGRESS, with no payment received (Roberto, 6 Dec 2026: three 54Traveler groups
 * went _PROGRESS → _DEPOSIT on 3 Dec with no deposit invoice). When the booking team moves such a folder out of
 * _PROGRESS, the Back-office proposes _PROVISIONAL instead of a payment tag (proposal only, nothing is refused).
 * Those 54Traveler folders had been confirmed straight into _PROGRESS, so two cases:
 *   - born provisional (its timeline or the CK tracker renames of its folder show _PROVISIONAL) and nothing paid →
 *     the Back-office preselects Provisional;
 *   - not born provisional but no invoice at all → a warning only (an unpaid deposit invoice + _DEPOSIT is normal).
 * $rows: requests rows with id, practice_code, group_folder, dropbox_id (optional). The tag is read on the folder that
 * carries it (group parent for a GRP member); invoices not cancelled / void, for a GRP every member's.
 * → [request_id => ['born_provisional' => bool, 'invoices' => n, 'paid' => 0.0, 'text' => why]]. Never throws (optional hint).
 */
function sales_prov_hints(PDO $db, array $rows): array {
    $cand = [];
    foreach ($rows as $r) {
        $grp = trim((string)($r['group_folder'] ?? ''));
        $tagFolder = $grp !== '' ? $grp : trim((string)($r['practice_code'] ?? ''));
        if ($tagFolder !== '' && preg_match('/_PROGRESS(?=_|$)/i', basename($tagFolder))) $cand[(int)$r['id']] = $r + ['_tag_folder' => $tagFolder];
    }
    if (!$cand) return [];
    $out = [];
    try {
        $ids = array_keys($cand);
        $in  = implode(',', array_fill(0, count($ids), '?'));
        // 1. Born provisional: timeline folder bodies, then CK tracker renames of the same folder (by Dropbox id or name).
        $was = [];
        $st = $db->prepare("SELECT DISTINCT request_id FROM request_timeline
                            WHERE request_id IN ($in) AND event_type = 'status_change' AND body LIKE '%PROVISIONAL%'");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) $was[(int)$rid] = true;
        $rest = array_diff_key($cand, $was);
        if ($rest) {
            $dbx = $names = [];
            foreach ($rest as $rid => $r) {
                if (!empty($r['dropbox_id'])) $dbx[(string)$r['dropbox_id']][] = $rid;
                $names[mb_strtolower($r['_tag_folder'])][] = $rid;
            }
            $ev = $db->query("SELECT f.dropbox_id, f.folder_name, e.to_value FROM ck_events e JOIN ck_folders f ON f.id = e.ck_folder_id
                              WHERE e.event = 'renamed' AND (e.from_value LIKE '%PROVISIONAL%' OR e.to_value LIKE '%PROVISIONAL%')");
            foreach ($ev->fetchAll(PDO::FETCH_ASSOC) as $e) {
                foreach (array_merge($dbx[(string)$e['dropbox_id']] ?? [], $names[mb_strtolower((string)$e['folder_name'])] ?? []) as $rid) $was[$rid] = true;
            }
        }
        // 2. Payments on the invoices: own, and for a group every member's (the folder tag is shared).
        $groups = array_values(array_unique(array_filter(array_map(fn($r) => trim((string)($r['group_folder'] ?? '')), $cand))));
        $sql = "SELECT r.id, COALESCE(r.group_folder, '') AS g, COUNT(i.id) AS n, COALESCE(SUM(i.amount_paid), 0) AS paid
                FROM requests r LEFT JOIN invoices i ON i.request_id = r.id AND i.status NOT IN ('Cancelled','Void')
                WHERE r.id IN ($in)"
             . ($groups ? " OR r.group_folder IN (" . implode(',', array_fill(0, count($groups), '?')) . ")" : '')
             . " GROUP BY r.id, r.group_folder";
        $st = $db->prepare($sql);
        $st->execute(array_merge($ids, $groups));
        $byReq = $byGrp = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $v = ['n' => (int)$p['n'], 'paid' => (float)$p['paid']];
            $byReq[(int)$p['id']] = $v;
            if ($p['g'] !== '') {
                $k = mb_strtolower($p['g']);
                $byGrp[$k] = ['n' => ($byGrp[$k]['n'] ?? 0) + $v['n'], 'paid' => ($byGrp[$k]['paid'] ?? 0) + $v['paid']];
            }
        }
        foreach ($ids as $rid) {
            $g = trim((string)($cand[$rid]['group_folder'] ?? ''));
            $p = $g !== '' ? ($byGrp[mb_strtolower($g)] ?? ['n' => 0, 'paid' => 0.0]) : ($byReq[$rid] ?? ['n' => 0, 'paid' => 0.0]);
            $born = !empty($was[$rid]);
            // Born provisional: nothing paid. Otherwise only with no invoice at all (a _DEPOSIT tag with an unpaid
            // deposit invoice is normal: deposit asked, not received yet).
            if ($p['paid'] >= 0.5 || (!$born && $p['n'] > 0)) continue;
            $out[$rid] = ['born_provisional' => $born, 'invoices' => $p['n'], 'paid' => round($p['paid'], 2),
                          'text' => ($born ? 'Born provisional (folder was _PROVISIONAL) and ' : 'Still _PROGRESS and ')
                                  . ($p['n'] ? 'nothing paid on its invoice' . ($p['n'] > 1 ? 's' : '') : 'no invoice yet')
                                  . ': if the client has not confirmed, set _PROVISIONAL instead of a payment tag (a provisional booking is not sold).'];
        }
    } catch (Throwable $e) { error_log('sales_prov_hints: ' . $e->getMessage()); return []; }
    return $out;
}

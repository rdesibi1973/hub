<?php
require_once 'config.php';
requireLogin();
$pageTitle = 'Reports';
$db = db();

// ── Parameters ───────────────────────────────────────────────────
$mode          = $_GET['mode']          ?? 'monthly';   // monthly | global | range
$report_type   = $_GET['rtype']         ?? 'sales';     // sales | travel
// Travel period only makes sense month by month
if ($report_type === 'travel' && !in_array($mode, ['monthly','range'])) $mode = 'monthly';
$year          = (int)($_GET['year']    ?? date('Y'));
$month         = (int)($_GET['month']   ?? date('n'));
$range_from    = $_GET['from']          ?? date('Y-01-01');
$range_to      = $_GET['to']            ?? date('Y-m-d');
$agent_filter  = (int)($_GET['agent']   ?? 0);
$sort          = $_GET['sort']          ?? 'total';
$dir           = $_GET['dir']           ?? 'desc';

// ── Access model ──────────────────────────────────────────────────
// Admin/manager: full Reports (sales/travel/team, any agent).
// Restricted sellers: ONLY their own Sales Team card, locked to self.
$isRestricted = isLeadsRestricted();
$myAgentId    = 0;
if ($isRestricted) {
    $st = $db->prepare("SELECT agent_id FROM users WHERE id = ?");
    $st->execute([current_user()['id']]);
    $myAgentId = (int)($st->fetchColumn() ?: 0);
    // A seller with no linked agent has nothing to show here.
    if ($myAgentId <= 0) { header('Location: requests.php'); exit; }
    $report_type  = 'team';       // force the team view
    $agent_filter = $myAgentId;   // locked to their own agent
}

// ── Available years — merge live + history ────────────────────────
$live_years = $db->query("SELECT DISTINCT YEAR(date_received) y FROM requests ORDER BY y DESC")
                 ->fetchAll(PDO::FETCH_COLUMN);
$hist_years = $db->query("SELECT DISTINCT YEAR(date_received) y FROM requests_import ORDER BY y DESC")
                 ->fetchAll(PDO::FETCH_COLUMN);

// year(int) => 'live' | 'history'  — live wins if year present in both
$all_years_map = [];
foreach ((array)$hist_years as $y) $all_years_map[(int)$y] = 'history';
foreach ((array)$live_years  as $y) $all_years_map[(int)$y] = 'live';
krsort($all_years_map);
$years = array_keys($all_years_map);
if (!$years) $years = [date('Y')];
if (!in_array($year, $years)) $year = $years[0];

$data_source = $all_years_map[$year] ?? 'live';
$is_history  = ($data_source === 'history');

// ── Sort validation — history table has no financial columns ──────
$allowed_sort = $is_history
    ? ['total','confirmed','rate','cancelled','in_progress','balance_due']
    : ['total','confirmed','rate','sales_amount','booked_pax','commission_total'];
if (!in_array($sort, $allowed_sort)) $sort = 'total';
$dir = ($dir === 'asc') ? 'asc' : 'desc';

// ── All active agents ─────────────────────────────────────────────
$all_agents = $db->query("SELECT * FROM agents WHERE active=1 ORDER BY name")->fetchAll();
$agents = $agent_filter > 0
    ? array_filter($all_agents, fn($a) => (int)$a['id'] === $agent_filter)
    : $all_agents;

// ── Request destinations (live table only) ────────────────────────
$dest_rows = $db->query("SELECT DISTINCT destination FROM requests WHERE destination IS NOT NULL ORDER BY destination")->fetchAll(PDO::FETCH_COLUMN);
$dest_list = $dest_rows ?: [];

// ── Helper: summary from LIVE table (requests) ───────────────────
// total/by_dest  → date_received  (volume of incoming requests)
// confirmed/sales/pax/commission → confirmation_date (closed deals)
// rate → confirmed in the period / received in the period (when received does not matter)
function buildSummary(PDO $db, string $from, string $to, array $agents, array $dest_list): array {
    $rows = [];
    $totals = ['agent' => 'TOTAL', 'total' => 0, 'confirmed' => 0, 'rate' => 0, 'by_dest' => [],
               'sales_amount' => 0, 'booked_pax' => 0, 'commission_total' => 0];

    foreach ($agents as $ag) {
        // Query 1: total received + destination breakdown (date_received)
        $stmt1 = $db->prepare("
            SELECT COUNT(*) AS total, destination
            FROM requests
            WHERE agent_id = ? AND date_received BETWEEN ? AND ?
              AND (practice_code NOT LIKE '%-STAFF%' OR practice_code IS NULL)
            GROUP BY destination
        ");
        $stmt1->execute([$ag['id'], $from, $to]);
        $recv_data = $stmt1->fetchAll();

        $total = 0; $by_dest = [];
        foreach ($recv_data as $d) {
            $total += (int)$d['total'];
            if ($d['destination'] !== null) {
                $key = $d['destination'];
                $by_dest[$key] = ($by_dest[$key] ?? 0) + (int)$d['total'];
            }
        }

        // Query 2: confirmed/sales/pax/commission (confirmation_date)
        $stmt2 = $db->prepare("
            SELECT COUNT(*) AS confirmed,
                   SUM(value_usd)      AS sales_amount,
                   SUM(pax)            AS booked_pax,
                   SUM(commission_usd) AS commission_total
            FROM requests
            WHERE agent_id = ? AND status = 'Booked'
              AND confirmation_date BETWEEN ? AND ?
              AND (practice_code NOT LIKE '%-STAFF%' OR practice_code IS NULL)
        ");
        $stmt2->execute([$ag['id'], $from, $to]);
        $conf_data = $stmt2->fetch();

        $confirmed        = (int)($conf_data['confirmed']        ?? 0);
        $sales_amount     = (float)($conf_data['sales_amount']   ?? 0);
        $booked_pax       = (int)($conf_data['booked_pax']       ?? 0);
        $commission_total = (float)($conf_data['commission_total'] ?? 0);

        $rate = $total > 0 ? round($confirmed / $total * 100, 1) : 0;
        $rows[] = [
            'agent_id' => $ag['id'], 'agent' => $ag['name'],
            'total' => $total, 'confirmed' => $confirmed, 'rate' => $rate,
            'by_dest' => $by_dest, 'sales_amount' => $sales_amount,
            'booked_pax' => $booked_pax, 'commission_total' => $commission_total,
        ];
        $totals['total']            += $total;
        $totals['confirmed']        += $confirmed;
        $totals['sales_amount']     += $sales_amount;
        $totals['booked_pax']       += $booked_pax;
        $totals['commission_total'] += $commission_total;
        foreach ($by_dest as $k => $v)
            $totals['by_dest'][$k] = ($totals['by_dest'][$k] ?? 0) + $v;
    }

    // Unassigned
    $stmt1 = $db->prepare("
        SELECT COUNT(*) AS total, destination
        FROM requests WHERE agent_id IS NULL AND date_received BETWEEN ? AND ?
              AND (practice_code NOT LIKE '%-STAFF%' OR practice_code IS NULL)
        GROUP BY destination
    ");
    $stmt1->execute([$from, $to]);
    $udata = $stmt1->fetchAll();
    $u_total = 0; $u_dest = [];
    foreach ($udata as $d) {
        $u_total += (int)$d['total'];
        if ($d['destination'] !== null)
            $u_dest[$d['destination']] = ($u_dest[$d['destination']] ?? 0) + (int)$d['total'];
    }

    $stmt2 = $db->prepare("
        SELECT COUNT(*) AS confirmed,
               SUM(value_usd)      AS sales_amount,
               SUM(pax)            AS booked_pax,
               SUM(commission_usd) AS commission_total
        FROM requests
        WHERE agent_id IS NULL AND status = 'Booked'
          AND confirmation_date BETWEEN ? AND ?
              AND (practice_code NOT LIKE '%-STAFF%' OR practice_code IS NULL)
    ");
    $stmt2->execute([$from, $to]);
    $uconf = $stmt2->fetch();
    $u_conf  = (int)($uconf['confirmed']        ?? 0);
    $u_sales = (float)($uconf['sales_amount']   ?? 0);
    $u_pax   = (int)($uconf['booked_pax']       ?? 0);
    $u_comm  = (float)($uconf['commission_total'] ?? 0);

    if ($u_total > 0 || $u_conf > 0) {
        $rows[] = [
            'agent_id' => -1, 'agent' => 'Unassigned',
            'total' => $u_total, 'confirmed' => $u_conf,
            'rate' => $u_total > 0 ? round($u_conf / $u_total * 100, 1) : 0,
            'by_dest' => $u_dest, 'sales_amount' => $u_sales,
            'booked_pax' => $u_pax, 'commission_total' => $u_comm,
        ];
        $totals['total'] += $u_total; $totals['confirmed'] += $u_conf;
        $totals['sales_amount'] += $u_sales; $totals['booked_pax'] += $u_pax;
        $totals['commission_total'] += $u_comm;
        foreach ($u_dest as $k => $v)
            $totals['by_dest'][$k] = ($totals['by_dest'][$k] ?? 0) + $v;
    }
    $totals['rate'] = $totals['total'] > 0 ? round($totals['confirmed'] / $totals['total'] * 100, 1) : 0;
    return ['rows' => $rows, 'totals' => $totals];
}

// ── Helper: summary from HISTORY table (requests_import) ─────────
function buildSummaryHistory(PDO $db, string $from, string $to, array $agents): array {
    $rows   = [];
    $totals = ['agent' => 'TOTAL', 'total' => 0, 'confirmed' => 0, 'rate' => 0,
               'cancelled' => 0, 'in_progress' => 0, 'balance_due' => 0];

    $agentMap = [];
    foreach ($agents as $a) $agentMap[$a['id']] = $a['name'];

    foreach ($agents as $ag) {
        $stmt = $db->prepare("
            SELECT COUNT(*) AS total,
                   SUM(status IN ('Confirmed','CK','Booked')) AS confirmed,
                   SUM(status = 'Cancelled')   AS cancelled,
                   SUM(status = 'In Progress') AS in_progress,
                   SUM(status = 'Balance Due') AS balance_due
            FROM requests_import
            WHERE agent_id = ? AND date_received BETWEEN ? AND ?
        ");
        $stmt->execute([$ag['id'], $from, $to]);
        $d = $stmt->fetch();
        $total = (int)$d['total'];
        if ($total === 0) continue;
        $confirmed = (int)$d['confirmed'];
        $rows[] = [
            'agent_id' => $ag['id'], 'agent' => $ag['name'],
            'total' => $total, 'confirmed' => $confirmed,
            'rate' => round($confirmed / $total * 100, 1),
            'cancelled' => (int)$d['cancelled'],
            'in_progress' => (int)$d['in_progress'],
            'balance_due' => (int)$d['balance_due'],
        ];
        $totals['total']       += $total;
        $totals['confirmed']   += $confirmed;
        $totals['cancelled']   += (int)$d['cancelled'];
        $totals['in_progress'] += (int)$d['in_progress'];
        $totals['balance_due'] += (int)$d['balance_due'];
    }

    // Unassigned
    $stmt = $db->prepare("
        SELECT COUNT(*) AS total,
               SUM(status IN ('Confirmed','CK','Booked')) AS confirmed,
               SUM(status = 'Cancelled')   AS cancelled,
               SUM(status = 'In Progress') AS in_progress,
               SUM(status = 'Balance Due') AS balance_due
        FROM requests_import
        WHERE agent_id IS NULL AND date_received BETWEEN ? AND ?
    ");
    $stmt->execute([$from, $to]);
    $d = $stmt->fetch();
    $u_total = (int)$d['total'];
    if ($u_total > 0) {
        $u_conf = (int)$d['confirmed'];
        $rows[] = [
            'agent_id' => -1, 'agent' => 'Unassigned',
            'total' => $u_total, 'confirmed' => $u_conf,
            'rate' => round($u_conf / $u_total * 100, 1),
            'cancelled' => (int)$d['cancelled'],
            'in_progress' => (int)$d['in_progress'],
            'balance_due' => (int)$d['balance_due'],
        ];
        $totals['total']       += $u_total;
        $totals['confirmed']   += $u_conf;
        $totals['cancelled']   += (int)$d['cancelled'];
        $totals['in_progress'] += (int)$d['in_progress'];
        $totals['balance_due'] += (int)$d['balance_due'];
    }
    $totals['rate'] = $totals['total'] > 0 ? round($totals['confirmed'] / $totals['total'] * 100, 1) : 0;
    return ['rows' => $rows, 'totals' => $totals];
}

// ── Helper: sales by channel / agency (live table) ───────────────
// Same rows as the Sales Amount KPI: Booked, confirmation_date in the period, not STAFF,
// sellers = the agents of the table (active agents, or the one filtered) + unassigned.
// requests.channel: agency | direct | sb (migration 067); SB counts as direct, shown as a sub-row.
// $date_col: confirmation_date (Sales Report) or start_date (Travel Period — same trips as its table).
function buildChannelBreakdown(PDO $db, string $from, string $to, array $agents, int $agent_filter, string $date_col = 'confirmation_date'): array {
    $date_col = $date_col === 'start_date' ? 'start_date' : 'confirmation_date';
    $ids = array_map(fn($a) => (int)$a['id'], $agents);
    $who = $agent_filter > 0
        ? 'r.agent_id = ' . $agent_filter
        : '(r.agent_id IS NULL' . ($ids ? ' OR r.agent_id IN (' . implode(',', $ids) . ')' : '') . ')';
    $where = "r.status = 'Booked' AND r.$date_col BETWEEN ? AND ?
              AND (r.practice_code NOT LIKE '%-STAFF%' OR r.practice_code IS NULL) AND $who";

    // Network = agencies.type (savannah | promoservice | lamprati | elena, the -PS / -LAM / -ELE of the folder tag);
    // direct clients, SB and agencies without a type belong to Savannah.
    $st = $db->prepare("SELECT COALESCE(r.channel, '') AS ch, COALESCE(a.type, '') AS net,
                               COUNT(*) AS n, SUM(r.value_usd) AS sales, SUM(r.pax) AS pax
                        FROM requests r LEFT JOIN agencies a ON a.id = r.agency_id AND r.channel = 'agency'
                        WHERE $where GROUP BY ch, net");
    $st->execute([$from, $to]);
    $blank = ['n' => 0, 'sales' => 0.0, 'pax' => 0];
    $ch  = ['agency' => $blank, 'direct' => $blank, 'sb' => $blank, '' => $blank];
    $net = ['savannah' => $blank, 'sav_direct' => $blank, 'sav_agency' => $blank, 'promoservice' => $blank, 'lamprati' => $blank, 'elena' => $blank];
    $add = function (array &$t, array $r) { $t['n'] += (int)$r['n']; $t['sales'] += (float)$r['sales']; $t['pax'] += (int)$r['pax']; };
    foreach ($st->fetchAll() as $r) {
        $k = isset($ch[$r['ch']]) ? $r['ch'] : '';
        $add($ch[$k], $r);
        if ($r['ch'] === 'agency' && in_array($r['net'], ['promoservice', 'lamprati', 'elena'], true)) {
            $add($net[$r['net']], $r);
        } else {
            $add($net['savannah'], $r);
            $add($net[$r['ch'] === 'agency' ? 'sav_agency' : 'sav_direct'], $r);
        }
    }
    $direct = ['n'     => $ch['direct']['n'] + $ch['sb']['n'],
               'sales' => $ch['direct']['sales'] + $ch['sb']['sales'],
               'pax'   => $ch['direct']['pax'] + $ch['sb']['pax']];

    $st = $db->prepare("SELECT r.agency_id, a.nome, COUNT(*) AS n, SUM(r.value_usd) AS sales, SUM(r.pax) AS pax
                        FROM requests r LEFT JOIN agencies a ON a.id = r.agency_id
                        WHERE $where AND r.channel = 'agency'
                        GROUP BY r.agency_id, a.nome ORDER BY sales DESC");
    $st->execute([$from, $to]);
    $agencies = $st->fetchAll();

    return ['agency' => $ch['agency'], 'direct' => $direct, 'sb' => $ch['sb'], 'unknown' => $ch[''], 'network' => $net,
            'total'  => array_sum(array_column($ch, 'sales')), 'agencies' => $agencies];
}

// ── Build data ────────────────────────────────────────────────────
$summary   = null;
$title_str = '';

$sortFn = function($a, $b) use ($sort, $dir) {
    $va = $a[$sort] ?? 0;
    $vb = $b[$sort] ?? 0;
    return $dir === 'desc' ? $vb <=> $va : $va <=> $vb;
};

if ($report_type !== 'team' && $mode === 'monthly') {
    $from = sprintf('%04d-%02d-01', $year, $month);
    $to   = date('Y-m-t', strtotime($from));
    $summary = $is_history
        ? buildSummaryHistory($db, $from, $to, $agents)
        : buildSummary($db, $from, $to, $agents, $dest_list);
    usort($summary['rows'], $sortFn);
    $title_str   = date('F Y', strtotime($from));
    $report_from = $from; $report_to = $to;

} elseif ($mode === 'global') {
    if ($is_history) {
        $bounds = $db->prepare("SELECT MIN(date_received) mn, MAX(date_received) mx FROM requests_import WHERE YEAR(date_received) = ?");
        $bounds->execute([$year]);
        $b    = $bounds->fetch();
        $from = $b['mn'] ?? "$year-01-01";
        $to   = $b['mx'] ?? "$year-12-31";
        $summary   = buildSummaryHistory($db, $from, $to, $agents);
        $title_str = "Full Year $year — Historical";
    } else {
        $bounds = $db->query("SELECT MIN(date_received) AS mn, MAX(date_received) AS mx FROM requests")->fetch();
        $from = $bounds['mn'] ?? date('Y-01-01');
        $to   = $bounds['mx'] ?? date('Y-m-d');
        $summary   = buildSummary($db, $from, $to, $agents, $dest_list);
        $title_str = 'Grand Total — All Time';
    }
    usort($summary['rows'], $sortFn);
    $report_from = $from; $report_to = $to;

} elseif ($mode === 'range') {
    $from = $range_from;
    $to   = $range_to;
    $summary     = buildSummary($db, $from, $to, $agents, $dest_list);
    usort($summary['rows'], $sortFn);
    $title_str   = date('d M Y', strtotime($from)) . ' → ' . date('d M Y', strtotime($to));
    $report_from = $from; $report_to = $to;
}
$channels = ($report_type === 'sales' && !$is_history && $summary !== null && $summary['totals']['confirmed'] > 0)
    ? buildChannelBreakdown($db, $report_from, $report_to, $agents, $agent_filter)
    : null;

// ── Travel Period report data (report_type=travel) ──
$travel_summary = null;
$travel_no_date = 0;
if ($report_type === 'travel' && !$is_history) {
    if ($mode === 'range') {
        $tp_from = $range_from;
        $tp_to   = $range_to;
    } else {
        $tp_from = sprintf('%04d-%02d-01', $year, $month);
        $tp_to   = date('Y-m-t', strtotime($tp_from));
    }

    // Fetch all Booked requests with start_date in the selected month
    $tp_rows = $db->prepare("
        SELECT r.agent_id, r.pax, r.value_usd, r.customer_name, r.start_date
        FROM requests r
        WHERE r.status = 'Booked'
          AND r.start_date BETWEEN ? AND ?
              AND (r.practice_code NOT LIKE '%-STAFF%' OR r.practice_code IS NULL)
    ");
    $tp_rows->execute([$tp_from, $tp_to]);
    $tp_data = $tp_rows->fetchAll(PDO::FETCH_ASSOC);

    // Count Booked requests with no start_date (for warning)
    $travel_no_date = (int)$db->query("
        SELECT COUNT(*) FROM requests WHERE status='Booked' AND start_date IS NULL
              AND (practice_code NOT LIKE '%-STAFF%' OR practice_code IS NULL)
    ")->fetchColumn();

    // Aggregate by agent
    $tp_by_agent = [];
    foreach ($tp_data as $r) {
        $aid = (int)($r['agent_id'] ?? 0);
        if (!isset($tp_by_agent[$aid])) {
            $tp_by_agent[$aid] = ['trips'=>0,'pax'=>0,'sales'=>0.0];
        }
        $tp_by_agent[$aid]['trips']++;
        $tp_by_agent[$aid]['pax']   += (int)$r['pax'];
        $tp_by_agent[$aid]['sales'] += (float)$r['value_usd'];
    }

    // Build rows per agent
    $tp_agent_rows = [];
    foreach ($all_agents as $ag) {
        $aid = (int)$ag['id'];
        if ($agent_filter > 0 && $aid !== $agent_filter) continue;
        $d = $tp_by_agent[$aid] ?? ['trips'=>0,'pax'=>0,'sales'=>0.0];
        $tp_agent_rows[] = ['name'=>$ag['name'],'trips'=>$d['trips'],'pax'=>$d['pax'],'sales'=>$d['sales']];
    }
    // Unassigned
    $d = $tp_by_agent[0] ?? ['trips'=>0,'pax'=>0,'sales'=>0.0];
    if ($d['trips'] > 0) {
        $tp_agent_rows[] = ['name'=>'— Unassigned —','trips'=>$d['trips'],'pax'=>$d['pax'],'sales'=>$d['sales']];
    }

    // Sort by trips desc
    usort($tp_agent_rows, function($a,$b){ return $b['trips'] - $a['trips']; });

    $travel_summary = [
        'rows'       => $tp_agent_rows,
        'totals'     => [
            'trips' => array_sum(array_column($tp_agent_rows,'trips')),
            'pax'   => array_sum(array_column($tp_agent_rows,'pax')),
            'sales' => array_sum(array_column($tp_agent_rows,'sales')),
        ],
    ];
    if ($travel_summary['totals']['trips'] > 0)
        $channels = buildChannelBreakdown($db, $tp_from, $tp_to, $agents, $agent_filter, 'start_date');
    $title_str = $mode === 'range'
        ? date('d M Y', strtotime($tp_from)) . ' → ' . date('d M Y', strtotime($tp_to))
        : date('F Y', strtotime($tp_from));
    $report_from = $tp_from; $report_to = $tp_to;
}

// ── PDF export (Sales Report / Travel Period, live years) ─────────
if (!empty($_GET['pdf']) && in_array($report_type, ['sales', 'travel'], true) && !$is_history) {
    require_once __DIR__ . '/includes/reports_pdf.php';
    $agent_name = '';
    foreach ($all_agents as $ag) if ((int)$ag['id'] === $agent_filter) $agent_name = $ag['name'];
    try {
        $bytes = reports_pdf_build([
            'type'     => $report_type,
            'period'   => $title_str,
            'agent'    => $agent_name,
            'summary'  => $report_type === 'sales' ? $summary : null,
            'travel'   => $report_type === 'travel' ? $travel_summary : null,
            'no_date'  => $travel_no_date,
            'channels' => $channels,
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'PDF error: ' . $e->getMessage();
        exit;
    }
    $fname = ($report_type === 'sales' ? 'Sales_Report_' : 'Travel_Period_')
           . preg_replace('/[^A-Za-z0-9]+/', '_', trim(str_replace('→', 'to', $title_str)))
           . ($agent_name !== '' ? '_' . preg_replace('/[^A-Za-z0-9]+/', '', $agent_name) : '') . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Content-Length: ' . strlen($bytes));
    echo $bytes;
    exit;
}

// ── Sales Team data (report_type=team) ────────────────────────────
// "Since start of year" = the selected year. Conversion rate is COHORT-CONSISTENT:
// of the requests ASSIGNED this year, how many are now Booked (regardless of when).
$team_overview = null;   // per-agent rows (agent_filter = 0)
$team_agent    = null;   // single-agent drill-down (agent_filter > 0)
// Pipeline stage of an open request — same rule as pipeline.php: Hot / Hot-Quoted, or a Quoted one
// moved to the HOT column by hand, is Hot. Booked = Confirmed. Closed (Lost, Cancelled…) → null.
function team_stage(array $r): ?string {
    $st = (string)$r['status'];
    if ($st === 'Booked')  return 'confirmed';
    if ($st === 'Inquiry') return 'inquiry';
    if ($st === 'Quoted')  return ($r['pipeline_column'] ?? '') === 'hot' ? 'hot' : 'quoted';
    if ($st === 'Hot' || $st === 'Hot-Quoted') return 'hot';
    return null;
}
// Click on a number in the Sales Team tables → list of the requests behind it.
// list = bucket, who = agent id (0 = all agents, -1 = unassigned).
const TEAM_LISTS = [
    'assigned'  => 'Assigned',
    'inquiry'   => 'Inquiry',
    'quoted'    => 'Quoted',
    'hot'       => '🔥 Hot',
    'confirmed' => '✅ Confirmed',
    'lost'      => 'Lost',
    'parked'    => '🅿️ Parked',
    'today'     => 'Assigned today',
    '2d'        => 'Assigned today + yesterday',
    '7d'        => 'Assigned in the last 7 days',
];
$team_list_key = (string)($_GET['list'] ?? '');
if (!isset(TEAM_LISTS[$team_list_key])) $team_list_key = '';
$team_who = $isRestricted ? $myAgentId : (int)($_GET['who'] ?? 0);
$team_list = null;   // rows for the clicked number

/** Link from a Sales Team number to its request list; 0 stays a plain dash. */
function team_num($n, string $list, int $who, int $year, ?string $txt = null): string {
    if (!$n) return '—';
    $txt = $txt ?? (string)$n;
    $url = '?' . http_build_query(['rtype'=>'team','year'=>$year,'agent'=>$who > 0 ? $who : 0,'list'=>$list,'who'=>$who]);
    return '<a href="' . h($url) . '" class="team-num">' . h($txt) . '</a>';
}

if ($report_type === 'team') {
    $ty       = $year;
    $notStaff = "(practice_code NOT LIKE '%-STAFF%' OR practice_code IS NULL)";

    if ($team_list_key !== '') {
        require_once __DIR__ . '/includes/assignment_service.php';
        assign_schema($db);
        $ad     = assign_date_sql('r');
        $where  = ["(r.practice_code NOT LIKE '%-STAFF%' OR r.practice_code IS NULL)"];
        $params = [];
        if ($team_who > 0)       { $where[] = 'r.agent_id = ?'; $params[] = $team_who; }
        elseif ($team_who === -1) $where[] = '(r.agent_id IS NULL OR r.agent_id = 0)';
        $recent = ['today' => 0, '2d' => 1, '7d' => 6];
        if (isset($recent[$team_list_key])) {
            // Same window as the Today / 2 days / 7 days columns: relative to today, any year.
            $where[]  = "$ad >= ? AND $ad <= ?";
            $params[] = date('Y-m-d', strtotime('-' . $recent[$team_list_key] . ' days'));
            $params[] = date('Y-m-d');
        } else {
            $where[]  = 'YEAR(r.date_received) = ?';
            $params[] = $ty;
            $where[]  = [
                'assigned'  => '1=1',
                'inquiry'   => "r.status='Inquiry'",
                'quoted'    => "r.status='Quoted' AND COALESCE(r.pipeline_column,'')<>'hot'",
                'hot'       => "(r.status IN ('Hot','Hot-Quoted') OR (r.status='Quoted' AND r.pipeline_column='hot'))",
                'confirmed' => "r.status='Booked'",
                'lost'      => "r.status='Lost'",
                'parked'    => "r.status='Parked'",   // waiting for the agency: neither open nor Lost
            ][$team_list_key];
        }
        $q = $db->prepare("
            SELECT r.id, r.customer_name, r.destination, r.value_usd, r.pax, r.date_received,
                   r.status, r.pipeline_column, $ad AS assigned_on, a.name AS agent_name
            FROM requests r
            LEFT JOIN agents a ON a.id = r.agent_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY r.date_received DESC, r.id DESC
        ");
        $q->execute($params);
        $team_list = $q->fetchAll(PDO::FETCH_ASSOC);

        $wname = 'All agents';
        if ($team_who === -1) $wname = 'Unassigned';
        foreach ($all_agents as $ag) if ((int)$ag['id'] === $team_who) $wname = $ag['name'];
        $title_str = $wname . ' — ' . TEAM_LISTS[$team_list_key]
                   . (isset($recent[$team_list_key]) ? '' : " ($ty)");

    } elseif ($agent_filter > 0) {
        // Drill-down: one query with every request assigned to this agent this year.
        $q = $db->prepare("
            SELECT id, customer_name, destination, value_usd, pax,
                   date_received, status, pipeline_column
            FROM requests
            WHERE agent_id = ? AND YEAR(date_received) = ? AND $notStaff
            ORDER BY date_received DESC
        ");
        $q->execute([$agent_filter, $ty]);
        $reqs = $q->fetchAll(PDO::FETCH_ASSOC);

        $kpi   = ['assigned'=>0,'inquiry'=>0,'quoted'=>0,'hot'=>0,'booked'=>0,'lost'=>0,'parked'=>0,'sales'=>0.0];
        $weeks = [];   // isoWeek => aggregate + request list
        foreach ($reqs as $r) {
            $kpi['assigned']++;
            $stage  = team_stage($r);
            $isLost = ($r['status'] === 'Lost');
            if ($stage === 'confirmed') { $kpi['booked']++; $kpi['sales'] += (float)$r['value_usd']; }
            elseif ($stage !== null)    $kpi[$stage]++;
            if ($isLost) $kpi['lost']++;
            if ($r['status'] === 'Parked') $kpi['parked']++;

            $wk = (int)date('W', strtotime($r['date_received']));
            if (!isset($weeks[$wk])) {
                $weeks[$wk] = ['wk'=>$wk,'assigned'=>0,'inquiry'=>0,'quoted'=>0,'hot'=>0,'booked'=>0,'lost'=>0,'reqs'=>[]];
            }
            $weeks[$wk]['assigned']++;
            if ($stage === 'confirmed') $weeks[$wk]['booked']++;
            elseif ($stage !== null)    $weeks[$wk][$stage]++;
            if ($isLost) $weeks[$wk]['lost']++;
            $weeks[$wk]['reqs'][] = $r;
        }
        krsort($weeks);   // most recent week first

        $aname = 'Agent';
        foreach ($all_agents as $ag) if ((int)$ag['id'] === $agent_filter) $aname = $ag['name'];
        $team_agent = ['name'=>$aname,'kpi'=>$kpi,'weeks'=>$weeks,'reqs'=>$reqs];
        $title_str  = "$aname — Sales Team $ty";

    } else {
        // Overview: one grouped query for every agent.
        $q = $db->prepare("
            SELECT agent_id,
                   COUNT(*)                                            AS assigned,
                   SUM(status='Booked')                                AS booked,
                   SUM(status='Inquiry')                               AS inquiry_cnt,
                   SUM(status='Quoted' AND COALESCE(pipeline_column,'')<>'hot') AS quoted_cnt,
                   SUM(status IN ('Hot','Hot-Quoted') OR (status='Quoted' AND pipeline_column='hot')) AS hot_cnt,
                   SUM(status='Lost')                                  AS lost,
                   SUM(status='Parked')                                AS parked,
                   SUM(CASE WHEN status='Booked' THEN value_usd ELSE 0 END) AS sales
            FROM requests
            WHERE YEAR(date_received) = ? AND $notStaff
            GROUP BY agent_id
        ");
        $q->execute([$ty]);
        $by = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $by[(int)$r['agent_id']] = $r;

        // Recent load (always relative to today, not to the selected year):
        // requests ASSIGNED to the current agent today, today+yesterday, last 7 days incl. today.
        // Assignment date = requests.assigned_at; older rows fall back to date_received.
        require_once __DIR__ . '/includes/assignment_service.php';
        assign_schema($db);
        $ad = assign_date_sql();
        $d0 = date('Y-m-d');
        $d1 = date('Y-m-d', strtotime('-1 day'));
        $d6 = date('Y-m-d', strtotime('-6 days'));
        $q = $db->prepare("
            SELECT agent_id,
                   SUM($ad >= ?) AS r_today,
                   SUM($ad >= ?) AS r_2d,
                   COUNT(*)      AS r_7d
            FROM requests
            WHERE $ad >= ? AND $ad <= ? AND $notStaff
            GROUP BY agent_id
        ");
        $q->execute([$d0, $d1, $d6, $d0]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $aid = (int)$r['agent_id'];
            $by[$aid] = ($by[$aid] ?? []) + $r;
        }

        $rows = [];
        $tot  = ['assigned'=>0,'inquiry'=>0,'quoted'=>0,'hot'=>0,'booked'=>0,'lost'=>0,'parked'=>0,'sales'=>0.0,'r_today'=>0,'r_2d'=>0,'r_7d'=>0];
        $push = function(int $aid, string $name, $d) use (&$rows, &$tot) {
            $row = [
                'aid'=>$aid, 'name'=>$name,
                'assigned'=>(int)($d['assigned']??0),
                'inquiry' =>(int)($d['inquiry_cnt']??0),
                'quoted'  =>(int)($d['quoted_cnt']??0),
                'hot'     =>(int)($d['hot_cnt']??0),
                'booked'  =>(int)($d['booked']??0),
                'lost'    =>(int)($d['lost']??0),
                'parked'  =>(int)($d['parked']??0),
                'sales'   =>(float)($d['sales']??0),
                'r_today' =>(int)($d['r_today']??0),
                'r_2d'    =>(int)($d['r_2d']??0),
                'r_7d'    =>(int)($d['r_7d']??0),
            ];
            $rows[] = $row;
            foreach (['assigned','inquiry','quoted','hot','booked','lost','parked','sales','r_today','r_2d','r_7d'] as $k) $tot[$k] += $row[$k];
        };
        foreach ($all_agents as $ag) $push((int)$ag['id'], $ag['name'], $by[(int)$ag['id']] ?? []);
        if (!empty($by[0])) $push(0, '— Unassigned —', $by[0]);   // requests with no agent

        usort($rows, fn($a,$b) => $b['assigned'] <=> $a['assigned']);
        $team_overview = ['rows'=>$rows,'totals'=>$tot];
        $title_str     = "Sales Team — $ty";
    }
}

// ── Month names ───────────────────────────────────────────────────
$month_names = [
    1=>'January',2=>'February',3=>'March',4=>'April',
    5=>'May',6=>'June',7=>'July',8=>'August',
    9=>'September',10=>'October',11=>'November',12=>'December'
];

// Sort URL helper
function sortUrl(string $col, string $curSort, string $curDir, array $params): string {
    $newDir = ($curSort === $col && $curDir === 'desc') ? 'asc' : 'desc';
    return '?' . http_build_query(array_merge($params, ['sort' => $col, 'dir' => $newDir]));
}
function sortArrow(string $col, string $curSort, string $curDir): string {
    if ($curSort !== $col) return '<span style="opacity:.3;font-size:.7rem"> ↕</span>';
    return $curDir === 'desc'
        ? '<span style="font-size:.7rem"> ▼</span>'
        : '<span style="font-size:.7rem"> ▲</span>';
}

include 'includes/header.php';
?>

<div class="page-header">
  <div>
    <h2>Reports</h2>
    <div class="sub"><?= h($title_str) ?></div>
    <?php if ($report_type === 'sales' && !$is_history): ?>
    <div style="font-size:.72rem;color:var(--grey-mid);margin-top:3px">
      Received = requests received in period &nbsp;·&nbsp; Confirmed + Sales = deals closed in period (by confirmation date)
    </div>
    <?php elseif ($report_type === 'travel' && !$is_history): ?>
    <div style="font-size:.72rem;color:var(--grey-mid);margin-top:3px">
      Booked trips starting in the period (by start date)
    </div>
    <?php endif; ?>
  </div>
  <?php if (!$is_history && (($report_type === 'sales' && $summary && $summary['totals']['total'] > 0)
                          || ($report_type === 'travel' && $travel_summary && $travel_summary['totals']['trips'] > 0))): ?>
  <a href="?<?= h(http_build_query(array_merge($_GET, ['pdf' => 1]))) ?>" class="btn btn-outline btn-sm"
     title="Download this report as PDF, to share">📄 Export PDF</a>
  <?php endif; ?>
</div>

<!-- ── FILTER BAR ─────────────────────────────────────────────── -->
<div style="background:var(--white);border-radius:10px;padding:18px 20px;
            box-shadow:0 1px 6px rgba(0,0,0,.06);margin-bottom:<?= $is_history ? '8' : '24' ?>px;">

  <!-- Report type tabs -->
  <?php if (!$is_history): ?>
  <div style="display:flex;gap:8px;margin-bottom:14px;">
    <?php if (!$isRestricted): ?>
    <a href="?mode=<?= $mode ?>&rtype=sales&year=<?= $year ?>&month=<?= $month ?>&from=<?= h($range_from) ?>&to=<?= h($range_to) ?>&agent=<?= $agent_filter ?>"
       class="btn btn-sm <?= $report_type==='sales' ? 'btn-red' : 'btn-outline' ?>">
      📊 Sales Report
    </a>
    <a href="?mode=<?= $report_type==='travel' ? $mode : 'monthly' ?>&rtype=travel&year=<?= $year ?>&month=<?= $month ?>&from=<?= h($range_from) ?>&to=<?= h($range_to) ?>&agent=<?= $agent_filter ?>"
       class="btn btn-sm <?= $report_type==='travel' ? 'btn-red' : 'btn-outline' ?>">
      ✈️ Travel Period
    </a>
    <?php endif; ?>
    <a href="?rtype=team&year=<?= $year ?>&agent=<?= $agent_filter ?>"
       class="btn btn-sm <?= $report_type==='team' ? 'btn-red' : 'btn-outline' ?>">
      👥 Sales Team
    </a>
  </div>
  <?php endif; ?>

  <?php if ($report_type === 'team'): ?>
  <!-- Team filter: year (+ agent for admin/manager) -->
  <form method="GET" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap">
    <input type="hidden" name="rtype" value="team">
    <div>
      <label style="font-size:.72rem;font-weight:700;color:var(--grey-dk);display:block;margin-bottom:4px">Year</label>
      <select name="year" onchange="this.form.submit()"
              style="padding:8px 12px;border:1.5px solid var(--grey-lt);border-radius:6px;font-family:'Open Sans',sans-serif;font-size:.82rem">
        <?php foreach ($years as $y): ?>
          <option value="<?= $y ?>" <?= (int)$y===$year?'selected':'' ?>><?= $y ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <?php if (!$isRestricted): ?>
    <div>
      <label style="font-size:.72rem;font-weight:700;color:var(--grey-dk);display:block;margin-bottom:4px">Agent</label>
      <select name="agent" onchange="this.form.submit()"
              style="padding:8px 12px;border:1.5px solid var(--grey-lt);border-radius:6px;font-family:'Open Sans',sans-serif;font-size:.82rem">
        <option value="0">All agents (overview)</option>
        <?php foreach ($all_agents as $ag): ?>
          <option value="<?= $ag['id'] ?>" <?= $agent_filter===(int)$ag['id']?'selected':'' ?>><?= h($ag['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <?php endif; ?>
    <button type="submit" class="btn btn-red btn-sm">View</button>
    <?php if ($agent_filter>0 && !$isRestricted): ?>
      <a href="?rtype=team&year=<?= $year ?>&agent=0" class="btn btn-outline btn-sm">← All agents</a>
    <?php endif; ?>
  </form>
  <?php else: ?>
  <!-- Mode tabs -->
  <div style="display:flex;gap:8px;margin-bottom:16px;border-bottom:1px solid var(--grey-lt);padding-bottom:14px;">
    <?php
    if ($report_type === 'travel') {
        $tabs = ['monthly' => 'Monthly', 'range' => 'Date Range'];
    } else {
        $tabs = ['monthly' => 'Monthly', 'global' => $is_history ? "Full Year $year" : 'Grand Total', 'range' => 'Date Range'];
    }
    foreach ($tabs as $k => $label):
    ?>
    <a href="?mode=<?= $k ?>&rtype=<?= h($report_type) ?>&year=<?= $year ?>&month=<?= $month ?>&from=<?= h($range_from) ?>&to=<?= h($range_to) ?>&agent=<?= $agent_filter ?>"
       class="btn btn-sm <?= $mode===$k ? 'btn-red' : 'btn-outline' ?>">
      <?= $label ?>
    </a>
    <?php endforeach; ?>
  </div>

  <!-- Mode-specific controls -->
  <?php if ($mode === 'monthly'): ?>
  <form method="GET" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap">
    <input type="hidden" name="mode" value="monthly">
    <input type="hidden" name="rtype" value="<?= h($report_type) ?>">
    <div>
      <label style="font-size:.72rem;font-weight:700;color:var(--grey-dk);display:block;margin-bottom:4px">Year</label>
      <select name="year" onchange="this.form.submit()"
              style="padding:8px 12px;border:1.5px solid var(--grey-lt);border-radius:6px;font-family:'Open Sans',sans-serif;font-size:.82rem">
        <?php foreach ($all_years_map as $y => $src): ?>
          <option value="<?= $y ?>" <?= $y===$year?'selected':'' ?>>
            <?= $y ?><?= $src === 'history' ? ' (hist.)' : '' ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label style="font-size:.72rem;font-weight:700;color:var(--grey-dk);display:block;margin-bottom:4px">Month</label>
      <select name="month" style="padding:8px 12px;border:1.5px solid var(--grey-lt);border-radius:6px;font-family:'Open Sans',sans-serif;font-size:.82rem">
        <?php foreach ($month_names as $n => $name): ?>
          <option value="<?= $n ?>" <?= $n===$month?'selected':'' ?>><?= $name ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label style="font-size:.72rem;font-weight:700;color:var(--grey-dk);display:block;margin-bottom:4px">Agent</label>
      <select name="agent" style="padding:8px 12px;border:1.5px solid var(--grey-lt);border-radius:6px;font-family:'Open Sans',sans-serif;font-size:.82rem">
        <option value="0">All agents</option>
        <?php foreach ($all_agents as $ag): ?>
          <option value="<?= $ag['id'] ?>" <?= $agent_filter===$ag['id']?'selected':'' ?>><?= h($ag['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button type="submit" class="btn btn-red btn-sm">View</button>
  </form>

  <!-- Month quick-nav -->
  <div style="display:flex;gap:6px;margin-top:14px;flex-wrap:wrap">
    <?php foreach ($month_names as $n => $name):
      $from_chk = sprintf('%04d-%02d-01', $year, $n);
      $to_chk   = date('Y-m-t', strtotime($from_chk));
      if ($is_history) {
          $cnt = $db->prepare("SELECT COUNT(*) FROM requests_import WHERE date_received BETWEEN ? AND ?");
      } elseif ($report_type === 'travel') {
          $cnt = $db->prepare("SELECT COUNT(*) FROM requests WHERE status = 'Booked' AND start_date BETWEEN ? AND ?");
      } else {
          $cnt = $db->prepare("SELECT COUNT(*) FROM requests WHERE date_received BETWEEN ? AND ?");
      }
      $cnt->execute([$from_chk, $to_chk]);
      $has = (int)$cnt->fetchColumn() > 0;
    ?>
    <a href="?mode=monthly&rtype=<?= h($report_type) ?>&year=<?= $year ?>&month=<?= $n ?>&agent=<?= $agent_filter ?>"
       class="btn btn-sm <?= $n===$month?'btn-red':($has?'btn-outline':'') ?>"
       style="<?= !$has && $n!==$month ? 'color:var(--grey-lt);border-color:var(--grey-lt);cursor:default' : '' ?>">
      <?= substr($name,0,3) ?>
    </a>
    <?php endforeach; ?>
  </div>

  <?php elseif ($mode === 'global'): ?>
  <form method="GET" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap">
    <input type="hidden" name="mode" value="global">
    <div>
      <label style="font-size:.72rem;font-weight:700;color:var(--grey-dk);display:block;margin-bottom:4px">Year</label>
      <select name="year" onchange="this.form.submit()"
              style="padding:8px 12px;border:1.5px solid var(--grey-lt);border-radius:6px;font-family:'Open Sans',sans-serif;font-size:.82rem">
        <?php foreach ($all_years_map as $y => $src): ?>
          <option value="<?= $y ?>" <?= $y===$year?'selected':'' ?>>
            <?= $y ?><?= $src === 'history' ? ' (hist.)' : '' ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label style="font-size:.72rem;font-weight:700;color:var(--grey-dk);display:block;margin-bottom:4px">Agent</label>
      <select name="agent" style="padding:8px 12px;border:1.5px solid var(--grey-lt);border-radius:6px;font-family:'Open Sans',sans-serif;font-size:.82rem">
        <option value="0">All agents</option>
        <?php foreach ($all_agents as $ag): ?>
          <option value="<?= $ag['id'] ?>" <?= $agent_filter===$ag['id']?'selected':'' ?>><?= h($ag['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button type="submit" class="btn btn-red btn-sm">View</button>
  </form>

  <?php elseif ($mode === 'range'): ?>
  <form method="GET" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap">
    <input type="hidden" name="mode" value="range">
    <input type="hidden" name="rtype" value="<?= h($report_type) ?>">
    <div>
      <label style="font-size:.72rem;font-weight:700;color:var(--grey-dk);display:block;margin-bottom:4px">From</label>
      <input type="date" name="from" value="<?= h($range_from) ?>"
             style="padding:8px 12px;border:1.5px solid var(--grey-lt);border-radius:6px;font-family:'Open Sans',sans-serif;font-size:.82rem">
    </div>
    <div>
      <label style="font-size:.72rem;font-weight:700;color:var(--grey-dk);display:block;margin-bottom:4px">To</label>
      <input type="date" name="to" value="<?= h($range_to) ?>"
             style="padding:8px 12px;border:1.5px solid var(--grey-lt);border-radius:6px;font-family:'Open Sans',sans-serif;font-size:.82rem">
    </div>
    <div>
      <label style="font-size:.72rem;font-weight:700;color:var(--grey-dk);display:block;margin-bottom:4px">Agent</label>
      <select name="agent" style="padding:8px 12px;border:1.5px solid var(--grey-lt);border-radius:6px;font-family:'Open Sans',sans-serif;font-size:.82rem">
        <option value="0">All agents</option>
        <?php foreach ($all_agents as $ag): ?>
          <option value="<?= $ag['id'] ?>" <?= $agent_filter===$ag['id']?'selected':'' ?>><?= h($ag['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button type="submit" class="btn btn-red btn-sm">View</button>
  </form>
  <?php endif; ?>
  <?php endif; /* team filter vs mode tabs+controls */ ?>
</div>

<!-- ── HISTORICAL DATA BANNER ──────────────────────────────────── -->
<?php if ($is_history): ?>
<div style="background:#fff8e6;border:1.5px solid #f0c040;border-radius:8px;
            padding:10px 16px;margin-bottom:20px;display:flex;align-items:center;gap:10px;font-size:.82rem;">
  <span style="font-size:1.1rem">📂</span>
  <span>
    <strong>Historical data (<?= $year ?>)</strong> — sourced from the imported records archive.
    Sales amounts and PAX figures are not available for this period.
  </span>
</div>
<?php endif; ?>

<!-- ── SALES TEAM ─────────────────────────────────────────────── -->
<?php if ($report_type === 'team'): ?>
<?php
  $rate = fn($num,$den) => $den>0 ? round($num*100/$den) : 0;
  $pill = fn($st) => '<span class="badge '.(STATUSES[$st] ?? '').'">'.h($st).'</span>';
?>
<style>
  .recent-col{background:#f3f7fb}
  .pipe-col{background:#fbf8f1}
  .table-wrap tfoot td{padding:13px 16px;font-size:.83rem;vertical-align:middle}
  a.team-num{color:inherit;text-decoration:none;border-bottom:1px dotted var(--grey-mid)}
  a.team-num:hover{color:var(--red);border-bottom-color:var(--red)}
</style>

<?php if ($team_list !== null): // ---- LIST: requests behind a clicked number ---- ?>
  <div style="display:flex;align-items:center;gap:12px;margin-bottom:10px;flex-wrap:wrap">
    <a href="?rtype=team&year=<?= $year ?>&agent=<?= $isRestricted ? $myAgentId : 0 ?>" class="btn btn-outline btn-sm">← Sales Team</a>
    <?php if ($team_who > 0 && !$isRestricted): ?>
      <a href="?rtype=team&year=<?= $year ?>&agent=<?= $team_who ?>" class="btn btn-outline btn-sm">Agent detail</a>
    <?php endif; ?>
    <strong style="font-size:.9rem"><?= h($title_str) ?></strong>
    <span style="color:var(--grey-mid);font-size:.82rem">(<?= count($team_list) ?>)</span>
  </div>
  <?php $showAgent = $team_who === 0; $isRecent = in_array($team_list_key, ['today','2d','7d'], true); ?>
  <div class="table-wrap">
    <table>
      <thead><tr>
        <th style="text-align:left">Received</th>
        <?php if ($isRecent): ?><th style="text-align:left">Assigned</th><?php endif; ?>
        <th style="text-align:left">Customer</th>
        <?php if ($showAgent): ?><th style="text-align:left">Agent</th><?php endif; ?>
        <th style="text-align:left">Destination</th><th>Pax</th><th style="text-align:left">Status</th><th>Value</th>
      </tr></thead>
      <tbody>
      <?php if (!$team_list): ?>
        <tr><td colspan="8" style="color:var(--grey-mid)">No requests.</td></tr>
      <?php endif; ?>
      <?php foreach ($team_list as $r): ?>
        <tr>
          <td style="text-align:left;color:var(--grey-mid);white-space:nowrap"><?= date('d M', strtotime($r['date_received'])) ?></td>
          <?php if ($isRecent): ?><td style="text-align:left;color:var(--grey-mid);white-space:nowrap"><?= date('d M', strtotime($r['assigned_on'])) ?></td><?php endif; ?>
          <td style="text-align:left"><a href="request_view.php?id=<?= $r['id'] ?>" target="_blank" rel="noopener" style="font-weight:600;color:var(--grey-dk);text-decoration:none"><?= h($r['customer_name']) ?></a></td>
          <?php if ($showAgent): ?><td style="text-align:left"><?= h($r['agent_name'] ?: '—') ?></td><?php endif; ?>
          <td style="text-align:left"><?= h($r['destination'] ?: '—') ?></td>
          <td><?= $r['pax'] ?: '—' ?></td>
          <td style="text-align:left"><?= $pill($r['status']) ?><?php if (team_stage($r) === 'hot' && $r['status'] === 'Quoted'): ?> <span class="badge status-hot-quoted">🔥</span><?php endif; ?></td>
          <td><?= $r['value_usd']>0 ? '$'.number_format($r['value_usd'],0):'—' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

<?php elseif ($team_overview !== null): // ---- OVERVIEW: all agents ---- ?>
  <?php $T = $team_overview['totals']; ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th style="text-align:left">Agent</th>
          <th class="recent-col" title="Requests assigned today">Today</th>
          <th class="recent-col" title="Requests assigned today + yesterday">2 days</th>
          <th class="recent-col" title="Requests assigned in the last 7 days, today included">7 days</th>
          <th>Assigned</th>
          <th class="pipe-col">Inquiry</th><th class="pipe-col">Quoted</th><th class="pipe-col">🔥 Hot</th><th class="pipe-col">✅ Confirmed</th>
          <th>Rate</th><th>Lost</th><th title="Parked – waiting for the agency: neither open nor Lost">🅿️ Parked</th><th>Sales</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($team_overview['rows'] as $r): $w = $r['aid'] > 0 ? $r['aid'] : -1; ?>
        <tr>
          <td style="text-align:left">
            <?php if ($r['aid']>0): ?>
              <a href="?rtype=team&year=<?= $year ?>&agent=<?= $r['aid'] ?>" style="font-weight:700;color:var(--red);text-decoration:none"><?= h($r['name']) ?></a>
            <?php else: ?>
              <span style="color:var(--grey-mid)"><?= h($r['name']) ?></span>
            <?php endif; ?>
          </td>
          <td class="recent-col"><?= team_num($r['r_today'], 'today', $w, $year) ?></td>
          <td class="recent-col"><?= team_num($r['r_2d'], '2d', $w, $year) ?></td>
          <td class="recent-col"><?= team_num($r['r_7d'], '7d', $w, $year) ?></td>
          <td><?= team_num($r['assigned'], 'assigned', $w, $year) ?></td>
          <td class="pipe-col"><?= team_num($r['inquiry'], 'inquiry', $w, $year) ?></td>
          <td class="pipe-col"><?= team_num($r['quoted'], 'quoted', $w, $year) ?></td>
          <td class="pipe-col"><?= team_num($r['hot'], 'hot', $w, $year) ?></td>
          <td class="pipe-col"><?= team_num($r['booked'], 'confirmed', $w, $year) ?></td>
          <td style="font-weight:700"><?= $rate($r['booked'],$r['assigned']) ?>%</td>
          <td><?= team_num($r['lost'], 'lost', $w, $year) ?></td>
          <td><?= team_num($r['parked'], 'parked', $w, $year) ?></td>
          <td><?= team_num($r['sales'] > 0, 'confirmed', $w, $year, '$'.number_format($r['sales'],0)) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr style="font-weight:700;border-top:2px solid var(--grey-lt)">
          <td style="text-align:left">TOTAL</td>
          <td class="recent-col"><?= team_num($T['r_today'], 'today', 0, $year) ?></td>
          <td class="recent-col"><?= team_num($T['r_2d'], '2d', 0, $year) ?></td>
          <td class="recent-col"><?= team_num($T['r_7d'], '7d', 0, $year) ?></td>
          <td><?= team_num($T['assigned'], 'assigned', 0, $year) ?></td>
          <td class="pipe-col"><?= team_num($T['inquiry'], 'inquiry', 0, $year) ?></td>
          <td class="pipe-col"><?= team_num($T['quoted'], 'quoted', 0, $year) ?></td>
          <td class="pipe-col"><?= team_num($T['hot'], 'hot', 0, $year) ?></td>
          <td class="pipe-col"><?= team_num($T['booked'], 'confirmed', 0, $year) ?></td>
          <td><?= $rate($T['booked'],$T['assigned']) ?>%</td>
          <td><?= team_num($T['lost'], 'lost', 0, $year) ?></td>
          <td><?= team_num($T['parked'], 'parked', 0, $year) ?></td>
          <td><?= team_num($T['sales'] > 0, 'confirmed', 0, $year, '$'.number_format($T['sales'],0)) ?></td>
        </tr>
      </tfoot>
    </table>
  </div>
  <p style="font-size:.72rem;color:var(--grey-mid);margin-top:8px">
    Cohort view for <?= $year ?>: <strong>Rate = Booked ÷ Assigned</strong> over requests assigned this year
    (a lead assigned this year that is now Booked counts, whenever it closed). Click an agent for the weekly breakdown.<br>
    <strong>Today / 2 days / 7 days</strong> = requests assigned to the agent in that window, counting back from today
    (<?= date('d M') ?>), whatever year is selected. A reassigned request counts for the new agent;
    requests assigned before 12 Oct 2026 use their date received.<br>
    <strong>Inquiry / Quoted / Hot / Confirmed</strong> = where those requests are now, as on the Pipeline
    (Hot = Hot, Hot-Quoted, or Quoted moved to HOT; Confirmed = Booked). Click a number to see the requests.<br>
    <strong>Parked</strong> = quote sent, waiting for the agency: counted on its own, neither open nor Lost (closed as Lost later, it counts as Lost).
  </p>

<?php elseif ($team_agent !== null): // ---- DRILL-DOWN: single agent ---- ?>
  <?php $k = $team_agent['kpi']; ?>
  <div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:20px">
    <?php
      // [label, value shown, colour, list key or '' when not clickable, count]
      $cards = [
        ['Assigned',     $k['assigned'],                         'var(--blue)',    'assigned',  $k['assigned']],
        ['Inquiry',      $k['inquiry'],                          'var(--grey-dk)', 'inquiry',   $k['inquiry']],
        ['Quoted',       $k['quoted'],                           'var(--amber)',   'quoted',    $k['quoted']],
        ['🔥 Hot',       $k['hot'],                              '#C45000',        'hot',       $k['hot']],
        ['✅ Confirmed', $k['booked'],                           'var(--green)',   'confirmed', $k['booked']],
        ['Rate',         $rate($k['booked'],$k['assigned']).'%', 'var(--amber)',   '',          0],
        ['Lost',         $k['lost'],                             'var(--grey-mid)','lost',      $k['lost']],
        ['🅿️ Parked',    $k['parked'],                           '#9CA3AF',        'parked',    $k['parked']],
        ['Sales',        '$'.number_format($k['sales'],0),       'var(--green)',   'confirmed', $k['booked']],
      ];
      foreach ($cards as $c):
        $href = ($c[3] !== '' && $c[4] > 0)
              ? '?' . http_build_query(['rtype'=>'team','year'=>$year,'agent'=>$agent_filter,'list'=>$c[3],'who'=>$agent_filter])
              : '';
      ?>
      <<?= $href ? 'a href="'.h($href).'"' : 'div' ?> style="flex:1;min-width:110px;background:var(--white);border-radius:10px;box-shadow:0 1px 6px rgba(0,0,0,.06);border-top:3px solid <?= $c[2] ?>;padding:14px 16px;text-decoration:none;color:inherit">
        <div style="font-size:.66rem;font-weight:700;letter-spacing:.06em;color:var(--grey-mid);text-transform:uppercase"><?= $c[0] ?></div>
        <div style="font-size:1.5rem;font-weight:800;color:var(--grey-dk);margin-top:4px"><?= $c[1] ?></div>
      </<?= $href ? 'a' : 'div' ?>>
    <?php endforeach; ?>
  </div>

  <h3 style="font-family:'Merriweather',serif;font-size:1rem;color:var(--red-dk);margin:0 0 8px">Week by week <span style="font-weight:400;font-size:.8rem;color:var(--grey-mid)">(by assignment week — click a row)</span></h3>
  <?php if (empty($team_agent['weeks'])): ?>
    <p style="color:var(--grey-mid);font-size:.85rem">No requests assigned in <?= $year ?>.</p>
  <?php else: ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th style="text-align:left">Week</th>
          <th>Assigned</th><th>Inquiry</th><th>Quoted</th><th>🔥 Hot</th><th>✅ Confirmed</th><th>⚪ Lost</th><th>Rate</th><th></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($team_agent['weeks'] as $wk => $w):
        $first = $w['reqs'][count($w['reqs'])-1]['date_received']; // earliest (list is DESC)
        $mon   = date('d M', strtotime('monday this week', strtotime($first)));
        $sun   = date('d M', strtotime('sunday this week', strtotime($first)));
      ?>
        <tr class="wk-row" onclick="toggleWk(<?= $wk ?>)" style="cursor:pointer">
          <td style="text-align:left;font-weight:700">W<?= $wk ?> <span style="font-weight:400;color:var(--grey-mid)">· <?= $mon ?>–<?= $sun ?></span></td>
          <td><?= $w['assigned'] ?></td>
          <td><?= $w['inquiry'] ?: '—' ?></td>
          <td><?= $w['quoted'] ?: '—' ?></td>
          <td><?= $w['hot'] ?: '—' ?></td>
          <td><?= $w['booked'] ?: '—' ?></td>
          <td><?= $w['lost'] ?: '—' ?></td>
          <td style="font-weight:700"><?= $rate($w['booked'],$w['assigned']) ?>%</td>
          <td style="color:var(--grey-mid)">▸</td>
        </tr>
        <tr class="wk-detail" id="wk-<?= $wk ?>" hidden>
          <td colspan="9" style="background:#FAFAFA;padding:6px 12px">
            <?php foreach ($w['reqs'] as $r): ?>
              <div style="display:flex;align-items:center;gap:10px;padding:5px 4px;border-bottom:1px solid var(--grey-lt);font-size:.8rem">
                <span style="color:var(--grey-mid);white-space:nowrap;width:52px"><?= date('d M', strtotime($r['date_received'])) ?></span>
                <a href="request_view.php?id=<?= $r['id'] ?>" target="_blank" rel="noopener" style="font-weight:600;color:var(--grey-dk);flex:1;min-width:120px;text-decoration:none"><?= h($r['customer_name']) ?></a>
                <span style="color:var(--grey-mid);flex:1;min-width:80px"><?= h($r['destination'] ?: '—') ?></span>
                <?= $pill($r['status']) ?>
                <?php if (team_stage($r) === 'hot' && $r['status'] === 'Quoted'): ?><span class="badge status-hot-quoted">🔥 HOT</span><?php endif; ?>
                <span style="width:80px;text-align:right;color:var(--grey-dk)"><?= $r['value_usd']>0 ? '$'.number_format($r['value_usd'],0):'' ?></span>
              </div>
            <?php endforeach; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>

  <h3 style="font-family:'Merriweather',serif;font-size:1rem;color:var(--red-dk);margin:22px 0 8px">All requests <?= $year ?> <span style="font-weight:400;font-size:.8rem;color:var(--grey-mid)">(<?= count($team_agent['reqs']) ?>)</span></h3>
  <div class="table-wrap">
    <table>
      <thead><tr><th style="text-align:left">Received</th><th style="text-align:left">Customer</th><th style="text-align:left">Destination</th><th>Pax</th><th style="text-align:left">Status</th><th>Value</th></tr></thead>
      <tbody>
      <?php foreach ($team_agent['reqs'] as $r): ?>
        <tr>
          <td style="text-align:left;color:var(--grey-mid);white-space:nowrap"><?= date('d M', strtotime($r['date_received'])) ?></td>
          <td style="text-align:left"><a href="request_view.php?id=<?= $r['id'] ?>" target="_blank" rel="noopener" style="font-weight:600;color:var(--grey-dk);text-decoration:none"><?= h($r['customer_name']) ?></a></td>
          <td style="text-align:left"><?= h($r['destination'] ?: '—') ?></td>
          <td><?= $r['pax'] ?: '—' ?></td>
          <td style="text-align:left"><?= $pill($r['status']) ?><?php if (team_stage($r) === 'hot' && $r['status'] === 'Quoted'): ?> <span class="badge status-hot-quoted">🔥</span><?php endif; ?></td>
          <td><?= $r['value_usd']>0 ? '$'.number_format($r['value_usd'],0):'—' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <script>
  function toggleWk(wk){ var el=document.getElementById('wk-'+wk); if(el) el.hidden=!el.hidden; }
  </script>
<?php endif; ?>

<?php endif; /* report_type team */ ?>

<!-- ── SUMMARY TABLE ──────────────────────────────────────────── -->
<?php if ($summary && $report_type === 'sales'): ?>
<?php
  $rows   = $summary['rows'];
  $totals = $summary['totals'];

  $has_data = $totals['total'] > 0;

  // Destination columns (live only)
  $all_dests = [];
  if (!$is_history) {
      $dest_order = ['Safari','Kilimanjaro','Safari+Beach','Meru Trekking','Trekking+Safari','Tailor-made','Other'];
      foreach ($dest_order as $d) {
          if (isset($totals['by_dest'][$d]) && $totals['by_dest'][$d] > 0) $all_dests[] = $d;
      }
      foreach (array_keys($totals['by_dest']) as $d) {
          if (!in_array($d, $all_dests) && $totals['by_dest'][$d] > 0) $all_dests[] = $d;
      }
  }

  $base_params = ['mode'=>$mode,'year'=>$year,'month'=>$month,'from'=>$range_from,'to'=>$range_to,'agent'=>$agent_filter];
?>

<?php if (!$has_data): ?>
  <div class="empty-state">
    <div class="icon">📊</div>
    <p>No requests found for this period.</p>
  </div>
<?php else: ?>

<!-- KPI row (Sales Report only) -->
<?php if ($report_type === 'sales'): ?>
<div class="stat-grid" style="margin-bottom:20px">
  <div class="stat-card blue">
    <div class="stat-label">Received</div>
    <div class="stat-value"><?= $totals['total'] ?></div>
  </div>
  <div class="stat-card green">
    <div class="stat-label">Confirmed</div>
    <div class="stat-value green"><?= $totals['confirmed'] ?></div>
  </div>
  <div class="stat-card amber">
    <div class="stat-label">Sales Rate</div>
    <div class="stat-value"><?= $totals['rate'] ?>%</div>
  </div>
  <?php if (!$is_history): ?>
  <div class="stat-card green">
    <div class="stat-label">Sales Amount</div>
    <div class="stat-value" style="font-size:1.3rem">$<?= number_format($totals['sales_amount'],0) ?></div>
  </div>
  <div class="stat-card blue">
    <div class="stat-label">PAX (Booked)</div>
    <div class="stat-value"><?= $totals['booked_pax'] ?></div>
  </div>
  <?php if (defined('SHOW_COMMISSIONS') && SHOW_COMMISSIONS): ?>
  <div class="stat-card amber">
    <div class="stat-label">Total Comm</div>
    <div class="stat-value" style="font-size:1.3rem">$<?= number_format($totals['commission_total'],0) ?></div>
  </div>
  <?php endif; ?>
  <?php foreach ($all_dests as $d): ?>
  <div class="stat-card">
    <div class="stat-label"><?= h($d) ?></div>
    <div class="stat-value" style="font-size:1.4rem"><?= $totals['by_dest'][$d] ?? 0 ?></div>
  </div>
  <?php endforeach; ?>
  <?php else: ?>
  <div class="stat-card" style="border-left:4px solid #e05c1a;">
    <div class="stat-label">In Progress</div>
    <div class="stat-value" style="color:#e05c1a"><?= $totals['in_progress'] ?></div>
  </div>
  <div class="stat-card" style="border-left:4px solid #1a6bb3;">
    <div class="stat-label">Balance Due</div>
    <div class="stat-value" style="color:#1a6bb3"><?= $totals['balance_due'] ?></div>
  </div>
  <div class="stat-card" style="border-left:4px solid var(--red);">
    <div class="stat-label">Cancelled</div>
    <div class="stat-value" style="color:var(--red)"><?= $totals['cancelled'] ?></div>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- Detail table -->
<div class="table-wrap">
  <table>
    <thead>
      <tr style="background:var(--green);color:white">
        <th style="background:var(--green);color:white;font-size:.72rem">Agent</th>
        <?php if (!$is_history):
          $th_cols = [
              'total'            => 'Received',
              'confirmed'        => 'Confirmed',
              'rate'             => 'Sales Rate',
              'sales_amount'     => 'Sales Amount',
              'booked_pax'       => 'PAX',
              'commission_total' => 'Total Comm',
          ];
        else:
          $th_cols = [
              'total'       => 'Total Requests',
              'confirmed'   => 'Confirmed',
              'rate'        => 'Conv. Rate',
              'in_progress' => 'In Progress',
              'balance_due' => 'Balance Due',
              'cancelled'   => 'Cancelled',
          ];
        endif;
        if (!(defined('SHOW_COMMISSIONS') && SHOW_COMMISSIONS)) unset($th_cols['commission_total']);
        foreach ($th_cols as $col => $label): ?>
        <th style="background:var(--green);color:white;font-size:.72rem;text-align:right;white-space:nowrap;cursor:pointer"
            onclick="location.href='<?= sortUrl($col, $sort, $dir, $base_params) ?>'">
          <?= $label ?><?= sortArrow($col, $sort, $dir) ?>
        </th>
        <?php endforeach; ?>
        <?php if (!$is_history): foreach ($all_dests as $d): ?>
          <th style="background:var(--green);color:white;font-size:.72rem;text-align:right"><?= h($d) ?></th>
        <?php endforeach; endif; ?>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($rows as $r):
        if ($r['total'] === 0) continue;
        if (!$is_history) {
            $req_url = 'requests.php?' . http_build_query([
                'agent' => $r['agent_id'], 'date_from' => $report_from,
                'date_to' => $report_to, 'year' => 0, 'month' => 0,
            ]);
        }
      ?>
      <tr <?= !$is_history ? "style=\"cursor:pointer\" onclick=\"window.open('".h($req_url)."','_blank')\"" : '' ?>
          <?= !$is_history ? "onmouseenter=\"this.style.background='#f0f7f0'\" onmouseleave=\"this.style.background=''\"" : '' ?>>
        <td style="font-weight:600">
          <?= h($r['agent']) ?>
          <?= !$is_history ? '<span style="font-size:.65rem;color:var(--grey-mid);margin-left:4px">↗</span>' : '' ?>
        </td>
        <td class="text-right">
          <?php if (!$is_history): ?>
            <a href="<?= h($req_url) ?>" target="_blank" rel="noopener" onclick="event.stopPropagation()"
               style="text-decoration:none;font-weight:600;color:#1a6bb3;cursor:pointer"><?= $r['total'] ?></a>
          <?php else: ?>
            <?= $r['total'] ?>
          <?php endif; ?>
        </td>
        <td class="text-right">
          <?php if (!$is_history && $r['confirmed'] > 0):
            $booked_url = 'requests.php?' . http_build_query([
                'status' => 'Booked', 'agent' => $r['agent_id'],
                'date_from' => $report_from, 'date_to' => $report_to,
                'date_field' => 'confirmation_date', 'year' => 0,
            ]); ?>
            <a href="<?= h($booked_url) ?>" target="_blank" rel="noopener" onclick="event.stopPropagation()" style="text-decoration:none">
              <span class="badge status-booked" style="cursor:pointer"><?= $r['confirmed'] ?></span>
            </a>
          <?php elseif ($r['confirmed'] > 0): ?>
            <span class="badge status-booked"><?= $r['confirmed'] ?></span>
          <?php else: ?>
            <span class="text-muted">0</span>
          <?php endif; ?>
        </td>
        <td class="text-right">
          <?php // booked in period / received: company average ~20% (Oct 2025–Sep 2026)
                $rate_color = $r['rate'] >= 20 ? 'var(--green)' : ($r['rate'] >= 10 ? 'var(--amber)' : 'var(--grey-mid)'); ?>
          <span style="font-weight:700;color:<?= $rate_color ?>"><?= $r['rate'] ?>%</span>
        </td>
        <?php if (!$is_history): ?>
        <td class="text-right text-green"><?= $r['sales_amount'] > 0 ? '$'.number_format($r['sales_amount'],0) : '—' ?></td>
        <td class="text-right text-muted"><?= $r['booked_pax'] > 0 ? $r['booked_pax'] : '—' ?></td>
        <?php if (defined('SHOW_COMMISSIONS') && SHOW_COMMISSIONS): ?>
        <td class="text-right text-green"><?= $r['commission_total'] > 0 ? '$'.number_format($r['commission_total'],0) : '—' ?></td>
        <?php endif; ?>
        <?php foreach ($all_dests as $d): ?>
          <td class="text-right text-muted"><?= $r['by_dest'][$d] ?? 0 ?: '—' ?></td>
        <?php endforeach; ?>
        <?php else: ?>
        <td class="text-right text-muted"><?= $r['in_progress'] > 0 ? $r['in_progress'] : '—' ?></td>
        <td class="text-right" style="color:#1a6bb3"><?= $r['balance_due'] > 0 ? $r['balance_due'] : '—' ?></td>
        <td class="text-right" style="color:var(--red)"><?= $r['cancelled'] > 0 ? $r['cancelled'] : '—' ?></td>
        <?php endif; ?>
      </tr>
      <?php endforeach; ?>

      <!-- TOTALS ROW -->
      <tr style="background:var(--off-white);font-weight:700;border-top:2px solid var(--grey-lt)">
        <td>TOTAL</td>
        <td class="text-right">
          <?php if (!$is_history):
            $all_recv_url = 'requests.php?' . http_build_query([
                'agent' => 0, 'date_from' => $report_from, 'date_to' => $report_to,
                'year' => 0, 'month' => 0,
            ]); ?>
            <a href="<?= h($all_recv_url) ?>" target="_blank" rel="noopener"
               style="text-decoration:none;font-weight:700;color:#1a6bb3"><?= $totals['total'] ?></a>
          <?php else: ?>
            <?= $totals['total'] ?>
          <?php endif; ?>
        </td>
        <td class="text-right">
          <?php if (!$is_history):
            $all_booked_url = 'requests.php?' . http_build_query([
                'status' => 'Booked', 'agent' => 0,
                'date_from' => $report_from, 'date_to' => $report_to, 'year' => 0,
            ]); ?>
            <a href="<?= h($all_booked_url) ?>" target="_blank" rel="noopener" style="text-decoration:none">
              <span class="badge status-booked" style="cursor:pointer"><?= $totals['confirmed'] ?></span>
            </a>
          <?php else: ?>
            <span class="badge status-booked"><?= $totals['confirmed'] ?></span>
          <?php endif; ?>
        </td>
        <td class="text-right" style="color:var(--green)"><?= $totals['rate'] ?>%</td>
        <?php if (!$is_history): ?>
        <td class="text-right text-green" style="font-weight:700">$<?= number_format($totals['sales_amount'],0) ?></td>
        <td class="text-right" style="font-weight:700"><?= $totals['booked_pax'] ?></td>
        <?php if (defined('SHOW_COMMISSIONS') && SHOW_COMMISSIONS): ?>
        <td class="text-right text-green" style="font-weight:700">$<?= number_format($totals['commission_total'],0) ?></td>
        <?php endif; ?>
        <?php foreach ($all_dests as $d): ?>
          <td class="text-right"><?= $totals['by_dest'][$d] ?? 0 ?></td>
        <?php endforeach; ?>
        <?php else: ?>
        <td class="text-right" style="color:#e05c1a"><?= $totals['in_progress'] ?></td>
        <td class="text-right" style="color:#1a6bb3"><?= $totals['balance_due'] ?></td>
        <td class="text-right" style="color:var(--red)"><?= $totals['cancelled'] ?></td>
        <?php endif; ?>
      </tr>
    </tbody>
  </table>
</div>

<?php endif; ?>
<?php endif; ?>

<!-- ── TRAVEL PERIOD TABLE ─────────────────────────────────────── -->
<?php if ($report_type === 'travel' && !$is_history && $travel_summary !== null): ?>

<?php if ($travel_no_date > 0): ?>
<div style="background:#fff8e1;border:1px solid #ffe082;border-radius:8px;padding:10px 16px;margin-bottom:16px;font-size:.82rem;color:#6d4c00;">
  ⚠️ <strong><?= $travel_no_date ?></strong> Booked request<?= $travel_no_date > 1 ? 's have' : ' has' ?> no Start Date set and are excluded from this report.
  <a href="requests.php?status=Booked" style="color:var(--red);margin-left:8px">Review →</a>
</div>
<?php endif; ?>

<?php if ($travel_summary['totals']['trips'] === 0): ?>
  <div class="empty-state">
    <div class="icon">✈️</div>
    <p>No trips starting in <?= $month_names[$month] ?> <?= $year ?>.</p>
  </div>
<?php else: ?>

<!-- KPI row -->
<div class="stat-grid" style="margin-bottom:20px">
  <div class="stat-card blue">
    <div class="stat-label">Trips</div>
    <div class="stat-value"><?= $travel_summary['totals']['trips'] ?></div>
  </div>
  <div class="stat-card blue">
    <div class="stat-label">PAX</div>
    <div class="stat-value"><?= $travel_summary['totals']['pax'] ?></div>
  </div>
  <div class="stat-card green">
    <div class="stat-label">Sales Amount</div>
    <div class="stat-value" style="font-size:1.3rem">$<?= number_format($travel_summary['totals']['sales'], 0) ?></div>
  </div>
</div>

<!-- Detail table -->
<div class="table-wrap">
  <table>
    <thead>
      <tr style="background:var(--green);color:white">
        <th style="background:var(--green);color:white;font-size:.72rem">Agent</th>
        <th style="background:var(--green);color:white;font-size:.72rem;text-align:right">Trips</th>
        <th style="background:var(--green);color:white;font-size:.72rem;text-align:right">PAX</th>
        <th style="background:var(--green);color:white;font-size:.72rem;text-align:right">Sales Amount</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($travel_summary['rows'] as $r): ?>
        <?php if ($r['trips'] === 0) continue; ?>
        <tr>
          <td style="font-weight:600"><?= h($r['name']) ?></td>
          <td style="text-align:right"><?= $r['trips'] ?></td>
          <td style="text-align:right"><?= $r['pax'] ?: '—' ?></td>
          <td style="text-align:right;color:var(--green);font-weight:600">$<?= number_format($r['sales'], 0) ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
    <tfoot>
      <tr style="font-weight:700;border-top:2px solid var(--grey-lt)">
        <td style="font-weight:700">Total</td>
        <td style="text-align:right;font-weight:700"><?= $travel_summary['totals']['trips'] ?></td>
        <td style="text-align:right;font-weight:700"><?= $travel_summary['totals']['pax'] ?></td>
        <td style="text-align:right;font-weight:700;color:var(--green)">$<?= number_format($travel_summary['totals']['sales'], 0) ?></td>
      </tr>
    </tfoot>
  </table>
</div>

<?php endif; ?>

<?php endif; ?>

<!-- ── SALES BY NETWORK / CHANNEL / AGENCY (Sales Report and Travel Period) ── -->
<?php if ($channels !== null && $channels['total'] > 0):
  $ct  = $channels['total'];
  $pct = fn($v) => number_format($ct > 0 ? $v / $ct * 100 : 0, 1, '.', '');
  $ppx = fn($c) => $c['pax'] > 0 ? '$' . number_format($c['sales'] / $c['pax'], 0) : '—';
  $th  = 'background:var(--green);color:white;font-size:.72rem';
  $ch_rows = [
      ['label' => 'Agencies',        'c' => $channels['agency'], 'color' => '#1a6bb3', 'sub' => false],
      ['label' => 'Direct clients',  'c' => $channels['direct'], 'color' => 'var(--green)', 'sub' => false],
      ['label' => 'of which SB',     'c' => $channels['sb'],     'color' => 'var(--green)', 'sub' => true],
  ];
  if ($channels['unknown']['n'] > 0)
      $ch_rows[] = ['label' => 'Not classified', 'c' => $channels['unknown'], 'color' => 'var(--grey-mid)', 'sub' => false];
  $nw = $channels['network'];
  $net_rows = [
      ['label' => 'Savannah',                'c' => $nw['savannah'],     'color' => 'var(--green)', 'sub' => false],
      ['label' => 'direct clients (incl. SB)', 'c' => $nw['sav_direct'], 'color' => 'var(--green)', 'sub' => true],
      ['label' => 'Savannah agencies',       'c' => $nw['sav_agency'],   'color' => 'var(--green)', 'sub' => true],
      ['label' => 'Promoservice',            'c' => $nw['promoservice'], 'color' => '#e05c1a',      'sub' => false],
      ['label' => 'Lamprati',                'c' => $nw['lamprati'],     'color' => '#1a6bb3',      'sub' => false],
      ['label' => 'Elena',                   'c' => $nw['elena'],        'color' => '#7c3aed',      'sub' => false],
  ];
  $ag_rows = $channels['agencies'];
  $ag_top  = 15;
?>
<!-- Sales by network / channel / agency -->
<h3 style="font-family:'Merriweather',serif;font-size:1rem;margin:28px 0 4px">Sales by network</h3>
<p style="font-size:.75rem;color:var(--grey-mid);margin:0 0 10px">
  Same bookings as the Sales Amount above (Booked, <?= $report_type === 'travel' ? 'by start date' : 'by confirmation date' ?>). Promoservice / Lamprati / Elena = the agency's type
  in Agencies (-PS / -LAM / -ELE); everything else, direct clients included, is Savannah.
</p>
<?php $ch_tables = [['rows' => $net_rows, 'first' => 'Network'], ['rows' => $ch_rows, 'first' => 'Channel']];
foreach ($ch_tables as $ti => $tbl): if ($ti === 1): ?>
<h3 style="font-family:'Merriweather',serif;font-size:1rem;margin:0 0 4px">Sales by channel</h3>
<p style="font-size:.75rem;color:var(--grey-mid);margin:0 0 10px">SB bookings count as direct clients.</p>
<?php endif; ?>
<div class="table-wrap" style="margin-bottom:20px">
  <table>
    <thead><tr>
      <th style="<?= $th ?>"><?= $tbl['first'] ?></th>
      <th style="<?= $th ?>;text-align:right">Bookings</th>
      <th style="<?= $th ?>;text-align:right">Sales Amount</th>
      <th style="<?= $th ?>;min-width:160px">Share</th>
      <th style="<?= $th ?>;text-align:right">PAX</th>
      <th style="<?= $th ?>;text-align:right">$ / PAX</th>
    </tr></thead>
    <tbody>
    <?php foreach ($tbl['rows'] as $cr): $c = $cr['c']; $p = $pct($c['sales']); ?>
      <tr<?= $cr['sub'] ? ' style="color:var(--grey-mid);font-size:.85em"' : '' ?>>
        <td style="<?= $cr['sub'] ? 'padding-left:26px' : 'font-weight:600' ?>"><?= $cr['sub'] ? '↳ ' : '' ?><?= h($cr['label']) ?></td>
        <td class="text-right"><?= $c['n'] ?: '—' ?></td>
        <td class="text-right<?= $cr['sub'] ? '' : ' text-green' ?>"><?= $c['sales'] > 0 ? '$' . number_format($c['sales'], 0) : '—' ?></td>
        <td>
          <div style="display:flex;align-items:center;gap:8px">
            <div style="flex:1;height:8px;background:var(--grey-lt);border-radius:4px;overflow:hidden">
              <div style="width:<?= $p ?>%;height:100%;background:<?= $cr['color'] ?>;opacity:<?= $cr['sub'] ? '.5' : '1' ?>"></div>
            </div>
            <span style="min-width:42px;text-align:right;font-weight:<?= $cr['sub'] ? '400' : '700' ?>"><?= $p ?>%</span>
          </div>
        </td>
        <td class="text-right text-muted"><?= $c['pax'] ?: '—' ?></td>
        <td class="text-right text-muted"><?= $ppx($c) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endforeach; ?>

<?php if ($ag_rows): ?>
<h3 style="font-family:'Merriweather',serif;font-size:1rem;margin:0 0 4px">Sales by agency</h3>
<p style="font-size:.75rem;color:var(--grey-mid);margin:0 0 10px">
  <?= count($ag_rows) ?> agencies with <?= $report_type === 'travel' ? 'trips starting' : 'bookings' ?> in the period<?php
  $top10 = array_sum(array_column(array_slice($ag_rows, 0, 10), 'sales'));
  if (count($ag_rows) > 10): ?> · top 10 = <?= $pct($top10) ?>% of all sales<?php endif; ?>.
</p>
<div class="table-wrap">
  <table>
    <thead><tr>
      <th style="<?= $th ?>;text-align:right;width:36px">#</th>
      <th style="<?= $th ?>;min-width:220px">Agency</th>
      <th style="<?= $th ?>;text-align:right">Bookings</th>
      <th style="<?= $th ?>;text-align:right">Sales Amount</th>
      <th style="<?= $th ?>;text-align:right">% of all sales</th>
      <th style="<?= $th ?>;text-align:right" title="Running total of the agencies down to this row">Cumulative</th>
      <th style="<?= $th ?>;text-align:right">PAX</th>
      <th style="<?= $th ?>;text-align:right">$ / PAX</th>
    </tr></thead>
    <tbody>
    <?php $cum = 0; foreach ($ag_rows as $i => $a): $cum += (float)$a['sales']; ?>
      <tr class="<?= $i >= $ag_top ? 'ag-more' : '' ?>"<?= $i >= $ag_top ? ' style="display:none"' : '' ?>>
        <td class="text-right text-muted"><?= $i + 1 ?></td>
        <td style="font-weight:600"><?= $a['agency_id'] ? h($a['nome'] ?? ('#' . $a['agency_id'])) : '<span class="text-muted">Agency not in the list</span>' ?></td>
        <td class="text-right"><?= (int)$a['n'] ?></td>
        <td class="text-right text-green">$<?= number_format((float)$a['sales'], 0) ?></td>
        <td class="text-right" style="font-weight:700"><?= $pct((float)$a['sales']) ?>%</td>
        <td class="text-right text-muted"><?= $pct($cum) ?>%</td>
        <td class="text-right text-muted"><?= (int)$a['pax'] ?: '—' ?></td>
        <td class="text-right text-muted"><?= $ppx(['sales' => (float)$a['sales'], 'pax' => (int)$a['pax']]) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php if (count($ag_rows) > $ag_top): ?>
<button type="button" class="btn btn-outline btn-sm" style="margin-top:8px" id="agMoreBtn"
        onclick="var s=this.dataset.open!=='1';document.querySelectorAll('tr.ag-more').forEach(function(t){t.style.display=s?'':'none'});this.dataset.open=s?'1':'0';this.textContent=s?'Show top <?= $ag_top ?> only':'Show all <?= count($ag_rows) ?> agencies'">
  Show all <?= count($ag_rows) ?> agencies
</button>
<?php endif; ?>
<?php endif; ?>
<?php endif; /* channels */ ?>

<?php include 'includes/footer.php'; ?>

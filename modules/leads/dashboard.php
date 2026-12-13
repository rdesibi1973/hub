<?php

require_once 'config.php';
requireLogin();
if (isLeadsRestricted()) { header('Location: requests.php'); exit; }
$pageTitle = 'Dashboard';

date_default_timezone_set('Africa/Dar_es_Salaam');   // "today" / YTD must follow Arusha, not the US server

// ── Period resolution: one date range, default YTD ───────────────
// ?from=YYYY-MM-DD&to=YYYY-MM-DD. Presets (YTD, full year, single months) just fill the range.
$today = date('Y-m-d');
$curY  = (int)date('Y');
$isYmd = function ($s) {
    if (!is_string($s) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) return false;
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
};
$start = $_GET['from'] ?? '';
$end   = $_GET['to']   ?? '';
if (!$isYmd($start) || !$isYmd($end)) { $start = "$curY-01-01"; $end = $today; }
if ($start > $end) [$start, $end] = [$end, $start];

// Presets: [label, from, to]
$presets = [
    'ytd'      => ["YTD $curY",              "$curY-01-01", $today],
    'ytd_prev' => ['YTD ' . ($curY - 1),     ($curY - 1) . '-01-01', ($curY - 1) . substr($today, 4)],
    'year_prev'=> ['Full Year ' . ($curY - 1), ($curY - 1) . '-01-01', ($curY - 1) . '-12-31'],
];
if ($presets['ytd_prev'][2] === ($curY - 1) . '-02-29' && !checkdate(2, 29, $curY - 1)) $presets['ytd_prev'][2] = ($curY - 1) . '-02-28';
$activePreset = null;
foreach ($presets as $k => $p) if ($p[1] === $start && $p[2] === $end) { $activePreset = $k; break; }

// Month quick-picks: this year up to the current month, then all of last year (newest first)
$monthOpts = [];
foreach ([$curY, $curY - 1] as $y) {
    $lastM = $y === $curY ? (int)date('n') : 12;
    for ($mm = $lastM; $mm >= 1; $mm--) {
        $f = sprintf('%04d-%02d-01', $y, $mm);
        $monthOpts[$y][] = [date('F Y', strtotime($f)), $f, date('Y-m-t', strtotime($f))];
    }
}
$isFullMonth = substr($start, 8) === '01' && $end === date('Y-m-t', strtotime($start));

// Human label for the range
$fmt = fn($d, $withYear = true) => date($withYear ? 'j M Y' : 'j M', strtotime($d));
if ($activePreset === 'ytd') {
    $periodLabel = "YTD $curY (1 Jan – " . $fmt($end, false) . ')';
} elseif ($isFullMonth) {
    $periodLabel = date('F Y', strtotime($start));
} elseif (substr($start, 5) === '01-01' && substr($end, 5) === '12-31' && substr($start, 0, 4) === substr($end, 0, 4)) {
    $periodLabel = 'Full Year ' . substr($start, 0, 4);
} elseif ($activePreset === 'ytd_prev') {
    $periodLabel = 'YTD ' . ($curY - 1) . ' (1 Jan – ' . $fmt($end, false) . ')';
} else {
    $periodLabel = $fmt($start, substr($start, 0, 4) !== substr($end, 0, 4)) . ' – ' . $fmt($end);
}

$db = db();

// Provisional bookings (folder _PROVISIONAL, includes/sales_service.php) are not sold: left out and shown apart,
// unless "Include provisional" (?prov=1) is on — same rule as reports.php.
require_once __DIR__ . '/includes/sales_service.php';
$incProv = sales_include_prov_param();

// ── Stats ────────────────────────────────────────────────────────
// received → date_received; booked/value → sale date (confirmation date, or the day the folder left
// _PROVISIONAL — closed in the period, whenever received) — same split as reports.php
$total = $db->prepare("SELECT COUNT(*) FROM requests WHERE date_received BETWEEN ? AND ?");
$total->execute([$start, $end]);
$totalCount = (int)$total->fetchColumn();

$salesPer    = sales_period($db, $start, $end, 'sale', $incProv);
$soldSum     = sales_sum($salesPer['sold']);
$provSum     = sales_sum($salesPer['prov']);
$bookedCount = $soldSum['n'];

// Sales rate = booked in the period (confirmation_date, whenever received) /
// received in the period. STAFF excluded from both, as in reports.php.
$recvNoStaff = $db->prepare("SELECT COUNT(*) FROM requests WHERE date_received BETWEEN ? AND ? AND (practice_code NOT LIKE '%-STAFF%' OR practice_code IS NULL)");
$recvNoStaff->execute([$start, $end]);
$convRecv  = (int)$recvNoStaff->fetchColumn();
$salesRate = $convRecv > 0 ? round($bookedCount / $convRecv * 100, 1) : 0;

$totalValue = (float)$soldSum['sales'];

$comm = $db->prepare("SELECT COALESCE(SUM(commission_usd),0) FROM requests WHERE date_received BETWEEN ? AND ?");
$comm->execute([$start, $end]);
$totalComm = (float)$comm->fetchColumn();

$lost = $db->prepare("SELECT COUNT(*) FROM requests WHERE status='Lost' AND date_received BETWEEN ? AND ?");
$lost->execute([$start, $end]);
$lostCount = (int)$lost->fetchColumn();

// ── Per-agent breakdown — sorted by total requests received ──────
// total/comm by date_received, booked by sale date (may exceed total), provisional apart. Deactivated sellers too
// (what they sold stays counted): agents with nothing in the period are dropped below.
$byAgent = $db->prepare("
    SELECT a.id, IF(a.active = 1, a.name, CONCAT(a.name, ' (inactive)')) AS name,
           (SELECT COUNT(*) FROM requests r
             WHERE r.agent_id = a.id AND r.date_received BETWEEN ? AND ?) AS total,
           (SELECT COALESCE(SUM(r.commission_usd),0) FROM requests r
             WHERE r.agent_id = a.id AND r.date_received BETWEEN ? AND ?) AS comm
    FROM agents a
");
$byAgent->execute([$start, $end, $start, $end]);
$soldBy = array_map('count', sales_group($salesPer['sold'], fn($r) => (int)$r['agent_id']));
$provBy = array_map('count', sales_group($salesPer['prov'], fn($r) => (int)$r['agent_id']));
$agentRows = [];
foreach ($byAgent->fetchAll() as $row) {
    $row['booked'] = $soldBy[(int)$row['id']] ?? 0;
    $row['prov']   = $provBy[(int)$row['id']] ?? 0;
    if ((int)$row['total'] > 0 || $row['booked'] > 0 || $row['prov'] > 0) $agentRows[] = $row;
}
usort($agentRows, fn($a, $b) => [(int)$b['total'], $b['booked']] <=> [(int)$a['total'], $a['booked']]);

$maxTotal = $agentRows
    ? max(1, ...array_map(fn($r) => max((int)$r['total'], (int)$r['booked']), $agentRows))
    : 1;

// ── Recent requests (last 10) ────────────────────────────────────
$recent = $db->query("
    SELECT r.*, a.name AS agent_name
    FROM requests r
    LEFT JOIN agents a ON a.id = r.agent_id
    ORDER BY r.created_at DESC
    LIMIT 10
")->fetchAll();

// ── URL helper ───────────────────────────────────────────────────
function rangeUrl($from, $to) {
    return '?' . http_build_query(['from' => $from, 'to' => $to] + (sales_include_prov_param() ? ['prov' => 1] : []));
}

include 'includes/header.php';
?>

<style>
.dash-filter-bar {
  display: flex; align-items: center; gap: 14px; flex-wrap: wrap;
  margin-bottom: 20px;
}
.dash-filter-bar label {
  font-size: .7rem; font-weight: 700; text-transform: uppercase;
  letter-spacing: .1em; color: var(--grey-mid);
}
.dash-filter-bar select, .dash-filter-bar input[type=date] {
  font-family: 'Open Sans', sans-serif; font-size: .85rem; font-weight: 600;
  padding: 7px 12px; border: 1.5px solid var(--grey-lt); border-radius: 7px;
  background: var(--white); color: var(--black); cursor: pointer; transition: border-color .15s;
}
.dash-filter-bar select:focus, .dash-filter-bar input[type=date]:focus { outline: none; border-color: var(--red); }
.dash-filter-bar input[type=date] { cursor: text; padding: 6px 10px; }
.dash-range-form { display: flex; align-items: center; gap: 8px; margin: 0; }
.period-toggle { display: flex; background: var(--grey-lt); border-radius: 7px; overflow: hidden; }
.period-toggle a {
  font-size: .72rem; font-weight: 700; text-transform: uppercase;
  letter-spacing: .07em; padding: 7px 14px; text-decoration: none;
  color: var(--grey-dk); transition: all .15s;
}
.period-toggle a.active { background: var(--red-dk); color: var(--white); border-radius: 6px; }
.period-toggle a:hover:not(.active) { background: #ddd; }
.dash-filter-sep { width: 1px; height: 24px; background: var(--grey-lt); }
.bbar-wrap {
  position: relative; flex: 1; height: 8px;
  background: var(--grey-lt); border-radius: 3px; overflow: hidden;
}
.bbar-total { position: absolute; left:0; top:0; bottom:0; background: #d8e8d8; border-radius:3px; }
.bbar-booked { position: absolute; left:0; top:0; bottom:0; background: var(--green); border-radius:3px; }
.sales-rate {
  display: inline-block; margin-left: 6px; padding: 1px 6px; border-radius: 9px;
  font-size: .68rem; font-weight: 700; color: var(--green); background: #e6efe6;
  vertical-align: 1px;
}
</style>

<div class="page-header">
  <div>
    <h2>Dashboard</h2>
    <div class="sub"><?= h($periodLabel) ?> · as of <?= date('d M Y') ?></div>
  </div>
  <a href="request_add.php" class="btn btn-red">+ New Request</a>
</div>

<!-- PERIOD FILTER BAR — one date range; presets and months just fill it -->
<div class="dash-filter-bar">
  <div class="period-toggle">
    <?php foreach ($presets as $k => $p): ?>
      <a href="<?= rangeUrl($p[1], $p[2]) ?>" class="<?= $activePreset === $k ? 'active' : '' ?>"><?= h($p[0]) ?></a>
    <?php endforeach; ?>
  </div>

  <div class="dash-filter-sep"></div>

  <label>Month</label>
  <select autocomplete="off" onchange="if (this.value) location.href = this.value">
    <option value="">—</option>
    <?php foreach ($monthOpts as $y => $opts): ?>
      <optgroup label="<?= $y ?>">
        <?php foreach ($opts as $o): ?>
          <option value="<?= h(rangeUrl($o[1], $o[2])) ?>" <?= $o[1] === $start && $o[2] === $end ? 'selected' : '' ?>><?= h($o[0]) ?></option>
        <?php endforeach; ?>
      </optgroup>
    <?php endforeach; ?>
  </select>

  <div class="dash-filter-sep"></div>

  <form method="get" class="dash-range-form">
    <label for="dash-from">From</label>
    <input type="date" id="dash-from" name="from" value="<?= h($start) ?>" autocomplete="off" required>
    <label for="dash-to">To</label>
    <input type="date" id="dash-to" name="to" value="<?= h($end) ?>" autocomplete="off" required>
    <?php if ($incProv): ?><input type="hidden" name="prov" value="1"><?php endif; ?>
    <button type="submit" class="btn btn-outline btn-sm">Apply</button>
  </form>

  <div class="dash-filter-sep"></div>

  <a href="?<?= h(http_build_query(['from' => $start, 'to' => $end] + ($incProv ? [] : ['prov' => 1]))) ?>" role="switch" aria-checked="<?= $incProv ? 'true' : 'false' ?>"
     title="Provisional bookings: folder _PROVISIONAL, rooms held but not confirmed by the client — not sold unless this is on"
     style="display:inline-flex;align-items:center;gap:6px;font-size:.78rem;font-weight:600;color:var(--grey-dk);text-decoration:none">
    <span style="display:inline-block;width:14px;height:14px;border:1.5px solid <?= $incProv ? '#B26A00' : 'var(--grey-mid)' ?>;border-radius:3px;background:<?= $incProv ? '#B26A00' : 'transparent' ?>;color:#fff;font-size:11px;line-height:12px;text-align:center"><?= $incProv ? '✓' : '' ?></span>
    Include provisional
  </a>
</div>

<script>
// Back/forward cache can restore stale filter values: reload to resync with the URL
window.addEventListener('pageshow', function (e) { if (e.persisted) location.reload(); });
</script>

<!-- STAT CARDS -->
<div class="stat-grid">
  <div class="stat-card blue">
    <div class="stat-label">Requests Received</div>
    <div class="stat-value"><?= $totalCount ?></div>
    <div class="stat-sub"><?= h($periodLabel) ?></div>
  </div>
  <div class="stat-card green">
    <div class="stat-label">Booked</div>
    <div class="stat-value green"><?= $bookedCount ?></div>
    <div class="stat-sub"><?= $lostCount ?> lost</div>
  </div>
  <div class="stat-card amber">
    <div class="stat-label">Sales Rate</div>
    <div class="stat-value"><?= $salesRate ?>%</div>
    <div class="stat-sub"><?= $bookedCount ?> booked / <?= $convRecv ?> received</div>
  </div>
  <div class="stat-card green">
    <div class="stat-label">Value Sold</div>
    <div class="stat-value" style="font-size:1.35rem">$<?= number_format($totalValue, 0) ?></div>
    <div class="stat-sub">USD confirmed<?= $incProv && $provSum['n'] ? ' (incl. provisional)' : '' ?></div>
  </div>
  <?php if ($provSum['n'] > 0): ?>
  <div class="stat-card" style="border-left:4px solid #B26A00" title="Booked only to hold the rooms (folder _PROVISIONAL), not confirmed by the client">
    <div class="stat-label"><?= $incProv ? 'of which provisional' : 'Provisional (not confirmed)' ?></div>
    <div class="stat-value" style="font-size:1.35rem;color:#B26A00">$<?= number_format($provSum['sales'], 0) ?></div>
    <div class="stat-sub"><?= $provSum['n'] ?> booking<?= $provSum['n'] > 1 ? 's' : '' ?> · <?= $provSum['pax'] ?> pax<?= $incProv ? '' : ' — not in Booked / Value Sold' ?></div>
  </div>
  <?php endif; ?>
</div>

<!-- AGENT BREAKDOWN + RECENT -->
<div style="display:grid;grid-template-columns:1fr 2fr;gap:20px;align-items:start">

  <div class="breakdown-card">
    <h3>By Agent — <?= h($periodLabel) ?></h3>
    <div style="font-size:.63rem;color:var(--grey-mid);margin-bottom:10px;text-transform:uppercase;letter-spacing:.07em;">
      Ordered by requests &nbsp;·&nbsp; <span style="color:var(--green);">■</span> booked &nbsp;/ total &nbsp;·&nbsp; % = sales rate
    </div>
    <?php if ($agentRows): ?>
      <?php foreach ($agentRows as $row):
        $totalPct  = round($row['total'] / $maxTotal * 100);
        $bookedPct = round($row['booked'] / $maxTotal * 100);
        $salesRate = $row['total'] > 0 ? round($row['booked'] / $row['total'] * 100) : 0;
      ?>
      <div class="breakdown-row">
        <span class="breakdown-agent"><?= h($row['name']) ?>
          <span class="sales-rate" title="Sales rate: booked / total requests"><?= $salesRate ?>%</span></span>
        <div class="bbar-wrap">
          <div class="bbar-total"  style="width:<?= $totalPct  ?>%"></div>
          <div class="bbar-booked" style="width:<?= $bookedPct ?>%"></div>
        </div>
        <span class="breakdown-val"><?= $row['booked'] ?> / <?= $row['total'] ?><?php if ($row['prov'] > 0): ?>
          <span style="color:#B26A00;font-size:.85em" title="<?= $incProv ? 'of which' : 'plus' ?> <?= $row['prov'] ?> provisional (not confirmed)">⏳<?= $row['prov'] ?></span><?php endif; ?></span>
      </div>
      <?php endforeach; ?>
    <?php else: ?>
      <div class="breakdown-row text-muted">No data for this period.</div>
    <?php endif; ?>
  </div>

  <div>
    <div class="section-label">Recent Requests</div>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Date</th><th>Customer</th><th>Agent</th><th>Status</th><th>Booked Date</th><th>Value (USD)</th>
          </tr>
        </thead>
        <tbody>
          <?php if ($recent): ?>
            <?php foreach ($recent as $r): ?>
            <tr>
              <td class="text-muted"><?= date('d M', strtotime($r['date_received'])) ?></td>
              <td>
                <a href="request_view.php?id=<?= $r['id'] ?>" style="color:var(--black);font-weight:600;text-decoration:none">
                  <?= h($r['customer_name']) ?>
                </a>
                <?php if ($r['practice_code']): ?>
                  <div style="font-size:.68rem;color:var(--grey-mid)"><?= h($r['practice_code']) ?></div>
                <?php endif; ?>
              </td>
              <td class="text-muted"><?= h($r['agent_name'] ?? '—') ?></td>
              <td><span class="badge <?= STATUSES[$r['status']] ?? '' ?>"><?= h($r['status']) ?></span></td>
              <td class="text-muted" style="white-space:nowrap;font-size:.78rem">
                <?php if ($r['status']==='Booked' && !empty($r['confirmation_date'])): ?>
                  <?= date('d M Y', strtotime($r['confirmation_date'])) ?>
                <?php else: ?>
                  —
                <?php endif; ?>
              </td>
              <td class="text-right"><?= $r['value_usd'] ? '$'.number_format($r['value_usd'],0) : '—' ?></td>
            </tr>
            <?php endforeach; ?>
          <?php else: ?>
            <tr><td colspan="5">
              <div class="empty-state"><div class="icon">📋</div><p>No requests yet.</p></div>
            </td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
    <a href="requests.php" class="btn btn-outline btn-sm">View all requests →</a>
  </div>
</div>

<?php include 'includes/footer.php'; ?>

<?php
require_once 'config.php';
require_once 'includes/timeline_service.php';   // Last activity column (request_timeline / request_summary)
require_once 'includes/booking_service.php';    // bs_lost_reasons_offered(), Parked (parked_service.php)
$pageTitle = 'Requests';
$db = db();
tl_schema($db);

// ── Staff: restrict to own requests ──────────────────────────────
$isStaff      = isLeadsRestricted();
$staffAgentId = $isStaff ? getStaffAgentId() : 0;

// ── Session-based filter persistence ────────────────────────────
require_once __DIR__ . '/../../includes/session_boot.php'; hub_session_boot();

// Default agent: current user's linked agent (if any), so "My Requests" opens pre-filtered
$myAgentId = 0;
if (!empty($_SESSION['user_id'])) {
    $agStmt = $db->prepare('SELECT agent_id FROM users WHERE id = ? LIMIT 1');
    $agStmt->execute([(int)$_SESSION['user_id']]);
    $myAgentId = (int)($agStmt->fetchColumn() ?: 0);
}

// Clear filters → restore personal defaults
if (isset($_GET['clear'])) {
    unset($_SESSION['req_filters']);
    header('Location: requests.php');
    exit;
}

// If any filter param is present in URL → save to session; otherwise restore
$filter_submitted = array_key_exists('q', $_GET) || array_key_exists('status', $_GET)
                 || array_key_exists('agent', $_GET) || array_key_exists('year', $_GET)
                 || array_key_exists('no_folder', $_GET) || array_key_exists('sort', $_GET)
                 || array_key_exists('date_from', $_GET) || array_key_exists('date_to', $_GET)
                 || array_key_exists('date_field', $_GET) || array_key_exists('sold', $_GET);

if ($filter_submitted) {
    $_SESSION['req_filters'] = [
        'q'         => trim($_GET['q']      ?? ''),
        'status'    => $_GET['status']      ?? '',
        'agent'     => (int)($_GET['agent'] ?? 0),
        'year'      => (int)($_GET['year']  ?? 0),
        'no_folder' => !empty($_GET['no_folder']),
        'sort'      => $_GET['sort'] ?? 'id_desc',
        'date_from' => $_GET['date_from']   ?? '',
        'date_to'   => $_GET['date_to']     ?? '',
        'date_field'=> $_GET['date_field']  ?? '',
        // From the Sales report: sold = Booked without provisional, prov = provisional only (sales_service.php)
        'sold'      => in_array($_GET['sold'] ?? '', ['sold', 'prov'], true) ? $_GET['sold'] : '',
    ];
}

// Build effective filter set — on first visit (no session) apply personal defaults
$f         = $_SESSION['req_filters'] ?? null;
$isFirstVisit = ($f === null);
if ($isFirstVisit) {
    $f = [
        'q'         => '',
        'status'    => '',
        'agent'     => $myAgentId,   // pre-select current user's agent
        'year'      => 0,            // all years
        'no_folder' => false,
        'sort'      => 'id_desc',    // newest assignment first
        'date_from' => '',
        'date_to'   => '',
        'date_field'=> '',
    ];
    $_SESSION['req_filters'] = $f;
}

$search    = $f['q']         ?? '';
$status    = $f['status']    ?? '';
$agent     = (int)($f['agent']    ?? 0);
$year      = (int)($f['year']     ?? 0);
$no_folder = !empty($f['no_folder']);
$sort      = $f['sort']      ?? 'id_desc';
$date_from = $f['date_from'] ?? '';
$date_to   = $f['date_to']   ?? '';
// Which date column the date_from/date_to range filters on.
// 'date_received' (default) for normal browsing; 'confirmation_date' when
// drilling in from the Sales report's Confirmed count (which is computed
// on confirmation_date, i.e. when the deal was closed).
$date_field = (($f['date_field'] ?? '') === 'confirmation_date')
            ? 'confirmation_date' : 'date_received';

$allowedSorts = [
    'id_desc'   => 'r.id DESC',
    'id_asc'    => 'r.id ASC',
    'date_desc' => 'r.date_received DESC, r.id DESC',
    'date_asc'  => 'r.date_received ASC,  r.id ASC',
    'activity_desc' => 'last_activity_raw DESC, r.id DESC',   // '1000-01-01' = no activity, sorts last
];
$orderBy = $allowedSorts[$sort] ?? $allowedSorts['id_desc'];

// Build query
$where  = ['1=1'];
$params = [];

if ($search) {
    $where[]  = '(r.customer_name LIKE ? OR r.practice_code LIKE ? OR r.email LIKE ?)';
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}
if ($status === '_open') {
    // Open = still in play: not Parked (waiting for the agency), Lost, Booked or Cancelled.
    $where[]  = "r.status IN ('Inquiry','Quoted','Hot-Quoted','Hot')";
} elseif ($status && array_key_exists($status, STATUSES)) {
    $where[]  = 'r.status = ?';
    $params[] = $status;
}
if ($agent === -1) {
    $where[]  = 'r.agent_id IS NULL';
} elseif ($agent > 0) {
    $where[]  = 'r.agent_id = ?';
    $params[] = $agent;
}
if ($year > 0 && !$search) {
    $where[]  = 'YEAR(r.date_received) = ?';
    $params[] = $year;
}
if ($date_from !== '') {
    $where[]  = "r.$date_field >= ?";
    $params[] = $date_from;
}
if ($date_to !== '') {
    $where[]  = "r.$date_field <= ?";
    $params[] = $date_to;
}
if ($no_folder) {
    $where[] = "(r.practice_code IS NULL OR r.practice_code = '')";
}
$sold_filter = $f['sold'] ?? '';
if ($sold_filter !== '') {
    require_once __DIR__ . '/includes/sales_service.php';
    $where[] = $sold_filter === 'prov' ? sales_prov_sql('r') : sales_sold_sql('r');
}

$sql = "
    SELECT r.*, a.name AS agent_name,
           (SELECT COUNT(*) FROM invoices inv WHERE inv.request_id = r.id) AS invoice_count,
           (SELECT id   FROM invoices inv WHERE inv.request_id = r.id ORDER BY id LIMIT 1) AS invoice_id,
           (SELECT invoice_number FROM invoices inv WHERE inv.request_id = r.id ORDER BY id LIMIT 1) AS invoice_number,
           (SELECT COUNT(*) FROM request_todos td WHERE td.request_id = r.id AND td.done = 0) AS pending_todos,
           (SELECT COUNT(*) FROM request_todos td WHERE td.request_id = r.id AND td.done = 0 AND td.due_at < NOW()) AS overdue_todos,
           GREATEST(COALESCE((SELECT MAX(tl.event_at) FROM request_timeline tl WHERE tl.request_id = r.id AND tl.hidden = 0), '1000-01-01'),
                    COALESCE(rs.updated_at, '1000-01-01'),
                    COALESCE((SELECT MAX(rn.created_at) FROM request_notes rn WHERE rn.request_id = r.id), '1000-01-01')) AS last_activity_raw,
           rs.summary AS tl_summary, rs.next_step AS tl_next_step
    FROM requests r
    LEFT JOIN agents a ON a.id = r.agent_id
    LEFT JOIN request_summary rs ON rs.request_id = r.id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY {$orderBy}
";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

// Agents for filter dropdown: the active ones + whoever left but has requests (the Reports rows link here)
$agents = $db->query("SELECT a.* FROM agents a WHERE a.active = 1 OR EXISTS (SELECT 1 FROM requests r WHERE r.agent_id = a.id)
                      ORDER BY a.active DESC, a.name")->fetchAll();
foreach ($agents as $i => $a) if (!$a['active']) $agents[$i]['name'] .= ' (inactive)';

// Year range for filter
$years = $db->query("SELECT DISTINCT YEAR(date_received) y FROM requests ORDER BY y DESC")->fetchAll(PDO::FETCH_COLUMN);
if (!$years) $years = [date('Y')];

include 'includes/header.php';
?>

<div class="page-header">
  <div style="display:flex;align-items:center;gap:12px;">
    <a href="<?= defined('BASE_URL') ? BASE_URL.'/hub.php' : '../../hub.php' ?>" class="btn btn-outline btn-sm" style="font-size:.72rem;">&#8592; Hub</a>
    <div>
    <h2>Requests</h2>
    <?php
      // Totals by bucket: Parked is neither open nor Lost.
      $bk = ['Open' => 0, 'Parked' => 0, 'Lost' => 0, 'Booked' => 0];
      foreach ($rows as $br) {
          $bs = (string)$br['status'];
          if (in_array($bs, ['Inquiry', 'Quoted', 'Hot-Quoted', 'Hot'], true)) $bk['Open']++;
          elseif (isset($bk[$bs])) $bk[$bs]++;
      }
    ?>
    <div class="sub"><?= count($rows) ?> result<?= count($rows)!==1?'s':'' ?>
      <span style="font-size:.74rem;color:var(--grey-mid);margin-left:8px">Open <?= $bk['Open'] ?> · Parked <?= $bk['Parked'] ?> · Lost <?= $bk['Lost'] ?> · Booked <?= $bk['Booked'] ?></span><?php if ($no_folder): ?> &nbsp;<span style="background:#FAE8E7;color:#C0211B;font-size:.7rem;font-weight:700;padding:2px 8px;border-radius:10px;">No folder</span><?php endif; ?><?php if ($sold_filter !== ''): ?> &nbsp;<span style="background:#FFF4E0;color:#B26A00;font-size:.7rem;font-weight:700;padding:2px 8px;border-radius:10px;" title="From the Sales report — any filter change clears it"><?= $sold_filter === 'prov' ? 'Provisional only (not confirmed)' : 'Sold only (provisional left out)' ?></span><?php endif; ?></div>
    </div>
  </div>
  <div style="display:flex;gap:8px;align-items:center;">
    <?php if (!$isStaff): ?>
    <button id="btnDeleteSel" class="btn btn-outline btn-danger" style="display:none" onclick="bulkDelete()">&#128465; Delete Selected</button>
    <?php endif; ?>
    <button class="btn btn-outline" onclick="location.reload()" title="Refresh">&#8635; Refresh</button>
    <?php if (!$isStaff): ?>
    <a href="request_add.php" class="btn btn-red">+ New Request</a>
    <?php endif; ?>
  </div>
</div>


<?php if ($date_from || $date_to): ?>
<div style="background:#fff8e1;border:1px solid #ffe082;border-radius:6px;padding:10px 14px;margin-bottom:12px;display:flex;align-items:center;gap:12px;font-size:.88rem;">
  <span style="color:#b45309;">📅 Filtered by date:
    <?php if ($date_from && $date_to): ?>
      <strong><?= h($date_from) ?></strong> → <strong><?= h($date_to) ?></strong>
    <?php elseif ($date_from): ?>
      from <strong><?= h($date_from) ?></strong>
    <?php else: ?>
      until <strong><?= h($date_to) ?></strong>
    <?php endif; ?>
    <?php if ($status): ?> · status <strong><?= h($status) ?></strong><?php endif; ?>
  </span>
  <a href="requests.php?clear=1" style="margin-left:auto;color:var(--red);text-decoration:none;font-weight:600;">✕ Clear</a>
</div>
<?php endif; ?>

<?php
// Parked view: "Possible wake-ups" — the agency of Parked requests wrote in the last days, but naming none of them
// (no folder name in the subject, not in their thread): nothing is woken by itself, Roberto decides (parked_service.php).
$pkPossible = ($status === PK_STATUS && !$isStaff) ? pk_possible_wakeups($db) : [];
if ($pkPossible): ?>
<div style="background:#f3f0fa;border:1px solid #d6cdee;border-radius:6px;padding:10px 14px;margin-bottom:12px;font-size:.85rem;">
  <strong>🅿️ Possible wake-ups (<?= count($pkPossible) ?>)</strong>
  <span style="color:var(--grey-mid);font-size:.78rem;"> — mails from the agency of Parked requests, last <?= PK_WAKE_LOOKBACK_DAYS ?> days, without the folder name or the thread: not woken. Open the request and change its status if it is about it.</span>
  <table style="width:100%;margin-top:6px;border-collapse:collapse;font-size:.8rem;">
    <?php foreach ($pkPossible as $p): ?>
    <tr style="border-top:1px solid #e4def3;vertical-align:top;">
      <td style="padding:4px 6px;white-space:nowrap;color:var(--grey-mid);"><?= h(date('d M H:i', strtotime($p['mail_at']))) ?></td>
      <td style="padding:4px 6px;"><?= h($p['from']) ?><br><span style="color:#555;"><?= h($p['subject'] !== '' ? $p['subject'] : '(no subject)') ?></span></td>
      <td style="padding:4px 6px;">
        <?php foreach ($p['candidates'] as $c): ?>
          <a href="request_view.php?id=<?= (int)$c['id'] ?>" style="color:var(--red);"><?= h($c['folder']) ?></a>
          <span style="color:var(--grey-mid);font-size:.72rem;">(<?= h($c['why']) ?>)</span><br>
        <?php endforeach; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
</div>
<?php endif; ?>

<!-- FILTERS -->
<form method="GET" class="filters">
  <div>
    <label>Search</label>
    <input type="text" name="q" placeholder="Customer, practice code or email…" value="<?= h($search) ?>">
  </div>
  <div>
    <label>Status</label>
    <select name="status">
      <option value="">All statuses</option>
      <option value="_open" <?= $status==='_open'?'selected':'' ?>>Open (no Parked / Lost)</option>
      <?php foreach (STATUSES as $s => $cls): ?>
        <option value="<?= h($s) ?>" <?= $status===$s?'selected':'' ?>><?= h(pk_status_label($s)) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div>
    <label>Agent</label>
    <select name="agent">
      <option value="0">All agents</option>
      <option value="-1" <?= $agent===-1?'selected':'' ?>>Unassigned</option>
      <?php foreach ($agents as $ag): ?>
        <option value="<?= $ag['id'] ?>" <?= $agent===$ag['id']?'selected':'' ?>><?= h($ag['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  
  <div>
    <label>Year</label>
    <select name="year">
      <option value="0" <?= $year===0?'selected':'' ?>>All years</option>
      <?php foreach ($years as $y): ?>
        <option value="<?= $y ?>" <?= $year===(int)$y?'selected':'' ?>><?= $y ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div style="display:flex;align-items:flex-end;padding-bottom:4px;">
    <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:.82rem;white-space:nowrap;">
      <input type="checkbox" name="no_folder" value="1" <?= $no_folder ? 'checked' : '' ?>
             style="width:15px;height:15px;cursor:pointer;accent-color:#C0211B;">
      No Dropbox folder
    </label>
  </div>
  <div>
    <label>&nbsp;</label>
    <button type="submit" class="btn btn-outline">Filter</button>
  </div>
  <div>
    <label>&nbsp;</label>
    <a href="requests.php?clear=1" class="btn btn-outline btn-grey">✕ Clear Filters</a>
  </div>
</form>

<!-- TABLE -->
<div class="table-wrap">
  <table>
    <thead>
      <tr>
        <?php if (!$isStaff): ?><th style="width:32px;"><input type="checkbox" id="selAll" onchange="document.querySelectorAll('.row-sel').forEach(el=>el.checked=this.checked)"></th><?php endif; ?>
        <th style="width:120px;"></th>
        <th>Customer</th>
        <th>Email</th>
        <th>WhatsApp</th>
        <th>Pax</th>
        <th>Status</th>
        <?php if (!$isStaff): ?><th style="text-align:center;width:48px;">Inv</th><?php endif; ?>
        <?php if (!$isStaff): ?><th class="text-right">Value (USD)</th><?php endif; ?>
        <th>Agent</th>
        <?php
          // Sort cycle: id_desc → date_desc → date_asc → id_desc
          $sortCycle = ['id_desc' => 'date_desc', 'date_desc' => 'date_asc', 'date_asc' => 'id_desc'];
          $nextSort  = $sortCycle[$sort] ?? 'id_desc';
          $sortLabel = match($sort) {
              'id_desc'   => 'Assignment ↓',
              'id_asc'    => 'Assignment ↑',
              'date_desc' => 'Date ↓',
              'date_asc'  => 'Date ↑',
              default     => 'Sort',
          };
          // Build sort URL preserving current filters
          $sortParams = http_build_query(array_filter([
            'q'         => $search,
            'status'    => $status,
            'agent'     => $agent ?: null,
            'year'      => $year  ?: null,
            'no_folder' => $no_folder ? 1 : null,
            'sort'      => $nextSort,
            'date_from' => $date_from ?: null,
            'date_to'   => $date_to   ?: null,
          ], fn($v) => $v !== null && $v !== '' && $v !== 0));
        ?>
        <th style="white-space:nowrap;">
          <a href="requests.php?<?= $sortParams ?>"
             style="text-decoration:none;color:inherit;display:inline-flex;align-items:center;gap:4px;">
            <span style="color:var(--red);font-size:.85em;"><?= $sortLabel ?></span>
          </a>
        </th>
        <?php $actParams = http_build_query(array_filter([
            'q' => $search, 'status' => $status, 'agent' => $agent ?: null, 'year' => $year ?: null,
            'no_folder' => $no_folder ? 1 : null, 'sort' => $sort === 'activity_desc' ? 'id_desc' : 'activity_desc',
            'date_from' => $date_from ?: null, 'date_to' => $date_to ?: null,
          ], fn($v) => $v !== null && $v !== '' && $v !== 0)); ?>
        <th style="white-space:nowrap;">
          <a href="requests.php?<?= $actParams ?>" title="Sort by last timeline activity"
             style="text-decoration:none;color:inherit;">Last activity<?= $sort === 'activity_desc' ? ' <span style="color:var(--red);font-size:.85em;">↓</span>' : '' ?></a>
        </th>
        <th>Dropbox Folder</th>
        <th>Source</th>
      </tr>
    </thead>
    <tbody>
      <?php if ($rows): ?>
        <?php foreach ($rows as $r): ?>
        <tr>
          <?php if (!$isStaff): ?><td><input type="checkbox" class="row-sel"
            value="<?= $r['id'] ?>"
            data-folder="<?= addslashes(h($r['practice_code'] ?? '')) ?>"
            data-status="<?= h($r['status'] ?? '') ?>"></td><?php endif; ?>
          <td style="white-space:nowrap;">
            <div class="gap-8">
              <a href="request_view.php?id=<?= $r['id'] ?>"  class="btn btn-outline btn-sm">View</a>
              <?php if (!$isStaff || (int)$r['agent_id'] === $staffAgentId): ?>
              <a href="request_edit.php?id=<?= $r['id'] ?>"  class="btn btn-outline btn-sm">Edit</a>
              <?php endif; ?>
              <?php if (!$isStaff): ?>
              <button class="btn btn-outline btn-sm btn-danger" onclick="deleteRequest(<?= $r['id'] ?>, <?= htmlspecialchars(json_encode($r['customer_name'])) ?>, <?= htmlspecialchars(json_encode($r['practice_code'] ?? '')) ?>, <?= htmlspecialchars(json_encode($r['status'] ?? '')) ?>, null, <?= htmlspecialchars(json_encode($r['group_folder'] ?? '')) ?>)">Delete</button>
              <?php endif; ?>
            </div>
          </td>
          <td>
            <a href="request_view.php?id=<?= $r['id'] ?>" style="font-weight:600;color:var(--black);text-decoration:none">
              <?= h($r['customer_name']) ?>
            </a><?php if ($r['overdue_todos'] > 0): ?>
            <a href="request_view.php?id=<?= $r['id'] ?>#todos"
               title="<?= $r['overdue_todos'] ?> overdue to-do<?= $r['overdue_todos']>1?'s':'' ?>"
               style="margin-left:6px;text-decoration:none;font-size:.8rem"
               >⚠️</a><?php elseif ($r['pending_todos'] > 0): ?>
            <a href="request_view.php?id=<?= $r['id'] ?>#todos"
               title="<?= $r['pending_todos'] ?> pending to-do<?= $r['pending_todos']>1?'s':'' ?>"
               style="margin-left:6px;text-decoration:none;font-size:.8rem"
               >✅</a><?php endif; ?>
            <?php if ($r['destination']): ?>
              <div style="font-size:.7rem;color:var(--grey-mid)"><?= h($r['destination']) ?><?= $r['period'] ? ' · '.h($r['period']) : '' ?></div>
            <?php endif; ?>
          </td>
          <td style="font-size:.78rem;">
            <?= $r['email'] ? '<a href="mailto:'.h($r['email']).'" style="color:var(--grey-dk);text-decoration:none;">'.h($r['email']).'</a>' : '<span class="text-muted">—</span>' ?>
          </td>
          <td style="font-size:.78rem;white-space:nowrap;">
            <?php if ($r['whatsapp']):
              $wa_num = preg_replace('/\D/', '', $r['whatsapp']);
            ?>
              <a href="https://wa.me/<?= h($wa_num) ?>" target="_blank"
                 style="display:inline-flex;align-items:center;gap:5px;color:var(--grey-dk);text-decoration:none;"
                 title="Open in WhatsApp Web">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="14" height="14" fill="#25D366" style="flex-shrink:0;">
                  <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/>
                  <path d="M12 0C5.373 0 0 5.373 0 12c0 2.117.554 4.103 1.523 5.824L.057 23.882a.5.5 0 0 0 .61.61l6.058-1.466A11.945 11.945 0 0 0 12 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.9a9.877 9.877 0 0 1-5.031-1.378l-.36-.214-3.733.903.919-3.628-.235-.374A9.857 9.857 0 0 1 2.1 12C2.1 6.533 6.533 2.1 12 2.1S21.9 6.533 21.9 12 17.467 21.9 12 21.9z"/>
                </svg>
                <?= h($r['whatsapp']) ?>
              </a>
            <?php else: ?>
              <span class="text-muted">—</span>
            <?php endif; ?>
          </td>
          <td class="text-muted"><?= $r['pax'] ?: '—' ?></td>
          <?php $canStatus = !$isStaff || (int)$r['agent_id'] === (int)$staffAgentId
                           || in_array(current_user()['role_name'] ?? '', ['accountant'], true); ?>
          <td><span class="badge <?= STATUSES[$r['status']] ?? '' ?><?= $canStatus ? ' st-click' : '' ?>"
                <?php if ($canStatus): ?>data-id="<?= (int)$r['id'] ?>" data-status="<?= h($r['status']) ?>" title="Click to change status" onclick="stOpen(this)"<?php endif; ?>><?= h($r['status']) ?></span><?php
            if ($r['status'] === 'Booked' && !empty($r['confirmation_date'])):
                echo ' <span style="font-size:.72rem;color:#2E6B3E;white-space:nowrap;">'
                   . date('d M Y', strtotime($r['confirmation_date']))
                   . '</span>';
            endif;
          ?></td>
          <?php if (!$isStaff): ?>
          <td style="text-align:center;">
            <?php if ((int)$r['invoice_count'] === 1): ?>
              <a href="../invoices/invoice_view.php?id=<?= $r['invoice_id'] ?>"
                 title="<?= h($r['invoice_number']) ?>"
                 style="text-decoration:none;font-size:1rem;">🧾</a>
            <?php elseif ((int)$r['invoice_count'] > 1): ?>
              <a href="../invoices/invoices.php?request_id=<?= $r['id'] ?>"
                 title="<?= (int)$r['invoice_count'] ?> invoices"
                 style="text-decoration:none;font-size:.8rem;font-weight:700;color:#C0211B;">
                🧾<?= (int)$r['invoice_count'] ?>
              </a>
            <?php elseif ($r['status'] === 'Booked'): ?>
              <a href="../invoices/invoice_add.php?request_id=<?= $r['id'] ?>"
                 title="Create invoice"
                 style="text-decoration:none;font-size:.75rem;font-weight:700;color:#C0211B;white-space:nowrap;border:1px solid #C0211B;border-radius:4px;padding:2px 7px;">+ Invoice</a>
            <?php endif; ?>
          </td>
          <?php endif; ?>
          <?php if (!$isStaff): ?><td class="text-right"><?= $r['value_usd'] ? '$'.number_format($r['value_usd'],0) : '—' ?></td><?php endif; ?>
          <td><?= h($r['agent_name'] ?? '—') ?></td>
          <td class="text-muted" style="white-space:nowrap"><?= date('d M Y', strtotime($r['date_received'])) ?></td>
          <?php $lastAct = (string)($r['last_activity_raw'] ?? ''); $hasAct = $lastAct !== '' && strpos($lastAct, '1000-') !== 0; ?>
          <td style="white-space:nowrap;font-size:.78rem;">
            <?php if ($hasAct || $r['tl_summary']): ?>
            <a href="request_view.php?id=<?= (int)$r['id'] ?>#timeline" style="color:var(--grey-dk);text-decoration:none;"
               title="<?= h($r['tl_summary'] ? $r['tl_summary'] . ($r['tl_next_step'] ? "\n\nNext: " . $r['tl_next_step'] : '') : 'No summary yet') ?>">
              <?= $hasAct ? date('d M Y', strtotime($lastAct)) : '—' ?><?= $r['tl_summary'] ? ' 🗒' : '' ?>
            </a>
            <?php else: ?><span class="text-muted">—</span><?php endif; ?>
          </td>
          <td style="font-size:.75rem;color:var(--grey-mid)">
            <?php if ($r['practice_code']): ?>
              <?= h($r['practice_code']) ?>
            <?php else: ?>
              <span class="text-muted">—</span>
            <?php endif; ?>
          </td>
          <td class="text-muted"><?= h($r['source'] ?? '—') ?></td>
        </tr>
        <?php endforeach; ?>
      <?php else: ?>
        <tr><td colspan="<?= $isStaff ? 12 : 15 ?>">
          <div class="empty-state">
            <div class="icon">🔍</div>
            <p>No requests found<?= ($search||$status||$agent)?' for the selected filters.':' yet.' ?></p>
          </div>
        </td></tr>
      <?php endif; ?>
    </tbody>
  </table>
</div>


<style>
.btn-danger{border-color:#C0211B!important;color:#C0211B!important;}
.btn-danger:hover{background:#FAE8E7!important;}
input[type=checkbox]{width:15px;height:15px;cursor:pointer;accent-color:#C0211B;}
.table-wrap{overflow-x:auto !important;}
table{min-width:900px;}
</style>
<script>
// Show/hide Delete Selected based on checkboxes
document.addEventListener('change', function(e){
  if(e.target.classList.contains('row-sel') || e.target.id==='selAll'){
    var checked = document.querySelectorAll('.row-sel:checked').length;
    document.getElementById('btnDeleteSel').style.display = checked ? '' : 'none';
  }
});

function bulkDelete() {
  var checkboxes = [...document.querySelectorAll('.row-sel:checked')];
  if (!checkboxes.length) { alert('No requests selected.'); return; }
  var folderMap = {}, statusMap = {};
  checkboxes.forEach(function(el) {
    folderMap[el.value] = el.dataset.folder || '';
    statusMap[el.value] = el.dataset.status || '';
  });
  deleteSelectedRequests(folderMap, statusMap);
}
</script>

<!-- ── Inline status change (click on the status badge) ───────────────────── -->
<style>
.st-click{cursor:pointer}
.st-click:hover{outline:2px solid rgba(192,33,27,.35);outline-offset:1px}
#st-menu{display:none;position:absolute;z-index:9990;background:#fff;border:1px solid var(--grey-lt);border-radius:8px;
         box-shadow:0 8px 24px rgba(0,0,0,.15);padding:4px;min-width:150px}
#st-menu button{display:block;width:100%;text-align:left;background:none;border:0;padding:6px 10px;font-size:.82rem;cursor:pointer;border-radius:5px}
#st-menu button:hover{background:#f5f5f5}
#st-menu button.cur{font-weight:700}
</style>
<div id="st-menu"></div>
<?php $LOST_REASONS = bs_lost_reasons_offered(); /* agent_request retired: use Parked */ ?>
<div id="st-lost" style="display:none;position:fixed;inset:0;z-index:9998;background:rgba(0,0,0,.45);align-items:center;justify-content:center;">
  <div style="background:#fff;border-radius:10px;max-width:420px;width:calc(100% - 40px);padding:22px 24px;box-shadow:0 12px 40px rgba(0,0,0,.25);">
    <h3 style="margin:0 0 4px;font-family:'Merriweather',serif;font-size:1.05rem;color:var(--red-dk);">Mark as Lost</h3>
    <p style="margin:0 0 14px;font-size:.82rem;color:var(--grey-mid);">Why was this request lost?</p>
    <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:14px;">
      <?php foreach ($LOST_REASONS as $slug => $label): ?>
      <label style="display:flex;align-items:center;gap:9px;font-size:.86rem;color:var(--grey-dk);cursor:pointer;">
        <input type="radio" name="st_lost_reason" value="<?= h($slug) ?>"> <?= h($label) ?>
      </label>
      <?php endforeach; ?>
    </div>
    <p style="margin:-6px 0 12px;font-size:.76rem;color:var(--grey-mid);">Will the agency come back when the client decides? Use <strong><?= h(PK_LABEL) ?></strong> instead of Lost.</p>
    <label style="display:block;font-size:.78rem;color:var(--grey-mid);margin-bottom:5px;">Note (optional)</label>
    <textarea id="st-lost-note" rows="3" style="width:100%;box-sizing:border-box;font-size:.85rem;padding:8px 10px;border:1.5px solid var(--grey-lt);border-radius:6px;resize:vertical;" placeholder="Add any detail…"></textarea>
    <div id="st-lost-err" style="display:none;color:var(--red-dk);font-size:.78rem;margin-top:8px;">Please choose a reason.</div>
    <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:18px;">
      <button type="button" class="btn btn-outline" style="font-size:.82rem;" onclick="stLostClose()">Cancel</button>
      <button type="button" class="btn" style="font-size:.82rem;background:var(--red);color:#fff;" onclick="stLostConfirm()">Confirm Lost</button>
    </div>
  </div>
</div>
<script>
// Click a status badge → pick a new status → saved through request_view.php
// (same handler, permissions and Lost-reason rules as the request page).
var ST_LIST = <?= json_encode(array_keys(STATUSES)) ?>;
var ST_LABEL = <?= json_encode([PK_STATUS => PK_LABEL], JSON_UNESCAPED_UNICODE) ?>;
var stBadge = null;
function stOpen(badge) {
  stBadge = badge;
  var menu = document.getElementById('st-menu'), html = '';
  for (var i = 0; i < ST_LIST.length; i++) {
    var s = ST_LIST[i];
    html += '<button type="button" class="' + (s === badge.dataset.status ? 'cur' : '') + '" data-s="' + s.replace(/"/g, '&quot;') + '">'
          + (s === badge.dataset.status ? '✓ ' : '') + (ST_LABEL[s] || s).replace(/</g, '&lt;') + '</button>';
  }
  menu.innerHTML = html;
  var r = badge.getBoundingClientRect();
  menu.style.left = (r.left + window.scrollX) + 'px';
  menu.style.top  = (r.bottom + window.scrollY + 4) + 'px';
  menu.style.display = 'block';
}
document.addEventListener('click', function (e) {
  var menu = document.getElementById('st-menu');
  if (e.target.closest && e.target.closest('#st-menu button')) {
    var s = e.target.closest('button').dataset.s;
    menu.style.display = 'none';
    if (!stBadge || s === stBadge.dataset.status) return;
    if (s === 'Lost') { stLostOpen(); return; }
    stSave(s, '', '');
    return;
  }
  if (!e.target.classList || !e.target.classList.contains('st-click')) menu.style.display = 'none';
});
function stLostOpen() {
  document.querySelectorAll('input[name="st_lost_reason"]').forEach(function (r) { r.checked = false; });
  document.getElementById('st-lost-note').value = '';
  document.getElementById('st-lost-err').style.display = 'none';
  document.getElementById('st-lost').style.display = 'flex';
}
function stLostClose() { document.getElementById('st-lost').style.display = 'none'; }
function stLostConfirm() {
  var c = document.querySelector('input[name="st_lost_reason"]:checked');
  if (!c) { document.getElementById('st-lost-err').style.display = 'block'; return; }
  stLostClose();
  stSave('Lost', c.value, document.getElementById('st-lost-note').value);
}
function stSave(status, reason, note) {
  var fd = new FormData();
  fd.append('quick_status', status);
  fd.append('lost_reason', reason);
  fd.append('lost_note', note);
  stBadge.style.opacity = '.5';
  fetch('request_view.php?id=' + stBadge.dataset.id, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
    .then(function (r) { return r.json(); })
    .then(function (j) {
      if (j && j.ok) { location.reload(); }
      else { stBadge.style.opacity = ''; alert((j && j.message) || 'Could not change the status.'); }
    })
    .catch(function (e) { stBadge.style.opacity = ''; alert('Could not change the status: ' + e.message); });
}
</script>

<?php include 'includes/footer.php'; ?>
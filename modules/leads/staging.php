<?php
require_once 'config.php';
$pageTitle = 'Incoming Leads';
$db = db();

// ── Access: admin and manager only ───────────────────────────────────────────
$currentUser = current_user();
if (!in_array($currentUser['role_name'] ?? '', ['admin','manager'])) {
    flash('Access denied.', 'error');
    header('Location: requests.php'); exit;
}

// ── Counts for badge ──────────────────────────────────────────────────────────
$total    = (int)$db->query("SELECT COUNT(*) FROM lead_staging")->fetchColumn();
$nDef     = (int)$db->query("SELECT COUNT(*) FROM lead_staging WHERE dup_flag='definite'")->fetchColumn();
$nPoss    = (int)$db->query("SELECT COUNT(*) FROM lead_staging WHERE dup_flag='possible'")->fetchColumn();
$nClean   = (int)$db->query("SELECT COUNT(*) FROM lead_staging WHERE dup_flag='clean'")->fetchColumn();

// ── Filter ────────────────────────────────────────────────────────────────────
$filterDup = $_GET['dup'] ?? '';
$filterSrc = $_GET['src'] ?? '';
$where = []; $params = [];
if ($filterDup) { $where[] = 'dup_flag = ?'; $params[] = $filterDup; }
if ($filterSrc) { $where[] = 'source = ?';   $params[] = $filterSrc; }
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$leads = $db->prepare("SELECT * FROM lead_staging $whereSql ORDER BY
    CASE dup_flag WHEN 'definite' THEN 1 WHEN 'possible' THEN 2 ELSE 3 END,
    created_at DESC");
$leads->execute($params);
$leads = $leads->fetchAll();

// ── Email duplicate lookup against requests table ─────────────────────────────
$emailMatchMap = []; // email (lower) => [['id'=>...,'name'=>...], ...]
$stagedEmails  = array_filter(array_column($leads, 'email'));
if ($stagedEmails) {
    $lower   = array_values(array_map('strtolower', $stagedEmails));
    $pholds  = implode(',', array_fill(0, count($lower), '?'));
    $emRows  = $db->prepare(
        "SELECT id, customer_name, email FROM requests WHERE LOWER(email) IN ($pholds) ORDER BY id DESC"
    );
    $emRows->execute($lower);
    foreach ($emRows->fetchAll() as $r) {
        $key = strtolower($r['email']);
        $emailMatchMap[$key][] = ['id' => $r['id'], 'name' => $r['customer_name']];
    }
}
// Attach email_matches to each lead
foreach ($leads as &$lead) {
    $key = strtolower($lead['email'] ?? '');
    $lead['email_matches'] = ($key && isset($emailMatchMap[$key])) ? $emailMatchMap[$key] : [];
}
unset($lead);

// Automatic assignment (includes/lead_autoassign_service.php): seller load, proposals per lead, last runs.
require_once __DIR__ . '/includes/lead_autoassign_service.php';
$la = null;
try { $la = la_status($db); } catch (Throwable $e) { error_log('staging la_status: ' . $e->getMessage()); }
foreach ($leads as &$lead) {
    $lead['auto'] = $la['proposals'][(int)$lead['id']] ?? null;
}
unset($lead);

$agents = $db->query("SELECT * FROM agents WHERE active=1 ORDER BY name")->fetchAll();

// Agency list for the searchable picker (same list as request_add.php).
$agencyJs = array_map(fn($a) => [
    'id'    => (int)$a['id'],
    'nome'  => $a['nome'],
    'short' => $a['short_name'] ?: $a['nome'],
], $db->query("SELECT id, nome, short_name FROM agencies ORDER BY nome")->fetchAll());

include 'includes/header.php';
?>
<style>
.stage-toolbar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:20px;}
.stage-badge{display:inline-flex;align-items:center;gap:5px;padding:5px 14px;border-radius:20px;font-size:.75rem;font-weight:700;border:1.5px solid;cursor:pointer;text-decoration:none;transition:opacity .15s;}
.stage-badge:hover{opacity:.75;}
.badge-all    {background:#F3F4F6;border-color:#9CA3AF;color:#374151;}
.badge-def    {background:#FEE2E2;border-color:#C0211B;color:#991B1B;}
.badge-poss   {background:#FEF9C3;border-color:#CA8A04;color:#713F12;}
.badge-clean  {background:#D1FAE5;border-color:#059669;color:#065F46;}
.stage-table{width:100%;border-collapse:collapse;font-size:.82rem;}
.stage-table th{background:#1A1A1A;color:rgba(255,255,255,.8);padding:9px 12px;text-align:left;font-size:.65rem;text-transform:uppercase;letter-spacing:.08em;white-space:nowrap;}
.stage-table td{padding:10px 12px;border-bottom:.5px solid #E8E8E8;vertical-align:top;}
.stage-table tr:hover td{background:#FAFAFA;cursor:pointer;}
.dup-pill{display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:10px;font-size:.68rem;font-weight:700;white-space:nowrap;}
.dup-definite{background:#FEE2E2;color:#991B1B;border:1px solid #FECACA;}
.dup-possible{background:#FEF9C3;color:#713F12;border:1px solid #FDE68A;}
.dup-clean   {background:#D1FAE5;color:#065F46;border:1px solid #A7F3D0;}
.src-pill{display:inline-flex;padding:2px 8px;border-radius:10px;font-size:.68rem;font-weight:700;}
.src-Form{background:#EFF6FF;color:#1E3A8A;}
.src-iBot{background:#F5F3FF;color:#4C1D95;}
.src-Email{background:#FEF3C7;color:#78350F;}
/* ── Automatic assignment / seller load ── */
.la-panel{background:#fff;border-radius:10px;box-shadow:0 2px 12px rgba(0,0,0,.07);margin-bottom:20px;overflow:hidden;border-left:4px solid #059669;}
.la-head{padding:13px 20px;display:flex;align-items:center;gap:10px;flex-wrap:wrap;font-size:.82rem;cursor:pointer;user-select:none;}
.la-head:hover{background:#F7FBF9;}
.la-head strong{color:#065F46;}
.la-mode{display:inline-flex;padding:2px 9px;border-radius:10px;font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;}
.la-mode-shadow{background:#EEF2FF;color:#3730A3;}
.la-mode-live{background:#D1FAE5;color:#065F46;}
.la-sub{color:#888;font-size:.75rem;}
.la-body{display:none;padding:4px 20px 18px;border-top:1px solid #E8E8E8;}
.la-body.open{display:block;}
.la-table{width:100%;border-collapse:collapse;font-size:.8rem;margin-top:12px;}
.la-table th{background:#F3F4F6;padding:7px 10px;text-align:left;font-size:.65rem;text-transform:uppercase;letter-spacing:.07em;color:#6B7280;white-space:nowrap;}
.la-table th.num,.la-table td.num{text-align:right;}
.la-table td{padding:7px 10px;border-bottom:.5px solid #F3F4F6;}
.la-table tr.off td{color:#9CA3AF;}
.la-lang{display:inline-block;padding:1px 7px;border-radius:8px;font-size:.66rem;font-weight:700;background:#F3F4F6;color:#374151;margin-right:3px;}
.la-leave{display:inline-block;padding:1px 7px;border-radius:8px;font-size:.66rem;font-weight:700;background:#FEF3C7;color:#92400E;}
.la-next{margin-top:12px;font-size:.78rem;color:#444;display:flex;gap:16px;flex-wrap:wrap;}
.la-note{margin-top:8px;font-size:.74rem;color:#6B7280;line-height:1.5;}
.la-btn{border:none;border-radius:6px;padding:6px 13px;font-size:.75rem;font-weight:700;cursor:pointer;background:#059669;color:#fff;}
.la-link{background:none;border:none;padding:0 0 0 6px;color:#0062B1;font-size:.74rem;font-weight:700;cursor:pointer;}
.la-table tr.la-edit{display:none;}
.la-table tr.la-edit.open{display:table-row;}
.la-table tr.la-edit td{background:#F7FBF9;padding:12px 14px;}
.la-form{display:flex;gap:18px;flex-wrap:wrap;align-items:flex-end;}
.la-form fieldset{border:none;padding:0;margin:0;}
.la-form legend{font-size:.7rem;font-weight:700;color:#065F46;padding:0;margin-bottom:4px;}
.la-form input{width:auto;padding:5px 7px;border:1px solid #D1D5DB;border-radius:6px;font-size:.78rem;font-family:inherit;}
.la-form input[type=number]{width:64px;text-align:right;}
.la-err{color:#C0211B;font-size:.76rem;margin-top:8px;}
.la-btn:disabled{opacity:.6;cursor:default;}
.auto-pill{display:inline-flex;align-items:center;gap:3px;padding:2px 8px;border-radius:10px;font-size:.68rem;font-weight:700;white-space:nowrap;}
.auto-assign{background:#ECFDF5;color:#065F46;border:1px solid #A7F3D0;}
.auto-hold{background:#FFF7ED;color:#9A3412;border:1px solid #FED7AA;}
.auto-none{color:#9CA3AF;font-size:.72rem;}
.auto-box{border-radius:8px;padding:10px 14px;font-size:.8rem;line-height:1.5;}
.auto-box.assign{background:#ECFDF5;border:1.5px solid #A7F3D0;}
.auto-box.hold{background:#FFF7ED;border:1.5px solid #FED7AA;}
/* ── Drawer ── */
.drawer-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:900;}
.drawer-overlay.open{display:block;}
.drawer{position:fixed;top:0;right:-600px;width:min(580px,95vw);height:100vh;background:#fff;box-shadow:-4px 0 30px rgba(0,0,0,.18);z-index:901;transition:right .25s ease;overflow-y:auto;display:flex;flex-direction:column;}
.drawer.open{right:0;}
.drawer-head{background:#1A1A1A;padding:18px 22px;display:flex;align-items:center;justify-content:space-between;flex-shrink:0;}
.drawer-head h3{font-family:'Merriweather',serif;font-size:1rem;color:#fff;margin:0;}
.drawer-close{background:none;border:none;color:rgba(255,255,255,.7);font-size:1.4rem;cursor:pointer;line-height:1;}
.drawer-body{padding:22px;flex:1;}
.drawer-section{font-size:.65rem;font-weight:700;text-transform:uppercase;letter-spacing:.1em;color:#888;margin:18px 0 8px;display:flex;align-items:center;gap:6px;}
.drawer-section::before{content:'';display:inline-block;width:7px;height:7px;border-radius:50%;background:#C0211B;}
.info-grid{display:grid;grid-template-columns:120px 1fr;gap:4px 12px;font-size:.82rem;}
.info-grid dt{color:#888;font-weight:600;}
.info-grid dd{color:#1A1A1A;margin:0;}
.req-text{background:#F7F5F2;border-radius:6px;padding:12px;font-size:.8rem;white-space:pre-wrap;line-height:1.6;max-height:280px;overflow-y:auto;}
.dup-match{border-radius:8px;padding:10px 14px;margin-bottom:8px;border:1.5px solid;}
.dup-match-def{background:#FEE2E2;border-color:#FECACA;}
.dup-match-poss{background:#FEF9C3;border-color:#FDE68A;}
.dup-match a{color:inherit;font-weight:700;}
/* ── Action form ── */
.action-bar{background:#F7F5F2;border-top:1px solid #E8E8E8;padding:18px 22px;flex-shrink:0;}
.action-bar h4{font-size:.8rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:#444;margin:0 0 12px;}
.action-tabs{display:flex;gap:6px;margin-bottom:14px;}
.action-tab{background:#E8E8E8;border:none;border-radius:6px;padding:7px 16px;font-size:.78rem;font-weight:700;cursor:pointer;color:#444;transition:all .15s;}
.action-tab.active,.action-tab:hover{background:#C0211B;color:#fff;}
.action-panel{display:none;}
.action-panel.active{display:block;}
.form-row{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px;}
.form-row.full{grid-template-columns:1fr;}
select,input[type=text]{width:100%;padding:7px 10px;border:1px solid #D1D5DB;border-radius:6px;font-family:'Open Sans',sans-serif;font-size:.82rem;}
select:focus,input:focus{outline:none;border-color:#C0211B;box-shadow:0 0 0 2px rgba(192,33,27,.12);}
.btn-approve{background:#059669;color:#fff;border:none;border-radius:6px;padding:9px 22px;font-size:.82rem;font-weight:700;cursor:pointer;}
.btn-approve:hover{background:#047857;}
.btn-dismiss{background:#6B7280;color:#fff;border:none;border-radius:6px;padding:9px 22px;font-size:.82rem;font-weight:700;cursor:pointer;}
.btn-dismiss:hover{background:#374151;}
.btn-merge{background:#2563EB;color:#fff;border:none;border-radius:6px;padding:9px 22px;font-size:.82rem;font-weight:700;cursor:pointer;}
.btn-merge:hover{background:#1D4ED8;}
.empty-state{text-align:center;padding:60px 20px;color:#888;}
.empty-state .icon{font-size:3rem;margin-bottom:12px;}
/* ── HubSpot Sync Panel ── */
.hs-panel{background:#fff;border-radius:10px;box-shadow:0 2px 12px rgba(0,0,0,.07);margin-bottom:20px;overflow:hidden;border-left:4px solid #0062B1;}
.hs-panel-head{padding:13px 20px;cursor:pointer;display:flex;align-items:center;justify-content:space-between;user-select:none;}
.hs-panel-head:hover{background:#F7F9FF;}
.hs-panel-head-left{display:flex;align-items:center;gap:10px;font-size:.82rem;}
.hs-panel-head-left strong{color:#0062B1;}
.hs-panel-head-left span{color:#888;font-size:.75rem;font-weight:400;}
.hs-panel-body{display:none;padding:16px 20px 20px;border-top:1px solid #E8E8E8;}
.hs-panel-body.open{display:block;}
.hs-btn{border:none;border-radius:6px;padding:7px 15px;font-size:.78rem;font-weight:700;cursor:pointer;font-family:'Open Sans',sans-serif;transition:background .15s;}
.hs-btn-days{background:#E8E8E8;color:#444;}
.hs-btn-days:hover,.hs-btn-days.hs-active{background:#0062B1;color:#fff;}
.hs-btn-fetch{background:#0062B1;color:#fff;}
.hs-btn-fetch:hover{background:#004D99;}
.hs-btn-import-sel{background:#059669;color:#fff;}
.hs-btn-import-sel:hover{background:#047857;}
.hs-btn-import-all{background:#065F46;color:#fff;}
.hs-btn-import-all:hover{background:#064E3B;}
.hs-preview-table{width:100%;border-collapse:collapse;font-size:.8rem;margin-top:14px;}
.hs-preview-table th{background:#F3F4F6;padding:7px 10px;text-align:left;font-size:.65rem;text-transform:uppercase;letter-spacing:.07em;color:#6B7280;white-space:nowrap;}
.hs-preview-table td{padding:8px 10px;border-bottom:.5px solid #F3F4F6;vertical-align:middle;}
.hs-preview-table tr:hover td{background:#F9FAFB;}
.hs-result-staged{display:inline-block;padding:2px 8px;border-radius:10px;font-size:.68rem;font-weight:700;background:#D1FAE5;color:#065F46;}
.hs-result-skipped{display:inline-block;padding:2px 8px;border-radius:10px;font-size:.68rem;font-weight:700;background:#F3F4F6;color:#6B7280;}
.hs-result-error{display:inline-block;padding:2px 8px;border-radius:10px;font-size:.68rem;font-weight:700;background:#FEE2E2;color:#991B1B;}
</style>

<div class="page-header">
  <div>
    <h2>Incoming Leads<?php require_once __DIR__ . '/includes/procedures_service.php'; echo proc_help_link('new_request'); ?>
      <?php if ($total): ?>
        <span style="background:#C0211B;color:#fff;border-radius:12px;padding:2px 10px;font-size:.75rem;font-weight:700;margin-left:8px;vertical-align:middle"><?= $total ?></span>
      <?php endif; ?>
    </h2>
    <div class="sub">Auto-imported from HubSpot and from mails on info@ — direct clients are assigned every hour (see Seller load)</div>
  </div>
  <a href="request_add.php" class="btn btn-red">+ New Request</a>
</div>

<!-- HubSpot Sync Panel -->
<div class="hs-panel">
  <div class="hs-panel-head" onclick="hsTogglePanel()">
    <div class="hs-panel-head-left">
      <span>🔄</span>
      <strong>Sync from HubSpot</strong>
      <span>— fetch contacts &amp; iBot tickets not yet in staging</span>
    </div>
    <span id="hsChevron" style="color:#888;font-size:.8rem">▼</span>
  </div>
  <div class="hs-panel-body" id="hsPanelBody">
    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
      <button class="hs-btn hs-btn-days" onclick="hsFetch(1,this)">Last 24h</button>
      <button class="hs-btn hs-btn-days" onclick="hsFetch(7,this)">Last 7 days</button>
      <span style="color:#ccc">|</span>
      <input type="number" id="hsDaysInput" value="3" min="1" max="30"
             style="width:54px;padding:6px 8px;border:1px solid #D1D5DB;border-radius:6px;font-size:.78rem;text-align:center;">
      <span style="font-size:.78rem;color:#666">days</span>
      <button class="hs-btn hs-btn-fetch"
              onclick="hsFetch(parseInt(document.getElementById('hsDaysInput').value)||1,null)">Fetch</button>
      <span id="hsSpinner" style="display:none;font-size:.78rem;color:#888">&#9203; Loading&hellip;</span>
    </div>
    <div id="hsPreviewArea"></div>
  </div>
</div>

<!-- Seller load + automatic assignment (includes/lead_autoassign_service.php) -->
<?php if ($la):
    $laRun = $la['runs'][0] ?? null;
    $acc = $la['accuracy'];
    $langLabel = ['it' => 'IT', 'en' => 'EN', 'en (aiuto)' => 'EN help', 'other' => 'Other', 'kili' => 'Kilimanjaro', 'kenya_it' => 'Kenya (IT clients)'];
?>
<div class="la-panel">
  <div class="la-head" onclick="laToggle()">
    <span>⚖️</span>
    <strong>Seller load &amp; automatic assignment</strong>
    <span class="la-mode la-mode-<?= $la['mode'] ?>"><?= $la['mode'] === 'live' ? 'Live' : 'Shadow' ?></span>
    <span class="la-sub">
      <?php if ($laRun): ?>
        last run <?= h(date('d M H:i', strtotime($laRun['started_at']))) ?> —
        <?= (int)$laRun['evaluated'] ?> evaluated, <?= (int)$laRun['assigned'] ?> <?= $laRun['mode'] === 'live' ? 'assigned' : 'proposed' ?>, <?= (int)$laRun['held'] ?> held
        <?php if ($laRun['error']): ?> · <span style="color:#C0211B">failed: <?= h($laRun['error']) ?></span><?php endif; ?>
        <?php if ($laRun['sync_error']): ?> · <span style="color:#C0211B" title="<?= h($laRun['sync_error']) ?>">HubSpot sync failed</span><?php endif; ?>
      <?php else: ?>
        no run yet — the hourly job is not scheduled
      <?php endif; ?>
    </span>
    <span id="laChevron" style="margin-left:auto;color:#888;font-size:.8rem">▲</span>
  </div>
  <div class="la-body open" id="laBody">
    <div style="overflow-x:auto">
    <table class="la-table">
      <thead><tr>
        <th>Seller</th><th>Languages</th>
        <th class="num" title="Direct-client requests assigned today">Direct today</th>
        <th class="num" title="Direct-client requests assigned in the last 7 days — the job gives the next lead to the lowest">Direct 7 days</th>
        <th class="num">Direct 30 days</th>
        <th class="num" title="Agency requests assigned in the last 7 days">Agency 7 days</th>
        <th class="num" title="Open requests (all channels): not Booked, Lost, Cancelled or Parked">Open</th>
        <th class="num" title="Share of the leads: 50% = half of a colleague at 100%">Share</th>
        <th class="num" title="Maximum direct requests in 7 days: at the maximum the seller gets no more">Max 7 days</th>
        <th>Status</th>
      </tr></thead>
      <tbody>
      <?php $laAdmin = ($currentUser['role_name'] ?? '') === 'admin';
      foreach ($la['sellers'] as $s):
          $off = !$s['agent_id'] || !$s['active'] || $s['leave_today'] || $s['paused_today'] || $s['capped']; ?>
        <tr class="<?= $off ? 'off' : '' ?>">
          <td><strong><?= h($s['agent_name'] ?: $s['name']) ?></strong></td>
          <td><?php foreach ($s['langs'] as $lg): ?><span class="la-lang"><?= h($langLabel[$lg] ?? $lg) ?></span><?php endforeach; ?></td>
          <td class="num"><?= (int)$s['today'] ?></td>
          <td class="num"><strong><?= (int)$s['d7'] ?></strong></td>
          <td class="num"><?= (int)$s['d30'] ?></td>
          <td class="num"><?= (int)$s['agency_d7'] ?></td>
          <td class="num"><?= (int)$s['open'] ?></td>
          <td class="num" style="white-space:nowrap"><?= $s['share_pct'] !== 100 ? '<strong>' . (int)$s['share_pct'] . '%</strong>' : '100%' ?>
            <?php if ($s['next_share_from']): ?><div class="la-sub"><?= (int)$s['next_share_pct'] ?>% from <?= h(date('d M Y', strtotime($s['next_share_from']))) ?></div><?php endif; ?></td>
          <td class="num"><?= $s['max_7d'] !== null ? (int)$s['max_7d'] : '—' ?></td>
          <td>
            <?php if ($s['error']): ?><span style="color:#C0211B"><?= h($s['error']) ?></span>
            <?php elseif (!$s['active']): ?>Inactive
            <?php elseif ($s['leave_today']): ?><span class="la-leave">On leave until <?= h(date('d M', strtotime($s['leave_until']))) ?></span>
            <?php elseif ($s['paused_today']): ?><span class="la-leave">Paused until <?= h(date('d M', strtotime($s['pause_to']))) ?></span>
            <?php elseif ($s['capped']): ?><span class="la-leave">At the 7-day maximum</span>
            <?php else: ?><span style="color:#059669">Available</span><?php endif; ?>
            <?php if ($s['pause_from'] && !$s['paused_today']): ?><div class="la-sub">Pause <?= h(date('d M', strtotime($s['pause_from']))) ?> – <?= h(date('d M', strtotime($s['pause_to']))) ?></div><?php endif; ?>
            <?php if ($laAdmin && $s['agent_id']): ?><button type="button" class="la-link" onclick="laEdit(<?= (int)$s['agent_id'] ?>)">Edit</button><?php endif; ?>
          </td>
        </tr>
        <?php if ($laAdmin && $s['agent_id']): ?>
        <tr class="la-edit" id="laEdit<?= (int)$s['agent_id'] ?>"><td colspan="10">
          <form class="la-form" onsubmit="return laSaveRules(this)">
            <input type="hidden" name="agent_id" value="<?= (int)$s['agent_id'] ?>">
            <fieldset><legend>Share now</legend>
              <input type="number" name="share_pct" min="<?= LA_SHARE_MIN ?>" max="100" required value="<?= (int)$s['share_pct'] ?>" aria-label="Share now, %"> %</fieldset>
            <fieldset><legend>Then, from a date (optional)</legend>
              <input type="number" name="next_share_pct" min="<?= LA_SHARE_MIN ?>" max="100" value="<?= h((string)$s['next_share_pct']) ?>" aria-label="Future share, %"> % from
              <input type="date" name="next_share_from" value="<?= h((string)$s['next_share_from']) ?>" aria-label="Future share from"></fieldset>
            <fieldset><legend>Maximum in 7 days (empty = none)</legend>
              <input type="number" name="max_7d" min="1" max="999" value="<?= h((string)$s['max_7d']) ?>" aria-label="Maximum direct requests in 7 days"></fieldset>
            <fieldset><legend>Pause: no new leads (both days included)</legend>
              <input type="date" name="pause_from" value="<?= h((string)$s['pause_from']) ?>" aria-label="Pause from"> –
              <input type="date" name="pause_to" value="<?= h((string)$s['pause_to']) ?>" aria-label="Pause to"></fieldset>
            <button type="submit" class="la-btn">Save</button>
          </form>
          <div class="la-err" role="alert"></div>
        </td></tr>
        <?php endif; ?>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <div class="la-next">
      <span><b>Next lead →</b></span>
      <?php foreach (['it' => 'Italian', 'en' => 'English', 'other' => 'Other languages', 'kili' => 'Kilimanjaro', 'kenya_it' => 'Kenya, Italian client'] as $g => $lbl): $n = $la['next'][$g]; ?>
        <span title="<?= h($n['reason'] ?? 'nobody available') ?>"><?= $lbl ?>: <b><?= h($n['agent'] ?? '— nobody') ?></b></span>
      <?php endforeach; ?>
      <?php if (in_array($currentUser['role_name'] ?? '', ['admin'], true)): ?>
        <button type="button" class="la-btn" id="laRunBtn" style="margin-left:auto" onclick="laRunNow(this)"
                title="Sync HubSpot and evaluate the new leads now (<?= $la['mode'] === 'live' ? 'creates the requests' : 'shadow: creates nothing' ?>)">Run now</button>
      <?php endif; ?>
    </div>
    <div class="la-note">
      Rules: Kilimanjaro trekking → <?= h(implode(' / ', $la['pools']['kili'])) ?>; Kenya (without Tanzania) from Italian clients →
      <?= h(implode(' / ', $la['pools']['kenya_it'])) ?>; on leave, paused or at the maximum → the rules by language. Italian → <?= h(implode(' / ', $la['pools']['it'])) ?>; English → <?= h(implode(' / ', $la['pools']['en'])) ?>
      (<?= h(implode(' / ', $la['pools']['en_help'])) ?> help when he has many more or is not available;
      Italian clients writing in English — email .it, +39, Italian form, name, IP — go to the least loaded of
      <?= h(implode(' / ', array_unique(array_merge($la['pools']['en'], $la['pools']['en_help'])))) ?>);
      other languages → <?= h(implode(' / ', $la['pools']['other'])) ?>. Agencies, spam, duplicates and unclear leads stay here and Roberto gets a mail.
      <br>The lead goes to the fewest direct requests in 7 days, weighed by the share: 50% = about half the leads of a colleague at 100%.
      A trip with one seller only (Kilimanjaro, Kenya) ignores the share, not the maximum or the pause. Leads assigned by hand are never blocked.
      <?php if ($la['mode'] === 'shadow'): ?>
        <br><b>Shadow mode</b>: the job creates nothing, it only proposes (column "Auto").
        <?php if (!empty($acc['compared'])): ?>
          Last <?= (int)$acc['days'] ?> days: same seller as yours on <b><?= (int)$acc['same'] ?> / <?= (int)$acc['compared'] ?></b> leads<?php
          if (!empty($acc['held_then_approved'])) echo ' · held but you approved: ' . (int)$acc['held_then_approved'];
          if (!empty($acc['assigned_then_removed'])) echo ' · proposed but you merged / dismissed: ' . (int)$acc['assigned_then_removed']; ?>.
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- Toolbar -->
<div class="stage-toolbar">
  <a href="staging.php" class="stage-badge badge-all <?= !$filterDup&&!$filterSrc?'':'inactive' ?>">All <?= $total ?></a>
  <?php if ($nDef): ?>
    <a href="staging.php?dup=definite" class="stage-badge badge-def">🔴 Definite <?= $nDef ?></a>
  <?php endif; ?>
  <?php if ($nPoss): ?>
    <a href="staging.php?dup=possible" class="stage-badge badge-poss">🟡 Possible <?= $nPoss ?></a>
  <?php endif; ?>
  <?php if ($nClean): ?>
    <a href="staging.php?dup=clean"    class="stage-badge badge-clean">🟢 Clean <?= $nClean ?></a>
  <?php endif; ?>
  <div style="margin-left:auto;display:flex;gap:8px;">
    <select onchange="location='staging.php?src='+this.value+(<?= h(json_encode($filterDup?'&dup='.$filterDup:'')) ?>)" style="width:auto;padding:5px 10px;font-size:.78rem;">
      <option value="">All Sources</option>
      <option value="Form" <?= $filterSrc==='Form'?'selected':'' ?>>Form</option>
      <option value="iBot" <?= $filterSrc==='iBot'?'selected':'' ?>>iBot</option>
      <option value="Email" <?= $filterSrc==='Email'?'selected':'' ?>>Email</option>
    </select>
  </div>
</div>

<?php if (empty($leads)): ?>
  <div class="empty-state">
    <div class="icon">📭</div>
    <p>No incoming leads<?= $filterDup||$filterSrc ? ' matching this filter' : '' ?>.</p>
  </div>
<?php else: ?>
<div id="stageTableWrap" style="background:#fff;border-radius:10px;box-shadow:0 2px 12px rgba(0,0,0,.07);overflow:hidden;">
<table class="stage-table">
  <thead>
    <tr>
      <th>Received</th>
      <th>Name</th>
      <th>Source</th>
      <th>Pax</th>
      <th>Period</th>
      <th>Destination</th>
      <th>Dup?</th>
      <th title="Proposal of the hourly automatic assignment">Auto</th>
    </tr>
  </thead>
  <tbody>
    <?php foreach ($leads as $lead): ?>
    <tr onclick="openDrawer(<?= $lead['id'] ?>)" data-id="<?= $lead['id'] ?>">
      <td style="white-space:nowrap;color:#888;font-size:.75rem"><?= date('d M', strtotime($lead['date_received'])) ?></td>
      <td><strong><?= htmlspecialchars($lead['customer_name']) ?></strong>
          <?php if ($lead['email']): ?><div style="font-size:.72rem;color:#888"><?= htmlspecialchars($lead['email']) ?></div><?php endif; ?>
      </td>
      <td><span class="src-pill src-<?= $lead['source'] ?>"><?= $lead['source'] ?></span></td>
      <td><?= $lead['pax'] ?? '—' ?></td>
      <td style="font-size:.78rem"><?= htmlspecialchars($lead['period'] ?? '—') ?></td>
      <td style="font-size:.78rem"><?= htmlspecialchars($lead['destination'] ?? '—') ?></td>
      <td>
        <?php $df=$lead['dup_flag']; ?>
        <span class="dup-pill dup-<?= $df ?>">
          <?= $df==='definite'?'🔴 Definite':($df==='possible'?'🟡 Possible':'🟢 Clean') ?>
        </span>
        <?php if (!empty($lead['email_matches'])): ?>
          <span class="dup-pill dup-definite" title="Same email already in Requests">📧 Email</span>
        <?php endif; ?>
      </td>
      <td>
        <?php $au = $lead['auto']; ?>
        <?php if (!$au): ?><span class="auto-none">not checked yet</span>
        <?php elseif ($au['decision'] === 'assign'): ?><span class="auto-pill auto-assign" title="<?= h($au['reason']) ?>">→ <?= h($au['agent'] ?? '?') ?><?= $au['language'] ? ' · ' . h(strtoupper($au['language'])) : '' ?></span>
        <?php else: ?><span class="auto-pill auto-hold" title="<?= h($au['reason']) ?>">⚠ <?= h(implode(', ', $au['flags']) ?: 'held') ?></span><?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

<!-- Drawer overlay -->
<div class="drawer-overlay" id="drawerOverlay" onclick="closeDrawer()"></div>
<div class="drawer" id="drawer">
  <div class="drawer-head">
    <h3 id="drawerTitle">Lead Details</h3>
    <button class="drawer-close" onclick="closeDrawer()">✕</button>
  </div>
  <div class="drawer-body" id="drawerBody">
    <!-- populated by JS -->
  </div>
  <div class="action-bar">
    <h4>Action</h4>
    <div class="action-tabs">
      <button class="action-tab active" onclick="switchTab('approve')">✅ Approve</button>
      <button class="action-tab"        onclick="switchTab('merge')">🔗 Merge</button>
      <button class="action-tab"        onclick="switchTab('dismiss')">🗑 Dismiss</button>
    </div>

    <!-- APPROVE -->
    <div class="action-panel active" id="panel-approve">
      <form method="POST" action="staging_action.php" target="_blank" id="approveForm" onsubmit="return onApproveSubmit(this)">
        <input type="hidden" name="action" value="approve">
        <input type="hidden" name="staging_id" id="approveId">
        <!-- Editable customer name -->
        <div class="form-row full" style="margin-bottom:10px;">
          <div>
            <label style="font-size:.75rem;font-weight:600;display:block;margin-bottom:4px">👤 Customer Name</label>
            <input type="text" name="customer_name_override" id="customerNameInput"
                   placeholder="Customer name" oninput="onCustomerNameInput()">
            <div id="surnameGuessHint" style="display:none;font-size:.72rem;color:#b26a00;margin-top:3px">
              ✨ Surname guessed from the email address — please check
            </div>
          </div>
        </div>
        <div class="form-row">
          <div>
            <label style="font-size:.75rem;font-weight:600;display:block;margin-bottom:4px">Assign Agent *</label>
            <select name="agent_id" id="approveAgent" required onchange="updateFolderPreview()">
              <option value="">— Select Agent —</option>
              <?php foreach ($agents as $ag): ?>
                <option value="<?= $ag['id'] ?>" data-name="<?= htmlspecialchars($ag['name']) ?>"><?= htmlspecialchars($ag['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label style="font-size:.75rem;font-weight:600;display:block;margin-bottom:4px">Request Type</label>
            <select name="destination" id="approveDest">
              <option value="">— Keep existing —</option>
              <?php foreach (['Safari','Kilimanjaro','Safari+Beach','Meru Trekking','Trekking+Safari','Tailor-made','Other'] as $dt): ?>
                <option value="<?= $dt ?>"><?= $dt ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <!-- Channel (as request_add.php) -->
        <div style="margin:2px 0 10px;">
          <label style="font-size:.75rem;font-weight:600;display:block;margin-bottom:4px">Channel *</label>
          <div style="display:flex;gap:16px;flex-wrap:wrap;font-size:.8rem;">
            <?php foreach (['direct' => 'Direct', 'agency' => 'Agency', 'sb' => 'SB', 'other' => 'Other'] as $chv => $chl): ?>
              <label style="display:flex;align-items:center;gap:5px;cursor:pointer;">
                <input type="radio" name="channel" value="<?= $chv ?>" <?= $chv === 'direct' ? 'checked' : '' ?>
                       onchange="updateChannel()" style="accent-color:#C0211B;cursor:pointer;"> <?= $chl ?>
              </label>
            <?php endforeach; ?>
          </div>
        </div>
        <!-- Agency picker (channel Agency only; mandatory) -->
        <div id="agencyRow" style="display:none;margin-bottom:10px;">
          <label style="font-size:.75rem;font-weight:600;display:block;margin-bottom:4px">Agency *</label>
          <div style="position:relative">
            <div style="display:flex;gap:6px;align-items:stretch">
              <input type="text" id="agency_search" autocomplete="off" placeholder="Type to filter agencies…"
                     oninput="filterAgencies()" onfocus="filterAgencies()" onkeydown="agencyKeydown(event)" style="flex:1">
              <button type="button" onclick="openAddAgency()" title="Add a new agency"
                      style="white-space:nowrap;background:#fff;border:1px solid #D1D5DB;border-radius:6px;padding:0 10px;font-size:.78rem;cursor:pointer;">➕ Add</button>
            </div>
            <input type="hidden" id="agency_id" name="agency_id" value="" data-short="">
            <div id="agency_list" role="listbox"
                 style="position:absolute;z-index:30;left:0;right:0;top:100%;margin-top:2px;max-height:200px;overflow:auto;background:#fff;border:1px solid #D1D5DB;border-radius:6px;box-shadow:0 6px 18px rgba(0,0,0,.12);display:none"></div>
          </div>
        </div>
        <!-- Eleonora Ongaro blog-referral flag (direct clients only) -->
        <div id="eleonoraRow" style="margin:6px 0 10px;">
          <label style="display:flex;align-items:center;gap:8px;font-size:.78rem;font-weight:600;cursor:pointer;">
            <input type="checkbox" name="eleonora_ongaro" id="eleonoraFlag" value="1"
                   onchange="onEleonoraToggle()" style="width:14px;height:14px;cursor:pointer;">
            📝 Eleonora Ongaro referral — folder as <code>(<span id="eleonoraAgentHint">Agent</span>-EleonoraOngaro)</code>
          </label>
        </div>
        <!-- Folder name: built from name / channel / agency / agent; editable by hand -->
        <div id="folderPreviewRow" style="margin-bottom:10px;display:none;">
          <label style="font-size:.75rem;font-weight:600;display:flex;align-items:center;gap:8px;margin-bottom:4px">
            📁 Dropbox Folder Name
            <span id="folderEditedTag" style="display:none;font-weight:700;color:#92400E;background:#FEF3C7;border-radius:8px;padding:1px 7px;font-size:.68rem">edited by hand</span>
            <a href="#" id="folderResetLink" onclick="resetFolderName();return false;" style="display:none;font-weight:400;font-size:.72rem;color:#0062B1">↺ rebuild</a>
          </label>
          <input type="text" id="folderNameInput"
                 style="font-family:monospace;font-size:.82rem;color:#C0211B;"
                 oninput="onFolderInput()" placeholder="Folder name">
          <!-- sent only when the operator edited the name by hand -->
          <input type="hidden" name="folder_name_override" id="folderNameOverride" value="">
          <div id="folderError" style="display:none;margin-top:4px;font-size:.72rem;color:#991B1B"></div>
        </div>
        <!-- Notify agent checkbox -->
        <div style="margin:6px 0 12px;">
          <label style="display:flex;align-items:center;gap:8px;font-size:.78rem;font-weight:600;cursor:pointer;">
            <input type="checkbox" name="notify_agent" value="1" checked style="width:14px;height:14px;cursor:pointer;">
            Send email notification to assigned agent
          </label>
        </div>
        <div style="display:flex;gap:8px;margin-top:4px;">
          <button type="submit" class="btn-approve">✅ Approve &amp; Create Request</button>
        </div>
      </form>
    </div>

    <!-- MERGE -->
    <div class="action-panel" id="panel-merge">
      <form method="POST" action="staging_action.php" target="_blank" onsubmit="afterProcess(this)">
        <input type="hidden" name="action" value="merge">
        <input type="hidden" name="staging_id" id="mergeId">
        <div class="form-row full">
          <div>
            <label style="font-size:.75rem;font-weight:600;display:block;margin-bottom:4px">Merge into Request ID</label>
            <input type="text" name="target_request_id" id="mergeTarget" placeholder="e.g. 142" required>
          </div>
        </div>
        <p style="font-size:.75rem;color:#6B7280;margin:4px 0 10px">Appends this lead's initial request to the existing request's notes. Then deletes from staging.</p>
        <div style="margin:6px 0 12px;">
          <label style="display:flex;align-items:center;gap:8px;font-size:.78rem;font-weight:600;cursor:pointer;">
            <input type="checkbox" name="notify_owner" value="1" checked style="width:14px;height:14px;cursor:pointer;">
            Send email notification to request owner
          </label>
        </div>
        <button type="submit" class="btn-merge">🔗 Merge</button>
      </form>
    </div>

    <!-- DISMISS -->
    <div class="action-panel" id="panel-dismiss">
      <form method="POST" action="staging_action.php">
        <input type="hidden" name="action" value="dismiss">
        <input type="hidden" name="staging_id" id="dismissId">
        <p style="font-size:.82rem;color:#6B7280;margin:0 0 12px">Permanently removes this lead from staging (spam, test, etc.).</p>
        <div class="form-row full" id="dismissNotifyRow" style="display:none;margin-bottom:10px;">
          <div>
            <label style="font-size:.75rem;font-weight:600;display:block;margin-bottom:4px">Duplicate Request ID</label>
            <input type="text" name="target_request_id" id="dismissTarget" placeholder="e.g. 2282">
          </div>
        </div>
        <div style="margin:6px 0 12px;display:none;" id="dismissNotifyCheckRow">
          <label style="display:flex;align-items:center;gap:8px;font-size:.78rem;font-weight:600;cursor:pointer;">
            <input type="checkbox" name="notify_owner" id="dismissNotifyCheck" value="1" style="width:14px;height:14px;cursor:pointer;">
            Notify the agent who owns that request (FYI, no merge)
          </label>
        </div>
        <button type="submit" class="btn-dismiss">🗑 Dismiss &amp; Delete</button>
      </form>
    </div>
  </div>
</div>

<!-- Add Agency modal (same as request_add.php) -->
<div id="addAgencyOverlay" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:1000;align-items:center;justify-content:center">
  <div style="background:#fff;border-radius:10px;max-width:430px;width:92%;padding:20px;box-shadow:0 12px 40px rgba(0,0,0,.3)">
    <div style="font-size:1.05rem;font-weight:700;margin-bottom:12px">Add Agency</div>
    <div id="addAgencyError" style="display:none;background:#FEE2E2;border:1px solid #C0211B;color:#991B1B;border-radius:6px;padding:8px 12px;font-size:.82rem;margin-bottom:10px"></div>
    <label for="aa_nome" style="font-size:.75rem;font-weight:600;display:block;margin-bottom:4px">Agency name *</label>
    <input type="text" id="aa_nome" autocomplete="off" placeholder="e.g. Go World Travel" style="margin-bottom:10px">
    <label for="aa_short" style="font-size:.75rem;font-weight:600;display:block;margin-bottom:4px">Short code (optional)</label>
    <input type="text" id="aa_short" autocomplete="off" placeholder="auto-generated from name if blank" style="margin-bottom:10px">
    <div style="font-size:.75rem;font-weight:600;margin-bottom:4px">Type</div>
    <div style="display:flex;gap:16px;flex-wrap:wrap;font-size:.8rem">
      <label style="display:flex;align-items:center;gap:5px;cursor:pointer"><input type="radio" name="aa_type" value="savannah" checked> Savannah</label>
      <label style="display:flex;align-items:center;gap:5px;cursor:pointer"><input type="radio" name="aa_type" value="promoservice"> Promoservice&nbsp;(-PS)</label>
      <label style="display:flex;align-items:center;gap:5px;cursor:pointer"><input type="radio" name="aa_type" value="lamprati"> Lamprati&nbsp;(-LAM)</label>
      <label style="display:flex;align-items:center;gap:5px;cursor:pointer"><input type="radio" name="aa_type" value="elena"> Elena&nbsp;(-ELE)</label>
    </div>
    <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:16px">
      <button type="button" class="btn-dismiss" onclick="closeAddAgency()">Cancel</button>
      <button type="button" class="btn-approve" id="aa_submit" onclick="submitAddAgency()">Create agency</button>
    </div>
  </div>
</div>

<!-- Lead data for JS -->
<script>
const LEADS = <?= json_encode(array_column($leads, null, 'id'), JSON_UNESCAPED_UNICODE) ?>;

// Seller load panel: collapsed state remembered per browser; "Run now" = one run of the hourly job (staging_action.php).
function laToggle(force) {
  const b = document.getElementById('laBody');
  if (!b) return;
  const open = typeof force === 'boolean' ? force : !b.classList.contains('open');
  b.classList.toggle('open', open);
  document.getElementById('laChevron').textContent = open ? '▲' : '▼';
  try { localStorage.setItem('laPanelOpen', open ? '1' : '0'); } catch (e) {}
}
try { if (localStorage.getItem('laPanelOpen') === '0') laToggle(false); } catch (e) {}
// Share / weekly maximum / pause of a seller (admin): la_rules_save() through staging_action.php.
function laEdit(id) { document.getElementById('laEdit' + id).classList.toggle('open'); }
function laSaveRules(form) {
  const btn = form.querySelector('button'), err = form.parentNode.querySelector('.la-err');
  const body = new URLSearchParams(new FormData(form));
  body.set('action', 'seller_rules_save');
  btn.disabled = true; err.textContent = '';
  fetch('staging_action.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body })
    .then(r => r.json())
    .then(j => { if (!j.ok) throw new Error(j.error || 'Not saved'); location.reload(); })
    .catch(e => { err.textContent = e.message; btn.disabled = false; });
  return false;
}
function laRunNow(btn) {
  btn.disabled = true; btn.textContent = 'Running…';
  fetch('staging_action.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                                body: new URLSearchParams({ action: 'autoassign_run' }) })
    .then(r => r.json())
    .then(j => { alert(j.msg || j.error || 'Done'); location.reload(); })
    .catch(e => { alert('Run failed: ' + e.message); btn.disabled = false; btn.textContent = 'Run now'; });
}
window.AGENCIES = <?= json_encode($agencyJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

// Folder name preview — mirrors bs_request_folder_name() / bs_camel_case() in
// includes/booking_service.php, which builds the real name on the server.
function toCamelCase(name) {
    name = name.trim();
    if (!name.includes(' ') && !name.includes('-')) return name;
    return name.split(/[\s\-]+/)
               .filter(p => p.length > 0)
               .map(p => {   // mixed-case word kept ("DeSanctis"), as bs_camel_case()
                   const mixed = p !== p.toLowerCase() && p !== p.toUpperCase();
                   return p.charAt(0).toUpperCase() + (mixed ? p.slice(1) : p.slice(1).toLowerCase());
               })
               .join('');
}
function channelValue() {
    const r = document.querySelector('#approveForm input[name="channel"]:checked');
    return r ? r.value : 'direct';
}
function buildFolderName(customerName, agentName) {
    const namePart  = toCamelCase(customerName);
    const agentPart = agentName.replace(/\s+/g, '');
    const ch = channelValue();
    if (ch === 'agency') {
        const hid = document.getElementById('agency_id');
        const ag  = hid.value ? (hid.dataset.short || '').replace(/[^\w\-]/g, '') : '?';
        return namePart + '(' + ag + '-' + agentPart + ')';
    }
    if (ch === 'sb')    return namePart + '(' + agentPart + '-SB)';
    if (ch === 'other') return namePart + '(' + agentPart + ')';
    const tag = document.getElementById('eleonoraFlag').checked ? 'EleonoraOngaro' : 'Drct';
    return namePart + '(' + agentPart + '-' + tag + ')';
}
// Same rule as bs_folder_name_error(): "Name(Tag)", exactly one "(…)" tag at the end.
function folderNameError(name) {
    name = name.trim();
    if (!name) return 'Folder name is empty.';
    if (/[\/\\]/.test(name)) return 'Folder name must not contain "/" or "\\".';
    if (!/^[^()]+\([^()]+\)$/.test(name)) return 'Exactly one "(…)" tag, at the end — e.g. MarioRossi(Roberto-Drct).';
    return '';
}

// Toggling the referral flag regenerates the folder name from scratch.
function onEleonoraToggle() {
    setFolderEdited(false);
    updateFolderPreview();
}

// Channel change: show the agency picker only for Agency (dropping a selection when
// leaving it), the referral flag only for Direct; rebuild the folder name.
function updateChannel() {
    const ch = channelValue();
    document.getElementById('agencyRow').style.display = ch === 'agency' ? 'block' : 'none';
    if (ch !== 'agency') clearAgency();
    document.getElementById('eleonoraRow').style.display = ch === 'direct' ? 'block' : 'none';
    if (ch !== 'direct') document.getElementById('eleonoraFlag').checked = false;
    setFolderEdited(false);
    updateFolderPreview();
}

let currentLeadName = '';
let folderUserEdited = false;

function setFolderEdited(on) {
    folderUserEdited = on;
    document.getElementById('folderEditedTag').style.display = on ? 'inline' : 'none';
    document.getElementById('folderResetLink').style.display = on ? 'inline' : 'none';
    if (!on) document.getElementById('folderError').style.display = 'none';
}
function onFolderInput() {
    setFolderEdited(true);
    const err = folderNameError(document.getElementById('folderNameInput').value);
    const box = document.getElementById('folderError');
    box.textContent = err;
    box.style.display = err ? 'block' : 'none';
}
function resetFolderName() {
    setFolderEdited(false);
    updateFolderPreview();
}

function updateFolderPreview() {
    const sel = document.getElementById('approveAgent');
    const opt = sel.options[sel.selectedIndex];
    const row = document.getElementById('folderPreviewRow');
    const inp = document.getElementById('folderNameInput');
    const name = document.getElementById('customerNameInput').value.trim();
    const agentName = (opt && (opt.dataset.name || opt.text)) || 'Agent';
    document.getElementById('eleonoraAgentHint').textContent =
        sel.value ? agentName.replace(/\s+/g, '') : 'Agent';
    if (!sel.value || !name) { row.style.display = 'none'; return; }
    row.style.display = 'block';
    if (!folderUserEdited) {
        inp.value = buildFolderName(name, opt.dataset.name || opt.text);
    }
}

function onCustomerNameInput() {
    if (!folderUserEdited) updateFolderPreview();
}

// Approve: agency mandatory for channel Agency; a hand-edited folder name must be
// valid and is the only case where folder_name_override is sent (else the server
// builds the name itself).
function onApproveSubmit(form) {
    if (channelValue() === 'agency') {
        const hidden = document.getElementById('agency_id');
        const search = document.getElementById('agency_search');
        if (!hidden.value && search) {   // typed text matching exactly one agency name
            const typed = search.value.trim().toLowerCase();
            const m = typed ? window.AGENCIES.find(a => a.nome.toLowerCase() === typed) : null;
            if (m) selectAgency(m.id);
        }
        if (!hidden.value) {
            alert('Please select an agency (type to filter, or use ➕ Add).');
            if (search) search.focus();
            return false;
        }
    }
    const inp = document.getElementById('folderNameInput');
    const ovr = document.getElementById('folderNameOverride');
    ovr.value = '';
    if (folderUserEdited) {
        const err = folderNameError(inp.value);
        if (err) { alert('Folder name: ' + err); inp.focus(); return false; }
        ovr.value = inp.value.trim();
    }
    afterProcess(form);
    return true;
}

// ── Agency searchable picker (as request_add.php, without the email suggestions) ──
function agencyEls() {
  return {
    search: document.getElementById('agency_search'),
    hidden: document.getElementById('agency_id'),
    list:   document.getElementById('agency_list'),
  };
}
function filterAgencies() {
  const { search, list } = agencyEls();
  const q = search.value.trim().toLowerCase();
  // Typing again drops the previous selection until one is picked.
  const { hidden } = agencyEls();
  if (hidden.value) {
    const cur = window.AGENCIES.find(x => x.id === parseInt(hidden.value, 10));
    if (!cur || cur.nome.toLowerCase() !== q) { hidden.value = ''; hidden.dataset.short = ''; updateFolderPreview(); }
  }
  const matches = window.AGENCIES.filter(a =>
    !q || a.nome.toLowerCase().includes(q) || (a.short || '').toLowerCase().includes(q)
  ).slice(0, 60);
  if (!matches.length) {
    list.innerHTML = '<div style="padding:8px 12px;color:#888;font-size:.8rem">No match — use ➕ Add to create it</div>';
    list.style.display = 'block';
    return;
  }
  list.innerHTML = matches.map(a =>
    '<div class="agency-opt" data-id="' + a.id + '" style="padding:6px 12px;cursor:pointer;font-size:.8rem;border-bottom:1px solid #f1f1f1">' +
      esc(a.nome) + ' <span style="color:#888;font-size:.72rem">' + esc(a.short) + '</span></div>'
  ).join('');
  list.style.display = 'block';
  list.querySelectorAll('.agency-opt').forEach(el => {
    el.addEventListener('mousedown', function (e) { e.preventDefault(); selectAgency(parseInt(this.dataset.id, 10)); });
    el.addEventListener('mouseenter', function () { this.style.background = '#F0FDF4'; });
    el.addEventListener('mouseleave', function () { this.style.background = ''; });
  });
}
function selectAgency(id) {
  const { search, hidden, list } = agencyEls();
  const a = window.AGENCIES.find(x => x.id === id);
  if (!a) return;
  hidden.value = a.id;
  hidden.dataset.short = a.short || '';
  search.value = a.nome;
  list.style.display = 'none';
  updateFolderPreview();
}
function clearAgency() {
  const { search, hidden, list } = agencyEls();
  hidden.value = ''; hidden.dataset.short = '';
  search.value = '';
  list.style.display = 'none';
}
function agencyKeydown(e) {
  if (e.key === 'Escape') agencyEls().list.style.display = 'none';
}
document.addEventListener('click', function (e) {
  const { search, list } = agencyEls();
  if (e.target === search || list.contains(e.target)) return;
  list.style.display = 'none';
});

// ── Add Agency modal (ajax_create_agency.php, as request_add.php) ──
function openAddAgency() {
  document.getElementById('aa_nome').value  = document.getElementById('agency_search').value.trim();
  document.getElementById('aa_short').value = '';
  document.getElementById('addAgencyError').style.display = 'none';
  document.getElementById('addAgencyOverlay').style.display = 'flex';
  document.getElementById('aa_nome').focus();
}
function closeAddAgency() { document.getElementById('addAgencyOverlay').style.display = 'none'; }
function submitAddAgency() {
  const nome   = document.getElementById('aa_nome').value.trim();
  const short  = document.getElementById('aa_short').value.trim();
  const type   = (document.querySelector('input[name="aa_type"]:checked') || {}).value || 'savannah';
  const errBox = document.getElementById('addAgencyError');
  const btn    = document.getElementById('aa_submit');
  if (!nome) { errBox.textContent = 'Agency name is required.'; errBox.style.display = 'block'; return; }
  btn.disabled = true; btn.textContent = 'Saving…';
  const body = new URLSearchParams({ nome: nome, short_name: short, type: type });
  fetch('ajax_create_agency.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body })
    .then(r => r.json())
    .then(j => {
      // Success, or a duplicate that still hands back the existing id → select it.
      if (!j || (!j.success && !j.id)) throw new Error((j && j.message) || 'Could not create the agency.');
      if (!window.AGENCIES.some(a => a.id === j.id)) {
        window.AGENCIES.push({ id: j.id, nome: j.nome, short: j.short_name });
        window.AGENCIES.sort((a, b) => a.nome.localeCompare(b.nome));
      }
      selectAgency(j.id);
      closeAddAgency();
    })
    .catch(err => { errBox.textContent = err.message; errBox.style.display = 'block'; })
    .finally(() => { btn.disabled = false; btn.textContent = 'Create agency'; });
}

// "MARIO ROSSI" / "mario rossi" → "Mario Rossi". Per word: only words typed
// all-lower or all-upper are fixed, so "McDonald" is kept. Parts joined by
// "-" or "'" are capitalised too ("anna-maria d'amico" → "Anna-Maria D'Amico").
function fixNameCase(name) {
  return String(name || '').trim().split(/\s+/).map(function (w) {
    if (w !== w.toLowerCase() && w !== w.toUpperCase()) return w;   // mixed case: keep
    return w.toLowerCase().replace(/(^|[-'’])(\S)/g, function (m, sep, ch) { return sep + ch.toUpperCase(); });
  }).join(' ');
}

// Single first name + "firstname.surname@" / "firstnamesurname91@" / "s.surname@" → "Firstname Surname".
// Returns '' when the email gives no safe guess.
function guessSurnameFromEmail(name, email) {
  const first = String(name || '').trim();
  if (!first || /\s/.test(first) || !/^[a-zà-ÿ'-]{2,}$/i.test(first)) return '';
  const local = String(email || '').split('@')[0].toLowerCase();
  const f = first.toLowerCase();
  const tokens = local.split(/[._\-+]+/).map(t => t.replace(/[^a-zà-ÿ]/g, '')).filter(Boolean);
  let surname = '';
  if (tokens.length >= 2) {
    const i = tokens.findIndex(t => t === f || t === f[0]);
    const rest = tokens.filter((t, j) => j !== i && t.length >= 3);
    if (i !== -1 && rest.length === 1) surname = rest[0];
  } else if (tokens.length === 1) {
    const t = tokens[0];
    if (t.startsWith(f) && t.length - f.length >= 3) surname = t.slice(f.length);
    else if (t.endsWith(f) && t.length - f.length >= 3) surname = t.slice(0, t.length - f.length);
  }
  return surname ? fixNameCase(first + ' ' + surname) : '';
}

function openDrawer(id) {
  const l = LEADS[id];
  if (!l) return;

  document.getElementById('drawerTitle').textContent = l.customer_name;
  document.getElementById('approveId').value  = id;
  document.getElementById('mergeId').value    = id;
  document.getElementById('dismissId').value  = id;

  // Populate editable name; reset folder state
  currentLeadName = l.customer_name;
  setFolderEdited(false);
  const guessedName = guessSurnameFromEmail(l.customer_name, l.email);
  document.getElementById('customerNameInput').value = guessedName || fixNameCase(l.customer_name);
  document.getElementById('surnameGuessHint').style.display = guessedName ? '' : 'none';
  document.getElementById('approveAgent').value = '';
  document.querySelector('#approveForm input[name="channel"][value="direct"]').checked = true;
  clearAgency();
  document.getElementById('agencyRow').style.display = 'none';
  document.getElementById('eleonoraRow').style.display = 'block';
  document.getElementById('eleonoraFlag').checked = false;
  document.getElementById('eleonoraAgentHint').textContent = 'Agent';
  document.getElementById('folderPreviewRow').style.display = 'none';
  document.getElementById('folderNameInput').value = '';
  document.getElementById('folderNameOverride').value = '';

  // Pre-select destination if already set
  const ds = document.getElementById('approveDest');
  for (let i=0;i<ds.options.length;i++) {
    if (ds.options[i].value === l.destination) { ds.selectedIndex=i; break; }
  }

  // Proposal of the automatic assignment: pre-select its seller (and the Eleonora Ongaro tag)
  const au = l.auto;
  if (au && au.decision === 'assign' && au.agent_id) {
    const sel = document.getElementById('approveAgent');
    if ([...sel.options].some(o => o.value === String(au.agent_id))) sel.value = String(au.agent_id);
    if (au.direct_tag === 'EleonoraOngaro') document.getElementById('eleonoraFlag').checked = true;
    updateFolderPreview();
  }

  // Resolve the best-matching existing Request ID (email match wins, then name match)
  let dupTargetId = '';
  if (l.email_matches && l.email_matches.length) {
    dupTargetId = l.email_matches[0].id;
  } else if (l.dup_flag !== 'clean' && l.dup_refs) {
    const refs = JSON.parse(l.dup_refs);
    const reqRef = (refs || []).find(r => r.table === 'requests');
    if (reqRef) dupTargetId = reqRef.id;
  }
  document.getElementById('dismissTarget').value = dupTargetId;
  document.getElementById('dismissNotifyRow').style.display = dupTargetId ? 'block' : 'none';
  document.getElementById('dismissNotifyCheckRow').style.display = dupTargetId ? 'block' : 'none';
  document.getElementById('dismissNotifyCheck').checked = !!dupTargetId;

  // Build body HTML
  let html = '';

  if (au) {
    const ok = au.decision === 'assign';
    html += '<div class="drawer-section">Automatic assignment' + (au.mode === 'shadow' ? ' (shadow)' : '') + '</div>';
    html += '<div class="auto-box ' + (ok ? 'assign' : 'hold') + '">'
          + (ok ? '→ <b>' + esc(au.agent || '?') + '</b>' + (au.direct_tag ? ' · ' + esc(au.direct_tag) : '') + '<br>'
                : '<b>⚠ Held — a person decides</b><br>')
          + esc(au.reason || '') + '</div>';
  }

  // Info grid
  html += '<div class="drawer-section">Contact Info</div><dl class="info-grid">';
  html += row('Source',   srcPill(l.source));
  html += row('Email',    esc(l.email||'—'));
  html += row('Phone',    esc(l.phone||'—'));
  html += row('Pax',      l.pax||'—');
  html += row('Period',   esc(l.period||'—'));
  html += row('Dest.',    esc(l.destination||'—'));
  html += row('Received', esc(l.date_received));
  html += '</dl>';

  // Duplicate warnings (name-based)
  if (l.dup_flag !== 'clean' && l.dup_refs) {
    const refs = JSON.parse(l.dup_refs);
    if (refs && refs.length) {
      html += '<div class="drawer-section">Duplicate Matches (Name)</div>';
      refs.forEach(r => {
        const cls = r.level==='definite' ? 'dup-match-def' : 'dup-match-poss';
        const lbl = r.level==='definite' ? '🔴' : '🟡';
        const url = r.table==='requests' ? 'request_view.php?id='+r.id : '#';
        html += `<div class="dup-match ${cls}">
          ${lbl} <strong>${esc(r.name)}</strong> — ${esc(r.match)} match
          ${r.table==='requests' ? `<a href="${url}" target="_blank" style="margin-left:8px;font-size:.75rem">View →</a>` : '(in staging)'}
        </div>`;
      });
    }
  }

  // Email duplicate warnings
  if (l.email_matches && l.email_matches.length) {
    html += '<div class="drawer-section" style="color:#991B1B;">⚠ Same Email Already on File</div>';
    l.email_matches.forEach(m => {
      html += `<div class="dup-match dup-match-def">
        🔴 <strong>${esc(m.name)}</strong>
        <a href="request_view.php?id=${m.id}" target="_blank" style="margin-left:8px;font-size:.75rem;color:#991B1B;">View Request #${m.id} →</a>
      </div>`;
    });
  }

  // Initial request
  html += '<div class="drawer-section">Initial Request</div>';
  html += `<div class="req-text">${esc(l.initial_request||'—')}</div>`;

  document.getElementById('drawerBody').innerHTML = html;
  document.getElementById('drawer').classList.add('open');
  document.getElementById('drawerOverlay').classList.add('open');
  switchTab('approve');
}

// After approve/merge, the request opens in a new tab. Just remove the
// just-processed lead's row from the list so it disappears — do NOT reload the
// whole page: a reload would wipe an assignment the user may already have
// started on a different lead (its drawer/form is filled in but not submitted).
function afterProcess(form) {
  const idField = form ? form.querySelector('input[name="staging_id"]') : null;
  const id = idField ? idField.value : null;
  closeDrawer();
  if (!id) return;
  const tr = document.querySelector('tr[data-id="' + id + '"]');
  if (tr) tr.remove();
  try { delete LEADS[id]; } catch (e) {}
  updateIncomingCount();
}

// Keep the Incoming nav badge and the empty-state in sync after a row is removed.
function updateIncomingCount() {
  const remaining = document.querySelectorAll('.stage-table tbody tr').length;
  const badge = document.getElementById('incomingBadge');
  if (badge) {
    if (remaining > 0) { badge.textContent = remaining; badge.style.display = ''; }
    else { badge.style.display = 'none'; }
  }
  if (remaining === 0) {
    const wrap = document.getElementById('stageTableWrap');
    if (wrap) {
      wrap.outerHTML =
        '<div class="empty-state"><div class="icon">📭</div>' +
        '<p>No incoming leads.</p></div>';
    }
  }
}

function closeDrawer() {
  document.getElementById('drawer').classList.remove('open');
  document.getElementById('drawerOverlay').classList.remove('open');
}

function switchTab(tab) {
  document.querySelectorAll('.action-tab').forEach((b,i)=>{
    b.classList.toggle('active', ['approve','merge','dismiss'][i]===tab);
  });
  ['approve','merge','dismiss'].forEach(t=>{
    document.getElementById('panel-'+t).classList.toggle('active', t===tab);
  });
}

function row(label, val) {
  return `<dt>${label}</dt><dd>${val}</dd>`;
}
function esc(s) {
  const d=document.createElement('div');
  d.appendChild(document.createTextNode(String(s||'')));
  return d.innerHTML;
}
function srcPill(s) {
  return `<span class="src-pill src-${s}">${s}</span>`;
}

// ── HubSpot Sync Panel ──────────────────────────────────────────────────────
let hsDays = 1;

function hsTogglePanel() {
  const body = document.getElementById('hsPanelBody');
  const chev = document.getElementById('hsChevron');
  const open = body.classList.toggle('open');
  chev.textContent = open ? '▲' : '▼';
}

function hsFetch(days, btn) {
  hsDays = days;
  document.querySelectorAll('.hs-btn-days').forEach(b => b.classList.remove('hs-active'));
  if (btn) btn.classList.add('hs-active');
  document.getElementById('hsSpinner').style.display = 'inline';
  document.getElementById('hsPreviewArea').innerHTML = '';

  fetch('staging_action.php', {
    method: 'POST',
    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
    body: 'action=hubspot_preview&days=' + encodeURIComponent(days)
  })
  .then(r => r.json())
  .then(data => {
    document.getElementById('hsSpinner').style.display = 'none';
    if (data.error) {
      document.getElementById('hsPreviewArea').innerHTML =
        '<p style="color:#991B1B;margin-top:12px;font-size:.82rem">&#9888; ' + esc(data.error) + '</p>';
      return;
    }
    hsRenderPreview(data);
  })
  .catch(() => {
    document.getElementById('hsSpinner').style.display = 'none';
    document.getElementById('hsPreviewArea').innerHTML =
      '<p style="color:#991B1B;margin-top:12px;font-size:.82rem">&#9888; Request failed.</p>';
  });
}

function hsRenderPreview(data) {
  const area = document.getElementById('hsPreviewArea');
  if (!data.leads || data.leads.length === 0) {
    area.innerHTML = '<p style="color:#059669;margin-top:14px;font-size:.82rem">&#10003; No new leads found — staging is up to date.</p>';
    return;
  }
  let html = `
    <div style="display:flex;align-items:center;justify-content:space-between;margin-top:14px;margin-bottom:6px;flex-wrap:wrap;gap:8px;">
      <span style="font-size:.82rem;color:#444">
        <strong>${data.total}</strong> lead${data.total > 1 ? 's' : ''} found — not yet in staging
      </span>
      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
        <label style="font-size:.75rem;color:#666;cursor:pointer;display:flex;align-items:center;gap:4px;">
          <input type="checkbox" id="hsSelectAll" onchange="hsToggleAll(this)"> Select all
        </label>
        <button class="hs-btn hs-btn-import-sel" onclick="hsImportSelected()">&#8659; Import Selected</button>
        <button class="hs-btn hs-btn-import-all" onclick="hsImportAll()">&#8659; Import All (${data.total})</button>
      </div>
    </div>
    <div style="overflow-x:auto;">
    <table class="hs-preview-table">
      <thead><tr>
        <th style="width:30px;"></th>
        <th>Name</th>
        <th>Source</th>
        <th>Email / Phone</th>
        <th>Pax</th>
        <th>Period</th>
        <th>Date (GMT+3)</th>
      </tr></thead>
      <tbody>`;
  data.leads.forEach(l => {
    const contactLine = [l.email, l.phone].filter(Boolean).join('<br>');
    html += `<tr>
      <td><input type="checkbox" class="hs-check" value="${esc(l.hubspot_id)}"></td>
      <td><strong>${esc(l.customer_name)}</strong></td>
      <td>${srcPill(l.source)}</td>
      <td style="font-size:.75rem">${contactLine || '—'}</td>
      <td>${l.pax || '—'}</td>
      <td style="font-size:.75rem">${esc(l.period || '—')}</td>
      <td style="font-size:.75rem;white-space:nowrap">${esc(l.date || '—')}</td>
    </tr>`;
  });
  html += '</tbody></table></div>';
  area.innerHTML = html;
}

function hsToggleAll(cb) {
  document.querySelectorAll('.hs-check').forEach(c => c.checked = cb.checked);
}

function hsImportSelected() {
  const ids = [...document.querySelectorAll('.hs-check:checked')].map(c => c.value);
  if (!ids.length) { alert('Select at least one lead to import.'); return; }
  hsDoImport(ids);
}
function hsImportAll() { hsDoImport([]); }

function hsDoImport(selectedIds) {
  document.getElementById('hsSpinner').style.display = 'inline';
  document.getElementById('hsPreviewArea').innerHTML = '';

  fetch('staging_action.php', {
    method: 'POST',
    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
    body: 'action=hubspot_import&days=' + encodeURIComponent(hsDays)
        + '&selected=' + encodeURIComponent(JSON.stringify(selectedIds))
  })
  .then(r => r.json())
  .then(data => {
    document.getElementById('hsSpinner').style.display = 'none';
    if (data.error) {
      document.getElementById('hsPreviewArea').innerHTML =
        '<p style="color:#991B1B;margin-top:12px;font-size:.82rem">&#9888; ' + esc(data.error) + '</p>';
      return;
    }
    let html = `<div style="margin-top:14px;padding:12px 16px;background:#F0FDF4;border:1px solid #86EFAC;border-radius:8px;font-size:.82rem;">
      &#10003; <strong>Import complete</strong> — staged: <strong>${data.staged}</strong> | skipped: <strong>${data.skipped}</strong>
    </div>`;
    if (data.results && data.results.length) {
      html += '<table class="hs-preview-table" style="margin-top:10px;"><thead><tr><th>Name</th><th>Status</th><th>Detail</th></tr></thead><tbody>';
      data.results.forEach(r => {
        const cls = r.status === 'staged' ? 'hs-result-staged'
                  : r.status === 'error'  ? 'hs-result-error'
                  : 'hs-result-skipped';
        html += `<tr>
          <td><strong>${esc(r.name)}</strong></td>
          <td><span class="${cls}">${esc(r.status)}</span></td>
          <td style="font-size:.75rem;color:#666">${esc(r.message)}</td>
        </tr>`;
      });
      html += '</tbody></table>';
    }
    if (data.staged > 0) {
      html += '<p style="margin-top:12px;font-size:.8rem">'
            + '<a href="staging.php" style="color:#0062B1;font-weight:700">&#8635; Reload staging to see new leads &rarr;</a></p>';
    }
    document.getElementById('hsPreviewArea').innerHTML = html;
  })
  .catch(() => {
    document.getElementById('hsSpinner').style.display = 'none';
    document.getElementById('hsPreviewArea').innerHTML =
      '<p style="color:#991B1B;margin-top:12px;font-size:.82rem">&#9888; Request failed.</p>';
  });
}
</script>

<?php include 'includes/footer.php'; ?>

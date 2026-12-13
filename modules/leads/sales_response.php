<?php
/**
 * sales_response.php — how fast the sellers answer clients by email. Admin / manager: every seller, reminders.
 * Everyone else: only their own numbers and mails (their agent = users.agent_id), no reminders.
 * Same numbers as the weekly email and the Agent API sales_response_status: sr_report() in
 * includes/sales_response_service.php. Headers only: no mail body is ever shown. Page in English, emails in Italian.
 * Unanswered list: filter by seller (ua), tick the mails and send the seller a reminder (sr_send_reminder()).
 * Admin / manager can mark a wait "no reply needed" (the client's last mail only closes the thread) and undo it (sr_dismiss());
 * a seller can do it on their own waits, with a reason (5 Dec 2026: the daily seller mail links here with ?mark=<key>,
 * which shows only that client with the reason and one button).
 */
ob_start();
require_once 'config.php';
requireLogin();
if (!defined('AGENT_API_KEY') && is_file(__DIR__ . '/../../includes/config.php')) {
    require_once __DIR__ . '/../../includes/config.php';   // SALES_RESPONSE_* constants, BASE_URL
}
require_once __DIR__ . '/includes/sales_response_service.php';
$pageTitle = 'Sales Response';
$currentUser = current_user();
$db = db();
// Same rule as the nav / Pipeline: admin and manager see every seller; anyone else only their own agent.
$isMgr = !(function_exists('isLeadsRestricted') && isLeadsRestricted()) && in_array($currentUser['role_name'] ?? '', ['admin', 'manager'], true);
$myAgentId = 0;
if (!$isMgr) {
    $st = $db->prepare('SELECT agent_id FROM users WHERE id = ? LIMIT 1');
    $st->execute([(int)$currentUser['id']]);
    $myAgentId = (int)($st->fetchColumn() ?: 0);
}
$mySeller = null;
foreach (sr_sellers($db) as $s) if ($myAgentId && $s['agent_id'] === $myAgentId) $mySeller = $s;

$week    = isset($_GET['week']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['week']) ? $_GET['week'] : null;
// Period: week (default, compared with the 4 weeks before), calendar month (vs the month before) or dates (vs the same
// number of days before).
$pmode   = in_array($_GET['period'] ?? '', ['month', 'range'], true) ? $_GET['period'] : 'week';
$month   = isset($_GET['month']) && preg_match('/^\d{4}-\d{2}$/', $_GET['month']) ? $_GET['month'] : date('Y-m');
$dFrom   = isset($_GET['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from']) ? $_GET['from'] : date('Y-m-01');
$dTo     = isset($_GET['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to']) ? $_GET['to'] : date('Y-m-d');
if ($dTo < $dFrom) [$dFrom, $dTo] = [$dTo, $dFrom];
if (strtotime($dTo) - strtotime($dFrom) > 366 * 86400) $dFrom = date('Y-m-d', strtotime($dTo) - 366 * 86400);   // the index keeps 12 months
$range = null;
if ($pmode === 'month') {
    $range = ['from' => $month . '-01', 'to' => date('Y-m-t', strtotime($month . '-01')),
              'prev_from' => date('Y-m-01', strtotime($month . '-01 -1 month'))];
} elseif ($pmode === 'range') {
    $range = ['from' => $dFrom, 'to' => $dTo];
}
$periodQ = $pmode === 'month' ? ['period' => 'month', 'month' => $month]
         : ($pmode === 'range' ? ['period' => 'range', 'from' => $dFrom, 'to' => $dTo] : ['week' => $week]);
$agentId = $isMgr ? ((int)($_GET['agent_id'] ?? 0) ?: null) : $myAgentId;
$noLeave = !empty($_GET['exclude_leave']);   // off by default: sellers on leave must still answer
$chan    = in_array($_GET['channel'] ?? '', SR_CHANNELS, true) ? $_GET['channel'] : null;   // direct | agency, default both
$periodQ['channel'] = $chan;
$uaId    = $isMgr ? ((int)($_GET['ua'] ?? 0) ?: $agentId) : $myAgentId;   // unanswered list: seller filter (default All)
$nlId    = $isMgr ? ((int)($_GET['nl'] ?? 0) ?: $agentId) : $myAgentId;   // new leads list: seller filter
$slId    = $isMgr ? ((int)($_GET['sl'] ?? 0) ?: $agentId) : $myAgentId;   // silent clients list: seller filter
$selfUrl = function (array $set) use ($periodQ, $agentId, $noLeave, $uaId, $nlId, $slId) {
    $q = array_filter($periodQ + ['agent_id' => $agentId, 'exclude_leave' => $noLeave ? 1 : null, 'ua' => $uaId, 'nl' => $nlId, 'sl' => $slId],
                      function ($v) { return $v !== null; });
    return 'sales_response.php?' . http_build_query(array_filter(array_merge($q, $set), function ($v) { return $v !== null; }));
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['dismiss']) || isset($_POST['undismiss']))) {
    $undo = isset($_POST['undismiss']);
    if (!$isMgr && !$mySeller) {
        flash('Only admin, managers and the request\'s seller can mark a mail "no reply needed".', 'error');
    } elseif (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        flash('Session expired — reload the page and try again.', 'error');
    } else {
        try {
            $res = sr_dismiss($db, (string)($undo ? $_POST['undismiss'] : $_POST['dismiss']), (string)($currentUser['username'] ?: $currentUser['full_name']),
                              (string)($_POST['dismiss_note'] ?? ''), $undo, true, $isMgr ? null : $myAgentId);
            if (!$res['ok']) flash($res['error'], 'error');
            else flash(($undo ? 'Back in the unanswered list: ' : 'Marked "no reply needed": ')
                       . ($res['item'] ? ($res['item']['folder'] ?: '#' . $res['item']['request_id']) : $res['key']) . '.');
        } catch (Throwable $e) {
            flash('Not saved: ' . $e->getMessage(), 'error');
        }
    }
    ob_end_clean();
    // From the one-client view (mail link) back to it: it says "done", not the whole list with other names.
    if (!empty($_POST['mark_view'])) {
        header('Location: sales_response.php?mark=' . rawurlencode((string)($undo ? $_POST['undismiss'] : $_POST['dismiss']))); exit;
    }
    header('Location: ' . $selfUrl([]) . '#unanswered'); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'remind') {
    $to = (int)($_POST['agent_id'] ?? 0);
    if (!$isMgr) {
        flash('Only admin and managers can send reminders.', 'error');
    } elseif (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        flash('Session expired — reload the page and try again.', 'error');
    } elseif (empty($_POST['keys']) || !is_array($_POST['keys'])) {
        flash('Tick at least one mail for the reminder.', 'error');
    } else {
        try {
            $res = sr_send_reminder($db, $to, array_map('strval', $_POST['keys']), (string)($currentUser['username'] ?: $currentUser['full_name']));
            if ($res['ok']) flash('Reminder sent to ' . $res['to'] . ' (' . $res['n'] . ' mail' . ($res['n'] === 1 ? '' : 's') . ').');
            else flash($res['error'], 'error');
        } catch (Throwable $e) {
            flash('Reminder not sent: ' . $e->getMessage(), 'error');
        }
    }
    ob_end_clean();
    header('Location: ' . $selfUrl(['ua' => $to ?: null]) . '#unanswered'); exit;
}

if (!$isMgr && !$mySeller) {   // not one of the sellers measured here
    include 'includes/header.php';
    echo '<div class="page-header"><h2>⏱ Sales Response — replies to clients</h2></div><p>This page shows the email reply times of the '
       . 'sales team. Your Hub user is not linked to one of the sellers measured here' . ($myAgentId ? '' : ' (no agent on your user)')
       . ': ask Roberto if you think it should be.</p>';
    include 'includes/footer.php';
    exit;
}

$rep     = sr_report($db, $week, $agentId, 4, $noLeave, $range, $chan);
$per     = $rep['period'];
$monthOpts = [];
for ($i = 0; $i < 12; $i++) $monthOpts[] = date('Y-m', strtotime(date('Y-m-01') . " -$i month"));
$perTitle = $pmode === 'month' ? date('F Y', strtotime($per['from']))
          : ($pmode === 'range' ? $per['from'] . ' – ' . $per['to'] : 'Week ' . $per['from'] . ' – ' . $per['to']);
$perPrev  = $pmode === 'month' ? date('F Y', strtotime($per['prev_from']))
          : ($pmode === 'range' ? 'the ' . ((int)round((strtotime($per['to']) - strtotime($per['from'])) / 86400) + 1) . ' days before, '
                                  . $per['prev_from'] . ' – ' . $per['prev_to']
                                : 'the ' . (int)$rep['previous_weeks'] . ' weeks before, together');
$perGrey  = 'small grey numbers: ' . $perPrev . ', to compare';
$all     = sr_sellers($db);
$ws      = $rep['week']['start'];
$cols    = sr_metric_cols('en');
$weekOpts = [];
for ($i = 0; $i < 13; $i++) $weekOpts[] = date('Y-m-d', strtotime(sr_week_start(date('Y-m-d')) . ' 12:00:00') - 7 * $i * 86400);
$scan = $rep['last_scan'];
$fh = function (?float $v) { return sr_fmt_h($v, true); };
$unanswered = array_values(array_filter($rep['unanswered'], function ($u) use ($uaId) { return !$uaId || $u['agent_id'] === $uaId; }));
$dismissed  = array_values(array_filter($rep['dismissed'], function ($u) use ($uaId) { return !$uaId || $u['agent_id'] === $uaId; }));
$uaSeller = null;
foreach ($all as $s) if ($uaId && $s['agent_id'] === $uaId) $uaSeller = $s;
$reminded = sr_reminded($db);
$canRemind = $isMgr && $uaSeller;
$canMark   = $isMgr || $mySeller;   // a seller: only their own list is shown, sr_dismiss() checks the agent again
// ?mark=<key> (link of the daily seller mail): only that client, with the reason and one button (13 Dec 2026: on the whole
// page the sellers took the link itself for the mark and got lost among the other names).
$markKey   = isset($_GET['mark']) && preg_match('/^\d+\|\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', (string)$_GET['mark']) ? (string)$_GET['mark'] : '';
$markItem = $markDone = null;
if ($markKey !== '') {
    foreach ($rep['unanswered'] as $u) if ($u['key'] === $markKey) $markItem = $u;
    foreach ($rep['dismissed'] as $u) if ($u['key'] === $markKey) $markDone = $u;
}

include 'includes/header.php';
if ($markKey !== ''):
    $mu = $markItem ?: $markDone; ?>
<style>
.sr-one{background:#fff;border-radius:8px;padding:20px 24px;max-width:720px;font-size:.95rem;line-height:1.5}
.sr-one h3{margin:0 0 12px;font-size:1.1rem}
.sr-one dl{display:grid;grid-template-columns:max-content 1fr;gap:4px 16px;margin:0 0 16px}
.sr-one dt{color:#777}.sr-one dd{margin:0;overflow-wrap:anywhere}
.sr-one label{display:block;font-weight:600;margin-bottom:4px}
.sr-one input[type=text]{width:100%;box-sizing:border-box;padding:8px 10px;margin-bottom:12px}
.sr-one .sr-back{margin:18px 0 0;font-size:.85rem}
</style>
<div class="page-header"><h2>⏱ Sales Response</h2></div>
<div class="sr-one">
  <h3><?= $markItem ? 'Does this client need a reply?' : ($markDone ? '✓ Done: no reply needed' : 'Nothing to do for this client') ?></h3>
  <?php if ($mu): ?>
  <dl>
    <dt>Request</dt><dd><a href="request_view.php?id=<?= (int)$mu['request_id'] ?>"><?= h($mu['folder'] ?: '#' . $mu['request_id']) ?></a></dd>
    <dt>Client</dt><dd><?= h($mu['customer'] . ' <' . $mu['client'] . '>') ?></dd>
    <dt>Subject</dt><dd><?= h($mu['subject'] ?? '') ?></dd>
    <dt>Last client mail</dt><dd><?= h($mu['last_client_at'] ?? 'none (web form / phone)') ?></dd>
    <?php if ($markDone): ?><dt>Reason</dt><dd><?= h((string)$markDone['note']) ?></dd><?php endif; ?>
  </dl>
  <?php endif; ?>
  <?php if ($markItem): ?>
  <p>If the client is waiting for an answer, reply by email: the name leaves the list by itself. If not, write why and press the button.</p>
  <form method="post" action="sales_response.php">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="mark_view" value="1">
    <label for="sr-why">Why is no reply needed?</label>
    <input type="text" id="sr-why" name="dismiss_note" maxlength="255" required autofocus placeholder="e.g. client said thanks, will update us">
    <button type="submit" name="dismiss" value="<?= h($markKey) ?>" class="btn btn-primary">No reply needed</button>
  </form>
  <?php elseif ($markDone): ?>
  <p>This client is out of your list and of the daily mail until they write again.</p>
  <form method="post" action="sales_response.php">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="mark_view" value="1">
    <button type="submit" name="undismiss" value="<?= h($markKey) ?>" class="btn btn-sm">Undo</button>
  </form>
  <?php else: ?>
  <p>This client is no longer in the list: already answered (also with a later email about something else), or the mail is more than <?= SR_WAIT_MAX_DAYS ?> days old.</p>
  <?php endif; ?>
  <p class="sr-back"><a href="sales_response.php#unanswered">See all my waiting clients</a></p>
</div>
<?php
    include 'includes/footer.php';
    exit;
endif;
?>
<style>
.sr-box{margin-bottom:20px}
.sr-box h3{font-size:1rem;margin:0 0 8px}
.sr-wrap{overflow-x:auto}
.sr-table{width:100%;border-collapse:collapse;font-size:.85rem;background:#fff}
.sr-table th,.sr-table td{padding:.45rem .55rem;border-bottom:1px solid #eee;text-align:left;vertical-align:top}
.sr-table th{background:#fafafa;border-bottom:2px solid #ddd;font-weight:600;white-space:normal;letter-spacing:normal;text-transform:none;min-width:70px}
.sr-table td{white-space:nowrap}
.sr-table td.sr-subj{white-space:normal;min-width:180px;max-width:320px}
.sr-prev{color:var(--grey-mid,#888);font-size:.78rem;display:block}
.sr-tag{display:inline-block;border-radius:10px;padding:1px 8px;font-size:.72rem;font-weight:600}
a.sr-tag{text-decoration:none}
a.sr-tag:hover{outline:1px solid currentColor}
.sr-warn{background:#fff3cd;color:#7a5b00}.sr-bad{background:#fde2e1;color:#C0211B}.sr-ok{background:#e3f4e5;color:#2e7d32}
.sr-filters{display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:16px;font-size:.85rem}
.sr-head{display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:8px}
.sr-head h3{margin:0}
.sr-head form{font-size:.85rem}
.sr-actions{display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-top:10px;font-size:.85rem}
.sr-hint{color:#777;font-size:.82rem}
.sr-dismiss{font-size:.75rem;padding:2px 8px;white-space:nowrap}
.sr-done{margin-top:12px;font-size:.85rem}
.sr-done summary{cursor:pointer;color:var(--grey-dk,#555)}
.sr-done table{margin-top:8px}
.sr-rule{background:#fff;border-left:4px solid #C0211B;border-radius:6px;padding:12px 16px;margin-bottom:16px;font-size:.88rem;line-height:1.6}
.sr-rule p{margin:0 0 6px}.sr-rule p:last-child{margin:0}
.sr-rule .sr-small{font-size:.78rem;color:var(--grey-dk,#555)}
.sr-legend{margin-top:12px;font-size:.8rem;line-height:1.5;color:var(--grey-dk,#555)}
.sr-legend dl{display:grid;grid-template-columns:max-content 1fr;gap:3px 14px;margin:6px 0 0}
.sr-legend dt{font-weight:600;color:#333}.sr-legend dd{margin:0}
@media (max-width:640px){.sr-legend dl{grid-template-columns:1fr}.sr-legend dd{margin-bottom:6px}}
</style>

<div class="page-header"><h2>⏱ Sales Response — replies to clients</h2></div>

<div class="sr-rule">
  <p><b>Our rule</b> (Roberto to the team, 28 May 2026): every client email — inquiry, request or follow-up — gets a written
  <b>email reply within <?= SR_THRESHOLD_H ?> hours</b> of receipt. Anything agreed on WhatsApp or by phone must be confirmed by email:
  we keep a complete written history of every client conversation on our servers.</p>
  <p>This page measures that rule for our <b>direct clients and agencies</b> (not SB or other channels), from the company mailboxes
  and the office Gmail of Roberto and Daniela,
  request by request: a client mail counts as answered when the next email from us to the client goes out.
  The seller's time starts when the seller has the request: at the client mail, or at the assignment in the Hub if that comes later;
  the time before (client mail → request in the Hub) is the office's and is shown apart.
  Once a safari is booked (folder in 001_Safari) the rule no longer applies: from the confirmation day its mails are not measured.
  Client mails received on info@ / safari@ count for the seller of the request too, and a reply from info@ / safari@ counts as an answer;
  a forward to a colleague is not an answer. A later email to the same person about another trip takes the client off the unanswered list, not out of the figures.</p>
  <p class="sr-small">A reply counts only if it is sent from the company mail or the office Gmail of Roberto / Daniela: a reply from another personal address is not seen. A few client mails may be matched to the wrong request. Leads with no client mail (web form, phone)
  are measured from the assignment in the Hub. <?= SR_THRESHOLD_H ?> clock hours, always; evening / weekend / holiday
  (18:00–08:00 EAT, Saturday, Sunday, Tanzanian public holidays) is shown apart.
  <?= $noLeave ? "Client mails received on a seller's leave days are left out of the KPIs." : 'Leave days count like any other day ("on leave" is only a note).' ?></p>
</div>

<form method="get" class="sr-filters">
  <label>Period
    <select name="period" onchange="this.form.submit()">
      <?php foreach (['week' => 'Week', 'month' => 'Month', 'range' => 'Dates'] as $pv => $pl): ?>
      <option value="<?= h($pv) ?>" <?= $pmode === $pv ? 'selected' : '' ?>><?= h($pl) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php if ($pmode === 'week'): ?>
  <label>Week
    <select name="week" onchange="this.form.submit()">
      <?php foreach ($weekOpts as $w): ?>
      <option value="<?= h($w) ?>" <?= $w === $ws ? 'selected' : '' ?>><?= h($w) ?> – <?= h(date('Y-m-d', strtotime($w . ' +6 days'))) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php elseif ($pmode === 'month'): ?>
  <label>Month
    <select name="month" onchange="this.form.submit()">
      <?php foreach ($monthOpts as $mo): ?>
      <option value="<?= h($mo) ?>" <?= $mo === $month ? 'selected' : '' ?>><?= h(date('F Y', strtotime($mo . '-01'))) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php else: ?>
  <label>From <input type="date" name="from" value="<?= h($dFrom) ?>" max="<?= h(date('Y-m-d')) ?>"></label>
  <label>To <input type="date" name="to" value="<?= h($dTo) ?>" max="<?= h(date('Y-m-d')) ?>"></label>
  <button type="submit" class="btn btn-sm">Show</button>
  <?php endif; ?>
  <?php if ($isMgr): ?>
  <label>Seller
    <select name="agent_id" onchange="this.form.submit()">
      <option value="">All</option>
      <?php foreach ($all as $s): if (!$s['agent_id']) continue; ?>
      <option value="<?= (int)$s['agent_id'] ?>" <?= $agentId === $s['agent_id'] ? 'selected' : '' ?>><?= h($s['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php endif; ?>
  <label>Clients
    <select name="channel" onchange="this.form.submit()">
      <?php foreach (['' => 'Direct + agencies', 'direct' => 'Direct clients', 'agency' => 'Agencies'] as $cv => $cl): ?>
      <option value="<?= h($cv) ?>" <?= (string)$chan === $cv ? 'selected' : '' ?>><?= h($cl) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label title="Leave out of the KPIs the client mails received on a seller's leave days (leave_entries)">
    <input type="checkbox" name="exclude_leave" value="1" <?= $noLeave ? 'checked' : '' ?> onchange="this.form.submit()"> Exclude leave days
  </label>
  <span>
    <?php if ($scan['status'] === 'never_run'): ?>
      <span class="sr-tag sr-warn">No scan yet</span>
    <?php elseif ($scan['status'] === 'ok'): ?>
      <span class="sr-tag sr-ok">Last scan <?= h($scan['last_good_scan']) ?></span>
    <?php elseif ($scan['status'] !== 'gmail_incomplete'): ?>
      <span class="sr-tag sr-bad"><?= $scan['status'] === 'stale' ? 'Scan stopped' : 'Scan failed' ?></span>
      <?= h($scan['last_run']['error'] ?? ('last good scan ' . ($scan['last_good_scan'] ?? '–'))) ?>
    <?php else: ?>
      <span class="sr-tag sr-ok">Last scan <?= h($scan['last_good_scan']) ?></span>
    <?php endif; ?>
    <?php foreach (sr_gmail_problems((array)($scan['gmail'] ?? [])) as $gAddr => $gBox): ?>
      <span class="sr-tag sr-bad" title="<?= h(($gBox['detail'] ?? '') . ($gBox['last_read_at'] ? ' — last read ' . $gBox['last_read_at'] : '')
          . ($gBox['seller'] ? ' — ' . $gBox['seller'] . "'s replies from it may be missing: their waits are to verify, their daily mail is held" : '')) ?>">Gmail <?= h($gAddr) ?>:
        <?= h(['skipped' => 'not read (no app password)', 'error' => 'read error', 'backlog' => 'still catching up', 'stale' => 'not read for ' . SR_GMAIL_STALE_H . 'h+', 'never' => 'never read'][$gBox['status']] ?? $gBox['status']) ?></span>
    <?php endforeach; ?>
    <?php if (!$rep['live']): ?><span class="sr-tag sr-warn" title="Numbers still being checked; no daily alerts until SALES_RESPONSE_LIVE is set">STILL IN TEST PHASE</span><?php endif; ?>
  </span>
</form>

<div class="table-wrap sr-box">
  <div style="padding:14px 18px">
  <h3><?= h($perTitle) ?> <span class="sr-prev" style="display:inline">(<?= h($perGrey) ?>)</span></h3>
  <div class="sr-wrap">
  <table class="sr-table">
    <thead><tr><th>Seller</th><?php foreach (array_keys($cols) as $c): ?><th><?= h($c) ?></th><?php endforeach; ?><th>Unanswered now</th><?php if ($noLeave): ?><th>Leave</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($rep['sellers'] as $s): ?>
      <tr>
        <td><b><?= h($s['name']) ?></b><?php if ($s['mapping_error']): ?><br><span class="sr-tag sr-bad"><?= h($s['mapping_error']) ?></span><?php endif; ?></td>
        <?php foreach ($cols as $fn): ?>
        <td><?= h($fn($s['week'])) ?><?php if ($s['prev']): ?><span class="sr-prev"><?= h($fn($s['prev'])) ?></span><?php endif; ?></td>
        <?php endforeach; ?>
        <td><?php if ($s['open_unanswered']): ?><a class="sr-tag sr-bad" href="<?= h($selfUrl(['ua' => $s['agent_id']])) ?>#unanswered" title="Show <?= h($s['name']) ?>'s unanswered mails"><?= (int)$s['open_unanswered'] ?></a><?php else: ?>0<?php endif; ?></td>
        <?php if ($noLeave): ?><td><?= $s['week']['on_leave_excluded'] ? (int)$s['week']['on_leave_excluded'] . ' excluded' : '' ?></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <div class="sr-legend">
    <b>How to read the table.</b> Black = <?= h($perTitle) ?>; the small grey number under it = the same figure for <?= h($perPrev) ?>, to compare
    (no grey number = no data then). A <i>wait</i> starts with a client mail; more client mails before our reply are the same wait,
    and it ends when our next email to the client goes out. The seller's clock starts at the client mail or, if later, when the
    request is assigned to the seller in the Hub: before that the seller cannot know about it. A new request with no client mail
    (web form, phone) is a wait from the assignment to our first email.
    <dl>
      <dt>Within <?= SR_THRESHOLD_H ?>h</dt>
      <dd>Share of waits answered within <?= SR_THRESHOLD_H ?> hours; in brackets answered in time / waits counted. Only waits older than
        <?= SR_THRESHOLD_H ?>h are counted, so the last day's mails are not in it yet.</dd>
      <dt>Evening / weekend / holiday</dt>
      <dd>The same, only for waits that started 18:00–08:00 EAT, on Saturday, Sunday or a Tanzanian public holiday.</dd>
      <dt>Median time</dt>
      <dd>The typical reply time: half of the replies went out faster, half slower. Answered waits only.</dd>
      <dt>90th percentile</dt>
      <dd>9 replies out of 10 went out within this time; the slowest 1 in 10 took longer. Shows the long delays the median hides.</dd>
      <dt>First reply to new leads</dt>
      <dd>Median time of our first reply to a new request, from the assignment in the Hub (or the client mail, if later); in brackets how many new requests.</dd>
      <dt>Office: client mail → Hub</dt>
      <dd>Not the seller's time: how long a new request's first client mail waited before the request was created in the Hub
        (median; in brackets how many). Requests with no client mail, or created before the mail, are not in it.</dd>
      <dt>Client mails / Mails sent</dt>
      <dd>How many mails came from direct clients and how many we sent them, in the period. Volume only: they show how busy the seller was.</dd>
      <dt>Unanswered now</dt>
      <dd>Client mails waiting more than <?= SR_THRESHOLD_H ?>h for a reply <b>right now</b> (last client mail within <?= SR_WAIT_MAX_DAYS ?> days), whatever period is chosen, so no grey number.
        Click the red number for the list below.</dd>
      <dt>h / d · –</dt>
      <dd>Hours / days · no data. Few mails (e.g. 1/2) make the percentage unreliable: look at the numbers in brackets.</dd>
    </dl>
  </div>
  </div>
</div>

<?php
// Seller filter of one list (managers only): $param = ua | nl | sl. Keeps the period, the page filters and the other lists' choices.
$sellerFilter = function (string $param, ?int $cur, string $anchor) use ($isMgr, $periodQ, $agentId, $noLeave, $uaId, $nlId, $slId, $all) {
    if (!$isMgr) return;
    $keep = $periodQ + ['agent_id' => $agentId, 'exclude_leave' => $noLeave ? 1 : null, 'ua' => $uaId, 'nl' => $nlId, 'sl' => $slId];
    unset($keep[$param]); ?>
    <form method="get" action="sales_response.php#<?= h($anchor) ?>">
      <?php foreach ($keep as $k => $v): if ($v === null || $v === 0) continue; ?><input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>"><?php endforeach; ?>
      <label>Seller
        <select name="<?= h($param) ?>" onchange="this.form.submit()">
          <option value="">All</option>
          <?php foreach ($all as $s): if (!$s['agent_id'] || ($agentId && $s['agent_id'] !== $agentId)) continue; ?>
          <option value="<?= (int)$s['agent_id'] ?>" <?= $cur === $s['agent_id'] ? 'selected' : '' ?>><?= h($s['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    </form>
<?php };
?>
<div class="table-wrap sr-box" id="unanswered">
  <div style="padding:14px 18px">
  <div class="sr-head">
    <h3>Client mails unanswered for more than <?= SR_THRESHOLD_H ?>h (<?= count($unanswered) ?>)</h3>
    <?php $sellerFilter('ua', $uaId, 'unanswered'); ?>
  </div>
  <p class="sr-hint" style="margin:0 0 8px">Last client mail within <?= SR_WAIT_MAX_DAYS ?> days; older ones, and clients we wrote to later about something else, are not listed<?= $rep['unanswered_old'] && $isMgr ? ' (' . (int)$rep['unanswered_old'] . ' now)' : '' ?>.</p>
  <?php if (!$unanswered): ?><div style="color:#777;font-size:.85rem">none</div><?php else: ?>
  <form method="post" action="sales_response.php" id="sr-remind">
  <input type="hidden" name="action" value="remind">
  <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
  <input type="hidden" name="agent_id" value="<?= (int)$uaId ?>">
  <input type="hidden" name="dismiss_note" id="sr-dnote" value="">
  <div class="sr-wrap">
  <table class="sr-table">
    <thead><tr>
      <?php if ($canRemind): ?><th style="min-width:0"><input type="checkbox" checked title="All / none" onclick="document.querySelectorAll('#sr-remind .sr-key').forEach(function (c) { c.checked = this.checked; }, this)"></th><?php endif; ?>
      <th>Seller</th><th>Request</th><th>Client</th><th>Subject</th><th>Last client mail</th><th>Written to</th><th>Waiting</th><th>Notes</th>
      <?php if ($canMark): ?><th></th><?php endif; ?>
    </tr></thead>
    <tbody>
    <?php foreach ($unanswered as $u): $k = sr_unanswered_key($u); ?>
      <tr>
        <?php if ($canRemind): ?><td><input type="checkbox" class="sr-key" name="keys[]" value="<?= h($k) ?>" checked></td><?php endif; ?>
        <td><?= h($u['seller']) ?></td>
        <td><a href="request_view.php?id=<?= (int)$u['request_id'] ?>"><?= h($u['folder'] ?: '#' . $u['request_id']) ?></a></td>
        <td><?= h($u['customer'] . ' <' . $u['client'] . '>') ?></td>
        <td class="sr-subj"><?= h($u['subject'] ?? '') ?></td>
        <td><?= h($u['no_client_mail'] ? 'none (web form / phone)' : $u['last_client_at'] . ($u['client_msgs'] > 1 ? ' (' . $u['client_msgs'] . ' mails)' : '')) ?></td>
        <td><?= h($u['written_to'] ?? '') ?></td>
        <td title="Since <?= h($u['waiting_since']) ?>"><?= h($fh($u['hours_waiting'])) ?><span class="sr-prev">since <?= h($u['waiting_since']) ?></span></td>
        <td><?= h(implode(', ', array_filter([$u['in_ferie'] ? 'on leave' : '', $u['ambiguous'] ? 'uncertain match' : '',
                                              !empty($u['to_verify']) ? 'to verify: ' . $u['to_verify'] . ' not up to date' : '',
                                              isset($reminded[$k]) ? 'reminded ' . $reminded[$k] : '']))) ?></td>
        <?php if ($canMark): ?><td><button type="submit" name="dismiss" value="<?= h($k) ?>" class="btn btn-sm sr-dismiss" onclick="return srDismiss()"
          title="The client's last mail needs no answer (thanks, closing): take it out of the list, the alerts and the KPIs. It comes back if the client writes again.">No reply needed</button></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if ($isMgr): ?>
  <div class="sr-actions">
    <?php if ($canRemind): ?>
      <button type="submit" class="btn btn-primary"
              onclick="var n = document.querySelectorAll('#sr-remind .sr-key:checked').length; if (!n) { alert('Tick at least one mail.'); return false; } return confirm('Send a reminder to <?= h(addslashes($uaSeller['name'] . ' (' . sr_remind_to($uaSeller) . ')')) ?> for ' + n + ' mail(s)?');">
        ✉ Send reminder to <?= h($uaSeller['name']) ?>
      </button>
      <span class="sr-hint">To <?= h(sr_remind_to($uaSeller)) ?>, replies come back to <?= h(sr_cfg()['to']) ?>. Only the ticked mails are listed.</span>
    <?php else: ?>
      <span class="sr-hint">Choose a seller above (or click a number in “Unanswered now”) to send them a reminder.</span>
    <?php endif; ?>
  </div>
  <?php endif; ?>
  </form>
  <?php endif; ?>
  <?php if ($dismissed): ?>
  <details class="sr-done">
    <summary>Marked “no reply needed” (<?= count($dismissed) ?>) — out of the list, the alerts and the KPIs until the client writes again</summary>
    <form method="post" action="sales_response.php">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <div class="sr-wrap">
    <table class="sr-table">
      <thead><tr><th>Seller</th><th>Request</th><th>Client</th><th>Subject</th><th>Last client mail</th><th>Marked</th><th>Note</th><?php if ($canMark): ?><th></th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($dismissed as $u): ?>
        <tr>
          <td><?= h($u['seller']) ?></td>
          <td><a href="request_view.php?id=<?= (int)$u['request_id'] ?>"><?= h($u['folder'] ?: '#' . $u['request_id']) ?></a></td>
          <td><?= h($u['customer'] . ' <' . $u['client'] . '>') ?></td>
          <td class="sr-subj"><?= h($u['subject'] ?? '') ?></td>
          <td><?= h($u['last_client_at'] ?? 'none (web form / phone)') ?></td>
          <td><?= h($u['dismissed_at'] . ' ' . $u['dismissed_by']) ?></td>
          <td class="sr-subj"><?= h((string)$u['note']) ?></td>
          <?php if ($canMark): ?><td><button type="submit" name="undismiss" value="<?= h($u['key']) ?>" class="btn btn-sm sr-dismiss">Undo</button></td><?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    </form>
  </details>
  <?php endif; ?>
  </div>
</div>
<script>
var srNoteRequired = <?= $isMgr ? 'false' : 'true' ?>;
function srDismiss() {
    var n = '';
    do {
        n = prompt('No reply needed — why?' + (srNoteRequired ? '' : ' (optional)') + ' e.g. "client said thanks, will update us"', n);
        if (n === null) return false;
        n = n.trim();
    } while (srNoteRequired && n === '');
    document.getElementById('sr-dnote').value = n;
    return true;
}
</script>

<?php
$bySeller = function (array $list, ?int $id) { return array_values(array_filter($list, function ($u) use ($id) { return !$id || $u['agent_id'] === $id; })); };
$lists = [
    ['newleads', 'nl', $nlId, 'New leads in this period: how long until our first reply', $bySeller($rep['new_leads'], $nlId),
     ['First client mail' => function ($l) { return $l['first_client_at'] ?? 'none (web form / phone)'; },
      'Assigned in Hub' => function ($l) { return (string)($l['assigned_at'] ?? ''); },
      'Office' => function ($l) use ($fh) { return $fh($l['office_hours']); },
      'Written to' => function ($l) { return (string)($l['written_to'] ?? ''); },
      'First reply' => function ($l) { return $l['first_reply_at'] ?? 'no reply'; },
      'Seller time' => function ($l) use ($fh) { return $fh($l['hours']); },
      'From' => function ($l) { return (string)$l['answered_by']; }]],
    ['silent', 'sl', $slId, 'Clients silent for ' . SR_SILENT_DAYS . '+ days, no follow-up (for information)', $bySeller($rep['silent'], $slId),
     ['Status' => function ($l) { return $l['status']; },
      'Our last mail' => function ($l) { return $l['last_sent_at']; },
      'Days' => function ($l) { return $l['days'] . ' d'; }]],
];
foreach ($lists as [$anchor, $param, $cur, $title, $list, $extra]): ?>
<div class="table-wrap sr-box" id="<?= h($anchor) ?>">
  <div style="padding:14px 18px">
  <div class="sr-head">
    <h3><?= h($title) ?> (<?= count($list) ?>)</h3>
    <?php $sellerFilter($param, $cur, $anchor); ?>
  </div>
  <?php if (!$list): ?><div style="color:#777;font-size:.85rem">none</div><?php else: ?>
  <div class="sr-wrap">
  <table class="sr-table">
    <thead><tr><th>Seller</th><th>Request</th><?php foreach (array_keys($extra) as $c): ?><th><?= h($c) ?></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach ($list as $u): ?>
      <tr>
        <td><?= h($u['seller']) ?></td>
        <td><a href="request_view.php?id=<?= (int)$u['request_id'] ?>"><?= h($u['folder'] ?: '#' . $u['request_id']) ?></a></td>
        <?php foreach ($extra as $fn): ?><td><?= h($fn($u)) ?></td><?php endforeach; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
  </div>
</div>
<?php endforeach; ?>


<?php include 'includes/footer.php'; ?>

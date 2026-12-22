<?php
/**
 * modules/iti/program_ai.php — "Create Program with AI" (29 Nov 2026; logic includes/iti_ai_job_service.php).
 *   ?request_id=N            the request's AI jobs (status, questions, answer, validate) + the form for a new one
 *   ?ajax=template&program=X the template's days (JSON) for the form
 *   ?ajax=calc&request_id=N&file=X  the days of a Calc already in the request folder (JSON)
 *   ?queue=1                 every job (admin) + lodge costs to approve
 * The worker on Roberto's PC does the work through the Agent API (ai_program_*); this page never runs the AI.
 */
ob_start();
require_once __DIR__ . '/../../includes/auth.php';
require_login();
require_once __DIR__ . '/includes/iti_functions.php';
require_once __DIR__ . '/includes/iti_ai_job_service.php';
require_once __DIR__ . '/includes/program_ai_jobs_view.php';

$db   = db();
$_cu  = current_user();
$user = $_cu['username'] ?? 'system';
$admin = is_admin();
aij_schema($db);

// ── AJAX: template days / days of a Calc in the folder ──────
if (in_array($_GET['ajax'] ?? '', ['template', 'calc'], true)) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        require_once __DIR__ . '/../leads/dropbox_constants.php';
        $out = ['ok' => true] + ($_GET['ajax'] === 'calc'
            ? aij_folder_calc_days($db, (int)($_GET['request_id'] ?? 0), (string)($_GET['file'] ?? ''))
            : aij_template_days((string)($_GET['program'] ?? '')));
    } catch (Throwable $e) {
        $out = ['ok' => false, 'error' => $e->getMessage()];
    }
    if (ob_get_length()) ob_clean();
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

$rid   = (int)($_REQUEST['request_id'] ?? 0);
$queue = !empty($_GET['queue']) && $admin;
$self  = $queue ? 'program_ai.php?queue=1' : 'program_ai.php?request_id=' . $rid;

$req = null;
if (!$queue) {
    $st = $db->prepare('SELECT r.id, r.customer_name, r.practice_code, r.status, r.start_date, r.pax, a.name AS agent_name
                        FROM requests r LEFT JOIN agents a ON a.id = r.agent_id WHERE r.id = ?');
    $st->execute([$rid]);
    $req = $st->fetch(PDO::FETCH_ASSOC);
    if (!$req) { iti_flash_set('error', 'Hub request not found.'); iti_redirect('programs.php'); }
}

// ── AJAX: the Requests card, polled while a job is queued / working ──
if (($_GET['ajax'] ?? '') === 'jobs') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $jobs = $queue ? aij_list($db, (string)($_GET['status'] ?? '')) : aij_jobs_for_request($db, $rid);
        // A job waiting with no PC online: start the cloud worker now rather than at the next ck_cron run.
        if (in_array('queued', array_column($jobs, 'status'), true)) aij_cloud_dispatch($db, 'page');
        $out =['ok' => true, 'sig' => aij_jobs_sig($jobs), 'open' => aij_jobs_any_open($jobs), 'html' => aij_jobs_card($db, $jobs, $queue, $self)];
    } catch (Throwable $e) {
        $out = ['ok' => false, 'error' => $e->getMessage()];
    }
    if (ob_get_length()) ob_clean();
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

// ── POST ────────────────────────────────────────────────────
$formErrors = []; $formIn = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    $jid    = (int)($_POST['job_id'] ?? 0);
    try {
        if ($jid) {   // a job of this request (the queue page: any job, admin only)
            $j = aij_get($db, $jid);
            if (!$j || (!$queue && $j['request_id'] !== $rid)) throw new InvalidArgumentException('Job not found.');
        }
        switch ($action) {
            case 'create':
                $names = null;
                if (trim((string)($_POST['base_calc'] ?? '')) !== '') {
                    try { $names = array_column(aij_folder_calcs($db, $rid), 'name'); } catch (Throwable $e) { $names = null; }
                }
                $r = aij_spec_from_input($db, $_POST, (int)($_POST['day_count'] ?? 0), $names);
                $spec = $r['spec'];
                if ($spec['partner']) {   // partner trip: Calc / partner program / price uploads, checked before anything is saved
                    $up = aij_partner_uploads($_FILES, $spec);
                    $r['errors'] = array_merge($r['errors'], $up['errors']);
                    if ($r['errors'] && $up['files']) $r['errors'][] = 'Files are not kept after an error: choose them again.';
                }
                if ($r['errors']) { $formErrors = $r['errors']; $formIn = $_POST; break; }
                if ($spec['partner']) {
                    try { $spec = aij_partner_store($db, $rid, $spec, $up['files']); }
                    catch (Throwable $e) { $formErrors = [$e->getMessage()]; $formIn = $_POST; break; }
                }
                $id = aij_create($db, $rid, $user, $spec);
                iti_flash_set('success', 'Request #' . $id . ' sent to the AI queue. You get a mail when the Calc and the programme are ready, or if the AI needs an answer.');
                iti_redirect($self . '#job' . $id);
            case 'answer':
                aij_answer($db, $jid, $user, (string)($_POST['answer'] ?? ''));
                iti_flash_set('success', 'Answer sent: the request is back in the queue.');
                iti_redirect($self . '#job' . $jid);
            case 'cancel':
                aij_cancel($db, $jid, $user);
                iti_flash_set('success', 'Request #' . $jid . ' cancelled.');
                iti_redirect($self);
            case 'retry':
                aij_retry($db, $jid, $user, (string)($_POST['note'] ?? ''));
                iti_flash_set('success', 'Request #' . $jid . ' back in the queue.');
                iti_redirect($self . '#job' . $jid);
            case 'validate':
                if (empty($_POST['checked'])) throw new InvalidArgumentException('Tick "I checked the Calc" first.');
                $v = aij_validate($db, $jid, $user, (string)($_POST['note'] ?? ''));
                $msg = 'Calc and programme validated' . ($v['costs'] ? ' — ' . $v['costs'] . ' lodge cost(s) confirmed for the next quotes' : '') . '.';
                if ($v['doc']) {
                    iti_flash_set('success', $msg . ' ' . ($v['doc']['format'] === 'docx' ? 'Word' : 'PDF') . ' saved in Dropbox: ' . $v['doc']['path']
                        . ($v['doc']['overwritten'] ? ' (replaced the previous file; Dropbox keeps the old version)' : '') . '.');
                } else {
                    iti_flash_set('error', $msg . ' But the document was NOT saved in Dropbox: ' . $v['doc_error']
                        . ' — open the programme and press "💾 Save PDF / Word to Dropbox".');
                }
                iti_redirect($self . '#job' . $jid);
            case 'cost_decide':
                if (!$admin) throw new RuntimeException('Only Roberto approves lodge costs.');
                aij_lodge_cost_decide($db, (int)($_POST['cost_id'] ?? 0), (string)($_POST['decision'] ?? ''), $user, (string)($_POST['note'] ?? ''));
                iti_flash_set('success', 'Lodge cost saved.');
                iti_redirect('program_ai.php?queue=1#costs');
            default:
                throw new InvalidArgumentException('Unknown action.');
        }
    } catch (Throwable $e) {
        iti_flash_set('error', $e->getMessage());
        iti_redirect($self);
    }
}

$jobs = $queue ? aij_list($db, (string)($_GET['status'] ?? '')) : aij_jobs_for_request($db, $rid);
$costs = $queue ? array_merge(aij_lodge_costs($db, ['status' => 'proposed']), aij_lodge_costs($db, ['status' => 'confirmed'])) : [];

// Pickers (form only)
$lodges = $acts = [];
if (!$queue) {
    foreach ($db->query("SELECT l.id, l.name, d.name_en AS dest FROM iti_lodges l LEFT JOIN iti_destinations d ON d.id = l.destination_id
                         WHERE l.is_active = 1 ORDER BY l.name")->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $lodges[] = ['id' => (int)$l['id'], 't' => $l['name'] . ($l['dest'] ? ' — ' . $l['dest'] : '')];
    }
    foreach ($db->query("SELECT a.id, a.name_en, d.name_en AS dest FROM iti_activities a LEFT JOIN iti_destinations d ON d.id = a.destination_id
                         WHERE a.is_active = 1 ORDER BY a.name_en")->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $acts[] = ['id' => (int)$a['id'], 't' => $a['name_en'] . ($a['dest'] ? ' — ' . $a['dest'] : '')];
    }
}
$programs = $queue ? [] : aij_programs();
// Calcs the seller already made in the folder: the AI can start from one of them instead of a fresh template copy.
$folderCalcs = []; $folderCalcErr = '';
if (!$queue) {
    try { $folderCalcs = aij_folder_calcs($db, $rid); } catch (Throwable $e) { $folderCalcErr = $e->getMessage(); }
}
$baseSel = $formIn ? (string)($formIn['base_calc'] ?? '') : ($folderCalcs[0]['name'] ?? '');
$v = function (string $k, $def = '') use ($formIn) { return $formIn[$k] ?? $def; };

$page_title = 'Program with AI — Itinerary Builder';
$extra_css = iti_extra_css() . '
.aij-card{background:#fff;border:1px solid #eee;border-radius:10px;padding:16px 18px;margin-bottom:16px;max-width:980px}
.aij-card h3{margin:0 0 10px;font-size:1rem}
.aij-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px}
.aij-grid label,.aij-row label{display:block;font-size:.72rem;color:var(--grey-mid);margin-bottom:3px}
.aij-card input[type=text],.aij-card input[type=number],.aij-card input[type=date],.aij-card select,.aij-card textarea{width:100%;padding:6px 8px;border:1.5px solid #e5e7eb;border-radius:6px;font-size:.82rem;box-sizing:border-box}
.aij-days{width:100%;border-collapse:collapse;font-size:.8rem}
.aij-days th{text-align:left;font-size:.7rem;color:var(--grey-mid);font-weight:600;padding:4px 6px;border-bottom:1px solid #eee}
.aij-days td{padding:4px 6px;border-bottom:1px solid #f5f5f5;vertical-align:middle}
.aij-days tr.removed td{opacity:.45;text-decoration:line-through}
.aij-days tr.removed td:last-child,.aij-days tr.removed td:nth-last-child(2){text-decoration:none;opacity:1}
.aij-row{display:grid;grid-template-columns:170px 1fr 1fr 34px;gap:8px;align-items:end;margin-bottom:6px}
.aij-row.add{grid-template-columns:170px 80px 1fr 1fr 34px}
.aij-x{border:none;background:none;color:#c62828;font-size:1.1rem;cursor:pointer;padding:4px}
.aij-badge{display:inline-block;padding:2px 9px;border-radius:10px;font-size:.72rem;font-weight:600;color:#fff}
.aij-msg{font-size:.8rem;padding:6px 10px;border-radius:6px;margin:4px 0;background:#f8f9fa;white-space:pre-wrap}
.aij-msg.worker{background:#eef4ff}
.aij-msg .who{font-size:.68rem;color:var(--grey-mid);display:block}
.aij-errors{background:#fdecea;border:1px solid #f5c6cb;color:#8a1c1c;border-radius:8px;padding:10px 14px;margin-bottom:14px;font-size:.82rem;max-width:980px}
.aij-hint{font-size:.74rem;color:var(--grey-mid);margin:4px 0 10px}
.aij-combo{position:absolute;left:0;right:0;top:100%;z-index:50;background:#fff;border:1.5px solid #d1d5db;border-radius:6px;box-shadow:0 6px 18px rgba(0,0,0,.12);max-height:260px;overflow-y:auto;margin-top:2px}
.aij-combo div{padding:6px 10px;font-size:.8rem;cursor:pointer;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.aij-combo div:hover,.aij-combo div.on{background:#fdecee}
.aij-combo div.none{color:var(--grey-mid);cursor:default;background:none}
.aij-card input.aij-selsearch{margin-bottom:6px}
.aij-kind{display:flex;flex-direction:column;gap:6px;margin-bottom:12px;font-size:.84rem}
.aij-kind label{display:flex;gap:8px;align-items:flex-start;cursor:pointer}
.aij-files{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px;margin-top:12px}
.aij-files label{display:block;font-size:.72rem;color:var(--grey-mid);margin-bottom:3px}
.aij-files input[type=file]{width:100%;font-size:.8rem}
.aij-files .req{color:#c62828}
.aij-badge.live{animation:aijPulse 1.6s ease-in-out infinite}
@keyframes aijPulse{50%{opacity:.6}}
.aij-live{border:1.5px solid #c7dbf7;background:linear-gradient(180deg,#f3f8ff,#fff);border-radius:10px;padding:12px 14px;margin:6px 0;max-width:760px}
.aij-live.queued{border-color:#e5e7eb;background:#fafafa}
.aij-live-head{display:flex;align-items:center;gap:8px;flex-wrap:wrap;font-size:.88rem}
.aij-live-head strong{color:#1565c0}
.aij-live.queued .aij-live-head strong{color:#4b5563}
.aij-live-time{font-size:.76rem;color:var(--grey-mid)}
.aij-spin{width:16px;height:16px;border:2.5px solid #c7dbf7;border-top-color:#1565c0;border-radius:50%;animation:aijSpin .9s linear infinite;flex:none}
@keyframes aijSpin{to{transform:rotate(360deg)}}
.aij-dots{display:inline-flex;gap:3px}
.aij-dots i{width:6px;height:6px;border-radius:50%;background:#9ca3af;animation:aijDot 1.2s infinite}
.aij-dots i:nth-child(2){animation-delay:.2s}.aij-dots i:nth-child(3){animation-delay:.4s}
@keyframes aijDot{0%,80%,100%{opacity:.25}40%{opacity:1}}
.aij-steps{list-style:none;display:flex;margin:12px 0 4px;padding:0;counter-reset:s}
.aij-steps li{flex:1;position:relative;text-align:center;font-size:.72rem;color:#9ca3af}
.aij-steps li:before{content:"";position:absolute;top:11px;left:-50%;right:50%;height:2px;background:#e5e7eb}
.aij-steps li:first-child:before{display:none}
.aij-steps li.done:before,.aij-steps li.on:before{background:#1565c0}
.aij-steps .dot{position:relative;z-index:1;display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;border-radius:50%;background:#fff;border:2px solid #e5e7eb;font-weight:700;font-size:.7rem;color:#9ca3af}
.aij-steps .lbl{display:block;margin-top:4px;line-height:1.2}
.aij-steps li.done{color:#1565c0}.aij-steps li.done .dot{background:#1565c0;border-color:#1565c0;color:#fff}
.aij-steps li.on{color:#0d47a1;font-weight:600}.aij-steps li.on .dot{border-color:#1565c0;color:#1565c0;box-shadow:0 0 0 0 rgba(21,101,192,.45);animation:aijRing 1.6s infinite}
@keyframes aijRing{70%{box-shadow:0 0 0 7px rgba(21,101,192,0)}100%{box-shadow:0 0 0 0 rgba(21,101,192,0)}}
.aij-now{font-size:.82rem;background:#eef4ff;border-radius:6px;padding:6px 10px;margin-top:8px}
.aij-now .who{font-size:.68rem;color:var(--grey-mid);display:block}
.aij-quiet{font-size:.78rem;color:#8a4b00;background:#fff4e5;border-radius:6px;padding:6px 10px;margin-top:8px}
.aij-usage th.grp{text-align:center;border-bottom:1px solid #e5e7eb;color:#374151}
.aij-usage td.n,.aij-usage thead tr:nth-child(2) th{text-align:right;white-space:nowrap}
.aij-usage td.big{font-weight:700}
.aij-usage td.ok{color:#2e7d32}.aij-usage td.ko{color:#c62828}
.aij-usage tr.none td{color:#9ca3af}
.aij-usage .last{font-size:.68rem;color:var(--grey-mid)}
.aij-usage tfoot td{font-weight:600;border-top:1.5px solid #e5e7eb;padding:5px 6px}
.aij-log{margin-top:8px;font-size:.76rem}.aij-log summary{cursor:pointer;color:var(--grey-mid)}
@media (max-width:640px){.aij-steps .lbl{font-size:.62rem}}
@media (prefers-reduced-motion:reduce){.aij-spin,.aij-dots i,.aij-badge.live,.aij-steps li.on .dot{animation:none}}
@media (max-width:640px){.aij-row,.aij-row.add{grid-template-columns:1fr 1fr}.aij-days td:nth-child(4){display:none}}
';
include __DIR__ . '/../../includes/layout_header.php';
?>
<main>
<?php iti_nav('Programs'); ?>
<?php iti_flash_render(); ?>

<div class="page-header">
  <div>
    <h2>🤖 Program with AI<?= $queue ? ' — queue' : '' ?></h2>
    <div class="sub">
      <?php if ($queue): ?>Every request to the AI worker, and the lodge costs it read in the contracts.
      <?php else: ?><a href="../leads/request_view.php?id=<?= (int)$req['id'] ?>"><?= h($req['customer_name']) ?></a> · <?= h($req['practice_code'] ?? '') ?> · <?= h($req['status']) ?>
        — choose a Calc template (or the Calc you already made in the folder), list the changes: the AI fills the Calc and builds the programme. You check the Calc (prices) before anything goes to the agency.<?php endif; ?>
    </div>
  </div>
  <div style="display:flex;gap:6px;">
    <a class="btn btn-outline btn-sm" href="program_ai_help.php<?= $queue ? '' : '?request_id=' . $rid ?>" target="_blank" rel="noopener">? How it works / Come funziona</a>
    <?php if ($admin && !$queue): ?><a class="btn btn-outline btn-sm" href="program_ai.php?queue=1">Queue</a><?php endif; ?>
  </div>
</div>

<?php if ($queue): $workers = aij_workers($db); ?>
<div class="aij-card">
  <h3>Workers (PCs)</h3>
  <?php if (!$workers): ?><p class="aij-hint" style="margin:0;">No PC has checked the queue yet (tools\ai_program_worker.bat).</p><?php endif; ?>
  <?php foreach ($workers as $w): ?>
    <div style="font-size:.82rem;margin:3px 0;"><?= $w['online'] ? '🟢' : '⚪' ?> <strong><?= h($w['name']) ?></strong>
      — last check <?= h(substr($w['last_seen'], 0, 16)) ?><?= $w['last_claim'] ? ', last job taken ' . h(substr($w['last_claim'], 0, 16)) : '' ?>
      <?= $w['info'] ? '<span style="color:var(--grey-mid);">· ' . h($w['info']) . '</span>' : '' ?></div>
  <?php endforeach; ?>
  <?php $cm = aij_cloud_month($db); $cruns = aij_cloud_runs($db, 5); ?>
  <div style="font-size:.82rem;margin:10px 0 0;padding-top:8px;border-top:1px solid #f0f0f0;">☁️ <strong>Cloud fallback</strong>
    — works a job only when no PC is free (off, or busy on another job) and the job waited <?= AIJ_CLOUD_WAIT_MIN ?> min.
    This month: <?= $cm['runs'] ?> run(s), $<?= h(number_format($cm['cost_usd'], 2)) ?> of $<?= h(number_format($cm['cap_usd'], 0)) ?><?= $cm['cap_usd'] <= 0 ? ' (off)' : '' ?>.
    <?= aij_cloud_dispatch_configured()
        ? 'Started by the Hub' . (($cdl = aij_meta($db, 'cloud_dispatch_last')) ? ' — last: ' . h($cdl) : '') . '.'
        : '<span style="color:#c62828;">Started only by GitHub\'s own schedule (every few hours): set AI_PROGRAM_GITHUB_TOKEN in includes/config.php.</span>' ?></div>
  <?php foreach ($cruns as $cr): ?>
    <div style="font-size:.75rem;color:var(--grey-mid);margin:2px 0 0 22px;"><?= h(substr($cr['started_at'], 0, 16)) ?>
      · <?= $cr['job_id'] ? 'job #' . (int)$cr['job_id'] : 'no job' ?> · <?= h($cr['outcome'] ?? '?') ?> · $<?= h(number_format((float)$cr['cost_usd'], 2)) ?>
      <?= $cr['run_url'] ? '· <a href="' . h($cr['run_url']) . '" target="_blank" rel="noopener">log</a>' : '' ?></div>
  <?php endforeach; ?>
</div>
<?php $usage = aij_usage_by_seller($db, (string)($_GET['period'] ?? 'week')); $ut = $usage['total']; ?>
<div class="aij-card" id="usage">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:6px;">
    <h3 style="margin:0;">Use per seller</h3>
    <div style="display:flex;gap:4px;flex-wrap:wrap;">
      <?php foreach (AIJ_USAGE_PERIODS as $pk => $pl): ?>
        <a class="btn btn-sm <?= $pk === $usage['period'] ? 'btn-primary' : 'btn-outline' ?>" href="program_ai.php?queue=1&amp;period=<?= h($pk) ?>#usage"><?= h($pl) ?></a>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="aij-hint"><?= $usage['from'] ? 'From ' . h(substr($usage['from'], 0, 10)) . ($usage['to'] ? ' to ' . h(date('Y-m-d', strtotime($usage['to'] . ' -1 day'))) : ' to today') . '. ' : '' ?>
    Program with AI: requests sent, by where they are now (validated = the seller checked the Calc). ITI AI buttons: calls that worked and their cost, assistant chats opened.</div>
  <div style="overflow-x:auto;">
  <table class="aij-days aij-usage">
    <thead>
      <tr><th rowspan="2">Seller</th><th colspan="8" class="grp">Program with AI</th><th colspan="3" class="grp">ITI AI buttons</th></tr>
      <tr><th>Requests</th><th>Clients</th><th>Validated</th><th>Ready</th><th>Waiting answer</th><th>In queue</th><th>Failed</th><th>Cancelled</th><th>Calls</th><th>Cost $</th><th>Chats</th></tr>
    </thead>
    <tbody>
    <?php foreach ($usage['rows'] as $r): $none = !$r['jobs'] && !$r['ai_calls'] && !$r['chats']; ?>
      <tr<?= $none ? ' class="none"' : '' ?>>
        <td><strong><?= h($r['name']) ?></strong><?= $r['last_job'] ? '<br><span class="last">last ' . h(substr($r['last_job'], 0, 16)) . '</span>' : '' ?></td>
        <td class="n big"><?= $r['jobs'] ?: '–' ?></td>
        <td class="n"><?= $r['requests'] ?: '–' ?></td>
        <td class="n ok"><?= $r['validated'] ?: '–' ?></td>
        <td class="n"><?= $r['done'] ?: '–' ?></td>
        <td class="n"><?= $r['needs_info'] ?: '–' ?></td>
        <td class="n"><?= $r['open'] ?: '–' ?></td>
        <td class="n ko"><?= $r['failed'] ?: '–' ?></td>
        <td class="n"><?= $r['cancelled'] ?: '–' ?></td>
        <td class="n"><?= $r['ai_calls'] ?: '–' ?></td>
        <td class="n"><?= $r['ai_cost'] > 0 ? h(number_format($r['ai_cost'], 2)) : '–' ?></td>
        <td class="n"><?= $r['chats'] ?: '–' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot>
      <tr><td>Total</td><td class="n big"><?= $ut['jobs'] ?></td><td class="n"><?= $ut['requests'] ?></td><td class="n ok"><?= $ut['validated'] ?></td><td class="n"><?= $ut['done'] ?></td>
        <td class="n"><?= $ut['needs_info'] ?></td><td class="n"><?= $ut['open'] ?></td><td class="n ko"><?= $ut['failed'] ?></td><td class="n"><?= $ut['cancelled'] ?></td>
        <td class="n"><?= $ut['ai_calls'] ?></td><td class="n"><?= h(number_format($ut['ai_cost'], 2)) ?></td><td class="n"><?= $ut['chats'] ?></td></tr>
    </tfoot>
  </table>
  </div>
  <?php if ($usage['system']['ai_calls']): ?>
    <div class="aij-hint" style="margin:8px 0 0;">Automatic AI calls, not by a seller (<?= h(implode(', ', $usage['system']['who'])) ?>): <?= (int)$usage['system']['ai_calls'] ?> calls, $<?= h(number_format($usage['system']['ai_cost'], 2)) ?> — not in the total.</div>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php // ── Jobs (card shared with the ?ajax=jobs poll) ─────────── ?>
<div id="aijJobs" data-sig="<?= h(aij_jobs_sig($jobs)) ?>" data-open="<?= aij_jobs_any_open($jobs) ? 1 : 0 ?>"><?= aij_jobs_card($db, $jobs, $queue, $self) ?></div>

<script>
// While a job is queued / working: refresh the "started N min ago" counters and poll the card (swapped only when it changed).
(function () {
  var box = document.getElementById('aijJobs');
  if (!box) return;
  var url = location.pathname + location.search + (location.search ? '&' : '?') + 'ajax=jobs';
  function mins(m) { m = Math.max(0, m); return m < 60 ? m + ' min' : Math.floor(m / 60) + ' h ' + ('0' + (m % 60)).slice(-2); }
  function tick() {
    var now = Date.now() / 1000;
    box.querySelectorAll('[data-since]').forEach(function (el) { el.textContent = mins(Math.floor((now - +el.getAttribute('data-since')) / 60)); });
  }
  function busy() {   // never wipe what the seller is typing / has open
    var a = document.activeElement;
    if (a && box.contains(a) && /INPUT|TEXTAREA|SELECT/.test(a.tagName)) return true;
    return Array.prototype.some.call(box.querySelectorAll('textarea, input[type=text]'), function (el) { return el.value.trim() !== ''; });
  }
  function poll() {
    if (box.getAttribute('data-open') !== '1' || document.hidden) return;
    var x = new XMLHttpRequest();
    x.open('GET', url);
    x.onload = function () {
      var d; try { d = JSON.parse(x.responseText); } catch (e) { return; }
      if (!d || !d.ok || d.sig === box.getAttribute('data-sig') || busy()) return;
      var openLogs = Array.prototype.map.call(box.querySelectorAll('details[open]'), function (el) { var j = el.closest('[id^=job]'); return (j ? j.id : '') + '|' + el.className; });
      box.innerHTML = d.html;
      box.setAttribute('data-sig', d.sig);
      box.setAttribute('data-open', d.open ? '1' : '0');
      box.querySelectorAll('details').forEach(function (el) { var j = el.closest('[id^=job]'); if (openLogs.indexOf((j ? j.id : '') + '|' + el.className) >= 0) el.open = true; });
      if (!d.open) box.querySelectorAll('.aij-auto').forEach(function (el) { el.remove(); });
    };
    x.send();
  }
  setInterval(tick, 30000);
  setInterval(poll, 20000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { tick(); poll(); } });
})();
</script>

<?php if ($queue): // ── Lodge costs ─────────────────────────── ?>
<div class="aij-card" id="costs">
  <h3>Lodge costs read in the contracts</h3>
  <div class="aij-hint">Proposed = read by the AI; confirmed = the seller validated a Calc that used it. Approve the ones that are right, reject the wrong ones (the AI stops using them).</div>
  <?php if (!$costs): ?><p style="font-size:.82rem;color:var(--grey-mid);">Nothing to look at.</p><?php else: ?>
  <table class="aij-days">
    <thead><tr><th>Lodge</th><th>Period</th><th>Cost</th><th>Source</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($costs as $c): ?>
      <tr>
        <td><?= h($c['lodge_name']) ?><?= $c['room_type'] ? '<br><span style="font-size:.7rem;color:var(--grey-mid)">' . h($c['room_type']) . '</span>' : '' ?></td>
        <td style="white-space:nowrap;"><?= h($c['valid_from']) ?> → <?= h($c['valid_to']) ?></td>
        <td><?= h(number_format($c['amount'], 2)) ?> <?= h($c['currency']) ?> <?= h(AIJ_COST_BASIS[$c['basis']] ?? $c['basis']) ?><?= $c['meal_basis'] ? ' · ' . h($c['meal_basis']) : '' ?><?= $c['extras'] ? '<br><span style="font-size:.7rem;">' . h($c['extras']) . '</span>' : '' ?></td>
        <td style="font-size:.72rem;max-width:260px;word-break:break-all;"><?= h($c['source_path']) ?><?= $c['source_page'] ? ' p.' . h($c['source_page']) : '' ?><?= $c['job_id'] ? '<br>job #' . (int)$c['job_id'] : '' ?></td>
        <td style="font-size:.75rem;"><?= h($c['status']) ?><?= $c['decided_by'] ? '<br><span style="color:var(--grey-mid)">' . h($c['decided_by']) . '</span>' : '' ?></td>
        <td style="white-space:nowrap;">
          <form method="POST" action="program_ai.php?queue=1" style="display:inline;"><input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="cost_decide"><input type="hidden" name="cost_id" value="<?= $c['id'] ?>"><input type="hidden" name="decision" value="approved"><button class="btn btn-outline btn-sm">✓</button></form>
          <form method="POST" action="program_ai.php?queue=1" style="display:inline;"><input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="cost_decide"><input type="hidden" name="cost_id" value="<?= $c['id'] ?>"><input type="hidden" name="decision" value="rejected"><button class="btn btn-outline btn-sm" onclick="return confirm('Reject this cost?')">✕</button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if (!$queue): // ── New request form ────────────────────────── ?>
<?php if ($formErrors): ?><div class="aij-errors"><strong>Please complete the request:</strong><ul style="margin:6px 0 0 18px;padding:0;"><?php foreach ($formErrors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form method="POST" action="<?= h($self) ?>" id="aijForm" enctype="multipart/form-data">
<input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
<input type="hidden" name="action" value="create">
<input type="hidden" name="day_count" id="aijDayCount" value="<?= (int)$v('day_count', 0) ?>">
<?php $isPartner = $v('kind') === 'partner'; ?>

<div class="aij-card">
  <h3>1 · Calc and dates</h3>
  <div class="aij-kind">
    <label><input type="radio" name="kind" value="own" <?= $isPartner ? '' : 'checked' ?>> Our safari (Tanzania, Zanzibar…) — from a Calc template</label>
    <label><input type="radio" name="kind" value="partner" <?= $isPartner ? 'checked' : '' ?>> Trip run by a partner (Kenya with BTG…) — upload the Calc and the partner's program</label>
  </div>
  <?php if ($folderCalcs): ?>
  <div style="margin-bottom:10px;max-width:560px;"><label style="display:block;font-size:.72rem;color:var(--grey-mid);margin-bottom:3px;">Start from *</label>
    <select name="base_calc" id="aijBase">
      <?php foreach ($folderCalcs as $c): ?><option value="<?= h($c['name']) ?>" <?= strcasecmp($baseSel, $c['name']) === 0 ? 'selected' : '' ?>>The Calc already in the folder: <?= h($c['name']) ?></option><?php endforeach; ?>
      <option value="" <?= $baseSel === '' ? 'selected' : '' ?>>A new copy of a Calc template</option>
    </select>
    <div class="aij-hint">The AI keeps what you already wrote in that Calc (pax sheet, jeeps, prices) and only does the changes below.</div>
  </div>
  <?php elseif ($folderCalcErr !== ''): ?>
  <div class="aij-hint" style="color:#e65100;">Folder not readable (<?= h($folderCalcErr) ?>): if you already made a Calc, say it in "Anything else".</div>
  <?php endif; ?>
  <div class="aij-grid">
    <div style="grid-column:span 2;" id="aijProgramBox"><label>Calc template *</label>
      <select name="program" id="aijProgram" required>
        <option value="">— choose —</option>
        <?php foreach ($programs as $group => $list): ?>
          <optgroup label="<?= h($group) ?>"><?php foreach ($list as $label => $file): ?><option value="<?= h($label) ?>" <?= $v('program') === $label ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></optgroup>
        <?php endforeach; ?>
      </select></div>
    <div><label>Start date *</label><input type="date" name="start_date" value="<?= h($v('start_date', (string)($req['start_date'] ?? ''))) ?>" required></div>
    <div><label>Programme language</label><select name="lang"><?php foreach (AIJ_LANGS as $l): ?><option value="<?= $l ?>" <?= $v('lang', 'it') === $l ? 'selected' : '' ?>><?= strtoupper($l) ?></option><?php endforeach; ?></select></div>
    <div style="align-self:end;"><label style="color:inherit;font-size:.8rem;"><input type="checkbox" name="dates_indicative" value="1" <?= $v('dates_indicative') ? 'checked' : '' ?>> Dates only indicative</label></div>
  </div>
</div>

<div class="aij-card">
  <h3>2 · Guests and rooms</h3>
  <div class="aij-grid">
    <div><label>Adults *</label><input type="number" min="1" max="99" name="adults" id="aijAdults" value="<?= h((string)$v('adults', (string)((int)($req['pax'] ?? 0) ?: 2))) ?>" required></div>
    <div><label>Teens (12–17)</label><input type="number" min="0" max="20" name="teens" id="aijTeens" value="<?= h((string)$v('teens', 0)) ?>"></div>
    <div><label>Children (0–11)</label><input type="number" min="0" max="20" name="children" id="aijChildren" value="<?= h((string)$v('children', 0)) ?>"></div>
  </div>
  <div id="aijAges" class="aij-grid" style="margin-top:8px;"></div>
  <div class="aij-grid" style="margin-top:10px;">
    <?php foreach (AIJ_ROOM_TYPES as $k => $lbl): ?>
      <div><label><?= h($lbl) ?></label><input type="number" min="0" max="30" name="rooms[<?= $k ?>]" value="<?= h((string)($formIn['rooms'][$k] ?? '')) ?>" placeholder="0"></div>
    <?php endforeach; ?>
  </div>
</div>

<div class="aij-card" id="aijPartner" style="<?= $isPartner ? '' : 'display:none;' ?>">
  <h3>3 · Partner documents</h3>
  <div class="aij-grid">
    <div><label>Country *</label><select name="partner_dest"><?php foreach (AIJ_PARTNER_DESTS as $d): ?><option <?= $v('partner_dest', 'Kenya') === $d ? 'selected' : '' ?>><?= h($d) ?></option><?php endforeach; ?></select></div>
    <div><label>Partner *</label><input type="text" name="partner_name" value="<?= h($v('partner_name', 'BTG')) ?>" placeholder="BTG"></div>
  </div>
  <div class="aij-files">
    <div id="aijCalcUp"><label>Calc (Excel) <span class="req">*</span></label><input type="file" name="partner_calc" accept=".xlsx">
      <div class="aij-hint">Your Calc of this trip: dates, the lodges of each night with the meals (FB / AI) in HOTEL/LODGE, pax in B2:B4, rooms under ROOMS TYPE, child price in H8 with "Child price" in I8.
        The partner's total goes on the empty row just above <em>Totals</em>: amount in ACTIVITIES (H), "<?= h($v('partner_dest', 'Kenya')) ?> package — partner" in ACTIVITY DESC (I) — not on a day row.
        With the partner's price attached the AI writes it for you.</div></div>
    <div><label>Partner's program (PDF / Word) *</label><input type="file" name="partner_program" accept=".pdf,.docx,.doc">
      <div class="aij-hint">The day-by-day the partner sent: the AI writes the days of our program from it, without the partner's name. Saved in <code><?= AIJ_PARTNER_DIR ?>/</code>.</div></div>
    <div><label>Partner's price — the mail (or the invoice)</label><input type="file" name="partner_price" accept=".<?= implode(',.', AIJ_PARTNER_PRICE_EXT) ?>">
      <div class="aij-hint">The partner puts no price in the program: BTG writes it in the mail (cost per adult / child, total). Drag the mail from Outlook / Thunderbird (.msg / .eml),
        save it as PDF, or paste its text below. The AI takes the cost from it and checks the Calc: the price to the client must be at least
        the partner's cost + <?= (int)round(AIJ_PARTNER_MIN_MARKUP * 100) ?> % (total and each adult / child price). Saved in <code><?= AIJ_PARTNER_DIR ?>/</code>.</div></div>
  </div>
  <div style="margin-top:10px;"><label style="display:block;font-size:.72rem;color:var(--grey-mid);margin-bottom:3px;">…or paste the partner's mail with the price</label>
    <textarea name="partner_price_text" rows="4" placeholder="Cost per Adult sharing is USD 2659 … Cost of the 08- and 10-year-olds sharing is USD 1659 … Tot btg usd 10295"><?= h($v('partner_price_text')) ?></textarea></div>
  <div class="aij-hint">Max <?= AIJ_PARTNER_MAX >> 20 ?> MB per file. Add what the program must say that is not in the partner's program (family room, guide language…) in "Anything else".</div>
</div>

<div class="aij-card aij-own">
  <h3>3 · Days — lodges to change, days to remove</h3>
  <div class="aij-hint">Leave the lodge empty to keep the one in the Calc. Start typing to pick a lodge of the Hub; a lodge not in the list can be typed as text (the AI will look for it).</div>
  <div id="aijDaysBox"><p class="aij-hint">Choose a Calc template to see its days.</p></div>
</div>

<div class="aij-card aij-own">
  <h3>4 · Activities to add</h3>
  <div class="aij-hint">Say on which day and where / when (e.g. "morning, from the lodge").</div>
  <div id="aijActs"></div>
  <button type="button" class="btn btn-outline btn-sm" onclick="aijAddAct()">+ Activity</button>
</div>

<div class="aij-card aij-own">
  <h3>5 · Nights to add</h3>
  <div id="aijAdds"></div>
  <button type="button" class="btn btn-outline btn-sm" onclick="aijAddNights()">+ Nights</button>
</div>

<div class="aij-card aij-own">
  <h3>6 · Beach extension</h3>
  <label style="font-size:.85rem;"><input type="checkbox" name="beach_on" id="aijBeachOn" value="1" <?= $v('beach_on') ? 'checked' : '' ?>> Add a beach extension after the safari</label>
  <div id="aijBeach" style="margin-top:10px;<?= $v('beach_on') ? '' : 'display:none;' ?>">
    <div class="aij-grid">
      <div><label>Where *</label><input type="text" name="beach_where" list="aijBeachDest" value="<?= h($v('beach_where')) ?>" placeholder="Zanzibar"></div>
      <div><label>Nights *</label><input type="number" min="1" max="30" name="beach_nights" value="<?= h((string)$v('beach_nights')) ?>"></div>
      <div style="grid-column:span 2;"><label>Hotel</label><input type="text" class="aij-lodge" data-target="beach_lodge_id" name="beach_lodge_text" placeholder="type to search…" value="<?= h($v('beach_lodge_text')) ?>"><input type="hidden" name="beach_lodge_id" value="<?= (int)$v('beach_lodge_id', 0) ?>"></div>
      <div><label>Meals</label><select name="beach_meal"><option value="">—</option><?php foreach (['BB', 'HB', 'FB', 'AI'] as $m): ?><option <?= $v('beach_meal') === $m ? 'selected' : '' ?>><?= $m ?></option><?php endforeach; ?></select></div>
    </div>
    <div style="display:flex;gap:18px;flex-wrap:wrap;margin-top:8px;font-size:.82rem;">
      <label><input type="checkbox" name="beach_own" value="1" <?= $v('beach_own') ? 'checked' : '' ?>> Own arrangement (we don't book the hotel)</label>
      <label><input type="checkbox" name="beach_flight" value="1" <?= $v('beach_on') ? ($v('beach_flight') ? 'checked' : '') : 'checked' ?>> Flight</label>
      <label><input type="checkbox" name="beach_transfer" value="1" <?= $v('beach_on') ? ($v('beach_transfer') ? 'checked' : '') : 'checked' ?>> Transfers</label>
    </div>
    <datalist id="aijBeachDest"><option>Zanzibar</option><option>Pemba</option><option>Mafia</option><option>Dar es Salaam</option></datalist>
  </div>
</div>

<div class="aij-card">
  <h3><span class="aij-n7">7</span> · Anything else</h3>
  <textarea name="notes" rows="3" placeholder="Anything the AI must know: the day-by-day route as the client wants it, transfers / flights, own arrangements, honeymoon, dietary needs…"><?= h($v('notes')) ?></textarea>
  <div style="margin-top:12px;display:flex;gap:10px;align-items:center;">
    <button type="submit" class="btn btn-red">🤖 Send to the AI</button>
    <span class="aij-hint" style="margin:0;">The AI works the queue every few minutes. You get a mail when it is ready, or if it needs an answer.</span>
  </div>
</div>
</form>

<script>
window.AIJ_LODGES = <?= json_encode((object)array_column($lodges, 'id', 't'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
window.AIJ_ACTS   = <?= json_encode((object)array_column($acts, 'id', 't'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
window.AIJ_RID    = <?= (int)$rid ?>;
window.AIJ_PREV   = <?= json_encode($formIn ? [
    'lodge_day' => $formIn['lodge_day'] ?? [], 'lodge_text' => $formIn['lodge_text'] ?? [], 'remove_days' => $formIn['remove_days'] ?? [],
    'act_day' => $formIn['act_day'] ?? [], 'act_text' => $formIn['act_text'] ?? [], 'act_when' => $formIn['act_when'] ?? [],
    'add_after' => $formIn['add_after'] ?? [], 'add_nights' => $formIn['add_nights'] ?? [], 'add_where' => $formIn['add_where'] ?? [], 'add_lodge_text' => $formIn['add_lodge_text'] ?? [],
    'teen_ages' => $formIn['teen_ages'] ?? [], 'child_ages' => $formIn['child_ages'] ?? []] : null, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
</script>
<script src="assets/program_ai.js?v=4"></script>
<?php endif; ?>
</main>
<?php include __DIR__ . '/../../includes/layout_footer.php'; ?>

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
                if ($r['errors']) { $formErrors = $r['errors']; $formIn = $_POST; break; }
                $id = aij_create($db, $rid, $user, $r['spec']);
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
                $n = aij_validate($db, $jid, $user, (string)($_POST['note'] ?? ''));
                iti_flash_set('success', 'Calc and programme validated' . ($n ? ' — ' . $n . ' lodge cost(s) confirmed for the next quotes' : '') . '.');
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
</div>
<?php endif; ?>
<?php // ── Jobs ───────────────────────────────────────────── ?>
<?php if ($jobs): ?>
<div class="aij-card">
  <h3><?= $queue ? 'Requests' : 'Requests for this file' ?></h3>
  <?php foreach ($jobs as $j): $s = AIJ_STATUSES[$j['status']] ?? ['label' => $j['status'], 'color' => '#999']; $res = $j['result']; ?>
  <div id="job<?= $j['id'] ?>" style="border-top:1px solid #f0f0f0;padding:10px 0;">
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
      <strong>#<?= $j['id'] ?></strong>
      <span class="aij-badge" style="background:<?= $s['color'] ?>"><?= h($s['label']) ?></span>
      <span style="font-size:.8rem;"><?= h($j['program']) ?></span>
      <?php if ($queue): ?><a style="font-size:.8rem;" href="program_ai.php?request_id=<?= $j['request_id'] ?>#job<?= $j['id'] ?>"><?= h($j['customer_name'] ?? ('request #' . $j['request_id'])) ?></a><?php endif; ?>
      <span style="font-size:.72rem;color:var(--grey-mid);">by <?= h($j['requested_by']) ?>, <?= h(substr($j['created_at'], 0, 16)) ?><?= $j['attempts'] > 1 ? ' · attempt ' . (int)$j['attempts'] : '' ?></span>
    </div>
    <details style="margin:6px 0;font-size:.78rem;"><summary>What was asked</summary>
      <ul style="margin:6px 0 0 18px;padding:0;"><?php foreach (aij_spec_lines($j['spec']) as $line): ?><li><?= h($line) ?></li><?php endforeach; ?></ul>
    </details>
    <?php foreach ($j['messages'] as $m): if (($m['text'] ?? '') === 'Request sent') continue; ?>
      <div class="aij-msg <?= $m['from'] === 'worker' ? 'worker' : '' ?>"><span class="who"><?= $m['from'] === 'worker' ? '🤖 AI' : h($m['user'] ?? '') ?> · <?= h(substr((string)$m['at'], 0, 16)) ?></span><?= h($m['text']) ?></div>
    <?php endforeach; ?>

    <?php if ($res): ?>
      <div style="font-size:.82rem;margin:8px 0;">
        Calc: <strong><?= h($res['calc_file'] ?? '') ?></strong>
        <?php if (isset($res['price_pp'])): ?> · <strong><?= h((string)$res['price_pp']) ?> USD</strong> per person<?= !empty($res['price_level']) ? ' (' . h($res['price_level']) . ')' : '' ?><?= isset($res['pax_base']) ? ', base ' . (int)$res['pax_base'] . ' pax' : '' ?><?php endif; ?>
        <?php if (isset($res['margin'])): ?> · margin <?= h((string)$res['margin']) ?><?php endif; ?>
        <?php if (!empty($res['program_id'])): ?> · <a href="program_edit.php?id=<?= (int)$res['program_id'] ?>">Programme</a> · <a href="program_doc.php?id=<?= (int)$res['program_id'] ?>" target="_blank">Preview</a><?php endif; ?>
        <?php foreach ((array)($res['lodge_costs'] ?? []) as $c): ?>
          <div style="font-size:.76rem;margin-top:3px;"><?= empty($c['confirmed']) ? '⚠️' : '✓' ?> <?= h(($c['lodge'] ?? '') . ': ' . ($c['amount'] ?? '') . ' ' . ($c['basis'] ?? '')) ?> — <span style="color:var(--grey-mid);"><?= h($c['source'] ?? '') ?></span></div>
        <?php endforeach; ?>
        <?php foreach ((array)($res['warnings'] ?? []) as $w): ?><div style="font-size:.76rem;color:#e65100;margin-top:3px;">To check: <?= h($w) ?></div><?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php if ($j['error']): ?><div style="font-size:.8rem;color:#c62828;">Error: <?= h($j['error']) ?></div><?php endif; ?>

    <?php if ($j['status'] === 'needs_info'): ?>
      <form method="POST" action="<?= h($self) ?>" style="margin-top:6px;">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="answer"><input type="hidden" name="job_id" value="<?= $j['id'] ?>">
        <textarea name="answer" rows="3" placeholder="Your answer to the AI…" style="width:100%;max-width:700px;padding:6px 8px;border:1.5px solid #e5e7eb;border-radius:6px;font-size:.82rem;" required></textarea>
        <div><button class="btn btn-red btn-sm" type="submit">Send answer</button></div>
      </form>
    <?php elseif ($j['status'] === 'done'): ?>
      <form method="POST" action="<?= h($self) ?>" style="margin-top:6px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="validate"><input type="hidden" name="job_id" value="<?= $j['id'] ?>">
        <label style="font-size:.8rem;"><input type="checkbox" name="checked" value="1" required> I checked the Calc (lodges, costs, price) and the programme</label>
        <input type="text" name="note" placeholder="Note (optional)" style="max-width:260px;padding:5px 8px;border:1.5px solid #e5e7eb;border-radius:6px;font-size:.8rem;">
        <button class="btn btn-green btn-sm" type="submit">✓ Calc checked</button>
      </form>
      <div class="aij-hint">Wrong price or lodge? Fix the Calc in Excel (and regenerate the programme from the Calc), then validate — or ask a new request.</div>
    <?php endif; ?>
    <?php if (in_array($j['status'], ['queued', 'needs_info', 'failed'], true)): ?>
      <div style="display:flex;gap:6px;margin-top:6px;">
        <?php if ($j['status'] === 'failed'): ?>
        <form method="POST" action="<?= h($self) ?>"><input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="retry"><input type="hidden" name="job_id" value="<?= $j['id'] ?>"><button class="btn btn-outline btn-sm">↻ Retry</button></form>
        <?php endif; ?>
        <form method="POST" action="<?= h($self) ?>" onsubmit="return confirm('Cancel request #<?= $j['id'] ?>?')"><input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="cancel"><input type="hidden" name="job_id" value="<?= $j['id'] ?>"><button class="btn btn-outline btn-sm">✕ Cancel</button></form>
      </div>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
</div>
<?php elseif ($queue): ?>
<div class="aij-card"><p style="font-size:.85rem;color:var(--grey-mid);margin:0;">No request in the last 7 days.</p></div>
<?php endif; ?>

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
<form method="POST" action="<?= h($self) ?>" id="aijForm">
<input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
<input type="hidden" name="action" value="create">
<input type="hidden" name="day_count" id="aijDayCount" value="<?= (int)$v('day_count', 0) ?>">

<div class="aij-card">
  <h3>1 · Calc and dates</h3>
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

<div class="aij-card">
  <h3>3 · Days — lodges to change, days to remove</h3>
  <div class="aij-hint">Leave the lodge empty to keep the one in the Calc. Start typing to pick a lodge of the Hub; a lodge not in the list can be typed as text (the AI will look for it).</div>
  <div id="aijDaysBox"><p class="aij-hint">Choose a Calc template to see its days.</p></div>
</div>

<div class="aij-card">
  <h3>4 · Activities to add</h3>
  <div class="aij-hint">Say on which day and where / when (e.g. "morning, from the lodge").</div>
  <div id="aijActs"></div>
  <button type="button" class="btn btn-outline btn-sm" onclick="aijAddAct()">+ Activity</button>
</div>

<div class="aij-card">
  <h3>5 · Nights to add</h3>
  <div id="aijAdds"></div>
  <button type="button" class="btn btn-outline btn-sm" onclick="aijAddNights()">+ Nights</button>
</div>

<div class="aij-card">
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
  <h3>7 · Anything else</h3>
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
<script src="assets/program_ai.js?v=3"></script>
<?php endif; ?>
</main>
<?php include __DIR__ . '/../../includes/layout_footer.php'; ?>

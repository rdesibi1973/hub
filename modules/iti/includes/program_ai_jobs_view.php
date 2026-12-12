<?php
/**
 * modules/iti/includes/program_ai_jobs_view.php — the "Requests" card of program_ai.php (1 Dec 2026).
 * Rendered by the page and by its ?ajax=jobs poll (the card is swapped in place while a job is queued / working),
 * so a seller watching the page sees the AI move on without reloading.
 */

/** Signature of the jobs on show: the page polls and swaps the card only when it changes. */
function aij_jobs_sig(array $jobs): string {
    $s = '';
    foreach ($jobs as $j) $s .= $j['id'] . ':' . $j['status'] . ':' . $j['updated_at'] . ';';
    return md5($s);
}

function aij_jobs_any_open(array $jobs): bool {
    foreach ($jobs as $j) if (in_array($j['status'], ['queued', 'working'], true)) return true;
    return false;
}

/** "12 min" / "1 h 05" from a number of minutes. */
function aij_mins(int $m): string {
    return $m < 60 ? max(0, $m) . ' min' : intdiv($m, 60) . ' h ' . sprintf('%02d', $m % 60);
}

function aij_msg_html(array $m): string {
    return '<div class="aij-msg ' . (($m['from'] ?? '') === 'worker' ? 'worker' : '') . '"><span class="who">'
         . (($m['from'] ?? '') === 'worker' ? '🤖 AI' : h($m['user'] ?? '')) . ' · ' . h(substr((string)($m['at'] ?? ''), 0, 16)) . '</span>'
         . h($m['text'] ?? '') . '</div>';
}

/** The live panel of a queued / working job: steps, what the AI is doing now, time, quiet warning. */
function aij_live_html(PDO $db, array $j, ?bool $workerOnline): string {
    $p = aij_progress($j, $db);
    $now = time();
    $working = $j['status'] === 'working';
    ob_start(); ?>
    <div class="aij-live <?= $working ? 'working' : 'queued' ?>">
      <div class="aij-live-head">
        <?php if ($working): ?>
          <span class="aij-spin" aria-hidden="true"></span>
          <strong>The AI is working on it</strong>
          <span class="aij-live-time">· started <span data-since="<?= (int)$p['started'] ?>"><?= aij_mins((int)floor(($now - $p['started']) / 60)) ?></span> ago</span>
        <?php else: ?>
          <span class="aij-dots" aria-hidden="true"><i></i><i></i><i></i></span>
          <strong>Waiting for the AI</strong>
          <span class="aij-live-time">· in the queue for <span data-since="<?= (int)$p['started'] ?>"><?= aij_mins((int)floor(($now - $p['started']) / 60)) ?></span><?= ($p['queue_pos'] ?? 1) > 1 ? ' · ' . ((int)$p['queue_pos'] - 1) . ' request(s) before this one' : '' ?></span>
        <?php endif; ?>
      </div>
      <ol class="aij-steps">
        <?php $i = 0; foreach (AIJ_PHASES as $k => $label): $i++;
          $cls = $i < $p['index'] ? 'done' : ($i === $p['index'] ? 'on' : ''); ?>
          <li class="<?= $cls ?>"><span class="dot"><?= $cls === 'done' ? '✓' : $i ?></span><span class="lbl"><?= h($label) ?></span></li>
        <?php endforeach; ?>
        <li><span class="dot">✓</span><span class="lbl">Ready for you</span></li>
      </ol>
      <?php if ($working && $p['last']): ?>
        <div class="aij-now"><span class="who">Last step · <?= h(substr((string)$p['last']['at'], 11, 5)) ?></span><?= h($p['last']['text']) ?></div>
      <?php endif; ?>
      <?php if ($working && $p['quiet_min'] !== null && $p['quiet_min'] >= 20): ?>
        <div class="aij-quiet">No news from the AI for <?= aij_mins($p['quiet_min']) ?>. Long changes can take a while; if it got stuck, it starts again by itself after <?= AIJ_STALE_MIN ?> min.</div>
      <?php elseif (!$working && $workerOnline === false): ?>
        <div class="aij-quiet">The AI's PC is offline right now<?= aij_cloud_dispatch_configured()
          ? ': after ' . AIJ_CLOUD_WAIT_MIN . ' min in the queue the backup AI in the cloud takes the request (it needs a few minutes to start).'
          : ': the request starts as soon as it is back on.' ?></div>
      <?php endif; ?>
      <div class="aij-hint" style="margin:8px 0 0;"><?= $working ? 'It takes from a few minutes to half an hour.' : 'The AI looks at the queue every 5 minutes.' ?>
        You get a mail when the Calc and the program are ready, or if the AI needs an answer. <span class="aij-auto">This page updates by itself.</span></div>
      <?php if (count($p['run_msgs']) > 1 || $p['earlier']): ?>
        <details class="aij-log"><summary>All steps (<?= count($p['run_msgs']) + count($p['earlier']) ?>)</summary>
          <?php foreach (array_merge($p['earlier'], $p['run_msgs']) as $m) echo aij_msg_html($m); ?>
        </details>
      <?php endif; ?>
    </div>
    <?php return (string)ob_get_clean();
}

/** The whole "Requests" card (empty string when there is nothing to show). */
function aij_jobs_card(PDO $db, array $jobs, bool $queue, string $self): string {
    if (!$jobs) return $queue ? '<div class="aij-card"><p style="font-size:.85rem;color:var(--grey-mid);margin:0;">No request in the last 7 days.</p></div>' : '';
    $online = null;
    if (aij_jobs_any_open($jobs)) {
        $online = false;
        foreach (aij_workers($db) as $w) if ($w['online']) { $online = true; break; }
    }
    ob_start(); ?>
<div class="aij-card">
  <h3><?= $queue ? 'Requests' : 'Requests for this file' ?></h3>
  <?php foreach ($jobs as $j): $s = AIJ_STATUSES[$j['status']] ?? ['label' => $j['status'], 'color' => '#999']; $res = $j['result'];
        $live = in_array($j['status'], ['queued', 'working'], true); ?>
  <div id="job<?= $j['id'] ?>" style="border-top:1px solid #f0f0f0;padding:10px 0;">
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
      <strong>#<?= $j['id'] ?></strong>
      <span class="aij-badge<?= $live ? ' live' : '' ?>" style="background:<?= $s['color'] ?>"><?= h($s['label']) ?></span>
      <span style="font-size:.8rem;"><?= h($j['program']) ?></span>
      <?php if ($queue): ?><a style="font-size:.8rem;" href="program_ai.php?request_id=<?= $j['request_id'] ?>#job<?= $j['id'] ?>"><?= h($j['customer_name'] ?? ('request #' . $j['request_id'])) ?></a><?php endif; ?>
      <span style="font-size:.72rem;color:var(--grey-mid);">by <?= h($j['requested_by']) ?>, <?= h(substr($j['created_at'], 0, 16)) ?><?= $j['attempts'] > 1 ? ' · attempt ' . (int)$j['attempts'] : '' ?></span>
    </div>
    <details style="margin:6px 0;font-size:.78rem;"><summary>What was asked</summary>
      <ul style="margin:6px 0 0 18px;padding:0;"><?php foreach (aij_spec_lines($j['spec']) as $line): ?><li><?= h($line) ?></li><?php endforeach; ?></ul>
    </details>
    <?php if ($live): ?>
      <?= aij_live_html($db, $j, $online) ?>
    <?php else: ?>
      <?php foreach ($j['messages'] as $m): if (($m['text'] ?? '') === 'Request sent') continue; echo aij_msg_html($m); endforeach; ?>
    <?php endif; ?>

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
    <?php return (string)ob_get_clean();
}

<?php
/**
 * modules/iti/programs.php
 * Lista programmi SAMPLE e PERSONAL
 */
require_once __DIR__ . '/../../includes/auth.php';
require_login();
require_once __DIR__ . '/includes/iti_functions.php';

$db       = db();
$_cu      = current_user();
$can_edit = true;   // personal programs: all staff since 7 Oct 2026 (was admin/manager)
$can_purge = in_array($_cu['role_name'], ['admin', 'manager']);   // permanent delete stays admin/manager
// Samples are the base of every client program: created, duplicated into, cancelled only by an admin (16 Nov 2026).
$can_sample = iti_can_edit_shared();

$tab    = in_array($_GET['type'] ?? '', ['sample','personal']) ? $_GET['type'] : 'personal';
$action = $_REQUEST['action'] ?? '';
$id     = (int)($_REQUEST['id'] ?? 0);
// Type of the program acted on (delete / duplicate / hard delete): a sample needs $can_sample.
$actType = '';
if ($id && in_array($action, ['delete', 'hard_delete', 'duplicate'], true)) {
    $st = $db->prepare('SELECT program_type FROM iti_programs WHERE id = ?');
    $st->execute([$id]);
    $actType = (string)$st->fetchColumn();
    $toSample = $action === 'duplicate' && ($_GET['dest_type'] ?? $tab) === 'sample' && empty($_GET['lead_request_id']);
    if (!$can_sample && (($action !== 'duplicate' && $actType === 'sample') || $toSample)) {
        iti_flash_set('error', ITI_SH_ADMIN_ONLY);
        iti_redirect("programs.php?type={$tab}");
    }
}

// ── POST: crea nuovo SAMPLE ──────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'add' && $can_sample) {
    $title_en         = trim($_POST['title_en'] ?? '');
    $ref_number       = trim($_POST['ref_number'] ?? '');
    $display_language = $_POST['display_language'] ?? 'en';

    if ($title_en === '') {
        iti_flash_set('error', 'Title is required.');
        iti_redirect("programs.php?type=sample&action=add");
    }

    $db->prepare(
        'INSERT INTO iti_programs
         (program_type,
          ref_number,
          title_en,title_it,title_fr,title_es,title_de,
          subtitle_en,subtitle_it,subtitle_fr,subtitle_es,subtitle_de,
          duration_days,pax_adults,pax_children,flights_included,
          status,display_language,display_currency,created_by)
         VALUES
         ("sample",?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    )->execute([
        $ref_number ?: null,
        $title_en,'','','','',
        '','','','','',
        1,2,0,0,
        'draft',$display_language,'USD',$_cu['username'] ?? 'system',
    ]);
    $new_id = (int)$db->lastInsertId();

    iti_flash_set('success', 'Sample program created. Now build the itinerary.');
    iti_redirect("program_edit.php?id={$new_id}");
}

// ── SOFT DELETE (cancel) ─────────────────────────────────────
if ($action === 'delete' && $id && $can_edit) {
    $db->prepare("UPDATE iti_programs SET status='cancelled' WHERE id=?")->execute([$id]);
    iti_flash_set('success', 'Program cancelled.');
    iti_redirect("programs.php?type={$tab}");
}

// ── HARD DELETE (permanent) ──────────────────────────────────
if ($action === 'hard_delete' && $id && $can_purge) {
    // Verifica che sia cancelled prima di eliminare definitivamente
    $chk = $db->prepare("SELECT status FROM iti_programs WHERE id=?");
    $chk->execute([$id]);
    $row = $chk->fetch();
    if ($row && $row['status'] === 'cancelled') {
        $db->prepare("DELETE FROM iti_programs WHERE id=?")->execute([$id]);
        iti_flash_set('success', 'Program permanently deleted.');
    } else {
        iti_flash_set('error', 'Only cancelled programs can be permanently deleted.');
    }
    iti_redirect("programs.php?type={$tab}");
}

// ── Duplicate (same type or cross-type) ──────────────────────
if ($action === 'duplicate' && $id && $can_edit) {
    // dest_type: 'sample' | 'personal' — defaults to same as source
    $allowed_types = ['sample', 'personal'];
    $dest_type = in_array($_GET['dest_type'] ?? '', $allowed_types)
        ? $_GET['dest_type']
        : $tab;

    // From a Hub leads request ("Create from sample"): personal copy linked to it, sample title kept.
    $lead_id = (int)($_GET['lead_request_id'] ?? 0);
    $set     = [];
    if ($lead_id) {
        iti_ensure_lead_link();
        $lead = iti_get_lead_request($lead_id);
        if (!$lead) {
            iti_flash_set('error', "Hub request #{$lead_id} not found.");
            iti_redirect("programs.php?type={$tab}");
        }
        $src_p     = iti_get_program($id);
        $dest_type = 'personal';
        $set       = ['lead_request_id' => $lead_id, 'title_en' => $src_p['title_en'] ?? ''];
        // Ref. number like the client's Word / Calc files: "02_Name(Agency-Agent)".
        require_once __DIR__ . '/../leads/dropbox_constants.php';
        require_once __DIR__ . '/../leads/dropbox_helper.php';
        require_once __DIR__ . '/../leads/includes/booking_service.php';
        $set['ref_number'] = iti_lead_ref_number($lead_id);
    } elseif ($dest_type === 'personal' && ($src_p = iti_get_program($id)) && $src_p['program_type'] === 'sample') {
        $set = ['ref_number' => null];   // the sample's ref is not the client's; set it in the editor
    } elseif ($dest_type === 'sample' && $tab === 'personal') {
        $set = ['ref_number' => null];   // nor the client's ref a sample's
    }
    try {
        $new_id = iti_duplicate_program($id, $dest_type, $_cu['username'] ?? 'system', $set);
    } catch (Exception $e) {
        error_log('ITI duplicate program #' . $id . ': ' . $e->getMessage());
        iti_flash_set('error', 'Duplicate failed, nothing was copied: ' . $e->getMessage());
        iti_redirect("programs.php?type={$tab}");
    }
    $price_msg = '';
    if ($new_id && $lead_id) {
        require_once __DIR__ . '/includes/iti_terms.php';
        iti_terms_apply(db(), (int)$new_id);   // T&C of the request's channel (direct 60 days / agency 45)
        require_once __DIR__ . '/includes/iti_confirmed_service.php';
        iti_conf_after_change(db(), (int)$new_id);   // one program per number (01, 02…): a Calc program of the same number stays
        // Prices at the request's level (direct client → RACK, else the agency's): iti_price_service.php. Never blocks the copy.
        try {
            require_once __DIR__ . '/includes/iti_price_service.php';
            iti_add_column('iti_programs', 'price_table_json', 'TEXT NULL DEFAULT NULL');   // present on the server since Oct 2026
            foreach (ITI_LANGS as $l) iti_add_column('iti_programs', 'price_notes_' . $l, 'TEXT NULL DEFAULT NULL');
            $pp = iti_price_plan(db(), $src_p, null, null, $lead_id, (string)($src_p['display_language'] ?: 'it'));
            if ($pp && empty($pp['error'])) {
                $pset = array_intersect_key(iti_price_set($pp), array_flip(iti_table_columns('iti_programs')));
                if ($pset) {
                    db()->prepare('UPDATE iti_programs SET `' . implode('` = ?, `', array_keys($pset)) . '` = ? WHERE id = ?')->execute(array_merge(array_values($pset), [(int)$new_id]));
                    $price_msg = ' Prices filled at ' . $pp['label'] . ' (' . $pp['source'] . ') — check them in Program Details.';
                }
            } elseif ($pp && !empty($pp['error'])) {
                $price_msg = ' No price table: ' . $pp['error'];
            }
        } catch (Throwable $e) {
            error_log('ITI price fill #' . $new_id . ': ' . $e->getMessage());
            $price_msg = ' Prices not filled (' . $e->getMessage() . ').';
        }
        require_once __DIR__ . '/../leads/includes/timeline_service.php';
        timeline_log($lead_id, 'program_update', 'Personal program created (#' . $new_id . ')',
                     ['body' => 'From sample #' . $id . ': ' . ($src_p['title_en'] ?? ''), 'refs' => ['program_id' => (int)$new_id]]);
    }
    if ($new_id) {
        $dest_label = $dest_type === 'personal' ? 'Personal' : 'Sample';
        iti_flash_set('success', "Program duplicated as {$dest_label}." . $price_msg);
        iti_redirect("program_edit.php?id={$new_id}");
    }
}

// ── Filtri ───────────────────────────────────────────────────
$search  = trim($_GET['q']      ?? '');
$fref    = trim($_GET['ref']    ?? '');
$fstatus = $_GET['status']      ?? '';
$flang   = $_GET['lang']        ?? '';

$programs = iti_get_programs($tab, array_filter([
    'q'      => $search,
    'ref'    => $fref,
    'status' => $fstatus,
    'lang'   => $flang,
]));

$has_filters = $search || $fref || $fstatus || $flang;

$page_title = 'Programs — Itinerary Builder';
$extra_css  = iti_extra_css();
include __DIR__ . '/../../includes/layout_header.php';
?>
<main>
<?php iti_nav('Programs'); ?>
<?php iti_flash_render(); ?>

<?php if ($action === 'add' && $tab === 'sample' && $can_sample): ?>
<!-- ── FORM NUOVO SAMPLE ── -->
<div class="page-header">
  <div><h2>New Sample Program</h2><div class="sub">Itinerary Builder › Programs</div></div>
  <a href="programs.php?type=sample" class="btn btn-outline btn-sm">← Back</a>
</div>

<div class="form-card" style="max-width:520px;">
<form method="POST" action="programs.php?type=sample&action=add">

  <div class="form-group">
    <label>Program Title <span style="color:var(--red)">*</span></label>
    <input type="text" name="title_en" maxlength="200" required
           placeholder="e.g. 7 Days Northern Circuit Classic"
           style="font-size:1rem;">
    <span class="form-hint">You can add translations in the editor after creation.</span>
  </div>

  <div class="form-group">
    <label>Ref. Number</label>
    <input type="text" name="ref_number" maxlength="120"
           placeholder="e.g. SE-2025-001">
    <span class="form-hint">Optional. Can also be set later in the editor.</span>
  </div>

  <div class="form-group">
    <label>Language</label>
    <select name="display_language"><?= iti_options(ITI_LANG_LABELS, 'en') ?></select>
  </div>

  <div class="form-actions">
    <button type="submit" class="btn btn-red">+ Create &amp; Build Itinerary →</button>
    <a href="programs.php?type=sample" class="btn btn-outline">Cancel</a>
  </div>
</form>
</div>

<?php else: ?>
<!-- ── LISTA ── -->

<!-- Tabs -->
<div style="display:flex;gap:0;border-bottom:2px solid var(--grey-lt);margin-bottom:24px;">
  <a href="programs.php?type=sample"
     style="padding:10px 22px;font-size:.82rem;font-weight:700;text-decoration:none;border-bottom:2px solid <?= $tab==='sample'?'var(--red)':'transparent' ?>;margin-bottom:-2px;color:<?= $tab==='sample'?'var(--red)':'var(--grey-mid)' ?>;">
    📋 Sample Programs
  </a>
  <a href="programs.php?type=personal"
     style="padding:10px 22px;font-size:.82rem;font-weight:700;text-decoration:none;border-bottom:2px solid <?= $tab==='personal'?'var(--red)':'transparent' ?>;margin-bottom:-2px;color:<?= $tab==='personal'?'var(--red)':'var(--grey-mid)' ?>;">
    👤 Personal Programs
  </a>
</div>

<!-- Header con titolo + pulsante Nuovo -->
<div style="display:flex;align-items:baseline;justify-content:space-between;margin-bottom:6px;">
  <div>
    <h2 style="margin:0;"><?= $tab==='sample'?'Sample Programs':'Personal Programs' ?></h2>
    <div class="sub" style="margin-top:2px;">
      <?= count($programs) ?> program<?= count($programs)!==1?'s':'' ?>
      <?php if ($has_filters): ?>
        <a href="programs.php?type=<?= h($tab) ?>" style="font-size:.75rem;margin-left:8px;color:var(--grey-mid);">✕ clear filters</a>
      <?php endif; ?>
    </div>
  </div>
  <?php if ($tab==='sample' && $can_sample): ?>
  <div style="display:flex;gap:6px">
    <a href="iti_import_sto.php" class="btn btn-outline btn-sm" title="Create Sample programs from the STO Word files in Dropbox">⬇ Import STO</a>
    <a href="programs.php?type=sample&action=add" class="btn btn-red btn-sm">+ New Sample</a>
  </div>
  <?php endif; ?>
</div>

<!-- Client documents: public PDFs on the website (includes/client_docs.php) -->
<?php $clientDocs = require __DIR__ . '/includes/client_docs.php'; ?>
<div style="background:#fff;border:1px solid var(--grey-lt,#e5e5e5);border-radius:8px;padding:10px 14px;margin:10px 0 14px;font-size:.8rem">
  <div style="font-weight:700;margin-bottom:6px">📎 Documents for clients <span style="font-weight:400;color:var(--grey-mid,#888);font-size:.75rem">— public links on our website: open, or copy the link into the client email</span></div>
  <?php foreach ($clientDocs as $group => $files): ?>
  <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin:4px 0">
    <span style="min-width:250px;color:var(--grey-dk,#444)"><?= h($group) ?></span>
    <?php foreach ($files as $lang => $file): ?>
      <a href="<?= h(ITI_CLIENT_DOCS_BASE . rawurlencode($file)) ?>" target="_blank" rel="noopener" title="<?= h($file) ?>"
         style="display:inline-block;border:1px solid var(--red,#C0211B);color:var(--red,#C0211B);border-radius:12px;padding:1px 10px;font-weight:600;font-size:.72rem;text-decoration:none">PDF <?= h($lang) ?></a>
    <?php endforeach; ?>
  </div>
  <?php endforeach; ?>
</div>

<!-- Filtri -->
<form method="GET" action="programs.php" class="filters">
  <input type="hidden" name="type" value="<?= h($tab) ?>">

  <div class="filter-search">
    <label>Search</label>
    <input type="text" name="q" placeholder="Title or client name…" value="<?= h($search) ?>">
  </div>

  <div class="filter-ref">
    <label>Ref. Number</label>
    <input type="text" name="ref" placeholder="e.g. SE-2025-…" value="<?= h($fref) ?>">
  </div>

  <div class="filter-sm">
    <label>Language</label>
    <select name="lang">
      <option value="">All languages</option>
      <?= iti_options(ITI_LANG_LABELS, $flang) ?>
    </select>
  </div>

  <div class="filter-sm">
    <label>Status</label>
    <select name="status">
      <option value="">All statuses</option>
      <?= iti_options(ITI_PROGRAM_STATUSES, $fstatus) ?>
    </select>
  </div>

  <div class="filter-actions">
    <button type="submit" class="btn btn-red btn-sm">🔍 Search</button>
    <?php if ($has_filters): ?>
    <a href="programs.php?type=<?= h($tab) ?>" class="btn btn-outline btn-sm">✕ Clear</a>
    <?php endif; ?>
  </div>

</form>

<!-- Tabella -->
<div class="table-wrap">
  <table>
    <thead>
      <tr>
        <th style="width:120px;">Ref. Number</th>
        <th>Title</th>
        <?php if ($tab==='personal'): ?><th>Client</th><?php endif; ?>
        <th>Lang</th>
        <th>Duration</th>
        <?php if ($tab==='personal'): ?><th>Pax</th><?php endif; ?>
        <th>Status</th>
        <th>Updated</th>
        <th style="width:1%;white-space:nowrap;"></th>
      </tr>
    </thead>
    <tbody>
    <?php if ($programs): ?>
      <?php foreach ($programs as $p): ?>
      <tr>
        <td>
          <?php if (!empty($p['ref_number'])): ?>
          <span style="font-family:monospace;font-size:.8rem;font-weight:700;color:var(--grey-dk);"><?= h($p['ref_number']) ?></span>
          <?php else: ?>
          <span style="color:var(--grey-lt);font-size:.75rem;">—</span>
          <?php endif; ?>
        </td>
        <td>
          <div style="font-weight:600;"><?= h($p['title_en']) ?></div>
          <?php if ($p['subtitle_en']): ?><div style="font-size:.72rem;color:var(--grey-mid);"><?= h($p['subtitle_en']) ?></div><?php endif; ?>
        </td>
        <?php if ($tab==='personal'): ?>
        <td>
          <div style="font-size:.83rem;"><?= h($p['client_name'] ?? '—') ?></div>
          <?php if (!empty($p['agent_name'])): ?><div style="font-size:.7rem;color:var(--grey-mid);"><?= h($p['agent_name']) ?></div><?php endif; ?>
        </td>
        <?php endif; ?>
        <td style="font-size:.78rem;text-transform:uppercase;letter-spacing:.05em;color:var(--grey-mid);"><?= h($p['display_language']) ?></td>
        <td style="white-space:nowrap;"><?= iti_duration_label((int)$p['duration_days']) ?></td>
        <?php if ($tab==='personal'): ?>
        <td style="font-size:.82rem;"><?= $p['pax_adults'] ?>A<?= !empty($p['pax_teens']) ? '+'.$p['pax_teens'].'T' : '' ?><?= $p['pax_children'] ? '+'.$p['pax_children'].'C' : '' ?></td>
        <?php endif; ?>
        <td><span class="badge <?= ITI_PROGRAM_STATUS_BADGE[$p['status']] ?? '' ?>"><?= h($p['status']) ?></span></td>
        <td style="font-size:.75rem;color:var(--grey-mid);white-space:nowrap;"><?= date('d M Y', strtotime($p['updated_at'])) ?></td>
        <td>
          <div class="gap-8" style="white-space:nowrap;">
            <a href="program_edit.php?id=<?= $p['id'] ?>" class="btn btn-outline btn-sm"><?= $tab === 'sample' && !$can_sample ? '👁 Open' : '✏️ Edit' ?></a>
            <a href="program_doc.php?id=<?= $p['id'] ?>" class="btn btn-outline btn-sm" target="_blank">👁 Preview</a>
            <?php if ($can_edit): ?>
            <?php if ($tab !== 'sample' || $can_sample): ?>
            <a href="programs.php?type=<?= $tab ?>&action=duplicate&id=<?= $p['id'] ?>&dest_type=<?= $tab ?>"
               class="btn btn-outline btn-sm"
               onclick="return confirm('Duplicate «<?= h(addslashes($p['title_en'])) ?>»?')">⧉ Duplicate</a>
            <?php endif; ?>
            <?php if ($tab === 'sample'): ?>
            <a href="programs.php?type=sample&action=duplicate&id=<?= $p['id'] ?>&dest_type=personal"
               class="btn btn-outline btn-sm"
               onclick="return confirm('Duplicate «<?= h(addslashes($p['title_en'])) ?>» as Personal?')">⧉ Duplicate as Personal</a>
            <?php elseif ($can_sample): ?>
            <a href="programs.php?type=personal&action=duplicate&id=<?= $p['id'] ?>&dest_type=sample"
               class="btn btn-outline btn-sm"
               onclick="return confirm('Duplicate «<?= h(addslashes($p['title_en'])) ?>» as Sample?')">⧉ Duplicate as Sample</a>
            <?php endif; ?>
            <?php if ($tab === 'sample' && !$can_sample): ?>
            <?php elseif ($p['status'] !== 'cancelled'): ?>
            <a href="programs.php?type=<?= $tab ?>&action=delete&id=<?= $p['id'] ?>"
               class="btn btn-danger btn-sm"
               onclick="return confirm('Delete «<?= h(addslashes($p['title_en'])) ?>»?')">🗑 Delete</a>
            <?php elseif ($can_purge): ?>
            <a href="programs.php?type=<?= $tab ?>&action=hard_delete&id=<?= $p['id'] ?>"
               class="btn btn-danger btn-sm"
               style="background:var(--red-dk,#7b1010);border-color:var(--red-dk,#7b1010);color:#fff;"
               onclick="return confirm('PERMANENTLY delete «<?= h(addslashes($p['title_en'])) ?>»? This cannot be undone.')">🗑 Delete permanently</a>
            <?php endif; ?>
            <?php endif; ?>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
    <?php else: ?>
      <tr><td colspan="<?= $tab==='personal' ? 9 : 7 ?>">
        <div class="empty-state">
          <div class="icon"><?= $tab==='sample' ? '📋' : '👤' ?></div>
          <p>No <?= $tab ?> programs found<?= $has_filters ? ' matching the selected filters.' : ' yet.' ?></p>
          <?php if ($tab==='sample' && $can_sample && !$has_filters): ?>
          <p style="margin-top:12px;"><a href="programs.php?type=sample&action=add" class="btn btn-red btn-sm">+ Create first sample</a></p>
          <?php endif; ?>
        </div>
      </td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>

<?php endif; ?>
</main>
<?php include __DIR__ . '/../../includes/layout_footer.php'; ?>

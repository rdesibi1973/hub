<?php
require_once 'config.php';
require_once __DIR__ . '/includes/agency_service.php';
require_once __DIR__ . '/includes/price_level_service.php';
require_once __DIR__ . '/includes/commission_service.php';
$pageTitle = 'Agencies';
$db = db();
price_level_schema($db);   // agencies.price_level / custom_markup
requireLogin();
if (isLeadsRestricted()) { header('Location: requests.php'); exit; }
comm_schema($db);          // referrer columns (commission_service.php)
$commView = comm_can_view();
$commEdit = comm_can_edit();
require_once __DIR__ . '/includes/predeparture_service.php';
predep_schema($db);        // agencies.predep_auto_off: the agency sends its own travel info
require_once __DIR__ . '/../iti/includes/iti_terms.php';   // agencies.iti_terms_id: the agency's own T&C for its programs
$termsOk  = iti_terms_agency_schema($db);
$termsStd = [];   // active standard versions id => name
if ($termsOk) {
    try { foreach ($db->query('SELECT id, name FROM iti_terms_conditions WHERE (program_id IS NULL OR program_id = 0) AND is_active = 1 ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) as $t) $termsStd[(int)$t['id']] = $t['name']; }
    catch (PDOException $e) { $termsOk = false; }
}

$errors  = [];
$success = '';

// Build a wa.me number (digits only) from a free-text phone, or null.
function wa_number($phone) {
    $digits = preg_replace('/[^0-9]/', '', (string)$phone);
    return $digits !== '' ? $digits : null;
}

// ── Handle POST actions ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ADD — agency_create() in includes/agency_service.php
    if ($action === 'add') {
        $res = agency_create($db, ['nome' => $_POST['nome'] ?? '', 'short_name' => $_POST['short_name'] ?? '',
                                   'type' => $_POST['type'] ?? 'savannah', 'address' => $_POST['address'] ?? '',
                                   'email' => $_POST['email'] ?? '']);
        if ($res['ok']) $success = 'Agency "' . $res['agency']['nome'] . '" added.';
        else            $errors[] = $res['error'];
    }

    // EDIT — agency_update() in includes/agency_service.php
    if ($action === 'edit') {
        $res = agency_update($db, (int)$_POST['id'], ['nome' => $_POST['nome'] ?? '', 'short_name' => $_POST['short_name'] ?? '',
                                                      'type' => $_POST['type'] ?? 'savannah', 'attiva' => isset($_POST['attiva']) ? 1 : 0,
                                                      'address' => $_POST['address'] ?? '', 'email' => $_POST['email'] ?? '',
                                                      'price_level' => $_POST['price_level'] ?? 'sto', 'custom_markup' => $_POST['custom_markup'] ?? null]);
        if ($res['ok']) $success = 'Agency updated.';
        else            $errors[] = $res['error'];
        // The agency's own T&C for its programmes (admin; "" = default STANDARD AGENTS) — iti_terms_set_agency().
        if ($res['ok'] && $commEdit && array_key_exists('iti_terms_id', $_POST)) {
            $tRes = iti_terms_set_agency($db, (int)$_POST['id'], (int)$_POST['iti_terms_id'] ?: null);
            if (!$tRes['ok']) $errors[] = $tRes['error'];
            elseif ($tRes['changes']) $success .= ' Programs T&C: ' . ($tRes['iti_terms']['name'] ?? 'default by variant (STANDARD AGENTS)') . '.';
        }
        // The agency sends its own travel information: no automatic pre-departure mail (predeparture_service.php).
        if ($res['ok'] && array_key_exists('predep_form', $_POST)) {
            $pRes = predep_agency_set($db, (int)$_POST['id'], isset($_POST['predep_auto_off']));
            if ($pRes['changes']) $success .= $pRes['changes']['predep_auto_off']['to'] ? ' Automatic travel info: off.' : ' Automatic travel info: on.';
        }
    }

    // DELETE[cite: 2]
    if ($action === 'delete') {
        $id = (int)$_POST['id'];
        $db->prepare('DELETE FROM agencies WHERE id=?')->execute([$id]);
        $db->prepare('DELETE FROM agency_contacts WHERE agency_id=?')->execute([$id]);
        $success = "Agency deleted.";
    }

    // CONTACT ADD / EDIT — agency_contact_save() in includes/agency_service.php
    if ($action === 'contact_add' || $action === 'contact_edit') {
        $res = agency_contact_save($db, (int)($_POST['agency_id'] ?? 0),
                                   $action === 'contact_edit' ? (int)($_POST['contact_id'] ?? 0) : 0,
                                   ['name' => $_POST['c_name'] ?? '', 'role' => $_POST['c_role'] ?? '', 'email' => $_POST['c_email'] ?? '',
                                    'phone' => $_POST['c_phone'] ?? '', 'notes' => $_POST['c_notes'] ?? '',
                                    'is_primary' => isset($_POST['c_primary']) ? 1 : 0]);
        if ($res['ok']) $success = $action === 'contact_add' ? 'Contact added.' : 'Contact updated.';
        else            $errors[] = $res['error'];
        // New contact: its commercial referrer (admin; default = agency default) — commission_service.php.
        if ($res['ok'] && $action === 'contact_add' && $commEdit && ($_POST['ref_preset'] ?? 'default') !== 'default') {
            [$split, $err] = comm_split_from_form($db, (string)$_POST['ref_preset'], (array)($_POST['ref_rate'] ?? []));
            if ($err) $errors[] = 'Contact added, referrer not set: ' . $err;
            else {
                $cr = comm_contact_set($db, (int)$res['contact']['id'], $split, (string)($_POST['ref_from'] ?? ''), (string)($_POST['ref_note'] ?? ''));
                if (!$cr['ok']) $errors[] = $cr['error'];
                elseif ($cr['warnings']) $success .= ' ⚠ ' . implode(' ', $cr['warnings']);
            }
        }
    }

    // CONTACT REFERRER (commercial referrer of one consultant) — admin only, logged in agency_contact_referrer_log
    if ($action === 'contact_referrer') {
        if (!$commEdit) $errors[] = 'Only an admin can change the commercial referrer.';
        else {
            [$split, $err] = comm_split_from_form($db, (string)($_POST['ref_preset'] ?? 'default'), (array)($_POST['ref_rate'] ?? []));
            if ($err) $errors[] = $err;
            else {
                $cr = comm_contact_set($db, (int)($_POST['contact_id'] ?? 0), $split, (string)($_POST['ref_from'] ?? ''), (string)($_POST['ref_note'] ?? ''));
                if (!$cr['ok']) $errors[] = $cr['error'];
                else $success = ($cr['changes'] ? 'Referrer saved: ' . $cr['contact']['referrer_label'] . '.' : 'Referrer unchanged.')
                              . ($cr['warnings'] ? ' ⚠ ' . implode(' ', $cr['warnings']) : '');
            }
        }
    }

    // AGENCY DEFAULT REFERRER — admin only
    if ($action === 'agency_referrer') {
        if (!$commEdit) $errors[] = 'Only an admin can change the commercial referrer.';
        else {
            [$split, $err] = comm_split_from_form($db, (string)($_POST['ref_preset'] ?? 'default'), (array)($_POST['ref_rate'] ?? []));
            if ($err) $errors[] = $err;
            else {
                $ar = comm_agency_set($db, (int)($_POST['agency_id'] ?? 0), $split);
                if (!$ar['ok']) $errors[] = $ar['error'];
                else $success = 'Agency default referrer: ' . $ar['referrer_split']['label'] . '.' . ($ar['warnings'] ? ' ⚠ ' . implode(' ', $ar['warnings']) : '');
            }
        }
    }

    // CONTACT DELETE
    if ($action === 'contact_delete') {
        $res = agency_contact_delete($db, (int)($_POST['contact_id'] ?? 0));
        if ($res['ok']) $success = 'Contact deleted.';
        else            $errors[] = $res['error'];
    }

    if (!$errors) {
        header('Location: agencies.php' . ($success ? '?msg=' . urlencode($success) : ''));
        exit;
    }
}

$msg = trim($_GET['msg'] ?? '');

// ── Load agencies ─────────────────────────────────────────────────
$search = trim($_GET['q'] ?? '');
$showInactive = isset($_GET['inactive']);
$where  = $showInactive ? '1=1' : 'attiva = 1';
$params = [];
if ($search !== '') {
    $where  .= ' AND (nome LIKE ? OR short_name LIKE ?)';
    $params[] = "%$search%";
    $params[] = "%$search%";
}
$agencies = $db->prepare("SELECT * FROM agencies WHERE $where ORDER BY nome ASC");
$agencies->execute($params);
$agencies = $agencies->fetchAll();

// ── Load contacts, grouped by agency ──────────────────────────────
$contactsByAgency = [];
$agencyIds = array_column($agencies, 'id');
if ($agencyIds) {
    try {
        $in = implode(',', array_fill(0, count($agencyIds), '?'));
        $cstmt = $db->prepare("SELECT * FROM agency_contacts WHERE agency_id IN ($in) ORDER BY is_primary DESC, name ASC");
        $cstmt->execute($agencyIds);
        foreach ($cstmt->fetchAll() as $c) {
            $contactsByAgency[$c['agency_id']][] = $c;
        }
    } catch (PDOException $e) {
        // agency_contacts table not migrated yet — degrade gracefully.
    }
}

// ── Commercial referrers (commission_service.php) ─────────────────
$commPresets = $commView ? comm_presets($db) : [];
$commRefs    = $commView ? comm_referrers($db, false) : [];
$histId      = $commView ? (int)($_GET['history'] ?? 0) : 0;
$history     = $histId ? comm_referrer_history($db, $histId) : [];
$histName    = '';
foreach ($agencies as $ag) if ((int)$ag['id'] === $histId) $histName = $ag['nome'];
$fmtRate = function ($r) { return rtrim(rtrim(number_format((float)$r, 2, '.', ''), '0'), '.'); };
/** Selector preset + custom rates (+ from / note for contacts). $split null = agency default. */
$refFields = function (string $uid, ?array $split, bool $isAgency, ?string $from = null, ?string $note = null) use ($db, $commPresets, $commRefs, $fmtRate) {
    $cur = comm_preset_of($db, $split);
    $h = '<select name="ref_preset" onchange="refPreset(this)" style="font-size:.78rem;padding:3px 5px;">';
    foreach ($commPresets as $k => $p) {
        $lab = $k === 'default' ? ($isAgency ? 'From agency type' : 'Agency default') : $p['label'];
        $h .= '<option value="' . h($k) . '"' . ($k === $cur ? ' selected' : '') . '>' . h($lab) . '</option>';
    }
    $h .= '</select><span class="ref-custom" style="' . ($cur === 'custom' ? '' : 'display:none') . '">';
    foreach ($commRefs as $rf) {
        $v = '';
        foreach ((array)$split as $e) if ($e['referrer_id'] === $rf['id']) $v = $fmtRate($e['rate']);
        $h .= ' <label style="font-size:.74rem;white-space:nowrap">' . h($rf['name']) . ' <input type="number" name="ref_rate[' . (int)$rf['id'] . ']" value="' . h($v)
            . '" step="0.5" min="0" max="30" style="width:52px;padding:2px 4px;font-size:.78rem"> %</label>';
    }
    $h .= '</span>';
    if (!$isAgency) {
        $h .= ' <label style="font-size:.74rem;white-space:nowrap" title="Date the referrer applies from (empty = today when it changes)">from <input type="date" name="ref_from" value="' . h((string)$from)
            . '" style="font-size:.76rem;padding:2px 4px"></label>'
            . ' <input type="text" name="ref_note" value="' . h((string)$note) . '" placeholder="Referrer note" style="width:150px;padding:3px 6px;font-size:.76rem;border:1.5px solid var(--grey-lt);border-radius:5px">';
    }
    return $h;
};

include 'includes/header.php';
?>

<div class="page-header">
  <div style="display:flex;align-items:center;gap:12px;">
    <a href="<?= defined('BASE_URL') ? BASE_URL.'/hub.php' : '../../hub.php' ?>" class="btn btn-outline btn-sm" style="font-size:.72rem;">&#8592; Hub</a>
    <div>
      <h2>Agencies</h2>
      <div class="sub"><?= count($agencies) ?> agenc<?= count($agencies)!==1?'ies':'y' ?></div>
    </div>
  </div>
</div>

<?php if ($msg): ?>
  <div class="flash flash-success"><?= h($msg) ?></div>
<?php endif; ?>
<?php if ($errors): ?>
  <div class="flash flash-error"><?= implode('<br>', array_map('h', $errors)) ?></div>
<?php endif; ?>

<?php if ($histId): ?>
<div class="form-card" style="margin-bottom:20px;">
  <div class="form-section-title" style="margin-top:0">Commercial referrer history — <?= h($histName ?: ('agency ' . $histId)) ?>
    <a href="agencies.php<?= $search !== '' ? '?q=' . urlencode($search) : '' ?>" style="font-size:.75rem;font-weight:400;margin-left:8px;">close</a></div>
  <?php if (!$history): ?>
    <div style="font-size:.82rem;color:var(--grey-mid)">No change recorded yet.</div>
  <?php else: ?>
  <table style="font-size:.8rem">
    <thead><tr><th>When</th><th>Who</th><th>Contact</th><th>From</th><th>To</th><th>Applies from</th><th>Note</th></tr></thead>
    <tbody>
    <?php foreach ($history as $hl): ?>
      <tr><td style="white-space:nowrap"><?= h(substr($hl['at'], 0, 16)) ?></td><td><?= h((string)$hl['actor']) ?></td><td><?= h($hl['contact']) ?></td>
          <td><?= h($hl['from']) ?></td><td><strong><?= h($hl['to']) ?></strong></td><td><?= h((string)$hl['to_date']) ?></td><td><?= h((string)$hl['note']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- ADD FORM -->
<div class="form-card" style="margin-bottom:24px;">
  <form method="POST">
    <input type="hidden" name="action" value="add">
    <div class="form-section-title" style="margin-top:0">Add Agency</div>
    
    <div class="form-grid" style="grid-template-columns:1fr 1fr 1fr 1fr auto;align-items:end;gap:12px;">
      <div class="form-group" style="margin:0">
        <label>Agency Name *</label>
        <input type="text" name="nome" placeholder="e.g. BTG" required>
      </div>
      <div class="form-group" style="margin:0">
        <label>Short Name <span style="font-weight:400;color:var(--grey-mid)">(suffix will be added)</span></label>
        <input type="text" name="short_name" placeholder="e.g. BTG">
      </div>
      <div class="form-group" style="margin:0">
        <label>Address</label>
        <textarea name="address" placeholder="e.g. Via Roma 1, Milan" rows="5" style="width:100%;padding:7px 10px;border:1.5px solid var(--grey-lt);border-radius:6px;font-size:.85rem;font-family:inherit;resize:vertical;"></textarea>
      </div>
      <div class="form-group" style="margin:0">
        <label>Email <span style="font-weight:400;color:var(--grey-mid)">(comma-separated)</span></label>
        <textarea name="email" placeholder="e.g. info@agency.com, booking@agency.com" rows="5" style="width:100%;padding:7px 10px;border:1.5px solid var(--grey-lt);border-radius:6px;font-size:.85rem;font-family:inherit;resize:vertical;"></textarea>
      </div>
      <button type="submit" class="btn btn-red" style="height:38px;white-space:nowrap;">+ Add</button>
    </div>

    <!-- RADIO BUTTONS[cite: 2] -->
    <div style="margin-top:15px; display:flex; gap:20px; align-items:center;">
      <span style="font-size:.85rem; font-weight:600; color:var(--grey-dark);">Add suffix:</span>
      <label style="font-size:.85rem; cursor:pointer; display:flex; align-items:center; gap:5px;"><input type="radio" name="type" value="savannah" checked> Savannah (none)</label>
      <label style="font-size:.85rem; cursor:pointer; display:flex; align-items:center; gap:5px;"><input type="radio" name="type" value="promoservice"> Promoservice (-PS)</label>
      <label style="font-size:.85rem; cursor:pointer; display:flex; align-items:center; gap:5px;"><input type="radio" name="type" value="lamprati"> Lamprati (-LAM)</label>
      <label style="font-size:.85rem; cursor:pointer; display:flex; align-items:center; gap:5px;"><input type="radio" name="type" value="elena"> Elena (-ELE)</label>
    </div>
  </form>
</div>

<!-- SEARCH + FILTER[cite: 2] -->
<form method="GET" style="display:flex;gap:10px;align-items:center;margin-bottom:16px;">
  <input type="text" name="q" value="<?= h($search) ?>" placeholder="Search agencies..." style="width:260px;padding:7px 10px;border:1.5px solid var(--grey-lt);border-radius:6px;font-size:.85rem;">
  <label style="display:flex;align-items:center;gap:6px;font-size:.82rem;color:var(--grey-mid);cursor:pointer;">
    <input type="checkbox" name="inactive" <?= $showInactive?'checked':'' ?> onchange="this.form.submit()">
    Show inactive
  </label>
  <button type="submit" class="btn btn-outline btn-sm">Search</button>
  <?php if ($search): ?>
    <a href="agencies.php" class="btn btn-outline btn-sm">✕ Clear</a>
  <?php endif; ?>
</form>

<!-- TABLE -->
<div class="table-wrap">
  <table>
    <thead>
      <tr>
        <th>Agency Name</th>
        <th>Short Name</th>
        <th>Email</th>
        <th>Contacts</th>
        <th title="Markup the quotes to this agency use (RACK 25 %, STO 18 %, STOSPEC 14 %)">Price level</th>
        <th style="text-align:center">Active</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($agencies as $ag): ?>
      <tr id="row-<?= $ag['id'] ?>">
        <td class="view-<?= $ag['id'] ?>" style="font-weight:600"><?= h($ag['nome']) ?></td>
        <td class="view-<?= $ag['id'] ?>" style="font-size:.8rem;color:var(--grey-mid)"><?= h($ag['short_name'] ?? '—') ?></td>
        <td class="view-<?= $ag['id'] ?>" style="font-size:.8rem;color:var(--grey-mid)"><?= h($ag['email'] ?? '') ?: '—' ?></td>
        <td class="view-<?= $ag['id'] ?>" style="font-size:.8rem;">
          <?php $cs = $contactsByAgency[$ag['id']] ?? []; ?>
          <?php if (!$cs): ?>
            <span style="color:var(--grey-mid)">—</span>
          <?php else: foreach ($cs as $c): $wa = wa_number($c['phone']); ?>
            <div style="margin-bottom:4px;line-height:1.35;">
              <span style="font-weight:600;"><?= h($c['name']) ?></span>
              <?php if ($c['is_primary']): ?><span title="Primary contact" style="color:#C9A227;">&#9733;</span><?php endif; ?>
              <?php if (!empty($c['role'])): ?><span style="color:var(--grey-mid);"> &middot; <?= h($c['role']) ?></span><?php endif; ?>
              <?php if ($wa): ?>
                <a href="https://wa.me/<?= h($wa) ?>" target="_blank" rel="noopener" title="WhatsApp <?= h($c['phone']) ?>" style="color:#1A6B3A;text-decoration:none;margin-left:6px;white-space:nowrap;">&#128172; <?= h($c['phone']) ?></a>
              <?php elseif (!empty($c['phone'])): ?>
                <span style="color:var(--grey-mid);margin-left:6px;"><?= h($c['phone']) ?></span>
              <?php endif; ?>
              <?php if (!empty($c['email'])): ?>
                <a href="mailto:<?= h($c['email']) ?>" title="<?= h($c['email']) ?>" style="color:var(--grey-mid);margin-left:6px;text-decoration:none;">&#9993;</a>
              <?php endif; ?>
              <?php if (!empty($c['notes'])): ?>
                <span style="color:var(--grey-mid);display:block;font-size:.74rem;"><?= h($c['notes']) ?></span>
              <?php endif; ?>
              <?php if ($commView && ($cSplit = comm_split_parse($c['referrer_split_json'] ?? null)) !== null): ?>
                <span title="Commercial referrer of this consultant<?= !empty($c['referrer_from']) ? ' since ' . h($c['referrer_from']) : '' ?>" style="display:inline-block;font-size:.7rem;background:#E3EEFB;color:#1F5FA8;border-radius:8px;padding:0 6px;"><?= h(comm_split_label($db, $cSplit)) ?></span>
              <?php endif; ?>
            </div>
          <?php endforeach; endif; ?>
        </td>
        <?php $agLvl = array_key_exists((string)($ag['price_level'] ?? ''), PRICE_LEVELS) ? $ag['price_level'] : 'sto';
              $agMk  = $agLvl === 'custom' && ($ag['custom_markup'] ?? null) !== null ? (float)$ag['custom_markup'] : null; ?>
        <td class="view-<?= $ag['id'] ?>" style="font-size:.8rem;white-space:nowrap;<?= $agLvl !== 'sto' ? 'font-weight:600;' : 'color:var(--grey-mid);' ?>"><?= h(price_level_label($agLvl, $agMk)) ?>
          <?php if (!empty($ag['iti_terms_id'])): ?><div title="Terms &amp; Conditions of this agency's ITI programs" style="font-size:.7rem;font-weight:400;color:#1F5FA8;">T&amp;C: <?= h($termsStd[(int)$ag['iti_terms_id']] ?? ('#' . (int)$ag['iti_terms_id'] . ' inactive')) ?></div><?php endif; ?>
          <?php if (!empty($ag['predep_auto_off'])): ?><div title="The agency sends its own travel information to its clients: no automatic pre-departure mail" style="font-size:.7rem;font-weight:400;color:#8A6A12;">No auto travel info</div><?php endif; ?></td>
        <td class="view-<?= $ag['id'] ?>" style="text-align:center">
          <?= $ag['attiva'] ? '<span style="color:#1A6B3A">✓</span>' : '<span style="color:#C0211B">✗</span>' ?>
        </td>

        <td class="edit-<?= $ag['id'] ?>" style="display:none" colspan="6">
          <?php $agType = $ag['type'] ?? 'savannah'; ?>
          <form method="POST" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="id" value="<?= $ag['id'] ?>">
            <input type="text" name="nome" value="<?= h($ag['nome']) ?>" required style="width:160px;padding:5px 8px;border:1.5px solid var(--grey-lt);border-radius:5px;font-size:.85rem;">
            <input type="text" name="short_name" value="<?= h($ag['short_name'] ?? '') ?>" style="width:120px;padding:5px 8px;border:1.5px solid var(--grey-lt);border-radius:5px;font-size:.85rem;" placeholder="Short name">
            <textarea name="address" rows="5" style="width:260px;padding:5px 8px;border:1.5px solid var(--grey-lt);border-radius:5px;font-size:.85rem;font-family:inherit;resize:vertical;" placeholder="Address"><?= h($ag['address'] ?? '') ?></textarea>
            <textarea name="email" rows="5" style="width:240px;padding:5px 8px;border:1.5px solid var(--grey-lt);border-radius:5px;font-size:.85rem;font-family:inherit;resize:vertical;" placeholder="Email (comma-separated)"><?= h($ag['email'] ?? '') ?></textarea>
            <label style="display:flex;align-items:center;gap:4px;font-size:.82rem;cursor:pointer;white-space:nowrap;"><input type="radio" name="type" value="savannah" <?= $agType==='savannah'?'checked':'' ?>> Savannah</label>
            <label style="display:flex;align-items:center;gap:4px;font-size:.82rem;cursor:pointer;white-space:nowrap;"><input type="radio" name="type" value="promoservice" <?= $agType==='promoservice'?'checked':'' ?>> Promo (-PS)</label>
            <label style="display:flex;align-items:center;gap:4px;font-size:.82rem;cursor:pointer;white-space:nowrap;"><input type="radio" name="type" value="lamprati" <?= $agType==='lamprati'?'checked':'' ?>> Lamprati (-LAM)</label>
            <label style="display:flex;align-items:center;gap:4px;font-size:.82rem;cursor:pointer;white-space:nowrap;"><input type="radio" name="type" value="elena" <?= $agType==='elena'?'checked':'' ?>> Elena (-ELE)</label>
            <label style="display:flex;align-items:center;gap:4px;font-size:.82rem;white-space:nowrap;" title="Markup of the quotes to this agency">
              Price level
              <select name="price_level" onchange="this.parentNode.querySelector('.mk').style.display = this.value === 'custom' ? '' : 'none'" style="font-size:.82rem;padding:3px 5px;">
                <?php foreach (['rack' => 'RACK 25 %', 'sto' => 'STO 18 %', 'stospec' => 'STOSPEC 14 %', 'custom' => 'Custom'] as $k => $lab): ?>
                  <option value="<?= $k ?>" <?= $agLvl === $k ? 'selected' : '' ?>><?= h($lab) ?></option>
                <?php endforeach; ?>
              </select>
              <span class="mk" style="<?= $agLvl === 'custom' ? '' : 'display:none' ?>">
                <input type="number" name="custom_markup" min="12" max="40" step="0.5" value="<?= $agMk !== null ? h(rtrim(rtrim(number_format($agMk * 100, 1, '.', ''), '0'), '.')) : '' ?>" style="width:60px;padding:3px 5px;" title="Never below 12 %"> %
              </span>
            </label>
            <?php if ($termsOk && $commEdit): $agT = (int)($ag['iti_terms_id'] ?? 0); ?>
            <label style="display:flex;align-items:center;gap:4px;font-size:.82rem;white-space:nowrap;" title="Terms &amp; Conditions printed on this agency's ITI programs (deposit, penalties). Default = STANDARD AGENTS.">
              Programs T&amp;C
              <select name="iti_terms_id" style="font-size:.82rem;padding:3px 5px;">
                <option value="">Default (STANDARD AGENTS)</option>
                <?php foreach ($termsStd as $tid => $tname): ?>
                  <option value="<?= $tid ?>" <?= $agT === $tid ? 'selected' : '' ?>><?= h($tname) ?></option>
                <?php endforeach; ?>
                <?php if ($agT && !isset($termsStd[$agT])): ?><option value="<?= $agT ?>" selected>#<?= $agT ?> (inactive)</option><?php endif; ?>
              </select>
            </label>
            <?php endif; ?>
            <input type="hidden" name="predep_form" value="1">
            <label style="display:flex;align-items:center;gap:4px;font-size:.82rem;white-space:nowrap;cursor:pointer;" title="The agency sends its own travel information to its clients: the Hub does not send the pre-departure mail (Jambo, visa, NIC / ZIC, Ebola form) automatically 30 days before arrival">
              <input type="checkbox" name="predep_auto_off" <?= !empty($ag['predep_auto_off']) ? 'checked' : '' ?>> No auto travel info
            </label>
            <label style="display:flex;align-items:center;gap:4px;font-size:.82rem;white-space:nowrap;">
              <input type="checkbox" name="attiva" <?= $ag['attiva']?'checked':'' ?>> Active
            </label>
            <button type="submit" class="btn btn-red btn-sm">Save</button>
            <button type="button" class="btn btn-outline btn-sm" onclick="toggleEdit(<?= $ag['id'] ?>, false)">Cancel</button>
          </form>
        </td>

        <td class="actions-<?= $ag['id'] ?>">
          <div style="display:flex; gap:8px;">
            <button class="btn btn-outline btn-sm" onclick="toggleEdit(<?= $ag['id'] ?>, true)">Edit</button>
            <button type="button" class="btn btn-outline btn-sm" onclick="toggleContacts(<?= $ag['id'] ?>)">Contacts</button>
            <form method="POST" style="display:inline" onsubmit="return confirm('Delete agency?')">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= $ag['id'] ?>">
              <button type="submit" class="btn btn-outline btn-sm" style="color:#C0211B; border-color:#C0211B;">Delete</button>
            </form>
          </div>
        </td>
      </tr>

      <!-- CONTACTS MANAGEMENT ROW (separate from the agency edit form) -->
      <tr class="contacts-<?= $ag['id'] ?>" style="display:none">
        <td colspan="7" style="background:var(--grey-bg,#f7f7f7);padding:14px 16px;">
          <div style="font-weight:600;font-size:.82rem;margin-bottom:10px;">Contacts &mdash; <?= h($ag['nome']) ?></div>

          <?php $cs = $contactsByAgency[$ag['id']] ?? [];
                $cBook = ($commView && $cs) ? comm_contact_bookings($db, (int)$ag['id']) : [];
                [$agSplit, $agSrc] = $commView ? comm_agency_default($db, $ag) : [[], 'type']; ?>
          <?php if ($commView): ?>
            <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:10px;padding:6px 8px;background:#fff;border:1px solid var(--grey-lt);border-radius:6px;font-size:.8rem;">
              <strong>Referente commerciale (agency default):</strong>
              <span class="badge" style="background:#E3EEFB;color:#1F5FA8"><?= h(comm_split_label($db, $agSplit)) ?></span>
              <?php if ($agSrc === 'type'): ?><span style="color:var(--grey-mid)">(from type <?= h($ag['type'] ?? 'savannah') ?>)</span><?php endif; ?>
              <?php if ($w = comm_agency_type_warning($db, $ag, $agSplit)): ?><span style="color:#B45309">⚠ <?= h($w) ?></span><?php endif; ?>
              <?php if ($commEdit): ?>
                <form method="POST" style="display:inline-flex;gap:6px;align-items:center;flex-wrap:wrap;margin-left:8px;">
                  <input type="hidden" name="action" value="agency_referrer">
                  <input type="hidden" name="agency_id" value="<?= $ag['id'] ?>">
                  <?= $refFields('ag' . $ag['id'], comm_split_parse($ag['referrer_split_json'] ?? null), true) ?>
                  <button type="submit" class="btn btn-outline btn-sm">Save</button>
                </form>
              <?php endif; ?>
              <a href="agencies.php?q=<?= urlencode($ag['nome']) ?>&amp;history=<?= $ag['id'] ?>" style="margin-left:auto;font-size:.75rem;">History</a>
            </div>
          <?php endif; ?>
          <?php foreach ($cs as $c): ?>
            <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:<?= $commView ? '2' : '8' ?>px;">
              <form method="POST" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                <input type="hidden" name="action" value="contact_edit">
                <input type="hidden" name="agency_id" value="<?= $ag['id'] ?>">
                <input type="hidden" name="contact_id" value="<?= $c['id'] ?>">
                <input type="text" name="c_name"  value="<?= h($c['name']) ?>"  required placeholder="Name"  style="width:150px;padding:5px 8px;border:1.5px solid var(--grey-lt);border-radius:5px;font-size:.82rem;">
                <input type="text" name="c_role"  value="<?= h($c['role'] ?? '') ?>"  placeholder="Role"  style="width:120px;padding:5px 8px;border:1.5px solid var(--grey-lt);border-radius:5px;font-size:.82rem;">
                <input type="text" name="c_phone" value="<?= h($c['phone'] ?? '') ?>" placeholder="Phone (e.g. +39…)" style="width:150px;padding:5px 8px;border:1.5px solid var(--grey-lt);border-radius:5px;font-size:.82rem;">
                <input type="email" name="c_email" value="<?= h($c['email'] ?? '') ?>" placeholder="Email" style="width:180px;padding:5px 8px;border:1.5px solid var(--grey-lt);border-radius:5px;font-size:.82rem;">
                <input type="text" name="c_notes" value="<?= h($c['notes'] ?? '') ?>" placeholder="Notes" style="width:180px;padding:5px 8px;border:1.5px solid var(--grey-lt);border-radius:5px;font-size:.82rem;">
                <label style="display:flex;align-items:center;gap:4px;font-size:.78rem;white-space:nowrap;"><input type="checkbox" name="c_primary" <?= $c['is_primary']?'checked':'' ?>> Primary</label>
                <button type="submit" class="btn btn-outline btn-sm">Save</button>
              </form>
              <form method="POST" style="display:inline" onsubmit="return confirm('Delete contact?')">
                <input type="hidden" name="action" value="contact_delete">
                <input type="hidden" name="contact_id" value="<?= $c['id'] ?>">
                <button type="submit" class="btn btn-outline btn-sm" style="color:#C0211B;border-color:#C0211B;">Delete</button>
              </form>
            </div>
            <?php if ($commView):
              $cSplit = comm_split_parse($c['referrer_split_json'] ?? null);
              $bk = $cBook[(int)$c['id']] ?? ['count' => 0, 'first' => null, 'before_cutoff' => 0]; ?>
            <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin:0 0 10px 12px;font-size:.78rem;color:var(--grey-dark);">
              <span>↳ Referente: <strong><?= h($cSplit === null ? 'agency default (' . comm_split_label($db, $agSplit) . ')' : comm_split_label($db, $cSplit)) ?></strong><?= $cSplit !== null && !empty($c['referrer_from']) ? ' since ' . h(date('d M Y', strtotime($c['referrer_from']))) : '' ?></span>
              <span style="color:var(--grey-mid)" title="Confirmed bookings of this consultant (by contact on the request, else by its email)">· <?= (int)$bk['count'] ?> booking<?= $bk['count'] == 1 ? '' : 's' ?><?= $bk['first'] ? ' since ' . h(date('M Y', strtotime($bk['first']))) : '' ?><?= $bk['count'] && !$bk['before_cutoff'] ? ' · new since ' . h(date('d M Y', strtotime(COMM_NEW_CONSULTANT_CUTOFF))) : '' ?></span>
              <?php if ($commEdit): ?>
                <form method="POST" style="display:inline-flex;gap:6px;align-items:center;flex-wrap:wrap;">
                  <input type="hidden" name="action" value="contact_referrer">
                  <input type="hidden" name="contact_id" value="<?= $c['id'] ?>">
                  <?= $refFields('c' . $c['id'], $cSplit, false, $c['referrer_from'] ?? null, $c['referrer_note'] ?? null) ?>
                  <button type="submit" class="btn btn-outline btn-sm">Save referrer</button>
                </form>
              <?php elseif (!empty($c['referrer_note'])): ?>
                <span style="color:var(--grey-mid)">· <?= h($c['referrer_note']) ?></span>
              <?php endif; ?>
            </div>
            <?php endif; ?>
          <?php endforeach; ?>

          <!-- ADD CONTACT -->
          <form method="POST" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-top:6px;border-top:1px dashed var(--grey-lt);padding-top:10px;">
            <input type="hidden" name="action" value="contact_add">
            <input type="hidden" name="agency_id" value="<?= $ag['id'] ?>">
            <input type="text" name="c_name"  required placeholder="Name"  style="width:150px;padding:5px 8px;border:1.5px solid var(--grey-lt);border-radius:5px;font-size:.82rem;">
            <input type="text" name="c_role"  placeholder="Role"  style="width:120px;padding:5px 8px;border:1.5px solid var(--grey-lt);border-radius:5px;font-size:.82rem;">
            <input type="text" name="c_phone" placeholder="Phone (e.g. +39…)" style="width:150px;padding:5px 8px;border:1.5px solid var(--grey-lt);border-radius:5px;font-size:.82rem;">
            <input type="email" name="c_email" placeholder="Email" style="width:180px;padding:5px 8px;border:1.5px solid var(--grey-lt);border-radius:5px;font-size:.82rem;">
            <input type="text" name="c_notes" placeholder="Notes" style="width:180px;padding:5px 8px;border:1.5px solid var(--grey-lt);border-radius:5px;font-size:.82rem;">
            <label style="display:flex;align-items:center;gap:4px;font-size:.78rem;white-space:nowrap;"><input type="checkbox" name="c_primary"> Primary</label>
            <?php if ($commEdit): ?>
              <span style="font-size:.76rem;white-space:nowrap;<?= ($ag['type'] ?? 'savannah') !== 'savannah' ? 'font-weight:600;color:#1F5FA8' : '' ?>" title="Who brought this consultant in (commission). Agency default unless told otherwise.">Referente:</span>
              <?= $refFields('new' . $ag['id'], null, false) ?>
            <?php endif; ?>
            <button type="submit" class="btn btn-red btn-sm">+ Add contact</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<script>
function toggleEdit(id, show) {
  ['view-','edit-','actions-'].forEach(function(cls){
    var els = document.querySelectorAll('.' + cls + id);
    els.forEach(function(el){
      if (cls === 'edit-')    el.style.display = show ? 'table-cell' : 'none';
      else                   el.style.display = show ? 'none' : 'flex';
    });
  });
}

// Referrer selector: custom rates only for "Custom…".
function refPreset(sel) {
  var box = sel.parentNode.querySelector('.ref-custom');
  if (box) box.style.display = sel.value === 'custom' ? '' : 'none';
}

function toggleContacts(id) {
  document.querySelectorAll('.contacts-' + id).forEach(function(el){
    el.style.display = (el.style.display === 'none' || el.style.display === '') ? 'table-row' : 'none';
  });
}
</script>
<?php include 'includes/footer.php'; ?>
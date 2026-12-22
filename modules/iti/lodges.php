<?php
/**
 * modules/iti/lodges.php
 * CRUD Lodge
 */
require_once __DIR__ . '/../../includes/auth.php';
require_login();
require_once __DIR__ . '/includes/iti_functions.php';
require_once __DIR__ . '/includes/iti_photos.php';
require_once __DIR__ . '/includes/iti_content_service.php';   // iti_cs_lodge_schema(): hut / campsite, category optional
iti_ensure_final_schema();   // phone / email / address / emergency_phone
iti_cs_lodge_schema(db());

$db       = db();
$_cu      = current_user();
$can_edit = iti_can_edit_shared();   // shared by every program: admin only (16 Nov 2026; all staff 7 Oct – 16 Nov)

$action = $_REQUEST['action'] ?? '';
$id     = (int)($_REQUEST['id'] ?? 0);
iti_sh_guard_post('lodges.php' . ($id ? '?action=edit&id=' . $id : ''));

// ── POST ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_edit && $action === 'delete' && $id) {
    $before = iti_sh_row($db, 'lodge', $id);
    $db->prepare('UPDATE iti_lodges SET is_active=0 WHERE id=?')->execute([$id]);
    iti_sh_log_row($db, 'lodge', $id, 'update', $before, 'deactivated');
    iti_flash_set('success', 'Lodge deactivated.');
    iti_redirect('lodges.php');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_edit) {
    $before = $id ? iti_sh_row($db, 'lodge', $id) : null;
    iti_photos_schema();
    iti_loc_schema($db);
    $fields = [
        'destination_id' => (int)($_POST['destination_id'] ?? 0),
        'name'           => trim($_POST['name']      ?? ''),
        'category'       => $_POST['category']       ?? 'mid',
        'lodge_type'     => array_key_exists($_POST['lodge_type'] ?? '', ITI_LODGE_TYPES) ? $_POST['lodge_type'] : 'lodge',
        'website'        => trim($_POST['website']   ?? ''),
        'latitude'       => ($_POST['latitude']  ?? '') !== '' ? (float)$_POST['latitude']  : null,
        'longitude'      => ($_POST['longitude'] ?? '') !== '' ? (float)$_POST['longitude'] : null,
        'phone'          => trim($_POST['phone'] ?? '') ?: null,
        'email'          => trim($_POST['email'] ?? '') ?: null,
        'address'        => trim($_POST['address'] ?? '') ?: null,
        'emergency_phone'=> trim($_POST['emergency_phone'] ?? '') ?: null,
        'is_active'      => isset($_POST['is_active']) ? 1 : 0,
    ];
    foreach (ITI_LANGS as $lang) {
        $fields["description_{$lang}"] = trim($_POST["description_{$lang}"] ?? '');
    }
    // Migration camp open months ("12,1,2,3"); none ticked = by area.
    $seasonMonths = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['season_months'] ?? [])),
                                                            fn($m) => $m >= 1 && $m <= 12)));
    $seasonMonths = $seasonMonths ? implode(',', $seasonMonths) : null;
    // Room categories sold by the hotel (one per line): suggested on the program days, matched to the Calc text.
    $roomCats = iti_room_categories_text($_POST['room_categories'] ?? '');

    // Category: none only for a mountain hut / campsite (no budget / mid / luxury line for them).
    if (!array_key_exists($fields['category'], ITI_LODGE_CATEGORIES)) $fields['category'] = null;
    if ($fields['category'] === null && !in_array($fields['lodge_type'], ['hut', 'campsite'], true)) {
        iti_flash_set('error', 'Category is required (none only for a mountain hut / campsite).');
        iti_redirect('lodges.php' . ($id ? "?action=edit&id={$id}" : '?action=add'));
    }
    if ($fields['name'] === '' || !$fields['destination_id']) {
        iti_flash_set('error', 'Name and Destination are required.');
        iti_redirect('lodges.php' . ($id ? "?action=edit&id={$id}" : '?action=add'));
    }

    // Photos (first = main): kept / reordered ones + pasted links + uploads.
    $photo_errors = [];
    if ($action === 'add' || ($action === 'edit' && $id)) {
        $old = [];
        if ($action === 'edit') {
            $st = $db->prepare('SELECT photos FROM iti_lodges WHERE id = ?');
            $st->execute([$id]);
            $old = iti_photos_decode($st->fetchColumn());
        }
        $photos = iti_photos_from_post($old, 'lodges', $fields['name'], 12, $photo_errors, $photoKinds);
        $fields['photos'] = $photos ? json_encode($photos, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
    }

    if ($action === 'add') {
        $db->prepare(
            'INSERT INTO iti_lodges
             (destination_id,name,category,lodge_type,
              description_en,description_it,description_fr,description_es,description_de,
              website,latitude,longitude,phone,email,address,emergency_phone,is_active,photos)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $fields['destination_id'], $fields['name'], $fields['category'], $fields['lodge_type'],
            $fields['description_en'], $fields['description_it'], $fields['description_fr'],
            $fields['description_es'], $fields['description_de'],
            $fields['website'], $fields['latitude'], $fields['longitude'],
            $fields['phone'], $fields['email'], $fields['address'], $fields['emergency_phone'], $fields['is_active'], $fields['photos'],
        ]);
        $newLodge = (int)$db->lastInsertId();
        iti_set_season_twin($newLodge, (int)($_POST['season_twin_id'] ?? 0));
        $db->prepare('UPDATE iti_lodges SET season_months = ? WHERE id = ?')->execute([$seasonMonths, $newLodge]);
        $db->prepare('UPDATE iti_lodges SET room_categories = ? WHERE id = ?')->execute([$roomCats, $newLodge]);
        $db->prepare('UPDATE iti_lodges SET locality = ? WHERE id = ?')->execute([iti_loc_clean($_POST['locality'] ?? ''), $newLodge]);
        $db->prepare('UPDATE iti_lodges SET photo_kinds = ? WHERE id = ?')->execute([iti_photo_kinds_json($photoKinds), $newLodge]);
        iti_sh_log_row($db, 'lodge', $newLodge, 'create', null);
        iti_flash_set($photo_errors ? 'error' : 'success', '"' . $fields['name'] . '" created.' . ($photo_errors ? ' Photos: ' . implode(' ', $photo_errors) : ''));
        iti_redirect('lodges.php');

    } elseif ($action === 'edit' && $id) {
        $db->prepare(
            'UPDATE iti_lodges SET
             destination_id=?,name=?,category=?,lodge_type=?,
             description_en=?,description_it=?,description_fr=?,description_es=?,description_de=?,
             website=?,latitude=?,longitude=?,phone=?,email=?,address=?,emergency_phone=?,is_active=?,photos=? WHERE id=?'
        )->execute([
            $fields['destination_id'], $fields['name'], $fields['category'], $fields['lodge_type'],
            $fields['description_en'], $fields['description_it'], $fields['description_fr'],
            $fields['description_es'], $fields['description_de'],
            $fields['website'], $fields['latitude'], $fields['longitude'],
            $fields['phone'], $fields['email'], $fields['address'], $fields['emergency_phone'], $fields['is_active'], $fields['photos'], $id,
        ]);
        iti_set_season_twin($id, (int)($_POST['season_twin_id'] ?? 0));
        $db->prepare('UPDATE iti_lodges SET season_months = ? WHERE id = ?')->execute([$seasonMonths, $id]);
        $db->prepare('UPDATE iti_lodges SET room_categories = ? WHERE id = ?')->execute([$roomCats, $id]);
        $db->prepare('UPDATE iti_lodges SET locality = ? WHERE id = ?')->execute([iti_loc_clean($_POST['locality'] ?? ''), $id]);
        $db->prepare('UPDATE iti_lodges SET photo_kinds = ? WHERE id = ?')->execute([iti_photo_kinds_json($photoKinds), $id]);
        iti_sh_log_row($db, 'lodge', $id, 'update', $before);
        if ($photo_errors) {
            iti_flash_set('error', 'Lodge saved, but some photos were not: ' . implode(' ', $photo_errors));
            iti_redirect("lodges.php?action=edit&id={$id}");
        }
        iti_flash_set('success', 'Lodge updated.');
        iti_redirect('lodges.php');
    }
}

// ── Carica row per edit ─────────────────────────────────────
$row = null;
if (in_array($action, ['edit','view']) && $id) {
    $row = iti_get_lodge($id);
    if (!$row) { iti_flash_set('error', 'Lodge not found.'); iti_redirect('lodges.php'); }
}
$lodge_aliases = null;
if ($action === 'edit' && $row) {
    try {
        $st = $db->prepare('SELECT alias, meal_basis FROM iti_lodge_aliases WHERE lodge_id = ? ORDER BY alias');
        $st->execute([$id]);
        $lodge_aliases = $st->fetchAll();
    } catch (PDOException $e) {
        $lodge_aliases = null;   // table not created yet
    }
}

// ── Lista ───────────────────────────────────────────────────
$filter_dest = (int)($_GET['destination_id'] ?? 0);
$filter_cat  = $_GET['category'] ?? '';
$filter_act  = $_GET['active']   ?? '';
$search      = trim($_GET['q']   ?? '');

$where  = ['1=1']; $params = [];
if ($search)      { $where[]='(l.name LIKE ? OR d.name_en LIKE ?)'; $params[]="%$search%"; $params[]="%$search%"; }
if ($filter_dest) { $where[]='l.destination_id=?'; $params[]=$filter_dest; }
if ($filter_cat)  { $where[]='l.category=?';       $params[]=$filter_cat; }
if ($filter_act!==''){ $where[]='l.is_active=?';   $params[]=(int)$filter_act; }

$stmt = $db->prepare(
    'SELECT l.*, d.name_en AS dest_name_en, d.region
       FROM iti_lodges l
       LEFT JOIN iti_destinations d ON d.id = l.destination_id
      WHERE '.implode(' AND ',$where).'
      ORDER BY d.sort_order, d.name_en, l.name'
);
$stmt->execute($params);
$lodges = $stmt->fetchAll();
$lodgeNames = $db->query('SELECT id, name FROM iti_lodges')->fetchAll(PDO::FETCH_KEY_PAIR);   // season twins in the list

$destinations_map = iti_destinations_map();

$page_title = 'Lodges — Itinerary Builder';
$extra_css = iti_extra_css();
include __DIR__ . '/../../includes/layout_header.php';
?>
<main>
<?php iti_nav($action==='add'?'New Lodge':($action==='edit'?'Edit Lodge':'Lodges')); ?>
<?php iti_flash_render(); ?>

<?php if ($action === 'add' || ($action === 'edit' && $row)): ?>

<div class="page-header">
  <div>
    <h2><?= $action==='add' ? 'New Lodge' : 'Edit: '.h($row['name']) ?></h2>
    <div class="sub">Master Data › Lodges</div>
  </div>
  <a href="lodges.php" class="btn btn-outline btn-sm">← Back</a>
</div>
<?= iti_sh_readonly_note('Lodge data') ?>
<?= $action === 'edit' && $can_edit ? iti_sh_usage_box(iti_sh_usage($db, 'lodge', $id), 'This lodge') : '' ?>

<div class="form-card">
<form method="POST" action="lodges.php?action=<?= h($action) ?><?= $id?"&id={$id}":'' ?>" enctype="multipart/form-data">

  <div class="form-section-title">Lodge Details</div>
  <div class="form-grid">
    <div class="form-group full">
      <label>Name <span style="color:var(--red)">*</span></label>
      <input type="text" name="name" maxlength="160" required value="<?= h($row['name'] ?? '') ?>">
    </div>
    <div class="form-group">
      <label>Destination <span style="color:var(--red)">*</span></label>
      <select name="destination_id" required>
        <?= iti_options($destinations_map, $row['destination_id'] ?? ($filter_dest ?: null), '— Select destination —') ?>
      </select>
    </div>
    <div class="form-group">
      <label>Category</label>
      <select name="category">
        <?= iti_options(ITI_LODGE_CATEGORIES, $row ? ($row['category'] ?? '') : 'mid', '— none (mountain hut / campsite)') ?>
      </select>
    </div>
    <div class="form-group">
      <label>Type</label>
      <select name="lodge_type">
        <?= iti_options(ITI_LODGE_TYPES, $row['lodge_type'] ?? 'lodge') ?>
      </select>
    </div>
    <div class="form-group">
      <label>Website</label>
      <input type="url" name="website" placeholder="https://…" value="<?= h($row['website'] ?? '') ?>">
    </div>
    <div class="form-group full">
      <label>Same camp in the other season <span style="font-weight:400;text-transform:none;color:var(--grey-mid)">migration camps: Ndutu (Dec–Mar) ↔ north Mara / Kogatende (Jun–Oct)</span></label>
      <select name="season_twin_id" style="max-width:520px;">
        <?php $twinOpts = [];
              foreach (iti_get_lodges() as $tl) { if ((int)$tl['id'] !== $id) $twinOpts[$tl['id']] = $tl['name'] . ' — ' . $tl['dest_name_en']; } ?>
        <?= iti_options($twinOpts, ($row['season_twin_id'] ?? null) ?: null, '— none (not a migration camp, or one camp that moves itself) —') ?>
      </select>
      <div style="font-size:.75rem;color:var(--grey-mid);margin-top:3px;">The program from Calc picks the camp of the right area from the night's date. Set it on one camp, the other is updated too. Migration camps are of type Mobile Camp.</div>
    </div>
    <div class="form-group full">
      <label>Open months <span style="font-weight:400;text-transform:none;color:var(--grey-mid)">migration camps — none ticked = by area: north Jun–Oct, Ndutu Dec–Mar, a camp that moves itself all but Apr, May, Nov</span></label>
      <?php $openM = array_map('intval', array_filter(explode(',', (string)($row['season_months'] ?? '')))); ?>
      <div style="display:flex;flex-wrap:wrap;gap:4px 14px;">
        <?php foreach ([1=>'Jan',2=>'Feb',3=>'Mar',4=>'Apr',5=>'May',6=>'Jun',7=>'Jul',8=>'Aug',9=>'Sep',10=>'Oct',11=>'Nov',12=>'Dec'] as $mn => $ml): ?>
          <label style="margin:0;text-transform:none;font-size:.85rem;font-weight:400;cursor:pointer;">
            <input type="checkbox" name="season_months[]" value="<?= $mn ?>" <?= in_array($mn, $openM, true) ? 'checked' : '' ?>> <?= $ml ?></label>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="form-group full">
      <label>Beach locality <span style="font-weight:400;text-transform:none;color:var(--grey-mid)">Zanzibar lodges — when a program changes lodge, this name follows in the day titles and subtitle</span></label>
      <?php $locAuto = iti_loc_of(array_diff_key($row ?: [], ['locality' => 1])); ?>
      <select name="locality" style="max-width:520px;">
        <?= iti_options(array_combine(array_keys(ITI_LOCALITIES), array_keys(ITI_LOCALITIES)), iti_loc_clean($row['locality'] ?? ''), $locAuto ? '— from the description: ' . $locAuto . ' —' : '— none —') ?>
      </select>
    </div>
    <div class="form-group full">
      <label>Room categories <span style="font-weight:400;text-transform:none;color:var(--grey-mid)">one per line, as the hotel names them — beach hotels, Meliá… leave empty if the lodge has one room type</span></label>
      <textarea name="room_categories" rows="4" style="max-width:520px;" placeholder="Garden View Room&#10;Junior Suite Sea View&#10;Beach Villa"><?= h(implode("\n", iti_room_categories_list($row['room_categories'] ?? ''))) ?></textarea>
      <div style="font-size:.75rem;color:var(--grey-mid);margin-top:3px;">Suggested in the Room category of the program days; the program from Calc matches the hotel text to them ("Melia Zanzibar Garden View" → Garden View Room). Printed as written, in every language.</div>
    </div>
  </div>

  <div class="form-section-title">Photos <span style="font-weight:400;font-size:.8rem;color:var(--grey-mid)">for the client program — lodge card and stays</span></div>
  <?php $edPhotos = iti_photos_decode($row['photos'] ?? null); ?>
  <?= iti_photo_editor($edPhotos, 12, 'The first photo is the main one (view, main area). Mark a Room and a Bathroom: the client program shows them next to the main photo, the first of each kind.', iti_photo_kinds($row['photo_kinds'] ?? null, $edPhotos)) ?>

  <div class="form-section-title">Supplier contacts <span style="font-weight:400;font-size:.8rem;color:var(--grey-mid)">for the supplier list of programs built from the Calc</span></div>
  <div class="form-grid">
    <div class="form-group">
      <label>Phone</label>
      <input type="text" name="phone" maxlength="80" placeholder="+255 …" value="<?= h($row['phone'] ?? '') ?>">
    </div>
    <div class="form-group">
      <label>Emergency phone</label>
      <input type="text" name="emergency_phone" maxlength="80" placeholder="+255 …" value="<?= h($row['emergency_phone'] ?? '') ?>">
    </div>
    <div class="form-group">
      <label>Email</label>
      <input type="email" name="email" maxlength="160" value="<?= h($row['email'] ?? '') ?>">
    </div>
    <div class="form-group">
      <label>Address</label>
      <input type="text" name="address" maxlength="255" value="<?= h($row['address'] ?? '') ?>">
    </div>
  </div>

  <?php if ($action === 'edit' && $lodge_aliases !== null): ?>
  <div class="form-section-title">Calc aliases <span style="font-weight:400;font-size:.8rem;color:var(--grey-mid)">hotel texts in the Calc Excel that mean this lodge</span></div>
  <div style="font-size:.82rem;margin-bottom:18px;">
    <?php if ($lodge_aliases): ?>
      <?php foreach ($lodge_aliases as $a): ?>
        <span class="badge" style="background:var(--off-white);color:var(--grey-dk);margin:0 4px 4px 0;"><?= h($a['alias']) ?><?= $a['meal_basis'] ? ' · ' . h($a['meal_basis']) : '' ?></span>
      <?php endforeach; ?>
    <?php else: ?>
      <span style="color:var(--grey-mid);">None yet.</span>
    <?php endif; ?>
    <a href="aliases.php?type=lodge&amp;lodge_id=<?= $id ?>" style="margin-left:6px;">Manage aliases →</a>
  </div>
  <?php endif; ?>

  <div class="form-section-title">Location <span style="font-weight:400;font-size:.8rem;color:var(--grey-mid)">for the itinerary map</span></div>
  <div class="form-grid">
    <div class="form-group full">
      <label>Paste from Google Maps</label>
      <input type="text" id="gmaps_paste" placeholder="Right-click the lodge on Google Maps, click the coordinates to copy, paste here — e.g. -2.472099, 34.546776"
             autocomplete="off">
      <div style="font-size:.72rem;color:var(--grey-mid);margin-top:4px;">Splits automatically into Latitude / Longitude below.</div>
    </div>
    <div class="form-group">
      <label>Latitude</label>
      <input type="number" name="latitude" id="lat" step="0.000001" placeholder="-2.472099" value="<?= $row['latitude'] ?? '' ?>">
    </div>
    <div class="form-group">
      <label>Longitude</label>
      <input type="number" name="longitude" id="lng" step="0.000001" placeholder="34.546776" value="<?= $row['longitude'] ?? '' ?>">
    </div>
  </div>
  <script>
  (function(){
    var paste = document.getElementById('gmaps_paste');
    if (!paste) return;
    function apply(){
      var m = paste.value.match(/(-?\d+(?:\.\d+)?)\s*[,;\s]\s*(-?\d+(?:\.\d+)?)/);
      if (m){ document.getElementById('lat').value = m[1]; document.getElementById('lng').value = m[2]; }
    }
    paste.addEventListener('input', apply);
    paste.addEventListener('paste', function(){ setTimeout(apply, 0); });
  })();
  </script>

  <div class="form-section-title">Description <span style="font-weight:400;font-size:.8rem;color:var(--grey-mid)">× 5 languages</span></div>
  <?php foreach (ITI_LANGS as $lang): ?>
  <div class="form-group" style="margin-bottom:16px;">
    <label><?= ITI_LANG_LABELS[$lang] ?></label>
    <textarea name="description_<?= $lang ?>" class="tall"><?= h($row["description_{$lang}"] ?? '') ?></textarea>
  </div>
  <?php endforeach; ?>

  <div class="form-section-title">Settings</div>
  <div class="form-group" style="flex-direction:row;align-items:center;gap:10px;">
    <input type="checkbox" name="is_active" value="1" id="is_active"
           <?= ($row['is_active'] ?? 1)?'checked':'' ?>
           style="width:16px;height:16px;accent-color:var(--red);cursor:pointer;">
    <label for="is_active" style="margin:0;text-transform:none;font-size:.85rem;cursor:pointer;">Active</label>
  </div>

  <div class="form-actions">
    <?php if ($can_edit): ?><button type="submit" class="btn btn-red"><?= $action==='add'?'+ Create Lodge':'💾 Save' ?></button><?php endif; ?>
    <a href="lodges.php" class="btn btn-outline"><?= $can_edit ? 'Cancel' : '← Back' ?></a>
    <?php if ($action==='edit' && $can_edit): ?>
    <div style="margin-left:auto;">
      <button type="submit" form="deactivate-form" class="btn btn-danger btn-sm" onclick="return confirm('Deactivate this lodge?')">Deactivate</button>
    </div>
    <?php endif; ?>
  </div>
</form>
<?php if ($action==='edit' && $can_edit): ?>
<form id="deactivate-form" method="POST" action="lodges.php?action=delete&id=<?= $id ?>"></form>
<?php endif; ?>
</div>

<?php else: ?>

<div class="page-header">
  <div>
    <h2>Lodges <?php if ($filter_dest && isset($destinations_map[$filter_dest])): ?><span style="font-size:.9rem;font-weight:400;color:var(--grey-mid)">— <?= h($destinations_map[$filter_dest]) ?></span><?php endif; ?></h2>
    <div class="sub"><?= count($lodges) ?> lodge<?= count($lodges)!==1?'s':'' ?></div>
  </div>
  <?php if ($can_edit): ?>
  <div style="display:flex;gap:8px;">
    <a href="lodges.php?action=add<?= $filter_dest?"&destination_id={$filter_dest}":'' ?>" class="btn btn-red">+ New Lodge</a>
  </div>
  <?php endif; ?>
</div>
<?= iti_sh_readonly_note('Lodge data') ?>

<form method="GET" action="lodges.php" class="filters">
  <div class="filter-search"><label>Search</label><input type="text" name="q" placeholder="Lodge or destination…" value="<?= h($search) ?>"></div>
  <div>
    <label>Destination</label>
    <select name="destination_id">
      <option value="">All destinations</option>
      <?= iti_options($destinations_map, $filter_dest ?: null) ?>
    </select>
  </div>
  <div>
    <label>Category</label>
    <select name="category">
      <option value="">All categories</option>
      <?= iti_options(ITI_LODGE_CATEGORIES, $filter_cat ?: null) ?>
    </select>
  </div>
  <div>
    <label>Status</label>
    <select name="active">
      <option value="">All</option>
      <option value="1" <?= $filter_act==='1'?'selected':'' ?>>Active</option>
      <option value="0" <?= $filter_act==='0'?'selected':'' ?>>Inactive</option>
    </select>
  </div>
  <div style="display:flex;gap:8px;align-items:flex-end;">
    <button type="submit" class="btn btn-outline btn-sm">🔍 Filter</button>
    <?php if ($search||$filter_dest||$filter_cat||$filter_act!==''): ?><a href="lodges.php" class="btn btn-outline btn-sm">✕ Clear</a><?php endif; ?>
  </div>
</form>

<div class="table-wrap">
  <table>
    <thead>
      <tr><th>Lodge</th><th>Destination</th><th>Category</th><th>Type</th><th>Status</th><th></th></tr>
    </thead>
    <tbody>
    <?php if ($lodges): ?>
      <?php foreach ($lodges as $l): ?>
      <tr>
        <td style="display:flex;gap:10px;align-items:center;">
          <?php $lph = iti_photos_decode($l['photos'] ?? null); ?>
          <div style="width:54px;height:40px;flex:none;border-radius:4px;background:#eee center/cover no-repeat<?= $lph ? ";background-image:url('" . h($lph[0]) . "')" : '' ?>" title="<?= count($lph) ?> photo<?= count($lph) !== 1 ? 's' : '' ?>"></div>
          <div>
          <div style="font-weight:600;"><?= h($l['name']) ?><?php if (!$lph): ?> <span style="font-size:.68rem;font-weight:400;color:var(--grey-mid);">· no photos</span><?php elseif (!in_array($l['lodge_type'], ['hut', 'campsite'], true) && ($noKind = array_diff(['room', 'bathroom'], iti_photo_kinds($l['photo_kinds'] ?? null, $lph)))): ?> <span style="font-size:.68rem;font-weight:400;color:var(--grey-mid);">· no <?= h(implode(' / ', $noKind)) ?> photo</span><?php endif; ?></div>
          <?php if ($l['website']): ?><div style="font-size:.7rem;"><a href="<?= h($l['website']) ?>" target="_blank" style="color:var(--blue);">🔗 website</a></div><?php endif; ?>
          </div>
        </td>
        <td>
          <div style="font-size:.83rem;"><?= h($l['dest_name_en']) ?></div>
          <?php if ($l['region']): ?><div style="font-size:.7rem;color:var(--grey-mid);"><?= h($l['region']) ?></div><?php endif; ?>
        </td>
        <td><span class="badge <?= match($l['category']){ 'budget'=>'status-inquiry','mid'=>'status-quoted','luxury'=>'status-hot','ultra_luxury'=>'status-booked',default=>'' } ?>"><?= $l['category'] === null ? '—' : (ITI_LODGE_CATEGORIES[$l['category']] ?? h($l['category'])) ?></span></td>
        <td style="font-size:.82rem;color:var(--grey-dk);"><?= ITI_LODGE_TYPES[$l['lodge_type']] ?? h($l['lodge_type']) ?>
          <?php if (!empty($l['season_twin_id']) && isset($lodgeNames[$l['season_twin_id']])): ?>
            <div style="font-size:.7rem;color:var(--grey-mid);" title="Same camp in the other season">⇄ <?= h($lodgeNames[$l['season_twin_id']]) ?></div>
          <?php endif; ?>
          <?php if (!empty($l['season_months'])): ?>
            <div style="font-size:.7rem;color:var(--grey-mid);" title="Open months">open: <?= h(implode(' ', array_map(fn($m) => date('M', mktime(0, 0, 0, (int)$m, 1)), explode(',', $l['season_months'])))) ?></div>
          <?php endif; ?>
          <?php if ($_rc = iti_room_categories_list($l['room_categories'] ?? '')): ?>
            <div style="font-size:.7rem;color:var(--grey-mid);" title="<?= h(implode("\n", $_rc)) ?>">rooms: <?= count($_rc) ?> categor<?= count($_rc) === 1 ? 'y' : 'ies' ?></div>
          <?php endif; ?></td>
        <td><span class="badge <?= $l['is_active']?'status-booked':'status-cancelled' ?>"><?= $l['is_active']?'Active':'Inactive' ?></span></td>
        <td>
          <a href="lodges.php?action=edit&id=<?= $l['id'] ?>" class="btn btn-outline btn-sm"><?= $can_edit ? 'Edit' : 'View' ?></a>
        </td>
      </tr>
      <?php endforeach; ?>
    <?php else: ?>
      <tr><td colspan="6"><div class="empty-state"><div class="icon">🏕️</div><p>No lodges found<?= ($search||$filter_dest||$filter_cat||$filter_act!=='')?' for the selected filters.':' yet.' ?></p><?php if($can_edit): ?><p style="margin-top:12px;"><a href="lodges.php?action=add" class="btn btn-red btn-sm">+ Add first lodge</a></p><?php endif; ?></div></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
</main>
<?php include __DIR__ . '/../../includes/layout_footer.php'; ?>

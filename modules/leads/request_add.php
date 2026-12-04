<?php
require_once 'config.php';
require_once 'dropbox_helper.php';
require_once 'notifications.php';
require_once 'includes/booking_service.php';
$pageTitle = 'New Request';
$db = db();

$isRestricted = isLeadsRestricted();   // true = staff, false = admin/manager

$agents   = $db->query("SELECT * FROM agents WHERE active=1 ORDER BY name")->fetchAll();
$agencies = $db->query("SELECT * FROM agencies ORDER BY nome")->fetchAll();

// Staff (restricted) users may only assign requests to themselves; managers/admins
// see the full agent list. getStaffAgentId() maps the logged-in user → their agent.
$staffAgentId = 0;
if ($isRestricted && function_exists('getStaffAgentId')) {
    $staffAgentId = (int) getStaffAgentId();
}
// Only lock to the staff agent if it actually exists in the active agent list.
$staffAgent = null;
if ($staffAgentId) {
    foreach ($agents as $a) { if ((int)$a['id'] === $staffAgentId) { $staffAgent = $a; break; } }
}
$lockAgent = ($isRestricted && $staffAgent !== null);   // restrict + default the Agent field

// Emails per agency, offered as suggestions for the Email field: contacts first
// (primary on top), then the free-text agencies.email list. Deduped, lowercase key.
$agencyEmails = [];
$addAgencyEmail = function ($agencyId, $email, $label) use (&$agencyEmails) {
    $email = trim($email);
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) return;
    $key = strtolower($email);
    if (isset($agencyEmails[$agencyId][$key])) return;
    $agencyEmails[$agencyId][$key] = ['email' => $email, 'label' => $label];
};
try {
    $cstmt = $db->query("SELECT agency_id, name, email FROM agency_contacts
                          WHERE email IS NOT NULL AND email <> ''
                          ORDER BY is_primary DESC, name ASC");
    foreach ($cstmt->fetchAll() as $c) {
        $addAgencyEmail((int)$c['agency_id'], $c['email'], $c['name']);
    }
} catch (PDOException $e) {
    // agency_contacts table not migrated yet — degrade gracefully.
}
foreach ($agencies as $a) {
    foreach (preg_split('/[,;\s]+/', (string)($a['email'] ?? '')) as $em) {
        $addAgencyEmail((int)$a['id'], $em, '');
    }
}

// Agency contacts (consultants) for the "Consultant" select — commission split per contact (commission_service.php).
require_once __DIR__ . '/includes/commission_service.php';
$agencyContacts = [];
try {
    comm_schema($db);
    foreach ($db->query("SELECT id, agency_id, name, email, is_primary, referrer_split_json FROM agency_contacts ORDER BY is_primary DESC, name ASC")->fetchAll() as $c) {
        $agencyContacts[(int)$c['agency_id']][] = ['id' => (int)$c['id'], 'name' => $c['name'], 'email' => (string)$c['email'],
                                                   'own' => $c['referrer_split_json'] !== null];
    }
} catch (PDOException $e) { /* agency_contacts missing: no consultant select */ }

// Agency list for the searchable picker (id / display name / short code / emails / contacts).
$agencyJs = array_map(fn($a) => [
    'id'       => (int)$a['id'],
    'nome'     => $a['nome'],
    'short'    => $a['short_name'] ?: $a['nome'],
    'emails'   => array_values($agencyEmails[(int)$a['id']] ?? []),
    'contacts' => $agencyContacts[(int)$a['id']] ?? [],
    // >1 contact and some with their own referrer (LabTravel): a request without consultant gets a warning
    'needs_contact' => count($agencyContacts[(int)$a['id']] ?? []) > 1
                       && count(array_filter($agencyContacts[(int)$a['id']] ?? [], fn($c) => $c['own'])) > 0,
], $agencies);

$errors = [];
$dupCandidates = [];   // duplicate matches found before insert (name/email/phone)
$v = [
    'date_received'   => date('Y-m-d'),
    'customer_name'   => '',
    'email'           => '',
    'whatsapp'        => '',
    'source'          => 'Email',
    'channel'         => 'agency',
    'agency_id'       => '',
    'agency_contact_id' => '',
    'agent_id'        => '',
    'destination'     => '',
    'period'          => '',
    'pax'             => '',
    'status'          => 'Inquiry',
    'value_usd'       => '',
    'commission_pct'  => '',
    'commission_usd'  => '',
    'date_paid'       => '',
    'initial_request' => '',
    'notes'           => '',
];

// Staff: default (and lock) the Assigned Agent to their own agent.
if ($lockAgent) $v['agent_id'] = (string)$staffAgentId;

// Everyone else: default (not locked) to the logged-in user's own agent, so
// the person entering the request becomes its owner unless they pick another.
if (!$lockAgent) {
    $st = $db->prepare('SELECT agent_id FROM users WHERE id = ?');
    $st->execute([(int)(current_user()['id'] ?? 0)]);
    $myAgent = (int)($st->fetchColumn() ?: 0);
    foreach ($agents as $a) {
        if ((int)$a['id'] === $myAgent) { $v['agent_id'] = (string)$myAgent; break; }
    }
}


if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $dropboxSkip = !empty($_POST['dropbox_skip']);

    foreach ($v as $k => $_) {
        $v[$k] = trim($_POST[$k] ?? '');
    }

    // Staff cannot set status — always force Inquiry
    if ($isRestricted) {
        $v['status']         = 'Inquiry';
        $v['value_usd']      = '';
        $v['commission_pct'] = '';
        $v['commission_usd'] = '';
        $v['date_paid']      = '';
    }
    // Staff can only assign to themselves — ignore any posted agent_id.
    if ($lockAgent) $v['agent_id'] = (string)$staffAgentId;

    if ($v['value_usd'] !== '' && $v['commission_pct'] !== '') {
        $v['commission_usd'] = round((float)$v['value_usd'] * (float)$v['commission_pct'] / 100, 2);
    }

    // ── Validate ──────────────────────────────────────────────────────────────
    if (!$v['customer_name'])   $errors[] = 'Customer name is required.';
    elseif ($ne = bs_customer_name_error($v['customer_name'])) $errors[] = $ne;
    if (!$v['date_received'])   $errors[] = 'Date received is required.';
    if (!$dropboxSkip && !$v['initial_request']) $errors[] = 'Initial Request is required.';
    if (!$v['agent_id'])        $errors[] = 'Please select an agent.';
    if (!array_key_exists($v['status'], STATUSES)) $errors[] = 'Invalid status.';
    if ($v['channel'] === 'agency' && !$v['agency_id']) $errors[] = 'Please select an agency.';

    // ── Duplicate check → Dropbox folder → INSERT → notify (includes/booking_service.php) ──
    // Strong duplicate matches (definite/possible) block until "Create anyway" is ticked.
    if (!$errors) {
        $res = bs_create_request($db, $v, [
            'dropbox_skip'    => $dropboxSkip,
            'dup_override'    => !empty($_POST['dup_override']),
            'notify_agent'    => !empty($_POST['notify_agent']),
            'creator_user_id' => (int)(current_user()['id'] ?? 0),
        ]);

        if (!$res['ok']) {
            $dupCandidates = $res['dup_candidates'];
            foreach ($res['errors'] as $er) {
                $errors[] = $res['error_code'] === 'folder_exists'
                    ? 'Dropbox folder already exists: <strong>' . h($res['folder_name']) . '</strong> — check for duplicates before proceeding.'
                    : h($er);
            }
        } else {
            $folderName = $res['folder_name'];
            $notif      = $res['notify'];
            $flashMsg = "Request created. 📁 Folder: {$folderName}"
                      . ($dropboxSkip ? " — Dropbox folder skipped (already exists)." : '')
                      . ($notif['sent'] ? " — ✉ Notification sent to agent." : '');
            flash($flashMsg);
            if ($notif['error']) flash('⚠ ' . htmlspecialchars($notif['error']), 'error');
            foreach ($res['warnings'] ?? [] as $w) flash('⚠ ' . htmlspecialchars($w), 'error');

            header('Location: request_view.php?id=' . $res['request_id']);
            exit;
        }
    }
}

// Currently-selected agency (repopulate the search box after a POST error).
$selAgencyNome = $selAgencyShort = '';
if (($v['agency_id'] ?? '') !== '') {
    foreach ($agencies as $a) {
        if ((string)$a['id'] === (string)$v['agency_id']) {
            $selAgencyNome  = $a['nome'];
            $selAgencyShort = $a['short_name'] ?: $a['nome'];
            break;
        }
    }
}
include 'includes/header.php';
?>

<div class="page-header">
  <div>
    <h2>New Request<?php require_once __DIR__ . '/includes/procedures_service.php'; echo proc_help_link('new_request'); ?></h2>
    <div class="sub"><a href="requests.php" class="text-muted" style="text-decoration:none">← Requests</a></div>
  </div>
</div>

<?php if ($errors): ?>
  <div class="flash flash-error"><?= implode('<br>', $errors) ?></div>
<?php endif; ?>

<div class="form-card">
  <form method="POST" id="request-form">

    <div class="form-section-title" style="margin-top:0">Request Details</div>
    <div class="form-grid">

      <div class="form-group">
        <label for="date_received">Date Received *</label>
        <input type="date" id="date_received" name="date_received"
               value="<?= h($v['date_received']) ?>" required>
      </div>

      <div class="form-group">
        <label for="customer_name">Customer Name *</label>
        <input type="text" id="customer_name" name="customer_name"
               value="<?= h($v['customer_name']) ?>"
               placeholder="e.g. John Brown" required autocomplete="off">
        <div id="name-error" style="display:none;margin-top:6px;font-size:.8rem;color:#C0211B;font-weight:600">
          Write only the client name — the Hub adds (Agency-Agent) itself.</div>
        <div id="dup-warning" style="display:none;margin-top:6px"></div>
      </div>

      <div class="form-group">
        <label for="email">Email</label>
        <input type="email" id="email" name="email" value="<?= h($v['email']) ?>"
               placeholder="e.g. john@example.com" autocomplete="off" list="agency_email_list">
        <datalist id="agency_email_list"></datalist>
        <div id="agency-email-chips" style="display:none;margin-top:6px;font-size:.78rem"></div>
        <div id="email-dup-warning" style="display:none;margin-top:6px"></div>
      </div>

      <div class="form-group">
        <label for="whatsapp">WhatsApp / Phone</label>
        <input type="text" id="whatsapp" name="whatsapp" value="<?= h($v['whatsapp']) ?>"
               placeholder="e.g. +39 333 1234567" autocomplete="off">
        <div id="whatsapp-dup-warning" style="display:none;margin-top:6px"></div>
      </div>

      <div class="form-group">
        <label for="source">Source</label>
        <select id="source" name="source">
          <?php foreach (SOURCES as $s): ?>
            <option value="<?= h($s) ?>" <?= $v['source']===$s?'selected':'' ?>><?= h($s) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-group">
        <label>Channel *</label>
        <div style="display:flex;gap:20px;align-items:center;padding-top:4px">
          <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-weight:400">
            <input type="radio" name="channel" value="agency" <?= $v['channel']!=='direct'?'checked':'' ?> onchange="updateChannel()" style="accent-color:#C0211B"> Agency
          </label>
          <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-weight:400">
            <input type="radio" name="channel" value="direct" <?= $v['channel']==='direct'?'checked':'' ?> onchange="updateChannel()" style="accent-color:#C0211B"> Direct
          </label>
        </div>
      </div>

      <div class="form-group" id="agencyRow"
           style="display:<?= $v['channel']!=='direct'?'block':'none' ?>">
        <label for="agency_search">Agency *</label>
        <div style="position:relative">
          <div style="display:flex;gap:6px;align-items:stretch">
            <input type="text" id="agency_search" autocomplete="off" placeholder="Type to filter agencies…"
                   value="<?= h($selAgencyNome) ?>"
                   oninput="filterAgencies()" onfocus="filterAgencies()" onkeydown="agencyKeydown(event)"
                   style="flex:1">
            <button type="button" class="btn btn-outline" onclick="openAddAgency()" title="Add a new agency" style="white-space:nowrap">➕ Add</button>
          </div>
          <input type="hidden" id="agency_id" name="agency_id" value="<?= h($v['agency_id']) ?>"
                 data-short="<?= h($selAgencyShort) ?>">
          <div id="agency_list" role="listbox"
               style="position:absolute;z-index:30;left:0;right:0;top:100%;margin-top:2px;max-height:230px;overflow:auto;background:#fff;border:1px solid var(--grey-lt);border-radius:6px;box-shadow:0 6px 18px rgba(0,0,0,.12);display:none"></div>
        </div>
      </div>

      <div class="form-group" id="contactRow" style="display:none">
        <label for="agency_contact_id">Consultant <span style="font-weight:400;color:var(--grey-mid)">(agency contact who sent it)</span></label>
        <select id="agency_contact_id" name="agency_contact_id" data-sel="<?= h($v['agency_contact_id']) ?>" onchange="contactWarn()">
          <option value="">— Not set —</option>
        </select>
        <div id="contact-warning" style="display:none;margin-top:6px;font-size:.8rem;color:#B45309;font-weight:600">
          Which consultant? This agency has consultants with their own commercial referrer.</div>
      </div>

      <div class="form-group">
        <label for="agent_id">Assigned Agent *</label>
        <?php if ($lockAgent): ?>
          <!-- Staff: locked to their own agent (single option). -->
          <select id="agent_id" name="agent_id" onchange="updateFolderPreview()" required>
            <option value="<?= (int)$staffAgent['id'] ?>"
                    data-name="<?= h(str_replace(' ', '', $staffAgent['name'])) ?>" selected>
              <?= h($staffAgent['name']) ?>
            </option>
          </select>
        <?php else: ?>
          <select id="agent_id" name="agent_id" onchange="updateFolderPreview()" required>
            <option value="">— Select Agent —</option>
            <?php foreach ($agents as $ag): ?>
              <option value="<?= $ag['id'] ?>"
                      data-name="<?= h(str_replace(' ', '', $ag['name'])) ?>"
                      <?= $v['agent_id']==(string)$ag['id']?'selected':'' ?>>
                <?= h($ag['name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        <?php endif; ?>
      </div>

      <div class="form-group">
        <label for="destination">Request Type</label>
        <select id="destination" name="destination">
          <option value="">— Select —</option>
          <?php foreach (['Safari','Kilimanjaro','Safari+Beach','Meru Trekking','Trekking+Safari','Tailor-made','Other'] as $dt): ?>
            <option value="<?= h($dt) ?>" <?= $v['destination']===$dt?'selected':'' ?>><?= h($dt) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-group">
        <label for="period">Period</label>
        <input type="text" id="period" name="period" value="<?= h($v['period']) ?>"
               placeholder="e.g. jul-aug, Christmas/NY">
      </div>

      <div class="form-group">
        <label for="pax">Pax</label>
        <input type="number" id="pax" name="pax" value="<?= h($v['pax']) ?>"
               min="1" placeholder="2">
      </div>

      <div class="form-group">
        <label for="status">Status</label>
        <?php if ($isRestricted): ?>
          <input type="hidden" name="status" value="Inquiry">
          <input type="text" value="Inquiry" disabled style="background:var(--grey-lt);color:var(--grey-mid)">
        <?php else: ?>
        <select id="status" name="status">
          <?php foreach (STATUSES as $s => $_): if ($s === 'Parked') continue; /* parked only after a quote */ ?>
            <option value="<?= h($s) ?>" <?= $v['status']===$s?'selected':'' ?>><?= h($s) ?></option>
          <?php endforeach; ?>
        </select>
        <?php endif; ?>
      </div>

      <!-- Folder preview — auto-generated, read-only -->
      <div class="form-group full" id="folderPreviewRow" style="display:none">
        <label>📁 Dropbox Folder (auto-generated)</label>
        <div id="folderPreviewBox"
             style="background:#F0FDF4;border:1px solid #86EFAC;border-radius:6px;
                    padding:8px 12px;font-family:monospace;font-size:.85rem;
                    color:#166534;word-break:break-all;"></div>
        <div style="margin-top:8px;">
          <label style="display:flex;align-items:center;gap:8px;font-weight:500;cursor:pointer;font-size:.85rem;color:var(--grey-dk);">
            <input type="checkbox" id="dropbox_skip" name="dropbox_skip" value="1"
                   onchange="onDropboxSkipChange()"
                   style="width:14px;height:14px;cursor:pointer;"
                   <?= !empty($_POST['dropbox_skip']) ? 'checked' : '' ?>>
            Dropbox folder already exists — skip creation
          </label>
        </div>
      </div>

    </div>

    <?php if (!$isRestricted): ?>
    <div class="form-section-title">Financials</div>
    <div class="form-grid">

      <div class="form-group">
        <label for="value_usd">Value (USD)</label>
        <input type="number" id="value_usd" name="value_usd"
               value="<?= h($v['value_usd']) ?>"
               step="0.01" min="0" placeholder="0.00" oninput="calcComm()">
      </div>

      <?php if (defined('SHOW_COMMISSIONS') && SHOW_COMMISSIONS): ?>
      <div class="form-group">
        <label for="commission_pct">Commission %</label>
        <input type="number" id="commission_pct" name="commission_pct"
               value="<?= h($v['commission_pct']) ?>"
               step="0.01" min="0" max="100" placeholder="2.00" oninput="calcComm()">
      </div>

      <div class="form-group">
        <label>Commission (USD) — auto-calculated</label>
        <div class="calc-display" id="comm_display">
          <?= $v['commission_usd'] !== '' ? '$ '.number_format((float)$v['commission_usd'], 2) : '$ —' ?>
        </div>
        <input type="hidden" id="commission_usd" name="commission_usd"
               value="<?= h($v['commission_usd']) ?>">
      </div>
      <?php else: ?>
      <input type="hidden" name="commission_pct" value="<?= h($v['commission_pct']) ?>">
      <input type="hidden" name="commission_usd" value="<?= h($v['commission_usd']) ?>">
      <?php endif; ?>

      <div class="form-group">
        <label for="date_paid">Date Paid</label>
        <input type="date" id="date_paid" name="date_paid" value="<?= h($v['date_paid']) ?>">
      </div>

    </div>
    <?php endif; ?>

    <div class="form-section-title">Notes</div>
    <div class="form-grid">

      <div class="form-group full">
        <label for="initial_request" id="initial_request_label">Initial Request *</label>
        <textarea id="initial_request" name="initial_request" class="tall" data-strip-quotes
                  placeholder="Paste the original email, form submission, or WhatsApp message here…"><?= h($v['initial_request']) ?></textarea>
      </div>

      <div class="form-group full">
        <label for="notes">Internal Notes</label>
        <textarea id="notes" name="notes" data-strip-quotes
                  placeholder="Any internal notes…"><?= h($v['notes']) ?></textarea>
      </div>

    </div>

    <!-- Notify checkbox -->
    <div style="margin:4px 0 18px;">
      <label style="display:flex;align-items:center;gap:8px;font-weight:600;cursor:pointer;">
        <input type="checkbox" name="notify_agent" value="1" checked
               style="width:15px;height:15px;cursor:pointer;">
        Send email notification to assigned agent
      </label>
    </div>

    <?php if ($dupCandidates): ?>
    <div style="border:2px solid #C0211B;background:#FEE2E2;border-radius:8px;padding:14px 16px;margin-bottom:16px">
      <div style="font-weight:700;color:#C0211B;margin-bottom:8px">⚠ Possible duplicate — don't create a second record for the same customer</div>
      <ul style="margin:0 0 10px 18px;padding:0;font-size:.85rem">
        <?php foreach ($dupCandidates as $c): ?>
          <li style="margin-bottom:3px">
            <?php if ($c['source_table'] === 'requests'): ?>
              <a href="request_view.php?id=<?= (int)$c['id'] ?>" target="_blank" rel="noopener" style="font-weight:600"><?= h($c['name']) ?></a>
              <span style="color:#7a1c17">— <?= h($c['reason']) ?> (request #<?= (int)$c['id'] ?>)</span>
            <?php else: ?>
              <span style="font-weight:600"><?= h($c['name']) ?></span>
              <span style="color:#7a1c17">— <?= h($c['reason']) ?></span>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
      <label style="display:flex;align-items:center;gap:8px;font-weight:700;cursor:pointer;color:#7a1c17">
        <input type="checkbox" name="dup_override" value="1" style="width:16px;height:16px;accent-color:#C0211B">
        Create anyway — I checked, this is not a duplicate
      </label>
    </div>
    <?php endif; ?>

    <div class="form-actions">
      <button type="submit" class="btn btn-red">Save Request</button>
      <a href="requests.php" class="btn btn-outline">Cancel</a>
    </div>
  </form>
  <?php include 'includes/email_quotes.php'; ?>
</div>

<!-- Add Agency modal -->
<div id="addAgencyOverlay" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:100;align-items:center;justify-content:center">
  <div style="background:#fff;border-radius:10px;max-width:430px;width:92%;padding:20px;box-shadow:0 12px 40px rgba(0,0,0,.3)">
    <div style="font-size:1.05rem;font-weight:700;margin-bottom:12px">Add Agency</div>
    <div id="addAgencyError" style="display:none;background:#FEE2E2;border:1px solid #C0211B;color:#991B1B;border-radius:6px;padding:8px 12px;font-size:.82rem;margin-bottom:10px"></div>
    <div class="form-group">
      <label for="aa_nome">Agency name *</label>
      <input type="text" id="aa_nome" autocomplete="off" placeholder="e.g. Go World Travel">
    </div>
    <div class="form-group">
      <label for="aa_short">Short code (optional)</label>
      <input type="text" id="aa_short" autocomplete="off" placeholder="auto-generated from name if blank">
    </div>
    <div class="form-group">
      <label>Type</label>
      <div style="display:flex;gap:16px;padding-top:4px;flex-wrap:wrap">
        <label style="font-weight:400;display:flex;align-items:center;gap:5px;cursor:pointer"><input type="radio" name="aa_type" value="savannah" checked> Savannah</label>
        <label style="font-weight:400;display:flex;align-items:center;gap:5px;cursor:pointer"><input type="radio" name="aa_type" value="promoservice"> Promoservice&nbsp;(-PS)</label>
        <label style="font-weight:400;display:flex;align-items:center;gap:5px;cursor:pointer"><input type="radio" name="aa_type" value="lamprati"> Lamprati&nbsp;(-LAM)</label>
        <label style="font-weight:400;display:flex;align-items:center;gap:5px;cursor:pointer"><input type="radio" name="aa_type" value="elena"> Elena&nbsp;(-ELE)</label>
      </div>
    </div>
    <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:14px">
      <button type="button" class="btn btn-outline" onclick="closeAddAgency()">Cancel</button>
      <button type="button" class="btn btn-red" id="aa_submit" onclick="submitAddAgency()">Create agency</button>
    </div>
  </div>
</div>

<script>
// ── Channel / agency toggle ───────────────────────────────────────────────────
function channelValue() {
  const r = document.querySelector('input[name="channel"]:checked');
  return r ? r.value : 'agency';
}
function updateChannel() {
  const ch = channelValue();
  document.getElementById('agencyRow').style.display = (ch === 'agency') ? 'block' : 'none';
  if (ch !== 'agency') clearAgency();   // leaving Agency channel — drop any selection
  // Email / WhatsApp duplicate checks apply to direct clients only.
  (window.dupRechecks || []).forEach(function (f) { f(); });
  updateFolderPreview();
}

// ── Live folder preview ───────────────────────────────────────────────────────
function updateFolderPreview() {
  const name     = document.getElementById('customer_name').value.trim();
  const agentSel = document.getElementById('agent_id');
  const agentOpt = agentSel.options[agentSel.selectedIndex];
  const agentName = (agentOpt && agentOpt.value) ? (agentOpt.dataset.name || '') : '';
  const channel  = channelValue();
  const row      = document.getElementById('folderPreviewRow');
  const box      = document.getElementById('folderPreviewBox');

  if (!name || !agentName) { row.style.display = 'none'; return; }

  const camel = toCamelCase(name);
  let suffix;
  if (channel === 'agency') {
    const agHidden = document.getElementById('agency_id');
    const agShort  = (agHidden && agHidden.value) ? (agHidden.dataset.short || '?') : '?';
    suffix = `(${agShort}-${agentName})`;
  } else if (channel === 'sb') {
    suffix = `(${agentName}-SB)`;
  } else if (channel === 'other') {
    suffix = `(${agentName})`;
  } else {
    suffix = `(${agentName}-Drct)`;
  }

  box.textContent = camel + suffix;
  row.style.display = 'block';
}

// Same as bs_camel_case() (includes/booking_service.php): mixed-case words keep their capitals.
function toCamelCase(name) {
  name = name.trim();
  if (!name.includes(' ') && !name.includes('-')) return name;
  return name.split(/[\s\-]+/).filter(Boolean)
    .map(w => {
      const mixed = w !== w.toLowerCase() && w !== w.toUpperCase();
      return w.charAt(0).toUpperCase() + (mixed ? w.slice(1) : w.slice(1).toLowerCase());
    })
    .join('');
}

// Customer name guard (bs_customer_name_error): no "(Agency-Agent)" tag in the name.
function customerNameBad() {
  return /[()\[\]]/.test(document.getElementById('customer_name').value);
}
function showNameError() {
  const bad = customerNameBad();
  document.getElementById('name-error').style.display = bad ? 'block' : 'none';
  document.getElementById('customer_name').style.borderColor = bad ? '#C0211B' : '';
  return bad;
}
document.getElementById('customer_name').addEventListener('input', showNameError);
document.getElementById('request-form').addEventListener('submit', function (e) {
  if (showNameError()) {
    e.preventDefault();
    e.stopImmediatePropagation();
    document.getElementById('customer_name').focus();
  }
}, true);

// ── Commission ────────────────────────────────────────────────────────────────
function calcComm() {
  const pctEl   = document.getElementById('commission_pct');
  const display = document.getElementById('comm_display');
  const hidden  = document.getElementById('commission_usd');
  if (!pctEl || !display || !hidden) return; // commissions hidden — nothing to calc
  const val  = parseFloat(document.getElementById('value_usd').value) || 0;
  const pct  = parseFloat(pctEl.value) || 0;
  const comm = val * pct / 100;
  if (val > 0 && pct > 0) {
    display.textContent = '$ ' + comm.toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2});
    hidden.value = comm.toFixed(2);
  } else {
    display.textContent = '$ —';
    hidden.value = '';
  }
}

// ── Duplicate match rendering (request vs incoming lead) ──────────────────────
function escDup(s){ const d=document.createElement('div'); d.appendChild(document.createTextNode(s==null?'':s)); return d.innerHTML; }
function dupTargetHtml(m){
  const name = escDup(m.name);
  // lead_staging matches are Incoming leads, NOT requests — don't link them to
  // request_view.php (a different record lives at that id in the requests table).
  if (m.source_table === 'lead_staging') {
    return '<span style="font-weight:600">' + name + '</span> <span style="color:#6B7280">— incoming lead (not yet a request)</span>';
  }
  return '<a href="request_view.php?id=' + m.id + '" target="_blank" style="color:inherit;font-weight:600">' + name + '</a> <span style="color:#6B7280">— Request #' + m.id + '</span>';
}

// ── Duplicate detection ───────────────────────────────────────────────────────
(function(){
  const COLORS = {
    high:   { bg:'#FEE2E2', border:'#C0211B', icon:'🔴', label:'Probable duplicate'  },
    medium: { bg:'#FEF9C3', border:'#CA8A04', icon:'🟡', label:'Very similar name'   },
    low:    { bg:'#F0F9FF', border:'#0284C7', icon:'🔵', label:'Same first/last name' },
  };
  let debounce;
  const field   = document.getElementById('customer_name');
  const warning = document.getElementById('dup-warning');

  field.addEventListener('input', function(){
    clearTimeout(debounce);
    updateFolderPreview();
    const val = this.value.trim();
    if (val.length < 3) { warning.style.display='none'; return; }
    debounce = setTimeout(() => checkDuplicates(val), 400);
  });

  function checkDuplicates(name) {
    fetch('check_duplicate.php?name=' + encodeURIComponent(name))
      .then(r => r.json()).then(renderWarning).catch(() => {});
  }

  function renderWarning(matches) {
    if (!matches.length) { warning.style.display='none'; return; }
    const top = matches[0], c = COLORS[top.level];
    let html = `<div style="background:${c.bg};border:1px solid ${c.border};border-radius:6px;padding:8px 12px;font-size:.8rem;">`;
    html += `<strong>${c.icon} ${c.label}</strong><ul style="margin:4px 0 0 16px;padding:0">`;
    matches.forEach(m => {
      html += `<li style="margin:2px 0">${dupTargetHtml(m)} <span style="color:#6B7280">(${esc(m.reason)})</span></li>`;
    });
    html += '</ul></div>';
    warning.innerHTML = html;
    warning.style.display = '';
  }

  function esc(s){ const d=document.createElement('div'); d.appendChild(document.createTextNode(s)); return d.innerHTML; }
})();

// ── WhatsApp / phone duplicate detection (last 7 digits, like the server) ─────
// Warning only: the server-side check on submit still blocks a strong match
// until "Create anyway" is ticked.
(function(){
  const waField = document.getElementById('whatsapp');
  const waWarn  = document.getElementById('whatsapp-dup-warning');
  if (!waField) return;
  let debounce, lastTail = '';

  function tailOf(s){ return s.replace(/\D/g, '').slice(-7); }

  function check(){
    const tail = tailOf(waField.value);
    // Agency: the agency contact's number repeats across requests — no check.
    if (channelValue() === 'agency') { lastTail = ''; waWarn.style.display = 'none'; return; }
    if (tail.length < 7) { lastTail = ''; waWarn.style.display = 'none'; return; }
    if (tail === lastTail) return; // already checked
    lastTail = tail;
    const excludeId = <?= json_encode((int)($v['id'] ?? 0)) ?>;
    fetch('check_duplicate.php?whatsapp=' + encodeURIComponent(waField.value.trim())
          + (excludeId ? '&exclude_id=' + excludeId : ''))
      .then(r => r.json()).then(render).catch(() => {});
  }

  function render(matches){
    if (!matches.length) { waWarn.style.display = 'none'; return; }
    let html = '<div style="background:#FEE2E2;border:1px solid #C0211B;border-radius:6px;padding:8px 12px;font-size:.8rem;">';
    html += '<strong>🔴 Same WhatsApp / phone already on file</strong><ul style="margin:4px 0 0 16px;padding:0">';
    matches.forEach(m => { html += `<li style="margin:2px 0">${dupTargetHtml(m)}</li>`; });
    html += '</ul></div>';
    waWarn.innerHTML = html;
    waWarn.style.display = '';
  }

  (window.dupRechecks = window.dupRechecks || []).push(check);
  waField.addEventListener('input', function(){ clearTimeout(debounce); debounce = setTimeout(check, 500); });
  waField.addEventListener('blur', function(){ clearTimeout(debounce); check(); });
  if (waField.value.trim()) check(); // re-populated form after a validation error
})();

// ── Email duplicate detection + submit guard ──────────────────────────────────
(function(){
  const emailField = document.getElementById('email');
  const emailWarn  = document.getElementById('email-dup-warning');
  const form       = document.getElementById('request-form');
  if (!emailField) return;

  // Cache of duplicate matches found for the current email value
  let emailDupMatches = [];
  let lastCheckedEmail = '';

  // Check on blur (visual feedback while filling form)
  emailField.addEventListener('blur', emailCheck);
  (window.dupRechecks = window.dupRechecks || []).push(emailCheck);
  function emailCheck(){
    const val = emailField.value.trim();
    // Agency: the agency contact's email repeats across requests — no check.
    if (!val || !val.includes('@') || channelValue() === 'agency') {
      emailDupMatches = [];
      lastCheckedEmail = '';
      emailWarn.style.display = 'none';
      return;
    }
    if (val === lastCheckedEmail) return; // already checked
    fetchEmailDups(val);
  }

  function fetchEmailDups(email) {
    const excludeId = <?= json_encode((int)($v['id'] ?? 0)) ?>;
    const url = 'check_duplicate.php?email=' + encodeURIComponent(email)
              + (excludeId ? '&exclude_id=' + excludeId : '');
    return fetch(url).then(r => r.json()).then(matches => {
      emailDupMatches  = matches;
      lastCheckedEmail = email;
      renderEmailWarning(matches);
      return matches;
    }).catch(() => []);
  }

  function renderEmailWarning(matches) {
    if (!matches.length) { emailWarn.style.display='none'; return; }
    let html = '<div style="background:#FEE2E2;border:1px solid #C0211B;border-radius:6px;padding:8px 12px;font-size:.8rem;">';
    html += '<strong>🔴 Same email already on file</strong><ul style="margin:4px 0 0 16px;padding:0">';
    matches.forEach(m => {
      html += `<li style="margin:2px 0">${dupTargetHtml(m)}</li>`;
    });
    html += '</ul></div>';
    emailWarn.innerHTML = html;
    emailWarn.style.display = '';
  }

  // Intercept submit: if email has duplicates, ask for confirmation
  form.addEventListener('submit', function(e) {
    // If "Create anyway" is ticked, the server-side guard is overriding — don't
    // also prompt here.
    if (document.querySelector('input[name="dup_override"]:checked')) return;
    if (channelValue() === 'agency') return;   // agency: no email duplicate check
    const currentEmail = emailField.value.trim();
    if (!currentEmail || !currentEmail.includes('@')) return; // no email, proceed

    // If we haven't checked this email yet (user never left the field), check now
    if (currentEmail !== lastCheckedEmail) {
      e.preventDefault();
      fetchEmailDups(currentEmail).then(matches => {
        if (!matches.length) {
          form.submit(); // clean — submit normally
          return;
        }
        const names = matches.map(m => `"${m.name}" (${m.source_table === 'lead_staging' ? 'incoming lead' : 'Request #' + m.id})`).join(', ');
        const ok = confirm(
          '⚠ WARNING — Email already on file!\n\n' +
          'This email address is associated with:\n' + names + '\n\n' +
          'Do you want to create a NEW request anyway?'
        );
        if (ok) form.submit();
      });
      return;
    }

    // Email was already checked and duplicates found — ask confirmation
    if (emailDupMatches.length) {
      e.preventDefault();
      const names = emailDupMatches.map(m => `"${m.name}" (${m.source_table === 'lead_staging' ? 'incoming lead' : 'Request #' + m.id})`).join(', ');
      const ok = confirm(
        '⚠ WARNING — Email already on file!\n\n' +
        'This email address is associated with:\n' + names + '\n\n' +
        'Do you want to create a NEW request anyway?'
      );
      if (ok) form.submit();
    }
  });

  function esc(s){ const d=document.createElement('div'); d.appendChild(document.createTextNode(s)); return d.innerHTML; }
})();

// ── Dropbox skip toggle ───────────────────────────────────────────────────────
function onDropboxSkipChange() {
  const skip = document.getElementById('dropbox_skip').checked;
  const ta   = document.getElementById('initial_request');
  const lbl  = document.getElementById('initial_request_label');
  if (skip) {
    ta.removeAttribute('required');
    ta.style.opacity = '0.45';
    ta.style.background = '#F3F4F6';
    lbl.textContent = 'Initial Request (not saved when skipping Dropbox)';
  } else {
    ta.setAttribute('required', '');
    ta.style.opacity = '';
    ta.style.background = '';
    lbl.textContent = 'Initial Request *';
  }
}

// ── Agency searchable picker ──────────────────────────────────────────────────
window.AGENCIES = <?= json_encode($agencyJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

function agencyEls() {
  return {
    search: document.getElementById('agency_search'),
    hidden: document.getElementById('agency_id'),
    list:   document.getElementById('agency_list'),
  };
}

function filterAgencies() {
  const { search, list } = agencyEls();
  if (!search || !list) return;
  const q = search.value.trim().toLowerCase();
  const matches = window.AGENCIES.filter(a =>
    !q || a.nome.toLowerCase().includes(q) || (a.short || '').toLowerCase().includes(q)
  ).slice(0, 60);
  if (!matches.length) {
    list.innerHTML = '<div style="padding:8px 12px;color:var(--grey-mid);font-size:.82rem">No match — use ➕ Add to create it</div>';
    list.style.display = 'block';
    return;
  }
  list.innerHTML = matches.map(a =>
    '<div class="agency-opt" data-id="' + a.id + '" style="padding:7px 12px;cursor:pointer;font-size:.85rem;border-bottom:1px solid #f1f1f1">' +
      escAg(a.nome) + ' <span style="color:var(--grey-mid);font-size:.75rem">' + escAg(a.short) + '</span></div>'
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
  if (search) search.value = a.nome;
  if (list) list.style.display = 'none';
  applyAgencyEmails(a);
  applyContacts(a);
  updateFolderPreview();
}

function clearAgency() {
  const { search, hidden, list } = agencyEls();
  if (hidden) { hidden.value = ''; hidden.dataset.short = ''; }
  if (search) search.value = '';
  if (list) list.style.display = 'none';
  applyAgencyEmails(null);
  applyContacts(null);
}

// ── Consultant (agency contact) → commission split (commission_service.php) ──
// Options = the agency's contacts; pre-selected from the Email field when it is one contact's address.
let contactAuto = '';
function currentAgency() {
  const id = parseInt(document.getElementById('agency_id').value, 10);
  return id ? window.AGENCIES.find(x => x.id === id) : null;
}
function applyContacts(a) {
  const row = document.getElementById('contactRow');
  const sel = document.getElementById('agency_contact_id');
  if (!row || !sel) return;
  const cs = (a && a.contacts) || [];
  const keep = sel.value || sel.dataset.sel || '';
  sel.dataset.sel = '';
  sel.innerHTML = '<option value="">— Not set —</option>' + cs.map(c =>
    '<option value="' + c.id + '">' + escAg(c.name) + (c.email ? ' · ' + escAg(c.email) : '') + '</option>').join('');
  if (keep && cs.some(c => String(c.id) === String(keep))) sel.value = keep;
  row.style.display = cs.length ? 'block' : 'none';
  contactAuto = '';
  matchContactByEmail();
  contactWarn();
}
function matchContactByEmail() {
  const sel = document.getElementById('agency_contact_id');
  const a = currentAgency();
  if (!sel || !a || !a.contacts) return;
  if (sel.value && sel.value !== contactAuto) return;   // picked by hand: never overwritten
  const em = document.getElementById('email').value.trim().toLowerCase();
  const hits = em ? a.contacts.filter(c => (c.email || '').toLowerCase().split(/[,;\s]+/).includes(em)) : [];
  sel.value = hits.length === 1 ? String(hits[0].id) : '';
  contactAuto = sel.value;
  contactWarn();
}
function contactWarn() {
  const a = currentAgency();
  const sel = document.getElementById('agency_contact_id');
  const w = document.getElementById('contact-warning');
  if (w) w.style.display = (a && a.needs_contact && sel && !sel.value) ? 'block' : 'none';
}

// ── Agency emails → Email field ───────────────────────────────────────────────
// The agency's emails are offered as suggestions (datalist + clickable chips);
// the field stays free text. We only auto-fill when the field is empty or still
// holds the value we filled ourselves — a typed email is never overwritten.
let agencyAutoEmail = '';

function applyAgencyEmails(a) {
  const field = document.getElementById('email');
  const dl    = document.getElementById('agency_email_list');
  const chips = document.getElementById('agency-email-chips');
  if (!field || !dl || !chips) return;
  const emails = (a && a.emails) || [];

  dl.innerHTML = emails.map(e =>
    '<option value="' + escAg(e.email) + '">' + escAg(e.label || '') + '</option>').join('');

  const cur = field.value.trim();
  const untouched = (cur === '' || cur === agencyAutoEmail);
  if (untouched) {
    field.value = emails.length ? emails[0].email : '';
    agencyAutoEmail = field.value;
  }
  renderAgencyEmailChips(emails);
}

function renderAgencyEmailChips(emails) {
  const field = document.getElementById('email');
  const chips = document.getElementById('agency-email-chips');
  if (!emails.length) { chips.style.display = 'none'; chips.innerHTML = ''; return; }
  const cur = field.value.trim().toLowerCase();
  chips.innerHTML = '<span style="color:var(--grey-mid)">Agency emails:</span> ' + emails.map(e => {
    const on = e.email.toLowerCase() === cur;
    return '<button type="button" class="agency-email-chip" data-email="' + escAg(e.email) + '"'
      + ' title="' + escAg(e.label || 'Use this email') + '"'
      + ' style="margin:2px 4px 0 0;padding:2px 8px;border-radius:12px;cursor:pointer;font-size:.76rem;'
      + 'border:1px solid ' + (on ? '#16A34A' : 'var(--grey-lt)') + ';background:' + (on ? '#F0FDF4' : '#fff') + '">'
      + escAg(e.email) + (e.label ? ' <span style="color:var(--grey-mid)">· ' + escAg(e.label) + '</span>' : '')
      + '</button>';
  }).join('');
  chips.style.display = 'block';
  chips.querySelectorAll('.agency-email-chip').forEach(btn => {
    btn.addEventListener('click', function () {
      field.value = this.dataset.email;
      agencyAutoEmail = field.value;   // picked from the agency list → replaceable on agency change
      renderAgencyEmailChips(emails);
      matchContactByEmail();
    });
  });
}

// Keep the chip highlight in sync while typing.
document.getElementById('email').addEventListener('input', function () {
  const id = parseInt(document.getElementById('agency_id').value, 10);
  const a  = id ? window.AGENCIES.find(x => x.id === id) : null;
  renderAgencyEmailChips((a && a.emails) || []);
  matchContactByEmail();
});

function agencyKeydown(e) {
  if (e.key === 'Escape') { const { list } = agencyEls(); if (list) list.style.display = 'none'; }
}

function escAg(s){ const d=document.createElement('div'); d.appendChild(document.createTextNode(s||'')); return d.innerHTML; }

// Close the dropdown on an outside click.
document.addEventListener('click', function (e) {
  const { search, list } = agencyEls();
  if (!list) return;
  if (e.target === search || list.contains(e.target)) return;
  list.style.display = 'none';
});

// ── Add Agency modal ──────────────────────────────────────────────────────────
function openAddAgency() {
  const ov  = document.getElementById('addAgencyOverlay');
  const pre = document.getElementById('agency_search');
  document.getElementById('aa_nome').value  = (pre && pre.value.trim()) || '';
  document.getElementById('aa_short').value = '';
  document.getElementById('addAgencyError').style.display = 'none';
  ov.style.display = 'flex';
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
    .then(r => r.json().then(j => ({ ok: r.ok, j: j })))
    .then(({ ok, j }) => {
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

// Require an agency (via the picker) when the channel is Agency. Capture phase so
// this runs before the email-duplicate submit handler.
document.getElementById('request-form').addEventListener('submit', function (e) {
  if (channelValue() !== 'agency') return;
  const hidden = document.getElementById('agency_id');
  const search = document.getElementById('agency_search');
  // Auto-select when the typed text exactly matches one agency name.
  if (!hidden.value && search) {
    const typed = search.value.trim().toLowerCase();
    const m = typed ? window.AGENCIES.find(a => a.nome.toLowerCase() === typed) : null;
    if (m) selectAgency(m.id);
  }
  if (!hidden.value) {
    e.preventDefault();
    e.stopImmediatePropagation();
    alert('Please select an agency (type to filter, or use ➕ Add).');
    if (search) search.focus();
  }
}, true);

// Init on load (after a POST error, restore skip state + agency email suggestions)
updateChannel();
(function () {
  const id = parseInt(document.getElementById('agency_id').value, 10);
  const a  = id ? window.AGENCIES.find(x => x.id === id) : null;
  if (a) { applyAgencyEmails(a); applyContacts(a); }
})();
onDropboxSkipChange();
</script>

<?php include 'includes/footer.php'; ?>

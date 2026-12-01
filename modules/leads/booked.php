<?php
ob_start(); // capture any warnings/notices from includes
require_once 'config.php';
require_once 'includes/folder_parser.php';
require_once 'includes/mail_helper.php';
require_once 'includes/predeparture_service.php';
requireLogin();

$cu          = current_user();
$stmt = db()->prepare("SELECT agent_id FROM users WHERE id=?");
$stmt->execute([$cu['id']]);
$my_agent_id = (int)($stmt->fetchColumn() ?: 0);

// ── AJAX handlers ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    ob_end_clean(); // discard any stray output before JSON
    header('Content-Type: application/json');
    $action = $_POST['action'];

    if ($action === 'preview_email') {
        $req_id = (int)$_POST['request_id'];
        $tpl_id = (int)$_POST['template_id'];
        $req = db()->prepare("SELECT r.*, a.name AS agent_name, u.email AS agent_email
            FROM requests r
            LEFT JOIN agents a ON a.id = r.agent_id
            LEFT JOIN users  u ON u.agent_id = r.agent_id
            WHERE r.id = ?");
        $req->execute([$req_id]);
        $row = $req->fetch(PDO::FETCH_ASSOC);
        $tpl = db()->prepare("SELECT * FROM email_templates WHERE id=? AND active=1");
        $tpl->execute([$tpl_id]);
        $t = $tpl->fetch(PDO::FETCH_ASSOC);
        if (!$row || !$t) { echo json_encode(['ok'=>false,'msg'=>'Not found']); exit; }
        $dates       = parse_folder_dates(get_date_folder($row));
        $agent_name  = $row['agent_name']  ?? 'Savannah Explorers';
        $agent_email = $row['agent_email'] ?? '';
        echo json_encode([
            'ok'      => true,
            'subject' => substitute_vars($t['subject'],   $row, $dates, $agent_name, $agent_email),
            'body'    => substitute_vars($t['body_html'], $row, $dates, $agent_name, $agent_email),
            'to'      => $row['email'] ?? '',
        ]);
        exit;
    }

    // Pre-departure travel info: without lang → the defaults (language, countries) and the mail built
    // from them; with lang + countries[] → the mail for that choice. Sent through send_email.
    if ($action === 'predeparture_email') {
        $req = db()->prepare("SELECT * FROM requests WHERE id = ?");
        $req->execute([(int)$_POST['request_id']]);
        $row = $req->fetch(PDO::FETCH_ASSOC);
        if (!$row) { echo json_encode(['ok'=>false,'msg'=>'Request not found.']); exit; }
        $def       = predep_defaults(db(), $row);
        $lang      = isset(PREDEP_SUBJECTS[$_POST['lang'] ?? '']) ? $_POST['lang'] : $def['lang'];
        $countries = isset($_POST['lang']) ? array_values(array_intersect(PREDEP_COUNTRIES, (array)($_POST['countries'] ?? []))) : $def['countries'];
        $rec       = predep_recipient(db(), $row);   // agency → to the consultant "for your clients …"; direct → the travellers
        $mail      = predep_build($row, $lang, $countries, parse_folder_dates(get_date_folder($row))['start_date'],
                                  ['audience' => $rec['audience'], 'name' => $rec['name']]);
        echo json_encode(['ok'=>true, 'lang'=>$lang, 'countries'=>$countries, 'to'=>implode(', ', $rec['to']) ?: ($row['email'] ?? ''),
                          'audience'=>$rec['audience'], 'subject'=>$mail['subject'], 'body'=>$mail['body']]);
        exit;
    }

    if ($action === 'send_email') {
        ob_start();
        set_time_limit(60);
        try {
            $req_id  = (int)$_POST['request_id'];
            $to      = trim($_POST['to']      ?? '');
            $subject = trim($_POST['subject'] ?? '');
            $body    = trim($_POST['body']    ?? '');
            if (!$to || !$subject || !$body) {
                ob_end_clean();
                echo json_encode(['ok'=>false,'msg'=>'Missing required fields.']); exit;
            }
            $req = db()->prepare("SELECT r.*, a.name AS agent_name, u.email AS agent_email
                FROM requests r
                LEFT JOIN agents a ON a.id = r.agent_id
                LEFT JOIN users  u ON u.agent_id = r.agent_id
                WHERE r.id = ?");
            $req->execute([$req_id]);
            $row = $req->fetch(PDO::FETCH_ASSOC);
            if (!$row) { ob_end_clean(); echo json_encode(['ok'=>false,'msg'=>'Request not found.']); exit; }
            $from_name  = $row['agent_name']  ?? 'Savannah Explorers';
            $from_email = $row['agent_email'] ?? '';
            if (!$from_email) {
                ob_end_clean();
                echo json_encode(['ok'=>false,'msg'=>'No email address found for the agent linked to this request.']); exit;
            }
            $attachments = []; $attachment_names = [];
            if (!empty($_FILES['attachments']['name'][0])) {
                foreach ($_FILES['attachments']['name'] as $i => $name) {
                    if ($_FILES['attachments']['error'][$i] === UPLOAD_ERR_OK) {
                        $attachments[]      = ['tmp_path' => $_FILES['attachments']['tmp_name'][$i], 'name' => $name];
                        $attachment_names[] = $name;
                    }
                }
            }
            $sent = send_hub_email($to, $subject, $body, $from_name, $from_email, $from_email, $attachments);
            ob_end_clean();
            if ($sent) {
                log_email_note(db(), $req_id, $cu['id'] ?? null, $subject, $body, $attachment_names);
                echo json_encode(['ok'=>true]);
            } else {
                echo json_encode(['ok'=>false,'msg'=>'Send failed. Check server mail configuration.']);
            }
        } catch (Throwable $e) {
            ob_end_clean();
            echo json_encode(['ok'=>false,'msg'=>'Error: ' . $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'get_notes') {
        $req_id = (int)$_POST['request_id'];
        $notes  = db()->prepare("SELECT n.*, u.full_name AS user_name
             FROM request_notes n LEFT JOIN users u ON u.id = n.created_by
             WHERE n.request_id = ? ORDER BY n.created_at DESC");
        $notes->execute([$req_id]);
        echo json_encode(['ok'=>true,'notes'=> $notes->fetchAll(PDO::FETCH_ASSOC)]);
        exit;
    }

    echo json_encode(['ok'=>false,'msg'=>'Unknown action']); exit;
}

// ── Data ──────────────────────────────────────────────────────────────────────
$agents = db()->query("SELECT id, name FROM agents WHERE active=1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);

$rows = db()->query(
    "SELECT r.id, r.customer_name, r.email, r.destination, r.pax,
            r.group_folder, r.practice_code, r.period, r.status, r.agent_id,
            r.source, r.payment_status, r.date_received, r.confirmation_date, r.dropbox_url,
            a.name AS agent_name,
            (SELECT COUNT(*) FROM request_notes rn WHERE rn.request_id = r.id AND rn.note_type='email_sent') AS note_count,
            (SELECT MAX(rn.created_at) FROM request_notes rn WHERE rn.request_id = r.id AND " . predep_note_sql(db()) . ") AS predep_sent
     FROM requests r
     LEFT JOIN agents a ON a.id = r.agent_id
     WHERE r.status IN ('Booked','Paid','Balance','Deposit')
       AND (r.payment_status IS NULL OR r.payment_status != 'Cancelled')
     ORDER BY r.id DESC"
)->fetchAll(PDO::FETCH_ASSOC);

$today_ts = mktime(0,0,0);
foreach ($rows as &$row) {
    $d = parse_folder_dates(get_date_folder($row));
    $row['start_date'] = $d['start_date'];
    $row['end_date']   = $d['end_date'];
    $row['start_ts']   = $d['start_ts'];
    $row['_ps_derived'] = $row['payment_status'] ?: folder_payment_status($row);
}
unset($row);
// Remove rows that are Cancelled (via folder tag, not caught by SQL filter)
$rows = array_values(array_filter($rows, fn($r) => $r['_ps_derived'] !== 'Cancelled'));
usort($rows, function($a, $b) {
    if ($a['start_ts'] === null && $b['start_ts'] === null) return 0;
    if ($a['start_ts'] === null) return 1;
    if ($b['start_ts'] === null) return -1;
    return $a['start_ts'] <=> $b['start_ts'];
});

$stmt = db()->prepare(
    "SELECT id, name, category FROM email_templates
     WHERE active=1 AND (visibility='public' OR (visibility='private' AND agent_id=?))
     ORDER BY visibility ASC, sort_order ASC, name ASC"
);
$stmt->execute([$my_agent_id]);
$templates = $stmt->fetchAll(PDO::FETCH_ASSOC);
$tpl_by_cat = [];
foreach ($templates as $t) $tpl_by_cat[$t['category'] ?: 'General'][] = $t;
ksort($tpl_by_cat);

$page_title = 'Booked';
$pageTitle  = 'Booked';
$extra_css  = '
.modal-overlay{position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:200;display:flex;align-items:flex-start;justify-content:center;padding:40px 16px;overflow-y:auto}
.modal-overlay.hidden{display:none}
.modal-box{background:#fff;border-radius:10px;box-shadow:0 8px 40px rgba(0,0,0,.2);width:100%}
.modal-header{padding:15px 24px;border-bottom:1px solid var(--grey-lt);display:flex;align-items:center;justify-content:space-between}
.modal-header h3{font-family:"Merriweather",serif;font-size:.95rem;font-weight:700;margin:0;color:var(--black)}
.modal-body{padding:22px 24px}
.modal-footer{padding:14px 24px;border-top:1px solid var(--grey-lt);display:flex;justify-content:flex-end;gap:10px}
.modal-close{background:none;border:none;font-size:1.3rem;cursor:pointer;color:var(--grey-mid);line-height:1;padding:0}
.m-label{font-size:.72rem;font-weight:700;color:var(--grey-dk);display:block;margin-bottom:4px}
.m-input{width:100%;padding:7px 10px;border:1.5px solid var(--grey-lt);border-radius:6px;font-family:"Open Sans",sans-serif;font-size:.82rem;color:var(--black)}
.m-input:focus{outline:none;border-color:var(--red)}
.tabs{display:flex;border-bottom:2px solid var(--grey-lt);margin-bottom:0}
.tab-btn{background:none;border:none;padding:7px 16px;font-size:.75rem;font-weight:700;cursor:pointer;color:var(--grey-mid);border-bottom:2px solid transparent;margin-bottom:-2px;font-family:"Open Sans",sans-serif}
.tab-btn.active{color:var(--red);border-bottom-color:var(--red)}
.tab-pane{display:none}.tab-pane.active{display:block}
.note-card{background:var(--off-white);border-radius:7px;padding:12px 16px;margin-bottom:10px;border-left:3px solid var(--grey-lt)}
.note-card.email-sent{border-left-color:var(--navy,#1a3a5c)}
.attach-chip{display:inline-flex;align-items:center;gap:4px;background:var(--off-white);border:1px solid var(--grey-lt);border-radius:4px;padding:2px 8px;font-size:.72rem;margin:2px}
.attach-chip button{background:none;border:none;cursor:pointer;color:var(--red);font-size:.9rem;line-height:1;padding:0 1px}
.row-link{cursor:pointer}
.folder-actions a{font-size:.68rem;font-weight:400;text-decoration:none;margin-right:8px;white-space:nowrap}
.row-link:hover td{background:#f5f0ee}
.status-deposit{background:#fff3e0;color:#c45000}
.status-balance{background:#f3e5f5;color:#6a1b9a}
.status-paid{background:#e3f2fd;color:#1565c0}
';
include 'includes/header.php';
?>

<div class="page-header">
  <h2>✈ Booked Requests <span id="rowCount" style="font-size:.8rem;font-weight:400;color:var(--grey-mid)"></span></h2>
</div>

<div class="filters">
  <div>
    <label>Agent</label>
    <select id="filterAgent">
      <option value="">All agents</option>
      <?php foreach ($agents as $ag): ?>
        <option value="<?= $ag['id'] ?>" <?= $ag['id'] == $my_agent_id ? 'selected' : '' ?>><?= h($ag['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div>
    <label>Search</label>
    <input type="text" id="searchBox" placeholder="Customer, destination…">
  </div>
  <div>
    <label>&nbsp;</label>
    <label style="display:flex;align-items:center;gap:6px;padding:8px 0;font-size:.82rem;font-weight:400;cursor:pointer">
      <input type="checkbox" id="showPast"> Show past arrivals
    </label>
  </div>
  <div>
    <label>&nbsp;</label>
    <label style="display:flex;align-items:center;gap:6px;padding:8px 0;font-size:.82rem;font-weight:400;cursor:pointer">
      <input type="checkbox" id="showNoDates" checked> Show without dates
    </label>
  </div>
</div>

<div class="table-wrap">
  <table id="bookedTable">
    <thead>
      <tr>
        <th>Arrival</th>
        <th>Departure</th>
        <th>Customer</th>
        <th style="text-align:center">Pax</th>
        <th>Agent</th>
        <th style="text-align:center">Status</th>
        <th style="text-align:center">Sent</th>
        <th style="text-align:center">Action</th>
      </tr>
    </thead>
    <tbody>
    <?php if (!$rows): ?>
      <tr><td colspan="8" style="text-align:center;color:var(--grey-mid);padding:32px">No booked requests found.</td></tr>
    <?php endif; ?>
    <?php foreach ($rows as $r):
        $is_past  = $r['start_ts'] !== null && $r['start_ts'] < $today_ts;
        $has_date = $r['start_ts'] !== null;
        $status_cls = 'status-' . strtolower($r['status']);
    ?>
      <tr class="row-link"
          data-agent="<?= (int)$r['agent_id'] ?>"
          data-start="<?= (string)($r['start_ts'] ?? '') ?>"
          data-hasdate="<?= $has_date ? '1' : '0' ?>"
          data-search="<?= h(strtolower($r['customer_name'].' '.($r['agent_name']??'').' '.($r['source']??'').' '.($r['destination']??''))) ?>"
          onclick="window.location='request_view.php?id=<?= $r['id'] ?>'"
          style="<?= $is_past ? 'color:var(--grey-mid)' : '' ?>">
        <td style="font-weight:<?= ($has_date && !$is_past) ? '700' : '400' ?>;color:<?= ($has_date && !$is_past) ? 'var(--green)' : 'inherit' ?>">
          <?= $r['start_date'] ? date('d M Y', strtotime($r['start_date'])) : '<span style="color:var(--grey-lt)">—</span>' ?>
        </td>
        <td><?= $r['end_date'] ? date('d M Y', strtotime($r['end_date'])) : '—' ?></td>
        <td>
          <span style="font-weight:600"><?= h($r['customer_name']) ?></span>
          <?php $agency = folder_agency($r); if ($agency): ?>
            <span style="font-size:.73rem;color:var(--grey-mid);margin-left:4px">(<?= h($agency) ?>)</span>
          <?php endif; ?>
          <?php $sUrl = savannah_open_url($r); ?>
          <div class="folder-actions" onclick="event.stopPropagation()" style="margin-top:3px">
            <a href="request_view.php?id=<?= (int)$r['id'] ?>" target="_blank" title="Open the booking request in the Hub">🔗 Open Request</a>
            <?php if ($sUrl !== ''): ?>
              <a href="<?= h($sUrl) ?>" title="Open in Windows Explorer">📂 Open</a>
              <a href="<?= h(savannah_calc_url($r)) ?>" title="Open the quotation Excel (*_Calc.xlsx; if several, the highest number)">📊 Excel</a>
            <?php endif; ?>
          </div>
        </td>
        <td style="text-align:center"><?= (int)$r['pax'] ?></td>
        <td><?= h($r['agent_name'] ?? '') ?></td>
        <td style="text-align:center">
          <?php
            $ps = $r['_ps_derived'];
            $psStyle = match($ps) {
                'Deposit'      => 'background:#fff3cd;color:#856404',
                'Balance'      => 'background:#cfe2ff;color:#0a3678',
                'Balance-Cash' => 'background:#d1ecf1;color:#0c5460',
                'Paid'         => 'background:#d1e7dd;color:#155724',
                'Cancelled'    => 'background:#f8d7da;color:#842029',
                default        => 'background:#e2e8f0;color:#475569',
            };
            $psLabel = $ps ?: 'Progress';
          ?>
          <span class="badge" style="<?= $psStyle ?>"><?= h($psLabel) ?></span>
        </td>
        <td style="text-align:center" onclick="event.stopPropagation()">
          <?php if ($r['note_count'] > 0): ?>
            <span class="badge" style="background:var(--navy-lt,#e8eef5);color:var(--navy,#1a3a5c);cursor:pointer"
                  onclick="viewNotes(<?= $r['id'] ?>, '<?= addslashes(h($r['customer_name'])) ?>')">
              <?= $r['note_count'] ?>
            </span>
          <?php else: ?>—<?php endif; ?>
        </td>
        <td style="text-align:center;white-space:nowrap" onclick="event.stopPropagation()">
          <button type="button" class="btn btn-outline btn-sm"
                  onclick="openSend(<?= $r['id'] ?>, '<?= addslashes(h($r['customer_name'])) ?>', '<?= addslashes(h($r['email'] ?? '')) ?>')">
            ✉ Send
          </button>
          <?php
            // Travel info due: arrival within PREDEP_DUE_DAYS and not sent yet → red button.
            $predep_due = $has_date && !$is_past && !$r['predep_sent'] && $r['start_ts'] - $today_ts <= PREDEP_DUE_DAYS * 86400;
          ?>
          <button type="button" class="btn btn-sm <?= $predep_due ? 'btn-red' : 'btn-outline' ?>" id="predepBtn<?= (int)$r['id'] ?>"
                  title="<?= $r['predep_sent'] ? 'Travel info sent on ' . h(date('d M Y', strtotime($r['predep_sent']))) : 'Pre-departure mail: Jambo, visa, NIC / ZIC, Ebola health form' ?>"
                  onclick="openPredep(<?= (int)$r['id'] ?>, '<?= addslashes(h($r['customer_name'])) ?>')">
            ✈ Travel info<?= $r['predep_sent'] ? ' ✓' : '' ?>
          </button>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php
$send_ajax_url = 'booked.php';
include 'includes/send_modal.php';
?>

<!-- ── Notes Modal ────────────────────────────────────────────────────────── -->
<div class="modal-overlay hidden" id="notesOverlay" style="display:none">
  <div class="modal-box" style="max-width:660px">
    <div class="modal-header">
      <h3>Notes — <span id="notesCustomer"></span></h3>
      <button type="button" class="modal-close" onclick="closeNotes()">&times;</button>
    </div>
    <div class="modal-body" id="notesBody" style="min-height:100px"></div>
  </div>
</div>

<!-- ── Travel info (pre-departure) options ───────────────────────────────── -->
<div class="modal-overlay hidden" id="predepOverlay" style="display:none">
  <div class="modal-box" style="max-width:460px">
    <div class="modal-header">
      <h3>✈ Travel info — <span id="predepCustomer"></span></h3>
      <button type="button" class="modal-close" onclick="closePredep()">&times;</button>
    </div>
    <div class="modal-body">
      <input type="hidden" id="predep_req_id">
      <label class="m-label">Language</label>
      <select id="predep_lang" class="m-input" style="margin-bottom:14px">
        <option value="it">Italiano</option><option value="en">English</option>
        <option value="fr">Français</option><option value="es">Español</option>
      </select>
      <label class="m-label">Trip includes <span style="font-weight:400;color:var(--grey-mid)">— guessed from the itinerary / folder, please check</span></label>
      <div style="display:flex;flex-direction:column;gap:6px;font-size:.82rem;margin-top:4px">
        <label><input type="checkbox" class="predep-c" value="tz"> Tanzania mainland <span style="color:var(--grey-mid)">— visa, NIC, Ebola form</span></label>
        <label><input type="checkbox" class="predep-c" value="znz"> Zanzibar <span style="color:var(--grey-mid)">— visa, ZIC, Zanzibar health form, hotel tax</span></label>
        <label><input type="checkbox" class="predep-c" value="ke"> Kenya <span style="color:var(--grey-mid)">— eTA, Kenya health insurance</span></label>
      </div>
      <div id="predepAlert" style="display:none;margin-top:12px;padding:10px 14px;border-radius:6px;font-size:.82rem;background:#ffebee;color:#c62828"></div>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn btn-outline" onclick="closePredep()">Cancel</button>
      <button type="button" class="btn btn-red" id="btnPredep" onclick="preparePredep()">Prepare email →</button>
    </div>
  </div>
</div>

<script>
const TODAY_TS = <?= $today_ts ?>;
const PREDEP_SUBJECTS = <?= json_encode(array_values(PREDEP_SUBJECTS), JSON_UNESCAPED_UNICODE) ?>;

function predepPost(params) {
  return fetch('booked.php', {
    method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body: new URLSearchParams(params).toString()
  }).then(function(r) { return r.json(); });
}

function predepAlert(msg) {
  var a = document.getElementById('predepAlert');
  a.textContent = msg || '';
  a.style.display = msg ? 'block' : 'none';
}

// Opens the options dialog with the defaults the server guesses for this booking.
function openPredep(id, customer) {
  document.getElementById('predep_req_id').value = id;
  document.getElementById('predepCustomer').textContent = customer;
  predepAlert('');
  var btn = document.getElementById('btnPredep');
  btn.disabled = true; btn.textContent = 'Loading…';
  document.getElementById('predepOverlay').style.display = 'flex';
  predepPost({action:'predeparture_email', request_id:id}).then(function(d) {
    btn.disabled = false; btn.textContent = 'Prepare email →';
    if (!d.ok) { predepAlert(d.msg); return; }
    document.getElementById('predep_lang').value = d.lang;
    document.querySelectorAll('.predep-c').forEach(function(c) { c.checked = d.countries.indexOf(c.value) >= 0; });
  }).catch(function(e) { btn.disabled = false; btn.textContent = 'Prepare email →'; predepAlert('Error: ' + e.message); });
}

function closePredep() { document.getElementById('predepOverlay').style.display = 'none'; }

// Builds the mail for the chosen language / countries and hands it to the send modal (editable there).
function preparePredep() {
  var id = document.getElementById('predep_req_id').value;
  var p = new URLSearchParams({action:'predeparture_email', request_id:id, lang:document.getElementById('predep_lang').value});
  var any = false;
  document.querySelectorAll('.predep-c').forEach(function(c) { if (c.checked) { p.append('countries[]', c.value); any = true; } });
  if (!any) { predepAlert('Tick at least one country.'); return; }
  var btn = document.getElementById('btnPredep');
  btn.disabled = true;
  predepPost(p).then(function(d) {
    btn.disabled = false;
    if (!d.ok) { predepAlert(d.msg); return; }
    closePredep();
    openSend(id, document.getElementById('predepCustomer').textContent, d.to, d.subject);
    setSendBody(d.body);
  }).catch(function(e) { btn.disabled = false; predepAlert('Error: ' + e.message); });
}

// After a send: a travel-info mail ticks that row's button.
window.onEmailSent = function(id, subject) {
  if (!PREDEP_SUBJECTS.some(function(s) { return subject.indexOf(s) === 0; })) return;
  var b = document.getElementById('predepBtn' + id);
  if (!b) return;
  b.classList.remove('btn-red'); b.classList.add('btn-outline');
  if (b.textContent.indexOf('✓') < 0) b.textContent = b.textContent.trim() + ' ✓';
  b.title = 'Travel info sent today';
};
document.querySelector('#predepOverlay .modal-box').addEventListener('click', function(e) { e.stopPropagation(); });

function updateTable() {
  const agent    = document.getElementById('filterAgent').value;
  const search   = document.getElementById('searchBox').value.toLowerCase().trim();
  const showPast = document.getElementById('showPast').checked;
  const showNone = document.getElementById('showNoDates').checked;
  let vis = 0;
  document.querySelectorAll('#bookedTable tbody tr.row-link').forEach(tr => {
    const ts      = tr.dataset.start !== '' ? parseInt(tr.dataset.start) : null;
    const hasDate = tr.dataset.hasdate === '1';
    const isPast  = ts !== null && ts < TODAY_TS;
    const agentOk = !agent || tr.dataset.agent === agent;
    const srchOk  = !search || tr.dataset.search.includes(search);
    const dateOk  = (hasDate && (!isPast || showPast)) || (!hasDate && showNone);
    const show    = agentOk && srchOk && dateOk;
    tr.style.display = show ? '' : 'none';
    if (show) vis++;
  });
  document.getElementById('rowCount').textContent = '(' + vis + ')';
}
['filterAgent','searchBox','showPast','showNoDates'].forEach(id => {
  document.getElementById(id).addEventListener('change', updateTable);
  document.getElementById(id).addEventListener('input', updateTable);
});

document.querySelector('#notesOverlay .modal-box').addEventListener('click', function(e) { e.stopPropagation(); });

function closeNotes() { document.getElementById('notesOverlay').style.display = 'none'; }

function viewNotes(id, customer) {
  document.getElementById('notesCustomer').textContent = customer;
  document.getElementById('notesBody').innerHTML = '<p style="color:var(--grey-mid);text-align:center;padding:24px">Loading…</p>';
  document.getElementById('notesOverlay').style.display = 'flex';
  fetch('booked.php', {
    method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body:'action=get_notes&request_id=' + id
  }).then(function(r) { return r.json(); }).then(function(d) {
    if (!d.ok || !d.notes.length) {
      document.getElementById('notesBody').innerHTML = '<p style="color:var(--grey-mid);text-align:center;padding:24px">No notes.</p>';
      return;
    }
    document.getElementById('notesBody').innerHTML = d.notes.map(function(n) {
      var isEmail = n.note_type === 'email_sent';
      return '<div class="note-card ' + (isEmail ? 'email-sent' : '') + '">' +
        '<div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:6px">' +
          '<div><span class="badge ' + (isEmail ? 'status-booked' : '') + '">' + (isEmail ? '📧 Email sent' : '📝 Note') + '</span>' +
          (n.subject ? '<strong style="font-size:.83rem;margin-left:8px">' + esc(n.subject) + '</strong>' : '') + '</div>' +
          '<small style="color:var(--grey-mid);flex-shrink:0;margin-left:12px">' + esc(n.created_at) + (n.user_name ? ' — ' + esc(n.user_name) : '') + '</small>' +
        '</div>' +
        (n.body ? '<div style="font-size:.8rem;color:var(--grey-dk);border-top:1px solid var(--grey-lt);padding-top:8px;max-height:180px;overflow-y:auto">' + n.body + '</div>' : '') +
      '</div>';
    }).join('');
  });
}

function esc(s) { return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }

updateTable();
</script>

<?php include 'includes/footer.php'; ?>

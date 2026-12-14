<?php
require_once 'config.php';
require_once 'dropbox_helper.php';
require_once 'notifications.php';
require_once 'includes/booking_service.php';   // bs_camel_case, bs_customer_name_error, bs_fix_name_case
require_once 'includes/lead_autoassign_service.php';   // la_record_outcome(): shadow proposal vs what the person did

// Load the HubSpot sync as a library (skips its CLI block). Gives us
// hs_mark_processed() / hs_ensure_processed_table() for the anti-reimport suppression list.
if (!defined('HS_INCLUDED')) define('HS_INCLUDED', true);
require_once __DIR__ . '/hubspot_sync.php';

$currentUser = current_user();
if (!in_array($currentUser['role_name'] ?? '', ['admin','manager'])) {
    flash('Access denied.', 'error');
    header('Location: requests.php'); exit;
}

$action    = $_POST['action']     ?? '';
$stagingId = (int)($_POST['staging_id'] ?? 0);
$db        = db();

// ─────────────────────────────────────────────────────────────────────────────
// HubSpot sync actions — do not need a staging_id, return JSON directly
// ─────────────────────────────────────────────────────────────────────────────

if ($action === 'hubspot_preview') {
    header('Content-Type: application/json');

    $days  = max(1, min(30, (int)($_POST['days'] ?? 1)));
    $since = (time() - $days * 86400) * 1000;

    try {
        $leads = hs_fetch_all($since);
    } catch (RuntimeException $e) {
        echo json_encode(['error' => $e->getMessage()]);
        exit;
    }

    // Get already-staged hubspot_ids so we can exclude them from preview
    $stagedIds = array_flip(
        $db->query("SELECT hubspot_id FROM lead_staging WHERE hubspot_id IS NOT NULL")
           ->fetchAll(PDO::FETCH_COLUMN)
    );
    // Also exclude leads already approved / merged / dismissed (never show them again)
    hs_ensure_processed_table($db);
    $processedIds = array_flip(
        $db->query("SELECT hubspot_id FROM lead_processed")->fetchAll(PDO::FETCH_COLUMN)
    );

    $preview = [];
    foreach ($leads as $lead) {
        if (isset($stagedIds[$lead['hubspot_id']]))    continue;
        if (isset($processedIds[$lead['hubspot_id']])) continue;
        $preview[] = [
            'hubspot_id'    => $lead['hubspot_id'],
            'source'        => $lead['source'],
            'customer_name' => $lead['customer_name'],
            'email'         => $lead['email'],
            'phone'         => $lead['phone'],
            'pax'           => $lead['pax'],
            'period'        => $lead['period'],
            'destination'   => $lead['destination'],
            'date'          => $lead['date_created_ms']
                                ? date('d M H:i', (int)($lead['date_created_ms'] / 1000))
                                : '—',
        ];
    }

    echo json_encode(['leads' => $preview, 'total' => count($preview)]);
    exit;
}

if ($action === 'hubspot_import') {
    header('Content-Type: application/json');

    $days        = max(1, min(30, (int)($_POST['days'] ?? 1)));
    $since       = (time() - $days * 86400) * 1000;
    $selectedIds = json_decode($_POST['selected'] ?? '[]', true);
    if (!is_array($selectedIds)) $selectedIds = [];
    $importAll   = empty($selectedIds);

    try {
        $leads = hs_fetch_all($since);
    } catch (RuntimeException $e) {
        echo json_encode(['error' => $e->getMessage()]);
        exit;
    }

    hs_ensure_table($db);

    $results = [];
    foreach ($leads as $lead) {
        if (!$importAll && !in_array($lead['hubspot_id'], $selectedIds, true)) continue;
        $result    = hs_insert_lead($db, $lead);
        $results[] = [
            'hubspot_id' => $lead['hubspot_id'],
            'name'       => $lead['customer_name'],
            'status'     => $result['status'],
            'message'    => $result['message'],
        ];
    }

    $staged  = count(array_filter($results, fn($r) => $r['status'] === 'staged'));
    $skipped = count(array_filter($results, fn($r) => $r['status'] === 'skipped'));
    echo json_encode(['results' => $results, 'staged' => $staged, 'skipped' => $skipped]);
    exit;
}

// Seller load panel "Run now" (admin): one run of the hourly automatic assignment (shadow unless LEAD_AUTOASSIGN_LIVE).
if ($action === 'autoassign_run') {
    ob_start();
    $out = ['ok' => false, 'msg' => 'Admins only.'];
    if (($currentUser['role_name'] ?? '') === 'admin') {
        @set_time_limit(300);
        try { $out = la_run($db, ['force' => true, 'trigger' => 'page']); }
        catch (Throwable $e) { $out = ['ok' => false, 'msg' => 'Run failed: ' . $e->getMessage()]; }
    }
    ob_end_clean();
    header('Content-Type: application/json');
    echo json_encode(['ok' => !empty($out['ok']), 'msg' => $out['msg']], JSON_UNESCAPED_UNICODE);
    exit;
}

// Seller load panel "Edit" (admin): share %, maximum in 7 days and pause of one seller.
if ($action === 'seller_rules_save') {
    ob_start();
    $out = ['ok' => false, 'error' => 'Admins only.'];
    if (($currentUser['role_name'] ?? '') === 'admin') {
        try {
            $out = la_rules_save($db, (int)($_POST['agent_id'] ?? 0), array_intersect_key($_POST, LA_RULE_DEFAULT),
                                 (string)($currentUser['username'] ?? ''), true);
        } catch (Throwable $e) { $out = ['ok' => false, 'error' => 'Not saved: ' . $e->getMessage()]; }
    }
    ob_end_clean();
    header('Content-Type: application/json');
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

// ─────────────────────────────────────────────────────────────────────────────

if (!$stagingId) { flash('Invalid request.','error'); header('Location: staging.php'); exit; }

$lead = $db->prepare("SELECT * FROM lead_staging WHERE id = ? LIMIT 1");
$lead->execute([$stagingId]);
$lead = $lead->fetch();
if (!$lead) { flash('Lead not found in staging.','error'); header('Location: staging.php'); exit; }

// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'approve') {

    $agentId    = (int)($_POST['agent_id']    ?? 0);
    $doNotify   = !empty($_POST['notify_agent']); // checkbox
    if (!$agentId) { flash('Please select an agent.','error'); header('Location: staging.php'); exit; }

    // Allow overriding the customer name from the form.
    // An empty field falls back to the lead's name, case-fixed like the form
    // pre-fill (fixNameCase() in staging.php). A typed name is kept as entered.
    $customerName = trim($_POST['customer_name_override'] ?? '') ?: bs_fix_name_case($lead['customer_name']);

    $dest = trim($_POST['destination'] ?? '') ?: $lead['destination'];

    // Customer name = the client only; the "(Agency-Agent)" tag belongs to the folder name.
    if ($nameErr = bs_customer_name_error($customerName)) {
        flash($nameErr . ' Fix the customer name of "' . $lead['customer_name'] . '" before approving.', 'error');
        header('Location: staging.php'); exit;
    }

    // Channel + agency (agency mandatory for channel agency, as in request_add.php).
    $channel  = $_POST['channel'] ?? '';
    $agencyId = (int)($_POST['agency_id'] ?? 0);
    if (!in_array($channel, ['agency', 'direct', 'sb', 'other'], true)) {
        flash('Please choose the channel (Agency / Direct / SB / Other).', 'error'); header('Location: staging.php'); exit;
    }
    if ($channel === 'agency') {
        $agSt = $db->prepare("SELECT id FROM agencies WHERE id = ? LIMIT 1");
        $agSt->execute([$agencyId]);
        if (!$agencyId || !$agSt->fetchColumn()) {
            flash('Please select an agency.', 'error'); header('Location: staging.php'); exit;
        }
    } else {
        $agencyId = 0;
    }

    // Blog-referral flag (direct clients only): "(Agent-EleonoraOngaro)" instead of "(Agent-Drct)".
    $directTag = ($channel === 'direct' && !empty($_POST['eleonora_ongaro'])) ? 'EleonoraOngaro' : 'Drct';

    // The folder name is built by bs_request_folder_name(). The form only sends
    // folder_name_override when the operator edited it by hand; bs_create_request()
    // validates it (exactly one "(…)" tag).
    $folderOverride = trim($_POST['folder_name_override'] ?? '');

    // Dropbox folder → INSERT → notify (includes/booking_service.php). The operator has
    // already reviewed the duplicate flags in the drawer, and the lead itself sits in
    // lead_staging (it would match itself), so the service's duplicate check is skipped.
    $res = bs_create_request($db, [
        'date_received'   => $lead['date_received'],
        'customer_name'   => $customerName,
        'email'           => $lead['email'] ?? '',
        'whatsapp'        => $lead['phone'] ?? '',
        'source'          => $lead['source'],
        'channel'         => $channel,
        'agency_id'       => $agencyId ?: '',
        'agent_id'        => $agentId,
        'destination'     => $dest ?? '',
        'period'          => $lead['period'] ?? '',
        'pax'             => $lead['pax'] ?? '',
        'status'          => 'Inquiry',
        'initial_request' => $lead['initial_request'] ?? '',
        'notes'           => $lead['notes'] ?? '',
    ], [
        'dup_override'             => true,
        'notify_agent'             => $doNotify,
        'creator_user_id'          => (int)($currentUser['id'] ?? 0),
        'direct_tag'               => $directTag,
        'folder_name'              => $folderOverride,
        'initial_request_optional' => true,
    ]);
    if (!$res['ok']) {
        foreach ($res['errors'] as $er) flash($er, 'error');
        header('Location: staging.php'); exit;
    }

    $newId      = $res['request_id'];
    $folderName = $res['folder_name'];
    $notif      = $res['notify'];
    hs_mark_processed($db, $lead['hubspot_id'] ?? null, 'approved', $customerName);
    la_record_outcome($db, $stagingId, 'approved', $agentId, $newId);
    $db->prepare("DELETE FROM lead_staging WHERE id = ?")->execute([$stagingId]);

    // ── Check for email duplicate (warn only, request already created) ────────
    $emailWarnMsg = '';
    if (!empty($lead['email'])) {
        $dupCheck = $db->prepare(
            "SELECT id, customer_name FROM requests WHERE LOWER(email) = LOWER(?) AND id != ? LIMIT 3"
        );
        $dupCheck->execute([$lead['email'], $newId]);
        $dupRows = $dupCheck->fetchAll();
        if ($dupRows) {
            $names = implode(', ', array_map(fn($r) => "{$r['customer_name']} (#{$r['id']})", $dupRows));
            $emailWarnMsg = " — ⚠ Email already on file: {$names}";
        }
    }

    flash("Lead approved — Request #{$newId} created. Dropbox folder: {$folderName}"
        . ($notif['sent'] ? " — ✉ Notification sent to agent." : '')
        . $emailWarnMsg);
    if ($notif['error']) flash('⚠ ' . htmlspecialchars($notif['error']), 'error');
    if ($emailWarnMsg)   flash(htmlspecialchars($emailWarnMsg), 'error');

    header("Location: request_view.php?id=$newId"); exit;

// ─────────────────────────────────────────────────────────────────────────────
} elseif ($action === 'merge') {

    $targetId = (int)($_POST['target_request_id'] ?? 0);
    $doNotify = !empty($_POST['notify_owner']); // checkbox
    if (!$targetId) { flash('Please enter a valid Request ID.','error'); header('Location: staging.php'); exit; }

    $target = $db->prepare("SELECT * FROM requests WHERE id = ? LIMIT 1");
    $target->execute([$targetId]);
    $target = $target->fetch();
    if (!$target) { flash("Request #$targetId not found.",'error'); header('Location: staging.php'); exit; }

    // Append this lead's initial request to the target's notes AND initial_request
    $append  = "\n\n--- Merged from HubSpot (ID: {$lead['hubspot_id']}) ---\n";
    $append .= $lead['initial_request'] ?? '';
    $newNotes    = ($target['notes'] ?? '') . $append;
    $newInitReq  = ($target['initial_request'] ?? '') . $append;

    $db->prepare("UPDATE requests SET notes = ?, initial_request = ? WHERE id = ?")
       ->execute([$newNotes, $newInitReq, $targetId]);
    hs_mark_processed($db, $lead['hubspot_id'] ?? null, 'merged', $lead['customer_name'] ?? '');
    la_record_outcome($db, $stagingId, 'merged', null, $targetId);
    $db->prepare("DELETE FROM lead_staging WHERE id = ?")->execute([$stagingId]);

    $notif = notify_agent_duplicate_lead($db, $targetId, $lead, $doNotify);

    // ── Append duplicate lead details to the target's CustomerInfo.txt ────────
    $dropboxMsg = '';
    if (!empty($target['practice_code'])) {
        try {
            $token      = dropbox_get_access_token();
            $folderPath = dropbox_find_folder($token, $target['practice_code'])
                       ?? (DROPBOX_BASE_PATH . '/' . $target['practice_code']);
            $filePath   = $folderPath . '/CustomerInfo.txt';

            $existing = dropbox_download_text($token, $filePath) ?? '';
            $block    = "\r\n\r\n--- Duplicate Lead Merged (" . date('d M Y H:i') . ") ---\r\n"
                      . format_duplicate_lead_block($lead);
            dropbox_upload_text($token, $filePath, $existing . $block);
            $dropboxMsg = ' Logged in CustomerInfo.txt.';
        } catch (RuntimeException $e) {
            error_log("[merge] CustomerInfo.txt append failed for request #{$targetId}: " . $e->getMessage());
            $dropboxMsg = ' ⚠ Could not update CustomerInfo.txt.';
        }
    }

    flash("Lead merged into Request #{$targetId}."
        . ($notif['sent'] ? " — ✉ Notification sent to request owner." : '')
        . $dropboxMsg);
    if ($notif['error']) flash('⚠ ' . htmlspecialchars($notif['error']), 'error');

    header("Location: request_view.php?id=$targetId"); exit;

// ─────────────────────────────────────────────────────────────────────────────
} elseif ($action === 'dismiss') {

    $targetId = (int)($_POST['target_request_id'] ?? 0);
    $doNotify = !empty($_POST['notify_owner']); // checkbox

    $notif = ['sent' => false, 'error' => null];
    if ($targetId && $doNotify) {
        $notif = notify_agent_duplicate_lead($db, $targetId, $lead, $doNotify, false);
    }

    hs_mark_processed($db, $lead['hubspot_id'] ?? null, 'dismissed', $lead['customer_name'] ?? '');
    la_record_outcome($db, $stagingId, 'dismissed', null, $targetId ?: null);
    $db->prepare("DELETE FROM lead_staging WHERE id = ?")->execute([$stagingId]);

    flash('Lead dismissed.' . ($notif['sent'] ? ' — ✉ Notification sent to agent.' : ''), 'success');
    if ($notif['error']) flash('⚠ ' . htmlspecialchars($notif['error']), 'error');
    header('Location: staging.php'); exit;

} else {
    flash('Unknown action.', 'error');
    header('Location: staging.php'); exit;
}

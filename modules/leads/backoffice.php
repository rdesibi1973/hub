<?php
/**
 * backoffice.php — Hub BackOffice (replaces the Java desktop tool, incrementally).
 *
 * Feature 1: Change booking status.
 *   Renames the Dropbox folder server-side (Dropbox API) and updates the DB
 *   (practice_code, dropbox_url, status, payment_status) in one atomic action.
 *   No local Dropbox sync / Java runtime needed — works from any browser.
 *
 * Handles private safaris and group bookings. A group carries its status tag on
 * the shared parent folder: changing a group renames that parent and updates
 * every request in the group (status, payment_status and each sub-booking's
 * dropbox_url), since the subfolders move with the parent.
 */
require_once 'config.php';
require_once 'includes/folder_parser.php';
require_once 'includes/safari_check.php';
require_once 'includes/ck_lib.php';
require_once 'includes/postpone_lib.php';
require_once 'includes/booking_service.php';
require_once 'includes/folder_service.php';   // folder_rename, bo_do_rename, bo_status_from_name
$pageTitle = 'BackOffice';
$db = db();

// ── Access: all staff since 7 Oct 2026 (was admin + manager) ──────────────────
$currentUser = current_user();

// Column that records the pre-confirmation state so a confirm can be rolled back.
// Created lazily (MySQL: no IF NOT EXISTS) so the listing query can always read it.
try { $db->exec("ALTER TABLE requests ADD COLUMN pre_confirm_json TEXT NULL DEFAULT NULL"); }
catch (PDOException $ignored) {}
pp_ensure_schema($db);   // postponement columns (read by the listing below)

// ── Target status → folder tag + DB status/payment_status ─────────────────────
// Mirrors the Java tool and api_rename_folder.php. A null 'ps' clears payment_status.
$STATUS_MAP = [
    'Progress'     => ['tag' => 'PROGRESS',     'status' => 'Booked',      'ps' => null],
    'Provisional'  => ['tag' => 'PROVISIONAL',  'status' => 'Provisional', 'ps' => null],
    'Deposit'      => ['tag' => 'DEPOSIT',      'status' => 'Booked',      'ps' => 'Deposit'],
    'Balance'      => ['tag' => 'BALANCE',      'status' => 'Booked',      'ps' => 'Balance'],
    'Balance-Cash' => ['tag' => 'BALANCE-CASH', 'status' => 'Booked',      'ps' => 'Balance-Cash'],
    'Paid'         => ['tag' => 'PAID',         'status' => 'Booked',      'ps' => 'Paid'],
    'Cancelled'    => ['tag' => 'CANCELLED',    'status' => 'Cancelled',   'ps' => null],
];

// Existing folder tags to detect + replace (longest / most specific first).
$KNOWN_TAGS = ['_BALANCE-CASH','_BALANCE_CASH','_BALANCE','_DEPOSIT','_PAID',
               '_PROGRESS','_CONFIRMED','_PROVISIONAL','_CANCELLED'];

/**
 * Build the new folder name: replace the current status tag in place (keeping any
 * trailing marker such as _CK), or append the new tag if none is present.
 */
function bo_new_folder_name(string $folder, string $newTag, array $knownTags): string {
    foreach ($knownTags as $tag) {
        if (stripos($folder, $tag) !== false) {
            return str_ireplace($tag, '_' . $newTag, $folder);
        }
    }
    return $folder . '_' . $newTag;
}

// Free rename / status sync: folder_rename(), bo_do_rename(), bo_status_from_name()
// live in includes/folder_service.php, shared with the Agent API (rename_folder).

// Confirm Safari helpers (bo_confirmed_name, bo_grp_*, bo_booking_email, …) live in
// includes/booking_service.php, shared with the Agent API.
$CONFIRM_DESTINATIONS = bs_confirm_destinations();
$CONFIRM_MONTHS       = bs_confirm_months();

/**
 * Re-group a confirmed booking that was filed under the wrong grouping: move ONLY
 * this booking's Dropbox folder and sync the DB. $targetGrp === '' → make it a
 * private (top-level) safari; otherwise it becomes a member of that GRP (the GRP
 * folder is created if it does not exist). GRP siblings are left untouched.
 *
 * The customer folder name (practice_code) is preserved — only its parent changes.
 */
function bo_do_regroup(PDO $db, string $token, array $r, string $targetGrp): array {
    $base = '/001_Safari';
    $cust = trim($r['practice_code'] ?? '');
    if ($cust === '') {
        return ['ok' => false, 'msg' => 'This booking has no customer folder (practice_code) to move.'];
    }

    // Where the folder is now: trust dropbox_url, fall back to group_folder/practice_code.
    $curPath = bo_path_from_url($r['dropbox_url'] ?? '');
    if ($curPath === '') {
        $oldGrp  = trim($r['group_folder'] ?? '');
        $curPath = $base . '/' . ($oldGrp !== '' ? $oldGrp . '/' : '') . $cust;
    }

    if ($targetGrp === '') {
        $newParent = $base;
        $newGroup  = null;
    } else {
        $newParent = $base . '/' . $targetGrp;
        $newGroup  = $targetGrp;
        dropbox_create_folder($token, $newParent, false); // idempotent: makes a new GRP, no-op if it exists
    }
    $newPath = $newParent . '/' . $cust;

    // Imported group (practice_code = group_folder): the folder is the group itself,
    // so "into its own group" would nest it inside itself, and "private" is a DB-only change.
    $selfGrp = trim($r['group_folder'] ?? '') === $cust;
    if ($selfGrp && $newGroup !== null && strcasecmp($newGroup, $cust) === 0) {
        return ['ok' => false, 'msg' => 'The booking is already in that location — nothing to change.'];
    }

    if (strcasecmp($newPath, $curPath) === 0) {
        if ($selfGrp && $newGroup === null) {
            $db->prepare("UPDATE requests SET group_folder = NULL WHERE id = ?")->execute([(int)$r['id']]);
            return ['ok' => true, 'msg' => '✔ ' . ($r['customer_name'] ?? 'Booking') . ': now private (no group) — folder not moved.'];
        }
        return ['ok' => false, 'msg' => 'The booking is already in that location — nothing to change.'];
    }

    $oldParent = rtrim(substr($curPath, 0, (int)strrpos($curPath, '/')), '/');

    dropbox_move_folder($token, $curPath, $newPath); // 409 conflict (name clash) throws → caller reports it

    $db->prepare("UPDATE requests SET group_folder = ?, dropbox_url = ? WHERE id = ?")
       ->execute([$newGroup, bo_url_from_path($newPath), (int)$r['id']]);

    $msg = '✔ ' . ($r['customer_name'] ?? 'Booking') . ': moved to '
         . ($newGroup !== null ? 'group “' . $newGroup . '”' : 'private (no group)') . '.';

    // If it came out of a GRP that is now empty, flag the orphan folder (do not auto-delete).
    $wasGrp = trim($r['group_folder'] ?? '') !== '';
    if ($wasGrp && $oldParent !== $base && strcasecmp($oldParent, $newParent) !== 0) {
        try {
            if (count(dropbox_list_folder($token, $oldParent)) === 0) {
                $msg .= ' The old group folder “' . basename($oldParent)
                      . '” has no sub-folders left — delete it in Dropbox if it is no longer needed.';
            }
        } catch (Throwable $e) { /* advisory only — ignore */ }
    }
    return ['ok' => true, 'msg' => $msg];
}

// ── AJAX: "✉ Mail" on a row (send_modal.php) — sent from the logged-in user ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_email') {
    require_once 'includes/mail_helper.php';
    header('Content-Type: application/json');
    set_time_limit(60);
    ob_start();
    try {
        $reqId   = (int)($_POST['request_id'] ?? 0);
        $to      = trim($_POST['to']      ?? '');
        $subject = trim($_POST['subject'] ?? '');
        $body    = trim($_POST['body']    ?? '');
        if (!$to || !$subject || !$body) {
            ob_end_clean(); echo json_encode(['ok'=>false,'msg'=>'Missing required fields.']); exit;
        }
        $stmt = $db->prepare("SELECT id FROM requests WHERE id = ?");
        $stmt->execute([$reqId]);
        if (!$stmt->fetchColumn()) { ob_end_clean(); echo json_encode(['ok'=>false,'msg'=>'Request not found.']); exit; }
        $stmt = $db->prepare("SELECT email, full_name FROM users WHERE id = ?");
        $stmt->execute([(int)$currentUser['id']]);
        $me        = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $fromName  = trim($me['full_name'] ?? '') ?: 'Savannah Explorers';
        $fromEmail = trim($me['email'] ?? '');
        if (!$fromEmail) {
            ob_end_clean(); echo json_encode(['ok'=>false,'msg'=>'Your user account has no email address — set it in your profile.']); exit;
        }
        $attachments = [];
        if (!empty($_FILES['attachments']['name'][0])) {
            foreach ($_FILES['attachments']['name'] as $i => $name) {
                if ($_FILES['attachments']['error'][$i] === UPLOAD_ERR_OK) {
                    $attachments[] = ['tmp_path' => $_FILES['attachments']['tmp_name'][$i], 'name' => $name];
                }
            }
        }
        $sent = send_hub_email($to, $subject, $body, $fromName, $fromEmail, $fromEmail, $attachments);
        ob_end_clean();
        if ($sent) {
            log_email_note($db, $reqId, (int)$currentUser['id'], $subject, $body);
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

// ── Actions: change status / free rename ──────────────────────────────────────
$act = $_POST['action'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($act, ['change_status', 'rename'], true)) {
    $reqId = (int)($_POST['request_id'] ?? 0);

    $stmt = $db->prepare("SELECT id, customer_name, practice_code, group_folder, dropbox_url, status, payment_status
                          FROM requests WHERE id = ?");
    $stmt->execute([$reqId]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($act === 'rename') {
        // Free rename: validation, Dropbox + DB, CK tracker, timeline — includes/folder_service.php.
        // The form renames the group parent for a group (prefilled with group_folder, "GROUP:" confirm) → scope group.
        $res = folder_rename($db, $reqId, (string)($_POST['new_name'] ?? ''), (int)($currentUser['id'] ?? 0) ?: null,
                             ['current_path' => (string)($_POST['current_path'] ?? ''), 'rename_files' => !empty($_POST['rename_files']),
                              'scope' => ($r && trim((string)($r['group_folder'] ?? '')) !== '') ? 'group' : '']);
        flash($res['msg'], $res['ok'] ? 'info' : 'error');
        // Folder moved outside the Hub: reopen the form with the "Current Dropbox path" field.
        if (!$res['ok'] && (!empty($res['not_found']) || trim((string)($_POST['current_path'] ?? '')) !== '')) {
            $_SESSION['bo_relink'] = ['id' => $reqId, 'new_name' => (string)($_POST['new_name'] ?? ''),
                                      'current_path' => (string)($_POST['current_path'] ?? ''),
                                      'candidates' => $res['candidates'] ?? []];
        }
    } elseif (!$r) {
        flash('Request not found.', 'error');
    } elseif (($folder = ($isGrp = trim($r['group_folder'] ?? '') !== '')
                       ? trim($r['group_folder'])
                       : trim($r['practice_code'] ?? '')) === '') {
        // tag lives on the parent for a group, on the folder itself for a private safari.
        flash('This request has no folder to rename.', 'error');
    } else {
        // change_status: the new folder name + status come from the target status.
        $newFolder = '';
        $newStatus = null; $newPs = null; $setStatus = false;
        $ok = true;

        $target = trim($_POST['new_status'] ?? '');
        if (!isset($STATUS_MAP[$target])) { flash('Invalid target status.', 'error'); $ok = false; }
        elseif (!$isGrp && $STATUS_MAP[$target]['status'] === 'Booked'
                && stripos($folder, '_START') === false) {
            // A booking becomes Booked only through Confirm Safari (dates in the
            // name, move to 001_Safari, booking email) — never by a bare retag.
            flash('"' . $folder . '" is not confirmed yet (no dates in the folder name). '
                . 'Use "✅ Confirm Safari…" to confirm it.', 'error');
            $ok = false;
        }
        else {
            $newFolder = bo_new_folder_name($folder, $STATUS_MAP[$target]['tag'], $KNOWN_TAGS);
            $newStatus = $STATUS_MAP[$target]['status'];
            $newPs     = $STATUS_MAP[$target]['ps'];
            $setStatus = true;
        }

        if ($ok && strcmp($newFolder, $folder) === 0) {
            flash('The new name is identical — nothing to change.', 'error'); $ok = false;
        }

        // Out of _PROGRESS: the booking check must have passed (includes/booking_gate_service.php).
        $gate = null;
        if ($ok) {   // a group too: one check on the parent, shared by the members (24 Nov 2026)
            require_once 'includes/booking_gate_service.php';
            $gate = booking_gate_check($db, (int)$r['id'], $folder, $newFolder, (int)($currentUser['id'] ?? 0) ?: null);
            if ($gate['refused']) { flash(booking_gate_message($gate), 'error'); $ok = false; }
        }

        if ($ok) {
            require_once 'dropbox_helper.php';
            try {
                $token = dropbox_get_access_token();
                $res   = bo_do_rename($db, $token, $r, $isGrp, $folder, $newFolder, $newStatus, $newPs, $setStatus);
                if ($res['ok']) {
                    fs_rename_record($db, (int)$r['id'], $isGrp, $folder, $newFolder,
                                     $setStatus ? $newStatus : null, (int)($currentUser['id'] ?? 0) ?: null);
                    if (!empty($gate['gated']) && !in_array($gate['state'], ['passed', 'overridden'], true)) $res['msg'] .= ' ⚠ ' . $gate['reason'];
                }
                flash($res['msg'], $res['ok'] ? 'info' : 'error');
            } catch (Throwable $e) {
                flash('Dropbox/DB error — nothing was changed: ' . $e->getMessage(), 'error');
            }
        }
    }
    // Re-link needed: show the row here, whatever page the rename came from.
    if (!empty($_SESSION['bo_relink']) && $r) {
        header('Location: backoffice.php?' . http_build_query(['q' => $r['customer_name'] ?? '', 'root' => 'All']));
        exit;
    }
    // Rename posted from the Payments page: go back there with its filters.
    if (($_POST['return_to'] ?? '') === 'payments') {
        parse_str((string)($_POST['return_qs'] ?? ''), $rq);
        $rq = array_intersect_key($rq, array_flip(['agent', 'status', 'window', 'q']));
        header('Location: payments.php' . ($rq ? '?' . http_build_query($rq) : ''));
        exit;
    }
    $qs = array_filter([
        'q'        => trim($_POST['q'] ?? ''),
        'root'     => trim($_POST['root'] ?? ''),
        'in_files' => !empty($_POST['in_files']) ? '1' : '',
    ], fn($x) => $x !== '');
    header('Location: backoffice.php' . ($qs ? '?' . http_build_query($qs) : ''));
    exit;
}

// ── Action: re-group a booking (fix a wrong private/GRP confirmation) ──────────
// ── Reschedule (new dates) / Postpone (no dates yet) — includes/postpone_lib.php ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['reschedule', 'postpone'], true)) {
    $st = $db->prepare("SELECT * FROM requests WHERE id = ?");
    $st->execute([(int)($_POST['request_id'] ?? 0)]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    try {
        if (!$r) throw new RuntimeException('Request not found.');
        if (trim($r['group_folder'] ?? '') !== '') throw new RuntimeException('Group bookings cannot be rescheduled/postponed here yet.');
        require_once 'dropbox_helper.php';
        $uid   = (int)($currentUser['id'] ?? 0) ?: null;
        $uname = trim($currentUser['full_name'] ?? '');
        $res = $_POST['action'] === 'reschedule'
            ? pp_reschedule($db, $r, [strtoupper(trim($_POST['cs_start'] ?? '')), strtoupper(trim($_POST['cs_mid'] ?? 'NA')),
                                      strtoupper(trim($_POST['cs_mid2'] ?? 'NA')), strtoupper(trim($_POST['cs_end'] ?? ''))],
                            $CONFIRM_MONTHS, $uid, $uname)
            : pp_postpone($db, $r, trim($_POST['pp_until'] ?? ''), $uid, $uname);
    } catch (Throwable $e) {
        $res = ['ok' => false, 'msg' => 'Dropbox/DB error — ' . $e->getMessage()];
    }
    flash($res['msg'], $res['ok'] ? 'info' : 'error');
    if (!empty($res['email'])) $_SESSION['bo_mail'] = $res['email'];   // opened after the redirect
    // The folder name changed: come back searching by customer name.
    $back = http_build_query(['q' => $r['customer_name'] ?? '', 'root' => 'All']);
    header('Location: backoffice.php?' . $back); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'regroup') {
    $reqId = (int)($_POST['request_id'] ?? 0);
    $type  = trim($_POST['regroup_type'] ?? 'private');   // private | grp
    $grp   = trim($_POST['target_grp'] ?? '');

    $stmt = $db->prepare("SELECT id, customer_name, practice_code, group_folder, dropbox_url, status, payment_status
                          FROM requests WHERE id = ?");
    $stmt->execute([$reqId]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$r) {
        flash('Request not found.', 'error');
    } elseif ($type === 'grp' && $grp === '') {
        flash('Enter or pick a group folder name.', 'error');
    } elseif ($type === 'grp' && preg_match('#[\\\\/:*?"<>|]#', $grp)) {
        flash('Invalid characters in the group name (\\ / : * ? " < > | are not allowed).', 'error');
    } else {
        require_once 'dropbox_helper.php';
        try {
            $token = dropbox_get_access_token();
            $res   = bo_do_regroup($db, $token, $r, $type === 'grp' ? $grp : '');
            flash($res['msg'], $res['ok'] ? 'info' : 'error');
        } catch (Throwable $e) {
            flash('Dropbox/DB error — nothing was changed: ' . $e->getMessage(), 'error');
        }
    }
    $qs = array_filter([
        'q'        => trim($_POST['q'] ?? ''),
        'root'     => trim($_POST['root'] ?? ''),
        'in_files' => !empty($_POST['in_files']) ? '1' : '',
    ], fn($x) => $x !== '');
    header('Location: backoffice.php' . ($qs ? '?' . http_build_query($qs) : ''));
    exit;
}

// ── Confirm Safari: preview (build name + checks) / commit (move + DB) ────────
// The logic lives in includes/booking_service.php (shared with the Agent API).
$previewFor  = 0;      // request_id whose inline preview panel to render
$previewData = null;   // ['new_name','errors','checks','dates']

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array($_POST['action'] ?? '', ['confirm_preview', 'confirm_safari'], true)) {

    $reqId   = (int)($_POST['request_id'] ?? 0);
    $action  = $_POST['action'];
    $proceed = !empty($_POST['cs_proceed']);                           // "Proceed anyway" override

    // Preserve the search context so the list re-renders / the redirect returns here.
    $_GET['q']        = trim($_POST['q'] ?? '');
    $_GET['root']     = trim($_POST['root'] ?? '2026');
    $_GET['in_files'] = !empty($_POST['in_files']) ? '1' : '';
    $backQs = http_build_query(array_filter(['q'=>$_GET['q'], 'root'=>$_GET['root'], 'in_files'=>$_GET['in_files']]));

    $plan = bs_confirm_plan($db, $reqId, [
        'start'   => $_POST['cs_start']   ?? '',
        'mid'     => $_POST['cs_mid']     ?? '',
        'mid2'    => $_POST['cs_mid2']    ?? '',
        'end'     => $_POST['cs_end']     ?? '',
        'dest'    => $_POST['cs_dest']    ?? '',
        'grp'     => $_POST['cs_grp']     ?? 'NONE',
        'grpcode' => $_POST['cs_grpcode'] ?? '',
        'grpmain' => $_POST['cs_grpmain'] ?? '',
        'grp_program' => $_POST['cs_grpprog'] ?? '',
        'reopen_lost' => !empty($_POST['cs_reopen']),   // Lost request: the user agreed to reopen it (JS confirm)
        'program_id'  => $_POST['cs_program'] ?? 0,      // confirmed itinerary program when there are several
    ]);

    if (!$plan['found']) {
        flash($plan['error'], 'error');
        header('Location: backoffice.php' . ($backQs ? '?' . $backQs : '')); exit;
    }

    if ($plan['errs']) {
        // Hard format error — show it in the inline panel, move nothing.
        $previewFor  = $reqId;
        $previewData = ['new_name' => $plan['new_name'], 'errors' => $plan['errs'], 'checks' => [],
                        'fields' => $plan['fields'], 'block' => true, 'can_override' => false, 'grps' => []];
        // fall through to render
    } elseif ($action === 'confirm_safari'
              && ($missingAcc = bs_checks_unaccepted($ckNow = bs_confirm_checks($plan), (array)($_POST['cs_accept'] ?? [])))) {
        // Checks are blocking: every non-green check must be accepted. Re-show the panel.
        $previewFor  = $reqId;
        $previewData = [
            'new_name' => bs_confirm_display_name($plan), 'errors' => [], 'checks' => $ckNow,
            'fields' => $plan['fields'], 'block' => $plan['block'], 'can_override' => $plan['can_override'],
            'grps' => $plan['grps'], 'grp_rename' => $plan['grp_rename'], 'accepted' => (array)($_POST['cs_accept'] ?? []),
            'accept_msg' => count($missingAcc) . ' check(s) not accepted — tick "Accept" on each one (or fix it), then confirm.',
            'programs' => bs_confirm_programs($db, $reqId)['candidates'], 'program_id' => $plan['program_id'],
        ];
    } elseif ($action === 'confirm_safari') {
        // ── COMMIT (all checks accepted) ──────────────────────────────────────
        $res = bs_confirm_commit($db, $plan, $proceed);
        flash($res['msg'], $res['ok'] ? 'info' : 'error');
        $qsParts = $backQs;
        if ($res['ok']) {
            // open the booking email after redirect
            $qsParts .= ($qsParts ? '&' : '') . 'mail_for=' . $reqId . '&mail_action=' . rawurlencode($plan['grp_action']);
        }
        header('Location: backoffice.php' . ($qsParts ? '?' . $qsParts : '')); exit;
    } else {
        // ── PREVIEW: run non-blocking QC + GRP checks, render inline ───────────
        $previewFor  = $reqId;
        $previewData = [
            'new_name'     => bs_confirm_display_name($plan),
            'errors'       => [],
            'checks'       => bs_confirm_checks($plan),
            'fields'       => $plan['fields'],
            'block'        => $plan['block'],
            'can_override' => $plan['can_override'],
            'grps'         => $plan['grps'],
            'grp_rename'   => $plan['grp_rename'],
            'programs'     => bs_confirm_programs($db, $reqId)['candidates'],   // several itinerary programs: choose the confirmed one
            'program_id'   => $plan['program_id'],
        ];
    }
}

// ── Rollback a confirmation: move the folder back to its source and restore DB ─
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'rollback_confirm') {
    $reqId  = (int)($_POST['request_id'] ?? 0);
    $backQs = http_build_query(array_filter([
        'q'        => trim($_POST['q'] ?? ''),
        'root'     => trim($_POST['root'] ?? ''),
        'in_files' => !empty($_POST['in_files']) ? '1' : '',
    ], fn($x) => $x !== ''));

    // Logic in includes/booking_service.php (shared with the Agent API rollback_booking).
    $res = bs_rollback($db, $reqId, true);
    flash($res['msg'], $res['ok'] ? 'info' : 'error');
    header('Location: backoffice.php' . ($backQs ? '?' . $backQs : '')); exit;
}

// ── Post-confirm booking email (GET, right after a successful confirmation) ────
$bookingEmail = null;   // ['to','cc','subject','body','request_id'] when set
if (($_GET['mail_for'] ?? '') !== '') {
    $mid  = (int)$_GET['mail_for'];
    $mact = strtoupper($_GET['mail_action'] ?? 'NONE');
    $ms   = $db->prepare("SELECT id, customer_name, practice_code, group_folder, agent_id FROM requests WHERE id = ?");
    $ms->execute([$mid]);
    $mr = $ms->fetch(PDO::FETCH_ASSOC);
    if ($mr) {
        // Agent in Cc — except agents who already get it another way (Roberto).
        $agentEmail = booking_cc_agent_email($db, $mr['agent_id'] ?? null);
        $grpMain = '';
        $folder  = trim($mr['practice_code'] ?? '');
        if     ($mact === 'ADD')    { $grpMain = trim($mr['group_folder'] ?? ''); }
        elseif ($mact === 'CREATE') { $folder  = trim($mr['group_folder'] ?? '') ?: $folder; }
        $bookingEmail = bo_booking_email($folder, $agentEmail, $grpMain, trim($currentUser['full_name'] ?? ''));
        $bookingEmail['request_id'] = $mid;
    }
}
// Reschedule / Postpone leave their booking-team email in the session.
if (!$bookingEmail && !empty($_SESSION['bo_mail']) && is_array($_SESSION['bo_mail'])) {
    $bookingEmail = $_SESSION['bo_mail'];
    unset($_SESSION['bo_mail']);
}
// Rename failed because the folder was moved outside the Hub: that row's Rename form
// opens with the "Current Dropbox path" field (re-link).
$boRelink = (!empty($_SESSION['bo_relink']) && is_array($_SESSION['bo_relink'])) ? $_SESSION['bo_relink'] : null;
unset($_SESSION['bo_relink']);

// ── Search ────────────────────────────────────────────────────────────────────
// Folder-root filter: which Dropbox root the request's folder lives in
// (matched literally against dropbox_url). 'All' removes the restriction.
$ROOT_MAP = [
    '2026'       => '/home/2026/',
    '001_Safari' => '/home/001_Safari/',
];
// Contracts are NOT bookings — they live only as Dropbox folders under this root.
// Selecting "Contracts" searches Dropbox directly (recursively, subfolders included)
// instead of the requests table. Keep in sync with the old Java BackOffice.
$CONTRACTS_ROOT = '/000_Contracts';

$q       = trim($_GET['q'] ?? '');
$root    = $_GET['root'] ?? '2026';
$inFiles = !empty($_GET['in_files']);   // search file names inside the folders (Dropbox)
// root=Progress is the "Booking in PROGRESS" list (button in the header), not a folder filter. As a root
// value it is kept by every form / redirect of this page, so after a status change the list comes back.
if ($root !== 'All' && $root !== 'Contracts' && $root !== 'Progress' && !isset($ROOT_MAP[$root])) $root = '2026';
$isProgress = ($root === 'Progress');

$rows          = [];   // booking rows (from requests table)
$contractRows  = [];   // contract folders (from Dropbox search)
$fileHits      = [];   // request id => [file, …]   (file-name search)
$orphanFiles   = [];   // matched files not inside any known booking folder
$searchError   = '';
$isContracts   = ($root === 'Contracts');

if ($isProgress) {
    // ── Booking in PROGRESS: confirmed folders in 001_Safari whose own folder (the GRP folder for a group)
    //    still carries _PROGRESS, i.e. no payment tag yet. Trips not ended first (by start date), then ended
    //    ones (still _PROGRESS after the trip: to fix), then undated.
    $stmt = $db->prepare(
        "SELECT r.id, r.customer_name, r.email, r.practice_code, r.group_folder, r.status, r.lost_reason, r.payment_status,
                r.dropbox_url, r.pre_confirm_json, r.postpone_until, a.name AS agent_name
         FROM requests r LEFT JOIN agents a ON a.id = r.agent_id
         WHERE LOCATE(?, r.dropbox_url) > 0
           AND COALESCE(r.status, '') NOT IN ('Cancelled', 'Lost')
           AND LOCATE('_PROGRESS', UPPER(IF(TRIM(COALESCE(r.group_folder, '')) <> '', r.group_folder, r.practice_code))) > 0");
    $stmt->execute([$ROOT_MAP['001_Safari']]);
    $today = date('Y-m-d');
    $rows  = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$pr) {
        $d = parse_folder_dates(get_date_folder($pr));
        $pr['_start'] = $d['start_date'] ?: ($d['end_date'] ?: '');
        $pr['_group'] = !$pr['_start'] ? 2 : (($d['end_date'] ?: $pr['_start']) < $today ? 1 : 0);
    }
    unset($pr);
    usort($rows, function ($a, $b) {
        if ($a['_group'] !== $b['_group']) return $a['_group'] <=> $b['_group'];
        $c = strcmp($a['_start'], $b['_start']);                 // ended trips: most recent first
        return ($a['_group'] === 1 ? -$c : $c) ?: ((int)$a['id'] <=> (int)$b['id']);
    });
    $progressEnded = count(array_filter($rows, fn($r) => $r['_group'] === 1));
} elseif ($q !== '' && $inFiles) {
    // ── File-name search: find files in Dropbox, then map each to the booking
    //    whose folder (practice_code / group_folder) appears in the file's path.
    //    The status/root DB filters are NOT applied: the folder was found directly.
    require_once 'dropbox_helper.php';
    $scope = $isContracts ? $CONTRACTS_ROOT
           : (isset($ROOT_MAP[$root]) ? rtrim(substr($ROOT_MAP[$root], strlen('/home')), '/') : '');
    try {
        $token = dropbox_get_access_token();
        $files = dropbox_search_files($token, $q, $scope, 100);
    } catch (Throwable $e) {
        $files       = [];
        $searchError = 'Dropbox search failed: ' . $e->getMessage();
    }

    // Folder segments of every matched file's path (root and file name excluded).
    $segs = [];
    foreach ($files as $i => $f) {
        $parts = array_values(array_filter(explode('/', $f['path']), 'strlen'));
        $files[$i]['dirs'] = array_slice($parts, 1, -1);
        foreach ($files[$i]['dirs'] as $d) $segs[mb_strtolower($d)] = $d;
    }

    // lowercase folder name => [request id, …], by booking folder and by GRP folder
    $byFolder = ['practice_code' => [], 'group_folder' => []];
    if (!$isContracts && $segs) {
        $in   = implode(',', array_fill(0, count($segs), '?'));
        $vals = array_values($segs);
        $stmt = $db->prepare(
            "SELECT r.id, r.customer_name, r.email, r.practice_code, r.group_folder, r.status, r.lost_reason, r.payment_status,
                    r.dropbox_url, r.pre_confirm_json, r.postpone_until, a.name AS agent_name
             FROM requests r LEFT JOIN agents a ON a.id = r.agent_id
             WHERE r.practice_code IN ($in) OR r.group_folder IN ($in)
             ORDER BY r.id DESC LIMIT 60");
        $stmt->execute(array_merge($vals, $vals));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = $r;
            foreach (['practice_code', 'group_folder'] as $col) {
                $k = mb_strtolower(trim($r[$col] ?? ''));
                if ($k !== '') $byFolder[$col][$k][] = (int)$r['id'];
            }
        }
    }

    foreach ($files as $f) {
        // A member's own folder wins; only a file loose in the GRP folder itself
        // is attributed to every member of the group.
        $ids = [];
        foreach (['practice_code', 'group_folder'] as $col) {
            foreach ($f['dirs'] as $d) {
                foreach ($byFolder[$col][mb_strtolower($d)] ?? [] as $id) $ids[$id] = true;
            }
            if ($ids) break;
        }
        if (!$ids) { $orphanFiles[] = $f; continue; }
        foreach (array_keys($ids) as $id) $fileHits[$id][] = $f;
    }
    // Only keep bookings that actually hold a matched file.
    $rows = array_values(array_filter($rows, fn($r) => isset($fileHits[(int)$r['id']])));
} elseif ($q !== '' && $isContracts) {
    // ── Contracts: recursive Dropbox folder search ─────────────────────────────
    require_once 'dropbox_helper.php';
    try {
        $token        = dropbox_get_access_token();
        $contractRows = dropbox_search_folders($token, $q, $CONTRACTS_ROOT, 40);
    } catch (Throwable $e) {
        $searchError = 'Dropbox search failed: ' . $e->getMessage();
    }
} elseif ($q !== '') {
    // ── Bookings: search the requests table ────────────────────────────────────
    // '*' acts as a wildcard (like the old Java search): turn '*' into a SQL '%'.
    $like   = '%' . str_replace('*', '%', $q) . '%';
    $sql    = "SELECT r.id, r.customer_name, r.email, r.practice_code, r.group_folder, r.status, r.lost_reason, r.payment_status,
                      r.dropbox_url, r.pre_confirm_json, r.postpone_until, a.name AS agent_name
               FROM requests r LEFT JOIN agents a ON a.id = r.agent_id
               WHERE (r.customer_name LIKE ? OR r.practice_code LIKE ? OR r.group_folder LIKE ?)";
    $params = [$like, $like, $like];
    if (isset($ROOT_MAP[$root])) {
        $sql     .= " AND LOCATE(?, r.dropbox_url) > 0";
        $params[] = $ROOT_MAP[$root];
    }
    $sql .= " ORDER BY r.id DESC LIMIT 60";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// CK tracker folder of each row (001_Safari only): "Open report" / "Re-check".
// Matched like the CK tracker: exact folder name, else the name without status tags.
$ckByReq = [];
if ($rows) {
    try {
        require_once 'dropbox_helper.php';
        ck_ensure_schema($db);
        $ckRows = $db->query("SELECT f.id, f.folder_name, f.last_check_id, f.check_requested_at,
                                     c.overall, c.created_at AS chk_at
                              FROM ck_folders f LEFT JOIN ck_checks c ON c.id = f.last_check_id
                              WHERE f.gone = 0")->fetchAll(PDO::FETCH_ASSOC);
        $ckExact = $ckStem = [];
        foreach ($ckRows as $f) {
            $ckExact[mb_strtolower($f['folder_name'])] = $f;
            $ckStem[dropbox_folder_stem($f['folder_name'])] = $f;
        }
        foreach ($rows as $r) {
            $fn = trim(trim($r['group_folder'] ?? '') !== '' ? $r['group_folder'] : ($r['practice_code'] ?? ''));
            if ($fn === '') continue;
            $f = $ckExact[mb_strtolower($fn)] ?? $ckStem[dropbox_folder_stem($fn)] ?? null;
            if ($f && !ck_is_other_destination($f['folder_name'])) $ckByReq[(int)$r['id']] = $f;   // no CK outside Tanzania
        }
    } catch (Throwable $e) { $ckByReq = []; }   // the CK links are optional
}

// Booking gate of each row (latest run, one query): "Bookings done — run check" at the start of the links line.
$gateByReq = [];
if ($rows) {
    try {
        require_once 'includes/booking_gate_service.php';
        $gateByReq = bg_latest_runs($db, array_map(fn($r) => (int)$r['id'], $rows));
    } catch (Throwable $e) { $gateByReq = []; }   // optional, like the CK links
}

// Invoices of each row (not for restricted staff): one → the invoice, several → the list.
$invByReq = [];
if ($rows && !isLeadsRestricted()) {
    try {
        $ids = array_map(fn($r) => (int)$r['id'], $rows);
        $in  = implode(',', array_fill(0, count($ids), '?'));
        $st  = $db->prepare("SELECT g.request_id, g.n, g.first_id, i.invoice_number AS first_no
                             FROM (SELECT request_id, COUNT(*) AS n, MIN(id) AS first_id
                                   FROM invoices WHERE request_id IN ($in) GROUP BY request_id) g
                             JOIN invoices i ON i.id = g.first_id");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $iv) $invByReq[(int)$iv['request_id']] = $iv;
    } catch (Throwable $e) { $invByReq = []; }   // the invoice link is optional
}

// Born provisional, still _PROGRESS, nothing paid: "Change to" proposes Provisional, not a payment tag (sales_service.php).
$provHint = [];
if ($rows) {
    require_once 'includes/sales_service.php';
    $provHint = sales_prov_hints($db, $rows);
}

// Existing GRP names — autocomplete for the "Re-group" action.
$existingGrps = [];
if ($rows) {
    try {
        $existingGrps = $db->query(
            "SELECT DISTINCT group_folder FROM requests
             WHERE group_folder IS NOT NULL AND group_folder <> '' ORDER BY group_folder"
        )->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) { $existingGrps = []; }
}

// Two requests on the same booking folder (GRP0101, 11 Nov 2026: a cancelled duplicate kept the folder and owned the
// group's follow-up lines). Confirmed folders only; an imported group (practice_code = group_folder) is one folder by design.
$sameFolder = [];
try {
    $sameFolder = $db->query(
        "SELECT MIN(practice_code) AS folder, MIN(group_folder) AS grp,
                GROUP_CONCAT(CONCAT(id, '|', COALESCE(status, ''), '|', COALESCE(customer_name, '')) ORDER BY id SEPARATOR '\n') AS reqs
         FROM requests
         WHERE practice_code IS NOT NULL AND TRIM(practice_code) <> '' AND dropbox_url LIKE '%001_Safari%'
           AND (group_folder IS NULL OR TRIM(group_folder) <> TRIM(practice_code))
         GROUP BY LOWER(TRIM(practice_code)), LOWER(TRIM(COALESCE(group_folder, '')))
         HAVING COUNT(*) > 1 AND SUM(COALESCE(status, '') NOT IN ('Cancelled', 'Lost')) >= 1"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $sameFolder = []; }   // the warning is optional
// Trips already ended don't matter any more (no follow-up, no CK): keep only folders ending today or later, or undated.
$sameFolder = array_values(array_filter($sameFolder, function ($sf) {
    $end = parse_folder_dates((string)$sf['folder'])['end_date'] ?: parse_folder_dates((string)$sf['grp'])['end_date'];
    return !$end || $end >= date('Y-m-d');
}));

$extra_css = '
.bo-note{background:#EAF1F8;border-left:4px solid #1a3a5c;padding:12px 16px;border-radius:8px;font-size:.85rem;color:#1a3a5c;margin-bottom:18px}
.bo-table{width:100%;border-collapse:collapse}
.bo-table th{text-align:left;font-size:.68rem;text-transform:uppercase;letter-spacing:.05em;color:var(--grey-mid);padding:8px 10px;border-bottom:1px solid var(--grey-lt)}
.bo-table td{padding:8px 10px;border-bottom:1px solid var(--grey-lt);font-size:.83rem;vertical-align:middle}
.bo-folder{font-family:monospace;font-size:.75rem;word-break:break-all}
.bo-grp{font-size:.66rem;color:#8a6d3b;background:#fcf3e3;border-radius:6px;padding:1px 5px;margin-left:4px}
/* Hub send dialog (send_modal.php) — same as ck_tracker.php */
.modal-overlay{position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:200;display:flex;align-items:flex-start;justify-content:center;padding:40px 16px;overflow-y:auto}
.modal-overlay.hidden{display:none}
.modal-box{background:#fff;border-radius:10px;box-shadow:0 8px 40px rgba(0,0,0,.2);width:100%}
.modal-header{padding:15px 24px;border-bottom:1px solid var(--grey-lt);display:flex;align-items:center;justify-content:space-between}
.modal-header h3{font-family:"Merriweather",serif;font-size:.95rem;font-weight:700;margin:0;color:var(--black)}
.modal-body{padding:22px 24px}
.modal-footer{padding:14px 24px;border-top:1px solid var(--grey-lt);display:flex;justify-content:flex-end;gap:10px}
.modal-close{background:none;border:none;font-size:1.3rem;cursor:pointer;color:var(--grey-mid);line-height:1;padding:0}
.m-label{font-size:.72rem;font-weight:700;color:var(--grey-dk);display:block;margin-bottom:4px}
.m-input{width:100%;padding:7px 10px;border:1.5px solid var(--grey-lt);border-radius:6px;font-family:"Open Sans",sans-serif;font-size:.82rem;color:var(--black);box-sizing:border-box}
.m-input:focus{outline:none;border-color:var(--red)}
.attach-chip{display:inline-flex;align-items:center;gap:4px;background:var(--off-white);border:1px solid var(--grey-lt);border-radius:4px;padding:2px 8px;font-size:.72rem;margin:2px}
.attach-chip button{background:none;border:none;cursor:pointer;color:var(--red);font-size:.9rem;line-height:1;padding:0 1px}
';
include 'includes/header.php';
?>

<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
  <h2>🛠 BackOffice — Bookings &amp; folders</h2>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <a href="postponed.php" class="btn btn-outline btn-sm" title="Postponed safaris waiting for new dates, with their deadline">⏸ Postponed</a>
    <a href="grp_groups.php" class="btn btn-outline btn-sm" title="All GRP group folders in 001_Safari by month, with their confirmed bookings and pax">👥 List GRP groups</a>
    <a href="backoffice.php?root=Progress" class="btn <?= $isProgress ? 'btn-red' : 'btn-outline' ?> btn-sm" title="Confirmed bookings in 001_Safari still _PROGRESS (no payment tag yet), by arrival date">⏳ Booking in PROGRESS</a>
    <a href="ck_tracker.php" class="btn btn-outline btn-sm" title="Confirmed bookings missing the _CK, by days to arrival">✅ Missing CK</a>
    <?php if (($currentUser['role_name'] ?? '') === 'admin'): ?>
    <a href="relink_folders.php" class="btn btn-outline btn-sm" title="Refresh Dropbox links after moving folders to an archive">🔗 Re-link folders (bulk)</a>
    <a href="drafts_cleanup.php" class="btn btn-outline btn-sm" title="Cowork's draft .eml copies (X-Unsent: 1) out of the booking folders' mails/ into old/">✉ Drafts out of mails/</a>
    <?php endif; ?>
    <a href="request_add.php" class="btn btn-red btn-sm" title="Create a new request">＋ New Request</a>
  </div>
</div>

<?php if ($sameFolder): ?>
<div class="bo-note" style="background:#fcf3e3;border-left-color:#c77c02;color:#6b4a0b">
  <b>⚠ Two requests on the same folder</b> — keep the folder on the right request only (a cancelled duplicate should not
  keep it: the Booking follow-up and the CK would use the wrong request).
  <ul style="margin:6px 0 0 18px;padding:0">
  <?php foreach ($sameFolder as $sf): ?>
    <li><span class="bo-folder"><?= h(($sf['grp'] ? $sf['grp'] . '/' : '') . $sf['folder']) ?></span> —
      <?php foreach (explode("\n", (string)$sf['reqs']) as $i => $rq): [$rid, $rst, $rname] = array_pad(explode('|', $rq, 3), 3, ''); ?>
        <?= $i ? ', ' : '' ?><a href="request_view.php?id=<?= (int)$rid ?>" target="_blank">#<?= (int)$rid ?> <?= h($rname) ?></a> (<?= h($rst ?: '—') ?>)
      <?php endforeach; ?>
    </li>
  <?php endforeach; ?>
  </ul>
</div>
<?php endif; ?>

<form method="GET" class="filters">
  <div>
    <label>Folder</label>
    <div style="display:flex;gap:14px;align-items:center;min-height:36px">
      <?php foreach (['2026'=>'2026','001_Safari'=>'001_Safari','Contracts'=>'Contracts','All'=>'All'] as $val=>$lbl): ?>
        <label style="font-weight:400;font-size:.82rem;display:flex;align-items:center;gap:5px;white-space:nowrap;margin:0;cursor:pointer">
          <?php /* the '2026' key becomes int 2026 in PHP arrays: compare as strings */ ?>
          <input type="radio" name="root" value="<?= h($val) ?>" <?= $root === (string)$val ? 'checked' : '' ?>> <?= h($lbl) ?>
        </label>
      <?php endforeach; ?>
    </div>
  </div>
  <div>
    <label>Search</label>
    <input type="text" name="q" value="<?= h($q) ?>" placeholder="Customer or folder…" autofocus style="width:260px">
  </div>
  <div>
    <label>&nbsp;</label>
    <label style="font-weight:400;font-size:.82rem;display:flex;align-items:center;gap:6px;white-space:nowrap;margin-top:4px"
           title="Search Dropbox for a FILE with this name (e.g. INV-002461) and show the folder that contains it">
      <input type="checkbox" name="in_files" value="1" <?= $inFiles?'checked':'' ?>> Search file names (inside folders)
    </label>
  </div>
  <div>
    <label>&nbsp;</label>
    <button type="submit" class="btn btn-outline">Search</button>
  </div>
</form>

<?php if ($isProgress): ?>
  <div class="bo-note">
    <b>⏳ Booking in PROGRESS</b> — <?= count($rows) ?> confirmed booking<?= count($rows) === 1 ? '' : 's' ?> in 001_Safari
    with the folder still <span class="bo-folder">_PROGRESS</span> (no payment tag yet), by arrival date.
    <?php if ($progressEnded): ?><br><span style="color:#a33">⚠ <?= $progressEnded ?> trip<?= $progressEnded === 1 ? '' : 's' ?> already ended but still _PROGRESS: listed after the upcoming ones.</span><?php endif; ?>
  </div>
<?php endif; ?>

<?php if ($q !== '' || $isProgress): ?>
  <?php if ($searchError): ?>
    <div class="bo-note" style="background:#fbeaea;border-left-color:#a33;color:#a33"><?= h($searchError) ?></div>
  <?php endif; ?>
  <?php if ($isContracts && !$inFiles): ?>
    <?php if (!$contractRows): ?>
      <?php if (!$searchError): ?><p style="color:var(--grey-mid);padding:20px">No matching contract folders under <?= h($CONTRACTS_ROOT) ?> (subfolders included).</p><?php endif; ?>
    <?php else: ?>
    <div class="table-wrap">
    <table class="bo-table">
      <thead><tr><th>Contract folder</th><th>Location</th><th style="width:240px">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($contractRows as $c):
          $cPath = $c['path'];                                       // /000_Contracts/Zanzibar/Mvuvi
          $cRel  = ltrim($cPath, '/');                               // 000_Contracts/Zanzibar/Mvuvi
          $cWin  = '%DROPBOX_HOME%\\' . str_replace('/', '\\', $cRel);
          $cOpen = 'savannah://open?path=' . implode('/', array_map('rawurlencode', explode('/', $cRel)));
          $cDir  = trim(dirname($cPath), '/');                       // parent path, for context
      ?>
        <tr>
          <td class="bo-folder">📁 <?= h($c['name']) ?></td>
          <td class="bo-folder" style="color:var(--grey-mid)"><?= h($cDir ?: '—') ?></td>
          <td>
            <div style="font-family:'Open Sans',sans-serif">
              <a href="<?= h($cOpen) ?>" title="Open in Windows Explorer" style="font-size:.68rem;text-decoration:none">📂 Open</a>
              <a href="#" data-copy="<?= h($cWin) ?>" onclick="copyPath(this);return false" title="Copy Windows path" style="font-size:.68rem;text-decoration:none;margin-left:8px">📋 Copy path</a>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php endif; ?>
  <?php else: ?>
  <?php if (!$rows): ?>
    <?php if (!$searchError && !$orphanFiles): ?>
    <p style="color:var(--grey-mid);padding:20px"><?= $inFiles
        ? 'No file named like this in Dropbox' . ($isContracts ? ' under ' . h($CONTRACTS_ROOT) : ($root !== 'All' ? ' under ' . h($root) : '')) . ' (files added in the last hour may not be indexed yet).'
        : ($isProgress ? 'No booking in PROGRESS.' : 'No matching bookings.') ?></p>
    <?php endif; ?>
  <?php else: ?>
  <datalist id="bo-grp-names">
    <?php foreach ($existingGrps as $g): ?><option value="<?= h($g) ?>"></option><?php endforeach; ?>
  </datalist>
  <div class="table-wrap">
  <table class="bo-table">
    <thead>
      <tr>
        <th>Customer</th>
        <th>Current folder</th>
        <th style="width:110px">Status</th>
        <th style="width:320px">Change to</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $r):
        $isGrp   = trim($r['group_folder'] ?? '') !== '';
        $folder  = $isGrp ? trim($r['group_folder']) : trim($r['practice_code'] ?? '');
        $psLabel = $r['payment_status'] ?: $r['status'];
        // Re-group only makes sense on a confirmed safari (its folder is under 001_Safari).
        $canRegroup = in_array($r['status'] ?? '', ['Booked', 'Provisional'], true);
        // Confirm Safari applies to a not-yet-confirmed private booking (no _START tag,
        // not already Booked/Cancelled, not a group). GRP create/add stays in the Java tool.
        // A Lost request too: the form first asks to reopen it (Lost → Quoted, Roberto 18 Oct 2026).
        $pcode      = trim($r['practice_code'] ?? '');
        $canConfirm = !$isGrp && $pcode !== ''
                    && stripos($pcode, '_START') === false
                    && !in_array($r['status'] ?? '', ['Booked', 'Cancelled'], true);
        $isLost     = ($r['status'] ?? '') === 'Lost';
        $lostLabel  = $isLost ? (bs_lost_reasons()[$r['lost_reason'] ?? ''] ?? (string)($r['lost_reason'] ?? '')) : '';
        // Rollback is offered for any Hub-confirmed booking (a stored snapshot). For a
        // group-create the handler still guards it: it only proceeds when this is the
        // group's sole member.
        $preRb       = json_decode($r['pre_confirm_json'] ?? '', true);
        $canRollback = is_array($preRb) && !empty($preRb['name'])
                     && in_array(strtoupper($preRb['action'] ?? 'NONE'), ['NONE', 'ADD', 'CREATE'], true);
        // Reschedule: a confirmed private safari (dated) or a postponed one.
        // Postpone: a dated one only.
        $ppSplit       = (!$isGrp && ($r['status'] ?? '') === 'Booked') ? pp_split($pcode) : null;
        $canReschedule = $ppSplit !== null;
        $canPostpone   = $ppSplit !== null && $ppSplit['dated'];
        $isPostponed   = $ppSplit !== null && !$ppSplit['dated'];
        // Change to (status retag) only applies to folders under 001_Safari.
        $inSafari      = strpos($r['dropbox_url'] ?? '', $ROOT_MAP['001_Safari']) !== false;
    ?>
      <?php $isCancelled = in_array($r['status'] ?? '', ['Cancelled', 'Lost'], true); ?>
      <tr<?= $isCancelled ? ' style="background:#fcf0f0"' : '' ?>>
        <td>
          <a href="request_view.php?id=<?= (int)$r['id'] ?>" target="_blank" title="Open this request in a new tab" style="text-decoration:none;color:var(--black,#111)">
            <strong><?= h($r['customer_name']) ?></strong>
          </a>
          <?php if ($isCancelled): ?><span class="bo-grp" style="color:#a33;background:#f7dede"><?= h($r['status']) ?></span><?php endif; ?>
          <?php if ($r['agent_name']): ?><div style="font-size:.7rem;color:var(--grey-mid)">👤 <?= h($r['agent_name']) ?></div><?php endif; ?>
        </td>
        <td class="bo-folder">
          📁 <?= h($folder ?: '—') ?><?php if ($isGrp): ?><span class="bo-grp">GRP</span><?php endif; ?>
          <?php foreach ($fileHits[(int)$r['id']] ?? [] as $fh): ?>
            <div style="font-size:.7rem;color:#1A6B3A;margin-top:2px" title="<?= h($fh['path']) ?>">📄 <?= h($fh['name']) ?>
              <span style="color:var(--grey-mid)">— in <?= h(implode(' / ', $fh['dirs'])) ?></span></div>
          <?php endforeach; ?>
          <?php $sPath = savannah_local_path($r); $sUrl = savannah_open_url($r); ?>
          <div style="margin-top:3px;font-family:'Open Sans',sans-serif">
            <?php if (in_array($r['status'] ?? '', ['Booked', 'Provisional'], true) && $folder !== '' && function_exists('bg_is_group')):
                $gr = $gateByReq[(int)$r['id']] ?? null;
                $gSt = ['queued' => ['#1a3a5c', '⏳ Check running'], 'running' => ['#1a3a5c', '⏳ Check running'], 'passed' => ['#1A6B3A', '🟢 Check passed'],
                        'blocked' => ['#a33', '🔴 Check blocked'], 'error' => ['#a33', '⚠ Check error'], 'overridden' => ['#6B4FA0', '🔓 Check unlocked']][$gr['state'] ?? ''] ?? null; ?>
            <span class="bo-gate" data-rid="<?= (int)$r['id'] ?>" style="font-size:.68rem;margin-right:8px">
              <?php if ($gSt): ?><a href="request_view.php?id=<?= (int)$r['id'] ?>#rv-gate" target="_blank" class="bo-gate-st" title="Booking check — details on the request page"
                   style="text-decoration:none;font-weight:700;color:<?= $gSt[0] ?>"><?= $gSt[1] ?><?= ($gr['state'] === 'blocked') ? ' (' . (int)$gr['blocking_count'] . ')' : '' ?></a><?php endif; ?>
              <?php if (!in_array($gr['state'] ?? '', ['queued', 'running'], true)): ?>
              <a href="#" class="bo-gate-run" onclick="boGateRun(this);return false" title="Run the AI booking check: the folder cannot get DEPOSIT / BALANCE / PAID until it passes"
                 style="text-decoration:none;font-weight:700;color:var(--red,#C0211B);<?= $gSt ? 'margin-left:6px' : '' ?>"><?= $gr ? '↻ Re-run check' : '▶ Bookings done — run check' ?></a>
              <?php endif; ?>
            </span>
            <?php endif; ?>
            <a href="request_view.php?id=<?= (int)$r['id'] ?>" target="_blank" title="Open the booking request in the Hub" style="font-size:.68rem;text-decoration:none">🔗 Open Request</a>
            <?php if ($iv = $invByReq[(int)$r['id']] ?? null): ?>
              <?php if ((int)$iv['n'] === 1): ?>
              <a href="../invoices/invoice_view.php?id=<?= (int)$iv['first_id'] ?>" target="_blank" title="Open the invoice" style="font-size:.68rem;text-decoration:none;margin-left:8px">🧾 <?= h($iv['first_no']) ?></a>
              <?php else: ?>
              <a href="../invoices/invoices.php?request_id=<?= (int)$r['id'] ?>" target="_blank" title="Open the invoices of this booking" style="font-size:.68rem;text-decoration:none;margin-left:8px">🧾 <?= (int)$iv['n'] ?> Invoices</a>
              <?php endif; ?>
            <?php elseif (!isLeadsRestricted() && ($r['status'] ?? '') === 'Booked'): ?>
              <a href="../invoices/invoice_add.php?request_id=<?= (int)$r['id'] ?>" target="_blank" title="Create the invoice for this booking" style="font-size:.68rem;text-decoration:none;margin-left:8px;color:#C0211B">🧾 + Invoice</a>
            <?php endif; ?>
            <?php if ($sPath !== ''): ?>
              <a href="<?= h($sUrl) ?>" title="Open in Windows Explorer" style="font-size:.68rem;text-decoration:none;margin-left:8px">📂 Open</a>
              <a href="<?= h(savannah_calc_url($r)) ?>" title="Open the quotation Excel (*_Calc.xlsx; if several, the highest number)" style="font-size:.68rem;text-decoration:none;margin-left:8px">📊 Excel</a>
              <a href="#" data-copy="<?= h($sPath) ?>" onclick="copyPath(this);return false" title="Copy Windows path" style="font-size:.68rem;text-decoration:none;margin-left:8px">📋 Copy path</a>
            <?php endif; ?>
            <?php if ($folder !== ''): ?>
              <a href="#" data-copy="<?= h($folder) ?>" onclick="copyPath(this);return false" title="Copy the folder name (to paste into an email)" style="font-size:.68rem;text-decoration:none;margin-left:<?= $sPath!==''?'8px':'0' ?>">📄 Copy folder name</a>
              <?php // Subject as on Payments: the client's own folder when dated, else the main one, cut at END.
                    $mailSubject = folder_mail_subject(stripos($pcode, '_END') !== false ? $pcode : $folder); ?>
              <a href="#" onclick="openSend(<?= (int)$r['id'] ?>, <?= h(json_encode($r['customer_name'] ?? '')) ?>, <?= h(json_encode($r['email'] ?? '')) ?>, <?= h(json_encode($mailSubject)) ?>);return false" title="Email the client (folder name as subject)" style="font-size:.68rem;text-decoration:none;margin-left:8px">✉ Mail</a>
              <a href="#" onclick="toggleRename(<?= (int)$r['id'] ?>);return false" title="Rename the Dropbox folder" style="font-size:.68rem;text-decoration:none;margin-left:8px">✏ Rename…</a>
              <?php if ($canConfirm): ?>
              <a href="#" onclick="toggleEl('cs<?= (int)$r['id'] ?>');return false" title="Confirm this safari: set dates, move to 001_Safari, mark Booked" style="font-size:.68rem;text-decoration:none;margin-left:8px;color:#1A6B3A;font-weight:600">✅ Confirm Safari…</a>
              <?php endif; ?>
              <?php if ($canRegroup): ?>
              <a href="#" onclick="toggleEl('rg<?= (int)$r['id'] ?>');return false" title="Fix a wrong confirmation: move this booking between private and a group" style="font-size:.68rem;text-decoration:none;margin-left:8px">👥 Re-group…</a>
              <?php endif; ?>
              <?php if ($canReschedule): ?>
              <a href="#" onclick="toggleEl('rs<?= (int)$r['id'] ?>');return false" title="Move the safari to new dates (folder renamed, booking team emailed)" style="font-size:.68rem;text-decoration:none;margin-left:8px;color:#1a3a5c;font-weight:600">📅 Reschedule…</a>
              <?php endif; ?>
              <?php if ($canPostpone): ?>
              <a href="#" onclick="toggleEl('pp<?= (int)$r['id'] ?>');return false" title="Postpone without new dates yet (folder to 00_POSTPONED, reminders before the deadline)" style="font-size:.68rem;text-decoration:none;margin-left:8px;color:#B26A00;font-weight:600">⏸ Postpone…</a>
              <?php endif; ?>
              <?php if ($canRollback): ?>
              <a href="#" onclick="toggleEl('rb<?= (int)$r['id'] ?>');return false" title="Undo the confirmation: move the folder back and restore the request" style="font-size:.68rem;text-decoration:none;margin-left:8px;color:#B26A00;font-weight:600">↩ Rollback…</a>
              <?php endif; ?>
            <?php endif; ?>
          </div>
          <?php if ($ckF = $ckByReq[(int)$r['id']] ?? null):
              $ckRun = $ckF['check_requested_at'] && (strtotime(ck_now()) - strtotime($ckF['check_requested_at'])) / 60 <= 10;
              $ckCol = ['green' => '#1A6B3A', 'yellow' => '#8a6d3b', 'red' => '#a33'][$ckF['overall'] ?? ''] ?? '#6B7280'; ?>
          <div class="bo-ck" data-ck="<?= (int)$ckF['id'] ?>" data-check="<?= (int)$ckF['last_check_id'] ?>" data-running="<?= $ckRun ? 1 : 0 ?>"
               style="margin-top:3px;font-family:'Open Sans',sans-serif;font-size:.68rem">
            <span class="bo-ck-rep"><?php if ($ckF['last_check_id']): ?>
              <a href="ck_report.php?id=<?= (int)$ckF['last_check_id'] ?>" target="_blank" title="Last SafariCheck report" style="text-decoration:none;color:<?= $ckCol ?>;font-weight:700">📄 Open report · <?= h(strtoupper((string)$ckF['overall'])) ?> <span style="font-weight:400;color:var(--grey-mid)"><?= h(date('d M H:i', strtotime($ckF['chk_at']))) ?></span></a>
            <?php else: ?><span style="color:var(--grey-mid)">not checked yet</span><?php endif; ?></span>
            <a href="#" class="bo-ck-run" onclick="boRecheck(this);return false" title="Run the SafariCheck again on this folder (about 2 minutes)" style="text-decoration:none;margin-left:8px">↻ Re-check</a>
            <a href="ck_tracker.php?view=all&amp;past=1&amp;other=1#ck<?= (int)$ckF['id'] ?>" target="_blank" title="Open this booking in the CK tracker" style="text-decoration:none;margin-left:8px">✅ CK tracker</a>
          </div>
          <?php endif; ?>
          <?php if ($folder !== '' && $canRegroup): ?>
          <?php $curGrp = trim($r['group_folder'] ?? ''); ?>
          <form method="POST" id="rg<?= (int)$r['id'] ?>" style="display:none;margin-top:6px;padding:8px;background:#f6f6f4;border-radius:6px"
                onsubmit="return confirm('Move this booking\'s Dropbox folder and update its group?\n\nThis moves the real Dropbox folder.');">
            <input type="hidden" name="action" value="regroup">
            <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
            <input type="hidden" name="q" value="<?= h($q) ?>">
            <input type="hidden" name="root" value="<?= h($root) ?>">
            <input type="hidden" name="in_files" value="<?= $inFiles ? '1' : '' ?>">
            <div style="font-size:.68rem;color:var(--grey-mid);margin-bottom:4px">Now: <?= $curGrp !== '' ? 'group “' . h($curGrp) . '”' : 'private (no group)' ?></div>
            <select name="regroup_type" onchange="var g=document.getElementById('rgn<?= (int)$r['id'] ?>');g.style.display=this.value==='grp'?'block':'none'" style="font-size:.72rem;padding:3px 5px;margin-bottom:4px">
              <option value="grp"<?= $curGrp!==''?' selected':'' ?>>Group (join existing / create new)</option>
              <option value="private"<?= $curGrp!==''?'':' selected' ?>>Private (no group)</option>
            </select>
            <input type="text" id="rgn<?= (int)$r['id'] ?>" name="target_grp" list="bo-grp-names" value="<?= h($curGrp) ?>"
                   placeholder="GRP folder name (existing or new)" spellcheck="false"
                   style="display:<?= $curGrp!==''?'block':'none' ?>;width:100%;font-family:monospace;font-size:.72rem;padding:5px 7px;border:1.5px solid var(--grey-lt);border-radius:5px;margin-bottom:4px">
            <div style="display:flex;gap:6px">
              <button type="submit" class="btn btn-red btn-sm">Move</button>
              <button type="button" class="btn btn-outline btn-sm" onclick="toggleEl('rg<?= (int)$r['id'] ?>')">Cancel</button>
            </div>
          </form>
          <?php endif; ?>
          <?php if ($folder !== ''): ?>
          <?php $rl = ($boRelink && (int)$boRelink['id'] === (int)$r['id']) ? $boRelink : null; ?>
          <form method="POST" id="rn<?= (int)$r['id'] ?>"<?= $rl ? ' data-relink="1"' : '' ?> style="display:<?= $rl ? 'block' : 'none' ?>;margin-top:6px"
                onsubmit="return confirm('<?= $isGrp ? 'GROUP: this renames the shared group folder and updates ALL its bookings.\\n\\n' : '' ?>' + (this.current_path.value.trim() ? 'Re-link the request to the folder at the current Dropbox path and rename it to the new name?' : 'Rename the real Dropbox folder to the new name?'));">
            <input type="hidden" name="action" value="rename">
            <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
            <input type="hidden" name="q" value="<?= h($q) ?>">
            <input type="hidden" name="root" value="<?= h($root) ?>">
            <input type="hidden" name="in_files" value="<?= $inFiles ? '1' : '' ?>">
            <input type="text" name="new_name" value="<?= h($rl ? $rl['new_name'] : $folder) ?>" spellcheck="false"
                   style="width:100%;font-family:monospace;font-size:.72rem;padding:5px 7px;border:1.5px solid var(--grey-lt);border-radius:5px">
            <div class="bo-relink" style="display:<?= $rl ? 'block' : 'none' ?>;margin-top:4px">
              <label style="font-size:.68rem;color:#8a6d3b;font-weight:600">Current Dropbox path
                <span style="font-weight:400;color:var(--grey-mid)">— the folder was moved or renamed outside the Hub; paste where it is now</span></label>
              <input type="text" name="current_path" value="<?= h($rl['current_path'] ?? '') ?>" spellcheck="false"
                     placeholder="/001_Safari/07_27JUL_Name(Agency-Agent)_START…_PROGRESS" list="rlc<?= (int)$r['id'] ?>"
                     style="width:100%;font-family:monospace;font-size:.72rem;padding:5px 7px;border:1.5px solid #e0c48a;border-radius:5px">
              <?php if (!empty($rl['candidates'])): ?>
              <datalist id="rlc<?= (int)$r['id'] ?>"><?php foreach ($rl['candidates'] as $c): ?><option value="<?= h($c) ?>"><?php endforeach; ?></datalist>
              <div style="font-size:.68rem;color:var(--grey-mid);margin-top:2px">Possible matches:
                <?php foreach ($rl['candidates'] as $c): ?>
                  <a href="#" onclick="this.closest('form').current_path.value=this.dataset.p;return false" data-p="<?= h($c) ?>" style="font-family:monospace;margin-right:6px"><?= h($c) ?></a>
                <?php endforeach; ?>
              </div>
              <?php endif; ?>
            </div>
            <label style="display:block;font-size:.68rem;margin-top:4px;font-weight:400;cursor:pointer">
              <input type="checkbox" name="rename_files" value="1"> Also rename the files inside named <code>NN_&lt;old name&gt;…</code> (Calc, Word)
            </label>
            <?php if (!$rl): ?>
            <a href="#" onclick="this.style.display='none';this.closest('form').querySelector('.bo-relink').style.display='block';return false" style="font-size:.66rem;color:var(--grey-mid)">Folder moved outside the Hub? Give its current path…</a>
            <?php endif; ?>
            <div style="margin-top:4px;display:flex;gap:6px">
              <button type="submit" class="btn btn-red btn-sm">Rename</button>
              <button type="button" class="btn btn-outline btn-sm" onclick="toggleRename(<?= (int)$r['id'] ?>)">Cancel</button>
            </div>
          </form>
          <?php endif; ?>

          <?php if ($canRollback): ?>
          <form method="POST" id="rb<?= (int)$r['id'] ?>" style="display:none;margin-top:6px;padding:8px;background:#fff7ec;border:1px solid #f0d9b5;border-radius:6px"
                onsubmit="return confirm('Roll back this confirmation?\n\nThe Dropbox folder is moved back to its original location and the request is set back to un-booked.');">
            <input type="hidden" name="action" value="rollback_confirm">
            <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
            <input type="hidden" name="q" value="<?= h($q) ?>">
            <input type="hidden" name="root" value="<?= h($root) ?>">
            <input type="hidden" name="in_files" value="<?= $inFiles ? '1' : '' ?>">
            <div style="font-size:.68rem;color:#B26A00;margin-bottom:6px">↩ Move the folder back to <span style="font-family:monospace"><?= h($preRb['path'] ?? '') ?></span> and restore the request to un-booked.</div>
            <div style="display:flex;gap:6px">
              <button type="submit" class="btn btn-red btn-sm">Roll back</button>
              <button type="button" class="btn btn-outline btn-sm" onclick="toggleEl('rb<?= (int)$r['id'] ?>')">Cancel</button>
            </div>
          </form>
          <?php endif; ?>

          <?php
            $isPreview = ($previewFor === (int)$r['id'] && $previewData !== null);
            $pv = $isPreview ? $previewData['fields']
                             : ['fStart'=>'','fMid'=>'NA','fMid2'=>'NA','fEnd'=>'','fDestKey'=>'','grpAction'=>'NONE','grpCode'=>'','grpMain'=>'','grpProgram'=>''];
            $pv += ['grpProgram' => ''];
            $rid = (int)$r['id'];
          ?>
          <?php if ($canConfirm): ?>
          <form method="POST" id="cs<?= $rid ?>" style="display:<?= $isPreview ? 'block' : 'none' ?>;margin-top:6px;padding:10px;background:#eef6f0;border:1px solid #cfe6d6;border-radius:8px"
                <?php if ($isLost): ?>onsubmit="return csReopen(this, <?= h(json_encode($r['customer_name'] ?: 'This request')) ?>, <?= h(json_encode($lostLabel)) ?>)"<?php endif; ?>>
            <input type="hidden" name="action" value="confirm_preview">
            <?php if ($isLost): ?><input type="hidden" name="cs_reopen" value="<?= !empty($_POST['cs_reopen']) ? '1' : '' ?>"><?php endif; ?>
            <input type="hidden" name="request_id" value="<?= $rid ?>">
            <input type="hidden" name="q" value="<?= h($q) ?>">
            <input type="hidden" name="root" value="<?= h($root) ?>">
            <input type="hidden" name="in_files" value="<?= $inFiles ? '1' : '' ?>">
            <?php if ($isLost): ?><div style="font-size:.68rem;color:#C0211B;font-weight:600;margin-bottom:6px">This request is Lost<?= $lostLabel !== '' ? ' (' . h($lostLabel) . ')' : '' ?>: it will be reopened (status → Quoted) before the confirmation.</div><?php endif; ?>
            <div style="font-size:.68rem;color:#1A6B3A;font-weight:600;margin-bottom:6px">✅ Confirm Safari — enter dates as in the Excel<?php require_once __DIR__ . '/includes/procedures_service.php'; echo proc_help_link('confirm_safari'); ?></div>
            <div style="display:flex;gap:8px;margin-bottom:6px;font-family:'Open Sans',sans-serif">
              <label style="font-size:.66rem;color:var(--grey-mid);flex:1">Booking type
                <select name="cs_grp" onchange="document.getElementById('csgw<?= $rid ?>').style.display=document.getElementById('csgp<?= $rid ?>').style.display=this.value==='NONE'?'none':'block'" style="width:100%;font-size:.74rem;padding:4px 6px;border:1.5px solid var(--grey-lt);border-radius:5px">
                  <option value="NONE"   <?= $pv['grpAction']==='NONE'   ?'selected':'' ?>>Private (no group)</option>
                  <option value="CREATE" <?= $pv['grpAction']==='CREATE' ?'selected':'' ?>>Create new GRP</option>
                  <option value="ADD"    <?= $pv['grpAction']==='ADD'    ?'selected':'' ?>>Add to existing GRP</option>
                </select>
              </label>
              <label id="csgw<?= $rid ?>" style="font-size:.66rem;color:var(--grey-mid);width:130px;display:<?= $pv['grpAction']==='NONE'?'none':'block' ?>">GRP code (DDMM)
                <input type="text" name="cs_grpcode" value="<?= h($pv['grpCode']) ?>" placeholder="from Start" spellcheck="false"
                       style="width:100%;font-family:monospace;font-size:.74rem;padding:4px 6px;border:1.5px solid var(--grey-lt);border-radius:5px"></label>
              <label id="csgp<?= $rid ?>" title="Group programme, written in the group folder name right after the code (GRP0209Nyumbu). Auto = from the request folder name, else the group Calc (…_NyumbuGRP_Calc.xlsx)." style="font-size:.66rem;color:var(--grey-mid);width:110px;display:<?= $pv['grpAction']==='NONE'?'none':'block' ?>">Programme
                <select name="cs_grpprog" style="width:100%;font-size:.74rem;padding:4px 6px;border:1.5px solid var(--grey-lt);border-radius:5px">
                  <option value="">Auto</option>
                  <?php foreach (BO_GRP_PROGRAMS as $gp): ?><option value="<?= h($gp) ?>" <?= $pv['grpProgram'] === $gp ? 'selected' : '' ?>><?= h($gp) ?></option><?php endforeach; ?>
                </select></label>
            </div>
            <?php
              // Vertical date rows: label | text field (type freely) | 📅 calendar
              // (fills the field in the expected format) | NA for the middle dates.
              $csDates = [
                  ['cs_start', 'Start',    'DDMMM',     $pv['fStart'], '05JAN',     false],
                  ['cs_mid',   'Middle',   'DDMMM / NA', $pv['fMid'],  'NA',        true],
                  ['cs_mid2',  'Middle 2', 'DDMMM / NA', $pv['fMid2'], 'NA',        true],
                  ['cs_end',   'End',      'DDMMMYYYY', $pv['fEnd'],   '18JAN2026', false],
              ];
            ?>
            <div style="display:flex;flex-direction:column;gap:5px;font-family:'Open Sans',sans-serif">
              <?php foreach ($csDates as [$fname, $flbl, $ffmt, $fval, $fph, $fna]): ?>
              <div class="cs-date" style="display:flex;align-items:center;gap:6px">
                <label for="<?= $fname . $rid ?>" style="font-size:.7rem;color:var(--grey-dk);width:130px;flex-shrink:0;margin:0">
                  <?= h($flbl) ?> <span style="color:var(--grey-mid);font-size:.64rem">(<?= h($ffmt) ?>)</span></label>
                <input type="text" id="<?= $fname . $rid ?>" name="<?= $fname ?>" value="<?= h($fval) ?>" placeholder="<?= h($fph) ?>" spellcheck="false"
                       data-fmt="<?= $fname === 'cs_end' ? 'long' : 'short' ?>"
                       style="width:130px;font-family:monospace;font-size:.74rem;padding:4px 6px;border:1.5px solid var(--grey-lt);border-radius:5px;text-transform:uppercase">
                <span style="position:relative;display:inline-flex">
                  <button type="button" class="btn btn-outline btn-sm" title="Pick from calendar" onclick="csPick(this)" style="padding:2px 7px">📅</button>
                  <input type="date" tabindex="-1" aria-hidden="true" onchange="csPicked(this)"
                         style="position:absolute;left:0;bottom:0;width:1px;height:1px;opacity:0;border:0;padding:0">
                </span>
                <?php if ($fna): ?>
                  <button type="button" class="btn btn-outline btn-sm" title="No middle date" style="padding:2px 7px;font-size:.66rem"
                          onclick="this.parentNode.querySelector('input[type=text]').value='NA'">NA</button>
                <?php endif; ?>
              </div>
              <?php endforeach; ?>
            </div>
            <label style="font-size:.66rem;color:var(--grey-mid);display:block;margin-top:6px;font-family:'Open Sans',sans-serif">Destination
              <select name="cs_dest" style="width:100%;font-size:.74rem;padding:4px 6px;border:1.5px solid var(--grey-lt);border-radius:5px">
                <?php foreach (array_keys($CONFIRM_DESTINATIONS) as $dlabel): ?>
                  <option value="<?= h($dlabel) ?>" <?= ($pv['fDestKey'] === $dlabel || ($pv['fDestKey'] === '' && $dlabel === array_key_first($CONFIRM_DESTINATIONS))) ? 'selected' : '' ?>><?= h($dlabel) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <div style="margin-top:8px;display:flex;gap:6px">
              <button type="submit" class="btn btn-sm" style="background:#1A6B3A;border-color:#1A6B3A;color:#fff;font-weight:700">🔍 Check &amp; Parse Excel</button>
              <button type="button" class="btn btn-outline btn-sm" onclick="toggleEl('cs<?= $rid ?>')">Cancel</button>
            </div>
          </form>
          <?php endif; ?>

          <?php if ($isPreview): ?>
          <?php
            $pvBlock    = !empty($previewData['block']);
            $pvOverride = !empty($previewData['can_override']);
            $pvGrps     = $previewData['grps'] ?? [];
            $pvGrpMult  = ($pv['grpAction'] === 'ADD' && count($pvGrps) > 1 && $pv['grpMain'] === '');
            // Common hidden fields carried into the confirm/re-preview submit.
            $csHidden = function () use ($rid, $pv, $q, $root) { ?>
                <input type="hidden" name="request_id" value="<?= $rid ?>">
                <input type="hidden" name="cs_start" value="<?= h($pv['fStart']) ?>">
                <input type="hidden" name="cs_mid"   value="<?= h($pv['fMid']) ?>">
                <input type="hidden" name="cs_mid2"  value="<?= h($pv['fMid2']) ?>">
                <input type="hidden" name="cs_end"   value="<?= h($pv['fEnd']) ?>">
                <input type="hidden" name="cs_dest"  value="<?= h($pv['fDestKey']) ?>">
                <input type="hidden" name="cs_grp"   value="<?= h($pv['grpAction']) ?>">
                <input type="hidden" name="cs_grpcode" value="<?= h($pv['grpCode']) ?>">
                <input type="hidden" name="cs_grpprog" value="<?= h($pv['grpProgram']) ?>">
                <?php if (!empty($_POST['cs_reopen'])): ?><input type="hidden" name="cs_reopen" value="1"><?php endif; ?>
                <input type="hidden" name="q" value="<?= h($q) ?>">
                <input type="hidden" name="root" value="<?= h($root) ?>">
                <input type="hidden" name="in_files" value="<?= $inFiles ? '1' : '' ?>">
            <?php };
          ?>
          <div style="margin-top:6px;padding:10px;background:#fff;border:1px solid #cfe6d6;border-radius:8px">
            <?php if (!empty($previewData['errors'])): ?>
              <div style="font-size:.72rem;color:#a33;font-weight:600;margin-bottom:4px">Fix these before confirming:</div>
              <ul style="margin:0 0 0 16px;padding:0;font-size:.72rem;color:#a33">
                <?php foreach ($previewData['errors'] as $er): ?><li><?= h($er) ?></li><?php endforeach; ?>
              </ul>
            <?php else: ?>
              <div style="font-size:.66rem;color:var(--grey-mid);margin-bottom:2px"><?= $pv['grpAction']==='ADD' ? 'Will file under' : 'New folder name' ?></div>
              <div class="bo-folder" style="font-size:.74rem;margin-bottom:8px">📁 <?= h($previewData['new_name']) ?></div>
              <?php if (!empty($previewData['checks'])): ?>
                <?php $pvAcc = (array)($previewData['accepted'] ?? []); ?>
                <div style="font-size:.66rem;color:var(--grey-mid);margin-bottom:3px">Pre-flight checks — fix each one, or tick <strong>Accept</strong> to go ahead anyway</div>
                <ul style="margin:0 0 8px 0;padding:0;list-style:none;font-size:.72rem;line-height:1.5">
                  <?php foreach ($previewData['checks'] as $ck):
                        $lv = $ck['level'] ?? 'info';
                        $ic = $lv === 'ok' ? '✓' : ($lv === 'warn' ? '⚠' : ($lv === 'error' ? '✖' : 'ℹ'));
                        $cl = $lv === 'ok' ? '#1A6B3A' : ($lv === 'warn' ? '#B26A00' : ($lv === 'error' ? '#C0211B' : '#666'));
                        $ckId = bs_check_id($ck); ?>
                    <li style="color:<?= $cl ?>;display:flex;gap:8px;align-items:flex-start;justify-content:space-between;padding:2px 0;border-bottom:1px dashed #eee">
                      <span><?= $ic ?> <?= h($ck['msg']) ?></span>
                      <?php if ($lv !== 'ok'): ?>
                        <label style="white-space:nowrap;font-weight:600;color:#374151;cursor:pointer">
                          <input type="checkbox" name="cs_accept[]" value="<?= h($ckId) ?>" form="csform<?= $rid ?>" class="csacc<?= $rid ?>"
                                 <?= in_array($ckId, $pvAcc, true) ? 'checked' : '' ?> onchange="csAccCheck(<?= $rid ?>)"> Accept</label>
                      <?php endif; ?>
                    </li>
                  <?php endforeach; ?>
                </ul>
                <?php if (!empty($previewData['accept_msg'])): ?>
                  <div style="font-size:.7rem;color:#C0211B;font-weight:600;margin-bottom:6px">✖ <?= h($previewData['accept_msg']) ?></div>
                <?php endif; ?>
              <?php endif; ?>

              <?php $pvRen = $previewData['grp_rename'] ?? null; if ($pvRen && !empty($pvRen['request_id'])): ?>
                <!-- ADD into a group whose name has the programme missing / misplaced: one-click rename (scope group). -->
                <form method="POST" style="margin:0 0 8px 0" onsubmit="return confirm(<?= h(json_encode("Rename the group folder (all its members follow)?\n\n" . $pvRen['from'] . "\n→ " . $pvRen['to'])) ?>);">
                  <input type="hidden" name="action" value="rename">
                  <input type="hidden" name="request_id" value="<?= (int)$pvRen['request_id'] ?>">
                  <input type="hidden" name="new_name" value="<?= h($pvRen['to']) ?>">
                  <input type="hidden" name="q" value="<?= h($q) ?>">
                  <input type="hidden" name="root" value="<?= h($root) ?>">
                  <input type="hidden" name="in_files" value="<?= $inFiles ? '1' : '' ?>">
                  <button type="submit" class="btn btn-outline btn-sm" title="<?= h($pvRen['to']) ?>">✏ Rename the group to the normalised name</button>
                  <span style="font-size:.64rem;color:var(--grey-mid)">then re-check this confirmation</span>
                </form>
              <?php endif; ?>
              <?php if ($pvGrpMult): ?>
                <!-- ADD, several matching GRPs: pick one, then re-preview. -->
                <form method="POST" style="margin:0 0 4px 0">
                  <input type="hidden" name="action" value="confirm_preview">
                  <?php $csHidden(); ?>
                  <div style="font-size:.66rem;color:var(--grey-mid);margin-bottom:3px">Choose the GRP to add to:</div>
                  <select name="cs_grpmain" style="width:100%;font-family:monospace;font-size:.72rem;padding:4px 6px;border:1.5px solid var(--grey-lt);border-radius:5px;margin-bottom:6px">
                    <?php foreach ($pvGrps as $gname): ?><option value="<?= h($gname) ?>"><?= h($gname) ?></option><?php endforeach; ?>
                  </select>
                  <button type="submit" class="btn btn-outline btn-sm">Use this GRP →</button>
                </form>
              <?php elseif ($pvBlock && !$pvOverride): ?>
                <!-- Blocked, no override (e.g. ADD but no GRP exists): must fix the form above. -->
                <div style="font-size:.7rem;color:#B26A00;font-weight:600">Cannot confirm yet — adjust the booking type / GRP code / programme above and re-check.</div>
              <?php else: ?>
                <form method="POST" id="csform<?= $rid ?>" onsubmit="return confirm('<?= $pv['grpAction']==='ADD' ? 'Move the folder into the GRP and mark Booked?' : 'Move the Dropbox folder to 001_Safari and mark Booked?' ?>');" style="margin:0">
                  <input type="hidden" name="action" value="confirm_safari">
                  <?php $csHidden(); ?>
                  <input type="hidden" name="cs_grpmain" value="<?= h($pv['grpMain']) ?>">
                  <?php if (!empty($previewData['programs'])): $pvPid = (int)($previewData['program_id'] ?? 0); ?>
                    <!-- Several itinerary programs: the one the client confirmed (iti_confirmed_service.php). -->
                    <label class="cs-prog" style="display:block;font-size:.66rem;color:var(--grey-mid);margin-bottom:6px;font-family:'Open Sans',sans-serif">Itinerary program confirmed by the client
                      <select name="cs_program" style="width:100%;font-size:.72rem;padding:4px 6px;border:1.5px solid var(--grey-lt);border-radius:5px">
                        <option value="0">Decide later (on the request page)</option>
                        <?php foreach ($previewData['programs'] as $pp):
                              $ppInfo = array_filter([$pp['kind_label'], $pp['calc_file'], $pp['made_at'] ? date('d M H:i', strtotime($pp['made_at'])) : null]); ?>
                          <option value="<?= (int)$pp['id'] ?>" <?= $pvPid === (int)$pp['id'] ? 'selected' : '' ?>>#<?= (int)$pp['id'] ?> <?= h($pp['title']) ?> — <?= h(implode(' · ', $ppInfo)) ?></option>
                        <?php endforeach; ?>
                      </select></label>
                  <?php endif; ?>
                  <?php if ($pvBlock && $pvOverride): ?>
                    <label style="display:flex;gap:6px;align-items:flex-start;font-size:.7rem;color:#B26A00;margin-bottom:6px;font-weight:600">
                      <input type="checkbox" name="cs_proceed" value="1" id="csproc<?= $rid ?>" onchange="csAccCheck(<?= $rid ?>)" style="margin-top:2px">
                      Proceed anyway — a GRP already exists for this date; create a second one deliberately.
                    </label>
                    <button type="submit" id="csbtn<?= $rid ?>" class="btn btn-red btn-sm" disabled>Continue anyway</button>
                  <?php else: ?>
                    <div style="display:flex;gap:6px;align-items:center">
                      <button type="submit" id="csbtn<?= $rid ?>" class="btn btn-red btn-sm"><?= $pv['grpAction']==='ADD' ? '✅ Add to GRP' : '✅ Confirm now' ?></button>
                      <span id="csnote<?= $rid ?>" style="font-size:.66rem;color:var(--grey-mid)"></span>
                    </div>
                  <?php endif; ?>
                </form>
                <script>document.addEventListener('DOMContentLoaded', function () { csAccCheck(<?= $rid ?>); });</script>
              <?php endif; ?>
            <?php endif; ?>
          </div>
          <?php endif; ?>

          <?php if ($canReschedule): $rid = (int)$r['id']; ?>
          <form method="POST" id="rs<?= $rid ?>" style="display:none;margin-top:6px;padding:10px;background:#eef3f9;border:1px solid #cfdcec;border-radius:8px">
            <input type="hidden" name="action" value="reschedule">
            <input type="hidden" name="request_id" value="<?= $rid ?>">
            <div style="font-size:.68rem;color:#1a3a5c;font-weight:600;margin-bottom:6px">
              📅 Reschedule — new dates as in the Excel<?= $isPostponed
                ? ' · postponed until ' . h(date('d M Y', strtotime($r['postpone_until'] ?? 'now')))
                : ' · now ' . h(pp_dates_label($pcode)) ?></div>
            <div style="display:flex;flex-direction:column;gap:5px;font-family:'Open Sans',sans-serif">
              <?php foreach ([['cs_start', 'Start', 'DDMMM', '', false], ['cs_mid', 'Middle', 'DDMMM / NA', 'NA', true],
                              ['cs_mid2', 'Middle 2', 'DDMMM / NA', 'NA', true], ['cs_end', 'End', 'DDMMMYYYY', '', false]]
                             as [$fname, $flbl, $ffmt, $fval, $fna]): ?>
              <div class="cs-date" style="display:flex;align-items:center;gap:6px">
                <label style="font-size:.7rem;color:var(--grey-dk);width:130px;flex-shrink:0;margin:0"><?= h($flbl) ?>
                  <span style="color:var(--grey-mid);font-size:.64rem">(<?= h($ffmt) ?>)</span></label>
                <input type="text" name="<?= $fname ?>" value="<?= h($fval) ?>" spellcheck="false" data-fmt="<?= $fname === 'cs_end' ? 'long' : 'short' ?>"
                       style="width:130px;font-family:monospace;font-size:.74rem;padding:4px 6px;border:1.5px solid var(--grey-lt);border-radius:5px;text-transform:uppercase">
                <span style="position:relative;display:inline-flex">
                  <button type="button" class="btn btn-outline btn-sm" title="Pick from calendar" onclick="csPick(this)" style="padding:2px 7px">📅</button>
                  <input type="date" tabindex="-1" aria-hidden="true" onchange="csPicked(this)"
                         style="position:absolute;left:0;bottom:0;width:1px;height:1px;opacity:0;border:0;padding:0">
                </span>
                <?php if ($fna): ?>
                  <button type="button" class="btn btn-outline btn-sm" style="padding:2px 7px;font-size:.66rem"
                          onclick="this.parentNode.querySelector('input[type=text]').value='NA'">NA</button>
                <?php endif; ?>
              </div>
              <?php endforeach; ?>
            </div>
            <div style="margin-top:8px;display:flex;gap:6px;align-items:center">
              <button type="submit" class="btn btn-sm" style="background:#1a3a5c;border-color:#1a3a5c;color:#fff;font-weight:700"
                      onclick="return confirm('Rename the Dropbox folder to the new dates and update the Hub?')">📅 Reschedule</button>
              <button type="button" class="btn btn-outline btn-sm" onclick="toggleEl('rs<?= $rid ?>')">Cancel</button>
              <span style="font-size:.66rem;color:var(--grey-mid)">Payment tag / _CK are kept · the booking-team email opens next</span>
            </div>
          </form>
          <?php endif; ?>

          <?php if ($canPostpone): ?>
          <form method="POST" id="pp<?= (int)$r['id'] ?>" style="display:none;margin-top:6px;padding:10px;background:#fff7ec;border:1px solid #f0d9b5;border-radius:8px"
                onsubmit="return confirm('Postpone: replace the dates with _POSTPONED and move the folder to 001_Safari/00_POSTPONED?')">
            <input type="hidden" name="action" value="postpone">
            <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
            <div style="font-size:.68rem;color:#B26A00;font-weight:600;margin-bottom:6px">⏸ Postpone <?= h(pp_dates_label($pcode)) ?> — new dates not known yet</div>
            <label style="font-size:.7rem;color:var(--grey-dk)">New dates due by
              <input type="date" name="pp_until" value="<?= h(date('Y-m-d', strtotime('+12 months'))) ?>" required
                     style="font-size:.74rem;padding:3px 6px;border:1.5px solid var(--grey-lt);border-radius:5px;margin-left:6px"></label>
            <div style="font-size:.64rem;color:var(--grey-mid);margin-top:4px">Default: 12 months from today. The agent and the admins are reminded 60 and 30 days before, and when it passes.</div>
            <div style="margin-top:8px;display:flex;gap:6px">
              <button type="submit" class="btn btn-sm" style="background:#B26A00;border-color:#B26A00;color:#fff;font-weight:700">⏸ Postpone</button>
              <button type="button" class="btn btn-outline btn-sm" onclick="toggleEl('pp<?= (int)$r['id'] ?>')">Cancel</button>
            </div>
          </form>
          <?php endif; ?>
        </td>
        <td><span class="badge"><?= h($psLabel) ?></span></td>
        <td>
          <?php if ($inSafari):
              $ph = $provHint[(int)$r['id']] ?? null; ?>
          <form method="POST" style="display:flex;gap:6px;align-items:center;margin:0;flex-wrap:wrap"
                <?php if ($ph): ?>data-prov-msg="<?= h('⏳ This booking ' . ($ph['born_provisional'] ? 'was born PROVISIONAL and ' : 'is still PROGRESS and ')
                    . ($ph['invoices'] ? 'nothing is paid on its invoice' . ($ph['invoices'] > 1 ? 's' : '') : 'has no invoice yet')
                    . ".\n\nHas the client really confirmed it? If not, choose Provisional: a provisional booking is not counted as sold.\n\nOK = set %s anyway.") ?>"<?php endif; ?>
                onsubmit="if (this.dataset.provMsg && ['Deposit','Balance','Balance-Cash','Paid'].indexOf(this.new_status.value) >= 0 && !confirm(this.dataset.provMsg.replace('%s', this.new_status.value))) return false; return confirm('<?= $isGrp ? 'GROUP: this renames the shared group folder and updates ALL its bookings.\\n\\n' : '' ?>Rename the Dropbox folder and set to ' + this.new_status.value + '?\n\nThis renames the real Dropbox folder.');">
            <input type="hidden" name="action" value="change_status">
            <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
            <input type="hidden" name="q" value="<?= h($q) ?>">
            <input type="hidden" name="root" value="<?= h($root) ?>">
            <input type="hidden" name="in_files" value="<?= $inFiles ? '1' : '' ?>">
            <select name="new_status" class="m-input" style="width:150px;padding:5px 8px;font-size:.8rem">
              <?php foreach ($STATUS_MAP as $st => $stDef):
                  // Not confirmed yet (private, no dates): Booked statuses come only
                  // from Confirm Safari, so they are not offered here.
                  if (!$isGrp && $stDef['status'] === 'Booked' && stripos($folder, '_START') === false) continue; ?>
                <?php $prop = $ph && $ph['born_provisional'] && $st === 'Provisional'; ?>
                <option value="<?= h($st) ?>"<?= $prop ? ' selected' : '' ?>><?= h($st) ?><?= $prop ? ' (proposed)' : '' ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-red btn-sm"><?= $isGrp ? 'Apply (group)' : 'Apply' ?></button>
            <?php if ($ph): ?>
            <div style="flex-basis:100%;font-size:.66rem;color:#B26A00" title="<?= h($ph['text']) ?>">⏳ <?= $ph['born_provisional']
                ? 'Born provisional, ' . ($ph['invoices'] ? 'nothing paid' : 'no invoice') . ': Provisional proposed (not sold)'
                : 'No invoice yet: not confirmed by the client? → Provisional (not sold)' ?></div>
            <?php endif; ?>
          </form>
          <?php else: ?>
          <span style="color:var(--grey-mid)">—</span>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
  <?php if ($orphanFiles): ?>
    <h3 style="font-size:.9rem;margin:22px 0 8px"><?= $isContracts ? 'Matching files' : 'Files not linked to a booking' ?></h3>
    <div class="table-wrap">
    <table class="bo-table">
      <thead><tr><th>File</th><th>Folder</th><th style="width:240px">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($orphanFiles as $of):
          $oDir  = trim(dirname($of['path']), '/');                  // 001_Safari/Foo/Bar
          $oWin  = '%DROPBOX_HOME%\\' . str_replace('/', '\\', $oDir);
          $oOpen = 'savannah://open?path=' . implode('/', array_map('rawurlencode', explode('/', $oDir)));
      ?>
        <tr>
          <td class="bo-folder">📄 <?= h($of['name']) ?></td>
          <td class="bo-folder" style="color:var(--grey-mid)"><?= h($oDir ?: '—') ?></td>
          <td>
            <div style="font-family:'Open Sans',sans-serif">
              <a href="<?= h($oOpen) ?>" title="Open the folder in Windows Explorer" style="font-size:.68rem;text-decoration:none">📂 Open folder</a>
              <?php if (!$isContracts): ?>
              <a href="<?= h(savannah_calc_url_for($oDir)) ?>" title="Open the quotation Excel (*_Calc.xlsx; if several, the highest number)" style="font-size:.68rem;text-decoration:none;margin-left:8px">📊 Excel</a>
              <?php endif; ?>
              <a href="#" data-copy="<?= h($oWin) ?>" onclick="copyPath(this);return false" title="Copy Windows path of the folder" style="font-size:.68rem;text-decoration:none;margin-left:8px">📋 Copy path</a>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  <?php endif; ?>
  <?php endif; ?>
<?php else: ?>
  <p style="color:var(--grey-mid);padding:20px">Search a customer name or folder to begin.</p>
<?php endif; ?>

<script>
// Booking gate from a row: start the check, then read the documents one by one (nudge) until the result.
var BO_GATE_CSRF = <?= json_encode(csrf_token()) ?>;
function boGateRun(a) {
  var box = a.closest('.bo-gate'), rid = box.dataset.rid;
  var post = function (action) {
    var fd = new FormData(); fd.append('action', action); fd.append('request_id', rid); fd.append('csrf', BO_GATE_CSRF);
    return fetch('booking_gate.php', {method: 'POST', body: fd, credentials: 'same-origin'}).then(function (r) { return r.json(); });
  };
  var show = function (html) { box.innerHTML = html; };
  var link = function (txt, col) { return '<a href="request_view.php?id=' + rid + '#rv-gate" target="_blank" style="text-decoration:none;font-weight:700;color:' + col + '">' + txt + '</a>'; };
  var done = function (d) {
    if (d.ok === false) { show(link('⚠ ' + (d.error || 'error'), '#a33')); return; }
    if (d.state === 'running' || d.state === 'queued') {
      show(link('⏳ Check running ' + ((d.run || {}).docs_done || 0) + '/' + ((d.run || {}).docs_total || 0), '#1a3a5c'));
      post('nudge').then(done).catch(function () { show(link('⏳ Check running — result on the request page', '#1a3a5c')); });
      return;
    }
    var st = {passed: ['🟢 Check passed', '#1A6B3A'], blocked: ['🔴 Check blocked (' + (d.blocking || []).length + ')', '#a33'],
              error: ['⚠ Check error', '#a33'], overridden: ['🔓 Check unlocked', '#6B4FA0'], stale: ['🟡 Check out of date', '#8a6d00']}[d.state] || ['Check: ' + d.state, '#555'];
    show(link(st[0], st[1]) + ' <span style="color:var(--grey-mid)">— details on the request page</span>');
  };
  show('<span style="color:#1a3a5c">⏳ collecting documents…</span>');
  post('run').then(done).catch(function (e) { show(link('⚠ ' + e.message, '#a33')); });
}
// Confirm Safari: the confirm button is enabled only when every non-green check is accepted
// (and, for a duplicate GRP, "Proceed anyway" is ticked). The server re-checks on submit.
function csAccCheck(rid) {
  var btn = document.getElementById('csbtn' + rid);
  if (!btn) return;
  var boxes = document.querySelectorAll('.csacc' + rid), open = 0;
  for (var i = 0; i < boxes.length; i++) { if (!boxes[i].checked) open++; }
  var proc = document.getElementById('csproc' + rid);
  btn.disabled = open > 0 || (proc && !proc.checked);
  var note = document.getElementById('csnote' + rid);
  if (note) note.textContent = open > 0 ? (open + ' check(s) to accept before confirming') : '';
}

function toggleRename(id) {
  var f = document.getElementById('rn' + id);
  if (f) f.style.display = (f.style.display === 'none' || !f.style.display) ? 'block' : 'none';
}
// Re-link form reopened after "folder not found": bring it into view.
(function () {
  var f = document.querySelector('form[data-relink]');
  if (f) { f.scrollIntoView({block: 'center'}); if (f.current_path) f.current_path.focus(); }
})();
// Toggle any inline box (e.g. the re-group form) by full element id.
// ── CK: Re-check a booking folder from its row (same endpoint as the CK tracker).
// While it runs the old report link is hidden ("Report in progress"); the row is
// polled and shows the new report when it is in.
(function () {
  var COL = {green: '#1A6B3A', yellow: '#8a6d3b', red: '#a33'};
  var running = {};   // ck id -> {box, prev, since}
  var timer = null;
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : s; return d.innerHTML; }
  function busy(box, on, msg) {
    var rep = box.querySelector('.bo-ck-rep'), run = box.querySelector('.bo-ck-run');
    if (on) {
      box.dataset.old = box.dataset.old || rep.innerHTML;
      rep.innerHTML = '<span style="color:#1a3a5c;font-weight:700">⏳ Report in progress</span>';
      run.style.display = 'none';
    } else {
      if (msg) rep.innerHTML = msg; else if (box.dataset.old) rep.innerHTML = box.dataset.old;
      delete box.dataset.old;
      run.style.display = '';
    }
  }
  function poll() {
    var ids = Object.keys(running);
    if (!ids.length) { clearInterval(timer); timer = null; return; }
    fetch('ck_tracker.php?status=1&ids=' + ids.join(','), {credentials: 'same-origin'})
      .then(function (r) { return r.json(); })
      .then(function (st) {
        ids.forEach(function (id) {
          var s = st[id], r = running[id];
          if (s && (!s.running || s.check !== r.prev)) {
            delete running[id];
            if (s.check && s.check !== r.prev) {
              busy(r.box, false, '<a href="ck_report.php?id=' + s.check + '" target="_blank" style="text-decoration:none;font-weight:700;color:' +
                (COL[s.overall] || '#6B7280') + '">📄 Open report · ' + esc(String(s.overall || '').toUpperCase()) +
                ' <span style="font-weight:400;color:var(--grey-mid)">' + esc(s.at) + ' ✓ new</span></a>');
              r.box.dataset.check = s.check;
            } else {
              busy(r.box, false);
              r.box.insertAdjacentHTML('beforeend', ' <span style="color:#a33">⚠ check did not finish — try again</span>');
            }
          } else if (Date.now() - r.since > 12 * 60000) {
            delete running[id];
            busy(r.box, false);
          }
        });
      }).catch(function () {});
  }
  function watch(box) {
    running[box.dataset.ck] = {box: box, prev: parseInt(box.dataset.check || '0', 10), since: Date.now()};
    busy(box, true);
    if (!timer) timer = setInterval(poll, 15000);
  }
  window.boRecheck = function (a) {
    var box = a.closest('.bo-ck');
    var fd = new FormData();
    fd.append('action', 'run_check'); fd.append('ajax', '1'); fd.append('ck_ids', box.dataset.ck);
    busy(box, true);
    fetch('ck_tracker.php', {method: 'POST', body: fd, credentials: 'same-origin'})
      .then(function (r) { return r.json(); })
      .then(function (d) {
        var res = (d.results || {})[box.dataset.ck] || {ok: false, msg: 'not started'};
        if (res.ok) watch(box);
        else { busy(box, false); box.insertAdjacentHTML('beforeend', ' <span style="color:#a33">⚠ ' + esc(res.msg || 'could not start the check') + '</span>'); }
      })
      .catch(function (e) { busy(box, false); box.insertAdjacentHTML('beforeend', ' <span style="color:#a33">⚠ ' + esc(e.message) + '</span>'); });
  };
  document.querySelectorAll('.bo-ck[data-running="1"]').forEach(watch);
})();

function toggleEl(elId) {
  var f = document.getElementById(elId);
  if (f) f.style.display = (f.style.display === 'none' || !f.style.display) ? 'block' : 'none';
}
// Confirm Safari on a Lost request: ask once to reopen it (Lost → Quoted); the server reopens it at the confirm.
function csReopen(form, name, reason) {
  var f = form.querySelector('input[name="cs_reopen"]');
  if (!f || f.value === '1') return true;
  if (!confirm(name + ' is Lost' + (reason ? ' (' + reason + ')' : '') + '.\n\nReopen it (status → Quoted) and continue with the confirmation?')) return false;
  f.value = '1';
  return true;
}

// Confirm Safari dates: 📅 opens the native calendar on a hidden date input;
// the picked day is written back as DDMMM (Start/Middle) or DDMMMYYYY (End).
var CS_MON = ['JAN','FEB','MAR','APR','MAY','JUN','JUL','AUG','SEP','OCT','NOV','DEC'];
function csParse(txt, fallbackYear) {
  var m = /^(\d{1,2})([A-Z]{3})(\d{4})?$/.exec((txt || '').trim().toUpperCase());
  if (!m || CS_MON.indexOf(m[2]) < 0) return null;
  var y = m[3] || fallbackYear || new Date().getFullYear();
  return y + '-' + String(CS_MON.indexOf(m[2]) + 1).padStart(2, '0') + '-' + m[1].padStart(2, '0');
}
// Full date (YYYY-MM-DD) of a date row: the day picked from the calendar if the
// text still matches it, else the typed DDMMM[YYYY] with the given year hint.
function csRowIso(txt, yearHint) {
  var d = txt.dataset.iso;
  if (d && csParse(txt.value, d.slice(0, 4)) === d) return d;
  return csParse(txt.value, yearHint);
}
function csPick(btn) {
  var picker = btn.nextElementSibling;
  var row    = btn.closest('.cs-date');
  var txt    = row.querySelector('input[type=text]');
  var rows   = Array.prototype.slice.call(row.parentNode.querySelectorAll('.cs-date'));
  var endIn  = row.parentNode.querySelector('input[name=cs_end]');
  var endIso = endIn ? csParse(endIn.value) : null;
  // The closest earlier date already set (Start, then Middle…): an empty field
  // opens its calendar on that month, and it gives DDMMM dates their year.
  var anchor = null;
  rows.slice(0, rows.indexOf(row)).forEach(function (r) {
    var t = r.querySelector('input[type=text]');
    var d = csRowIso(t, endIso ? endIso.slice(0, 4) : (anchor ? anchor.slice(0, 4) : null));
    if (d) anchor = d;
  });
  var year = endIso && txt !== endIn ? endIso.slice(0, 4) : (anchor ? anchor.slice(0, 4) : null);
  var iso  = csRowIso(txt, year);
  // Safari across New Year (e.g. 28DEC → 05JAN2027): Start belongs to the year before.
  if (iso && endIso && iso > endIso && txt !== endIn) iso = (parseInt(iso.slice(0, 4), 10) - 1) + iso.slice(4);
  iso = iso || anchor || endIso;
  picker.value = iso || '';
  try { picker.showPicker(); } catch (e) { picker.focus(); picker.click(); }
}
function csPicked(picker) {
  if (!picker.value) return;
  var p   = picker.value.split('-');               // YYYY-MM-DD
  var txt = picker.closest('.cs-date').querySelector('input[type=text]');
  txt.value = p[2] + CS_MON[parseInt(p[1], 10) - 1] + (txt.getAttribute('data-fmt') === 'long' ? p[0] : '');
  txt.dataset.iso = picker.value;                  // keep the year for the next rows
}
// Copy text (Windows path or folder name) to the clipboard.
function copyPath(el) {
  var t = el.getAttribute('data-copy') || el.getAttribute('data-path') || '';
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(t).then(function(){ flashCopied(el); }, function(){ fallbackCopy(t, el); });
  } else { fallbackCopy(t, el); }
}
function fallbackCopy(t, el) {
  var ta = document.createElement('textarea');
  ta.value = t; ta.style.position = 'fixed'; ta.style.opacity = '0';
  document.body.appendChild(ta); ta.select();
  try { document.execCommand('copy'); flashCopied(el); } catch (e) { prompt('Copy this path:', t); }
  document.body.removeChild(ta);
}
function flashCopied(el) { var o = el.textContent; el.textContent = '✓ Copied'; setTimeout(function(){ el.textContent = o; }, 1200); }
// Opened from a request's "Confirm Safari" button (request_view.php):
// show that request's confirm form straight away.
(function () {
  // open_confirm=<id> (request_view) or open=rs<id> / pp<id> (postponed.php)
  var id = <?= (int)($_GET['open_confirm'] ?? 0) ?>;
  var other = <?= json_encode(preg_match('/^(rs|pp)\d+$/', (string)($_GET['open'] ?? '')) ? (string)$_GET['open'] : '') ?>;
  var f = (id && document.getElementById('cs' + id)) || (other && document.getElementById(other));
  if (!f) return;
  f.style.display = 'block';
  f.scrollIntoView({block: 'center'});
})();
</script>

<?php if ($rows) {
    $templates     = [];   // no template picker here: subject = folder name, free body
    $send_to_suggestions = ck_mail_suggestions($db);   // "+ Add…": booking team + colleagues
    $send_ajax_url = 'backoffice.php';
    include 'includes/send_modal.php';
} ?>

<?php if ($bookingEmail): ?>
<!-- Post-confirmation booking email (ports the Java "Send Booking Email" dialog). -->
<div id="mailOverlay" style="display:flex;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:200;align-items:center;justify-content:center">
  <div style="background:#fff;border-radius:10px;max-width:720px;width:94%;max-height:92vh;overflow:auto;padding:20px;box-shadow:0 12px 40px rgba(0,0,0,.3)">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
      <div style="font-size:1.05rem;font-weight:700">✉ Send booking email</div>
      <button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById('mailOverlay').style.display='none'">✕</button>
    </div>
    <div id="mailStatus" style="display:none;margin-bottom:10px;border-radius:6px;padding:8px 12px;font-size:.82rem"></div>
    <div class="form-group"><label for="mail_to">To</label>
      <input type="text" id="mail_to" value="<?= h($bookingEmail['to']) ?>" style="width:100%"></div>
    <div class="form-group"><label for="mail_cc">Cc</label>
      <input type="text" id="mail_cc" value="<?= h($bookingEmail['cc']) ?>" style="width:100%"></div>
    <div class="form-group"><label for="mail_subject">Subject</label>
      <input type="text" id="mail_subject" value="<?= h($bookingEmail['subject']) ?>" style="width:100%"></div>
    <div class="form-group"><label for="mail_body">Body</label>
      <textarea id="mail_body" rows="14" style="width:100%;font-family:inherit;line-height:1.5"><?= h($bookingEmail['body']) ?></textarea></div>
    <input type="hidden" id="mail_request_id" value="<?= (int)$bookingEmail['request_id'] ?>">
    <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:8px">
      <button type="button" class="btn btn-outline" onclick="document.getElementById('mailOverlay').style.display='none'">Skip</button>
      <button type="button" class="btn btn-red" id="mail_send_btn" onclick="sendBookingEmail()">Send email</button>
    </div>
  </div>
</div>
<script>
function sendBookingEmail() {
  var btn = document.getElementById('mail_send_btn');
  var st  = document.getElementById('mailStatus');
  var body = new URLSearchParams({
    request_id: document.getElementById('mail_request_id').value,
    to:      document.getElementById('mail_to').value,
    cc:      document.getElementById('mail_cc').value,
    subject: document.getElementById('mail_subject').value,
    body:    document.getElementById('mail_body').value
  });
  btn.disabled = true; btn.textContent = 'Sending…';
  fetch('ajax_booking_email.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body })
    .then(function (r) { return r.json(); })
    .then(function (j) {
      if (j && j.success) {
        st.textContent = '✔ Email sent.'; st.style.background = '#DCFCE7'; st.style.color = '#166534'; st.style.display = 'block';
        setTimeout(function () { document.getElementById('mailOverlay').style.display = 'none'; }, 900);
      } else { throw new Error((j && j.message) || 'Send failed.'); }
    })
    .catch(function (e) { st.textContent = '⚠ ' + e.message; st.style.background = '#FEE2E2'; st.style.color = '#991B1B'; st.style.display = 'block'; })
    .finally(function () { btn.disabled = false; btn.textContent = 'Send email'; });
}
</script>
<?php endif; ?>

<?php include 'includes/footer.php'; ?>

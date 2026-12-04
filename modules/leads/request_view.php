<?php
ob_start();
require_once 'config.php';
require_once 'includes/folder_parser.php';
require_once 'includes/mail_helper.php';
require_once 'includes/booking_service.php';
requireLogin();

// req_folder_path() lives in includes/booking_service.php.

$id  = (int)($_GET['id'] ?? 0);
$db  = db();
$cu  = current_user();

// ── Send email AJAX ──────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    ob_end_clean();
    header('Content-Type: application/json');
    $action = $_POST['action'];

    if ($action === 'preview_email') {
        $req_id = (int)$_POST['request_id'];
        $tpl_id = (int)$_POST['template_id'];
        $req = $db->prepare("SELECT r.*, a.name AS agent_name, u.email AS agent_email
            FROM requests r
            LEFT JOIN agents a ON a.id = r.agent_id
            LEFT JOIN users  u ON u.agent_id = r.agent_id
            WHERE r.id = ?");
        $req->execute([$req_id]);
        $row = $req->fetch(PDO::FETCH_ASSOC);
        $tpl = $db->prepare("SELECT * FROM email_templates WHERE id=? AND active=1");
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

    if ($action === 'send_email') {
        try {
            $req_id  = (int)$_POST['request_id'];
            $to      = trim($_POST['to']      ?? '');
            $subject = trim($_POST['subject'] ?? '');
            $body    = trim($_POST['body']    ?? '');
            if (!$to || !$subject || !$body) {
                echo json_encode(['ok'=>false,'msg'=>'Missing required fields.']); exit;
            }
            $req = $db->prepare("SELECT r.*, a.name AS agent_name, u.email AS agent_email
                FROM requests r
                LEFT JOIN agents a ON a.id = r.agent_id
                LEFT JOIN users  u ON u.agent_id = r.agent_id
                WHERE r.id = ?");
            $req->execute([$req_id]);
            $row = $req->fetch(PDO::FETCH_ASSOC);
            if (!$row) { echo json_encode(['ok'=>false,'msg'=>'Request not found.']); exit; }
            $from_name  = $row['agent_name']  ?? 'Savannah Explorers';
            $from_email = $row['agent_email'] ?? '';
            if (!$from_email) {
                echo json_encode(['ok'=>false,'msg'=>'No email for agent linked to this request.']); exit;
            }
            $attachments = []; $attachment_names = [];
            if (!empty($_FILES['attachments']['name'][0])) {
                foreach ($_FILES['attachments']['name'] as $i => $name) {
                    if ($_FILES['attachments']['error'][$i] === UPLOAD_ERR_OK) {
                        $attachments[]      = ['tmp_path'=>$_FILES['attachments']['tmp_name'][$i],'name'=>$name];
                        $attachment_names[] = $name;
                    }
                }
            }
            $sent = send_hub_email($to, $subject, $body, $from_name, $from_email, $from_email, $attachments);
            if ($sent) {
                log_email_note($db, $req_id, $cu['id'] ?? null, $subject, $body, $attachment_names);
                echo json_encode(['ok'=>true]);
            } else {
                echo json_encode(['ok'=>false,'msg'=>'Send failed.']);
            }
        } catch (Throwable $e) {
            echo json_encode(['ok'=>false,'msg'=>'Error: '.$e->getMessage()]);
        }
        exit;
    }

    // ── Copy standard program templates into the request folder ────────────────
    if ($action === 'copy_programs') {
        try {
            $programs = $_POST['programs'] ?? [];
            if (!is_array($programs)) $programs = [];
            $prognum = trim($_POST['prognum'] ?? '');
            if ($prognum === '') {
                echo json_encode(['ok'=>false,'msg'=>'Enter a valid ProgNumber (no \ / : * ? " < > |).']); exit;
            }
            $cpId = (int)($_POST['request_id'] ?? 0);
            // Same rule as the Edit button: admin/manager, accountant, or the seller's own request.
            if (isLeadsRestricted() && !in_array($cu['role_name'] ?? '', ['accountant'], true)) {
                $own = $db->prepare("SELECT agent_id FROM requests WHERE id=?");
                $own->execute([$cpId]);
                if ((int)$own->fetchColumn() !== getStaffAgentId()) {
                    echo json_encode(['ok'=>false,'msg'=>'Only the seller of this request can copy programs.']); exit;
                }
            }
            $res = bs_copy_programs($db, $cpId, $prognum, $programs);
            echo json_encode($res);
        } catch (Throwable $e) {
            echo json_encode(['ok'=>false,'msg'=>'Error: '.$e->getMessage()]);
        }
        exit;
    }

    // ── Next ProgNumber: max existing NN_ prefix in the folder + 1 ─────────────
    if ($action === 'next_prognum') {
        try {
            $req_id = (int)($_POST['request_id'] ?? 0);
            $rq = $db->prepare("SELECT practice_code, group_folder, dropbox_url FROM requests WHERE id=?");
            $rq->execute([$req_id]);
            $rr = $rq->fetch(PDO::FETCH_ASSOC);
            if (!$rr) { echo json_encode(['ok'=>false]); exit; }

            $destDir = req_folder_path($rr);
            if ($destDir === '') { echo json_encode(['ok'=>true,'next'=>'01']); exit; }

            require_once 'dropbox_helper.php';
            $token = dropbox_get_access_token();
            echo json_encode(['ok'=>true, 'next'=>bs_next_prognum($token, $destDir)]);
        } catch (Throwable $e) {
            echo json_encode(['ok'=>false]);
        }
        exit;
    }

    // ── Re-link folder: find it by name in Dropbox and refresh dropbox_url ──────
    // Use after a folder was moved by hand (e.g. into /001_Safari/00_2026 archive).
    if ($action === 'relink_folder') {
        try {
            $req_id = (int)($_POST['request_id'] ?? 0);
            $rq = $db->prepare("SELECT practice_code, group_folder, dropbox_url FROM requests WHERE id=?");
            $rq->execute([$req_id]);
            $rr = $rq->fetch(PDO::FETCH_ASSOC);
            if (!$rr) { echo json_encode(['ok'=>false,'msg'=>'Request not found.']); exit; }

            $name = trim($rr['practice_code'] ?? '');
            if ($name === '') { echo json_encode(['ok'=>false,'msg'=>'This request has no folder name to search.']); exit; }

            require_once 'dropbox_helper.php';
            require_once 'includes/folder_link_service.php';
            $token = dropbox_get_access_token();
            // 1. Its Dropbox folder id: exact even after a move / rename outside the Hub (heals the link, timeline, warnings).
            $h = folder_heal($db, $token, ['id' => $req_id] + $rr);
            $f = $h['_folder'];
            if (in_array($f['state'], ['ok', 'relinked'], true) && $f['path']) {
                echo json_encode(['ok'=>true, 'path'=>$f['path'], 'relinked'=>$f['state'] === 'relinked', 'warnings'=>$f['warnings']]); exit;
            }
            if ($f['state'] === 'deleted') { echo json_encode(['ok'=>false,'msg'=>$f['error']]); exit; }
            // 2. No id stored yet: search by name (tolerant of name drift).
            $res   = dropbox_relink_find($token, $name);
            if (in_array($res['result'], ['exact','stem','core'], true)) {
                $m = dropbox_get_metadata($token, $res['path']);
                fl_link_set($db, $req_id, $res['path'], $m ? (string)$m['id'] : '');   // a GRP member also gets its real group_folder
                echo json_encode(['ok'=>true, 'path'=>$res['path']]); exit;
            }
            if ($res['result'] === 'ambiguous') {
                $paths = array_map(fn($c) => $c['path'], $res['candidates']);
                echo json_encode(['ok'=>false,'msg'=>'Multiple folders match "'.$name.'": '.implode(' | ', $paths).'. Tidy them in Dropbox, then retry.']); exit;
            }
            echo json_encode(['ok'=>false,'msg'=>'Folder "'.$name.'" not found in Dropbox (renamed or deleted?).']); exit;
        } catch (Throwable $e) {
            echo json_encode(['ok'=>false,'msg'=>'Error: '.$e->getMessage()]);
        }
        exit;
    }

    // ── Reopen a cancelled booking as a quote (includes/folder_service.php folder_reopen_quote) ──
    // Dry run unless confirm=1. Admin / manager, or the seller of the request.
    if ($action === 'reopen_quote') {
        try {
            $req_id = (int)($_POST['request_id'] ?? 0);
            if (isLeadsRestricted()) {
                $own = $db->prepare("SELECT agent_id FROM requests WHERE id=?");
                $own->execute([$req_id]);
                if ((int)$own->fetchColumn() !== getStaffAgentId()) {
                    echo json_encode(['ok'=>false,'msg'=>'Only the seller of this request can reopen it.']); exit;
                }
            }
            require_once 'dropbox_helper.php';
            require_once 'includes/folder_service.php';
            $go  = ($_POST['confirm'] ?? '') === '1';
            $res = folder_reopen_quote($db, $req_id, ['status' => (string)($_POST['status'] ?? 'Quoted')], $go, (int)($cu['id'] ?? 0) ?: null);
            if (!$res['ok']) $res['msg'] = $res['error'];
            echo json_encode($res);
        } catch (Throwable $e) {
            echo json_encode(['ok'=>false,'msg'=>'Error: '.$e->getMessage()]);
        }
        exit;
    }

    // ── Re-link candidates: folders in Dropbox that might be this booking ───────
    if ($action === 'relink_candidates') {
        try {
            $req_id = (int)($_POST['request_id'] ?? 0);
            $rq = $db->prepare("SELECT practice_code, customer_name FROM requests WHERE id=?");
            $rq->execute([$req_id]);
            $rr = $rq->fetch(PDO::FETCH_ASSOC);
            if (!$rr) { echo json_encode(['ok'=>false,'msg'=>'Request not found.']); exit; }

            $name  = trim($rr['practice_code'] ?? '');
            $custQ = preg_replace('/_START.*$/i', '', $name);              // drop dates/status tail
            $custQ = preg_replace('/^\d{1,2}_\d{1,2}[A-Za-z]{3,5}_/', '', $custQ); // drop "08_31AUG_"
            $custQ = preg_replace('/^[A-Za-z]{2,6}\d{2,6}_/', '', $custQ); // drop inserted "GRP1906_"
            $queries = array_values(array_unique(array_filter([
                preg_replace('/_START.*$/i', '', $name),
                $custQ,
                trim($rr['customer_name'] ?? ''),
            ], fn($x) => trim((string)$x) !== '')));

            require_once 'dropbox_helper.php';
            $token = dropbox_get_access_token();
            $seen = []; $out = [];
            foreach ($queries as $q) {
                foreach (dropbox_search_folders($token, $q, '', 15) as $h) {
                    if (!isset($seen[$h['path']])) { $seen[$h['path']] = 1; $out[] = $h; }
                    if (count($out) >= 20) break 2;
                }
            }
            echo json_encode(['ok'=>true, 'candidates'=>$out]);
        } catch (Throwable $e) {
            echo json_encode(['ok'=>false,'msg'=>'Error: '.$e->getMessage()]);
        }
        exit;
    }

    // ── Re-link free search: folders matching a typed term (manual picker) ──────
    if ($action === 'relink_search') {
        try {
            $q = trim($_POST['q'] ?? '');
            if ($q === '') { echo json_encode(['ok'=>true, 'candidates'=>[]]); exit; }
            require_once 'dropbox_helper.php';
            $token = dropbox_get_access_token();
            echo json_encode(['ok'=>true, 'candidates'=>dropbox_search_folders($token, $q, '', 25)]);
        } catch (Throwable $e) {
            echo json_encode(['ok'=>false, 'msg'=>'Error: '.$e->getMessage()]);
        }
        exit;
    }

    // ── Re-link set: link this booking to a chosen/pasted Dropbox path ──────────
    if ($action === 'relink_set') {
        try {
            $req_id = (int)($_POST['request_id'] ?? 0);
            $path   = trim($_POST['path'] ?? '');
            if ($path === '' || $path[0] !== '/') { echo json_encode(['ok'=>false,'msg'=>'Enter a Dropbox path starting with /.']); exit; }
            $chk = $db->prepare("SELECT id FROM requests WHERE id=?"); $chk->execute([$req_id]);
            if (!$chk->fetch()) { echo json_encode(['ok'=>false,'msg'=>'Request not found.']); exit; }

            require_once 'dropbox_helper.php';
            require_once 'includes/folder_link_service.php';
            $token = dropbox_get_access_token();
            $m = dropbox_get_metadata($token, $path);
            if (!$m || $m['tag'] !== 'folder') { echo json_encode(['ok'=>false,'msg'=>'That path does not exist in Dropbox (or is not a folder).']); exit; }
            $path   = $m['path'];
            // dropbox_url + its id (the stable link from now on); a GRP member also gets its real group_folder
            fl_link_set($db, $req_id, $path, (string)$m['id']);
            echo json_encode(['ok'=>true, 'path'=>$path]);
        } catch (Throwable $e) {
            echo json_encode(['ok'=>false,'msg'=>'Error: '.$e->getMessage()]);
        }
        exit;
    }

    echo json_encode(['ok'=>false,'msg'=>'Unknown action']); exit;
}

// Reasons a request can be marked Lost (slug => label). Used by the status
// handler below, the "Lost" modal in the view and the inline status in requests.php.
$LOST_REASONS = bs_lost_reasons();

// ── Inline status update — logic in bs_set_request_status() (booking_service.php) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['quick_status'])) {
    $newStatus = trim($_POST['quick_status']);
    $isXhr     = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    $res = bs_set_request_status($db, $id, $newStatus, trim($_POST['lost_reason'] ?? ''), trim($_POST['lost_note'] ?? ''),
                                 (int)($cu['id'] ?? 0), ['restrict_agent_id' => isLeadsRestricted() ? ((int)getStaffAgentId() ?: -1) : 0]);
    if (!$res['ok']) {
        if ($isXhr) { header('Content-Type: application/json');
                      echo json_encode(['ok'=>false,'message'=>$res['error']]); exit; }
        flash($res['error_code'] === 'lost_reason' ? 'Please choose a reason for marking this request as Lost.' : $res['error'], 'error');
    } else {
        if ($isXhr) { header('Content-Type: application/json');
                      echo json_encode(['ok'=>true]); exit; }
        flash(isset($res['reason_changed']) ? ($res['reason_changed'] ? 'Lost reason updated.' : 'Lost reason unchanged.')
                                            : 'Status updated to ' . $newStatus . '.');
    }
    if (!$isXhr) { header('Location: request_view.php?id=' . $id); exit; }
}
$stmt = db()->prepare("
    SELECT r.*, a.name AS agent_name
    FROM requests r
    LEFT JOIN agents a ON a.id = r.agent_id
    WHERE r.id = ?
");
$stmt->execute([$id]);
$r = $stmt->fetch();
if (!$r) { flash('Request not found.', 'error'); header('Location: requests.php'); exit; }

// Parked (parked_service.php): "Parked on <date> by <user>".
$parkedLine = '';
if (($r['status'] ?? '') === PK_STATUS) {
    $pby = '';
    if (!empty($r['parked_by'])) {
        $pst = $db->prepare("SELECT COALESCE(NULLIF(full_name, ''), username) FROM users WHERE id = ?");
        $pst->execute([(int)$r['parked_by']]);
        $pby = (string)($pst->fetchColumn() ?: '');
    }
    $parkedLine = 'Parked' . (!empty($r['parked_at']) ? ' on ' . date('d M Y', strtotime($r['parked_at'])) : '')
                . ($pby !== '' ? ' by ' . $pby : '');
}

$cu = current_user();

// Fetch email from DB (not in session)
$cuEmail = '';
if (!empty($cu['id'])) {
    $cuEmail = (string)($db->prepare("SELECT email FROM users WHERE id = ? LIMIT 1")
                          ->execute([(int)$cu['id']])
                       ?: null);
    $stmt2 = $db->prepare("SELECT email FROM users WHERE id = ? LIMIT 1");
    $stmt2->execute([(int)$cu['id']]);
    $cuEmail = (string)($stmt2->fetchColumn() ?: '');
}

// ── Confirmed itinerary program (iti_confirmed_service.php, 2 Dec 2026) ──────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_iti_conf'])) {
    require_once __DIR__ . '/../iti/includes/iti_confirmed_service.php';
    if (!hash_equals(csrf_token(), (string)($_POST['csrf_token'] ?? ''))) {
        flash('Expired page: reload it and try again.', 'error');
    } else {
        $pid = (int)($_POST['program_id'] ?? 0);
        try {
            if ($_POST['action_iti_conf'] === 'unset') {
                iti_conf_unset($db, $id, $pid);
                flash('Program #' . $pid . ' is no longer marked as confirmed.', 'success');
            } elseif ($_POST['action_iti_conf'] === 'restore') {
                $cr = iti_conf_restore($db, $id, $pid);
                flash('Program #' . $pid . ' is active again.'
                      . ($cr['older_versions'] ? ' Now older versions: #' . implode(', #', $cr['older_versions']) . '.' : ''), 'success');
            } else {
                $cr = iti_conf_set($db, $id, $pid);
                flash('Program #' . $pid . ' marked as the confirmed one.'
                      . ($cr['unmarked'] ? ' No longer confirmed: #' . implode(', #', $cr['unmarked']) . '.' : ''), 'success');
            }
        } catch (InvalidArgumentException $e) { flash($e->getMessage(), 'error'); }
    }
    header("Location: request_view.php?id=$id#itineraries"); exit;
}

// ── Notes POST ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_note'])) {
    $action = $_POST['action_note'];
    $isAdmin = in_array($cu['role_name'] ?? '', ['admin','manager']);

    if ($action === 'add') {
        $note = trim($_POST['note_text'] ?? '');
        if ($note !== '') {
            $db->prepare("INSERT INTO request_notes (request_id, user_id, note) VALUES (?,?,?)")
               ->execute([$id, (int)$cu['id'], $note]);
        }
    } elseif ($action === 'edit') {
        $nid  = (int)($_POST['note_id']   ?? 0);
        $note = trim($_POST['note_text'] ?? '');
        if ($nid && $note !== '') {
            // Only author or admin/manager can edit
            $clause = $isAdmin ? "id=? AND request_id=?" : "id=? AND request_id=? AND user_id=?";
            $params = $isAdmin ? [$note, $nid, $id] : [$note, $nid, $id, (int)$cu['id']];
            $db->prepare("UPDATE request_notes SET note=? WHERE $clause")->execute($params);
        }
    } elseif ($action === 'delete') {
        $nid = (int)($_POST['note_id'] ?? 0);
        if ($nid) {
            $clause = $isAdmin ? "id=? AND request_id=?" : "id=? AND request_id=? AND user_id=?";
            $params = $isAdmin ? [$nid, $id] : [$nid, $id, (int)$cu['id']];
            $db->prepare("DELETE FROM request_notes WHERE $clause")->execute($params);
        }
    }
    header("Location: request_view.php?id=$id#notes"); exit;
}

// ── Timeline POST (add event / summary / pin / hide) — includes/timeline_service.php ──
$tlIsAdmin = function_exists('isLeadsAdmin') ? isLeadsAdmin() : in_array($cu['role_name'] ?? '', ['admin', 'manager'], true);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_tl'])) {
    $tlAuthor = ['type' => 'user', 'user_id' => (int)($cu['id'] ?? 0), 'source' => 'hub'];
    $tlBack   = 'request_view.php?id=' . $id . (!empty($_POST['tl_hidden']) ? '&tl_hidden=1' : '') . '#timeline';
    try {
        switch ($_POST['action_tl']) {
            case 'add':
                $tlIn = ['event_type' => $_POST['tl_type'] ?? 'note', 'title' => $_POST['tl_title'] ?? '',
                         'body' => $_POST['tl_body'] ?? '', 'next_step' => $_POST['tl_next'] ?? ''];
                if (trim((string)($_POST['tl_at'] ?? '')) !== '') $tlIn['event_at'] = $_POST['tl_at'];
                $tlV = tl_event_input($tlIn);
                tl_add($db, $id, $tlIn, $tlAuthor);
                flash($tlV['warnings'] ? 'Event added. ' . implode(' ', $tlV['warnings']) : 'Event added to the timeline.', $tlV['warnings'] ? 'error' : 'success');
                break;
            case 'summary':
                $tlV = tl_summary_input($_POST);
                tl_summary_set($db, $id, ['summary' => $_POST['summary'] ?? '', 'next_step' => $_POST['next_step'] ?? '',
                                          'waiting_on' => $_POST['waiting_on'] ?? '', 'session_url' => $_POST['session_url'] ?? ''], $tlAuthor);
                flash($tlV['warnings'] ? 'Summary saved. ' . implode(' ', $tlV['warnings']) : 'Summary saved.', $tlV['warnings'] ? 'error' : 'success');
                break;
            case 'pin':
            case 'hide':
                $tlEv = tl_event($db, (int)($_POST['event_id'] ?? 0));
                if (!$tlEv || $tlEv['request_id'] !== $id) throw new InvalidArgumentException('Event not found.');
                $tlKey = $_POST['action_tl'] === 'pin' ? 'pinned' : 'hidden';
                tl_update($db, $tlEv['id'], [$tlKey => empty($tlEv[$tlKey])], $tlIsAdmin);
                break;
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    }
    header('Location: ' . $tlBack); exit;
}

// ── To-Do POST ──────────────────────────────────────────────────────────────
if (!function_exists('todo_sanitize_html')) {
    /** Whitelist the limited HTML produced by the Quill toolbar
     *  (bold/italic/underline, lists, links, colour, alignment) and strip
     *  anything dangerous (script, event handlers, javascript: URLs). */
    function todo_sanitize_html(string $html): string {
        if (trim($html) === '') return '';
        // Remove script/style blocks entirely
        $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $html);
        // Keep only the tags Quill can emit
        $allowed = '<p><br><strong><b><em><i><u><s><ol><ul><li><a><span><h1><h2><h3><blockquote>';
        $html = strip_tags($html, $allowed);
        // Strip inline event handlers (onclick, onload, …)
        $html = preg_replace('#\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $html);
        // Neutralise javascript: / data: URLs in href/src
        $html = preg_replace('#(href|src)\s*=\s*("|\')\s*(javascript|data)\s*:[^"\']*\2#i', '$1=$2#$2', $html);
        // Treat an empty Quill document as empty
        if (preg_replace('#<(p|br)\s*/?>|\s|&nbsp;#i', '', $html) === '') return '';
        return trim($html);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_todo'])) {
    $action = $_POST['action_todo'];
    if ($action === 'add') {
        $title    = trim($_POST['todo_title']   ?? '');
        $body     = todo_sanitize_html($_POST['todo_body'] ?? '');
        $due      = trim($_POST['todo_due']     ?? '');
        $email_to = trim($_POST['todo_email']   ?? '');
        if ($title && $due) {
            $db->prepare(
                "INSERT INTO request_todos (request_id, user_id, title, body_html, due_at, email_to) VALUES (?,?,?,?,?,?)"
            )->execute([$id, (int)$cu['id'], $title, $body ?: null, $due, $email_to ?: null]);
        }
    } elseif ($action === 'edit') {
        $tid      = (int)($_POST['todo_id']    ?? 0);
        $title    = trim($_POST['todo_title']  ?? '');
        $body     = todo_sanitize_html($_POST['todo_body'] ?? '');
        $due      = trim($_POST['todo_due']    ?? '');
        $email_to = trim($_POST['todo_email']  ?? '');
        if ($tid && $title && $due) {
            $db->prepare(
                "UPDATE request_todos SET title=?, body_html=?, due_at=?, email_to=?, reminder_sent=0 WHERE id=? AND request_id=?"
            )->execute([$title, $body ?: null, $due, $email_to ?: null, $tid, $id]);
        }
    } elseif ($action === 'done') {
        $tid = (int)($_POST['todo_id'] ?? 0);
        if ($tid) $db->prepare("UPDATE request_todos SET done=1-done WHERE id=? AND request_id=?")
                     ->execute([$tid, $id]);
    } elseif ($action === 'delete') {
        $tid = (int)($_POST['todo_id'] ?? 0);
        if ($tid) $db->prepare("DELETE FROM request_todos WHERE id=? AND request_id=?")
                     ->execute([$tid, $id]);
    }
    header("Location: request_view.php?id=$id#todos"); exit;
}

// ── Load timeline + summary (newest first, pinned on top, older Notes merged) ──
$tlShowHidden = $tlIsAdmin && !empty($_GET['tl_hidden']);
$tlEvents  = tl_list($db, $id, ['limit' => 200, 'include_notes' => true, 'pinned_first' => true, 'include_hidden' => $tlShowHidden]);
$tlSummary = tl_summary_get($db, $id);

// ── Load notes & todos ──────────────────────────────────────────────────────
$notes = $db->prepare(
    "SELECT n.*, u.full_name AS author FROM request_notes n
     LEFT JOIN users u ON u.id = n.user_id
     WHERE n.request_id = ? ORDER BY n.created_at ASC"
);
$notes->execute([$id]);
$notes = $notes->fetchAll();

$todos = $db->prepare(
    "SELECT t.*, u.full_name AS author FROM request_todos t
     LEFT JOIN users u ON u.id = t.user_id
     WHERE t.request_id = ? ORDER BY t.done ASC, t.due_at ASC"
);
$todos->execute([$id]);
$todos = $todos->fetchAll();



// Check for existing invoices on this request
$invStmt = db()->prepare("SELECT id, invoice_number, status FROM invoices WHERE request_id = ? ORDER BY id LIMIT 1");
$invStmt->execute([$id]);
$existingInv  = $invStmt->fetch();
$invCountStmt = db()->prepare("SELECT COUNT(*) FROM invoices WHERE request_id = ?");
$invCountStmt->execute([$id]);
$invCount = (int)$invCountStmt->fetchColumn();

// Load quotes for this request
$qStmt = db()->prepare("SELECT id, quote_number, customer_name, total_price, status, created_at FROM quotes WHERE request_id = ? ORDER BY id DESC");
$qStmt->execute([$id]);
$linkedQuotes = $qStmt->fetchAll();

$pageTitle  = $r['customer_name'];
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
.attach-chip{display:inline-flex;align-items:center;gap:4px;background:var(--off-white);border:1px solid var(--grey-lt);border-radius:4px;padding:2px 8px;font-size:.72rem;margin:2px}
.attach-chip button{background:none;border:none;cursor:pointer;color:var(--red);font-size:.9rem;line-height:1;padding:0 1px}
';
include 'includes/header.php';
?>

<div class="page-header">
  <div>
    <h2><?= h($r['customer_name']) ?></h2>
    <div class="sub">
      <a href="requests.php" class="text-muted" style="text-decoration:none">← Requests</a>
      &nbsp;·&nbsp;
      <span class="badge <?= STATUSES[$r['status']] ?? '' ?>"><?= h(pk_status_label((string)$r['status'])) ?></span>
      <?php if ($r['status'] === PK_STATUS): ?>&nbsp;·&nbsp; <span title="<?= h(PK_TIP) ?>">🅿️ <?= h($parkedLine) ?></span><?php endif; ?>
      &nbsp;·&nbsp; Added <?= date('d M Y', strtotime($r['created_at'])) ?>
    </div>
    <?php
      // The program the client confirmed, in plain view (iti_confirmed_service.php): several programs can come from Calcs
      // with the same "01_" number, the list alone is not enough (2 Dec 2026).
      require_once __DIR__ . '/../iti/includes/iti_confirmed_service.php';
      $itiPrograms = iti_conf_programs($db, (int)$r['id']);
      $itiConf     = iti_conf_get($db, (int)$r['id'], $itiPrograms);
      $itiActiveN  = count(array_filter($itiPrograms, function ($p) { return $p['active']; }));
    ?>
    <?php if ($itiConf): ?>
      <div class="iti-conf-top" style="margin-top:8px;display:inline-flex;flex-wrap:wrap;align-items:center;gap:8px;padding:7px 12px;background:#EEF8EF;border:1px solid #BFE2C6;border-radius:8px;font-size:.82rem;">
        <span style="padding:1px 7px;border-radius:10px;background:#1A6B3A;color:#fff;font-size:.68rem;font-weight:700;">★ CONFIRMED PROGRAM<?= $itiConf['number'] ? ' ' . h($itiConf['number']) : '' ?></span>
        <a href="../iti/program_doc.php?id=<?= (int)$itiConf['id'] ?>" target="_blank" style="font-weight:700;color:#1A6B3A;"><?= h($itiConf['title']) ?></a>
        <span style="color:var(--grey-mid);font-size:.74rem;">#<?= (int)$itiConf['id'] ?><?= $itiConf['ref_number'] ? ' · ' . h($itiConf['ref_number']) : ($itiConf['calc_file'] ? ' · ' . h($itiConf['calc_file']) : '') ?></span>
        <a href="../iti/program_doc.php?id=<?= (int)$itiConf['id'] ?>" target="_blank" class="btn btn-outline" style="font-size:.72rem;padding:2px 8px;">👁 Preview</a>
        <a href="../iti/program_edit.php?id=<?= (int)$itiConf['id'] ?>" class="btn btn-outline" style="font-size:.72rem;padding:2px 8px;">✏️ Edit</a>
      </div>
    <?php elseif ($itiActiveN && ($r['status'] ?? '') === 'Booked'): ?>
      <div class="iti-conf-top" style="margin-top:8px;display:inline-block;padding:6px 12px;background:#FFF6E0;border:1px solid #F0DDA8;border-radius:8px;font-size:.8rem;color:#7A5A00;">
        ⚠️ No confirmed program yet — <a href="#itineraries" style="color:#7A5A00;font-weight:700;">mark it in Itineraries ↓</a>
      </div>
    <?php endif; ?>
  </div>
  <div class="gap-8">
    <?php
      // Confirm Safari lives in BackOffice: same rule as there —
      // a private booking not yet confirmed (no _START dates, not Booked/Cancelled/Lost).
      $pcode = trim($r['practice_code'] ?? '');
      $canConfirmHere = trim($r['group_folder'] ?? '') === '' && $pcode !== ''
          && stripos($pcode, '_START') === false
          && !in_array($r['status'] ?? '', ['Booked', 'Cancelled', 'Lost'], true);
    ?>
    <?php if ($canConfirmHere): ?>
      <a href="backoffice.php?<?= h(http_build_query(['q' => $pcode, 'root' => 'All', 'open_confirm' => (int)$r['id']])) ?>"
         class="btn btn-outline" style="color:#1A6B3A;border-color:#1A6B3A;font-weight:700"
         title="Confirm this safari: set the dates, move the folder to 001_Safari, mark Booked">✅ Confirm Safari</a>
    <?php endif; ?>
    <?php
      // Reschedule / Postpone (BackOffice): confirmed private safaris.
      require_once 'includes/postpone_lib.php';
      $ppS = (($r['status'] ?? '') === 'Booked' && trim($r['group_folder'] ?? '') === '')
             ? pp_split($pcode) : null;
      $boQ = ['q' => $r['customer_name'], 'root' => 'All'];
    ?>
    <?php if (!empty($r['postpone_until'])): ?>
      <span class="btn btn-outline" style="cursor:default;color:#B26A00;border-color:#B26A00;font-weight:700"
            title="Postponed — new dates due by this date">⏸ Postponed until <?= h(date('d M Y', strtotime($r['postpone_until']))) ?></span>
    <?php endif; ?>
    <?php if ($ppS): ?>
      <a href="backoffice.php?<?= h(http_build_query($boQ + ['open' => 'rs' . (int)$r['id']])) ?>" class="btn btn-outline"
         style="color:#1a3a5c;border-color:#1a3a5c" title="Move the safari to new dates">📅 Reschedule</a>
      <?php if ($ppS['dated']): ?>
      <a href="backoffice.php?<?= h(http_build_query($boQ + ['open' => 'pp' . (int)$r['id']])) ?>" class="btn btn-outline"
         style="color:#B26A00;border-color:#B26A00" title="Postpone without new dates yet">⏸ Postpone</a>
      <?php endif; ?>
    <?php endif; ?>
    <?php if (!isLeadsRestricted()): ?>
      <?php if ($invCount === 0): ?>
        <?php if (($r['status'] ?? '') === 'Booked'): ?>
          <a href="../invoices/invoices.php?request_id=<?= $r['id'] ?>" class="btn btn-outline" title="Invoices of this request: create from Excel or manually">🧾 Create Invoice</a>
        <?php endif; ?>
      <?php elseif ($invCount === 1): ?>
        <a href="../invoices/invoice_view.php?id=<?= $existingInv['id'] ?>" class="btn btn-outline">🧾 <?= h($existingInv['invoice_number']) ?></a>
      <?php else: ?>
        <a href="../invoices/invoices.php?request_id=<?= $r['id'] ?>" class="btn btn-outline">🧾 <?= $invCount ?> Invoices</a>
      <?php endif; ?>
    <?php endif; ?>
    <?php $hdrDbxPath = req_folder_path($r); ?>
    <?php if ($hdrDbxPath): ?>
      <?php // Opens the folder on this PC (Windows Explorer) via the savannah:// handler, not the Dropbox website. ?>
      <a href="<?= h('savannah://open?path=' . implode('/', array_map('rawurlencode', explode('/', ltrim($hdrDbxPath, '/'))))) ?>"
         class="btn btn-outline" title="Open the folder in Windows Explorer">
        📁 Open Dropbox Folder
      </a>
    <?php endif; ?>
    <?php
      // Show Edit button if: admin/manager/accountant, OR staff viewing their own request
      $canEdit = !isLeadsRestricted()
              || in_array(current_user()['role_name'], ['accountant'], true)
              || ((int)$r['agent_id'] === getStaffAgentId());
    ?>
    <?php if ($canEdit): ?>
      <a href="request_edit.php?id=<?= $r['id'] ?>" class="btn btn-red">Edit</a>
    <?php endif; ?>
    <?php if (!isLeadsRestricted()): ?>
      <button type="button"
              onclick="deleteRequest(<?= $r['id'] ?>, <?= htmlspecialchars(json_encode($r['customer_name'])) ?>, <?= htmlspecialchars(json_encode($r['practice_code'] ?? '')) ?>, <?= htmlspecialchars(json_encode($r['status'] ?? '')) ?>, 'requests.php', <?= htmlspecialchars(json_encode($r['group_folder'] ?? '')) ?>)"
              class="btn btn-outline"
              style="color:#C0211B;border-color:#C0211B;">🗑 Delete</button>
    <?php endif; ?>
    <?php
      $quoteCount = count($linkedQuotes);
      if ($quoteCount === 0): ?>
        <a href="quote_new.php?request_id=<?= $r['id'] ?>" class="btn btn-outline">📋 New Quote</a>
      <?php elseif ($quoteCount === 1): ?>
        <a href="quote_view.php?id=<?= $linkedQuotes[0]['id'] ?>" class="btn btn-outline">📋 <?= h($linkedQuotes[0]['quote_number']) ?></a>
        <a href="quote_new.php?edit=<?= $linkedQuotes[0]['id'] ?>&request_id=<?= $r['id'] ?>" class="btn btn-outline">✏️ Edit Quote</a>
        <a href="quote_new.php?request_id=<?= $r['id'] ?>" class="btn btn-outline">+ Quote</a>
      <?php else: ?>
        <a href="quotes.php" class="btn btn-outline">📋 <?= $quoteCount ?> Quotes</a>
        <a href="quote_new.php?request_id=<?= $r['id'] ?>" class="btn btn-outline">+ Quote</a>
      <?php endif; ?>
    <a href="wetu.php?client_name=<?= urlencode($r['customer_name']) ?>&ref_number=<?= urlencode($r['practice_code'] ?? '') ?>"
       class="btn btn-outline" style="color:var(--wetu,#1E4D7B);border-color:var(--wetu,#1E4D7B);">🗺️ Wetu</a>
    <a href="request_add.php" class="btn btn-outline">+ New Request</a>
  </div>
</div>


<!-- MAIN DETAILS -->
<div class="table-wrap" style="max-width:860px;margin-bottom:20px">
  <div class="detail-grid">

    <?php
    // Imported group folders (import_folder.php / API import_group_folder) store the same
    // name in group_folder and practice_code: one folder, not a parent + sub-folder.
    $selfGrp = !empty($r['group_folder']) && trim($r['group_folder']) === trim($r['practice_code'] ?? '');
    ?>
    <?php if (!empty($r['group_folder']) && !$selfGrp): ?>
    <div class="detail-label">GRP Folder</div>
    <div class="detail-value" style="font-size:.82rem;">
      <?= h($r['group_folder']) ?>
    </div>
    <?php endif; ?>

    <div class="detail-label">Dropbox Folder</div>
    <div class="detail-value">
      <?php if (!empty($r['group_folder']) && $r['practice_code'] && !$selfGrp): ?>
        <span style="color:var(--grey-mid);font-size:.78rem;"><?= h($r['group_folder']) ?>/</span><?= h($r['practice_code']) ?>
      <?php else: ?>
        <?= $r['practice_code'] ? h($r['practice_code']) : '<span class="text-muted">—</span>' ?>
      <?php endif; ?>
    </div>

    <div class="detail-label">Date Received</div>
    <div class="detail-value"><?= date('d M Y', strtotime($r['date_received'])) ?></div>

    <div class="detail-label">Source</div>
    <div class="detail-value"><?= h($r['source'] ?? '—') ?></div>

    <div class="detail-label">Agent</div>
    <div class="detail-value"><?= h($r['agent_name'] ?? '—') ?></div>

    <div class="detail-label">Email</div>
    <div class="detail-value" style="display:flex;align-items:center;gap:10px">
      <?= $r['email'] ? '<a href="mailto:'.h($r['email']).'">'.h($r['email']).'</a>' : '<span class="text-muted">—</span>' ?>
      <button type="button" class="btn btn-outline btn-sm"
              onclick="openSend(<?= $r['id'] ?>, '<?= addslashes(h($r['customer_name'])) ?>', '<?= addslashes(h($r['email'] ?? '')) ?>')">
        ✉ Send
      </button>
    </div>

    <div class="detail-label">WhatsApp</div>
    <div class="detail-value">
      <?php if ($r['whatsapp']):
        $wa_num = preg_replace('/\D/', '', $r['whatsapp']);
        $wa_url = 'https://wa.me/' . $wa_num;
      ?>
        <a href="<?= h($wa_url) ?>" target="_blank" title="Open in WhatsApp Web"
           style="display:inline-flex;align-items:center;gap:6px;text-decoration:none;color:var(--black);">
          <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="16" height="16" fill="#25D366">
            <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/>
            <path d="M12 0C5.373 0 0 5.373 0 12c0 2.117.554 4.103 1.523 5.824L.057 23.882a.5.5 0 0 0 .61.61l6.058-1.466A11.945 11.945 0 0 0 12 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.9a9.877 9.877 0 0 1-5.031-1.378l-.36-.214-3.733.903.919-3.628-.235-.374A9.857 9.857 0 0 1 2.1 12C2.1 6.533 6.533 2.1 12 2.1S21.9 6.533 21.9 12 17.467 21.9 12 21.9z"/>
          </svg>
          <?= h($r['whatsapp']) ?>
        </a>
      <?php else: ?>
        <span class="text-muted">—</span>
      <?php endif; ?>
    </div>

    <div class="detail-label">Destination / Type</div>
    <div class="detail-value"><?= $r['destination'] ? h($r['destination']) : '<span class="text-muted">—</span>' ?></div>

    <div class="detail-label">Period</div>
    <div class="detail-value"><?= $r['period'] ? h($r['period']) : '<span class="text-muted">—</span>' ?></div>

    <div class="detail-label">Pax</div>
    <div class="detail-value"><?= $r['pax'] ?: '<span class="text-muted">—</span>' ?></div>

    <?php // Price level to quote (price_level_service.php): direct client → RACK, else the agency's level.
    require_once __DIR__ . '/includes/price_level_service.php';
    try { $pl = price_level_for_request($db, (int)$r['id']); } catch (Throwable $e) { $pl = null; }
    if ($pl): ?>
    <div class="detail-label">Price level</div>
    <div class="detail-value">
      <span class="badge" style="<?= $pl['level'] === 'sto' ? 'background:#e2e8f0;color:#475569' : 'background:#fff3cd;color:#856404' ?>"><?= h($pl['label']) ?></span>
      <span style="font-size:.75rem;color:var(--grey-mid);margin-left:6px;">
        <?= $pl['source'] === 'direct' ? 'direct client' : ($pl['source'] === 'agency' ? 'level of ' . h((string)$pl['agency']) . (in_array($cu['role_name'] ?? '', ['admin', 'manager'], true) ? ' · <a href="agencies.php?q=' . urlencode((string)$pl['agency']) . '">change</a>' : '') : 'no agency on the request: standard level') ?>
        · never below this level without Roberto's ok
      </span>
    </div>
    <?php endif; ?>

    <?php // Consultant + commission split (commission_service.php): provisional before confirmation, the snapshot after.
    require_once __DIR__ . '/includes/commission_service.php';
    if (comm_can_view()):
      try { $cm = comm_resolve($db, comm_request_row($db, (int)$r['id']) ?: $r); } catch (Throwable $e) { $cm = null; }
      if ($cm): ?>
    <?php if (($r['channel'] ?? '') === 'agency' || $cm['contact']): ?>
    <div class="detail-label">Consultant</div>
    <div class="detail-value">
      <?= $cm['contact'] ? h($cm['contact']['name']) : '<span class="text-muted">—</span>' ?>
      <?php if ($canEdit): ?><a href="request_edit.php?id=<?= (int)$r['id'] ?>" style="font-size:.75rem;margin-left:6px;">change</a><?php endif; ?>
    </div>
    <?php endif; ?>
    <div class="detail-label">Commission</div>
    <div class="detail-value" id="comm-box">
      <span class="badge" style="<?= $cm['split'] ? 'background:#E3EEFB;color:#1F5FA8' : 'background:#e2e8f0;color:#475569' ?>"><?= h($cm['label']) ?></span>
      <span style="font-size:.75rem;color:var(--grey-mid);margin-left:6px;">
        <?= $cm['provisional'] ? 'provisional — from the ' . h(['contact' => 'consultant', 'agency' => 'agency default', 'type' => 'agency type', 'folder_tag' => 'folder tag', 'none' => 'no agency'][$cm['source']] ?? $cm['source']) . ', frozen at confirmation'
                               : 'frozen ' . h(substr((string)($cm['snapshot_at'] ?? ''), 0, 10)) . (($cm['snapshot_src'] ?? '') === 'manual' ? ' (set by hand)' : '') ?>
      </span>
      <?php if (comm_can_edit()): ?>
        <button type="button" class="btn btn-outline btn-sm" style="margin-left:6px;font-size:.72rem;padding:1px 8px" onclick="commOpen()">Change</button>
      <?php endif; ?>
      <?php if ($cm['warning']): ?><div style="margin-top:4px;font-size:.8rem;color:#B45309;font-weight:600">⚠ <?= h($cm['warning']) ?></div><?php endif; ?>
      <?php if (comm_can_edit()): $cmPresets = comm_presets($db); $cmRefs = comm_referrers($db, false); ?>
      <div id="comm-form" style="display:none;margin-top:8px;padding:10px;border:1px solid var(--grey-lt);border-radius:6px;background:#fafafa;font-size:.82rem;">
        <select id="comm-preset" onchange="commPreset()" style="font-size:.82rem;padding:3px 5px;">
          <?php foreach ($cmPresets as $pk => $pv): ?>
            <option value="<?= h($pk) ?>" data-split="<?= h(json_encode($pv['split'])) ?>"><?= h($pk === 'default' ? 'Consultant / agency default (no snapshot)' : $pv['label']) ?></option>
          <?php endforeach; ?>
        </select>
        <span id="comm-custom" style="display:none">
          <?php foreach ($cmRefs as $rf): ?>
            <label style="margin-left:8px;white-space:nowrap"><?= h($rf['name']) ?> <input type="number" step="0.5" min="0" max="30" data-ref="<?= (int)$rf['id'] ?>" class="comm-rate" style="width:58px;padding:2px 4px"> %</label>
          <?php endforeach; ?>
        </span>
        <div style="margin-top:6px;display:flex;gap:6px;align-items:center">
          <input type="text" id="comm-reason" placeholder="Reason (required)" style="flex:1;padding:4px 6px;border:1px solid var(--grey-lt);border-radius:5px">
          <button type="button" class="btn btn-red btn-sm" onclick="commSave()">Save</button>
          <button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById('comm-form').style.display='none'">Cancel</button>
        </div>
        <div id="comm-msg" style="margin-top:4px;color:#C0211B;display:none"></div>
      </div>
      <script>
      var COMM_CUR = <?= json_encode(array_map(fn($e) => ['referrer_id' => $e['referrer_id'], 'rate' => $e['rate']], $cm['split'])) ?>;
      var COMM_HAS_SNAP = <?= $cm['source'] === 'snapshot' ? 'true' : 'false' ?>;
      function commOpen() {
        var sel = document.getElementById('comm-preset'), cur = JSON.stringify(COMM_CUR), hit = 'custom';
        if (!COMM_HAS_SNAP) hit = 'default';
        // compare as JS JSON (PHP writes 5.0, JS 5)
        else Array.prototype.forEach.call(sel.options, function (o) { if (o.value !== 'default' && o.value !== 'custom' && JSON.stringify(JSON.parse(o.getAttribute('data-split'))) === cur) hit = o.value; });
        sel.value = hit;
        document.querySelectorAll('.comm-rate').forEach(function (i) {
          var e = COMM_CUR.filter(function (x) { return String(x.referrer_id) === i.getAttribute('data-ref'); })[0];
          i.value = e ? e.rate : '';
        });
        commPreset();
        document.getElementById('comm-form').style.display = 'block';
      }
      function commPreset() {
        document.getElementById('comm-custom').style.display = document.getElementById('comm-preset').value === 'custom' ? '' : 'none';
      }
      function commSave() {
        var pk = document.getElementById('comm-preset').value, split;
        if (pk === 'default') split = null;
        else if (pk === 'custom') {
          split = [];
          document.querySelectorAll('.comm-rate').forEach(function (i) { if (i.value !== '' && parseFloat(i.value) > 0) split.push({referrer_id: parseInt(i.getAttribute('data-ref'), 10), rate: parseFloat(i.value)}); });
        } else split = JSON.parse(document.querySelector('#comm-preset option[value="' + pk + '"]').getAttribute('data-split'));
        var msg = document.getElementById('comm-msg');
        var body = new URLSearchParams({request_id: '<?= (int)$r['id'] ?>', split: JSON.stringify(split), reason: document.getElementById('comm-reason').value});
        fetch('commission_split.php', {method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: body})
          .then(function (res) { return res.json(); })
          .then(function (j) { if (!j.ok) throw new Error(j.error || 'Not saved.'); location.reload(); })
          .catch(function (e) { msg.textContent = e.message; msg.style.display = 'block'; });
      }
      </script>
      <?php endif; ?>
    </div>
    <?php endif; endif; ?>

    <div class="detail-label">Status</div>
    <div class="detail-value">
      <?php if ($canEdit): ?>
        <form method="POST" id="status-form" style="display:inline-flex;align-items:center;gap:8px;">
          <select name="quick_status" id="quick-status"
                  data-prev="<?= h($r['status']) ?>" onchange="onStatusChange(this)"
                  style="font-size:.82rem;padding:3px 6px;border:1px solid var(--grey-lt);border-radius:5px;cursor:pointer;">
            <?php foreach (STATUSES as $s => $_): ?>
              <option value="<?= h($s) ?>" <?= $r['status']===$s?'selected':'' ?><?= $s === PK_STATUS ? ' title="' . h(PK_TIP) . '"' : '' ?>><?= h(pk_status_label($s)) ?></option>
            <?php endforeach; ?>
          </select>
          <input type="hidden" name="lost_reason" id="lost-reason-field" value="">
          <input type="hidden" name="lost_note"   id="lost-note-field"   value="">
          <noscript><button type="submit" class="btn btn-outline" style="font-size:.78rem;padding:3px 8px;">Update</button></noscript>
        </form>
      <?php else: ?>
        <span class="badge <?= STATUSES[$r['status']] ?? '' ?>"><?= h(pk_status_label((string)$r['status'])) ?></span>
      <?php endif; ?>
      <?php if ($r['status'] === PK_STATUS): ?>
        <div style="margin-top:6px;font-size:.8rem;color:var(--grey-mid);" title="<?= h(PK_TIP) ?>">
          🅿️ <?= h($parkedLine) ?><?= pk_autowake_live() ? ' — it becomes active again by itself when the agency writes.' : ' — change the status by hand when the agency comes back.' ?>
        </div>
      <?php endif; ?>
      <?php if ($r['status'] === 'Lost' && (!empty($r['lost_reason']) || $canEdit)): ?>
        <div style="margin-top:6px;font-size:.8rem;color:var(--grey-mid);">
          <strong>Lost reason:</strong>
          <?= !empty($r['lost_reason']) ? h($LOST_REASONS[$r['lost_reason']] ?? $r['lost_reason']) : '<span class="text-muted">none</span>' ?>
          <?php if (!empty($r['lost_note'])): ?>
            — <?= h($r['lost_note']) ?>
          <?php endif; ?>
          <?php if ($canEdit): ?>
            · <a href="#" onclick="changeLostReason(<?= h(json_encode((string)$r['lost_reason'])) ?>, <?= h(json_encode((string)($r['lost_note'] ?? ''))) ?>); return false;">change</a>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>

    <?php if (($r['status'] ?? '') === 'Booked'):
      // Read-only here (changed via Edit / BackOffice): DB value, else the folder tag — as in booked.php.
      $ps = $r['payment_status'] ?: folder_payment_status($r);
      $psStyle = match($ps) {
          'Deposit'      => 'background:#fff3cd;color:#856404',
          'Balance'      => 'background:#cfe2ff;color:#0a3678',
          'Balance-Cash' => 'background:#d1ecf1;color:#0c5460',
          'Paid'         => 'background:#d1e7dd;color:#155724',
          'Cancelled'    => 'background:#f8d7da;color:#842029',
          default        => 'background:#e2e8f0;color:#475569',
      };
    ?>
    <div class="detail-label">Payment Status</div>
    <div class="detail-value">
      <span class="badge" style="<?= $psStyle ?>"><?= h($ps ?: 'Progress') ?></span>
      <?php if (!$r['payment_status'] && $ps): ?>
        <span style="font-size:.72rem;color:var(--grey-mid);margin-left:6px">from the folder tag</span>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="detail-label">Folder</div>
    <div class="detail-value">
      <?php $dbxPath = req_folder_path($r); ?>
      <?php if ($dbxPath): ?>
        <?php $sUrl = 'savannah://open?path=' . implode('/', array_map('rawurlencode', explode('/', ltrim($dbxPath, '/')))); ?>
        <a href="<?= h($sUrl) ?>" title="Open the folder in Windows Explorer">📂 Open Folder</a>
        <a href="<?= h(savannah_calc_url_for(ltrim($dbxPath, '/'))) ?>" title="Open the quotation Excel (*_Calc.xlsx; if several, the highest number)" style="margin-left:12px">📊 Open Excel</a>
      <?php else: ?>
        <span class="text-muted">— not set yet</span>
      <?php endif; ?>
      <?php if (!empty($r['practice_code'])): ?>
        <a href="#" onclick="relinkFolder();return false" title="Find the folder in Dropbox and refresh the link (after moving it to an archive)" style="margin-left:12px;font-size:.8rem;text-decoration:none">🔗 Re-link</a>
        <a href="#" onclick="relinkPicker();return false" title="Choose the folder manually" style="margin-left:10px;font-size:.8rem;text-decoration:none">✎ Pick manually</a>
        <span id="relink-status" style="font-size:.78rem;color:var(--grey-mid);margin-left:6px"></span>
        <?php if (($r['status'] ?? '') === 'Cancelled' && trim((string)($r['group_folder'] ?? '')) === ''): ?>
          <div style="margin-top:6px;font-size:.8rem">
            <button type="button" class="btn btn-outline btn-sm" onclick="reopenQuote()" title="The client asks again: folder back to /<year>/Customer(Agency-Agent), status Quoted. Invoices are not touched.">↩ Reopen as quote</button>
            <select id="reopen-status" style="font-size:.78rem;padding:3px 4px;margin-left:4px">
              <option>Quoted</option><option>Hot-Quoted</option><option>Inquiry</option>
            </select>
            <span id="reopen-msg" style="font-size:.78rem;color:var(--grey-mid);margin-left:6px"></span>
          </div>
        <?php endif; ?>
        <div id="relink-picker" style="display:none;margin-top:8px;padding:10px;background:#f6f6f4;border-radius:6px;max-width:720px">
          <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:8px">
            <input type="text" id="relink-search" placeholder="Search Dropbox folders (customer, GRP code, part of the name…)" spellcheck="false"
                   onkeydown="if(event.key==='Enter'){relinkSearch();return false;}"
                   style="flex:1;min-width:260px;font-size:.78rem;padding:6px 8px;border:1.5px solid var(--grey-lt);border-radius:5px">
            <button type="button" class="btn btn-outline btn-sm" onclick="relinkSearch()">Search</button>
          </div>
          <div id="relink-cands" style="font-size:.78rem"></div>
          <div style="margin-top:8px;display:flex;gap:6px;align-items:center;flex-wrap:wrap">
            <input type="text" id="relink-path" placeholder="…or paste a Dropbox path  (/001_Safari/00_2026/…)" spellcheck="false"
                   style="flex:1;min-width:280px;font-family:monospace;font-size:.75rem;padding:6px 8px;border:1.5px solid var(--grey-lt);border-radius:5px">
            <button type="button" class="btn btn-red btn-sm" onclick="relinkSet(document.getElementById('relink-path').value)">Set link</button>
          </div>
        </div>
      <?php endif; ?>
    </div>
    <script>
    var RVID = '<?= (int)$r['id'] ?>';
    function relinkPost(fd) { return fetch('request_view.php?id=' + RVID, { method:'POST', body:fd }).then(r => r.json()); }

    function relinkFolder() {
      var st = document.getElementById('relink-status');
      st.textContent = 'Searching Dropbox…';
      var fd = new FormData(); fd.append('action','relink_folder'); fd.append('request_id', RVID);
      relinkPost(fd).then(d => {
        if (d.ok) { st.textContent = '✔ Re-linked — reloading…'; setTimeout(function(){ location.reload(); }, 700); }
        else      { st.textContent = (d.msg || 'Not found automatically') + ' — pick manually below.'; relinkPicker(); }
      }).catch(e => { st.textContent = 'Error: ' + e; });
    }

    // Reopen a cancelled booking as a quote: dry run first (paths, invoices, warnings), then confirm — folder_reopen_quote().
    function reopenQuote() {
      var st = document.getElementById('reopen-msg');
      var status = document.getElementById('reopen-status').value;
      st.textContent = 'Checking…';
      var fd = new FormData(); fd.append('action','reopen_quote'); fd.append('request_id', RVID); fd.append('status', status);
      relinkPost(fd).then(function (d) {
        if (!d.ok) { st.textContent = '⛔ ' + (d.msg || 'Refused.'); return; }
        st.textContent = '';
        var txt = 'Reopen as a quote?\n\n' + (d.moved ? d.from + '\n→ ' + d.to : 'Folder already at ' + d.to)
                + '\nStatus ' + d.status_from + ' → ' + d.status_to
                + (d.warnings && d.warnings.length ? '\n\n⚠ ' + d.warnings.join('\n⚠ ') : '');
        if (!confirm(txt)) return;
        st.textContent = 'Moving the folder…';
        var fd2 = new FormData(); fd2.append('action','reopen_quote'); fd2.append('request_id', RVID); fd2.append('status', status); fd2.append('confirm', '1');
        return relinkPost(fd2).then(function (d2) {
          if (d2.ok) { st.textContent = d2.msg + ' Reloading…'; setTimeout(function(){ location.reload(); }, 900); }
          else       { st.textContent = '⛔ ' + (d2.msg || 'Failed.'); }
        });
      }).catch(function (e) { st.textContent = 'Error: ' + e; });
    }

    function relinkRender(cands, emptyMsg) {
      var list = document.getElementById('relink-cands');
      if (!cands || !cands.length) { list.innerHTML = '<span style="color:var(--grey-mid)">' + emptyMsg + '</span>'; return; }
      list.innerHTML = '<div style="margin-bottom:4px;color:var(--grey-mid)">Pick a folder:</div>' +
        cands.map(function(c){
          var p = c.path.replace(/'/g, "\\'").replace(/</g,'&lt;');
          return '<div style="margin:2px 0"><a href="#" onclick="relinkSet(\'' + p + '\');return false" style="font-family:monospace;text-decoration:none">📁 ' + c.path.replace(/</g,'&lt;') + '</a></div>';
        }).join('');
    }

    function relinkPicker() {
      var box = document.getElementById('relink-picker');
      document.getElementById('relink-cands').innerHTML = 'Searching for candidate folders…';
      box.style.display = 'block';
      var fd = new FormData(); fd.append('action','relink_candidates'); fd.append('request_id', RVID);
      relinkPost(fd).then(d => {
        if (!d.ok) { document.getElementById('relink-cands').textContent = d.msg || 'Search failed.'; return; }
        relinkRender(d.candidates, 'No auto candidates — use the search box above or paste the path below.');
      }).catch(e => { document.getElementById('relink-cands').textContent = 'Error: ' + e; });
    }

    function relinkSearch() {
      var q = document.getElementById('relink-search').value.trim();
      var list = document.getElementById('relink-cands');
      document.getElementById('relink-picker').style.display = 'block';
      if (!q) { list.innerHTML = '<span style="color:var(--grey-mid)">Type something to search.</span>'; return; }
      list.innerHTML = 'Searching “' + q.replace(/</g,'&lt;') + '”…';
      var fd = new FormData(); fd.append('action','relink_search'); fd.append('q', q);
      relinkPost(fd).then(d => {
        if (!d.ok) { list.textContent = d.msg || 'Search failed.'; return; }
        relinkRender(d.candidates, 'No folders match “' + q.replace(/</g,'&lt;') + '”.');
      }).catch(e => { list.textContent = 'Error: ' + e; });
    }

    function relinkSet(path) {
      var st = document.getElementById('relink-status');
      if (!path || path.charAt(0) !== '/') { st.textContent = 'Enter a Dropbox path starting with /'; return; }
      st.textContent = 'Linking…';
      var fd = new FormData(); fd.append('action','relink_set'); fd.append('request_id', RVID); fd.append('path', path);
      relinkPost(fd).then(d => {
        if (d.ok) { st.textContent = '✔ Linked — reloading…'; setTimeout(function(){ location.reload(); }, 700); }
        else      { st.textContent = d.msg || 'Failed.'; }
      }).catch(e => { st.textContent = 'Error: ' + e; });
    }
    </script>

    <?php
    // CK check: the request's top-level folder in /001_Safari (the private folder
    // or its GRP), as tracked by ck_tracker.php. Run / report reuse that page.
    $ckRow = null; $ckOther = false;
    try {
        require_once 'dropbox_helper.php';
        require_once 'includes/ck_lib.php';
        ck_ensure_schema(db());
        $ckKeys = [];
        if (preg_match('#^/001_Safari/([^/]+)#i', $dbxPath, $m)) $ckKeys[] = $m[1];
        if (trim($r['group_folder'] ?? '') !== '') $ckKeys[] = trim($r['group_folder']);
        if (trim($r['practice_code'] ?? '') !== '') $ckKeys[] = trim($r['practice_code']);
        $ckKeys = array_unique(array_map('dropbox_folder_stem', $ckKeys));
        if ($ckKeys) {
            $ckAll = db()->query("SELECT f.id, f.folder_name, f.has_ck, f.check_requested_at, f.last_check_id,
                                         c.overall, c.n_red, c.n_yellow, c.created_at AS chk_at
                                  FROM ck_folders f LEFT JOIN ck_checks c ON c.id = f.last_check_id
                                  WHERE f.gone = 0")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($ckKeys as $k) {
                foreach ($ckAll as $f) {
                    if (dropbox_folder_stem($f['folder_name']) === $k) { $ckRow = $f; break 2; }
                }
            }
        }
        if ($ckRow && ck_is_other_destination($ckRow['folder_name'])) { $ckRow = null; $ckOther = true; }   // no CK outside Tanzania
    } catch (Throwable $e) { $ckRow = null; }
    ?>
    <?php if (in_array($r['status'] ?? '', ['Booked', 'Provisional'], true) && trim((string)($r['practice_code'] ?? '')) !== ''): ?>
    <!-- Booking gate: the AI booking check before the folder leaves PROGRESS (includes/booking_gate_service.php) -->
    <div class="detail-label">Booking check<?php require_once __DIR__ . '/includes/procedures_service.php'; echo proc_help_link('ck_followup'); ?></div>
    <div class="detail-value">
      <div class="bg-panel" id="rv-gate" data-rid="<?= (int)$r['id'] ?>" data-endpoint="booking_gate.php" data-csrf="<?= h(csrf_token()) ?>">
        <span class="text-muted">loading…</span></div>
      <script src="assets/booking_gate.js?v=<?= (int)@filemtime(__DIR__ . '/assets/booking_gate.js') ?>"></script>
    </div>
    <?php endif; ?>

    <div class="detail-label">CK check</div>
    <div class="detail-value" id="rv-ck">
      <?php if ($ckRow):
          $ckId  = (int)$ckRow['id'];
          $ckRun = $ckRow['check_requested_at'] && (strtotime(ck_now()) - strtotime($ckRow['check_requested_at'])) / 60 <= 10;
          $ckSty = ['green' => ['#1A6B3A', '#E6F4EA', '🟢'], 'yellow' => ['#8a6d3b', '#fcf3e3', '🟡'],
                    'red' => ['#a33', '#f7dede', '🔴'], 'grey' => ['#6B7280', '#F3F4F6', '⚪'], 'error' => ['#6B7280', '#F3F4F6', '⚠']];
      ?>
        <span id="rv-ck-result">
        <?php if ($ckRow['overall']): $cs = $ckSty[$ckRow['overall']] ?? $ckSty['grey']; ?>
          <a href="ck_report.php?id=<?= (int)$ckRow['last_check_id'] ?>" target="_blank"
             style="font-size:.72rem;font-weight:700;border-radius:6px;padding:2px 8px;text-decoration:none;color:<?= $cs[0] ?>;background:<?= $cs[1] ?>"><?= $cs[2] ?> <?= h(strtoupper($ckRow['overall'])) ?></a>
          <a href="ck_report.php?id=<?= (int)$ckRow['last_check_id'] ?>" target="_blank" style="margin-left:8px;font-size:.8rem;text-decoration:none">📄 Open report</a>
          <span style="font-size:.75rem;color:var(--grey-mid);margin-left:6px">
            <?php if ($ckRow['n_red'] || $ckRow['n_yellow']): ?><?= (int)$ckRow['n_red'] ?> red · <?= (int)$ckRow['n_yellow'] ?> to check · <?php endif; ?><?= h(date('d M H:i', strtotime($ckRow['chk_at']))) ?>
          </span>
        <?php else: ?>
          <span class="text-muted">not checked yet</span>
        <?php endif; ?>
        </span>
        <button type="button" class="btn btn-outline btn-sm" id="rv-ck-run" onclick="rvRunCheck()" style="margin-left:10px;padding:2px 9px;font-size:.75rem"
                title="Run the SafariCheck on <?= h($ckRow['folder_name']) ?> now (about 2 minutes)"<?= $ckRun ? ' disabled' : '' ?>><?= $ckRow['overall'] ? '↻ Re-check' : '▶ Run check' ?></button>
        <?php if ((int)$ckRow['has_ck']): ?><span style="color:#1A6B3A;font-weight:700;font-size:.8rem;margin-left:8px">✅ CK</span><?php endif; ?>
        <a href="ck_tracker.php?<?= h(http_build_query(['q' => $ckRow['folder_name']])) ?>" style="margin-left:10px;font-size:.8rem;text-decoration:none" title="Open this folder in the CK tracker">CK tracker →</a>
        <div id="rv-ck-status" style="font-size:.75rem;color:#1a3a5c;margin-top:3px"><?= $ckRun ? '⏳ check running — the result appears here' : '' ?></div>
        <script>
        (function () {
          var CKID = <?= $ckId ?>, prev = <?= (int)$ckRow['last_check_id'] ?>, timer = null, since = 0;
          var st = document.getElementById('rv-ck-status'), btn = document.getElementById('rv-ck-run');
          function poll() {
            fetch('ck_tracker.php?status=1&ids=' + CKID, {credentials: 'same-origin'}).then(r => r.json()).then(function (d) {
              var s = d[CKID];
              if (s && (!s.running || s.check !== prev)) {
                clearInterval(timer);
                if (s.check && s.check !== prev) { st.textContent = '✓ new result — reloading…'; setTimeout(function () { location.reload(); }, 600); }
                else { st.style.color = '#a33'; st.textContent = '⚠ check did not finish — try again'; btn.disabled = false; }
              } else if (Date.now() - since > 12 * 60000) {
                clearInterval(timer); st.style.color = '#a33'; st.textContent = '⚠ check did not finish — try again'; btn.disabled = false;
              }
            }).catch(function () {});
          }
          function watch() { since = Date.now(); timer = setInterval(poll, 15000); }
          window.rvRunCheck = function () {
            btn.disabled = true; st.style.color = '#1a3a5c'; st.textContent = '⏳ starting check…';
            var fd = new FormData(); fd.append('action', 'run_check'); fd.append('ajax', '1'); fd.append('ck_ids', CKID);
            fetch('ck_tracker.php', {method: 'POST', body: fd, credentials: 'same-origin'}).then(r => r.json()).then(function (d) {
              var res = (d.results || {})[CKID] || {ok: false, msg: 'not started'};
              if (res.ok) { st.textContent = '⏳ check running (started ' + d.at + ') — about 2 minutes, the result appears here'; watch(); }
              else { st.style.color = '#a33'; st.textContent = '⚠ ' + (res.msg || 'could not start the check'); btn.disabled = false; }
            }).catch(function (e) { st.style.color = '#a33'; st.textContent = '⚠ ' + e.message; btn.disabled = false; });
          };
          <?php if ($ckRun): ?>watch();<?php endif; ?>
        })();
        </script>
      <?php else: ?>
        <span class="text-muted"><?= $ckOther ? '— no CK outside Tanzania'
            : (preg_match('#^/001_Safari/[^/]+#i', $dbxPath)
               ? '— not in the CK tracker yet (a folder moved to 001_Safari is picked up by the next scan)'
               : '— folder not in 001_Safari (the check runs on confirmed bookings)') ?></span>
      <?php endif; ?>
    </div>

    <?php
    // Booking follow-up: open supplier / ticket items of this booking (a GRP member sees its group's), read-only here.
    $fuRows = [];
    try {
        require_once __DIR__ . '/../operations/includes/followup_service.php';
        $fuRows = followup_rows(db(), ['request_id' => (int)$r['id'], 'status' => 'open']);
    } catch (Throwable $e) { $fuRows = null; }
    $fuLink = '../operations/booking_followup.php?' . http_build_query(['request_id' => (int)$r['id']]
              + (trim((string)($r['group_folder'] ?? '')) !== '' ? ['folder' => trim($r['group_folder'])] : []));
    ?>
    <div class="detail-label">Booking follow-up</div>
    <div class="detail-value" id="rv-followup">
      <?php if ($fuRows === null): ?>
        <span class="text-muted">— not available</span>
      <?php elseif (!$fuRows): ?>
        <span class="text-muted">— nothing open</span>
        <a href="<?= h($fuLink) ?>" style="margin-left:10px;font-size:.8rem;text-decoration:none">Follow-up page →</a>
      <?php else: ?>
        <?php foreach ($fuRows as $fu):
            $fuRed = $fu['priority'] === '1-URGENT' || $fu['staff_status'] === 'problem';
            $fuCheck = in_array($fu['type'], ['ck', 'safaricheck', 'manual'], true);   // findings: the text says what to do ?>
          <div style="font-size:.8rem;margin-bottom:3px">
            <span style="font-size:.68rem;font-weight:700;border-radius:6px;padding:1px 7px;<?= $fuRed ? 'color:#a33;background:#f7dede' : 'color:#8a6d3b;background:#fcf3e3' ?>"><?= $fu['type'] === 'ck' ? 'CK · ' . h(FU_AUDIENCE_LABELS[$fu['audience']] ?? $fu['audience']) . ' · ' : '' ?><?= h(followup_issue_label((string)$fu['issue'])) ?></span>
            <strong><?= h($fu['type'] === 'ticket' || ($fuCheck && !$fu['supplier']) ? ($fu['service'] ?: ($fuCheck ? '' : 'Flight')) : ($fu['supplier'] ?: '')) ?></strong>
            <?php if ($fuCheck && $fu['doc_status_text']): ?><span class="text-muted"><?= h(mb_strimwidth($fu['doc_status_text'], 0, 110, '…')) ?></span><?php endif; ?>
            <?= $fu['supplier_ref'] ? h($fu['supplier_ref']) : '' ?>
            <span class="text-muted">· <?= h($fu['service_date'] ? date('d M', strtotime($fu['service_date'])) : '') ?>
              <?= $fu['expiry_date'] ? '· expiry ' . h(date('d M', strtotime($fu['expiry_date']))) . (!empty($fu['expiry_override']) ? ' (by mail)' : '') : '' ?>
              · <?= h($fu['owner_name'] ?: 'not taken in charge') ?> · <?= h(FU_STATUS_LABELS[$fu['staff_status']] ?? $fu['staff_status']) ?></span>
          </div>
        <?php endforeach; ?>
        <a href="<?= h($fuLink) ?>" style="font-size:.8rem;text-decoration:none">Open in Booking follow-up →</a>
      <?php endif; ?>
    </div>

  </div>
</div>

<!-- FINANCIALS -->
<?php if (!isLeadsRestricted()): ?>
<div class="section-label">Financials</div>
<div class="table-wrap" style="max-width:860px;margin-bottom:20px">
  <div class="detail-grid">

    <div class="detail-label">Value (USD)</div>
    <div class="detail-value">
      <?= $r['value_usd'] ? '<strong>$'.number_format((float)$r['value_usd'],2).'</strong>' : '<span class="text-muted">—</span>' ?>
    </div>

    <?php if (defined('SHOW_COMMISSIONS') && SHOW_COMMISSIONS): ?>
    <div class="detail-label">Commission %</div>
    <div class="detail-value"><?= $r['commission_pct'] ? h($r['commission_pct']).'%' : '<span class="text-muted">—</span>' ?></div>

    <div class="detail-label">Commission (USD)</div>
    <div class="detail-value text-green">
      <?= $r['commission_usd'] ? '<strong>$'.number_format((float)$r['commission_usd'],2).'</strong>' : '<span class="text-muted">—</span>' ?>
    </div>
    <?php endif; ?>

    <div class="detail-label">Date Paid</div>
    <div class="detail-value">
      <?= $r['date_paid'] ? date('d M Y', strtotime($r['date_paid'])) : '<span class="text-muted">— not paid yet</span>' ?>
    </div>

  </div>
</div>
<?php endif; ?>

<!-- ITINERARIES (ITI programs linked via iti_programs.lead_request_id) -->
<?php
// Confirmed program first, then the active ones, older versions / cancelled folded ($itiPrograms / $itiConf: page header).
$itiActive   = array_values(array_filter($itiPrograms, function ($p) { return $p['active']; }));
$itiOld      = array_values(array_filter($itiPrograms, function ($p) { return !$p['active']; }));
$itiAskConf  = !$itiConf && ($r['status'] ?? '') === 'Booked' && count($itiActive) > 1;
$itiCanCreate = true;   // all staff since 7 Oct 2026 (was admin/manager)
// "Create Program with AI" (29 Nov 2026) replaces "Create from sample": open requests of this file shown here.
$itiAiJobs = [];
try {
    require_once __DIR__ . '/../iti/includes/iti_ai_job_service.php';
    $itiAiJobs = array_filter(aij_jobs_for_request($db, (int)$r['id']), function ($j) { return !in_array($j['status'], ['validated', 'cancelled'], true); });
} catch (Throwable $e) { /* table created on first use of the page */ }
?>
<?php if ($itiPrograms || $itiCanCreate): ?>
<div class="section-label" id="itineraries">Itineraries shortcut</div>
<div class="table-wrap" style="max-width:860px;margin-bottom:20px">
  <?php if ($itiAskConf): ?>
  <div class="iti-ask" style="padding:9px 14px;background:#FFF6E0;border-bottom:1px solid #F0DDA8;font-size:.8rem;color:#7A5A00;">
    ⚠️ Booked, with <?= count($itiActive) ?> programs: mark the one the client confirmed (☆ Confirmed). Vouchers, Travel info and the CK check use it.
  </div>
  <?php endif; ?>
  <?php
    // One program row: title + where it comes from (kind · Calc · when), status, actions.
    $itiRow = function (array $ip, bool $old) {
        $made = $ip['made_at'] ? date('d M Y H:i', strtotime($ip['made_at'])) : '';
        // The Calc only when its name is not already the Ref. Number shown next to the title ("01_X_DumaShort" ↔ "01_X_DumaShort_Calc.xlsx").
        $calcShown = $ip['calc_file'] && !($ip['ref_number'] && stripos($ip['calc_file'], $ip['ref_number']) === 0) ? 'Calc ' . $ip['calc_file'] : null;
        $src  = array_filter([$ip['kind_label'], $calcShown, $made !== '' ? $made : null]);
        $conf = $ip['confirmed'] && $ip['active']; ?>
      <tr class="iti-row<?= $conf ? ' iti-conf' : '' ?>" style="border-bottom:1px solid #f3f4f6;<?= $conf ? 'background:#EEF8EF;' : '' ?><?= $old ? 'opacity:.6;' : '' ?>">
        <td style="padding:8px 14px;">
          <div style="font-weight:600;">
            <?php if ($conf): ?><span style="display:inline-block;padding:1px 7px;border-radius:10px;background:#1A6B3A;color:#fff;font-size:.68rem;font-weight:700;margin-right:6px;vertical-align:1px;">★ CONFIRMED</span><?php endif; ?>
            <?php if ($ip['number']): ?><span title="Program number = its Calc's number" style="display:inline-block;min-width:22px;text-align:center;padding:0 5px;border-radius:5px;background:#374151;color:#fff;font-size:.72rem;font-weight:700;margin-right:6px;vertical-align:1px;"><?= h($ip['number']) ?></span><?php endif; ?>
            <a href="../iti/program_edit.php?id=<?= (int)$ip['id'] ?>" style="color:var(--black);text-decoration:none;"><?= h($ip['title']) ?></a>
            <span style="color:var(--grey-mid);font-weight:400;font-size:.75rem;">#<?= (int)$ip['id'] ?> · <?= h(strtoupper($ip['language'])) ?><?= $ip['ref_number'] ? ' · ' . h($ip['ref_number']) : '' ?></span>
          </div>
          <div style="font-size:.72rem;color:var(--grey-mid);margin-top:2px;">
            <?= h(implode(' · ', $src)) ?>
            <?php if ($ip['superseded_by']): ?> · <em>older version of #<?= (int)$ip['superseded_by'] ?></em>
            <?php if (!$ip['cancelled']): ?>
            <form method="POST" style="display:inline;margin:0">
              <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
              <input type="hidden" name="action_iti_conf" value="restore">
              <input type="hidden" name="program_id" value="<?= (int)$ip['id'] ?>">
              · <button type="submit" title="Not an older version: make it an active program again"
                      style="border:0;background:none;padding:0;font:inherit;color:#1F5FA8;text-decoration:underline;cursor:pointer;">Restore</button>
            </form>
            <?php endif; ?>
            <?php endif; ?>
          </div>
        </td>
        <td style="padding:8px 14px;color:var(--grey-mid);font-size:.8rem;white-space:nowrap;"><?= $ip['start_date'] ? date('d M Y', strtotime($ip['start_date'])) : '—' ?></td>
        <td style="padding:8px 14px;font-size:.78rem;white-space:nowrap;"><?= h($ip['status']) ?><?= $ip['published'] ? ' · published' : '' ?></td>
        <td style="padding:8px 14px;width:1%;">
          <div style="display:flex;gap:6px;justify-content:flex-end;white-space:nowrap;">
          <?php if ($ip['active']): ?>
            <form method="POST" style="margin:0" <?= $conf ? 'onsubmit="return confirm(\'Remove the Confirmed mark from this program?\')"' : '' ?>>
              <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
              <input type="hidden" name="action_iti_conf" value="<?= $conf ? 'unset' : 'set' ?>">
              <input type="hidden" name="program_id" value="<?= (int)$ip['id'] ?>">
              <button type="submit" class="btn btn-outline" style="font-size:.75rem;padding:4px 10px;<?= $conf ? 'color:#1A6B3A;border-color:#1A6B3A;' : '' ?>"
                      title="<?= $conf ? 'Remove the mark' : 'The program the client confirmed: used by vouchers, Travel info and the CK check' ?>"><?= $conf ? '★ Unmark' : '☆ Confirmed' ?></button>
            </form>
          <?php endif; ?>
            <a href="../iti/program_edit.php?id=<?= (int)$ip['id'] ?>" class="btn btn-outline" style="font-size:.75rem;padding:4px 10px;">✏️ Edit</a>
            <a href="../iti/program_doc.php?id=<?= (int)$ip['id'] ?>" target="_blank" class="btn btn-outline" style="font-size:.75rem;padding:4px 10px;">👁 Preview</a>
          </div>
        </td>
      </tr>
  <?php }; ?>
  <?php if ($itiActive): ?>
  <table style="width:100%;border-collapse:collapse;font-size:.85rem;">
    <tbody><?php foreach ($itiActive as $ip) $itiRow($ip, false); ?></tbody>
  </table>
  <?php endif; ?>
  <?php if ($itiOld): ?>
  <details style="border-top:1px solid #f3f4f6;">
    <summary style="padding:7px 14px;font-size:.76rem;color:var(--grey-mid);cursor:pointer;">Older versions / cancelled (<?= count($itiOld) ?>)</summary>
    <table style="width:100%;border-collapse:collapse;font-size:.85rem;">
      <tbody><?php foreach ($itiOld as $ip) $itiRow($ip, true); ?></tbody>
    </table>
  </details>
  <?php endif; ?>
  <?php if ($itiCanCreate): ?>
  <div style="display:flex;flex-direction:column;gap:8px;align-items:flex-start;padding:12px 14px;<?= $itiPrograms ? 'border-top:1px solid #f3f4f6;' : '' ?>">
    <div style="display:flex;gap:8px;align-items:center;">
      <a href="../iti/program_final.php?request_id=<?= (int)$r['id'] ?>" class="btn btn-outline" style="font-size:.75rem;padding:5px 12px;"
         title="Build the itinerary program from this request's Calc (lodges, dates, guests)">🧩 Create Itinerary Program from Excel Calc</a>
      <?php require_once __DIR__ . '/includes/procedures_service.php'; echo proc_help_link('quotation'); ?>
    </div>
    <div style="display:flex;gap:8px;align-items:center;">
      <a href="../iti/program_ai.php?request_id=<?= (int)$r['id'] ?>" class="btn btn-outline" style="font-size:.75rem;padding:5px 12px;"
         title="Choose a Calc template and list the changes: the AI fills the Calc and builds the program, you check the price">🤖 Create Program with AI</a>
      <a href="../iti/program_ai_help.php?request_id=<?= (int)$r['id'] ?>" target="_blank" rel="noopener" title="How to use Create Program with AI (Italiano / English)"
         style="display:inline-flex;align-items:center;justify-content:center;width:18px;height:18px;border-radius:50%;border:1px solid #C0211B;color:#C0211B;font-size:.7rem;font-weight:700;text-decoration:none;vertical-align:middle;margin-left:6px;line-height:1">?</a>
    </div>
    <?php foreach ($itiAiJobs as $aj): $as = AIJ_STATUSES[$aj['status']] ?? ['label' => $aj['status'], 'color' => '#999']; ?>
    <div style="font-size:.78rem;">
      <a href="../iti/program_ai.php?request_id=<?= (int)$r['id'] ?>#job<?= (int)$aj['id'] ?>" style="text-decoration:none;">
        <span style="display:inline-block;padding:1px 8px;border-radius:10px;color:#fff;background:<?= h($as['color']) ?>;font-size:.7rem;font-weight:600;"><?= h($as['label']) ?></span>
        AI request #<?= (int)$aj['id'] ?> · <?= h($aj['program']) ?></a>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- STANDARD PROGRAMS (Copy Programs) -->
<?php if ($canEdit && $dbxPath): ?>
<?php $stdPrograms = bs_std_programs(); $stdDisabled = bs_std_programs_disabled(); ?>
<?php require_once __DIR__ . '/includes/procedures_service.php'; ?>
<div class="section-label">Standard Programs<?= proc_help_link('quotation') ?></div>
<div class="table-wrap" style="max-width:1100px;margin-bottom:20px">
  <div style="padding:18px 22px">
    <div style="font-size:.8rem;color:var(--grey-mid);margin-bottom:14px">
      Copy standard itinerary + price templates into this booking's folder, renamed
      <code>ProgNumber_<?= h($r['practice_code'] ?? '') ?>_…</code>. ProgNumber is set automatically to the next free number.
    </div>
    <div style="display:flex;flex-wrap:wrap;gap:26px">
      <?php foreach ($stdPrograms as $groupName => $progs): ?>
      <div style="min-width:170px">
        <div style="font-weight:700;font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;color:var(--grey-mid);margin-bottom:8px"><?= h($groupName) ?></div>
        <?php foreach ($progs as $label => $files): ?>
        <?php if (isset($stdDisabled[$label])): ?>
        <label style="display:block;font-size:.8rem;margin-bottom:5px;color:var(--grey-mid);opacity:.55;cursor:not-allowed" title="Disabled: <?= h($stdDisabled[$label]) ?>">
          <input type="checkbox" disabled style="vertical-align:middle;margin-right:5px"><?= h($label) ?>
        </label>
        <?php else: ?>
        <label style="display:block;font-size:.8rem;margin-bottom:5px;cursor:pointer">
          <input type="checkbox" class="cp-prog" value="<?= h($label) ?>" style="vertical-align:middle;margin-right:5px"><?= h($label) ?>
        </label>
        <?php endif; ?>
        <?php endforeach; ?>
      </div>
      <?php endforeach; ?>
    </div>
    <div style="display:flex;align-items:center;gap:12px;margin-top:18px;flex-wrap:wrap">
      <label style="font-size:.8rem">ProgNumber <span style="color:var(--grey-mid);font-weight:400">(auto)</span>
        <input type="text" id="cp-prognum" value="…" readonly title="Set automatically to the next free number"
               style="width:56px;font-family:monospace;padding:5px 7px;border:1.5px solid var(--grey-lt);border-radius:5px;margin-left:4px;background:#f0f0ee;color:var(--grey-dk)">
      </label>
      <button type="button" class="btn btn-outline btn-sm" onclick="loadNextProg()" style="padding:3px 8px"
              title="Re-read the folder and recompute the next free ProgNumber (e.g. after adding files in Dropbox)">↻</button>
      <button type="button" class="btn btn-red btn-sm" id="cp-copy" onclick="copyPrograms()">Copy Programs</button>
      <button type="button" class="btn btn-outline btn-sm" onclick="document.querySelectorAll('.cp-prog').forEach(c=>c.checked=false)">Clear</button>
      <a href="<?= h($sUrl) ?>" class="btn btn-outline btn-sm" title="Open the folder in Windows Explorer">📂 Open Folder</a>
      <a href="<?= h(savannah_calc_url_for(ltrim(req_folder_path($r), '/'))) ?>" class="btn btn-outline btn-sm" title="Open the quotation Excel (*_Calc.xlsx; if several, the highest number)">📊 Open Excel</a>
      <?php if (!empty($canConfirmHere)): ?>
        <a href="backoffice.php?<?= h(http_build_query(['q' => $pcode, 'root' => 'All', 'open_confirm' => (int)$r['id']])) ?>"
           class="btn btn-outline btn-sm" style="color:#1A6B3A;border-color:#1A6B3A;font-weight:700"
           title="Confirm this safari: set the dates, move the folder to 001_Safari, mark Booked">✅ Confirm Safari</a>
      <?php endif; ?>
      <span id="cp-status" style="font-size:.8rem;color:var(--grey-mid)"></span>
    </div>
    <div id="cp-result" style="margin-top:12px;font-size:.78rem;display:none"></div>
  </div>
</div>
<script>
function copyPrograms() {
  var progs = Array.from(document.querySelectorAll('.cp-prog:checked')).map(c => c.value);
  var prognum = document.getElementById('cp-prognum').value.trim();
  var status = document.getElementById('cp-status');
  var result = document.getElementById('cp-result');
  var btn = document.getElementById('cp-copy');
  result.style.display = 'none'; result.innerHTML = '';
  if (!progs.length) { status.textContent = 'Select at least one program.'; return; }
  if (!prognum || prognum === '…') { status.textContent = 'Wait for the ProgNumber to load…'; return; }
  status.textContent = 'Copying…'; btn.disabled = true;
  var fd = new FormData();
  fd.append('action', 'copy_programs');
  fd.append('request_id', '<?= (int)$r['id'] ?>');
  fd.append('prognum', prognum);
  progs.forEach(p => fd.append('programs[]', p));

  fetch('request_view.php?id=<?= (int)$r['id'] ?>', { method:'POST', body:fd })
    .then(r => r.json())
    .then(d => {
      btn.disabled = false;
      if (!d.ok) { status.textContent = d.msg || 'Failed.'; return; }
      status.textContent = d.summary;
      var html = '';
      function list(title, arr, color) {
        if (!arr || !arr.length) return '';
        return '<div style="margin-top:6px"><strong style="color:'+color+'">'+title+'</strong><ul style="margin:4px 0 0 18px">'
             + arr.map(x => '<li style="font-family:monospace">'+x.replace(/</g,'&lt;')+'</li>').join('') + '</ul></div>';
      }
      html += list('Copied', d.copied, 'var(--green,#2e7d32)');
      html += list('Skipped (already there)', d.skipped, '#92400e');
      html += list('Templates missing', d.missing, '#C0211B');
      html += list('Unknown', d.unknown, '#C0211B');
      html += list('Disabled', d.disabled, '#C0211B');
      result.innerHTML = html;
      result.style.display = html ? 'block' : 'none';
      loadNextProg();   // advance ProgNumber for the next program
    })
    .catch(e => { btn.disabled = false; status.textContent = 'Error: ' + e; });
}
// Pre-fill ProgNumber with the next free number (max existing NN_ prefix + 1).
function loadNextProg() {
  var el = document.getElementById('cp-prognum');
  function unlock() { // auto-calc unavailable — let the user type a number
    el.removeAttribute('readonly');
    el.style.background = '#fff';
    if (!el.value || el.value === '…') el.value = '01';
  }
  el.value = '…';   // show it is being recomputed
  var fd = new FormData();
  fd.append('action', 'next_prognum');
  fd.append('request_id', '<?= (int)$r['id'] ?>');
  fetch('request_view.php?id=<?= (int)$r['id'] ?>', { method:'POST', body:fd })
    .then(r => r.json())
    .then(d => {
      if (d.ok && d.next) { el.value = d.next; el.setAttribute('readonly', 'readonly'); el.style.background = '#f0f0ee'; }
      else { unlock(); }
    })
    .catch(unlock);
}
loadNextProg();
</script>
<?php endif; ?>

<!-- INITIAL REQUEST -->
<?php if ($r['initial_request']): ?>
<div class="section-label">Initial Request</div>
<div class="table-wrap" style="max-width:860px;margin-bottom:20px">
  <div style="padding:20px 22px;font-size:.85rem;line-height:1.7;white-space:pre-wrap;color:var(--grey-dk)"><?= h($r['initial_request']) ?></div>
</div>
<?php endif; ?>

<!-- NOTES -->
<?php if ($r['notes']): ?>
<div class="section-label">Internal Notes</div>
<div class="table-wrap" style="max-width:860px;margin-bottom:20px">
  <div style="padding:20px 22px;font-size:.85rem;line-height:1.7;white-space:pre-wrap;color:var(--grey-dk)"><?= h($r['notes']) ?></div>
</div>
<?php endif; ?>

<!-- QUOTES -->
<?php if (!empty($linkedQuotes)): ?>
<div class="section-label">Quotes</div>
<div class="table-wrap" style="max-width:860px;margin-bottom:20px">
  <table style="width:100%;border-collapse:collapse;font-size:.85rem;">
    <thead>
      <tr style="background:#f9fafb;">
        <th style="padding:8px 14px;text-align:left;font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:#6b7280;">#</th>
        <th style="padding:8px 14px;text-align:left;font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:#6b7280;">Customer</th>
        <th style="padding:8px 14px;text-align:right;font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:#6b7280;">Total Price</th>
        <th style="padding:8px 14px;text-align:left;font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:#6b7280;">Status</th>
        <th style="padding:8px 14px;text-align:left;font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:#6b7280;">Date</th>
        <th style="padding:8px 14px;"></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($linkedQuotes as $lq): ?>
      <tr style="border-bottom:1px solid #f3f4f6;">
        <td style="padding:8px 14px;font-weight:700;color:var(--green);font-family:monospace;"><?= h($lq['quote_number']) ?></td>
        <td style="padding:8px 14px;font-weight:600;"><a href="quote_view.php?id=<?= $lq['id'] ?>" style="color:var(--black);text-decoration:none;"><?= h($lq['customer_name']) ?></a></td>
        <td style="padding:8px 14px;text-align:right;font-family:monospace;font-weight:700;">$<?= number_format((float)$lq['total_price'], 0, '.', ',') ?></td>
        <td style="padding:8px 14px;">
          <?php if ($lq['status'] === 'final'): ?>
            <span style="background:#fee2e2;color:#C0211B;border-radius:4px;padding:2px 8px;font-size:.72rem;font-weight:700;">Final</span>
          <?php else: ?>
            <span style="background:#fef3c7;color:#92400e;border-radius:4px;padding:2px 8px;font-size:.72rem;font-weight:700;">Draft</span>
          <?php endif; ?>
        </td>
        <td style="padding:8px 14px;color:var(--grey-mid);font-size:.8rem;"><?= date('d M Y', strtotime($lq['created_at'])) ?></td>
        <td style="padding:8px 14px;display:flex;gap:8px;">
          <a href="quote_view.php?id=<?= $lq['id'] ?>" class="btn btn-outline" style="font-size:.75rem;padding:4px 10px;">View</a>
          <a href="quote_new.php?request_id=<?= $r['id'] ?>&edit=<?= $lq['id'] ?>" class="btn btn-outline" style="font-size:.75rem;padding:4px 10px;">✏️ Edit</a>
          <button onclick="deleteQuote(<?= $lq['id'] ?>, '<?= h($lq['quote_number']) ?>')"
                  class="btn" style="font-size:.75rem;padding:4px 10px;background:#fff;color:#dc2626;border:1px solid #fca5a5;">Delete</button>
          <a href="api_export_quote.php?id=<?= $lq['id'] ?>" class="btn btn-outline" style="font-size:.75rem;padding:4px 10px;">⬇ Excel</a>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<!-- META -->
<div style="font-size:.7rem;color:var(--grey-mid);max-width:860px;margin-top:8px">
  Record #<?= $r['id'] ?> &nbsp;·&nbsp;
  Created <?= date('d M Y H:i', strtotime($r['created_at'])) ?> &nbsp;·&nbsp;
  Updated <?= date('d M Y H:i', strtotime($r['updated_at'])) ?>
</div>

<script>
function noteEdit(id) {
  document.getElementById('note-text-' + id).style.display = 'none';
  document.getElementById('note-edit-' + id).style.display = 'block';
  document.querySelector('#note-edit-' + id + ' textarea').focus();
}
function noteCancel(id) {
  document.getElementById('note-edit-' + id).style.display = 'none';
  document.getElementById('note-text-' + id).style.display = '';
}
</script>
<script>
function deleteQuote(id, num) {
  if (!confirm('Delete quote ' + num + '?\n\nThis will permanently remove the quote and all its days. This cannot be undone.')) return;
  var fd = new FormData();
  fd.append('id', id);
  fetch('api_delete_quote.php', {method:'POST', body:fd})
    .then(function(r){ return r.json(); })
    .then(function(data){
      if (data.success) { location.reload(); }
      else { alert('Error: ' + data.message); }
    })
    .catch(function(){ alert('Request failed'); });
}
</script>
<!-- ════════════════════════════════════════════════════════════════════════ -->
<!-- NOTES -->
<!-- ════════════════════════════════════════════════════════════════════════ -->
<style>
.notes-thread { max-width:860px; margin-bottom:24px; }
.note-item {
  display:flex; gap:12px; padding:12px 0;
  border-bottom:1px solid var(--grey-lt);
}
.note-item:last-child { border-bottom:none; }
.note-avatar {
  width:32px; height:32px; border-radius:50%;
  background:var(--blue-lt); color:var(--blue);
  display:flex; align-items:center; justify-content:center;
  font-weight:700; font-size:.75rem; flex-shrink:0;
}
.note-body { flex:1; min-width:0; }
.note-meta { font-size:.72rem; color:var(--grey-mid); margin-bottom:4px; }
.note-meta strong { color:var(--grey-dk); }
.note-text { font-size:.84rem; line-height:1.6; white-space:pre-wrap; color:var(--grey-dk); }
.note-add-form { display:flex; gap:8px; align-items:flex-end; max-width:860px; margin-top:12px; }
.note-add-form textarea {
  flex:1; padding:9px 12px; border:1.5px solid var(--grey-lt); border-radius:8px;
  font-size:.84rem; font-family:inherit; resize:vertical; min-height:60px;
  transition:border-color .15s;
}
.note-add-form textarea:focus { outline:none; border-color:var(--blue); }
.note-actions { margin-left:8px; }
.note-btn-edit, .note-btn-del {
  background:none; border:none; cursor:pointer; font-size:1rem;
  opacity:.55; transition:opacity .15s; padding:1px 4px;
}
.note-btn-edit:hover { opacity:1; }
.note-btn-del:hover  { opacity:1; }
.note-edit-form textarea {
  width:100%; padding:8px 10px; border:1.5px solid var(--blue); border-radius:6px;
  font-size:.84rem; font-family:inherit; resize:vertical; box-sizing:border-box;
}

/* To-Dos */
.todos-list { max-width:860px; margin-bottom:16px; }
.todo-item {
  display:flex; align-items:center; gap:10px;
  padding:10px 14px; border-radius:8px; margin-bottom:6px;
  border:1.5px solid var(--grey-lt); background:#fff;
  transition:opacity .15s;
}
.todo-item.done-item { opacity:.5; background:#fafafa; }
.todo-item.overdue { border-color:#fca5a5; background:#fff5f5; }
.todo-check { width:18px; height:18px; cursor:pointer; flex-shrink:0; accent-color:var(--green); }
.todo-title { flex:1; font-size:.84rem; font-weight:600; color:var(--grey-dk); }
.todo-item.done-item .todo-title { text-decoration:line-through; color:var(--grey-mid); }
.todo-due {
  font-size:.72rem; font-weight:700; padding:2px 8px;
  border-radius:4px; background:var(--blue-lt); color:var(--blue); white-space:nowrap;
}
.todo-item.overdue .todo-due   { background:#fee2e2; color:#C0211B; }
.todo-item.done-item .todo-due { background:var(--grey-lt); color:var(--grey-mid); }
.todo-email { font-size:.7rem; color:var(--grey-mid); }
.todo-del { background:none; border:none; cursor:pointer; color:#aaa; font-size:1rem; padding:2px 4px; }
.todo-del:hover { color:var(--red); }
.todo-add-form {
  display:flex; gap:10px; align-items:stretch;
  max-width:860px; margin-top:12px;
  padding:14px; background:#f9f9f9; border-radius:8px; border:1.5px dashed var(--grey-lt);
}
.todo-add-form input, .todo-add-form textarea, .todo-add-form select {
  padding:7px 10px; border:1.5px solid var(--grey-lt); border-radius:6px;
  font-size:.82rem; font-family:inherit; background:#fff;
}
.todo-add-form input:focus, .todo-add-form textarea:focus { outline:none; border-color:var(--blue); }
.todo-add-form .tf-title {
  flex:1; resize:vertical; min-height:90px; align-self:stretch;
}
.todo-add-form .tf-right {
  display:flex; flex-direction:column; gap:6px; min-width:200px; justify-content:space-between;
}
.todo-add-form .tf-due-wrap { display:flex; gap:4px; width:100%; align-items:center; }
.todo-add-form .tf-due-wrap input[type=date] { flex:1.6; min-width:0; }
.todo-add-form .tf-due-wrap select.tf-hour,
.todo-add-form .tf-due-wrap select.tf-min  { flex:1; min-width:0; }
.todo-add-form .tf-due-wrap .tf-sep { color:var(--grey-mid); font-weight:700; line-height:1; }
.todo-add-form .tf-email { width:100%; }
</style>

<!-- ════════════════════════════════════════════════════════════════════════ -->
<!-- TIMELINE: summary + history (includes/timeline_service.php)               -->
<!-- ════════════════════════════════════════════════════════════════════════ -->
<style>
.tl-wrap { max-width:860px; margin-bottom:20px; }
.tl-summary { background:#fff; border:1px solid var(--grey-lt); border-left:4px solid var(--red); border-radius:8px; padding:14px 16px; margin-bottom:14px; }
.tl-summary-text { white-space:pre-wrap; font-size:.88rem; color:var(--black); line-height:1.5; }
.tl-summary-meta { display:flex; flex-wrap:wrap; gap:8px 14px; align-items:center; margin-top:10px; font-size:.76rem; color:var(--grey-mid); }
.tl-summary-meta strong { color:var(--grey-dk); }
.tl-empty { color:var(--grey-mid); font-size:.83rem; }
.tl-form { display:none; margin-top:10px; }
.tl-form textarea, .tl-form input[type=text], .tl-form input[type=url], .tl-form input[type=datetime-local], .tl-form select {
  width:100%; box-sizing:border-box; padding:7px 9px; border:1.5px solid var(--grey-lt); border-radius:6px; font-size:.84rem; font-family:inherit; background:#fff; }
.tl-form .tl-row { display:flex; gap:8px; margin-bottom:8px; flex-wrap:wrap; }
.tl-form .tl-row > * { flex:1; min-width:160px; }
.tl-form label { display:block; font-size:.72rem; color:var(--grey-mid); margin-bottom:3px; }
.tl-chips { display:flex; flex-wrap:wrap; gap:6px; margin:10px 0; }
.tl-chip { border:1px solid var(--grey-lt); background:#fff; border-radius:12px; padding:3px 10px; font-size:.74rem; cursor:pointer; color:var(--grey-dk); }
.tl-chip.on { background:var(--grey-dk); color:#fff; border-color:var(--grey-dk); }
.tl-list { border:1px solid var(--grey-lt); border-radius:8px; background:#fff; }
.tl-item { display:flex; gap:10px; padding:10px 14px; border-bottom:1px solid var(--grey-lt); font-size:.84rem; }
.tl-item:last-child { border-bottom:none; }
.tl-item.tl-pinned { background:#FFFBEF; }
.tl-item.tl-hidden { opacity:.5; }
.tl-when { flex:0 0 92px; color:var(--grey-mid); font-size:.74rem; line-height:1.35; }
.tl-main { flex:1; min-width:0; }
.tl-badge { display:inline-block; border-radius:10px; padding:1px 8px; font-size:.68rem; font-weight:700; border:1px solid; margin-right:6px; white-space:nowrap; }
.tl-title { font-weight:600; color:var(--black); word-break:break-word; }
.tl-by { color:var(--grey-mid); font-size:.74rem; margin-top:2px; }
.tl-body { white-space:pre-wrap; word-break:break-word; color:var(--grey-dk); font-size:.82rem; margin-top:4px; }
.tl-main details summary { cursor:pointer; color:var(--grey-mid); font-size:.74rem; margin-top:3px; }
.tl-next { margin-top:4px; font-size:.8rem; color:#2E6B3E; }
.tl-refs { margin-top:4px; display:flex; flex-wrap:wrap; gap:6px 10px; font-size:.74rem; }
.tl-refs a { color:var(--blue, #1F5FA8); }
.tl-actions { flex:0 0 auto; display:flex; gap:2px; align-items:flex-start; }
.tl-actions button { background:none; border:none; cursor:pointer; opacity:.5; font-size:.9rem; padding:2px 4px; }
.tl-actions button:hover { opacity:1; }
@media (max-width:640px) { .tl-item { flex-wrap:wrap; } .tl-when { flex-basis:100%; } }
</style>

<a id="timeline"></a>
<div class="section-label" style="margin-top:28px">🕓 Timeline</div>
<div class="tl-wrap">

  <div class="tl-summary">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px">
      <div style="font-size:.72rem;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:var(--red-dk)">Where we are</div>
      <button type="button" class="btn btn-outline btn-sm" onclick="tlToggle('tl-summary-form')"><?= $tlSummary ? 'Edit' : '+ Write summary' ?></button>
    </div>
    <?php if ($tlSummary): ?>
      <div class="tl-summary-text" style="margin-top:6px"><?= h($tlSummary['summary']) ?></div>
      <?php if ($tlSummary['next_step']): ?><div class="tl-next">➜ Next step: <?= h($tlSummary['next_step']) ?></div><?php endif; ?>
      <div class="tl-summary-meta">
        <?php if ($tlSummary['waiting_on']): ?><span>Waiting on <strong><?= h($tlSummary['waiting_on']) ?></strong></span><?php endif; ?>
        <span>Updated <?= date('d M Y H:i', strtotime($tlSummary['updated_at'])) ?> by <?= h($tlSummary['updated_by'] ?: '—') ?></span>
        <?php if ($tlSummary['session_url']): ?><a href="<?= h($tlSummary['session_url']) ?>" target="_blank" rel="noopener">Open chat ↗</a><?php endif; ?>
      </div>
    <?php else: ?>
      <p class="tl-empty" style="margin:6px 0 0">No summary yet. Write the state of play and the next step, so anyone (or Claude) can pick it up.</p>
    <?php endif; ?>
    <form method="post" class="tl-form" id="tl-summary-form">
      <input type="hidden" name="action_tl" value="summary">
      <?php if ($tlShowHidden): ?><input type="hidden" name="tl_hidden" value="1"><?php endif; ?>
      <label for="tl-sum">Summary (max <?= TL_SUMMARY_MAX ?> characters)</label>
      <textarea id="tl-sum" name="summary" rows="5" maxlength="<?= TL_SUMMARY_MAX ?>" required><?= h($tlSummary['summary'] ?? '') ?></textarea>
      <div class="tl-row" style="margin-top:8px">
        <div><label for="tl-sum-next">Next step</label><input type="text" id="tl-sum-next" name="next_step" maxlength="500" value="<?= h($tlSummary['next_step'] ?? '') ?>"></div>
        <div style="flex:0 0 160px;min-width:140px"><label for="tl-sum-wait">Waiting on</label>
          <select id="tl-sum-wait" name="waiting_on">
            <option value="">—</option>
            <?php foreach (TL_WAITING_ON as $w): ?><option value="<?= h($w) ?>" <?= ($tlSummary['waiting_on'] ?? '') === $w ? 'selected' : '' ?>><?= h(ucfirst($w)) ?></option><?php endforeach; ?>
          </select></div>
      </div>
      <input type="hidden" name="session_url" value="<?= h($tlSummary['session_url'] ?? '') ?>">
      <div style="display:flex;gap:6px">
        <button type="submit" class="btn btn-red btn-sm">Save summary</button>
        <button type="button" class="btn btn-outline btn-sm" onclick="tlToggle('tl-summary-form')">Cancel</button>
      </div>
      <p class="tl-empty" style="margin:6px 0 0;font-size:.72rem">The previous summary is kept in the timeline. Never write passport numbers here.</p>
    </form>
  </div>

  <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
    <button type="button" class="btn btn-outline btn-sm" onclick="tlOpenAdd('note')">+ Quick note</button>
    <button type="button" class="btn btn-outline btn-sm" onclick="tlOpenAdd('')">+ Add event</button>
    <?php if ($tlIsAdmin): ?>
    <a class="btn btn-outline btn-sm" style="margin-left:auto" href="request_view.php?id=<?= (int)$id ?><?= $tlShowHidden ? '' : '&tl_hidden=1' ?>#timeline"><?= $tlShowHidden ? 'Hide hidden' : 'Show hidden' ?></a>
    <?php endif; ?>
  </div>
  <form method="post" class="tl-form" id="tl-add-form" style="background:#fff;border:1px solid var(--grey-lt);border-radius:8px;padding:12px 14px">
    <input type="hidden" name="action_tl" value="add">
    <?php if ($tlShowHidden): ?><input type="hidden" name="tl_hidden" value="1"><?php endif; ?>
    <div class="tl-row">
      <div style="flex:0 0 190px"><label for="tl-type">Type</label>
        <select id="tl-type" name="tl_type">
          <?php foreach (TL_TYPES as $k => $t): if (in_array($k, ['status_change', 'folder_relinked'], true)) continue; ?>
          <option value="<?= h($k) ?>"><?= h($t[0]) ?></option>
          <?php endforeach; ?>
        </select></div>
      <div style="flex:0 0 200px"><label for="tl-at">When</label><input type="datetime-local" id="tl-at" name="tl_at" value="<?= date('Y-m-d\TH:i') ?>"></div>
      <div><label for="tl-title">Title</label><input type="text" id="tl-title" name="tl_title" maxlength="200" required placeholder="One line, e.g. Client asks for a 2nd quote with Zanzibar"></div>
    </div>
    <label for="tl-body">Details</label>
    <textarea id="tl-body" name="tl_body" rows="3"></textarea>
    <div class="tl-row" style="margin-top:8px">
      <div><label for="tl-next">Next step</label><input type="text" id="tl-next" name="tl_next" maxlength="500"></div>
    </div>
    <div style="display:flex;gap:6px">
      <button type="submit" class="btn btn-red btn-sm">Add to timeline</button>
      <button type="button" class="btn btn-outline btn-sm" onclick="tlToggle('tl-add-form')">Cancel</button>
    </div>
  </form>

  <?php
    $tlTypesUsed = [];
    foreach ($tlEvents as $e) $tlTypesUsed[$e['event_type']] = true;
  ?>
  <?php if (count($tlTypesUsed) > 1): ?>
  <div class="tl-chips" id="tl-chips">
    <button type="button" class="tl-chip on" data-type="">All</button>
    <?php foreach (TL_TYPES as $k => $t): if (empty($tlTypesUsed[$k])) continue; ?>
    <button type="button" class="tl-chip" data-type="<?= h($k) ?>"><?= h($t[0]) ?></button>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if (!$tlEvents): ?>
    <p class="tl-empty" style="margin-top:10px">No events yet.</p>
  <?php else: ?>
  <div class="tl-list" id="tl-list" style="margin-top:<?= count($tlTypesUsed) > 1 ? '0' : '10px' ?>">
    <?php foreach ($tlEvents as $e):
      $tt = TL_TYPES[$e['event_type']] ?? TL_TYPES['note'];
      $isLegacy = !is_int($e['id']);
      $refs = $e['refs'] ?: [];
      $body = (string)($e['body'] ?? '');
      $long = $body !== '' && (strlen($body) > 280 || substr_count($body, "\n") > 3);
    ?>
    <div class="tl-item<?= $e['pinned'] ? ' tl-pinned' : '' ?><?= $e['hidden'] ? ' tl-hidden' : '' ?>" data-type="<?= h($e['event_type']) ?>">
      <div class="tl-when"><?= date('d M Y', strtotime($e['event_at'])) ?><br><?= date('H:i', strtotime($e['event_at'])) ?></div>
      <div class="tl-main">
        <div>
          <span class="tl-badge" style="background:<?= $tt[1] ?>;color:<?= $tt[2] ?>;border-color:<?= $tt[3] ?>"><?= h($tt[0]) ?></span>
          <?php if ($e['pinned']): ?><span title="Pinned">📌</span><?php endif; ?>
          <span class="tl-title"><?= h($e['title']) ?></span>
        </div>
        <div class="tl-by">
          <?= h($e['author'] ?: '—') ?><?= $e['author_type'] === 'system' && $e['triggered_by'] ? ' · by ' . h($e['triggered_by']) : '' ?>
          <?= $isLegacy ? ' · from Notes' : '' ?><?= $e['hidden'] ? ' · hidden' : '' ?>
        </div>
        <?php if ($body !== ''): ?>
          <?php if ($long): ?>
          <details><summary>Details</summary><div class="tl-body"><?= h($body) ?></div></details>
          <?php else: ?>
          <div class="tl-body"><?= h($body) ?></div>
          <?php endif; ?>
        <?php endif; ?>
        <?php if ($e['next_step']): ?><div class="tl-next">➜ <?= h($e['next_step']) ?></div><?php endif; ?>
        <?php
          $links = [];
          if (!empty($refs['program_id']))   $links[] = '<a href="../iti/program_doc.php?id=' . (int)$refs['program_id'] . '" target="_blank">Program #' . (int)$refs['program_id'] . '</a>';
          if (!empty($refs['invoice_id']))   $links[] = '<a href="../invoices/invoice_view.php?id=' . (int)$refs['invoice_id'] . '">' . h($refs['invoice_number'] ?? ('Invoice #' . (int)$refs['invoice_id'])) . '</a>';
          elseif (!empty($refs['invoice_number'])) $links[] = '<span>' . h($refs['invoice_number']) . '</span>';
          if (!empty($refs['calc_file']))    $links[] = '<span>📊 ' . h($refs['calc_file']) . '</span>';
          if (isset($refs['price_total']) && $refs['price_total'] !== '') $links[] = '<span>' . h(($refs['currency'] ?? 'USD') . ' ' . number_format((float)$refs['price_total'], 0)) . '</span>';
          if (!empty($refs['dropbox_path']) && is_string($refs['dropbox_path']) && $refs['dropbox_path'][0] === '/')
                                             $links[] = '<a href="' . h(bo_url_from_path($refs['dropbox_path'])) . '" target="_blank" rel="noopener">Dropbox ↗</a>';
          if (!empty($e['session_url']))     $links[] = '<a href="' . h($e['session_url']) . '" target="_blank" rel="noopener">Open chat ↗</a>';
        ?>
        <?php if ($links): ?><div class="tl-refs"><?= implode('', $links) ?></div><?php endif; ?>
      </div>
      <?php if (!$isLegacy): ?>
      <div class="tl-actions">
        <form method="post" style="display:inline">
          <input type="hidden" name="action_tl" value="pin"><input type="hidden" name="event_id" value="<?= (int)$e['id'] ?>">
          <?php if ($tlShowHidden): ?><input type="hidden" name="tl_hidden" value="1"><?php endif; ?>
          <button type="submit" title="<?= $e['pinned'] ? 'Unpin' : 'Pin on top' ?>">📌</button>
        </form>
        <?php if ($tlIsAdmin): ?>
        <form method="post" style="display:inline" <?= $e['hidden'] ? '' : 'onsubmit="return confirm(\'Hide this event? Admins can show it again.\')"' ?>>
          <input type="hidden" name="action_tl" value="hide"><input type="hidden" name="event_id" value="<?= (int)$e['id'] ?>">
          <?php if ($tlShowHidden): ?><input type="hidden" name="tl_hidden" value="1"><?php endif; ?>
          <button type="submit" title="<?= $e['hidden'] ? 'Show again' : 'Hide' ?>"><?= $e['hidden'] ? '👁' : '🙈' ?></button>
        </form>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>
<script>
function tlToggle(id) {
  var f = document.getElementById(id);
  f.style.display = f.style.display === 'block' ? 'none' : 'block';
  if (f.style.display === 'block') { var t = f.querySelector('textarea, input[type=text]'); if (t) t.focus(); }
}
function tlOpenAdd(type) {
  var f = document.getElementById('tl-add-form');
  f.style.display = 'block';
  if (type) document.getElementById('tl-type').value = type;
  document.getElementById('tl-title').focus();
}
(function () {
  var chips = document.getElementById('tl-chips');
  if (!chips) return;
  chips.addEventListener('click', function (ev) {
    var b = ev.target.closest('.tl-chip');
    if (!b) return;
    var type = b.getAttribute('data-type');
    chips.querySelectorAll('.tl-chip').forEach(function (c) { c.classList.toggle('on', c === b); });
    document.querySelectorAll('#tl-list .tl-item').forEach(function (it) {
      it.style.display = (!type || it.getAttribute('data-type') === type) ? '' : 'none';
    });
  });
})();
</script>

<a id="notes"></a>
<div class="section-label" style="margin-top:28px">📝 Notes</div>
<div class="notes-thread">
  <?php if (empty($notes)): ?>
  <p style="color:var(--grey-mid);font-size:.83rem;padding:8px 0">No notes yet.</p>
  <?php else: ?>
  <?php
    $cuIsAdmin = in_array($cu['role_name'] ?? '', ['admin','manager']);
  ?>
  <?php foreach ($notes as $n):
    $initials = implode('', array_map(fn($w)=>strtoupper($w[0]),
                array_filter(explode(' ', $n['author'] ?? 'U'))));
    $initials = substr($initials, 0, 2);
    $canEdit  = $cuIsAdmin || ((int)$n['user_id'] === (int)$cu['id']);
  ?>
  <div class="note-item" id="note-<?= $n['id'] ?>">
    <div class="note-avatar"><?= h($initials) ?></div>
    <div class="note-body">
      <div class="note-meta">
        <strong><?= h($n['author'] ?? 'Unknown') ?></strong>
        &nbsp;·&nbsp; <?= date('d M Y H:i', strtotime($n['created_at'])) ?>
        <?php if ($canEdit): ?>
        <span class="note-actions">
          <button type="button" class="note-btn-edit" onclick="noteEdit(<?= $n['id'] ?>)"
                  title="Edit">✏️</button>
          <form method="post" style="display:inline"
                onsubmit="return confirm('Delete this note?')">
            <input type="hidden" name="action_note" value="delete">
            <input type="hidden" name="note_id"    value="<?= $n['id'] ?>">
            <button type="submit" class="note-btn-del" title="Delete">🗑</button>
          </form>
        </span>
        <?php endif; ?>
      </div>
      <!-- Read view -->
      <div class="note-text" id="note-text-<?= $n['id'] ?>"><?= h($n['note']) ?></div>
      <!-- Edit view (hidden) -->
      <?php if ($canEdit): ?>
      <form method="post" class="note-edit-form" id="note-edit-<?= $n['id'] ?>" style="display:none">
        <input type="hidden" name="action_note" value="edit">
        <input type="hidden" name="note_id"    value="<?= $n['id'] ?>">
        <textarea name="note_text" rows="3"><?= h($n['note']) ?></textarea>
        <div style="display:flex;gap:6px;margin-top:5px">
          <button type="submit" class="btn btn-outline btn-sm">Save</button>
          <button type="button" class="btn btn-sm" onclick="noteCancel(<?= $n['id'] ?>)"
                  style="background:#fff;border:1.5px solid var(--grey-lt);color:var(--grey-dk)">Cancel</button>
        </div>
      </form>
      <?php endif; ?>
    </div>
  </div>
  <?php endforeach; ?>
  <?php endif; ?>
</div>
<form method="post" class="note-add-form">
  <textarea name="note_text" placeholder="Add a note…" rows="2"></textarea>
  <input type="hidden" name="action_note" value="add">
  <button type="submit" class="btn btn-outline" style="white-space:nowrap;padding:8px 16px">
    + Add note
  </button>
</form>

<!-- ════════════════════════════════════════════════════════════════════════ -->
<!-- TO-DOS -->
<!-- ════════════════════════════════════════════════════════════════════════ -->
<style>
.todo-edit-btn {
  background:none; border:none; cursor:pointer; font-size:1rem;
  opacity:.55; transition:opacity .15s; padding:2px 4px; color:var(--grey-mid);
}
.todo-edit-btn:hover { opacity:1; }
.todo-inline-edit {
  display:none; flex-wrap:wrap; gap:6px; align-items:center;
  padding:10px 12px; background:#f9f9f9;
  border:1.5px solid var(--blue); border-radius:8px; margin-bottom:6px;
}
.todo-inline-edit input, .todo-inline-edit textarea {
  padding:6px 9px; border:1.5px solid var(--grey-lt); border-radius:6px;
  font-size:.82rem; font-family:inherit; background:#fff;
}
.todo-inline-edit input:focus, .todo-inline-edit textarea:focus { outline:none; border-color:var(--blue); }
.todo-inline-edit .tf-title { flex:2; min-width:160px; resize:vertical; min-height:52px; align-self:stretch; }
.todo-inline-edit .tf-due-wrap { display:flex; gap:4px; width:200px; align-items:center; }
.todo-inline-edit .tf-due-wrap input[type=date] { flex:1.6; min-width:0; }
.todo-inline-edit .tf-due-wrap select.tf-hour,
.todo-inline-edit .tf-due-wrap select.tf-min  { flex:1; min-width:0; }
.todo-inline-edit .tf-due-wrap .tf-sep { color:var(--grey-mid); font-weight:700; line-height:1; }
.todo-inline-edit .tf-email { flex:1; min-width:140px; }

/* Rich-text To-Do additions */
.todo-main { flex:1; display:flex; flex-direction:column; gap:3px; min-width:0; }
.todo-body { font-size:.8rem; color:var(--grey-dk); font-weight:400; line-height:1.4; }
.todo-body p { margin:0 0 4px; }
.todo-body ul, .todo-body ol { margin:2px 0 4px 18px; padding:0; }
.todo-item.done-item .todo-body { text-decoration:line-through; }

.tf-subject {
  padding:7px 10px; border:1.5px solid var(--grey-lt); border-radius:6px;
  font-size:.84rem; font-weight:600; font-family:inherit; background:#fff;
}
.tf-subject:focus { outline:none; border-color:var(--blue); }

.todo-add-form-v2 {
  display:flex; flex-direction:column; gap:8px; align-items:stretch;
}
.todo-add-form-v2 .tf-bottom {
  display:flex; gap:8px; align-items:center; flex-wrap:wrap;
}
.todo-add-form-v2 .tf-email { flex:1; min-width:160px; }
.todo-quill { background:#fff; border-radius:6px; }
.todo-quill .ql-container { min-height:210px; font-size:.84rem; font-family:inherit; }
.todo-quill .ql-editor { min-height:210px; }
.todo-inline-edit { flex-direction:column; align-items:stretch; }
.todo-inline-edit .tf-subject { width:100%; }
.todo-inline-edit .tf-due-wrap { width:100%; }
.todo-inline-edit > .btn { align-self:flex-start; }
</style>

<a id="todos"></a>
<div class="section-label" style="margin-top:32px">✅ To-Dos & Reminders</div>
<div class="todos-list">
  <?php if (empty($todos)): ?>
  <p style="color:var(--grey-mid);font-size:.83rem;padding:8px 0">No to-dos yet.</p>
  <?php else: ?>
  <?php foreach ($todos as $t):
    $overdue  = !$t['done'] && strtotime($t['due_at']) < time();
    $cls      = $t['done'] ? 'done-item' : ($overdue ? 'overdue' : '');
    $dueFmt   = date('Y-m-d\TH:i', strtotime($t['due_at']));
  ?>

  <!-- Inline edit form (hidden until ✏️ clicked) -->
  <form method="post" class="todo-inline-edit" id="todo-edit-<?= $t['id'] ?>">
    <input type="hidden" name="action_todo" value="edit">
    <input type="hidden" name="todo_id"    value="<?= $t['id'] ?>">
    <input class="tf-subject" type="text" name="todo_title" placeholder="Subject…" value="<?= h($t['title']) ?>" required>
    <div class="todo-quill" data-target="edit_body_<?= $t['id'] ?>"
         data-initial="<?= h($t['body_html'] ?? '') ?>"></div>
    <textarea name="todo_body" id="edit_body_<?= $t['id'] ?>" style="display:none"><?= h($t['body_html'] ?? '') ?></textarea>
    <input type="hidden" name="todo_due" value="<?= $dueFmt ?>">
    <div class="tf-due-wrap">
      <input type="date" class="tf-due-date" value="<?= substr($dueFmt,0,10) ?>" required>
      <select class="tf-hour"><?php
        $eh = (int)substr($dueFmt,11,2);
        for($i=0;$i<24;$i++) printf('<option value="%02d"%s>%02d</option>',$i,$i===$eh?' selected':'',$i);
      ?></select>
      <span class="tf-sep">:</span>
      <select class="tf-min"><?php
        $em = (int)substr($dueFmt,14,2); $em = in_array($em,[0,15,30,45])?$em:0;
        foreach([0,15,30,45] as $m) printf('<option value="%02d"%s>%02d</option>',$m,$m===$em?' selected':'',$m);
      ?></select>
    </div>
    <input class="tf-email" type="text" name="todo_email"
           value="<?= h($t['email_to'] ?? '') ?>" placeholder="email1, email2, …">
    <button type="submit" class="btn btn-outline btn-sm">Save</button>
    <button type="button" class="btn btn-sm"
            onclick="todoCancel(<?= $t['id'] ?>)"
            style="background:#fff;border:1.5px solid var(--grey-lt);color:var(--grey-dk)">Cancel</button>
  </form>

  <!-- Normal row -->
  <div class="todo-item <?= $cls ?>" id="todo-row-<?= $t['id'] ?>">
    <!-- Toggle done -->
    <form method="post" style="display:contents">
      <input type="hidden" name="action_todo" value="done">
      <input type="hidden" name="todo_id" value="<?= $t['id'] ?>">
      <input type="checkbox" class="todo-check" onchange="this.form.submit()" <?= $t['done']?'checked':'' ?>>
    </form>
    <div class="todo-main">
      <span class="todo-title"><?= h($t['title']) ?></span>
      <?php if (!empty($t['body_html'])): ?>
      <div class="todo-body"><?= $t['body_html'] ?></div>
      <?php endif; ?>
    </div>
    <span class="todo-due">
      <?= $overdue ? '⚠ ' : '' ?><?= date('d M Y H:i', strtotime($t['due_at'])) ?>
    </span>
    <?php if ($t['email_to']): ?>
    <span class="todo-email">✉ <?= h($t['email_to']) ?></span>
    <?php endif; ?>
    <!-- Edit -->
    <button type="button" class="todo-edit-btn" title="Edit" onclick="todoEdit(<?= $t['id'] ?>)">✏️</button>
    <!-- Delete -->
    <form method="post" style="display:contents"
          onsubmit="return confirm('Delete this to-do?')">
      <input type="hidden" name="action_todo" value="delete">
      <input type="hidden" name="todo_id" value="<?= $t['id'] ?>">
      <button type="submit" class="todo-del" title="Delete">✕</button>
    </form>
  </div>
  <?php endforeach; ?>
  <?php endif; ?>
</div>

<!-- Add To-Do form -->
<form method="post" class="todo-add-form todo-add-form-v2">
  <input type="hidden" name="action_todo" value="add">
  <input class="tf-subject" type="text" name="todo_title" placeholder="Subject…" required>
  <div class="todo-quill" data-target="add_body"></div>
  <textarea name="todo_body" id="add_body" style="display:none"></textarea>
  <div class="tf-bottom">
    <input type="hidden" name="todo_due" value="">
    <div class="tf-due-wrap">
      <input type="date" class="tf-due-date" value="<?= date('Y-m-d', strtotime('+1 day')) ?>" required>
      <select class="tf-hour"><?php
        for($i=0;$i<24;$i++) printf('<option value="%02d"%s>%02d</option>',$i,$i===9?' selected':'',$i);
      ?></select>
      <span class="tf-sep">:</span>
      <select class="tf-min"><?php
        foreach([0,15,30,45] as $m) printf('<option value="%02d"%s>%02d</option>',$m,$m===0?' selected':'',$m);
      ?></select>
    </div>
    <input class="tf-email" type="text" name="todo_email"
           placeholder="email1, email2, …"
           value="<?= h($cuEmail) ?>"
           title="One or more addresses separated by commas">
    <button type="submit" class="btn btn-outline" style="white-space:nowrap;padding:7px 16px">
      + Add to-do
    </button>
  </div>
</form>
<p style="font-size:.7rem;color:var(--grey-mid);margin-top:6px;max-width:860px">
  💡 A reminder email is sent to the address above when the deadline is reached (checked every 15 min).
  Leave blank to skip the email.
</p>

<script src="https://cdnjs.cloudflare.com/ajax/libs/quill/1.3.7/quill.min.js"></script>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/quill/1.3.7/quill.snow.css">
<script>
var todoQuills = {}; // target textarea id -> Quill instance

function todoInitQuill(container) {
  if (!container || container.dataset.qInit === '1') return;
  var targetId = container.dataset.target;
  var q = new Quill(container, {
    theme: 'snow',
    placeholder: 'Message…',
    modules: { toolbar: [
      ['bold','italic','underline'],
      [{'list':'ordered'},{'list':'bullet'}],
      ['link','clean'],
      [{'color':[]},{'background':[]}],
      [{'align':[]}]
    ]}
  });
  var initial = container.dataset.initial || document.getElementById(targetId).value;
  if (initial) q.clipboard.dangerouslyPasteHTML(0, initial);
  q.on('text-change', function() {
    document.getElementById(targetId).value = q.root.innerHTML;
  });
  todoQuills[targetId] = q;
  container.dataset.qInit = '1';
}

// Init the Add-form editor immediately
document.addEventListener('DOMContentLoaded', function() {
  var addBox = document.querySelector('.todo-add-form-v2 .todo-quill');
  if (addBox) todoInitQuill(addBox);
});

function todoEdit(id) {
  document.getElementById('todo-row-'  + id).style.display = 'none';
  const form = document.getElementById('todo-edit-' + id);
  form.style.display = 'flex';
  // Lazy-init this row's editor on first open
  var box = form.querySelector('.todo-quill');
  todoInitQuill(box);
  form.querySelector('.tf-subject').focus();
}
function todoCancel(id) {
  document.getElementById('todo-edit-' + id).style.display = 'none';
  document.getElementById('todo-row-'  + id).style.display = 'flex';
}

// Before submit: combine date/time into todo_due AND sync the Quill body
document.querySelectorAll('.todo-add-form, .todo-inline-edit').forEach(function(form) {
  form.addEventListener('submit', function() {
    var d = form.querySelector('.tf-due-date');
    var h = form.querySelector('.tf-hour');
    var m = form.querySelector('.tf-min');
    var hidden = form.querySelector('[name="todo_due"]');
    if (d && h && m && hidden) hidden.value = d.value + ' ' + h.value + ':' + m.value;
    var box = form.querySelector('.todo-quill');
    if (box) {
      var q = todoQuills[box.dataset.target];
      if (q) document.getElementById(box.dataset.target).value = q.root.innerHTML;
    }
  });
});
</script>

<?php
$rv_stmt = $db->prepare("SELECT agent_id FROM users WHERE id=?");
$rv_stmt->execute([$cu['id']]);
$rv_my_agent_id = (int)($rv_stmt->fetchColumn() ?: 0);
$stmt = $db->prepare("SELECT id, name, category FROM email_templates WHERE active=1 AND (visibility='public' OR (visibility='private' AND agent_id=?)) ORDER BY visibility ASC, sort_order ASC, name ASC");
$stmt->execute([$rv_my_agent_id]);
$templates = $stmt->fetchAll(PDO::FETCH_ASSOC);
$send_ajax_url = 'request_view.php?id=' . $r['id'];
include 'includes/send_modal.php';
?>

<?php if ($canEdit): ?>
<!-- ── Lost-reason modal ─────────────────────────────────────────────────── -->
<div id="lost-modal" style="display:none;position:fixed;inset:0;z-index:9998;
     background:rgba(0,0,0,.45);align-items:center;justify-content:center;">
  <div style="background:#fff;border-radius:10px;max-width:420px;width:calc(100% - 40px);
       padding:22px 24px;box-shadow:0 12px 40px rgba(0,0,0,.25);">
    <h3 id="lost-title" style="margin:0 0 4px;font-family:'Merriweather',serif;font-size:1.05rem;color:var(--red-dk);">
      Mark as Lost
    </h3>
    <p style="margin:0 0 14px;font-size:.82rem;color:var(--grey-mid);">
      Why was this request lost?
    </p>
    <div id="lost-reason-list" style="display:flex;flex-direction:column;gap:8px;margin-bottom:14px;">
      <?php foreach (bs_lost_reasons_offered() + (($r['lost_reason'] ?? '') === 'agent_request' ? ['agent_request' => $LOST_REASONS['agent_request']] : []) as $slug => $label): ?>
      <label style="display:flex;align-items:center;gap:9px;font-size:.86rem;color:var(--grey-dk);cursor:pointer;">
        <input type="radio" name="lost_reason_choice" value="<?= h($slug) ?>">
        <?= h($label) ?>
      </label>
      <?php endforeach; ?>
    </div>
    <p style="margin:-6px 0 12px;font-size:.76rem;color:var(--grey-mid);">
      Will the agency come back when the client decides? Use <strong><?= h(PK_LABEL) ?></strong> instead of Lost.
    </p>
    <label style="display:block;font-size:.78rem;color:var(--grey-mid);margin-bottom:5px;">
      Note (optional)
    </label>
    <textarea id="lost-note-input" rows="3"
      style="width:100%;box-sizing:border-box;font-size:.85rem;padding:8px 10px;
             border:1.5px solid var(--grey-lt);border-radius:6px;resize:vertical;"
      placeholder="Add any detail…"></textarea>
    <div id="lost-error" style="display:none;color:var(--red-dk);font-size:.78rem;margin-top:8px;">
      Please choose a reason.
    </div>
    <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:18px;">
      <button type="button" class="btn btn-outline" style="font-size:.82rem;"
              onclick="cancelLost()">Cancel</button>
      <button type="button" class="btn" style="font-size:.82rem;background:var(--red);color:#fff;"
              onclick="confirmLost()" id="lost-confirm-btn">Confirm Lost</button>
    </div>
  </div>
</div>
<script>
function openLostModal(reason, note, isChange) {
  document.getElementById('lost-error').style.display = 'none';
  document.querySelectorAll('input[name="lost_reason_choice"]').forEach(r => r.checked = (r.value === reason));
  document.getElementById('lost-note-input').value = note || '';
  document.getElementById('lost-title').textContent       = isChange ? 'Change Lost reason' : 'Mark as Lost';
  document.getElementById('lost-confirm-btn').textContent = isChange ? 'Save reason' : 'Confirm Lost';
  document.getElementById('lost-modal').style.display = 'flex';
}
// Request already Lost: same modal, prefilled; submits Lost again with the new reason / note.
function changeLostReason(reason, note) {
  document.getElementById('quick-status').value = 'Lost';
  openLostModal(reason, note, true);
}
function onStatusChange(sel) {
  if (sel.value === 'Lost') {
    openLostModal('', '', false);
  } else {
    sel.form.submit();
  }
}
function cancelLost() {
  const sel = document.getElementById('quick-status');
  sel.value = sel.dataset.prev;          // restore previous status
  document.getElementById('lost-modal').style.display = 'none';
}
function confirmLost() {
  const chosen = document.querySelector('input[name="lost_reason_choice"]:checked');
  if (!chosen) { document.getElementById('lost-error').style.display = 'block'; return; }
  document.getElementById('lost-reason-field').value = chosen.value;
  document.getElementById('lost-note-field').value   = document.getElementById('lost-note-input').value;
  document.getElementById('status-form').submit();
}
// Close on backdrop click = cancel, but only when BOTH press and release
// land on the overlay itself. Otherwise a text selection started inside the
// note textarea and released over the backdrop would close the modal and
// discard what was typed.
(function () {
  var modal = document.getElementById('lost-modal');
  var pressedOnBackdrop = false;
  modal.addEventListener('mousedown', function (e) { pressedOnBackdrop = (e.target === this); });
  modal.addEventListener('mouseup', function (e) {
    if (pressedOnBackdrop && e.target === this) cancelLost();
    pressedOnBackdrop = false;
  });
})();
</script>
<?php endif; ?>

<?php include 'includes/footer.php'; ?>

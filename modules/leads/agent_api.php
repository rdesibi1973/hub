<?php
/**
 * agent_api.php — JSON API for Claude (Cowork / Claude Code / scheduled tasks) to
 * run the booking workflow without driving the web UI. Public entry point:
 * /api/agent/index.php?action=<name>  (which chdir()s here and includes this file).
 * Spec + examples: docs/AGENT_API.md.
 *
 * Auth: header X-Agent-Key = AGENT_API_KEY (includes/config.php, never in the repo).
 * The key acts as the Hub user AGENT_API_USER (username; default 'claude_agent').
 * HTTPS only, 60 requests/min, every call written to agent_audit_log.
 * Outbound / folder-moving actions (confirm_booking, send_booking_email) are
 * dry-runs unless the body carries "confirm": true.
 *
 * All logic lives in includes/booking_service.php (invoices:
 * ../invoices/includes/invoice_service.php; back office: includes/payments_service.php,
 * includes/ck_lib.php, ../operations/includes/ops_service.php), shared with the Hub pages.
 */
ob_start();
require_once __DIR__ . '/../../includes/timezone.php';

// includes/db.php: no connection → {"ok":false,"error":"database unavailable"} + 503, not the HTML text.
define('DB_FAIL_JSON', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/booking_service.php';
require_once __DIR__ . '/includes/agency_service.php';   // create_agency (shared with Agencies → Add)
require_once __DIR__ . '/includes/commission_service.php';   // referrers, commission split, commissions_report
require_once __DIR__ . '/includes/sales_service.php';   // provisional bookings out of the sold: sales_report, find_requests "provisional"
require_once __DIR__ . '/includes/folder_service.php';   // rename_folder (shared with BackOffice "Rename…")
require_once __DIR__ . '/includes/folder_link_service.php';   // dropbox_id: folder_resolve, backfill, orphans, archive_cancelled
require_once __DIR__ . '/includes/group_import_service.php';   // import_group_folder / move_group_folder (shared with import_folder.php)
require_once __DIR__ . '/includes/postpone_lib.php';   // booking_cc_agent_email()
require_once __DIR__ . '/includes/calc_service.php';   // get_rates, fill_calc
require_once __DIR__ . '/../iti/includes/iti_texts.php'; // ITI programme translations
require_once __DIR__ . '/../iti/includes/iti_content_service.php'; // ITI lodges / destinations / photos
// AGENT_API_KEY / AGENT_API_USER live in the root includes/config.php (server-only).
if (!defined('AGENT_API_KEY') && is_file(__DIR__ . '/../../includes/config.php')) {
    require_once __DIR__ . '/../../includes/config.php';
}

const AGENT_RATE_PER_MIN = 60;

$agentStarted = microtime(true);
$agentAction  = (string)($_GET['action'] ?? '');
$agentReqId   = null;       // request_id the call touched (for the audit log)
$agentPayload = [];

/** Emit JSON, write the audit row, stop. */
function agent_out(array $data, int $code = 200): void {
    global $agentAction, $agentReqId, $agentPayload;
    if (ob_get_length()) ob_clean();   // drop any stray warnings/notices
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    echo $json;
    try {
        agent_audit(db(), $agentAction, $agentReqId, $agentPayload, $json, $code);
    } catch (Throwable $e) {
        error_log('agent_api audit failed: ' . $e->getMessage());
    }
    exit;
}

function agent_fail(string $msg, int $code = 400, array $extra = []): void {
    agent_out(array_merge(['ok' => false, 'error' => $msg], $extra), $code);
}

function agent_client_ip(): string {
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

function agent_ensure_schema(PDO $db): void {
    static $done = false;
    if ($done) return;
    $db->exec("CREATE TABLE IF NOT EXISTS agent_audit_log (
        id           INT AUTO_INCREMENT PRIMARY KEY,
        ts           DATETIME NOT NULL,
        action       VARCHAR(40) NOT NULL,
        request_id   INT NULL,
        user_id      INT NULL,
        http_code    SMALLINT NOT NULL DEFAULT 200,
        dry_run      TINYINT(1) NOT NULL DEFAULT 0,
        payload_json MEDIUMTEXT NULL,
        result_json  MEDIUMTEXT NULL,
        ip           VARCHAR(45) NULL,
        KEY idx_ts (ts),
        KEY idx_request (request_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** An agency_contacts row as the API returns it (+ commercial referrer: null = agency default; commission_service.php). */
function agent_agency_contact(array $c): array {
    $out = ['id' => $c['id'] !== null ? (int)$c['id'] : null, 'agency_id' => (int)$c['agency_id'], 'name' => $c['name'], 'role' => $c['role'],
            'email' => $c['email'], 'phone' => $c['phone'], 'primary' => (bool)$c['is_primary'], 'notes' => $c['notes']];
    if (array_key_exists('referrer_split_json', $c)) {
        $s = comm_split_parse($c['referrer_split_json']);
        $out['referrer_split'] = comm_split_out(db(), $s);
        $out['referrer_label'] = comm_split_label(db(), $s);
        $out['referrer_from']  = $c['referrer_from'] ?? null;
        $out['referrer_note']  = $c['referrer_note'] ?? null;
    }
    return $out;
}

/** referrer_split given by the caller: null / "default" = agency default, else comm_split_check() (list or preset key). */
function agent_split_in(PDO $db, $v): ?array {
    if ($v === null || $v === 'default' || $v === '') return null;
    [$split, $err] = comm_split_check($db, $v);
    if ($err) agent_fail($err, 400, ['referrers' => array_values(array_map('comm_referrer_out', comm_referrers($db)))]);
    return $split;
}

function agent_audit(PDO $db, string $action, $reqId, array $payload, string $resultJson, int $code): void {
    global $agentUser;
    // The PCs ask for the AI program queue every minute (22 Dec 2026): an empty answer is not worth a row.
    if ($action === 'ai_program_queued' && $code === 200 && (int)(json_decode($resultJson, true)['queued'] ?? 1) === 0) return;
    agent_ensure_schema($db);
    $dry = in_array($action, ['confirm_booking', 'send_booking_email', 'rollback_booking', 'fill_calc', 'iti_save_texts', 'update_rate', 'replace_flight_rates',
                              'cancel_invoice_payment', 'cancel_invoice', 'restore_invoice', 'update_folder_status', 'import_zoho_invoice', 'create_invoice', 'update_invoice', 'create_credit_note', 'apply_credit_note', 'refund_credit_note', 'cn_migrate_legacy', 'update_credit_note', 'send_invoice_email', 'mail_send', 'mail_move',
                              'iti_lodge_photos', 'iti_destination_photo', 'iti_update_lodge', 'iti_update_destination',
                              'iti_create_personal', 'iti_update_program', 'iti_update_day', 'iti_publish', 'iti_final_from_calc', 'iti_save_alias', 'iti_tag_sample', 'iti_alias_decide', 'iti_delete_draft',
                              'iti_terms_override', 'iti_terms_save', 'iti_create_lodge', 'iti_set_days', 'iti_add_day', 'iti_delete_day', 'iti_update_inclusions', 'iti_update_standard_inclusion',
                              'iti_create_flight_route', 'iti_create_activity', 'iti_create_transfer_route', 'iti_update_transfer_route', 'iti_save_as_sample',
                              'create_request', 'add_flight_rates', 'timeline_update', 'summary_set', 'rename_folder', 'reopen_cancelled',
                              'set_request_status', 'update_request', 'import_group_folder', 'move_group_folder', 'ck_request_check', 'memo_delete', 'create_agency', 'update_agency', 'merge_agency', 'save_agency_contact', 'delete_agency_contact',
                              'followup_scan', 'followup_update', 'followup_upsert', 'staff_mail_save_eml', 'staff_mail_reply', 'drafts_cleanup', 'iti_update_activity', 'sales_response_dismiss', 'sales_response_seller_alerts',
                              'ck_set_owners', 'ck_set_group_closed', 'ck_findings_upsert', 'iti_create_destination', 'iti_import_program', 'iti_supplier_blocklist', 'predeparture_email', 'predeparture_auto_run', 'predeparture_dismiss',
                              'folder_ids_backfill', 'folders_orphans', 'archive_cancelled', 'grp_member_tags', 'gate_run', 'reassign_request', 'notify_request_agent', 'pipeline_move',
                              'set_commission_split', 'commission_backfill', 'iti_confirmed_program', 'iti_confirmed_repair',
                              'commission_set', 'commission_approve', 'commission_fixed_postpone', 'commission_payment_add', 'commission_payment_cancel',
                              'commission_line_add', 'commission_beneficiary_save', 'commission_settings', 'commission_network_backfill', 'commission_seller_backfill',
                              'ai_files', 'ai_program_cloud_cost', 'server_file_to_dropbox', 'server_file_delete'], true) && empty($payload['confirm']);
    // Mail: keep who/what in the log, not message bodies or attachment content.
    if (in_array($action, ['mail_get', 'mail_attachment', 'staff_mail_get', 'staff_mail_attachment', 'iti_document', 'iti_vouchers', 'commissions_report'], true) && $code === 200) {
        $res = json_decode($resultJson, true);
        $m   = $res['message'] ?? $res['attachment'] ?? $res['file'] ?? [];
        $resultJson = json_encode(['ok' => true, 'logged' => 'content omitted', 'uid' => $m['uid'] ?? null,
                                   'mailbox' => $m['mailbox'] ?? null, 'key' => $m['key'] ?? null,
                                   'subject' => $m['subject'] ?? null, 'name' => $m['name'] ?? null,
                                   'saved_to' => $res['saved_to'] ?? null], JSON_UNESCAPED_UNICODE);
    }
    if ($action === 'ai_files') {   // contracts / Calc bytes: name and size only, never the content
        if (isset($payload['content_b64'])) $payload['content_b64'] = '[' . strlen((string)$payload['content_b64']) . ' chars]';
        $res = json_decode($resultJson, true);
        if (is_array($res) && isset($res['file']['content_b64'])) {
            $res['file']['content_b64'] = '[' . strlen((string)$res['file']['content_b64']) . ' chars]';
            $resultJson = json_encode($res, JSON_UNESCAPED_UNICODE);
        }
    }
    if ($action === 'staff_mail_reply' && $code === 200) {   // staff mailboxes: who / what, never the body
        $res = json_decode($resultJson, true);
        if (isset($res['email']['body'])) $res['email']['body'] = '(omitted)';
        $resultJson = json_encode($res, JSON_UNESCAPED_UNICODE);
    }
    if (!empty($payload['uploads']) && is_array($payload['uploads'])) {      // ITI photos sent as files
        foreach ($payload['uploads'] as &$u) {
            if (is_array($u) && isset($u['content_base64'])) $u['content_base64'] = '[' . strlen((string)$u['content_base64']) . ' chars]';
        }
        unset($u);
    }
    if (!empty($payload['attachments']) && is_array($payload['attachments'])) {
        foreach ($payload['attachments'] as &$a) {
            if (is_array($a) && isset($a['content_base64'])) $a['content_base64'] = '[' . strlen((string)$a['content_base64']) . ' chars]';
        }
        unset($a);
    }
    $db->prepare("INSERT INTO agent_audit_log (ts, action, request_id, user_id, http_code, dry_run, payload_json, result_json, ip)
                  VALUES (?,?,?,?,?,?,?,?,?)")
       ->execute([
           date('Y-m-d H:i:s'), substr($action, 0, 40), $reqId ? (int)$reqId : null,
           isset($agentUser['id']) ? (int)$agentUser['id'] : null, $code, $dry ? 1 : 0,
           json_encode($payload, JSON_UNESCAPED_UNICODE), substr($resultJson, 0, 200000), agent_client_ip(),
       ]);
}

// ── Transport + auth ─────────────────────────────────────────────────────────
$isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
if (!$isHttps) agent_fail('HTTPS required', 403);

$expected = defined('AGENT_API_KEY') ? (string)AGENT_API_KEY : '';
$given    = (string)($_SERVER['HTTP_X_AGENT_KEY'] ?? '');
if ($expected === '') agent_fail('AGENT_API_KEY not configured', 500);
if ($given === '' || !hash_equals($expected, $given)) agent_fail('Forbidden', 403);

$db = db();
hub_db_timezone($db);   // NOW() in the shared services = EAT, like date()
agent_ensure_schema($db);

// Rate limit: calls in the last 60 s (every call is audited, so the log is the counter).
$rl = $db->prepare("SELECT COUNT(*) FROM agent_audit_log WHERE ts >= ?");
$rl->execute([date('Y-m-d H:i:s', time() - 60)]);
if ((int)$rl->fetchColumn() >= AGENT_RATE_PER_MIN) agent_fail('Rate limit exceeded (' . AGENT_RATE_PER_MIN . '/min)', 429);

// The Hub user the key acts as.
$agentUsername = defined('AGENT_API_USER') ? (string)AGENT_API_USER : 'claude_agent';
$us = $db->prepare("SELECT u.id, u.username, u.full_name, u.agent_id, u.role_id, r.name AS role_name
                    FROM users u LEFT JOIN roles r ON r.id = u.role_id
                    WHERE u.username = ? AND u.is_active = 1 LIMIT 1");
$us->execute([$agentUsername]);
$agentUser = $us->fetch(PDO::FETCH_ASSOC);
if (!$agentUser) agent_fail('API user "' . $agentUsername . '" not found or inactive — create it in Hub (see docs/AGENT_API.md)', 500);
// System timeline events written during this call record the API user (timeline_service.php).
$GLOBALS['TL_ACTOR'] = ['user_id' => (int)$agentUser['id'], 'source' => 'api'];
// Shared ITI data changed in this call (aliases, lodges, routes…) is logged under the API user: iti_change_log.
require_once __DIR__ . '/../iti/includes/iti_shared_service.php';
iti_sh_set_actor((string)$agentUser['username'], 'agent_api');

// ── Input ────────────────────────────────────────────────────────────────────
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'POST') {
    $raw = (string)file_get_contents('php://input');
    $agentPayload = $raw === '' ? [] : json_decode($raw, true);
    if (!is_array($agentPayload)) agent_fail('Body must be a JSON object');
    // {"b64": "<base64 of the UTF-8 JSON body>"}: same request, but the server firewall
    // (Mod_Security) does not see accents / words that it sometimes blocks.
    if (isset($agentPayload['b64']) && count($agentPayload) === 1) {
        $agentPayload = json_decode((string)base64_decode((string)$agentPayload['b64'], true), true);
        if (!is_array($agentPayload)) agent_fail('b64 must be the base64 of a JSON object');
    }
} else {
    $agentPayload = $_GET;
    unset($agentPayload['action']);
    if (isset($agentPayload['b64'])) {   // ?b64=<base64 of a JSON object of the query parameters>
        $q = json_decode((string)base64_decode(strtr((string)$agentPayload['b64'], '-_', '+/'), true), true);
        if (!is_array($q)) agent_fail('b64 must be the base64 of a JSON object');
        $agentPayload = $q;
    }
}
$in = $agentPayload;

function agent_require_method(string $m): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $m) agent_fail('Use ' . $m . ' for this action', 405);
}

/** ITI programme services (iti_functions.php + Calc → final programme), loaded only for those actions. */
function agent_iti_lib(): void {
    require_once __DIR__ . '/../iti/includes/iti_program_service.php';
    require_once __DIR__ . '/../iti/includes/iti_final.php';
    require_once __DIR__ . '/../iti/includes/iti_import_service.php';   // import from text, new destinations, supplier guard
    require_once __DIR__ . '/dropbox_helper.php';          // Calc read from Dropbox
}

/**
 * Send a generated ITI file (program document, vouchers): base64 in the reply, or with save /
 * request_id / folder_path uploaded to Dropbox (the program's request folder by default; an
 * existing file is kept unless "overwrite": true, another name with save_as).
 */
function agent_iti_file_out(PDO $db, array $in, int $pid, array $f, array $extra = []): void {
    $info = ['program_id' => $pid, 'name' => $f['name'], 'mime' => $f['mime'], 'size' => strlen($f['content'])] + $extra;
    $dir = rtrim(trim((string)($in['folder_path'] ?? '')), '/');
    $rid = (int)($in['request_id'] ?? 0);
    if ($dir === '' && $rid <= 0 && !empty($in['save'])) {
        $p = iti_get_program($pid);
        $rid = (int)($p['lead_request_id'] ?? 0);
        if ($rid <= 0) agent_fail('Program ' . $pid . ' has no linked Hub request — pass request_id or folder_path', 409, ['file' => $info]);
    }
    if ($dir === '' && $rid <= 0) {
        agent_out(['ok' => true, 'file' => $info + ['content_base64' => base64_encode($f['content'])]]);
    }
    if ($rid > 0) agent_request($db, $rid);   // 404 if unknown; sets the audit log's request
    try {
        $res = iti_ps_save_file($db, $pid, $f, ['folder_path' => $dir, 'request_id' => $rid,
                                                'save_as' => $in['save_as'] ?? '', 'overwrite' => !empty($in['overwrite'])]);
    } catch (ItiSaveException $e) {
        agent_fail($e->getMessage(), $e->http, $e->data);
    }
    agent_out(['ok' => true, 'file' => $info, 'saved_to' => $res['path'], 'overwritten' => $res['overwritten']]);
}

/** routes[] {route, origin, destination, airline?, cost, sale?, valid_from, valid_to?, notes?} → flight_routes rows (or 400). */
function agent_flight_rate_rows(array $routes): array {
    $rows = [];
    foreach ($routes as $i => $r) {
        $name = trim((string)($r['route'] ?? ''));
        if ($name === '') agent_fail('routes[' . $i . ']: route is required');
        if (!isset($r['cost']) || !is_numeric($r['cost']) || (float)$r['cost'] < 0) agent_fail('routes[' . $i . ']: cost must be a number ≥ 0');
        if (isset($r['sale']) && $r['sale'] !== null && !is_numeric($r['sale'])) agent_fail('routes[' . $i . ']: sale must be a number');
        $vf = (string)($r['valid_from'] ?? '');
        $vt = isset($r['valid_to']) && $r['valid_to'] !== '' ? (string)$r['valid_to'] : null;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $vf) || ($vt !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $vt))) {
            agent_fail('routes[' . $i . ']: valid_from / valid_to must be YYYY-MM-DD');
        }
        $rows[] = [mb_substr($name, 0, 200), mb_substr(trim((string)($r['origin'] ?? '')), 0, 100) ?: null,
                   mb_substr(trim((string)($r['destination'] ?? '')), 0, 100) ?: null,
                   mb_substr(trim((string)($r['airline'] ?? '')), 0, 100) ?: null,
                   $vf, $vt, round((float)$r['cost'], 2),
                   isset($r['sale']) && $r['sale'] !== null ? round((float)$r['sale'], 2) : null,
                   mb_substr(trim((string)($r['notes'] ?? '')), 0, 200) ?: null];
    }
    return $rows;
}

/** Request row by id or fail 404. */
function agent_request(PDO $db, $id): array {
    global $agentReqId;
    $id = (int)$id;
    if ($id <= 0) agent_fail('request_id is required');
    $agentReqId = $id;
    $st = $db->prepare("SELECT r.*, a.name AS agent_name FROM requests r LEFT JOIN agents a ON a.id = r.agent_id WHERE r.id = ?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) agent_fail('Request ' . $id . ' not found', 404);
    return $r;
}

/** Compact public shape of a request row. */
function agent_request_out(array $r): array {
    return [
        'id'            => (int)$r['id'],
        'customer_name' => $r['customer_name'],
        'agent'         => $r['agent_name'] ?? null,
        'agency'        => function_exists('folder_own_agency') ? folder_own_agency($r) : null,   // GRP member: its subfolder's tag
        'status'        => $r['status'],
        'payment_status'=> $r['payment_status'] ?? null,
        'folder'        => $r['practice_code'],
        'group_folder'  => $r['group_folder'] ?? null,
        'dropbox_path'  => req_folder_path($r),
        'dropbox_id'    => $r['dropbox_id'] ?? null,
        'date_received' => $r['date_received'] ?? null,
        'start_date'    => $r['start_date'] ?? null,
        'destination'   => $r['destination'] ?? null,
        'period'        => $r['period'] ?? null,
        'pax'           => isset($r['pax']) ? $r['pax'] : null,
        'value_usd'     => $r['value_usd'] ?? null,
        // Provisional booking (folder _PROVISIONAL, or status Provisional): not sold (includes/sales_service.php)
        'provisional'   => sales_is_provisional($r),
    ];
}

/**
 * Normalise a date for Confirm Safari: ISO "2027-01-19" → "19JAN" (or "19JAN2027"
 * with $withYear); DDMMM / DDMMMYYYY / NA / '' pass through upper-cased.
 */
function agent_cs_date($v, bool $withYear): string {
    $v = strtoupper(trim((string)$v));
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) {
        $ts = mktime(0, 0, 0, (int)$m[2], (int)$m[3], (int)$m[1]);
        return strtoupper(date($withYear ? 'dMY' : 'dM', $ts));
    }
    return $v;
}

/** Destination label from a label, suffix ("ZNZ", "-ZNZ") or '' (= Tanzania safari). */
function agent_dest_label($v): ?string {
    $v = trim((string)$v);
    $dests = bs_confirm_destinations();
    if ($v === '') return (string)array_keys($dests)[0];
    if (isset($dests[$v])) return $v;
    $suf = '-' . ltrim(strtoupper($v), '-');
    foreach ($dests as $label => $pair) {
        if (strcasecmp($label, $v) === 0 || ($pair[0] !== '' && $pair[0] === $suf)) return $label;
    }
    return null;
}

/** Confirm plan input from the API body. */
function agent_confirm_input(array $in): array {
    $dest = agent_dest_label($in['dest'] ?? '');
    if ($dest === null) {
        agent_fail('Unknown dest — use one of the labels in list_standard_programs.destinations', 400,
                   ['destinations' => array_keys(bs_confirm_destinations())]);
    }
    return [
        'start'   => agent_cs_date($in['start'] ?? '', false),
        'mid'     => agent_cs_date(isset($in['mid'])  && $in['mid']  !== '' ? $in['mid']  : 'NA', false),
        'mid2'    => agent_cs_date(isset($in['mid2']) && $in['mid2'] !== '' ? $in['mid2'] : 'NA', false),
        'end'     => agent_cs_date($in['end'] ?? '', true),
        'dest'    => $dest,
        'grp'     => $in['grp'] ?? 'NONE',
        'reopen_lost' => !empty($in['reopen_lost']),   // a Lost request: reopen it (Lost → Quoted) and confirm
        'grpcode' => $in['grp_code'] ?? '',
        'grpmain' => $in['grp_main'] ?? '',
        'grp_program' => $in['grp_program'] ?? '',   // Duma | Simba | Nyumbu (else folder name, else group Calc)
        'program_id'  => $in['program_id'] ?? 0,     // confirmed itinerary program (else the only final / only program)
    ];
}

/** The active Hub user who owns a request's agent (signature / Reply-To), or 0 (a user who left signs nothing). */
function agent_user_for_agent(PDO $db, $agentId): array {
    if (!$agentId) return ['id' => 0, 'full_name' => ''];
    $st = $db->prepare("SELECT id, full_name FROM users WHERE agent_id = ? AND is_active = 1 ORDER BY id LIMIT 1");
    $st->execute([(int)$agentId]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    return $u ? ['id' => (int)$u['id'], 'full_name' => (string)$u['full_name']] : ['id' => 0, 'full_name' => ''];
}

/**
 * Booking-team email of a request: template (bo_booking_email) + the API edits
 * (bs_booking_email_edit keys + sign_as, sender_name). $action = confirm GRP action
 * (NONE|CREATE|ADD), $folder / $group = practice_code / group_folder after confirm.
 * Signed as the request's agent, or the Hub user in sign_as (name, signature, Reply-To);
 * the recipients stay those of the request's agent. sender_name changes only the name in the closing.
 */
function agent_booking_email(PDO $db, array $r, string $action, string $folder, string $group, array $edit): array {
    $grpMain = '';
    if     ($action === 'ADD')    { $grpMain = $group; }
    elseif ($action === 'CREATE') { $folder  = $group !== '' ? $group : $folder; }
    $agent   = agent_user_for_agent($db, $r['agent_id'] ?? null);
    $sender  = $agent;
    $routing = null;
    $signAs  = trim((string)($edit['sign_as'] ?? ''));
    if ($signAs !== '') {
        $st = $db->prepare("SELECT id, full_name FROM users WHERE username = ? AND is_active = 1 LIMIT 1");
        $st->execute([$signAs]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) agent_fail('sign_as: no active Hub user with username "' . $signAs . '"', 404);
        $sender  = ['id' => (int)$u['id'], 'full_name' => (string)$u['full_name']];
        $routing = $agent['full_name'] ?: (string)($r['agent_name'] ?? '');
    }
    $senderName = trim((string)($edit['sender_name'] ?? '')) ?: ($sender['full_name'] ?: (string)($r['agent_name'] ?? ''));
    $mail = bo_booking_email($folder, booking_cc_agent_email($db, $r['agent_id'] ?? null), $grpMain, $senderName, $routing);
    $from = bs_mail_sender($sender['id']);
    return bs_booking_email_edit($mail, $edit) + ['sender_user_id' => $sender['id'], 'sender_name' => $senderName,
                                                  'reply_to' => $from['reply_to'], 'has_signature' => $from['signature'] !== ''];
}

/** Send a booking email built by agent_booking_email(); logged in the request timeline. */
function agent_booking_email_send(int $reqId, array $email): array {
    $res = bs_send_mail($email['to'], $email['cc'], $email['subject'], $email['body'], $email['sender_user_id']);
    if ($res['success']) {
        timeline_log($reqId, 'mail_sent', 'Booking email: ' . $email['subject'],
                     ['body' => 'To: ' . implode(', ', $email['to']) . ($email['cc'] ? "\nCc: " . implode(', ', $email['cc']) : ''),
                      'refs' => ['mail_box' => 'hub']]);
    }
    return $res;
}

// ── Invoices (logic in modules/invoices/includes/invoice_service.php) ────────
/** Loaded only by the invoice actions. */
function agent_invoice_lib(): void {
    require_once __DIR__ . '/../invoices/includes/invoice_service.php';
}

/** Invoice by invoice_id or invoice_number, or fail 404. Audits its request_id. */
function agent_invoice(PDO $db, array $in): array {
    global $agentReqId;
    agent_invoice_lib();
    $id  = (int)($in['invoice_id'] ?? 0);
    $num = trim((string)($in['invoice_number'] ?? ''));
    if (!$id && $num !== '') {
        $st = $db->prepare("SELECT id FROM invoices WHERE invoice_number = ?");
        $st->execute([$num]);
        $id = (int)($st->fetchColumn() ?: 0);
        if (!$id) agent_fail('Invoice ' . $num . ' not found', 404);
    }
    if ($id <= 0) agent_fail('invoice_id (or invoice_number) is required');
    $inv = inv_get($db, $id);
    if (!$inv) agent_fail('Invoice ' . $id . ' not found', 404);
    if (!empty($inv['request_id'])) $agentReqId = (int)$inv['request_id'];
    return $inv;
}

/**
 * Invoice input from the API body ($in['fields'] or top level) for inv_prepare():
 * issuer "SE" / "SH" shorthand, bill-to filled from agency_id / customer_id (agency → 45-day T&C
 * on a new invoice), dates checked, request_id must exist.
 */
function agent_invoice_input(PDO $db, array $in, bool $isNew): array {
    $src = isset($in['fields']) && is_array($in['fields']) ? $in['fields'] + ['items' => $in['items'] ?? null] : $in;
    $keys = ['issuer', 'currency', 'bill_to_name', 'bill_to_address', 'customer_id', 'request_id', 'issue_date', 'due_date',
             'terms', 'notes', 'terms_conditions', 'follow_up', 'follow_up_note'];
    $out = [];
    foreach ($keys as $k) if (array_key_exists($k, $src)) $out[$k] = is_string($src[$k]) ? trim($src[$k]) : $src[$k];
    if (isset($src['items']) && is_array($src['items'])) $out['items'] = array_values($src['items']);
    if (isset($out['issuer'])) {
        $short = ['SE' => 'Savannah Explorers Ltd', 'SH' => 'Savannah Holidays Ltd'];
        $u = strtoupper((string)$out['issuer']);
        if (isset($short[$u])) $out['issuer'] = $short[$u];
    }
    foreach (['issue_date', 'due_date'] as $k) if (!empty($out[$k])) $out[$k] = agent_iso_date($out[$k], $k);
    if (!empty($out['request_id'])) agent_request($db, $out['request_id']);

    if ((int)($src['agency_id'] ?? 0) > 0) {
        $st = $db->prepare("SELECT id, nome, COALESCE(address,'') AS address FROM agencies WHERE id = ?");
        $st->execute([(int)$src['agency_id']]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if (!$a) agent_fail('Agency ' . (int)$src['agency_id'] . ' not found (see list_agencies)', 404);
        if (empty($out['bill_to_name']))    $out['bill_to_name'] = $a['nome'];
        if (!isset($out['bill_to_address'])) $out['bill_to_address'] = $a['address'];
        if ($isNew && !isset($out['terms_conditions'])) $out['terms_conditions'] = INV_AGENCY_TC;
        $out['customer_id'] = 0;
    } elseif ((int)($out['customer_id'] ?? 0) > 0) {
        $st = $db->prepare("SELECT id, name, CONCAT_WS(', ', NULLIF(address,''), NULLIF(city,''), NULLIF(country,'')) AS addr FROM customers WHERE id = ?");
        $st->execute([(int)$out['customer_id']]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) agent_fail('Customer ' . (int)$out['customer_id'] . ' not found', 404);
        if (empty($out['bill_to_name']))    $out['bill_to_name'] = $c['name'];
        if (!isset($out['bill_to_address'])) $out['bill_to_address'] = (string)$c['addr'];
    }
    return $out;
}

/** Prepared lines → API shape. */
function agent_invoice_items_out(array $items): array {
    $out = [];
    foreach ($items as $it) $out[] = ['description' => $it['description'], 'quantity' => (float)$it['quantity'],
                                      'unit_price' => (float)$it['unit_price'], 'line_total' => (float)$it['line_total']];
    return $out;
}

/** Compact public shape of an invoice row. */
function agent_invoice_out(array $i): array {
    return [
        'id'         => (int)$i['id'],
        'number'     => $i['invoice_number'],
        'issuer'     => $i['issuer'],
        'bill_to'    => $i['bill_to_name'],
        'currency'   => $i['currency'],
        'issue_date' => $i['issue_date'],
        'due_date'   => $i['due_date'] ?? null,
        'total'      => round((float)$i['total'], 2),
        'paid'       => round((float)$i['amount_paid'], 2),
        // balance_due is stored signed (T − C − P + U): < 0 is credit owed to the client, never "due".
        'balance'    => max(0.0, round((float)$i['balance_due'], 2)),
        'credit_to_client' => max(0.0, round(-(float)$i['balance_due'], 2)),
        'status'     => $i['status'],
        'request_id' => !empty($i['request_id']) ? (int)$i['request_id'] : null,
        'follow_up'  => !empty($i['follow_up']),
    ];
}

/** Credit note by credit_note_id or credit_note_number, or fail 404. */
function agent_credit_note(PDO $db, array $in): array {
    agent_invoice_lib();
    $id  = (int)($in['credit_note_id'] ?? 0);
    $num = trim((string)($in['credit_note_number'] ?? ''));
    if (!$id && $num === '') agent_fail('credit_note_id (or credit_note_number) is required');
    $rows = cn_find($db, $id ? ['id' => $id] : ['number' => $num], 1);
    if (!$rows) agent_fail('Credit note ' . ($id ?: $num) . ' not found', 404);
    return $rows[0];
}

/** A credit note row as data: applied, remaining and the invoices it was applied to. */
function agent_credit_note_out(PDO $db, array $c): array {
    $id = (int)$c['id'];
    $appliedTo = []; $refunds = [];
    foreach (cn_allocations($db, $id) as $a) {
        if (!empty($a['cancelled_at'])) continue;
        if (($a['kind'] ?? 'invoice') === 'refund') {
            $refunds[] = ['allocation_id' => (int)$a['id'], 'amount' => (float)$a['amount_cn'], 'date' => $a['alloc_date'],
                          'reference' => $a['reference'] ?? null, 'notes' => $a['notes']];
            continue;
        }
        $appliedTo[] = ['allocation_id' => (int)$a['id'], 'invoice_id' => (int)$a['invoice_id'], 'invoice_number' => $a['invoice_number'],
                        'amount' => (float)$a['amount_cn'], 'amount_invoice' => (float)$a['amount_invoice'], 'currency' => $a['invoice_currency'],
                        'date' => $a['alloc_date'], 'payment_id' => (int)$a['payment_id']];
    }
    return [
        'id' => $id, 'number' => $c['cn_number'], 'date' => $c['issue_date'], 'currency' => $c['currency'],
        // remaining = cn_available: only what the client paid above net_due can be given back (to_give_back),
        // minus what was already applied / refunded.
        'total' => (float)$c['total'], 'applied' => cn_allocated_amount($db, $id),
        'to_give_back' => cn_availability($db, $id)['cap'],
        'remaining' => $c['status'] === 'Cancelled' ? 0.0 : cn_remaining_credit($db, $id),
        'status' => $c['status'], 'reason' => $c['reason'],
        'applied_to' => $appliedTo, 'refunds' => $refunds,
    ];
}

/** The invoice's Dropbox folder as data, or null when no request / folder is linked. */
function agent_invoice_folder(PDO $db, int $invId): ?array {
    $r = inv_linked_request($db, $invId);
    return $r ? agent_request_folder_out($r) : null;
}

/** A request's Dropbox folder as data (same shape as agent_invoice_folder()), or null when the request does not exist. */
function agent_request_folder(PDO $db, int $requestId): ?array {
    $st = $db->prepare("SELECT * FROM requests WHERE id = ?");
    $st->execute([$requestId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? agent_request_folder_out($r) : null;
}

function agent_request_folder_out(array $r): array {
    return [
        'request_id'     => (int)$r['id'],
        'customer_name'  => $r['customer_name'],
        'folder'         => $r['practice_code'],
        'current_tag'    => $r['practice_code'] ? folder_current_tag($r['practice_code']) : '',
        'payment_status' => $r['payment_status'] ?? null,
        'group_folder'   => $r['group_folder'] ?? null,
        'dropbox_path'   => req_folder_path($r),
    ];
}

/**
 * A request's Dropbox folder, or fail 404: the stored path, else its Dropbox folder id (moved / renamed outside the Hub:
 * the link is healed, folder_heal()), else — no id stored yet — searched by folder name. Deleted folder: clear error.
 */
function agent_request_dropbox_dir(string $token, array $r): string {
    $h = folder_heal(db(), $token, $r);
    $f = $h['_folder'];
    if ($f['state'] === 'deleted') agent_fail($f['error'] . ' — pass folder_path', 404);
    $dir = (string)($f['path'] ?? '');
    if ($dir === '') {
        $dir = (string)dropbox_find_folder($token, $r['practice_code']);
        if ($dir === '') agent_fail('Folder ' . $r['practice_code'] . ' not found in Dropbox — pass folder_path', 404);
    }
    return $dir;
}

/** The _folder info of folder_heal() as API data. */
function agent_folder_out(array $f): array {
    return ['state' => $f['state'], 'path' => $f['path'], 'id' => $f['id'], 'relinked_from' => $f['old_path'],
            'warnings' => $f['warnings'], 'error' => $f['error']];
}

// ── Mailboxes info@ / Gmail (logic in includes/mailbox_service.php) ─────────
/**
 * Loaded only by the mail actions: picks the mailbox ($in[$key]: info (default) | gmail)
 * and fails 503 when it isn't configured.
 */
function agent_mail_lib(array $in = [], string $key = 'mailbox'): void {
    require_once __DIR__ . '/../../includes/mailbox_service.php';
    $box = strtolower(trim((string)($in[$key] ?? ''))) ?: 'info';
    if (!in_array($box, MBX_BOXES, true)) agent_fail($key . ' must be info or gmail');
    mbx_use($box);
    if (!mbx_configured()) {
        agent_fail(function_exists('imap_open')
            ? 'Mailbox ' . $box . ' not configured — define ' . mbx_config_hint() . ' in includes/config.php (see docs/AGENT_API.md)'
            : 'PHP imap extension not available on this server', 503);
    }
}

/** Timeline ref of the current mailbox. */
function agent_mail_box_ref(): string {
    return mbx_box() === 'gmail' ? 'gmail' : 'bluehost';
}

/** UIDs from "uid" or "uids" (number, list or "1,2,3"), or fail. */
function agent_mail_uids(array $in): array {
    $v = $in['uids'] ?? ($in['uid'] ?? []);
    $list = is_array($v) ? $v : preg_split('/[\s,]+/', (string)$v);
    $uids = array_values(array_unique(array_filter(array_map('intval', $list), function ($u) { return $u > 0; })));
    if (!$uids) agent_fail('uid (or uids) is required');
    if (count($uids) > 100) agent_fail('At most 100 uids per call');
    return $uids;
}

/**
 * Answer with an attachment (mail_attachment / staff_mail_attachment): base64, or with request_id (booking folder) /
 * folder_path saved to Dropbox instead. Existing file kept unless "overwrite": true. $info = what the answer shows.
 */
function agent_attachment_out(PDO $db, array $in, array $info, string $content): void {
    $dir = rtrim(trim((string)($in['folder_path'] ?? '')), '/');
    if ($dir === '' && (int)($in['request_id'] ?? 0) <= 0) {
        agent_out(['ok' => true, 'attachment' => $info + ['content_base64' => base64_encode($content)]]);
    }
    require_once __DIR__ . '/dropbox_helper.php';
    $token = dropbox_get_access_token();
    if ($dir !== '') {
        if ($dir[0] !== '/') agent_fail('folder_path must be a full Dropbox path starting with /');
        if (!dropbox_path_exists($token, $dir)) agent_fail('folder_path ' . $dir . ' not found in Dropbox', 404);
    } else {
        $r = agent_request($db, $in['request_id']);
        if (!$r['practice_code']) agent_fail('Request ' . $r['id'] . ' has no folder — pass folder_path', 409);
        $dir = agent_request_dropbox_dir($token, $r);
    }
    $name = trim((string)($in['save_as'] ?? '')) ?: $info['name'];
    $name = trim(str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], '_', $name));
    $path = $dir . '/' . $name;
    $overwrite = !empty($in['overwrite']);
    $exists = dropbox_path_exists($token, $path);
    if ($exists && !$overwrite) {
        agent_fail('File already exists: ' . $path, 409, ['path' => $path, 'hint' => 'Use save_as for another name, or "overwrite": true.']);
    }
    try {
        $meta = dropbox_upload_text($token, $path, $content, $overwrite ? 'overwrite' : 'add');
    } catch (RuntimeException $e) {
        agent_fail($e->getMessage(), 502, ['path' => $path]);
    }
    agent_out(['ok' => true, 'attachment' => $info, 'saved_to' => $meta['path_display'] ?? $path, 'overwritten' => $exists]);
}

// ── Staff mailboxes @savannahexplorers.com, read-only (logic in includes/staff_mail_service.php) ──
function agent_staff_mail_lib(): void {
    require_once __DIR__ . '/../../includes/staff_mail_service.php';
    if (!sm_enabled()) agent_fail('Staff mail reading is switched off (STAFF_MAIL_API in includes/config.php)', 503);
}

/** mailbox / folder / key of one message, validated (404 if not found). */
function agent_staff_mail_ref(array $in): array {
    $box = sm_box((string)($in['mailbox'] ?? ''));
    $folder = trim((string)($in['folder'] ?? ''));
    $key = trim((string)($in['key'] ?? ''));
    if ($box === null) agent_fail('mailbox must be one of staff_mail_mailboxes (e.g. glady or glady@savannahexplorers.com)');
    if ($folder === '' || $key === '') agent_fail('folder and key (from staff_mail_search) are required');
    return [$box, $folder, $key];
}

/** reason (≥ BM_REASON_MIN characters) or fail. */
function agent_staff_mail_reason(array $in): string {
    try {
        return bm_check_reason((string)($in['reason'] ?? ''));
    } catch (InvalidArgumentException $e) {
        agent_fail('reason is required: why this mail is read (at least ' . BM_REASON_MIN . ' characters)');
    }
}

// ── Memo Board (logic in modules/memo/memo_lib.php) ─────────────────────────
/**
 * The Hub user whose Memo Board Claude writes to: AGENT_MEMO_USER (username)
 * in includes/config.php, else the active user sharing the API user's agent.
 */
function agent_memo_owner(PDO $db): array {
    global $agentUser;
    require_once __DIR__ . '/../memo/memo_lib.php';
    memo_schema($db);
    if (defined('AGENT_MEMO_USER')) {
        $u = memo_owner($db);
        if (!$u) agent_fail('Memo owner not found — define AGENT_MEMO_USER (Hub username) in includes/config.php', 500);
        return ['id' => $u['id'], 'username' => $u['username'], 'full_name' => $u['full_name']];
    } else {
        $st = $db->prepare("SELECT id, username, full_name FROM users
                            WHERE agent_id = ? AND id <> ? AND is_active = 1 ORDER BY id LIMIT 1");
        $st->execute([(int)($agentUser['agent_id'] ?? 0), (int)$agentUser['id']]);
    }
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) agent_fail('Memo owner not found — define AGENT_MEMO_USER (Hub username) in includes/config.php', 500);
    return ['id' => (int)$u['id'], 'username' => $u['username'], 'full_name' => $u['full_name']];
}

/** One of the owner's memos by id or ext_key, or null. */
function agent_memo_find(PDO $db, int $ownerId, array $in): ?array {
    if ((int)($in['id'] ?? 0) > 0) {
        $st = $db->prepare("SELECT * FROM memos WHERE id = ? AND user_id = ? AND deleted_at IS NULL");
        $st->execute([(int)$in['id'], $ownerId]);
    } elseif (trim((string)($in['ext_key'] ?? '')) !== '') {
        $st = $db->prepare("SELECT * FROM memos WHERE ext_key = ? AND user_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1");
        $st->execute([trim($in['ext_key']), $ownerId]);
    } else {
        return null;
    }
    $m = $st->fetch(PDO::FETCH_ASSOC);
    return $m ?: null;
}

/** Public shape of memo rows (with links and pending next steps) — memo_rows() in memo_lib.php. */
function agent_memo_rows(PDO $db, string $where, array $args): array {
    return memo_rows($db, $where, $args);
}

// ── Request timeline (logic in includes/timeline_service.php) ───────────────
/** Claude as the author of timeline events / summaries ("source": "cowork" to mark Cowork sessions). */
function agent_tl_author(array $in): array {
    global $agentUser;
    return ['type' => 'claude', 'user_id' => (int)$agentUser['id'],
            'source' => ($in['source'] ?? '') === 'cowork' ? 'cowork' : 'api'];
}

/** Addresses ([{name, email}] or strings) → "Name <a@b>, c@d". */
function agent_tl_addr($list): string {
    $out = [];
    foreach ((array)$list as $a) {
        if (is_array($a)) $out[] = trim(($a['name'] ?? '') !== '' ? $a['name'] . ' <' . ($a['email'] ?? '') . '>' : (string)($a['email'] ?? ''));
        else $out[] = trim((string)$a);
    }
    return implode(', ', array_filter($out));
}

/** A mail as a Claude timeline event; a received message already logged (same Message-ID) is not logged again. */
function agent_tl_log_mail(PDO $db, int $rid, string $type, string $subject, string $messageId, string $body, array $refs): ?int {
    tl_schema($db);
    if ($messageId !== '') {
        $st = $db->prepare("SELECT id FROM request_timeline WHERE request_id = ? AND JSON_UNQUOTE(JSON_EXTRACT(refs, '$.mail_message_id')) = ? LIMIT 1");
        $st->execute([$rid, $messageId]);
        if ($dup = $st->fetchColumn()) return (int)$dup;
        $refs['mail_message_id'] = $messageId;
    }
    try {
        return tl_add($db, $rid, ['event_type' => $type, 'title' => tl_cut(($type === 'mail_received' ? 'Mail received: ' : 'Mail sent: ') . ($subject !== '' ? $subject : '(no subject)'), 200),
                                  'body' => $body, 'refs' => array_filter($refs, function ($v) { return $v !== null && $v !== ''; })],
                      ['type' => 'claude', 'user_id' => $GLOBALS['TL_ACTOR']['user_id'] ?? null, 'source' => 'api']);
    } catch (Throwable $e) {
        error_log('agent_tl_log_mail(' . $rid . '): ' . $e->getMessage());
        return null;
    }
}

/** The request for request_resume: request_id, or q (one match, as find_requests). */
function agent_tl_resolve(PDO $db, array $in): array {
    if ((int)($in['request_id'] ?? 0) > 0) return agent_request($db, $in['request_id']);
    $q = trim((string)($in['q'] ?? ''));
    if ($q === '') agent_fail('request_id or q is required');
    $like = '%' . $q . '%';
    $st = $db->prepare("SELECT r.*, a.name AS agent_name FROM requests r LEFT JOIN agents a ON a.id = r.agent_id
                        WHERE r.customer_name LIKE ? OR r.practice_code LIKE ? OR r.group_folder LIKE ? OR r.email LIKE ?
                        ORDER BY r.id DESC LIMIT 20");
    $st->execute([$like, $like, $like, $like]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) agent_fail('No request matches "' . $q . '"', 404);
    if (count($rows) > 1) {
        agent_fail(count($rows) . ' requests match "' . $q . '" — pass request_id', 409,
                   ['candidates' => array_map('agent_request_out', $rows)]);
    }
    return agent_request($db, $rows[0]['id']);
}

/** 'YYYY-MM-DD' or fail. */
/** Optional boolean parameter: null when omitted / empty / not a boolean, else true / false ("0", "false", "no" = false). */
function agent_bool_or_null(array $in, string $key): ?bool {
    if (!array_key_exists($key, $in) || $in[$key] === null || $in[$key] === '') return null;
    if (is_bool($in[$key])) return $in[$key];
    return filter_var($in[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
}

/** request_id or request_ids[] (≤ 50, duplicates dropped) → ids, or 400. */
function agent_request_ids(array $in): array {
    $ids = [];
    if (isset($in['request_ids'])) {
        if (!is_array($in['request_ids'])) agent_fail('request_ids must be an array of ids');
        foreach ($in['request_ids'] as $v) { if ((int)$v > 0) $ids[(int)$v] = true; }
        $ids = array_keys($ids);
    } elseif ((int)($in['request_id'] ?? 0) > 0) {
        $ids = [(int)$in['request_id']];
    }
    if (!$ids) agent_fail('request_id or request_ids is required');
    if (count($ids) > 50) agent_fail('At most 50 request_ids per call');
    return $ids;
}

function agent_iso_date($v, string $field): string {
    $v = trim((string)$v);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !strtotime($v)) agent_fail($field . ' must be YYYY-MM-DD');
    return $v;
}

// ═════════════════════════════════════════════════════════════════════════════
try {
    switch ($agentAction) {

    // ── find_requests ────────────────────────────────────────────────────────
    case 'find_requests': {
        $where = []; $args = [];
        $q = trim((string)($in['q'] ?? ''));
        if ($q !== '') {
            $where[] = "(r.customer_name LIKE ? OR r.practice_code LIKE ? OR r.group_folder LIKE ? OR r.email LIKE ?)";
            $like = '%' . $q . '%';
            array_push($args, $like, $like, $like, $like);
        }
        // status: one value or several comma-separated ("Quoted,Hot-Quoted")
        $statuses = array_values(array_filter(array_map('trim', explode(',', (string)($in['status'] ?? ''))), 'strlen'));
        if ($statuses) {
            $bad = defined('STATUSES') ? array_values(array_diff($statuses, array_keys(STATUSES))) : [];
            if ($bad) agent_fail('Invalid status "' . implode('", "', $bad) . '"', 400, ['statuses' => array_keys(STATUSES)]);
            $where[] = "r.status IN (" . implode(',', array_fill(0, count($statuses), '?')) . ")";
            $args = array_merge($args, $statuses);
        }
        // agent: id, agent name (substring) or Hub username (rdesibi)
        $agent = trim((string)($in['agent'] ?? ''));
        if ($agent !== '') {
            if (ctype_digit($agent)) { $where[] = "r.agent_id = ?"; $args[] = (int)$agent; }
            else {
                $where[] = "(a.name LIKE ? OR r.agent_id IN (SELECT u.agent_id FROM users u WHERE u.username = ? AND u.agent_id IS NOT NULL))";
                $args[] = '%' . $agent . '%'; $args[] = strtolower($agent);
            }
        }
        // channel (migration 067; NULL on old rows whose folder name is not conclusive)
        $channel = strtolower(trim((string)($in['channel'] ?? '')));
        if ($channel !== '') {
            if (!in_array($channel, ['agency', 'direct', 'sb', 'other'], true)) agent_fail('channel must be agency, direct, sb or other');
            $where[] = "r.channel = ?"; $args[] = $channel;
        }
        if (preg_match('/^\d{4}$/', (string)($in['year'] ?? ''))) {
            $where[] = "YEAR(r.date_received) = ?"; $args[] = (int)$in['year'];
        }
        if (!$where) agent_fail('Give at least one filter: q, status, agent, channel or year');
        $limit = max(1, min(100, (int)($in['limit'] ?? 50)));
        pk_schema($db);   // parked_at / parked_from in r.*
        comm_schema($db); // agency_contact_id / commission_split_json in r.*
        $st = $db->prepare("SELECT r.*, a.name AS agent_name, ag.nome AS agency_name
                            FROM requests r LEFT JOIN agents a ON a.id = r.agent_id LEFT JOIN agencies ag ON ag.id = r.agency_id
                            WHERE " . implode(' AND ', $where) . " ORDER BY r.id DESC LIMIT " . $limit);
        $st->execute($args);
        $found = $st->fetchAll(PDO::FETCH_ASSOC);
        $act   = tl_activity_map($db, array_column($found, 'id'));
        $rows  = [];
        foreach ($found as $r) {
            $a = $act[(int)$r['id']] ?? ['last_activity_at' => null, 'has_summary' => false];
            $rows[] = agent_request_out($r) + [
                'channel'          => $r['channel'] ?? null,
                'agency_id'        => !empty($r['agency_id']) ? (int)$r['agency_id'] : null,
                'agency_name'      => $r['agency_name'] ?? null,
                'last_activity_at' => $a['last_activity_at'], 'has_summary' => $a['has_summary'],
                'parked_at'        => $r['parked_at'] ?? null, 'parked_from' => $r['parked_from'] ?? null,
                'parked_wake_after' => $r['parked_wake_after'] ?? null,
                'agency_contact_id' => !empty($r['agency_contact_id']) ? (int)$r['agency_contact_id'] : null,
                'commission_split'  => comm_request_out($db, $r),
            ];
        }
        agent_out(['ok' => true, 'count' => count($rows), 'requests' => $rows]);
    }

    // ── list_agencies ────────────────────────────────────────────────────────
    case 'list_agencies': {
        $q = trim((string)($in['q'] ?? ''));
        if ($q === '') agent_fail('q is required');
        $like = '%' . $q . '%';
        require_once __DIR__ . '/includes/price_level_service.php';
        price_level_schema($db);
        comm_schema($db);
        require_once __DIR__ . '/includes/predeparture_service.php';
        predep_schema($db);   // agencies.predep_auto_off
        $st = $db->prepare("SELECT id, nome, short_name, type, attiva, address, email, price_level, custom_markup, referrer_split_json, predep_auto_off FROM agencies
                            WHERE nome LIKE ? OR short_name LIKE ? ORDER BY nome LIMIT 50");
        $st->execute([$like, $like]);
        $rows     = $st->fetchAll(PDO::FETCH_ASSOC);
        $contacts = agency_contacts($db, array_column($rows, 'id'));
        require_once __DIR__ . '/../iti/includes/iti_terms.php';   // the agency's own T&C (agencies.iti_terms_id)
        $agTerms = [];
        if (iti_terms_agency_schema($db) && $rows) {
            $ph = implode(',', array_fill(0, count($rows), '?'));
            $ts = $db->prepare("SELECT a.id, t.id AS tid, t.name, t.is_active FROM agencies a JOIN iti_terms_conditions t ON t.id = a.iti_terms_id WHERE a.id IN ($ph)");
            $ts->execute(array_column($rows, 'id'));
            foreach ($ts->fetchAll(PDO::FETCH_ASSOC) as $t) $agTerms[(int)$t['id']] = ['id' => (int)$t['tid'], 'name' => $t['name'], 'active' => (bool)$t['is_active']];
        }
        $out = [];
        foreach ($rows as $a) {
            $lvl = array_key_exists((string)$a['price_level'], PRICE_LEVELS) ? $a['price_level'] : 'sto';
            $mk  = $lvl === 'custom' && $a['custom_markup'] !== null ? (float)$a['custom_markup'] : null;
            [$agSplit, $agSrc] = comm_agency_default($db, $a);
            $book = !empty($contacts[(int)$a['id']]) ? comm_contact_bookings($db, (int)$a['id']) : [];
            $cOut = [];
            foreach ($contacts[(int)$a['id']] ?? [] as $c) {
                $b = $book[(int)$c['id']] ?? ['count' => 0, 'first' => null, 'before_cutoff' => 0];
                $cOut[] = agent_agency_contact($c) + ['confirmed_bookings' => $b['count'], 'first_booking' => $b['first'],
                                                      'bookings_before_cutoff' => $b['before_cutoff']];
            }
            $out[] = ['id' => (int)$a['id'], 'name' => $a['nome'], 'short_name' => $a['short_name'], 'type' => $a['type'],
                      'active' => (bool)$a['attiva'], 'address' => $a['address'], 'email' => $a['email'],
                      'price_level' => ['level' => $lvl, 'markup' => $mk, 'label' => price_level_label($lvl, $mk)],
                      'referrer_split' => ['split' => comm_split_out($db, $agSplit), 'label' => comm_split_label($db, $agSplit), 'source' => $agSrc,
                                           'warning' => comm_agency_type_warning($db, $a, $agSplit)],
                      'needs_contact' => comm_agency_needs_contact($db, (int)$a['id']),
                      'iti_terms' => $agTerms[(int)$a['id']] ?? null,   // null = default by variant (STANDARD AGENTS)
                      'predep_auto_off' => (bool)$a['predep_auto_off'],   // true = sends its own travel info, no automatic mail
                      'contacts' => $cOut];
        }
        agent_out(['ok' => true, 'agencies' => $out]);
    }

    // ── create_agency ────────────────────────────────────────────────────────
    // Same as Agencies → Add (agency_create() in includes/agency_service.php).
    // Dry-run unless "confirm": true; an existing name / short name → 409.
    case 'create_agency': {
        agent_require_method('POST');
        $f = ['nome' => $in['name'] ?? $in['nome'] ?? '', 'short_name' => $in['short_name'] ?? '',
              'type' => $in['type'] ?? 'savannah', 'address' => $in['address'] ?? '', 'email' => $in['email'] ?? ''];
        if (!array_key_exists(trim((string)$f['type']), agency_types())) {
            agent_fail('type must be one of: ' . implode(', ', array_keys(agency_types())));
        }
        $res = agency_create($db, $f, empty($in['confirm']));
        if (!$res['ok']) {
            $dups = [];
            foreach ($res['duplicates'] as $d) $dups[] = ['id' => $d['id'], 'name' => $d['nome'], 'short_name' => $d['short_name'], 'type' => $d['type']];
            agent_fail($res['error'], ['duplicate' => 409, 'db' => 500][$res['error_code']] ?? 400,
                       ['error_code' => $res['error_code'], 'existing' => $dups]);
        }
        $a   = $res['agency'];
        $out = ['id' => $a['id'] ?? null, 'name' => $a['nome'], 'short_name' => $a['short_name'], 'type' => $a['type'],
                'address' => $a['address'], 'email' => $a['email']];
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'agency' => $out,
                       'message' => 'Dry run — nothing created. Folder tag will be (' . $a['short_name'] . '-<Agent>). Resend with "confirm": true.']);
        }
        agent_out(['ok' => true, 'created' => true, 'agency' => $out]);
    }

    // ── merge_agency ─────────────────────────────────────────────────────────
    // Duplicate agency → the one to keep (agency_merge() in includes/agency_service.php). Dry-run unless "confirm": true.
    case 'merge_agency': {
        agent_require_method('POST');
        $res = agency_merge($db, (int)($in['from_agency_id'] ?? 0), (int)($in['into_agency_id'] ?? 0), empty($in['confirm']));
        if (!$res['ok']) agent_fail($res['error'], ['same' => 400, 'not_found' => 404][$res['error_code']] ?? 500);
        unset($res['error'], $res['error_code']);
        agent_out($res + (empty($in['confirm']) ? ['dry_run' => true, 'message' => 'Dry run — nothing saved. Resend with "confirm": true.']
                                                 : ['merged' => true]));
    }

    // ── update_agency ────────────────────────────────────────────────────────
    // Same as Agencies → Edit (agency_update() in includes/agency_service.php): only the
    // fields given change. Dry-run unless "confirm": true.
    case 'update_agency': {
        agent_require_method('POST');
        $id = (int)($in['agency_id'] ?? $in['id'] ?? 0);
        if ($id <= 0) agent_fail('agency_id is required — use list_agencies');
        $src = isset($in['fields']) && is_array($in['fields']) ? $in['fields'] + $in : $in;
        $f = [];
        foreach (['name' => 'nome', 'nome' => 'nome', 'short_name' => 'short_name', 'type' => 'type',
                  'active' => 'attiva', 'address' => 'address', 'email' => 'email',
                  'price_level' => 'price_level', 'custom_markup' => 'custom_markup'] as $k => $col) {
            if (array_key_exists($k, $src)) $f[$col] = $src[$k];
        }
        if (array_key_exists('custom_markup', $f) && !array_key_exists('price_level', $f)) $f['price_level'] = 'custom';
        // Commercial referrer of the agency (default for its contacts): commission_service.php.
        $refRes = null;
        if (array_key_exists('referrer_split', $src)) {
            $refRes = comm_agency_set($db, $id, agent_split_in($db, $src['referrer_split']), empty($in['confirm']));
            if (!$refRes['ok']) agent_fail($refRes['error'], 404);
        }
        // The agency sends its own travel info: no automatic pre-departure mail (predeparture_service.php).
        if (array_key_exists('predep_auto_off', $src)) {
            require_once __DIR__ . '/includes/predeparture_service.php';
            $pv = $src['predep_auto_off'];
            if (!is_bool($pv) && !in_array($pv, [0, 1, '0', '1'], true)) agent_fail('predep_auto_off must be true or false');
            $pRes = predep_agency_set($db, $id, (bool)$pv, empty($in['confirm']));
            if (!$pRes['ok']) agent_fail($pRes['error'], 404);
            $refRes = $refRes ?: ['changes' => [], 'referrer_split' => null, 'warnings' => []];
            $refRes['changes'] += $pRes['changes'];
        }
        // The agency's own T&C for its programmes (iti_terms.php; null = default by variant, STANDARD AGENTS).
        if (array_key_exists('iti_terms_id', $src)) {
            require_once __DIR__ . '/../iti/includes/iti_terms.php';
            $tv = $src['iti_terms_id'];
            $tRes = iti_terms_set_agency($db, $id, ($tv === null || $tv === '' || (int)$tv === 0) ? null : (int)$tv, empty($in['confirm']));
            if (!$tRes['ok']) agent_fail($tRes['error'], strpos($tRes['error'], 'not found') !== false ? 404 : 400);
            $refRes = $refRes ?: ['changes' => [], 'referrer_split' => null, 'warnings' => []];
            $refRes['changes'] += $tRes['changes'];
            $refRes['iti_terms'] = $tRes['iti_terms'];
        }
        if (!$f && $refRes) {
            $extra = array_key_exists('iti_terms', $refRes) ? ['iti_terms' => $refRes['iti_terms']] : [];
            if (!$refRes['changes']) agent_out(['ok' => true, 'unchanged' => true, 'referrer_split' => $refRes['referrer_split'], 'warnings' => $refRes['warnings']] + $extra);
            agent_out(['ok' => true, empty($in['confirm']) ? 'dry_run' : 'updated' => true, 'changes' => $refRes['changes'],
                       'referrer_split' => $refRes['referrer_split'], 'warnings' => $refRes['warnings']] + $extra
                      + (empty($in['confirm']) ? ['message' => 'Dry run — nothing saved. Resend with "confirm": true.'] : []));
        }
        if (!$f) agent_fail('Nothing to change — give name, short_name, type, active, address, email, price_level (rack | sto | stospec | custom + custom_markup), referrer_split, iti_terms_id and/or predep_auto_off');
        if (array_key_exists('attiva', $f) && !is_bool($f['attiva']) && !in_array($f['attiva'], [0, 1, '0', '1'], true)) {
            agent_fail('active must be true or false');
        }
        $res = agency_update($db, $id, $f, empty($in['confirm']));
        if ($res['ok'] && $refRes) {
            $res['changes'] += $refRes['changes'];
            $res['referrer_split'] = $refRes['referrer_split'];
            $res['referrer_warnings'] = $refRes['warnings'];
        }
        if (!$res['ok']) {
            $dups = [];
            foreach ($res['duplicates'] as $d) $dups[] = ['id' => $d['id'], 'name' => $d['nome'], 'short_name' => $d['short_name'], 'type' => $d['type']];
            agent_fail($res['error'], ['not_found' => 404, 'duplicate' => 409, 'db' => 500][$res['error_code']] ?? 400,
                       ['error_code' => $res['error_code'], 'existing' => $dups]);
        }
        $a   = $res['agency'];
        $out = ['id' => $a['id'], 'name' => $a['nome'], 'short_name' => $a['short_name'], 'type' => $a['type'],
                'active' => (bool)$a['attiva'], 'address' => $a['address'], 'email' => $a['email']];
        if (isset($res['price_level'])) $out['price_level'] = $res['price_level'];
        if (isset($res['referrer_split'])) $out['referrer_split'] = $res['referrer_split'];
        if ($refRes && array_key_exists('iti_terms', $refRes)) $out['iti_terms'] = $refRes['iti_terms'];
        $changes = [];
        foreach ($res['changes'] as $k => $c) {
            $changes[['nome' => 'name', 'attiva' => 'active'][$k] ?? $k] = $k === 'attiva'
                ? ['from' => (bool)$c['from'], 'to' => (bool)$c['to']] : $c;
        }
        $warn = isset($changes['short_name'])
            ? 'Short name changes: existing Dropbox folders keep the old tag (' . $changes['short_name']['from'] . '-…) and are not renamed.' : null;
        if (!empty($res['referrer_warnings'])) $warn = trim(($warn ?? '') . ' ' . implode(' ', $res['referrer_warnings']));
        if (!$changes) agent_out(['ok' => true, 'unchanged' => true, 'agency' => $out]);
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'agency' => $out, 'changes' => $changes, 'warning' => $warn,
                       'message' => 'Dry run — nothing saved. Resend with "confirm": true.']);
        }
        agent_out(['ok' => true, 'updated' => true, 'agency' => $out, 'changes' => $changes, 'warning' => $warn]);
    }

    // ── save_agency_contact ──────────────────────────────────────────────────
    // Adds (no contact_id) or edits a contact of an agency, same as the contacts on the
    // Agencies page (agency_contact_save()). Dry-run unless "confirm": true.
    case 'save_agency_contact': {
        agent_require_method('POST');
        $agencyId  = (int)($in['agency_id'] ?? 0);
        $contactId = (int)($in['contact_id'] ?? 0);
        if ($agencyId <= 0) agent_fail('agency_id is required — use list_agencies');
        $src = isset($in['fields']) && is_array($in['fields']) ? $in['fields'] + $in : $in;
        $f = [];
        foreach (['name' => 'name', 'role' => 'role', 'email' => 'email', 'phone' => 'phone', 'notes' => 'notes', 'primary' => 'is_primary'] as $k => $col) {
            if (array_key_exists($k, $src)) $f[$col] = $src[$k];
        }
        // Commercial referrer of the consultant (commission_service.php): referrer_split (null / "default" = agency default),
        // referrer_from (YYYY-MM-DD), referrer_note — logged in agency_contact_referrer_log.
        $hasRef = array_key_exists('referrer_split', $src) || array_key_exists('referrer_from', $src) || array_key_exists('referrer_note', $src);
        $refSplit = null;
        if ($hasRef) {
            if (array_key_exists('referrer_split', $src)) $refSplit = agent_split_in($db, $src['referrer_split']);
            elseif ($contactId) { $cc = comm_contact($db, $contactId); $refSplit = $cc ? comm_split_parse($cc['referrer_split_json']) : null; }
        }
        if ($contactId && !$f && !$hasRef) agent_fail('Nothing to change — give name, role, email, phone, notes, primary and/or referrer_split / referrer_from / referrer_note');
        if (array_key_exists('is_primary', $f) && !is_bool($f['is_primary']) && !in_array($f['is_primary'], [0, 1, '0', '1'], true)) {
            agent_fail('primary must be true or false');
        }
        if ($contactId && !$f) {
            $res = ['ok' => true, 'contact' => null, 'changes' => []];
            $st = $db->prepare('SELECT * FROM agency_contacts WHERE id = ? AND agency_id = ?');
            $st->execute([$contactId, $agencyId]);
            $res['contact'] = $st->fetch(PDO::FETCH_ASSOC);
            if (!$res['contact']) agent_fail('Contact ' . $contactId . ' not found for agency ' . $agencyId . '.', 404, ['error_code' => 'not_found']);
        } else {
            $res = agency_contact_save($db, $agencyId, $contactId, $f, empty($in['confirm']));
        }
        if (!$res['ok']) {
            agent_fail($res['error'], ['not_found' => 404, 'duplicate' => 409, 'db' => 500][$res['error_code']] ?? 400,
                       ['error_code' => $res['error_code'], 'existing' => array_map('agent_agency_contact', $res['duplicates'])]);
        }
        $c   = $res['contact'];
        $out = agent_agency_contact($c);
        if ($c['id'] === null) $out['id'] = null;   // dry run of a new contact
        $changes = [];
        foreach ($res['changes'] as $k => $ch) {
            $changes[$k === 'is_primary' ? 'primary' : $k] = $k === 'is_primary'
                ? ['from' => $ch['from'] === null ? null : (bool)$ch['from'], 'to' => (bool)$ch['to']] : $ch;
        }
        $refWarn = [];
        if ($hasRef) {
            $from = array_key_exists('referrer_from', $src) ? (string)$src['referrer_from'] : null;
            $note = array_key_exists('referrer_note', $src) ? (string)$src['referrer_note'] : null;
            if ($from !== null && trim($from) !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($from))) agent_fail('referrer_from must be YYYY-MM-DD');
            if ($c['id'] === null) {   // dry run of a new contact: the referrer it would get
                $out['referrer_split'] = comm_split_out($db, $refSplit);
                $out['referrer_label'] = comm_split_label($db, $refSplit);
                if ($refSplit !== null) $changes['referrer_split'] = ['from' => null, 'to' => $out['referrer_label']];
            } else {
                $rr = comm_contact_set($db, (int)$c['id'], $refSplit, $from, $note, empty($in['confirm']));
                if (!$rr['ok']) agent_fail($rr['error'], 400);
                $changes += $rr['changes'];
                $refWarn = $rr['warnings'];
                $out['referrer_split'] = $rr['contact']['referrer_split'];
                $out['referrer_label'] = $rr['contact']['referrer_label'];
                $out['referrer_from']  = $rr['contact']['referrer_from'];
                $out['referrer_note']  = $rr['contact']['referrer_note'];
            }
        }
        $verb = $contactId ? 'updated' : 'created';
        if ($contactId && !$changes) agent_out(['ok' => true, 'unchanged' => true, 'contact' => $out]);
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'contact' => $out, 'changes' => $changes, 'warnings' => $refWarn,
                       'message' => 'Dry run — nothing saved. Resend with "confirm": true.']);
        }
        agent_out(['ok' => true, $verb => true, 'contact' => $out, 'changes' => $changes, 'warnings' => $refWarn]);
    }

    // ── delete_agency_contact ────────────────────────────────────────────────
    case 'delete_agency_contact': {
        agent_require_method('POST');
        $contactId = (int)($in['contact_id'] ?? 0);
        if ($contactId <= 0) agent_fail('contact_id is required — see contacts[] in list_agencies');
        $res = agency_contact_delete($db, $contactId, empty($in['confirm']));
        if (!$res['ok']) agent_fail($res['error'], ['not_found' => 404, 'db' => 500][$res['error_code']] ?? 400, ['error_code' => $res['error_code']]);
        $out = agent_agency_contact($res['contact']);
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'contact' => $out,
                       'message' => 'Dry run — nothing deleted. Resend with "confirm": true.']);
        }
        agent_out(['ok' => true, 'deleted' => true, 'contact' => $out]);
    }

    // ── create_request ───────────────────────────────────────────────────────
    case 'create_request': {
        agent_require_method('POST');
        $channel = strtolower(trim((string)($in['channel'] ?? 'agency')));
        if (!in_array($channel, ['agency', 'direct', 'sb', 'other'], true)) agent_fail('channel must be agency, direct, sb or other');

        // Agency: by id or by short name / name (must resolve to exactly one).
        $agencyId = (int)($in['agency_id'] ?? 0);
        if ($channel === 'agency' && !$agencyId && trim((string)($in['agency_short'] ?? '')) !== '') {
            $s = trim($in['agency_short']);
            $st = $db->prepare("SELECT id FROM agencies WHERE short_name = ? OR nome = ?");
            $st->execute([$s, $s]);
            $ids = $st->fetchAll(PDO::FETCH_COLUMN);
            if (count($ids) !== 1) agent_fail(count($ids) ? 'agency_short matches several agencies — pass agency_id' : 'Agency "' . $s . '" not found — use list_agencies');
            $agencyId = agency_merged_target($db, (int)$ids[0]);   // a merged agency's short name → the one kept
        }
        if ($channel === 'agency' && $agencyId) {
            $st = $db->prepare("SELECT COUNT(*) FROM agencies WHERE id = ?");
            $st->execute([$agencyId]);
            if (!(int)$st->fetchColumn()) agent_fail('agency_id ' . $agencyId . ' not found');
        }

        // Agent: id, name, or default = the API user's own agent.
        $agentId = (int)($in['agent_id'] ?? 0);
        if (!$agentId && trim((string)($in['agent'] ?? '')) !== '') {
            $st = $db->prepare("SELECT id FROM agents WHERE active = 1 AND name = ?");
            $st->execute([trim($in['agent'])]);
            $agentId = (int)($st->fetchColumn() ?: 0);
            if (!$agentId) agent_fail('Agent "' . trim($in['agent']) . '" not found');
        }
        if (!$agentId) $agentId = (int)($agentUser['agent_id'] ?? 0);

        $status = trim((string)($in['status'] ?? 'Inquiry'));
        if (defined('STATUSES') && !array_key_exists($status, STATUSES)) agent_fail('Invalid status "' . $status . '"');

        $v = [
            'date_received'   => $in['date_received']   ?? date('Y-m-d'),
            'customer_name'   => $in['customer_name']   ?? '',
            'email'           => $in['email']           ?? '',
            'whatsapp'        => $in['whatsapp']        ?? '',
            'source'          => $in['source']          ?? 'Email',
            'channel'         => $channel,
            'agency_id'       => $channel === 'agency' ? (string)$agencyId : '',
            'agent_id'        => (string)$agentId,
            'destination'     => $in['destination']     ?? '',
            'period'          => $in['period']          ?? '',
            'pax'             => isset($in['pax']) ? (string)$in['pax'] : '',
            'status'          => $status,
            'value_usd'       => isset($in['value_usd']) ? (string)$in['value_usd'] : '',
            'commission_pct'  => isset($in['commission_pct']) ? (string)$in['commission_pct'] : '',
            'commission_usd'  => '',
            'date_paid'       => $in['date_paid']       ?? '',
            'initial_request' => $in['initial_request'] ?? '',
            'notes'           => $in['notes']           ?? '',
            // Consultant (agency contact) → commission split; omitted = matched by email (commission_service.php).
            'agency_contact_id' => (string)(int)($in['agency_contact_id'] ?? 0),
        ];
        // notify_agent omitted → true, except for Roberto (agent 14) or no agent (Roberto, 23 Nov 2026).
        require_once __DIR__ . '/notifications.php';
        $notify = notify_plan($db, $agentId, agent_bool_or_null($in, 'notify_agent'));
        $res = bs_create_request($db, $v, [
            'dup_override'    => !empty($in['dup_override']),
            'notify_agent'    => $notify['will_notify'],
            'creator_user_id' => (int)$agentUser['id'],
            'dry_run'         => empty($in['confirm']),          // checks + folder name only
            // Direct client: folder tag instead of "Drct", e.g. "EleonoraOngaro" (blog referral), as Incoming approve.
            'direct_tag'      => $channel === 'direct' ? trim((string)($in['direct_tag'] ?? '')) : '',
        ]);
        if ($res['ok'] && !empty($res['dry_run'])) {
            // Consultant + commission split the request would get (contact given, else matched by email).
            $cid = (int)$v['agency_contact_id'];
            if (!$cid && $channel === 'agency' && $agencyId && trim((string)$v['email']) !== '') $cid = (int)comm_contact_for_email($db, $agencyId, (string)$v['email']);
            $cm = comm_request_out($db, ['id' => 0, 'agency_id' => $channel === 'agency' ? $agencyId : null, 'agency_contact_id' => $cid ?: null,
                                         'practice_code' => $res['folder_name'], 'group_folder' => null]);
            agent_out(['ok' => true, 'dry_run' => true, 'folder_name' => $res['folder_name'], 'dropbox_path' => $res['dropbox_path'],
                       'values' => $res['values'], 'will_notify' => $notify['will_notify'], 'notify_to' => $notify['to'],
                       'notify_agent' => $notify['agent'], 'notify_reason' => $notify['reason'], 'commission_split' => $cm,
                       'warnings' => array_values(array_filter([$cm['warning']])),
                       'message' => 'Dry run — no folder, no request. Resend with "confirm": true to create.']);
        }
        if ($res['ok'] && !$notify['will_notify']) {
            $res['notify'] = ['sent' => false, 'error' => null, 'to' => null, 'reason' => $notify['reason']];
        }
        if (!$res['ok']) {
            $code = $res['error_code'] === 'duplicate' || $res['error_code'] === 'folder_exists' ? 409 : 400;
            if ($res['error_code'] === 'dropbox') $code = 502;
            agent_fail(implode(' ', $res['errors']), $code, [
                'error_code'     => $res['error_code'],
                'folder_name'    => $res['folder_name'],
                'dup_candidates' => $res['dup_candidates'],
                'hint'           => $res['error_code'] === 'duplicate' ? 'Check with find_requests; resend with "dup_override": true if it is really new.' : null,
            ]);
        }
        $agentReqId = $res['request_id'];
        $cmRow = comm_request_row($db, (int)$res['request_id']);
        agent_out(['ok' => true, 'request_id' => $res['request_id'], 'folder_name' => $res['folder_name'],
                   'dropbox_path' => $res['dropbox_path'], 'notify' => $res['notify'],
                   'commission_split' => $cmRow ? comm_request_out($db, $cmRow) : null, 'warnings' => $res['warnings'] ?? []]);
    }

    // ── update_request ───────────────────────────────────────────────────────
    // Plain data fields only. Status / folder changes go through confirm_booking
    // (or the BackOffice), which keep the Dropbox folder and the DB in sync.
    // agency_id sets channel = agency (unless channel is given); the folder is not renamed
    // here — a warning suggests the new name for rename_folder.
    // Dry-run (changes {field: {from, to}}) unless "confirm": true.
    case 'update_request': {
        agent_require_method('POST');
        comm_schema($db);   // requests.agency_contact_id
        $r = agent_request($db, $in['request_id'] ?? 0);
        $allowed = ['customer_name','email','whatsapp','source','destination','period','start_date','pax',
                    'value_usd','commission_pct','date_paid','initial_request','notes','agency_id','channel','agency_contact_id'];
        $fields = isset($in['fields']) && is_array($in['fields']) ? $in['fields'] : $in;
        // One way to change the seller: reassign_request (checks, timeline, folder tag).
        if (array_key_exists('agent_id', $fields) || array_key_exists('agent', $fields)) {
            agent_fail('The seller is not changed here — use reassign_request', 400);
        }
        $new = [];
        foreach ($allowed as $f) {
            if (!array_key_exists($f, $fields)) continue;
            $val = $fields[$f];
            $new[$f] = ($val === null || trim((string)$val) === '') ? null : trim((string)$val);
        }
        $ignored = array_values(array_diff(array_keys($fields), array_merge($allowed, ['request_id', 'fields', 'confirm'])));
        if (!$new) agent_fail('No updatable fields given', 400, ['updatable' => $allowed, 'ignored' => $ignored]);
        if (isset($new['customer_name']) && $new['customer_name'] !== (string)($r['customer_name'] ?? '')
            && ($ne = bs_customer_name_error($new['customer_name']))) {
            agent_fail($ne, 400);
        }
        if (isset($new['start_date'])) {
            $sd = agent_iso_date($new['start_date'], 'start_date');
            if (!checkdate((int)substr($sd, 5, 2), (int)substr($sd, 8, 2), (int)substr($sd, 0, 4))) agent_fail('start_date ' . $sd . ' is not a real date');
        }
        // Agency / channel (migration 067): agency_id must exist; channel ≠ agency drops the agency.
        if (array_key_exists('channel', $new) && $new['channel'] !== null) {
            $new['channel'] = strtolower($new['channel']);
            if (!in_array($new['channel'], ['agency', 'direct', 'sb', 'other'], true)) agent_fail('channel must be agency, direct, sb or other');
        }
        if (array_key_exists('agency_id', $new) && $new['agency_id'] !== null) {
            if (!ctype_digit($new['agency_id'])) agent_fail('agency_id must be a number — use list_agencies');
            $st = $db->prepare("SELECT COUNT(*) FROM agencies WHERE id = ?");
            $st->execute([(int)$new['agency_id']]);
            if (!(int)$st->fetchColumn()) agent_fail('agency_id ' . $new['agency_id'] . ' not found — use list_agencies');
            if (!array_key_exists('channel', $new)) $new['channel'] = 'agency';
        }
        if (array_key_exists('channel', $new)) {
            $agencyAfter = array_key_exists('agency_id', $new) ? $new['agency_id'] : ($r['agency_id'] ?? null);
            if ($new['channel'] === 'agency' && empty($agencyAfter)) agent_fail('channel agency needs agency_id');
            if ($new['channel'] !== 'agency' && $new['channel'] !== null && !empty($agencyAfter)) {
                if (array_key_exists('agency_id', $new)) agent_fail('agency_id is only for channel agency');
                $new['agency_id'] = null;   // leaving the agency channel
            }
        }
        // Consultant (agency contact, commission_service.php): a contact of the request's agency; leaving the agency drops it.
        $agencyNow = array_key_exists('agency_id', $new) ? $new['agency_id'] : ($r['agency_id'] ?? null);
        if (array_key_exists('agency_contact_id', $new) && $new['agency_contact_id'] !== null) {
            if (!ctype_digit($new['agency_contact_id'])) agent_fail('agency_contact_id must be a number — see contacts[] in list_agencies');
            if ($ce = comm_contact_check($db, $agencyNow !== null ? (int)$agencyNow : null, (int)$new['agency_contact_id'])) agent_fail($ce);
        } elseif (!array_key_exists('agency_contact_id', $new) && !empty($r['agency_contact_id'])
                  && comm_contact_check($db, $agencyNow !== null ? (int)$agencyNow : null, (int)$r['agency_contact_id'])) {
            $new['agency_contact_id'] = null;
        }
        // Keep commission_usd consistent with value × pct.
        if (array_key_exists('value_usd', $new) || array_key_exists('commission_pct', $new)) {
            $val = array_key_exists('value_usd', $new) ? $new['value_usd'] : $r['value_usd'];
            $pct = array_key_exists('commission_pct', $new) ? $new['commission_pct'] : $r['commission_pct'];
            if ($val !== null && $pct !== null) $new['commission_usd'] = (string)round((float)$val * (float)$pct / 100, 2);
        }
        // Only what differs (7890 = 7890.00).
        $changes = [];
        foreach ($new as $f => $to) {
            $from = $r[$f] ?? null;
            $same = ($from === null || $to === null) ? ($from === $to || (string)$from === (string)$to)
                  : (is_numeric($from) && is_numeric($to) ? (float)$from == (float)$to : (string)$from === $to);
            if (!$same) $changes[$f] = ['from' => $from, 'to' => $to];
        }
        $warnings = [];
        if (isset($changes['agency_id']) && $changes['agency_id']['to'] !== null
            && ($hint = bs_agency_tag_hint($db, $r, $changes['agency_id']['to']))) {
            $warnings[] = $hint['message'];
        }
        if (isset($changes['start_date']['to'])) {
            // Booked list, CK tracker and Travel info read the date from the folder name, not from this field.
            $folderStart = parse_folder_dates(get_date_folder($r))['start_date'];
            if ($folderStart !== null && $folderStart !== $changes['start_date']['to']) {
                $warnings[] = 'The folder name still says START ' . $folderStart . ': rename it with rename_folder (the Booked list, CK tracker and Travel info read the date from the folder). The Calc is not changed either.';
            }
        }
        if (isset($changes['agency_contact_id']) || isset($changes['agency_id'])) {
            $cmAfter = comm_request_out($db, array_merge($r, array_map(function ($c) { return $c['to']; }, $changes)));
            if ($cmAfter['warning']) $warnings[] = $cmAfter['warning'];
            if (!$cmAfter['provisional']) $warnings[] = 'This booking keeps its frozen commission split (' . $cmAfter['label'] . ') — change it with set_commission_split if needed.';
        }
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'changes' => $changes, 'ignored' => $ignored, 'warnings' => $warnings,
                       'request' => agent_request_out($r),
                       'message' => $changes ? 'Dry run — nothing saved. Resend with "confirm": true.' : 'Nothing would change.']);
        }
        if ($changes) {
            $set = []; $args = [];
            foreach ($changes as $f => $c) { $set[] = $f . ' = ?'; $args[] = $c['to']; }
            $args[] = (int)$r['id'];
            $db->prepare("UPDATE requests SET " . implode(', ', $set) . " WHERE id = ?")->execute($args);
            $r = agent_request($db, $r['id']);
            if (isset($changes['start_date'])) {
                $c = $changes['start_date'];
                timeline_log((int)$r['id'], 'status_change', 'Start date changed: ' . ($c['from'] ?: 'none') . ' → ' . ($c['to'] ?: 'none'),
                             ['refs' => ['start_date_from' => $c['from'], 'start_date_to' => $c['to']]]);
            }
        }
        agent_out(['ok' => true, 'dry_run' => false, 'updated' => array_keys($changes), 'changes' => $changes,
                   'ignored' => $ignored, 'warnings' => $warnings, 'request' => agent_request_out($r)]);
    }

    // ── import_group_folder ──────────────────────────────────────────────────
    // A confirmed group folder already in /001_Safari → Hub request, same as "Import Group
    // Folder" (includes/group_import_service.php). Dry-run unless "confirm": true.
    case 'import_group_folder': {
        agent_require_method('POST');
        require_once __DIR__ . '/dropbox_helper.php';
        try {
            $p = gi_plan($db, $in, dropbox_get_access_token());
        } catch (RuntimeException $e) {
            agent_fail('Dropbox error — nothing was changed: ' . $e->getMessage(), 502);
        }
        if ($p['mode'] === 'update' && $p['target_id'] > 0) $agentReqId = $p['target_id'];
        $out = ['folder' => $p['folder'], 'mode' => $p['mode'], 'target_id' => $p['target_id'] ?: null,
                'parsed' => $p['parsed'], 'values' => $p['values'], 'duplicates' => $p['duplicates'],
                'blocking' => $p['blocking'], 'warnings' => $p['warnings']];
        if ($p['errors']) agent_fail(implode(' ', $p['errors']), 400, ['errors' => $p['errors']] + $out);
        if (empty($in['confirm'])) {
            agent_out(array_merge(['ok' => true, 'dry_run' => true], $out, ['message' => $p['blocking']
                ? 'Dry run — blocked: ' . implode(' ', array_column($p['blocking'], 'message'))
                : 'Dry run — nothing written. Resend with "confirm": true to import.']));
        }
        if ($p['blocking']) {
            $code = in_array('folder_missing', array_column($p['blocking'], 'code'), true) ? 404 : 409;
            agent_fail('Not imported: ' . implode(' ', array_column($p['blocking'], 'message')), $code, $out);
        }
        $rid = gi_import($db, $p['values'], $p['mode'], $p['target_id']);
        $agentReqId = $rid;
        agent_out(['ok' => true, 'dry_run' => false, 'request_id' => $rid, 'mode' => $p['mode'],
                   'request' => agent_request_out(agent_request($db, $rid)), 'warnings' => $p['warnings']]);
    }

    // ── move_group_folder ────────────────────────────────────────────────────
    // Provisional Il Diamante folder (…/Diamante/2027-Groups/…_PROVISIONAL) → /001_Safari with
    // _PROVISIONAL → _BALANCE (or new_suffix / new_name); optional "import" runs
    // import_group_folder on the moved folder. Dry-run unless "confirm": true.
    case 'move_group_folder': {
        agent_require_method('POST');
        require_once __DIR__ . '/dropbox_helper.php';
        if (isset($in['import']) && !is_array($in['import'])) agent_fail('import must be an object with the import_group_folder fields');
        try {
            $token = dropbox_get_access_token();
            $mp    = gi_move_plan($db, $in, $token);
        } catch (RuntimeException $e) {
            agent_fail('Dropbox error — nothing was changed: ' . $e->getMessage(), 502);
        }
        $out = ['from' => $mp['from'], 'to' => $mp['to'], 'new_name' => $mp['new_name'],
                'blocking' => $mp['blocking'], 'warnings' => $mp['warnings']];
        if ($mp['errors']) agent_fail(implode(' ', $mp['errors']), 400, ['errors' => $mp['errors']] + $out);

        // Import checked now on the new name (the folder is not in /001_Safari yet), so a move
        // is never done when the import would be refused.
        $imp = null;
        if (isset($in['import'])) {
            $imp = gi_plan($db, ['folder' => $mp['new_name']] + $in['import'], null);
            $out['import_preview'] = ['mode' => $imp['mode'], 'target_id' => $imp['target_id'] ?: null, 'values' => $imp['values'],
                                      'duplicates' => $imp['duplicates'], 'errors' => $imp['errors'],
                                      'blocking' => $imp['blocking'], 'warnings' => $imp['warnings']];
        }
        $go = !empty($in['confirm']);
        if (!$go) {
            $all = array_merge(array_column($mp['blocking'], 'message'), $imp ? array_merge($imp['errors'], array_column($imp['blocking'], 'message')) : []);
            agent_out(array_merge(['ok' => true, 'dry_run' => true], $out, ['message' => $all
                ? 'Dry run — blocked: ' . implode(' ', $all)
                : 'Dry run — nothing moved. Resend with "confirm": true to move' . ($imp ? ' and import' : '') . '.']));
        }
        if ($mp['blocking']) {
            $code = in_array('source_missing', array_column($mp['blocking'], 'code'), true) ? 404 : 409;
            agent_fail('Not moved: ' . implode(' ', array_column($mp['blocking'], 'message')), $code, $out);
        }
        if ($imp && $imp['errors']) agent_fail('Not moved — the import would fail: ' . implode(' ', $imp['errors']), 400, $out);
        if ($imp && $imp['blocking']) agent_fail('Not moved — the import would be refused: ' . implode(' ', array_column($imp['blocking'], 'message')), 409, $out);

        try {
            $out['dropbox_path'] = gi_move_folder($token, $mp['from'], $mp['to']);
        } catch (RuntimeException $e) {
            agent_fail('Dropbox move failed — nothing was changed: ' . $e->getMessage(), 502, $out);
        }
        unset($out['blocking']);
        $out = ['ok' => true, 'dry_run' => false, 'moved' => true] + $out;
        if (!$imp) agent_out($out);

        // The move stays done whatever happens to the import.
        try {
            $imp = gi_plan($db, ['folder' => $mp['new_name']] + $in['import'], $token);
            if ($imp['errors'] || $imp['blocking']) {
                throw new RuntimeException(implode(' ', array_merge($imp['errors'], array_column($imp['blocking'], 'message'))));
            }
            $rid = gi_import($db, $imp['values'], $imp['mode'], $imp['target_id']);
            $agentReqId = $rid;
            agent_out($out + ['imported' => true, 'request_id' => $rid, 'mode' => $imp['mode'],
                              'request' => agent_request_out(agent_request($db, $rid))]);
        } catch (Throwable $e) {
            agent_out(['ok' => false] + $out + ['imported' => false, 'import_error' => $e->getMessage(),
                              'error' => 'Folder moved, import failed: ' . $e->getMessage(),
                              'hint' => 'The folder is moved. Retry with import_group_folder on "' . $mp['new_name'] . '".'], 422);
        }
    }

    // ── set_request_status ───────────────────────────────────────────────────
    // Same rules as the Hub status menu (bs_set_request_status). Booked only via
    // confirm_booking; a Booked request is not changed here (rollback_booking / BackOffice).
    // Up to 50 ids, one result each; 422 if some fail. Dry-run unless "confirm": true.
    case 'set_request_status': {
        agent_require_method('POST');
        $ids = [];
        if (isset($in['request_ids'])) {
            if (!is_array($in['request_ids'])) agent_fail('request_ids must be an array of ids');
            foreach ($in['request_ids'] as $v) { if ((int)$v > 0) $ids[(int)$v] = true; }
            $ids = array_keys($ids);
        } elseif ((int)($in['request_id'] ?? 0) > 0) {
            $ids = [(int)$in['request_id']];
        }
        if (!$ids) agent_fail('request_id or request_ids is required');
        if (count($ids) > 50) agent_fail('At most 50 request_ids per call');
        if (count($ids) === 1) $agentReqId = $ids[0];

        $status = trim((string)($in['status'] ?? ''));
        if ($status === 'Booked') agent_fail('Booked is set by confirm_booking (folder + DB together), not here', 409);
        $settable = ['Inquiry', 'Quoted', 'Hot-Quoted', 'Lost', 'Cancelled', PK_STATUS];
        if ($status === PK_STATUS && !array_key_exists(PK_STATUS, STATUSES)) {
            agent_fail('Parked is not in STATUSES yet (server-only modules/leads/config.php) — ask Roberto', 409);
        }
        if (!in_array($status, $settable, true)) agent_fail('status must be one of: ' . implode(', ', $settable), 400, ['statuses' => $settable]);
        $reason = trim((string)($in['lost_reason'] ?? ''));
        // lost_note for Lost; note for Parked (a request note "Parked: …" + the timeline body)
        $note   = trim((string)($in[$status === PK_STATUS ? 'note' : 'lost_note'] ?? ($in['lost_note'] ?? '')));
        if ($status === 'Lost' && !array_key_exists($reason, bs_lost_reasons())) {
            agent_fail('lost_reason is required for Lost', 400, ['lost_reasons' => array_keys(bs_lost_reasons_offered())]);
        }
        $opt     = ['allowed' => $settable, 'from_booked' => []];
        $dry     = empty($in['confirm']);
        $codeMap = ['not_found' => 404, 'booked' => 409, 'park_from' => 409, 'park_to' => 409];

        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("SELECT id, customer_name, practice_code, status, lost_reason, lost_note FROM requests WHERE id IN ($ph)");
        $st->execute($ids);
        $info = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $info[(int)$r['id']] = $r;

        if (!$dry) tl_schema($db);   // no DDL inside the transactions below
        // Each request on its own: a failure doesn't stop the others.
        $results = []; $failCodes = [];
        foreach ($ids as $rid) {
            $r   = $info[$rid] ?? [];
            $row = ['id' => $rid, 'ok' => false, 'customer_name' => $r['customer_name'] ?? null,
                    'folder' => $r['practice_code'] ?? null, 'current_status' => $r['status'] ?? null,
                    'new_status' => $status, 'lost_reason' => $status === 'Lost' ? $reason : null];
            $c = bs_status_check($db, $rid, $status, $reason, $opt);
            $reChange = $c['ok'] && bs_lost_reason_changes($c, $status, $reason, $note);   // Lost → Lost, new reason / note
            if ($c['ok'] && !$dry && ($c['changed'] || $reChange)) {
                $db->beginTransaction();
                try {
                    $c = bs_set_request_status($db, $rid, $status, $reason, $note, (int)$agentUser['id'], $opt);
                    $c['ok'] ? $db->commit() : $db->rollBack();
                } catch (Throwable $e) {
                    $db->rollBack();
                    $c = ['ok' => false, 'error' => $e->getMessage(), 'error_code' => 'db'];
                }
            }
            if (!$c['ok']) {
                $results[]   = $row + ['error_code' => $c['error_code'], 'error' => $c['error']];
                $failCodes[] = $codeMap[$c['error_code']] ?? 422;
                continue;
            }
            $row['ok'] = true;
            if (!$c['changed'] && !$reChange) { $results[] = $row + ['unchanged' => true]; continue; }
            if ($reChange) $row['lost_reason_was'] = ($r['lost_reason'] ?? '') !== '' ? $r['lost_reason'] : null;
            $fx = bs_status_effects($r, $status, $reason, $note);
            if ($fx['reopen'] !== null) {
                $row['reopen']              = $fx['reopen'];
                $row['lost_reason_removed'] = $fx['lost_reason_removed'];
                $row['lost_note_removed']   = $fx['lost_note_removed'];
            }
            $results[] = $row + [$dry ? 'effects' : 'done' => $fx['effects']];
        }

        $nFail    = count($failCodes);
        $nSame    = count(array_filter($results, fn($x) => !empty($x['unchanged'])));
        $nChange  = count($results) - $nFail - $nSame;
        $httpCode = !$nFail ? 200 : (count($ids) === 1 ? $failCodes[0] : 422);
        agent_out(['ok' => !$nFail, 'dry_run' => $dry, 'status' => $status,
                   $dry ? 'to_change' : 'changed' => $nChange, 'unchanged' => $nSame, 'failed' => $nFail,
                   'results' => $results,
                   'reopen_rule' => 'Leaving Lost clears lost_reason and lost_note (as the Hub status menu); the "Marked Lost" request note and the status_change timeline event stay as history. Lost on a request already Lost changes only lost_reason / lost_note (request note + timeline event).',
                   'parked_rule' => 'Parked from Inquiry / Quoted / Hot-Quoted / Lost only; out of Parked to Inquiry / Quoted / Hot-Quoted / Lost (or Booked via confirm_booking). A client mail about that file (folder name in the subject, same thread, or a direct client\'s own address — never the agency address alone), dated after parked_wake_after, or a timeline note wakes it up by itself (back to parked_from) — only when PARKED_AUTOWAKE_LIVE is on (off since 21 Nov 2026: those mails are listed in parked_wakeups possible_wakeups, wake by hand).']
                  + ($dry ? ['message' => 'Dry run — nothing changed. Resend with "confirm": true.'] : []), $httpCode);
    }

    // ── reassign_request ─────────────────────────────────────────────────────
    // Change the seller (includes/reassign_service.php, shared with request_edit.php). Up to 50 ids,
    // one result each; 422 if some fail. Dry-run unless "confirm": true.
    case 'reassign_request': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/reassign_service.php';
        $ids = agent_request_ids($in);
        if (count($ids) === 1) $agentReqId = $ids[0];
        $who = isset($in['agent_id']) && (string)$in['agent_id'] !== '' ? $in['agent_id'] : ($in['agent'] ?? '');
        $ag  = ra_agent_resolve($db, $who);
        if (!$ag['ok']) agent_fail($ag['error'], $ag['code'], $ag['candidates'] ? ['candidates' => $ag['candidates']] : []);
        $dry = empty($in['confirm']);
        // notify_agent (alias notify) omitted → true, except for Roberto (agent 14) (Roberto, 23 Nov 2026).
        require_once __DIR__ . '/notifications.php';
        $newAgId  = (int)$ag['agent']['id'];
        $explicit = agent_bool_or_null($in, 'notify_agent') ?? agent_bool_or_null($in, 'notify');
        $doNotify = $newAgId !== NOTIFY_OWNER_AGENT_ID && ($explicit ?? notify_default_for_agent($newAgId));
        $notifyTo = notify_agent_contact($db, $newAgId)['email'] ?? '';
        $opt = ['dry_run' => $dry, 'notify' => $doNotify, 'retag_folder' => !empty($in['retag_folder']),
                'allow_booked' => !empty($in['allow_booked']), 'note' => trim((string)($in['note'] ?? '')),
                'editor_user_id' => (int)$agentUser['id']];
        if (!$dry) tl_schema($db);
        $results = []; $failCodes = [];
        foreach ($ids as $rid) {
            try {
                $res = bs_reassign_request($db, $rid, (int)$ag['agent']['id'], $opt);
            } catch (Throwable $e) {
                $res = ['ok' => false, 'id' => $rid, 'code' => 500, 'error' => $e->getMessage()];
            }
            if (!$res['ok']) $failCodes[] = (int)($res['code'] ?? 422);
            unset($res['code']);
            if ($dry) unset($res['folder_rename'], $res['notify']);
            $results[] = $res;
        }
        $nFail = count($failCodes);
        $nSame = count(array_filter($results, fn($x) => !empty($x['unchanged'])));
        agent_out(['ok' => !$nFail, 'dry_run' => $dry, 'agent_to' => $ag['agent'],
                   'will_notify' => $doNotify && $notifyTo !== '', 'notify_to' => $notifyTo !== '' ? $notifyTo : null,
                   'notify_reason' => $doNotify ? ($notifyTo === '' ? 'no_email' : null)
                                    : ($newAgId === NOTIFY_OWNER_AGENT_ID ? 'agent_is_roberto' : 'explicit_false'),
                   $dry ? 'to_change' : 'changed' => count($results) - $nFail - $nSame, 'unchanged' => $nSame, 'failed' => $nFail,
                   'results' => $results]
                  + ($dry ? ['message' => 'Dry run — nothing changed. Resend with "confirm": true.'] : []),
                  !$nFail ? 200 : (count($ids) === 1 ? $failCodes[0] : 422));
    }

    // ── notify_request_agent ─────────────────────────────────────────────────
    // Resend the "new request assigned" mail to the request's seller (notifications.php, same mail as
    // create_request). Refused for Roberto (agent 14) and for a seller without e-mail. Dry-run unless "confirm": true.
    case 'notify_request_agent': {
        agent_require_method('POST');
        require_once __DIR__ . '/notifications.php';
        $r    = agent_request($db, $in['request_id'] ?? 0);
        $agId = (int)($r['agent_id'] ?? 0);
        $c    = notify_agent_contact($db, $agId);
        if (!$c) agent_fail('Request ' . $r['id'] . ' has no seller — assign one with reassign_request', 400);
        if ($agId === NOTIFY_OWNER_AGENT_ID) agent_fail('The seller is Roberto (agent ' . NOTIFY_OWNER_AGENT_ID . ') — he is never notified', 400);
        if ($c['email'] === '') agent_fail('Agent ' . $c['name'] . ' (' . $agId . ') has no e-mail address — notification not possible', 400);
        $note = trim((string)($in['note'] ?? ''));
        $mail = notify_new_request_mail($db, (int)$r['id'], $c['name'], (string)$r['customer_name'], $note);
        $base = ['request_id' => (int)$r['id'], 'agent' => ['id' => $agId, 'name' => $c['name']], 'to' => $c['email'],
                 'subject' => $mail['subject']];
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true] + $base + ['body' => $mail['body'],
                       'message' => 'Dry run — nothing sent. Resend with "confirm": true.']);
        }
        $n = notify_agent_new_request($db, $agId, 0, (int)$r['id'], (string)$r['customer_name'],
                                      (string)$r['practice_code'], true, $note);
        if (empty($n['sent'])) agent_fail('Notification not sent: ' . ($n['error'] ?? $n['reason'] ?? 'unknown'), 502, ['notify' => $n]);
        tl_schema($db);
        timeline_log((int)$r['id'], 'note', 'Notification sent to ' . $c['name'],
                     ['body' => 'New request mail resent to ' . $c['email'] . ($note !== '' ? "\nNote: " . $note : ''),
                      'refs' => ['agent_to' => $agId]]);
        agent_out(['ok' => true, 'sent' => true] + $base);
    }

    // ── pipeline_list ────────────────────────────────────────────────────────
    // The Pipeline board as data (includes/pipeline_service.php, shared with pipeline.php).
    case 'pipeline_list': {
        require_once __DIR__ . '/includes/pipeline_service.php';
        $f = ['limit' => max(1, min(200, (int)($in['limit'] ?? 200)))];
        $agent = trim((string)($in['agent'] ?? ''));
        if ($agent !== '' && $agent !== '0') {
            require_once __DIR__ . '/includes/reassign_service.php';
            $ag = ra_agent_resolve($db, $agent);
            if (!$ag['ok']) agent_fail($ag['error'], $ag['code'], $ag['candidates'] ? ['candidates' => $ag['candidates']] : []);
            $f['agent_id'] = (int)$ag['agent']['id'];
        }
        $channel = strtolower(trim((string)($in['channel'] ?? '')));
        if ($channel !== '') {
            if (!in_array($channel, ['agency', 'direct', 'sb', 'other'], true)) agent_fail('channel must be agency, direct, sb or other');
            $f['channel'] = $channel;
        }
        if (isset($in['year']) && (string)$in['year'] !== '') {
            if (!preg_match('/^\d{4}$/', (string)$in['year'])) agent_fail('year must be YYYY');
            $f['year'] = (int)$in['year'];
        }
        // Parked: off the board unless include_parked=1 (or column=parked), then an extra "parked" column.
        $cols = array_values(array_filter(array_map('trim', explode(',', strtolower((string)($in['column'] ?? '')))), 'strlen'));
        $f['include_parked'] = !empty($in['include_parked']) || in_array('parked', $cols, true);
        if ($cols) {
            $bad = array_diff($cols, array_keys(pl_columns(true)));
            if ($bad) agent_fail('column must be one of: ' . implode(', ', array_keys(pl_columns(true))), 400);
            $f['columns'] = $cols;
        }
        if (isset($in['stale_days']) && (string)$in['stale_days'] !== '') {
            if (!ctype_digit((string)$in['stale_days'])) agent_fail('stale_days must be a whole number of days');
            $f['stale_days'] = (int)$in['stale_days'];
        }
        $res = pl_fetch($db, $f, true);
        agent_out(['ok' => true, 'filters' => $f, 'columns' => $res['columns'], 'count' => count($res['cards']),
                   'total' => $res['total'], 'cards' => $res['cards']]);
    }

    // ── pipeline_move ────────────────────────────────────────────────────────
    // Same effects as a drag & drop on the board (pl_move). Up to 50 ids. Dry-run unless "confirm": true.
    case 'pipeline_move': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/pipeline_service.php';
        $ids = agent_request_ids($in);
        if (count($ids) === 1) $agentReqId = $ids[0];
        $col = strtolower(trim((string)($in['column'] ?? '')));
        if (!isset(pl_columns(true)[$col])) agent_fail('column must be one of: ' . implode(', ', array_keys(pl_columns(true))), 400);
        if ($col === 'parked' && !array_key_exists(PK_STATUS, STATUSES)) {
            agent_fail('Parked is not in STATUSES yet (server-only modules/leads/config.php) — ask Roberto', 409);
        }
        $dry = empty($in['confirm']);
        if (!$dry) tl_schema($db);
        $results = []; $failCodes = [];
        foreach ($ids as $rid) {
            $res = pl_move($db, $rid, $col, ['dry_run' => $dry, 'refuse_lost' => true, 'user_id' => (int)$agentUser['id']]);
            if (!$res['ok']) $failCodes[] = (int)($res['code'] ?? 422);
            unset($res['code']);
            $results[] = $res;
        }
        $nFail = count($failCodes);
        $nSame = count(array_filter($results, fn($x) => !empty($x['unchanged'])));
        agent_out(['ok' => !$nFail, 'dry_run' => $dry, 'column' => $col,
                   $dry ? 'to_change' : 'changed' => count($results) - $nFail - $nSame, 'unchanged' => $nSame, 'failed' => $nFail,
                   'results' => $results,
                   'rule' => 'Status follows the column (new/wip → Inquiry, quoted → Quoted, hot → Hot-Quoted, parked → Parked); booked (CONFIRMED) only moves the card and never books (confirm_booking). Booked / Cancelled keep their status (and cannot be parked); Lost is refused except column parked (reopen + park). Out of parked: the status of the target column.']
                  + ($dry ? ['message' => 'Dry run — nothing changed. Resend with "confirm": true.'] : []),
                  !$nFail ? 200 : (count($ids) === 1 ? $failCodes[0] : 422));
    }

    // ── parked_wakeups ───────────────────────────────────────────────────────
    // Last automatic wake-ups / auto-closes of Parked requests + what the next auto-close would do + "Possibili risvegli"
    // (agency mails naming no Parked file) + what the next mail wake-up run would do (dry run) (parked_service.php).
    case 'parked_wakeups': {
        $limit = max(1, min(200, (int)($in['limit'] ?? 30)));
        $days  = max(1, min(90, (int)($in['days'] ?? 14)));
        $plan  = pk_autoclose($db, false);   // report only: what the daily run would close now
        $cnt   = (int)$db->query("SELECT COUNT(*) FROM requests WHERE status = 'Parked'")->fetchColumn();
        $ids   = array_values(array_filter(array_map('intval', is_array($in['ids'] ?? null) ? $in['ids'] : explode(',', (string)($in['ids'] ?? '')))));
        $next  = pk_wake_from_mail($db, ['dry_run' => true, 'ids' => $ids]);   // nothing written
        agent_out(['ok' => true, 'parked_now' => $cnt, 'autoclose_live' => pk_autoclose_live(), 'autowake_live' => pk_autowake_live(), 'stale_days' => pk_stale_days(),
                   'events' => pk_recent_events($db, $limit, $days), 'would_close' => $plan['closed'],
                   'would_wake' => $next['woken'], 'possible_wakeups' => pk_possible_wakeups($db, min($days, PK_WAKE_LOOKBACK_DAYS))]);
    }

    // ── list_standard_programs ───────────────────────────────────────────────
    case 'list_standard_programs': {
        $groups = [];
        $off = bs_std_programs_disabled();
        foreach (bs_std_programs() as $g => $progs) {
            $list = [];
            foreach ($progs as $label => $files) {
                $dst = [];
                foreach ($files as $f) $dst[] = $f['dst'];
                $row = ['program' => $label, 'files' => $dst];
                if (isset($off[$label])) $row['disabled'] = $off[$label];
                $list[] = $row;
            }
            $groups[] = ['group' => $g, 'programs' => $list];
        }
        agent_out(['ok' => true, 'groups' => $groups, 'destinations' => array_keys(bs_confirm_destinations())]);
    }

    // ── copy_program ─────────────────────────────────────────────────────────
    case 'copy_program': {
        agent_require_method('POST');
        $r = agent_request($db, $in['request_id'] ?? 0);
        $programs = isset($in['programs']) && is_array($in['programs']) ? $in['programs']
                  : (isset($in['program']) ? [(string)$in['program']] : []);
        // with_word (default false, 9 Dec 2026): Calc only — the client programme Word is made by ITI.
        $res = bs_copy_programs($db, (int)$r['id'], (string)($in['prognum'] ?? ''), $programs, agent_bool_or_null($in, 'with_word') === true);
        if (!$res['ok']) agent_fail($res['msg']);
        if ($res['unknown'] || $res['missing'] || $res['disabled']) {
            agent_out(array_merge(['ok' => false, 'error' => 'Some programs were not copied: ' . $res['summary']], $res), 422);
        }
        agent_out($res);
    }

    // ── confirm_preview / confirm_booking ────────────────────────────────────
    case 'confirm_preview':
    case 'confirm_booking': {
        agent_require_method('POST');
        $r    = agent_request($db, $in['request_id'] ?? 0);
        $plan = bs_confirm_plan($db, (int)$r['id'], agent_confirm_input($in));
        if (!$plan['found']) agent_fail($plan['error'], 400);
        if ($plan['errs']) agent_fail('Invalid confirm data', 400, ['errors' => $plan['errs']]
            + ($plan['lost'] !== null && !$plan['reopen_lost'] ? ['hint' => 'The request is Lost: resend with "reopen_lost": true to reopen it (Lost → Quoted) and confirm'] : []));

        $checks = bs_confirm_checks($plan);
        // Checks that block an API confirm unless "force": true.
        $blocking = [];
        foreach ($checks as $c) {
            if (in_array(strtolower((string)$c['level']), ['error', 'fail', 'red'], true)) $blocking[] = $c['msg'];
        }
        if ($plan['block'] && !in_array($plan['block_msg'], $blocking, true)) $blocking[] = $plan['block_msg'];
        $preview = [
            'request_id'   => (int)$r['id'],
            'current'      => $plan['old_folder'],
            'new_name'     => bs_confirm_display_name($plan),
            'grp'          => $plan['grp_action'],
            'grp_code'     => $plan['grp_code'],
            'grp_program'  => $plan['grp_program'],
            'grp_program_source' => $plan['grp_program_source'] ?: null,   // field | folder | calc
            'existing_grps'=> $plan['grps'],
            'other_programme_grps' => $plan['grps_other'],
            'grp_rename'   => $plan['grp_rename'],   // ADD: {from, to, request_id} → rename_folder scope group
            'grp_main'     => $plan['grp_main'],
            'destination'  => $plan['dest_value'],
            'start_date'   => $plan['pd']['start_date'],
            'end_date'     => $plan['pd']['end_date'],
            'checks'       => $checks,
            'blocking'     => $blocking,
            'reopen'       => $plan['lost'] !== null ? 'Lost (' . $plan['lost'] . ') → Quoted, then confirmed' : null,
            // Confirmed itinerary program: current (already marked) / auto (marked by the confirm) / candidates (pass program_id).
            'iti_programs' => (function () use ($db, $r) {
                $ip = bs_confirm_programs($db, (int)$r['id']);
                $brief = function ($p) { return $p ? ['id' => $p['id'], 'title' => $p['title'], 'kind' => $p['kind'], 'calc_file' => $p['calc_file'], 'made_at' => $p['made_at']] : null; };
                return ['current' => $brief($ip['current']), 'auto' => $brief($ip['auto']), 'candidates' => array_map($brief, $ip['candidates'])];
            })(),
        ];
        // Booking-team email as it will be after the confirm, with the edits in "email"
        // (same keys as send_booking_email); "email": {"send": true} sends it on confirm.
        $mailEdit = is_array($in['email'] ?? null) ? $in['email'] : [];
        $mailSend = !empty($mailEdit['send']);
        if ($plan['grp_action'] === 'ADD')        { $pFolder = $plan['member_name']; $pGroup = $plan['grp_main']; }
        elseif ($plan['grp_action'] === 'CREATE') { $pFolder = $plan['sub_name'];    $pGroup = (string)$plan['new_name']; }
        else                                      { $pFolder = $plan['new_name'];    $pGroup = ''; }
        $preview['email']      = agent_booking_email($db, $r, $plan['grp_action'], (string)$pFolder, (string)$pGroup, $mailEdit);
        $preview['email_send'] = $mailSend;
        if ($agentAction === 'confirm_preview') agent_out(array_merge(['ok' => true], $preview));

        // confirm_booking
        if ($mailSend && !$preview['email']['to']) agent_fail('Booking email: no valid To addresses', 400, $preview);
        if (empty($in['confirm'])) {
            agent_out(array_merge(['ok' => true, 'dry_run' => true,
                'message' => 'Dry run — nothing moved' . ($mailSend ? ', no email sent' : '') . '. Resend with "confirm": true to confirm'
                           . ($mailSend ? ' and send the booking email.' : '.')], $preview));
        }
        $force = !empty($in['force']);
        if ($blocking && !$force) {
            agent_fail('Confirmation blocked — fix the issues or resend with "force": true', 409, $preview);
        }
        $res = bs_confirm_commit($db, $plan, $force);
        if (!$res['ok']) agent_fail($res['msg'], 409, $preview);
        $out = ['ok' => true, 'dry_run' => false, 'message' => $res['msg'], 'folder' => $res['folder'],
                'group_folder' => $res['group_folder'], 'dropbox_path' => $res['dropbox_path'],
                'status' => 'Booked', 'checks' => $checks, 'commission_split' => $res['commission_split'] ?? null,
                'iti_confirmed' => $res['iti_confirmed'] ?? null];
        if ($mailSend) {
            // Rebuilt from the confirmed folder names; a mail failure does not undo the confirm.
            $email = agent_booking_email($db, $r, $plan['grp_action'], (string)$res['folder'], (string)$res['group_folder'], $mailEdit);
            $sent  = agent_booking_email_send((int)$r['id'], $email);
            $out['email'] = $email;
            $out['email_sent'] = $sent['success'];
            if (!$sent['success']) {
                $out['email_error'] = $sent['message'];
                $out['message'] .= ' Booking email NOT sent — retry with send_booking_email.';
            }
        }
        agent_out($out);
    }

    // ── send_booking_email ───────────────────────────────────────────────────
    case 'send_booking_email': {
        agent_require_method('POST');
        $r = agent_request($db, $in['request_id'] ?? 0);
        if (($r['status'] ?? '') !== 'Booked') agent_fail('Request is not Booked — confirm it first', 409);

        // Which template variant: from the confirm snapshot (ADD → group variant).
        $pre   = json_decode((string)($r['pre_confirm_json'] ?? ''), true);
        $mact  = strtoupper((string)(is_array($pre) ? ($pre['action'] ?? 'NONE') : 'NONE'));
        $email = agent_booking_email($db, $r, $mact, trim($r['practice_code'] ?? ''), trim($r['group_folder'] ?? ''), $in);
        if (!$email['to']) agent_fail('No valid To addresses', 400, ['email' => $email]);

        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true,
                       'message' => 'Dry run — not sent. Resend with "confirm": true to send.', 'email' => $email]);
        }
        $res = agent_booking_email_send((int)$r['id'], $email);
        if (!$res['success']) agent_fail($res['message'], 502, ['email' => $email]);
        agent_out(['ok' => true, 'dry_run' => false, 'message' => 'Sent', 'email' => $email]);
    }

    // ── get_rates ────────────────────────────────────────────────────────────
    // Program prices from the Calc template (per pax sheet) + flight routes and
    // activities/transfers (sale + cost) valid on `date` (default today).
    case 'get_rates': {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['date'] ?? '')) ? $in['date'] : date('Y-m-d');
        $out  = ['ok' => true, 'date' => $date];
        $prog = trim((string)($in['program'] ?? ''));
        if ($prog !== '') {
            require_once __DIR__ . '/dropbox_helper.php';
            try { $out['program'] = array_merge(['program' => $prog], calc_program_prices(dropbox_get_access_token(), $prog)); }
            catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        }
        // q (alias search) filters both lists; route / activity filter one list each. Every word must match.
        $any = trim((string)($in['q'] ?? $in['search'] ?? ''));
        $rq  = trim((string)($in['route'] ?? '')) !== '' ? trim((string)$in['route']) : $any;
        $aq  = trim((string)($in['activity'] ?? '')) !== '' ? trim((string)$in['activity']) : $any;
        $out['filter']     = ['route' => $rq, 'activity' => $aq];
        $out['flights']    = calc_flight_rates($db, $rq, $date);
        $out['activities'] = calc_activity_rates($db, $aq, $date);
        agent_out($out);
    }

    // ── update_rate ──────────────────────────────────────────────────────────
    // Change one rate row: flight (flight_routes), activity (activity_rates) or jeep
    // (jeep_rates). Fields: cost (what we pay), sale (price to agency), valid_from,
    // valid_to, active, notes. Dry-run (before/after) unless "confirm": true.
    case 'update_rate': {
        agent_require_method('POST');
        calc_rates_schema($db);
        $types = [
            'flight'   => ['table' => 'flight_routes',  'cols' => ['cost' => 'rate_pax', 'sale' => 'sale_pax', 'valid_from' => 'valid_from', 'valid_to' => 'valid_to', 'active' => 'active', 'notes' => 'notes'], 'name' => 'route_name'],
            'activity' => ['table' => 'activity_rates', 'cols' => ['cost' => 'rate',     'sale' => 'sale',     'valid_from' => 'valid_from', 'valid_to' => 'valid_to', 'active' => 'active', 'notes' => 'notes'], 'name' => 'name'],
            'jeep'     => ['table' => 'jeep_rates',     'cols' => ['cost' => 'rate',                           'valid_from' => 'valid_from', 'valid_to' => 'valid_to',                     'notes' => 'notes'], 'name' => 'type'],
        ];
        $type = (string)($in['type'] ?? '');
        if (!isset($types[$type])) agent_fail('type must be flight, activity or jeep');
        $cfg = $types[$type];
        $rid = (int)($in['id'] ?? 0);
        $st = $db->prepare('SELECT * FROM ' . $cfg['table'] . ' WHERE id = ?');
        $st->execute([$rid]);
        $before = $st->fetch(PDO::FETCH_ASSOC);
        if (!$before) agent_fail(ucfirst($type) . ' rate ' . $rid . ' not found (ids: get_rates)', 404);

        $set = []; $args = []; $after = $before;
        foreach ($cfg['cols'] as $field => $col) {
            if (!array_key_exists($field, $in)) continue;
            $v = $in[$field];
            if ($field === 'cost' || $field === 'sale') {
                if ($v === null || $v === '') { if ($field === 'cost') agent_fail('cost cannot be empty'); $v = null; }
                elseif (!is_numeric($v) || (float)$v < 0) agent_fail($field . ' must be a number ≥ 0');
                else $v = round((float)$v, 2);
            } elseif ($field === 'valid_from' || $field === 'valid_to') {
                if ($v === null || $v === '') { if ($field === 'valid_from') agent_fail('valid_from cannot be empty'); $v = null; }
                elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v)) agent_fail($field . ' must be YYYY-MM-DD');
            } elseif ($field === 'active') {
                $v = !empty($v) ? 1 : 0;
            } else {
                $v = mb_substr(trim((string)$v), 0, 200);
            }
            $set[] = $col . ' = ?'; $args[] = $v; $after[$col] = $v;
        }
        if (!$set) agent_fail('Nothing to change — give cost, sale, valid_from, valid_to, active or notes', 400, ['fields' => array_keys($cfg['cols'])]);

        $summary = function (array $r) use ($cfg) {
            $out = ['id' => (int)$r['id'], 'name' => $r[$cfg['name']] ?? ''];
            foreach ($cfg['cols'] as $field => $col) $out[$field] = $r[$col] ?? null;
            return $out;
        };
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'type' => $type, 'before' => $summary($before), 'after' => $summary($after),
                       'message' => 'Dry run — nothing saved. Resend with "confirm": true to save.']);
        }
        $args[] = $rid;
        $db->prepare('UPDATE ' . $cfg['table'] . ' SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($args);
        $st->execute([$rid]);
        agent_out(['ok' => true, 'dry_run' => false, 'type' => $type, 'before' => $summary($before), 'after' => $summary($st->fetch(PDO::FETCH_ASSOC))]);
    }

    // ── replace_flight_rates ─────────────────────────────────────────────────
    // Replace the whole flight_routes table with a new price list. The old rows are
    // returned (and kept in the audit log) as a backup. Dry-run unless "confirm": true.
    // routes: [{route, origin, destination, airline?, cost, sale?, valid_from, valid_to?, notes?}, …]
    case 'replace_flight_rates': {
        agent_require_method('POST');
        calc_rates_schema($db);
        $routes = isset($in['routes']) && is_array($in['routes']) ? $in['routes'] : [];
        if (!$routes) agent_fail('routes is required');
        $rows = agent_flight_rate_rows($routes);
        $old = $db->query('SELECT * FROM flight_routes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'delete' => count($old), 'insert' => count($rows),
                       'message' => 'Dry run — nothing changed. Resend with "confirm": true to replace the table.']);
        }
        $db->beginTransaction();
        try {
            $db->exec('DELETE FROM flight_routes');
            $ins = $db->prepare('INSERT INTO flight_routes (route_name, origin, destination, airline, valid_from, valid_to, rate_pax, sale_pax, active, notes)
                                 VALUES (?,?,?,?,?,?,?,?,1,?)');
            foreach ($rows as $row) $ins->execute($row);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        agent_out(['ok' => true, 'dry_run' => false, 'deleted' => count($old), 'inserted' => count($rows),
                   'flights' => calc_flight_rates($db, '', date('Y-m-d')), 'old_rows_backup' => $old]);
    }

    // Add flight rates to the price list (other rows untouched; same route + valid_from = skipped).
    // routes: as replace_flight_rates. Dry-run unless "confirm": true.
    case 'add_flight_rates': {
        agent_require_method('POST');
        calc_rates_schema($db);
        $routes = isset($in['routes']) && is_array($in['routes']) ? $in['routes'] : [];
        if (!$routes) agent_fail('routes is required');
        $rows = agent_flight_rate_rows($routes);
        $chk = $db->prepare('SELECT id FROM flight_routes WHERE route_name = ? AND valid_from = ?');
        $new = []; $skip = [];
        foreach ($rows as $row) {
            $chk->execute([$row[0], $row[4]]);
            if ($id = $chk->fetchColumn()) $skip[] = ['route' => $row[0], 'valid_from' => $row[4], 'existing_id' => (int)$id];
            else $new[] = $row;
        }
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'insert' => count($new), 'skipped' => $skip,
                       'message' => 'Dry run — nothing changed. Resend with "confirm": true.']);
        }
        $ins = $db->prepare('INSERT INTO flight_routes (route_name, origin, destination, airline, valid_from, valid_to, rate_pax, sale_pax, active, notes)
                             VALUES (?,?,?,?,?,?,?,?,1,?)');
        foreach ($new as $row) $ins->execute($row);
        agent_out(['ok' => true, 'dry_run' => false, 'inserted' => count($new), 'skipped' => $skip]);
    }

    // ── fill_calc ────────────────────────────────────────────────────────────
    // Fill the booking's *_Calc.xlsx server-side with the house rules; dry-run
    // (built + verified on a copy) unless "confirm": true.
    case 'fill_calc': {
        agent_require_method('POST');
        $r = agent_request($db, $in['request_id'] ?? 0);
        require_once __DIR__ . '/dropbox_helper.php';
        try {
            $res = calc_fill($db, $in, !empty($in['confirm']));
        } catch (DomainException $e) {   // only arrival / departure: several pax sheets, title not found
            agent_fail($e->getMessage(), 422);
        } catch (InvalidArgumentException $e) {
            agent_fail($e->getMessage(), 400);
        } catch (RuntimeException $e) {
            agent_fail($e->getMessage(), stripos($e->getMessage(), 'changed in Dropbox') !== false ? 409 : 502);
        }
        if (empty($res['verify']['passed'])) {
            $res['ok'] = false;
            $res['error'] = 'Verification found errors — see verify.checks.';
            agent_out($res, 422);
        }
        agent_out($res);
    }

    // ── read_calc ────────────────────────────────────────────────────────────
    // Read-only: the booking's Calc as data (days, guests, arrival/departure,
    // prices, Dropbox rev). 422 when the Calc is not finalised (several pax
    // sheets, none marked CONF) or is a group calc.
    case 'read_calc': {
        $r = agent_request($db, $in['request_id'] ?? 0);
        require_once __DIR__ . '/dropbox_helper.php';
        try {
            $res = calc_read_request($db, (int)$r['id'], (string)($in['file'] ?? ''), (string)($in['sheet'] ?? ''));
        } catch (InvalidArgumentException $e) {
            agent_fail($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            agent_fail($e->getMessage(), 502);
        }
        agent_out(array_merge(['ok' => true], $res));
    }

    // ── booking_check ────────────────────────────────────────────────────────
    // Read-only: what had to be booked (Calc → services) and the evidence saved
    // in invoices/ + bookings/. The Cowork skill booking-check matches them.
    case 'booking_check': {
        $r = agent_request($db, $in['request_id'] ?? 0);
        require_once __DIR__ . '/dropbox_helper.php';
        require_once __DIR__ . '/includes/booking_check.php';
        try {
            $res = bc_request($db, (int)$r['id'], (string)($in['file'] ?? ''), (string)($in['sheet'] ?? ''));
        } catch (InvalidArgumentException $e) {
            agent_fail($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            agent_fail($e->getMessage(), 502);
        }
        if (array_filter($res['evidence'], fn($e) => $e['ext'] === 'xls' && !$e['old'])) {   // old .xls: cell text from the gate's reader
            require_once __DIR__ . '/includes/booking_gate_service.php';
            bg_evidence_xls_text($res);
        }
        agent_out(array_merge(['ok' => true], $res));
    }

    // ── Booking gate (includes/booking_gate_service.php) ─────────────────────
    // gate_status: latest run, state (none|queued|running|passed|stale|blocked|error|overridden), blocking[], warnings[].
    case 'gate_status': {
        $r = agent_request($db, $in['request_id'] ?? 0);
        require_once __DIR__ . '/dropbox_helper.php';
        require_once __DIR__ . '/includes/booking_gate_service.php';
        $res = bg_status_out($db, (int)$r['id'], ['agent_api' => true] + $agentUser, !isset($in['stale']) || !empty($in['stale']));
        unset($res['can_override']);   // the force unlock is not available through the API
        agent_out($res);
    }

    // gate_run: queue a booking check (documents read by the cron worker). Dry-run unless "confirm": true.
    case 'gate_run': {
        agent_require_method('POST');
        $r = agent_request($db, $in['request_id'] ?? 0);
        require_once __DIR__ . '/dropbox_helper.php';
        require_once __DIR__ . '/includes/booking_gate_service.php';
        $cur = bg_status_out($db, (int)$r['id'], [], false);
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'request_id' => (int)$r['id'], 'folder' => $cur['folder'], 'current' => $cur['run'],
                       'message' => 'Dry run — nothing queued. Resend with "confirm": true to start the booking check.']);
        }
        try {
            $run = bg_start_run($db, (int)$r['id'], (int)$agentUser['id'], 'api', null);
        } catch (InvalidArgumentException $e) {
            agent_fail($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            agent_fail($e->getMessage(), 502);
        }
        agent_out(['ok' => true, 'dry_run' => false, 'request_id' => (int)$r['id'], 'run_id' => (int)$run['id'], 'state' => $run['state'],
                   'existing' => !empty($run['existing']), 'docs_total' => (int)$run['docs_total'], 'docs_done' => (int)$run['docs_done'],
                   'hint' => 'Poll gate_status: the documents are read by the cron worker (cron_booking_gate.php).']);
    }

    // ── ITI programmes: list / texts to translate / save translations ────────
    case 'iti_programs': {
        $q = trim((string)($in['q'] ?? ''));
        $lead = (int)($in['lead_request_id'] ?? $in['request_id'] ?? 0);
        $sql = "SELECT id, program_type, title_it, title_en, display_language, duration_days, status, is_published, public_token, lead_request_id
                  FROM iti_programs WHERE status <> 'cancelled'";
        $args = [];
        if ($q !== '') { $sql .= " AND (title_it LIKE ? OR title_en LIKE ? OR ref_number LIKE ?)"; $l = '%' . $q . '%'; array_push($args, $l, $l, $l); }
        if (!empty($in['type'])) { $sql .= " AND program_type = ?"; $args[] = $in['type']; }
        if ($lead > 0) { $sql .= " AND lead_request_id = ?"; $args[] = $lead; $agentReqId = $lead; }
        $st = $db->prepare($sql . " ORDER BY updated_at DESC LIMIT 100");
        $st->execute($args);
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = ['id' => (int)$r['id'], 'type' => $r['program_type'], 'title' => $r['title_it'] ?: $r['title_en'],
                       'lead_request_id' => $r['lead_request_id'] ? (int)$r['lead_request_id'] : null,
                       'language' => $r['display_language'], 'days' => (int)$r['duration_days'], 'status' => $r['status'],
                       'published' => (bool)$r['is_published'],
                       'public_url' => $r['is_published'] && $r['public_token']
                           ? 'https://hub.savannahexplorers.com/modules/iti/itinerary.php?token=' . $r['public_token'] : null];
        }
        agent_out(['ok' => true, 'programs' => $rows]);
    }

    // ── Confirmed itinerary program of a request (iti_confirmed_service.php) ──
    // GET: request_id → confirmed + programs. POST: program_id (mark) or "unset": true (remove the mark)
    // or program_id + "restore": true (no longer an older version); dry-run unless confirm.
    case 'iti_confirmed_program': {
        require_once __DIR__ . '/../iti/includes/iti_confirmed_service.php';
        $r = agent_request($db, $in['request_id'] ?? 0);
        $rid = (int)$r['id'];
        $agentReqId = $rid;
        $progs = iti_conf_programs($db, $rid);
        $conf  = iti_conf_get($db, $rid, $progs);
        $pid   = (int)($in['program_id'] ?? 0);
        $unset = !empty($in['unset']);
        $restore = !empty($in['restore']);
        if ($restore) {
            agent_require_method('POST');
            if (!$pid || $unset) agent_fail('restore: pass program_id (and not unset)', 400);
            $go = !empty($in['confirm']);
            try { $res = iti_conf_restore($db, $rid, $pid, 'agent', $go); }
            catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400, ['programs' => $progs]); }
            if ($res['was_superseded_by'] === null) $msg = 'Program #' . $pid . ' is not an older version: nothing to restore.';
            else $msg = $go ? 'Program #' . $pid . ' is active again.' : 'Dry run — nothing saved. Resend with "confirm": true.';
            agent_out(['ok' => true, 'dry_run' => !$go, 'request_id' => $rid] + $res
                      + ['message' => $msg, 'programs' => $go ? iti_conf_programs($db, $rid) : $progs]);
        }
        if (!$pid && !$unset) agent_out(['ok' => true, 'request_id' => $rid, 'confirmed' => $conf, 'programs' => $progs]);
        agent_require_method('POST');
        if ($unset && !$pid) $pid = $conf ? $conf['id'] : 0;
        if (!$pid) agent_fail('No confirmed program to unset', 400);
        if (empty($in['confirm'])) {
            $would = ['would' => ($unset ? 'unset' : 'set') . ' #' . $pid];
            if (!$unset) {   // same refusals as with confirm
                try { $would += iti_conf_set($db, $rid, $pid, 'agent', false); }
                catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400, ['programs' => $progs]); }
            }
            agent_out(['ok' => true, 'dry_run' => true, 'request_id' => $rid, 'confirmed' => $conf] + $would
                      + ['message' => 'Dry run — nothing saved. Resend with "confirm": true.']);
        }
        try { $res = $unset ? iti_conf_unset($db, $rid, $pid, 'agent') : iti_conf_set($db, $rid, $pid, 'agent'); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400, ['programs' => $progs]); }
        agent_out(['ok' => true, 'dry_run' => false, 'request_id' => $rid] + $res + ['confirmed' => iti_conf_get($db, $rid)]);
    }

    // Finals from the booking's Calc hidden by the confirmed proposal (before 17 Dec 2026): list, and with confirm put right.
    case 'iti_confirmed_repair': {
        require_once __DIR__ . '/../iti/includes/iti_confirmed_service.php';
        $go = !empty($in['confirm']);
        if ($go) agent_require_method('POST');
        $rows = iti_conf_repair($db, (int)($in['request_id'] ?? 0), $go);
        $done = count(array_filter($rows, function ($r) { return $r['done']; }));
        agent_out(['ok' => true, 'dry_run' => !$go, 'count' => count($rows), 'repaired' => $done, 'requests' => $rows,
                   'message' => $go ? $done . ' of ' . count($rows) . ' request(s) repaired.' : 'Dry run — nothing saved. Resend (POST) with "confirm": true.']);
    }

    case 'iti_texts': {
        $pid = (int)($in['program_id'] ?? 0);
        $to  = (string)($in['lang'] ?? '');
        $from = isset($in['from']) && $in['from'] !== '' ? (string)$in['from'] : null;   // default: iti_texts_source() for $to
        try { $c = iti_texts_collect($db, $pid, $to, !empty($in['all']), $from); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        $items = [];
        foreach ($c['items'] as $k => $it) $items[] = ['key' => $k, 'source' => $it['source'], 'target' => $it['target']];
        agent_out(['ok' => true, 'program_id' => $pid, 'from' => $c['from'], 'to' => $to, 'count' => count($items), 'items' => $items]);
    }

    case 'iti_save_texts': {
        agent_require_method('POST');
        $pid = (int)($in['program_id'] ?? 0);
        $to  = (string)($in['lang'] ?? '');
        $texts = isset($in['texts']) && is_array($in['texts']) ? $in['texts'] : [];
        if (!$texts) agent_fail('texts is required: {"<key>": "<translated text>", …} (keys from iti_texts)');
        agent_iti_lib();
        try { iti_im_guard_input($db, $pid, $texts); }   // imported programme: no supplier name
        catch (ItiImportException $e) { agent_fail($e->getMessage(), $e->http, $e->data); }
        $from = isset($in['from']) && $in['from'] !== '' ? (string)$in['from'] : null;   // the same `from` given to iti_texts
        try {
            if (empty($in['confirm'])) {
                $c = iti_texts_collect($db, $pid, $to, true, $from);
                $known = array_intersect(array_keys($texts), array_keys($c['targets']));
                agent_out(['ok' => true, 'dry_run' => true, 'would_write' => count($known),
                           'unknown' => array_values(array_diff(array_keys($texts), array_keys($c['targets']))),
                           'message' => 'Dry run — nothing saved. Resend with "confirm": true to save.']);
            }
            $r = iti_texts_save($db, $pid, $to, $texts, !empty($in['overwrite']), $from);
        } catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        agent_out(array_merge(['ok' => true, 'dry_run' => false], $r));
    }

    // ── ITI master data: lodges / destinations, photos, texts ────────────────
    case 'iti_lodges':
        agent_out(['ok' => true, 'lodges' => iti_cs_lodges($db, $in)]);

    case 'iti_lodge': {
        $r = iti_cs_lodge_row($db, (int)($in['lodge_id'] ?? $in['id'] ?? 0));
        if (!$r) agent_fail('Lodge not found', 404);
        agent_out(['ok' => true, 'lodge' => iti_cs_lodge_out($r, true)]);
    }

    case 'iti_destinations':
        agent_out(['ok' => true, 'destinations' => iti_cs_destinations($db, $in)]);

    case 'iti_destination': {
        $r = iti_cs_destination_row($db, (int)($in['destination_id'] ?? $in['id'] ?? 0));
        if (!$r) agent_fail('Destination not found', 404);
        agent_out(['ok' => true, 'destination' => iti_cs_destination_out($r, true)]);
    }

    // Photos from web links (downloaded into the Hub). Dry-run unless "confirm": true.
    case 'iti_lodge_photos':
    case 'iti_destination_photo': {
        agent_require_method('POST');
        $lodge = $agentAction === 'iti_lodge_photos';
        $go = !empty($in['confirm']);
        try {
            $r = iti_cs_set_photos($db, $lodge ? 'lodge' : 'destination', (int)($in[$lodge ? 'lodge_id' : 'destination_id'] ?? 0), $in, $go);
        } catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        if (!$go) agent_out(array_merge(['ok' => true, 'dry_run' => true], $r, ['message' => 'Dry run — nothing downloaded or saved. Resend with "confirm": true.']));
        agent_out(array_merge(['ok' => !$r['errors'] || $r['photos'], 'dry_run' => false], $r), $r['errors'] ? 422 : 200);
    }

    // New lodge (name, destination_id, category, type, website, contacts, descriptions). Dry-run unless "confirm": true.
    case 'iti_create_lodge': {
        agent_require_method('POST');
        $go = !empty($in['confirm']);
        try { $r = iti_cs_create_lodge($db, isset($in['fields']) && is_array($in['fields']) ? $in['fields'] : [], $go); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        agent_out(array_merge(['ok' => true, 'dry_run' => !$go], $r, $go ? [] : ['message' => 'Dry run — nothing saved. Resend with "confirm": true.']));
    }

    // Texts / contacts / coordinates. Dry-run unless "confirm": true.
    case 'iti_update_lodge':
    case 'iti_update_destination': {
        agent_require_method('POST');
        $lodge = $agentAction === 'iti_update_lodge';
        $fields = isset($in['fields']) && is_array($in['fields']) ? $in['fields'] : [];
        if (!$fields) agent_fail('fields is required: {"<column>": "<value>", …}');
        $go = !empty($in['confirm']);
        try {
            $r = iti_cs_update($db, $lodge ? 'lodge' : 'destination', (int)($in[$lodge ? 'lodge_id' : 'destination_id'] ?? 0), $fields, $go);
        } catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        agent_out(array_merge(['ok' => true, 'dry_run' => !$go], $r,
            $go ? [] : ['message' => 'Dry run — nothing saved. Resend with "confirm": true.']));
    }

    // ── ITI personal programmes: samples, create (proposal), Calc → final, edit, publish ──
    case 'iti_aliases':   // read only: the review of the mappings
        agent_iti_lib();
        try { agent_out(['ok' => true] + iti_ps_aliases($db, $in)); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }

    // Staff mappings for one booking, waiting for Roberto's approval (iti_shared_service.php).
    case 'iti_alias_proposals':
        agent_iti_lib();
        try { agent_out(['ok' => true] + iti_ps_alias_proposals($db, $in)); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }

    case 'iti_alias_decide': {
        agent_require_method('POST');
        agent_iti_lib();
        $go = !empty($in['confirm']);
        try { $r = iti_ps_alias_decide($db, $in, $go); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        agent_out(array_merge(['ok' => true, 'dry_run' => !$go], $r, $go ? [] : ['message' => 'Dry run — nothing saved. Resend with "confirm": true after Roberto\'s ok.']));
    }

    case 'iti_change_log':   // read only: history of the shared ITI data
        agent_iti_lib();
        agent_out(['ok' => true] + iti_ps_change_log($db, $in));

    case 'iti_samples':
        agent_iti_lib();
        agent_out(['ok' => true, 'samples' => iti_ps_samples($db, trim((string)($in['q'] ?? '')))]);

    // ── T&C of the programmes (iti_terms.php, 30 Nov 2026) ───────────────────
    // Standard versions: id, name, variant, deposit %, agencies using them as their own T&C.
    case 'iti_terms_list': {
        agent_iti_lib();
        $lang = strtolower(trim((string)($in['lang'] ?? '')));
        if ($lang !== '' && !in_array($lang, ITI_TERMS_LANGS, true)) agent_fail('lang: ' . implode(' | ', ITI_TERMS_LANGS));
        agent_out(['ok' => true] + iti_terms_list($db, !array_key_exists('active_only', $in) || !empty($in['active_only']), !empty($in['with_content']), $lang));
    }

    // A personal programme's dedicated T&C: from_terms_id (+ replace [{from, to}]) or content_<lang>, or remove: true.
    // Standard versions (admin = Roberto's agent): iti_terms_save. Both dry-run unless "confirm": true.
    case 'iti_terms_override':
    case 'iti_terms_save': {
        agent_require_method('POST');
        agent_iti_lib();
        $go = !empty($in['confirm']);
        try {
            $r = $agentAction === 'iti_terms_override' ? iti_ps_terms_override($db, $in, $go) : iti_terms_save_standard($db, $in, $go);
        } catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        agent_out(array_merge(['ok' => true, 'dry_run' => !$go], $r, $go ? [] : ['message' => 'Dry run — nothing saved. Resend with "confirm": true.']));
    }

    case 'iti_program': {
        agent_iti_lib();
        try { agent_out(['ok' => true, 'program' => iti_ps_program_out($db, (int)($in['program_id'] ?? 0), (string)($in['lang'] ?? ''))]); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 404); }
    }

    // The program as a file (magazine layout): PDF (default) or Word. Returned as base64,
    // or with save / request_id / folder_path uploaded to the booking folder in Dropbox
    // (an existing file is kept unless "overwrite": true). File name = the ref_number
    // (<ref>.docx / <ref>.pdf / <ref>_Guida.pdf) unless save_as; no ref_number → old name + warning.
    // no_prices: pdf / docx without the price table (+ price notes) → <ref>_SenzaPrezzi.pdf / .docx.
    case 'iti_document': {
        agent_iti_lib();
        require_once __DIR__ . '/../iti/includes/iti_export.php';
        $pid = (int)($in['program_id'] ?? 0);
        $fmt = (string)($in['format'] ?? 'pdf');
        $noPrices = !empty($in['no_prices']) && !in_array(strtolower(trim((string)$in['no_prices'])), ['false', 'no', 'off'], true);
        $isGuide  = in_array(strtolower(trim($fmt)), ['guide', 'guide_docx', 'guide_word'], true);
        // neutral: white-label PDF for the agency's end client (no prices, Savannah logo / contacts / T&C / names) → <Title>_<LANG>.pdf.
        $neutral  = !empty($in['neutral']) && !in_array(strtolower(trim((string)$in['neutral'])), ['false', 'no', 'off'], true);
        if ($neutral && $isGuide) agent_fail('neutral is for the client programme (format pdf), not the guide sheet', 400);
        try {
            iti_im_guard_document($db, $pid, (string)($in['lang'] ?? ''));   // imported programme: no supplier name in what is printed (422)
            $f = iti_export_file($pid, (string)($in['lang'] ?? ''), $fmt, ['no_prices' => $noPrices && !$isGuide, 'neutral' => $neutral]);
        } catch (ItiImportException $e) { agent_fail($e->getMessage(), $e->http, $e->data); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), stripos($e->getMessage(), 'not found') !== false ? 404 : 400); }
        catch (Throwable $e) { agent_fail('Document not generated: ' . $e->getMessage(), 500); }
        $extra = ['format' => $f['format'], 'lang' => $f['lang']];
        if ($noPrices && $isGuide) $extra['note'] = 'guide has no prices already';
        elseif ($noPrices)         $extra['no_prices'] = true;
        if ($neutral) { $extra['neutral'] = true; $extra['scrubbed'] = (int)($f['scrubbed'] ?? 0); }
        unset($f['neutral'], $f['scrubbed']);
        $refName = $neutral ? null : iti_ps_document_name((array)iti_get_program($pid), $fmt, $noPrices && !$isGuide);
        if ($neutral) {
            // keeps <Title>_<LANG>.pdf: the ref_number holds the agency's name and the client would see it
        } elseif ($refName !== null) {
            $f['name'] = $refName;
        } elseif ((!empty($in['save']) || (int)($in['request_id'] ?? 0) > 0 || trim((string)($in['folder_path'] ?? '')) !== '')
                  && trim((string)($in['save_as'] ?? '')) === '') {
            $extra['warning'] = 'Program ' . $pid . ' has no ref_number — file named "' . $f['name'] . '". Set it with iti_update_program (fields.ref_number) and save again.';
        }
        agent_iti_file_out($db, $in, $pid, $f, $extra);
    }

    // Vouchers of a program (accommodation per stay, flights, transfers — English), built from the
    // Hub data: PDF (default) or Word, returned / saved like iti_document. "preview": true returns
    // the vouchers' content and the warnings, no file.
    case 'iti_vouchers': {
        agent_iti_lib();
        require_once __DIR__ . '/../iti/includes/voucher_program.php';
        $pid = (int)($in['program_id'] ?? 0);
        // your_ref: the agency's reference, printed as "Your Ref no." (the line is left out without it).
        try { $model = voucher_model_from_program($db, $pid, ['your_ref' => (string)($in['your_ref'] ?? '')]); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), stripos($e->getMessage(), 'not found') !== false ? 404 : 400); }
        $summary = ['travellers' => voucher_travellers_line($model), 'pax' => $model['pax_line'], 'dietary' => $model['dietary'], 'your_ref' => $model['your_ref'],
                    'accommodations' => $model['accommodations'], 'flights' => $model['flights'], 'transfers' => $model['transfers'],
                    'intl_flights' => $model['intl_flights'], 'activities' => $model['activities']];
        if (!empty($in['preview'])) agent_out(['ok' => true, 'program_id' => $pid, 'vouchers' => $summary, 'warnings' => $model['warnings']]);
        try { $f = voucher_render_file($model, (string)($in['format'] ?? 'pdf')); }
        catch (Throwable $e) { agent_fail('Vouchers not generated: ' . $e->getMessage(), 500); }
        agent_iti_file_out($db, $in, $pid, $f, ['format' => $f['format'], 'count' => count($model['accommodations']) + count($model['flights']) + count($model['transfers']),
                                               'warnings' => $model['warnings']]);
    }

    case 'iti_create_personal':
    case 'iti_update_program':
    case 'iti_update_day':
    case 'iti_publish':
    case 'iti_delete_draft':   // leftover personal draft: no request, never published; dry run first
    case 'iti_tag_sample':
    case 'iti_save_alias': {
        agent_require_method('POST');
        agent_iti_lib();
        $go = !empty($in['confirm']);
        $who = (string)($agentUser['username'] ?? 'claude_agent');
        if (!empty($in['lead_request_id'])) $agentReqId = (int)$in['lead_request_id'];
        try {
            if ($agentAction === 'iti_update_program' || $agentAction === 'iti_update_day') {
                iti_im_guard_input($db, (int)($in['program_id'] ?? 0), (array)($in['fields'] ?? []));   // imported programme: no supplier name
            }
            switch ($agentAction) {
                case 'iti_create_personal': $r = iti_ps_create_personal($db, $in, $who, $go); break;
                case 'iti_update_program':  $r = iti_ps_update_program($db, (int)($in['program_id'] ?? 0), (array)($in['fields'] ?? []), $go); break;
                case 'iti_update_day':      $r = iti_ps_update_day($db, (int)($in['program_id'] ?? 0), (int)($in['day'] ?? 0), (array)($in['fields'] ?? []), $go); break;
                case 'iti_publish':         $r = iti_ps_publish($db, (int)($in['program_id'] ?? 0), !array_key_exists('publish', $in) || !empty($in['publish']), $go); break;
                case 'iti_delete_draft':    $r = iti_ps_delete_draft($db, (int)($in['program_id'] ?? 0), $go); break;
                case 'iti_tag_sample':      $r = iti_ps_tag_sample($db, $in, $go, $who); break;
                default:                   $r = $go ? iti_ps_save_alias($in, $who) : ['would_save' => ['type' => $in['type'] ?? null, 'text' => $in['text'] ?? null]];
            }
        } catch (ItiRefException $e) { agent_fail($e->getMessage(), 409, $e->data); }   // ref_number not derivable: candidates
        catch (ItiForbiddenException $e) { agent_fail($e->getMessage(), 403); }        // iti_tag_sample: admin only, on the Hub
        catch (ItiTermsConflictException $e) { agent_fail($e->getMessage(), 409); }    // standard T&C asked over a dedicated one
        catch (ItiImportException $e) { agent_fail($e->getMessage(), $e->http, $e->data); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        catch (RuntimeException $e) { if ($agentAction !== 'iti_tag_sample') throw $e; agent_fail($e->getMessage(), 409); }   // Calc not readable
        agent_out(array_merge(['ok' => true, 'dry_run' => !$go], $r, $go ? [] : ['message' => 'Dry run — nothing saved. Resend with "confirm": true.']));
    }

    // Days of a personal programme: replace all / add / delete (transfers, activities, flights per day).
    case 'iti_set_days':
    case 'iti_add_day':
    case 'iti_delete_day':
    case 'iti_update_inclusions':
    case 'iti_save_as_sample': {
        agent_require_method('POST');
        agent_iti_lib();
        $go = !empty($in['confirm']);
        $pid = (int)($in['program_id'] ?? 0);
        try {
            $texts = array_intersect_key($in, array_flip(['days', 'fields', 'included', 'excluded', 'title', 'title_en', 'title_it', 'title_fr', 'title_es', 'title_de']));
            iti_im_guard_input($db, $pid, $texts);   // imported programme: no supplier name
            switch ($agentAction) {
                case 'iti_set_days':         $r = iti_pb_set_days($db, $pid, (array)($in['days'] ?? []), $go); break;
                case 'iti_add_day':           $r = iti_pb_add_day($db, $pid, (int)($in['after_day'] ?? -1), (array)($in['fields'] ?? []), $go); break;
                case 'iti_delete_day':        $r = iti_pb_delete_day($db, $pid, (int)($in['day'] ?? 0), $go); break;
                case 'iti_update_inclusions': $r = iti_pb_update_inclusions($db, $pid, $in, $go); break;
                default:                      $r = iti_pb_save_as_sample($db, $pid, $in, (string)($agentUser['username'] ?? 'claude_agent'), $go);
            }
        } catch (ItiImportException $e) { agent_fail($e->getMessage(), $e->http, $e->data); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        if ($go && $agentAction !== 'iti_save_as_sample') $r['program'] = iti_ps_program_out($db, $pid);
        agent_out(array_merge(['ok' => true, 'dry_run' => !$go], $r, $go ? [] : ['message' => 'Dry run — nothing saved. Resend with "confirm": true.']));
    }

    // Master data for the days: lists (GET) and new rows (POST, dry-run unless confirm).
    case 'iti_inclusions':   // country? = KE | TZ | TZ+KE: that country's rows + the ALL ones; kind? = safari | trekking: + the ALL ones
        agent_iti_lib();
        $kind = strtolower(trim((string)($in['kind'] ?? '')));
        if ($kind !== '' && !in_array($kind, ['safari', 'trekking'], true)) agent_fail('kind: safari | trekking', 400);
        try { agent_out(['ok' => true, 'country' => ($in['country'] ?? '') !== '' ? implode('+', iti_country_list($in['country'])) : null, 'kind' => $kind ?: null]
                        + iti_pb_standard_inclusions($db, (string)($in['country'] ?? ''), $kind !== '' ? ['ALL', $kind] : [])); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }

    case 'iti_update_standard_inclusion': {
        agent_require_method('POST');
        agent_iti_lib();
        $go = !empty($in['confirm']);
        try { $r = iti_pb_update_standard_inclusion($db, (int)($in['std_id'] ?? 0), $in, $go); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        agent_out(array_merge(['ok' => true, 'dry_run' => !$go], $r, $go ? [] : ['message' => 'Dry run — nothing saved. Resend with "confirm": true.']));
    }

    // ── ITI: new destinations, programmes imported from a partner's text, supplier names ──
    // includes/iti_import_service.php. Dry-run unless "confirm": true.
    case 'iti_create_destination':
    case 'iti_import_program': {
        agent_require_method('POST');
        agent_iti_lib();
        $go = !empty($in['confirm']);
        if (!empty($in['lead_request_id'])) $agentReqId = (int)$in['lead_request_id'];
        try {
            $r = $agentAction === 'iti_create_destination'
                ? iti_im_create_destination($db, isset($in['fields']) && is_array($in['fields']) ? $in['fields'] : [], $go)
                : iti_im_import($db, $in, (string)($agentUser['username'] ?? 'claude_agent'), $go);
        } catch (ItiImportException $e) { agent_fail($e->getMessage(), $e->http, $e->data); }   // duplicate (400 + existing), supplier name (422)
        catch (ItiRefException $e) { agent_fail($e->getMessage(), 409, $e->data); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        agent_out(array_merge(['ok' => true, 'dry_run' => !$go], $r, $go ? [] : ['message' => 'Dry run — nothing saved. Resend with "confirm": true.']));
    }

    // GET: the partner names / domains / e-mails / phones never printed. POST: supplier, add[], remove[] (dry-run unless confirm).
    case 'iti_supplier_blocklist': {
        agent_iti_lib();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') agent_out(['ok' => true, 'blocklist' => iti_im_blocklist($db)]);
        $go = !empty($in['confirm']);
        try { $r = iti_im_blocklist_set($db, (string)($in['supplier'] ?? ''), (array)($in['add'] ?? []), (array)($in['remove'] ?? []),
                                        (string)($agentUser['username'] ?? 'claude_agent'), $go); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        agent_out(array_merge(['ok' => true, 'dry_run' => !$go], $r, $go ? [] : ['message' => 'Dry run — nothing saved. Resend with "confirm": true.']));
    }
    case 'iti_flight_routes':
        agent_iti_lib();
        agent_out(['ok' => true, 'flight_routes' => iti_pb_flight_routes($db, $in)]);
    case 'iti_activities':   // includes/iti_content_service.php, like lodges / destinations
        agent_out(['ok' => true, 'activities' => iti_cs_activities($db, $in)]);
    case 'iti_activity': {
        $r = iti_cs_activity_row($db, (int)($in['activity_id'] ?? $in['id'] ?? 0));
        if (!$r) agent_fail('Activity not found', 404);
        agent_out(['ok' => true, 'activity' => iti_cs_activity_out($r)]);
    }
    // Names / descriptions in 5 languages, type, destination, duration. Dry-run unless "confirm": true.
    case 'iti_update_activity': {
        agent_require_method('POST');
        $fields = isset($in['fields']) && is_array($in['fields']) ? $in['fields'] : [];
        if (!$fields) agent_fail('fields is required: {"<column>": "<value>", …}');
        $go = !empty($in['confirm']);
        try { $r = iti_cs_update($db, 'activity', (int)($in['activity_id'] ?? 0), $fields, $go); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), stripos($e->getMessage(), 'not found') !== false ? 404 : 400); }
        agent_out(array_merge(['ok' => true, 'dry_run' => !$go], $r, $go ? [] : ['message' => 'Dry run — nothing saved. Resend with "confirm": true.']));
    }
    case 'iti_transfer_routes':
        agent_iti_lib();
        agent_out(['ok' => true, 'transfer_routes' => iti_pb_transfer_routes($db, $in)]);
    case 'iti_create_flight_route':
    case 'iti_create_activity':
    case 'iti_create_transfer_route': {
        agent_require_method('POST');
        agent_iti_lib();
        $go = !empty($in['confirm']);
        $f = isset($in['fields']) && is_array($in['fields']) ? $in['fields'] : [];
        try {
            if ($agentAction === 'iti_create_flight_route')  $r = iti_pb_create_flight_route($db, $f, $go);
            elseif ($agentAction === 'iti_create_activity')  $r = iti_pb_create_activity($db, $f, $go);
            else                                             $r = iti_pb_create_transfer_route($db, $f, $go);
        } catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        agent_out(array_merge(['ok' => true, 'dry_run' => !$go], $r, $go ? [] : ['message' => 'Dry run — nothing saved. Resend with "confirm": true.']));
    }
    // Via-point, duration, labels per language… of a catalogue route (every linked programme follows). Dry-run unless confirm.
    case 'iti_update_transfer_route': {
        agent_require_method('POST');
        agent_iti_lib();
        $go = !empty($in['confirm']);
        $f = isset($in['fields']) && is_array($in['fields']) ? $in['fields'] : [];
        try { $r = iti_pb_update_transfer_route($db, (int)($in['route_id'] ?? $in['transfer_route_id'] ?? 0), $f, $go); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), stripos($e->getMessage(), 'not found') !== false ? 404 : 400); }
        agent_out(array_merge(['ok' => true, 'dry_run' => !$go], $r, $go ? [] : ['message' => 'Dry run — nothing saved. Resend with "confirm": true.']));
    }

    // Calc of a Hub request → final programme. GET: the plan; POST + confirm: generate.
    case 'iti_calc_plan':
    case 'iti_final_from_calc': {
        agent_iti_lib();
        $r = agent_request($db, $in['request_id'] ?? 0);
        try {
            $plan = iti_ps_calc_plan($db, (int)$r['id'], $in);
            $public = array_filter($plan, function ($k) { return $k[0] !== '_'; }, ARRAY_FILTER_USE_KEY);
            if ($agentAction === 'iti_calc_plan' || empty($in['confirm'])) {
                agent_out(array_merge(['ok' => true, 'dry_run' => true], $public,
                    ['message' => ($plan['review']['errors'] || $plan['review']['open_errors']) ? 'Complete the Calc first: see review.errors / review.open_errors (group departure not final yet: group_open 1).' : ($plan['blocking'] ? 'Map the unmapped texts with iti_save_alias, then generate.' : 'Ready — POST iti_final_from_calc with "confirm": true to generate.')]));
            }
            agent_require_method('POST');
            $res = iti_ps_calc_generate($db, (int)$r['id'], $plan, ['id' => $agentUser['id'] ?? null, 'username' => $agentUser['username'] ?? 'claude_agent']);
        } catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        catch (RuntimeException $e) { agent_fail($e->getMessage(), 409); }
        agent_out(array_merge(['ok' => true, 'dry_run' => false], $res));
    }

    // ── rollback_booking ─────────────────────────────────────────────────────
    // Undo a Hub confirmation (same as BackOffice "Rollback…"): folder back to its
    // pre-confirm location, status restored. Dry-run unless "confirm": true.
    case 'rollback_booking': {
        agent_require_method('POST');
        $r   = agent_request($db, $in['request_id'] ?? 0);
        $go  = !empty($in['confirm']);
        $res = bs_rollback($db, (int)$r['id'], $go);
        $out = ['ok' => $res['ok'], 'dry_run' => !$go, 'message' => $res['msg']];
        foreach (['action', 'from', 'to', 'restore'] as $k) { if (isset($res[$k])) $out[$k] = $res[$k]; }
        if (!$res['ok']) { $out['error'] = $res['msg']; agent_out($out, 409); }
        if (!$go) $out['message'] .= ' Dry run — nothing moved. Resend with "confirm": true to roll back.';
        agent_out($out);
    }

    // ── rename_folder ────────────────────────────────────────────────────────
    // Free rename of the booking folder, same as BackOffice "Rename…" (includes/folder_service.php):
    // Dropbox + Hub (name, URL, status from the suffix) + CK tracker + timeline. No email.
    // current_path: re-link a folder moved outside the Hub; rename_files: also the NN_<name>… files.
    // scope (GRP member): 'member' (default: its own sub-folder, this request only) | 'group' (the parent + all members).
    // affected[]: every request written, the same on the dry run and the confirm (fs_rename_plan()).
    // Dry-run (paths, status, warnings) unless "confirm": true.
    case 'rename_folder': {
        agent_require_method('POST');
        $r = agent_request($db, $in['request_id'] ?? 0);
        $curIn = trim((string)($in['current_path'] ?? ''));
        $scopeIn = trim((string)($in['scope'] ?? ''));   // GRP member: 'member' (default, its own sub-folder) | 'group' (the parent)
        $v = fs_rename_validate($db, (int)$r['id'], (string)($in['new_name'] ?? ''), $curIn, $scopeIn);
        if (!$v['ok']) agent_fail($v['error'], $v['code']);
        $go        = !empty($in['confirm']);
        $withFiles = !empty($in['rename_files']);
        require_once __DIR__ . '/dropbox_helper.php';
        try {
            // Calc check and file list on the dry run only
            $pv = fs_rename_preview($db, $v, dropbox_get_access_token(), !$go, $withFiles && !$go);
        } catch (Throwable $e) {
            agent_fail('Dropbox error — nothing was changed: ' . $e->getMessage(), 502);
        }
        $out = [
            'request_id'       => (int)$r['id'],
            'current'          => $v['folder'],
            'new_name'         => $v['new_name'],
            'is_group'         => $v['is_group'],
            'scope'            => $v['scope'],
            'relink'           => $v['relink'],
            'status_from_name' => ['matched' => $v['set_status'], 'status' => $v['status'],
                                   // a group tag sets the status only: each client keeps its payment_status
                                   'payment_status' => $v['is_group'] ? null : $v['ps'],
                                   'current_status' => $r['status'], 'current_payment_status' => $r['payment_status'] ?? null],
            'dropbox_path_old' => $pv['dropbox_path_old'],
            'current_path'     => $pv['current_path'],
            'dropbox_path_new' => $pv['dropbox_path_new'],
            'affected'         => $pv['affected'],   // every request the confirm writes (from → to)
            'warnings'         => $pv['warnings'],
        ];
        if ($pv['skipped']) $out['skipped'] = $pv['skipped'];
        if ($curIn !== '' && !$v['relink']) $out['warnings'][] = 'current_path equals the stored path — plain rename.';
        // _CK while a booking is still provisional or a group is not closed: refused (409, also on the dry run; no override — ck_pipeline.php).
        // Other open points in Booking follow-up: a warning only.
        require_once __DIR__ . '/includes/ck_pipeline.php';
        if (ck_has_marker($v['new_name'])) {
            $block = fs_ck_block($db, $v, dropbox_get_access_token());   // also a _CK folder renamed back to _PROVISIONAL
            if ($block['blocked']) {
                agent_fail(ck_pipeline_block_message($block), 409,
                           $out + ['ck_blocked' => true, 'ck_blocked_by' => $block['by']]);
            }
        }
        if (ck_has_marker($v['new_name']) && !ck_has_marker(basename((string)$v['folder']))) {
            try {
                $rowCk = ck_tracker_row_for($db, null, (int)$r['id']);
                $open = $rowCk ? followup_open_for_row(followup_open_counts($db), $rowCk) : null;
                if ($open && $open['total'] > 0) {
                    $out['warnings'][] = 'Setting _CK with ' . $open['total'] . ' open Booking follow-up line(s) (none provisional): booking '
                                       . $open['audience']['booking'] . ', sales ' . $open['audience']['sales'] . ', accounts ' . $open['audience']['accounts']
                                       . ' — see followup_list request_id=' . (int)$r['id'] . '.';
                }
                if ($rowCk && $rowCk['findings_checked_at'] === null) $out['warnings'][] = 'Setting _CK but no booking check was sent for this booking (ck_findings_upsert).';
            } catch (Throwable $e) { error_log('rename_folder CK warning: ' . $e->getMessage()); }
        }
        // Born provisional, still _PROGRESS, nothing paid, renamed to a payment tag: _PROVISIONAL proposed (sales_service.php) — a hint only.
        if (preg_match(SALES_PAY_TAG_RE, basename($v['new_name']))
            && ($hint = sales_prov_hints($db, [$r])[(int)$r['id']] ?? null)) {
            $out['warnings'][] = $hint['text'];
            $out['provisional_proposed'] = $hint['born_provisional'];
        }
        // Out of _PROGRESS: the booking check must have passed (booking_gate_service.php) — 409 also on the dry run, like _CK.
        if (!$v['is_group'] && !$go) {   // the confirmed rename is checked again inside folder_rename()
            require_once __DIR__ . '/includes/booking_gate_service.php';
            $gate = booking_gate_check($db, (int)$r['id'], (string)$v['folder'], $v['new_name'], null, 'api', true,
                                       ['dest_path' => fs_dest_path($v)]);
            if ($gate['gated']) $out['booking_gate'] = $gate;
            if ($gate['refused']) agent_fail(booking_gate_message($gate), 409, $out);
            if ($gate['gated'] && !in_array($gate['state'], ['passed', 'overridden'], true)) $out['warnings'][] = $gate['reason'];
        }
        if (!$go) $out['calc_dates'] = $pv['calc_dates'];
        if (!$go && $withFiles) $out['file_renames'] = $pv['file_renames'];
        if ($pv['candidates']) $out['candidates'] = $pv['candidates'];
        if ($pv['error'] !== null) agent_fail($pv['error'], $pv['code'], $out);
        if (!$go) {
            agent_out(array_merge(['ok' => true, 'dry_run' => true,
                'message' => 'Dry run — nothing ' . ($v['relink'] ? 're-linked' : 'renamed') . '. Resend with "confirm": true to '
                           . ($v['relink'] ? 're-link' : 'rename') . ' the folder.'], $out));
        }
        $res = folder_rename($db, (int)$r['id'], $v['new_name'], (int)$agentUser['id'],
                             ['current_path' => $curIn, 'scope' => $scopeIn, 'rename_files' => $withFiles, 'gate_via' => 'api']);
        if (!$res['ok']) {
            if (!empty($res['candidates'])) $out['candidates'] = $res['candidates'];
            if (!empty($res['verify_failed'])) $out['verify_failed'] = $res['verify_failed'];
            agent_fail($res['msg'], $res['code'], $out);
        }
        $out['dropbox_path_new'] = $res['dropbox_path_new'];
        $out['affected'] = $res['affected'];
        if ($res['skipped']) $out['skipped'] = $res['skipped']; else unset($out['skipped']);
        if ($v['relink']) $out['current_path'] = $res['dropbox_path_old'];
        else              $out['dropbox_path_old'] = $res['dropbox_path_old'];
        if ($withFiles) { $out['files_renamed'] = $res['files_renamed']; $out['files_failed'] = $res['files_failed']; }
        agent_out(array_merge(['ok' => true, 'dry_run' => false, 'renamed' => true, 'message' => $res['msg']], $out));
    }

    // ── reopen_cancelled ─────────────────────────────────────────────────────
    // A cancelled private booking comes back as a quote: folder /001_Safari/…_CANCELLED → /<year>/<Customer>(<Agency>-<Agent>),
    // status Quoted (or Hot-Quoted / Inquiry), payment_status / confirmation_date cleared — folder_reopen_quote()
    // (includes/folder_service.php, shared with the request page "Reopen as quote"). current_path: folder already moved by hand.
    // Invoices / Booking follow-up never touched (warnings). Dry-run unless "confirm": true.
    case 'reopen_cancelled': {
        agent_require_method('POST');
        $r  = agent_request($db, $in['request_id'] ?? 0);
        $go = !empty($in['confirm']);
        require_once __DIR__ . '/dropbox_helper.php';
        try {
            $res = folder_reopen_quote($db, (int)$r['id'], [
                'status' => (string)($in['status'] ?? ''), 'new_name' => (string)($in['new_name'] ?? ''),
                'year' => (int)($in['year'] ?? 0), 'current_path' => (string)($in['current_path'] ?? ''),
            ], $go, (int)$agentUser['id']);
        } catch (Throwable $e) {
            agent_fail('Dropbox error — nothing was changed: ' . $e->getMessage(), 502);
        }
        if (!$res['ok']) {
            $code = (int)$res['code']; $err = $res['error'];
            unset($res['ok'], $res['code'], $res['error']);
            agent_fail($err, $code, $res);
        }
        $msg = $res['msg']; unset($res['msg']);
        if (!$go) $msg .= ' Resend with "confirm": true to reopen it.';
        agent_out(array_merge(['ok' => true, 'dry_run' => !$go, 'message' => $msg], $res));
    }

    // ── find_invoices ────────────────────────────────────────────────────────
    case 'find_invoices': {
        agent_invoice_lib();
        $where = []; $args = [];
        $q = trim((string)($in['q'] ?? ''));
        if ($q !== '') {
            $where[] = "(i.invoice_number LIKE ? OR i.bill_to_name LIKE ? OR r.customer_name LIKE ? OR r.practice_code LIKE ?)";
            $like = '%' . $q . '%';
            array_push($args, $like, $like, $like, $like);
        }
        if ((int)($in['request_id'] ?? 0) > 0) { $where[] = "i.request_id = ?"; $args[] = (int)$in['request_id']; }
        $status = trim((string)($in['status'] ?? ''));
        if ($status !== '') {
            if (!array_key_exists($status, INV_STATUSES)) agent_fail('status must be one of: ' . implode(', ', array_keys(INV_STATUSES)));
            $where[] = "i.status = ?"; $args[] = $status;
        }
        if (!empty($in['unpaid'])) $where[] = "i.status <> 'Cancelled' AND i.balance_due > 0.005";
        if (!$where) agent_fail('Give at least one filter: q (number / customer / folder), request_id, status or unpaid');
        $limit = max(1, min(100, (int)($in['limit'] ?? 50)));
        $st = $db->prepare("SELECT i.*, r.practice_code FROM invoices i LEFT JOIN requests r ON r.id = i.request_id
                            WHERE " . implode(' AND ', $where) . " ORDER BY i.issue_date DESC, i.id DESC LIMIT " . $limit);
        $st->execute($args);
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $i) {
            $rows[] = array_merge(agent_invoice_out($i), ['folder' => $i['practice_code']]);
        }
        agent_out(['ok' => true, 'count' => count($rows), 'invoices' => $rows]);
    }

    // ── get_invoice ──────────────────────────────────────────────────────────
    case 'get_invoice': {
        $inv = agent_invoice($db, $in);
        $id  = (int)$inv['id'];
        $items = [];
        foreach (inv_items($db, $id) as $it) {
            $items[] = ['description' => $it['description'], 'quantity' => (float)$it['quantity'],
                        'unit_price' => (float)$it['unit_price'], 'line_total' => (float)$it['line_total']];
        }
        $pays = [];
        foreach (inv_payments($db, $id) as $p) {
            $pays[] = ['id' => (int)$p['id'], 'date' => $p['payment_date'], 'amount' => (float)$p['amount'],
                       'method' => $p['method'], 'reference' => $p['reference'], 'notes' => $p['notes'],
                       'cancelled' => !empty($p['cancelled_at']), 'cancelled_at' => $p['cancelled_at'],
                       'cancellation_reason' => $p['cancellation_reason']];
        }
        $cns = [];
        foreach (inv_credit_notes($db, $id) as $c) {
            $cns[] = agent_credit_note_out($db, $c);
        }
        $fig = inv_figures($db, $id);
        agent_out(['ok' => true,
            'invoice' => array_merge(agent_invoice_out($inv), [
                // T, P, C, U: net_due = T − C; balance = net_due − P + U (< 0 → credit_to_client)
                'credited' => $fig['credited'], 'credit_used' => $fig['used'], 'net_due' => $fig['net_due'],
                'bill_to_address' => $inv['bill_to_address'], 'terms' => $inv['terms'], 'notes' => $inv['notes'],
                'terms_conditions' => $inv['terms_conditions'], 'follow_up_note' => $inv['follow_up_note'] ?? null,
                'created_by' => $inv['created_by_name'], 'created_at' => $inv['created_at'], 'updated_at' => $inv['updated_at'],
            ]),
            'items' => $items, 'payments' => $pays, 'credit_notes' => $cns,
            'folder' => agent_invoice_folder($db, $id),
            'pdf_name' => inv_pdf_dropbox_name($inv),
            'methods' => INV_METHODS, 'folder_statuses' => array_keys(FOLDER_TAG_OPTIONS),
        ]);
    }

    // ── add_invoice_payment ──────────────────────────────────────────────────
    // Same as "Record Payment" on the invoice page. A payment with the same
    // amount and reference (or, with no reference, the same date) is refused
    // unless "allow_duplicate": true; more than the balance unless "allow_overpayment".
    case 'add_invoice_payment': {
        agent_require_method('POST');
        $inv = agent_invoice($db, $in);
        $id  = (int)$inv['id'];
        if ($inv['status'] === 'Cancelled') agent_fail('Invoice ' . $inv['invoice_number'] . ' is Cancelled — no payments can be added', 409);
        $date = isset($in['date']) && $in['date'] !== '' ? agent_iso_date($in['date'], 'date') : date('Y-m-d');
        if (!isset($in['amount']) || !is_numeric($in['amount']) || (float)$in['amount'] <= 0) agent_fail('amount must be a number > 0');
        $amount = round((float)$in['amount'], 2);
        $method = trim((string)($in['method'] ?? 'Bank Transfer'));
        foreach (INV_METHODS as $m) { if (strcasecmp($m, $method) === 0) $method = $m; }
        if (!in_array($method, INV_METHODS, true)) agent_fail('method must be one of: ' . implode(', ', INV_METHODS));
        $ref   = mb_substr(trim((string)($in['reference'] ?? '')), 0, 100);
        $notes = mb_substr(trim((string)($in['notes'] ?? '')), 0, 255);

        $dup = inv_find_duplicate_payment($db, $id, $amount, $date, $ref);
        if ($dup && empty($in['allow_duplicate'])) {
            agent_fail('A payment of ' . fmt_money($amount, $inv['currency']) . ($ref !== '' ? ' with reference "' . $ref . '"' : ' on ' . $date)
                       . ' is already recorded (payment ' . $dup['id'] . ', ' . $dup['payment_date'] . ')', 409,
                       ['duplicate' => ['id' => (int)$dup['id'], 'date' => $dup['payment_date'], 'amount' => (float)$dup['amount'],
                                        'method' => $dup['method'], 'reference' => $dup['reference']],
                        'hint' => 'Resend with "allow_duplicate": true only if it really is a second payment.']);
        }
        $balance = round((float)$inv['balance_due'], 2);
        if ($amount > $balance + 0.005 && empty($in['allow_overpayment'])) {
            agent_fail('Amount ' . fmt_money($amount, $inv['currency']) . ' is more than the balance due ' . fmt_money($balance, $inv['currency']), 409,
                       ['invoice' => agent_invoice_out($inv), 'hint' => 'Resend with "allow_overpayment": true if that is intended.']);
        }
        try {
            $closedMemos = [];
            $pid = inv_add_payment($db, $id, $date, $amount, $method, $ref, $notes, $closedMemos);
        } catch (InvalidArgumentException $e) {
            agent_fail($e->getMessage());
        }
        agent_out(['ok' => true, 'payment_id' => $pid,
                   'message' => 'Payment of ' . fmt_money($amount, $inv['currency']) . ' recorded.',
                   'memos_closed' => $closedMemos,
                   'invoice' => agent_invoice_out(inv_get($db, $id)), 'folder' => agent_invoice_folder($db, $id)]);
    }

    // ── cancel_invoice_payment ───────────────────────────────────────────────
    case 'cancel_invoice_payment': {
        agent_require_method('POST');
        $inv    = agent_invoice($db, $in);
        $id     = (int)$inv['id'];
        $pid    = (int)($in['payment_id'] ?? 0);
        $reason = mb_substr(trim((string)($in['reason'] ?? '')), 0, 255);
        if ($pid <= 0)      agent_fail('payment_id is required (see get_invoice.payments)');
        if ($reason === '') agent_fail('reason is required');
        $st = $db->prepare("SELECT * FROM invoice_payments WHERE id = ? AND invoice_id = ?");
        $st->execute([$pid, $id]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) agent_fail('Payment ' . $pid . ' not found on invoice ' . $inv['invoice_number'], 404);
        if (!empty($p['cancelled_at'])) agent_fail('Payment ' . $pid . ' is already cancelled (' . $p['cancelled_at'] . ')', 409);
        $payment = ['id' => $pid, 'date' => $p['payment_date'], 'amount' => (float)$p['amount'],
                    'method' => $p['method'], 'reference' => $p['reference']];
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'payment' => $payment, 'reason' => $reason,
                       'balance_after' => round((float)$inv['balance_due'] + (float)$p['amount'], 2),
                       'message' => 'Dry run — nothing cancelled. Resend with "confirm": true to cancel the payment.']);
        }
        inv_cancel_payment($db, $pid, $id, $reason);
        agent_out(['ok' => true, 'dry_run' => false, 'payment' => $payment, 'reason' => $reason,
                   'invoice' => agent_invoice_out(inv_get($db, $id)), 'folder' => agent_invoice_folder($db, $id)]);
    }

    // ── cancel_invoice ───────────────────────────────────────────────────────
    // Same as "Cancel" on the invoice page (inv_cancel_invoice), but stricter: refused
    // while the invoice has active payments (money received must never vanish from
    // amount_paid) or credit notes applied elsewhere. Dry-run unless "confirm": true.
    case 'cancel_invoice': {
        agent_require_method('POST');
        $inv    = agent_invoice($db, $in);
        $id     = (int)$inv['id'];
        $num    = $inv['invoice_number'];
        $reason = mb_substr(trim((string)($in['reason'] ?? '')), 0, 255);
        if ($reason === '') agent_fail('reason is required');
        if ($inv['status'] === 'Cancelled') agent_fail('Invoice ' . $num . ' is already Cancelled', 409, ['invoice' => agent_invoice_out($inv)]);

        // Positive active payments (credit-note applications included). Negative rows are
        // credit-note refunds: checked with the credit notes below.
        $paid = [];
        foreach (inv_payments($db, $id, true) as $p) {
            if ((float)$p['amount'] <= 0.005) continue;
            $paid[] = ['id' => (int)$p['id'], 'date' => $p['payment_date'], 'amount' => (float)$p['amount'],
                       'method' => $p['method'], 'reference' => $p['reference']];
        }
        if ($paid) {
            agent_fail('Invoice ' . $num . ' has ' . count($paid) . ' active payment(s) — cancel them first with cancel_invoice_payment, or issue a credit note', 409,
                       ['invoice' => agent_invoice_out($inv), 'payments' => $paid,
                        'hint' => 'Do not work around this: ask Roberto (refund via credit note, or cancel the payments).']);
        }
        $warnings = [];
        $cnApplied = [];
        foreach (inv_credit_notes($db, $id) as $c) {
            if ($c['status'] === 'Cancelled') continue;
            $out = agent_credit_note_out($db, $c);
            $elsewhere = array_values(array_filter($out['applied_to'], function ($a) use ($id) { return $a['invoice_id'] !== $id; }));
            if ($elsewhere) {
                $cnApplied[] = ['id' => $out['id'], 'number' => $out['number'], 'total' => $out['total'], 'applied_to' => $elsewhere];
            } elseif ($out['remaining'] > 0.005) {
                $warnings[] = 'Credit note ' . $out['number'] . ' is still ' . $out['status'] . ' with ' . fmt_money($out['remaining'], $out['currency'])
                            . ' of credit: cancel it too if no credit is owed.';
            }
        }
        if ($cnApplied) {
            agent_fail('Invoice ' . $num . ' has credit notes applied to other invoices — cancel those applications first', 409,
                       ['invoice' => agent_invoice_out($inv), 'credit_notes' => $cnApplied]);
        }

        $reqId  = (int)($inv['request_id'] ?? 0);
        $before = inv_request_value_now($db, $id);
        $after  = $reqId ? inv_request_value_if_cancelled($db, $reqId, $id) : null;
        if ($reqId) {
            $rs = $db->prepare("SELECT status FROM requests WHERE id = ?");
            $rs->execute([$reqId]);
            $rStatus = (string)$rs->fetchColumn();
            if (!in_array($rStatus, ['Cancelled', 'Lost'], true)) $warnings[] = 'Request #' . $reqId . ' is still ' . ($rStatus !== '' ? $rStatus : '(no status)') . '.';
            $os = $db->prepare("SELECT invoice_number, total, currency, status FROM invoices WHERE request_id = ? AND id <> ? AND status <> 'Cancelled' ORDER BY id");
            $os->execute([$reqId, $id]);
            foreach ($os->fetchAll(PDO::FETCH_ASSOC) as $o) {
                $warnings[] = 'Request #' . $reqId . ' has another active invoice: ' . $o['invoice_number'] . ' ' . fmt_money((float)$o['total'], $o['currency'])
                            . ' (' . $o['status'] . ') — normal if the invoice was re-issued.';
            }
        }
        $memos = inv_open_payment_memos($db, $inv);
        $base = ['folder' => agent_invoice_folder($db, $id), 'reason' => $reason,
                 'request_value_before' => $before, 'request_value_after' => $after];
        if (empty($in['confirm'])) {
            foreach ($memos as $m) $warnings[] = 'Memo ' . $m['id'] . ' "' . $m['title'] . '"' . ($m['ext_key'] ? ' (' . $m['ext_key'] . ')' : '') . ' is still open: it will be closed on confirm.';
            agent_out(array_merge(['ok' => true, 'dry_run' => true, 'invoice' => agent_invoice_out($inv)], $base,
                ['memos_to_close' => $memos, 'warnings' => $warnings,
                 'message' => 'Dry run — nothing cancelled. Resend with "confirm": true to cancel invoice ' . $num . '.']));
        }
        $res = inv_cancel_invoice($db, $id, $reason);
        $closed = inv_close_payment_memos($db, $inv);
        agent_out(array_merge(['ok' => true, 'dry_run' => false, 'cancelled' => true, 'invoice' => agent_invoice_out(inv_get($db, $id))], $base,
            ['request_value_before' => $res['request_value_before'], 'request_value_after' => $res['request_value_after'],
             'memo_closed' => $closed, 'warnings' => $warnings]));
    }

    // ── restore_invoice ──────────────────────────────────────────────────────
    // Same as "Restore" on the invoice page (inv_restore_invoice). Dry-run unless "confirm": true.
    case 'restore_invoice': {
        agent_require_method('POST');
        $inv = agent_invoice($db, $in);
        $id  = (int)$inv['id'];
        if ($inv['status'] !== 'Cancelled') agent_fail('Invoice ' . $inv['invoice_number'] . ' is not Cancelled (status ' . $inv['status'] . ')', 409, ['invoice' => agent_invoice_out($inv)]);
        if (empty($in['confirm'])) {
            $sum = 0.0;
            foreach (inv_payments($db, $id, true) as $p) $sum += (float)$p['amount'];
            $sum = round($sum, 2);
            $credited  = inv_credited_total($db, $id);
            $predicted = inv_status_for('New', $sum, inv_balance_for((float)$inv['total'], $sum, $credited, inv_cn_used_total($db, $id)), $credited);
            agent_out(['ok' => true, 'dry_run' => true, 'invoice' => agent_invoice_out($inv), 'folder' => agent_invoice_folder($db, $id),
                       'final_status' => $predicted, 'active_payments_total' => $sum,
                       'message' => 'Dry run — nothing restored. Resend with "confirm": true to restore invoice ' . $inv['invoice_number'] . '.']);
        }
        $res = inv_restore_invoice($db, $id);
        agent_out(['ok' => true, 'dry_run' => false, 'restored' => true, 'invoice' => agent_invoice_out(inv_get($db, $id)),
                   'folder' => agent_invoice_folder($db, $id), 'final_status' => $res['final_status'], 'warning' => $res['warning']]);
    }

    // ── list_credit_notes ────────────────────────────────────────────────────
    case 'list_credit_notes': {
        agent_invoice_lib();
        $status = trim((string)($in['status'] ?? ''));
        if ($status !== '' && !array_key_exists($status, CN_STATUSES)) agent_fail('status must be one of: ' . implode(', ', array_keys(CN_STATUSES)));
        $limit = max(1, min(200, (int)($in['limit'] ?? 100)));
        $rows = cn_find($db, ['invoice_id' => (int)($in['invoice_id'] ?? 0), 'request_id' => (int)($in['request_id'] ?? 0),
                              'agency_id' => (int)($in['agency_id'] ?? 0), 'status' => $status], $limit);
        $out = [];
        foreach ($rows as $c) {
            $out[] = array_merge(agent_credit_note_out($db, $c), [
                'invoice_id' => (int)$c['invoice_id'], 'invoice_number' => $c['invoice_number'],
                'request_id' => !empty($c['request_id']) ? (int)$c['request_id'] : null,
                'agency_id'  => !empty($c['agency_id']) ? (int)$c['agency_id'] : null,
                'bill_to'    => $c['bill_to_name'],
            ]);
        }
        agent_out(['ok' => true, 'count' => count($out), 'credit_notes' => $out]);
    }

    // ── create_credit_note ───────────────────────────────────────────────────
    // Same as "+ Credit Note" on the invoice page, with one credit line. Never a negative
    // payment: on an unpaid invoice it lowers the balance (cn_available 0); on a paid one the
    // part above the unpaid amount is credit to client (cn_available). Dry-run unless "confirm": true.
    case 'create_credit_note': {
        agent_require_method('POST');
        $inv = agent_invoice($db, $in);
        $id  = (int)$inv['id'];
        if (!isset($in['amount']) || !is_numeric($in['amount']) || (float)$in['amount'] <= 0) agent_fail('amount must be a number > 0');
        $amount = round((float)$in['amount'], 2);
        $reason = mb_substr(trim((string)($in['reason'] ?? '')), 0, 255);
        if ($reason === '') agent_fail('reason is required');
        $date  = isset($in['date']) && $in['date'] !== '' ? agent_iso_date($in['date'], 'date') : date('Y-m-d');
        $items = [['description' => $reason, 'quantity' => 1, 'unit_price' => $amount, 'line_total' => $amount]];
        if ($errors = cn_new_errors($inv, $items, $date, inv_credited_total($db, $id))) agent_fail(implode(' ', $errors), 409, ['invoice' => agent_invoice_out($inv)]);

        $after = cn_create_preview($db, $inv, $amount);
        $warnings = [];
        if ($after['credit_to_client_after'] > 0.005) {
            $warnings[] = 'The client will have ' . fmt_money($after['credit_to_client_after'], $inv['currency'])
                        . ' of credit on this invoice: apply it to a future booking (apply_credit_note) or record a refund (refund_credit_note).';
        }
        foreach (inv_credit_notes($db, $id) as $c) {
            if ($c['status'] !== 'Cancelled' && abs((float)$c['total'] - $amount) < 0.005) {
                $warnings[] = 'Credit note ' . $c['cn_number'] . ' of the same amount already exists on this invoice.';
            }
        }
        $preview = ['amount' => $amount, 'currency' => $inv['currency'], 'date' => $date, 'reason' => $reason,
                    'balance_after' => $after['balance_after'], 'invoice_status_after' => $after['status_after'],
                    'credit_to_client_after' => $after['credit_to_client_after'], 'cn_available' => $after['cn_available'],
                    'request_value_change' => -$amount, 'warnings' => $warnings];
        if (empty($in['confirm'])) {
            agent_out(array_merge(['ok' => true, 'dry_run' => true, 'next_number' => generate_cn_number($db), 'invoice' => agent_invoice_out($inv),
                                   'message' => 'Dry run — nothing created. Resend with "confirm": true to create the credit note.'], $preview));
        }
        $new = cn_create($db, $inv, $items, $date, $reason, '', (int)$agentUser['id']);
        $cn  = cn_find($db, ['id' => $new['credit_note_id']], 1);
        agent_out(array_merge(['ok' => true, 'dry_run' => false, 'credit_note' => agent_credit_note_out($db, $cn[0]),
                               'invoice' => agent_invoice_out(inv_get($db, $id)), 'folder' => agent_invoice_folder($db, $id)], $preview));
    }

    // ── apply_credit_note ────────────────────────────────────────────────────
    // Same as "Apply Credit" on the credit note page, same currency only, with the
    // refusals of cn_apply_plan() "strict". Dry-run unless "confirm": true.
    case 'apply_credit_note': {
        agent_require_method('POST');
        $cn  = agent_credit_note($db, $in);
        $inv = agent_invoice($db, $in);
        $id  = (int)$inv['id'];
        if (isset($in['amount']) && $in['amount'] !== '' && (!is_numeric($in['amount']) || (float)$in['amount'] <= 0)) agent_fail('amount must be a number > 0');
        $amount = isset($in['amount']) && $in['amount'] !== '' ? round((float)$in['amount'], 2) : cn_remaining_credit($db, (int)$cn['id']);
        $date   = isset($in['date']) && $in['date'] !== '' ? agent_iso_date($in['date'], 'date') : date('Y-m-d');
        $notes  = mb_substr(trim((string)($in['notes'] ?? '')), 0, 255);
        $opts   = ['strict' => true, 'allow_overpaid' => !empty($in['allow_overpaid'])];
        $context = ['credit_note' => agent_credit_note_out($db, $cn), 'invoice' => agent_invoice_out($inv)];
        try {
            $plan = cn_apply_plan($db, $cn, $inv, $amount, 1.0, $opts);
        } catch (RuntimeException $e) {
            agent_fail($e->getMessage(), 409, $context);
        }
        $warnings = [];   // (its own source invoice is refused by cn_apply_plan: the credit is already deducted there)
        if (empty($in['confirm'])) {
            agent_out(array_merge(['ok' => true, 'dry_run' => true, 'date' => $date, 'warnings' => $warnings,
                                   'message' => 'Dry run — nothing applied. Resend with "confirm": true to apply the credit.'], $plan, $context));
        }
        try {
            $closedMemos = [];
            $allocId = cn_apply_to_invoice($db, (int)$cn['id'], $id, $amount, 1.0, $date, $notes, (int)$agentUser['id'], $opts, $closedMemos);
        } catch (PDOException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            agent_fail($e->getMessage(), 409, $context);
        }
        $after    = cn_find($db, ['id' => (int)$cn['id']], 1);
        $cnOut    = agent_credit_note_out($db, $after[0]);
        $invAfter = agent_invoice_out(inv_get($db, $id));
        $alloc    = array_values(array_filter($cnOut['applied_to'], fn($a) => $a['allocation_id'] === $allocId));
        // Same fields as the dry run, from the saved data.
        agent_out(array_merge(['ok' => true, 'dry_run' => false, 'allocation_id' => $allocId, 'payment_id' => $alloc[0]['payment_id'] ?? null,
                               'date' => $date, 'warnings' => $warnings, 'amount' => $plan['amount_cn']], $plan, [
                   'cn_remaining_after' => $cnOut['remaining'], 'cn_status_after' => $cnOut['status'],
                   'balance_after' => $invAfter['balance'], 'invoice_status_after' => $invAfter['status'],
                   'credit_note' => $cnOut, 'invoice' => $invAfter, 'memos_closed' => $closedMemos,
                   'folder' => agent_invoice_folder($db, $id)]));
    }

    // ── refund_credit_note ───────────────────────────────────────────────────
    // Same as "Record Refund" on the credit note page: credit paid back to the client
    // (bank transfer). The CN remaining goes down; the source invoice is not touched.
    // Dry-run unless "confirm": true.
    case 'refund_credit_note': {
        agent_require_method('POST');
        $cn = agent_credit_note($db, $in);
        $remaining = $cn['status'] === 'Cancelled' ? 0.0 : cn_remaining_credit($db, (int)$cn['id']);
        if (isset($in['amount']) && $in['amount'] !== '' && (!is_numeric($in['amount']) || (float)$in['amount'] <= 0)) agent_fail('amount must be a number > 0');
        $amount = isset($in['amount']) && $in['amount'] !== '' ? round((float)$in['amount'], 2) : $remaining;
        $date   = isset($in['date']) && $in['date'] !== '' ? agent_iso_date($in['date'], 'date') : date('Y-m-d');
        $ref    = mb_substr(trim((string)($in['reference'] ?? '')), 0, 100);
        $notes  = mb_substr(trim((string)($in['notes'] ?? '')), 0, 255);
        $context = ['credit_note' => agent_credit_note_out($db, $cn)];
        if ($cn['status'] === 'Cancelled') agent_fail('Credit note ' . $cn['cn_number'] . ' is cancelled', 409, $context);
        if ($amount <= 0.005) agent_fail('Credit note ' . $cn['cn_number'] . ' has no credit left', 409, $context);
        if ($amount > $remaining + 0.001) agent_fail('Amount exceeds remaining credit (' . fmt_money($remaining, $cn['currency']) . ')', 409, $context);
        $preview = ['amount' => $amount, 'currency' => $cn['currency'], 'date' => $date, 'reference' => $ref,
                    'cn_remaining_after' => round($remaining - $amount, 2),
                    'cn_status_after' => cn_status_for(cn_availability($db, (int)$cn['id'])['cap'], cn_allocated_amount($db, (int)$cn['id']) + $amount)];
        if (empty($in['confirm'])) {
            agent_out(array_merge(['ok' => true, 'dry_run' => true,
                                   'message' => 'Dry run — nothing recorded. Resend with "confirm": true only once the refund was actually paid.'], $preview, $context));
        }
        try {
            $allocId = cn_record_refund($db, (int)$cn['id'], $amount, $date, $ref, $notes ?: null, (int)$agentUser['id']);
        } catch (PDOException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            agent_fail($e->getMessage(), 409, $context);
        }
        $after = cn_find($db, ['id' => (int)$cn['id']], 1);
        agent_out(array_merge(['ok' => true, 'dry_run' => false, 'allocation_id' => $allocId], $preview,
                              ['credit_note' => agent_credit_note_out($db, $after[0])]));
    }

    // ── update_credit_note ───────────────────────────────────────────────────
    // Same as "Edit notes" on the credit note page (notes are printed on the CN PDF).
    // "notes": the new text, or "remove_through": cut the notes from the start up to and
    // including that text (and the blank lines after it). Dry-run (before / after) unless "confirm": true.
    case 'update_credit_note': {
        agent_require_method('POST');
        $cn  = agent_credit_note($db, $in);
        $old = str_replace("\r\n", "\n", (string)($cn['notes'] ?? ''));
        if (array_key_exists('notes', $in)) {
            $new = (string)$in['notes'];
        } elseif (trim((string)($in['remove_through'] ?? '')) !== '') {
            $marker = str_replace("\r\n", "\n", (string)$in['remove_through']);
            $pos = mb_strpos($old, $marker);
            if ($pos === false) agent_fail('remove_through text not found in the notes of ' . $cn['cn_number'], 409, ['notes' => $old]);
            $new = ltrim(mb_substr($old, $pos + mb_strlen($marker)), "\n \t");
        } else {
            agent_fail('Give "notes" (new text) or "remove_through"');
        }
        $new = trim(str_replace("\r\n", "\n", $new));
        if (mb_strlen($new) > 5000) agent_fail('notes longer than 5000 characters');
        $out = ['credit_note' => ['id' => (int)$cn['id'], 'number' => $cn['cn_number']], 'notes_before' => $old, 'notes_after' => $new,
                'changed' => $old !== $new];
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true] + $out + ['message' => 'Dry run — nothing saved. Resend with "confirm": true; then save_credit_note_pdf to refresh the PDF.']);
        }
        cn_update_notes($db, (int)$cn['id'], $new);
        agent_out(['ok' => true, 'dry_run' => false] + $out);
    }

    // ── save_credit_note_pdf ─────────────────────────────────────────────────
    // Like save_invoice_pdf: "Credit Note <number>.pdf" into the booking folder (or folder_path).
    // An existing file is kept unless "overwrite": true.
    case 'save_credit_note_pdf': {
        agent_require_method('POST');
        $cnRow = agent_credit_note($db, $in);
        $cn    = cn_get($db, (int)$cnRow['id']);
        require_once __DIR__ . '/dropbox_helper.php';
        $token = dropbox_get_access_token();
        $dir = rtrim(trim((string)($in['folder_path'] ?? '')), '/');
        if ($dir !== '') {
            if ($dir[0] !== '/') agent_fail('folder_path must be a full Dropbox path starting with /');
            if (!dropbox_path_exists($token, $dir)) agent_fail('folder_path ' . $dir . ' not found in Dropbox', 404);
        } else {
            $r = inv_linked_request($db, (int)$cn['invoice_id']);
            if (!$r || !$r['practice_code']) agent_fail('Credit note ' . $cn['cn_number'] . ' has no linked request / folder — pass folder_path', 409);
            $dir = agent_request_dropbox_dir($token, $r);
        }
        $path      = $dir . '/' . cn_pdf_dropbox_name($cn);
        $overwrite = !empty($in['overwrite']);
        $exists    = dropbox_path_exists($token, $path);
        if ($exists && !$overwrite) {
            agent_fail('File already exists: ' . $path, 409, ['path' => $path, 'hint' => 'Resend with "overwrite": true to replace it (Dropbox keeps the old version).']);
        }
        try {
            $pdf = cn_pdf($cn, cn_items($db, (int)$cn['id']));
        } catch (RuntimeException $e) {
            agent_fail($e->getMessage(), 500);
        }
        try {
            $meta = dropbox_upload_text($token, $path, $pdf, $overwrite ? 'overwrite' : 'add');
        } catch (RuntimeException $e) {
            agent_fail($e->getMessage(), stripos($e->getMessage(), 'conflict') !== false ? 409 : 502, ['path' => $path]);
        }
        agent_out(['ok' => true, 'path' => $meta['path_display'] ?? $path, 'size' => $meta['size'] ?? strlen($pdf),
                   'rev' => $meta['rev'] ?? null, 'overwritten' => $exists, 'credit_note' => agent_credit_note_out($db, $cnRow)]);
    }

    // ── cn_migrate_legacy ────────────────────────────────────────────────────
    // One-off (15 Nov 2026): credit notes created before then were recorded as a NEGATIVE
    // payment on their invoice, reopening its balance. Cancels those payments and
    // recalculates the invoices. Dry-run (before → after per invoice) unless "confirm": true.
    case 'cn_migrate_legacy': {
        agent_invoice_lib();
        if (!empty($in['confirm'])) agent_require_method('POST');
        $res = cn_migrate_legacy_payments($db, !empty($in['confirm']));
        agent_out(['ok' => true, 'count' => count($res['rows'])] + $res
                  + (empty($in['confirm']) ? ['message' => 'Dry run — nothing changed. Resend with "confirm": true to cancel these payments and recalculate.'] : []));
    }

    // ── update_folder_status ─────────────────────────────────────────────────
    // Rename a request's Dropbox folder to …_PROGRESS / _PROVISIONAL / _DEPOSIT / _BALANCE / _PAID …
    // (same as "Update Folder" on the invoice page). By request_id — no invoice needed (PROVISIONAL comes
    // before invoicing) — or by invoice_id / invoice_number (its request). Preview unless "confirm": true.
    case 'update_folder_status': {
        agent_require_method('POST');
        agent_invoice_lib();
        $reqId = (int)($in['request_id'] ?? 0);
        $invId = null;
        if (!empty($in['invoice_id']) || trim((string)($in['invoice_number'] ?? '')) !== '') {
            $inv   = agent_invoice($db, $in);
            $invId = (int)$inv['id'];
            $invRq = (int)($inv['request_id'] ?? 0);
            if ($reqId > 0 && $invRq !== $reqId) {
                $agentReqId = $reqId;
                agent_fail('Invoice ' . $inv['invoice_number'] . ' belongs to ' . ($invRq ? 'request ' . $invRq : 'no request')
                           . ', not request ' . $reqId, 409);
            }
            if ($reqId <= 0) {
                if ($invRq <= 0) agent_fail('Invoice ' . $inv['invoice_number'] . ' has no linked request / Dropbox folder', 409);
                $reqId = $invRq;
            }
        }
        if ($reqId <= 0) agent_fail('request_id (or invoice_id / invoice_number) is required');
        $agentReqId = $reqId;
        $label = strtoupper(trim((string)($in['status'] ?? '')));
        if ($label === 'PAID') $label = 'FULLY PAID';
        if (!array_key_exists($label, FOLDER_TAG_OPTIONS)) agent_fail('status must be one of: ' . implode(', ', array_keys(FOLDER_TAG_OPTIONS)));
        $folder = agent_request_folder($db, $reqId);
        if (!$folder) agent_fail('Request ' . $reqId . ' not found', 404);
        if (!$folder['folder']) agent_fail('Request ' . $reqId . ' has no Dropbox folder', 409);
        $preview = ['request_id' => $reqId, 'current' => $folder['folder'], 'new_name' => inv_folder_new_name($folder['folder'], $label),
                    'new_tag' => FOLDER_TAG_OPTIONS[$label], 'group_folder' => $folder['group_folder']];
        // Payment tags: a hint when the request's invoices do not match — never blocks (the status is Roberto's call).
        $warnings = [];
        if (in_array($preview['new_tag'], ['DEPOSIT', 'BALANCE', 'BALANCE-CASH', 'PAID'], true)) {
            $st = $db->prepare("SELECT invoice_number, amount_paid, balance_due FROM invoices
                                 WHERE request_id = ? AND status NOT IN ('Cancelled','Void') ORDER BY id");
            $st->execute([$reqId]);
            $invs = $st->fetchAll(PDO::FETCH_ASSOC);
            if (!$invs) {
                $warnings[] = 'Request ' . $reqId . ' has no active invoice.';
            } else {
                $due  = array_sum(array_map(fn($i) => max(0.0, (float)$i['balance_due']), $invs));
                $paid = array_sum(array_map(fn($i) => (float)$i['amount_paid'], $invs));
                if ($preview['new_tag'] === 'PAID' && $due > 0.005)
                    $warnings[] = 'PAID but the active invoices still have ' . round($due, 2) . ' due.';
                if (in_array($preview['new_tag'], ['BALANCE', 'BALANCE-CASH'], true) && $paid <= 0.005)
                    $warnings[] = $preview['new_tag'] . ' (deposit received) but no payment is recorded on the active invoices.';
            }
            // Born provisional, still _PROGRESS, nothing paid: _PROVISIONAL proposed instead (sales_service.php) — a hint only.
            $st = $db->prepare("SELECT id, practice_code, group_folder, dropbox_id FROM requests WHERE id = ?");
            $st->execute([$reqId]);
            if (($hint = sales_prov_hints($db, $st->fetchAll(PDO::FETCH_ASSOC))[$reqId] ?? null)) {
                $warnings[] = $hint['text'];
                $preview['provisional_proposed'] = $hint['born_provisional'];
            }
        }
        if ($warnings) $preview['warnings'] = $warnings;
        if ($preview['new_name'] === $preview['current']) {
            agent_out(array_merge(['ok' => true, 'dry_run' => empty($in['confirm']), 'unchanged' => true,
                                   'message' => 'Folder already has the ' . $preview['new_tag'] . ' tag — nothing to do.'], $preview));
        }
        // Out of _PROGRESS: the booking check must have passed (booking_gate_service.php) — 409 also on the dry run.
        if (trim((string)($folder['group_folder'] ?? '')) === '' && empty($in['confirm'])) {   // confirmed: checked in req_update_folder_status()
            require_once __DIR__ . '/includes/booking_gate_service.php';
            $gate = booking_gate_check($db, $reqId, $preview['current'], $preview['new_name'], null, 'api', true);
            if ($gate['gated']) $preview['booking_gate'] = $gate;
            if ($gate['refused']) agent_fail(booking_gate_message($gate), 409, $preview);
        }
        if (empty($in['confirm'])) {
            agent_out(array_merge(['ok' => true, 'dry_run' => true,
                                   'message' => 'Dry run — nothing renamed. Resend with "confirm": true to rename the folder.'], $preview));
        }
        try {
            $res = req_update_folder_status($db, $reqId, $label, null, 'api', $invId);
        } catch (BookingGateRefused $e) {
            agent_fail($e->getMessage(), 409, $preview + ['booking_gate' => $e->gate]);
        } catch (Throwable $e) {
            agent_fail($e->getMessage(), 502, $preview);
        }
        agent_out(['ok' => true, 'dry_run' => false, 'request_id' => $reqId, 'old_name' => $preview['current'], 'new_name' => $res['new_name'],
                   'new_tag' => $res['new_tag'], 'dropbox_url' => $res['new_url'], 'group_msg' => $res['group_msg'],
                   'folder' => agent_request_folder($db, $reqId)] + ($warnings ? ['warnings' => $warnings] : []));
    }

    // ── save_invoice_pdf ─────────────────────────────────────────────────────
    // Render the invoice PDF (Dompdf, same layout as the emailed one) and upload
    // it as "Invoice <number>.pdf" into the booking folder. An existing file is
    // kept unless "overwrite": true. Optional folder_path overrides the folder.
    case 'save_invoice_pdf': {
        agent_require_method('POST');
        $inv = agent_invoice($db, $in);
        $id  = (int)$inv['id'];
        require_once __DIR__ . '/dropbox_helper.php';
        $token = dropbox_get_access_token();

        $dir = rtrim(trim((string)($in['folder_path'] ?? '')), '/');
        if ($dir !== '') {
            if ($dir[0] !== '/') agent_fail('folder_path must be a full Dropbox path starting with /');
            if (!dropbox_path_exists($token, $dir)) agent_fail('folder_path ' . $dir . ' not found in Dropbox', 404);
        } else {
            $r = inv_linked_request($db, $id);
            if (!$r || !$r['practice_code']) agent_fail('Invoice ' . $inv['invoice_number'] . ' has no linked request / folder — pass folder_path', 409);
            $dir = agent_request_dropbox_dir($token, $r);
        }
        $path      = $dir . '/' . inv_pdf_dropbox_name($inv);
        $overwrite = !empty($in['overwrite']);
        $exists    = dropbox_path_exists($token, $path);
        if ($exists && !$overwrite) {
            agent_fail('File already exists: ' . $path, 409, ['path' => $path, 'hint' => 'Resend with "overwrite": true to replace it (Dropbox keeps the old version).']);
        }
        try {
            $pdf = inv_pdf($inv, inv_items($db, $id), inv_payments($db, $id, true), inv_credit_notes($db, $id));
        } catch (RuntimeException $e) {
            agent_fail($e->getMessage(), 500);
        }
        try {
            $meta = dropbox_upload_text($token, $path, $pdf, $overwrite ? 'overwrite' : 'add');
        } catch (RuntimeException $e) {
            agent_fail($e->getMessage(), stripos($e->getMessage(), 'conflict') !== false ? 409 : 502, ['path' => $path]);
        }
        agent_out(['ok' => true, 'path' => $meta['path_display'] ?? $path, 'size' => $meta['size'] ?? strlen($pdf),
                   'rev' => $meta['rev'] ?? null, 'overwritten' => $exists,
                   'invoice' => agent_invoice_out($inv)]);
    }

    // ── send_invoice_email ───────────────────────────────────────────────────
    // Same as "Send by email" on the invoice page: PDF attached, From noreply@,
    // Reply-To accountant@. Defaults from inv_mail_defaults(): To = request email,
    // Cc = accountant@ + the request's sales. Dry-run unless "confirm": true.
    case 'send_invoice_email': {
        agent_require_method('POST');
        $inv = agent_invoice($db, $in);
        $id  = (int)$inv['id'];
        $def = inv_mail_defaults($db, $inv);
        $to  = array_key_exists('to', $in) ? $in['to'] : $def['to'];
        // "cc" absent → default; "cc": "" / [] → no Cc. "cc_sales": false drops the sales from the default.
        $cc  = array_key_exists('cc', $in) ? $in['cc'] : $def['cc'];
        $sales = inv_sales_contact($db, $id);
        if (!array_key_exists('cc', $in) && isset($in['cc_sales']) && !$in['cc_sales'] && $sales) {
            $cc = array_values(array_filter(inv_mail_addrs($cc), fn($a) => strcasecmp($a, $sales['email']) !== 0));
        }
        $subject = trim((string)($in['subject'] ?? '')) ?: $def['subject'];
        $body    = trim((string)($in['body'] ?? ''))    ?: $def['body'];
        [$toList, $ccList] = inv_mail_recipients($to, $cc);
        if (!$toList) agent_fail('No valid To address — the linked request has no email; pass "to"', 400, ['defaults' => $def]);
        $email = ['to' => $toList, 'cc' => $ccList, 'subject' => $subject, 'body' => $body,
                  'attachment' => inv_mail_filename($inv), 'from' => 'noreply@savannahexplorers.com', 'reply_to' => 'accountant@savannahexplorers.com'];
        $warnings = [];
        if ($inv['status'] === 'Cancelled') $warnings[] = 'Invoice ' . $inv['invoice_number'] . ' is Cancelled.';
        if ($sales && !in_array(strtolower($sales['email']), array_map('strtolower', array_merge($toList, $ccList)), true)) {
            $warnings[] = 'The sales of the request (' . $sales['name'] . ') is not in To / Cc.';
        }
        $extra = ['invoice' => agent_invoice_out($inv), 'sales' => $sales, 'warnings' => $warnings];
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'email' => $email,
                       'message' => 'Dry run — not sent. Resend with "confirm": true to send.'] + $extra);
        }
        try {
            $sent = inv_send_email($db, $inv, $toList, $ccList, $subject, $body);
        } catch (InvalidArgumentException $e) {
            agent_fail($e->getMessage());
        } catch (Throwable $e) {
            agent_fail($e->getMessage(), 502);
        }
        $eventId = $sent['timeline_event_id'];
        unset($sent['timeline_event_id']);
        agent_out(['ok' => true, 'dry_run' => false, 'message' => 'Sent', 'email' => $sent + ['body' => $body],
                   'timeline_event_id' => $eventId] + $extra);
    }

    // ── memo_list ────────────────────────────────────────────────────────────
    // The owner's Memo Board: active memos (open / doing / waiting) by default.
    case 'memo_list': {
        $owner  = agent_memo_owner($db);
        $where  = "m.user_id = ? AND m.deleted_at IS NULL";
        $args   = [$owner['id']];
        $status = array_filter(array_map('trim', explode(',', (string)($in['status'] ?? 'open,doing,waiting'))));
        $status = array_values(array_intersect($status, MEMO_STATUSES));
        if (!$status) agent_fail('status must be a comma list of: ' . implode(', ', MEMO_STATUSES));
        $where .= " AND m.status IN (" . implode(',', array_fill(0, count($status), '?')) . ")";
        $args = array_merge($args, $status);
        $q = trim((string)($in['q'] ?? ''));
        if ($q !== '') { $where .= " AND (m.title LIKE ? OR m.body LIKE ? OR m.waiting_on LIKE ?)"; array_push($args, "%$q%", "%$q%", "%$q%"); }
        if ((int)($in['request_id'] ?? 0) > 0) { $where .= " AND m.request_id = ?"; $args[] = (int)$in['request_id']; }
        if ((int)($in['invoice_id'] ?? 0) > 0) { $where .= " AND m.invoice_id = ?"; $args[] = (int)$in['invoice_id']; }
        if (trim((string)($in['ext_key'] ?? '')) !== '') { $where .= " AND m.ext_key = ?"; $args[] = trim($in['ext_key']); }
        if (!empty($in['follow_up_due'])) { $where .= " AND m.due_date <= ?"; $args[] = date('Y-m-d'); }
        $rows = agent_memo_rows($db, $where, $args);
        agent_out(['ok' => true, 'owner' => $owner['full_name'], 'count' => count($rows), 'memos' => $rows]);
    }

    // ── memo_save ────────────────────────────────────────────────────────────
    // Create, or update when id / ext_key matches one of the owner's memos.
    case 'memo_save': {
        agent_require_method('POST');
        $owner = agent_memo_owner($db);
        $cur   = agent_memo_find($db, $owner['id'], $in);
        if ((int)($in['id'] ?? 0) > 0 && !$cur) agent_fail('Memo ' . (int)$in['id'] . ' not found on ' . $owner['full_name'] . "'s board", 404);
        $f = [];   // column => value, only for the fields given (update) / all (create)
        $has = function ($k) use ($in) { return array_key_exists($k, $in); };

        if ($has('title') || !$cur) {
            $t = trim((string)($in['title'] ?? ''));
            if ($t === '') agent_fail('title is required');
            $f['title'] = mb_substr($t, 0, 255);
        }
        if ($has('body'))      $f['body'] = memo_text_to_html($in['body']);
        if ($has('status') || !$cur) {
            $s = (string)($in['status'] ?? 'open');
            if (!in_array($s, ['open', 'doing', 'waiting'], true)) agent_fail('status must be open, doing or waiting (use memo_set_status to close)');
            $f['status'] = $s;
        }
        if ($has('waiting_on')) $f['waiting_on'] = trim((string)$in['waiting_on']) !== '' ? mb_substr(trim($in['waiting_on']), 0, 120) : null;
        if ($has('priority')) {
            if (!in_array($in['priority'], ['low', 'normal', 'high'], true)) agent_fail('priority must be low, normal or high');
            $f['priority'] = $in['priority'];
        }
        if ($has('due_date'))  $f['due_date'] = $in['due_date'] ? agent_iso_date($in['due_date'], 'due_date') : null;
        if ($has('reminder_at')) {
            $r = trim((string)$in['reminder_at']);
            if ($r !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}$/', $r)) agent_fail('reminder_at must be "YYYY-MM-DD HH:MM" (EAT)');
            $f['reminder_at'] = $r !== '' ? str_replace('T', ' ', $r) . ':00' : null;
            $f['reminder_sent'] = 0;
        }
        if ($has('request_id')) {
            $f['request_id'] = (int)$in['request_id'] > 0 ? (int)agent_request($db, $in['request_id'])['id'] : null;
        }
        if ($has('invoice_id') || $has('invoice_number')) {
            $inv = memo_find_invoice($db, $in['invoice_id'] ?? $in['invoice_number'] ?? '');
            if (!$inv && trim((string)($in['invoice_id'] ?? $in['invoice_number'] ?? '')) !== '') agent_fail('Invoice not found', 404);
            $f['invoice_id'] = $inv ? (int)$inv['id'] : null;
            if ($inv && $inv['request_id'] && !array_key_exists('request_id', $f) && (!$cur || !$cur['request_id'])) $f['request_id'] = (int)$inv['request_id'];
        }
        if ($has('auto_close_on_payment')) $f['auto_close'] = !empty($in['auto_close_on_payment']) ? 'payment' : null;
        if ($has('ext_key')) $f['ext_key'] = trim((string)$in['ext_key']) !== '' ? mb_substr(trim($in['ext_key']), 0, 120) : null;

        // Waiting with a follow-up date and no reminder → email reminder that morning at 08:00.
        $status = $f['status'] ?? ($cur['status'] ?? 'open');
        $due    = array_key_exists('due_date', $f) ? $f['due_date'] : ($cur['due_date'] ?? null);
        $rem    = array_key_exists('reminder_at', $f) ? $f['reminder_at'] : ($cur['reminder_at'] ?? null);
        if ($status === 'waiting' && $due && !$rem && !$has('reminder_at')) { $f['reminder_at'] = $due . ' 08:00:00'; $f['reminder_sent'] = 0; }
        $invId = array_key_exists('invoice_id', $f) ? $f['invoice_id'] : ($cur['invoice_id'] ?? null);
        if (($f['auto_close'] ?? null) === 'payment' && !$invId) agent_fail('auto_close_on_payment needs an invoice (invoice_id or invoice_number)');

        $now = date('Y-m-d H:i:s');
        if ($cur) {
            $id = (int)$cur['id'];
            if ($f) {
                $f['updated_at'] = $now;
                $db->prepare("UPDATE memos SET " . implode(', ', array_map(function ($c) { return $c . ' = ?'; }, array_keys($f))) . " WHERE id = ?")
                   ->execute(array_merge(array_values($f), [$id]));
            }
        } else {
            $f += ['user_id' => $owner['id'], 'type' => 'todo', 'priority' => 'normal', 'pinned' => 0, 'reminder_sent' => 0,
                   'recur_rule' => 'none', 'sort_order' => 0, 'source' => 'claude', 'created_at' => $now, 'updated_at' => $now];
            $db->prepare("INSERT INTO memos (" . implode(', ', array_keys($f)) . ") VALUES (" . implode(',', array_fill(0, count($f), '?')) . ")")
               ->execute(array_values($f));
            $id = (int)$db->lastInsertId();
        }
        if ($has('next_steps')) {
            if (!is_array($in['next_steps'])) agent_fail('next_steps must be a list of {title, days_after?, body?}');
            memo_set_next_steps($db, $id, $in['next_steps']);
        }
        $row = agent_memo_rows($db, "m.id = ?", [$id]);
        agent_out(['ok' => true, 'created' => !$cur, 'owner' => $owner['full_name'], 'memo' => $row[0] ?? null,
                   'request_id' => $row[0]['request_id'] ?? null]);
    }

    // ── memo_set_status ──────────────────────────────────────────────────────
    // done → closes it (optional note appended) and opens its next steps.
    case 'memo_set_status': {
        agent_require_method('POST');
        $owner = agent_memo_owner($db);
        $cur   = agent_memo_find($db, $owner['id'], $in);
        if (!$cur) agent_fail('Memo not found (give id or ext_key)', 404);
        $s = (string)($in['status'] ?? '');
        if (!in_array($s, ['open', 'doing', 'waiting', 'done', 'archived'], true)) agent_fail('status must be open, doing, waiting, done or archived');
        $opened = [];
        if ($s === 'done') {
            $opened = memo_close($db, $cur['id'], (string)($in['note'] ?? ''));
        } else {
            $db->prepare("UPDATE memos SET status = ?, updated_at = ? WHERE id = ?")->execute([$s, date('Y-m-d H:i:s'), (int)$cur['id']]);
        }
        $row = agent_memo_rows($db, "m.id = ?", [(int)$cur['id']]);
        agent_out(['ok' => true, 'memo' => $row[0] ?? null,
                   'opened_next' => $opened ? agent_memo_rows($db, "m.id IN (" . implode(',', array_map('intval', $opened)) . ")", []) : []]);
    }

    // ── memo_delete ──────────────────────────────────────────────────────────
    // Same as the bin on the Memo Board (memo_delete(): soft, deleted_at). id, ext_key
    // or ids[] (max 50); one unknown id → nothing deleted. Dry-run unless "confirm": true.
    case 'memo_delete': {
        agent_require_method('POST');
        $owner = agent_memo_owner($db);
        $keys  = [];
        if (isset($in['ids'])) {
            if (!is_array($in['ids'])) agent_fail('ids must be an array of memo ids');
            foreach ($in['ids'] as $v) { if ((int)$v > 0) $keys[(int)$v] = ['id' => (int)$v]; }
            $keys = array_values($keys);
        } elseif ((int)($in['id'] ?? 0) > 0 || trim((string)($in['ext_key'] ?? '')) !== '') {
            $keys = [$in];
        }
        if (!$keys) agent_fail('id, ext_key or ids is required');
        if (count($keys) > 50) agent_fail('At most 50 ids per call');
        $found = []; $missing = [];
        foreach ($keys as $k) {
            $m = agent_memo_find($db, $owner['id'], $k);
            if ($m) $found[(int)$m['id']] = true;
            else    $missing[] = isset($k['id']) && (int)$k['id'] > 0 ? (int)$k['id'] : trim((string)($k['ext_key'] ?? ''));
        }
        if ($missing) agent_fail('Memo not found on ' . $owner['full_name'] . "'s board: " . implode(', ', $missing) . ' — nothing deleted', 404,
                                 ['not_found' => $missing]);
        $ids  = array_keys($found);
        $rows = agent_memo_rows($db, "m.id IN (" . implode(',', $ids) . ")", []);
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'to_delete' => count($ids), 'memos' => $rows,
                       'message' => 'Dry run — nothing deleted. Resend with "confirm": true.']);
        }
        $deleted = [];
        foreach ($ids as $mid) { if (memo_delete($db, $mid, $owner['id'])) $deleted[] = $mid; }
        agent_out(['ok' => true, 'deleted' => $deleted, 'memos' => $rows]);
    }

    // ── routine_status / routine_done ────────────────────────────────────────
    // The owner's recurring checks (Memo Board top strip): due / count / last done.
    case 'routine_status': {
        $owner = agent_memo_owner($db);
        agent_out(['ok' => true, 'owner' => $owner['full_name'], 'routines' => memo_routines_status($db, $owner['id'])]);
    }

    case 'routine_done': {
        agent_require_method('POST');
        $owner = agent_memo_owner($db);
        $key   = (string)($in['key'] ?? '');
        if (!memo_routine_done($db, $owner['id'], $key, (string)($in['note'] ?? ''), 'claude')) {
            agent_fail('key must be one of: ' . implode(', ', array_keys(MEMO_ROUTINES)));
        }
        agent_out(['ok' => true, 'routines' => memo_routines_status($db, $owner['id'])]);
    }

    // ── import_zoho_invoice ──────────────────────────────────────────────────
    // Bring an old Zoho invoice (e.g. INV-002417) into Hub with its original
    // number. Fields as api_import.php; Claude reads the Zoho PDF itself.
    // Dry-run unless "confirm": true.
    case 'import_zoho_invoice': {
        agent_require_method('POST');
        agent_invoice_lib();
        $num = trim((string)($in['invoice_number'] ?? ''));
        if ($num === '') agent_fail('invoice_number is required (the Zoho number, e.g. INV-002417)');
        $st = $db->prepare("SELECT id FROM invoices WHERE invoice_number = ?");
        $st->execute([$num]);
        if ($dupId = (int)($st->fetchColumn() ?: 0)) {
            agent_fail('Invoice ' . $num . ' already exists in Hub', 409, ['invoice_id' => $dupId]);
        }
        if ((int)($in['request_id'] ?? 0) > 0) agent_request($db, $in['request_id']);
        $in['issue_date'] = agent_iso_date($in['issue_date'] ?? '', 'issue_date');
        if (!empty($in['due_date']))     $in['due_date']     = agent_iso_date($in['due_date'], 'due_date');
        if (!empty($in['payment_date'])) $in['payment_date'] = agent_iso_date($in['payment_date'], 'payment_date');
        $items = isset($in['items']) && is_array($in['items']) ? $in['items'] : [];
        if (!$items) agent_fail('items is required: [{description, quantity, unit_price, line_total?}, …]');
        $sum = 0.0;
        foreach ($items as $k => $it) {
            if (trim((string)($it['description'] ?? '')) === '') agent_fail('items[' . $k . ']: description is required');
            $qty = (float)($it['quantity'] ?? 1);
            $sum += round((float)($it['line_total'] ?? $qty * (float)($it['unit_price'] ?? 0)), 2);
        }
        $sum = round($sum, 2);
        if (isset($in['total']) && abs((float)$in['total'] - $sum) > 0.01) {
            agent_fail('Items add up to ' . $sum . ', not the given total ' . $in['total'], 422);
        }
        $paid = round((float)($in['payment_amount'] ?? 0), 2);
        $body = array_merge($in, ['invoice_number_mode' => 'original', 'invoice_number' => $num]);
        $summary = ['invoice_number' => $num, 'bill_to' => $in['bill_to_name'] ?? '', 'currency' => $in['currency'] ?? 'USD',
                    'issue_date' => $in['issue_date'], 'items' => count($items), 'total' => $sum,
                    'paid' => $paid, 'balance' => round($sum - $paid, 2), 'request_id' => $agentReqId];
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'would_create' => $summary,
                       'message' => 'Dry run — nothing created. Resend with "confirm": true to import.']);
        }
        try {
            $res = inv_import($db, $body, (int)$agentUser['id']);
        } catch (InvalidArgumentException $e) {
            agent_fail($e->getMessage(), 422);
        } catch (DomainException $e) {
            agent_fail($e->getMessage(), 409);
        }
        agent_out(['ok' => true, 'dry_run' => false, 'invoice' => agent_invoice_out(inv_get($db, $res['invoice_id']))]);
    }

    // ── create_invoice ───────────────────────────────────────────────────────
    // Same as "New Invoice" (invoice_add.php): number SE-/SH-YYYY-NNNN, status New.
    // A request invoice is checked against the Calc Excel (pax, total) like the page:
    // a difference blocks it unless its key is in "ignore_checks". Dry-run unless "confirm": true.
    case 'create_invoice': {
        agent_require_method('POST');
        agent_invoice_lib();
        $prep = inv_prepare(agent_invoice_input($db, $in, true));
        if ($prep['errors']) agent_fail(implode(' ', $prep['errors']), 422);
        $f = $prep['fields']; $items = $prep['items'];
        $total = inv_items_total($items);
        if (isset($in['total']) && abs((float)$in['total'] - $total) > 0.01) {
            agent_fail('Items add up to ' . $total . ', not the given total ' . $in['total'], 422);
        }
        // The same request already billed for the same amount → probably a double.
        if ($f['request_id'] && empty($in['allow_duplicate'])) {
            $st = $db->prepare("SELECT * FROM invoices WHERE request_id = ? AND status <> 'Cancelled' AND ABS(total - ?) < 0.005 AND currency = ?");
            $st->execute([$f['request_id'], $total, $f['currency']]);
            if ($dup = $st->fetch(PDO::FETCH_ASSOC)) {
                agent_fail('Request ' . $f['request_id'] . ' already has invoice ' . $dup['invoice_number'] . ' for ' . fmt_money($total, $f['currency']), 409,
                           ['duplicate' => agent_invoice_out($dup), 'hint' => 'Resend with "allow_duplicate": true if it really is a second invoice.']);
            }
        }
        // Calc Excel check (request invoices only), as on the page.
        $calc = null; $check = null; $ignored = [];
        if ($f['request_id']) {
            require_once __DIR__ . '/../invoices/includes/invoice_calc.php';
            $calc  = ic_read_request(agent_request($db, $f['request_id']), trim((string)($in['calc_sheet'] ?? '')));
            $fails = ic_check($calc, $items, $f['currency']);
            $ign   = $in['ignore_checks'] ?? [];
            $ign   = $ign === true ? array_keys($fails) : array_map('strval', (array)$ign);
            $ignored = array_values(array_intersect_key($fails, array_flip($ign)));
            $check = ['status' => $calc['status'], 'file' => $calc['file'] ?? '', 'sheet' => $calc['sheet'] ?? '',
                      'sheets' => $calc['sheets'] ?? [], 'excel_pax' => $calc['pax'] ?? null, 'excel_total' => $calc['total'] ?? null,
                      'failed' => $fails, 'ignored' => array_keys(array_intersect_key($fails, array_flip($ign)))];
            $blocking = array_diff_key($fails, array_flip($ign));
            if ($blocking && !empty($in['confirm'])) {
                agent_fail('The invoice does not match the Calc Excel', 409, ['calc_check' => $check,
                           'hint' => 'Fix the lines, or resend with "ignore_checks": ["' . implode('","', array_keys($blocking)) . '"] (calc_sheet to pick another sheet).']);
            }
        }
        $summary = ['issuer' => $f['issuer'], 'number_prefix' => $f['issuer'] === 'Savannah Explorers Ltd' ? 'SE' : 'SH',
                    'bill_to' => $f['bill_to_name'], 'bill_to_address' => $f['bill_to_address'], 'currency' => $f['currency'],
                    'issue_date' => $f['issue_date'], 'due_date' => $f['due_date'], 'terms' => $f['terms'],
                    'terms_conditions' => $f['terms_conditions'], 'request_id' => $f['request_id'],
                    'items' => agent_invoice_items_out($items), 'total' => $total];
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'would_create' => $summary, 'calc_check' => $check,
                       'message' => 'Dry run — nothing created. Resend with "confirm": true to create the invoice.']);
        }
        $res = inv_create($db, $f, $items, (int)$agentUser['id']);
        if ($calc !== null) {
            try { ic_log($db, $res['invoice_id'], $f['request_id'], $calc, $ignored, false, (int)$agentUser['id']); }
            catch (Throwable $e) { error_log('ic_log failed for invoice ' . $res['invoice_id'] . ': ' . $e->getMessage()); }
        }
        agent_out(['ok' => true, 'dry_run' => false, 'invoice' => agent_invoice_out(inv_get($db, $res['invoice_id'])),
                   'items' => agent_invoice_items_out($items), 'calc_check' => $check,
                   'folder' => agent_invoice_folder($db, $res['invoice_id'])]);
    }

    // ── update_invoice ───────────────────────────────────────────────────────
    // Same as "Edit Invoice": only the fields given change; "items" replaces all the lines.
    // Not on a Cancelled invoice; the issuer stays (it is in the number); currency only
    // without payments; a total below what is paid needs "allow_overpaid". Dry-run unless "confirm": true.
    case 'update_invoice': {
        agent_require_method('POST');
        $inv = agent_invoice($db, $in);
        $id  = (int)$inv['id'];
        if ($inv['status'] === 'Cancelled') agent_fail('Invoice ' . $inv['invoice_number'] . ' is Cancelled — it cannot be edited', 409);
        $input = agent_invoice_input($db, $in, false);
        unset($input['request_id']);
        $src = isset($in['fields']) && is_array($in['fields']) ? $in['fields'] : $in;
        if (array_key_exists('request_id', $src)) {      // 0 / null = unlink
            $input['request_id'] = (int)$src['request_id'];
            if ($input['request_id'] > 0) agent_request($db, $input['request_id']);
        }
        if (!array_diff(array_keys($input), ['customer_id']) && empty($src['agency_id'])) {
            agent_fail('Nothing to change: give fields (bill_to_name, bill_to_address, issue_date, due_date, terms, notes, terms_conditions, currency, request_id, follow_up…) and/or items');
        }
        $prep = inv_prepare($input, $inv);
        if ($prep['errors']) agent_fail(implode(' ', $prep['errors']), 422);
        $f = $prep['fields'];
        if ($f['issuer'] !== $inv['issuer']) {
            agent_fail('The issuer cannot change: ' . $inv['invoice_number'] . ' is a ' . $inv['issuer'] . ' number. Cancel it and create a new invoice instead.', 409);
        }
        $paid = round((float)$inv['amount_paid'], 2);
        if ($f['currency'] !== $inv['currency'] && count(inv_payments($db, $id, true)) > 0) {
            agent_fail('The currency cannot change: invoice ' . $inv['invoice_number'] . ' has payments', 409);
        }
        $oldItems = inv_items($db, $id);
        $newTotal = $prep['items'] !== null ? inv_items_total($prep['items']) : round((float)$inv['total'], 2);
        if (isset($in['total']) && abs((float)$in['total'] - $newTotal) > 0.01) {
            agent_fail('Items add up to ' . $newTotal . ', not the given total ' . $in['total'], 422);
        }
        if ($newTotal < $paid - 0.005 && empty($in['allow_overpaid'])) {
            agent_fail('New total ' . fmt_money($newTotal, $f['currency']) . ' is below the amount already paid ' . fmt_money($paid, $inv['currency']), 409,
                       ['hint' => 'Resend with "allow_overpaid": true if intended (then issue a credit note for the refund).']);
        }
        $changes = [];
        foreach ($f as $k => $v) {
            $old = $inv[$k] ?? null;
            if ((string)$old !== (string)$v && !($old === null && $v === null)) $changes[$k] = ['from' => $old, 'to' => $v];
        }
        if ($prep['items'] !== null) {
            $changes['items'] = ['from' => agent_invoice_items_out($oldItems), 'to' => agent_invoice_items_out($prep['items'])];
            $changes['total'] = ['from' => round((float)$inv['total'], 2), 'to' => $newTotal];
        }
        if (!$changes) agent_out(['ok' => true, 'unchanged' => true, 'invoice' => agent_invoice_out($inv)]);
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'invoice' => agent_invoice_out($inv), 'changes' => $changes,
                       'balance_after' => round($newTotal - $paid, 2),
                       'message' => 'Dry run — nothing saved. Resend with "confirm": true to save.']);
        }
        inv_update($db, $id, $f, $prep['items']);
        $after = inv_get($db, $id);
        agent_out(['ok' => true, 'dry_run' => false, 'changes' => $changes, 'invoice' => agent_invoice_out($after),
                   'folder' => agent_invoice_folder($db, $id),
                   'hint' => 'The PDF in Dropbox is not updated: run save_invoice_pdf with "overwrite": true if it was saved before.']);
    }

    // ── Mailboxes info@ / Gmail ──────────────────────────────────────────────
    // IMAP on the BlueHost mailbox (default) or Gmail ("mailbox": "gmail"), so Claude
    // doesn't log in to webmail. Reading never marks as seen unless "mark_seen": true. No delete action.
    case 'mail_folders': {
        agent_mail_lib($in);
        agent_out(['ok' => true, 'mailbox' => mbx_account()['user'], 'folders' => mbx_folders()]);
    }

    case 'mail_list': {
        agent_mail_lib($in);
        foreach (['since', 'before'] as $k) if (!empty($in[$k])) $in[$k] = agent_iso_date($in[$k], $k);
        $flt = [
            'unseen'  => !empty($in['unseen']) && $in['unseen'] !== '0',
            'flagged' => !empty($in['flagged']) && $in['flagged'] !== '0',
            'from' => $in['from'] ?? '', 'to' => $in['to'] ?? '', 'subject' => $in['subject'] ?? '',
            'text' => $in['q'] ?? '', 'since' => $in['since'] ?? '', 'before' => $in['before'] ?? '',
        ];
        $res = mbx_list((string)($in['folder'] ?? 'INBOX'), $flt, (int)($in['limit'] ?? 30), (int)($in['offset'] ?? 0));
        agent_out(['ok' => true] + $res);
    }

    case 'mail_get': {
        agent_mail_lib($in);
        $uid = (int)($in['uid'] ?? 0);
        if ($uid <= 0) agent_fail('uid is required');
        $folder = (string)($in['folder'] ?? 'INBOX');
        $markSeen = !empty($in['mark_seen']) && $in['mark_seen'] !== '0';
        $msg = mbx_get($folder, $uid, $markSeen);
        if (!$msg) agent_fail('Message uid ' . $uid . ' not found in ' . $folder, 404);
        // With request_id: a client email read in the mail round goes into that request's timeline (once per message).
        $logged = null;
        if ((int)($in['request_id'] ?? 0) > 0) {
            $r = agent_request($db, $in['request_id']);
            $logged = agent_tl_log_mail($db, (int)$r['id'], 'mail_received', $msg['subject'] ?? '', $msg['message_id'] ?? '',
                'From: ' . agent_tl_addr($msg['from'] ?? []) . "\n" . 'Date: ' . ($msg['date'] ?? '') . "\n\n" . tl_cut((string)($msg['body'] ?? ''), 1500),
                ['mail_box' => agent_mail_box_ref(), 'mail_folder' => $folder, 'mail_uid' => $uid]);
        }
        agent_out(['ok' => true, 'message' => $msg] + ($logged !== null ? ['timeline_event_id' => $logged] : []));
    }

    // Returns the file as base64, or with request_id / folder_path saves it to
    // Dropbox (booking folder) instead. Existing file kept unless "overwrite": true.
    case 'mail_attachment': {
        agent_mail_lib($in);
        $uid  = (int)($in['uid'] ?? 0);
        $part = trim((string)($in['part'] ?? ''));
        if ($uid <= 0 || !preg_match('/^\d+(\.\d+)*$/', $part)) agent_fail('uid and part (from mail_get attachments) are required');
        $folder = (string)($in['folder'] ?? 'INBOX');
        try {
            $att = mbx_attachment($folder, $uid, $part);
        } catch (RuntimeException $e) {
            agent_fail($e->getMessage(), 413);
        }
        if (!$att) agent_fail('Attachment ' . $part . ' not found in message ' . $uid, 404);
        $info = ['uid' => $uid, 'part' => $part, 'name' => $att['name'], 'mime' => $att['mime'], 'size' => $att['size']];
        agent_attachment_out($db, $in, $info, $att['content']);
    }

    case 'mail_flag': {
        agent_require_method('POST');
        agent_mail_lib($in);
        $uids = agent_mail_uids($in);
        $seen = array_key_exists('seen', $in) ? (bool)$in['seen'] : null;
        $flag = array_key_exists('flagged', $in) ? (bool)$in['flagged'] : null;
        if ($seen === null && $flag === null) agent_fail('Give seen and/or flagged (true / false)');
        $folder = (string)($in['folder'] ?? 'INBOX');
        mbx_flag($folder, $uids, $seen, $flag);
        agent_out(['ok' => true, 'folder' => $folder, 'uids' => $uids, 'seen' => $seen, 'flagged' => $flag]);
    }

    // Move to another existing folder (e.g. INBOX.Archive). Dry-run unless "confirm": true.
    case 'mail_move': {
        agent_require_method('POST');
        agent_mail_lib($in);
        $uids = agent_mail_uids($in);
        $folder = (string)($in['folder'] ?? 'INBOX');
        $to = trim((string)($in['to_folder'] ?? ''));
        if ($to === '') agent_fail('to_folder is required (see mail_folders)');
        if ($to === $folder) agent_fail('to_folder is the same as folder');
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'would_move' => ['from' => $folder, 'to' => $to, 'uids' => $uids],
                       'message' => 'Dry run — nothing moved. Resend with "confirm": true.']);
        }
        try {
            mbx_move($folder, $uids, $to);
        } catch (InvalidArgumentException $e) {
            agent_fail($e->getMessage(), 404);
        }
        agent_out(['ok' => true, 'dry_run' => false, 'moved' => ['from' => $folder, 'to' => $to, 'uids' => $uids]]);
    }

    // Save a message in Drafts: Roberto reviews and sends it from webmail / Gmail / phone.
    case 'mail_draft':
    // Send (copy in Sent, original marked answered). Dry-run unless "confirm": true.
    // "from": info (default, info@ — replies to mail that came there) | gmail (new mails, staff mails).
    case 'mail_send': {
        agent_require_method('POST');
        agent_mail_lib($in, isset($in['from']) ? 'from' : 'mailbox');
        try {
            $composed = mbx_compose($in);
        } catch (InvalidArgumentException $e) {
            agent_fail($e->getMessage());
        }
        $email = $composed['summary'];
        // Optional request_id: a confirmed send is logged in that request's timeline.
        $mailReq = (int)($in['request_id'] ?? 0) > 0 ? agent_request($db, $in['request_id']) : null;
        if ($agentAction === 'mail_draft') {
            $box = mbx_save_draft($composed);
            agent_out(['ok' => true, 'saved_in' => $box, 'email' => $email, 'request_id' => $mailReq ? (int)$mailReq['id'] : null]);
        }
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'email' => $email, 'request_id' => $mailReq ? (int)$mailReq['id'] : null,
                       'message' => 'Dry run — not sent. Resend with "confirm": true to send.']);
        }
        $res = mbx_send($composed);
        $logged = null;
        if ($mailReq) {
            $logged = agent_tl_log_mail($db, (int)$mailReq['id'], 'mail_sent', (string)$email['subject'], '',
                'To: ' . agent_tl_addr($email['to'] ?? []) . (!empty($email['cc']) ? "\nCc: " . agent_tl_addr($email['cc']) : '') . "\n\n"
                . tl_cut((string)$email['body'], 1500),
                ['mail_box' => agent_mail_box_ref(), 'in_reply_to' => $email['in_reply_to'] ?? null]);
        }
        agent_out(['ok' => true, 'dry_run' => false, 'message' => 'Sent', 'sent_folder' => $res['sent_folder'],
                   'warning' => $res['warning'], 'email' => $email] + ($logged !== null ? ['timeline_event_id' => $logged] : []));
    }

    // ── Request timeline ─────────────────────────────────────────────────────
    // History + summary per request, so a new session can pick up a practice.
    case 'timeline_list': {
        $r = agent_request($db, $in['request_id'] ?? 0);
        $since = null;
        if (trim((string)($in['since'] ?? '')) !== '') {
            $since = tl_datetime($in['since']);
            if ($since === null) agent_fail('since must be "YYYY-MM-DD[ HH:MM]"');
        }
        $types = is_array($in['types'] ?? null) ? $in['types'] : array_filter(array_map('trim', explode(',', (string)($in['types'] ?? ''))));
        $bad = array_diff($types, array_keys(TL_TYPES));
        if ($bad) agent_fail('Unknown types: ' . implode(', ', $bad), 400, ['types' => array_keys(TL_TYPES)]);
        $events = tl_list($db, (int)$r['id'], ['limit' => (int)($in['limit'] ?? 50), 'since' => $since, 'types' => $types,
                                                'include_hidden' => !empty($in['include_hidden']) && $in['include_hidden'] !== '0',
                                                'include_notes' => !isset($in['include_notes']) || !empty($in['include_notes'])]);
        agent_out(['ok' => true, 'request' => agent_request_out($r), 'summary' => tl_summary_get($db, (int)$r['id']),
                   'count' => count($events), 'events' => $events]);
    }

    // Append an event. Written directly (no confirm): events are append-only and can be hidden.
    case 'timeline_add': {
        agent_require_method('POST');
        $r = agent_request($db, $in['request_id'] ?? 0);
        $v = tl_event_input($in);
        if ($v['errors']) agent_fail(implode(' ', $v['errors']), 400, ['types' => array_keys(TL_TYPES)]);
        $id = tl_add($db, (int)$r['id'], $in, agent_tl_author($in));
        agent_out(['ok' => true, 'event_id' => $id, 'event' => tl_event($db, $id), 'warnings' => $v['warnings']]);
    }

    // Change an event (title, body, next_step, event_at, refs, session_url, pinned, hidden).
    // System events: only pinned / hidden. Preview unless "confirm": true.
    case 'timeline_update': {
        agent_require_method('POST');
        $ev = tl_event($db, (int)($in['event_id'] ?? 0));
        if (!$ev) agent_fail('event_id not found', 404);
        $agentReqId = $ev['request_id'];
        $fields = array_diff_key($in, ['event_id' => 1, 'confirm' => 1, 'source' => 1]);
        if (!$fields) agent_fail('Nothing to change: give title, body, next_step, event_at, refs, session_url, pinned or hidden');
        if (empty($in['confirm'])) {
            if ($ev['author_type'] === 'system' && array_diff(array_keys($fields), ['pinned', 'hidden'])) agent_fail('System events: only pinned / hidden can change', 409);
            $v = $ev['author_type'] === 'system' ? ['errors' => [], 'warnings' => []] : tl_event_input($fields, true);
            if ($v['errors']) agent_fail(implode(' ', $v['errors']));
            agent_out(['ok' => true, 'dry_run' => true, 'event' => $ev, 'changes' => $fields, 'warnings' => $v['warnings'],
                       'message' => 'Dry run — nothing saved. Resend with "confirm": true.']);
        }
        try { $changed = tl_update($db, (int)$ev['id'], $fields, true); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 409); }
        agent_out(['ok' => true, 'dry_run' => false, 'changed' => $changed, 'event' => tl_event($db, (int)$ev['id'])]);
    }

    // Rewrite the "where are we" summary. Preview (with the current one) unless "confirm": true;
    // the previous summary is kept as a note event.
    case 'summary_set': {
        agent_require_method('POST');
        $r = agent_request($db, $in['request_id'] ?? 0);
        $v = tl_summary_input($in);
        if ($v['errors']) agent_fail(implode(' ', $v['errors']));
        $prev = tl_summary_get($db, (int)$r['id']);
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'previous' => $prev,
                       'new' => ['summary' => $v['fields']['summary'], 'next_step' => $v['fields']['next_step'],
                                 'waiting_on' => $v['fields']['waiting_on'], 'session_url' => $v['fields']['session_url']],
                       'warnings' => $v['warnings'], 'message' => 'Dry run — nothing saved. Resend with "confirm": true.']);
        }
        $saved = tl_summary_set($db, (int)$r['id'], $in, agent_tl_author($in));
        agent_out(['ok' => true, 'dry_run' => false, 'summary' => $saved, 'previous_kept_as_note' => $prev !== null, 'warnings' => $v['warnings']]);
    }

    // Everything to pick up a practice: request, summary, events, programs, Calc files,
    // invoices, memos, other requests of the same client.
    case 'request_resume': {
        $r = agent_tl_resolve($db, $in);
        require_once __DIR__ . '/dropbox_helper.php';   // Calc files in the folder (tl_resume heals a moved folder first)
        $cmRow = comm_request_row($db, (int)$r['id']);
        agent_out(['ok' => true] + tl_resume($db, $r) + ['commission_split' => $cmRow ? comm_request_out($db, $cmRow) : null]);
    }

    // ── Dropbox folder link by folder id (logic includes/folder_link_service.php) ──
    // The request's folder now: stored path, else its Dropbox id (moved / renamed outside the Hub → the link is
    // healed at once, as every folder reader does: dropbox_url / practice_code, timeline folder_relinked, warnings).
    case 'folder_resolve': {
        $r = agent_request($db, $in['request_id'] ?? 0);
        $h = folder_heal($db, dropbox_get_access_token(), $r);
        agent_out(['ok' => true, 'request' => agent_request_out(array_merge($r, $h)), 'folder' => agent_folder_out($h['_folder'])]);
    }

    // Requests with a folder and no dropbox_id: get_metadata(path) → id. Batches (after_id, limit ≤ 300).
    // Dry run counts found / not found (not found = the broken links); "confirm": true saves the ids.
    case 'folder_ids_backfill': {
        if (!empty($in['confirm'])) agent_require_method('POST');
        @set_time_limit(120);
        $res = folder_ids_backfill($db, dropbox_get_access_token(), ['after_id' => (int)($in['after_id'] ?? 0),
                    'limit' => (int)($in['limit'] ?? 100), 'budget' => 50, 'confirm' => !empty($in['confirm'])]);
        agent_out(['ok' => true] + $res + (empty($in['confirm']) ? ['message' => 'Dry run — no id saved. Resend with "confirm": true.'
                  . ($res['done'] ? '' : ' More rows: resend with after_id ' . $res['next_after_id'] . '.')] : []));
    }

    // Nightly orphan check now: requests whose folder cannot be resolved + folders under the roots no request knows.
    // Folders found by id are healed on the way (as on any read). "confirm": true also writes / closes the memo folders-orphans.
    case 'folders_orphans': {
        if (!empty($in['confirm'])) agent_require_method('POST');
        @set_time_limit(180);
        $res = folder_orphans_run($db, dropbox_get_access_token(), ['memo' => !empty($in['confirm']),
                    'budget' => max(10, min(150, (int)($in['budget'] ?? 90))), 'max_checks' => max(0, min(400, (int)($in['max_checks'] ?? 150)))]);
        agent_out(['ok' => true] + $res + (empty($in['confirm']) ? ['message' => 'Report only — resend with "confirm": true to write the memo.'] : []));
    }

    // Group folders of /001_Safari whose name is not normalised (programme Duma / Simba / Nyumbu missing, misplaced,
    // misspelt, doubled or unclear) with the programme found (name, else group Calc) and the suggested name.
    // Read-only (grp_program_service.php): rename one by one with rename_folder scope group after Roberto's ok.
    case 'grp_names_report': {
        @set_time_limit(180);
        require_once __DIR__ . '/dropbox_helper.php';
        $rows = bo_grp_names_report($db, dropbox_get_access_token(), max(0, min(200, (int)($in['calc_lookups'] ?? 80))));
        agent_out(['ok' => true, 'count' => count($rows), 'groups' => $rows,
                   'hint' => 'Rename with rename_folder (request_id, scope "group", new_name = suggested) — dry run, then confirm after Roberto\'s ok.']);
    }

    // Move cancelled folders of /001_Safari into /001_Safari/00_CANCELED/00_<trip year>/ (all *_CANCELLED, or request_id's
    // top folder), path + status Cancelled in the Hub. Dry run lists the moves; "confirm": true moves.
    case 'archive_cancelled': {
        if (!empty($in['confirm'])) agent_require_method('POST');
        @set_time_limit(180);
        if ((int)($in['request_id'] ?? 0) > 0) agent_request($db, $in['request_id']);
        $res = folder_archive_cancelled($db, dropbox_get_access_token(), ['request_id' => (int)($in['request_id'] ?? 0),
                    'confirm' => !empty($in['confirm'])]);
        if (!empty($res['error'])) agent_fail($res['error'], 409, $res);
        agent_out(['ok' => true] + $res + (empty($in['confirm']) ? ['message' => 'Dry run — nothing moved. Resend with "confirm": true.'] : []));
    }

    // GRP participants whose sub-folder has no status tag → the tag of their payment_status, else _PROGRESS
    // (includes/grp_member_service.php, 27 Nov 2026). Dry run lists them; "confirm": true renames.
    case 'grp_member_tags': {
        if (!empty($in['confirm'])) agent_require_method('POST');
        @set_time_limit(180);
        require_once __DIR__ . '/includes/grp_member_service.php';
        require_once __DIR__ . '/dropbox_helper.php';
        $ids = $in['request_ids'] ?? [];
        if (is_string($ids)) $ids = array_filter(array_map('trim', explode(',', $ids)));
        $res = grp_member_tags($db, dropbox_get_access_token(), ['request_ids' => (array)$ids, 'tags' => (array)($in['tags'] ?? []),
                    'confirm' => !empty($in['confirm'])]);
        if (!empty($res['error'])) agent_fail($res['error'], 400);
        agent_out(['ok' => true] + $res + (empty($in['confirm']) ? ['message' => 'Dry run — nothing renamed. Resend with "confirm": true (optionally request_ids, tags {id: TAG}).'] : []));
    }

    // ── Back office (read-only): logic in includes/payments_service.php, includes/ck_lib.php,
    //    ../operations/includes/ops_service.php — the same data as the Hub pages.
    case 'payments_due': {
        require_once __DIR__ . '/includes/payments_service.php';
        $stage = trim((string)($in['stage'] ?? ''));
        if ($stage !== '' && !in_array($stage, PAY_UNPAID_STATUSES, true)) agent_fail('stage must be one of: ' . implode(', ', PAY_UNPAID_STATUSES));
        $issuer = strtoupper(trim((string)($in['issuer'] ?? '')));
        if ($issuer !== '' && !in_array($issuer, ['SE', 'SH'], true)) agent_fail('issuer must be SE or SH');
        $res = pay_due_report($db, ['days' => isset($in['days']) && $in['days'] !== '' ? (int)$in['days'] : 14,
                                    'overdue' => !empty($in['overdue']) && $in['overdue'] !== '0',
                                    'stage' => $stage, 'issuer' => $issuer]);
        agent_out(['ok' => true] + $res);
    }

    case 'ck_status': {
        require_once __DIR__ . '/dropbox_helper.php';
        require_once __DIR__ . '/includes/ck_lib.php';
        $scanError = null;
        if (!isset($in['scan']) || !empty($in['scan'])) {   // as the CK tracker page: record Dropbox changes first
            try { ck_scan($db, dropbox_get_access_token()); }
            catch (Throwable $e) { $scanError = 'Dropbox scan failed — last known state: ' . $e->getMessage(); }
        }
        $before = trim((string)($in['start_before'] ?? '')) !== '' ? agent_iso_date($in['start_before'], 'start_before') : null;
        $hasCk  = isset($in['has_ck']) && $in['has_ck'] !== '' ? !empty($in['has_ck']) && $in['has_ck'] !== '0' : null;
        $q      = trim((string)($in['q'] ?? ''));
        $past   = !empty($in['past']) && $in['past'] !== '0';
        $needsCheck = !empty($in['needs_check']) && $in['needs_check'] !== '0';
        $list = [];
        foreach (ck_tracker_rows($db) as $r) {
            if ($r['other']) continue;                                                   // no CK outside Tanzania
            if ($q === '' && !$past && $r['to_arrival'] !== null && $r['to_arrival'] < 0) continue;
            if ($hasCk !== null && (bool)(int)$r['has_ck'] !== $hasCk) continue;
            if ($before !== null && (!$r['start_date'] || $r['start_date'] >= $before)) continue;
            if ($q !== '') {
                $hay = [$r['folder_name'], $r['agent']];
                foreach ($r['reqs'] as $x) { $hay[] = $x['customer_name']; $hay[] = $x['practice_code']; $hay[] = $x['group_folder']; }
                $hit = true;
                foreach (preg_split('/\s+/', $q) as $w) if (mb_stripos(implode(' | ', array_map('strval', $hay)), $w) === false) $hit = false;
                if (!$hit) continue;
            }
            $list[] = $r;
        }
        usort($list, fn($a, $b) => [$a['start_date'] ?? '9999-12-31', $a['folder_name']] <=> [$b['start_date'] ?? '9999-12-31', $b['folder_name']]);
        // Owners (ck_lib.php): the default booking owner is read from each Calc's CHECKED column, cached; the rest next call.
        require_once __DIR__ . '/../operations/includes/followup_service.php';
        if (!isset($in['owners_refresh']) || !empty($in['owners_refresh'])) { @set_time_limit(120); ck_owners_refresh_auto($db, $list, 40); }
        $ownerF = trim((string)($in['owner'] ?? ''));
        $openCounts = followup_open_counts($db);
        $stale = date('Y-m-d H:i:s', time() - CK_OWNER_AUTO_TTL);
        $pending = 0;
        foreach ($list as $i => $r) {
            $list[$i]['_owners'] = ck_owners_resolve($db, $r);
            if ($ownerF !== '' && !in_array(strtolower($ownerF), [strtolower($list[$i]['_owners']['ck_owner']['username'] ?? ''),
                                                                  strtolower($list[$i]['_owners']['booking_owner']['username'] ?? '')], true)) { unset($list[$i]); continue; }
            if ($r['reqs'] && ($r['to_arrival'] === null || $r['to_arrival'] >= 0) && ($r['booking_owner_auto_at'] === null || $r['booking_owner_auto_at'] <= $stale)) $pending++;
        }
        $list = array_values($list);
        // Pipeline (includes/ck_pipeline.php): stage, deadlines, _CK block, the Claude check due (first / re-check).
        require_once __DIR__ . '/includes/ck_pipeline.php';
        ck_pipeline_annotate($db, $list);
        if ($needsCheck) $list = array_values(array_filter($list, fn($r) => $r['pl']['needs_check']));
        $points = ck_check_points($db, array_column($list, 'last_check_id'));
        $base = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : '';
        if (!preg_match('#^https?://#', $base)) $base = 'https://' . ($_SERVER['HTTP_HOST'] ?? '') . $base;
        $rows = [];
        foreach ($list as $r) {
            $cid = (int)$r['last_check_id'];
            $open = followup_open_for_row($openCounts, $r);
            $rows[] = [
                'ck_folder_id'    => (int)$r['id'],
                'request_id'      => $r['reqs'] ? (int)$r['reqs'][0]['id'] : null,
                'request_ids'     => array_map(fn($x) => (int)$x['id'], $r['reqs']),
                'folder'          => $r['folder_name'],
                'agent'           => $r['agent'] ?: null,
                'start_date'      => $r['start_date'],
                'days_to_arrival' => $r['to_arrival'],
                'band'            => $r['band'],
                'stage'           => $r['stage'],
                'ck_due'          => $r['missing'],
                'waiting_days'    => $r['waiting'],
                'has_ck'          => (bool)(int)$r['has_ck'],
                'ck_at'           => $r['ck_at'],
                'ck_by'           => $r['ck_by_name'],
                'check_requested_at' => $r['check_requested_at'],
                'last_checked_at' => $r['last_checked_at'] ?? $r['chk_at'],
                'overall'         => $r['chk_overall'],
                'n_red'           => $r['chk_overall'] !== null ? (int)$r['chk_red'] : null,
                'n_yellow'        => $r['chk_overall'] !== null ? (int)$r['chk_yellow'] : null,
                'reds'            => $points[$cid]['reds'] ?? [],
                'yellows'         => $points[$cid]['yellows'] ?? [],
                'check_error'     => $r['chk_error'] ?: null,
                'report_url'      => $cid ? $base . '/modules/leads/ck_report.php?id=' . $cid : null,
                'last_note'       => $r['last_note'] !== '' ? $r['last_note'] : null,
                'ck_owner'        => $r['_owners']['ck_owner'],
                'booking_owner'   => $r['_owners']['booking_owner'],
                'booking_owner_calc' => $r['booking_owner_auto_text'],
                'open_findings'   => $open['ck_audience'],
                'open_followup'   => ['supplier' => $open['supplier'], 'ticket' => $open['ticket'], 'group' => $open['group'],
                                      'safaricheck' => $open['safaricheck'], 'manual' => $open['manual']],
                'findings_checked_at' => $r['findings_checked_at'],
                'findings_report_path' => $r['findings_report_path'],
                // The pipeline: one list of open lines (any check), the nearest deadline, the Claude check due.
                'pipeline_stage'  => $r['pl']['stage'],
                'open_lines'      => $r['pl']['open'],
                'open_by_audience' => $r['pl']['open_by_audience'],
                'open_by_source'  => (object)$r['pl']['open_by_source'],
                'urgent_lines'    => $r['pl']['urgent'],
                'next_due_date'   => $r['pl']['next_due_date'],
                'next_due_reason' => $r['pl']['next_due_reason'],
                'last_claude_check_at' => $r['pl']['last_claude_check_at'],
                'last_safaricheck_at'  => $r['pl']['last_safaricheck_at'],
                'days_since_check' => $r['pl']['days_since_check'],
                'needs_check'     => $r['pl']['needs_check'],
                'next_check_reason' => $r['pl']['next_check_reason'],
                // Groups: _CK only once marked closed (ck_set_group_closed).
                'is_group'        => (bool)$r['is_group'],
                'group_closed'    => !empty($r['group_closed_at']),
                'group_closed_at' => $r['group_closed_at'] ?? null,
                'group_closed_by' => $r['group_closed_by_name'] ?? null,
                // No _CK while a booking is provisional (open lines; rename_folder also reads the invoices/ documents)
                // or a group is not closed ("Group not closed: …").
                'ck_blocked'      => $r['pl']['blocked'],
                'ck_blocked_by'   => $r['pl']['blocked_by'],
                // CK can be set: the booking check ran (ck_findings_upsert), nothing provisional, no line open.
                'ck_ready'        => $r['findings_checked_at'] !== null && !$r['pl']['blocked'] && $r['pl']['open'] === 0,
                'followup_url'    => $r['reqs'] ? $base . '/modules/operations/booking_followup.php?request_id=' . (int)$r['reqs'][0]['id'] : null,
            ];
        }
        agent_out(['ok' => true, 'count' => count($rows), 'scan_warning' => $scanError, 'owner_rule' => ck_owner_rule(),
                   'owners_pending' => $pending, 'rows' => $rows,
                   'hint' => 'Add _CK with rename_folder (it keeps _CK last; refused while ck_blocked); re-run a check with ck_request_check.'
                           . ($needsCheck ? ' needs_check=1: the bookings to check now (next_check_reason).' : '')
                           . ($pending ? ' ' . $pending . ' booking owner(s) not read from the Calc yet — call again.' : '')]);
    }

    // Owners of a CK tracker row (ck_lib.php). Dry-run unless "confirm": true. The key acts with admin rights.
    case 'ck_set_owners': {
        agent_require_method('POST');
        require_once __DIR__ . '/dropbox_helper.php';
        require_once __DIR__ . '/includes/ck_lib.php';
        $fid = (int)($in['ck_folder_id'] ?? 0); $rid = (int)($in['request_id'] ?? 0);
        if ($fid <= 0 && $rid <= 0) agent_fail('request_id or ck_folder_id is required');
        if ($rid > 0) $agentReqId = agent_request($db, $rid)['id'];
        $row = ck_tracker_row_for($db, $fid ?: null, $rid ?: null);
        if (!$row) agent_fail('No CK folder in /001_Safari for this ' . ($fid > 0 ? 'ck_folder_id' : 'request') . ' (see ck_status)', 404);
        $ch = array_intersect_key($in, array_flip(['ck_owner', 'booking_owner']));
        $res = ck_set_owners($db, $row, $ch, (int)$agentUser['id'], !empty($in['confirm']));
        if (!$res['ok']) agent_fail($res['error']);
        agent_out($res + ['ck_folder_id' => (int)$row['id'], 'folder' => $row['folder_name']]
                  + (empty($in['confirm']) ? ['message' => 'Dry run — resend with "confirm": true to save.'] : []));
    }

    // Group closed / reopened (CK tracker "Group closed"): a group gets _CK only once closed. Dry-run unless "confirm": true.
    case 'ck_set_group_closed': {
        agent_require_method('POST');
        require_once __DIR__ . '/dropbox_helper.php';
        require_once __DIR__ . '/includes/ck_lib.php';
        $fid = (int)($in['ck_folder_id'] ?? 0); $rid = (int)($in['request_id'] ?? 0);
        if ($fid <= 0 && $rid <= 0) agent_fail('request_id or ck_folder_id is required');
        $closed = array_key_exists('closed', $in) ? filter_var($in['closed'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
        if ($closed === null) agent_fail('closed (true | false) is required');
        if ($rid > 0) $agentReqId = agent_request($db, $rid)['id'];
        $row = ck_tracker_row_for($db, $fid ?: null, $rid ?: null);
        if (!$row) agent_fail('No CK folder in /001_Safari for this ' . ($fid > 0 ? 'ck_folder_id' : 'request') . ' (see ck_status)', 404);
        $res = ck_set_group_closed($db, $row, $closed, (int)$agentUser['id'], !empty($in['confirm']));
        if (!$res['ok']) agent_fail($res['error'], 409);
        agent_out($res + (empty($in['confirm']) ? ['message' => 'Dry run — resend with "confirm": true to save.'] : []));
    }

    // Findings of a booking check (booking-check skill) → ck lines in Booking follow-up. Dry-run unless "confirm": true.
    case 'ck_findings_upsert': {
        agent_require_method('POST');
        require_once __DIR__ . '/dropbox_helper.php';
        require_once __DIR__ . '/includes/ck_lib.php';
        require_once __DIR__ . '/../operations/includes/followup_service.php';
        $rid = (int)($in['request_id'] ?? 0);
        if ($rid <= 0) agent_fail('request_id is required');
        $agentReqId = agent_request($db, $rid)['id'];
        $findings = $in['findings'] ?? null;
        if (!is_array($findings)) agent_fail('findings[] is required (empty array = the check found nothing: every open ck line closes)');
        if (count($findings) > 200) agent_fail('At most 200 findings per booking');
        $row = ck_tracker_row_for($db, null, $rid);
        if (!$row) agent_fail('No CK folder in /001_Safari for this request (see ck_status)', 404);
        $res = followup_ck_upsert($db, $rid, $row, $findings, ['checked_at' => $in['checked_at'] ?? null, 'report_path' => $in['report_path'] ?? null],
                                  !empty($in['confirm']));
        if (!$res['ok']) agent_fail($res['error'], 400, ['errors' => $res['errors'] ?? []]);
        agent_out($res + (empty($in['confirm']) ? ['message' => 'Dry run — nothing written. Resend with "confirm": true.'] : []));
    }

    // Open ck lines → one mail draft per owner (English). Read-only: nothing is sent.
    case 'ck_findings_drafts': {
        require_once __DIR__ . '/includes/ck_lib.php';
        require_once __DIR__ . '/../operations/includes/followup_service.php';
        $ids = $in['request_ids'] ?? [];
        if (is_string($ids)) $ids = preg_split('/\s*,\s*/', trim($ids), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($ids)) agent_fail('request_ids must be an array or a comma-separated list');
        $since = trim((string)($in['since'] ?? '')) !== '' ? agent_iso_date($in['since'], 'since') : null;
        if (!$ids && !$since) agent_fail('request_ids or since (YYYY-MM-DD) is required');
        $drafts = followup_ck_drafts($db, ['request_ids' => $ids, 'since' => $since]);
        agent_out(['ok' => true, 'count' => count($drafts), 'drafts' => $drafts,
                   'hint' => 'Nothing was sent. Save each draft as an .eml in C:\\Dropbox\\Exchange\\Draft-mail\\ for Roberto to approve and send.']);
    }

    // Queue a SafariCheck run (ck_folders.check_requested_at) and start the runner, as "Run check"
    // on the CK tracker. Dry-run unless "confirm": true.
    case 'ck_request_check': {
        agent_require_method('POST');
        require_once __DIR__ . '/dropbox_helper.php';
        require_once __DIR__ . '/includes/ck_lib.php';
        $fid = (int)($in['ck_folder_id'] ?? 0);
        $match = null;
        foreach (ck_tracker_rows($db) as $r) {
            if ($fid > 0 ? (int)$r['id'] === $fid
                         : in_array((int)($in['request_id'] ?? 0), array_map(fn($x) => (int)$x['id'], $r['reqs']), true)) { $match = $r; break; }
        }
        if ((int)($in['request_id'] ?? 0) > 0) agent_request($db, $in['request_id']);   // 404 + audit link
        if ($fid <= 0 && (int)($in['request_id'] ?? 0) <= 0) agent_fail('request_id or ck_folder_id is required');
        if (!$match) agent_fail('No CK folder in /001_Safari for this ' . ($fid > 0 ? 'ck_folder_id' : 'request') . ' (see ck_status)', 404);
        if ($match['other']) agent_fail('No CK outside Tanzania — ' . $match['folder_name'], 409);
        $info = ['ck_folder_id' => (int)$match['id'], 'folder' => $match['folder_name'], 'stage' => $match['stage'],
                 'check_requested_at' => $match['check_requested_at'], 'last_check_id' => $match['last_check_id'] ? (int)$match['last_check_id'] : null];
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'would_check' => $info,
                       'message' => 'Dry run — nothing queued. Resend with "confirm": true to run the SafariCheck (about 2 minutes; nightly if GitHub is not reachable).']);
        }
        $res = ck_request_check($db, [(int)$match['id']], 'manual');
        agent_out(['ok' => true, 'dry_run' => false, 'check' => $info, 'runner' => $res,
                   'hint' => 'The result shows in ck_status (last_checked_at / overall) when the run is done.']);
    }

    case 'ops_movements':
    case 'ops_lunch_boxes':
    case 'ops_medivac':
    case 'flight_tickets': {
        require_once __DIR__ . '/../operations/includes/ops_service.php';
        $span = ['ops_movements' => 14, 'ops_lunch_boxes' => 14, 'ops_medivac' => 30, 'flight_tickets' => 30][$agentAction];
        $from = trim((string)($in['from'] ?? '')) !== '' ? agent_iso_date($in['from'], 'from') : date('Y-m-d');
        $to   = trim((string)($in['to'] ?? '')) !== '' ? agent_iso_date($in['to'], 'to') : date('Y-m-d', strtotime($from . ' +' . $span . ' days'));
        if ($to < $from) agent_fail('to is before from');
        if ((strtotime($to) - strtotime($from)) / 86400 > 62) agent_fail('At most 62 days per call (each booking\'s Calc is read)');
        $withCalc = !isset($in['calc']) || !empty($in['calc']) && $in['calc'] !== '0';
        @set_time_limit(300);   // Calc reads: one Dropbox listing (+ download when the Calc changed) per booking
        switch ($agentAction) {
            case 'ops_movements':   $res = ops_movements_report($db, $from, $to, $withCalc); break;
            case 'ops_lunch_boxes': $res = ops_lunch_boxes_report($db, $from, $to, $withCalc); break;
            case 'ops_medivac':     $res = ops_medivac_report($db, $from, $to, $withCalc); break;
            default:                $res = ops_flight_tickets_report($db, $from, $to);
        }
        agent_out(['ok' => true] + $res);
    }

    // ── Jeep demand (modules/operations/includes/jeep_service.php, page jeep_demand.php) ──
    case 'jeep_demand': {
        require_once __DIR__ . '/../operations/includes/jeep_service.php';
        $from = trim((string)($in['from'] ?? '')) !== '' ? agent_iso_date($in['from'], 'from') : date('Y') . '-01-01';
        $to   = trim((string)($in['to'] ?? '')) !== '' ? agent_iso_date($in['to'], 'to') : date('Y') . '-12-31';
        if ($to < $from) agent_fail('to is before from');
        if ((strtotime($to) - strtotime($from)) / 86400 > 1100) agent_fail('At most 3 years per call');
        $group = (string)($in['group'] ?? 'month');
        if (!in_array($group, ['day', 'week', 'month'], true)) agent_fail('group must be day, week or month');
        $prov = !isset($in['include_provisional']) || !in_array((string)$in['include_provisional'], ['0', 'false', ''], true);
        $daily = jeep_daily($db, $from, $to, $prov);
        $other = [];
        if (!empty($in['compare']) && (string)$in['compare'] !== '0') {   // the same dates in the other years
            foreach (jeep_period_report($db, $from, $to, $prov) as $p) {
                if (!$p['selected']) $other[] = ['from' => $p['from'], 'to' => $p['to'], 'booked_days' => $p['booked_days']] + $p['stats'];
            }
        }
        agent_out(['ok' => true, 'from' => $from, 'to' => $to, 'group' => $group, 'include_provisional' => $prov,
                   'totals' => jeep_stats($daily), 'rows' => jeep_periods($db, $from, $to, $group, $prov)]
                  + (!empty($in['compare']) && (string)$in['compare'] !== '0' ? ['same_period_other_years' => $other] : [])
                  + ['scan' => jeep_scan_state($db)]);
    }

    case 'jeep_demand_day': {
        require_once __DIR__ . '/../operations/includes/jeep_service.php';
        $date = agent_iso_date($in['date'] ?? '', 'date');
        $prov = !isset($in['include_provisional']) || !in_array((string)$in['include_provisional'], ['0', 'false', ''], true);
        $rows = jeep_day_detail($db, $date, $prov);
        agent_out(['ok' => true, 'date' => $date, 'jeeps' => round(array_sum(array_column($rows, 'jeeps')), 2), 'count' => count($rows), 'rows' => $rows]);
    }

    case 'jeep_demand_scan': {
        agent_require_method('POST');
        require_once __DIR__ . '/../operations/includes/jeep_service.php';
        $mode = (string)($in['mode'] ?? 'incremental');
        if (!in_array($mode, ['incremental', 'full', 'continue'], true)) agent_fail('mode must be incremental, full or continue');
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'mode' => $mode, 'scan' => jeep_scan_state($db),
                       'message' => 'Dry run — nothing read. Resend with "confirm": true (each call works ~50 s; repeat "continue" until remaining = 0).']);
        }
        @set_time_limit(180);
        $res = jeep_scan_run($db, ['mode' => $mode, 'budget' => 50, 'now' => $mode === 'incremental']);
        agent_out(['ok' => true, 'dry_run' => false, 'summary' => jeep_run_summary($res)] + $res);
    }

    // ── Booking follow-up (modules/operations/includes/followup_service.php, page booking_followup.php) ──
    case 'followup_list': {
        require_once __DIR__ . '/../operations/includes/followup_service.php';
        $status = (string)($in['status'] ?? 'open');
        if (!in_array($status, ['open', 'closed', 'all'], true)) agent_fail('status must be open, closed or all');
        if (!empty($in['type']) && !in_array($in['type'], FU_TYPES, true)) agent_fail('type must be ' . implode(', ', FU_TYPES));
        if (!empty($in['audience']) && !in_array($in['audience'], FU_AUDIENCES, true)) agent_fail('audience must be ' . implode(', ', FU_AUDIENCES));
        if (!empty($in['source']) && !in_array($in['source'], FU_TYPE_SOURCE, true)) agent_fail('source must be ' . implode(', ', FU_TYPE_SOURCE));
        if (!empty($in['close_reason']) && !in_array($in['close_reason'], FU_REASONS, true)) agent_fail('close_reason must be ' . implode(', ', FU_REASONS));
        if (!empty($in['tab']) && !in_array($in['tab'], FU_TABS, true)) agent_fail('tab must be ' . implode(', ', FU_TABS));
        $dueBefore = trim((string)($in['due_before'] ?? '')) !== '' ? agent_iso_date($in['due_before'], 'due_before') : null;
        if ((int)($in['request_id'] ?? 0) > 0) $agentReqId = agent_request($db, $in['request_id'])['id'];
        $rows = followup_rows($db, ['status' => $status, 'type' => $in['type'] ?? null, 'audience' => $in['audience'] ?? null, 'owner' => $in['owner'] ?? '',
                                    'priority' => $in['priority'] ?? null, 'request_id' => $in['request_id'] ?? null, 'q' => $in['q'] ?? null,
                                    'source' => $in['source'] ?? null, 'due_before' => $dueBefore, 'close_reason' => $in['close_reason'] ?? null,
                                    'tab' => $in['tab'] ?? null]);   // the page tab (default all: no tab filter)
        $runs = followup_last_runs($db);
        agent_out(['ok' => true, 'count' => count($rows), 'close_reasons' => FU_REASON_LABELS, 'last_check_at' => ['supplier' => $runs['supplier']['at'] ?? null, 'ticket' => $runs['ticket']['at'] ?? null],
                   'last_checks' => $runs, 'rows' => $rows]);
    }

    case 'followup_scan': {
        agent_require_method('POST');
        require_once __DIR__ . '/../operations/includes/followup_service.php';
        $type = (string)($in['type'] ?? 'all');
        if (!in_array($type, ['supplier', 'ticket', 'group', 'all'], true)) agent_fail('type must be supplier, ticket, group or all');
        $rid = (int)($in['request_id'] ?? 0);
        if ($rid > 0) $agentReqId = agent_request($db, $rid)['id'];
        $res = followup_scan($db, ['type' => $type, 'request_id' => $rid ?: null, 'confirm' => !empty($in['confirm']),
                                   'source' => 'api', 'user_id' => (int)$agentUser['id']]);
        agent_out(['ok' => true] + $res + (empty($in['confirm'])
            ? ['message' => 'Dry run — nothing written. Resend with "confirm": true to save the lines (staff fields are never touched).'] : []));
    }

    case 'followup_update': {
        agent_require_method('POST');
        require_once __DIR__ . '/../operations/includes/followup_service.php';
        $ch = array_intersect_key($in, array_flip(['owner', 'contacted_at', 'staff_status', 'notes', 'expiry_override', 'expiry_override_proof']));
        if (!$ch) agent_fail('Nothing to change — send owner, contacted_at, staff_status, notes and / or expiry_override (+ expiry_override_proof)');
        if (array_key_exists('expiry_override', $ch) && $ch['expiry_override'] !== null && trim((string)$ch['expiry_override']) !== '') {
            $ch['expiry_override'] = agent_iso_date($ch['expiry_override'], 'expiry_override');
        }
        // The key acts as AGENT_API_USER with the follow-up admin rights (reassign, not_relevant); dry run + audit log.
        $res = followup_update($db, (int)($in['id'] ?? 0), $ch, ['id' => (int)$agentUser['id'], 'role_name' => $agentUser['role_name'],
                                                                'permissions' => [FU_EDIT_PERMISSION], 'followup_admin' => true],
                               !empty($in['confirm']));
        if (!$res['ok']) agent_fail($res['error'], $res['code'] ?? 400);
        $agentReqId = $res['row']['request_id'] ?? null;
        agent_out($res + (empty($in['confirm']) ? ['message' => 'Dry run — resend with "confirm": true to save.'] : []));
    }

    case 'followup_upsert': {
        agent_require_method('POST');
        require_once __DIR__ . '/../operations/includes/followup_service.php';
        $rows = $in['rows'] ?? [];
        $scanned = $in['scanned'] ?? [];
        if (!is_array($rows) || !is_array($scanned)) agent_fail('rows and scanned must be arrays');
        if (!$rows && !$scanned) agent_fail('rows[] (supplier documents) and / or scanned[] (folders read completely) required');
        if (count($rows) > 2000) agent_fail('At most 2000 rows per call');
        $source = in_array($in['source'] ?? '', ['local', 'agent'], true) ? $in['source'] : 'agent';
        @set_time_limit(300);
        $res = followup_upsert($db, $rows, $scanned, !empty($in['confirm']), $source);
        if (!empty($in['confirm'])) followup_log_run($db, 'supplier', $source === 'local' ? 'local' : 'api', (int)$agentUser['id'], followup_counts($res), false);
        agent_out(['ok' => true, 'dry_run' => empty($in['confirm'])] + $res
                  + (empty($in['confirm']) ? ['message' => 'Dry run — nothing written. Resend with "confirm": true.'] : []));
    }

    // ── Staff mailboxes @savannahexplorers.com (Maildir on the server, read-only; includes/staff_mail_service.php).
    // Files are never renamed or moved: mails stay unread for their owner. No move / delete; sending only staff_mail_reply (glady@ / operations@).
    case 'staff_mail_mailboxes': {
        agent_staff_mail_lib();
        agent_out(['ok' => true, 'mailboxes' => sm_mailbox_list()]);
    }

    case 'staff_mail_search': {
        agent_staff_mail_lib();
        $boxes = [];
        $raw = $in['mailbox'] ?? ($in['mailboxes'] ?? '');
        $list = is_array($raw) ? $raw : preg_split('/[\s,;]+/', (string)$raw, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($list as $b) {
            if (strtolower(trim((string)$b)) === 'all') { $boxes = []; break; }
            $addr = sm_box((string)$b);
            if ($addr === null) agent_fail('Unknown mailbox "' . $b . '" — see staff_mail_mailboxes');
            $boxes[$addr] = $addr;
        }
        $since = !empty($in['since']) ? strtotime(agent_iso_date($in['since'], 'since')) : strtotime('today -' . SM_DEFAULT_DAYS . ' days');
        $before = !empty($in['before']) ? strtotime(agent_iso_date($in['before'], 'before')) : strtotime('tomorrow');
        if ($before <= $since) agent_fail('before must be after since');
        @set_time_limit(60);
        $f = ['mailboxes' => array_values($boxes), 'folder' => trim((string)($in['folder'] ?? '')), 'since_ts' => $since, 'before_ts' => $before,
              'from' => (string)($in['from'] ?? ''), 'to' => (string)($in['to'] ?? ''), 'subject' => (string)($in['subject'] ?? ''),
              'q' => (string)($in['q'] ?? ''), 'message_id' => (string)($in['message_id'] ?? ''),
              'limit' => (int)($in['limit'] ?? 30) ?: 30, 'cursor' => (string)($in['cursor'] ?? '')];
        $res = sm_search($f);
        if (trim($f['q']) !== '') {   // a text search reads bodies: recorded like an opening
            bm_log($db, $agentUser, 'api_search', $boxes ? mb_substr(implode(',', $boxes), 0, 120) : 'all', null, null,
                   'q: ' . $f['q'] . (trim((string)($in['reason'] ?? '')) !== '' ? ' — ' . trim((string)$in['reason']) : ''));
        }
        agent_out(['ok' => true, 'since' => date('Y-m-d', $since), 'before' => date('Y-m-d', $before)] + $res);
    }

    case 'staff_mail_get': {
        agent_staff_mail_lib();
        [$box, $folder, $key] = agent_staff_mail_ref($in);
        $reason = agent_staff_mail_reason($in);
        $msg = sm_get($box, $folder, $key);
        if (!$msg) agent_fail('Mail not found: ' . $box . ' / ' . $folder . ' / ' . $key, 404);
        if ((int)($in['request_id'] ?? 0) > 0) $agentReqId = (int)$in['request_id'];
        bm_log($db, $agentUser, 'api_get', $box, sm_log_key($box, $folder, $key, $msg['message_id']), $agentReqId, $reason);
        agent_out(['ok' => true, 'message' => $msg]);
    }

    // Base64, or saved to Dropbox with request_id / folder_path (as mail_attachment). Passport files refused.
    case 'staff_mail_attachment': {
        agent_staff_mail_lib();
        [$box, $folder, $key] = agent_staff_mail_ref($in);
        $part = trim((string)($in['part'] ?? ''));
        if (!preg_match('/^\d+(\.\d+)*$/', $part)) agent_fail('part (from staff_mail_get attachments) is required');
        $reason = agent_staff_mail_reason($in);
        try {
            $att = sm_attachment($box, $folder, $key, $part);
        } catch (DomainException $e) {
            agent_fail($e->getMessage(), 403);
        } catch (LengthException $e) {
            agent_fail($e->getMessage(), 413);
        }
        if (!$att) agent_fail('Attachment ' . $part . ' not found in ' . $box . ' / ' . $folder . ' / ' . $key, 404);
        if ((int)($in['request_id'] ?? 0) > 0) $agentReqId = (int)$in['request_id'];
        bm_log($db, $agentUser, 'api_attachment', $box, sm_log_key($box, $folder, $key, $att['message_id']), $agentReqId, $reason);
        agent_attachment_out($db, $in, ['mailbox' => $box, 'folder' => $folder, 'key' => $key, 'part' => $part,
                                        'name' => $att['name'], 'mime' => $att['mime'], 'size' => $att['size']], $att['content']);
    }

    // The raw message saved as .eml into <booking>/mails/ (proof of a supplier's extension: then followup_update
    // expiry_override + expiry_override_proof). Mailbox untouched; passport attachments replaced, numbers masked.
    case 'staff_mail_save_eml': {
        agent_require_method('POST');
        agent_staff_mail_lib();
        require_once __DIR__ . '/../operations/includes/followup_service.php';
        if (!isset($in['key']) && isset($in['uid'])) $in['key'] = $in['uid'];   // uid accepted as an alias of key
        [$box, $folder, $key] = agent_staff_mail_ref($in);
        $reason = agent_staff_mail_reason($in);
        $msg = sm_raw($box, $folder, $key);
        if (!$msg) agent_fail('Mail not found: ' . $box . ' / ' . $folder . ' / ' . $key, 404);
        require_once __DIR__ . '/dropbox_helper.php';
        $token = dropbox_get_access_token();
        $dir = rtrim(trim((string)($in['folder_path'] ?? '')), '/');
        if ($dir !== '') {
            if ($dir[0] !== '/') agent_fail('folder_path must be the booking folder, a full Dropbox path starting with /');
            if (!dropbox_path_exists($token, $dir)) agent_fail('folder_path ' . $dir . ' not found in Dropbox', 404);
        } elseif ((int)($in['request_id'] ?? 0) > 0) {
            $r = agent_request($db, $in['request_id']);
            $agentReqId = (int)$r['id'];
            if (!$r['practice_code']) agent_fail('Request ' . $r['id'] . ' has no folder — pass folder_path', 409);
            $dir = agent_request_dropbox_dir($token, $r);
        } else {
            agent_fail('request_id or folder_path (the booking folder) is required');
        }
        // save_as, else "YYYY-MM-DD_<subject>.eml" (date of the mail)
        $name = followup_eml_name(trim((string)($in['save_as'] ?? '')) ?: date('Y-m-d', $msg['date_ts'] ?: time()) . '_' . mb_substr($msg['subject'], 0, 80),
                                  null, null, null, null);
        $res = followup_save_eml($dir, $name, $msg['raw'], !empty($in['confirm']), !empty($in['overwrite']),
                                 ['exists' => fn($p) => dropbox_path_exists($token, $p),
                                  'upload' => fn($p, $c, $ow) => dropbox_upload_text($token, $p, $c, $ow ? 'overwrite' : 'add')]);
        if (!$res['ok']) agent_fail($res['error'], $res['code'] ?? 400, array_intersect_key($res, array_flip(['path', 'proof'])));
        if (!empty($in['confirm'])) bm_log($db, $agentUser, 'api_save_eml', $box, sm_log_key($box, $folder, $key, $msg['message_id']), $agentReqId, $reason . ' → ' . $res['path']);
        agent_out($res + ['mail' => ['mailbox' => $box, 'folder' => $folder, 'key' => $key, 'subject' => $msg['subject'], 'from' => $msg['from'],
                                     'date' => $msg['date_ts'] ? date('c', $msg['date_ts']) : null]]
                  + (empty($in['confirm']) ? ['message' => 'Dry run — nothing saved. Resend with "confirm": true; then followup_update with expiry_override_proof = proof.'] : []));
    }

    // Reply in the thread from glady@ / operations@ (the mailbox holding the mail; includes/staff_mail_service.php sm_reply(),
    // same rules as the Booking mail page). Dry-run unless confirm. Optional request_id → logged in its timeline.
    case 'staff_mail_reply': {
        agent_require_method('POST');
        agent_staff_mail_lib();
        if (!isset($in['key']) && isset($in['uid'])) $in['key'] = $in['uid'];
        [$box, $folder, $key] = agent_staff_mail_ref($in);
        $reason = agent_staff_mail_reason($in);
        $mailReq = (int)($in['request_id'] ?? 0) > 0 ? agent_request($db, $in['request_id']) : null;
        if ($mailReq) { $agentReqId = (int)$mailReq['id']; $in['request_id'] = $agentReqId; }
        $confirm = !empty($in['confirm']);
        try {
            $res = sm_reply($db, $agentUser, $box, $folder, $key, $in, $reason, $confirm);
        } catch (OutOfBoundsException $e) {
            agent_fail($e->getMessage(), 404);
        } catch (DomainException $e) {
            agent_fail($e->getMessage(), 403);
        } catch (InvalidArgumentException $e) {
            agent_fail($e->getMessage());
        } catch (RuntimeException $e) {
            agent_fail($e->getMessage(), 409);
        }
        $email = $res['email'];
        if (!$confirm) {
            agent_out(['ok' => true, 'dry_run' => true, 'email' => $email, 'request_id' => $mailReq ? (int)$mailReq['id'] : null,
                       'message' => 'Dry run — not sent. Resend with "confirm": true to send from ' . $email['from'] . '.']);
        }
        $logged = null;
        if ($mailReq) {
            $logged = agent_tl_log_mail($db, (int)$mailReq['id'], 'mail_sent', (string)$email['subject'], '',
                'From: ' . $email['from'] . "\nTo: " . agent_tl_addr($email['to'] ?? []) . (!empty($email['cc']) ? "\nCc: " . agent_tl_addr($email['cc']) : '') . "\n\n"
                . tl_cut((string)$email['body'], 1500),
                ['mail_box' => $email['mailbox'], 'in_reply_to' => $email['in_reply_to'] ?? null]);
        }
        agent_out(['ok' => true, 'dry_run' => false, 'message' => 'Sent', 'sent_folder' => $res['sent_folder'],
                   'warning' => $res['warning'], 'email' => $email] + ($logged !== null ? ['timeline_event_id' => $logged] : []));
    }

    // Draft .eml (header X-Unsent: 1) out of the booking folders' mails/ into old/ (includes/drafts_service.php; page
    // drafts_cleanup.php). Dry run unless confirm; batches with offset / next_offset; never deletes.
    case 'drafts_cleanup': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/drafts_service.php';
        $scope = (string)($in['scope'] ?? 'all');
        if (!in_array($scope, ['safari', 'requests', 'all'], true)) agent_fail('scope must be safari, requests or all');
        if ((int)($in['request_id'] ?? 0) > 0) $agentReqId = agent_request($db, $in['request_id'])['id'];
        @set_time_limit(150);
        try {
            $res = drafts_cleanup($db, ['scope' => $scope, 'request_id' => $agentReqId ?: null, 'confirm' => !empty($in['confirm']),
                                        'limit_folders' => (int)($in['limit_folders'] ?? 0), 'offset' => (int)($in['offset'] ?? 0),
                                        'budget' => 100]);   // seconds of scanning, inside the 150 s limit
        } catch (InvalidArgumentException $e) {
            agent_fail($e->getMessage(), 404);
        }
        agent_out(['ok' => true] + $res + (empty($in['confirm'])
            ? ['message' => 'Dry run — nothing moved. Check the totals and a sample, then resend with "confirm": true (same offset).'] : []));
    }

    // ── Mail security scan (modules/security/mail_scan.php, cPanel cron). Read-only: no uapi from the web process.
    case 'mail_security_status': {
        require_once __DIR__ . '/../security/includes/mail_security_service.php';
        agent_out(mss_status($db));
    }

    // ── Sales responsiveness (modules/leads/sales_response_scan.php, cPanel cron). Read-only, headers only.
    case 'sales_response_status': {
        require_once __DIR__ . '/includes/sales_response_service.php';
        $week = trim((string)($in['week'] ?? ''));
        if ($week !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $week)) agent_fail('week must be YYYY-MM-DD (any day of the week)');
        // Any period instead of a week: month=YYYY-MM (vs the month before) or from/to=YYYY-MM-DD (vs the same days before).
        $range = null;
        $month = trim((string)($in['month'] ?? ''));
        if ($month !== '') {
            if (!preg_match('/^\d{4}-\d{2}$/', $month)) agent_fail('month must be YYYY-MM');
            $range = ['from' => $month . '-01', 'to' => date('Y-m-t', strtotime($month . '-01')), 'prev_from' => date('Y-m-01', strtotime($month . '-01 -1 month'))];
        } elseif (trim((string)($in['from'] ?? '')) !== '' || trim((string)($in['to'] ?? '')) !== '') {
            $f = trim((string)($in['from'] ?? '')); $t = trim((string)($in['to'] ?? date('Y-m-d')));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $t) || $t < $f) agent_fail('from / to must be YYYY-MM-DD, from <= to');
            $range = ['from' => $f, 'to' => $t];
        }
        $chan = trim((string)($in['channel'] ?? ''));
        if ($chan !== '' && !in_array($chan, SR_CHANNELS, true)) agent_fail('channel must be direct or agency (empty = both)');
        agent_out(sr_report($db, $week !== '' ? $week : null, (int)($in['agent_id'] ?? 0) ?: null, 4, !empty($in['exclude_leave']), $range,
                            $chan !== '' ? $chan : null));
    }

    // Mark an unanswered client mail "no reply needed" (the client's last mail only closes the thread), or undo it.
    case 'sales_response_dismiss': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/sales_response_service.php';
        $res = sr_dismiss($db, trim((string)($in['key'] ?? '')), (string)$agentUser['username'], (string)($in['note'] ?? ''),
                          !empty($in['undo']), !empty($in['confirm']));
        if (!$res['ok']) agent_fail($res['error']);
        $agentReqId = $res['item']['request_id'] ?? ((int)strtok($res['key'], '|') ?: null);
        agent_out($res + (empty($in['confirm']) ? ['message' => 'Dry run — resend with "confirm": true to save.'] : []));
    }

    // Daily mail to each seller (trial since 5 Dec 2026): preview, or send now (confirm; test = all to SALES_RESPONSE_TO).
    case 'sales_response_seller_alerts': {
        require_once __DIR__ . '/includes/sales_response_service.php';
        $confirm = !empty($in['confirm']);
        if ($confirm) agent_require_method('POST');
        $names = array_values(array_filter(array_map('trim', (array)($in['names'] ?? []))));
        $res = sr_seller_alerts($db, ['confirm' => $confirm, 'test' => !empty($in['test']), 'names' => $names ?: null]);
        agent_out($res + ['names' => sr_seller_alert_names()]
                  + ($confirm ? [] : ['message' => 'Preview — POST with "confirm": true to send (add "test": true to send them all to Roberto).']));
    }

    // ── Dropbox conflicted copies in /001_Safari (nightly conflicts_cron.php; page dropbox_conflicts.php).
    case 'dropbox_conflicts': {
        require_once __DIR__ . '/includes/dbx_conflict_service.php';
        agent_out(['ok' => true] + dbxc_report($db, (int)($in['owner_user_id'] ?? 0) ?: null, max(1, min(365, (int)($in['days'] ?? 30)))));
    }

    // Check now. Dry run: analyse only (merges are built and read back, not uploaded). confirm: resolve what is safe
    // (trash / merge) even before DBX_CONFLICTS_LIVE; owners' memos and mails stay with the nightly run.
    case 'dropbox_conflicts_run': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/dbx_conflict_service.php';
        @set_time_limit(300);
        $res = dbxc_run($db, ['live' => !empty($in['confirm']), 'notify' => false, 'budget' => max(10, min(240, (int)($in['budget'] ?? 120)))]);
        if (empty($res['ok'])) agent_fail($res['msg'] ?? 'Run failed', 409);
        agent_out($res + (empty($in['confirm'])
            ? ['message' => 'Dry run — nothing changed in Dropbox. Resend with "confirm": true to resolve what is safe.'] : []));
    }

    // ── Pre-departure travel info (Booked "✈ Travel info"; logic includes/predeparture_service.php) ──
    // Booked requests arriving within `days` (default 21), with the last travel-info mail and the defaults.
    case 'predeparture_list': {
        require_once __DIR__ . '/includes/predeparture_service.php';
        $days = isset($in['days']) ? max(0, min(120, (int)$in['days'])) : PREDEP_DUE_DAYS;
        $list = predep_due($db, $days, !empty($in['only_unsent']));
        agent_out(['ok' => true, 'days' => $days, 'count' => count($list), 'requests' => array_map(fn($r) => agent_request_out($r) + [
            'arrival' => $r['start_date_parsed'], 'email' => $r['email'] ?? null, 'travel_info_sent' => $r['predep_sent'],
            'defaults' => $r['defaults'],
        ], $list)]);
    }

    // Build the travel-info mail (lang, countries default from the itinerary / folder; to, subject, body
    // override). Dry run = preview; "confirm": true sends as the request's agent and logs it in request_notes.
    case 'predeparture_email': {
        require_once __DIR__ . '/includes/predeparture_service.php';
        $r   = agent_request($db, $in['request_id'] ?? 0);
        $def = predep_defaults($db, $r);
        $lang = strtolower(trim((string)($in['lang'] ?? '')));
        if ($lang !== '' && !isset(PREDEP_SUBJECTS[$lang])) agent_fail('lang must be ' . implode(' | ', array_keys(PREDEP_SUBJECTS)));
        $lang = $lang ?: $def['lang'];
        $countries = $def['countries'];
        if (isset($in['countries'])) {
            $countries = is_array($in['countries']) ? $in['countries'] : preg_split('/[\s,+]+/', (string)$in['countries'], -1, PREG_SPLIT_NO_EMPTY);
            $countries = array_map('strtolower', $countries);
            if ($bad = array_diff($countries, PREDEP_COUNTRIES)) agent_fail('Unknown countries: ' . implode(', ', $bad) . ' (use ' . implode(' | ', PREDEP_COUNTRIES) . ')');
            if (!$countries) agent_fail('countries: at least one of ' . implode(' | ', PREDEP_COUNTRIES));
        }
        // Agency booking → written to the consultant "for your clients …"; direct → to the travellers (predep_recipient()).
        $rec = predep_recipient($db, $r);
        if (isset($in['audience'])) {
            if (!in_array($in['audience'], ['agency', 'direct'], true)) agent_fail('audience must be agency | direct');
            $rec['audience'] = $in['audience'];
            if ($rec['audience'] === 'direct') $rec['name'] = trim((string)($r['customer_name'] ?? ''));
        }
        if (array_key_exists('greeting_name', $in)) $rec['name'] = trim((string)$in['greeting_name']);
        $mail = predep_build($r, $lang, $countries, predep_start_date($r), ['audience' => $rec['audience'], 'name' => $rec['name']]);
        if (trim((string)($in['subject'] ?? '')) !== '') $mail['subject'] = trim((string)$in['subject']);
        if (trim((string)($in['body'] ?? '')) !== '')    $mail['body']    = (string)$in['body'];
        $to = isset($in['to']) ? (is_array($in['to']) ? $in['to'] : preg_split('/[,;]+/', (string)$in['to'])) : $rec['to'];
        $to = array_values(array_filter(array_map('trim', $to)));
        $sender = predep_sender($db, $r['agent_id'] ?? null);
        $preview = ['request' => agent_request_out($r), 'lang' => $lang, 'countries' => array_values($countries),
                    'audience' => $rec['audience'], 'greeting_name' => $rec['name'],
                    'arrival' => predep_start_date($r), 'travel_info_sent' => $db->query("SELECT MAX(rn.created_at) FROM request_notes rn WHERE rn.request_id = " . (int)$r['id'] . " AND " . predep_note_sql($db))->fetchColumn() ?: null,
                    'email' => ['from' => $sender ? $sender['full_name'] . ' <' . $sender['email'] . '>' : null, 'to' => $to,
                                'subject' => $mail['subject'], 'body' => $mail['body']]];
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true] + $preview + ['message' => 'Dry run — not sent. Resend with "confirm": true to send.']);
        }
        $res = predep_send($db, $r, $to, $mail['subject'], $mail['body'], isset($agentUser['id']) ? (int)$agentUser['id'] : null);
        if (!$res['ok']) agent_fail($res['msg'], 409, $preview);
        agent_out(['ok' => true, 'dry_run' => false, 'message' => $res['msg']] + $preview);
    }

    // Automatic travel info (predep_auto_run()): what the daily run decides for each trip arriving in the next 30 days
    // without travel info, plus the decisions already logged. GET.
    case 'predeparture_auto_status': {
        require_once __DIR__ . '/includes/predeparture_service.php';
        predep_schema($db);
        $plan = predep_auto_run($db, predep_auto_live(), false);
        $log  = $db->query("SELECT p.*, r.customer_name, r.practice_code FROM predep_auto p LEFT JOIN requests r ON r.id = p.request_id
                            WHERE p.decided_at >= DATE_SUB(NOW(), INTERVAL " . max(1, min(120, (int)($in['days'] ?? 30))) . " DAY)
                            ORDER BY p.decided_at DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
        try { $last = $db->query("SELECT v FROM ck_meta WHERE k = 'predep_auto_last'")->fetchColumn(); } catch (PDOException $e) { $last = null; }
        agent_out(['ok' => true, 'live' => predep_auto_live(), 'window_days' => [PREDEP_AUTO_MIN_DAYS, PREDEP_AUTO_DAYS],
                   'last_run' => $last ?: null, 'due' => $plan['items'], 'log' => $log]);
    }

    // Run the daily decision now (same as predeparture_cron.php, which runs it once a day after 07:00 EAT). Dry run =
    // the plan only; "confirm": true writes / sends (live only with PREDEP_AUTO_LIVE; otherwise test mode).
    case 'predeparture_auto_run': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/predeparture_service.php';
        if (empty($in['confirm'])) {
            $plan = predep_auto_run($db, predep_auto_live(), false);
            agent_out(['ok' => true, 'dry_run' => true, 'live' => predep_auto_live(), 'due' => $plan['items'],
                       'message' => 'Dry run — nothing written or sent. Resend with "confirm": true.']);
        }
        agent_out(['ok' => true, 'dry_run' => false, 'result' => predep_cron($db, true)]);
    }

    // A case of Roberto's "Travel info to decide" list needs no mail from the Hub (sent outside it / not needed).
    // request_id + reason; dry-run unless "confirm": true.
    case 'predeparture_dismiss': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/predeparture_service.php';
        $rid = (int)($in['request_id'] ?? 0);
        $why = trim((string)($in['reason'] ?? ''));
        if ($rid <= 0) agent_fail('request_id is required');
        if ($why === '') agent_fail('reason is required (e.g. "sent by the seller from Outlook")');
        if (empty($in['confirm'])) {
            predep_schema($db);
            $st = $db->prepare("SELECT request_id, outcome, reasons, arrival, closed_at FROM predep_auto WHERE request_id = ? AND live = 1");
            $st->execute([$rid]);
            $p = $st->fetch(PDO::FETCH_ASSOC);
            if (!$p || $p['outcome'] !== 'review') agent_fail('Request ' . $rid . ' is not in the travel-info list to decide.', 404);
            agent_out(['ok' => true, 'dry_run' => true, 'case' => $p, 'message' => 'Dry run — nothing changed. Resend with "confirm": true.']);
        }
        $res = predep_dismiss($db, $rid, $why);
        if (!$res['ok']) agent_fail($res['error'], 404);
        agent_out(['ok' => true, 'dismissed' => empty($res['unchanged']), 'open' => $res['open']]);
    }

    // ── Commercial referrers / commissions (logic includes/commission_service.php) ──
    // Referrers with their ids, default rates, penalties rule and period; presets usable as referrer_split.
    case 'list_commercial_referrers': {
        $presets = [];
        foreach (comm_presets($db) as $k => $p) {
            if ($k !== 'default' && $k !== 'custom') $presets[$k] = ['label' => $p['label'], 'split' => comm_split_out($db, $p['split'])];
        }
        agent_out(['ok' => true, 'referrers' => array_values(array_map('comm_referrer_out', comm_referrers($db))), 'presets' => $presets,
                   'new_consultant_cutoff' => COMM_NEW_CONSULTANT_CUTOFF]);
    }

    // Commissions per booking and referrer (Commissions page): referrer_id, from, to, basis booked|travel|paid,
    // format json|csv|xlsx (csv / xlsx as base64 in file{}).
    // ── sales_report ─────────────────────────────────────────────────────────
    // Sold in a period, as the Hub's Sales report (includes/sales_service.php sales_report()): provisional bookings
    // (folder _PROVISIONAL) left out and listed apart unless include_provisional. from / to (default 1 Jan → today),
    // basis sale (default) | travel, agent (id), agency_id. Read only.
    case 'sales_report': {
        $from = isset($in['from']) && $in['from'] !== '' ? agent_iso_date($in['from'], 'from') : date('Y') . '-01-01';
        $to   = isset($in['to']) && $in['to'] !== '' ? agent_iso_date($in['to'], 'to') : date('Y-m-d');
        $basis = (string)($in['basis'] ?? 'sale');
        if (!in_array($basis, ['sale', 'travel'], true)) agent_fail('basis must be sale or travel');
        $aid = trim((string)($in['agent'] ?? ''));
        if ($aid !== '' && !ctype_digit($aid)) agent_fail('agent must be an agent id (find it with find_requests / list_agents)');
        agent_out(['ok' => true] + sales_report($db, ['from' => $from, 'to' => $to, 'basis' => $basis,
                                                       'include_provisional' => !empty($in['include_provisional']),
                                                       'agent_id' => (int)$aid, 'agency_id' => (int)($in['agency_id'] ?? 0)]));
    }

    case 'commissions_report': {
        $basis = (string)($in['basis'] ?? 'booked');
        if (!in_array($basis, COMM_BASIS, true)) agent_fail('basis must be ' . implode(', ', COMM_BASIS));
        $from = isset($in['from']) && $in['from'] !== '' ? agent_iso_date($in['from'], 'from') : date('Y') . '-01-01';
        $to   = isset($in['to']) && $in['to'] !== '' ? agent_iso_date($in['to'], 'to') : date('Y') . '-12-31';
        $refId = (int)($in['referrer_id'] ?? 0);
        if ($refId && !isset(comm_referrers($db)[$refId])) agent_fail('referrer_id ' . $refId . ' not found — use list_commercial_referrers', 404);
        @set_time_limit(120);
        $rep = comm_report($db, ['referrer_id' => $refId, 'from' => $from, 'to' => $to, 'basis' => $basis]);
        $fmt = strtolower((string)($in['format'] ?? 'json'));
        if ($fmt === 'csv' || $fmt === 'xlsx') {
            $bin = $fmt === 'csv' ? comm_report_csv($rep) : comm_report_xlsx($rep);
            agent_out(['ok' => true, 'totals' => $rep['totals'], 'count' => count($rep['rows']),
                       'file' => ['name' => 'commissions_' . $from . '_' . $to . '.' . $fmt, 'size' => strlen($bin), 'content_base64' => base64_encode($bin)]]);
        }
        if ($fmt !== 'json') agent_fail('format must be json, csv or xlsx');
        // Ledger state of each row (commission line of that referrer and request): line id, status, pay state, amount, open.
        require_once __DIR__ . '/includes/commission_ledger_service.php';
        try {
            cl_schema($db);
            $ls = $db->prepare("SELECT l.* FROM commission_lines l JOIN commission_beneficiaries b ON b.id = l.beneficiary_id
                                WHERE l.request_id = ? AND l.kind = 'commission' AND b.referrer_id = ?");
            foreach ($rep['rows'] as &$row) {
                $row['ledger'] = null;
                if (empty($row['request_id']) || empty($row['referrer_id'])) continue;
                $ls->execute([(int)$row['request_id'], (int)$row['referrer_id']]);
                if ($l = $ls->fetch(PDO::FETCH_ASSOC)) {
                    $alloc = cl_line_allocated($db, (int)$l['id']);
                    $row['ledger'] = ['line_id' => (int)$l['id'], 'status' => $l['status'], 'pay_state' => $l['pay_state'], 'currency' => $l['currency'],
                                      'amount' => (float)$l['amount'], 'paid' => $alloc, 'open' => round((float)$l['amount'] - $alloc, 2), 'period' => $l['period']];
                }
            }
            unset($row);
        } catch (Throwable $e) { /* report stays as it was */ }
        agent_out(['ok' => true, 'count' => count($rep['rows'])] + $rep);
    }

    // Roberto changes a booking's split (snapshot): split[] (or a preset key, or null = back to consultant / agency default),
    // reason required, timeline "Commission split changed". Dry-run unless "confirm": true.
    case 'set_commission_split': {
        agent_require_method('POST');
        $r = agent_request($db, $in['request_id'] ?? 0);
        if (!array_key_exists('split', $in)) agent_fail('split is required: a list of {referrer_id, rate}, a preset key, or null (back to consultant / agency default)');
        if (trim((string)($in['reason'] ?? '')) === '') agent_fail('reason is required');
        $split = agent_split_in($db, $in['split']);
        $res = comm_set_request_split($db, (int)$r['id'], $split, (string)$in['reason'], empty($in['confirm']));
        if (!$res['ok']) agent_fail($res['error']);
        $out = ['ok' => true, 'request' => agent_request_out($r), 'from' => $res['from'], 'to' => $res['to'], 'changed' => $res['changed'],
                'commission_split' => comm_request_out($db, array_merge(comm_request_row($db, (int)$r['id']) ?: $r,
                                       empty($in['confirm']) ? ['commission_split_json' => $split === null ? null : comm_split_encode($split)] : []))];
        if (empty($in['confirm'])) agent_out(['dry_run' => true] + $out + ['message' => $res['changed'] ? 'Dry run — nothing saved. Resend with "confirm": true.' : 'Nothing would change.']);
        agent_out(['dry_run' => false] + $out);
    }

    // Data setup: agencies without a default ← their type; confirmed bookings without a snapshot ← the agency default.
    // Dry run = counts per split; "confirm": true writes.
    case 'commission_backfill': {
        if (!empty($in['confirm'])) agent_require_method('POST');
        @set_time_limit(180);
        $res = comm_backfill($db, empty($in['confirm']), (int)($in['limit'] ?? 2000));
        agent_out(['ok' => true, 'dry_run' => empty($in['confirm'])] + $res
                  + (empty($in['confirm']) ? ['message' => 'Dry run — nothing written. Resend with "confirm": true.'] : []));
    }

    // ── Commissions ledger (sellers + networks; logic includes/commission_ledger_service.php; admin = the agent key only) ──
    // period 2026-11 | 2026-Q4 | 2026-H2 | 2026 (default: this month), beneficiary (id or name), state
    // proposed|to_review|payable|waiting|paid|all, format json | xlsx | xlsx_clean (base64 in file{}).
    case 'commissions_ledger': {
        require_once __DIR__ . '/includes/commission_ledger_service.php';
        $period = trim((string)($in['period'] ?? '')) ?: date('Y-m');
        try { $led = cl_ledger($db, $period, $in['beneficiary'] ?? null, (string)($in['state'] ?? '')); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage()); }
        $fmt = strtolower((string)($in['format'] ?? 'json'));
        if ($fmt === 'xlsx' || $fmt === 'xlsx_clean') {
            $bin = cl_xlsx_from_rows(cl_export_table($led, $fmt === 'xlsx_clean'));
            agent_out(['ok' => true, 'period' => $period,
                       'file' => ['name' => 'commissioni_' . $period . ($fmt === 'xlsx_clean' ? '_clean' : '') . '.xlsx', 'size' => strlen($bin), 'content_base64' => base64_encode($bin)]]);
        }
        if ($fmt !== 'json') agent_fail('format must be json, xlsx or xlsx_clean');
        agent_out(['ok' => true] + $led);
    }

    // Month by month per seller (kind=network: per network period): amount, approved, to approve, paid, open (cl_monthly_summary()).
    case 'commissions_monthly': {
        require_once __DIR__ . '/includes/commission_ledger_service.php';
        agent_out(['ok' => true] + cl_monthly_summary($db, (string)($in['kind'] ?? 'seller'), (int)($in['months'] ?? 12)));
    }

    // Beneficiaries (sellers / networks) with rule, cadence, basis, currency, fixed fee.
    case 'commission_beneficiaries': {
        require_once __DIR__ . '/includes/commission_ledger_service.php';
        cl_schema($db);
        $out = [];
        foreach (cl_beneficiaries($db) as $b) $out[] = $b + ['balance' => cl_balance($db, (int)$b['id'])];
        agent_out(['ok' => true, 'beneficiaries' => $out]);
    }

    // Change a beneficiary (id): rule, cadence, basis, pay_currency, fixed_amount / fixed_currency / fixed_every / fixed_label / fixed_from,
    // agent_id, referrer_id, note, active; id 0 + name + kind = new. Dry-run unless "confirm": true.
    case 'commission_beneficiary_save': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/commission_ledger_service.php';
        cl_schema($db);
        $res = cl_beneficiary_save($db, (int)($in['id'] ?? 0), $in, empty($in['confirm']));
        if (!$res['ok']) agent_fail($res['error']);
        agent_out(['dry_run' => empty($in['confirm'])] + $res + (empty($in['confirm']) ? ['message' => 'Dry run — nothing saved. Resend with "confirm": true.'] : []));
    }

    // Seller-rate rules (bands, March–May offer, our lodges' minimums, scale, trekking, Agustin…): GET = read; POST rules{} = save (confirm).
    case 'commission_settings': {
        require_once __DIR__ . '/includes/commission_ledger_service.php';
        cl_schema($db);
        if (!isset($in['rules'])) agent_out(['ok' => true, 'rules' => cl_settings($db), 'defaults' => cl_default_settings()]);
        agent_require_method('POST');
        if (empty($in['confirm'])) agent_out(['ok' => true, 'dry_run' => true, 'rules' => $in['rules'], 'message' => 'Dry run — nothing saved. Resend with "confirm": true.']);
        [$ok, $err] = cl_settings_save($db, $in['rules']);
        if (!$ok) agent_fail($err);
        agent_out(['ok' => true, 'dry_run' => false, 'rules' => cl_settings($db)]);
    }

    // Change one line: line_id + rate (%), amount (null = back to rate × base), status proposed|to_review|approved|on_hold|rejected,
    // note, no_comm_on_penalty, period. Dry-run unless "confirm": true.
    case 'commission_set': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/commission_ledger_service.php';
        cl_schema($db);
        $f = array_intersect_key($in, array_flip(['rate', 'amount', 'status', 'note', 'no_comm_on_penalty', 'period', 'reason']));
        if (!$f) agent_fail('Nothing to change: rate, amount, status, note, no_comm_on_penalty or period.');
        $res = cl_line_set($db, (int)($in['line_id'] ?? 0), $f, empty($in['confirm']));
        if (!$res['ok']) agent_fail($res['error'], 404);
        agent_out(['dry_run' => empty($in['confirm'])] + $res + (empty($in['confirm']) ? ['message' => 'Dry run — nothing saved. Resend with "confirm": true.'] : []));
    }

    // "Approved by Roberto": line_ids[] (rate / amount as they are), note. Dry-run unless "confirm": true.
    case 'commission_approve': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/commission_ledger_service.php';
        cl_schema($db);
        $ids = is_array($in['line_ids'] ?? null) ? $in['line_ids'] : (isset($in['line_id']) ? [$in['line_id']] : []);
        if (!$ids) agent_fail('line_ids is required');
        $res = cl_approve($db, $ids, trim((string)($in['note'] ?? '')), empty($in['confirm']));
        agent_out(['dry_run' => empty($in['confirm'])] + $res + (empty($in['confirm']) ? ['message' => 'Dry run — nothing saved. Resend with "confirm": true.'] : []));
    }

    // "Rinvia al periodo successivo": a fixed-fee line not yet paid moves to the next period. line_id, note.
    case 'commission_fixed_postpone': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/commission_ledger_service.php';
        cl_schema($db);
        if (empty($in['line_id'])) {   // the line may not exist yet: make this period's fixed lines first
            if (!empty($in['confirm'])) cl_fixed_run($db);
            agent_fail('line_id is required — see commissions_ledger (kind fixed)');
        }
        $res = cl_fixed_postpone($db, (int)$in['line_id'], trim((string)($in['note'] ?? '')), empty($in['confirm']));
        if (!$res['ok']) agent_fail($res['error']);
        agent_out(['dry_run' => empty($in['confirm'])] + $res + (empty($in['confirm']) ? ['message' => 'Dry run — nothing saved. Resend with "confirm": true.'] : []));
    }

    // Opening balance / adjustment / missing commission line: beneficiary, kind opening|adjustment|commission, amount, currency,
    // period, request_id (commission), base, rate, note, reason, key (opening: idempotent). Dry-run unless "confirm": true.
    case 'commission_line_add': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/commission_ledger_service.php';
        cl_schema($db);
        if (isset($in['request_id']) && $in['request_id'] !== '' && $in['request_id'] !== null) $in['request_id'] = (int)agent_request($db, $in['request_id'])['id'];
        $res = cl_line_add($db, $in, empty($in['confirm']));
        if (!$res['ok']) agent_fail($res['error']);
        agent_out(['dry_run' => empty($in['confirm'])] + $res + (empty($in['confirm']) ? ['message' => 'Dry run — nothing saved. Resend with "confirm": true.'] : []));
    }

    // Payment to a beneficiary (lump sum on account allowed): beneficiary, amount, currency, fx_rate (USD per EUR / TSH per USD),
    // amount_usd, paid_at, reference, paid_by, note, allocate "auto" | [line ids]. Dry run = the allocation plan.
    case 'commission_payment_add': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/commission_ledger_service.php';
        cl_schema($db);
        $res = cl_payment_add($db, $in, empty($in['confirm']));
        if (!$res['ok']) agent_fail($res['error']);
        agent_out(['dry_run' => empty($in['confirm'])] + $res + (empty($in['confirm']) ? ['message' => 'Dry run — nothing saved. Resend with "confirm": true.'] : []));
    }

    // Cancel a recorded payment (payment_id, reason): its allocations go back to open.
    case 'commission_payment_cancel': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/commission_ledger_service.php';
        cl_schema($db);
        if (trim((string)($in['reason'] ?? '')) === '') agent_fail('reason is required');
        if (empty($in['confirm'])) agent_out(['ok' => true, 'dry_run' => true, 'payment_id' => (int)($in['payment_id'] ?? 0), 'message' => 'Dry run — nothing changed. Resend with "confirm": true.']);
        $res = cl_payment_cancel($db, (int)($in['payment_id'] ?? 0), (string)$in['reason']);
        if (!$res['ok']) agent_fail($res['error'], 404);
        agent_out(['dry_run' => false] + $res);
    }

    // Network lines for bookings already confirmed (frozen split) with start date in [from, to] — opening of the ledger.
    // Seller lines are never backfilled. Dry-run unless "confirm": true.
    case 'commission_network_backfill': {
        if (!empty($in['confirm'])) agent_require_method('POST');
        require_once __DIR__ . '/includes/commission_ledger_service.php';
        @set_time_limit(180);
        $from = agent_iso_date($in['from'] ?? (date('Y') . '-01-01'), 'from');
        $to   = agent_iso_date($in['to'] ?? (date('Y') . '-12-31'), 'to');
        $res = cl_network_backfill($db, $from, $to, empty($in['confirm']));
        agent_out(['ok' => true, 'dry_run' => empty($in['confirm'])] + $res
                  + (empty($in['confirm']) ? ['message' => 'Dry run — nothing written. Resend with "confirm": true.'] : []));
    }

    // Seller lines for bookings confirmed before the ledger: from / to (confirmation dates) or request_ids[]. Proposed, never approved.
    case 'commission_seller_backfill': {
        if (!empty($in['confirm'])) agent_require_method('POST');
        require_once __DIR__ . '/includes/commission_ledger_service.php';
        @set_time_limit(240);
        $from = agent_iso_date($in['from'] ?? '2026-11-01', 'from');
        $to   = agent_iso_date($in['to'] ?? date('Y-m-d'), 'to');
        $rids = [];
        $ridsIn = $in['request_ids'] ?? [];
        if (is_string($ridsIn)) $ridsIn = array_filter(array_map('trim', explode(',', $ridsIn)), 'strlen');
        foreach ((array)$ridsIn as $x) $rids[] = (int)agent_request($db, $x)['id'];
        $token = !empty($in['confirm']) ? dropbox_get_access_token() : null;
        $res = cl_seller_backfill($db, $token, $from, $to, $rids, empty($in['confirm']));
        agent_out(['ok' => true, 'dry_run' => empty($in['confirm'])] + $res
                  + (empty($in['confirm']) ? ['message' => 'Dry run — nothing written. Resend with "confirm": true.'] : []));
    }

    // ── Incoming: direct-client leads from info@ mails + hourly automatic assignment (includes/lead_autoassign_service.php) ──
    // Cowork reads a client's mail on info@ and adds it to Incoming (source Email); the hourly job assigns it.
    case 'incoming_add': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/lead_autoassign_service.php';
        $res = la_incoming_add($db, $in, !empty($in['confirm']));
        if (!$res['ok']) agent_fail($res['error'], isset($res['lead_key']) ? 409 : 400, array_intersect_key($res, ['staging_id' => 1, 'lead_key' => 1]));
        agent_out($res + (empty($in['confirm']) ? ['message' => 'Dry run — nothing added. Resend with "confirm": true.'] : []));
    }

    // Seller load, mode (shadow / live), last runs, the proposal for each lead in Incoming, shadow accuracy.
    case 'incoming_assign_status': {
        require_once __DIR__ . '/includes/lead_autoassign_service.php';
        agent_out(['ok' => true] + la_status($db, max(1, min(180, (int)($in['days'] ?? 30)))));
    }

    // Share % (now / from a date), maximum in 7 days and pause of one seller of the automatic assignment.
    case 'incoming_seller_rules': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/lead_autoassign_service.php';
        $set = array_intersect_key($in, LA_RULE_DEFAULT);
        if (!$set) agent_fail('Nothing to change: give ' . implode(', ', array_keys(LA_RULE_DEFAULT)), 400);
        $res = la_rules_save($db, (int)($in['agent_id'] ?? 0), $set, (string)$agentUser['username'], !empty($in['confirm']));
        if (!$res['ok']) agent_fail($res['error'], 400);
        agent_out($res + ['dry_run' => empty($in['confirm'])]
                  + (empty($in['confirm']) ? ['message' => 'Dry run — nothing written. Resend with "confirm": true.'] : []));
    }

    // Read-only: language / Italian-client rules applied to past direct requests (no names of fields beyond the email domain).
    case 'incoming_italian_backtest': {
        require_once __DIR__ . '/includes/lead_autoassign_service.php';
        agent_out(['ok' => true] + la_backtest($db, max(1, min(36, (int)($in['months'] ?? 12))), !empty($in['all'])));
    }

    // One run now. Dry run: evaluate the leads not checked yet and return the decisions, nothing written (no HubSpot sync).
    // confirm: a real run (sync, record, mail; creates the requests only with LEAD_AUTOASSIGN_LIVE).
    case 'incoming_assign_run': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/lead_autoassign_service.php';
        @set_time_limit(300);
        $res = la_run($db, empty($in['confirm']) ? ['dry_run' => true] : ['force' => true, 'trigger' => 'api']);
        if (empty($res['ok'])) agent_fail($res['msg'], 409);
        agent_out($res + (empty($in['confirm']) ? ['message' => 'Dry run — nothing written. Resend with "confirm": true for a real run.'] : []));
    }

    // ── Create Program with AI (29 Nov 2026; modules/iti/includes/iti_ai_job_service.php) ──
    // The worker on Roberto's PC: ai_program_queued (cheap check) → ai_program_claim → work → ai_program_update.
    case 'ai_program_queued': {
        require_once __DIR__ . '/../iti/includes/iti_ai_job_service.php';
        if (trim((string)($in['worker'] ?? '')) !== '') aij_worker_seen($db, (string)$in['worker'], (string)($in['info'] ?? ''));
        agent_out(['ok' => true, 'queued' => aij_queued_count($db)]);
    }

    case 'ai_program_jobs': {
        require_once __DIR__ . '/../iti/includes/iti_ai_job_service.php';
        if (!empty($in['job_id'])) {
            $j = aij_get($db, (int)$in['job_id']);
            if (!$j) agent_fail('Job not found', 404);
            $agentReqId = $j['request_id'];
            agent_out(['ok' => true, 'job' => aij_out($j), 'context' => aij_context($db, $j)]);
        }
        agent_out(['ok' => true, 'jobs' => array_map('aij_out', aij_list($db, (string)($in['status'] ?? ''), max(1, min(200, (int)($in['limit'] ?? 100)))))]);
    }

    // Cloud fallback of the worker (GitHub Actions): should it work a job now? (no PC online, job waited, monthly cap).
    case 'ai_program_cloud_gate': {
        require_once __DIR__ . '/../iti/includes/iti_ai_job_service.php';
        agent_out(['ok' => true] + aij_cloud_gate($db));
    }

    // A cloud run ended: its real cost (counted against the monthly cap). Dry-run unless "confirm": true.
    case 'ai_program_cloud_cost': {
        agent_require_method('POST');
        require_once __DIR__ . '/../iti/includes/iti_ai_job_service.php';
        if (empty($in['confirm'])) agent_out(['ok' => true, 'dry_run' => true, 'month' => aij_cloud_month($db), 'message' => 'Dry run — resend with "confirm": true.']);
        try { agent_out(['ok' => true] + aij_cloud_record($db, $in)); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
    }

    // Dropbox files for the cloud worker: /000_Contracts read only; the Calc of a working job (list / get / put).
    case 'ai_files': {
        require_once __DIR__ . '/../iti/includes/iti_ai_files_service.php';
        $op = (string)($in['op'] ?? '');
        if ($op === 'put') agent_require_method('POST');
        try { $res = aif_action($db, $in, !empty($in['confirm'])); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        catch (RuntimeException $e) { agent_fail($e->getMessage(), stripos($e->getMessage(), 'changed in Dropbox') !== false || stripos($e->getMessage(), 'not working') !== false ? 409 : 502); }
        if (!empty($res['request_id'])) $agentReqId = $res['request_id'];
        if ($op === 'put' && empty($in['confirm'])) $res += ['dry_run' => true, 'message' => 'Dry run — nothing written. Resend with "confirm": true.'];
        agent_out(['ok' => true] + $res);
    }

    // AI use per seller in a period (same table as program_ai.php?queue=1).
    case 'ai_program_usage': {
        require_once __DIR__ . '/../iti/includes/iti_ai_job_service.php';
        agent_out(['ok' => true] + aij_usage_by_seller($db, (string)($in['period'] ?? 'week')));
    }

    // Takes the oldest queued job (or job_id) → status working. null job = nothing to do.
    case 'ai_program_claim': {
        agent_require_method('POST');
        require_once __DIR__ . '/../iti/includes/iti_ai_job_service.php';
        $worker = trim((string)($in['worker'] ?? '')) ?: ($agentUser['username'] ?? 'claude_agent');
        try { $j = aij_claim($db, $worker, (int)($in['job_id'] ?? 0)); }
        catch (RuntimeException $e) { agent_fail($e->getMessage(), 409); }
        if (!$j) agent_out(['ok' => true, 'job' => null, 'message' => 'Nothing in the queue.']);
        $agentReqId = $j['request_id'];
        agent_out(['ok' => true, 'job' => aij_out($j), 'context' => aij_context($db, $j)]);
    }

    // status working (heartbeat, note) | needs_info (question → mail to the seller) | done (result → mail) | failed (error → mail).
    // Dry-run unless "confirm": true (it mails).
    case 'ai_program_update': {
        agent_require_method('POST');
        require_once __DIR__ . '/../iti/includes/iti_ai_job_service.php';
        $go = !empty($in['confirm']);
        $worker = trim((string)($in['worker'] ?? '')) ?: ($agentUser['username'] ?? 'claude_agent');
        try { $res = aij_update($db, (int)($in['job_id'] ?? 0), $worker, $in, $go); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        catch (RuntimeException $e) { agent_fail($e->getMessage(), 409); }
        $agentReqId = $res['job']['request_id'];
        $out = ['ok' => true, 'dry_run' => !$go, 'job' => aij_out($res['job']), 'mail' => $res['mail']];
        if (!$go) $out += ['would_set' => $res['would_set'], 'message' => 'Dry run — nothing saved, no mail. Resend with "confirm": true.'];
        agent_out($out);
    }

    // A Calc text mapped for ONE booking only (as the staff do on the Hub page): a pending proposal, used at once for
    // that request, for the others only after Roberto approves it. The AI worker uses this, never iti_save_alias.
    // request_id, type (lodge|activity|route), text, lodge_id (+ meal_basis) | activity_id | transfer_route_id / flight_route_id.
    case 'iti_alias_propose': {
        agent_require_method('POST');
        agent_iti_lib();
        $r = agent_request($db, $in['request_id'] ?? 0);
        $type = (string)($in['type'] ?? '');
        $text = trim((string)($in['text'] ?? ''));
        if (!in_array($type, ['lodge', 'activity', 'route'], true)) agent_fail('type: lodge | activity | route');
        if ($text === '') agent_fail('text is required (the Calc text, as in unmapped)');
        $meal = isset($in['meal_basis']) && $in['meal_basis'] !== '' ? strtoupper((string)$in['meal_basis']) : null;
        $ids = ['lodge_id' => (int)($in['lodge_id'] ?? 0), 'activity_id' => (int)($in['activity_id'] ?? 0),
                'transfer_route_id' => (int)($in['transfer_route_id'] ?? 0), 'flight_route_id' => (int)($in['flight_route_id'] ?? 0)];
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true, 'request_id' => (int)$r['id'], 'type' => $type, 'text' => $text, 'targets' => array_filter($ids), 'meal_basis' => $meal,
                       'message' => 'Dry run — nothing saved. Resend with "confirm": true: mapped for this booking only, Roberto approves it for the others.']);
        }
        try { $p = iti_alias_propose($type, $text, $ids, $meal, (int)$r['id']); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        agent_out(['ok' => true, 'dry_run' => false, 'proposal' => $p]);
    }

    // Lodge costs read in the contracts: lodge_id / q, date (valid on), status.
    case 'lodge_costs': {
        require_once __DIR__ . '/../iti/includes/iti_ai_job_service.php';
        agent_out(['ok' => true, 'basis' => AIJ_COST_BASIS, 'costs' => aij_lodge_costs($db, $in)]);
    }

    // rows[] {lodge_id?, lodge_name, valid_from, valid_to, basis, amount, currency?, meal_basis?, room_type?, extras?, source_path, source_page?}, job_id?
    case 'lodge_cost_propose': {
        agent_require_method('POST');
        require_once __DIR__ . '/../iti/includes/iti_ai_job_service.php';
        $go = !empty($in['confirm']);
        if (!is_array($in['rows'] ?? null) || !$in['rows']) agent_fail('rows[] is required');
        try { $res = aij_lodge_cost_propose($db, $in['rows'], (int)($in['job_id'] ?? 0) ?: null, (string)($agentUser['username'] ?? 'claude_agent'), $go); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), 400); }
        agent_out(['ok' => true, 'dry_run' => !$go] + $res + ($go ? [] : ['message' => 'Dry run — nothing saved. Resend with "confirm": true.']));
    }

    // ── Large server files (mailbox backups) straight to Dropbox: one job per file, sent in pieces by the every-minute
    // worker cron_booking_gate.php. Logic includes/server_upload_service.php. Dry-run unless "confirm": true.
    case 'server_file_to_dropbox': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/server_upload_service.php';
        try { $rows = sfu_plan($db, $in, dropbox_get_access_token()); }
        catch (InvalidArgumentException $e) { agent_fail($e->getMessage(), $e->getCode() ?: 400); }
        catch (RuntimeException $e) { agent_fail($e->getMessage(), 502); }
        $ok  = array_values(array_filter($rows, fn($r) => $r['ok']));
        $bad = array_values(array_filter($rows, fn($r) => !$r['ok']));
        $del = filter_var($in['delete_source_after_verify'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $out = ['files' => array_map(fn($r) => array_diff_key($r, ['mtime_ts' => 1]), $rows), 'n_ok' => count($ok), 'n_refused' => count($bad),
                'total_bytes' => array_sum(array_column($ok, 'size')), 'delete_source_after_verify' => $del];
        if (empty($in['confirm'])) {
            agent_out(['ok' => true, 'dry_run' => true] + $out + ['message' => 'Dry run — nothing queued. Resend with "confirm": true to copy the files marked ok.'
                . ($del ? ' The server copies will be DELETED for good once size and hash are verified in Dropbox.' : '')]);
        }
        if (!$ok) agent_fail('No file can be copied', $bad[0]['code'], $out);
        $ids = sfu_queue($db, $ok, $in, (string)$agentUser['username']);
        agent_out(['ok' => true, 'dry_run' => false, 'job_ids' => $ids] + $out + ['message' => 'Queued: the worker runs every minute. Follow with server_file_to_dropbox_status.']);
    }

    case 'server_file_to_dropbox_status': {
        require_once __DIR__ . '/includes/server_upload_service.php';
        $jid  = (int)($in['job_id'] ?? 0);
        $jobs = sfu_jobs($db, $jid ? [$jid] : [], (int)($in['limit'] ?? 30));
        if ($jid && !$jobs) agent_fail('Job not found', 404);
        agent_out(['ok' => true, 'jobs' => array_map('sfu_job_out', $jobs)]);
    }

    // Delete the server copy of verified jobs (checked again now on the server and in Dropbox). For good: no trash there.
    case 'server_file_delete': {
        agent_require_method('POST');
        require_once __DIR__ . '/includes/server_upload_service.php';
        $want = array_values(array_unique(array_filter(array_map('intval', (array)($in['job_ids'] ?? [])))));
        if (!$want) agent_fail('job_ids[] is required');
        $go = !empty($in['confirm']);
        $byId = array_column(sfu_jobs($db, $want, 200), null, 'id');
        try { $token = dropbox_get_access_token(); }
        catch (RuntimeException $e) { agent_fail($e->getMessage(), 502); }
        $res = [];
        foreach ($want as $id) {
            if (!isset($byId[$id])) { $res[] = ['job_id' => $id, 'ok' => false, 'error' => 'job not found']; continue; }
            $j = $byId[$id];
            $why = sfu_delete_source($db, $token, $j, $go);
            $res[] = ['job_id' => $id, 'file' => $j['src_path'], 'size' => (int)$j['src_size'], 'dropbox_path' => $j['dest_path'],
                      'ok' => $why === null, 'deleted' => $go && $why === null] + ($why !== null ? ['error' => $why] : []);
        }
        $n = count(array_filter($res, fn($r) => $r['ok']));
        if ($go && !$n) agent_fail('Nothing deleted', 409, ['files' => $res]);
        agent_out(['ok' => true, 'dry_run' => !$go, 'n_ok' => $n, 'files' => $res]
            + ($go ? [] : ['message' => 'Dry run — nothing deleted. Resend with "confirm": true to delete the server copies marked ok, for good.']));
    }

    default:
        agent_fail('Unknown action "' . $agentAction . '"', 400, ['actions' => [
            'find_requests', 'list_agencies', 'create_agency', 'update_agency', 'merge_agency', 'save_agency_contact', 'delete_agency_contact', 'create_request', 'update_request', 'import_group_folder', 'move_group_folder', 'list_standard_programs',
            'copy_program', 'get_rates', 'fill_calc', 'read_calc', 'booking_check', 'gate_status', 'gate_run', 'confirm_preview', 'confirm_booking', 'send_booking_email',
            'rollback_booking', 'reopen_cancelled', 'iti_programs', 'iti_confirmed_program', 'iti_confirmed_repair', 'iti_texts', 'iti_save_texts', 'update_rate', 'replace_flight_rates',
            'iti_lodges', 'iti_lodge', 'iti_destinations', 'iti_destination', 'iti_lodge_photos', 'iti_destination_photo',
            'iti_update_lodge', 'iti_update_destination', 'iti_create_lodge', 'iti_samples', 'iti_program', 'iti_document', 'iti_vouchers', 'iti_create_personal', 'iti_update_program',
            'iti_update_day', 'iti_publish', 'iti_delete_draft', 'iti_terms_list', 'iti_terms_override', 'iti_terms_save', 'iti_calc_plan', 'iti_final_from_calc', 'iti_save_alias', 'iti_aliases', 'iti_tag_sample',
            'iti_alias_proposals', 'iti_alias_decide', 'iti_change_log',
            'iti_set_days', 'iti_add_day', 'iti_delete_day', 'iti_inclusions', 'iti_update_inclusions', 'iti_update_standard_inclusion', 'iti_save_as_sample',
            'iti_flight_routes', 'iti_create_flight_route', 'iti_activities', 'iti_activity', 'iti_update_activity', 'iti_create_activity',
            'iti_transfer_routes', 'iti_create_transfer_route', 'iti_update_transfer_route', 'iti_create_destination', 'iti_import_program', 'iti_supplier_blocklist', 'add_flight_rates',
            'find_invoices', 'get_invoice', 'add_invoice_payment', 'cancel_invoice_payment', 'cancel_invoice', 'restore_invoice', 'list_credit_notes', 'create_credit_note', 'apply_credit_note', 'refund_credit_note', 'cn_migrate_legacy', 'update_credit_note', 'save_credit_note_pdf', 'update_folder_status',
            'save_invoice_pdf', 'send_invoice_email', 'import_zoho_invoice', 'create_invoice', 'update_invoice', 'memo_list', 'memo_save', 'memo_set_status', 'memo_delete',
            'routine_status', 'routine_done',
            'mail_folders', 'mail_list', 'mail_get', 'mail_attachment', 'mail_flag', 'mail_move', 'mail_draft', 'mail_send',
            'staff_mail_mailboxes', 'staff_mail_search', 'staff_mail_get', 'staff_mail_attachment', 'staff_mail_save_eml', 'staff_mail_reply', 'drafts_cleanup',
            'timeline_list', 'timeline_add', 'timeline_update', 'summary_set', 'request_resume', 'set_request_status',
            'reassign_request', 'notify_request_agent', 'pipeline_list', 'pipeline_move', 'parked_wakeups',
            'folder_resolve', 'folder_ids_backfill', 'folders_orphans', 'archive_cancelled', 'grp_names_report', 'grp_member_tags',
            'payments_due', 'ck_status', 'ck_request_check', 'ck_set_owners', 'ck_set_group_closed', 'ck_findings_upsert', 'ck_findings_drafts', 'ops_movements', 'ops_lunch_boxes', 'ops_medivac', 'flight_tickets',
            'jeep_demand', 'jeep_demand_day', 'jeep_demand_scan',
            'ai_program_queued', 'ai_program_jobs', 'ai_program_usage', 'ai_program_cloud_gate', 'ai_program_cloud_cost', 'ai_files', 'ai_program_claim', 'ai_program_update', 'lodge_costs', 'lodge_cost_propose', 'iti_alias_propose',
            'followup_list', 'followup_scan', 'followup_update', 'followup_upsert', 'mail_security_status',
            'sales_response_status', 'sales_response_dismiss', 'sales_response_seller_alerts', 'dropbox_conflicts', 'dropbox_conflicts_run',
            'predeparture_list', 'predeparture_email', 'predeparture_auto_status', 'predeparture_auto_run', 'predeparture_dismiss',
            'list_commercial_referrers', 'sales_report', 'commissions_report', 'set_commission_split', 'commission_backfill',
            'commissions_ledger', 'commissions_monthly', 'commission_beneficiaries', 'commission_beneficiary_save', 'commission_settings', 'commission_set', 'commission_approve',
            'commission_fixed_postpone', 'commission_line_add', 'commission_payment_add', 'commission_payment_cancel', 'commission_network_backfill',
            'commission_seller_backfill',
            'incoming_add', 'incoming_assign_status', 'incoming_assign_run', 'incoming_seller_rules', 'incoming_italian_backtest',
            'server_file_to_dropbox', 'server_file_to_dropbox_status', 'server_file_delete',
        ]]);
    }
} catch (Throwable $e) {
    agent_fail('Server error: ' . $e->getMessage(), 500);
}

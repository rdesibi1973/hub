<?php
// modules/leads/lead_autoassign_cron.php — hourly automatic assignment of direct-client leads in Incoming, from cron-job.org:
//   every hour, any minute      …/modules/leads/lead_autoassign_cron.php?token=XXX
// One run = HubSpot sync (as hubspot_cron.php) → evaluate the new Incoming leads → in shadow mode record what it would
// do, live (LEAD_AUTOASSIGN_LIVE) create the requests → one mail to Roberto when something is new (held leads, proposals).
// Logic: la_run() in includes/lead_autoassign_service.php. A call less than 50 min after the last run does nothing.
// Token: LEAD_AUTOASSIGN_CRON_TOKEN if defined in includes/config.php (server-only), else MEMO_CRON_TOKEN.
// The reply ("started") goes out at once and the run goes on after it: cron-job.org gives up after 30 s.

ob_start();
require_once __DIR__ . '/config.php';
if (!defined('AGENT_API_KEY') && is_file(__DIR__ . '/../../includes/config.php')) {
    require_once __DIR__ . '/../../includes/config.php';   // LEAD_AUTOASSIGN_* and MEMO_CRON_TOKEN
}
require_once __DIR__ . '/includes/lead_autoassign_service.php';

$expected = defined('LEAD_AUTOASSIGN_CRON_TOKEN') ? LEAD_AUTOASSIGN_CRON_TOKEN : (defined('MEMO_CRON_TOKEN') ? MEMO_CRON_TOKEN : '');
if ($expected === '') { ob_end_clean(); http_response_code(500); die("Cron token not configured\n"); }
if (!hash_equals((string)$expected, (string)($_GET['token'] ?? ''))) { ob_end_clean(); http_response_code(403); die("Forbidden\n"); }

ignore_user_abort(true);
@set_time_limit(300);
ob_end_clean();
$reply = date('Y-m-d H:i:s') . " EAT — LEAD AUTOASSIGN (" . (la_live() ? 'live' : 'shadow') . "): started\n";
header('Content-Type: text/plain; charset=UTF-8');
header('Content-Length: ' . strlen($reply));
header('Connection: close');
echo $reply;
if (function_exists('litespeed_finish_request')) litespeed_finish_request();
elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
else flush();

ob_start();   // nothing more reaches the caller; keeps stray warnings away
try {
    $res = la_run(db(), ['trigger' => 'cron']);
    if (empty($res['ok'])) error_log('lead_autoassign_cron: ' . $res['msg']);
} catch (Throwable $e) {
    error_log('lead_autoassign_cron: ' . $e->getMessage());
}
ob_end_clean();

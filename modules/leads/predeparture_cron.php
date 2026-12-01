<?php
// modules/leads/predeparture_cron.php — automatic pre-departure travel info (logic: predep_cron() in
// includes/predeparture_service.php). Call from cron-job.org, e.g. hourly 07:00–10:00 EAT:
//   https://hub.savannahexplorers.com/modules/leads/predeparture_cron.php?token=XXX
// Runs once a day (first call after 07:00 EAT): trips arriving in 21–30 days without travel info are sent
// automatically from the seller's address when everything is sure, else they go to Roberto's memo "Travel info to decide".
// Test mode (nothing sent, a memo for Roberto) until includes/config.php has define('PREDEP_AUTO_LIVE', true).
// A separate endpoint, not ck_cron.php: that one loads includes/mail_helper.php (root), which cannot live
// together with modules/leads/includes/mail_helper.php used here (same function names).
// Token: PREDEP_CRON_TOKEN if defined in includes/config.php (server-only), else MEMO_CRON_TOKEN.
// ?force=1 runs again on the same day (decisions already taken are not repeated).

ob_start();
require_once __DIR__ . '/config.php';
if (!defined('AGENT_API_KEY') && is_file(__DIR__ . '/../../includes/config.php')) {
    require_once __DIR__ . '/../../includes/config.php';   // PREDEP_AUTO_LIVE, tokens
}
require_once __DIR__ . '/includes/predeparture_service.php';

$expected = defined('PREDEP_CRON_TOKEN') ? PREDEP_CRON_TOKEN : (defined('MEMO_CRON_TOKEN') ? MEMO_CRON_TOKEN : '');
if ($expected === '') { ob_end_clean(); http_response_code(500); die("Cron token not configured\n"); }
if (!hash_equals((string)$expected, (string)($_GET['token'] ?? ''))) { ob_end_clean(); http_response_code(403); die("Forbidden\n"); }

@set_time_limit(240);
ignore_user_abort(true);
try {
    $line = predep_cron(db(), !empty($_GET['force']));
} catch (Throwable $e) {
    http_response_code(500);
    $line = 'travel info failed: ' . $e->getMessage();
}
error_log('predeparture_cron ' . $line);
ob_end_clean();
header('Content-Type: text/plain; charset=UTF-8');
echo date('Y-m-d H:i:s') . ' EAT — ' . $line . "\n";

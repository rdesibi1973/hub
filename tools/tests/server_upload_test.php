<?php
/**
 * Large server files → Dropbox (includes/server_upload_service.php). Local checks: a fake Dropbox behind sfu_http(),
 * jobs and memos in SQLite, source files in a temp folder.
 *   C:/Utility/PHP/php.exe -d extension_dir=C:/Utility/PHP/ext -d extension=pdo_sqlite -d extension=mbstring tools/tests/server_upload_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$ROOT = str_replace('\\', '/', sys_get_temp_dir()) . '/hub_sfu_test_' . getmypid();
define('SERVER_FILE_BASES', [$ROOT . '/mail-backup-*']);
define('AGENT_MEMO_USER', 'rob');

// ── Fake Dropbox: content_hash computed here from the stored bytes, independently of the service ──
$DBX = ['files' => [], 'sessions' => [], 'n' => 0, 'fail' => [], 'calls' => []];
function fake_hash(string $file): string {
    $h = fopen($file, 'rb'); $d = '';
    while (($b = fread_full($h, 4194304)) !== '') $d .= hash('sha256', $b, true);
    fclose($h);
    return hash('sha256', $d);
}
function fread_full($h, int $n): string { $s = ''; while (strlen($s) < $n && !feof($h)) $s .= fread($h, $n - strlen($s)); return $s; }
function sfu_http(string $url, array $headers, string $body): array {
    global $DBX, $ROOT;
    $ep = substr($url, strpos($url, '/2/') + 3);
    $arg = null;
    foreach ($headers as $x) if (strpos($x, 'Dropbox-API-Arg: ') === 0) $arg = json_decode(substr($x, 17), true);
    $arg = $arg ?? json_decode($body, true);
    $DBX['calls'][] = [$ep, strlen($body)];
    $fault = isset($DBX['fail'][$ep]) ? array_shift($DBX['fail'][$ep]) : null;
    if (is_array($fault)) return $fault;              // refused before doing anything
    $r = fake_do($ep, $arg, $body);
    return $fault === 'lost' ? [0, 'timeout', 0] : $r;   // done, but the reply never arrives
}
function fake_do(string $ep, array $arg, string $body): array {
    global $DBX, $ROOT;
    $err = fn(string $s, array $e = []) => [409, json_encode(['error_summary' => $s, 'error' => $e]), 0];
    $meta = function (string $p) { $f = $GLOBALS['DBX']['files'][strtolower($p)]; return ['.tag' => 'file', 'size' => filesize($f), 'content_hash' => fake_hash($f)]; };
    if ($ep === 'files/get_metadata') {
        clearstatcache();
        return isset($DBX['files'][strtolower($arg['path'])]) ? [200, json_encode($meta($arg['path'])), 0] : $err('path/not_found/..');
    }
    if ($ep === 'files/upload_session/start') {
        $id = 's' . (++$DBX['n']); $DBX['sessions'][$id] = "$ROOT/up_$id"; file_put_contents("$ROOT/up_$id", $body);
        return [200, json_encode(['session_id' => $id]), 0];
    }
    $id = $arg['cursor']['session_id'];
    if (!isset($DBX['sessions'][$id])) return $ep === 'files/upload_session/finish' ? $err('lookup_failed/not_found/..') : $err('not_found/..');
    clearstatcache();
    $at = filesize($DBX['sessions'][$id]);
    if ($arg['cursor']['offset'] !== $at) {
        return $ep === 'files/upload_session/finish' ? $err('lookup_failed/incorrect_offset/..', ['lookup_failed' => ['correct_offset' => $at]]) : $err('incorrect_offset/..', ['.tag' => 'incorrect_offset', 'correct_offset' => $at]);
    }
    if ($ep === 'files/upload_session/append_v2') { file_put_contents($DBX['sessions'][$id], $body, FILE_APPEND); return [200, 'null', 0]; }
    $p = strtolower($arg['commit']['path']);
    if (isset($DBX['files'][$p]) && $arg['commit']['mode'] === 'add') return $err('path/conflict/file/..');
    $DBX['files'][$p] = $DBX['sessions'][$id]; unset($DBX['sessions'][$id]);
    return [200, json_encode($meta($p)), 0];
}

require_once __DIR__ . '/../../modules/leads/includes/server_upload_service.php';

/** SQLite taking the MySQL CREATE TABLE. */
class TestDb extends PDO {
    #[\ReturnTypeWillChange]
    public function exec($q) { return parent::exec(str_replace(['INT AUTO_INCREMENT PRIMARY KEY', ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'], ['INTEGER PRIMARY KEY AUTOINCREMENT', ')'], $q)); }
    #[\ReturnTypeWillChange]
    public function query($q, $m = null, ...$a) { return parent::query(strpos($q, 'INFORMATION_SCHEMA') !== false ? 'SELECT 1' : $q); }
}
$db = new TestDb('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE users (id INTEGER, username TEXT, full_name TEXT, email TEXT, is_active INTEGER)");
$db->exec("INSERT INTO users VALUES (5, 'rob', 'Rob', 'r@example.com', 1)");
$db->exec("CREATE TABLE memos (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id, title, body, type, status, priority, pinned, color, due_date, reminder_at,
           reminder_emails, reminder_sent, recur_rule, sort_order, source, ext_key, created_at, updated_at, deleted_at)");
sfu_schema($db);

$fail = 0;
$t = function (string $name, bool $ok, $got = null) use (&$fail) {
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $got === null ? '' : '  got: ' . json_encode($got, JSON_UNESCAPED_SLASHES)) . "\n";
    if (!$ok) $fail++;
};
$B = "$ROOT/mail-backup-2026-12";
mkdir($B, 0777, true); mkdir("$ROOT/private"); mkdir("$ROOT/mail-backup-2026-12/sub");
file_put_contents("$ROOT/private/config.php", 'secret');
$make = function (string $name, int $bytes) use ($B) {
    $h = fopen("$B/$name", 'wb');
    for ($left = $bytes; $left > 0; $left -= 1048576) fwrite($h, random_bytes(min($left, 1048576)));
    fclose($h);
};
$make('small.zip', 1500000); $make('big.zip', 70 * 1048576 + 123); $make('empty.zip', 0); $make('exact.zip', 32 * 1048576);
$plan = fn(array $in) => sfu_plan($db, $in + ['dest_folder' => '/Archive/Mail-ex-staff/2026-12'], 'tok');
$code = function (callable $f): int { try { $f(); return 0; } catch (InvalidArgumentException $e) { return $e->getCode(); } };
$one = fn(string $f) => $plan(['files' => [$f]])[0];
$job = fn(int $id) => sfu_jobs($db, [$id])[0];

// ── Paths ──
$t('.. refused', $one('mail-backup-2026-12/../private/config.php')['code'] === 400);
$t('absolute refused', $one("$B/small.zip")['code'] >= 400 && $one('/etc/passwd')['code'] === 400);
$t('other folder refused', $one('private/config.php')['code'] === 403);
$t('missing = 404', $one('mail-backup-2026-12/nope.zip')['code'] === 404);
$t('folder refused', $one('mail-backup-2026-12/sub')['code'] === 400);
$t('base itself refused', $one('mail-backup-2026-12')['code'] === 400);
if (@symlink("$ROOT/private/config.php", "$B/link.zip")) { $t('symlink refused', $one('mail-backup-2026-12/link.zip')['code'] === 403); unlink("$B/link.zip"); }
else echo "SKIP symlink (Windows without the privilege)\n";
$t('dest outside /Archive/', $code(fn() => sfu_dest_folder('/001_Safari/x')) === 403 && $code(fn() => sfu_dest_folder('/Archive2')) === 403);
$t('dest with ..', $code(fn() => sfu_dest_folder('/Archive/../001_Safari')) === 400);
$t('dir with ..', $code(fn() => sfu_files(['dir' => 'mail-backup-2026-12/..', 'pattern' => '*'])) === 400);
$t('dir + pattern', count(sfu_files(['dir' => 'mail-backup-2026-12', 'pattern' => '*.zip'])) === 4);
$t('chunk is a multiple of 4 MB, under 150 MB', SFU_CHUNK % 4194304 === 0 && SFU_CHUNK < 150 * 1048576);

// ── Copy: $steps(n) = n single steps (a run cut short), $steps() = worker runs until nothing is left ──
$steps = function (int $max = 0) use ($db) {
    for ($i = 0; $i < $max; $i++) {
        $j = $db->query("SELECT * FROM dropbox_upload_jobs WHERE status IN " . SFU_ACTIVE . " ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        sfu_step($db, 'tok', $j);
    }
    for ($i = 0; !$max && $i < 60 && sfu_pending($db); $i++) {
        sfu_tick($db, 40, 'tok');
        $db->exec("UPDATE dropbox_upload_jobs SET retry_at = NULL");   // the wait is over
    }
};
$memo = fn() => $db->query("SELECT * FROM memos")->fetchAll(PDO::FETCH_ASSOC);

$rows = $plan(['dir' => 'mail-backup-2026-12', 'pattern' => '*.zip']);
$t('dry run queues nothing', !sfu_jobs($db) && array_column($rows, 'ok') === [true, true, true, true], $rows);
$t('big.zip = 3 pieces', array_column($rows, 'chunks', 'file')['mail-backup-2026-12/big.zip'] === 3);
$ids = sfu_queue($db, $rows, [], 'test');
$t('second call while copying = 409', $one('mail-backup-2026-12/big.zip')['code'] === 409);
$steps(3);
$o = sfu_job_out($job($ids[0]));
$t('resumes: saved offset after some pieces', $o['status'] === 'uploading' && $o['bytes_sent'] === 2 * SFU_CHUNK && $o['percent'] > 90 && !$memo(), $o);
$steps();
foreach ($ids as $id) {
    $o = sfu_job_out($job($id));
    $t('done + hash: ' . basename($o['file']), $o['status'] === 'done' && $o['content_hash_match'] === true && $o['percent'] === 100.0
        && $o['content_hash'] === fake_hash("$ROOT/" . $o['file']) && $o['dropbox_size'] === filesize("$ROOT/" . $o['file']), $o);
}
$t('one memo, 4 copied', count($memo()) === 1 && strpos($memo()[0]['title'], '4 copied') !== false && $memo()[0]['ext_key'] === 'server-to-dropbox-' . date('Y-m-d'), $memo());
$t('nothing pending', sfu_pending($db) === 0);
$t('already there = 409', $one('mail-backup-2026-12/small.zip')['code'] === 409);
$t('overwrite allowed', $plan(['files' => ['mail-backup-2026-12/small.zip'], 'overwrite' => true])[0]['ok'] === true);

// ── Faults ──
$run = function (string $name, int $bytes, array $fail, array $in = [], ?callable $mid = null) use ($make, $plan, $db, $steps, $job, &$DBX) {
    $make($name, $bytes);
    $DBX['fail'] = $fail;
    $id = sfu_queue($db, $plan(['files' => ["mail-backup-2026-12/$name"]] + $in), $in, 'test')[0];
    if ($mid) { $steps(2); $mid(); }
    $steps();
    $DBX['fail'] = [];
    return sfu_job_out($job($id));
};
$o = $run('lost1.zip', 40 * 1048576, ['files/upload_session/append_v2' => ['lost']]);
$t('append reply lost → goes on, no restart', $o['status'] === 'done' && $o['restarts'] === 0, $o);
$o = $run('lost2.zip', 5000, ['files/upload_session/finish' => ['lost']]);
$t('finish reply lost → recognised', $o['status'] === 'done' && $o['restarts'] === 0, $o);
$o = $run('exp.zip', 40 * 1048576, [], [], function () { global $DBX; $DBX['sessions'] = []; });
$t('session gone → from 0 again', $o['status'] === 'done' && $o['restarts'] === 1 && $o['content_hash_match'], $o);
$o = $run('chg.zip', 40 * 1048576, [], [], fn() => file_put_contents("$B/chg.zip", 'x', FILE_APPEND));
$t('source changed → failed', $o['status'] === 'failed' && strpos($o['error'], 'changed during') !== false, $o);
$o = $run('race.zip', 5000, [], [], function () { global $DBX, $ROOT; file_put_contents("$ROOT/other", 'zz'); $DBX['files']['/archive/mail-ex-staff/2026-12/race.zip'] = "$ROOT/other"; });
$t('name taken meanwhile → failed, not overwritten', $o['status'] === 'failed' && filesize($DBX['files']['/archive/mail-ex-staff/2026-12/race.zip']) === 2, $o);
$o = $run('full.zip', 5000, ['files/upload_session/finish' => [[409, json_encode(['error_summary' => 'path/insufficient_space/..']), 0]]]);
$t('no space → failed', $o['status'] === 'failed' && strpos($o['error'], 'insufficient_space') !== false, $o);
$m = $memo();
$t('still one memo, reopened, says FAILED', count($m) === 1 && strpos($m[0]['title'], '3 FAILED') !== false && $m[0]['priority'] === 'high', $m);

try { $DBX['fail'] = ['files/get_metadata' => [[429, '{"error_summary":"too_many_requests","error":{"retry_after":77}}', 0]]]; sfu_dbx('tok', 'files/get_metadata', ['path' => '/x']); $ra = null; }
catch (SfuTemporary $e) { $ra = $e->retryAfter; }
$t('429 → retry_after', $ra === 77, $ra);

$make('wait.zip', 5000);
$DBX['fail'] = ['files/upload_session/start' => [[429, '{"error_summary":"too_many_requests"}', 300]]];
$id = sfu_queue($db, $plan(['files' => ['mail-backup-2026-12/wait.zip']]), [], 'test')[0];
sfu_tick($db, 40, 'tok');
$o = sfu_job_out($job($id));
$t('429 → waits Retry-After, not failed', $o['status'] === 'queued' && $o['errors_in_a_row'] === 1 && strtotime($o['retry_at']) >= time() + 290, $o);
$steps();
$t('then done, error cleared', sfu_job_out($job($id))['status'] === 'done' && sfu_job_out($job($id))['error'] === null);
$o = $run('net.zip', 5000, ['files/upload_session/append_v2' => array_fill(0, 30, [0, 'Could not resolve host', 0])]);
$t('network down for good → failed after ' . SFU_MAX_ERRORS, $o['status'] === 'failed' && strpos($o['error'], SFU_MAX_ERRORS . ' errors in a row') === 0, $o);
$lk = fopen(sys_get_temp_dir() . '/hub_server_upload.lock', 'c'); flock($lk, LOCK_EX);
$t('one worker at a time', !empty(sfu_tick($db, 40, 'tok')['busy']));
flock($lk, LOCK_UN); fclose($lk);

// ── Delete ──
$done = fn(string $n) => $db->query("SELECT * FROM dropbox_upload_jobs WHERE status = 'done' AND src_path LIKE '%/$n' ORDER BY id DESC")->fetch(PDO::FETCH_ASSOC);
$j = $done('small.zip');
$t('delete dry run keeps the file', sfu_delete_source($db, 'tok', $j, false) === null && is_file("$B/small.zip"));
$t('delete', sfu_delete_source($db, 'tok', $j, true) === null && !is_file("$B/small.zip") && sfu_job_out($job((int)$j['id']))['source_deleted_at'] !== null);
$t('delete twice refused', sfu_delete_source($db, 'tok', $j, true) !== null);
$j = $done('exact.zip'); unset($DBX['files']['/archive/mail-ex-staff/2026-12/exact.zip']);
$t('not in Dropbox any more → kept', sfu_delete_source($db, 'tok', $j, true) !== null && is_file("$B/exact.zip"));
$j = $done('lost1.zip'); touch("$B/lost1.zip", time() + 60);
$t('changed on the server → kept', sfu_delete_source($db, 'tok', $j, true) !== null && is_file("$B/lost1.zip"));
$bad = $db->query("SELECT * FROM dropbox_upload_jobs WHERE status = 'failed' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$t('failed job → kept', sfu_delete_source($db, 'tok', $bad, true) !== null);
$o = $run('auto.zip', 5000, [], ['delete_source_after_verify' => true]);
$t('delete_source_after_verify', $o['status'] === 'done' && $o['source_deleted_at'] !== null && !is_file("$B/auto.zip"), $o);
$o = $run('nodel.zip', 5000, [], ['delete_source_after_verify' => 'false']);
$t('"false" as text does not delete', $o['status'] === 'done' && is_file("$B/nodel.zip"), $o);

// Temp files of this run only.
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
rmdir($ROOT);
echo 'peak memory ' . round(memory_get_peak_usage(true) / 1048576) . " MB\n" . ($fail ? "$fail FAILED\n" : "all passed\n");
exit($fail ? 1 : 0);

<?php
/**
 * Jeep demand, folder discovery (jeep_discover() in modules/operations/includes/jeep_service.php). Local: SQLite, no Dropbox.
 *   C:/Utility/PHP/php.exe -d extension_dir=C:/Utility/PHP/ext -d extension=pdo_sqlite -d extension=mbstring tools/tests/jeep_discover_test.php
 * Real case (22 Nov – 26 Dec 2026): two folders whose Dropbox ids differ by letter case only ("…ACwCKw" / "…ACwcKw")
 * hit the case-insensitive unique key, and the exception stopped every scan.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$TREE = [];
function dropbox_list_folder_entries(string $token, string $path): array {
    global $TREE;
    if (!isset($TREE[$path])) throw new RuntimeException('Dropbox list_folder failed (HTTP 409): path/not_found/');
    return $TREE[$path];
}
require __DIR__ . '/../../modules/operations/includes/jeep_service.php';

$bad = 0;
function check(string $what, $got, $want): void {
    global $bad;
    $ok = $got === $want; if (!$ok) $bad++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok ? '' : ' — got ' . json_encode($got) . ', want ' . json_encode($want)) . "\n";
}
function make_db(string $collate): PDO {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec("CREATE TABLE ops_jeep_scan (id INTEGER PRIMARY KEY AUTOINCREMENT, dropbox_id TEXT COLLATE $collate UNIQUE, folder_path TEXT, folder_name TEXT,
               stage TEXT, provisional INT, request_id INT, kind TEXT, status TEXT, need_scan INT)");
    $db->exec('CREATE TABLE ops_jeep_days (id INTEGER PRIMARY KEY, scan_id INT, request_id INT)');
    // requests.dropbox_id stays case-insensitive, as on the server
    $db->exec('CREATE TABLE requests (id INTEGER PRIMARY KEY, dropbox_id TEXT COLLATE NOCASE, practice_code TEXT COLLATE NOCASE, group_folder TEXT)');
    return $db;
}
$A = '02_03FEB_GRP0302_Mirco(Roberto-GoWorld)_START03FEB_END08FEB2026_CK';
$B = '06_17JUN_Sarah(Etnia-Roberto)_START17JUN_END23JUN2026_PAID_CK';
$C = '07_01JUL_Third(Etnia-Roberto)_START01JUL_END05JUL2026_PAID';
$dir = CK_BASE . '/00_2026';
$TREE[$dir] = [['id' => 'id:xxACwCKw', 'name' => $A], ['id' => 'id:xxACwcKw', 'name' => $B], ['id' => 'id:xxZZ', 'name' => $C]];
$names = fn(PDO $db) => $db->query('SELECT folder_name FROM ops_jeep_scan ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);

echo "— column compared exactly (after migration 098)\n";
$db = make_db('BINARY');
$db->prepare('INSERT INTO requests (id, dropbox_id, practice_code) VALUES (1169, ?, ?)')->execute(['id:xxACwCKw', 'other name']);
$r = jeep_discover($db, 't', [$dir]);
check('three folders saved', $names($db), [$A, $B, $C]);
check('no error', $r['errors'], []);
$rid = $db->query('SELECT folder_name, request_id FROM ops_jeep_scan')->fetchAll(PDO::FETCH_KEY_PAIR);
check('request linked to the exact id', (int)$rid[$A], 1169);
check('not to the id equal except case', $rid[$B], null);
$r = jeep_discover($db, 't', [$dir]);
check('second run changes nothing', [$r['new'], $r['moved'], $r['removed']], [0, 0, 0]);

echo "— old column (the ALTER failed): the folder is reported, the others go on\n";
$db = make_db('NOCASE');
$r = jeep_discover($db, 't', [$dir]);
check('the folders after the bad one are saved', $names($db), [$A, $C]);
check('one error, with the folder name', [count($r['errors']), strpos($r['errors'][0] ?? '', $B)], [1, 0]);
$sum = jeep_run_summary(['mode' => 'incremental', 'discover' => $r, 'read' => 0, 'unchanged' => 0, 'remaining' => 0, 'failed' => 0, 'seconds' => 1]);
check('error in the cron log line', strpos($sum, '1 folder(s) not saved: ' . $B) !== false, true);

echo "— a known folder that cannot be updated keeps its row\n";
$db->exec("CREATE TRIGGER no_upd BEFORE UPDATE ON ops_jeep_scan BEGIN SELECT RAISE(ABORT, 'locked'); END");
$TREE[$dir] = [['id' => 'id:xxACwCKw', 'name' => $A . '_PD'], ['id' => 'id:xxZZ', 'name' => $C]];
$r = jeep_discover($db, 't', [$dir]);
check('nothing removed', [$r['removed'], count($r['errors']), count($names($db))], [0, 1, 2]);
$TREE[$dir] = [['id' => 'id:xxACwCKw', 'name' => $A]];
$r = jeep_discover($db, 't', [$dir]);
check('a folder really gone is removed', [$r['removed'], $names($db)], [1, [$A]]);

echo $bad ? "\n$bad FAILED\n" : "\nall ok\n";
exit($bad ? 1 : 0);

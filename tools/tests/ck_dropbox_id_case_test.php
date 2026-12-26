<?php
/**
 * Dropbox ids equal except for letter case are two folders: CK tracker (ck_scan(), ck_schema_case()), requests (fl_schema())
 * and fs_ck_rows_for_folder(). Local: SQLite behind a small MySQL shim, no Dropbox.
 *   C:/Utility/PHP/php.exe -d extension_dir=C:/Utility/PHP/ext -d extension=pdo_sqlite -d extension=mbstring tools/tests/ck_dropbox_id_case_test.php
 * SQLite NOCASE stands for utf8mb4_general_ci, BINARY for utf8mb4_bin. The ALTER itself can only run on MySQL: here its text is checked.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$ENTRIES = [];
function dropbox_get_metadata(string $token, string $path): ?array { return null; }
function dropbox_get_access_token(): string { return 'tok'; }
function dropbox_list_folder_entries(string $token, string $path): array { global $ENTRIES; return $ENTRIES; }
define('DROPBOX_BASE_PATH', '/2026');

class ShimPDO extends PDO {
    public array $ddl = [];
    public array $collation = ['ck_folders' => 'utf8mb4_general_ci', 'requests' => 'utf8mb4_general_ci'];   // null = no such column
    public bool $alterFails = false;
    public function exec(string $sql): int|false {
        if (preg_match('/^\s*CREATE TABLE IF NOT EXISTS (\w+)/i', $sql, $m)) { $this->ddl[] = $sql; return 0; }
        if (preg_match('/^\s*ALTER TABLE (\w+) (ADD COLUMN|MODIFY) dropbox_id/i', $sql, $m)) {
            if ($this->alterFails) throw new PDOException('ALTER refused');
            $this->ddl[] = $sql;
            if (strpos($sql, 'utf8mb4_bin') !== false) $this->collation[$m[1]] = 'utf8mb4_bin';
            return 0;
        }
        if (preg_match('/^\s*ALTER TABLE/i', $sql)) return 0;
        return parent::exec($sql);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false {
        if (stripos($query, 'INFORMATION_SCHEMA') !== false) {
            preg_match("/TABLE_NAME = '(\w+)'/", $query, $m);
            $c = $this->collation[$m[1]] ?? null;
            $query = $c === null ? 'SELECT 1 WHERE 0' : "SELECT '$c'";
        }
        if (preg_match('/^\s*SHOW COLUMNS FROM (\w+)/i', $query, $m)) $query = "SELECT name FROM pragma_table_info('" . $m[1] . "')";
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$args);
    }
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare(str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $query), $options);
    }
    public function alters(): array { return array_values(preg_grep('/^\s*ALTER/i', $this->ddl)); }
}

require __DIR__ . '/../../modules/leads/includes/folder_link_service.php';
require_once __DIR__ . '/../../modules/leads/includes/folder_service.php';

$log = tempnam(sys_get_temp_dir(), 'cklog');
ini_set('log_errors', '1'); ini_set('error_log', $log);
$logged = function () use ($log): string { $s = (string)file_get_contents($log); file_put_contents($log, ''); return $s; };

$bad = 0;
function check(string $what, $got, $want): void {
    global $bad;
    $ok = $got === $want; if (!$ok) $bad++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok ? '' : ' — got ' . json_encode($got) . ', want ' . json_encode($want)) . "\n";
}
function make_db(string $collate): ShimPDO {
    $db = new ShimPDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo = 'CREATE TABLE ck_folders (id INTEGER PRIMARY KEY AUTOINCREMENT, dropbox_id TEXT COLLATE ' . $collate . ' NOT NULL UNIQUE, folder_name TEXT COLLATE NOCASE,
            stage TEXT, has_ck INT DEFAULT 0, start_date TEXT, end_date TEXT, stage_since TEXT, booking_done_at TEXT, ck_at TEXT, ck_by INT,
            first_seen_at TEXT, last_seen_at TEXT, gone INT DEFAULT 0, check_requested_at TEXT, check_trigger TEXT)';
    $db->exec($pdo);
    $db->exec('CREATE TABLE ck_events (id INTEGER PRIMARY KEY AUTOINCREMENT, ck_folder_id INT, event TEXT, from_value TEXT, to_value TEXT, user_id INT, source TEXT, created_at TEXT)');
    return $db;
}
$A = '02_03FEB_Rossi(Etnia-Roberto)_START03FEB_END08FEB2027_PROGRESS';
$B = '06_17JUN_Sarah(Etnia-Roberto)_START17JUN_END23JUN2027_PROGRESS';
$C = '07_01JUL_Third(Etnia-Roberto)_START01JUL_END05JUL2027_PROGRESS';
$all = [['id' => 'id:xxACwCKw', 'name' => $A], ['id' => 'id:xxACwcKw', 'name' => $B], ['id' => 'id:xxZZ', 'name' => $C]];
$names = fn(PDO $db) => $db->query('SELECT folder_name FROM ck_folders ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);

echo "— schema\n";
$db = make_db('BINARY');
check('old column changed', [ck_schema_case($db), $db->alters()],
      [true, ['ALTER TABLE ck_folders MODIFY dropbox_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL']]);
check('second call does nothing', [ck_schema_case($db), count($db->alters())], [true, 1]);
$db = make_db('BINARY'); $db->beginTransaction();
check('no ALTER inside a transaction', [ck_schema_case($db), $db->alters()], [false, []]);
$db->rollBack(); $db->alterFails = true; $logged();
check('a refused ALTER is logged, not thrown', [ck_schema_case($db), strpos($logged(), 'ALTER refused') !== false], [false, true]);

$db = make_db('BINARY');
ck_ensure_schema($db);
check('ck_ensure_schema: new table made exact, old one changed',
      [strpos($db->ddl[0], 'dropbox_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL') !== false, $db->collation['ck_folders']], [true, 'utf8mb4_bin']);
fl_schema($db);
check('fl_schema: requests changed', $db->alters()[1] ?? null,
      'ALTER TABLE requests MODIFY dropbox_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL');

echo "— column compared exactly\n";
$ENTRIES = [$all[0]];
ck_scan($db, 't');                      // baseline
$ENTRIES = $all; $logged();
$s = ck_scan($db, 't');
check('both folders tracked', $names($db), [$A, $B, $C]);
check('2 new, none ignored, nothing logged', [$s['new'], $s['ignored'], $logged()], [2, [], '']);
$s = ck_scan($db, 't');
check('next scan changes nothing', [$s['new'], $s['changed'], $s['gone'], $s['ignored']], [0, 0, 0, []]);
check('lookup by id: only its own row', array_column(fs_ck_rows_for_folder($db, 'id:xxACwcKw', []), 'folder_name'), [$B]);

echo "— old column (the ALTER failed)\n";
$db = make_db('NOCASE');
$ENTRIES = [$all[0]];
ck_scan($db, 't');
$ENTRIES = $all; $logged();
$s = ck_scan($db, 't');
$l = $logged();
check('the others are saved', $names($db), [$A, $C]);
check('the refused folder is in ignored', [count($s['ignored']), strpos($s['ignored'][0] ?? '', $B)], [1, 0]);
check('and in the log, with the other id', [strpos($l, $B) !== false, strpos($l, 'id:xxACwCKw') !== false], [true, true]);
check('lookup by id never returns the other folder', fs_ck_rows_for_folder($db, 'id:xxACwcKw', [$B]), []);
check('its own id still works', array_column(fs_ck_rows_for_folder($db, 'id:xxACwCKw', []), 'folder_name'), [$A]);
check('by name still works', array_column(fs_ck_rows_for_folder($db, '', [strtolower($C)]), 'folder_name'), [$C]);

echo "— row added meanwhile by another scan\n";
$db = make_db('BINARY');
$ENTRIES = [$all[0]];
ck_scan($db, 't');
$db->exec("CREATE TRIGGER other_scan BEFORE INSERT ON ck_folders WHEN NEW.first_seen_at <> 'x' AND NEW.dropbox_id = 'id:xxZZ'
           BEGIN INSERT INTO ck_folders (dropbox_id, folder_name, first_seen_at) VALUES (NEW.dropbox_id, NEW.folder_name, 'x'); END");
$ENTRIES = $all; $logged();
$s = ck_scan($db, 't');
check('not reported', [$s['new'], $s['ignored'], $logged(), count($names($db))], [1, [], '', 3]);

@unlink($log);
echo $bad ? "\n$bad FAILED\n" : "\nall ok\n";
exit($bad ? 1 : 0);

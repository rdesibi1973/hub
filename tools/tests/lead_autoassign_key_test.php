<?php
/**
 * Incoming auto-assign: evaluations tied to the lead key, not to lead_staging.id (16 Dec 2026).
 * The real service file on an in-memory SQLite (its ids come back after a delete, as on the server), with the few MySQL
 * functions it uses; creating a request and sending a mail are stubs.
 * Run: php -d extension_dir=C:/Utility/PHP/ext -d extension=mbstring -d extension=pdo_sqlite tools/tests/lead_autoassign_key_test.php
 * Optional argument: another copy of lead_autoassign_service.php to test.
 */
error_reporting(E_ALL);
date_default_timezone_set('Africa/Dar_es_Salaam');
$root = __DIR__ . '/../../modules/leads/';

// ── Stubs of booking_service.php and what it loads ──
$MAILS = []; $CREATED = []; $MAIL_OK = true;
function bs_customer_name_error(string $n): ?string { return null; }
function bs_fix_name_case(string $n): string { return $n; }
function bs_guess_surname_from_email(string $n, string $e): string { return ''; }
function bs_create_request(PDO $db, array $v, array $opt = []): array {
    global $CREATED;
    $CREATED[] = $v['customer_name'];
    return ['ok' => true, 'errors' => [], 'request_id' => 5000 + count($CREATED), 'folder_name' => 'x'];
}
function bs_send_mail(array $to, array $cc, string $subject, string $body, int $uid): array {
    global $MAILS, $MAIL_OK;
    if ($MAIL_OK) $MAILS[] = $subject . "\n" . $body;
    return ['success' => $MAIL_OK];
}
function timeline_log(int $id, string $type, string $title, array $o = []): ?int { return 1; }
function tl_cut(string $s, int $n): string { return mb_substr($s, 0, $n); }
function assign_schema(PDO $db, int $skip = 0): void {}
function assign_date_sql(string $a = ''): string { return "$a.date_received"; }

// ── MySQL → SQLite ──
class TestDb extends PDO {
    private function tr(string $q): string {
        if (preg_match('/^\s*CREATE TABLE/i', $q)) {
            $q = preg_replace('/\)\s*ENGINE=.*$/s', ')', $q);
            $q = preg_replace('/INT AUTO_INCREMENT PRIMARY KEY/', 'INTEGER PRIMARY KEY', $q);
            $q = preg_replace('/UNIQUE KEY \w+/', 'UNIQUE', $q);
            $q = preg_replace('/,\s*KEY \w+ \([^)]*\)/', '', $q);
            $q = preg_replace('/ENUM\([^)]*\)/', 'TEXT', $q);
            $q = str_replace('DEFAULT NOW()', "DEFAULT (datetime('now', '+3 hours'))", $q);
        }
        if (strpos($q, 'ON DUPLICATE KEY UPDATE') !== false) {
            $q = str_replace('ON DUPLICATE KEY UPDATE', 'ON CONFLICT(lead_key) DO UPDATE SET', $q);
            $q = preg_replace('/VALUES\((\w+)\)/', 'excluded.$1', $q);
        }
        return $q;
    }
    public function exec(string $q): int|false { return parent::exec($this->tr($q)); }
    public function prepare(string $q, array $o = []): PDOStatement|false { return parent::prepare($this->tr($q), $o); }
    public function query(string $q, ?int $m = null, mixed ...$a): PDOStatement|false { return parent::query($this->tr($q)); }
}
$db = new TestDb('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->sqliteCreateFunction('GET_LOCK', fn($n, $t) => 1);
$db->sqliteCreateFunction('RELEASE_LOCK', fn($n) => 1);
$db->sqliteCreateFunction('CONCAT', fn(...$a) => implode('', $a));
$db->sqliteCreateFunction('DATE_FORMAT', fn($d, $f) => date(strtr($f, ['%Y' => 'Y', '%m' => 'm', '%d' => 'd', '%H' => 'H', '%i' => 'i', '%s' => 's']), strtotime($d)));

$src = file_get_contents($argv[1] ?? $root . 'includes/lead_autoassign_service.php');
$src = str_replace("require_once __DIR__ . '/booking_service.php';", '', $src, $n);
if ($n !== 1) { echo "cannot load the service\n"; exit(1); }
eval('?>' . $src);

la_schema($db);
preg_match('/CREATE TABLE IF NOT EXISTS lead_staging \(.*?ENGINE=InnoDB DEFAULT CHARSET=utf8mb4/s', file_get_contents($root . 'hubspot_sync.php'), $m);
$db->exec($m[0]);
$db->exec("CREATE TABLE agents (id INTEGER PRIMARY KEY, name TEXT, active INT)");
$db->exec("INSERT INTO agents VALUES (1,'Nuru',1),(2,'Anderson',1),(3,'Asia',1),(4,'Agustin',1),(5,'Daniela',1),(6,'Paola',1)");
$db->exec("CREATE TABLE requests (id INTEGER PRIMARY KEY, agent_id INT, customer_name TEXT, email TEXT, channel TEXT, practice_code TEXT, status TEXT, date_received TEXT)");

// ── Helpers ──
$fail = 0;
function check(string $what, $got, $want): void {
    global $fail;
    $ok = $got === $want;
    if (!$ok) $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok ? '' : ' — got ' . json_encode($got) . ', want ' . json_encode($want)) . "\n";
}
function lead(string $name, ?string $key, int $minAgo = 10, string $text = 'Buongiorno, siamo due persone e vorremmo un preventivo per un viaggio in Tanzania, grazie'): int {
    global $db;
    $db->prepare("INSERT INTO lead_staging (hubspot_id, created_at, date_received, customer_name, email, source, initial_request) VALUES (?,?,?,?,?,'Email',?)")
       ->execute([$key, date('Y-m-d H:i:s', time() - $minAgo * 60), date('Y-m-d'), $name, strtolower(strtr($name, ' ', '.')) . '@gmail.com', $text]);
    return (int)$db->lastInsertId();
}
function drop(int $id): void { global $db; $db->exec("DELETE FROM lead_staging WHERE id = $id"); }
function rows(string $where = '1=1'): array { global $db; return $db->query("SELECT * FROM lead_autoassign WHERE $where ORDER BY id")->fetchAll(PDO::FETCH_ASSOC); }
function run(bool $dry = false): array {
    global $db;
    $r = la_run($db, $dry ? ['dry_run' => true] : ['force' => true, 'sync' => false]);
    if (!$r['ok']) echo '     run: ' . $r['msg'] . "\n";
    return array_column($r['results'], 'customer_name');
}
const SPAM = 'We offer SEO and backlinks for your website, best regards';

// ── Shadow ──
$a = lead('Anna Verdi', 'm_aaa');
check('shadow: new lead evaluated', run(), ['Anna Verdi']);
check('shadow: not evaluated twice', run(), []);
la_record_outcome($db, $a, 'approved', 1, 100);
drop($a);
$oldRow = rows("lead_key = 'm_aaa'");

$b = lead('Bruno Neri', 'm_bbb');
check('1. the id came back (test set-up)', $b, $a);
check('6. status: no old proposal on the reused id', la_status($db)['proposals'], []);
check('1. reused id: the new lead is evaluated', run(), ['Bruno Neri']);
check('1. both evaluations kept', array_column(rows(), 'lead_key'), ['m_aaa', 'm_bbb']);
check('6. status: its own proposal now', la_status($db)['proposals'][$b]['decision'] ?? null, 'assign');

$s = lead('Spam Shadow', 'm_spam', 10, SPAM);
run();
check('3. shadow hold (test set-up)', rows("lead_key = 'm_spam'")[0]['decision'] ?? null, 'hold');
$n = count($MAILS);
$old = lead('Vecchia Ombra', 'm_old', 60 * 24);
run();
check('shadow: never a "ferme" section', (bool)preg_grep('/FERME/', $MAILS), false);

// 7. a person dismisses a lead that has the id of an old, never-closed evaluation
drop($old);
$x = lead('Nuovo Cliente', 'm_new');
check('7. the id came back (test set-up)', $x, $old);
la_record_outcome($db, $x, 'dismissed');
check('7. outcome not written on the old lead', array_column(rows("lead_key = 'm_old'"), 'outcome'), [null]);
run();
la_record_outcome($db, $x, 'dismissed');
check('7. outcome on its own row', rows("lead_key = 'm_new'")[0]['outcome'] ?? null, 'dismissed');
check('7. first lead\'s row unchanged', rows("lead_key = 'm_aaa'"), $oldRow);
drop($x);

// ── Live ──
define('LEAD_AUTOASSIGN_LIVE', true);
$MAILS = [];
$dump = function () use ($db) { return [$db->query("SELECT * FROM lead_staging")->fetchAll(), rows(), $db->query("SELECT COUNT(*) FROM lead_autoassign_run")->fetchColumn()]; };
$before = $dump();
check('9. dry run: the waiting shadow proposal only', run(true), ['Bruno Neri']);
check('9. dry run writes nothing, no mail', [$dump() === $before, count($MAILS), count($CREATED)], [true, 0, 0]);

check('2. shadow → live evaluated again; 3. shadow hold is not', run(), ['Bruno Neri']);
$r = rows("lead_key = 'm_bbb'");
check('2. one row, now live, with the request', [count($r), $r[0]['mode'], $r[0]['outcome'], (int)$r[0]['request_id']], [1, 'live', 'auto', 5001]);
check('2. assignment mailed', [count($MAILS), strpos($MAILS[0] ?? '', 'Bruno Neri') !== false, $r[0]['alerted_at'] !== null], [1, true, true]);
check('2. created once, out of Incoming', [$CREATED, run(), $CREATED], [['Bruno Neri'], [], ['Bruno Neri']]);

lead('Spam Live', 'm_spam2', 60 * 5, SPAM);
$n = count($MAILS);
check('4. live hold evaluated', run(), ['Spam Live']);
check('4. not evaluated nor mailed again', [run(), count($MAILS) - $n], [[], 1]);

// 5. no hubspot_id: same id, other arrival time
$p = lead('Senza Chiave', null, 30, SPAM);
run(); drop($p);
$q = lead('Altra Senza Chiave', null, 20, SPAM);
check('5. same id, two keys', [$p === $q, run(), count(rows("staging_id = $p AND lead_key LIKE 's{$p}_%'"))], [true, ['Altra Senza Chiave'], 2]);

// 8. left behind: a shadow proposal closed without removing the lead, so the job does not take it
$z = lead('Lead Fermo', 'm_stuck', 60 * 3);
$f = lead('Lead Recente', 'm_recent', 30);
$ins = $db->prepare("INSERT INTO lead_autoassign (staging_id, lead_key, evaluated_at, mode, decision, outcome) VALUES (?,?,?,'live','assign','auto')");
foreach ([[$z, 'm_stuck'], [$f, 'm_recent']] as $i) $ins->execute([$i[0], $i[1], date('Y-m-d H:i:s')]);
$db->exec("UPDATE lead_autoassign SET alerted_at = '2026-12-16 10:00:00'");
$n = count($MAILS);
$flag = function () use ($db, $z) { return $db->query("SELECT stuck_alerted_at FROM lead_staging WHERE id = $z")->fetchColumn() ?: null; };
run(true);
check('9. dry run: no mail, stuck_alerted_at empty', [count($MAILS) - $n, $flag()], [0, null]);
$MAIL_OK = false; run();
check('8. mail failed: to be sent again', $flag(), null);
$MAIL_OK = true; run();
$mail = end($MAILS);
check('8. one mail with the stuck lead only', [count($MAILS) - $n, strpos($mail, 'FERME IN INCOMING') !== false, strpos($mail, 'Lead Fermo') !== false,
      strpos($mail, 'Lead Recente'), strpos($mail, 'Spam')], [1, true, true, false, false]);
run();
check('8. not repeated', count($MAILS) - $n, 1);

echo $fail ? "\n$fail FAILED\n" : "\nall ok\n";
exit($fail ? 1 : 0);

<?php
/**
 * Agency type "elena" (-ELE, 4 Dec 2026) next to promoservice (-PS) and lamprati (-LAM): short names, commission split, folder
 * tags, Bill To lookup, upgrade of the agencies.type ENUM. Local checks, no MySQL: in-memory SQLite.
 *   C:/Utility/PHP/php.exe -d extension_dir=C:/Utility/PHP/ext -d extension=pdo_sqlite -d extension=mbstring tools/tests/agency_type_elena_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/** SQLite with the MySQL schema calls answered here: $enum = agencies.type on the server, $ddl = ALTERs received. */
class ShimPDO extends PDO {
    public string $enum = "enum('savannah','promoservice','lamprati')";
    public array $ddl = [];
    #[\ReturnTypeWillChange]
    public function exec($q) {
        if (preg_match('/^\s*CREATE TABLE/i', $q)) return 0;
        if (preg_match('/^\s*ALTER TABLE/i', $q)) {
            $this->ddl[] = $q;
            if (preg_match('/MODIFY COLUMN type (enum\([^)]*\))/i', $q, $m)) $this->enum = $m[1];
            return 0;
        }
        return parent::exec($q);
    }
    #[\ReturnTypeWillChange]
    public function query($q, $mode = null, ...$a) {
        if (strpos($q, 'COLUMN_TYPE') !== false) return parent::query('SELECT ' . $this->quote($this->enum));
        if (strpos($q, 'INFORMATION_SCHEMA') !== false) {
            $s = [];
            foreach (['agencies' => ['referrer_split_json'], 'agency_contacts' => ['referrer_split_json', 'referrer_from', 'referrer_note'],
                      'requests' => ['agency_contact_id', 'commission_split_json', 'commission_split_at', 'commission_split_by', 'commission_split_src']] as $t => $cs) {
                foreach ($cs as $c) $s[] = "SELECT '$t', '$c'";
            }
            return parent::query(implode(' UNION ALL ', $s));
        }
        return $mode === null ? parent::query($q) : parent::query($q, $mode, ...$a);
    }
}
$db = new ShimPDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("DROP TABLE IF EXISTS x");
foreach ([
    'agencies (id INTEGER PRIMARY KEY, nome TEXT, short_name TEXT, type TEXT, attiva INT, address TEXT, email TEXT, referrer_split_json TEXT)',
    'agents (id INTEGER PRIMARY KEY, name TEXT)',
    'agency_contacts (id INTEGER PRIMARY KEY, agency_id INT, name TEXT, email TEXT, is_primary INT, referrer_split_json TEXT, referrer_from TEXT, referrer_note TEXT)',
    'commercial_referrers (id INTEGER PRIMARY KEY, name TEXT, kind TEXT, default_rate REAL, on_penalties INT, period TEXT, agency_type TEXT, active INT, created_at TEXT)',
] as $t) $db->prepare('CREATE TABLE ' . $t)->execute();
// As on the server before this change: Elena without a type.
$db->exec("INSERT INTO commercial_referrers VALUES (1,'Promoservice','rep',5,0,'month','promoservice',1,NULL),
           (2,'Lamprati','rep',3,1,'semester','lamprati',1,NULL), (3,'Elena Perfetti','internal',5,1,'month',NULL,1,NULL)");
$db->exec("INSERT INTO agents VALUES (1, 'Roberto')");

// booking_service.php needs the server-only config: only its folder-name function is taken from it.
require __DIR__ . '/../../modules/leads/includes/agency_service.php';
require __DIR__ . '/../../modules/leads/includes/commission_service.php';
require __DIR__ . '/../../modules/leads/includes/folder_parser.php';
$src = str_replace("\r\n", "\n", file_get_contents(__DIR__ . '/../../modules/leads/includes/booking_service.php'));
foreach (['bs_camel_case', 'bs_request_folder_name'] as $fn) {
    if (!preg_match('/^function ' . $fn . '\(.*?^}/ms', $src, $m)) exit("$fn not found\n");
    eval($m[0]);
}

$fail = 0;
$t = function (string $what, $got, $want) use (&$fail) {
    $ok = $got === $want;
    if (!$ok) $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok ? '' : ' — got ' . var_export($got, true) . ', want ' . var_export($want, true)) . "\n";
};
$label = function (array $r) use ($db) { $x = comm_resolve($db, $r); return $x['label'] . ' / ' . $x['source'] . ' / ' . ($x['warning'] ?? '-'); };

// 1. create_agency
$in = ['nome' => 'ILV Travel', 'type' => 'elena', 'email' => 'info@example.it'];
$t('1 dry run short name', agency_create($db, $in, true)['agency']['short_name'], 'ILVTravel-ELE');
$t('1 dry run writes nothing', [(int)$db->query('SELECT COUNT(*) FROM agencies')->fetchColumn(), $db->ddl], [0, []]);
$r = agency_create($db, $in);
$t('1 created', [$r['ok'], $r['agency']['type'] ?? null], [true, 'elena']);
$t('1 ENUM upgraded once, old values kept', [count($db->ddl), $db->enum], [1, "enum('savannah','promoservice','lamprati','elena')"]);
$ilv = (int)$r['agency']['id'];

// 2. default split
$row = $db->query("SELECT * FROM agencies WHERE id = $ilv")->fetch(PDO::FETCH_ASSOC);
[$split, $srcName] = comm_agency_default($db, $row);
$t('2 default split', [comm_split_label($db, $split), $srcName, comm_agency_type_warning($db, $row, $split)], ['Elena Perfetti 5 %', 'type', null]);

// 3. request folder and split
$f = bs_request_folder_name($db, 'Simona4pax', 'agency', $ilv, 1);
$t('3 folder', $f, 'Simona4pax(ILVTravel-ELE-Roberto)');
$t('3 split', $label(['agency_id' => $ilv, 'practice_code' => $f]), 'Elena Perfetti 5 % / type / -');

// 4. type changes
$a = agency_create($db, ['nome' => 'Eko Spostamenti'])['agency'];
$t('4 savannah', $a['short_name'], 'EkoSpostamenti');
$t('4 → elena', agency_update($db, $a['id'], ['type' => 'elena'])['agency']['short_name'], 'EkoSpostamenti-ELE');
$t('4 → promoservice', agency_update($db, $a['id'], ['type' => 'promoservice'])['agency']['short_name'], 'EkoSpostamenti-PS');
$t('4 → lamprati', agency_update($db, $a['id'], ['type' => 'lamprati'])['agency']['short_name'], 'EkoSpostamenti-LAM');
$t('4 → savannah', agency_update($db, $a['id'], ['type' => 'savannah'])['agency']['short_name'], 'EkoSpostamenti');
$t('4 unknown type', agency_update($db, $a['id'], ['type' => 'x'])['error_code'], 'type');

// 5. folder tag only, Bill To
$t('5 tag split', $label(['agency_id' => null, 'practice_code' => 'X(ILVTravel-ELE-Roberto)']), 'Elena Perfetti 5 % / folder_tag / -');
$t('5 bill to', (int)(agency_by_folder_tag($db, 'ILVTravel-ELE-Roberto')['id'] ?? 0), $ilv);
$t('5 seller from the tag', preg_match("/\\['drct','sb','lam','ps','ele'/", file_get_contents(__DIR__ . '/../../modules/leads/includes/ck_lib.php')), 1);

// 6. -PS / -LAM as before
$ps  = agency_create($db, ['nome' => 'TVT', 'type' => 'promoservice'])['agency'];
$lam = agency_create($db, ['nome' => 'aurora viaggi', 'type' => 'lamprati'])['agency'];
$db->exec("INSERT INTO agencies VALUES (90,'Gate 65 srl','Gate65','promoservice',1,NULL,NULL,NULL), (91,'Euphemia','EuphemiaLabTravel-PS','promoservice',1,NULL,NULL,NULL),
           (92,'Go World','GoWorld','savannah',1,NULL,NULL,'[]'), (93,'Old Elena','OldElena','savannah',1,NULL,NULL,'[{\"referrer_id\":3,\"rate\":5}]')");
$db->exec("INSERT INTO agency_contacts VALUES (1,91,'New consultant','c@example.it',0,'[{\"referrer_id\":1,\"rate\":2.5},{\"referrer_id\":3,\"rate\":2.5}]',NULL,NULL)");
$t('6 short names', [$ps['short_name'], $lam['short_name']], ['Tvt-PS', 'AuroraViaggi-LAM']);
$t('6 all-capitals name', agency_short_name('MRH GROUP SRL', '', 'savannah'), 'MrhGroupSrl');
$t('6 suffix added when stored without', bs_request_folder_name($db, 'Rossi', 'agency', 90, 1), 'Rossi(Gate65-PS-Roberto)');
$t('6 savannah folder', bs_request_folder_name($db, 'Rossi', 'agency', 92, 1), 'Rossi(GoWorld-Roberto)');
$t('6 PS split', $label(['agency_id' => 90, 'practice_code' => 'Rossi(Gate65-PS-Roberto)']), 'Promoservice 5 % / type / -');
$t('6 LAM split', $label(['agency_id' => $lam['id'], 'practice_code' => 'R(AuroraViaggi-LAM-Daniela)']), 'Lamprati 3 % / type / -');
$t('6 LAM tag, no agency', $label(['agency_id' => null, 'practice_code' => 'DanieleSandri(Daniela-LAM)']), 'Lamprati 3 % / folder_tag / -');
$t('6 LabTravel 2.5 + 2.5 on -PS, no warning', $label(['agency_id' => 91, 'agency_contact_id' => 1, 'practice_code' => 'B(EuphemiaLabTravel-PS-Roberto)']),
   'Promoservice 2.5 % + Elena Perfetti 2.5 % / contact / -');
$t('6 savannah none', $label(['agency_id' => 92, 'practice_code' => 'R(GoWorld-Roberto)']), 'no commission / agency / -');
$t('6 direct', $label(['agency_id' => null, 'practice_code' => 'R(Roberto-Drct)']), 'no commission / none / -');
$t('6 names with ele / ps inside are no tag', [comm_tag_type('Elena-Roberto'), comm_tag_type('Viaggi-Eleonora'), comm_tag_type('A-Psi')], ['', '', '']);
$t('6 bill to', array_map(function ($x) use ($db) { return (int)(agency_by_folder_tag($db, $x)['id'] ?? 0); },
    ['Gate65-PS-Roberto', 'Gate65-Roberto', 'EuphemiaLabTravel-PS-Roberto', 'GoWorld-Roberto', 'Nobody-PS-Roberto', 'Drct', 'Roberto-Drct']), [90, 90, 91, 92, 0, 0, 0]);
$t('6 savannah agency with Elena as default: type warning', strpos((string)comm_agency_type_warning($db, ['type' => 'savannah'], [['referrer_id' => 3, 'rate' => 5.0]]), 'no -ELE suffix') !== false, true);

echo $fail ? "$fail FAILED\n" : "all ok\n";
exit($fail ? 1 : 0);

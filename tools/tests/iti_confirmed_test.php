<?php
/**
 * Versions of an itinerary program: number + programme (iti_confirmed_service.php).
 * No server: php tools/tests/iti_confirmed_test.php   (exit code 1 on a failure)
 * The database part needs SQLite: php -d extension_dir=C:/Utility/PHP/ext -d extension=pdo_sqlite tools/tests/iti_confirmed_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../modules/iti/includes/iti_confirmed_service.php';

$fail = 0;
$t = function (string $name, bool $ok) use (&$fail) { echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) $fail++; };
$ref  = function (string $r): ?string { return iti_conf_key(['ref_number' => $r]); };
$calc = function (string $c): ?string { return iti_conf_key(['source_calc_path' => '/2026/X/' . $c, 'ref_number' => '09_Other(A-B)_Zzz']); };

// Keys
$t('ref DumaShortSafari',     $ref('01_Sposi2paxGiu27(Oniva-Roberto)_DumaShortSafari') === '01|dumashort');
$t('Calc DumaShort',          $calc('01_AntoninoIndelicato(Oniva-Roberto)_DumaShort_Calc.xlsx') === '01|dumashort');
$t('ref Pumba',               $ref('1_Sposi(Oniva-Roberto)_PumbaSafari') === '01|pumba');
$t('Word name ≠ Calc name',   $ref('03_Silvia(Alhambra-PS-Roberto)_SimbaSafari_Zanzibar') === '03|beachsimba' && $calc('03_Mauro(Alhambra-PS-Roberto)_BeachSimba_Calc.xlsx') === '03|beachsimba');
$t('migration winter',        $ref('01_X(A-B)_SafariGrandeMigrazione') === $calc('01_X(A-B)_MigrazioneInverno_Calc.xlsx'));
$t('migration summer apart',  $ref('01_X(A-B)_SafariGrandeMigrazioneEstate') === '01|migrazioneestate');
$t('Classic',                 $ref('01_X(A-B)_ClassicDumaSafari') === $calc('01_X(A-B)_DumaClassic_Calc.xlsx'));
$t('trek days apart',         $calc('01_X(A-B)_Machame7gg_Calc.xlsx') !== $calc('01_X(A-B)_Machame6gg_Calc.xlsx'));
$t('GRP suffix',              $ref('01_X(A-B)_SimbaSafariGruppo') === $calc('01_X(A-B)_SimbaGRP_Calc.xlsx'));
$t('GRUPPI-Giove(Roberto)',   $calc('01_X(A-B)_GRUPPI-Giove(Roberto)_Calc.xlsx') === '01|gruppigiove' && $ref('01_X(A-B)_GRUPPI-GIOVE') === '01|gruppigiove');
$t('ref = folder only',       $ref('01_MarcoCiaolo(OceanoPoint-Roberto)') === '01|');
$t('Calc without programme',  iti_conf_key(['source_calc_path' => '01_X(A-B)_Calc.xlsx']) === '01|');
$t('two brackets, folder',    $ref('01_Rossi(2pax)(A-B)') === '01|');
$t('confirmed folder tags',   $ref('01_06_15MAR_LauraB(Roberto-Drct)_START15MAR_END22MAR2027_DEPOSIT') === '01|');
$t('tags + programme',        $calc('01_06_15MAR_LauraB(Roberto-Drct)_START15MAR_MID18MAR_END22MAR2027_BALANCE-CASH_CK_Duma_Calc.xlsx') === '01|duma');
$t('no brackets',             $ref('02_Rossi_KibokoSafari') === '02|kiboko');
$t('no number',               $ref('Rossi(A-B)_Kiboko') === null);
$w = iti_conf_programme_words();
$t('word map stable',         $w && !array_filter($w, function ($v) use ($w) { return isset($w[$v]); }));
// Word and Calc of every Copy Programs template = one key; two templates never share a key (private / GRP Simba: by rule).
$keys = []; $bad = [];
foreach (require __DIR__ . '/../../modules/leads/includes/std_programs.php' as $g) foreach ($g as $label => $files) {
    $k = [];
    foreach ($files as $f) $k[preg_match('/xlsx$/i', $f['dst']) ? $calc('01_X(A-B)_' . $f['dst']) : $ref('01_X(A-B)_' . preg_replace('/\.docx?$/i', '', $f['dst']))] = 1;
    if (count($k) !== 1) $bad[] = $label;
    $keys[key($k)][] = $label;
}
$dup = array_values(array_filter($keys, function ($l) { return count($l) > 1; }));
$t('templates: one key each ' . implode(',', $bad), !$bad);
$t('templates: keys apart ' . json_encode($dup), $dup === [['Simba', 'Simba-GRP']]);

// Plan
$row = function (int $id, string $ref, ?string $calc = null, ?int $by = null, string $status = 'draft') {
    return ['id' => $id, 'program_type' => 'personal', 'ref_number' => $ref, 'source_calc_path' => $calc, 'superseded_by' => $by, 'status' => $status];
};
$two = [$row(410, '01_Sposi(Oniva-R)_PumbaSafari'), $row(409, '01_Sposi(Oniva-R)_DumaShortSafari', null, 410)];
$t('#3524 restored',          iti_conf_plan($two) === ['restore' => [409 => 410], 'groups' => []]);
$p = iti_conf_plan([$row(1, '01_Old(A-B)_SimbaSafari'), $row(2, '01_New(A-B)_SimbaSafari', '/001_Safari/x/01_New(A-B)_Simba_Calc.xlsx'), $row(3, '01_New(A-B)_SimbaSafari')]);
$t('copy + final → final',    count($p['groups']) === 1 && $p['groups'][0]['keep'] === 2 && $p['groups'][0]['old'] === [3, 1]);
$p = iti_conf_plan([$row(1, '01_A(A-B)_Duma', 'x/01_A(A-B)_Duma_Calc.xlsx', null, 'confirmed'), $row(2, '01_B(A-B)_Duma', 'y/01_A(A-B)_Duma_Calc.xlsx')]);
$t('regenerated takes mark',  $p['groups'][0]['keep'] === 2 && $p['groups'][0]['move'] === true);
$p = iti_conf_plan([$row(1, '01_A(A-B)_Duma', null, null, 'confirmed'), $row(2, '01_A(A-B)_Duma')]);
$t('confirmed stays',         $p['groups'][0]['keep'] === 1 && !$p['groups'][0]['move']);
$p = iti_conf_plan([$row(1, '01_A(A-B)'), $row(2, '01_A(A-B)_Duma')]);
$t('no programme, one known', $p['groups'][0]['keep'] === 2 && $p['groups'][0]['old'] === [1]);
$p = iti_conf_plan([$row(1, '01_A(A-B)'), $row(2, '01_A(A-B)_Duma'), $row(3, '01_A(A-B)_Pumba')]);
$t('no programme, two known', $p === ['restore' => [], 'groups' => []]);
$p = iti_conf_plan([$row(1, '01_A(A-B)_Duma', null, 3), $row(2, '01_A(A-B)_Duma', null, 3), $row(3, '01_A(A-B)_Pumba')]);
$t('restored, then grouped',  array_keys($p['restore']) === [2, 1] && $p['groups'][0]['keep'] === 2 && $p['groups'][0]['old'] === [1]);
$p = iti_conf_plan([$row(1, '01_A(A-B)_Duma', null, 99), $row(2, '01_A(A-B)_Pumba', null, 3, 'cancelled'), $row(3, '01_A(A-B)_Simba')]);
$t('unknown / cancelled kept', $p === ['restore' => [], 'groups' => []]);

// A confirmed proposal without a Calc and the final from the booking's Calc (17 Dec 2026, #3618: #554 / #603)
$fin  = function (int $id, string $calc, ?int $by = null, string $status = 'draft') use ($row) {
    return ['stage' => 'final'] + $row($id, '03_C(A-B)_Pumba', $calc, $by, $status);
};
$b = '/001_Safari/01_28JAN_C(A-B)_START28JAN_END01FEB2027_BALANCE/';
$prop = $row(554, '03_Perotti2paxJan27(A-B)_Pumba', null, null, 'confirmed');
$p = iti_conf_plan([$fin(603, $b . '03_C(A-B)_Pumba_Calc.xlsx'), $prop]);
$t('booking final takes mark', count($p['groups']) === 1 && $p['groups'][0]['keep'] === 603 && $p['groups'][0]['old'] === [554] && $p['groups'][0]['move'] === true);
$p = iti_conf_plan([$fin(605, $b . '03_C(A-B)_Pumba_Calc.xlsx'), $fin(603, $b . '03_C(A-B)_Pumba_Calc.xlsx'), $prop]);
$t('… the newest one',        $p['groups'][0]['keep'] === 605 && $p['groups'][0]['old'] === [603, 554]);
$p = iti_conf_plan([$fin(603, '/2026/C(A-B)/03_C(A-B)_Pumba_Calc.xlsx'), $prop]);
$t('quote final: proposal stays', $p['groups'][0]['keep'] === 554 && $p['groups'][0]['move'] === false);
$p = iti_conf_plan([$fin(603, $b . '03_C(A-B)_Pumba_Calc_FIXED.xlsx'), $fin(600, '/2026/C(A-B)/03_C(A-B)_Pumba_Calc.xlsx', null, 'confirmed')]);
$t('confirmed with own Calc stays', $p['groups'][0]['keep'] === 600 && $p['groups'][0]['move'] === false);
$p = iti_conf_plan([$fin(603, $b . '03_C(A-B)_Pumba_Calc.xlsx'), $fin(600, '/2026/C(A-B)/03_C(A-B)_Pumba_Calc.xlsx', null, 'confirmed')]);
$t('… its regeneration takes it', $p['groups'][0]['keep'] === 603 && $p['groups'][0]['move'] === true);
$alt = $row(554, '03_C(A-B)_DumaShort', null, null, 'confirmed');
$t('other programme: both active', iti_conf_plan([$fin(603, $b . '03_C(A-B)_Pumba_Calc.xlsx'), $alt], true) === ['restore' => [], 'groups' => []]);
$bad = [$fin(603, $b . '03_C(A-B)_Pumba_Calc.xlsx', 554), $prop];
$t('hidden final: not by itself', iti_conf_plan($bad) === ['restore' => [], 'groups' => []]);
$p = iti_conf_plan($bad, true);
$t('hidden final: repair',    $p['restore'] === [603 => 554] && $p['groups'][0]['keep'] === 603 && $p['groups'][0]['move'] === true);
$t('quote final: no repair',  iti_conf_plan([$fin(603, '/2026/C(A-B)/03_C(A-B)_Pumba_Calc.xlsx', 554), $prop], true) === ['restore' => [], 'groups' => []]);

// Database part
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "SKIP database part (no pdo_sqlite)\n"; exit($fail ? 1 : 0); }
$GLOBALS['tl'] = [];
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->sqliteCreateFunction('IF', function ($c, $a, $b) { return $c ? $a : $b; }, 3);
$db->exec("CREATE TABLE iti_programs (id INTEGER PRIMARY KEY, lead_request_id INT, program_type TEXT DEFAULT 'personal', title_en TEXT, ref_number TEXT,
           source_calc_path TEXT, superseded_by INT, superseded_at TEXT, status TEXT DEFAULT 'draft', is_published INT DEFAULT 0, stage TEXT DEFAULT 'proposal')");
$add = function (int $id, int $rid, string $ref, ?string $calc = null, ?int $by = null) use ($db) {
    $db->prepare('INSERT INTO iti_programs (id, lead_request_id, ref_number, source_calc_path, superseded_by, stage) VALUES (?,?,?,?,?,?)')
       ->execute([$id, $rid, $ref, $calc, $by, $calc ? 'final' : 'proposal']);
};
$by  = function (int $id) use ($db) { return $db->query('SELECT superseded_by FROM iti_programs WHERE id = ' . $id)->fetchColumn(); };
$err = function (callable $f): string { try { $f(); } catch (InvalidArgumentException $e) { return $e->getMessage(); } return ''; };

$add(409, 3524, '01_Sposi2paxGiu27(Oniva-Roberto)_DumaShortSafari', null, 410);
$add(410, 3524, '01_Sposi2paxGiu27(Oniva-Roberto)_PumbaSafari');
$a = iti_conf_auto($db, 3524);
$t('booking: not guessed',    $a['result'] === 'ambiguous' && $a['candidates'] === [410, 409]);
$t('409 active again',        $by(409) === null);
$a = iti_conf_auto($db, 3524, 409);
$t('booking with 409',        $a['result'] === 'chosen' && iti_conf_get($db, 3524)['id'] === 409 && $by(410) === null);

$add(1, 7, '01_A(A-B)_SimbaSafari');
$add(2, 7, '01_A(A-B)_SimbaSafari', 'x/01_A(A-B)_Simba_Calc.xlsx');
$t('one active Simba',        iti_conf_heal_superseded($db, 7) === [1] && iti_conf_heal_superseded($db, 7) === []);
$t('set: text + restore',     strpos($err(function () use ($db) { iti_conf_set($db, 7, 1); }), 'was marked as an older version of #2') !== false);
$t('restore refused',         strpos($err(function () use ($db) { iti_conf_restore($db, 7, 1); }), 'it stays an older version') !== false && (int)$by(1) === 2);
$db->exec("UPDATE iti_programs SET status = 'cancelled' WHERE id = 2");
$r = iti_conf_restore($db, 7, 1, 'agent', false);
$t('restore dry run',         !$r['changed'] && $r['was_superseded_by'] === 2 && (int)$by(1) === 2);
$t('restore',                 iti_conf_restore($db, 7, 1)['changed'] && $by(1) === null);
$t('restore again: nothing',  iti_conf_restore($db, 7, 1)['was_superseded_by'] === null);
$add(11, 8, '01_A(A-B)_Duma', 'x/01_A(A-B)_Duma_Calc.xlsx', 12);
$add(12, 8, '01_A(A-B)_Duma', 'y/01_A(A-B)_Duma_Calc.xlsx');
$t('set: same Calc text',     strpos($err(function () use ($db) { iti_conf_set($db, 8, 11); }), 'regenerated from the same Calc') !== false);
// Repair of #3618 (603 saved as an older version of the confirmed proposal 554), and a new final
$st8 = function (int $id) use ($db) { return $db->query('SELECT status FROM iti_programs WHERE id = ' . $id)->fetchColumn(); };
$add(554, 3618, '03_Perotti2paxJan27(A-B)_Pumba');
$add(603, 3618, '03_C(A-B)_Pumba', $b . '03_C(A-B)_Pumba_Calc.xlsx', 554);
$db->exec("UPDATE iti_programs SET status = 'confirmed', is_published = 1 WHERE id = 554");
$t('set dry run refuses too', strpos($err(function () use ($db) { iti_conf_set($db, 3618, 603, 'agent', false); }), 'older version of #554') !== false);
$t('read leaves it',          iti_conf_get($db, 3618)['id'] === 554 && (int)$by(603) === 554);
$r = iti_conf_repair($db);
$t('repair dry run',          count($r) === 1 && $r[0]['request_id'] === 3618 && $r[0]['restore'] === [603] && $r[0]['confirmed_now'] === 554
                              && $r[0]['confirmed_after'] === 603 && !$r[0]['done'] && (int)$by(603) === 554 && $st8(554) === 'confirmed');
$t('repair other request',    iti_conf_repair($db, 7, true) === []);
$r = iti_conf_repair($db, 0, true);
$t('repair',                  $r[0]['done'] && $by(603) === null && $st8(603) === 'confirmed' && (int)$by(554) === 603 && $st8(554) === 'sent');
$t('repair again: nothing',   iti_conf_repair($db, 0, true) === [] && iti_conf_heal_superseded($db, 3618) === [] && iti_conf_get($db, 3618)['id'] === 603);
$add(701, 9, '01_A(A-B)_Duma');
$db->exec("UPDATE iti_programs SET status = 'confirmed' WHERE id = 701");
$add(702, 9, '01_A(A-B)_Duma', $b . '01_A(A-B)_Duma_Calc.xlsx');
$t('new final: replaces 701', iti_conf_after_change($db, 702) === [701] && iti_conf_get($db, 9)['id'] === 702);
$add(703, 9, '02_A(A-B)_Duma');
$r = iti_conf_set($db, 9, 703, 'agent', false);
$t('set dry run',             $r['changed'] && $r['unmarked'] === [702] && $st8(702) === 'confirmed' && $st8(703) === 'draft');
exit($fail ? 1 : 0);

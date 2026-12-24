<?php
// php tools/tests/calc_details_test.php [copy of a Calc.xlsx] — fill_calc with only arrival / departure (calc_details_service.php)
// and the trekking nights of rule 4b (sc_trek_paid_rows()). No DB, no Dropbox: small Calcs made here.
require __DIR__ . '/../../modules/leads/includes/calc_details_service.php';

$fail = 0;
$t = function (string $name, bool $ok, $got = null) use (&$fail) {
    if (!$ok) $fail++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : '  got: ' . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$tmp = function () { $f = tempnam(sys_get_temp_dir(), 'cdt_'); register_shutdown_function(fn() => @unlink($f)); return $f; };
/** A small xlsx: [sheet => [ref => number | text | ['f' => formula, 'v' => saved value]]]. */
$xlsx = function (array $sheets) use ($tmp): string {
    $f = $tmp();
    $z = new ZipArchive(); $z->open($f, ZipArchive::OVERWRITE);
    $wb = $rel = ''; $i = 0;
    foreach ($sheets as $name => $cells) {
        $i++; $rows = [];
        foreach ($cells as $ref => $v) $rows[sc_ref_split($ref)[1]][$ref] = $v;
        ksort($rows); $x = '';
        foreach ($rows as $r => $cs) {
            ksort($cs); $x .= '<row r="' . $r . '">';
            foreach ($cs as $ref => $v) {
                if (is_array($v)) $x .= '<c r="' . $ref . '" s="3"><f>' . $v['f'] . '</f><v>' . $v['v'] . '</v></c>';
                elseif (is_string($v)) $x .= '<c r="' . $ref . '" s="3" t="inlineStr"><is><t>' . htmlspecialchars($v) . '</t></is></c>';
                else $x .= '<c r="' . $ref . '" s="3"><v>' . $v . '</v></c>';
            }
            $x .= '</row>';
        }
        $z->addFromString("xl/worksheets/sheet$i.xml", '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $x . '</sheetData></worksheet>');
        $wb .= '<sheet name="' . $name . '" sheetId="' . $i . '" r:id="rId' . $i . '"/>';
        $rel .= '<Relationship Id="rId' . $i . '" Target="worksheets/sheet' . $i . '.xml"/>';
    }
    $z->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $wb . '</sheets></workbook>');
    $z->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rel . '</Relationships>');
    $z->close();
    return $f;
};
/** Machame 6 days + a safari night: 7 Feb 2027 = 46425. */
$calc = function (array $over = []): array {
    $c = ['A16' => 'DATE', 'B16' => 'PARK/OVERNIGHT', 'B1' => 2, 'F9' => 3670, 'F10' => ['f' => 'F9*B1', 'v' => 7340], 'B7' => ['f' => 'H30+J30', 'v' => 6007], 'A30' => 'Totals',
          'A50' => 'ARRIVAL  DETAILS with flight number, airport, time and airline', 'A55' => 'DEPARTURE DETAILS with flight number', 'A56' => 'TBA'];
    $days = [['Kili-Arusha', null, 160, 'Arusha explorers in HB'], ['Kili1 Machame Camp', 3384, null, 'Machame Camp'], ['Kili2 Shira Cave Camp', null, null, 'Shira Cave Camp'],
             ['Kili3 Barranco Camp', null, null, 'Barranco Camp'], ['Kili4 Barafu Camp', null, null, 'Barafu Camp'], ['Kili5 Mweka Camp', null, null, 'Mweka Camp'],
             ['Kili6', null, 160, 'Arusha explorers in HB'], ['Tarangire-Karatu', null, 400, 'Marera FB'], ['Karatu-Arusha-JRO Kili', null, null, null]];
    foreach ($days as $i => [$b, $h, $j, $k]) {
        $r = 17 + $i;
        $c['A' . $r] = $i ? ['f' => 'A' . ($r - 1) . '+1', 'v' => 46425 + $i] : 46425;
        foreach (['B' => $b, 'H' => $h, 'J' => $j, 'K' => $k] as $col => $v) if ($v !== null) $c[$col . $r] = $v;
    }
    foreach ($over as $ref => $v) { if ($v === null) unset($c[$ref]); else $c[$ref] = $v; }
    return $c;
};
$noCost = function (string $f, ?string $sheet = null): string {
    foreach (sc_calc_rule_checks($f, ['hotel_cost' => 'error', 'sheet' => $sheet ?? '2PAX']) as $c) if (strpos($c['msg'], 'Hotel without accommodation cost') === 0) return $c['msg'];
    return '';
};
$throws = function (callable $fn): string { try { $fn(); } catch (Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); } return ''; };

// ── Rule 4b: nights of a climb ──
$t('climb paid in H: no missing cost on the camps', $noCost($xlsx(['2PAX' => $calc()])) === '', $noCost($xlsx(['2PAX' => $calc()])));
$m = $noCost($xlsx(['2PAX' => $calc(['H18' => null])]));
$t('climb with no H cost: the 5 camps are still an error', substr_count($m, 'Camp)') === 5, $m);
$m = $noCost($xlsx(['2PAX' => $calc(['J24' => null])]));
$t('safari night without J: error on that night only', strpos($m, 'J24, Marera') !== false && strpos($m, 'Camp') === false, $m);
$m = $noCost($xlsx(['2PAX' => $calc(['J23' => null])]));
$t('hotel on a climb row (Kili6 | Arusha Explorers) without J: error', strpos($m, 'J23, Arusha explorers') !== false && strpos($m, 'Camp') === false, $m);
$t('own arrangement still exempt', $noCost($xlsx(['2PAX' => $calc(['J24' => null, 'K24' => 'Own arrangement'])])) === '');
$t('"Booked By Customer" exempt too', $noCost($xlsx(['2PAX' => $calc(['J24' => null, 'K24' => 'Turaco Ngorongoro Valley - Booked By Customer'])])) === '');
$t('climb rows by label', array_keys(sc_trek_paid_rows(['B1' => 'Kili-Arusha', 'B2' => 'Meru1 Miriakamba Hut', 'H2' => '900', 'B3' => 'Meru 2', 'B4' => 'Arusha-JRO Kili', 'H4' => '50', 'B5' => 'Kili1'], [1, 2, 3, 4, 5])) === [2, 3]);

// ── Only arrival / departure ──
$t('details-only body', calc_details_only(['request_id' => 1, 'arrival' => 'x']) && calc_details_only(['request_id' => 1, 'file' => 'a', 'confirm' => true, 'pax_sheet' => '2PAX', 'departure' => 'x'])
   && !calc_details_only(['request_id' => 1]) && !calc_details_only(['request_id' => 1, 'arrival' => 'x', 'start_date' => '2027-02-07']) && !calc_details_only(['request_id' => 1, 'arrival' => 'x', 'room_type' => '1 DBL']));
$src = $xlsx(['2PAX' => $calc(), 'Notes' => ['A1' => 'keep me']]);
$dst = $tmp();
$arr = "ET 815 ADD-JRO 07FEB 10:45\r\nTesta & C. <2 pax>"; $dep = '=ET 814 JRO-ADD 16FEB 19:10';
$b = calc_details_build($src, $dst, ['arrival' => $arr, 'departure' => $dep]);
$t('two cells changed, A51 new and A56 replaced', array_column($b['changes'], 'cell') === ['A51', 'A56'] && $b['changes'][0]['from'] === null && $b['changes'][1]['from'] === 'TBA' && $b['verify']['passed'], $b);
$v = sc_xlsx_sheet($dst, '2PAX');
$t('texts as given (line break, & < >, a leading "=" stays text)', $v['v']['A51'] === "ET 815 ADD-JRO 07FEB 10:45\nTesta & C. <2 pax>" && $v['v']['A56'] === $dep && !isset($v['f']['A56']), [$v['v']['A51'], $v['v']['A56']]);
$t('price, costs, dates the same', $b['verify']['total_price'] === 7340.0 && $b['verify']['total_costs'] === 6007.0 && $b['verify']['start'] === '2027-02-07' && $b['verify']['end'] === '2027-02-15', $b['verify']);
$z = new ZipArchive(); $z->open($dst); $xml = $z->getFromName('xl/worksheets/sheet1.xml'); $z->close();
$t('style of the replaced cell kept', (bool)preg_match('/<c r="A56" s="3" t="inlineStr">/', $xml));
$t('other sheet untouched', sc_xlsx_cells($dst, 'Notes') === ['A1' => 'keep me']);
$b2 = calc_details_build($dst, $tmp(), ['arrival' => $arr, 'departure' => $dep]);
$t('same texts again: no change', $b2['changes'] === [] && $b2['verify']['passed'], $b2);
$b3 = calc_details_build($xlsx(['2PAX' => $calc(['J24' => null])]), $tmp(), ['arrival' => 'KL 569'], ['hotel_cost' => 'error']);
$t('rule error already in the Calc: warning, still passed', $b3['verify']['passed'] && strpos(implode(' ', $b3['warnings']), 'J24') !== false, $b3['warnings']);
$x = calc_details_verify($src, $xlsx(['2PAX' => $calc(['F9' => 9999, 'A51' => 'KL 569'])]), '2PAX', ['A51' => 'KL 569']);
$t('verify sees another cell changed', !$x['passed'], $x['checks']);

// ── Refusals ──
$two = $xlsx(['2PAX' => $calc(), '4PAX' => $calc()]);
$m = $throws(fn() => calc_details_build($two, $tmp(), ['arrival' => 'x']));
$t('two pax sheets → DomainException listing them', strpos($m, 'DomainException') === 0 && strpos($m, '2PAX, 4PAX') !== false, $m);
$b = calc_details_build($two, $dst, ['arrival' => 'x', 'pax_sheet' => '4pax']);
$t('pax_sheet chooses: only that sheet written', $b['sheet'] === '4PAX' && sc_cell(sc_xlsx_cells($dst, '4PAX'), 'A', 51) === 'x' && sc_cell(sc_xlsx_cells($dst, '2PAX'), 'A', 51) === '', $b);
$m = $throws(fn() => calc_details_build($xlsx(['RECAP' => $calc(), '2PAX' => $calc()]), $tmp(), ['arrival' => 'x']));
$t('group Calc without pax_sheet refused', strpos($m, 'DomainException: Group calc') === 0, $m);
$m = $throws(fn() => calc_details_build($xlsx(['2PAX' => $calc(['A55' => null])]), $tmp(), ['departure' => 'x']));
$t('title not found refused', strpos($m, 'DomainException: Title "DEPARTURE') === 0, $m);
$m = $throws(fn() => calc_details_build($xlsx(['2PAX' => $calc()]), $tmp(), ['arrival' => ' ']));
$t('empty text refused', strpos($m, 'InvalidArgumentException') === 0, $m);

// ── A real Calc (copy), if given ──
foreach (array_slice($argv, 1) as $real) {
    $names = sc_xlsx_sheets($real);
    foreach ($names as $n) echo '     ' . basename($real) . ' [' . trim($n) . '] missing cost: ' . ($noCost($real, $n) ?: 'none') . "\n";
    $pax = array_values(array_filter($names, fn($n) => stripos($n, 'PAX') !== false));
    if (!$pax) continue;
    $out = $tmp();
    $b = calc_details_build($real, $out, ['arrival' => 'TEST ARR', 'departure' => 'TEST DEP', 'pax_sheet' => trim($pax[0])]);
    $t(basename($real) . ' [' . trim($b['sheet']) . '] ' . implode(' ', array_column($b['changes'], 'cell')), $b['verify']['passed'] && count($b['changes']) === 2, $b);
    if (getenv('KEEP')) copy($out, getenv('KEEP') . '/out_' . basename($real));
}
echo $fail ? "\n$fail FAILED\n" : "\nall passed\n";
exit($fail ? 1 : 0);

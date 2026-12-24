<?php
/**
 * Route tab of the program editor (iti_route_rows()), on an invented program. No server (exit code 1 on a failure):
 *   C:/Utility/PHP/php.exe -d extension_dir=C:/Utility/PHP/ext -d extension=mbstring tools/tests/iti_route_recap_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
define('ITI_ROUTE_FIXTURE', 1);
require __DIR__ . '/iti_route_fixture.php';

$fail = 0;
$eq = function (string $name, $got, $want) use (&$fail) {
    $ok = $got === $want;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : '   got ' . json_encode($got, JSON_UNESCAPED_UNICODE) . ', want ' . json_encode($want, JSON_UNESCAPED_UNICODE)) . "\n";
    if (!$ok) $fail++;
};
$run = function (array $specs, ?string $start = '2027-08-03') use ($fake) { list($d, $b) = route_fixture($specs); return iti_route_rows($fake, $d, $b, $start); };

$r = $run($ROUTE_TRIP);
$eq('from', array_column($r, 'from'), ['Kilimanjaro International Airport', 'Arusha Demo Lodge', 'Karatu Demo Lodge', 'Mara Demo Camp', 'Mara Demo Camp', 'Seronera Demo Camp', 'Kiwengwa Demo Resort', '']);
$eq('driving', array_column($r, 'drive_min'), [60, 240, 420, 0, 180 + 60, 60, 0, 60]);
$eq('km of day 2', $r[1]['km'], 230);
$eq('transfer names', array_column($r[1]['moves'], 'text'), ['Arusha – Tarangire', 'Tarangire – Karatu']);
$eq('flight, before the transfer from the airport it lands at', $r[5]['moves'][0], ['type' => 'flight', 'own' => false, 'text' => 'Seronera Airstrip → Zanzibar DEMO 12, 11:30']);
$eq('pins', array_column($r, 'stop'), [1, 2, 3, 3, 4, 5, 6, 6]);
$eq('end', $r[7]['end'], 'Zanzibar Airport');
$eq('dates', [$r[0]['date'], $r[7]['date']], ['2027-08-03', '2027-08-10']);
$eq('warnings', array_column($r, 'warnings'), [[], [], ['Long drive: 7 h in one day.'], [],
    ['The transfer starts from Karatu, but the guests slept at Mara Demo Camp (Northern Serengeti).'], [], ['No lodge for this night.'], []]);

$x = $ROUTE_TRIP; $x[5][3] = ['Seronera Demo Camp – Seronera Airstrip'];
$eq('transfer to the airport: before the flight', array_column($run($x)[5]['moves'], 'type'), ['road', 'flight']);

$ok = $ROUTE_TRIP; $ok[4][3] = [117];
$eq('right transfer: no warning', $run($ok)[4]['warnings'], []);
$ok[4][3] = [];
$eq('no transfer between two areas', $run($ok)[4]['warnings'], ['No transfer from Northern Serengeti to Central Serengeti.']);
$ok[4][3] = ['Transfer to Seronera'];
$x = $run($ok)[4];
$eq('free text: shown, time not known', [$x['moves'][0]['text'], $x['drive_partial'], $x['warnings']], ['Transfer to Seronera', true, []]);
foreach ([['Karatu – Ngorongoro – Serengeti Settentrionale, circa 8 ore con fotosafari lungo il percorso', 480, 0], ['Tarangire – Karatu circa 1 ora e mezza', 90, 0],
          ['Karatu – cratere del Ngorongoro 1.5 ora di trasferimento.', 90, 0], ['Trasferimento su strada da Karatu a Arusha Town — circa 160 km, 2 h 30 min.', 150, 160],
          ['Trasferimento all’aeroporto di Zanzibar 1 ora e 15 circa.', 75, 0], ['Karatu - Manyara 30 min. di trasferimento.', 30, 0], ['Lodge – aéroport d\'Arusha, environ 2 heures 30 de route', 150, 0],
          ['Karatu – Arusha circa 3 ore, Arusha – Aeroporto del Kilimanjaro circa 1 ora.', 240, 0], ['Tarangire – Lago Manyara 1 ora e mezza circa, Manyara – Karatu 40 minuti circa', 130, 0],
          ['Serengeti – Ngorongoro – Arusha (circa 7-8 ore di trasferimento)', 480, 0], ['Namanga – Amboseli National Park, about 2–2.5 hours', 150, 0], ['Aeroporto – Lodge circa 45–50 minuti.', 50, 0],
          ['Arusha – Materuni (Moshi) e ritorno, circa 2 ore per tratta', 240, 0], ['Resort – aeroporto, circa 1 ora (pick-up in hotel alle 7:35)', 60, 0], ['Arusha – Karatu, circa 3 ore e 2 soste', 180, 0],
          ['Treno SGR Dar es Salaam – Morogoro, circa 1 ora e 30', 0, 0], ['hotel (14/02) e hotel – aeroporto (23/02)', 0, 0], ['Arusha – Karatu, ca. 1,5 Stunden', 90, 0], ['Mezz’ora di strada', 30, 0],
          ['Arusha – Karatu, aprox. 1 hora y media', 90, 0], ['Arusha – Lago Natron, diverse ore di trasferimento', 0, 0]] as $t) {
    $eq('time in “' . $t[0] . '”', iti_route_text_drive($t[0]), [$t[1], $t[2]]);
}
$ok[4][3] = ['Northern – Central Serengeti, circa 8 ore'];
$x = $run($ok)[4];
$eq('free text with a time: counted, long drive', [$x['drive_min'], $x['drive_partial'], $x['warnings']], [480, false, ['Long drive: 8 h in one day.']]);
$ok[4] = $ROUTE_TRIP[4]; $ok[4][3] = [117]; $ok[4][6] = ['start_lodge_id' => 2, 'start_lodge_name' => 'Karatu Demo Lodge'];
$eq('start written by hand', $run($ok)[4]['warnings'], ['The day starts from Karatu Demo Lodge, but the guests slept at Mara Demo Camp.']);

$x = $run([['Arrival', 17, 1, [1], [], []], ['Own', 0, 0, [], [], [], ['own_arrangement' => 1, 'own_arrangement_nights' => 3]], ['End', 0, 0, [], [], []]]);
$eq('own arrangement of 3 nights', [$x[1]['label'], $x[1]['overnight'], $x[1]['warnings'], $x[2]['date']], ['Day 2–4', 'Own arrangement', [], '2027-08-07']);
$eq('no end written', $x[2]['warnings'], ['End of the trip missing.']);
$eq('no date', array_column($run($ROUTE_TRIP, null), 'date'), array_fill(0, 8, null));
$eq('no days', $run([]), []);
echo $fail ? "$fail FAILED\n" : "All passed\n";
exit($fail ? 1 : 0);

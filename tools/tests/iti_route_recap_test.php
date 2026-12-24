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
$ok[4] = $ROUTE_TRIP[4]; $ok[4][3] = [117]; $ok[4][6] = ['start_lodge_id' => 2, 'start_lodge_name' => 'Karatu Demo Lodge'];
$eq('start written by hand', $run($ok)[4]['warnings'], ['The day starts from Karatu Demo Lodge, but the guests slept at Mara Demo Camp.']);

$x = $run([['Arrival', 17, 1, [1], [], []], ['Own', 0, 0, [], [], [], ['own_arrangement' => 1, 'own_arrangement_nights' => 3]], ['End', 0, 0, [], [], []]]);
$eq('own arrangement of 3 nights', [$x[1]['label'], $x[1]['overnight'], $x[1]['warnings'], $x[2]['date']], ['Day 2–4', 'Own arrangement', [], '2027-08-07']);
$eq('no end written', $x[2]['warnings'], ['End of the trip missing.']);
$eq('no date', array_column($run($ROUTE_TRIP, null), 'date'), array_fill(0, 8, null));
$eq('no days', $run([]), []);
echo $fail ? "$fail FAILED\n" : "All passed\n";
exit($fail ? 1 : 0);

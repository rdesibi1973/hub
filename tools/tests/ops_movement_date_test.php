<?php
/**
 * Date of a saved arrival / departure against the Calc flight text (ops_movements): a night-shift time
 * (00:00–06:00) must be on the flight date exactly, other times ± 1 day. Case GRP2212 (21 Dec 2026).
 * No DB, no server: php tools/tests/ops_movement_date_test.php   (exit code 1 on a failure)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../modules/operations/includes/ops_service.php';

$fail = 0;
$eq = function (string $name, $got, $want) use (&$fail) {
    $ok = $got === $want;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : '   got ' . json_encode($got) . ', want ' . json_encode($want)) . "\n";
    if (!$ok) $fail++;
};
$check = function (string $date, string $time, string $text, ?string $expected = null): array {
    return ops_move_date_check($date, $time, $text, ops_flight_facts($text), $expected);
};

$arr = "Fabrizio Florio 2 pax\n22DEC ET815 ADD-JRO 08:20-10:40\nFlavio Marioni 1 pax (extra notte 21/12 + Arusha NP 22/12)\n22DEC TK IST-JRO 00:15";
$dep = "Fabrizio Florio 2 pax\n28DEC ET855 JRO-ADD 01:55-04:40\nFlavio Marioni 1 pax: 29DEC TK JRO-IST 01:15";

// Lines of a time.
$eq('time line Marioni arrival', ops_time_dates($arr, '00:15'), [['date' => '22DEC', 'plus' => 0]]);
$eq('time line Florio arrival', ops_time_dates($arr, '10:40'), [['date' => '22DEC', 'plus' => 0]]);
$eq('time line Marioni departure', ops_time_dates($dep, '01:15'), [['date' => '29DEC', 'plus' => 0]]);
$eq('overnight leg lands next day', ops_time_dates("21DEC ET815 ADD-JRO 23:30-01:10", '01:10'), [['date' => '21DEC', 'plus' => 1]]);
$eq('GDS line', ops_time_dates("ET 815 Y 22DEC 2 ADDJRO HK2 0820 1040", '10:40'), [['date' => '22DEC', 'plus' => 0]]);
$eq('two flights on one line', ops_time_dates("22DEC ET815 10:40 / 28DEC ET855 01:55", '01:55'), [['date' => '28DEC', 'plus' => 0]]);
$eq('time not in text', ops_time_dates($arr, '03:00'), []);

// Row 1218: 21/12 00:15 vs Calc 22DEC 00:15 → date diff (was accepted as ± 1).
$eq('1218 night one day early', $check('2026-12-21', '00:15', $arr, '2026-12-21'), [false, '22DEC', true]);
$eq('Marioni arrival right', $check('2026-12-22', '00:15', $arr, '2026-12-21'), [true, '22DEC', true]);
// Day time keeps ± 1.
$eq('Florio arrival 22/12 10:40', $check('2026-12-22', '10:40', $arr)[0], true);
$eq('day time one day off still ok', $check('2026-12-21', '10:40', $arr)[0], true);
$eq('day time two days off', $check('2026-12-20', '10:40', $arr)[0], false);
// Departures.
$eq('1219 27/12 01:15 vs 29DEC', $check('2026-12-27', '01:15', $dep), [false, '29DEC', true]);
$eq('1219 28/12 01:15 (Florio date, Marioni time)', $check('2026-12-28', '01:15', $dep)[0], false);
$eq('Florio departure 28/12 01:55', $check('2026-12-28', '01:55', $dep)[0], true);
$eq('Marioni departure 29/12 01:15', $check('2026-12-29', '01:15', $dep)[0], true);
// Night time not written in the text: any Calc date, exactly.
$eq('night time not in text, on a Calc date', $check('2026-12-28', '02:00', $dep)[0], true);
$eq('night time not in text, day before', $check('2026-12-27', '02:00', $dep)[0], false);
// Overnight leg landing after midnight.
$eq('overnight leg on landing day', $check('2026-12-22', '01:10', "21DEC ET815 ADD-JRO 23:30-01:10")[0], true);
$eq('overnight leg on take-off day', $check('2026-12-21', '01:10', "21DEC ET815 ADD-JRO 23:30-01:10"), [false, '21DEC +1', true]);
// No date in the Calc text: folder START / END ± 1 as before.
$eq('no Calc date, night, folder date', $check('2026-12-22', '00:15', "TK IST-JRO 00:15", '2026-12-21'), [true, '2026-12-21', false]);
// Year rollover.
$eq('01JAN after 31/12', $check('2027-01-01', '01:30', "01JAN KQ 100 NBO-JRO 01:30")[0], true);

echo $fail ? "\n$fail FAILED\n" : "\nALL PASS\n";
exit($fail ? 1 : 0);

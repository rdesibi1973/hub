<?php
/**
 * Guests' international flights in a Calc text: AM / PM, full dates, several legs (iti_if_parse()), the same
 * times in the Operations checks, and the client name of a final program. Case request 2727 (23 Dec 2026).
 * No DB, no server: php tools/tests/iti_intl_flights_test.php   (exit code 1 on a failure)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!defined('DB_HOST')) { define('DB_HOST', ''); define('BASE_URL', ''); }   // iti_functions.php: no server config here
require_once __DIR__ . '/../../modules/iti/includes/iti_intl_flights.php';
require_once __DIR__ . '/../../modules/operations/includes/ops_service.php';
require_once __DIR__ . '/../../modules/iti/includes/iti_final.php';
require_once __DIR__ . '/../../modules/iti/includes/voucher_program.php';

$fail = 0;
$eq = function (string $name, $got, $want) use (&$fail) {
    $ok = $got === $want;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : '   got ' . json_encode($got) . ', want ' . json_encode($want)) . "\n";
    if (!$ok) $fail++;
};
/** [flight, take-off, landing, date, warning?] */
$p = function (string $text, string $kind, string $start = '2027-09-20'): array {
    $f = iti_if_parse($text, $kind, $start);
    return [$f['flight_no'], $f['dep_time'], $f['arr_time'], $f['date'], $f['warning'] !== null];
};

// Request 2727.
$arr = "19.09.2027 ET 737 MXP/ADD 11.40 PM - 07.20 AM\n20.09.2027 ET 815 ADD/JRO 08.20 AM -10.40 AM";
$dep = "25.09.2027 ET 814 JRO/ADD 07.10 PM -09.30 PM\n26.09.2027 ET 736 ADD/MXP 12.15 AM -05.50 AM";
$eq('2727 arrival', $p($arr, 'arrival'), ['ET 815', '08:20', '10:40', '2027-09-20', false]);
$eq('2727 departure', $p($dep, 'departure'), ['ET 814', '19:10', '21:30', '2027-09-25', false]);
$eq('2727 departure on one line', $p(str_replace("\n", ' ', $dep), 'departure'), ['ET 814', '19:10', '21:30', '2027-09-25', false]);
$eq('2727 arrival on one line', $p(str_replace("\n", ' / ', $arr), 'arrival'), ['ET 815', '08:20', '10:40', '2027-09-20', false]);
$eq('voucher pick-up from 19:10 (3 h + 60 min)', voucher_prog_time_minus(iti_if_parse($dep, 'departure')['dep_time'], VOUCHER_AIRPORT_BEFORE_MIN + 60), '15:10');

// AM / PM.
$eq('12.15 AM', $p('ET 736 ADD/MXP 12.15 AM -05.50 AM', 'departure'), ['ET 736', '00:15', '05:50', null, false]);
$eq('12:40 PM', $p('ET 815 ADD-JRO 12:40 PM', 'arrival'), ['ET 815', '', '12:40', null, false]);
$eq('7:10pm, P.M.', $p('ET 814 JRO-ADD 7:10pm-9.30 P.M.', 'departure'), ['ET 814', '19:10', '21:30', null, false]);
$eq('non-breaking space', $p("ET 814 JRO-ADD 07.10\xC2\xA0PM", 'departure'), ['ET 814', '19:10', '', null, false]);
$eq('19:10 PM stays', $p('ET 814 JRO-ADD 19:10 PM', 'departure'), ['ET 814', '19:10', '', null, false]);
$eq('marker on the second time only', $p('ET 814 JRO-ADD 7:10-9:30 PM', 'departure'), ['ET 814', '07:10', '21:30', null, true]);
$eq('marker on the first time only', $p('ET 814 JRO-ADD 7:10 PM - 9:30', 'departure'), ['ET 814', '19:10', '09:30', null, true]);
$eq('unmarked but clear (21:30)', $p('ET 814 JRO-ADD 7:10 PM - 21:30', 'departure'), ['ET 814', '19:10', '21:30', null, false]);
$eq('Calc warning', count(iti_if_calc_warnings($arr, 'ET 814 JRO-ADD 7:10-9:30 PM')), 1);
$eq('no Calc warning', iti_if_calc_warnings($arr, $dep), []);

// 24 hours, DDMON: as before.
$eq('arrival 24 h', $p('ET 867 ADD-JRO 21DEC 15:45-18:05', 'arrival', '2026-12-21'), ['ET 867', '15:45', '18:05', '2026-12-21', false]);
$eq('departure 24 h', $p('ET 814 JRO-ADD 26DEC 19:10', 'departure', '2026-12-21'), ['ET 814', '19:10', '', '2026-12-26', false]);
$eq('January after a December start', $p('ET 814 JRO-ADD 03JAN 19:10', 'departure', '2026-12-28')[3], '2027-01-03');
$eq('two legs, date after the route', $p('ET 814 JRO-ADD 26DEC 19:10 / ET 736 ADD-MXP 27DEC 00:15', 'departure', '2026-12-21'), ['ET 814', '19:10', '', '2026-12-26', false]);
$eq('two legs, date after the route, no time', $p('ET 814 JRO-ADD 26DEC / ET 736 ADD-MXP 27DEC', 'departure', '2026-12-21'), ['ET 814', '', '', '2026-12-26', false]);
$eq('not readable', iti_if_parse('to be advised', 'arrival')['parsed'], false);

// Dates.
$eq('DDMON before the flight, two legs', $p("26DEC ET 814 JRO-ADD 19:10\n27DEC ET 736 ADD-MXP 00:15", 'departure', '2026-12-21'), ['ET 814', '19:10', '', '2026-12-26', false]);
$eq('one time, next leg dated', $p("ET 814 JRO-ADD 07.10 PM\n20.09.2027 ET 736 ADD-MXP 12.15 AM", 'departure'), ['ET 814', '19:10', '', null, false]);
$eq('one time, next leg dated, same line', $p('19.09.2027 ET 814 JRO-ADD 19:10 20.09.2027 ET 736 ADD-MXP 00:15', 'departure'), ['ET 814', '19:10', '', '2027-09-19', false]);
$eq('date after the route, slashes', $p('ET 814 JRO-ADD 20/09/2027 19:10', 'departure'), ['ET 814', '19:10', '', '2027-09-20', false]);
$eq('label before the date', $p('Departure: 25.09.2027 ET 814 JRO/ADD 07.10 PM', 'departure')[3], '2027-09-25');
$eq('landing day written (587)', $p('20FEB TK1862 FCO-IST 11:15-15:55 / 21FEB TK570 IST-JRO 17:10-00:15 (arr. 22FEB, all 6 pax)', 'arrival', '2027-02-21'), ['TK 570', '17:10', '00:15', '2027-02-22', false]);
$eq('landing after midnight', $p('ET 815 ADD-JRO 21DEC 23:30-01:10', 'arrival', '2026-12-21')[3], '2026-12-22');
$eq('departure overnight keeps the take-off day', $p('KL 570 JRO-AMS 21DEC 21:10-07:30', 'departure', '2026-12-15')[3], '2026-12-21');
$eq('impossible date', $p('31.09.2027 ET 814 JRO-ADD 19:10', 'departure'), ['ET 814', '19:10', '', null, false]);

// Operations checks read the same times.
$eq('ops times 2727 departure', ops_flight_facts($dep)['times'], ['19:10', '21:30', '00:15', '05:50']);
$eq('ops times 2727 arrival', ops_flight_facts($arr)['times'], ['23:40', '07:20', '08:20', '10:40']);
$eq('ops date of a PM time', ops_time_dates('25SEP ET 814 JRO/ADD 07.10 PM -09.30 PM', '19:10'), [['date' => '25SEP', 'plus' => 0]]);
$eq('ops 19H10', ops_flight_facts('ET 814 JRO-ADD 19H10')['times'], ['19:10']);

// Client name in the title.
$g = function (string ...$names): array { return ['guests' => array_map(function ($n) { return ['name' => $n, 'tba' => $n === 'TBA']; }, $names)]; };
$eq('2727 title', iti_final_title('Simba Safari', iti_final_customer_name($g('ASYA DI MARTINO', 'MARTINA ELISEO'), 'MartinaEliseo')), 'Simba Safari – Martina Eliseo');
$eq('accents', iti_final_customer_name($g('Anna Rossi', "NICOLÒ D'ANGELO"), 'NicoloDAngelo'), "Nicolò D'Angelo");
$eq('no match: first guest', iti_final_customer_name($g('TBA', 'ASYA DI MARTINO', 'Luca Rossi'), 'MartinaEliseo'), 'Asya Di Martino');
$eq('mixed case kept', iti_final_customer_name($g('Luca De Sanctis'), 'x'), 'Luca De Sanctis');
$eq('no guests', iti_final_customer_name(['guests' => []], 'LucaDeSanctis'), 'Luca De Sanctis');

echo $fail ? "\n$fail FAILED\n" : "\nALL PASS\n";
exit($fail ? 1 : 0);

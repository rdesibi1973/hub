<?php
/**
 * Booking gate (handoff 12–13 Nov 2026; modules/leads/includes/booking_gate_service.php): the deterministic parts —
 * transitions, airports / route rule, rooms, Calc annotation rows, the evaluation against the handoff's acceptance
 * cases (Cavalli included) and the passport / DOB scrub. No Dropbox, no AI, no DB.
 *   C:/Utility/PHP/php.exe -d extension_dir=C:/Utility/PHP/ext -d extension=mbstring tools/tests/booking_gate_test.php [butiama.xls]
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../modules/leads/includes/booking_gate_service.php';

$fail = 0;
$t = function (string $name, bool $ok, $got = null) use (&$fail) {
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $got === null ? '' : '  got: ' . json_encode($got, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . "\n";
    if (!$ok) $fail++;
};
$issues = fn(array $res) => array_map(fn($f) => $f['issue'] . ($f['blocking'] ? '!' : ''), $res['findings']);

// ── Transitions ──
$p = '01_15JAN_ArturoCavalli(VolaEVa-Roberto)_START15JAN_END18JAN2027_';
$t('PROGRESS → DEPOSIT gated', bg_transition_gated($p . 'PROGRESS', $p . 'DEPOSIT'));
$t('PROGRESS → BALANCE-CASH gated', bg_transition_gated($p . 'PROGRESS', $p . 'BALANCE-CASH'));
$t('PROGRESS → PAID gated', bg_transition_gated($p . 'PROGRESS', $p . 'PAID'));
$t('DEPOSIT → BALANCE not gated', !bg_transition_gated($p . 'DEPOSIT', $p . 'BALANCE'));
$t('PROGRESS → CANCELLED not gated', !bg_transition_gated($p . 'PROGRESS', $p . 'CANCELLED'));
$t('PROGRESS → PROVISIONAL not gated', !bg_transition_gated($p . 'PROGRESS', $p . 'PROVISIONAL'));
// Only PROGRESS / PROVISIONAL sources (Roberto, 27 Nov 2026): no tag → DEPOSIT is free (accountant; GRP participants carry a tag now).
$t('PROVISIONAL → DEPOSIT gated, no tag → DEPOSIT free', bg_transition_gated($p . 'PROVISIONAL', $p . 'DEPOSIT') && !bg_transition_gated(rtrim($p, '_'), $p . 'DEPOSIT'));
$t('BALANCE → PAID, DEPOSIT_CK → BALANCE_CK not gated', !bg_transition_gated($p . 'BALANCE', $p . 'PAID') && !bg_transition_gated($p . 'DEPOSIT_CK', $p . 'BALANCE_CK'));
$t('enforced by default (no constant)', bg_enforce());
// Leaving PROVISIONAL (Roberto, 13 Nov 2026; Rivolta, request 3091)
$rv = '08_18AUG_AlessandroRivolta(Nuru-Drct)_START18AUG_END29AUG2027_';
$t('PROVISIONAL / CANCELLED are tags', bg_tag($rv . 'PROVISIONAL') === 'PROVISIONAL' && bg_tag($rv . 'CANCELLED') === 'CANCELLED' && bg_tag($rv . 'DEPOSIT_CANCELLED') === 'CANCELLED');
$t('toward PROGRESS always free (from PROVISIONAL, CANCELLED, DEPOSIT)', !bg_transition_gated($rv . 'PROVISIONAL', $rv . 'PROGRESS')
   && !bg_transition_gated($rv . 'CANCELLED', $rv . 'PROGRESS') && !bg_transition_gated($rv . 'DEPOSIT', $rv . 'PROGRESS'));
// CANCELLED → DEPOSIT: not a gated transition any more, refused by the cancelled-folder rule instead.
$t('CANCELLED → DEPOSIT refused by rule, CANCELLED → PROVISIONAL free', bg_cancelled_move_refused($rv . 'CANCELLED', $rv . 'DEPOSIT') && !bg_transition_gated($rv . 'CANCELLED', $rv . 'PROVISIONAL'));
$t('PROVISIONAL → DEPOSIT gated', bg_transition_gated($rv . 'PROVISIONAL', $rv . 'DEPOSIT'));
$t('PROVISIONAL → _CK added gated', bg_transition_gated($rv . 'PROVISIONAL', $rv . 'PROVISIONAL_CK'));
$t('PROVISIONAL → tag removed gated', bg_transition_gated($rv . 'PROVISIONAL', rtrim($rv, '_')));
$t('PROVISIONAL → CANCELLED free', !bg_transition_gated($rv . 'PROVISIONAL', $rv . 'CANCELLED'));
$t('PROVISIONAL rename keeping the tag free', !bg_transition_gated($rv . 'PROVISIONAL', str_replace('29AUG', '30AUG', $rv) . 'PROVISIONAL'));
$t('PROGRESS → CANCELLED free, PROGRESS → DEPOSIT still gated', !bg_transition_gated($p . 'PROGRESS', $p . 'CANCELLED') && bg_transition_gated($p . 'PROGRESS', $p . 'DEPOSIT'));
$t('Rivolta is a private folder (in scope)', !bg_is_group(['practice_code' => $rv . 'PROVISIONAL', 'group_folder' => '']));
// Groups only when named (Roberto, 13 Nov 2026): _PROVISIONAL alone is a private safari for the CK tracker and the group scan too.
$t('CK tracker: Rivolta _PROVISIONAL not a group', !ck_is_group_folder($rv . 'PROVISIONAL') && !ck_is_group_folder($rv . 'PROVISIONAL_CK'));
$t('CK tracker: GRP / Diamante / GRUPPO / group requests are groups', ck_is_group_folder('05_10MAY_GRP1005_PROVISIONAL') && ck_is_group_folder('x(Diamante-Roberto)')
   && ck_is_group_folder('05_GRUPPO Rossi_PROVISIONAL') && ck_is_group_folder('anything', true));
$t('follow-up group kind: _PROVISIONAL alone null, GRUPPO private', followup_group_kind($rv . 'PROVISIONAL') === null
   && followup_group_kind('05_GRUPPO Rossi_PROVISIONAL') === 'private' && followup_group_kind('GRP1005') === 'grp');
$t('group member not gated', bg_is_group(['group_folder' => 'GRP0101_x', 'practice_code' => 'a']) && bg_is_group(['practice_code' => '05_GRUPPO Diamante_PROGRESS'])
                             && !bg_is_group(['practice_code' => $p . 'PROGRESS']));

// ── Airports and the route rule ──
$t('airport codes', bg_airport_code('Arusha') === 'ARK' && bg_airport_code('ZNZ') === 'ZNZ' && bg_airport_code('Dar es Salaam (DAR)') === 'DAR'
                    && bg_airport_code('Zanzibar Abeid Amani Karume Intl') === 'ZNZ' && bg_airport_code('Karatu') === null
                    && bg_airport_code('Kilimanjaro International Airport') === 'JRO', [bg_airport_code('Dar es Salaam (DAR)')]);
$r = bg_calc_route('Karatu-Manyara-Arusha-ZNZ');
$t('Cavalli route: dest ZNZ, Arusha a possible origin', $r['dest'] === 'ZNZ' && in_array('ARK', $r['origins'], true), $r);
$r = bg_calc_route('Karatu-Manyara-Arusha-ZNZ', "Flight Arusha - Zanzibar 18JAN\nTK 1322 BLQIST");
$t('details fix the origin', $r['origin'] === 'ARK', $r);
$r = bg_calc_route('Kogatende - Arusha - Zanzibar');
$t('multi-leg: dest ZNZ', $r['dest'] === 'ZNZ' && $r['origins'] === ['KGT', 'ARK'], $r);

// ── Rooms / meals ──
$t('rooms parse', bg_rooms_parse('1 DBL + 2 TWN')['total'] === 3 && bg_rooms_parse('DBL')['types'] === ['dbl' => 1] && bg_rooms_parse('2 double, 1 single')['total'] === 3);
$t('rooms types', bg_rooms_same_types(['dbl' => 1], ['dbl_twn' => 1]) && !bg_rooms_same_types(['dbl' => 1], ['twn' => 1]));
$t('meal ranks', bg_calc_meal('Orangi -FB') === 3 && bg_meal_rank('Half Board') === 2 && bg_meal_rank('Bed & Breakfast') === 1);

// ── Scrub ──
$s = bg_scrub(['a' => 'Guest Mario Rossi passport no. YA1234567 DOB: 12/03/1980', 'b' => ['ref WB10062 PNR 27609551 YS113']]);
$t('passport and DOB removed, refs kept', strpos($s['a'], 'YA1234567') === false && strpos($s['a'], '1980') === false
                                         && $s['b'][0] === 'ref WB10062 PNR 27609551 YS113', $s);

// ── Calc annotation rows (Cavalli row 22) ──
$day = fn($row, $date, $label, $hotel, $extra = []) => $extra + ['row' => $row, 'date' => $date, 'date_derived' => false, 'label' => $label, 'flight_cost' => null,
        'park_fees_desc' => '', 'activity_desc' => '', 'hotel_text' => $hotel, 'invoice' => '', 'checked' => '', 'stay_cost' => null, 'act_cost' => null];
$calc = ['days' => [
    $day(17, '2027-01-15', 'Arusha', 'Arusha Explorers', ['activity_desc' => 'Transfer JRO-Arusha']),
    $day(18, '2027-01-16', 'Tarangire-Karatu', 'Marera -FB'),
    $day(19, '2027-01-17', 'Ngorongoro-Karatu', 'Marera -FB'),
    $day(20, '2027-01-18', 'Karatu-Manyara-Arusha-ZNZ', '', ['flight_cost' => 470.0]),
], 'skipped_rows' => [['row' => 22, 'text' => 'hotel "Flight link"', 'hotel' => 'Flight link', 'invoice' => 'Invoice$290', 'checked' => 'Glady', 'dated' => false, 'has_cost' => false]]];
$svcs = bc_services($calc);
$fl = array_values(array_filter($svcs, fn($s) => $s['type'] === 'flight'))[0];
$t('annotation attached to the row 20 flight, no extra service', count($svcs) === 4 && ($fl['annotations'][0]['row'] ?? 0) === 22
                                                                && $fl['calc_invoice'] === ['Invoice$290'] && $fl['calc_checked'] === ['Glady'], $svcs);

// ── Own arrangement nights are not a stay to book (Pemba own arrangement 23–30 Jun: no invoice) ──
$calcOA = ['days' => [
    $day(17, '2027-06-21', 'Arusha', 'Arusha Explorers'),
    $day(18, '2027-06-22', 'Arusha', 'Arusha Explorers'),
    $day(19, '2027-06-23', 'Pemba', 'Pemba own arrangement'),
    $day(20, '2027-06-24', 'Pemba', 'Pemba own arrangement'),
    $day(21, '2027-06-30', 'Departure', ''),
], 'skipped_rows' => []];
$staysOA = array_map(fn($s) => $s['name'], array_values(array_filter(bc_services($calcOA), fn($s) => $s['type'] === 'accommodation')));
$t('own arrangement nights are not a stay', $staysOA === ['Arusha Explorers'], $staysOA);
// "Booked By Customer" = own arrangement (request 3613, 24 Dec 2026); only for part of a group = still ours to check.
$bbDays = fn($h) => array_values(array_filter(bc_services(['days' => [$day(17, '2026-12-31', 'Serval - Karatu', $h), $day(18, '2027-01-01', 'Crater', $h),
    $day(19, '2027-01-02', 'Home', '')]]), fn($s) => $s['type'] === 'accommodation'));
foreach (['Turaco Ngorongoro Valley - Booked By Customer', 'Marera View Lodge-booked by customer', 'RIU Palace booked by agent',
          'Zanzibar - Zuri Zanzibar (hotel booked by agency)'] as $h) $t('not a stay to book: ' . $h, $bbDays($h) === [], $bbDays($h));
foreach (['Turaco Ngorongoro Valley', 'Serval booked by agent for La Sala', 'Zanzibar Pearl HB 2 pax, MyBlue booked by agent'] as $h)
    $t('still a stay: ' . $h, count($bbDays($h)) === 1, $bbDays($h));
$calc2 = $calc;
$calc2['skipped_rows'][0]['has_cost'] = true;
$t('a row with a cost is not an annotation', empty(array_values(array_filter(bc_services($calc2), fn($s) => $s['type'] === 'flight'))[0]['annotations']));

// Activities organised by the safari guide (Roberto, 14 Nov 2026; GranSafariLuglio2027): no booking expected
$calc3 = ['days' => [
    $day(30, '2027-07-01', 'Arusha', 'Arusha Explorers', ['activity_desc' => 'Town tour + Transfer to Lake Natron']),
    $day(31, '2027-07-02', 'Natron', 'Lake Natron Camp', ['activity_desc' => 'Napuro waterfalls + Lake Natron activities + Masai boma']),
    $day(32, '2027-07-03', 'Mto wa Mbu', 'Marera -FB', ['activity_desc' => 'Mto wa Mbu village walk + Visit Materuni waterfalls']),
    $day(33, '2027-07-04', 'Eyasi', 'Kisima Ngeda', ['activity_desc' => 'Lake Eyasi activities + Hadzabe & Datoga + Iraqw boma + Balloon safari']),
    $day(34, '2027-07-05', 'Arusha', 'Arusha Explorers', ['activity_desc' => 'Lake Duluti walk + Canoeing on Lake Duluti']),
    $day(35, '2027-07-06', 'Arusha', ''),
], 'skipped_rows' => []];
$acts3 = array_map(fn($s) => $s['type'] . ':' . $s['text'], array_values(array_filter(bc_services($calc3), fn($s) => in_array($s['type'], ['activity', 'transfer'], true))));
$t('guide activities skipped, transfers and balloon kept', $acts3 === ['transfer:Transfer to Lake Natron', 'activity:Balloon safari'], $acts3);
// "Napuru" spelling, paid on the spot (Roberto, 22 Dec 2026)
$calc3b = ['days' => [
    $day(30, '2027-10-23', 'Natron', 'Lake Natron Camp', ['activity_desc' => 'Napuru waterfalls']),
    $day(31, '2027-10-24', 'Arusha', ''),
], 'skipped_rows' => []];
$acts3b = array_values(array_filter(bc_services($calc3b), fn($s) => $s['type'] === 'activity'));
$t('Napuru waterfalls need no booking', $acts3b === [], $acts3b);
// "Humpers" = hampers (Gaveglio, 23 Dec 2026)
$t('hampers / Humpers need no booking', (bool)preg_match(BC_INTERNAL, 'Humpers') && (bool)preg_match(BC_INTERNAL, 'Christmas hampers') && !preg_match(BC_INTERNAL, 'Balloon safari'));
// Kilimanjaro / Meru camps and climb are not booked (Roberto, 22 Dec 2026); the hotel before and after is.
$calcTk = ['days' => [
    $day(17, '2027-02-07', 'Kili-Arusha', 'Arusha Explorers HB'),
    $day(18, '2027-02-08', 'Machame', 'Machame Camp', ['activity_desc' => 'Kili climbing']),
    $day(19, '2027-02-09', 'Shira', 'Shira Cave Camp'),
    $day(20, '2027-02-10', 'Barranco', 'Barranco Camp FB'),
    $day(21, '2027-02-11', 'Barafu', 'Barafu Camp'),
    $day(22, '2027-02-12', 'Mweka', 'Mweka Camp'),
    $day(23, '2027-02-13', 'Moshi', 'Kibo Palace Moshi-HB'),
    $day(24, '2027-02-14', 'Departure', ''),
], 'skipped_rows' => []];
$tk = array_map(fn($s) => $s['name'] ?? $s['text'], bc_services($calcTk));
$t('trekking camps and Kili climbing need no booking', $tk === ['Arusha Explorers HB', 'Kibo Palace Moshi-HB'], $tk);
$tkYes = array_filter(['Karanga Camp FB', 'Shira 2 Camp', 'Mandara Hut', 'Horombo Hut', 'Kibo Hut', 'Miriakamba Hut', 'Saddle Hut', 'Third Cave Camp'], fn($h) => !preg_match(BC_TREK_CAMP, $h));
$tkNo = array_filter(['KIBO CAMP', 'Kibo Safari Camp FB', 'Kibo Amboseli', 'Kibo Palace HB', 'Marangu Hotel in HB', 'Machame Lodge', 'Mount Meru Hotel in hb', 'Kilimamoja Lodge FB',
                      'Ngorongoro Sanctuary Ngorongoro Crater Camp', 'Mara River Camp', 'Lake Natron Camp'], fn($h) => (bool)preg_match(BC_TREK_CAMP, $h));
$t('trekking camp names: huts and camps yes, lodges no', !$tkYes && !$tkNo, [$tkYes, $tkNo]);
$ckAct = fn($a) => (bool)preg_match(BC_GUIDE_ACTIVITY, $a);
$t('climb names', $ckAct('Kilimanjaro Trekking') && $ckAct('Meru climbing') && $ckAct('Marangu trek 2 pax') && $ckAct('Climbing Mt. Meru')
   && !$ckAct('Trekking Ol Doinyo Lengai') && !$ckAct('Gorilla trekking') && !$ckAct('Kilimanjaro helicopter flight'));
// Guide / driver accommodation, paid by the guide on the spot (Roberto, 22 Dec 2026, Matarazzo #3529)
$t('guide accommodation needs no booking, other activities still do', (bool)preg_match(BC_INTERNAL, 'guide accommodation TSL 2 nights')
   && (bool)preg_match(BC_INTERNAL, 'Driver/guide accomodation') && !preg_match(BC_INTERNAL, 'Guided walking safari') && !preg_match(BC_INTERNAL, 'Night drive with guide'));

// ── Evaluation ──
$snap =fn(array $services, array $calcOver = []) => ['customer' => 'ArturoCavalli(VolaEVa-Roberto)', 'folder' => '/001_Safari/x',
    'calc' => $calcOver + ['file' => '01_Calc.xlsx', 'sheet' => '2PAX', 'pax' => ['adults' => 2, 'teen' => 0, 'child' => 0], 'room_config' => '1 DBL',
                           'arrival' => 'KL569 15JAN AMSJRO 1000 2010', 'departure' => 'own arrangement', 'start_date' => '2027-01-15', 'end_date' => '2027-01-18',
                           'single_supp' => null, 'warnings' => []],
    'services' => $services, 'evidence' => []];
$stay = fn($name, $in, $out, $n, $cost = null, $own = false) => ['type' => 'accommodation', 'name' => $name, 'check_in' => $in, 'check_out' => $out, 'nights' => $n,
    'own' => $own, 'calc_invoice' => [], 'calc_checked' => [], 'rows' => [18], 'cost' => $cost];
$dsStay = fn($prop, $in, $out, $over = []) => $over + ['type' => 'stay', 'supplier' => $prop, 'property' => $prop, 'status' => 'confirmed', 'check_in' => $in, 'check_out' => $out,
    'nights_header' => null, 'nights_billed' => null, 'rooms' => [['type' => 'Double', 'count' => 1]], 'meal_plan' => null, 'adults' => 2, 'children' => 0, 'child_ages' => [],
    'service_date' => null, 'legs' => [], 'transfer_from' => null, 'transfer_to' => null, 'transfer_flight' => null, 'description' => null, 'amount_total' => null,
    'commission' => null, 'net_amount' => null, 'currency' => 'USD', 'concession_fee_on_invoice' => null, 'reference' => null, 'expiry_date' => null,
    'payment_terms' => null, 'payment_time_limit' => null];
$doc = fn($file, array $services, $clients = ['Cavalli']) => ['rel_path' => $file, 'status' => 'done', 'error' => null,
    'data' => ['document_kind' => 'invoice', 'issuer' => null, 'client_names' => $clients, 'services' => $services]];
$flightSvc = ['type' => 'flight', 'date' => '2027-01-18', 'route' => 'Karatu-Manyara-Arusha-ZNZ', 'cost' => 470.0, 'rows' => [20]];
$leg = fn($from, $to) => ['flight_no' => 'YS113', 'date' => '2027-01-18', 'from_airport' => $from, 'to_airport' => $to, 'std' => '18:30', 'sta' => '20:35'];
$dsFlight = fn($from, $to, $net, $status = 'provisional') => $dsStay(null, null, null, ['type' => 'flight', 'supplier' => 'Flightlink', 'property' => null, 'rooms' => [],
    'status' => $status, 'legs' => [$leg($from, $to)], 'net_amount' => $net, 'reference' => '27609551']);
$sv = $doc('invoices/SV WB10062.pdf', [
    $dsStay('Arusha Explorers', '2027-01-15', '2027-01-16', ['supplier' => 'The Orangi Collection']),
    $dsStay('Marera Valley Lodge', '2027-01-16', '2027-01-18', ['supplier' => 'The Orangi Collection']),
]);
$cavServices = [$stay('Arusha Explorers', '2027-01-15', '2027-01-16', 1, null, true), $stay('Marera -FB', '2027-01-16', '2027-01-18', 2, null, true), $flightSvc];

// Cavalli as found: ARK → DAR at 290.40 (below the Calc 470) → blocked on the route, amount not used.
$res = bg_evaluate($snap($cavServices), [$sv, $doc('invoices/Flightlink proforma.pdf', [$dsFlight('Arusha', 'Dar es Salaam', 290.40)])]);
$t('Cavalli: stays OK, flight route blocked', !$res['passed'] && $issues($res) === ['flight_route!', 'booking_provisional']
                                             && $res['services'][0]['status'] === 'OK' && $res['services'][1]['status'] === 'OK', [$issues($res), array_column($res['services'], 'status')]);
$t('Cavalli: the route text says ZNZ ≠ DAR', strpos($res['findings'][0]['text'], 'ZNZ ≠ DAR') !== false, $res['findings'][0]['text']);
// After the pro-forma ARK → ZNZ for 2 adults (provisional: a warning).
$res = bg_evaluate($snap($cavServices), [$sv, $doc('invoices/Flightlink proforma.pdf', [$dsFlight('ARK', 'ZNZ', 450)])]);
$t('Cavalli fixed: passed (provisional warning)', $res['passed'] && $issues($res) === ['booking_provisional'], $issues($res));

// A park named without its airstrip (DariaJohnson, 12 Dec 2026): "Zanzibar-Serengeti" booked ZNZ → ARK → Seronera is right.
$djDetails = "YS 101 11DEC ZNZARK 0800 0915\nflight Arusha - Zanzibar";
$dj = fn($route, array $legs, $details = null) => bg_evaluate($snap([['route' => $route, 'cost' => 461.0] + $flightSvc], ['departure' => $details ?? $djDetails]),
    [$doc('invoices/Flight link.pdf', [['legs' => $legs] + $dsFlight('x', 'x', 460, 'confirmed')])]);
$res = $dj('Zanzibar-Serengeti', [['std' => '08:00'] + $leg('ZANZIBAR', 'ARUSHA'), ['std' => '10:00'] + $leg('ARUSHA', 'SERENGETI- SERONERA')]);
$t('Zanzibar-Serengeti booked ZNZ → ARK → SEU: passed', $res['passed'] && $issues($res) === [], $issues($res));
$t('Zanzibar-Serengeti booked to Kogatende: passed', $dj('Zanzibar-Serengeti', [$leg('ZNZ', 'Kogatende')])['passed']);
$t('Serengeti-ZNZ booked SEU → ZNZ: passed', $dj('Serengeti-ZNZ', [$leg('Seronera', 'ZNZ')], 'UI 513 13DEC SEUARK 1115 1300 (Auric) PNR X' . "\n" . 'UI 624 13DEC ARKZNZ 1345 1500 (Auric)')['passed']);
$t('Serengeti-Arusha-ZNZ booked from SEU: route accepted', in_array('SEU', bg_calc_route('Serengeti-Arusha-ZNZ')['origins'], true));
$res = $dj('Zanzibar-Serengeti', [$leg('ZNZ', 'Dar es Salaam')]);
$t('Zanzibar-Serengeti booked to DAR: still blocked, names Serengeti', $issues($res) === ['flight_route!']
   && strpos($res['findings'][0]['text'], 'Serengeti ≠ DAR') !== false, $res['findings'][0]['text'] ?? '');
$t('Zanzibar-Serengeti booked from DAR: still blocked', $issues($dj('Zanzibar-Serengeti', [$leg('DAR', 'Seronera')])) === ['flight_route!']);
$t('Zanzibar-Arusha-Serengeti booked ZNZ → ARK (then drive): passed', $dj('Zanzibar-Arusha-Serengeti', [$leg('ZNZ', 'ARK')])['passed']);
$t('ZNZ-Seronera booked to Kogatende: still blocked', $issues($dj('ZNZ-Seronera-Serengeti', [$leg('ZNZ', 'Kogatende')])) === ['flight_route!']);

// Flightlink pro-forma with the deposit paid (Roberto, 14 Nov 2026; Beardo): Total 290.40, DUE AMOUNT 250.40 → held, no expiry.
$dep = $dsFlight('ARK', 'ZNZ', 450);
$dep = ['amount_total' => 290.40, 'amount_due' => 250.40, 'expiry_date' => '2026-08-04', 'payment_time_limit' => '2026-08-04'] + $dep;
$t('deposit paid detected', bg_deposit_paid($dep) && !bg_deposit_paid(['amount_due' => 290.40] + $dep) && !bg_deposit_paid(['amount_due' => null] + $dep)
                            && !bg_deposit_paid(['type' => 'stay'] + $dep));
$res = bg_evaluate($snap($cavServices), [$sv, $doc('invoices/FLIGHT LINK - INV.pdf', [$dep])]);
$t('deposit paid: no provisional warning', $res['passed'] && $issues($res) === [], $issues($res));
$t('deposit paid shown in "document says"', strpos(implode(' ', $res['services'][2]['says']), 'deposit paid (due 250.40)') !== false, $res['services'][2]['says']);
$res = bg_evaluate($snap($cavServices), [$sv, $doc('invoices/FLIGHT LINK - INV.pdf', [['amount_due' => 290.40] + $dep])]);
$t('nothing paid: still provisional', $issues($res) === ['booking_provisional'], $issues($res));
$t('cache: flight without amount_due re-read, others kept', bg_cache_stale(['services' => [['type' => 'flight']]])
   && !bg_cache_stale(['services' => [['type' => 'flight', 'amount_due' => null]]]) && !bg_cache_stale(['services' => [['type' => 'stay']]]));

// Plain booking: stays + flight right, one Zanzibar transfer missing → passed with 1 warning.
// GRP Florio (2 pax DBL) + Marioni (1 pax SGL), 27 Nov 2026: one Orangi SV per party for the same stay → checked on the sum;
// a stay of Marioni only (member_scope) → checked against his 1 pax.
$fmCalc = ['pax' => ['adults' => 3, 'teen' => 0, 'child' => 0], 'room_config' => '1 DBL + 1 SGL', 'start_date' => '2026-12-21', 'end_date' => '2026-12-29'];
$fmSvcs = [$stay('Arusha Explorers BB (Marioni 1 SGL)', '2026-12-21', '2026-12-22', 1, null, true),
           $stay('Marera View Lodge (1 DBL + 1 SGL)', '2026-12-23', '2026-12-24', 1, null, true)];
$fmSnap = $snap($fmSvcs, $fmCalc) + ['group' => true, 'member_scope' => ['svc_sheets' => [0 => ['1PAX Flavio Marioni']],
          'sheet_pax' => ['2PAX Fabrizio Florio' => 2, '1PAX Flavio Marioni' => 1], 'member_sheet' => []]];
$sgl = ['rooms' => [['type' => 'Single', 'count' => 1]], 'adults' => 1, 'supplier' => 'The Orangi Collection'];
$fmDocs = [$doc('invoices/The Orangi Collection - sv.pdf', [$dsStay('Marera View Lodge', '2026-12-23', '2026-12-24', ['supplier' => 'The Orangi Collection'])]),
           $doc('invoices/The Orangi Collection - sv - SEPRIO.pdf', [$dsStay('Arusha Explorers', '2026-12-21', '2026-12-22', $sgl),
                                                                    $dsStay('Marera View Lodge', '2026-12-23', '2026-12-24', $sgl)])];
$res = bg_evaluate($fmSnap, $fmDocs);
$fmPax = array_values(array_filter($res['findings'], fn($f) => in_array($f['issue'], ['stay_pax', 'stay_rooms'], true)));
$t('GRP split by party: 2 + 1 pax = Calc 3, Marioni-only stay = 1 pax → no pax / rooms finding', !$fmPax, array_column($fmPax, 'text'));
$res = bg_evaluate($fmSnap, [$fmDocs[0]]);   // Marioni's SV missing: Florio's 2 pax alone vs 3 still blocks
$t('GRP: one party\'s document alone still blocks on pax', in_array('stay_pax!', $issues($res), true), $issues($res));

// Private, 2 of 6 arrive the day before (FastFamily, 4 Dec 2026): the Calc day says "only (2 pax)" → that night against 2 pax.
$t('part pax wording', bc_part_pax('Kili-Arusha: John & Esther only (2 pax), KL 569 arr JRO 20:45') === 2 && bc_part_pax('Arusha, only 2 pax') === 2
   && bc_part_pax('only John & Esther (2 pax)') === 2 && bc_part_pax('Arusha 2 pax only') === 2 && bc_part_pax('Arusha', 'Arusha Explorers HB (2 pax)') === 2
   && bc_part_pax('Kili-Arusha: Paul, Rebecca (4 pax), ET 867') === null && bc_part_pax('Arusha', 'Orangi 3 DBL (2 pax per room)') === null
   && bc_part_pax('Crater only') === null);
$ffDays = fn($l1) => bc_services(['days' => [
    $day(17, '2026-12-19', $l1, 'Arusha Explorers HB'),
    $day(18, '2026-12-20', 'Kili-Arusha: Paul, Rebecca, Gideon, Madeline (4 pax), ET 867', 'Arusha Explorers HB'),
    $day(19, '2026-12-21', 'Departure', '')], 'skipped_rows' => []]);
$ffCalc = ['pax' => ['adults' => 4, 'teen' => 0, 'child' => 2], 'room_config' => '1 Double + 1 Family room', 'start_date' => '2026-12-19', 'end_date' => '2026-12-21'];
$ffSv = fn($ad) => [$doc('invoices/SV.pdf', [$dsStay('Arusha Explorers Lodge', '2026-12-19', '2026-12-20', ['adults' => $ad, 'rooms' => [['type' => 'Karibu (1Dbl)', 'count' => 1]]]),
    $dsStay('Arusha Explorers Lodge', '2026-12-20', '2026-12-21', ['adults' => 4, 'children' => 2,
            'rooms' => [['type' => 'Bwana (1Dbl & 2Sngl)', 'count' => 1], ['type' => 'Karibu (1Dbl)', 'count' => 1]]])])];
$ffS = $ffDays('Kili-Arusha: John & Esther only (2 pax), KL 569');
$res = bg_evaluate($snap($ffS, $ffCalc), $ffSv(2));
$t('2 of 6 the day before: two stays, passed', count($ffS) === 2 && $res['passed'] && array_column($res['services'], 'status') === ['OK', 'OK'], [$issues($res), $ffS]);
$res = bg_evaluate($snap($ffS, $ffCalc), $ffSv(1));
$t('2 of 6 the day before, 1 pax booked → still noted', (bool)array_intersect(['stay_pax!', 'stay_pax_note'], $issues($res)), $issues($res));
$ffAll = $ffDays('Kili-Arusha: everybody');
$ffAll[0] = ['check_out' => '2026-12-20', 'nights' => 1] + $ffAll[0];
$res = bg_evaluate($snap([$ffAll[0]], $ffCalc), $ffSv(2));
$t('2 of 6 booked, Calc does not say "only" → stay_pax blocking', in_array('stay_pax!', $issues($res), true), $issues($res));

// Tour leaders alone the night before (Davide Rossi, request 2838, 22 Dec 2026): 3 paying + 2 TL, "(1 DBL BB - 2 TL)".
$t('TL-only night wording', bc_tl_only_pax('JRO', 'Moyoni Airport (1 DBL BB - 2 TL)', 2) === 2 && bc_tl_only_pax('JRO Kili-KIA Lodge (TL pre-night)', 'KIA Lodge', 2) === 2
   && bc_tl_only_pax('Arusha', 'Arusha Explorers (TL only)', 1) === 1 && bc_tl_only_pax('Arusha, only 1 TL', 'Arusha Explorers', 2) === 1
   && bc_tl_only_pax('Arusha', 'Arusha Explorers (1 SGL - 1 TL)', 1) === 1);
$t('whole group with its TL → not a TL-only night', bc_tl_only_pax('Arusha', 'Arusha Explorers (3 DBL - 1 TL)', 1) === null
   && bc_tl_only_pax('Arusha', 'Arusha Explorers (3 DBL + 1 SGL TL)', 1) === null && bc_tl_only_pax('6 pax + 1 TL only BB', 'Arusha Explorers', 1) === null
   && bc_tl_only_pax('Arusha', 'Arusha Explorers HB - Smith Mambo dbl, Monique TL room', 1) === null
   && bc_tl_only_pax('JRO', 'Moyoni Airport (1 DBL BB - 2 TL)', 0) === null && bc_tl_only_pax('JRO', 'Moyoni (2 DBL - 4 TL)', 2) === null);
$tlCalc = fn($ad, $ch) => ['pax' => ['adults' => $ad, 'teen' => 0, 'child' => $ch, 'tl' => 2], 'room_config' => 'triple room with double and single bed + 1 double room for the TLs',
                           'start_date' => '2026-12-29', 'end_date' => '2026-12-31', 'skipped_rows' => []];
$tlDays = fn($txt) => ['days' => [$day(17, '2026-12-29', 'JRO', $txt, ['stay_cost' => 171.0]), $day(18, '2026-12-30', 'JRO', 'Moyoni Airport', ['stay_cost' => 300.0]),
                                  $day(19, '2026-12-31', 'Departure', '')]];
$tlDoc = fn($ad1, $amt1) => [$doc('invoices/Moyoni.pdf', [
    $dsStay('Moyoni Airport', '2026-12-29', '2026-12-30', ['adults' => $ad1, 'rooms' => [['type' => 'Double', 'count' => 1]], 'net_amount' => $amt1]),
    $dsStay('Moyoni Airport', '2026-12-30', '2026-12-31', ['adults' => 4, 'children' => 1, 'net_amount' => 351.61, 'rooms' => [['type' => 'Triple', 'count' => 1], ['type' => 'Double', 'count' => 1]]])])];
$tlRun = function ($txt, $ad, $ch, $docs) use ($tlCalc, $tlDays, $snap) { $c = $tlCalc($ad, $ch); return bg_evaluate($snap(bc_services($c + $tlDays($txt)), $c), $docs); };
$res = $tlRun('Moyoni Airport (1 DBL BB - 2 TL)', 2, 1, $tlDoc(2, 169.29));
$t('2 TL the day before → passed', $res['passed'], $issues($res));
$t('TL-only night: no TL share on its cost', strpos(json_encode($res['services']), 'TL-only night 171') !== false, $res['services']);
$t('… also with 2 paying pax + 2 TL', $tlRun('Moyoni Airport (1 DBL BB - 2 TL)', 2, 0, [$tlDoc(2, 169.29)[0]])['services'][0]['status'] === 'OK');
$res = $tlRun('Moyoni Airport (1 DBL BB - 2 TL)', 2, 1, $tlDoc(1, 169.29));
$t('2 TL the day before, 1 pax booked → still noted', (bool)array_intersect(['stay_pax!', 'stay_pax_note'], $issues($res)), $issues($res));
$res = $tlRun('Moyoni Airport BB', 2, 1, $tlDoc(2, 169.29));
$t('no TL words → stay_pax blocking', in_array('stay_pax!', $issues($res), true), $issues($res));
$res = $tlRun('Moyoni Airport (1 DBL BB - 2 TL)', 2, 1, $tlDoc(2, 400.0));
$t('invoice over the Calc with a TL-only night → invoice_mismatch', in_array('invoice_mismatch!', $issues($res), true), $issues($res));

$base = [$stay('Tarangire Treetops', '2027-01-15', '2027-01-17', 2, 1000.0), $flightSvc,
         ['type' => 'transfer', 'date' => '2027-01-18', 'text' => 'Transfer ZNZ airport - Nungwi', 'route' => 'ZNZ', 'rows' => [20]]];
$tt = fn($over = []) => $doc('invoices/Treetops.pdf', [$dsStay('Tarangire Treetops', '2027-01-15', '2027-01-17', $over + ['net_amount' => 1000])]);
$okFlight = $doc('invoices/flight.pdf', [$dsFlight('ARK', 'ZNZ', 470, 'confirmed')]);
$res = bg_evaluate($snap($base), [$tt(), $okFlight]);
$t('transfer missing only → passed, 1 warning', $res['passed'] && $issues($res) === ['transfer_missing'] && $res['warnings'] === 1, $issues($res));
// 2 nights on the invoice, 3 in the Calc → blocked.
$b3 = $base; $b3[0] = $stay('Tarangire Treetops', '2027-01-15', '2027-01-18', 3, 1000.0);
$res = bg_evaluate($snap($b3), [$tt(), $okFlight]);
$t('2 nights vs Calc 3 → stay_dates blocking', !$res['passed'] && in_array('stay_dates!', $issues($res), true), $issues($res));
// Another lodge booked (alias: different) → blocked "update the Calc"; same → passes.
$other = $doc('invoices/Kirurumu.pdf', [$dsStay('Kirurumu Tarangire Lodge', '2027-01-15', '2027-01-17', ['net_amount' => 900])]);
$res = bg_evaluate($snap($base), [$other, $okFlight], fn($p) => array_fill(0, count($p), 'different'));
$t('booked lodge ≠ Calc → booked_differs blocking', !$res['passed'] && in_array('booked_differs!', $issues($res), true)
                                                   && strpos(implode(' ', array_column($res['findings'], 'text')), 'update the Calc') !== false, $issues($res));
// GRP (24 Nov 2026): a group block over the Calc pax is a note until arrival − 60 days, then blocking; fewer pax always block.
$grp = fn($today) => ['group' => true, 'today' => $today] + $snap($base);
$res = bg_evaluate($grp('2026-10-01'), [$tt(['adults' => 6, 'rooms' => [['type' => 'Double', 'count' => 3]], 'net_amount' => 3000]), $okFlight]);
$t('GRP block 6 pax vs Calc 2, before release → note, amount too, passed', $res['passed'] && in_array('group_block', $issues($res), true)
   && !in_array('invoice_mismatch!', $issues($res), true) && $res['services'][0]['status'] === 'OK'
   && strpos(implode(' ', array_column($res['findings'], 'text')), 'by 16 Nov 2026') !== false, [$issues($res), $res['services'][0]['status']]);
$res = bg_evaluate($grp('2026-11-20'), [$tt(['adults' => 6, 'rooms' => [['type' => 'Double', 'count' => 3]]]), $okFlight]);
$t('GRP block after release date → stay_pax blocking, "release"', !$res['passed'] && in_array('stay_pax!', $issues($res), true)
   && strpos(implode(' ', array_column($res['findings'], 'text')), 'past its release date') !== false, $issues($res));
$res = bg_evaluate($grp('2026-06-01'), [$tt(['adults' => 1, 'rooms' => [['type' => 'Single', 'count' => 1]]]), $okFlight]);
$t('GRP fewer pax than the Calc → blocking', !$res['passed'] && in_array('stay_pax!', $issues($res), true), $issues($res));
// GRP flight with fewer seats than the Calc (Roberto, 26 Nov 2026: Flightlink deposit, no extra seats held) → note, not a block.
$grp6 = ['group' => true, 'today' => '2026-06-01'] + $snap($base, ['pax' => ['adults' => 6, 'teen' => 0, 'child' => 0], 'room_config' => '3 DBL']);
$res = bg_evaluate($grp6, [$tt(['adults' => 6, 'rooms' => [['type' => 'Double', 'count' => 3]]]), $doc('invoices/flight.pdf', [['adults' => 2] + $dsFlight('ARK', 'ZNZ', 300, 'confirmed')])]);
$t('GRP flight 2 of 6 seats → no flight_pax, note', !in_array('flight_pax!', $issues($res), true) && !in_array('invoice_mismatch!', $issues($res), true)
   && strpos(implode(' ', $res['services'][1]['notes']), '2 of 6') !== false, [$issues($res), $res['services'][1]['notes'] ?? null]);
$res = bg_evaluate(['today' => '2026-06-01'] + $snap($base, ['pax' => ['adults' => 6, 'teen' => 0, 'child' => 0], 'room_config' => '3 DBL']),
                   [$tt(['adults' => 6, 'rooms' => [['type' => 'Double', 'count' => 3]]]), $doc('invoices/flight.pdf', [['adults' => 2] + $dsFlight('ARK', 'ZNZ', 300, 'confirmed')])]);
$t('private folder: flight 2 of 6 still blocking', in_array('flight_pax!', $issues($res), true), $issues($res));
$t('Mara day trip is a guide activity', (bool)preg_match(BC_GUIDE_ACTIVITY, 'Mara day trip') && (bool)preg_match(BC_GUIDE_ACTIVITY, 'Mara river day-trip')
   && !preg_match(BC_GUIDE_ACTIVITY, 'Mara River Camp'));
$res = bg_evaluate(['today' => '2026-06-01'] + $snap($base), [$tt(['adults' => 6, 'rooms' => [['type' => 'Double', 'count' => 3]]]), $okFlight]);
$t('private folder: more pax still blocking', !$res['passed'] && in_array('stay_pax!', $issues($res), true), $issues($res));
$t('GRP member vs group parent', bg_grp_member(['group_folder' => '09_02SEP_GRP0209Nyumbu_PROGRESS', 'practice_code' => 'AdolfoPiazza(Elkebir-Roberto)'])
   && !bg_grp_member(['group_folder' => 'X_GRP', 'practice_code' => 'x_grp']) && !bg_grp_member(['practice_code' => '05_GRUPPO Diamante_PROGRESS']));

$res = bg_evaluate($snap($base), [$other, $okFlight], fn($p) => array_fill(0, count($p), 'same'));
$t('alias same → no booked_differs', $res['passed'], $issues($res));
// SaraAlello (24 Nov 2026): confirmation "The Z Hotel" + invoice "The Z Hotel Zanzibar" for the same stay, Calc "Z Hotel - Rooftop
// Suite Sea View HB": both names asked to the alias, both documents on the stay — the invoice is not "Booked service not in the Calc".
$zb = $base; $zb[0] = $stay('Z Hotel - Rooftop Suite Sea View HB', '2027-01-15', '2027-01-17', 2, 1000.0);
$zAsked = [];
$res = bg_evaluate($snap($zb), [$doc('bookings/Z confirmation.eml', [$dsStay('The Z Hotel', '2027-01-15', '2027-01-17')]),
                                 $doc('invoices/Z hotel - updated Inv.pdf', [$dsStay('The Z Hotel Zanzibar', '2027-01-15', '2027-01-17', ['net_amount' => 1000])]), $okFlight],
                   function ($p) use (&$zAsked) { $zAsked = array_column($p, 1); return array_fill(0, count($p), 'same'); });
$t('alias asked for each document name', $zAsked === ['The Z Hotel', 'The Z Hotel Zanzibar'], $zAsked);
$t('Z Hotel: confirmation + invoice both on the stay, no doc_unmatched', !in_array('doc_unmatched', $issues($res), true) && !$res['unmatched']
   && count($res['services'][0]['evidence']) === 2 && $res['services'][0]['status'] === 'OK', [$issues($res), $res['services'][0]['evidence']]);
// One name the same property, the other a different one: the different one stays unmatched (warning), the stay is matched.
$res = bg_evaluate($snap($zb), [$doc('bookings/Z confirmation.eml', [$dsStay('The Z Hotel', '2027-01-15', '2027-01-17', ['net_amount' => 1000])]),
                                 $doc('invoices/Kendwa.pdf', [$dsStay('Kendwa Rocks', '2027-01-15', '2027-01-17')]), $okFlight],
                   fn($p) => array_map(fn($x) => $x[1] === 'Kendwa Rocks' ? 'different' : 'same', $p));
$t('mixed alias: stay matched, other property → doc_unmatched', in_array('doc_unmatched', $issues($res), true) && !in_array('booked_differs!', $issues($res), true)
   && $res['services'][0]['evidence'] === ['bookings/Z confirmation.eml'], [$issues($res), $res['services'][0]['evidence']]);
// Amount: +4 OK, +30 blocked.
$res = bg_evaluate($snap($base), [$tt(['net_amount' => 1004]), $okFlight]);
$t('invoice = Calc + 4 → OK', $res['passed'], $issues($res));
$res = bg_evaluate($snap($base), [$tt(['net_amount' => 1030]), $okFlight]);
$t('invoice = Calc + 30 → invoice_mismatch blocking', !$res['passed'] && in_array('invoice_mismatch!', $issues($res), true), $issues($res));
// Commission line: net after commission.
$res = bg_evaluate($snap($base), [$tt(['net_amount' => null, 'amount_total' => 1250, 'commission' => 250]), $okFlight]);
$t('commission deducted → OK', $res['passed'], $issues($res));
// Correct but provisional → passed with a warning.
$res = bg_evaluate($snap($base), [$tt(['status' => 'provisional', 'expiry_date' => '2026-12-01']), $okFlight]);
$t('provisional → passed + booking_provisional', $res['passed'] && in_array('booking_provisional', $issues($res), true), $issues($res));
// Pax, rooms, children billed as adults, doc inconsistent, meal plan.
$res = bg_evaluate($snap($base), [$tt(['adults' => 3, 'rooms' => [['type' => 'Double', 'count' => 2]]]), $okFlight]);
$t('3 pax in 2 DBL vs 2 in 1 DBL (rooms in excess) → stay_pax', in_array('stay_pax!', $issues($res), true), $issues($res));
$res = bg_evaluate($snap($base), [$tt(['adults' => 3, 'rooms' => []]), $okFlight]);
$t('3 pax vs 2, no rooms on the document → stay_pax', in_array('stay_pax!', $issues($res), true), $issues($res));
// Rooms right, pax not (Roberto, 24 Nov 2026, GruppoCateJan27): warning, the room list comes later.
$res = bg_evaluate($snap($base), [$tt(['adults' => 3]), $okFlight]);
$t('3 pax in the Calc 1 DBL → stay_pax_note, passed', $res['passed'] && in_array('stay_pax_note', $issues($res), true) && !in_array('stay_pax!', $issues($res), true), $issues($res));
$caSnap = $snap([$stay('Marera', '2027-01-29', '2027-01-31', 2, null, true)],
                ['pax' => ['adults' => 5, 'teen' => 0, 'child' => 0, 'tl' => 1, 'total_guests' => 6], 'room_config' => '2 DBL + 2 SGL',
                 'start_date' => '2027-01-28', 'end_date' => '2027-02-05']);
$res = bg_evaluate($caSnap, [$doc('invoices/Orangi sv.pdf', [$dsStay('Marera View Lodge', '2027-01-29', '2027-01-31',
                       ['adults' => 7, 'rooms' => [['type' => 'Double', 'count' => 2], ['type' => 'Single', 'count' => 2]]])], ['Cate'])]);
$t('Cate: 7 pax, Calc 5 + 1 TL, same 4 rooms → stay_pax_note only', !in_array('stay_pax!', $issues($res), true) && in_array('stay_pax_note', $issues($res), true), $issues($res));
$res = bg_evaluate($caSnap, [$doc('invoices/Orangi sv.pdf', [$dsStay('Marera View Lodge', '2027-01-29', '2027-01-31',
                       ['adults' => 7, 'rooms' => [['type' => 'Double', 'count' => 3], ['type' => 'Single', 'count' => 2]]])], ['Cate'])]);
$t('Cate: 5 rooms for the Calc 4 → stay_pax blocking', in_array('stay_pax!', $issues($res), true), $issues($res));
$res = bg_evaluate($caSnap, [$doc('invoices/Orangi sv.pdf', [$dsStay('Marera View Lodge', '2027-01-29', '2027-01-31',
                       ['adults' => 4, 'rooms' => [['type' => 'Double', 'count' => 2]]])], ['Cate'])]);
$t('Cate: 4 pax in 2 DBL for 5 paying → stay_pax blocking', in_array('stay_pax!', $issues($res), true), $issues($res));
$t('rooms fit without Calc rooms', bg_rooms_fit(['total' => 3, 'types' => ['dbl' => 3], 'capacity' => 6], ['total' => 0, 'types' => []], 6)
   && !bg_rooms_fit(['total' => 4, 'types' => ['dbl' => 4], 'capacity' => 8], ['total' => 0, 'types' => []], 6)
   && !bg_rooms_fit(['total' => 2, 'types' => ['dbl' => 1], 'capacity' => 4], ['total' => 2, 'types' => []], 3));
$res = bg_evaluate($snap($base), [$tt(['rooms' => [['type' => 'Twin', 'count' => 1]]]), $okFlight]);
$t('Twin vs DBL → note on the service only, no finding (20 Nov 2026)', $res['passed'] && !in_array('rooms_note', $issues($res), true)
   && strpos(implode(' ', $res['services'][0]['notes']), 'lodge assigns the beds') !== false, [$issues($res), $res['services'][0]['notes']]);
$res = bg_evaluate($snap($base), [$tt(['rooms' => [['type' => 'Triple', 'count' => 1]]]), $okFlight]);
$t('Triple for a DBL couple → note only', !array_intersect(['rooms_note', 'stay_rooms', 'stay_rooms!'], $issues($res))
   && strpos(implode(' ', $res['services'][0]['notes']), 'lodge assigns the beds') !== false, $issues($res));
// Buršík, request 3315 (gate 20 Nov 2026, line #442): Calc 1 DBL 2A; Orangi SV Marera "Kilimanjaro (1Dbl & 2Sngl)" 1 unit 2A.
$buSnap = $snap([$stay('Marera', '2027-02-05', '2027-02-06', 1, null, true)],
                 ['pax' => ['adults' => 2, 'teen' => 0, 'child' => 0], 'room_config' => '1 Double', 'start_date' => '2027-01-31', 'end_date' => '2027-02-07']);
$res = bg_evaluate($buSnap, [$doc('invoices/Orangi WB10101 -sv.pdf', [$dsStay('Marera View Lodge', '2027-02-05', '2027-02-06',
                        ['adults' => 2, 'children' => 0, 'rooms' => [['type' => 'Kilimanjaro (1Dbl & 2Sngl)', 'count' => 1]]])], ['Buršík'])]);
$t('Buršík #3315: family room for 1 DBL 2A → no rooms_note, no stay_rooms, note on the service',
   !array_intersect(['rooms_note', 'stay_rooms', 'stay_rooms!'], $issues($res))
   && strpos(implode(' ', $res['services'][0]['notes']), 'Kilimanjaro') !== false, [$issues($res), $res['services'][0]['notes'] ?? null]);
$res = bg_evaluate($snap($base, ['pax' => ['adults' => 2, 'teen' => 0, 'child' => 1]]), [$tt(['adults' => 3]), $okFlight]);
$t('child billed as adult', in_array('child_as_adult!', $issues($res), true), $issues($res));
$res = bg_evaluate($snap($base), [$tt(['nights_header' => 2, 'nights_billed' => 1]), $okFlight]);
$t('header 2 / billed 1 → doc_inconsistent', in_array('doc_inconsistent!', $issues($res), true), $issues($res));
$bm = $base; $bm[0]['name'] = 'Tarangire Treetops FB';
$res = bg_evaluate($snap($bm), [$tt(['meal_plan' => 'Half Board']), $okFlight]);
$t('FB Calc, HB booked → note only', $res['passed'] && in_array('meal_plan_note', $issues($res), true), $issues($res));
$res = bg_evaluate($snap($bm), [$tt(['meal_plan' => 'Bed & Breakfast']), $okFlight]);
$t('FB Calc, BB booked → blocking', in_array('stay_meal_plan!', $issues($res), true), $issues($res));
// B&B rate + "Extras: Dinner" on the same document = HB (Planet Lodges, Benni 20 Nov 2026).
$bh = $base; $bh[0]['name'] = 'Tarangire Treetops HB';
$dinner = fn($date, $desc = 'Dinner') => $dsStay('Tarangire Treetops', null, null, ['type' => 'other', 'rooms' => [], 'adults' => null, 'service_date' => $date, 'description' => $desc]);
$ttx = fn(array $extras, $over = []) => $doc('invoices/Treetops.pdf', array_merge([$dsStay('Tarangire Treetops', '2027-01-15', '2027-01-17', $over + ['net_amount' => 1000, 'meal_plan' => 'B&B'])], $extras));
$res = bg_evaluate($snap($bh), [$ttx([$dinner('2027-01-15')]), $okFlight]);
$t('HB Calc, B&B + Dinner extra → no meal issue', !array_intersect(['stay_meal_plan!', 'meal_plan_note', 'doc_unmatched'], $issues($res)), $issues($res));
$res = bg_evaluate($snap($bh), [$ttx([$dinner('2027-01-15', 'HB supplement')]), $okFlight]);
$t('HB Calc, B&B + HB supplement → no meal issue', !array_intersect(['stay_meal_plan!', 'meal_plan_note'], $issues($res)), $issues($res));
$res = bg_evaluate($snap($bh), [$ttx([$dinner('2027-03-01')]), $okFlight]);
$t('dinner extra outside the stay → still blocking', in_array('stay_meal_plan!', $issues($res), true), $issues($res));
$res = bg_evaluate($snap($bm), [$ttx([$dinner('2027-01-15')]), $okFlight]);
$t('FB Calc, B&B + Dinner → note only (= HB)', !in_array('stay_meal_plan!', $issues($res), true) && in_array('meal_plan_note', $issues($res), true), $issues($res));
$res = bg_evaluate($snap($bm), [$ttx([$dinner('2027-01-15', 'Lunch'), $dinner('2027-01-15')]), $okFlight]);
$t('FB Calc, B&B + Lunch + Dinner → no meal issue', !array_intersect(['stay_meal_plan!', 'meal_plan_note'], $issues($res)), $issues($res));
$res = bg_evaluate($snap($bh), [$tt(['meal_plan' => 'B&B']), $okFlight, $doc('invoices/other.pdf', [$dinner('2027-01-15')])]);
$t('dinner on another document → still blocking', in_array('stay_meal_plan!', $issues($res), true), $issues($res));
// Missing stay, missing flight, wrong document, unreadable, client flights, Calc error.
$res = bg_evaluate($snap($base), [$okFlight]);
$t('no stay document → stay_missing', in_array('stay_missing!', $issues($res), true) && $res['services'][0]['status'] === 'MISSING', $issues($res));
$res = bg_evaluate($snap($base), [$tt()]);
$t('no flight document → flight_missing', in_array('flight_missing!', $issues($res), true), $issues($res));
$res = bg_evaluate($snap($base), [$tt(), $okFlight, $doc('invoices/old client.pdf', [$dsStay('Gibbs Farm', '2026-08-02', '2026-08-04')], ['Bianchi'])]);
$t('document of another date → wrong_document', in_array('wrong_document!', $issues($res), true), $issues($res));
$res = bg_evaluate($snap($base), [$tt(), $okFlight, ['rel_path' => 'invoices/x.msg', 'status' => 'error', 'error' => 'Outlook .msg could not be read', 'data' => []]]);
$t('unreadable → warning only', $res['passed'] && in_array('doc_unreadable', $issues($res), true), $issues($res));
$res = bg_evaluate($snap($base, ['arrival' => '']), [$tt(), $okFlight]);
$t('client flights missing → sales warning', $res['passed'] && in_array('client_flights_missing', $issues($res), true)
                                            && array_values(array_filter($res['findings'], fn($f) => $f['issue'] === 'client_flights_missing'))[0]['audience'] === 'sales');
$res = bg_evaluate(['customer' => 'X', 'folder' => '/001_Safari/x', 'calc_error' => 'The Calc has 3 pax sheets and 2 marked CONF.'], []);
$t('Calc not clean → blocking, sales', !$res['passed'] && $res['findings'][0]['issue'] === 'calc_not_clean' && $res['findings'][0]['audience'] === 'sales');
// Own airport transfer: in-house, not a finding.
$bo = $base; $bo[2] = ['type' => 'transfer', 'date' => '2027-01-15', 'text' => 'Transfer JRO-Arusha', 'route' => 'Arusha', 'rows' => [17]];
$res = bg_evaluate($snap($bo), [$tt(), $okFlight]);
$t('own JRO transfer → IN-HOUSE, nothing reported', $res['passed'] && !$res['findings'] && $res['services'][2]['status'] === 'IN-HOUSE', $issues($res));
// Report renders, no passport.
$html = bg_report_html(['customer_name' => 'Cavalli'], $snap($cavServices), bg_evaluate($snap($cavServices), [$sv]), ['finished_at' => '2026-11-13 10:00:00']);
$t('report renders', strpos($html, '<title>Booking check') !== false && strpos($html, 'MISSING') !== false);

// ── Rivolta (request 3091, run 8): rooms from room names, family equivalents, pax per room, adults vs children ──
$t('room names: bed layout = one family room', bg_room_type('Jambo (1Dbl & 2Sngl)') === 'fam' && bg_room_type('Bwana 1Dbl & 2Sngl)') === 'fam'
   && bg_room_type('Tusker Villa 1') === 'fam' && bg_room_type('Executive Family Room') === 'fam' && bg_room_type('Swala (1Dbl)') === 'dbl'
   && bg_room_type('Fisi (Dbl)') === 'dbl' && bg_room_type('Executive Room') === '');
$rvSnap = $snap([], ['pax' => ['adults' => 4, 'teen' => 0, 'child' => 0], 'room_config' => '1 FAM + 1 TWN', 'start_date' => '2027-08-18', 'end_date' => '2027-08-29']);
$rvSvc = fn($name, $in, $out, $n, $own = false) => $stay($name, $in, $out, $n, null, $own);
$rvSnap['services'] = [
    $rvSvc('Arusha Explorers', '2027-08-18', '2027-08-19', 1, true),
    $rvSvc('Marera', '2027-08-20', '2027-08-21', 1, true),
    $rvSvc('Orangi River', '2027-08-22', '2027-08-24', 2, true),
    $rvSvc('Elephant Springs', '2027-08-19', '2027-08-20', 1),
    $rvSvc('Lions Paw', '2027-08-21', '2027-08-22', 1),
    $rvSvc('River Camp', '2027-08-24', '2027-08-25', 1),
];
$rm = fn($type, $n = 1) => ['type' => $type, 'count' => $n];
$orangi = $doc('invoices/The Orangi Collection -sv.pdf', [
    $dsStay('Arusha Explorers', '2027-08-18', '2027-08-19', ['adults' => 2, 'children' => 2, 'rooms' => [$rm('Jambo (1Dbl & 2Sngl)')], 'status' => 'provisional']),
    $dsStay('Marera', '2027-08-20', '2027-08-21', ['adults' => 2, 'children' => 2, 'rooms' => [$rm('Kilimanjaro (1Dbl & 2Sngl)')], 'status' => 'provisional']),
    $dsStay('Orangi River Luxury', '2027-08-22', '2027-08-24', ['adults' => 2, 'children' => 0, 'rooms' => [$rm('Swala (1Dbl)')], 'status' => 'provisional']),
    $dsStay('Orangi River Luxury', '2027-08-22', '2027-08-24', ['adults' => 2, 'children' => 0, 'rooms' => [$rm('Fisi (Dbl)')], 'status' => 'provisional']),
]);
$karibu = $doc('invoices/karibu camp -inv.pdf', [
    $dsStay('Elephant Springs', '2027-08-19', '2027-08-20', ['adults' => 4, 'rooms' => [$rm('Tusker Villa 1')], 'status' => 'provisional']),
    $dsStay('Lions Paw', '2027-08-21', '2027-08-22', ['adults' => 2, 'rooms' => [$rm('Executive Family Room')], 'status' => 'provisional']),
    $dsStay('Lions Paw', '2027-08-21', '2027-08-22', ['adults' => 2, 'rooms' => [$rm('Executive Family Room')], 'status' => 'provisional']),
    $dsStay('River Camp', '2027-08-24', '2027-08-25', ['adults' => 2, 'rooms' => [$rm('Executive Room', 2)], 'amount_total' => 1980, 'status' => 'provisional']),
]);
$res = bg_evaluate($rvSnap, [$orangi, $karibu]);
$blk = array_values(array_filter($res['findings'], fn($f) => $f['blocking']));
$t('Rivolta: only blocking = 2A/2C vs 4 adults on Arusha Explorers + Marera, audience sales',
   count($blk) === 2 && $blk[0]['issue'] === 'stay_pax' && $blk[0]['audience'] === 'sales' && strpos($blk[0]['text'], '2 adults + 2 children') !== false
   && $blk[1]['service'] === 'Marera', array_map(fn($f) => [$f['issue'], $f['service'], $f['audience'], $f['text']], $blk));
$t('Rivolta: no room block, Orangi 2 × Double = warning only, no duplicate line per service',
   !array_filter($res['findings'], fn($f) => $f['issue'] === 'stay_rooms')
   && count(array_filter($res['findings'], fn($f) => $f['issue'] === 'rooms_note' && $f['service'] === 'Orangi River')) === 1
   && count(array_filter($res['findings'], fn($f) => $f['service'] === 'River Camp' && $f['issue'] !== 'booking_provisional')) === 0, $issues($res));
// ── Pure Tarangire "Roberto Gaveglio 4", Qty 2 (Gaveglio, 23 Dec 2026): 4 guests in 2 rooms, the old reading is read again ──
$gvRead = fn($ad, $n) => ['type' => 'stay', 'rooms' => [['type' => 'Accommodation', 'count' => $n], ['type' => 'DRIVER GUIDE', 'count' => 1]], 'adults' => $ad];
$t('cache: "Accommodation" room line re-read once', bg_cache_stale(['services' => [$gvRead(2, 1)]]) && !bg_cache_stale(['services' => [$gvRead(4, 2)], '_acc_qty' => 1])
   && !bg_cache_stale(['services' => [['type' => 'stay', 'rooms' => [['type' => 'Double', 'count' => 2]]]]]));
$gvSnap = $snap([$stay('Pure Tarangire', '2027-01-03', '2027-01-04', 1, 924.0)],
                ['pax' => ['adults' => 4, 'teen' => 0, 'child' => 0], 'room_config' => '2 doubles', 'jeeps' => 1, 'start_date' => '2027-01-03', 'end_date' => '2027-01-09']);
$gvRun = fn($ad, $n) => bg_evaluate($gvSnap, [$doc('invoices/Pure Tarangire-INV.pdf', [$dsStay('Pure Tarangire', '2027-01-03', '2027-01-04', ['net_amount' => 610] + $gvRead($ad, $n))])]);
$t('Gaveglio: 4 guests, 2 rooms + guide → passed', $gvRun(4, 2)['passed'], $issues($gvRun(4, 2)));
$t('really 2 guests in 1 room → still blocked', !$gvRun(2, 1)['passed'], $issues($gvRun(2, 1)));
// Simion #3232 (23 Dec 2026): "Simion 4", Qty 2 + DRIVER GUIDE, the old reading kept only the guide room.
$siRead = fn(array $rooms, $ad = 2) => ['type' => 'stay', 'rooms' => $rooms, 'adults' => $ad];
$t('cache: only the guide room read → re-read once', bg_cache_stale(['services' => [$siRead([$rm('DRIVER GUIDE')])]])
   && !bg_cache_stale(['services' => [$siRead([$rm('DRIVER GUIDE')])], '_acc_qty' => 1]));
$t('cache: guest rooms + guide, or no rooms at all → kept', !bg_cache_stale(['services' => [$siRead([$rm('Double', 2), $rm('DRIVER GUIDE')])]])
   && !bg_cache_stale(['services' => [$siRead([])]]));
$siSnap = $snap([$stay('Tarangire Pure', '2027-07-21', '2027-07-22', 1, 924.0)],
                ['pax' => ['adults' => 4, 'teen' => 0, 'child' => 0], 'room_config' => '2 DBL', 'jeeps' => 1, 'start_date' => '2027-07-21', 'end_date' => '2027-07-28']);
$siRun = fn(array $rooms, $ad) => $issues(bg_evaluate($siSnap, [$doc('invoices/Tarangire Pure - Inv.pdf', [$dsStay('Tarangire Pure', '2027-07-21', '2027-07-22', ['net_amount' => 650] + $siRead($rooms, $ad))])]));
$t('Simion: 4 guests in 2 rooms + guide → no stay_pax', !array_intersect(['stay_pax!', 'stay_pax'], $siRun([$rm('Accommodation', 2), $rm('DRIVER GUIDE')], 4)), $siRun([$rm('Accommodation', 2), $rm('DRIVER GUIDE')], 4));
$t('Simion: old reading, or really 2 guests in 1 room → stay_pax blocks', in_array('stay_pax!', $siRun([$rm('DRIVER GUIDE')], 2), true)
   && in_array('stay_pax!', $siRun([$rm('Accommodation'), $rm('DRIVER GUIDE')], 2), true), [$siRun([$rm('DRIVER GUIDE')], 2), $siRun([$rm('Accommodation'), $rm('DRIVER GUIDE')], 2)]);
// Simion: day room on the departure day at another lodge than the last night's, booked as one night on the Orangi SV.
$drSnap = $snap([['day_room' => 'Arusha Explorers day room + dinner'] + $stay('Marera View Lodge', '2027-07-27', '2027-07-28', 1, 500.0, true)],
                ['pax' => ['adults' => 4, 'teen' => 0, 'child' => 0], 'room_config' => '2 DBL', 'jeeps' => 1, 'start_date' => '2027-07-21', 'end_date' => '2027-07-28']);
$drRun = fn(string $lodge, string $in, string $out, array $over = [], array $clients = ['Cavalli'], ?array $sn = null) => bg_evaluate($sn ?? $drSnap, [$doc('invoices/The Orangi Collection - SV.pdf', [
    $dsStay('Ngorongoro Marera Mountain View Lodge', '2027-07-27', '2027-07-28', ['supplier' => 'The Orangi Collection', 'adults' => 4, 'rooms' => [$rm('Double', 2)]]),
    $dsStay($lodge, $in, $out, $over + ['supplier' => 'The Orangi Collection', 'adults' => 4, 'rooms' => [$rm('Double', 2)]])], $clients)]);
$drOk = $drRun('Arusha Explorers Lodge', '2027-07-28', '2027-07-29');
$t('day room at another lodge: matched, note, no finding', $issues($drOk) === [] && $drOk['unmatched'] === [] && strpos(implode(' ', $drOk['services'][0]['notes']), 'Day room Arusha Explorers') !== false,
   [$issues($drOk), $drOk['unmatched'], $drOk['services'][0]['notes']]);
$drNo = ['another lodge' => $drRun('Serengeti Kifaru Tented Lodge', '2027-07-28', '2027-07-29'), 'two nights' => $drRun('Arusha Explorers Lodge', '2027-07-28', '2027-07-30'),
         'no day room in the Calc' => $drRun('Arusha Explorers Lodge', '2027-07-28', '2027-07-29', [], ['Cavalli'], ['services' => [$stay('Marera View Lodge', '2027-07-27', '2027-07-28', 1, 500.0, true)]] + $drSnap)];
$t('day room: another lodge, two nights, none in the Calc → still doc_unmatched', !array_filter($drNo, fn($r) => !in_array('doc_unmatched', $issues($r), true)), array_map($issues, $drNo));
$t('day room: another client\'s name → still doc_unmatched', in_array('doc_unmatched', $issues($drRun('Arusha Explorers Lodge', '2027-07-28', '2027-07-29', [], ['Bianchi'])), true));
$t('day room: other pax / provisional → warnings, not blocking', $issues($drRun('Arusha Explorers Lodge', '2027-07-28', '2027-07-29', ['adults' => 2])) === ['stay_pax_note']
   && $issues($drRun('Arusha Explorers Lodge', '2027-07-28', '2027-07-29', ['status' => 'provisional'])) === ['booking_provisional'],
   [$issues($drRun('Arusha Explorers Lodge', '2027-07-28', '2027-07-29', ['adults' => 2])), $issues($drRun('Arusha Explorers Lodge', '2027-07-28', '2027-07-29', ['status' => 'provisional']))]);
// Papa (23 Dec 2026): "Tourist Trophy 3pax", Qty 1, Calc 1 triple; KateGreen: "Relax", "Hot Liunch".
$paSnap = $snap([$stay('Tarangire Pure', '2026-12-26', '2026-12-27', 1, 843.0)],
                ['pax' => ['adults' => 3, 'teen' => 0, 'child' => 0], 'room_config' => '1 triple', 'jeeps' => 1, 'start_date' => '2026-12-26', 'end_date' => '2027-01-02']);
$paRun = fn($type, $ad, $n = 1) => bg_evaluate($paSnap, [$doc('invoices/Pure Tarangire - inv.pdf', [$dsStay('Pure Tarangire', '2026-12-26', '2026-12-27', ['net_amount' => 430, 'adults' => $ad, 'rooms' => [$rm($type, $n), $rm('DRIVER GUIDE')]])])]);
$t('Papa: 3 guests in 1 room, no room type printed, Calc 1 TPL → no finding', $issues($paRun('Tourist Trophy 3pax', 3)) === [] && $issues($paRun('Accommodation', 3)) === [], [$issues($paRun('Tourist Trophy 3pax', 3)), $issues($paRun('Accommodation', 3))]);
$t('Papa: 2 guests, a double or an unreadable type still reported', !$paRun('Accommodation', 2)['passed'] && in_array('rooms_unread', $issues($paRun('DGV', 3)), true) && $issues($paRun('Accommodation', null)) !== [],
   [$issues($paRun('Accommodation', 2)), $issues($paRun('DGV', 3)), $issues($paRun('Accommodation', null))]);
$t('cache: client name as room type re-read once', bg_cache_stale(['services' => [['type' => 'stay', 'rooms' => [$rm('Tourist Trophy 3pax')]]]]) && !bg_cache_stale(['services' => [['type' => 'stay', 'rooms' => [$rm('DGV')]]]]));
$noBook = fn($x) => (bool)preg_match(BC_INTERNAL, $x);
$t('Relax / hot lunch need no booking, a massage or a balloon do', $noBook('Relax ') && $noBook('Day of relax') && $noBook('Hot Liunch at Safari lodge ') && $noBook('Hot lunch')
   && !$noBook('Relaxing massage') && !$noBook('Hot air balloon') && !$noBook('Balloon safari'));
// ── Free Tour Leader and guide rooms (TL handoff, 14 Nov 2026; Bonfante, request 1061) ──
$tlc = fn($sheet, $paying, $text = '', $extra = '', $guests = 0, $cost = null) => calc_tl_count($sheet, $paying, $text, $extra, $guests, $cost)['tl'];
$t('TL from the sheet name', $tlc('8PAX+1TL(9PAX)', 8) === 1 && $tlc('10 PAX+2 TL free', 10) === 2 && $tlc('6PAX + TL', 6) === 1 && $tlc('8PAX (9PAX)', 8) === 1
   && $tlc('6pax+1TLFREE(2)CONF', 6) === 1 && $tlc('15 PAX +  TL FREE  CONF', 15) === 1 && $tlc('3PAX + 2 TL', 3) === 2);
$t('TL from the pax text', $tlc('8PAX', 8, '9 adults (8 paying + 1 TL)') === 1 && $tlc('6PAX', 6, 'base 6 pax + 1 TL') === 1
   && $tlc('10PAX', 10, '10 PAX + 1 TOUR LEADER FREE') === 1 && $tlc('6PAX', 6, '6 adults + TL') === 1);
$t('TL from H4 TL costs + guest list', $tlc('4PAX', 4, '4 adults', '', 5, 500.0) === 1 && $tlc('4PAX', 4, '', '', 4, 500.0) === 1);
$t('no TL', $tlc('2PAX CONF', 2, '2 adults', 'honeymoon', 2, null) === 0 && $tlc('4PAX', 4, '1 TWIN + 1 TRIPLE (3 beds)') === 0
   && $tlc('4PAX', 4, '', '', 4, 0.0) === 0 && $tlc('3PAX', 3, '3 adults', 'Total 12 PAX in the group') === 0);
$t('room names: beds counted, TRP = triple (run 30)', bg_room_type('Kiboko (3 Queen size beds)') === 'fam' && bg_room_type('Twiga (2 Queen)') === 'twn'
   && bg_room_type('Nyani (1Dbl)') === 'dbl' && bg_room_type('Standard Room (FB, TRP)') === 'tpl' && bg_room_type('Standard Room (FB, TWN)') === 'twn'
   && bg_room_type('King Room') === 'dbl' && bg_room_type('Jambo (1Dbl & 2Sngl)') === 'fam'
   && bg_rooms_doc([$rm('Kiboko (3 Queen size beds)'), $rm('Twiga (2 Queen)'), $rm('Ndege (2 Queen)'), $rm('Nyani (1Dbl)')])['capacity'] === 16);
// Roberto 8 Dec 2026: two queen beds sleep 4 — "Mbega (2Queens)" holds a family of 4, type still twin; one queen bed stays 2.
$t('two queen / king beds hold 4, type twin', bg_room_type('Mbega (2Queens)') === 'twn' && bg_rooms_doc([$rm('Mbega (2Queens)')])['capacity'] === 4
   && bg_rooms_doc([$rm('King Room')])['capacity'] === 2 && bg_rooms_doc([$rm('Deluxe (1 Queen)')])['capacity'] === 2
   && bg_rooms_doc([$rm('Twin Room')])['capacity'] === 2);
// Colombo, request 2420 (gate run 40, 18 Nov 2026): bed layout ≠ extra room; Orangi "(2 Dbl)" = two double beds
$rp = fn(string $s) => bg_rooms_parse($s);
$t('rooms parse: "with … single bed" is the layout, not a room', $rp('1 triple with double and single bed') === ['total' => 1, 'types' => ['tpl' => 1]]
   && $rp('1 TPL w/ double & single bed')['types'] === ['tpl' => 1] && $rp('1 triple (double + single bed)')['types'] === ['tpl' => 1]
   && $rp('1 family (1 dbl & 2 sgl)')['types'] === ['fam' => 1] && $rp('1 TRIPLE (3 separate beds)')['types'] === ['tpl' => 1]
   && $rp('2 DBL + 1 TWN') === ['total' => 3, 'types' => ['dbl' => 2, 'twn' => 1]] && $rp('1 DBL, 1 SGL') === ['total' => 2, 'types' => ['dbl' => 1, 'sgl' => 1]]
   && $rp('2 double, 1 single')['total'] === 3, [$rp('1 triple with double and single bed'), $rp('1 triple (double + single bed)'), $rp('1 family (1 dbl & 2 sgl)')]);
$t('room names: "(2 Dbl)" = two double beds → family; bare "2 Dbl" stays double', bg_room_type('Ngorongoro Marera Mountain View Lodge - Serengeti (2 Dbl)') === 'fam'
   && bg_room_capacity(bg_room_type('Serengeti (2 Dbl)')) === 4 && bg_room_type('2 Double beds') === 'fam' && bg_room_type('2 Dbl') === 'dbl'
   && bg_room_type('Swala (1Dbl)') === 'dbl' && bg_rooms_doc([$rm('Serengeti (2 Dbl)')])['capacity'] === 4);
$t('Calc "1 dbl + 1 dbl twin" = a double + a double-or-twin, no family room (LuigiQuinto 25 Nov 2026)',
   $rp('1 dbl + 1 dbl twin') === ['total' => 2, 'types' => ['dbl' => 1, 'dbl_twn' => 1]] && bg_room_type('double or twin') === 'dbl_twn'
   && bg_room_type('Twin Double Room') === 'dbl_twn' && bg_room_type('Jambo (1Dbl & 2Sngl)') === 'fam' && bg_room_type('Family Double Twin') === 'fam'
   && bg_room_type('Nyumbu (1Queen+2Single)') === 'fam', [$rp('1 dbl + 1 dbl twin')]);
$coSnap = $snap([$stay('Arusha Explorers', '2027-01-15', '2027-01-16', 1), $stay('Marera', '2027-01-16', '2027-01-18', 2)],
                 ['sheet' => '3PAX', 'pax' => ['adults' => 3, 'teen' => 0, 'child' => 0], 'room_config' => '1 triple with double and single bed']);
$coDocs = [$doc('invoices/Orangi WB9013.pdf', [
    $dsStay('Arusha Explorers', '2027-01-15', '2027-01-16', ['adults' => 3, 'rooms' => [$rm('Jambo (1Dbl & 2Sngl)')]]),
    $dsStay('Marera', '2027-01-16', '2027-01-18', ['adults' => 3, 'rooms' => [$rm('Ngorongoro Marera Mountain View Lodge - Serengeti (2 Dbl)')]]),
], ['Colombo'])];
$res = bg_evaluate($coSnap, $coDocs);
$t('Colombo #2420: 3A in 1 triple, Jambo / Serengeti (2 Dbl) → no stay_rooms, no rooms_note',
   !array_intersect(['stay_rooms!', 'stay_rooms', 'rooms_note'], $issues($res)), array_map(fn($f) => [$f['issue'], $f['text']], $res['findings']));
// Gold Zanzibar (Roberto 8 Dec 2026): Calc 1 DBL + 1 TPL for 5 pax, booked 2 × "DGV" (type not readable) → warning, not a block;
// one unreadable room for the same Calc still blocks.
$gzSnap = $snap([$stay('Gold Zanzibar', '2027-01-15', '2027-01-18', 1)],
                ['sheet' => '5PAX', 'pax' => ['adults' => 5, 'teen' => 0, 'child' => 0], 'room_config' => '1 DBL + 1 TPL']);
$gzRes = fn(array $rooms) => bg_evaluate($gzSnap, [$doc('invoices/Gold Zanzibar.pdf',
    [$dsStay('Gold Zanzibar', '2027-01-15', '2027-01-18', ['adults' => 5, 'rooms' => $rooms])], ['Gold'])]);
$res = $gzRes([$rm('DGV'), $rm('DGV')]);
$t('Gold Zanzibar 2 × DGV for 1 DBL + 1 TPL → rooms_unread, no stay_rooms',
   in_array('rooms_unread', $issues($res), true) && !array_intersect(['stay_rooms!', 'stay_rooms'], $issues($res)), $issues($res));
$res = $gzRes([$rm('DGV')]);
$t('Gold Zanzibar 1 × DGV for 1 DBL + 1 TPL → still stay_rooms', (bool)array_intersect(['stay_rooms!', 'stay_rooms'], $issues($res)), $issues($res));
// Matarazzo, request 3529 (22 Dec 2026): Wellworth "Twin Room, Rms 1, Ad 3" for a Calc triple = a triple, no block.
$mzRes = fn(string $calc, int $pax, ?int $docPax, array $rooms) => $issues(bg_evaluate(
    $snap([$stay('Tarangire Kuro Treetops', '2026-12-22', '2026-12-24', 2)],
          ['sheet' => $pax . 'PAX', 'pax' => ['adults' => $pax, 'teen' => 0, 'child' => 0], 'room_config' => $calc]),
    [$doc('invoices/Wellworth-INV.pdf', [$dsStay('Tarangire Kuro Treetops Lodge', '2026-12-22', '2026-12-24', ['adults' => $docPax, 'rooms' => $rooms])], ['Matarazzo'])]));
$sr = fn(array $i) => (bool)array_intersect(['stay_rooms!', 'stay_rooms'], $i);
$t('Matarazzo #3529: 1 Twin / Double Room with 3 adults for 1 TPL → no stay_rooms', !$sr($mzRes('1 TPL', 3, 3, [$rm('Twin Room')]))
   && !$sr($mzRes('1 TPL', 3, 3, [$rm('Double Room')])) && !$sr($mzRes('1 DBL + 1 TPL', 5, 5, [$rm('Twin Room', 2)])), $mzRes('1 TPL', 3, 3, [$rm('Twin Room')]));
$t('Twin for a triple still blocks: guests not stated, a room missing, two guests over', $sr($mzRes('1 TPL', 3, null, [$rm('Twin Room')]))
   && $sr($mzRes('1 DBL + 1 SGL', 3, 3, [$rm('Twin Room')])) && $sr($mzRes('1 FAM', 4, 4, [$rm('Twin Room')])));
$t('guide rooms',bg_guide_room('Driver/Guide Room') && bg_guide_room('Guide (FB)') && bg_guide_room('Driver accommodation') && !bg_guide_room('Deluxe Double'));
$bfSnap = $snap([], ['sheet' => '8PAX+1TL(9PAX)', 'pax' => ['adults' => 8, 'teen' => 0, 'child' => 0, 'tl' => 1, 'total_guests' => 9], 'jeeps' => 2,
                     'room_config' => '1 DOUBLE + 2 TWIN + 1 TRIPLE (3 separate beds)', 'start_date' => '2027-07-12', 'end_date' => '2027-07-24']);
$bfRooms = [$rm('Double'), $rm('Twin', 2), $rm('Triple')];
$bfSnap['services'] = [
    $stay('Tarangire Sopa', '2027-07-13', '2027-07-14', 1, 1200.0),
    $stay('Baobab Mara', '2027-07-16', '2027-07-18', 2, 3000.0),
    $stay('Mvuvi Lodge', '2027-07-20', '2027-07-24', 4, 4210.0),
    ['type' => 'flight', 'date' => '2027-07-20', 'route' => 'Seronera-Zanzibar', 'cost' => 1760.0, 'rows' => [25]],
];
$bfDocs = fn($mvuvi = 4750, $mara = null) => [
    $doc('invoices/Sopa.pdf', [$dsStay('Tarangire Sopa', '2027-07-13', '2027-07-14', ['adults' => 9, 'rooms' => $bfRooms, 'net_amount' => 1300])], ['Bonfante']),
    $doc('invoices/Baobab Mara.pdf', [$dsStay('Baobab Mara', '2027-07-16', '2027-07-18', ['adults' => 11, 'rooms' => $mara ?? array_merge($bfRooms, [$rm('Driver/Guide Room', 2)]), 'net_amount' => 3300])], ['Bonfante']),
    $doc('invoices/Mvuvi.pdf', [$dsStay('Mvuvi Lodge', '2027-07-20', '2027-07-24', ['adults' => 9, 'rooms' => $bfRooms, 'net_amount' => $mvuvi])], ['Bonfante']),
    $doc('invoices/Flightlink.pdf', [['adults' => 9, 'legs' => [['flight_no' => 'FL1', 'date' => '2027-07-20', 'from_airport' => 'SEU', 'to_airport' => 'ZNZ', 'std' => '', 'sta' => '']],
                                      'net_amount' => 1854] + $dsFlight('SEU', 'ZNZ', 1854, 'confirmed')], ['Bonfante']),
];
$res = bg_evaluate($bfSnap, $bfDocs());
$t('Bonfante: 8 paying + 1 TL, 2 guide rooms, Mvuvi with TL share → passed, no blocking', $res['passed'] && !array_filter($res['findings'], fn($f) => $f['blocking']),
   array_map(fn($f) => [$f['issue'], $f['text']], $res['findings']));
$t('Bonfante: guide rooms noted, TL share noted', strpos(implode(' ', $res['services'][1]['notes']), '2 guide / driver rooms') !== false
   && strpos(implode(' ', $res['services'][2]['notes']), 'TL share') !== false, [$res['services'][1]['notes'], $res['services'][2]['notes']]);
$res = bg_evaluate($bfSnap, $bfDocs(4800));
$t('Bonfante: Mvuvi 4,800 (> 4,736 + 1 %) → invoice_mismatch', in_array('invoice_mismatch!', $issues($res), true)
   && strpos(implode(' ', array_column($res['findings'], 'text')), 'TL share 526.25') !== false, $issues($res));
$res = bg_evaluate($bfSnap, $bfDocs(4750, array_merge($bfRooms, [$rm('Driver room', 3)])));
$t('3 guide rooms, 2 jeeps → guide_rooms warning, not blocking', in_array('guide_rooms', $issues($res), true) && !in_array('stay_pax!', $issues($res), true), $issues($res));
$bfNoTl = $bfSnap; $bfNoTl['calc']['pax'] = ['adults' => 8, 'teen' => 0, 'child' => 0];
$res = bg_evaluate($bfNoTl, $bfDocs());
$t('same documents without a TL in the Calc → rooms = Calc: stay_pax_note; flight_pax and amounts block', in_array('stay_pax_note', $issues($res), true)
   && !in_array('stay_pax!', $issues($res), true) && in_array('flight_pax!', $issues($res), true) && in_array('invoice_mismatch!', $issues($res), true), $issues($res));
$res = bg_evaluate($bfSnap, [$doc('invoices/Sopa.pdf', [$dsStay('Tarangire Sopa', '2027-07-13', '2027-07-14', ['adults' => 10, 'rooms' => $bfRooms])], ['Bonfante'])]);
$t('TL Calc, 10 on the document in the Calc rooms → stay_pax_note "8 paying + 1 TL"', in_array('stay_pax_note', $issues($res), true)
   && strpos(implode(' ', array_column($res['findings'], 'text')), '8 paying + 1 TL') !== false, $issues($res));
$res = bg_evaluate($bfSnap, [$doc('invoices/Sopa.pdf', [$dsStay('Tarangire Sopa', '2027-07-13', '2027-07-14', ['adults' => 8, 'rooms' => $bfRooms])], ['Bonfante'])]);
$t('TL not billed by the supplier (8) → no stay_pax', !in_array('stay_pax!', $issues($res), true), $issues($res));

// ── GiuseppeMensa (request 3474, gate run 55, 20 Nov 2026): Orangi voucher lines matched by date only ──
$t('own lodge key', bg_own_lodge('Arusha Explorers HB') === 'arusha explorers' && bg_own_lodge('Serengeti Kifaru Tented Lodge') === 'kifaru'
   && bg_own_lodge('The Orangi Collection') === null && bg_own_lodge('Orangi River Luxury') === 'orangi' && bg_own_lodge('Tarangire Treetops') === null);
$t('lodge verdict: Orangi lodges', bg_lodge_verdict('Arusha Explorers HB', 'Serengeti Kifaru Tented Lodge', null) === 'different'
   && bg_lodge_verdict('Marera View Lodge', 'Marera Valley Lodge', null) === 'same' && bg_lodge_verdict('Marera', 'The Orangi Collection', null) === null);
// Spagnoletto (request 2837, 23 Dec 2026): one night split between Orangi (8) and Kifaru (2) in one Calc cell.
$spSnap = $snap([$stay('Orangi-FB/Kifaru', '2027-08-15', '2027-08-16', 1, null, true)],
                ['pax' => ['adults' => 5, 'teen' => 3, 'child' => 2], 'room_config' => '3 Family + 1 twin', 'jeeps' => 2, 'start_date' => '2027-08-15', 'end_date' => '2027-08-18']);
$spOr = $dsStay('Serengeti Orangi River Luxury Lodge', '2027-08-15', '2027-08-16', ['adults' => 6, 'children' => 2, 'rooms' => [$rm('Tembo (1Dbl&1Queen)'), $rm('Kiboko (3 Queen size beds)')]]);
$spKi = fn($ad, $prop = 'Serengeti Kifaru Tented Lodge') => $dsStay($prop, '2027-08-15', '2027-08-16', ['adults' => $ad, 'children' => 0, 'rooms' => [$rm('Chui(1Dbl+1Sngl)')]]);
$spRun = fn(array $l) => bg_evaluate($spSnap, [$doc('invoices/WB10112.pdf', $l)]);
$t('Spagnoletto: 8 at Orangi + 2 at Kifaru = 10 → no finding', $issues($spRun([$spKi(2), $spOr])) === [], $issues($spRun([$spKi(2), $spOr])));
$t('split night: Kifaru missing → warning (the Orangi rooms alone could sleep 10); a guest short or another lodge blocks', $issues($spRun([$spOr])) === ['stay_pax_note'] && !$spRun([$spKi(1), $spOr])['passed'] && !$spRun([$spKi(2, 'Marera Valley Lodge'), $spOr])['passed'],
   [$issues($spRun([$spOr])), $issues($spRun([$spKi(1), $spOr])), $issues($spRun([$spKi(2, 'Marera Valley Lodge'), $spOr]))]);
$gmSnap = $snap([
    $stay('Arusha Explorers HB', '2027-01-05', '2027-01-06', 1, null, true),
    $stay('Marera View Lodge', '2027-01-06', '2027-01-07', 1, null, true),
    $stay('Serengeti Kifaru', '2027-01-07', '2027-01-09', 2, null, true),
    $stay('Marera View Lodge', '2027-01-09', '2027-01-10', 1, null, true),
], ['start_date' => '2027-01-05', 'end_date' => '2027-01-11']);
$gmLine = fn($prop, $in, $out) => $dsStay($prop, $in, $out, ['supplier' => 'The Orangi Collection', 'reference' => 'WB10133']);
$gmDoc = fn(array $lines) => [$doc('invoices/Orangi WB10133.pdf', $lines, ['Mensa'])];
$res = bg_evaluate($gmSnap, $gmDoc([
    $gmLine('Serengeti Kifaru Tented Lodge', '2027-01-05', '2027-01-06'),
    $gmLine('Arusha Explorers Lodge', '2027-01-06', '2027-01-07'),
    $gmLine('Serengeti Kifaru Tented Lodge', '2027-01-07', '2027-01-09'),
    $gmLine('Arusha Explorers Lodge', '2027-01-09', '2027-01-10'),
    $gmLine('Marera Valley Lodge', '2027-01-10', '2027-01-11'),
]));
$st = array_column($res['services'], 'status');
$bd = array_values(array_filter($res['findings'], fn($f) => $f['issue'] === 'booked_differs'));
$t('#3474: other lodge on the same dates → booked_differs blocking on 5, 6, 9 Jan; Kifaru OK', !$res['passed'] && count($bd) === 3 && $bd[0]['blocking']
   && $st === ['CHECK', 'CHECK', 'OK', 'CHECK'] && strpos($bd[0]['text'], 'Serengeti Kifaru Tented Lodge') !== false
   && strpos($bd[0]['text'], 'Arusha Explorers HB on 6 Jan–7 Jan') !== false, [$st, array_column($bd, 'text')]);
$um = array_values(array_filter($res['findings'], fn($f) => $f['issue'] === 'doc_unmatched'));
$t('#3474: Marera 10 Jan with no Calc service → doc_unmatched warning', count($um) === 1 && !$um[0]['blocking'] && strpos($um[0]['text'], 'Marera Valley Lodge 10 Jan') !== false
   && $um[0]['service_type'] === 'stay', array_map(fn($f) => [$f['issue'], $f['text']], $res['findings']));
// The right voucher still passes; a generic "The Orangi Collection" line (no lodge named) still matches.
$res = bg_evaluate($gmSnap, $gmDoc([
    $gmLine('Arusha Explorers Lodge', '2027-01-05', '2027-01-06'), $gmLine('Marera Valley Lodge', '2027-01-06', '2027-01-07'),
    $gmLine('The Orangi Collection', '2027-01-07', '2027-01-09'), $gmLine('Marera Valley Lodge', '2027-01-09', '2027-01-10'),
]));
$t('#3474 fixed voucher → passed, all OK', $res['passed'] && !$res['findings'] && array_unique(array_column($res['services'], 'status')) === ['OK'], $issues($res));
// ITI aliases decide for any lodge: same id → OK without the AI, different id → blocking even when the words look alike.
$iti = fn(string $x) => ['tarangire treetops' => 7, 'treetops' => 7, 'elewana tarangire treetops' => 7, 'kirurumu tarangire lodge' => 9][bg_lodge_norm($x)] ?? null;
$noAi = function ($p) { throw new RuntimeException('AI asked'); };
$res = bg_evaluate($snap($base), [$doc('invoices/Elewana.pdf', [$dsStay('Elewana Tarangire Treetops', '2027-01-15', '2027-01-17', ['net_amount' => 1000])]), $okFlight], $noAi, $iti);
$t('ITI alias same lodge → OK, no AI call', $res['passed'] && $res['services'][0]['status'] === 'OK', $issues($res));
$res = bg_evaluate($snap($base), [$other, $okFlight], $noAi, $iti);
$t('ITI alias other lodge → booked_differs blocking, no AI call', !$res['passed'] && in_array('booked_differs!', $issues($res), true), $issues($res));
// TRA1607Y27 (request 3430, 24 Nov 2026): generic supplier name of seasonal twins ("Pure Migration Camp" = Ndutu 77 and
// Mara 85; Calc alias "pure migration camp" → 77) is a list on the document side → same when the Calc lodge is one of them.
$pure = fn(string $x, bool $doc = false) => ($doc && bg_lodge_norm($x) === 'pure migration camp') ? [77, 85]
    : (['pure migration mara' => 85, 'pure migration camp' => 77, 'tarangire pure' => 67][bg_lodge_norm($x)] ?? null);
// TRA2809Y27 (request 3434, 24 Nov 2026): "SUNDOWNER" with no date on the camp's invoice, Calc Sundowner on a night of that stay.
$bcSvcs = [$stay('Bush Camp Mara FB', '2027-01-15', '2027-01-17', 2, 1000),
           ['type' => 'activity', 'text' => 'Sundowner', 'date' => '2027-01-16', 'cost' => 540.0, 'own' => false, 'rows' => [19]]];
$bcLine = $dsStay('TANZANIA BUSHCAMPS (MOBILE) - Woga 5', null, null, ['type' => 'activity', 'rooms' => [], 'adults' => null, 'description' => 'SUNDOWNER', 'net_amount' => 500]);
$bcStay = $dsStay('TANZANIA BUSHCAMPS (MOBILE) - Woga 5', '2027-01-15', '2027-01-17', ['net_amount' => 900]);
$res = bg_evaluate($snap($bcSvcs), [$doc('invoices/Bush camp-INV.pdf', [$bcStay, $bcLine])], fn($p) => array_fill(0, count($p), 'same'));
$t('undated sundowner on the camp invoice → the Calc activity, no activity_missing / doc_unmatched',
   !array_intersect(['activity_missing!', 'doc_unmatched'], $issues($res)) && $res['services'][1]['evidence'] === ['invoices/Bush camp-INV.pdf'], $issues($res));
$res = bg_evaluate($snap([$bcSvcs[0], ['date' => '2027-01-18'] + $bcSvcs[1]]), [$doc('invoices/Bush camp-INV.pdf', [$bcStay, $bcLine])], fn($p) => array_fill(0, count($p), 'same'));
$t('undated sundowner, Calc activity outside the stay → still missing', in_array('activity_missing!', $issues($res), true), $issues($res));
// TRA2809Y27 (24 Nov 2026): "TANZANIA BUSHCAMPS (MOBILE) - Woga 5" = any of the five Tanzania Bush Camps; a camp word narrows.
$tbc = [];
foreach (['Tanzania Bush Camps – Ndutu Mobile Camp' => 72, 'Tanzania Bush Camps – Central Serengeti Simba' => 73, 'Tanzania Bush Camps – Central Serengeti Tembo' => 74,
          'Tanzania Bush Camps – Mara River Camp' => 76, 'Tanzania Bush Camps – Korongo Luxury Camp' => 75, 'Mara Pure Migration Camp' => 85] as $n => $id) $tbc[bg_lodge_norm($n)] = $id;
$co1 = bg_company_lodges($tbc, bg_lodge_norm('TANZANIA BUSHCAMPS (MOBILE) - Woga 5'));
$t('company name: all its camps; camp word narrows; other names null',
   is_array($co1) && count($co1) === 5 && bg_company_lodges($tbc, bg_lodge_norm('Tanzania Bush Camps Mara River Camp')) === 76
   && bg_company_lodges($tbc, bg_lodge_norm('Tanzania bushcamps -TURNER 9')) !== null && bg_company_lodges($tbc, 'pure migration camp') === null, $co1);
$t('generic twin name on the document → same / different by the list',
   bg_lodge_verdict('Pure Migration Mara FB', 'Pure Migration Camp', $pure) === 'same'
   && bg_lodge_verdict('Tarangire Pure FB', 'Pure Migration Camp', $pure) === 'different'
   && bg_lodge_verdict('Pure Migration Mara FB', 'Tarangire Pure', $pure) === 'different');

// CANCELLED: only back to PROGRESS (rule, refused even with a passed run)
$t('CANCELLED → PROVISIONAL / DEPOSIT / PAID refused by rule; → PROGRESS allowed', bg_cancelled_move_refused($rv . 'CANCELLED', $rv . 'PROVISIONAL')
   && bg_cancelled_move_refused($rv . 'CANCELLED', $rv . 'DEPOSIT') && bg_cancelled_move_refused($rv . 'CANCELLED', $rv . 'PAID')
   && !bg_cancelled_move_refused($rv . 'CANCELLED', $rv . 'PROGRESS') && !bg_cancelled_move_refused($rv . 'PROVISIONAL', $rv . 'DEPOSIT'));

// Reopen as a quote (Roberto, 17 Nov 2026; Spagnoletto, request 2837): CANCELLED → inquiry name under /2026 or /2027
if (!defined('DROPBOX_BASE_PATH')) define('DROPBOX_BASE_PATH', '/2026');
$gs   = '09_28SEP_GaiaSpagnoletto(Anderson-Drct)_START28SEP_END02OCT2026_CANCELLED';
$inq  = 'GaiaSpagnoletto(Anderson-Drct)';
$rq   = ['status' => 'Quoted', 'practice_code' => $gs, 'group_folder' => null];
$t('inquiry form: plain name yes; prefix / dates / tag / _CK / no parentheses no', bg_is_inquiry_name($inq) && bg_is_inquiry_name('Mario Rossi(BTG-Roberto)')
   && !bg_is_inquiry_name('09_28SEP_' . $inq) && !bg_is_inquiry_name($inq . '_START28SEP_END02OCT2026') && !bg_is_inquiry_name($inq . '_PROGRESS')
   && !bg_is_inquiry_name($inq . '_CK') && !bg_is_inquiry_name('GaiaSpagnoletto') && !bg_is_inquiry_name($inq . '_extra'));
$t('inquiry roots /2026 + /2027, never /001_Safari', bg_inquiry_roots() === ['/2026', '/2027']);
$t('#2837 re-link to /2026/<inquiry name>, status Quoted → allowed', !bg_cancelled_move_refused($gs, $inq, $rq, '/2026/' . $inq));
$t('… also Cancelled / Hot-Quoted / Inquiry, and /2027', !bg_cancelled_move_refused($gs, $inq, ['status' => 'Cancelled'] + $rq, '/2027/' . $inq)
   && !bg_cancelled_move_refused($gs, $inq, ['status' => 'Hot-Quoted'] + $rq, '/2026/' . $inq) && !bg_cancelled_move_refused($gs, $inq, ['status' => 'Inquiry'] + $rq, '/2026/' . $inq));
$t('no context (names only) → still refused', bg_cancelled_move_refused($gs, $inq));
$t('inside /001_Safari (no tag) → refused', bg_cancelled_move_refused($gs, $inq, $rq, '/001_Safari/' . $inq)
   && bg_cancelled_move_refused($gs, $inq, $rq, '/001_Safari/00_CANCELED/00_2026/' . $inq));
$t('CANCELLED → DEPOSIT / PAID with a /2026 destination → still refused', bg_cancelled_move_refused($gs, str_replace('_CANCELLED', '_DEPOSIT', $gs), $rq, '/2026/x')
   && bg_cancelled_move_refused($gs, str_replace('_CANCELLED', '_PAID', $gs), $rq, '/2026/' . str_replace('_CANCELLED', '_PAID', $gs)));
$t('CANCELLED → PROGRESS still allowed', !bg_cancelled_move_refused($gs, str_replace('_CANCELLED', '_PROGRESS', $gs), $rq, '/001_Safari/x'));
$t('Booked / Lost request → refused', bg_cancelled_move_refused($gs, $inq, ['status' => 'Booked'] + $rq, '/2026/' . $inq)
   && bg_cancelled_move_refused($gs, $inq, ['status' => 'Lost'] + $rq, '/2026/' . $inq));
$t('GRP member → not a reopen', !bg_reopen_quote_ok(['group_folder' => 'GRP0206_X(Y-Z)'] + $rq, $inq, '/2026/' . $inq)
   && !bg_reopen_quote_ok(['practice_code' => 'GRP0206_' . $inq] + $rq, $inq, '/2026/' . $inq));
$t('destination not ending in the new name / outside the roots → refused', bg_cancelled_move_refused($gs, $inq, $rq, '/2026/Other(A-B)')
   && bg_cancelled_move_refused($gs, $inq, $rq, '/2025/' . $inq) && bg_cancelled_move_refused($gs, $inq, $rq, '/20260/' . $inq) && bg_cancelled_move_refused($gs, $inq, $rq, ''));

// ── Undated Calc rows: one rule (calc_skipped_kind) for booking_check, the gate and the ITI final program ──
$row21 = ['row' => 21, 'text' => 'activity "MEDIVAC"', 'hotel' => '', 'invoice' => '', 'checked' => '', 'dated' => false, 'has_cost' => true, 'stay_cost' => null];
$row22 = ['row' => 22, 'text' => 'hotel "Flight link"', 'hotel' => 'Flight link', 'invoice' => 'Invoice$290', 'checked' => 'Glady', 'dated' => false, 'has_cost' => false, 'stay_cost' => null];
$lost  = ['row' => 23, 'text' => 'hotel "Gibbs Farm"', 'hotel' => 'Gibbs Farm', 'invoice' => '', 'checked' => '', 'dated' => false, 'has_cost' => true, 'stay_cost' => 420.0];
$t('MEDIVAC row 21 → trip item', calc_skipped_kind($row21) === 'trip_item');
$t('Flight link row 22 → annotation', calc_skipped_kind($row22) === 'annotation');
$t('lodge + cost in J, no date → lost day', calc_skipped_kind($lost) === 'lost_day');
$cav = $calc; $cav['skipped_rows'] = [$row21, $row22];
$svCav = bc_services($cav);
$t('booking_check: MEDIVAC no service, marks on the flight', count($svCav) === 4
   && (array_values(array_filter($svCav, fn($s) => $s['type'] === 'flight'))[0]['annotations'][0]['row'] ?? 0) === 22);
// ITI review (iti_final.php needs the server config only to connect: DB_HOST set, nothing is queried here).
if (!defined('DB_HOST')) define('DB_HOST', 'test');
if (!defined('BASE_URL')) define('BASE_URL', 'https://test');
require_once __DIR__ . '/../../modules/iti/includes/iti_final.php';
$rv = iti_final_calc_review(['pax' => ['adults' => 2, 'teen' => 0, 'child' => 0], 'room_config' => '1 DBL', 'request_status' => 'Booked', 'sheet' => '2PAX',
                             'start_date' => '2027-01-15', 'days' => [['date' => '2027-01-15']], 'skipped_rows' => [$row21, $row22]]);
$rowErr = array_filter($rv['errors'], fn($e) => preg_match('/^Row 2[12]\b/', $e));
$t('ITI review: no errors for rows 21 / 22, a warning for the annotation', !$rowErr
   && count(array_filter($rv['warnings'], fn($w) => strpos($w, 'Row 22') === 0)) === 1, $rv['errors']);
$rv = iti_final_calc_review(['pax' => ['adults' => 2, 'teen' => 0, 'child' => 0], 'room_config' => '1 DBL', 'request_status' => 'Booked', 'sheet' => '2PAX',
                             'start_date' => '2027-01-15', 'days' => [['date' => '2027-01-15']], 'skipped_rows' => [$lost]]);
$t('ITI review: lodge + J cost with no date → still an error', (bool)array_filter($rv['errors'], fn($e) => strpos($e, 'Row 23') === 0), $rv['errors']);

// ── Di Mattia (request 3589, 22 Dec 2026): false blocks of a right booking ──
$dmDay = $day(24, '2027-08-07', 'Oldeani-Arusha-ARK-ZNZ', 'Gold Zanzibar - own arrangement', ['activity_desc' => 'ZNZ transfers Gold: arrival 07/08 + departure 19/08 (60+60)', 'act_cost' => 120.0]);
$dmTr = bc_services(['days' => [$day(23, '2027-08-06', 'Crater-Oldeani', 'Oldeani Mountain Lodge FB'), $dmDay]]);
$dmTr = array_values(array_filter($dmTr, fn($s) => $s['type'] !== 'accommodation'));
$t('transfer cell with two legs → two transfers, each on its date', array_map(fn($s) => $s['type'] . '|' . $s['date'], $dmTr) === ['transfer|2027-08-07', 'transfer|2027-08-19']
   && $dmTr[1]['text'] === 'ZNZ transfers Gold: departure 19/08 (60+60)', $dmTr);
$t('leg: next year, wrong date, flight, not a leg', bc_transfer_leg('ZNZ transfer', 'return 03/01', '2027-12-28')['date'] === '2028-01-03'
   && bc_transfer_leg('ZNZ transfer', 'departure 01/02', '2027-08-07')['date'] === '2027-08-07' && bc_transfer_leg('ZNZ transfer', 'return flight', '2027-08-07') === null
   && bc_transfer_leg('ZNZ transfer', 'Spice tour', '2027-08-07') === null);
$dmRooms = 'Gran Melia 1 interconnected Deluxe (King + Twin); Treetops 1 Tree House; Kilimamoja and Oldeani 1 DBL + 1 TWIN; Orangi quadrupla';
$dmNames = ['Gran Melia Arusha HB (2 Deluxe City View dbl)', 'Elewana Tarangire Treetops FB (778 pp + WMA 59)', 'Lake Manyara Kilimamoja Lodge FB', 'Serengeti Orangi River Luxury Lodge AI',
            'Ngorongoro Oldeani Mountain Lodge FB (317 pp + 1% levy)'];
$dmR = array_map(fn($n) => bg_rooms_for_stay($dmRooms, $n, $dmNames)['types'], $dmNames);
$t('rooms read lodge by lodge', $dmR === [[], [], ['dbl' => 1, 'twn' => 1], ['fam' => 1], ['dbl' => 1, 'twn' => 1]], $dmR);
$t('a room list naming no lodge is read whole', bg_rooms_for_stay('1 DBL; 1 TWN', 'Marera', ['Marera'])['total'] === 2 && bg_rooms_for_stay('1 DBL + 2 TWN', 'Marera', ['Marera'])['total'] === 3);
$t('room as written in the Calc, count included', bg_rooms_as_calc('Treetops 1 Tree House', [['type' => 'Tree House', 'count' => 1]])
   && !bg_rooms_as_calc('Treetops 2 Tree House', [['type' => 'Tree House', 'count' => 1]]) && !bg_rooms_as_calc('Treetops 1 Tree House', [['type' => 'Safari Tent', 'count' => 1]]));
$g = fn($dob) => ['name' => 'x', 'dob' => $dob];
$t('ages from the guest list', bg_guest_ages(['start_date' => '2027-07-31', 'guests' => [$g('1970-01-01'), $g('1972-01-01'), $g('2014-01-01'), $g('2018-01-01')]]) === ['adults' => 2, 'teen' => 1, 'child' => 1]
   && bg_guest_ages(['start_date' => '2027-07-31', 'guests' => [$g('1970-01-01'), $g(null)]]) === null);
$dmSnap = fn(array $over = [], $today = '2026-12-22') => ['today' => $today, 'folder' => '/001_Safari/07_31JUL_X(Y-Z)_START31JUL_MIDT07AUG_END19AUG2027_PROGRESS'] + $snap(array_merge([
        $stay($dmNames[0], '2027-07-31', '2027-08-01', 1, 968.20), $stay($dmNames[1], '2027-08-01', '2027-08-02', 1, 3348.0), $stay($dmNames[2], '2027-08-02', '2027-08-03', 1, 1152.0),
    ], $dmTr), $over + ['pax' => ['adults' => 4, 'teen' => 0, 'child' => 0], 'pax_text' => '4 adults', 'guest_ages' => ['adults' => 2, 'teen' => 1, 'child' => 1], 'room_config' => $dmRooms,
                        'start_date' => '2027-07-31', 'end_date' => '2027-08-07']);
$kids = ['adults' => 2, 'children' => 2];
$dmX = fn($desc, $amt) => $dsStay('Gran Melia Arusha', null, null, ['type' => 'other', 'rooms' => [], 'adults' => null, 'service_date' => '2027-07-31', 'description' => $desc, 'amount_total' => $amt]);
$dmTrf = fn($d) => $dsStay('Iddi Zanzibar', null, null, ['type' => 'transfer', 'property' => null, 'rooms' => [], 'status' => 'noted', 'adults' => 4, 'service_date' => $d]);
$dmDocs = fn($gm = 900) => [
    $doc('invoices/Gran Melia.pdf', [$dsStay('Gran Melia Arusha', '2027-07-31', '2027-08-01', ['adults' => 4, 'meal_plan' => 'Bed Breakfast Basis', 'amount_total' => $gm,
             'rooms' => [['type' => 'Interconnected Deluxe City View Room / with a Kingsize & Twin bed', 'count' => 1]]]),
         $dmX('Tanzania infrastructure Tax 1% of room rate per day', 7.26), $dmX('Dinner Supplement', 140)], []),
    $doc('invoices/Elewana.pdf', [$kids + $dsStay('Tarangire Treetops', '2027-08-01', '2027-08-02', ['rooms' => [['type' => 'Tree House', 'count' => 1]], 'status' => 'provisional', 'expiry_date' => '2026-12-20', 'amount_total' => 1945])], []),
    $doc('invoices/Wellworth.pdf', [$kids + $dsStay('Lake Manyara Kilimamoja Lodge', '2027-08-02', '2027-08-03', ['rooms' => [['type' => 'Twin', 'count' => 1], ['type' => 'Double', 'count' => 1]], 'amount_total' => 1190.80])], []),
    $doc('bookings/Iddi.eml', [$dmTrf('2027-08-07'), $dmTrf('2027-08-19')], []),
];
$dmF = fn(array $res, string $issue) => implode(' | ', array_column(array_filter($res['findings'], fn($f) => $f['issue'] === $issue), 'text'));
$res = bg_evaluate($dmSnap(), $dmDocs());
$blk = array_values(array_filter($issues($res), fn($x) => substr($x, -1) === '!'));
$t('Di Mattia: only the real over-costs block (Gran Melia, Kilimamoja alone)', $blk === ['invoice_mismatch!', 'invoice_mismatch!'], [$issues($res), array_column($res['findings'], 'text')]);
$t('Di Mattia: amount with the 1% tax', strpos($dmF($res, 'invoice_mismatch'), 'Invoice 1,047.26 vs quoted 968.20 (+79.06, tax / levy 7.26 included)') !== false, $dmF($res, 'invoice_mismatch'));
$t('Di Mattia: no family-room / rooms / pax warning, return transfer matched', !array_intersect(['rooms_note', 'rooms_unread', 'stay_pax_note', 'doc_unmatched', 'transfer_missing'], $issues($res)), $issues($res));
$t('Di Mattia: expired hold says so', strpos($dmF($res, 'booking_provisional'), 'EXPIRED on 20 Dec') !== false, $dmF($res, 'booking_provisional'));
$t('hold not expired: as before', strpos($dmF(bg_evaluate($dmSnap([], '2026-12-20'), $dmDocs()), 'booking_provisional'), 'still provisional (expires 20 Dec)') !== false);
$t('over only for the levy → note, no block', strpos($dmF(bg_evaluate($dmSnap(), $dmDocs(825)), 'invoice_mismatch'), 'quoted 968.20') === false);
$t('no ages in the Calc: 2 children vs 4 adults still blocks', in_array('stay_pax!', $issues(bg_evaluate($dmSnap(['guest_ages' => null]), $dmDocs())), true));
$t('ages say 4 adults: 2 children booked still blocks', in_array('stay_pax!', $issues(bg_evaluate($dmSnap(['guest_ages' => ['adults' => 4, 'teen' => 0, 'child' => 0]]), $dmDocs())), true));
// Single supplement apart from column J, in any wording (AntonioRachela #3588, 26 Dec 2026: Serena 691.25 + 15 levy vs 592.50).
$ss = fn(array $cells) => calc_rd_single_supp_any($cells, 16);
$t('single supplement in the G10 text', $ss(['F10' => '17645', 'G10' => 'Inc ZNZ transfers (140 per car) + single suppl 825',
    'M2' => 'Single suppl cost: Marera 50 + TNS Rim 115.2 (499.2-384) = 694.95 x1.18 = 820.04 -> 825']) === 825.0);
$t('single supplement as a label, amount on its left', $ss(['H9' => '450', 'I9' => 'Single room supplement ']) === 450.0
    && $ss(['J11' => '550', 'K11' => 'Single suppliment']) === 550.0 && $ss(['H12' => '350', 'I12' => 'single supplement (50 x 7 nights)']) === 350.0);
$t('single supplement: Italian / SGL / note', $ss(['F10' => '13500', 'G10' => 'inc 1 suppl. SGL (350)']) === 350.0
    && $ss(['M10' => 'Suppl. singola: 350 usd (50/notte)']) === 350.0 && $ss(['M2' => 'Single supplement 1,050 pp']) === 1050.0);
$t('single supplement: no amount, per night, table rows → not used', $ss(['F10' => '4580', 'G10' => 'Inc single supp x2']) === null
    && $ss(['F10' => '22257', 'G10' => 'Inc Single Supplement']) === null && $ss(['J9' => '50', 'K9' => 'supplemento singola per notte']) === null
    && $ss(['I7' => 'single supplement']) === null && $ss(['I12' => 'single supplement (50 x 7 nights)']) === null
    && $ss(['G9' => 'inc TL free in single room']) === null && $ss(['H20' => '90', 'I20' => 'single supplement']) === null);
$arSnap = fn($supp, $rooms = '1 TWN + 1 SGL') => $snap([$stay('Zanzibar Serena Hotel BB', '2027-01-15', '2027-01-16', 1, 592.5)],
    ['pax' => ['adults' => 3, 'teen' => 0, 'child' => 0], 'room_config' => $rooms, 'single_supp' => $supp]);
$arDoc = fn($amt = 691.25) => [$doc('invoices/Serena.pdf', [$dsStay('Zanzibar Serena Hotel', '2027-01-15', '2027-01-16', ['adults' => 3, 'amount_total' => $amt,
    'rooms' => [['type' => 'Twin Room', 'count' => 1], ['type' => 'King Room', 'count' => 1]]]),
    $dsStay('Zanzibar Serena Hotel', null, null, ['type' => 'other', 'rooms' => [], 'adults' => null, 'service_date' => '2027-01-15', 'description' => 'Infrastructure tax', 'amount_total' => 15])], [])];
$res = bg_evaluate($arSnap(825.0), $arDoc());
$t('Rachela: over by the single supplement → note, no block', !in_array('invoice_mismatch!', $issues($res), true)
    && strpos(implode(' ', $res['services'][0]['notes']), 'inside the single supplement') !== false, [$issues($res), $res['services'][0]['notes']]);
$t('Rachela: without a supplement, over it, or no single room → still blocks', in_array('invoice_mismatch!', $issues(bg_evaluate($arSnap(null), $arDoc())), true)
    && in_array('invoice_mismatch!', $issues(bg_evaluate($arSnap(825.0), $arDoc(1500))), true)
    && in_array('invoice_mismatch!', $issues(bg_evaluate($arSnap(825.0, '1 TWN + 1 DBL'), $arDoc())), true));
$late = $dmDocs(); $late[] = $doc('bookings/other.eml', [$dmTrf('2027-09-15')], []);
$t('a document after the folder END still blocks', in_array('wrong_document!', $issues(bg_evaluate($dmSnap(), $late)), true));
$dmTent = $dmDocs(); $dmTent[1]['data']['services'][0]['rooms'] = [['type' => 'Safari Tent', 'count' => 1]];
$t('another unreadable room than the Calc\'s → warning', in_array('rooms_unread', $issues(bg_evaluate($dmSnap(), $dmTent)), true));
// A/R written as one transfer, return on the same confirmation.
$ar = $dmSnap(); $ar['services'] = [['type' => 'transfer', 'date' => '2027-08-07', 'text' => 'ZNZ airport transfers A/R (60+60)', 'route' => 'ARK-ZNZ', 'rows' => [24]]];
$t('A/R transfer: return leg accepted', $issues(bg_evaluate($ar, [$dmDocs()[3]])) === [], $issues(bg_evaluate($ar, [$dmDocs()[3]])));
// Unpaid pro-forma: the time limit.
$lim = fn($today, $l = '2026-12-25 10:28') => bg_evaluate(['today' => $today] + $snap([$flightSvc]), [$doc('invoices/FL.pdf', [['payment_time_limit' => $l] + $dsFlight('ARK', 'ZNZ', 450, 'confirmed')])]);
$res = $lim('2026-12-22');
$t('flight to pay by the limit → warning, passed', $res['passed'] && $issues($res) === ['flight_unpaid'] && strpos($res['findings'][0]['text'], '25 Dec 10:28') !== false, $res['findings']);
$t('limit as dd/mm/yyyy', $issues($lim('2026-12-22', '25/12/2026 10:28')) === ['flight_unpaid']);
$res = $lim('2026-12-27');
$t('limit past → note only', $issues($res) === [] && strpos(implode(' ', $res['services'][0]['notes']), 'is past') !== false, $res['services'][0]['notes']);

// ── Extraction schema: the API accepts at most 16 union-typed (nullable) parameters ──
$unions = 0;
$walk = function ($n) use (&$walk, &$unions) {
    if (!is_array($n)) return;
    if (isset($n['type']) && is_array($n['type'])) $unions++;
    if (isset($n['anyOf'])) $unions++;
    foreach ($n as $x) if (is_array($x)) $walk($x);
};
$walk(bg_extract_schema());
$t('schema: ≤ 16 union-typed parameters', $unions <= 16, $unions);
$b = bg_blank_to_null(['services' => [['supplier' => '', 'legs' => [['from_airport' => 'ARK', 'flight_no' => '']], 'adults' => 2]], 'client_names' => ['', 'Cavalli']]);
$t('"" → null, empty list items dropped', $b['services'][0]['supplier'] === null && $b['services'][0]['legs'][0]['flight_no'] === null
                                         && $b['services'][0]['adults'] === 2 && $b['client_names'] === ['Cavalli'], $b);
$res = bg_evaluate($snap($base), [['rel_path' => 'invoices/Treetops.pdf', 'status' => 'error', 'error' => 'AI API error (HTTP 400): x', 'data' => []], $okFlight]);
$miss = array_values(array_filter($res['findings'], fn($f) => $f['issue'] === 'stay_missing'))[0]['text'] ?? '';
$unr = array_values(array_filter($res['findings'], fn($f) => $f['issue'] === 'doc_unreadable'))[0]['text'] ?? '';
$t('missing names the document not read; Hub error says re-run', strpos($miss, 'Not read: Treetops.pdf') !== false && strpos($unr, 're-run the check') !== false
    && ($res['not_read'][0]['file'] ?? '') === 'invoices/Treetops.pdf', [$miss, $unr]);
// Old binary Excel (Butiama Beach .xls, 14 Nov 2026): read by xls_reader.php; an unreadable one → "Documents not read" + PDF hint.
$xls = $argv[1] ?? '';   // optional: path to the Butiama pro-forma (client data: not kept in git)
if ($xls !== '' && is_file($xls)) {
    $c = bg_doc_content('BUATIAMA - INV.xls', file_get_contents($xls));
    $txt = $c['blocks'][0]['text'];
    $t('.xls → cell text, date serials as dates', $c['kind'] === 'xls' && strpos($txt, 'B: 2027-01-24') !== false && strpos($txt, 'B: 2027-01-28') !== false
        && strpos($txt, 'F: 1088') !== false && strpos($txt, 'Number of Nights: | B: 4') !== false, $txt);
} else {
    echo "skip .xls file test (pass the Butiama BUATIAMA - INV.xls path as argument)\n";
}
$err = '';
try { bg_doc_content('broken.xls', str_repeat("\0", 4096)); } catch (RuntimeException $x) { $err = $x->getMessage(); }
$t('broken .xls → save-as-PDF message', strpos($err, 'Excel .xls could not be read') === 0 && strpos($err, 'save it as PDF and re-run') !== false, $err);
$res = bg_evaluate($snap($base), [['rel_path' => 'invoices/BUATIAMA - INV.xls', 'status' => 'error', 'error' => $err, 'data' => []], $okFlight]);
$miss = array_values(array_filter($res['findings'], fn($f) => $f['issue'] === 'stay_missing'))[0]['text'] ?? '';
$html = bg_report_html(['id' => 1], $snap($base), $res, ['finished_at' => '2026-11-14 10:00:00']);
$t('unreadable .xls → Documents not read (before Blocking), missing text names it', strpos($html, '<h2>Documents not read</h2>') !== false
    && strpos($html, '<h2>Documents not read</h2>') < strpos($html, '<h2>Blocking') && strpos($miss, 'BUATIAMA - INV.xls') !== false, [$miss]);

echo $fail ? "\n$fail FAILED\n" : "\nALL PASS\n";
exit($fail ? 1 : 0);

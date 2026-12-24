<?php
/**
 * Final program from the Calc: each day starts where the guests slept the night before, and the Orangi meal plan is read
 * from the price (24 Dec 2026). Runs the real iti_final_plan() on in-memory lodges, routes, aliases and samples.
 * No server (exit code 1 on a failure):
 *   C:/Utility/PHP/php.exe -d extension_dir=C:/Utility/PHP/ext -d extension=mbstring tools/tests/iti_final_start_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);

// ── In-memory data (ids, coordinates and routes as in the Hub on 24 Dec 2026) ───────────────────────────────────────────
$DEST = [6 => ['Lake Manyara National Park', -3.5, 35.8333], 9 => ['Ngorongoro Conservation Area', -3.1833, 35.5833], 14 => ['Serengeti National Park', -2.4333, 34.8333],
         15 => ['Tarangire National Park', -3.9, 36.0], 17 => ['Arusha Town', -3.3869, 36.683], 24 => ['Zanzibar', -6.1659, 39.2026],
         30 => ['Kilimanjaro International Airport', -3.4294, 37.0745], 52 => ['Karatu', -3.3383, 35.6716], 64 => ['Ndutu', -3.0038, 35.0015],
         65 => ['Northern Serengeti', -1.567, 34.883], 66 => ['Central Serengeti', -2.433, 34.833]];
$LODGE = [1 => ['Serengeti Orangi River Luxury Lodge', 14, -2.260241, 34.687436, 'lodge'], 2 => ['Ngorongoro Marera Mountain View Lodge', 52, -3.289197, 35.723346, 'lodge'],
          3 => ['Serengeti Kifaru Tented Lodge', 14, -2.357, 34.757, 'tented_camp'], 4 => ['Arusha Explorers Lodge', 17, -3.393042, 36.677938, 'lodge'],
          15 => ["Ngorongoro Lion's Paw", 9, -3.125599, 35.661369, 'lodge'], 18 => ['Serengeti Mara River Camp', 14, -1.597048, 34.810029, 'lodge'],
          35 => ['Ubuntu Migration Camp', 14, -3.025681, 34.752778, 'mobile_camp'], 37 => ['Tarangire Safari Lodge', 15, -3.770454, 36.021304, 'lodge'],
          55 => ['Mvuvi Boutique Resort', 24, -5.992487, 39.379773, 'hotel'], 77 => ['Ndutu Pure Migration Camp', 64, -2.987789, 34.951464, 'mobile_camp'],
          85 => ['Mara Pure Migration Camp', 14, -1.575, 34.89, 'mobile_camp']];
$ROUTE = [1 => [30, 17], 15 => [17, 15], 20 => [52, 17], 22 => [9, 17], 51 => [15, 52], 56 => [52, 6], 59 => [52, 9], 60 => [9, 52], 61 => [52, 14], 62 => [14, 52],
          63 => [9, 14], 64 => [14, 9], 87 => [52, 30], 90 => [52, 64], 96 => [14, 64], 97 => [64, 14], 98 => [64, 9], 108 => [14, 65], 111 => [64, 52]];
$ALIAS = ['lodge' => ['orangi' => [1, null], 'orangi fb' => [1, 'FB'], 'orangi river luxury' => [1, 'FB'], 'marera' => [2, null], 'kifaru' => [3, 'FB'], 'arusha explorers' => [4, null],
                      "lion's paw" => [15, null], 'mara river' => [18, null], 'ubuntu' => [35, null], 'tarangire safari' => [37, null], 'mvuvi' => [55, null],
                      'ndutu pure' => [77, null], 'mara pure' => [85, null]],
          'route' => ['kili-arusha' => [1, null], 'arusha-tarangire' => [15, null], 'tarangire-karatu' => [51, null], 'manyara' => [56, null], 'serengeti' => [61, null],
                      'serengeti nord' => [null, null], 'serengeti-northern' => [108, null], 'serengeti-ngorongoro' => [64, null], 'karatu-crater' => [59, null],
                      'crater-karatu' => [60, null], 'karatu-arusha-kili' => [87, null], 'karatu-ndutu' => [90, null], 'zanzibar-arusha-tarangire' => [15, 279]]];
// Samples: [title, lodge id or null, route id or null]
$SAMPLE = [29 => [['Kilimanjaro – Arusha', 4, 1], ['Arusha – Tarangire', 2, 15], ['Karatu – Ngorongoro – Serengeti ingresso', 85, 61],
                  ['Fotosafari sulla strada per il Serengeti Centrale', 3, null], ['Serengeti Centrale', 3, null], ['Serengeti – Ngorongoro', 2, 64], ['Karatu-Arusha-Kilimanjaro', null, 87]],
           32 => [['Kilimanjaro – Arusha', 4, 1], ['Arusha – Tarangire', 2, 15], ['Karatu – Ngorongoro – Serengeti', 3, 61], ['Central Serengeti', 3, null],
                  ['Serengeti – Ngorongoro', 2, 64], ['Karatu-Arusha-Kilimanjaro', null, 87]],
           28 => [['Kilimanjaro – Arusha', 4, 1], ['Arusha – Tarangire', 2, 15], ['Karatu – Ngorongoro – Serengeti', 77, 61], ['Ndutu', 77, null],
                  ['Serengeti – Ngorongoro', 2, 64], ['Karatu-Arusha-Kilimanjaro', null, 87]]];

class FakeStmt extends PDOStatement {
    public $f; public $rows = [];
    public function execute(?array $params = null): bool { $this->rows = array_values(($this->f)($params ?? [])); return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $o = PDO::FETCH_ORI_NEXT, int $c = 0): mixed { return array_shift($this->rows) ?? false; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
        $r = $this->rows; $this->rows = [];
        return $mode === PDO::FETCH_COLUMN ? array_map(function ($x) { return array_values($x)[0]; }, $r) : $r;
    }
    public function fetchColumn(int $column = 0): mixed { $r = array_shift($this->rows); return $r ? array_values($r)[$column] : false; }
}
class FakeDb extends PDO {
    public function __construct() {}
    private function rows(string $sql, array $p): array {
        global $DEST, $LODGE, $ROUTE, $ALIAS, $SAMPLE;
        $lodge = function (int $id) use ($DEST, $LODGE) {
            list($n, $d, $la, $lo, $t) = $LODGE[$id];
            return ['id' => $id, 'name' => $n, 'destination_id' => $d, 'latitude' => $la, 'longitude' => $lo, 'lodge_type' => $t, 'room_categories' => null,
                    'season_twin_id' => null, 'season_months' => null, 'is_active' => 1, 'dest_name' => $DEST[$d][0], 'dest_name_en' => $DEST[$d][0]];
        };
        if (preg_match('/FROM `iti_(lodge|route)_aliases`/', $sql, $m)) {
            $a = $ALIAS[$m[1]][$p[0]] ?? null;
            if (!$a) return [];
            return [$m[1] === 'lodge' ? ['id' => 1, 'alias' => $p[0], 'lodge_id' => $a[0], 'meal_basis' => $a[1]]
                                      : ['id' => 1, 'alias' => $p[0], 'transfer_route_id' => $a[0], 'flight_route_id' => $a[1]]];
        }
        if (strpos($sql, 'l.*') !== false && strpos($sql, 'WHERE l.id = ?') !== false) return isset($LODGE[$p[0]]) ? [$lodge((int)$p[0])] : [];
        if (preg_match('/FROM iti_lodges l\b/', $sql)) return array_map($lodge, array_keys($LODGE));
        if (preg_match('/FROM iti_transfer_routes tr/', $sql)) {
            $o = [];
            foreach ($ROUTE as $id => $r) $o[] = ['id' => $id, 'to_destination' => $r[1], 'is_active' => 1, 'fn' => $DEST[$r[0]][0], 'fa' => $DEST[$r[0]][1], 'fo' => $DEST[$r[0]][2],
                                                  'tn' => $DEST[$r[1]][0], 'ta' => $DEST[$r[1]][1], 'tl' => $DEST[$r[1]][2]];
            return $o;
        }
        if (preg_match('/FROM iti_program_days d LEFT JOIN iti_lodges/', $sql)) {
            $o = [];
            foreach ($SAMPLE[$p[0]] as $i => $s) {
                $l = $s[1] ? $lodge($s[1]) : null;
                $r = ['id' => $p[0] * 100 + $i, 'day_number' => $i + 1, 'end_lodge_id' => $s[1], 'end_lodge_custom' => null, 'lodge_name' => $l['name'] ?? null,
                      'destination_id' => $l['destination_id'] ?? null, 'latitude' => $l['latitude'] ?? null, 'longitude' => $l['longitude'] ?? null, 'dest_names' => $l['dest_name'] ?? ''];
                foreach (ITI_LANGUAGES as $lg) $r['day_title_' . $lg] = $lg === 'it' ? $s[0] : '';
                $o[] = $r;
            }
            return $o;
        }
        if (preg_match('/FROM iti_day_transfers WHERE program_day_id IN \(([\d,]+)\)/', $sql, $m)) {
            $o = [];
            foreach (explode(',', $m[1]) as $id) if ($rt = $SAMPLE[intdiv((int)$id, 100)][$id % 100][2]) $o[] = ['program_day_id' => $id, 'transfer_route_id' => $rt, 'description' => 'route ' . $rt];
            return $o;
        }
        return [];
    }
    public function prepare(string $sql, array $options = []): PDOStatement|false {
        $s = new FakeStmt(); $s->f = function ($p) use ($sql) { return $this->rows($sql, $p); };
        return $s;
    }
    public function query(string $sql, ?int $mode = null, mixed ...$args): PDOStatement|false { $s = $this->prepare($sql); $s->execute([]); return $s; }
    public function exec(string $sql): int|false { return 0; }
    public function quote(string $string, int $type = PDO::PARAM_STR): string|false { return "'" . addslashes($string) . "'"; }
    public function lastInsertId(?string $name = null): string|false { return '0'; }
    public function inTransaction(): bool { return false; }
}
$fake = new FakeDb();
function db(): PDO { global $fake; return $fake; }
define('DB_HOST', 'test'); define('BASE_URL', '');
require_once __DIR__ . '/../../modules/iti/includes/iti_final.php';

$fail = 0;
$eq = function (string $name, $got, $want) use (&$fail) {
    $ok = $got === $want;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : '   got ' . json_encode($got, JSON_UNESCAPED_UNICODE) . ', want ' . json_encode($want, JSON_UNESCAPED_UNICODE)) . "\n";
    if (!$ok) $fail++;
};
/** Calc from [label, hotel, stay cost?, flight cost?] rows. */
$calc = function (array $rows, string $start = '2027-09-10', array $pax = ['adults' => 2, 'teen' => 0, 'child' => 0, 'tl' => 0], string $rooms = '1 DBL') {
    $days = [];
    foreach ($rows as $i => $r) $days[] = ['row' => 17 + $i, 'date' => date('Y-m-d', strtotime($start . ' +' . $i . ' days')), 'label' => $r[0], 'hotel_text' => $r[1], 'stay_cost' => $r[2] ?? null,
                                           'flight_cost' => $r[3] ?? null, 'invoice' => '', 'checked' => '', 'activity_desc' => '', 'park_fees_desc' => ''];
    return ['days' => $days, 'pax' => $pax, 'room_config' => $rooms, 'start_date' => $start, 'request_id' => 0, 'file' => '01_Test_Calc.xlsx', 'price_to_customer' => 1, 'price_total' => 2];
};
/** Per day: sample day used, R = its text is rewritten, route of an added / rewritten day, ! = start flag. */
$sum = function (array $plan) {
    return array_map(function ($d) {
        $s = $d['sample_index'] === null ? 'new' : 's' . ($d['sample_index'] + 1) . ($d['start_clash'] ? 'R' : '');
        return $s . (($d['sample_index'] === null || $d['start_clash']) ? ' ' . ($d['use_route'] ?: '-') : '') . ($d['start_note'] ? ' !' : '');
    }, $plan['days']);
};

// ── Areas ────────────────────────────────────────────────────────────────────────────────────────────────────────────────
$area = function (int $id, ?string $ymd = null) use ($fake) { return iti_final_lodge_spot($fake, $id, $ymd)['area']; };
$eq('generic destination, by the coordinates', [$area(3), $area(1), $area(85), $area(18), $area(77)], ['Central Serengeti', 'Central Serengeti', 'Northern Serengeti', 'Northern Serengeti', 'Ndutu']);
$eq('camp that moves itself: by the month', [$area(35, '2027-08-10'), $area(35, '2027-01-10'), $area(35)], ['Northern Serengeti', 'Ndutu', 'Serengeti']);
$near = function (int $a, int $b) use ($fake) { return iti_final_spots_near(iti_final_lodge_spot($fake, $a), iti_final_lodge_spot($fake, $b)); };
$eq('near: rim ~ Karatu, not Serengeti', [$near(15, 2), $near(15, 3), $near(3, 85), $near(3, 77), $near(37, 2), $near(35, 85)], [true, false, false, false, false, true]);

// ── Part 1 ───────────────────────────────────────────────────────────────────────────────────────────────────────────────
$p = iti_final_plan($fake, $calc([['Kili-Arusha', 'arusha explorers'], ['Arusha-Tarangire', 'marera'], ['Manyara', 'marera'], ['Serengeti', 'kifaru'], ['Serengeti', 'mara pure'],
                                 ['Serengeti', 'mara pure'], ['Serengeti', 'kifaru'], ['Serengeti-Ngorongoro', 'marera'], ['Karatu-Arusha-Kili', '']]), 29);
$eq('#3760: centre → north by 108, full day north, back by the sample day that does it', $sum($p), ['s1', 's2', 'new 56', 'new 61', 's3R 108 !', 'new 61', 's4', 's6', 's7']);
$eq('#3760: nothing to map', $p['blocking'], []);

$p = iti_final_plan($fake, $calc([['Kili-Arusha', 'arusha explorers'], ['Arusha-Tarangire', 'marera'], ['Serengeti', 'orangi AI', 640], ['Serengeti nord', 'mara river'], ['Serengeti', 'orangi AI', 640],
                                 ['Serengeti-Ngorongoro', 'marera'], ['Karatu-Arusha-Kili', '']], '2027-08-01'), 32);
$eq('#3687: day 5 does not start from Karatu', [$p['days'][4]['use_route'], $p['days'][4]['start_area']], [null, 'Northern Serengeti']);
$eq('#3687: no route north → centre, said on the day', strpos((string)$p['days'][4]['start_note'], 'No route from Northern Serengeti to Central Serengeti in the catalogue') === 0, true);

$simba = [['Kili-Arusha', 'arusha explorers'], ['Arusha-Tarangire', 'marera'], ['Serengeti', 'kifaru'], ['Serengeti', 'kifaru'], ['Serengeti-Ngorongoro', 'marera'], ['Karatu-Arusha-Kili', '']];
$eq('normal Simba: unchanged', $sum(iti_final_plan($fake, $calc($simba), 32)), ['s1', 's2', 's3', 's4', 's5', 's6']);
$rim = $simba; $rim[1][1] = "lion's paw";
$eq("night at Lion's Paw, then the Serengeti: no flag", $sum(iti_final_plan($fake, $calc($rim), 32)), ['s1', 's2', 's3', 's4', 's5', 's6']);

$p = iti_final_plan($fake, $calc([['Kili-Arusha', 'arusha explorers'], ['Arusha-Tarangire', 'marera'], ['Karatu-Ndutu', 'ndutu pure'], ['Serengeti', 'kifaru'], ['Serengeti', 'kifaru'],
                                 ['Serengeti-Ngorongoro', 'marera'], ['Karatu-Arusha-Kili', '']], '2027-01-10'), 32);
$eq('#768: Ndutu → Serengeti by 97', in_array($p['days'][3]['use_route'], [97], true), true);

$p = iti_final_plan($fake, $calc([['Serengeti', 'mvuvi'], ['Zanzibar-Arusha-Tarangire', 'tarangire safari', null, 200], ['Tarangire-Karatu', 'marera'], ['Karatu-Arusha-Kili', '']]), 32);
$eq('flight from Zanzibar, then the road to Tarangire: kept, no flag', [$p['days'][1]['use_route'], $p['days'][1]['start_note']], [15, null]);
$p = iti_final_plan($fake, $calc([['Serengeti', 'mvuvi'], ['Arusha-Tarangire', 'tarangire safari'], ['Tarangire-Karatu', 'marera'], ['Karatu-Arusha-Kili', '']]), 32);
$eq('from Zanzibar with no flight written: kept, no flag', [$p['days'][1]['use_route'], $p['days'][1]['start_note']], [15, null]);

$p = iti_final_plan($fake, $calc([['Kili-Arusha', 'arusha explorers'], ['Arusha-Tarangire', 'marera'], ['Karatu-Ndutu', 'ndutu pure'], ['Karatu-Ndutu', 'ndutu pure'], ['crater-Karatu', 'marera'],
                                 ['Karatu-Arusha-Kili', '']], '2027-01-10'), 28);
$eq('winter sample: text kept, its transfer from the centre flagged', $sum($p), ['s1', 's2', 's3', 's4', 's5 !', 's6']);

$p = iti_final_plan($fake, $calc([['Kili-Arusha', 'arusha explorers'], ['Arusha-Tarangire', 'tarangire safari'], ['Tarangire-Karatu', 'marera'], ['Karatu-Crater', 'marera'], ['Karatu-Arusha-Kili', '']]), 32);
$eq('last resort on the day that arrives, not on the second night there', array_slice($sum($p), 2, 2), ['s2R 51', 'new 59']);

// ── Part 2 ───────────────────────────────────────────────────────────────────────────────────────────────────────────────
$P = function (int $a, int $tl = 0) { return ['adults' => $a, 'teen' => 0, 'child' => 0, 'tl' => $tl]; };
$meal = function (string $text, ?float $cost, ?array $pax = null, string $rooms = '1 DBL') use ($calc, $fake, $P) {
    $c = $calc([['Serengeti', $text, $cost], ['Karatu-Arusha-Kili', '']], '2099-05-01', $pax ?? $P(2), $rooms);
    $d = iti_final_plan($fake, $c, 0)['days'][0]; $r = iti_final_calc_review($c);
    return [$d['meal'], $d['meal_from'], count(preg_grep('/Orangi/', $r['errors'])), count(preg_grep('/check the price/', $r['warnings']))];
};
$eq('#3397 "Orangi" 527', $meal('Orangi', 527), ['FB', 'price', 0, 0]);
$eq('#2503 "Orangi River Luxury" 527', $meal('Orangi River Luxury', 527), ['FB', 'price', 0, 0]);
$eq('#3732 AI 740', $meal('Orangi AI', 740), ['AI', 'text', 0, 0]);
$eq('#3653 AI 640', $meal('Orangi AI', 640), ['AI', 'text', 0, 0]);
$eq('#768 "(FB)" 505', $meal('Orangi River Luxury (FB)', 1010, $P(4), '2 doubles'), ['FB', 'text', 0, 0]);
$eq('#3588 FB, 3 pax', $meal('Orangi FB', 790.5, $P(3), '1 TWN + 1 SGL'), ['FB', 'text', 0, 0]);
$eq('#3637 FB, 12 pax + TL', $meal('Orangi FB', 3162, $P(12, 1), '6 DBL/TWIN + 1 SGL (TL)'), ['FB', 'text', 0, 0]);
$eq('#3618 FB 727: the text wins', $meal('Orangi FB', 727), ['FB', 'text', 0, 0]);
$eq('#3695 FB in the middle of the text', $meal('Orangi FB - SINGLE 430 pp', 860, $P(2), '2 SGL'), ['FB', 'text', 0, 0]);
$eq('FB with a note after it', $meal('Orangi FB (free upgrade from Kifaru)', 527), ['FB', 'text', 0, 0]);
$eq('not written, 740 → AI, over the alias', $meal('Orangi River Luxury', 740), ['AI', 'price', 0, 0]);
$eq('not written, 12 pax + free TL in a single', $meal('Orangi', 3162, $P(12, 1), '6 DBL/TWIN + 1 SGL (TL)'), ['FB', 'price', 0, 0]);
$eq('not written, 600 → the seller writes it', $meal('Orangi', 600), [null, null, 1, 0]);
$eq('not written, no price → the seller writes it', $meal('Orangi', null), [null, null, 1, 0]);
$eq('not written, single rooms → the seller writes it', $meal('Orangi', 860, $P(2), '2 SGL'), [null, null, 1, 0]);
$eq('AI at 527: warning, AI kept', $meal('Orangi AI', 527), ['AI', 'text', 0, 1]);
$eq('Kifaru at 527: nothing changes', $meal('Kifaru', 527), ['FB', 'alias', 0, 0]);

echo $fail ? "\n$fail FAILED\n" : "\nall passed\n";
exit($fail ? 1 : 0);

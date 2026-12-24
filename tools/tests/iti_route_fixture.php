<?php
/** Invented program + in-memory catalogue for iti_route_recap_test.php (no DB). Only loaded by a test. */
if (!defined('ITI_ROUTE_FIXTURE')) { http_response_code(404); exit; }

$DEST = [9 => ['Ngorongoro Conservation Area', -3.1833, 35.5833, null], 14 => ['Serengeti National Park', -2.4333, 34.8333, null], 15 => ['Tarangire National Park', -3.9, 36.0, null],
         17 => ['Arusha Town', -3.3869, 36.683, null], 24 => ['Zanzibar', -6.1659, 39.2026, null], 30 => ['Kilimanjaro International Airport', -3.4294, 37.0745, 'JRO'],
         31 => ['Zanzibar Airport', -6.2220, 39.2249, 'ZNZ'], 52 => ['Karatu', -3.3383, 35.6716, null], 65 => ['Northern Serengeti', -1.567, 34.883, null], 66 => ['Central Serengeti', -2.433, 34.833, null]];
$LODGE = [1 => ['Arusha Demo Lodge', 17, -3.393, 36.678], 2 => ['Karatu Demo Lodge', 52, -3.289, 35.723], 3 => ['Mara Demo Camp', 14, -1.575, 34.89],
          4 => ['Seronera Demo Camp', 14, -2.357, 34.757], 5 => ['Kiwengwa Demo Resort', 24, -5.992, 39.380]];
$ROUTE = [1 => [30, 17, 60, 50], 15 => [17, 15, 120, 120], 51 => [15, 52, 120, 110], 61 => [52, 14, 240, 190], 62 => [52, 65, 420, 300], 117 => [65, 66, 180, 120], 70 => [31, 24, 60, 45], 71 => [24, 31, 60, 45]];

class RouteFakeStmt extends PDOStatement {
    public $rows = []; public $f;
    public function execute(?array $params = null): bool { $this->rows = array_values(($this->f)($params ?? [])); return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $o = PDO::FETCH_ORI_NEXT, int $c = 0): mixed { return array_shift($this->rows) ?? false; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { $r = $this->rows; $this->rows = []; return $r; }
    public function fetchColumn(int $column = 0): mixed { $r = array_shift($this->rows); return $r ? array_values($r)[$column] : false; }
}
class RouteFakeDb extends PDO {
    public $bundles = [];
    public function __construct() {}
    private function rows(string $sql, array $p): array {
        global $DEST, $LODGE, $ROUTE;
        if (preg_match('/^\s*SELECT \* FROM iti_destinations/', $sql)) {
            $o = [];
            foreach ($DEST as $id => $d) $o[] = ['id' => $id, 'name_en' => $d[0], 'latitude' => $d[1], 'longitude' => $d[2], 'code' => $d[3], 'dest_type' => $d[3] ? 'airport' : 'area', 'region' => ''];
            return $o;
        }
        if (preg_match('/^\s*SELECT \* FROM iti_transfer_routes/', $sql)) {
            $o = [];
            foreach ($ROUTE as $id => $r) $o[] = ['id' => $id, 'from_destination' => $r[0], 'to_destination' => $r[1], 'via_destination' => null, 'duration_min' => $r[2], 'distance_km' => $r[3], 'is_active' => 1];
            return $o;
        }
        if (strpos($sql, 'FROM iti_transfer_routes tr JOIN') !== false) {
            $o = [];
            foreach ($ROUTE as $id => $r) $o[] = ['id' => $id, 'to_destination' => $r[1], 'is_active' => 1, 'fn' => $DEST[$r[0]][0], 'fa' => $DEST[$r[0]][1], 'fo' => $DEST[$r[0]][2],
                                                  'tn' => $DEST[$r[1]][0], 'ta' => $DEST[$r[1]][1], 'tl' => $DEST[$r[1]][2]];
            return $o;
        }
        if (strpos($sql, 'WHERE l.id = ?') !== false && isset($LODGE[$p[0]])) {
            $l = $LODGE[$p[0]];
            return [['id' => $p[0], 'name' => $l[0], 'destination_id' => $l[1], 'latitude' => $l[2], 'longitude' => $l[3], 'lodge_type' => 'lodge', 'dest_name' => $DEST[$l[1]][0]]];
        }
        if (strpos($sql, 'FROM iti_day_transfers WHERE program_day_id') !== false) return $this->bundles[$p[0]]['transfers'] ?? [];
        if (strpos($sql, 'FROM iti_day_flights df') !== false) return $this->bundles[$p[0]]['flights'] ?? [];
        return [];
    }
    public function prepare(string $sql, array $options = []): PDOStatement|false { $s = new RouteFakeStmt(); $s->f = function ($p) use ($sql) { return $this->rows($sql, $p); }; return $s; }
    public function query(string $sql, ?int $mode = null, mixed ...$args): PDOStatement|false { $s = $this->prepare($sql); $s->execute([]); return $s; }
    public function exec(string $sql): int|false { return 0; }
    public function quote(string $string, int $type = PDO::PARAM_STR): string|false { return "'" . addslashes($string) . "'"; }
}
$fake = new RouteFakeDb();
function db(): PDO { global $fake; return $fake; }
if (!defined('DB_HOST')) define('DB_HOST', 'test');
if (!defined('BASE_URL')) define('BASE_URL', '');
require_once __DIR__ . '/../../modules/iti/includes/iti_final.php';
require_once __DIR__ . '/../../modules/iti/includes/iti_route_recap.php';

/** Specs [title, destination id, lodge id or 0, [route ids or free texts], [flights: from, to, no, time], [activities], extra day fields] → [days, bundles]. */
function route_fixture(array $specs): array {
    global $DEST, $LODGE, $fake;
    $days = $bundles = [];
    foreach ($specs as $i => $s) {
        $l = $s[2] ? $LODGE[$s[2]] : null; $de = $s[1] ? $DEST[$s[1]] : null; $id = 101 + $i;
        $days[] = ($s[6] ?? []) + ['id' => $id, 'day_number' => $i + 1, 'day_title_en' => $s[0], 'destination_id' => $s[1] ?: null, 'destination_name_en' => $de[0] ?? null, 'dest_lat' => $de[1] ?? null, 'dest_lng' => $de[2] ?? null,
            'end_lodge_id' => $s[2] ?: null, 'end_lodge_name' => $l[0] ?? null, 'end_lodge_custom' => null, 'end_lodge_lat' => $l[2] ?? null, 'end_lodge_lng' => $l[3] ?? null,
            'start_lodge_id' => null, 'start_lodge_name' => null, 'start_lodge_lat' => null, 'start_lodge_lng' => null, 'start_dest_name' => null, 'start_dest_lat' => null, 'start_dest_lng' => null, 'start_custom' => null,
            'own_arrangement' => 0, 'own_arrangement_nights' => 0, 'meal_all_inclusive' => 0, 'meal_breakfast' => (int)($i > 0), 'meal_lunch' => (int)($i > 0), 'meal_dinner' => (int)($s[2] > 0)];
        $b = ['transfers' => [], 'flights' => [], 'acts' => []];
        foreach ($s[3] as $t) $b['transfers'][] = ['transfer_route_id' => is_int($t) ? $t : null, 'description' => is_int($t) ? '' : $t, 'game_drive' => 0, 'own_arrangement' => 0];
        foreach ($s[4] as $f) $b['flights'][] = ['flight_label' => $f[0] . ' → ' . $f[1], 'from_airport' => $f[0], 'to_airport' => $f[1], 'from_code' => null, 'to_code' => null, 'flight_no' => $f[2], 'departure_time' => $f[3], 'own_arrangement' => 0];
        foreach ($s[5] as $a) $b['acts'][] = ['name_en' => $a];
        $bundles[$id] = $b;
    }
    $fake->bundles = $bundles;
    return [$days, $bundles];
}

/** Trip with one thing of each kind to check. */
$ROUTE_TRIP = [
    ['Arrival', 17, 1, [1], [], []],
    ['Tarangire', 15, 2, [15, 51], [], ['Game drive in Tarangire']],
    ['To the north', 65, 3, [62], [], ['Game drive on the way']],
    ['Northern Serengeti', 65, 3, [], [], ['Full day game drive', 'Mara River crossing point']],
    ['Central Serengeti', 66, 4, [61], [], ['Game drive in Seronera']],
    ['To Zanzibar', 24, 5, [70], [['Seronera Airstrip', 'Zanzibar', 'DEMO 12', '11:30:00']], []],
    ['Beach', 24, 0, [], [], ['Free day at the beach']],
    ['Departure', 24, 0, [71], [], []],
];

<?php
/**
 * Beach locality in titles / subtitle after a lodge change (Mvuvi, Kiwengwa → The Z Hotel, Nungwi).
 * No server: php tools/tests/iti_locality_test.php   (exit code 1 on a failure)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../modules/iti/includes/iti_locality.php';

$fail = 0;
$eq = function (string $name, $got, $want) use (&$fail) {
    $ok = $got === $want;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : '   got ' . json_encode($got, JSON_UNESCAPED_UNICODE) . ', want ' . json_encode($want, JSON_UNESCAPED_UNICODE)) . "\n";
    if (!$ok) $fail++;
};

// Locality of a lodge
$eq('from the description', iti_loc_of(['name' => 'Mvuvi Boutique Resort', 'description_en' => 'A resort in Kiwengwa on the northeast coast']), 'Kiwengwa');
$eq("from the description, possessive", iti_loc_of(['name' => 'The Z Hotel Zanzibar', 'description_en' => "Zanzibar's Nungwi Beach, … Nungwi's best"]), 'Nungwi');
$eq('name before description', iti_loc_of(['name' => 'Turaco Nungwi Resort', 'description_en' => 'near Kendwa']), 'Nungwi');
$eq('several places = not known', iti_loc_of(['name' => 'X', 'description_en' => 'between Paje and Jambiani']), null);
$eq('set by hand wins', iti_loc_of(['locality' => 'paje', 'name' => 'X', 'description_en' => 'between Paje and Jambiani']), 'Paje');
$eq('Stone Town only as a reference', iti_loc_of(['name' => 'Wellworth Zanzibar', 'description_en' => '20 minutes from Stone Town']), null);
$eq('island in the name', iti_loc_of(['name' => 'andBeyond Mnemba Island', 'description_en' => 'off Matemwe']), 'Mnemba Island');
$eq('atoll nearby', iti_loc_of(['name' => 'Zanzibar Pearl', 'description_en' => 'in Matemwe, close to the Mnemba Atoll']), 'Matemwe');
$eq('mainland lodge', iti_loc_of(['name' => 'Marera Valley Lodge', 'description_en' => 'In Karatu']), null);

// Swap
$eq('capitals', iti_loc_swap('KIWENGWA BEACH', 'Kiwengwa', 'Nungwi'), 'NUNGWI BEACH');
$eq('already named', iti_loc_swap('Kiwengwa - Nungwi', 'Kiwengwa', 'Nungwi'), 'Kiwengwa - Nungwi');
$eq('stale title kept out', iti_loc_keep('Kiwengwa - Home', 'Nungwi - Home'), 'Nungwi - Home');
$eq('own edit saved', iti_loc_keep('Relax in Kiwengwa', 'Nungwi - Home'), 'Relax in Kiwengwa');

// Program: Karatu, 2 beach nights, departure
$D = function (int $n, string $t, ?string $loc, bool $night, int $dest, string $narr = '') {
    return ['id' => $n, 'day_number' => $n, 'day_title_en' => $t, 'day_title_it' => $t, 'narrative_en' => $narr, '_loc' => $loc, '_night' => $night, '_dest' => $dest];
};
$prog = ['subtitle_en' => 'Arusha - Karatu - Kiwengwa'];
$p = iti_loc_plan([$D(1, 'Karatu', null, true, 1), $D(2, 'Karatu - Kiwengwa', 'Nungwi', true, 24, 'Transfer to the Kiwengwa coast'),
                   $D(3, 'Kiwengwa', 'Nungwi', true, 24), $D(4, 'Kiwengwa - Home', null, false, 0)], $prog, ['Kiwengwa']);
$eq('all changed: titles', array_column($p['days'], 'day_title_it'), ['Karatu - Nungwi', 'Nungwi', 'Nungwi - Home']);
$eq('all changed: subtitle', $p['program'], ['subtitle_en' => 'Arusha - Karatu - Nungwi']);
$eq('narrative only flagged', $p['check'], ['day 2 text: Kiwengwa']);

$p = iti_loc_plan([$D(1, 'Karatu', null, true, 1), $D(2, 'Karatu - Kiwengwa', 'Nungwi', true, 24),
                   $D(3, 'Kiwengwa', 'Kiwengwa', true, 24), $D(4, 'Kiwengwa - Home', null, false, 0)], $prog, ['Kiwengwa']);
$eq('one night changed: only its title', array_map(function ($d) { return $d['day_title_en']; }, $p['days']), [2 => 'Karatu - Nungwi']);
$eq('one night changed: subtitle stays', $p['program'], []);

$p = iti_loc_plan([$D(1, 'Karatu - Kiwengwa', null, true, 24), $D(2, 'Kiwengwa - Home', null, false, 0)], $prog, ['Kiwengwa']);
$eq('new lodge not known: nothing swapped', [$p['days'], $p['program']], [[], []]);
$eq('new lodge not known: flagged', $p['check'], ['day 1 title: Kiwengwa', 'day 2 title: Kiwengwa', 'subtitle: Kiwengwa']);

$p = iti_loc_plan([$D(1, 'Nungwi', 'Nungwi', true, 24), $D(2, 'Kiwengwa - Karatu', null, true, 1)], $prog, ['Kiwengwa']);
$eq('beach before the safari: leaving title', $p['days'][2]['day_title_en'] ?? null, 'Nungwi - Karatu');

// Database: "Save all days" day by day, last night first (sqlite)
if (extension_loaded('pdo_sqlite')) {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec("CREATE TABLE iti_lodges (id INTEGER, name TEXT, destination_id INTEGER, description_en TEXT);
               CREATE TABLE iti_programs (id INTEGER, subtitle_en TEXT);
               CREATE TABLE iti_program_days (id INTEGER, program_id INTEGER, day_number INTEGER, day_title_en TEXT, end_lodge_id INTEGER, end_lodge_custom TEXT);
               INSERT INTO iti_lodges VALUES (55, 'Mvuvi', 24, 'in Kiwengwa'), (63, 'The Z Hotel', 24, 'Nungwi Beach');
               INSERT INTO iti_programs VALUES (1, 'Karatu - Kiwengwa');
               INSERT INTO iti_program_days VALUES (11,1,1,'Karatu - Kiwengwa',55,NULL),(12,1,2,'Kiwengwa',55,NULL),(13,1,3,'Kiwengwa - Home',NULL,NULL)");
    $titles = function () use ($db) { return $db->query('SELECT day_title_en FROM iti_program_days ORDER BY id')->fetchAll(PDO::FETCH_COLUMN); };
    $dry = iti_loc_sync($db, 1, ['Kiwengwa'], false, [12 => ['end_lodge_id' => 63]]);
    $eq('dry run plans', $dry['titles'], [3]);
    $eq('dry run writes nothing', $titles(), ['Karatu - Kiwengwa', 'Kiwengwa', 'Kiwengwa - Home']);
    foreach ([12, 11] as $day) {
        $old = iti_loc_night($db, 55, null);
        $db->exec("UPDATE iti_program_days SET end_lodge_id = 63 WHERE id = $day");
        iti_loc_sync($db, 1, [$old]);
    }
    $eq('saved in any order', $titles(), ['Karatu - Nungwi', 'Nungwi', 'Nungwi - Home']);
    $eq('saved subtitle', $db->query('SELECT subtitle_en FROM iti_programs')->fetchColumn(), 'Karatu - Nungwi');
} else echo "SKIP database part (no pdo_sqlite)\n";

echo $fail ? "\n$fail FAILED\n" : "\nAll passed\n";
exit($fail ? 1 : 0);

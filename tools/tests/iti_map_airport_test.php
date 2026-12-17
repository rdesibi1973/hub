<?php
/**
 * Start / end airport of the itinerary map, from a transfer text or a catalogue route.
 * No DB, no server: php tools/tests/iti_map_airport_test.php   (exit code 1 on a failure)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../modules/iti/includes/iti_map_airports.php';

$fail = 0;
$eq = function (string $name, $got, $want) use (&$fail) {
    $ok = $got === $want;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : '   got ' . json_encode($got) . ', want ' . json_encode($want)) . "\n";
    if (!$ok) $fail++;
};
// "JRO", "JRO/ARK" (two alternatives) or null.
$air = function (?array $p): ?string { return $p ? implode('/', array_merge([$p['code']], array_column($p['alt'] ?? [], 'code'))) : null; };
$txt = function (string $t, ?string $from, ?string $to) use ($eq, $air) {
    $eq($t, [$air(iti_text_airport($t, 'from')), $air(iti_text_airport($t, 'to'))], [$from, $to]);
};

// Arusha Airport in the five languages, both word orders; the town and the national park are never it.
$txt('Karatu – Aeroporto di Arusha, circa 3 ore', null, 'ARK');
$txt('Karatu – Arusha Airport, about 3 hours', null, 'ARK');
$txt("Karatu – Aéroport d'Arusha, environ 3 heures", null, 'ARK');
$txt('Karatu – aéroport d’Arusha, environ 3 heures', null, 'ARK');
$txt('Karatu – Aeropuerto de Arusha, aprox. 3 horas', null, 'ARK');
$txt('Karatu – Flughafen Arusha, ca. 3 Stunden', null, 'ARK');
$txt('Karatu – Arusha-Flughafen', null, 'ARK');
$txt('Karatu – Arusha aeroporto', null, 'ARK');
$txt('Arusha – Arusha Airport', null, 'ARK');
$txt('Karatu – Arusha, circa 3 ore', null, null);
$txt('Karatu – Arusha National Park 3 ore circa di trasferimento.', null, null);
$txt('Lake Manyara – Airport Planet Lodge, circa 3 ore', null, null);
$txt('Arusha aeroporto del Kilimanjaro', 'JRO', 'JRO');

// Lake Manyara Airport; the park alone is not it.
$txt('The Highlands – aérodrome de Lake Manyara, environ 3 heures de route', null, 'LKY');
$txt('Serengeti – Aeroporto del Lago Manyara', null, 'LKY');
$txt('Karatu – Manyara Airstrip', null, 'LKY');
$txt('Karatu – Lago Manyara 30 minuti circa di trasferimento.', null, null);

// Kilimanjaro / Zanzibar spelled in French, German, Spanish.
$txt('Aéroport du Kilimandjaro – Arusha, environ 1 heure', 'JRO', null);
$txt('Flughafen Kilimandscharo – Arusha, ca. 1 Stunde', 'JRO', null);
$txt('Stone Town – Aeropuerto de Zanzíbar, aprox. 30 minutos', null, 'ZNZ');
$txt('Stone Town – Flughafen Sansibar, ca. 30 Minuten', null, 'ZNZ');

// Only the first / last place counts, not an airport in the middle or at the other end.
$txt('Aeroporto del Kilimanjaro – Arusha, circa 1 ora', 'JRO', null);
$txt('Karatu – Arusha – Aeroporto del Kilimanjaro, circa 3 ore', null, 'JRO');
$txt('Karatu – Arusha circa 3 ore, Arusha – Aeroporto del Kilimanjaro circa 1 ora.', null, 'JRO');
$txt('Arusha Airport – Arusha Explorers Lodge (hot lunch) – Kilimanjaro Airport', 'ARK', 'JRO');
$txt('Aeroporto di Arusha – Arusha Explorers Lodge, circa 30 minuti.', 'ARK', null);
$txt('Karatu – lago Manyara – aeroporto di Arusha, circa 2 ore di trasferimento.', null, 'ARK');
$txt('Karatu – Arusha / Kilimanjaro Airport, about 3 hours', null, 'JRO');
$txt('Karatu-Arusha-Kilimanjaro 3 ore circa di trasferimento.', null, 'JRO');

// No dash between the places: "from … to …", the dash before the distance is not a place.
$txt('Trasferimento su strada da Karatu a Arusha Airport — circa 140 km, 3 h.', null, 'ARK');
$txt('Trasferimento su strada da Kilimanjaro International Airport a Arusha Town — circa 50 km, 1 h 30 min.', 'JRO', null);
$txt('Road transfer from Arusha Airport to Karatu', 'ARK', null);
$txt("Trasferimento dall'aeroporto di Arusha a Karatu", 'ARK', null);
$txt("Transfert de l'aéroport d'Arusha à Karatu", 'ARK', null);
$txt('Transfer vom Flughafen Arusha nach Karatu', 'ARK', null);
$txt("Karatu – rientro a valle e trasferimento all'aeroporto di Arusha", null, 'ARK');   // "a" does not cut when there is a dash

// Two airports as alternatives: the pin is the first, the legend names both.
$txt('Aeroporto del Kilimanjaro o di Arusha – Karatu, circa 3 ore', 'JRO/ARK', null);
$txt('Aeroporto di Arusha o del Kilimanjaro – Karatu', 'ARK/JRO', null);
$txt('Kilimanjaro or Arusha Airport – Karatu, about 3 hours', 'JRO/ARK', null);
$txt('Kilimanjaro Airport (JRO) or Arusha Airport (ARK) – Karatu', 'JRO/ARK', null);
$txt("Aéroport du Kilimandjaro ou d'Arusha – Karatu", 'JRO/ARK', null);
$txt('Aeropuerto del Kilimanjaro o de Arusha – Karatu', 'JRO/ARK', null);
$txt('Flughafen Kilimandscharo oder Arusha – Karatu', 'JRO/ARK', null);
$txt('Karatu – Aeroporto di Arusha o del Kilimanjaro', null, 'ARK/JRO');
$txt('Aeroporto del Kilimanjaro o Arusha – Karatu', 'JRO', null);             // may be the town
$txt('Aeroporto del Kilimanjaro o di Arusha Città – Karatu', 'JRO', null);

// Catalogue destinations: airports / airstrips only; own coordinates when the code is not in the list.
$d = function (string $code, string $region, $lat = null, $lng = null): array {
    return ['code' => $code, 'region' => $region, 'dest_type' => null, 'name_en' => $code . ' name', 'latitude' => $lat, 'longitude' => $lng];
};
$eq('dest ARK', $air(iti_dest_airport($d('ARK', 'Airports', '-3.3678', '36.6334'))), 'ARK');
$eq('dest Arusha town', iti_dest_airport($d('ARU', 'Cities', '-3.37', '36.68')), null);
$eq('dest Kogatende: own coordinates', iti_dest_airport($d('KGT', 'Airstrips', '-1.568396', '34.886933')),
    ['code' => 'KGT', 'name' => 'KGT name', 'lat' => -1.568396, 'lng' => 34.886933]);
$eq('dest airstrip without position', iti_dest_airport($d('NDU', 'Airstrips')), null);
$eq('dest missing', iti_dest_airport(null), null);
$eq('flight code', $air(iti_match_airport('', 'znz')), 'ZNZ');

// Flights of the same day: the pin follows a flight that goes on from the transfer's airport.
$f = function (string $from, string $to, ?string $fc = null, ?string $tc = null): array {
    return ['from_airport' => $from, 'to_airport' => $to, 'from_code' => $fc, 'to_code' => $tc, 'flight_label' => "$from → $to"];
};
$free = ['from_airport' => null, 'to_airport' => null, 'from_code' => null, 'to_code' => null, 'flight_custom' => 'Volo Arusha - Zanzibar'];
$ark = iti_map_airport('ARK'); $jro = iti_map_airport('JRO');
$eq('last day: ARK + Arusha → Zanzibar (codes)', $air(iti_airport_with_flights($ark, [$f('Arusha', 'Zanzibar', 'ARK', 'ZNZ')], 'to')), 'ZNZ');
$eq('last day: ARK + Arusha → Dar (names)', $air(iti_airport_with_flights($ark, [$f('Arusha', 'Dar es Salaam')], 'to')), 'DAR');
$eq('last day: ARK + free text flight', $air(iti_airport_with_flights($ark, [$free], 'to')), 'ZNZ');
$eq('first day: Zanzibar → Arusha + ARK', $air(iti_airport_with_flights($ark, [$f('Zanzibar', 'Arusha')], 'from')), 'ZNZ');
$eq('first day: JRO, flight out later', $air(iti_airport_with_flights($jro, [$f('Arusha', 'Zanzibar', 'ARK', 'ZNZ')], 'from')), 'JRO');
$eq('last day: flight in, then transfer to JRO', $air(iti_airport_with_flights($jro, [$f('Seronera', 'Arusha', 'SEU', 'ARK')], 'to')), 'JRO');
$eq('flight only', $air(iti_airport_with_flights(null, [$f('Arusha', 'Zanzibar', 'ARK', 'ZNZ')], 'to')), 'ZNZ');
$eq('no flight', $air(iti_airport_with_flights($ark, [], 'to')), 'ARK');

echo $fail ? "\n$fail FAILED\n" : "\nAll passed\n";
exit($fail ? 1 : 0);

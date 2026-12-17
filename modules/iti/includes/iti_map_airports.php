<?php
/**
 * iti_map_airports.php — which airport a transfer / flight text or a catalogue route starts from or
 * ends at: the start / end pins of the itinerary map (iti_day_airport() in iti_functions.php).
 * Pure functions, no DB (tools/tests/iti_map_airport_test.php).
 *
 * Texts come in the programme language (it, en, fr, es, de). "Arusha" and "Manyara" alone are the
 * town and the park, never their airport: these two need an airport word next to them.
 */

/** Known airports used for the trip start/end pins: IATA => [lat, lng, name]. */
function iti_map_airports(): array {
    return [
        'JRO' => [-3.4294, 37.0745, 'Kilimanjaro International Airport'],
        'ARK' => [-3.3677, 36.6333, 'Arusha Airport'],
        'ZNZ' => [-6.2220, 39.2249, 'Zanzibar Airport'],
        'DAR' => [-6.8781, 39.2026, 'Dar es Salaam Airport'],
        'MWZ' => [-2.4444, 32.9327, 'Mwanza Airport'],
        'SEU' => [-2.4581, 34.8222, 'Seronera Airstrip'],
        'LKY' => [-3.3763, 35.8183, 'Lake Manyara Airport'],
    ];
}

/** A known airport as a map point ['code','name','lat','lng'], or null. */
function iti_map_airport(string $code): ?array {
    $a = iti_map_airports()[$code] ?? null;
    return $a ? ['code' => $code, 'name' => $a[2], 'lat' => $a[0], 'lng' => $a[1]] : null;
}

/**
 * The known airports named in a text, in text order, each once:
 * [['code', 'from' => byte offset, 'to' => byte offset after it], …].
 */
function iti_airports_in_text(string $text): array {
    $romance  = 'aeroporto|aéroport|aeroport|aeropuerto|aérodrome|aerodrome|aeródromo|aerodromo|pista';
    $germanic = 'flughafen|flugplatz|landepiste';
    $prep     = "(?:(?:dello|della|del|di|de|du|von|vom)\s+(?:la\s+)?|d['’]\s*)?";
    // Airport word before ("Aeroporto di Arusha", "Aéroport d'Arusha", "Flughafen Arusha") or after the
    // name ("Arusha Airport", "Arusha-Flughafen"; "Arusha aeroporto", not "Arusha aeroporto del Kilimanjaro").
    $worded = function (string $place) use ($romance, $germanic, $prep): string {
        return "(?:\b(?:$romance|$germanic)\s+$prep$place\b"
             . "|\b$place(?:\s+|-)(?:airport|airstrip|$germanic)\b"
             . "|\b$place\s+(?:$romance)\b(?!\s+(?:del|di|de|du|kiliman)\b|\s+d['’]|\s+kiliman))";
    };
    $patterns = [
        'JRO' => ['\bJRO\b', 'i:kiliman(?:jaro|djaro|dscharo)'],
        'ARK' => ['\bARK\b', 'i:' . $worded('arusha')],
        'ZNZ' => ['\bZNZ\b', 'i:zanz[ií]bar|sansibar|abeid amani'],
        'DAR' => ['\bDAR\b(?!\s+ES\b)', 'i:dar[ -]es[ -]sala+m|julius nyerere|nyerere'],
        'MWZ' => ['\bMWZ\b', 'i:mwanza'],
        'SEU' => ['\bSEU\b', 'i:seronera'],
        'LKY' => ['\bLKY\b', 'i:' . $worded('(?:(?:lago|lake|lac)\s+)?manyara')],
    ];
    $hits = [];
    foreach ($patterns as $code => $list) {
        foreach ($list as $p) {
            $ci = strncmp($p, 'i:', 2) === 0;
            if (!preg_match_all('~' . ($ci ? substr($p, 2) : $p) . '~u' . ($ci ? 'i' : ''), $text, $m, PREG_OFFSET_CAPTURE)) continue;
            foreach ($m[0] as $x) $hits[] = ['code' => $code, 'from' => $x[1], 'to' => $x[1] + strlen($x[0])];
        }
    }
    // "Aeroporto del Kilimanjaro o di Arusha": the airport word stands for both. The preposition is required
    // ("… o Arusha" may be the town), except in German, which has none ("Flughafen Kilimandscharo oder Arusha").
    // A capital after the name = something else there ("… o di Arusha Città").
    if (preg_match("~\b(?:(?:$romance)\s[^–—→,;]*?\s(?:o|od|ou|u)\s+(?:del\s+|di\s+|de\s+|du\s+|d['’]\s*)"
                 . "|(?:$germanic)\s[^–—→,;]*?\soder\s+(?:von\s+)?)"
                 . "(?:(arusha)|(?:(?:lago|lake|lac)\s+)?(manyara))\b(?!\s+(?-i:\p{Lu}))~iu", $text, $m, PREG_OFFSET_CAPTURE)) {
        $x = !empty($m[2][0]) ? $m[2] : $m[1];
        $hits[] = ['code' => !empty($m[2][0]) ? 'LKY' : 'ARK', 'from' => $x[1], 'to' => $x[1] + strlen($x[0])];
    }
    usort($hits, function ($a, $b) { return $a['from'] <=> $b['from'] ?: $b['to'] <=> $a['to']; });
    $out = [];
    foreach ($hits as $h) {
        if (!isset($out[$h['code']])) $out[$h['code']] = $h;
        elseif ($out[$h['code']]['to'] < $h['to'] && count($out) === 1) $out[$h['code']]['to'] = $h['to'];   // "Kilimanjaro Airport (JRO)"
    }
    return array_values($out);
}

/**
 * The airport of a text (or explicit IATA code) as a map point, or null. Two airports given as
 * alternatives ("JRO or Arusha Airport"): the point is the first one, the other goes in 'alt' => [point].
 */
function iti_match_airport(?string $text, ?string $code = null): ?array {
    if ($code && ($p = iti_map_airport(strtoupper(trim($code))))) return $p;
    $text = (string)$text;
    $hits = iti_airports_in_text($text);
    if (!$hits) return null;
    $p = iti_map_airport($hits[0]['code']);
    if (count($hits) === 2) {
        // Alternatives only when nothing but "or" (and airport words) stands between the two names.
        $mid = strtolower(substr($text, $hits[0]['to'], max(0, $hits[1]['from'] - $hits[0]['to'])));
        $words = preg_split('~[^\p{L}/]+~u', $mid, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $noise = ['international', 'internazionale', 'internacional', 'airport', 'airstrip', 'aeroporto', 'aéroport', 'aeroport', 'aeropuerto',
                  'flughafen', 'the', 'il', 'lo', 'la', 'le', 'el', 'l', 'der', 'dem', 'den', 'di', 'del', 'de', 'du', 'd', 'von', 'vom',
                  'from', 'da', 'dal', 'dall', 'at', 'jro', 'ark', 'znz', 'dar', 'mwz', 'seu', 'lky'];
        $words = array_values(array_diff($words, $noise));
        if (count($words) === 1 && in_array($words[0], ['o', 'od', 'or', 'ou', 'oder', 'u', '/'], true)) $p['alt'] = [iti_map_airport($hits[1]['code'])];
    }
    return $p;
}

/**
 * A transfer text → its places in order ("Karatu – Arusha – Aeroporto del Kilimanjaro, circa 3 ore" → 3).
 * Dashes and arrows first; only a text without them is cut at "from … to …" ("a" / "to" inside a name or a
 * sentence would cut in the wrong place). One element = direction not known.
 */
function iti_transfer_places(string $text): array {
    $text = trim($text);
    $isTime = function (string $s): bool {   // "— circa 140 km, 3 h."
        return (bool)preg_match('~^(?:circa|about|approx\.?|ca\.?|environ|aprox\.?|etwa|[\~≈])?\s*\d~iu', $s);
    };
    $clean = function (array $parts) use ($isTime): array {
        return array_values(array_filter(array_map('trim', $parts), function ($s) use ($isTime) { return $s !== '' && !$isTime($s); }));
    };
    $parts = $clean(preg_split('~\s*(?:→|=>|->|–|—)\s*|\s+-\s+~u', $text) ?: [$text]);
    if (count($parts) > 1) return $parts;
    $one = $parts[0] ?? $text;
    // "Karatu-Arusha-Kilimanjaro 3 ore" ("Arusha-Flughafen" is one name).
    $h = explode('-', $one);
    if (count($h) > 1) {
        $ok = true;
        foreach ($h as $x) if (!preg_match('~^\p{Lu}\p{L}{2,}~u', $x) || preg_match('~^(?:airport|airstrip|flughafen|flugplatz|landepiste)~iu', $x)) $ok = false;
        if ($ok) return $h;
    }
    $to = "\s+(?:(?:to|a|ad|al|alla|allo|à|au|aux|nach|zum|zur|hasta)\s+|all['’]\s*)(?!\d)(.+)$";
    if (preg_match("~\b(?:(?:from|da|dal|dalla|dallo|de|del|du|depuis|desde|von|vom)\s+|dall['’]\s*)(.+?)$to~iu", $one, $m)
        || preg_match("~^(.+?)$to~iu", $one, $m)) return [trim($m[1]), trim($m[2])];
    return [$one];
}

/** The airport a transfer / flight text starts from ('from') or ends at ('to'), or null. */
function iti_text_airport(string $text, string $dir): ?array {
    $p = iti_transfer_places($text);
    return iti_match_airport($dir === 'from' ? $p[0] : $p[count($p) - 1]);
}

/** Origin ('from') or destination ('to') airport of a day flight row (iti_get_day_flights()), or null. */
function iti_flight_airport(array $f, string $dir): ?array {
    $label = (string)($f[$dir . '_airport'] ?? '');
    return iti_match_airport($label, $f[$dir . '_code'] ?? null)
        ?? ($label === '' ? iti_text_airport((string)($f['flight_custom'] ?? $f['flight_label'] ?? ''), $dir) : null);
}

/** Does this flight leave from / arrive at airport $code? In a flight "Arusha" and "Manyara" are the airports. */
function iti_flight_touches(array $f, string $dir, string $code): bool {
    if ($p = iti_flight_airport($f, $dir)) return $p['code'] === $code;
    $town = ['ARK' => 'arusha', 'LKY' => 'manyara'][$code] ?? null;
    if ($town === null) return false;
    $label = (string)($f[$dir . '_airport'] ?? '');
    if ($label === '') {
        $p = iti_transfer_places((string)($f['flight_custom'] ?? $f['flight_label'] ?? ''));
        if (count($p) < 2) return false;
        $label = $dir === 'from' ? $p[0] : $p[count($p) - 1];
    }
    return stripos($label, $town) !== false;
}

/**
 * Start / end airport of a day: the one of its transfer ($hit), moved along the day's flights when they go
 * on from there (last day: transfer to Arusha Airport, flight Arusha → Zanzibar = Zanzibar; first day: flight
 * Zanzibar → Arusha, transfer from Arusha Airport = Zanzibar). No transfer airport = the flights' own.
 */
function iti_airport_with_flights(?array $hit, array $flights, string $dir): ?array {
    if (!$flights) return $hit;
    $first = reset($flights); $last = end($flights);
    if ($hit && !($hit['code'] !== null && ($dir === 'to' ? iti_flight_touches($first, 'from', $hit['code']) : iti_flight_touches($last, 'to', $hit['code'])))) return $hit;
    return iti_flight_airport($dir === 'from' ? $first : $last, $dir) ?? $hit;
}

/**
 * The airport of a catalogue destination (iti_destinations row), or null when it is not an airport or
 * airstrip, or has no known position.
 */
function iti_dest_airport(?array $dest): ?array {
    if (!$dest) return null;
    if (($dest['dest_type'] ?? '') !== 'airport' && !in_array($dest['region'] ?? '', ['Airports', 'Airstrips', 'International'], true)) return null;
    $code = strtoupper(trim((string)($dest['code'] ?? '')));
    if ($p = iti_map_airport($code)) return $p;
    if (($dest['latitude'] ?? null) === null || ($dest['longitude'] ?? null) === null) return null;
    return ['code' => $code !== '' ? $code : null, 'name' => (string)$dest['name_en'], 'lat' => (float)$dest['latitude'], 'lng' => (float)$dest['longitude']];
}

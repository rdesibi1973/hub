<?php
/**
 * iti_transfer_service.php — road transfers of the ITI programmes from the catalogue
 * (iti_transfer_routes), in every language. Independent of iti_functions.php (loaded by
 * iti_texts.php, so the Agent API has it too).
 *
 * A day transfer (iti_day_transfers row) is either
 *   - linked: transfer_route_id → the route; it prints the route's label in the document
 *     language (label_<lang> when written, else generated: short place names + via-point +
 *     duration, "Karatu – Ngorongoro – Serengeti, circa 3 ore"); game_drive = 1 adds "with a game
 *     drive on the way" and leaves the time out. `description` keeps the label in the programme
 *     language (for the editor and old code);
 *   - free text: `description` in the programme language, `description_<lang>` translations.
 *
 * Also: the "shared arrival transfer" sentence, never printed on a private safari (10 Nov 2026).
 */

const ITI_TR_LANGS = ['en', 'it', 'fr', 'es', 'de'];

/**
 * Columns added lazily (MySQL: no ADD COLUMN IF NOT EXISTS): iti_transfer_routes.via_destination +
 * label_<lang>, iti_day_transfers.transfer_route_id + game_drive (+ description_<lang>). DDL commits:
 * call it outside transactions.
 */
function iti_tr_schema(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $want = [
        'iti_transfer_routes' => ['via_destination' => 'INT UNSIGNED NULL DEFAULT NULL'],
        'iti_day_transfers'   => ['transfer_route_id' => 'INT UNSIGNED NULL DEFAULT NULL', 'game_drive' => 'TINYINT(1) NOT NULL DEFAULT 0',
                                  'own_arrangement' => 'TINYINT(1) NOT NULL DEFAULT 0'],
        'iti_day_flights'     => ['own_arrangement' => 'TINYINT(1) NOT NULL DEFAULT 0'],   // iti_oa_text() (17 Nov 2026)
        'iti_program_days'    => ['own_arrangement' => 'TINYINT(1) NOT NULL DEFAULT 0'],   // own-arrangement stay, iti_oa_day() (18 Nov 2026; already on the live DB)
    ];
    foreach (ITI_TR_LANGS as $l) $want['iti_transfer_routes']['label_' . $l] = 'VARCHAR(255) NULL DEFAULT NULL';
    foreach ($want as $table => $cols) {
        try {
            $have = [];
            foreach ($db->query('SHOW COLUMNS FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC) as $c) $have[$c['Field']] = true;
        } catch (PDOException $e) { continue; }
        foreach ($cols as $c => $def) {
            if (isset($have[$c])) continue;
            try { $db->exec("ALTER TABLE $table ADD COLUMN `$c` $def"); }
            catch (PDOException $e) { error_log('iti_tr_schema ' . $table . '.' . $c . ': ' . $e->getMessage()); }
        }
    }
    if (function_exists('iti_transfers_schema')) iti_transfers_schema($db);   // description_<lang> (iti_texts.php)
}

/** Destinations by id (names in every language, region, code), cached. */
function iti_tr_dests(PDO $db): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    foreach ($db->query('SELECT * FROM iti_destinations')->fetchAll(PDO::FETCH_ASSOC) as $r) $cache[(int)$r['id']] = $r;
    return $cache;
}

/** Route rows by id (all, active or not), cached; $refresh after a write. */
function iti_tr_routes(PDO $db, bool $refresh = false): array {
    static $cache = null;
    if ($cache !== null && !$refresh) return $cache;
    iti_tr_schema($db);
    $cache = [];
    foreach ($db->query('SELECT * FROM iti_transfer_routes')->fetchAll(PDO::FETCH_ASSOC) as $r) $cache[(int)$r['id']] = $r;
    return $cache;
}

/**
 * Short place name for a transfer line: "Parco Nazionale del Serengeti" → "Serengeti",
 * "Kilimanjaro International Airport" → "Kilimanjaro Airport", "Arusha Città" → "Arusha".
 */
function iti_tr_short_name(string $name, string $lang): string {
    $n = trim($name);
    if ($n === '') return '';
    $rules = [
        'en' => ['/\s+(National Park|Conservation Area|Game Reserve|Town)$/u', '/\s+International(?=\s+Airport)/u'],
        'it' => ["/^(Parco Nazionale|Area di Conservazione|Riserva)\s+(del|della|dello|dei|di|d')\s*/u", '/\s+Città$/u', '/\s+Internazionale/u'],
        'fr' => ["/^(Parc National|Zone de Conservation|Réserve)\s+(du|de la|des|de|d')\s*/u", '/\s+Ville$/u', '/\s+International/u'],
        'es' => ['/^(Parque Nacional|Área de Conservación|Reserva)\s+(del|de la|de los|de)\s*/u', '/\s+Ciudad$/u', '/\s+Internacional/u'],
        'de' => ['/-?(Nationalpark|Schutzgebiet|Wildreservat)$/u', '/\s+Stadt$/u', '/\bInternationaler\b/u'],
    ];
    foreach ($rules[$lang] ?? [] as $re) $n = trim((string)preg_replace('/\s{2,}/u', ' ', (string)preg_replace($re, '', $n)));
    if ($lang === 'de') {
        $n = (string)preg_replace('/^Lake-/u', 'Lake ', $n);                         // "Lake-Manyara" → "Lake Manyara" ("Eyasi-See" stays)
        $n = (string)preg_replace('/^(.+?)\s+Flughafen$/u', 'Flughafen $1', $n);     // "Kilimandscharo Flughafen" → "Flughafen Kilimandscharo"
    }
    return $n !== '' ? $n : trim($name);
}

/** "circa 1 ora e mezza" / "about 1.5 hours" / "environ 1 h 30" / "aprox. 1 hora y media" / "ca. 1,5 Stunden"; '' for 0. */
function iti_tr_duration_text(int $min, string $lang): string {
    if ($min <= 0) return '';
    $h = intdiv($min, 60); $m = $min % 60;
    switch ($lang) {
        case 'it':
            if ($h === 0) return 'circa ' . $m . ' minuti';
            $hs = $h === 1 ? '1 ora' : $h . ' ore';
            return 'circa ' . $hs . ($m === 0 ? '' : ($m === 30 ? ' e mezza' : ' e ' . $m . ' minuti'));
        case 'fr':
            if ($h === 0) return 'environ ' . $m . ' minutes';
            return 'environ ' . ($m === 0 ? ($h === 1 ? '1 heure' : $h . ' heures') : $h . ' h ' . sprintf('%02d', $m));
        case 'es':
            if ($h === 0) return 'aprox. ' . $m . ' minutos';
            $hs = $h === 1 ? '1 hora' : $h . ' horas';
            return 'aprox. ' . ($m === 0 ? $hs : ($m === 30 ? $hs . ' y media' : $h . ' h ' . $m . ' min'));
        case 'de':
            if ($h === 0) return 'ca. ' . $m . ' Minuten';
            return 'ca. ' . ($m === 0 ? ($h === 1 ? '1 Stunde' : $h . ' Stunden') : ($m === 30 ? $h . ',5 Stunden' : $h . ' Std. ' . $m . ' Min.'));
        default:
            if ($h === 0) return 'about ' . $m . ' minutes';
            return 'about ' . ($m === 0 ? ($h === 1 ? '1 hour' : $h . ' hours') : ($m === 30 ? $h . '.5 hours' : $h . ' h ' . $m . ' min'));
    }
}

/** ", with a game drive on the way" in each language. */
function iti_tr_game_drive_text(string $lang): string {
    $t = ['it' => 'con fotosafari lungo il percorso', 'en' => 'with a game drive on the way', 'fr' => 'avec safari photo en chemin',
          'es' => 'con safari fotográfico por el camino', 'de' => 'mit Pirschfahrt unterwegs'];
    return $t[$lang] ?? $t['en'];
}

/**
 * Own-arrangement flight / transfer (own_arrangement = 1 on the iti_day_flights / iti_day_transfers row,
 * 17 Nov 2026): the clients book it themselves. The documents print the route followed by this text;
 * vouchers leave the row out.
 */
function iti_oa_text(string $lang, bool $resume = true): string {
    $t = ['it' => ['a cura dei clienti, non incluso', 'i nostri servizi riprendono all’arrivo'],
          'en' => ['own arrangement, not included', 'our services resume on arrival'],
          'fr' => ['à la charge des clients, non inclus', 'nos services reprennent à l’arrivée'],
          'es' => ['por cuenta de los clientes, no incluido', 'nuestros servicios se reanudan a la llegada'],
          'de' => ['in Eigenregie, nicht inbegriffen', 'unsere Leistungen beginnen wieder bei der Ankunft']];
    $x = $t[$lang] ?? $t['en'];
    // The last day of the program: nothing resumes after it.
    return $resume ? $x[0] . ' — ' . $x[1] : $x[0];
}

/**
 * Own-arrangement stay (18 Nov 2026): a hotel the agency / clients book themselves. Flag
 * iti_program_days.own_arrangement = 1, set by the final from the Calc (alias without lodge, or a Calc
 * text with "own arrangement"), the API and the Hub editor. The documents print the hotel name followed
 * by iti_oa_stay_text(), with no meals and no room; vouchers leave the stay out.
 */
function iti_oa_stay_text(string $lang): string {
    $t = ['it' => 'organizzazione personale, non incluso', 'en' => 'own arrangement, not included',
          'fr' => 'à la charge des clients, non inclus', 'es' => 'por cuenta de los clientes, no incluido',
          'de' => 'in Eigenregie, nicht inbegriffen'];
    return $t[$lang] ?? $t['en'];
}

/**
 * The own-arrangement words in a Calc / hotel text, typos included ("OWN ARRANGMENT", "own arangement", "own arrang."):
 * 1 Dec 2026, a Calc's "MAHARAJA BOUTIQUE HOTEL OWN ARRANGMENT" was taken for a lodge missing from the Hub.
 */
const ITI_OA_WORDS = 'own[\s_-]*arr?ang\w*\.?|organizzazione\s+personale';

/** Does this hotel text say own arrangement? ("Riu Palace Nungwi - own arrangement", "… (organizzazione personale)") */
function iti_oa_text_says(string $txt): bool {
    return (bool)preg_match('/' . ITI_OA_WORDS . '/iu', $txt);
}

/**
 * Is this day's night an own-arrangement stay? The flag, else (programs made before 18 Nov 2026) the
 * hotel text: exact "Own Arrangement" or a text naming it, with no lodge from the catalogue.
 */
function iti_oa_day(array $d): bool {
    if (!empty($d['own_arrangement'])) return true;
    if (!empty($d['end_lodge_id'])) return false;
    return iti_oa_text_says(trim((string)($d['end_lodge_custom'] ?? '')));
}

/** The hotel name without the own-arrangement words: "SEACLUB … BEACH - own arrangement" → "SEACLUB … BEACH"; "Own Arrangement" → ''. */
function iti_oa_hotel_name(string $txt): string {
    $n = preg_replace('/\s*[-–—,:(\[]*\s*(' . ITI_OA_WORDS . ')\s*[)\]]*\s*$/iu', '', trim($txt));
    return trim((string)$n, " \t-–—,:");
}

/**
 * Label of route $route (row or id) in $lang → ['text', 'duration' (time phrase, '' with a game drive),
 * 'missing' => [destination ids without a name in $lang]]. label_<lang> wins when written; otherwise
 * the short place names (from – via – to) and the duration. Never another language: a place without
 * its name in $lang gives text '' and its id in 'missing'.
 */
function iti_tr_label(PDO $db, $route, string $lang, bool $gameDrive = false): array {
    if (!is_array($route)) $route = iti_tr_routes($db)[(int)$route] ?? null;
    $out = ['text' => '', 'duration' => '', 'missing' => []];
    if (!$route) return $out;
    $dur = $gameDrive ? '' : iti_tr_duration_text((int)($route['duration_min'] ?? 0), $lang);
    $out['duration'] = $dur;
    $gd = $gameDrive ? iti_tr_game_drive_text($lang) : '';
    $own = trim((string)($route['label_' . $lang] ?? ''));
    if ($own !== '') {
        $out['text'] = $own . ($gd !== '' && mb_stripos($own, $gd) === false ? ', ' . $gd : '');
        return $out;
    }
    $dests = iti_tr_dests($db);
    $ids = array_values(array_filter([(int)$route['from_destination'], (int)($route['via_destination'] ?? 0), (int)$route['to_destination']]));
    $full = []; $short = [];
    foreach ($ids as $id) {
        $n = trim((string)($dests[$id]['name_' . $lang] ?? ''));
        if ($n === '') { $out['missing'][] = $id; continue; }
        $full[] = $n; $short[] = iti_tr_short_name($n, $lang);
    }
    if ($out['missing']) return $out;
    // "Arusha – Arusha" (town → national park): the full names where two short ones are the same.
    for ($i = 1; $i < count($short); $i++) {
        if (mb_strtolower($short[$i]) === mb_strtolower($short[$i - 1])) { $short[$i - 1] = $full[$i - 1]; $short[$i] = $full[$i]; }
    }
    $tail = $gd !== '' ? $gd : $dur;
    $out['text'] = implode(' – ', $short) . ($tail !== '' ? ', ' . $tail : '');
    return $out;
}

/** The label in every language (generated or written): [lang => text]. */
function iti_tr_labels(PDO $db, $route, bool $gameDrive = false): array {
    $o = [];
    foreach (ITI_TR_LANGS as $l) $o[$l] = iti_tr_label($db, $route, $l, $gameDrive)['text'];
    return $o;
}

/**
 * Text of one day transfer row in $lang → ['text', 'duration', 'missing' => [['type', 'id', 'name', 'field']…]].
 * Linked → the route label; free text → description_<lang>, else `description` only when $lang is the
 * programme language ($srcLang); a free text not translated into $lang prints nothing and is reported.
 */
function iti_tr_row_text(PDO $db, array $t, string $lang, string $srcLang, bool $lastDay = false): array {
    $r = iti_tr_row_text_base($db, $t, $lang, $srcLang);
    // Own arrangement: "<route> · own arrangement, not included — …", no transfer time for the day.
    if (!empty($t['own_arrangement']) && $r['text'] !== '') { $r['text'] .= ' · ' . iti_oa_text($lang, !$lastDay); $r['duration'] = ''; }
    return $r;
}

function iti_tr_row_text_base(PDO $db, array $t, string $lang, string $srcLang): array {
    $rid = (int)($t['transfer_route_id'] ?? 0);
    if ($rid && isset(iti_tr_routes($db)[$rid])) {
        $L = iti_tr_label($db, $rid, $lang, !empty($t['game_drive']));
        $miss = [];
        foreach ($L['missing'] as $did) {
            $d = iti_tr_dests($db)[$did] ?? [];
            $miss[] = ['type' => 'destination', 'id' => $did, 'name' => (string)($d['name_en'] ?? ''), 'field' => 'name_' . $lang];
        }
        return ['text' => $L['text'], 'duration' => $L['duration'], 'missing' => $miss];
    }
    $desc = trim((string)($t['description'] ?? ''));
    $tx = trim((string)($t['description_' . $lang] ?? ''));
    if ($tx === '' && $lang === $srcLang) $tx = $desc;
    if ($tx === '' && $desc !== '') {
        return ['text' => '', 'duration' => '', 'missing' => [['type' => 'transfer', 'id' => (int)($t['id'] ?? 0), 'name' => $desc, 'field' => 'description_' . $lang]]];
    }
    return ['text' => $tx, 'duration' => '', 'missing' => []];
}

/** Active routes for a picker / the API: id, from, via, to, duration, labels [lang => text]. */
function iti_tr_routes_list(PDO $db): array {
    $dests = iti_tr_dests($db);
    $out = [];
    foreach (iti_tr_routes($db) as $id => $r) {
        if (empty($r['is_active'])) continue;
        $out[] = [
            'id' => $id,
            'from_destination' => (int)$r['from_destination'], 'from_name' => (string)($dests[(int)$r['from_destination']]['name_en'] ?? ''),
            'via_destination' => !empty($r['via_destination']) ? (int)$r['via_destination'] : null,
            'via_name' => !empty($r['via_destination']) ? (string)($dests[(int)$r['via_destination']]['name_en'] ?? '') : null,
            'to_destination' => (int)$r['to_destination'], 'to_name' => (string)($dests[(int)$r['to_destination']]['name_en'] ?? ''),
            'duration_min' => (int)$r['duration_min'], 'distance_km' => $r['distance_km'] !== null ? (int)$r['distance_km'] : null,
            'road_type' => $r['road_type'],
            'labels' => iti_tr_labels($db, $r),
            'own_labels' => array_filter(array_combine(ITI_TR_LANGS, array_map(function ($l) use ($r) { return trim((string)($r['label_' . $l] ?? '')); }, ITI_TR_LANGS)), 'strlen'),
        ];
    }
    usort($out, function ($a, $b) { return strcmp($a['from_name'] . $a['to_name'], $b['from_name'] . $b['to_name']); });
    return $out;
}

/** Both ends in a park / reserve: a game drive on the way makes sense (editor options). */
function iti_tr_is_park_route(PDO $db, array $r): bool {
    $d = iti_tr_dests($db);
    $park = function ($id) use ($d) {
        $x = $d[(int)$id] ?? null;
        return $x && (($x['region'] ?? '') === 'National Parks' || in_array($x['code'] ?? '', ['NDT', 'SNPC', 'SNPN', 'OLD'], true));
    };
    return $park($r['from_destination']) && $park($r['to_destination']);
}

// ── Free text → catalogue route (1 Dec 2026) ───────────────────────────────
// Samples / programs made before the catalogue carry transfers as text ("Aeroporto del Kilimanjaro – Arusha
// 1 ora di trasferimento.", "Karatu-Arusha-Kilimanjaro 3 ore circa di trasferimento."). The final from the
// Calc and iti_create_personal link them to a route when the text names its places without doubt
// (iti_tr_link_free_texts()); the others are listed as warnings, never guessed.

/** The places part of a transfer text: duration, "di trasferimento", "Road transfer from … to …" wording removed. */
function iti_tr_clean_text(string $txt): string {
    $t = trim(preg_replace('/\s+/u', ' ', $txt));
    if (preg_match('/^(?:road transfer|trasferimento(?: su strada)?|transfert(?: routier)?|traslado(?: por carretera)?|straßentransfer|transfer)\s+(?:from|da|de|du|von)\s+(.+?)\s+(?:to|a|à|al|nach)\s+(.+)$/iu', $t, $m)) {
        $t = $m[1] . ' – ' . $m[2];
    }
    $t = (string)preg_replace('/\s*,\s*(?:with|con|avec|mit)\b.*$/iu', '', $t);   // ", with a game drive on the way" / ", con fotosafari …"
    $t = (string)preg_replace('/[\s,;:(–—-]*\b(?:circa|about|approx\.?|approximately|ca\.?|environ|aprox\.?|etwa)?\s*\d+(?:[.,]\d+)?(?:\s*[-–]\s*\d+(?:[.,]\d+)?)?\s*(?:ore|ora|h|hr|hrs|hours?|minuti|min|mins|minutes?|heures?|horas?|stunden?|std\.?|km)\b.*$/iu', '', $t);
    $t = (string)preg_replace('/[\s,;(–—-]*\b(?:circa|about|approx\.?|environ|aprox\.?|ca\.?)\s*$/iu', '', $t);
    $t = (string)preg_replace('/\s*\b(?:di trasferimento|trasferimento|transfer|transfert|traslado)\b\.?\s*$/iu', '', $t);
    return trim($t, " \t.,;:–—-");
}

/** "A – B – C" / "A → B" / "A-B-C" (hyphens between capitalised names) → ['A', 'B', 'C']. */
function iti_tr_split_places(string $clean): array {
    $parts = preg_split('/\s*(?:–|—|→|->)\s*|\s+-\s+|\s+to\s+/u', $clean);
    if (count($parts) === 1 && preg_match('/\p{L}-\p{Lu}/u', $clean)) {
        $h = explode('-', $clean);
        $ok = true;
        foreach ($h as $x) if (!preg_match('/^\s*\p{Lu}\p{L}{2,}/u', $x)) { $ok = false; break; }
        if ($ok) $parts = $h;
    }
    return array_values(array_filter(array_map('trim', $parts), 'strlen'));
}

/** Lower case, no accents, no punctuation, no leading article. */
function iti_tr_norm_place(string $s): string {
    $s = mb_strtolower(trim((string)preg_replace('/\([^)]*\)/u', ' ', $s)));   // "Aeroporto del Kilimanjaro (JRO)"
    $s = strtr($s, ['à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i',
                    'î' => 'i', 'ï' => 'i', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
                    'ç' => 'c', 'ñ' => 'n', 'ß' => 'ss', "'" => ' ', '’' => ' ']);
    $s = trim((string)preg_replace('/[^a-z0-9]+/', ' ', $s));
    return trim((string)preg_replace('/^(?:il|lo|la|l|the|le|les|el|los|der|die|das|al)\s+/', '', $s));
}

/** [normalised name => [destination id => 2 (name / short name) | 1 (name without airport / park words)]], cached. */
function iti_tr_place_index(PDO $db): array {
    static $idx = null;
    if ($idx !== null) return $idx;
    $idx = [];
    $generic = '/\b(?:international|internazionale|internacional|internationaler|airport|aeroporto|aeroport|aeropuerto|flughafen|airstrip|pista|'
             . 'town|citta|ville|ciudad|stadt|national park|parco nazionale|parc national|parque nacional|nationalpark|di|del|dello|della|de|du|des|of|d)\b/';
    $add = function (string $k, int $id, int $w) use (&$idx) {
        if ($k === '' || mb_strlen($k) < 3) return;
        if (($idx[$k][$id] ?? 0) < $w) $idx[$k][$id] = $w;
    };
    foreach (iti_tr_dests($db) as $id => $d) {
        if (isset($d['is_active']) && !$d['is_active']) continue;
        foreach (ITI_TR_LANGS as $l) {
            $n = trim((string)($d['name_' . $l] ?? ''));
            if ($n === '') continue;
            $full = iti_tr_norm_place($n); $short = iti_tr_norm_place(iti_tr_short_name($n, $l));
            $add($full, $id, 2); $add($short, $id, 2);
            $add(trim((string)preg_replace('/\s+/', ' ', preg_replace($generic, ' ', $full))), $id, 1);
        }
        if (!empty($d['code'])) $add(strtolower((string)$d['code']), $id, 1);   // "JRO"
    }
    return $idx;
}

/**
 * The route(s) a free transfer text stands for → ['routes' => [route ids, in order], 'places' => [texts]],
 * or null (places not all known, no route, or two routes fit equally). One route when the text's places are
 * its from / (via) / to; else consecutive places each give exactly one route ("Arusha – Tarangire – Karatu"
 * → 15 + 51).
 */
function iti_tr_match_text(PDO $db, string $txt): ?array {
    $places = iti_tr_split_places(iti_tr_clean_text($txt));
    if (count($places) < 2) return null;
    $idx = iti_tr_place_index($db);
    $cand = [];
    foreach ($places as $p) {
        $k = iti_tr_norm_place($p);
        if (!isset($idx[$k])) return null;
        $cand[] = $idx[$k];
    }
    $routes = array_filter(iti_tr_routes($db), function ($r) { return !empty($r['is_active']); });
    // Best single route for a list of candidate sets [from, (via), to].
    $best = function (array $c) use ($routes): ?int {
        $top = 0; $ids = [];
        foreach ($routes as $id => $r) {
            $f = (int)$r['from_destination']; $t = (int)$r['to_destination']; $v = (int)($r['via_destination'] ?? 0);
            if (!isset($c[0][$f]) || !isset($c[count($c) - 1][$t])) continue;
            $s = $c[0][$f] + $c[count($c) - 1][$t];
            if (count($c) === 3) { if (!$v || !isset($c[1][$v])) continue; $s += $c[1][$v]; }
            elseif (count($c) === 2 && $v) $s -= 1;   // a route with a via-point the text does not name: only if nothing else fits
            else if (count($c) > 3) continue;
            if ($s > $top) { $top = $s; $ids = [$id]; } elseif ($s === $top) $ids[] = $id;
        }
        return count($ids) === 1 ? $ids[0] : null;
    };
    // "…, with a game drive on the way" / "con fotosafari lungo il percorso": kept on the linked route (game_drive = 1).
    $gd = (bool)preg_match('/game drive|fotosafari|safari photo|safari fotogr|pirschfahrt/iu', $txt);
    if (count($cand) <= 3 && ($one = $best($cand)) !== null) return ['routes' => [$one], 'places' => $places, 'game_drive' => $gd];
    $chain = [];
    for ($i = 0; $i < count($cand) - 1; $i++) {
        $r = $best([$cand[$i], $cand[$i + 1]]);
        if ($r === null) return null;
        $chain[] = $r;
    }
    return ['routes' => $chain, 'places' => $places, 'game_drive' => $gd];
}

/**
 * Link the free-text transfers of program $pid to catalogue routes (iti_tr_match_text()); a personal / final
 * program only (samples are shared data: an admin links them in the editor). Own-arrangement rows keep their
 * flag. → ['linked' => [['day', 'text', 'routes']], 'unlinked' => [['day', 'text']]]. $go false = dry run.
 * Call outside a transaction (iti_tr_schema() DDL).
 */
function iti_tr_link_free_texts(PDO $db, int $pid, bool $go = true): array {
    iti_tr_schema($db);
    $out = ['linked' => [], 'unlinked' => []];
    $st = $db->prepare("SELECT d.id, d.day_number FROM iti_program_days d JOIN iti_programs p ON p.id = d.program_id
                         WHERE d.program_id = ? AND p.program_type <> 'sample' ORDER BY d.day_number");
    $st->execute([$pid]);
    $tst = $db->prepare('SELECT * FROM iti_day_transfers WHERE program_day_id = ? ORDER BY sort_order, id');
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $day) {
        $tst->execute([(int)$day['id']]);
        $rows = $tst->fetchAll(PDO::FETCH_ASSOC);
        $items = []; $changed = false;
        foreach ($rows as $r) {
            $own = !empty($r['own_arrangement']) ? 1 : 0;
            if (!empty($r['transfer_route_id'])) { $items[] = ['route' => (int)$r['transfer_route_id'], 'game_drive' => (int)$r['game_drive'], 'own_arrangement' => $own]; continue; }
            $txt = trim((string)$r['description']);
            $m = $txt !== '' ? iti_tr_match_text($db, $txt) : null;
            if ($m) {
                foreach ($m['routes'] as $rid) $items[] = ['route' => $rid, 'game_drive' => $m['game_drive'] ? 1 : 0, 'own_arrangement' => $own];
                $out['linked'][] = ['day' => (int)$day['day_number'], 'text' => $txt, 'routes' => $m['routes']];
                $changed = true;
                continue;
            }
            if ($txt !== '') $out['unlinked'][] = ['day' => (int)$day['day_number'], 'text' => $txt];
            $tr = [];
            foreach (ITI_TR_LANGS as $l) if (trim((string)($r['description_' . $l] ?? '')) !== '') $tr[$l] = $r['description_' . $l];
            $items[] = ['description' => $txt, 'tr' => $tr, 'own_arrangement' => $own];
        }
        if ($changed && $go) iti_transfers_replace($db, (int)$day['id'], $items);
    }
    return $out;
}

// ── "Shared arrival transfer" sentence ─────────────────────────────────────

/**
 * Remove the "(the arrival transfer may be shared with other Savannah Explorers travellers)" sentence,
 * any language, with the space before it. Only a parenthesis that names Savannah Explorers and speaks
 * of sharing is touched.
 */
function iti_tr_shared_strip(string $text): string {
    if ($text === '' || stripos($text, 'Savannah') === false) return $text;
    return (string)preg_replace('/\s*\((?=[^()]*Savannah\s+Explorers)[^()]*\b(condivis\w*|shared|partag\w*|compartid\w*|geteilt\w*|gemeinsam\w*)\b[^()]*\)/iu', '', $text);
}

/** True when $text carries the sentence. */
function iti_tr_has_shared(string $text): bool {
    return $text !== '' && iti_tr_shared_strip($text) !== $text;
}

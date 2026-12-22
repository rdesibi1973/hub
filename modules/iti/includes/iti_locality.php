<?php
/**
 * iti_locality.php — beach locality of a lodge (Kiwengwa, Nungwi…), 22 Dec 2026.
 *
 * The Zanzibar lodges share one destination ("Zanzibar"), so the village is only free text in the day titles and in the
 * program's subtitle: Mvuvi (Kiwengwa) replaced by The Z Hotel (Nungwi) left "Kiwengwa" everywhere. When a night's lodge
 * changes, iti_loc_sync() swaps the old locality for the new one in the titles and subtitle, in every language.
 * Narratives are never rewritten ("on the east coast" would become wrong): the days to check are returned.
 *
 * Locality of a lodge = iti_lodges.locality (set on ITI → Lodges), else the only one its name / address / description names.
 *
 * Self-contained (no iti_functions.php): loaded by iti_functions.php and iti_content_service.php.
 */

/** Known localities: name as printed => pattern. The same in every language. */
const ITI_LOCALITIES = array(
    'Nungwi' => 'nungwi', 'Kendwa' => 'kendwa', 'Matemwe' => 'matemwe', 'Pwani Mchangani' => 'pwani\s+mchangani',
    'Kiwengwa' => 'kiwengwa', 'Pongwe' => 'pongwe', 'Uroa' => 'uroa', 'Chwaka' => 'chwaka', 'Michamvi' => 'michamvi',
    'Pingwe' => 'pingwe', 'Dongwe' => 'dongwe', 'Bwejuu' => 'bwejuu', 'Paje' => 'paje', 'Jambiani' => 'jambiani',
    'Makunduchi' => 'makunduchi', 'Kizimkazi' => 'kizimkazi', 'Fumba' => 'fumba', 'Mazizini' => 'mazizini', 'Stone Town' => 'stone\s?town',
    'Mnemba Island' => 'mnemba(\s+island)?', 'Bawe Island' => 'bawe(\s+island)?',
);
/** Named by many descriptions only as a reference ("20 minutes from Stone Town", "the Mnemba Atoll"): never read from there. */
const ITI_LOC_REFERENCES = array('Stone Town', 'Mnemba Island', 'Bawe Island');

/** Adds iti_lodges.locality once. Never inside a transaction. */
function iti_loc_schema(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        if (!$db->query("SHOW COLUMNS FROM `iti_lodges` LIKE 'locality'")->fetch()) {
            $db->exec('ALTER TABLE `iti_lodges` ADD COLUMN `locality` VARCHAR(40) NULL DEFAULT NULL');
        }
    } catch (PDOException $e) {
        error_log('iti_loc_schema: ' . $e->getMessage());
    }
}

function iti_loc_re(string $loc): string {
    return '/(?<![\p{L}\p{N}])' . ITI_LOCALITIES[$loc] . '(?![\p{L}\p{N}])/iu';
}

/** Known localities named in a text. */
function iti_loc_find(string $text): array {
    $out = array();
    foreach (array_keys(ITI_LOCALITIES) as $l) if (preg_match(iti_loc_re($l), $text)) $out[] = $l;
    return $out;
}

/** A stored / posted locality: the known name, or null. */
function iti_loc_clean($v): ?string {
    $v = mb_strtolower(trim((string)$v), 'UTF-8');
    foreach (array_keys(ITI_LOCALITIES) as $l) if (mb_strtolower($l, 'UTF-8') === $v) return $l;
    return null;
}

/** Locality of a lodge row (or of ['name' => free hotel text]); null when not known or when the texts name several. */
function iti_loc_of(array $lodge): ?string {
    if ($l = iti_loc_clean($lodge['locality'] ?? '')) return $l;
    foreach (array('name', 'address', 'description_en', 'description_it') as $k) {
        $f = iti_loc_find(strip_tags((string)($lodge[$k] ?? '')));
        if (strpos($k, 'description_') === 0) $f = array_values(array_diff($f, ITI_LOC_REFERENCES));
        if ($f) return count($f) === 1 ? $f[0] : null;
    }
    return null;
}

/** $from → $to in a text ("KIWENGWA" → "NUNGWI"); unchanged when it does not name $from, or names $to already. */
function iti_loc_swap(string $text, string $from, string $to): string {
    if ($from === $to || preg_match(iti_loc_re($to), $text)) return $text;
    return (string)preg_replace_callback(iti_loc_re($from), function ($m) use ($to) {
        return mb_strtoupper($m[0], 'UTF-8') === $m[0] ? mb_strtoupper($to, 'UTF-8') : $to;
    }, $text);
}

/**
 * "Save" posts every day form one after the other with the titles the page was loaded with: a title already swapped by
 * the save of an earlier day would come back. $posted = $current before a swap → $current is kept.
 */
function iti_loc_keep(string $posted, string $current): string {
    if ($posted === $current) return $posted;
    foreach (iti_loc_find($posted) as $from) {
        foreach (iti_loc_find($current) as $to) if ($from !== $to && iti_loc_swap($posted, $from, $to) === $current) return $current;
    }
    return $posted;
}

/**
 * What to swap (no DB). $days in order: id, day_number, day_title_*, narrative_*, '_loc' (locality of the night, null),
 * '_night' (there is an overnight), '_dest' (its destination id). $from = localities of the lodges replaced.
 * A title keeps a place where the guests still sleep that night or the night before.
 * Returns ['days' => [id => [col => text]], 'program' => [col => text], 'swaps' => ["Kiwengwa → Nungwi"],
 *          'titles' => [day numbers], 'check' => ["day 8 text: Kiwengwa"]].
 */
function iti_loc_plan(array $days, array $program, array $from): array {
    $out = array('days' => array(), 'program' => array(), 'swaps' => array(), 'titles' => array(), 'check' => array());
    $days = array_values($days);
    $nights = array();
    foreach ($days as $d) if ($d['_loc'] !== null && !in_array($d['_loc'], $nights, true)) $nights[] = $d['_loc'];
    foreach (array_unique($from) as $x) {
        foreach ($days as $i => $d) {
            $prev = $i > 0 ? $days[$i - 1] : null;
            if ($d['_loc'] === $x || ($prev && $prev['_loc'] === $x)) continue;
            $to = $d['_loc'];
            // No locality for this night: the title can only name where they leave from — unless it is another lodge
            // of the same destination whose locality we do not know.
            if ($to === null && $prev && (!$d['_night'] || $d['_dest'] !== $prev['_dest'])) $to = $prev['_loc'];
            foreach ($d as $col => $v) {
                if (!is_string($v) || !preg_match(iti_loc_re($x), $v)) continue;
                if (strpos($col, 'narrative_') === 0) { $out['check'][] = 'day ' . (int)$d['day_number'] . ' text: ' . $x; continue; }
                if (strpos($col, 'day_title_') !== 0) continue;
                $cur = $out['days'][$d['id']][$col] ?? $v;
                $new = $to !== null ? iti_loc_swap($cur, $x, $to) : $cur;
                if ($new === $cur) { $out['check'][] = 'day ' . (int)$d['day_number'] . ' title: ' . $x; continue; }
                $out['days'][$d['id']][$col] = $new;
                $out['swaps'][] = $x . ' → ' . $to;
                $out['titles'][] = (int)$d['day_number'];
            }
        }
        if (in_array($x, $nights, true)) continue;   // still a night there: the subtitle keeps it
        foreach ($program as $col => $v) {
            if (strpos($col, 'subtitle_') !== 0 && strpos($col, 'intro_') !== 0 && strpos($col, 'title_') !== 0) continue;
            $cur = $out['program'][$col] ?? (string)$v;
            if (!preg_match(iti_loc_re($x), $cur)) continue;
            $new = $cur;
            if (strpos($col, 'subtitle_') === 0) {
                foreach ($nights as $to) if (($new = iti_loc_swap($cur, $x, $to)) !== $cur) { $out['swaps'][] = $x . ' → ' . $to; break; }
            }
            if ($new !== $cur) $out['program'][$col] = $new;
            else $out['check'][] = preg_replace('/_\w\w$/', '', $col) . ': ' . $x;
        }
    }
    foreach (array('swaps', 'titles', 'check') as $k) $out[$k] = array_values(array_unique($out[$k]));
    return $out;
}

/** Locality of a day's night, from its lodge id or its free hotel text. */
function iti_loc_night(PDO $db, $lodgeId, $custom): ?string {
    if ($lodgeId) {
        $st = $db->prepare('SELECT * FROM iti_lodges WHERE id = ?');
        $st->execute(array((int)$lodgeId));
        return iti_loc_of($st->fetch(PDO::FETCH_ASSOC) ?: array());
    }
    return iti_loc_of(array('name' => (string)$custom));
}

/**
 * After a lodge change: iti_loc_plan() on the program as it is now, saved with $go. $from = localities of the lodges
 * replaced (null / '' ignored). $as = [day id => ['end_lodge_id' =>, 'end_lodge_custom' =>, …]]: day values not saved
 * yet (dry run). Never throws: the lodge change itself must not fail for a title.
 */
function iti_loc_sync(PDO $db, int $programId, array $from, bool $go = true, array $as = array()): array {
    $none = array('days' => array(), 'program' => array(), 'swaps' => array(), 'titles' => array(), 'check' => array());
    $from = array_values(array_unique(array_filter($from)));
    if (!$from) return $none;
    try {
        $st = $db->prepare('SELECT * FROM iti_program_days WHERE program_id = ? ORDER BY day_number');
        $st->execute(array($programId));
        $days = $st->fetchAll(PDO::FETCH_ASSOC);
        $ls = $db->prepare('SELECT * FROM iti_lodges WHERE id = ?');
        $lodges = array();
        foreach ($days as $k => $d) {
            if (isset($as[$d['id']])) $d = array_merge($d, $as[$d['id']]);
            $lid = (int)($d['end_lodge_id'] ?? 0);
            if ($lid && !isset($lodges[$lid])) { $ls->execute(array($lid)); $lodges[$lid] = $ls->fetch(PDO::FETCH_ASSOC) ?: array(); }
            $row = $lid ? $lodges[$lid] : array('name' => (string)($d['end_lodge_custom'] ?? ''));
            $d['_loc']   = iti_loc_of($row);
            $d['_night'] = $lid > 0 || trim((string)($d['end_lodge_custom'] ?? '')) !== '';
            $d['_dest']  = (int)($row['destination_id'] ?? 0);
            $days[$k] = $d;
        }
        $st = $db->prepare('SELECT * FROM iti_programs WHERE id = ?');
        $st->execute(array($programId));
        $plan = iti_loc_plan($days, $st->fetch(PDO::FETCH_ASSOC) ?: array(), $from);
        if ($go) {
            $write = function (string $table, int $id, array $cols) use ($db) {
                $db->prepare('UPDATE ' . $table . ' SET `' . implode('` = ?, `', array_keys($cols)) . '` = ? WHERE id = ?')
                   ->execute(array_merge(array_values($cols), array($id)));
            };
            foreach ($plan['days'] as $id => $cols) $write('iti_program_days', (int)$id, $cols);
            if ($plan['program']) $write('iti_programs', $programId, $plan['program']);
        }
        return $plan;
    } catch (Throwable $e) {
        error_log('iti_loc_sync #' . $programId . ': ' . $e->getMessage());
        return $none;
    }
}

/** One line for the editor's message, '' when nothing to say. */
function iti_loc_message(array $plan): string {
    $m = '';
    if ($plan['swaps']) {
        $where = array();
        if ($plan['titles']) $where[] = 'title of day ' . implode(', ', $plan['titles']);
        if ($plan['program']) $where[] = 'subtitle';
        $m = implode(', ', $plan['swaps']) . ' (' . implode('; ', $where) . ').';
    }
    if ($plan['check']) $m .= ($m !== '' ? ' ' : '') . 'Check, not changed: ' . implode('; ', $plan['check']) . '.';
    return $m;
}

<?php
/**
 * iti_texts.php — the translatable texts of an ITI programme, independent of
 * iti_functions.php (so the Agent API, which runs in the leads context, can use it).
 *
 *   iti_texts_collect($db, $id, $to, $all)  → source texts and where each translation goes
 *   iti_texts_save($db, $id, $to, $texts, $overwrite) → write translations
 *
 * Keys: p_title / p_subtitle / p_intro, d<dayId>_t (title) / d<dayId>_n (narrative),
 * a<activityRowId>, t<transferRowId>, i<inclusionId>, iti_lodges<id>, iti_destinations<id> (descriptions).
 * Used by iti_translate.php (automatic translation of missing texts) and the Agent API (iti_texts / iti_save_texts).
 *
 * Day transfers: `description` is the text in the programme's language, `description_<lang>`
 * the translations (columns added lazily by iti_transfers_schema()).
 */

require_once __DIR__ . '/iti_transfer_service.php';   // catalogue transfers (labels in every language)

const ITI_TEXT_LANGS = ['en', 'it', 'fr', 'es', 'de'];

/** Translation columns of iti_day_transfers that exist (description_<lang>); $refresh after an ALTER. */
function iti_transfers_tr_cols(PDO $db, bool $refresh = false): array {
    static $cols = null;
    if ($cols === null || $refresh) {
        $cols = [];
        try {
            foreach ($db->query("SHOW COLUMNS FROM iti_day_transfers LIKE 'description\\_%'")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                if (in_array(substr($c['Field'], 12), ITI_TEXT_LANGS, true)) $cols[] = $c['Field'];
            }
        } catch (PDOException $e) { $cols = []; }
    }
    return $cols;
}

/**
 * Add description_<lang> to iti_day_transfers once (MySQL: no ADD COLUMN IF NOT EXISTS).
 * DDL commits implicitly: call it outside transactions.
 */
function iti_transfers_schema(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    iti_tr_schema($db);   // catalogue link columns too (transfer_route_id, game_drive, route labels)
    if (count(iti_transfers_tr_cols($db)) === count(ITI_TEXT_LANGS)) return;
    foreach (ITI_TEXT_LANGS as $l) {
        try { $db->exec('ALTER TABLE iti_day_transfers ADD COLUMN description_' . $l . ' VARCHAR(500) NULL'); } catch (PDOException $e) {}
    }
    iti_transfers_tr_cols($db, true);
}

/**
 * Replace the transfers of a day. $items: "text" or ['description' => text, 'tr' => [lang => translation]]
 * or ['route' => transfer_route_id, 'game_drive' => 0|1] (catalogue transfer: `description` = its label
 * in the programme language, no translations — the documents print the route label of their language).
 * Any array item may carry 'own_arrangement' => 1 (booked by the clients, iti_oa_text()).
 * A free-text transfer whose text is unchanged keeps its translations (the editor and the API rewrite the whole list).
 */
function iti_transfers_replace(PDO $db, int $dayId, array $items): void {
    $cols = iti_transfers_tr_cols($db);
    $routes = iti_tr_routes($db);   // also adds transfer_route_id / game_drive (iti_tr_schema)
    $srcLang = null;
    foreach ($items as $i => $it) {
        if (!is_array($it) || empty($it['route'])) continue;
        $rid = (int)$it['route'];
        if (!isset($routes[$rid])) throw new InvalidArgumentException('transfer_route_id ' . $rid . ' not found (iti_transfer_routes)');
        if ($srcLang === null) {
            $st = $db->prepare('SELECT p.display_language FROM iti_program_days d JOIN iti_programs p ON p.id = d.program_id WHERE d.id = ?');
            $st->execute([$dayId]);
            $srcLang = in_array($l = (string)$st->fetchColumn(), ITI_TEXT_LANGS, true) ? $l : 'it';
        }
        $label = iti_tr_label($db, $routes[$rid], $srcLang, !empty($it['game_drive']))['text'];
        if ($label === '') $label = iti_tr_label($db, $routes[$rid], 'en', !empty($it['game_drive']))['text'];   // only for the editor; the documents use the live label
        $items[$i]['description'] = $label;
    }
    $keep = [];
    if ($cols) {
        $st = $db->prepare('SELECT * FROM iti_day_transfers WHERE program_day_id = ? ORDER BY sort_order, id');
        $st->execute([$dayId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = trim((string)$r['description']);
            if (!isset($keep[$k])) $keep[$k] = $r;
        }
    }
    $db->prepare('DELETE FROM iti_day_transfers WHERE program_day_id = ?')->execute([$dayId]);
    $n = 0;
    foreach ($items as $it) {
        $desc = trim(is_array($it) ? (string)($it['description'] ?? '') : (string)$it);
        if ($desc === '') continue;
        $row = ['program_day_id' => $dayId, 'description' => mb_substr($desc, 0, 255), 'sort_order' => ++$n];
        if (is_array($it) && !empty($it['own_arrangement'])) $row['own_arrangement'] = 1;   // booked by the clients (iti_oa_text())
        if (is_array($it) && !empty($it['route'])) {
            $row['transfer_route_id'] = (int)$it['route'];
            $row['game_drive'] = empty($it['game_drive']) ? 0 : 1;
            $db->prepare('INSERT INTO iti_day_transfers (`' . implode('`,`', array_keys($row)) . '`) VALUES ('
                         . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
            continue;
        }
        foreach ($cols as $c) {
            $l = substr($c, 12);
            $v = is_array($it) && isset($it['tr'][$l]) ? trim((string)$it['tr'][$l]) : '';
            if ($v === '' && isset($keep[$desc])) $v = trim((string)$keep[$desc][$c]);
            if ($v !== '') $row[$c] = $v;
        }
        $db->prepare('INSERT INTO iti_day_transfers (`' . implode('`,`', array_keys($row)) . '`) VALUES ('
                     . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    }
}

/**
 * Languages to translate a programme into $to from, best first: its display_language when that is not $to,
 * then Italian, English, French… that have the title or intro written. A programme copied from an Italian sample
 * and set to Spanish has display_language "es" with its texts still in Italian / English (30 Nov 2026: such a
 * programme could not be translated at all, the source was "es" too).
 */
function iti_texts_sources(array $p, string $to = ''): array {
    $out = [];
    $dl = (string)($p['display_language'] ?? '');
    if (in_array($dl, ITI_TEXT_LANGS, true) && $dl !== $to && trim((string)($p['title_' . $dl] ?? '') . ($p['intro_' . $dl] ?? '')) !== '') $out[] = $dl;
    foreach (['it', 'en', 'fr', 'es', 'de'] as $l) {
        if ($l === $to || in_array($l, $out, true)) continue;
        if (trim((string)($p['title_' . $l] ?? '') . ($p['intro_' . $l] ?? '')) !== '') $out[] = $l;
    }
    if (!$out) $out[] = $to === 'it' ? 'en' : 'it';
    return $out;
}

/** Main source language of a programme for $to ('' = its display_language, else Italian). */
function iti_texts_source(array $p, string $to = ''): string {
    if ($to === '') return in_array($p['display_language'] ?? '', ITI_TEXT_LANGS, true) ? $p['display_language'] : 'it';
    return iti_texts_sources($p, $to)[0];
}

/**
 * Texts of programme $id to translate into $to.
 * $all = false → only those whose target is empty; true → every text (with the current target).
 * $from = source language (null = iti_texts_source() for $to).
 * Returns ['from', 'items' => [key => ['source', 'target']], 'targets' => [key => [table, id, column]]].
 */
function iti_texts_collect(PDO $db, int $id, string $to, bool $all = false, ?string $from = null): array {
    if (!in_array($to, ITI_TEXT_LANGS, true)) throw new InvalidArgumentException('Unknown language "' . $to . '".');
    if ($from !== null && !in_array($from, ITI_TEXT_LANGS, true)) throw new InvalidArgumentException('Unknown language "' . $from . '".');
    $st = $db->prepare('SELECT * FROM iti_programs WHERE id = ?');
    $st->execute([$id]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) throw new InvalidArgumentException('Program ' . $id . ' not found.');
    $from = $from ?? iti_texts_source($p, $to);
    $out = ['from' => $from, 'items' => [], 'targets' => []];
    if ($from === $to) return $out;
    iti_transfers_schema($db);

    $add = function (string $key, $src, $tgt, string $table, int $rowId, string $col) use (&$out, $all) {
        $src = trim((string)$src); $tgt = trim((string)$tgt);
        if ($src === '' || (!$all && $tgt !== '')) return;
        $out['items'][$key]   = ['source' => $src, 'target' => $tgt];
        $out['targets'][$key] = [$table, $rowId, $col];
    };

    foreach (['title', 'subtitle', 'intro'] as $f) {
        if (!array_key_exists($f . '_' . $from, $p) || !array_key_exists($f . '_' . $to, $p)) continue;
        $tgt = $p[$f . '_' . $to];
        // Imported samples carry the source title in title_en too (NOT NULL column).
        if ($f === 'title' && $to === 'en' && trim((string)$tgt) === trim((string)$p['title_' . $from])) $tgt = '';
        $add('p_' . $f, $p[$f . '_' . $from], $tgt, 'iti_programs', $id, $f . '_' . $to);
    }

    $days = $db->prepare('SELECT * FROM iti_program_days WHERE program_id = ? ORDER BY day_number');
    $days->execute([$id]);
    $lodgeIds = []; $destIds = [];
    $acts = $db->prepare('SELECT * FROM iti_day_activities WHERE program_day_id = ? ORDER BY sort_order, id');
    $trs  = $db->prepare('SELECT * FROM iti_day_transfers WHERE program_day_id = ? ORDER BY sort_order, id');
    foreach ($days->fetchAll(PDO::FETCH_ASSOC) as $d) {
        $did = (int)$d['id'];
        $add('d' . $did . '_t', $d['day_title_' . $from] ?? '', $d['day_title_' . $to] ?? '', 'iti_program_days', $did, 'day_title_' . $to);
        $add('d' . $did . '_n', $d['narrative_' . $from] ?? '', $d['narrative_' . $to] ?? '', 'iti_program_days', $did, 'narrative_' . $to);
        if (!empty($d['end_lodge_id']))   $lodgeIds[(int)$d['end_lodge_id']] = true;
        if (!empty($d['destination_id'])) $destIds[(int)$d['destination_id']] = true;
        $acts->execute([$did]);
        foreach ($acts->fetchAll(PDO::FETCH_ASSOC) as $a) {
            if (!empty($a['activity_id']) || !array_key_exists('custom_note_' . $to, $a)) continue;
            $src = trim((string)($a['custom_note_' . $from] ?? '')) ?: trim((string)($a['activity_custom'] ?? ''));
            $add('a' . (int)$a['id'], $src, $a['custom_note_' . $to], 'iti_day_activities', (int)$a['id'], 'custom_note_' . $to);
        }
        $trs->execute([$did]);
        foreach ($trs->fetchAll(PDO::FETCH_ASSOC) as $t) {
            if (!array_key_exists('description_' . $to, $t) || !empty($t['transfer_route_id'])) continue;   // catalogue transfer: label per language

            $add('t' . (int)$t['id'], $t['description'], $t['description_' . $to], 'iti_day_transfers', (int)$t['id'], 'description_' . $to);
        }
    }

    $inc = $db->prepare('SELECT * FROM iti_program_inclusions WHERE program_id = ? ORDER BY sort_order, id');
    $inc->execute([$id]);
    foreach ($inc->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $add('i' . (int)$r['id'], $r['text_' . $from] ?? '', $r['text_' . $to] ?? '', 'iti_program_inclusions', (int)$r['id'], 'text_' . $to);
    }

    foreach (['iti_lodges' => $lodgeIds, 'iti_destinations' => $destIds] as $table => $ids) {
        if (!$ids) continue;
        $rows = $db->query('SELECT * FROM ' . $table . ' WHERE id IN (' . implode(',', array_map('intval', array_keys($ids))) . ')');
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $add($table . (int)$r['id'], $r['description_' . $from] ?? '', $r['description_' . $to] ?? '', $table, (int)$r['id'], 'description_' . $to);
        }
    }
    return $out;
}

/**
 * Write translations [key => text] into language $to. Unknown keys are ignored.
 * $overwrite = false → only empty targets are written (edited translations kept).
 * $from = the source language the texts were collected from (null = the default, as iti_texts_collect()).
 * Returns ['written' => n, 'skipped' => [keys], 'unknown' => [keys]].
 */
function iti_texts_save(PDO $db, int $id, string $to, array $texts, bool $overwrite = false, ?string $from = null): array {
    $c = iti_texts_collect($db, $id, $to, true, $from);
    $res = ['written' => 0, 'skipped' => [], 'unknown' => []];
    foreach ($texts as $key => $txt) {
        $key = (string)$key; $txt = trim((string)$txt);
        if (!isset($c['targets'][$key])) { $res['unknown'][] = $key; continue; }
        if ($txt === '') { $res['skipped'][] = $key; continue; }
        list($table, $rowId, $col) = $c['targets'][$key];
        if (!preg_match('/^[a-z_]+$/', $table) || !preg_match('/^[a-z_]+$/', $col)) { $res['unknown'][] = $key; continue; }
        $cur = $c['items'][$key]['target'];
        if (!$overwrite && $cur !== '') { $res['skipped'][] = $key; continue; }
        // Lodge / destination descriptions are shared by every program: a non-admin only fills a missing
        // translation, never replaces one; the change is logged (iti_shared_service.php, 16 Nov 2026).
        $shared = ['iti_lodges' => 'lodge', 'iti_destinations' => 'destination'][$table] ?? null;
        if ($shared && $cur !== '' && !iti_can_edit_shared()) { $res['skipped'][] = $key; continue; }
        $before = $shared ? iti_sh_row($db, $shared, $rowId) : null;
        $db->prepare("UPDATE {$table} SET {$col} = ? WHERE id = ?")->execute([$txt, $rowId]);
        if ($shared) iti_sh_log_row($db, $shared, $rowId, 'update', $before, 'translation (' . $to . ') from program #' . $id);
        $res['written']++;
    }
    return $res;
}

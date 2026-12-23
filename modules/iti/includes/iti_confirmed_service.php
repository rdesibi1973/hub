<?php
/**
 * iti_confirmed_service.php — the confirmed itinerary program of a request (2 Dec 2026).
 *
 * A request can have several client programs (proposals, copies of a sample, one final per Calc file, old
 * versions superseded by a newer generation). The one the client confirmed = iti_programs.status 'confirmed',
 * at most one per request (lead_request_id): marking one puts the others of the request back to 'sent'
 * (published) or 'draft'. Set:
 *   - by hand: request page "Mark as confirmed", program editor status, Agent API iti_confirmed_program;
 *   - at booking (Confirm Safari / group import): iti_conf_auto() — the program chosen in the confirm panel,
 *     else the only active final program, else the only active program; several → left to the seller (the
 *     request page asks).
 * A final program regenerated from the same Calc keeps the mark (iti_final.php, supersede step). A confirmed proposal
 * without a Calc gives the mark to the final generated from the booking's Calc (iti_conf_booking_final(), 17 Dec 2026, #3618).
 * Program number (Roberto, 2 Dec 2026): a program carries the number of its Calc (01_…, 02_… from Copy Programs) —
 * iti_conf_number(). Versions of each other = same number AND same programme (iti_conf_key(): "01|dumashort"; 4 Dec 2026:
 * 01_…_DumaShort and 01_…_Pumba are two alternatives quoted together, #409 / #410). At most ONE active program per key in a
 * request (iti_conf_heal_superseded(): the confirmed one stays, else the newest; the others become older versions). Called
 * after every path that creates / links a program. By hand: iti_conf_restore().
 * Readers that need "the program of the booking" (Travel info, CK export, follow-up language) prefer it.
 *
 * Shared by modules/leads/request_view.php, backoffice.php (booking_service.php), group_import_service.php,
 * agent_api.php and modules/iti/program_edit.php. Plain PDO: no ITI bootstrap needed.
 */

/** Kinds of program shown on the request page. */
const ITI_CONF_KINDS = [
    'calc'   => 'From Calc',
    'ai'     => 'AI (from Calc)',
    'sample' => 'Copy of sample',
    'import' => 'Imported',
    'manual' => 'Manual',
];

/** Confirmed bookings' Dropbox folder (CK_BASE in ck_lib.php), as it appears in source_calc_path. */
const ITI_CONF_BOOKING_DIR = '/001_Safari/';

/** A final program generated from a Calc in 001_Safari, i.e. after the booking was confirmed (also used by iti_ck_export.php). */
function iti_conf_booking_final(array $p): bool {
    return ($p['stage'] ?? '') === 'final' && stripos((string)($p['source_calc_path'] ?? ''), ITI_CONF_BOOKING_DIR) !== false;
}

/**
 * Client programs of a request, confirmed first, then active (not cancelled / superseded), newest first.
 * Each: id, title, status, confirmed, active, cancelled, superseded_by, kind, kind_label, calc_file,
 * made_at, start_date, published, language, stage.
 */
function iti_conf_programs(PDO $db, int $requestId): array {
    if ($requestId <= 0) return [];
    iti_conf_heal_superseded($db, $requestId);
    try {
        $st = $db->prepare('SELECT * FROM iti_programs WHERE lead_request_id = ? ORDER BY id DESC');
        $st->execute([$requestId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }   // link column not created yet
    if (!$rows) return [];

    // Programs built by "Create Program with AI" (iti_ai_job_service.php: result.program_id).
    $aiIds = [];
    try {
        $st = $db->prepare('SELECT result_json FROM iti_ai_program_jobs WHERE request_id = ? AND result_json IS NOT NULL');
        $st->execute([$requestId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $j) {
            $res = json_decode((string)$j, true);
            if (!empty($res['program_id'])) $aiIds[(int)$res['program_id']] = true;
        }
    } catch (Throwable $e) { /* AI jobs table not created yet */ }

    $out = [];
    foreach ($rows as $p) {
        if (($p['program_type'] ?? 'personal') === 'sample') continue;
        $id   = (int)$p['id'];
        $calc = trim((string)($p['source_calc_path'] ?? ''));
        if (isset($aiIds[$id]))                              $kind = 'ai';
        elseif (($p['stage'] ?? '') === 'final')             $kind = 'calc';
        elseif (trim((string)($p['source_file'] ?? '')) !== '') $kind = 'import';
        elseif (!empty($p['sample_program_id']))             $kind = 'sample';
        else                                                 $kind = 'manual';
        $cancelled = ($p['status'] ?? '') === 'cancelled';
        $super     = !empty($p['superseded_by']) ? (int)$p['superseded_by'] : null;
        $lang      = (string)($p['display_language'] ?? 'en');
        $title     = trim((string)($p['title_' . $lang] ?? '')) ?: (trim((string)($p['title_en'] ?? '')) ?: trim((string)($p['title_it'] ?? '')));
        $out[] = [
            'id' => $id, 'title' => $title !== '' ? $title : 'Program #' . $id, 'status' => (string)($p['status'] ?? ''),
            'confirmed' => !$cancelled && ($p['status'] ?? '') === 'confirmed',
            'active' => !$cancelled && $super === null, 'cancelled' => $cancelled, 'superseded_by' => $super,
            'kind' => $kind, 'kind_label' => ITI_CONF_KINDS[$kind],
            'calc_file' => $calc !== '' ? basename($calc) : null,
            'made_at' => !empty($p['generated_at']) ? $p['generated_at'] : ($p['created_at'] ?? null),
            'start_date' => $p['start_date'] ?? null, 'published' => !empty($p['is_published']),
            'language' => $lang, 'stage' => $p['stage'] ?? null,
            'ref_number' => trim((string)($p['ref_number'] ?? '')) !== '' ? trim((string)$p['ref_number']) : null,   // = the program files' name
            'number' => iti_conf_number($p),   // "01", "02"… (Calc first, else Ref. Number), null = none
            'version_key' => iti_conf_key($p), // "01|dumashort": programs with the same key are versions of each other
        ];
    }
    usort($out, function ($a, $b) {
        $ka = [$a['confirmed'] && $a['active'] ? 0 : 1, $a['active'] ? 0 : 1, -$a['id']];
        $kb = [$b['confirmed'] && $b['active'] ? 0 : 1, $b['active'] ? 0 : 1, -$b['id']];
        return $ka <=> $kb;
    });
    return $out;
}

/**
 * Number of a program: "01", "02"… from its Calc file (01_…_Calc.xlsx), else from its Ref. Number (01_Name_Program),
 * null when neither starts with one. Program and Calc carry the same number (Roberto, 2 Dec 2026).
 */
function iti_conf_number(array $p): ?string {
    $calc = basename(trim((string)($p['source_calc_path'] ?? '')));
    foreach ([$calc, trim((string)($p['ref_number'] ?? ''))] as $s) {
        if ($s !== '' && preg_match('/^(\d{1,3})_/', $s, $m)) return str_pad((string)(int)$m[1], 2, '0', STR_PAD_LEFT);
    }
    return null;
}

/**
 * Programme of a program, as a key to compare ("dumashort"), from its Calc file (NN_<folder>_<Prog>_Calc.xlsx), else from its
 * Ref. Number (NN_<folder>_<Prog>); '' when the name has no programme part ("01_Name(Agency-Agent)"). The folder part is
 * ignored (folders are renamed). Letters and digits only, lower case, without a trailing Safari / GRP / Gruppo; a Word name of
 * Copy Programs gives the key of its Calc (std_programs.php: "SimbaSafari_Zanzibar" = "BeachSimba").
 */
function iti_conf_programme(array $p): string {
    foreach ([basename(trim((string)($p['source_calc_path'] ?? ''))), trim((string)($p['ref_number'] ?? ''))] as $s) {
        if ($s === '') continue;
        $s = preg_replace('/(_calc(_fixed)?)?\.xlsx$/i', '', $s);   // also "…_Calc_FIXED.xlsx"
        $s = preg_replace('/^\d{1,3}_/', '', $s);
        // Group template "…_GRUPPI-Giove(Roberto)": the "(…)" after the programme is not the folder's one.
        if (preg_match('/^(.*\).*[^)_\s])\([^()]*\)\s*$/', $s, $m)) $s = $m[1];
        $pos = strrpos($s, ')');
        if ($pos !== false) $s = substr($s, $pos + 1);
        else {   // no "(agency)": <folder>_<Prog>
            $s = preg_replace('/^\d{2}_\d{2}[A-Z]{3}_/', '', $s);
            $u = strpos($s, '_');
            $s = $u === false ? '' : substr($s, $u);
        }
        // Copies made in a confirmed folder may carry its dates and status tags.
        $s = preg_replace('/_(?:(?:START|MIDT?|END)\d{1,2}[A-Z]{3}(?:\d{4})?|CONFIRMED|PROVISIONAL|CANCELL?ED|BALANCE[-_]CASH|BALANCE|DEPOSIT|PROGRESS|PAID|CK)(?=_|$)/', '', $s);
        $k = iti_conf_programme_norm($s);
        if ($k === '') continue;
        return iti_conf_programme_words()[$k] ?? $k;
    }
    return '';
}

function iti_conf_programme_norm(string $s): string {
    $k = preg_replace('/[^a-z0-9]+/', '', strtolower($s));
    while (preg_match('/^(.+?)(?:safari|grp|gruppo)$/', $k, $m)) $k = $m[1];
    return $k;
}

/** Word name → Calc name of the Copy Programs templates, where the two differ (std_programs.php), as programme keys. */
function iti_conf_programme_words(): array {
    static $map = null;
    if ($map !== null) return $map;
    $map = [];
    try {
        foreach ((array)(require __DIR__ . '/../../leads/includes/std_programs.php') as $progs) {
            foreach ($progs as $files) {
                $names = []; $calc = null;
                foreach ($files as $f) {
                    foreach (array_merge([$f['dst']], (array)($f['old'] ?? [])) as $d) {
                        $k = iti_conf_programme_norm(preg_replace('/(\([^()]*\))?(_calc)?\.(xlsx|docx?)$/i', '', $d));
                        if ($calc === null && preg_match('/\.xlsx$/i', $d)) $calc = $k;
                        $names[] = $k;
                    }
                }
                if ($calc !== null) foreach ($names as $k) if ($k !== $calc && !isset($map[$k])) $map[$k] = $calc;
            }
        }
    } catch (Throwable $e) { error_log('iti_conf_programme_words: ' . $e->getMessage()); }
    return $map;
}

/** "01|dumashort" (number | programme), "01|" = programme unknown, null = no number. */
function iti_conf_key(array $p): ?string {
    $n = iti_conf_number($p);
    return $n === null ? null : $n . '|' . iti_conf_programme($p);
}

/** Different programs for sure: another number, or the same number and two known, different programmes. */
function iti_conf_keys_differ(?string $a, ?string $b): bool {
    if ($a === null || $b === null || $a === $b) return false;
    list($na, $pa) = explode('|', $a, 2);
    list($nb, $pb) = explode('|', $b, 2);
    return $na !== $nb || ($pa !== '' && $pb !== '' && $pa !== $pb);
}

/**
 * What the one-active-program-per-key rule does on the programs of a request (rows of iti_programs). No DB.
 * 'restore' = [id => superseded_by]: marked as older versions of a different program (the rule before 4 Dec 2026 compared
 * the number only); 'groups' = [{key, keep, old[], move (the confirmed mark goes to keep), why}].
 * Among the active programs with the same key: the confirmed one stays — or the newest regeneration of its own Calc, or, when
 * it has no Calc (a proposal), the newest final from the booking's Calc (iti_conf_booking_final()): that one takes the mark —,
 * else the newest generated from a Calc (a copy of a sample must not hide it), else the newest.
 * A program whose name has no programme belongs to the only programme of its number; with several it stays on its own.
 * $repair: 'restore' also has the finals hidden by a confirmed proposal before 17 Dec 2026 (iti_conf_hidden_final()). Only
 * iti_conf_repair() asks for it: the list is shown before anything is written, so the rule run on every read leaves them.
 */
function iti_conf_plan(array $rows, bool $repair = false): array {
    $byId = [];
    foreach ($rows as $p) if (($p['program_type'] ?? 'personal') !== 'sample') $byId[(int)$p['id']] = $p;
    krsort($byId);   // newest first
    $restore = []; $byNum = [];
    foreach ($byId as $id => $p) {
        if (($p['status'] ?? '') === 'cancelled') continue;
        $key = iti_conf_key($p);
        $by  = (int)($p['superseded_by'] ?? 0);
        if ($by) {
            if (!isset($byId[$by])) continue;
            if (!iti_conf_keys_differ($key, iti_conf_key($byId[$by])) && !($repair && iti_conf_hidden_final($p, $byId[$by]))) continue;
            $restore[$id] = $by;
            $p['status'] = '';   // a mark left on an older version does not come back with it
        }
        if ($key === null) continue;
        list($num, $prog) = explode('|', $key, 2);
        $byNum[$num][$prog][$id] = $p;
    }
    $calcOf = function ($p) { return strtolower(basename(trim((string)($p['source_calc_path'] ?? '')))); };
    $groups = [];
    foreach ($byNum as $num => $progs) {
        if (isset($progs['']) && count($progs) === 2) {
            $un = $progs['']; unset($progs['']);
            $k  = array_key_first($progs);
            $progs[$k] += $un;
            krsort($progs[$k]);
        }
        foreach ($progs as $prog => $ps) {
            if (count($ps) < 2) continue;
            $conf = null;
            foreach ($ps as $p) if ($p['status'] === 'confirmed') { $conf = $p; break; }
            $keep = reset($ps);
            foreach ($ps as $p) if ($calcOf($p) !== '') { $keep = $p; break; }
            if ($conf) {
                $keep = $conf;
                $own  = $calcOf($conf);
                foreach ($ps as $p) if ($own !== '' ? $calcOf($p) === $own : iti_conf_booking_final($p)) { $keep = $p; break; }   // newest first
            }
            $new  = (int)$keep['id'];
            $move = $conf && (int)$conf['id'] !== $new;
            if ($move)     $why = $own !== '' ? 'the newest generated from the Calc stays.' : 'the final from the booking Calc replaces the confirmed proposal, which has no Calc.';
            elseif ($conf) $why = 'the confirmed program stays.';
            else           $why = $calcOf($keep) !== '' ? 'the newest generated from the Calc stays.' : 'the newest stays.';
            $groups[] = ['key' => $num . '|' . $prog, 'keep' => $new, 'old' => array_values(array_diff(array_keys($ps), [$new])), 'move' => $move, 'why' => $why];
        }
    }
    return ['restore' => $restore, 'groups' => $groups];
}

/** $p = a final from the booking's Calc, marked as an older version of $by = the active confirmed proposal without a Calc. */
function iti_conf_hidden_final(array $p, array $by): bool {
    return iti_conf_booking_final($p) && iti_conf_key($p) !== null && iti_conf_key($by) !== null
        && ($by['status'] ?? '') === 'confirmed' && empty($by['superseded_by']) && trim((string)($by['source_calc_path'] ?? '')) === '';
}

function iti_conf_rows(PDO $db, int $requestId): array {
    $st = $db->prepare('SELECT * FROM iti_programs WHERE lead_request_id = ? ORDER BY id DESC');
    $st->execute([$requestId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Clear superseded_by of a program. A confirmed mark left on it from before does not come back. */
function iti_conf_unsupersede(PDO $db, int $programId): void {
    $db->prepare('UPDATE iti_programs SET superseded_by = NULL, superseded_at = NULL, status = CASE WHEN status = \'confirmed\' THEN '
                 . iti_conf_unmarked_status_sql() . ' ELSE status END WHERE id = ?')->execute([$programId]);
}

/**
 * One active program per number + programme in a request (Roberto, 2 Dec 2026: two "01" programs confuse everyone; 4 Dec 2026:
 * only when they are the same programme): iti_conf_plan() applied. The older ones are marked replaced (kept for history);
 * programs wrongly marked as older versions of a different program become active again.
 * Also heals the finals left active before 2 Dec 2026 next to a newer one of the same Calc (folder renamed: #379 / #447).
 * Called when a request's programs are read and after every path that creates / links a program. Idempotent, never
 * throws. Returns the ids marked superseded. $repair: see iti_conf_plan().
 */
function iti_conf_heal_superseded(PDO $db, int $requestId, bool $repair = false): array {
    $done = [];
    if ($requestId <= 0) return $done;
    try {
        $rows = array_column(iti_conf_rows($db, $requestId), null, 'id');
        $plan = iti_conf_plan($rows, $repair);
        foreach ($plan['restore'] as $id => $by) {
            iti_conf_unsupersede($db, $id);
            iti_conf_log($requestId, $id, iti_conf_keys_differ(iti_conf_key($rows[$id]), iti_conf_key($rows[$by]))
                ? 'Program #' . $id . ' is not an older version of #' . $by . ' (different program): restored'
                : 'Program #' . $id . ' (final from the booking Calc) was hidden by the confirmed proposal #' . $by . ': restored', '', '');
        }
        foreach ($plan['groups'] as $g) {
            $new = $g['keep']; $old = $g['old'];
            $in  = implode(',', $old);
            $db->prepare("UPDATE iti_programs SET superseded_by = ?, superseded_at = ? WHERE id IN ($in)")->execute([$new, date('Y-m-d H:i:s')]);
            if ($g['move']) {
                $db->exec('UPDATE iti_programs SET status = ' . iti_conf_unmarked_status_sql() . " WHERE status = 'confirmed' AND id IN ($in)");
                $db->prepare("UPDATE iti_programs SET status = 'confirmed' WHERE id = ?")->execute([$new]);
            }
            iti_conf_log($requestId, $new, 'Program ' . strstr($g['key'], '|', true) . ': #' . $new . ' is the current one; older version' . (count($old) > 1 ? 's' : '') . ' #' . implode(', #', $old),
                         'Same number and same program: ' . $g['why'],
                         $g['move'] ? 'The confirmed mark moved to #' . $new . '.' : '');
            $done = array_merge($done, $old);
        }
    } catch (Throwable $e) { error_log('iti_conf_heal_superseded #' . $requestId . ': ' . $e->getMessage()); }
    return $done;
}

/**
 * Repair of the finals hidden before 17 Dec 2026: a final from the booking's Calc marked as an older version of the confirmed
 * proposal becomes active again and takes the mark (iti_conf_plan() with $repair). $requestId 0 = every request; $go false =
 * only the list. Idempotent. Rows: {request_id, folder, confirmed_now, start_now, restore[], confirmed_after, start_after, done}.
 */
function iti_conf_repair(PDO $db, int $requestId = 0, bool $go = false): array {
    $st = $db->prepare("SELECT DISTINCT f.lead_request_id FROM iti_programs f JOIN iti_programs c ON c.id = f.superseded_by AND c.lead_request_id = f.lead_request_id
                         WHERE f.stage = 'final' AND f.status <> 'cancelled' AND c.status = 'confirmed' AND c.superseded_by IS NULL
                           AND (c.source_calc_path IS NULL OR c.source_calc_path = '')" . ($requestId > 0 ? ' AND f.lead_request_id = ?' : '') . ' ORDER BY f.lead_request_id');
    $st->execute($requestId > 0 ? [$requestId] : []);
    $hidden = function (array $rows): array {   // [final => the confirmed proposal that hides it]
        return array_filter(iti_conf_plan($rows, true)['restore'], function ($by, $id) use ($rows) { return iti_conf_hidden_final($rows[$id], $rows[$by]); }, ARRAY_FILTER_USE_BOTH);
    };
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) {
        $rid  = (int)$rid;
        $rows = array_column(iti_conf_rows($db, $rid), null, 'id');
        $fix  = $hidden($rows);
        if (!$fix) continue;
        $now = (int)reset($fix); $after = $now;
        foreach (iti_conf_plan($rows, true)['groups'] as $g) if ($g['move'] && in_array($now, $g['old'], true)) $after = $g['keep'];
        $folder = null;
        try {
            $q = $db->prepare('SELECT practice_code FROM requests WHERE id = ?');
            $q->execute([$rid]);
            $folder = $q->fetchColumn() ?: null;
        } catch (Throwable $e) { /* only the name */ }
        $r = ['request_id' => $rid, 'folder' => $folder, 'confirmed_now' => $now, 'start_now' => $rows[$now]['start_date'] ?? null,
              'restore' => array_keys($fix), 'confirmed_after' => $after, 'start_after' => $rows[$after]['start_date'] ?? null, 'done' => false];
        if ($go) {
            iti_conf_heal_superseded($db, $rid, true);
            $r['done'] = !$hidden(array_column(iti_conf_rows($db, $rid), null, 'id'));   // the heal never throws: read again
        }
        $out[] = $r;
    }
    return $out;
}

/**
 * Undo "older version" by hand: $programId becomes active again, then the rule is applied. Refused (InvalidArgumentException)
 * when the program is not an older version, is cancelled, or the rule would mark it again at once (same number and program
 * as an active one that wins). $go false = only check. Returns ['changed', 'program_id', 'was_superseded_by', 'older_versions' => ids it replaces].
 */
function iti_conf_restore(PDO $db, int $requestId, int $programId, string $how = 'hub', bool $go = true): array {
    iti_conf_heal_superseded($db, $requestId);
    $rows = iti_conf_rows($db, $requestId);
    $by = null;
    foreach ($rows as $i => $p) {
        if ((int)$p['id'] !== $programId || ($p['program_type'] ?? 'personal') === 'sample') continue;
        if ($p['status'] === 'cancelled') throw new InvalidArgumentException('Program #' . $programId . ' is cancelled');
        $by = (int)($p['superseded_by'] ?? 0);
        $rows[$i]['superseded_by'] = null;
        if ($p['status'] === 'confirmed') $rows[$i]['status'] = '';
    }
    if ($by === null) throw new InvalidArgumentException('Program #' . $programId . ' is not a client program of request #' . $requestId);
    if (!$by) return ['changed' => false, 'program_id' => $programId, 'was_superseded_by' => null, 'older_versions' => []];
    $older = [];
    foreach (iti_conf_plan($rows)['groups'] as $g) {
        if (in_array($programId, $g['old'], true)) {
            throw new InvalidArgumentException('Program #' . $programId . ' has the same number and program as #' . $g['keep']
                . ', the current one: it stays an older version. To keep both, give one of them its own number (Ref. Number 02_…); to use this one instead, cancel #' . $g['keep'] . ' first');
        }
        if ($g['keep'] === $programId) $older = $g['old'];
    }
    if ($go) {
        iti_conf_unsupersede($db, $programId);
        iti_conf_log($requestId, $programId, 'Program #' . $programId . ' restored (was an older version of #' . $by . ')',
                     $how === 'agent' ? 'By Claude (Agent API)' : 'Restored on the request page', '');
        iti_conf_heal_superseded($db, $requestId);
    }
    return ['changed' => $go, 'program_id' => $programId, 'was_superseded_by' => $by, 'older_versions' => $older];
}

/** After a program was created / linked / renumbered: the one-per-number-and-programme rule on its request. Never throws. */
function iti_conf_after_change(PDO $db, int $programId): array {
    try {
        $st = $db->prepare('SELECT lead_request_id FROM iti_programs WHERE id = ?');
        $st->execute([$programId]);
        $rid = (int)($st->fetchColumn() ?: 0);
    } catch (Throwable $e) { return []; }
    return $rid ? iti_conf_heal_superseded($db, $rid) : [];
}

/** The confirmed program of a request (row of iti_conf_programs()), or null. */
function iti_conf_get(PDO $db, int $requestId, ?array $programs = null): ?array {
    foreach ($programs ?? iti_conf_programs($db, $requestId) as $p) {
        if ($p['confirmed'] && $p['active']) return $p;
    }
    return null;
}

/** Status a program goes back to when it stops being the confirmed one. */
function iti_conf_unmarked_status_sql(): string {
    return "IF(is_published = 1, 'sent', 'draft')";
}

/**
 * Mark $programId as the confirmed program of $requestId (the other confirmed ones of the request are unmarked).
 * $how: 'hub' | 'booking' | 'agent' | 'editor' (timeline text). Throws InvalidArgumentException on a program
 * not linked to the request, cancelled or superseded. $go false = only check (same refusals): 'changed' = it would change.
 */
function iti_conf_set(PDO $db, int $requestId, int $programId, string $how = 'hub', bool $go = true): array {
    $progs = iti_conf_programs($db, $requestId);
    $p = null;
    foreach ($progs as $x) if ($x['id'] === $programId) $p = $x;
    if (!$p) throw new InvalidArgumentException('Program #' . $programId . ' is not a client program of request #' . $requestId);
    if ($p['cancelled']) throw new InvalidArgumentException('Program #' . $programId . ' is cancelled');
    if ($p['superseded_by']) {
        $by = null;
        foreach ($progs as $x) if ($x['id'] === $p['superseded_by']) $by = $x;
        if ($by && $p['calc_file'] !== null && $by['calc_file'] !== null && strcasecmp($p['calc_file'], $by['calc_file']) === 0) {
            throw new InvalidArgumentException('Program #' . $programId . ' was replaced by #' . $by['id'] . ' (regenerated from the same Calc): mark that one');
        }
        throw new InvalidArgumentException('Program #' . $programId . ' was marked as an older version of #' . $p['superseded_by']
            . ': mark that one, or restore #' . $programId . ' first (request page "Restore", Agent API iti_confirmed_program "restore": true)');
    }

    $others = [];
    foreach ($progs as $x) if ($x['id'] !== $programId && $x['status'] === 'confirmed') $others[] = $x['id'];
    if ($p['confirmed'] && !$others) return ['changed' => false, 'program_id' => $programId, 'unmarked' => []];
    if (!$go) return ['changed' => true, 'program_id' => $programId, 'unmarked' => $others];

    $db->prepare('UPDATE iti_programs SET status = ' . iti_conf_unmarked_status_sql() . " WHERE lead_request_id = ? AND status = 'confirmed' AND id <> ?")
       ->execute([$requestId, $programId]);
    $db->prepare("UPDATE iti_programs SET status = 'confirmed' WHERE id = ?")->execute([$programId]);
    iti_conf_log($requestId, $programId, 'Confirmed program: #' . $programId . ' ' . $p['title'],
        ['hub' => 'Marked on the request page', 'booking' => 'Marked at the booking confirmation', 'agent' => 'Marked by Claude (Agent API)',
         'editor' => 'Status set in the program editor'][$how] ?? $how,
        $others ? 'No longer confirmed: #' . implode(', #', $others) : '');
    return ['changed' => true, 'program_id' => $programId, 'unmarked' => $others];
}

/** Remove the mark: the program goes back to 'sent' (published) or 'draft'. */
function iti_conf_unset(PDO $db, int $requestId, int $programId, string $how = 'hub'): array {
    $st = $db->prepare("SELECT id FROM iti_programs WHERE id = ? AND lead_request_id = ? AND status = 'confirmed'");
    $st->execute([$programId, $requestId]);
    if (!$st->fetchColumn()) return ['changed' => false, 'program_id' => $programId];
    $db->prepare('UPDATE iti_programs SET status = ' . iti_conf_unmarked_status_sql() . ' WHERE id = ?')->execute([$programId]);
    iti_conf_log($requestId, $programId, 'Program #' . $programId . ' no longer marked as confirmed', $how === 'agent' ? 'By Claude (Agent API)' : '', '');
    return ['changed' => true, 'program_id' => $programId];
}

/**
 * At booking: keep a program already confirmed; else mark $chosen (> 0, from the confirm panel / API), else the only
 * active final program, else the only active program. Never throws.
 * Returns ['result' => kept|chosen|auto|ambiguous|none|error, 'program_id' => ?int, 'candidates' => [ids], 'error' => ?string].
 */
function iti_conf_auto(PDO $db, int $requestId, int $chosen = 0): array {
    $out = ['result' => 'none', 'program_id' => null, 'candidates' => [], 'error' => null];
    try {
        $progs = iti_conf_programs($db, $requestId);
        $cands = array_values(array_filter($progs, function ($p) { return $p['active']; }));
        $out['candidates'] = array_map(function ($p) { return $p['id']; }, $cands);
        if ($conf = iti_conf_get($db, $requestId, $progs)) {
            if ($chosen <= 0 || $chosen === $conf['id']) return ['result' => 'kept', 'program_id' => $conf['id']] + $out;
        }
        if ($chosen > 0) {
            iti_conf_set($db, $requestId, $chosen, 'booking');
            return ['result' => 'chosen', 'program_id' => $chosen] + $out;
        }
        $finals = array_values(array_filter($cands, function ($p) { return $p['stage'] === 'final'; }));
        $pick = count($finals) === 1 ? $finals[0] : (!$finals && count($cands) === 1 ? $cands[0] : null);
        if ($pick) {
            iti_conf_set($db, $requestId, $pick['id'], 'booking');
            return ['result' => 'auto', 'program_id' => $pick['id']] + $out;
        }
        $out['result'] = $cands ? 'ambiguous' : 'none';
    } catch (Throwable $e) {
        $out['result'] = 'error';
        $out['error'] = $e->getMessage();
        error_log('iti_conf_auto #' . $requestId . ': ' . $e->getMessage());
    }
    return $out;
}

/** One line for the confirmation message, '' when there is nothing to say. */
function iti_conf_auto_msg(array $a): string {
    switch ($a['result']) {
        case 'kept': case 'chosen': case 'auto': return 'Itinerary program #' . $a['program_id'] . ' is the confirmed one.';
        case 'ambiguous': return count($a['candidates']) . ' itinerary programs: mark the confirmed one on the request page.';
        case 'error': return 'Confirmed itinerary program not set: ' . $a['error'];
    }
    return '';
}

function iti_conf_log(int $requestId, int $programId, string $title, string $body, string $extra): void {
    try {
        require_once __DIR__ . '/../../leads/includes/timeline_service.php';
        timeline_log($requestId, 'program_update', $title,
                     ['body' => trim($body . ($extra !== '' ? "\n" . $extra : '')), 'refs' => ['program_id' => $programId]]);
    } catch (Throwable $e) { error_log('iti_conf_log #' . $requestId . ': ' . $e->getMessage()); }
}

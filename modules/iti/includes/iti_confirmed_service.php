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
 * A final program regenerated from the same Calc keeps the mark (iti_final.php, supersede step).
 * Program number (Roberto, 2 Dec 2026): a program carries the number of its Calc (01_…, 02_… from Copy Programs) —
 * iti_conf_number(); at most ONE active program per number in a request (iti_conf_heal_superseded(): the confirmed one
 * stays, else the newest; the others become older versions). Called after every path that creates / links a program.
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
 * One active program per number in a request (Roberto, 2 Dec 2026: two "01" programs confuse everyone). Among the
 * active client programs with the same number: the confirmed one stays — or the newest regeneration of its own Calc,
 * which takes the mark —, else the newest generated from a Calc, else the newest; the others are marked replaced by it
 * (older versions, kept for history).
 * Also heals the finals left active before 2 Dec 2026 next to a newer one of the same Calc (folder renamed: #379 / #447).
 * Called when a request's programs are read and after every path that creates / links a program. Idempotent, never
 * throws. Returns the ids marked superseded.
 */
function iti_conf_heal_superseded(PDO $db, int $requestId): array {
    $done = [];
    if ($requestId <= 0) return $done;
    try {
        $st = $db->prepare("SELECT * FROM iti_programs WHERE lead_request_id = ? AND superseded_by IS NULL AND status <> 'cancelled'
                             AND program_type <> 'sample' ORDER BY id DESC");
        $st->execute([$requestId]);
        $byNum = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $n = iti_conf_number($p);
            if ($n !== null) $byNum[$n][] = $p;   // newest first
        }
        foreach ($byNum as $num => $ps) {
            if (count($ps) < 2) continue;
            $calcOf = function ($p) { return strtolower(basename(trim((string)($p['source_calc_path'] ?? '')))); };
            $conf = null;
            foreach ($ps as $p) if ($p['status'] === 'confirmed') { $conf = $p; break; }
            // No confirmed one: the newest generated from the Calc of that number (a copy of a sample must not hide it), else the newest.
            $keep = $ps[0];
            foreach ($ps as $p) if ($calcOf($p) !== '') { $keep = $p; break; }
            if ($conf) {
                $keep = $conf;
                if ($calcOf($conf) !== '') foreach ($ps as $p) if ($calcOf($p) === $calcOf($conf)) { $keep = $p; break; }   // its newest regeneration
            }
            $new = (int)$keep['id'];
            $old = [];
            foreach ($ps as $p) if ((int)$p['id'] !== $new) $old[] = (int)$p['id'];
            $in = implode(',', $old);
            $db->prepare("UPDATE iti_programs SET superseded_by = ?, superseded_at = ? WHERE id IN ($in)")->execute([$new, date('Y-m-d H:i:s')]);
            $moved = $conf && (int)$conf['id'] !== $new;
            if ($moved) {
                $db->exec('UPDATE iti_programs SET status = ' . iti_conf_unmarked_status_sql() . " WHERE status = 'confirmed' AND id IN ($in)");
                $db->prepare("UPDATE iti_programs SET status = 'confirmed' WHERE id = ?")->execute([$new]);
            }
            iti_conf_log($requestId, $new, 'Program ' . $num . ': #' . $new . ' is the current one; older version' . (count($old) > 1 ? 's' : '') . ' #' . implode(', #', $old),
                         'One program per number (Calc ' . $num . '_…): ' . ($conf && !$moved ? 'the confirmed program stays.'
                             : ($calcOf($keep) !== '' ? 'the newest generated from the Calc stays.' : 'the newest stays.')),
                         $moved ? 'The confirmed mark moved to #' . $new . ' (same Calc, regenerated).' : '');
            $done = array_merge($done, $old);
        }
    } catch (Throwable $e) { error_log('iti_conf_heal_superseded #' . $requestId . ': ' . $e->getMessage()); }
    return $done;
}

/** After a program was created / linked / renumbered: the one-per-number rule on its request. Never throws. */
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
 * not linked to the request, cancelled or superseded.
 */
function iti_conf_set(PDO $db, int $requestId, int $programId, string $how = 'hub'): array {
    $progs = iti_conf_programs($db, $requestId);
    $p = null;
    foreach ($progs as $x) if ($x['id'] === $programId) $p = $x;
    if (!$p) throw new InvalidArgumentException('Program #' . $programId . ' is not a client program of request #' . $requestId);
    if ($p['cancelled']) throw new InvalidArgumentException('Program #' . $programId . ' is cancelled');
    if ($p['superseded_by']) throw new InvalidArgumentException('Program #' . $programId . ' was replaced by #' . $p['superseded_by'] . ' (regenerated from the same Calc): mark that one');

    $others = [];
    foreach ($progs as $x) if ($x['id'] !== $programId && $x['status'] === 'confirmed') $others[] = $x['id'];
    if ($p['confirmed'] && !$others) return ['changed' => false, 'program_id' => $programId, 'unmarked' => []];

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

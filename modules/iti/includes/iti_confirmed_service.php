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
 * Final programs generated before 2 Dec 2026 were superseded only when the Calc's full path matched: after a folder
 * rename / move two versions of the same Calc stayed active (#379 / #447). Here: among the active finals of the request
 * with the same Calc file name, the newest stays, the older ones are marked replaced by it (a confirmed mark moves to it).
 * Idempotent, never throws. Returns the ids marked superseded.
 */
function iti_conf_heal_superseded(PDO $db, int $requestId): array {
    $done = [];
    try {
        $st = $db->prepare("SELECT id, source_calc_path, status FROM iti_programs WHERE lead_request_id = ? AND stage = 'final'
                             AND superseded_by IS NULL AND status <> 'cancelled' AND source_calc_path IS NOT NULL AND source_calc_path <> ''
                             ORDER BY id DESC");
        $st->execute([$requestId]);
        $byFile = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) $byFile[basename((string)$p['source_calc_path'])][] = $p;
        foreach ($byFile as $file => $ps) {
            if (count($ps) < 2) continue;
            $new = (int)$ps[0]['id'];
            $old = array_map(function ($p) { return (int)$p['id']; }, array_slice($ps, 1));
            $wasConf = (bool)array_filter(array_slice($ps, 1), function ($p) { return $p['status'] === 'confirmed'; });
            $in = implode(',', $old);
            $db->prepare("UPDATE iti_programs SET superseded_by = ?, superseded_at = ? WHERE id IN ($in)")->execute([$new, date('Y-m-d H:i:s')]);
            if ($wasConf) {
                $db->exec('UPDATE iti_programs SET status = ' . iti_conf_unmarked_status_sql() . " WHERE status = 'confirmed' AND id IN ($in)");
                $db->prepare("UPDATE iti_programs SET status = 'confirmed' WHERE id = ?")->execute([$new]);
            }
            iti_conf_log($requestId, $new, 'Older version' . (count($old) > 1 ? 's' : '') . ' of program #' . $new . ': #' . implode(', #', $old),
                         'Same Calc ' . $file . ' (the folder was renamed / moved after the first generation).',
                         $wasConf ? 'The confirmed mark moved to #' . $new . '.' : '');
            $done = array_merge($done, $old);
        }
    } catch (Throwable $e) { error_log('iti_conf_heal_superseded #' . $requestId . ': ' . $e->getMessage()); }
    return $done;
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

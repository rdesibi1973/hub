<?php
/**
 * iti_terms.php — which Terms & Conditions a programme prints.
 *
 * Two standard versions live in iti_terms_conditions (Settings → T&C): one for DIRECT clients
 * (balance and cancellation penalties at 60 days) and one for AGENCIES (45 days). A personal
 * programme linked to a Hub request gets the version of the request's channel: the folder
 * "Name(Agent-Drct)" = direct client, anything else = agency. It is set on create and when the
 * linked request changes; a programme with its own dedicated T&C (override) is never touched.
 * With no T&C chosen, the document picks it from the linked request the same way.
 * An agency may have its own standard version (agencies.iti_terms_id, 30 Nov 2026: Yeadimtravel 20 %
 * deposit): its requests get that one instead of the agency variant's (iti_terms_for_request()).
 * Country versions (8 Dec 2026): "STANDARD AGENTS KENYA" / "STANDARD DIRECT KENYA" (no Arusha Medivac) for a programme
 * in Kenya only (iti_terms_program_country()), before the agency's own version; never picked for any other programme.
 * Override / standard texts are edited through iti_terms_override_save() / iti_terms_save_standard().
 *
 * Used by iti_doc.php, iti_program_service.php (Agent API), programs.php, program_edit.php,
 * iti_final.php. The pure helpers at the top have no DB (tools/tests/iti_terms_test.php).
 *
 * Keep PHP-7 style.
 */

/** 'direct' for a request folder "(Agent-Drct)", 'agency' for any other "(…)" folder, null without one. */
function iti_terms_variant_from_folder(string $folder): ?string {
    if (!preg_match('/\(([^)]*)\)/', $folder, $m)) return null;
    return preg_match('/-\s*drct\s*$/i', $m[1]) ? 'direct' : 'agency';
}

/**
 * Country of a standard T&C version from its name (8 Dec 2026): "STANDARD AGENTS KENYA" → 'KE' (ISO2 as
 * iti_programs.country), null = the Tanzania texts (Arusha Medivac, court of Arusha) used everywhere else.
 */
function iti_terms_country_of_name(string $name): ?string {
    $map = array('KE' => 'kenya|kenia', 'UG' => 'uganda', 'RW' => 'rwanda', 'MG' => 'madagascar');
    foreach ($map as $code => $re) if (preg_match('/\b(' . $re . ')\b/i', $name)) return $code;
    return null;
}

/** Variant of a standard T&C version from its name: DIRECT / diretti → direct, AGENT / agenzie → agency, else null. */
function iti_terms_variant_of_name(string $name): ?string {
    if (preg_match('/\b(direct|dirett|directo|direkt)/i', $name)) return 'direct';
    if (preg_match('/\b(agent|agenz|agenc)/i', $name)) return 'agency';
    return null;
}

const ITI_TERMS_LANGS = array('en', 'it', 'fr', 'es', 'de');

/** T&C HTML → plain text (entities decoded, U+00A0 kept), for the deposit check and the excerpts. */
function iti_terms_plain(string $html): string {
    $t = preg_replace('~<(br|/p|/li|/div|/h\d)[^>]*>~i', "\n", $html);
    $t = html_entity_decode(strip_tags((string)$t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace("/[ \t]+/u", ' ', $t));
}

/** Deposit % of a T&C text ("A 30% deposit…", "deposit of 30 %"), null when not found. */
function iti_terms_deposit_pct(string $html): ?int {
    $t = iti_terms_plain($html);
    if (preg_match('/(\d{1,3})[\s\x{00A0}]?%\s*(?:non[- ]refundable\s+)?deposit/iu', $t, $m)) return (int)$m[1];
    if (preg_match('/deposit\s+of\s+(\d{1,3})[\s\x{00A0}]?%/iu', $t, $m)) return (int)$m[1];
    return null;
}

/**
 * Plain-text find / replace inside T&C HTML. A space in $from also matches &nbsp; / &#160; / U+00A0
 * (and is kept in that form); a $from starting with a digit never matches inside a longer number.
 * Returns ['html' => new HTML, 'count' => n, 'excerpts' => up to 5 plain-text excerpts "…before [old → new] after…"].
 */
function iti_terms_replace(string $html, string $from, string $to): array {
    if ($from === '') return array('html' => $html, 'count' => 0, 'excerpts' => array());
    $sp = '(?:&nbsp;|&#160;|&#xa0;|\x{00A0}|[ \t])';
    $parts = preg_split('/[ \x{00A0}]+/u', $from);
    $re = implode($sp . '+', array_map(function ($p) { return preg_quote(htmlspecialchars($p, ENT_NOQUOTES, 'UTF-8'), '~'); }, $parts));
    if (preg_match('/^\d/', $from)) $re = '(?<!\d)' . $re;
    if (preg_match('/\d$/', $from)) $re .= '(?!\d)';
    $re = '~' . $re . '~iu';
    $excerpts = array();
    if (preg_match_all($re, $html, $mm, PREG_OFFSET_CAPTURE)) {
        foreach (array_slice($mm[0], 0, 5) as $m) {
            $before = iti_terms_plain(substr($html, max(0, $m[1] - 600), min(600, $m[1])));
            $after  = iti_terms_plain(substr($html, $m[1] + strlen($m[0]), 600));
            $excerpts[] = '…' . mb_substr($before, -140) . ' [' . iti_terms_plain($m[0]) . ' → ' . $to . '] ' . mb_substr($after, 0, 140) . '…';
        }
    }
    $count = 0;
    $new = preg_replace_callback($re, function ($m) use ($to) {
        $out = htmlspecialchars($to, ENT_NOQUOTES, 'UTF-8');
        if (preg_match('/&nbsp;|&#160;|&#xa0;|\x{00A0}/iu', $m[0], $n)) $out = str_replace(' ', $n[0], $out);   // keep the non-breaking space
        return $out;
    }, $html, -1, $count);
    return array('html' => $new === null ? $html : $new, 'count' => (int)$count, 'excerpts' => $excerpts);
}

/** The website's meta description pasted in place of a real description (seen in iti_destinations). */
function iti_is_placeholder_text(string $txt): bool {
    $t = trim(preg_replace('/\s+/u', ' ', $txt));
    return $t !== '' && (bool)preg_match('/^Savannah Explorers\s*[-–—]\s*Tour Operator for Safari in Tanzania/i', $t);
}

/** SQL condition: column holds that placeholder (for the missing=description_<lang> filters). */
function iti_placeholder_sql(string $col): string {
    return "($col LIKE 'Savannah Explorers - Tour Operator for Safari in Tanzania%' OR $col LIKE 'Savannah Explorers – Tour Operator for Safari in Tanzania%')";
}

// ── With the DB ──────────────────────────────────────────────────────────────

/** Variant of a Hub request (its folder, or its group folder), null when not found / no folder. */
function iti_terms_variant_for_request(PDO $db, int $requestId): ?string {
    if ($requestId <= 0) return null;
    $st = $db->prepare('SELECT practice_code, group_folder FROM requests WHERE id = ?');
    $st->execute(array($requestId));
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    $v = iti_terms_variant_from_folder((string)$r['practice_code']);
    return $v !== null ? $v : iti_terms_variant_from_folder((string)$r['group_folder']);
}

/**
 * The active standard version for a variant (latest effective date), or null. A version set as an
 * agency's own T&C (agencies.iti_terms_id, e.g. "YEADIMTRAVEL AGENTS") is never the default of its
 * variant, unless it is the only one; a name starting with "STANDARD" wins over other names (a new
 * agency version is not the default for every agency before it is set on its agency).
 * $country (iti_program_country(): 'KE', 'TZ', 'TZ+KE'…): a version named for that one country
 * ("STANDARD AGENTS KENYA", iti_terms_country_of_name()) wins; a country version is never picked
 * for another country or a mixed programme.
 */
function iti_terms_row_for_variant(PDO $db, string $variant, string $country = '') {
    $rows = $db->query('SELECT * FROM iti_terms_conditions WHERE is_active = 1 AND (program_id IS NULL OR program_id = 0)
                        ORDER BY effective_date DESC, id DESC')->fetchAll(PDO::FETCH_ASSOC);
    $agencyOwn = iti_terms_agency_ids($db);
    $best = array();   // rank => first row (latest): -1 the country's, 0 STANDARD…, 1 other name, 2 an agency's own
    foreach ($rows as $r) {
        if (iti_terms_variant_of_name((string)$r['name']) !== $variant) continue;
        $c = iti_terms_country_of_name((string)$r['name']);
        if ($c !== null && $c !== $country) continue;
        $rank = $c !== null ? -1 : (isset($agencyOwn[(int)$r['id']]) ? 2 : (preg_match('/^\s*standard\b/i', (string)$r['name']) ? 0 : 1));
        if (!isset($best[$rank])) $best[$rank] = $r;
    }
    ksort($best);
    return $best ? reset($best) : null;
}

/** Country of programme $pid (iti_program_country(): its column, else its days' destinations / lodges' areas), '' when not found. */
function iti_terms_program_country(PDO $db, int $pid): string {
    if ($pid <= 0) return '';
    if (!function_exists('iti_program_country')) require_once __DIR__ . '/iti_functions.php';
    $st = $db->prepare('SELECT * FROM iti_programs WHERE id = ?');
    $st->execute(array($pid));
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) return '';
    $dests = array();
    try {
        $st = $db->prepare('SELECT DISTINCT d.* FROM iti_program_days pd
                            JOIN iti_destinations d ON d.id = pd.destination_id
                              OR d.id = (SELECT l.destination_id FROM iti_lodges l WHERE l.id = pd.end_lodge_id)
                            WHERE pd.program_id = ?');
        $st->execute(array($pid));
        $dests = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) { error_log('iti_terms_program_country: ' . $e->getMessage()); }
    return iti_program_country($p, $dests);
}

// ── T&C per agency (agencies.iti_terms_id, 30 Nov 2026) ──────────────────────

/** agencies.iti_terms_id (nullable): the agency's own standard T&C version. Lazy, once per request (MySQL: no IF NOT EXISTS). */
function iti_terms_agency_schema(PDO $db): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    $q = "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'agencies' AND COLUMN_NAME = 'iti_terms_id'";
    try {
        $ok = (int)$db->query($q)->fetchColumn() > 0;
        if (!$ok) {
            try { $db->exec('ALTER TABLE agencies ADD COLUMN iti_terms_id INT NULL DEFAULT NULL'); } catch (PDOException $e) { error_log('iti_terms_agency_schema: ' . $e->getMessage()); }
            $ok = (int)$db->query($q)->fetchColumn() > 0;
        }
    } catch (PDOException $e) { $ok = false; }
    return $ok;
}

/** Ids of the T&C versions set on some agency (as keys). */
function iti_terms_agency_ids(PDO $db): array {
    if (!iti_terms_agency_schema($db)) return array();
    $out = array();
    foreach ($db->query('SELECT DISTINCT iti_terms_id FROM agencies WHERE iti_terms_id IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN) as $id) $out[(int)$id] = true;
    return $out;
}

/** An active standard version by id, or null (never a program's override). */
function iti_terms_standard_row(PDO $db, int $id) {
    if ($id <= 0) return null;
    $st = $db->prepare('SELECT * FROM iti_terms_conditions WHERE id = ? AND (program_id IS NULL OR program_id = 0) AND is_active = 1');
    $st->execute(array($id));
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** The request's agency: requests.agency_id, else the folder tag "(Short-Agent)" = agencies.short_name. ['id', 'nome', 'iti_terms_id'] or null. */
function iti_terms_agency_of_request(PDO $db, int $requestId) {
    if ($requestId <= 0 || !iti_terms_agency_schema($db)) return null;
    $st = $db->prepare('SELECT agency_id, practice_code FROM requests WHERE id = ?');
    $st->execute(array($requestId));
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    if (!empty($r['agency_id'])) {
        $st = $db->prepare('SELECT id, nome, iti_terms_id FROM agencies WHERE id = ?');
        $st->execute(array((int)$r['agency_id']));
        if ($a = $st->fetch(PDO::FETCH_ASSOC)) return $a;
    }
    if (preg_match('/\(([^)\-]+)-/', (string)$r['practice_code'], $m)) {
        $st = $db->prepare('SELECT id, nome, iti_terms_id FROM agencies WHERE short_name = ? ORDER BY attiva DESC, id LIMIT 1');
        $st->execute(array(trim($m[1])));
        if ($a = $st->fetch(PDO::FETCH_ASSOC)) {
            // A merged agency's tag (BTG) stands for the agency it was merged into (agency_merge()).
            require_once __DIR__ . '/../../leads/includes/agency_service.php';
            $to = agency_merged_target($db, (int)$a['id']);
            if ($to !== (int)$a['id']) {
                $st = $db->prepare('SELECT id, nome, iti_terms_id FROM agencies WHERE id = ?');
                $st->execute(array($to));
                if ($b = $st->fetch(PDO::FETCH_ASSOC)) return $b;
            }
            return $a;
        }
    }
    return null;
}

/** The agency's own T&C row for an agency request (active standard version), or null. */
function iti_terms_agency_row_for_request(PDO $db, int $requestId) {
    if (iti_terms_variant_for_request($db, $requestId) !== 'agency') return null;
    $a = iti_terms_agency_of_request($db, $requestId);
    return $a && !empty($a['iti_terms_id']) ? iti_terms_standard_row($db, (int)$a['iti_terms_id']) : null;
}

/**
 * Set / clear an agency's own T&C ($termsId null = default by variant, STANDARD AGENTS). Shared by
 * the Agencies page and the Agent API update_agency. Returns ['ok', 'error', 'changes', 'iti_terms' => {id, name} | null].
 */
function iti_terms_set_agency(PDO $db, int $agencyId, ?int $termsId, bool $dryRun = false): array {
    if (!iti_terms_agency_schema($db)) return array('ok' => false, 'error' => 'agencies.iti_terms_id missing (run migration 091)', 'changes' => array());
    $st = $db->prepare('SELECT id, iti_terms_id FROM agencies WHERE id = ?');
    $st->execute(array($agencyId));
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a) return array('ok' => false, 'error' => 'Agency ' . $agencyId . ' not found.', 'changes' => array());
    $row = null;
    if ($termsId && $termsId === (int)$a['iti_terms_id']) {   // unchanged (even if since deactivated): nothing to check
        $s = $db->prepare('SELECT name FROM iti_terms_conditions WHERE id = ?'); $s->execute(array($termsId));
        return array('ok' => true, 'error' => null, 'changes' => array(), 'iti_terms' => array('id' => $termsId, 'name' => $s->fetchColumn() ?: null));
    }
    if ($termsId) {
        $row = iti_terms_standard_row($db, $termsId);
        if (!$row) return array('ok' => false, 'error' => 'iti_terms_id ' . $termsId . ': not an active standard T&C version (see iti_terms_list).', 'changes' => array());
    }
    $cur = !empty($a['iti_terms_id']) ? (int)$a['iti_terms_id'] : null;
    $new = $row ? (int)$row['id'] : null;
    $changes = array();
    if ($cur !== $new) {
        $curName = null;
        if ($cur) { $s = $db->prepare('SELECT name FROM iti_terms_conditions WHERE id = ?'); $s->execute(array($cur)); $curName = $s->fetchColumn() ?: null; }
        $changes['iti_terms'] = array('from' => $cur ? array('id' => $cur, 'name' => $curName) : null, 'to' => $row ? array('id' => $new, 'name' => $row['name']) : null);
        if (!$dryRun) $db->prepare('UPDATE agencies SET iti_terms_id = ? WHERE id = ?')->execute(array($new, $agencyId));
    }
    return array('ok' => true, 'error' => null, 'changes' => $changes, 'iti_terms' => $row ? array('id' => $new, 'name' => $row['name']) : null);
}

/**
 * The standard T&C a request's programmes get: the agency's own version (source 'agency') for an
 * agency request whose agency has one, else the variant's standard version (source 'request').
 * Returns ['row' => ?array, 'variant' => ?string, 'source' => 'agency' | 'country' | 'request' | null].
 * $country = the programme's (iti_terms_program_country()): a version for that country ("STANDARD AGENTS
 * KENYA") comes first, before the agency's own version too (those are written for Tanzania).
 */
function iti_terms_for_request(PDO $db, int $requestId, string $country = ''): array {
    $v = iti_terms_variant_for_request($db, $requestId);
    if ($v === null) return array('row' => null, 'variant' => null, 'source' => null);
    if ($country !== '' && ($cr = iti_terms_row_for_variant($db, $v, $country)) && iti_terms_country_of_name((string)$cr['name']) !== null) {
        return array('row' => $cr, 'variant' => $v, 'source' => 'country');
    }
    if ($v === 'agency' && ($ar = iti_terms_agency_row_for_request($db, $requestId))) return array('row' => $ar, 'variant' => $v, 'source' => 'agency');
    $row = iti_terms_row_for_variant($db, $v, $country);
    return array('row' => $row, 'variant' => $v, 'source' => $row ? 'request' : null);
}

/** True when the programme has its own dedicated T&C (Program → T&C override). */
function iti_terms_has_override(PDO $db, int $pid): bool {
    $st = $db->prepare('SELECT COUNT(*) FROM iti_terms_conditions WHERE program_id = ?');
    $st->execute(array($pid));
    return (int)$st->fetchColumn() > 0;
}

/**
 * Set terms_id of programme $pid to $variant ('direct' | 'agency'), or to its linked request's
 * variant when $variant is null. Nothing changes with a dedicated override or no standard
 * version for the variant. Returns ['variant', 'terms_id', 'name', 'changed'] or null.
 */
function iti_terms_apply(PDO $db, int $pid, ?string $variant = null, bool $go = true, bool $ignoreOverride = false): ?array {
    $st = $db->prepare('SELECT id, terms_id, lead_request_id FROM iti_programs WHERE id = ?');
    $st->execute(array($pid));
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p || (!$ignoreOverride && iti_terms_has_override($db, $pid))) return null;
    $country = iti_terms_program_country($db, $pid);   // a Kenya programme: the KENYA version (8 Dec 2026)
    if ($variant === null) {   // from the linked request: the country's version, else its agency's own T&C (agencies.iti_terms_id)
        $fr = iti_terms_for_request($db, (int)($p['lead_request_id'] ?? 0), $country);
        $tr = $fr['row']; $variant = $fr['variant']; $source = $fr['source'];
    } else {
        $tr = iti_terms_row_for_variant($db, $variant, $country); $source = 'given';
    }
    if ($variant === null || !$tr) return null;
    $changed = (int)$p['terms_id'] !== (int)$tr['id'];
    if ($go && $changed) $db->prepare('UPDATE iti_programs SET terms_id = ? WHERE id = ?')->execute(array((int)$tr['id'], $pid));
    return array('variant' => $variant, 'terms_id' => (int)$tr['id'], 'name' => $tr['name'], 'source' => $source, 'changed' => $changed);
}

/**
 * The T&C row a programme prints and why: its terms_id ('program', or 'agency' when it is the linked
 * request's agency's own version), else the linked request's agency version ('agency') or variant
 * ('request'), else the latest active standard version ('default').
 * Returns ['row' => ?array, 'source', 'variant' (direct | agency | custom | null)].
 */
function iti_terms_resolve(PDO $db, array $p): array {
    $tr = null; $source = 'default';
    if (!empty($p['terms_id'])) {
        $s = $db->prepare('SELECT * FROM iti_terms_conditions WHERE id = ?');
        $s->execute(array((int)$p['terms_id']));
        $tr = $s->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($tr) {
            $source = 'program';
            $ar = empty($tr['program_id']) ? iti_terms_agency_row_for_request($db, (int)($p['lead_request_id'] ?? 0)) : null;
            if ($ar && (int)$ar['id'] === (int)$tr['id']) $source = 'agency';   // the agency's own version (agencies.iti_terms_id)
        }
    }
    if (!$tr) {
        $fr = iti_terms_for_request($db, (int)($p['lead_request_id'] ?? 0), iti_terms_program_country($db, (int)($p['id'] ?? 0)));
        if ($fr['row']) { $tr = $fr['row']; $source = $fr['source']; }
    }
    if (!$tr) {   // the latest active standard version — not a country version ("… KENYA") for another country
        try {
            $all = $db->query('SELECT * FROM iti_terms_conditions WHERE is_active = 1 AND (program_id IS NULL OR program_id = 0) ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {   // older schema without program_id
            $all = $db->query('SELECT * FROM iti_terms_conditions WHERE is_active = 1 ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
        }
        $country = iti_terms_program_country($db, (int)($p['id'] ?? 0));
        foreach ($all as $r) {
            $c = iti_terms_country_of_name((string)$r['name']);
            if ($c !== null && $c !== $country) continue;
            $tr = $r;
            break;
        }
    }
    $variant = null;
    if ($tr) $variant = !empty($tr['program_id']) ? 'custom' : iti_terms_variant_of_name((string)$tr['name']);
    return array('row' => $tr, 'source' => $source, 'variant' => $variant);
}

// ── Listing and editing T&C texts (Agent API iti_terms_list / iti_terms_override / iti_terms_save, program_edit.php) ──

/**
 * Standard versions (program_id NULL) with their variant, deposit % (from the EN text) and the agencies
 * that use them as their own T&C. $withContent: content_<lang> ($lang, or all 5). + program_overrides_count.
 */
function iti_terms_list(PDO $db, bool $activeOnly = true, bool $withContent = false, string $lang = ''): array {
    $rows = $db->query('SELECT * FROM iti_terms_conditions WHERE (program_id IS NULL OR program_id = 0)' . ($activeOnly ? ' AND is_active = 1' : '')
                       . ' ORDER BY effective_date DESC, id DESC')->fetchAll(PDO::FETCH_ASSOC);
    $agencies = array();
    if (iti_terms_agency_schema($db)) {
        foreach ($db->query('SELECT id, nome, iti_terms_id FROM agencies WHERE iti_terms_id IS NOT NULL ORDER BY nome')->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $agencies[(int)$a['iti_terms_id']][] = array('id' => (int)$a['id'], 'name' => $a['nome']);
        }
    }
    $langs = $lang !== '' ? array($lang) : ITI_TERMS_LANGS;
    $out = array();
    foreach ($rows as $r) {
        $o = array('id' => (int)$r['id'], 'name' => $r['name'], 'variant' => iti_terms_variant_of_name((string)$r['name']),
                   'effective_date' => $r['effective_date'], 'is_active' => (int)$r['is_active'] === 1,
                   'deposit_pct' => iti_terms_deposit_pct((string)($r['content_en'] ?? '')),
                   'agencies' => $agencies[(int)$r['id']] ?? array());
        if ($withContent) foreach ($langs as $l) $o['content_' . $l] = (string)($r['content_' . $l] ?? '');
        $out[] = $o;
    }
    $n = (int)$db->query('SELECT COUNT(*) FROM iti_terms_conditions WHERE program_id IS NOT NULL AND program_id <> 0')->fetchColumn();
    return array('terms' => $out, 'program_overrides_count' => $n);
}

/**
 * New texts of a T&C from $base (lang => HTML) and $opt: from_terms_id (copy the 5 languages of a standard
 * version) or content_<lang> (HTML, sanitised; the languages not given keep $base), then replace [{from, to}]
 * on every language. Throws InvalidArgumentException. Returns ['content' => lang => HTML, 'languages' =>
 * lang => {length_before, length, replacements, excerpts}, 'warnings' => [], 'from_terms' => ?{id, name}].
 */
function iti_terms_build(PDO $db, array $base, array $opt): array {
    if (!function_exists('iti_sanitize_richtext')) require_once __DIR__ . '/iti_functions.php';
    $given = array();
    foreach (ITI_TERMS_LANGS as $l) if (array_key_exists('content_' . $l, $opt)) $given[$l] = (string)$opt['content_' . $l];
    $fromId = (int)($opt['from_terms_id'] ?? 0);
    if ($fromId && $given) throw new InvalidArgumentException('Give from_terms_id or content_<lang>, not both');
    $content = array(); $fromTerms = null;
    foreach (ITI_TERMS_LANGS as $l) $content[$l] = (string)($base[$l] ?? '');
    $before = $content;
    if ($fromId) {
        $st = $db->prepare('SELECT * FROM iti_terms_conditions WHERE id = ? AND (program_id IS NULL OR program_id = 0)');
        $st->execute(array($fromId));
        $src = $st->fetch(PDO::FETCH_ASSOC);
        if (!$src) throw new InvalidArgumentException('from_terms_id ' . $fromId . ': not a standard T&C version (see iti_terms_list)');
        foreach (ITI_TERMS_LANGS as $l) $content[$l] = (string)($src['content_' . $l] ?? '');
        $fromTerms = array('id' => (int)$src['id'], 'name' => $src['name']);
    }
    foreach ($given as $l => $html) $content[$l] = iti_sanitize_richtext($html);
    $replace = isset($opt['replace']) ? $opt['replace'] : array();
    if (!is_array($replace)) throw new InvalidArgumentException('replace: a list of {from, to}');
    $langs = array(); $warnings = array();
    foreach (ITI_TERMS_LANGS as $l) $langs[$l] = array('length_before' => mb_strlen($before[$l]), 'length' => 0, 'replacements' => 0, 'excerpts' => array());
    foreach ($replace as $i => $rp) {
        if (!is_array($rp) || !isset($rp['from']) || trim((string)$rp['from']) === '' || !array_key_exists('to', $rp)) {
            throw new InvalidArgumentException('replace[' . $i . ']: {from, to} with a non-empty from');
        }
        foreach (ITI_TERMS_LANGS as $l) {
            $r = iti_terms_replace($content[$l], (string)$rp['from'], (string)$rp['to']);
            $content[$l] = $r['html'];
            $langs[$l]['replacements'] += $r['count'];
            $langs[$l]['excerpts'] = array_merge($langs[$l]['excerpts'], $r['excerpts']);
        }
    }
    foreach (ITI_TERMS_LANGS as $l) {
        $langs[$l]['length'] = mb_strlen($content[$l]);
        if ($replace && $langs[$l]['replacements'] === 0 && $content[$l] !== '') $warnings[] = strtoupper($l) . ': no replacement made';
        if ($content[$l] === '') $warnings[] = strtoupper($l) . ': empty text';
    }
    return array('content' => $content, 'languages' => $langs, 'warnings' => $warnings, 'from_terms' => $fromTerms);
}

/** The programme's dedicated T&C row (override), or null. */
function iti_terms_override_row(PDO $db, int $pid) {
    $st = $db->prepare('SELECT * FROM iti_terms_conditions WHERE program_id = ? ORDER BY id LIMIT 1');
    $st->execute(array($pid));
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Create / update programme $pid's dedicated T&C (override) and point the programme at it. Shared by
 * program_edit.php (_sub=terms_override, all 5 languages) and the Agent API iti_terms_override.
 * $opt: name?, from_terms_id? | content_<lang>?, replace? (iti_terms_build()). The base is the existing
 * override, else the T&C the programme prints now. Returns the plan (+ 'terms_id' when $go).
 */
function iti_terms_override_save(PDO $db, int $pid, array $opt, bool $go): array {
    $st = $db->prepare('SELECT * FROM iti_programs WHERE id = ?');
    $st->execute(array($pid));
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) throw new InvalidArgumentException('Program ' . $pid . ' not found');
    $ovr = iti_terms_override_row($db, $pid);
    $cur = iti_terms_resolve($db, $p);
    $baseRow = $ovr ?: $cur['row'];
    $base = array();
    foreach (ITI_TERMS_LANGS as $l) $base[$l] = (string)($baseRow['content_' . $l] ?? '');
    $b = iti_terms_build($db, $base, $opt);
    $name = trim((string)($opt['name'] ?? ''));
    if ($name === '') $name = $ovr ? (string)$ovr['name'] : 'Custom — program #' . $pid;
    $name = mb_substr($name, 0, 80);
    $plan = array('program_id' => $pid, 'action' => $ovr ? 'update' : 'create', 'override_id' => $ovr ? (int)$ovr['id'] : null, 'name' => $name,
                  'base' => $b['from_terms'] ? array('from_terms' => $b['from_terms'])
                          : array($ovr ? 'override' : 'current' => $baseRow ? array('id' => (int)$baseRow['id'], 'name' => $baseRow['name']) : null),
                  'deposit_pct' => array('from' => $cur['row'] ? iti_terms_deposit_pct((string)($cur['row']['content_en'] ?? '')) : null,
                                         'to' => iti_terms_deposit_pct($b['content']['en'])),
                  'languages' => $b['languages'], 'warnings' => $b['warnings']);
    if (!$go) return $plan;
    $vals = array($name);
    foreach (ITI_TERMS_LANGS as $l) $vals[] = $b['content'][$l];
    if ($ovr) {
        $vals[] = (int)$ovr['id']; $vals[] = $pid;
        $db->prepare('UPDATE iti_terms_conditions SET name=?,content_en=?,content_it=?,content_fr=?,content_es=?,content_de=? WHERE id=? AND program_id=?')->execute($vals);
        $oid = (int)$ovr['id'];
    } else {
        $vals[] = $pid;
        $db->prepare('INSERT INTO iti_terms_conditions (name,content_en,content_it,content_fr,content_es,content_de,effective_date,is_active,program_id) VALUES (?,?,?,?,?,?,CURDATE(),1,?)')->execute($vals);
        $oid = (int)$db->lastInsertId();
    }
    $db->prepare('UPDATE iti_programs SET terms_id = ? WHERE id = ?')->execute(array($oid, $pid));
    return array_merge($plan, array('terms_id' => $oid, 'override_id' => $oid));
}

/**
 * Remove programme $pid's dedicated T&C: the programme goes back to its linked request's T&C (agency's own
 * version / channel variant, iti_terms_apply()), none without a linked request. Shared by program_edit.php
 * and the Agent API (iti_terms_override remove). Returns ['program_id', 'removed' => ?{id, name}, 'then' => apply result].
 */
function iti_terms_override_remove(PDO $db, int $pid, bool $go): array {
    $ovr = iti_terms_override_row($db, $pid);
    $plan = array('program_id' => $pid, 'removed' => $ovr ? array('id' => (int)$ovr['id'], 'name' => $ovr['name']) : null);
    if (!$ovr) return $plan + array('then' => null, 'message' => 'No dedicated T&C on program ' . $pid);
    if ($go) {
        $db->prepare('UPDATE iti_programs SET terms_id = NULL WHERE id = ? AND terms_id = ?')->execute(array($pid, (int)$ovr['id']));
        $db->prepare('DELETE FROM iti_terms_conditions WHERE id = ? AND program_id = ?')->execute(array((int)$ovr['id'], $pid));
    }
    $plan['then'] = iti_terms_apply($db, $pid, null, $go, !$go);   // dry run: as if the override were gone
    return $plan;
}

/**
 * Create (no id) or update a STANDARD T&C version (program_id NULL) — same table as ITI Settings → T&C.
 * $opt: id?, name (required on create), effective_date? (YYYY-MM-DD, default today on create), is_active? (default 1),
 * from_terms_id? | content_<lang>?, replace? (iti_terms_build()). Admin only: the caller checks. Returns the plan (+ 'terms_id' when $go).
 */
function iti_terms_save_standard(PDO $db, array $opt, bool $go): array {
    $id = (int)($opt['id'] ?? 0);
    $row = null;
    if ($id) {
        $st = $db->prepare('SELECT * FROM iti_terms_conditions WHERE id = ? AND (program_id IS NULL OR program_id = 0)');
        $st->execute(array($id));
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$row) throw new InvalidArgumentException('id ' . $id . ': not a standard T&C version');
    } elseif (empty($opt['from_terms_id']) && !array_filter(array_keys($opt), function ($k) { return strpos((string)$k, 'content_') === 0; })) {
        throw new InvalidArgumentException('New version: give from_terms_id (copy) or content_<lang>');
    }
    $name = trim((string)($opt['name'] ?? ($row['name'] ?? '')));
    if ($name === '') throw new InvalidArgumentException('name is required');
    $name = mb_substr($name, 0, 80);
    $dupe = $db->prepare('SELECT id FROM iti_terms_conditions WHERE name = ? AND (program_id IS NULL OR program_id = 0) AND id <> ?');
    $dupe->execute(array($name, $id));
    if ($dupe->fetchColumn()) throw new InvalidArgumentException('A standard T&C named "' . $name . '" already exists');
    $eff = array_key_exists('effective_date', $opt) ? (string)$opt['effective_date'] : (string)($row['effective_date'] ?? date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $eff)) throw new InvalidArgumentException('effective_date: YYYY-MM-DD');
    $active = array_key_exists('is_active', $opt) ? (!empty($opt['is_active']) ? 1 : 0) : ($row ? (int)$row['is_active'] : 1);
    $base = array();
    foreach (ITI_TERMS_LANGS as $l) $base[$l] = (string)($row['content_' . $l] ?? '');
    $b = iti_terms_build($db, $base, $opt);
    $variant = iti_terms_variant_of_name($name);
    $warnings = $b['warnings'];
    if ($variant === null) $warnings[] = 'The name says neither DIRECT nor AGENTS: this version is never picked by variant, only by id (terms_id / agency)';
    $plan = array('action' => $row ? 'update' : 'create', 'id' => $row ? $id : null, 'name' => $name, 'variant' => $variant,
                  'effective_date' => $eff, 'is_active' => (bool)$active, 'from_terms' => $b['from_terms'],
                  'deposit_pct' => array('from' => $row ? iti_terms_deposit_pct((string)($row['content_en'] ?? '')) : null, 'to' => iti_terms_deposit_pct($b['content']['en'])),
                  'languages' => $b['languages'], 'warnings' => $warnings);
    if (!$go) return $plan;
    $vals = array($name, $eff);
    foreach (ITI_TERMS_LANGS as $l) $vals[] = $b['content'][$l];
    $vals[] = $active;
    if ($row) {
        $vals[] = $id;
        $db->prepare('UPDATE iti_terms_conditions SET name=?,effective_date=?,content_en=?,content_it=?,content_fr=?,content_es=?,content_de=?,is_active=? WHERE id=? AND (program_id IS NULL OR program_id = 0)')->execute($vals);
    } else {
        $db->prepare('INSERT INTO iti_terms_conditions (name,effective_date,content_en,content_it,content_fr,content_es,content_de,is_active,program_id) VALUES (?,?,?,?,?,?,?,?,NULL)')->execute($vals);
        $id = (int)$db->lastInsertId();
    }
    return $plan + array('terms_id' => $id);
}

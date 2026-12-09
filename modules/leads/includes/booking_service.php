<?php
/**
 * booking_service.php — booking workflow logic shared by the Hub pages and the
 * Agent API (agent_api.php).
 *
 *   Create request  : bs_create_request()            (request_add.php, API create_request)
 *   Copy programs   : bs_copy_programs(), bs_next_prognum(), bs_copied_programs()
 *                                                     (request_view.php, API copy_program / iti_create_personal)
 *   Confirm Safari  : bs_confirm_plan() → bs_confirm_checks() / bs_confirm_commit()
 *                                                     (backoffice.php, API confirm_*)
 *   Rollback        : bs_rollback()                   (backoffice.php, API rollback_booking)
 *   Booking email   : bo_booking_email(), bs_send_mail()     (backoffice.php, ajax_booking_email.php, API)
 *   Request status  : bs_status_check() / bs_status_effects() / bs_set_request_status()
 *                                                     (request_view.php quick_status, API set_request_status)
 *
 * Requires the leads config.php (db(), DROPBOX_BASE_PATH, …) to be loaded first.
 * Dropbox helpers are loaded lazily, as the pages did before.
 *
 * Keep PHP-7 compatible (no match / arrow functions / str_contains).
 */

require_once __DIR__ . '/folder_parser.php';
require_once __DIR__ . '/safari_check.php';
require_once __DIR__ . '/timeline_service.php';   // timeline_log(): system events of the request history
require_once __DIR__ . '/assignment_service.php'; // assign_touch(): requests.assigned_at
require_once __DIR__ . '/parked_service.php';     // status Parked: transitions, parked_* fields, wake-up
require_once __DIR__ . '/agency_service.php';    // agency_with_suffix(): -PS / -LAM / -ELE
require_once __DIR__ . '/grp_program_service.php'; // group programme (Duma / Simba / Nyumbu) in GRP folder names

// ════════════════════════════════════════════════════════════════════════════
//  Paths / URLs
// ════════════════════════════════════════════════════════════════════════════

/** Rebuild a Dropbox web URL from an API path_display ('/001_Safari/Foo/Bar'). */
function bo_url_from_path(string $path): string {
    $enc = implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
    return 'https://www.dropbox.com/home/' . $enc;
}

/** API path ('/001_Safari/…') from a stored dropbox_url, or '' if unparseable. */
function bo_path_from_url(string $url): string {
    $url = trim($url);
    if ($url === '') return '';
    $p = parse_url($url, PHP_URL_PATH);
    if (!$p) return '';
    $p = urldecode($p);
    $p = preg_replace('#^/?home/#i', '', ltrim($p, '/')); // strip leading /home/
    $p = trim((string)$p, '/');
    return $p !== '' ? '/' . $p : '';
}

/**
 * Current Dropbox path of a request's folder, e.g. '/001_Safari/00_2026/Foo'.
 * Trusts dropbox_url (kept fresh by confirm / rename / re-group / "Re-link folder"),
 * so a folder moved by hand into an archive still resolves once re-linked.
 * Falls back to the group/practice construction when no URL is stored.
 */
function req_folder_path(array $r): string {
    $leaf = trim($r['practice_code'] ?? '');
    if (!empty($r['dropbox_url']) && preg_match('#dropbox\.com/home(/.*)?$#i', $r['dropbox_url'], $m)) {
        $p = rtrim(urldecode($m[1] ?? ''), '/');
        if ($p !== '') {
            // If the link points only to a parent container (…/001_Safari or
            // …/001_Safari/00_2026), append the booking folder so it opens the
            // real folder. A link already ending in the booking folder is kept.
            $segs = explode('/', ltrim($p, '/'));
            $last = (string)end($segs);
            if ($leaf !== '' && !folder_is_booking_leaf($last)) {
                $p .= '/' . $leaf;
            }
            return $p;
        }
    }
    if (!empty($r['group_folder']) && $leaf !== '') {
        // Imported group (Import Group Folder): group_folder = practice_code = one folder.
        if (trim($r['group_folder']) === $leaf) return '/001_Safari/' . $leaf;
        return '/001_Safari/' . $r['group_folder'] . '/' . $leaf;
    }
    return '';
}

// ════════════════════════════════════════════════════════════════════════════
//  Create request
// ════════════════════════════════════════════════════════════════════════════

/**
 * "patrizia fiorini" → "PatriziaFiorini", "ROSSI mario" → "RossiMario"; compact CamelCase is
 * kept as-is, and so is a mixed-case word ("Luca DeSanctis" → "LucaDeSanctis", not "Desanctis").
 * Keep in step with toCamelCase() in request_add.php and staging.php.
 */
function bs_camel_case(string $name): string {
    $name = trim($name);
    if (strpos($name, ' ') === false && strpos($name, '-') === false) return $name;
    $out = '';
    foreach (preg_split('/[\s\-]+/', $name, -1, PREG_SPLIT_NO_EMPTY) as $w) {
        $first = mb_strtoupper(mb_substr($w, 0, 1));
        $rest  = mb_substr($w, 1);
        $mixed = $w !== mb_strtolower($w) && $w !== mb_strtoupper($w);
        $out  .= $first . ($mixed ? $rest : mb_strtolower($rest));
    }
    return $out;
}

/**
 * Customer name guard: the client's name only — no "(Agency-Agent)" tag, which the Hub
 * adds to the folder name itself. Returns the error message, or null when the name is fine.
 */
function bs_customer_name_error(string $name): ?string {
    if (preg_match('/[()\[\]]/', $name)) {
        return 'Write only the client name — the Hub adds (Agency-Agent) itself.';
    }
    return null;
}

/**
 * "MARIO ROSSI" / "mario rossi" → "Mario Rossi": only words typed all-lower or all-upper are fixed (mixed case kept);
 * parts joined by "-" or "'" are capitalised too. Same as fixNameCase() in staging.php (Incoming approve, auto-assign).
 */
function bs_fix_name_case(string $name): string {
    $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY);
    foreach ($words as &$w) {
        if ($w !== mb_strtolower($w) && $w !== mb_strtoupper($w)) continue;
        $w = preg_replace_callback("/(^|[-'’])(\S)/u", function ($m) { return $m[1] . mb_strtoupper($m[2]); }, mb_strtolower($w));
    }
    unset($w);
    return implode(' ', $words);
}

/**
 * Single first name + "firstname.surname@" / "firstnamesurname91@" / "s.surname@" → "Firstname Surname"; '' when the
 * email gives no safe guess. Same as guessSurnameFromEmail() in staging.php.
 */
function bs_guess_surname_from_email(string $name, string $email): string {
    $first = trim($name);
    if ($first === '' || preg_match('/\s/u', $first) || !preg_match("/^[a-zà-ÿ'-]{2,}$/iu", $first)) return '';
    $local = mb_strtolower((string)strtok($email, '@'));
    $f = mb_strtolower($first);
    $tokens = array();
    foreach (preg_split('/[._\-+]+/', $local) as $t) {
        $t = preg_replace('/[^a-zà-ÿ]/u', '', $t);
        if ($t !== '') $tokens[] = $t;
    }
    $surname = '';
    if (count($tokens) >= 2) {
        $i = -1;
        foreach ($tokens as $j => $t) if ($t === $f || $t === mb_substr($f, 0, 1)) { $i = $j; break; }
        $rest = array();
        foreach ($tokens as $j => $t) if ($j !== $i && mb_strlen($t) >= 3) $rest[] = $t;
        if ($i !== -1 && count($rest) === 1) $surname = $rest[0];
    } elseif (count($tokens) === 1) {
        $t = $tokens[0]; $lt = mb_strlen($t); $lf = mb_strlen($f);
        if (mb_substr($t, 0, $lf) === $f && $lt - $lf >= 3) $surname = mb_substr($t, $lf);
        elseif (mb_substr($t, -$lf) === $f && $lt - $lf >= 3) $surname = mb_substr($t, 0, $lt - $lf);
    }
    return $surname !== '' ? bs_fix_name_case($first . ' ' . $surname) : '';
}

/**
 * Folder name for a new request, e.g. "PatriziaFiorini(TVT-PS-Roberto)".
 * $directTag replaces "Drct" for a direct client, e.g. "EleonoraOngaro" (blog referral).
 */
function bs_request_folder_name(PDO $db, string $customerName, string $channel, $agencyId, $agentId,
                                string $directTag = 'Drct'): string {
    $agStmt = $db->prepare("SELECT name FROM agents WHERE id = ? LIMIT 1");
    $agStmt->execute([$agentId]);
    $agRow     = $agStmt->fetch(PDO::FETCH_ASSOC);
    $agentName = $agRow ? str_replace(' ', '', $agRow['name']) : 'Unknown';

    $agencyNome = '';
    if ($channel === 'agency' && $agencyId) {
        $agencyStmt = $db->prepare("SELECT nome, short_name, type FROM agencies WHERE id = ? LIMIT 1");
        $agencyStmt->execute([$agencyId]);
        $agencyRow = $agencyStmt->fetch(PDO::FETCH_ASSOC);
        if ($agencyRow) {
            $raw        = $agencyRow['short_name'] ?: $agencyRow['nome'];
            $agencyNome = preg_replace('/[^\w\-]/', '', $raw);
            // The type's suffix always (-PS Promoservice, -LAM Lamprati, -ELE Elena), also when the short name was stored without it
            // (27 Nov 2026: 56 agencies, e.g. Gate65 → "(Gate65-Roberto)"); same rule as api_create_request.php.
            $agencyNome = agency_with_suffix($agencyNome, (string)($agencyRow['type'] ?? ''));
        }
    }

    $namePart = bs_camel_case($customerName);
    switch ($channel) {
        case 'agency': $suffix = "({$agencyNome}-{$agentName})"; break;
        case 'sb':     $suffix = "({$agentName}-SB)";            break;
        case 'other':  $suffix = "({$agentName})";               break;
        default:       $suffix = "({$agentName}-{$directTag})";  break;
    }
    return $namePart . $suffix;
}

/**
 * $folder with its last "(…)" tag rebuilt as bs_request_folder_name() would build it, everything before
 * and after the tag kept (booking folders: "09_28SEP_Name(Tag)_START…_BALANCE"):
 *   agency → (Short-Agent), sb → (Agent-SB), other → (Agent), direct → (Agent-Drct).
 * Direct: a custom direct tag (blog referral "Agent-EleonoraOngaro") is kept when the current tag starts
 * with $oldAgent + "-". null when the folder has no tag, the agent name is empty, the channel is unknown
 * or an agency tag has no agency short name. Used by bs_agency_tag_hint() and bs_reassign_request().
 */
function bs_folder_retag(string $folder, string $channel, $agencyShort, string $agentName, string $oldAgent = ''): ?string {
    if (!preg_match_all('/\(([^()]*)\)/', $folder, $m, PREG_OFFSET_CAPTURE)) return null;
    $last  = count($m[0]) - 1;
    $tag   = $m[1][$last][0];
    $agent = str_replace(' ', '', $agentName);
    if ($agent === '') return null;
    switch ($channel) {
        case 'agency':
            $short = preg_replace('/[^\w\-]/', '', (string)$agencyShort);
            if ($short === '') return null;
            $new = $short . '-' . $agent;
            break;
        case 'sb':    $new = $agent . '-SB'; break;
        case 'other': $new = $agent;         break;
        case 'direct':
            $old  = str_replace(' ', '', $oldAgent);
            $rest = 'Drct';
            if ($old !== '' && stripos($tag, $old . '-') === 0 && strlen($tag) > strlen($old) + 1) $rest = substr($tag, strlen($old) + 1);
            $new = $agent . '-' . $rest;
            break;
        default: return null;
    }
    return substr_replace($folder, '(' . $new . ')', $m[0][$last][1], strlen($m[0][$last][0]));
}

/**
 * Check a hand-edited request folder name: "Name(Tag)", exactly one "(…)" tag at the
 * end, no path separators. Returns '' when valid, else the error message.
 */
function bs_folder_name_error(string $name): string {
    $name = trim($name);
    if ($name === '') return 'Folder name is empty.';
    if (preg_match('#[/\\\\]#', $name)) return 'Folder name must not contain "/" or "\\".';
    if (!preg_match('/^[^()]+\([^()]+\)$/u', $name)) {
        return 'Folder name must be Name(Tag) with exactly one "(…)" tag at the end, e.g. MarioRossi(Roberto-Drct).';
    }
    return '';
}

/**
 * After an agency change: does the folder's (Agency-Agent) tag still name that agency?
 * $r = request row (practice_code, group_folder, agent_id). Checks the last (…) group of
 * the folder; a GRP member: its own subfolder when that has a tag (the member's agency comes from
 * there, not from the group — 27 Nov 2026), else the parent. Returns null when it matches (or nothing
 * to compare), else ['message' => …, 'suggested_name' => folder name with the tag rebuilt].
 * The folder itself is not renamed here: that is rename_folder / BackOffice "Rename…".
 */
function bs_agency_tag_hint(PDO $db, array $r, $agencyId): ?array {
    $pc = trim((string)($r['practice_code'] ?? ''));
    $gf = trim((string)($r['group_folder'] ?? ''));
    $folder = ($gf !== '' && $pc !== $gf && strpos($pc, '(') !== false) ? $pc : ($gf ?: $pc);
    if ($folder === '' || !(int)$agencyId) return null;
    $st = $db->prepare("SELECT nome, short_name, type FROM agencies WHERE id = ?");
    $st->execute([(int)$agencyId]);
    $ag = $st->fetch(PDO::FETCH_ASSOC);
    if (!$ag) return null;
    // With the type's suffix (5 Dec 2026): a Promoservice agency's folder without -PS gets a hint too (Casadio / Palese).
    $short = agency_with_suffix(preg_replace('/[^\w\-]/', '', $ag['short_name'] ?: $ag['nome']), (string)($ag['type'] ?? ''));
    if ($short === '' || !preg_match_all('/\(([^()]*)\)/', $folder, $m, PREG_OFFSET_CAPTURE)) return null;

    $last = count($m[0]) - 1;
    $tag  = $m[1][$last][0];
    if (stripos($tag, $short . '-') === 0) return null;   // "TVT-PS-Roberto" names agency "TVT-PS" (or "TVT", type savannah)

    $st = $db->prepare("SELECT name FROM agents WHERE id = ?");
    $st->execute([(int)($r['agent_id'] ?? 0)]);
    $agent = str_replace(' ', '', (string)($st->fetchColumn() ?: ''));
    if ($agent === '') { $p = strrpos($tag, '-'); $agent = $p === false ? $tag : substr($tag, $p + 1); }

    $suggested = bs_folder_retag($folder, 'agency', $short, $agent);
    if ($suggested === null) return null;
    return ['message' => 'The folder tag (' . $tag . ') does not name agency ' . $short . '. Suggested folder name: '
                       . $suggested . ' — rename it with rename_folder / BackOffice "Rename…".',
            'suggested_name' => $suggested];
}

/**
 * Create a request: duplicate check → Dropbox folder (+ subfolders, CustomerInfo.txt)
 * → DB row → optional agent notification.
 *
 * $v keys: date_received, customer_name, email, whatsapp, source, channel, agency_id,
 *          agent_id, destination, period, pax, status, value_usd, commission_pct,
 *          commission_usd, date_paid, initial_request, notes  (strings, '' = empty);
 *          optional agency_contact_id (consultant; else matched by email — commission_service.php)
 * $opt:    dropbox_skip (bool), dup_override (bool), notify_agent (bool),
 *          creator_user_id (int), dry_run (bool),
 *          direct_tag (string, replaces "Drct" for channel direct — Incoming blog referral),
 *          folder_name (string, explicit folder name; checked with bs_folder_name_error()),
 *          initial_request_optional (bool — Incoming leads may arrive without text)
 *
 * Returns ['ok'=>bool, 'errors'=>[], 'error_code'=>''|'validation'|'duplicate'|'folder_exists'|'dropbox',
 *          'dup_candidates'=>[], 'request_id', 'folder_name', 'dropbox_path', 'notify'=>['sent','error'],
 *          'agency_contact_id', 'warnings'=>[] (e.g. "Which consultant?")].
 * Validation of caller-specific rules (staff restrictions, status list) stays with the caller.
 */
function bs_create_request(PDO $db, array $v, array $opt = []): array {
    $dropboxSkip = !empty($opt['dropbox_skip']);
    $out = ['ok' => false, 'errors' => [], 'error_code' => '', 'dup_candidates' => [],
            'request_id' => 0, 'folder_name' => '', 'dropbox_path' => '',
            'notify' => ['sent' => false, 'error' => null]];

    foreach (['date_received','customer_name','email','whatsapp','source','channel','agency_id','agent_id',
              'destination','period','pax','status','value_usd','commission_pct','commission_usd',
              'date_paid','initial_request','notes'] as $k) {
        $v[$k] = trim((string)($v[$k] ?? ''));
    }
    if ($v['source'] === '')  $v['source'] = 'Email';
    if ($v['status'] === '')  $v['status'] = 'Inquiry';
    if ($v['channel'] === '') $v['channel'] = 'agency';
    if ($v['value_usd'] !== '' && $v['commission_pct'] !== '') {
        $v['commission_usd'] = (string)round((float)$v['value_usd'] * (float)$v['commission_pct'] / 100, 2);
    }

    // ── Validate ──────────────────────────────────────────────────────────────
    $errors = [];
    if (!$v['customer_name'])   $errors[] = 'Customer name is required.';
    elseif ($ne = bs_customer_name_error($v['customer_name'])) $errors[] = $ne;
    if (!$v['date_received'])   $errors[] = 'Date received is required.';
    if (!$dropboxSkip && !$v['initial_request'] && empty($opt['initial_request_optional'])) {
        $errors[] = 'Initial Request is required.';
    }
    if (!$v['agent_id'])        $errors[] = 'Please select an agent.';
    if ($v['channel'] === 'agency' && !$v['agency_id']) $errors[] = 'Please select an agency.';
    if ((int)($v['agency_contact_id'] ?? 0) > 0) {
        require_once __DIR__ . '/commission_service.php';
        if ($ce = comm_contact_check($db, $v['channel'] === 'agency' ? (int)$v['agency_id'] : 0, (int)$v['agency_contact_id'])) $errors[] = $ce;
    }
    $directTag = trim((string)($opt['direct_tag'] ?? '')) ?: 'Drct';
    if (!preg_match('/^[A-Za-z0-9]+$/', $directTag)) $errors[] = 'Invalid folder tag.';
    $folderOverride = trim((string)($opt['folder_name'] ?? ''));
    if ($folderOverride !== '' && ($fe = bs_folder_name_error($folderOverride)) !== '') $errors[] = $fe;
    if ($errors) { $out['errors'] = $errors; $out['error_code'] = 'validation'; return $out; }

    // ── Duplicate check BEFORE inserting (same checks as Incoming) ────────────
    // Agency requests: the same agency contact sends many requests, so a shared
    // email / WhatsApp is not a duplicate — check the name only.
    if (empty($opt['dup_override'])) {
        require_once __DIR__ . '/dup_check.php';
        $isAgency = $v['channel'] === 'agency';
        $dups = [];
        foreach (find_duplicate_candidates($db, $v['customer_name'],
                     $isAgency ? '' : $v['email'], $isAgency ? '' : $v['whatsapp']) as $c) {
            if ($c['severity'] !== 'weak') $dups[] = $c;
        }
        if ($dups) {
            $out['dup_candidates'] = $dups;
            $out['errors'][]  = 'Possible duplicate found — review the matches below, then tick "Create anyway" if this really is a new booking.';
            $out['error_code'] = 'duplicate';
            return $out;
        }
    }

    // ── Folder name ───────────────────────────────────────────────────────────
    $folderName    = $folderOverride !== '' ? $folderOverride
                   : bs_request_folder_name($db, $v['customer_name'], $v['channel'], $v['agency_id'], $v['agent_id'], $directTag);
    $dropboxPath   = DROPBOX_BASE_PATH . '/' . $folderName;
    $dropboxWebUrl = 'https://www.dropbox.com/home' . $dropboxPath;
    $out['folder_name']  = $folderName;
    $out['dropbox_path'] = $dropboxPath;
    if (!empty($opt['dry_run'])) {   // Agent API: report what would be created, write nothing
        $out['ok'] = true; $out['dry_run'] = true; $out['values'] = $v;
        return $out;
    }

    // ── Dropbox folder (unless "already exists" flag is set) ──────────────────
    $folderMeta = null;   // create_folder answer: its id is the stable link (folder_link_service.php)
    if (!$dropboxSkip) {
        require_once __DIR__ . '/../dropbox_helper.php';
        try {
            $token = dropbox_get_access_token();
            $folderMeta = dropbox_create_folder($token, $dropboxPath, true); // throwOnConflict=true

            foreach (['bookings','complain','flights','guestcomments','insurance',
                      'IntFlights','invoices','mails','old','passports','vouchers'] as $sub) {
                try { dropbox_create_folder($token, $dropboxPath . '/' . $sub); }
                catch (RuntimeException $e) { /* non-blocking */ }
            }

            $waDigits = preg_replace('/\D/', '', $v['whatsapp']);
            $txtContent =
                "CUSTOMER:\r\n\r\n"
              . "Name:        " . $v['customer_name'] . "\r\n"
              . "Email:       " . $v['email'] . "\r\n"
              . "WhatsApp:    " . $v['whatsapp'] . "\r\n\r\n\r\n"
              . "REQUEST DETAILS:\r\n\r\n"
              . $v['initial_request'] . "\r\n\r\n\r\n"
              . "WHATSAPP link\r\n"
              . "Add phone number with international code without + or spaces and use the following link to chat with customer on whatsapp web\r\n"
              . "https://web.whatsapp.com/send?phone=" . $waDigits . "\r\n\r\n"
              . "CUSTOMERS FULL NAMES:\r\n\r\n\r\n\r\n"
              . "ARRIVAL/DEPARTURE DETAILS - FLIGHTS:\r\n\r\n\r\n\r\n\r\n\r\n"
              . "DIETARY RESTRICTIONS:\r\n\r\n\r\n\r\n"
              . "NOTES:\r\n\r\n";
            dropbox_upload_text($token, $dropboxPath . '/CustomerInfo.txt', $txtContent);

        } catch (RuntimeException $e) {
            $msg = $e->getMessage();
            if (strpos($msg, 'already exists') !== false) {
                $out['errors'][]   = 'Dropbox folder already exists: ' . $folderName . ' — check for duplicates before proceeding.';
                $out['error_code'] = 'folder_exists';
            } else {
                $out['errors'][]   = 'Dropbox error: ' . $msg;
                $out['error_code'] = 'dropbox';
            }
            return $out;
        }
    }

    // ── INSERT ────────────────────────────────────────────────────────────────
    $db->prepare("
        INSERT INTO requests
          (practice_code, date_received, customer_name, email, whatsapp, source, channel, agency_id, agent_id,
           destination, period, pax, status, value_usd, commission_pct, commission_usd,
           date_paid, initial_request, dropbox_url, notes)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
    ")->execute([
        $folderName,
        $v['date_received'],
        $v['customer_name'],
        $v['email']           ?: null,
        $v['whatsapp']        ?: null,
        $v['source'],
        $v['channel'],
        ($v['channel'] === 'agency' && $v['agency_id']) ? (int)$v['agency_id'] : null,
        $v['agent_id']        ?: null,
        $v['destination']     ?: null,
        $v['period']          ?: null,
        $v['pax']             ?: null,
        $v['status'],
        $v['value_usd']       !== '' ? $v['value_usd']      : null,
        $v['commission_pct']  !== '' ? $v['commission_pct'] : null,
        $v['commission_usd']  !== '' ? $v['commission_usd'] : null,
        $v['date_paid']       ?: null,
        $dropboxSkip ? null : ($v['initial_request'] ?: null),
        $dropboxWebUrl,
        $v['notes']           ?: null,
    ]);
    $out['request_id'] = (int)$db->lastInsertId();
    if ($folderMeta) {
        require_once __DIR__ . '/folder_link_service.php';
        folder_id_store($db, $out['request_id'], $folderMeta);
    }
    // Agency contact (consultant) → commission split (commission_service.php): given, else matched by the email.
    if ($v['channel'] === 'agency' && $v['agency_id']) {
        try {
            require_once __DIR__ . '/commission_service.php';
            comm_schema($db);
            $cid = (int)($v['agency_contact_id'] ?? 0);
            if ($cid && comm_contact_check($db, (int)$v['agency_id'], $cid)) $cid = 0;
            if (!$cid && $v['email'] !== '') $cid = (int)comm_contact_for_email($db, (int)$v['agency_id'], $v['email']);
            if ($cid) $db->prepare("UPDATE requests SET agency_contact_id = ? WHERE id = ?")->execute([$cid, $out['request_id']]);
            $out['agency_contact_id'] = $cid ?: null;
            if (!$cid && comm_agency_needs_contact($db, (int)$v['agency_id'])) {
                $out['warnings'][] = 'Which consultant? This agency has consultants with their own commercial referrer — set the agency contact on the request.';
            }
        } catch (Throwable $e) {
            error_log('bs_create_request contact: ' . $e->getMessage());
        }
    }
    assign_touch($db, $out['request_id']);
    $out['ok'] = true;
    timeline_log($out['request_id'], 'client_request', $dropboxSkip ? 'Request imported from folder' : 'Request received',
                 ['body' => tl_cut($v['initial_request'], 500), 'refs' => ['dropbox_path' => $dropboxPath ?? null]]);

    // ── Notify agent (non-fatal) ──────────────────────────────────────────────
    require_once __DIR__ . '/../notifications.php';
    try {
        $out['notify'] = notify_agent_new_request(
            $db, (int)$v['agent_id'], (int)($opt['creator_user_id'] ?? 0),
            $out['request_id'], $v['customer_name'], $folderName, !empty($opt['notify_agent'])
        );
    } catch (Throwable $e) {
        $out['notify'] = ['sent' => false, 'error' => 'Notification failed: ' . $e->getMessage()];
    }
    return $out;
}

// ════════════════════════════════════════════════════════════════════════════
//  Standard programs
// ════════════════════════════════════════════════════════════════════════════

/** Program groups: group label => [program label => [['src','dst'], …]]. */
function bs_std_programs(): array {
    static $groups = null;
    if ($groups === null) $groups = require __DIR__ . '/std_programs.php';
    return $groups;
}

/**
 * Programs temporarily switched off: label => reason. Their checkbox is greyed out and
 * copy refuses them; the std_programs.php entry stays so already-copied files are still
 * recognised. Remove the line to re-enable once the template is back in Dropbox.
 */
function bs_std_programs_disabled(): array {
    return [
        'Baobab'          => 'Template BaobabDeluxe2025_Calc.xlsx missing (not in it/ nor Agenzia/2026-27)',
        'Lux Duma'        => 'Template LUXDuma_Calc.xlsx missing (not in it/ nor Agenzia/2026-27)',
        'Lux Pumba'       => 'Template LUXPumba_Calc.xlsx missing (not in it/ nor Agenzia/2026-27)',
        'Duma+Pemba'      => 'Template Beach/DumaPemba_Calc.xlsx missing',
        'Zanzibar Safari' => 'Template Beach/SavannahExplorers_ZanzibarSafari.docx missing',
    ];
}

/** Next free ProgNumber in a Dropbox folder: max existing NN_ prefix + 1, 2 digits. */
function bs_next_prognum(string $token, string $destDir): string {
    $max = 0;
    foreach (dropbox_list_files($token, $destDir) as $fn) {
        if (preg_match('/^(\d{1,3})_/', $fn, $mm)) {
            $n = (int)$mm[1];
            if ($n > $max) $max = $n;
        }
    }
    return str_pad((string)($max + 1), 2, '0', STR_PAD_LEFT);
}

/**
 * Customer part of a folder name, as copy_program puts it in the file names (also after the
 * confirm): "07_27JUL_Rossi(BTG-Roberto)_START27JUL_…_PROGRESS" → "Rossi(BTG-Roberto)".
 * A pre-confirmation name "Rossi(BTG-Roberto)" is returned unchanged.
 */
function fs_name_core(string $name): string {
    $s = preg_replace('/^\d{1,2}_\d{1,2}[A-Za-z]{3}_/', '', trim($name));
    return (string)preg_replace('/_START.*$/i', '', (string)$s);
}

/** ProgNumber as written in file names: digits padded to 2 ("2" / 2 → "02"); anything else trimmed as is. */
function bs_prognum_norm($prognum): string {
    $p = trim((string)$prognum);
    return ctype_digit($p) && strlen($p) < 2 ? str_pad($p, 2, '0', STR_PAD_LEFT) : $p;
}

/**
 * Name copy_program gives a template in the request folder: {ProgNumber}_{Customer}_{dst},
 * Customer = fs_name_core(folder name) — the same base before and after the confirm.
 */
function bs_program_file_name(string $prognum, string $folderName, string $dst): string {
    return $prognum . '_' . fs_name_core($folderName) . '_' . $dst;
}

/** Every name a template file may carry in a request folder: dst first, then its earlier names ('old'). */
function bs_program_dst_names(array $f): array {
    return array_values(array_unique(array_merge([$f['dst']], (array)($f['old'] ?? []))));
}

/**
 * Programmes copy_program left in a request folder, recognised from the folder's file
 * names ($files) by bs_program_file_name() + the std_programs.php map (dst or an 'old'
 * name). One entry per (program, NN) found by its Word or its Calc:
 *   ['label', 'prognum', 'word' (expected name), 'word_present', 'calc', 'calc_present'].
 */
function bs_copied_programs(array $files, string $folderName): array {
    $have = [];
    foreach ($files as $fn) $have[strtolower($fn)] = $fn;
    $nums = [];
    foreach ($files as $fn) if (preg_match('/^(\d{1,3})_/', $fn, $m)) $nums[$m[1]] = true;
    // First name present among the candidates, else the current one (expected name).
    $pick = function (string $nn, ?array $dsts) use ($have, $folderName): array {
        if ($dsts === null) return [null, false];
        foreach ($dsts as $d) {
            // Customer-part name first; then the whole folder name (copies made in a confirmed
            // folder before 22 Nov 2026 carried it).
            foreach ([bs_program_file_name($nn, $folderName, $d), $nn . '_' . trim($folderName) . '_' . $d] as $fn) {
                if (isset($have[strtolower($fn)])) return [$have[strtolower($fn)], true];
            }
        }
        return [bs_program_file_name($nn, $folderName, $dsts[0]), false];
    };
    $out = [];
    foreach (bs_std_programs() as $progs) {
        foreach ($progs as $label => $tpl) {
            $wordDst = $calcDst = null;
            foreach ($tpl as $f) {
                if (preg_match('/\.docx?$/i', $f['dst'])) $wordDst = bs_program_dst_names($f);
                elseif (preg_match('/\.xlsx$/i', $f['dst'])) $calcDst = bs_program_dst_names($f);
            }
            foreach (array_keys($nums) as $nn) {
                $nn = (string)$nn;
                list($word, $wp) = $pick($nn, $wordDst);
                list($calc, $cp) = $pick($nn, $calcDst);
                if (!$wp && !$cp) continue;
                $out[] = ['label' => $label, 'prognum' => $nn,
                          'word' => $word, 'word_present' => $wp,
                          'calc' => $calc, 'calc_present' => $cp];
            }
        }
    }
    return $out;
}

/**
 * Copy standard program templates into a request's folder, renamed
 * {ProgNumber}_{Customer}_{dst} (bs_program_file_name: customer part of the folder name, also
 * in a confirmed /001_Safari folder). $prognum '' = next free number; "2" → "02".
 * $withWord false (Agent API default, 9 Dec 2026): the programme Word template is not copied
 * (listed in 'not_copied_word': ITI makes the client programme); a programme with no Calc template
 * then goes to 'missing'. The Hub page passes true (Word + Calc, as before).
 * Returns ['ok','msg','prognum','summary','copied','skipped','missing','unknown','disabled','not_copied_word'].
 */
function bs_copy_programs(PDO $db, int $reqId, string $prognum, array $programs, bool $withWord = true): array {
    $prognum = bs_prognum_norm($prognum);
    if ($prognum !== '' && preg_match('#[\\\\/:*?"<>|]#', $prognum)) {
        return ['ok' => false, 'msg' => 'Enter a valid ProgNumber (no \\ / : * ? " < > |).'];
    }
    if (!$programs) return ['ok' => false, 'msg' => 'Select at least one program.'];

    $rq = $db->prepare("SELECT id, practice_code, group_folder, dropbox_url, start_date FROM requests WHERE id=?");
    $rq->execute([$reqId]);
    $rr = $rq->fetch(PDO::FETCH_ASSOC);
    if (!$rr) return ['ok' => false, 'msg' => 'Request not found.'];

    // Destination = the request's real Dropbox folder — works whether the booking
    // is still pre-confirmation (/YYYY/…) or already confirmed (/001_Safari/…);
    // moved / renamed outside the Hub: re-linked by its Dropbox folder id first.
    try {
        require_once __DIR__ . '/../dropbox_helper.php';
        require_once __DIR__ . '/folder_link_service.php';
        $rr = folder_heal($db, dropbox_get_access_token(), $rr);
    } catch (Throwable $e) { /* the copy reports a missing folder */ }
    $destDir    = req_folder_path($rr);
    $folderName = trim($rr['practice_code'] ?? '');
    if ($destDir === '' || $folderName === '') {
        return ['ok' => false, 'msg' => 'This request has no Dropbox folder yet — cannot copy programs.'];
    }

    // {YEAR} for the group-template sources: folder year if pre-confirmation,
    // else the booking's start year, else current year.
    $seg = explode('/', ltrim($destDir, '/'));
    if (isset($seg[0]) && preg_match('/^\d{4}$/', $seg[0]))          $year = $seg[0];
    elseif (!empty($rr['start_date']) && preg_match('/^(\d{4})/', $rr['start_date'], $ym)) $year = $ym[1];
    else                                                             $year = date('Y');

    // Flatten the grouped program map by label.
    $byLabel = [];
    foreach (bs_std_programs() as $progs) foreach ($progs as $label => $files) $byLabel[$label] = $files;

    require_once __DIR__ . '/../dropbox_helper.php';
    $token = dropbox_get_access_token();
    if ($prognum === '') $prognum = bs_next_prognum($token, $destDir);

    $disabledMap = bs_std_programs_disabled();
    $copied = []; $skipped = []; $missing = []; $unknown = []; $disabled = []; $notWord = [];
    foreach ($programs as $label) {
        if (!isset($byLabel[$label])) { $unknown[] = $label; continue; }
        if (isset($disabledMap[$label])) { $disabled[] = $label . ' — ' . $disabledMap[$label]; continue; }
        if (!$withWord) {
            $hasCalc = false;
            foreach ($byLabel[$label] as $f) if (preg_match('/\.xlsx$/i', $f['dst'])) $hasCalc = true;
            if (!$hasCalc) { $missing[] = $label . ' — no Calc template — pass with_word: true'; continue; }
        }
        foreach ($byLabel[$label] as $f) {
            if (!$withWord && preg_match('/\.docx?$/i', $f['dst'])) {
                $notWord[] = bs_program_file_name($prognum, $folderName, $f['dst']);
                continue;
            }
            $src  = str_replace('{YEAR}', $year, $f['src']);
            $base = bs_program_file_name($prognum, $folderName, $f['dst']);
            $res  = dropbox_copy_file($token, $src, $destDir . '/' . $base);
            if      ($res === 'copied') $copied[]  = $base;
            elseif  ($res === 'exists') $skipped[] = $base;
            else                        $missing[] = basename($src); // src_missing
        }
    }

    $parts = [];
    if ($copied)  $parts[] = count($copied) . ' copied';
    if ($skipped) $parts[] = count($skipped) . ' skipped (already there)';
    if ($missing) $parts[] = count($missing) . ' template(s) missing';
    if ($unknown) $parts[] = count($unknown) . ' unknown';
    if ($disabled) $parts[] = count($disabled) . ' disabled';
    if ($notWord) $parts[] = count($notWord) . ' Word template(s) not copied (Calc only)';
    if ($copied) {
        $done = array_values(array_diff(array_intersect($programs, array_keys($byLabel)), array_keys($disabledMap)));
        timeline_log($reqId, 'program_update', 'Copied program ' . implode(', ', $done),
                     ['body' => implode("\n", $copied), 'refs' => ['dropbox_path' => $destDir]]);
    }
    return [
        'ok'       => true,
        'prognum'  => $prognum,
        'folder'   => $destDir,
        'summary'  => $parts ? implode(', ', $parts) : 'Nothing to do',
        'copied'   => $copied,
        'skipped'  => $skipped,
        'missing'  => $missing,
        'unknown'  => $unknown,
        'disabled' => $disabled,
        'not_copied_word' => $notWord,
    ];
}

// ════════════════════════════════════════════════════════════════════════════
//  Confirm Safari
// ════════════════════════════════════════════════════════════════════════════

/** label => [folder suffix inserted inside (), requests.destination value]. */
function bs_confirm_destinations(): array {
    return [
        'Safari / Safari & Beach — Tanzania' => ['',             'Tanzania'],
        'Trekking Kilimanjaro / Meru'        => ['-TREK',        'Tanzania'],
        'Only Zanzibar'                      => ['-ZNZ',         'Tanzania'],
        'Safari Kenya-Tanzania'              => ['-TZ-KENYA',    'Kenya'],
        'Safari Kenya'                       => ['-KENYA',       'Kenya'],
        'Uganda'                             => ['-UGANDA',      'Uganda'],
        'Namibia'                            => ['-NAMIBIA',     'Namibia'],
        'South Africa'                       => ['-SOUTHAFRICA', 'South Africa'],
        'Rwanda'                             => ['-RWANDA',      'Rwanda'],
        'Madagascar'                         => ['-MADAGASCAR',  'Madagascar'],
        'Botswana'                           => ['-BOTSWANA',    'Botswana'],
        'Staff / Internal'                   => ['-STAFF',       'Staff'],
    ];
}

function bs_confirm_months(): array {
    return ['JAN'=>'01','FEB'=>'02','MAR'=>'03','APR'=>'04','MAY'=>'05','JUN'=>'06',
            'JUL'=>'07','AUG'=>'08','SEP'=>'09','OCT'=>'10','NOV'=>'11','DEC'=>'12'];
}

/**
 * Build the confirmed folder name from the entered dates, mirroring the Java
 * "Confirm Safari" rules exactly:
 *   {MM}_{START}_{custname}_START{START}[_MIDT{MID}][_MIDT{MID2}]_END{END}_PROGRESS
 * with the destination suffix inserted before the last ')'. Hard-format errors
 * (bad month / wrong length) are returned in $errors and yield null.
 *
 * $start/$mid/$mid2 are DDMMM (e.g. 05JAN); $end is DDMMMYYYY (e.g. 18JAN2026).
 * "NA" or empty middles are skipped.
 */
function bo_confirmed_name(string $custname, string $start, string $mid, string $mid2,
                           string $end, string $destSuffix, array $months, array &$errors): ?string {
    $errors = [];
    $custname = trim($custname);
    $start = strtoupper(trim($start));
    $mid   = strtoupper(trim($mid));
    $mid2  = strtoupper(trim($mid2));
    $end   = strtoupper(trim($end));

    $monOf = function (string $s) use ($months): string {
        foreach ($months as $abbr => $num) { if (strpos($s, $abbr) !== false) return $num; }
        return '00';
    };

    // Start date: DDMMM, valid month, exactly 5 chars.
    $month = $monOf($start);
    if ($month === '00') { $errors[] = 'Start Date month is wrong — use DDMMM, e.g. 05JAN.'; }
    if (strpos($start, 'NA') !== false || strlen($start) !== 5) {
        $errors[] = 'Start Date must be DDMMM (5 characters), e.g. 05JAN.';
    }

    // End date: DDMMMYYYY, valid month, exactly 9 chars.
    $endMonth = $monOf($end);
    if ($endMonth === '00') { $errors[] = 'End Date month is wrong — use DDMMMYYYY, e.g. 18JAN2026.'; }
    if (strpos($end, 'NA') !== false || strlen($end) !== 9) {
        $errors[] = 'End Date must be DDMMMYYYY (9 characters), e.g. 18JAN2026.';
    }

    // Middle dates (optional): DDMMM. Middle 2 only considered if middle 1 is set.
    $hasMid  = ($mid  !== '' && strpos($mid, 'NA')  === false);
    $hasMid2 = $hasMid && ($mid2 !== '' && strpos($mid2, 'NA') === false);
    if ($hasMid  && strlen($mid)  !== 5) { $errors[] = 'Middle Date must be DDMMM (5 characters), e.g. 10JAN.'; }
    if ($hasMid2 && strlen($mid2) !== 5) { $errors[] = 'Middle Date 2 must be DDMMM (5 characters), e.g. 12JAN.'; }

    if ($errors) return null;

    $name = $month . '_' . $start . '_' . $custname . '_START' . $start;
    if ($hasMid)  $name .= '_MIDT' . $mid;
    if ($hasMid2) $name .= '_MIDT' . $mid2;
    $name .= '_END' . $end . '_PROGRESS';

    if ($destSuffix !== '') {
        $close = strrpos($name, ')');
        if ($close !== false) {
            $name = substr($name, 0, $close) . $destSuffix . substr($name, $close);
        }
    }
    return $name;
}

// bo_grp_insert() ("_GRP{code}{Programme}" before the first '(', normalised) lives in grp_program_service.php.

/**
 * A GRP participant's own sub-folder at confirmation (Create GRP / Add to GRP): the customer folder + _PROGRESS
 * (Roberto, 27 Nov 2026). A client joining a group already at DEPOSIT may have services of his own (sea in Zanzibar…):
 * his PROGRESS → first payment tag goes through the booking gate, which blocks on his own services only. Members in
 * PROGRESS do not count for the parent's tag (grp_client_tag()).
 */
function bo_grp_member_name(string $folder): string {
    $base = preg_replace('/(_(BALANCE-CASH|BALANCE|DEPOSIT|PROGRESS|PROVISIONAL|PAID|CANCELLED|BOOKED))?(_CK)?$/i', '', trim($folder));
    return $base . '_PROGRESS';
}

/** Valid GRP code = 4 digits DDMM, day 1-31, month 1-12 (mirrors the Java check). */
function bo_grp_code_valid(string $code): bool {
    if (!preg_match('/^\d{4}$/', $code)) return false;
    $d = (int)substr($code, 0, 2); $m = (int)substr($code, 2);
    return $d >= 1 && $d <= 31 && $m >= 1 && $m <= 12;
}

/** 'DDMM' from a Y-m-d start date, or '' if not parseable. */
function bo_grp_code_from_ymd(?string $ymd): string {
    if (!$ymd) return '';
    $ts = strtotime($ymd);
    return $ts !== false ? date('dm', $ts) : '';
}

/**
 * Existing GRP folders under /001_Safari for "GRP{code}" (the programme may sit anywhere in the
 * name, bo_grp_split()): 'match' = same programme or none written, 'same', 'other' (another
 * programme: a different group), 'info' = name => bo_grp_normalise(). $prog null = every group of the code.
 */
function bo_find_grps(string $token, string $code, ?string $prog = null): array {
    $empty = ['match' => [], 'same' => [], 'other' => [], 'info' => []];
    if ($code === '' || !function_exists('dropbox_list_folder')) return $empty;
    try { $all = dropbox_list_folder($token, '/001_Safari'); }
    catch (Throwable $e) { return $empty; }
    return bo_grp_split($all, $code, $prog);
}

/** A Hub request filed in group folder $group (for a rename_folder scope group), or 0. */
function bo_grp_member_request(PDO $db, string $group): int {
    try {
        $st = $db->prepare("SELECT id FROM requests WHERE group_folder = ? ORDER BY id LIMIT 1");
        $st->execute([$group]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) { return 0; }
}

/**
 * Work out a Confirm Safari: target folder name(s), format errors, current Dropbox
 * location, existing GRPs and whether the confirmation is blocked. Nothing is moved.
 *
 * $in keys: start, mid, mid2 (DDMMM), end (DDMMMYYYY), dest (destination label),
 *           grp (NONE|CREATE|ADD), grpcode (DDMM), grpmain (chosen existing GRP),
 *           grp_program (Duma|Simba|Nyumbu, optional: else the request folder name, else the group Calc —
 *           grp_program_service.php; CREATE without one, or with sources that disagree, is blocked).
 *
 * Returns the plan array; 'found' = false (+ 'error') when the request/folder is
 * unusable, 'errs' = hard format errors (nothing else is resolved in that case).
 */
function bs_confirm_plan(PDO $db, int $reqId, array $in): array {
    $months = bs_confirm_months();
    $dests  = bs_confirm_destinations();

    $fStart   = strtoupper(trim((string)($in['start'] ?? '')));
    $fMid     = strtoupper(trim((string)($in['mid']   ?? '')));
    $fMid2    = strtoupper(trim((string)($in['mid2']  ?? '')));
    $fEnd     = strtoupper(trim((string)($in['end']   ?? '')));
    $fDestKey = (string)($in['dest'] ?? '');
    $destPair   = isset($dests[$fDestKey]) ? $dests[$fDestKey] : ['', ''];
    $destSuffix = $destPair[0];
    $destValue  = $destPair[1];

    $grpAction = strtoupper(trim((string)($in['grp'] ?? 'NONE')));
    if (!in_array($grpAction, ['NONE', 'CREATE', 'ADD'], true)) $grpAction = 'NONE';
    $grpCode = preg_replace('/\D/', '', (string)($in['grpcode'] ?? ''));   // digits only (DDMM)
    $grpMain = trim((string)($in['grpmain'] ?? ''));                       // chosen existing GRP (ADD)
    $progRaw = trim((string)($in['grp_program'] ?? ''));                   // Duma | Simba | Nyumbu (optional)
    $progIn  = bo_grp_prog_canon($progRaw);

    $plan = ['found' => false, 'error' => '', 'request_id' => $reqId, 'r' => null, 'old_folder' => '',
             'grp_action' => $grpAction, 'grp_code' => $grpCode, 'grp_main' => $grpMain,
             'grp_program' => null, 'grp_program_source' => '', 'prog_block' => '', 'prog_note' => '',
             'grps_other' => [], 'grp_rename' => null,
             'dest_value' => $destValue, 'dest_suffix' => $destSuffix, 'errs' => [], 'new_name' => null, 'sub_name' => null,
             'member_name' => null, 'pd' => ['start_date' => null, 'end_date' => null],
             'token' => null, 'cur_path' => null, 'dbx_err' => '', 'grps' => [],
             'block' => false, 'can_override' => false, 'block_msg' => '', 'fields' => [],
             'reopen_lost' => !empty($in['reopen_lost']), 'lost' => null,
             'program_id' => max(0, (int)($in['program_id'] ?? 0))];   // confirmed itinerary program chosen (0 = automatic)

    $stmt = $db->prepare("SELECT id, customer_name, practice_code, group_folder, dropbox_url, status, payment_status, agent_id, lost_reason
                          FROM requests WHERE id = ?");
    $stmt->execute([$reqId]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$r) { $plan['error'] = 'Request not found.'; return $plan; }
    $oldFolder = trim($r['practice_code'] ?? '');
    if ($oldFolder === '') { $plan['error'] = 'This request has no folder (practice_code) to confirm.'; return $plan; }
    $plan['found'] = true; $plan['r'] = $r; $plan['old_folder'] = $oldFolder;
    // A Lost request can be confirmed only once the user agrees to reopen it (Lost → Quoted, done by bs_confirm_commit()).
    if (($r['status'] ?? '') === 'Lost') {
        $reasons = bs_lost_reasons();
        $plan['lost'] = $reasons[$r['lost_reason'] ?? ''] ?? (string)($r['lost_reason'] ?? '');
        if (!$plan['reopen_lost']) {
            $lostErr = 'This request is Lost' . ($plan['lost'] !== '' ? ' (' . $plan['lost'] . ')' : '')
                            . ': confirm that it is reopened (status → Quoted) to continue.';
        }
    }

    // GRP code defaults to DDMM derived from the Start date when left blank.
    if ($grpAction !== 'NONE' && $grpCode === '' && strlen($fStart) >= 5 && ctype_digit(substr($fStart, 0, 2))) {
        foreach ($months as $ab => $num) {
            if (strpos($fStart, $ab) !== false) { $grpCode = substr($fStart, 0, 2) . $num; break; }
        }
    }

    // ── Build the target name(s) + validate per booking type ──────────────────
    $errs = [];
    if ($progRaw !== '' && $progIn === null && $grpAction !== 'NONE') {
        $errs[] = 'Group programme must be Duma, Simba or Nyumbu (DumaShort is a private safari, not a group).';
    }
    // Programme known before Dropbox (field, else the request folder name); the Calc is read below.
    $folderProgs = $grpAction !== 'NONE' ? bo_grp_programs_in($oldFolder) : [];
    $progPre = bo_grp_resolve_program($progIn, $folderProgs, []);
    if ($grpAction === 'ADD') {
        // No dates: the customer folder keeps its name (+ _PROGRESS) and moves into the existing GRP.
        $plan['member_name'] = bo_grp_member_name($oldFolder);
        if ($grpCode === '')                  $errs[] = 'Enter the GRP code (DDMM) to find the existing group.';
        elseif (!bo_grp_code_valid($grpCode)) $errs[] = 'GRP code must be 4 digits DDMM (e.g. 2306 = 23 Jun).';
    } else {
        $custForName = $oldFolder;
        if ($grpAction === 'CREATE') {
            if (!bo_grp_code_valid($grpCode)) $errs[] = 'GRP code must be 4 digits DDMM (e.g. 2306 = 23 Jun).';
            else $custForName = bo_grp_insert($oldFolder, $grpCode, $progPre['program']);
        }
        $buildErr = [];
        $plan['new_name'] = bo_confirmed_name($custForName, $fStart, $fMid, $fMid2, $fEnd, $destSuffix, $months, $buildErr);
        $errs = array_merge($errs, $buildErr);
        if ($plan['new_name'] !== null) { $plan['pd'] = parse_folder_dates($plan['new_name']); $plan['sub_name'] = bo_grp_member_name($oldFolder); }
    }
    if (isset($lostErr)) array_unshift($errs, $lostErr);   // Lost and reopen not agreed: nothing moves
    $plan['grp_code'] = $grpCode;
    $plan['errs']     = $errs;
    $plan['fields']   = [
        'fStart'    => $fStart, 'fMid' => $fMid, 'fMid2' => $fMid2, 'fEnd' => $fEnd,
        'fDestKey'  => $fDestKey, 'grpAction' => $grpAction, 'grpCode' => $grpCode, 'grpMain' => $grpMain,
        'grpProgram' => (string)$progIn,
    ];
    if ($errs) return $plan;

    require_once __DIR__ . '/../dropbox_helper.php';

    // Resolve the folder's current Dropbox path (url first — no search lag; then its folder id; then by name).
    try {
        $plan['token']    = dropbox_get_access_token();
        $plan['cur_path'] = bo_path_from_url($r['dropbox_url'] ?? '');
        if ($plan['cur_path'] === '' || !dropbox_path_exists($plan['token'], $plan['cur_path'])) {
            require_once __DIR__ . '/folder_link_service.php';
            $plan['cur_path'] = folder_locate($plan['token'], fl_row($db, $r)) ?? dropbox_find_folder($plan['token'], $oldFolder);
        }
    } catch (Throwable $e) { $plan['dbx_err'] = $e->getMessage(); }

    // Group programme: field → request folder name → group Calc at the top of the request folder.
    $prog = ['program' => null, 'source' => '', 'conflict' => '', 'note' => ''];
    if ($grpAction !== 'NONE') {
        $calcProgs = [];
        if ($plan['token'] && $plan['cur_path']) {
            try { $calcProgs = bo_grp_calc_programs(dropbox_list_files($plan['token'], $plan['cur_path']))['programs']; }
            catch (Throwable $e) { /* no listing: no Calc programme */ }
        }
        $prog = bo_grp_resolve_program($progIn, $folderProgs, $calcProgs);
        $plan['grp_program']        = $prog['program'];
        $plan['grp_program_source'] = $prog['source'];
        $plan['prog_note']          = $prog['note'];
        if ($prog['conflict'] !== '') {
            $plan['prog_block'] = $prog['conflict'] . ' (field "Group programme").';
        } elseif ($grpAction === 'CREATE' && $prog['program'] === null) {
            $plan['prog_block'] = 'Choose the group programme (Duma / Simba / Nyumbu).';
        }
        // CREATE: the name built before Dropbox did not know the Calc programme — rebuild it.
        if ($grpAction === 'CREATE' && $prog['program'] !== $progPre['program'] && $prog['conflict'] === '') {
            $buildErr = [];
            $plan['new_name'] = bo_confirmed_name(bo_grp_insert($oldFolder, $grpCode, $prog['program']),
                                                  $fStart, $fMid, $fMid2, $fEnd, $destSuffix, $months, $buildErr);
            if ($plan['new_name'] !== null) $plan['pd'] = parse_folder_dates($plan['new_name']);
        }
    }

    // Existing GRP folders for this code: a group of another programme is a different group.
    $found = ($grpAction !== 'NONE' && $plan['token']) ? bo_find_grps($plan['token'], $grpCode, $prog['program'])
                                                        : ['match' => [], 'same' => [], 'other' => [], 'info' => []];
    $grps = $found['match'];
    $plan['grps'] = $grps;
    $plan['grps_other'] = $found['other'];

    // ADD: auto-select the group of the same programme (else the single match); resolve its dates for the checks.
    if ($grpAction === 'ADD') {
        if ($grpMain === '' || !in_array($grpMain, $grps, true)) {
            if (count($found['same']) === 1)  $grpMain = $found['same'][0];
            elseif (count($grps) === 1)       $grpMain = $grps[0];
        }
        $plan['grp_main'] = $grpMain;
        $plan['fields']['grpMain'] = $grpMain;
        if ($grpMain !== '') {
            $gpd = parse_folder_dates($grpMain);
            $plan['pd'] = ['start_date' => $gpd['start_date'], 'end_date' => $gpd['end_date']];
            // Group name with the programme missing / in the wrong place: suggest the normalised name.
            $gi = bo_grp_normalise($grpMain, $grpCode, $prog['program'], false);
            if ($gi['conflict'] === '' && $gi['program'] !== null && $gi['changed']) {
                $plan['grp_rename'] = ['from' => $grpMain, 'to' => $gi['name'],
                                       'request_id' => bo_grp_member_request($db, $grpMain) ?: null];
            }
        }
    }

    // ── Decide whether the confirmation is blocked ────────────────────────────
    if ($plan['prog_block'] !== '') {
        $plan['block'] = true; $plan['can_override'] = false;
        $plan['block_msg'] = $plan['prog_block'];
    } elseif ($grpAction === 'CREATE' && $grps) {
        $plan['block'] = true; $plan['can_override'] = true;
        $plan['block_msg'] = 'A ' . ($prog['program'] ? $prog['program'] . ' (or unnamed) ' : '') . 'GRP already exists for ' . $grpCode . ': ' . implode(', ', $grps)
                           . '. Add to it instead — or tick “Proceed anyway” to create a second GRP.';
    } elseif ($grpAction === 'ADD' && !$grps) {
        $plan['block'] = true;
        $plan['block_msg'] = 'No existing ' . ($prog['program'] ? $prog['program'] . ' ' : '') . 'GRP found for code ' . $grpCode . ' in 001_Safari'
                           . ($found['other'] ? ' (only another programme: ' . implode(', ', $found['other']) . ')' : '')
                           . '. Use “Create new GRP” instead' . ($found['other'] ? ', or choose the right programme' : '') . '.';
    } elseif ($grpAction === 'ADD' && count($grps) > 1 && ($grpMain === '' || !in_array($grpMain, $grps, true))) {
        $plan['block'] = true;
        $plan['block_msg'] = 'Several GRP folders match ' . $grpCode . ' — choose one below.';
    }
    return $plan;
}

/** Stable id of a pre-flight check (level + message) for the "Accept" checkboxes. */
function bs_check_id(array $c): string {
    return substr(md5(($c['level'] ?? '') . '|' . ($c['msg'] ?? '')), 0, 12);
}

/**
 * Non-green checks (warn / error / info) not in $accepted — confirmation is blocked
 * until each is accepted. Returns [id => message].
 */
function bs_checks_unaccepted(array $checks, array $accepted): array {
    $out = [];
    foreach ($checks as $c) {
        if (($c['level'] ?? 'info') === 'ok') continue;
        $id = bs_check_id($c);
        if (!in_array($id, $accepted, true)) $out[$id] = $c['msg'] ?? '';
    }
    return $out;
}

/** Name shown in the preview panel for a (format-valid) plan. */
function bs_confirm_display_name(array $plan): ?string {
    if ($plan['grp_action'] === 'ADD') {
        return $plan['grp_main'] !== '' ? $plan['grp_main'] . ' / ' . $plan['member_name'] : '(choose a GRP)';
    }
    return $plan['new_name'];
}

/**
 * Y-m-d of the last _MIDTddMON in a confirmed folder name (= first night of the
 * last leg, e.g. the first beach night), resolved against the END date; or null.
 */
function bs_last_midt(?string $name, ?string $endYmd): ?string {
    if (!$name || !$endYmd) return null;
    if (!preg_match_all('/_MIDT(\d{2})([A-Z]{3})/i', $name, $m) || !$m[0]) return null;
    $months = bs_confirm_months();
    $mon = $months[strtoupper(end($m[2]))] ?? null;
    if (!$mon) return null;
    $day = (int)end($m[1]);
    $y   = (int)substr($endYmd, 0, 4);
    if ((int)$mon > (int)substr($endYmd, 5, 2)) $y--;   // MIDT in Dec, END in Jan
    return sprintf('%04d-%02d-%02d', $y, (int)$mon, $day);
}

/** Active flight costs (rate_pax) from the rate table (floats), or null if unavailable. */
function bs_known_flight_costs(): ?array {
    try {
        $rows = db()->query("SELECT DISTINCT rate_pax FROM flight_routes WHERE active = 1 AND rate_pax IS NOT NULL")
                    ->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) { return null; }
    $out = [];
    foreach ($rows as $c) $out[] = (float)$c;
    return $out;
}

/**
 * ITI lodges with the name and country of their destination, for the destination
 * check: ['alias' => [Calc text => [dest, country]], 'name' => [lodge name => [dest, country]]],
 * keys normalized with sc_place_norm(). Empty when the ITI tables are unavailable.
 */
function bs_lodge_countries(): array {
    $out = ['alias' => [], 'name' => []];
    try {
        $sql = "SELECT %s AS k, d.name_en AS dest, d.country FROM %s
                  JOIN iti_destinations d ON d.id = l.destination_id
                 WHERE l.is_active = 1 AND d.country IS NOT NULL AND d.country <> ''";
        $q = [
            'alias' => sprintf($sql, 'a.alias', 'iti_lodge_aliases a JOIN iti_lodges l ON l.id = a.lodge_id'),
            'name'  => sprintf($sql, 'l.name',  'iti_lodges l'),
        ];
        foreach ($q as $kind => $s) {
            foreach (db()->query($s)->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $k = sc_place_norm((string)$r['k']);
                if ($k !== '') $out[$kind][$k] = [(string)$r['dest'], ucwords(strtolower(trim($r['country'])))];
            }
        }
    } catch (Throwable $e) { return ['alias' => [], 'name' => []]; }
    return $out;
}

/**
 * Advisory pre-flight checks for a format-valid plan: Excel QC (dates, flights),
 * Dropbox reachability and GRP existence. Each: ['level'=>ok|warn|info|…,'msg'].
 */
function bs_confirm_checks(array $plan): array {
    $checks = [];
    $token = $plan['token']; $curPath = $plan['cur_path'];
    try {
        $xlsx   = ($token && $curPath) ? sc_fetch_calc_xlsx($token, $curPath) : null;
        $checks = sc_run_checks([
            'xlsx_path'  => $xlsx,
            'start'      => $plan['pd']['start_date'],
            'end'        => $plan['pd']['end_date'],
            'today'      => date('Y-m-d'),
            'grp_action' => $plan['grp_action'],
            'grp_code'   => $plan['grp_code'],
        ]);
        // House rules of the Calc (single pax sheet, F9 filled, beach-night hotels, …).
        if ($xlsx && $plan['grp_action'] !== 'ADD') {
            $checks = array_merge($checks, sc_calc_rule_checks($xlsx, [
                'mid'          => bs_last_midt($plan['new_name'], $plan['pd']['end_date']),
                'flight_costs' => bs_known_flight_costs(),
            ]));
        }
        // Places in the Calc vs the destination chosen (an ADD keeps the group's name).
        if ($xlsx && $plan['grp_action'] !== 'ADD') {
            $checks = array_merge($checks, sc_destination_check(sc_calc_place_texts($xlsx),
                $plan['dest_suffix'], $plan['dest_value'], bs_lodge_countries()));
        }
        if ($xlsx) @unlink($xlsx);
    } catch (Throwable $e) {
        $checks[] = ['level' => 'info', 'msg' => 'Excel checks skipped — ' . $e->getMessage()];
    }
    // Itinerary programs of this request still on indicative dates: a confirmed booking needs the real ones.
    try {
        $st = db()->prepare("SELECT id FROM iti_programs WHERE lead_request_id = ? AND dates_indicative = 1 AND superseded_by IS NULL AND status <> 'cancelled'");
        $st->execute([(int)$plan['request_id']]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pid) {
            $checks[] = ['level' => 'warn', 'msg' => 'Itinerary program #' . (int)$pid . ' has indicative dates — enter the real dates in the Calc and regenerate it.'];
        }
    } catch (Throwable $e) { /* columns not there yet: no ITI program uses them */ }
    // Confirmed itinerary program (iti_confirmed_service.php): what the confirmation will mark. Several → chosen in the panel.
    $ip = bs_confirm_programs(db(), (int)$plan['request_id']);
    if ($ip['current']) {
        $checks[] = ['level' => 'ok', 'msg' => 'Itinerary program #' . $ip['current']['id'] . ' is marked as the confirmed one.'];
    } elseif ($ip['auto']) {
        $checks[] = ['level' => 'ok', 'msg' => 'Itinerary program #' . $ip['auto']['id'] . ' (' . $ip['auto']['title'] . ') will be marked as the confirmed one.'];
    }
    if ($plan['dbx_err'] !== '') {
        $checks[] = ['level' => 'info', 'msg' => 'Dropbox error while checking: ' . $plan['dbx_err']];
    } elseif (!$curPath) {
        array_unshift($checks, ['level' => 'warn',
            'msg' => 'Folder "' . $plan['old_folder'] . '" not found in Dropbox search yet (new folders can lag ~1h). You can still confirm if you know it exists.']);
    }

    // Group programme + GRP existence check lines.
    $grps = $plan['grps'];
    if ($plan['grp_action'] !== 'NONE') {
        if ($plan['prog_block'] !== '') {
            $checks[] = ['level' => 'error', 'msg' => $plan['prog_block']];
            return $checks;   // nothing else about the group is reliable until the programme is chosen
        }
        if ($plan['grp_program']) {
            $src = ['field' => 'chosen', 'folder' => 'from the request folder name', 'calc' => 'from the group Calc'];
            $checks[] = ['level' => 'ok', 'msg' => 'Group programme: ' . $plan['grp_program'] . ' (' . ($src[$plan['grp_program_source']] ?? $plan['grp_program_source']) . ').'];
        }
        if ($plan['prog_note'] !== '') $checks[] = ['level' => 'warn', 'msg' => $plan['prog_note']];
        if ($plan['grps_other']) {
            $checks[] = ['level' => 'info', 'msg' => 'Other group(s) on ' . $plan['grp_code'] . ' with another programme (a different group, not touched): '
                                                   . implode(', ', $plan['grps_other']) . '.'];
        }
        if (!empty($plan['grp_rename'])) {
            $checks[] = ['level' => 'warn', 'msg' => 'Group name not normalised: rename the group to ' . $plan['grp_rename']['to']
                                                   . ' (Rename the group / rename_folder scope group' . ($plan['grp_rename']['request_id'] ? ' on request ' . $plan['grp_rename']['request_id'] : '') . ').'];
        }
    }
    if ($plan['grp_action'] === 'CREATE') {
        $checks[] = $grps
            ? ['level' => 'warn', 'msg' => $plan['block_msg']]
            : ['level' => 'ok',   'msg' => 'No existing GRP for ' . $plan['grp_code'] . ' — safe to create a new group.'];
    } elseif ($plan['grp_action'] === 'ADD') {
        if (!$grps)                          $checks[] = ['level' => 'warn', 'msg' => $plan['block_msg']];
        elseif (count($grps) === 1)          $checks[] = ['level' => 'ok',   'msg' => 'Will add to existing GRP: ' . $grps[0] . '.'];
        elseif ($plan['grp_main'] !== '')    $checks[] = ['level' => 'ok',   'msg' => 'Will add to GRP: ' . $plan['grp_main'] . '.'];
        else                                 $checks[] = ['level' => 'warn', 'msg' => $plan['block_msg']];
    }
    return $checks;
}

/**
 * Commit a format-valid plan: move the Dropbox folder into 001_Safari and set the
 * request to Booked (snapshotting the prior state for Rollback). Dropbox moves
 * first; the DB is only touched if it succeeds.
 *
 * Returns ['ok'=>bool, 'msg'=>string, 'folder'=>new practice_code, 'group_folder', 'dropbox_path'].
 * A successful confirm is logged in the request timeline.
 */
function bs_confirm_commit(PDO $db, array $plan, bool $proceed): array {
    // Lost + reopen agreed: reopen exactly as the status menu does (Lost → Quoted, Lost reason/note cleared, timeline),
    // then confirm. If the confirm then fails the request stays Quoted (reopened, as agreed).
    $reopened = false;
    if (empty($plan['errs']) && !empty($plan['found']) && ($plan['r']['status'] ?? '') === 'Lost' && !empty($plan['reopen_lost'])) {
        $chk = bs_set_request_status($db, (int)$plan['r']['id'], 'Quoted', '', '', (int)($_SESSION['user_id'] ?? 0));
        if (!$chk['ok']) return ['ok' => false, 'msg' => 'Could not reopen the request: ' . $chk['error']];
        $plan['r']['status'] = 'Quoted';   // the rollback snapshot keeps Quoted, not Lost
        $reopened = true;
    }
    $res = bs_confirm_commit_run($db, $plan, $proceed);
    if ($reopened) {
        $res['reopened'] = true;
        $res['msg'] = 'Request reopened (Lost → Quoted). ' . $res['msg'] . ($res['ok'] ? '' : ' The request stays Quoted.');
    }
    // Booked from Parked (accepted like Quoted): the request leaves Parked — parked fields cleared (parked_service.php).
    if ($res['ok'] && !empty($plan['r']['id']) && ($plan['r']['status'] ?? '') === PK_STATUS) {
        pk_schema($db);
        $db->prepare("UPDATE requests SET parked_at = NULL, parked_by = NULL, parked_from = NULL, parked_wake_after = NULL WHERE id = ?")->execute([(int)$plan['r']['id']]);
        $res['msg'] .= ' (was Parked)';
    }
    if ($res['ok'] && !empty($plan['r']['id'])) {
        // Commission split frozen at confirmation (contact → agency default): commission_service.php.
        require_once __DIR__ . '/commission_service.php';
        $snap = comm_snapshot($db, (int)$plan['r']['id'], 'confirm');
        $res['commission_split'] = $snap ? ['split' => $snap['split'], 'label' => $snap['label'], 'source' => $snap['source']] : null;
        // Commissions ledger (admin only): seller line proposed from the Calc + one line per referrer of the split.
        require_once __DIR__ . '/commission_ledger_service.php';
        $res['commission_ledger'] = cl_on_confirm($db, (int)$plan['r']['id'], $plan['token'] ?? null, $res['dropbox_path'] ?? null);
        timeline_log((int)$plan['r']['id'], 'confirmation', 'Booking confirmed — ' . $res['folder'],
                     ['body' => ($res['group_folder'] ? 'Group: ' . $res['group_folder'] . "\n" : '') . 'Previous folder: ' . $plan['old_folder'],
                      'refs' => ['dropbox_path' => $res['dropbox_path']]]);
        // Confirmed itinerary program: the one chosen in the panel, else the only final / only program (never fails the confirm).
        require_once __DIR__ . '/../../iti/includes/iti_confirmed_service.php';
        $res['iti_confirmed'] = iti_conf_auto($db, (int)$plan['r']['id'], (int)($plan['program_id'] ?? 0));
        if (($m = iti_conf_auto_msg($res['iti_confirmed'])) !== '') $res['msg'] .= ' ' . $m;
    }
    return $res;
}

/**
 * Itinerary programs of a request for the confirm panel: 'current' = already marked confirmed, 'auto' = the one the
 * confirmation will mark by itself (only final / only program), 'candidates' = active programs to choose from when
 * neither (rows of iti_conf_programs()).
 */
function bs_confirm_programs(PDO $db, int $reqId): array {
    require_once __DIR__ . '/../../iti/includes/iti_confirmed_service.php';
    $progs = iti_conf_programs($db, $reqId);
    $cands = array_values(array_filter($progs, function ($p) { return $p['active']; }));
    $cur   = iti_conf_get($db, $reqId, $progs);
    $fin   = array_values(array_filter($cands, function ($p) { return $p['stage'] === 'final'; }));
    $auto  = $cur ? null : (count($fin) === 1 ? $fin[0] : (!$fin && count($cands) === 1 ? $cands[0] : null));
    return ['current' => $cur, 'auto' => $auto, 'candidates' => ($cur || $auto) ? [] : $cands];
}

function bs_confirm_commit_run(PDO $db, array $plan, bool $proceed): array {
    $fail = function (string $msg) { return ['ok' => false, 'msg' => $msg]; };
    if (empty($plan['found']))  return $fail($plan['error'] ?: 'Request not found.');
    if (!empty($plan['errs']))  return $fail(implode(' ', $plan['errs']));

    // Re-enforce the block server-side (CREATE dup requires the override).
    if ($plan['block'] && !($plan['can_override'] && $proceed)) {
        return $fail($plan['block_msg'] !== '' ? $plan['block_msg'] : 'Confirmation is blocked — review the checks.');
    }

    $r         = $plan['r'];
    $reqId     = (int)$r['id'];
    $oldFolder = $plan['old_folder'];
    $token     = $plan['token'];
    $curPath   = $plan['cur_path'];
    $grpAction = $plan['grp_action'];
    $destValue = $plan['dest_value'];
    $cust      = $r['customer_name'] ?: 'Booking';

    try {
        if ($token === null) throw new RuntimeException($plan['dbx_err'] ?: 'No Dropbox token.');
        if ($curPath === null || $curPath === '') {
            return $fail('Could not find "' . $oldFolder . '" in Dropbox — nothing changed. Verify the folder, then retry.');
        }
        try { $db->exec("ALTER TABLE requests ADD COLUMN confirmation_date DATE NULL DEFAULT NULL"); } catch (PDOException $ig) {}
        try { $db->exec("ALTER TABLE requests ADD COLUMN group_folder VARCHAR(255) NULL DEFAULT NULL"); } catch (PDOException $ig) {}
        try { $db->exec("ALTER TABLE requests ADD COLUMN pre_confirm_json TEXT NULL DEFAULT NULL"); } catch (PDOException $ig) {}

        // Snapshot the pre-confirmation state so this can be rolled back exactly.
        $preConfirm = json_encode([
            'name'   => $oldFolder,
            'path'   => $curPath,
            'status' => $r['status'] ?? '',
            'pay'    => $r['payment_status'] ?? null,
            'action' => $grpAction,
            'group'  => trim($r['group_folder'] ?? ''),
            'sub'    => $plan['sub_name'],
        ], JSON_UNESCAPED_UNICODE);

        if ($grpAction === 'ADD') {
            $grpMain    = $plan['grp_main'];
            $memberName = $plan['member_name'];
            $destPath   = '/001_Safari/' . $grpMain . '/' . $memberName;
            if (dropbox_path_exists($token, $destPath)) {
                return $fail('"' . $memberName . '" already exists inside GRP "' . $grpMain . '" — nothing changed.');
            }
            $mv = dropbox_move_folder($token, $curPath, $destPath);
            $gpd = parse_folder_dates($grpMain);
            $db->prepare(
                "UPDATE requests
                 SET practice_code=?, group_folder=?, dropbox_url=?, status='Booked', confirmation_date=CURDATE(),
                     start_date=COALESCE(?, start_date),
                     destination=CASE WHEN ?<>'' THEN ? ELSE destination END,
                     pre_confirm_json=?
                 WHERE id=?"
            )->execute([$memberName, $grpMain, bo_url_from_path($destPath), $gpd['start_date'], $destValue, $destValue, $preConfirm, $reqId]);
            require_once __DIR__ . '/folder_link_service.php';
            folder_id_store($db, $reqId, $mv);
            return ['ok' => true, 'msg' => '✔ ' . $cust . ' added to GRP "' . $grpMain . '" (status → Booked).',
                    'folder' => $memberName, 'group_folder' => $grpMain, 'dropbox_path' => $destPath];
        }

        // NONE or CREATE — move to a top-level 001_Safari folder
        $newName = $plan['new_name'];
        $newPath = '/001_Safari/' . $newName;
        if (dropbox_path_exists($token, $newPath)) {
            return $fail('A folder named "' . $newName . '" already exists in 001_Safari — nothing changed.');
        }
        $mv = dropbox_move_folder($token, $curPath, $newPath);
        require_once __DIR__ . '/folder_link_service.php';

        if ($grpAction === 'CREATE') {
            // Create the member subfolder and move the loose docs (keep the group xlsx at GRP root).
            $subName = $plan['sub_name'];
            $subPath = $newPath . '/' . $subName;
            $subMeta = dropbox_create_folder($token, $subPath, false);   // the member's own folder (new id)
            foreach (dropbox_list_files($token, $newPath) as $fn) {
                if (preg_match('/\.xlsx?$/i', $fn)) continue;         // group calc stays at GRP root
                try { dropbox_move_folder($token, $newPath . '/' . $fn, $subPath . '/' . $fn); }
                catch (Throwable $ig) { /* best-effort per file */ }
            }
            $db->prepare(
                "UPDATE requests
                 SET practice_code=?, group_folder=?, dropbox_url=?, status='Booked', confirmation_date=CURDATE(),
                     start_date=COALESCE(?, start_date),
                     destination=CASE WHEN ?<>'' THEN ? ELSE destination END,
                     pre_confirm_json=?
                 WHERE id=?"
            )->execute([$subName, $newName, bo_url_from_path($subPath), $plan['pd']['start_date'], $destValue, $destValue, $preConfirm, $reqId]);
            folder_id_store($db, $reqId, $subMeta);
            return ['ok' => true, 'msg' => '✔ ' . $cust . ' — new GRP "' . $newName . '" created (status → Booked).',
                    'folder' => $subName, 'group_folder' => $newName, 'dropbox_path' => $subPath];
        }

        // NONE
        $db->prepare(
            "UPDATE requests
             SET practice_code=?, dropbox_url=?, status='Booked', confirmation_date=CURDATE(),
                 start_date=COALESCE(?, start_date),
                 destination=CASE WHEN ?<>'' THEN ? ELSE destination END,
                 pre_confirm_json=?
             WHERE id=?"
        )->execute([$newName, bo_url_from_path($newPath), $plan['pd']['start_date'], $destValue, $destValue, $preConfirm, $reqId]);
        folder_id_store($db, $reqId, $mv);
        return ['ok' => true, 'msg' => '✔ ' . $cust . ' confirmed → "' . $newName . '" (status → Booked).',
                'folder' => $newName, 'group_folder' => null, 'dropbox_path' => $newPath];

    } catch (Throwable $e) {
        return $fail('Dropbox/DB error — nothing was changed: ' . $e->getMessage());
    }
}

// ════════════════════════════════════════════════════════════════════════════
//  Rollback a confirmation
// ════════════════════════════════════════════════════════════════════════════

/** Restore the request row to its pre-confirmation state (used by rollback). */
function bo_rollback_db(PDO $db, int $id, string $name, string $path, array $pre): void {
    $status = $pre['status'] ?? '';
    // Never leave it Booked after a rollback; fall back to Inquiry if unknown.
    if ($status === '' || strcasecmp($status, 'Booked') === 0) $status = 'Inquiry';
    $pay   = $pre['pay']   ?? null;
    $group = trim($pre['group'] ?? '');
    $db->prepare(
        "UPDATE requests
         SET practice_code=?, group_folder=?, dropbox_url=?, status=?, payment_status=?,
             confirmation_date=NULL, pre_confirm_json=NULL
         WHERE id=?"
    )->execute([$name, ($group !== '' ? $group : null), bo_url_from_path($path), $status, ($pay !== '' ? $pay : null), $id]);
    require_once __DIR__ . '/commission_service.php';
    comm_snapshot_clear($db, $id);   // the split taken at confirmation goes; a manual one (Roberto) stays
    require_once __DIR__ . '/commission_ledger_service.php';
    cl_on_rollback($db, $id);        // unpaid commission lines of the confirmation go
    // Confirmed from Parked and rolled back: Parked again, parked from now (the old date was cleared at confirm).
    if ($status === PK_STATUS) {
        pk_schema($db);
        $db->prepare("UPDATE requests SET parked_at = COALESCE(parked_at, ?), parked_from = COALESCE(parked_from, 'Quoted'),
                             parked_wake_after = ? WHERE id = ?")
           ->execute([date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $id]);
    }
}

/**
 * Undo a Hub confirmation: move the folder back to where it was before Confirm Safari
 * and restore the request row from pre_confirm_json. $commit = false → only checks
 * and reports what would happen (nothing moved).
 *
 * Returns ['ok'=>bool, 'msg'=>string, 'action'=>NONE|ADD|CREATE, 'from'=>path, 'to'=>path,
 *          'restore'=>['name','status','payment_status','group']].
 */
function bs_rollback(PDO $db, int $reqId, bool $commit): array {
    $res = bs_rollback_run($db, $reqId, $commit);
    if ($commit && $res['ok']) timeline_log($reqId, 'status_change', 'Confirmation rolled back', ['body' => trim(str_replace('↩', '', $res['msg']))]);
    return $res;
}

function bs_rollback_run(PDO $db, int $reqId, bool $commit): array {
    $fail =function (string $msg, array $extra = []) { return array_merge(['ok' => false, 'msg' => $msg], $extra); };

    $stmt = $db->prepare("SELECT id, customer_name, practice_code, group_folder, dropbox_url, pre_confirm_json
                          FROM requests WHERE id = ?");
    $stmt->execute([$reqId]);
    $r   = $stmt->fetch(PDO::FETCH_ASSOC);
    $pre = $r ? json_decode($r['pre_confirm_json'] ?? '', true) : null;

    if (!$r) return $fail('Request not found.');
    if (!$pre || empty($pre['name']) || empty($pre['path'])) {
        return $fail('No rollback data stored for this booking (only Hub-confirmed bookings can be rolled back).');
    }

    $cust     = $r['customer_name'] ?: 'Booking';
    $act      = strtoupper($pre['action'] ?? 'NONE');
    $origName = $pre['name'];
    $destPath = $pre['path'];                        // e.g. /2026/CustName(Ag-Handler)
    $group    = trim($r['group_folder'] ?? '');
    $member   = trim($r['practice_code'] ?? '');
    $preStat  = (string)($pre['status'] ?? '');
    $restore  = [
        'name'           => $origName,
        'status'         => ($preStat === '' || strcasecmp($preStat, 'Booked') === 0) ? 'Inquiry' : $preStat,
        'payment_status' => $pre['pay'] ?? null,
        'group'          => trim($pre['group'] ?? '') !== '' ? trim($pre['group']) : null,
    ];

    // Where the folder is now.
    if ($act === 'CREATE') {
        $curPath = '/001_Safari/' . $group;          // the whole (renamed) GRP folder moves back
    } else {
        $curPath = bo_path_from_url($r['dropbox_url'] ?? '');
        if ($curPath === '') {
            $curPath = ($act === 'ADD' && $group !== '')
                ? '/001_Safari/' . $group . '/' . $member
                : '/001_Safari/' . $member;
        }
    }
    $info = ['action' => $act, 'from' => $curPath, 'to' => $destPath, 'restore' => $restore];

    require_once __DIR__ . '/../dropbox_helper.php';
    try {
        $token = dropbox_get_access_token();

        if (dropbox_path_exists($token, $destPath)) {
            return $fail('The original location "' . $destPath . '" already exists — resolve it manually; nothing changed.', $info);
        }
        if ($act === 'CREATE') {
            // Safe only while this is the group's sole member (authoritative: the DB).
            if ($group === '') return $fail('Missing group folder — cannot roll back automatically.', $info);
            $cnt = $db->prepare("SELECT COUNT(*) FROM requests WHERE group_folder = ?");
            $cnt->execute([$group]);
            $members = (int)$cnt->fetchColumn();
            if ($members > 1) {
                return $fail('This group has ' . $members . ' members — remove the others first, then roll back the last one.', $info);
            }
        }
        if (!$commit) {
            return array_merge(['ok' => true, 'msg' => 'Would move "' . $curPath . '" back to "' . $destPath
                              . '" and set status → ' . $restore['status'] . '.'], $info);
        }

        if ($act === 'CREATE') {
            // Move the member's loose files back to the group root, drop the empty
            // subfolder, then move the (renamed) group folder back to its source.
            $sub     = $member !== '' ? $member : trim($pre['sub'] ?? '');   // its name today (tag changed since: _PROGRESS → _DEPOSIT)
            $subPath = $curPath . '/' . $sub;
            foreach (dropbox_list_files($token, $subPath) as $fn) {
                try { dropbox_move_folder($token, $subPath . '/' . $fn, $curPath . '/' . $fn); }
                catch (Throwable $ig) { /* best-effort per file */ }
            }
            try { dropbox_delete_folder($token, $subPath); } catch (Throwable $ig) { /* empty subfolder */ }
            $mv = dropbox_move_folder($token, $curPath, $destPath);
            bo_rollback_db($db, $reqId, $origName, $destPath, $pre);
            require_once __DIR__ . '/folder_link_service.php';
            folder_id_store($db, $reqId, $mv);   // the group folder is the request's own folder again
            return array_merge(['ok' => true, 'msg' => '↩ Rolled back "' . $cust . '" — single-member group undone, folder restored to ' . $destPath . '.'], $info);
        }

        // NONE / ADD — a single folder move back to the source path.
        dropbox_move_folder($token, $curPath, $destPath);
        bo_rollback_db($db, $reqId, $origName, $destPath, $pre);
        return array_merge(['ok' => true, 'msg' => '↩ Rolled back "' . $cust . '" — folder restored to ' . $destPath . '.'], $info);

    } catch (Throwable $e) {
        return $fail('Dropbox/DB error — nothing was changed: ' . $e->getMessage(), $info);
    }
}

// ════════════════════════════════════════════════════════════════════════════
//  Booking email
// ════════════════════════════════════════════════════════════════════════════

/**
 * Build the post-confirmation booking-notification email (ports the Java
 * showSafariBookingEmailDialog template). $grpMain != '' → the "added to group"
 * variant. Returns ['to','cc','subject','body'] (to/cc comma-separated).
 * $routingName: whose name decides the recipients, when the mail is signed by someone else
 * (default $sessionFullName).
 */
function bo_booking_email(string $folder, string $agentEmail, string $grpMain, string $sessionFullName, ?string $routingName = null): array {
    // Agent code = last token inside the last (…) block, e.g. "(GoWorld-PS-Roberto)" → "Roberto".
    $agentCode = '';
    if (preg_match_all('/\(([^)]+)\)/', $folder, $m) && !empty($m[1])) {
        $parts = array_values(array_filter(array_map('trim', explode('-', (string)end($m[1]))), 'strlen'));
        if ($parts) $agentCode = (string)end($parts);
    }
    $grpAdd  = ($grpMain !== '');
    $fnLower = strtolower(trim($routingName ?? $sessionFullName));

    $to = ['accountant@savannahexplorers.com', 'glady@savannahexplorers.com', 'operations@savannahexplorers.com'];
    $addNuru = in_array(strtolower($agentCode), ['roberto','robertocapri','eleonoraongaro','alessia','daniela'], true)
            || in_array($fnLower, ['roberto','roberto capri','alessia','daniela'], true);
    if ($addNuru) $to[] = 'nuru@savannahexplorers.com';

    $cc = [];
    if ($agentEmail !== '') $cc[] = $agentEmail;
    $cc[] = 'savannah.explorers@gmail.com';
    $cc[] = 'saruni@savannahexplorers.com';

    if ($grpAdd) {
        $subject = $grpMain . '\\' . $folder;
    } else {
        $cust = preg_replace('/^\d+_\d+[A-Za-z]+_/', '', $folder);
        $cust = preg_replace('/_START.+$/', '', $cust);
        $subject = $cust . ' safari bookings';
    }

    $agentDisplay = $sessionFullName !== '' ? $sessionFullName : $agentCode;
    $b  = "Hi Glady/Lydia,\n";
    if ($grpAdd) {
        $b .= "         this customer has been added to group " . $grpMain . ",\n";
        $b .= "         please check the extra services to book as in the excel file (transfers, hotels, Zanzibar, etc. — if any)\n\n";
        $b .= "Dropbox folder is   " . $grpMain . "\\" . $folder . "\n\n";
    } else {
        $b .= "         you can book for this safari as in the excel file\n\n";
        $b .= "Dropbox folder is   " . $folder . "\n\n";
    }
    $b .= "Kindly check domestic flights, invoices, transfers and activities are correctly"
        . " booked and invoiced for the correct price/date/pax before saving."
        . " Put invoice details and your name in Excel after it's checked.\n\n";
    if ($addNuru) $b .= "Nuru - prepare the final program when bookings are completed\n\n";
    $b .= "Esther - prepare the not paid invoice\n";
    $b .= "\nThanks\nBest Regards,\n" . $agentDisplay;

    return [
        'to'      => implode(', ', array_values(array_unique($to))),
        'cc'      => implode(', ', array_values(array_unique($cc))),
        'subject' => $subject,
        'body'    => $b,
    ];
}

/** Valid, de-duplicated addresses from "a, b; c" or an array. */
function bs_parse_emails($list): array {
    if (!is_array($list)) $list = preg_split('/[,;]+/', (string)$list);
    $out = [];
    foreach ($list as $addr) {
        $addr = trim((string)$addr);
        if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL)) $out[] = $addr;
    }
    return array_values(array_unique($out));
}

/**
 * Apply edits to a booking email (bo_booking_email() output). $edit keys, all optional:
 * to / cc (replace the template list), to_add / cc_add, to_remove / cc_remove, subject,
 * body (replaces the whole text; the template's "Thanks / Best Regards" closing is kept unless
 * the text already has one or keep_closing is false), body_extra (inserted before "Thanks"),
 * no_invoice (drops the "Esther - prepare the not paid invoice" line, e.g. group options).
 * Returns ['to'=>[], 'cc'=>[], 'subject'=>string, 'body'=>string].
 */
function bs_booking_email_edit(array $mail, array $edit): array {
    $out = [];
    foreach (['to', 'cc'] as $k) {
        $list = isset($edit[$k]) ? bs_parse_emails($edit[$k]) : bs_parse_emails($mail[$k]);
        $low  = array_map('strtolower', $list);
        foreach (!empty($edit[$k . '_add']) ? bs_parse_emails($edit[$k . '_add']) : [] as $a) {
            if (!in_array(strtolower($a), $low, true)) { $list[] = $a; $low[] = strtolower($a); }
        }
        if (!empty($edit[$k . '_remove'])) {
            $rm   = array_map('strtolower', bs_parse_emails($edit[$k . '_remove']));
            $list = array_values(array_filter($list, function ($a) use ($rm) { return !in_array(strtolower($a), $rm, true); }));
        }
        $out[$k] = $list;
    }
    $out['subject'] = trim((string)($edit['subject'] ?? '')) ?: $mail['subject'];

    $bodyIn = trim(str_replace("\r\n", "\n", (string)($edit['body'] ?? '')));
    $body   = $bodyIn !== '' ? $bodyIn : $mail['body'];
    $closingAt = strrpos($mail['body'], "\nThanks\n");
    if ($bodyIn !== '' && ($edit['keep_closing'] ?? true) && $closingAt !== false && stripos($bodyIn, 'regards') === false) {
        $body .= "\n\n" . substr($mail['body'], $closingAt + 1);
    }
    if (!empty($edit['no_invoice'])) {
        $body = preg_replace('/^Esther - prepare the not paid invoice\n/m', '', $body);
    }
    $extra = trim(str_replace("\r\n", "\n", (string)($edit['body_extra'] ?? '')));
    if ($extra !== '') {
        $pos  = strrpos($body, "\nThanks\n");
        $body = $pos !== false ? substr($body, 0, $pos) . "\n" . $extra . "\n" . substr($body, $pos) : rtrim($body) . "\n\n" . $extra;
    }
    $out['body'] = preg_replace("/\n{3,}/", "\n\n", $body);
    return $out;
}

/** Reply-To address and HTML signature of a Hub user ('' when missing). */
function bs_mail_sender(int $userId): array {
    if (!function_exists('get_user_signature_html')) {
        $sig = __DIR__ . '/../../../includes/signature_helper.php';
        if (is_file($sig)) require_once $sig;
    }
    $out = ['reply_to' => '', 'signature' => ''];
    if ($userId <= 0) return $out;
    try {
        $u = db()->prepare('SELECT email FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
        $u->execute([$userId]);
        $em = (string)($u->fetchColumn() ?: '');
        if (filter_var($em, FILTER_VALIDATE_EMAIL)) $out['reply_to'] = $em;
    } catch (Throwable $e) { /* non-blocking */ }
    if (function_exists('get_user_signature_html')) $out['signature'] = get_user_signature_html($userId);
    return $out;
}

/**
 * Send a plain booking-team email from noreply@, with Reply-To + HTML signature of
 * $userId (when set). Returns ['success'=>bool, 'message'=>string].
 */
function bs_send_mail(array $toList, array $ccList, string $subject, string $body, int $userId): array {
    if (empty($toList)) return ['success' => false, 'message' => 'No valid To addresses.'];

    $sender  = bs_mail_sender($userId);
    $replyTo = $sender['reply_to'];
    $sig     = $sender['signature'];
    $signatureHtml = $signaturePlain = '';
    if ($sig !== '') {
        $signatureHtml  = '<br><br><hr style="border:none;border-top:1px solid #ccc;margin:12px 0;">' . $sig;
        $signaturePlain = "\r\n\r\n--\r\n" . (function_exists('signature_html_to_plain') ? signature_html_to_plain($sig) : strip_tags($sig));
    }

    $toStr = implode(', ', $toList);

    if ($signatureHtml !== '') {
        $boundary  = 'boundary_' . md5(uniqid('', true));
        $plainPart = $body . $signaturePlain;
        $htmlBody  = '<html><body><p style="font-family:Arial,sans-serif;font-size:13px;color:#333;line-height:1.6;white-space:pre-wrap;">'
                   . htmlspecialchars($body, ENT_QUOTES, 'UTF-8') . '</p>' . $signatureHtml . '</body></html>';

        $headers = "From: noreply@savannahexplorers.com\r\n"
                 . "MIME-Version: 1.0\r\n"
                 . "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n";
        if ($replyTo !== '')  $headers .= "Reply-To: {$replyTo}\r\n";
        if (!empty($ccList))  $headers .= "Cc: " . implode(', ', $ccList) . "\r\n";

        $message = "--{$boundary}\r\n"
                 . "Content-Type: text/plain; charset=UTF-8\r\n"
                 . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
                 . quoted_printable_encode($plainPart) . "\r\n"
                 . "--{$boundary}\r\n"
                 . "Content-Type: text/html; charset=UTF-8\r\n"
                 . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
                 . quoted_printable_encode($htmlBody) . "\r\n"
                 . "--{$boundary}--";

        $ok = mail($toStr, $subject, $message, $headers);
    } else {
        $headers = "From: noreply@savannahexplorers.com\r\n"
                 . "MIME-Version: 1.0\r\n"
                 . "Content-Type: text/plain; charset=UTF-8\r\n";
        if ($replyTo !== '')  $headers .= "Reply-To: {$replyTo}\r\n";
        if (!empty($ccList))  $headers .= "Cc: " . implode(', ', $ccList) . "\r\n";

        $ok = mail($toStr, $subject, $body, $headers);
    }

    return $ok
        ? ['success' => true, 'message' => '']
        : ['success' => false, 'message' => 'mail() returned false — check the BlueHost mail log.'];
}

// ════════════════════════════════════════════════════════════════════════════
//  Request status (quick status: request_view.php / requests.php, API set_request_status)
// ════════════════════════════════════════════════════════════════════════════

/** Reasons a request can be marked Lost (slug => label), stored in requests.lost_reason. */
function bs_lost_reasons(): array {
    static $reasons = null;
    if ($reasons === null) $reasons = require __DIR__ . '/lost_reasons.php';
    return $reasons;
}

/**
 * Reasons offered for a new Lost (the modals): all but the retired ones. 'agent_request' ("Agency request – no
 * follow-up") is retired since Parked exists (20 Nov 2026): it stays valid for history, so bs_lost_reasons() keeps it.
 */
function bs_lost_reasons_offered(): array {
    $r = bs_lost_reasons();
    unset($r['agent_request']);
    return $r;
}

/**
 * Check a status change without writing anything.
 * $opt: restrict_agent_id (int, non-zero = only that agent's requests — restricted Hub staff),
 *       allowed    (target statuses accepted; default all STATUSES),
 *       from_booked (targets accepted when the request is Booked now; null = any).
 * Returns ok, error, error_code (invalid_status|not_allowed|lost_reason|not_found|booked),
 * old_status, new_status, changed.
 */
function bs_status_check(PDO $db, int $id, string $status, string $reason, array $opt = []): array {
    $res = ['ok' => false, 'error' => null, 'error_code' => null,
            'old_status' => null, 'new_status' => $status, 'changed' => false];
    $allowed = isset($opt['allowed']) ? $opt['allowed'] : array_keys(STATUSES);
    if (!array_key_exists($status, STATUSES)) {
        return array_merge($res, ['error' => 'Invalid status', 'error_code' => 'invalid_status']);
    }
    if (!in_array($status, $allowed, true)) {
        return array_merge($res, ['error' => 'Status "' . $status . '" cannot be set here', 'error_code' => 'not_allowed']);
    }
    if ($status === 'Lost' && !array_key_exists($reason, bs_lost_reasons())) {
        return array_merge($res, ['error' => 'Please choose a reason.', 'error_code' => 'lost_reason']);
    }
    $restrict = (int)($opt['restrict_agent_id'] ?? 0);   // -1 = restricted user without an agent: nothing matches
    pk_schema($db);
    $st = $db->prepare("SELECT status, lost_reason, lost_note, parked_from FROM requests WHERE id = ?" . ($restrict !== 0 ? " AND agent_id = ?" : ""));
    $st->execute($restrict !== 0 ? [$id, $restrict] : [$id]);
    $oldRow = $st->fetch(PDO::FETCH_ASSOC);
    if ($oldRow === false) {
        return array_merge($res, ['error' => 'Request ' . $id . ' not found', 'error_code' => 'not_found']);
    }
    $old = (string)$oldRow['status'];
    $res['old_status']      = $old;
    $res['old_lost_reason'] = (string)($oldRow['lost_reason'] ?? '');
    $res['old_lost_note']   = (string)($oldRow['lost_note'] ?? '');
    if ($old === 'Booked' && isset($opt['from_booked']) && is_array($opt['from_booked'])
        && $status !== 'Booked' && !in_array($status, $opt['from_booked'], true)) {
        return array_merge($res, ['error' => 'Request ' . $id . ' is Booked — '
                                           . ($opt['from_booked'] ? 'only ' . implode('/', $opt['from_booked']) . ' is allowed; ' : '')
                                           . 'use rollback_booking / BackOffice to change it', 'error_code' => 'booked']);
    }
    // Parked: only from Inquiry / Quoted / Hot-Quoted / Lost; out of Parked only to Inquiry / Quoted / Hot-Quoted / Lost / Booked.
    if ($status === PK_STATUS && $old !== PK_STATUS && !in_array($old, PK_FROM, true)) {
        return array_merge($res, ['error' => 'Request ' . $id . ' is ' . $old . ' — only Inquiry, Quoted, Hot-Quoted or Lost requests can be parked',
                                  'error_code' => 'park_from']);
    }
    if ($old === PK_STATUS && $status !== PK_STATUS && !in_array($status, PK_TO, true)) {
        return array_merge($res, ['error' => 'Request ' . $id . ' is Parked — it can go to ' . implode(', ', PK_TO) . ', not ' . $status,
                                  'error_code' => 'park_to']);
    }
    $res['old_parked_from'] = $oldRow['parked_from'] ?? null;
    $res['ok']      = true;
    $res['changed'] = ($old !== $status);
    return $res;
}

/**
 * True when a request that is already Lost gets Lost again with a different reason or note
 * (e.g. "no reply" → "booked with another operator" once the client finally answers).
 * $row = requests row or bs_status_check() result (status/old_status, lost_reason/old_lost_reason, lost_note/old_lost_note).
 */
function bs_lost_reason_changes(array $row, string $status, string $reason, string $note): bool {
    $old = (string)($row['old_status'] ?? $row['status'] ?? '');
    if ($old !== 'Lost' || $status !== 'Lost') return false;
    $oldReason = (string)($row['old_lost_reason'] ?? $row['lost_reason'] ?? '');
    $oldNote   = trim((string)($row['old_lost_note'] ?? $row['lost_note'] ?? ''));
    return $oldReason !== $reason || $oldNote !== trim($note);
}

/**
 * What bs_set_request_status() will write, for a dry run. $row = requests row (status,
 * lost_reason, lost_note). Keep in step with bs_set_request_status(). Returns
 * reopen ("Lost → Quoted" or null), lost_reason_removed / lost_note_removed, effects[].
 */
function bs_status_effects(array $row, string $status, string $reason, string $note): array {
    $reasons = bs_lost_reasons();
    $old     = (string)($row['status'] ?? '');
    $note    = trim($note);
    $out = ['reopen' => null, 'lost_reason_removed' => null, 'lost_note_removed' => null, 'effects' => []];
    if (bs_lost_reason_changes($row, $status, $reason, $note)) {
        $oldReason = (string)($row['lost_reason'] ?? '');
        $oldLabel  = $oldReason !== '' ? ($reasons[$oldReason] ?? $oldReason) : '(none)';
        $label     = $reasons[$reason] ?? $reason;
        $out['effects'][] = 'requests.lost_reason = ' . $reason . ($note !== '' ? ', lost_note = "' . $note . '"' : ', lost_note empty') . ' (status stays Lost)';
        $out['effects'][] = 'request note: "Lost reason changed: ' . $oldLabel . ' → ' . $label . ($note !== '' ? ': ' . $note : '') . '"';
        $out['effects'][] = 'timeline event status_change "Lost reason: ' . $oldLabel . ' → ' . $label . '"';
        return $out;
    }
    if ($old === $status) return $out;
    $out['effects'][] = 'requests.status: ' . ($old !== '' ? $old : '(empty)') . ' → ' . $status;
    if ($status === PK_STATUS) {
        $out['effects'][] = 'requests.parked_at = parked_wake_after = now, parked_by = the user, parked_from = ' . ($old === 'Lost' || $old === '' ? 'Quoted' : $old)
                          . ' (status restored on wake-up; only mails after now can wake it)' . ($note !== '' ? '; request note "Parked: ' . $note . '"' : '');
        $out['effects'][] = 'off the Pipeline board (shown only with "Show parked")';
    } elseif ($old === PK_STATUS) {
        $out['effects'][] = 'requests.parked_at / parked_by / parked_from / parked_wake_after cleared';
    }
    if ($status === 'Lost') {
        $label = $reasons[$reason] ?? $reason;
        $out['effects'][] = 'requests.lost_reason = ' . $reason . ($note !== '' ? ', lost_note = "' . $note . '"' : ', lost_note empty');
        $out['effects'][] = 'request note: "Marked Lost — ' . $label . ($note !== '' ? ': ' . $note : '') . '"';
    } elseif ($old === 'Lost') {
        $out['reopen']              = 'Lost → ' . $status;
        $out['lost_reason_removed'] = ($row['lost_reason'] ?? '') !== '' ? $row['lost_reason'] : null;
        $out['lost_note_removed']   = ($row['lost_note'] ?? '') !== '' ? $row['lost_note'] : null;
        $out['effects'][] = 'requests.lost_reason / lost_note cleared (the "Marked Lost" request note and the timeline event stay as history)';
    }
    if ($old !== '') $out['effects'][] = 'timeline event status_change "' . $old . ' → ' . $status . '"';
    return $out;
}

/**
 * Set a request's status (same rules as the Hub status menu): reason/note are kept only
 * for Lost and cleared when leaving Lost; Lost adds a request note; a real change adds a
 * timeline event. Parked sets parked_at / parked_by / parked_from (a note becomes a request note "Parked: …"); leaving
 * Parked clears them (parked_service.php). Same $opt and result as bs_status_check(), plus tl_title / tl_body (the
 * timeline event's title / extra body, used by pk_wake() and pk_autoclose()). Run tl_schema() before
 * calling this inside a transaction (DDL would commit it).
 */
function bs_set_request_status(PDO $db, int $id, string $status, string $reason, string $note, int $userId, array $opt = []): array {
    $chk = bs_status_check($db, $id, $status, $reason, $opt);
    if (!$chk['ok']) return $chk;

    $reasons   = bs_lost_reasons();
    $reasonVal = ($status === 'Lost') ? $reason : null;
    $noteVal   = ($status === 'Lost' && trim($note) !== '') ? trim($note) : null;

    // Already Lost: only the reason / note can change (status, pipeline and follow-up untouched).
    if ($chk['old_status'] === 'Lost' && $status === 'Lost') {
        $chk['reason_changed'] = bs_lost_reason_changes($chk, $status, $reason, $note);
        if (!$chk['reason_changed']) return $chk;
        $oldLabel = $chk['old_lost_reason'] !== '' ? ($reasons[$chk['old_lost_reason']] ?? $chk['old_lost_reason']) : '(none)';
        $db->prepare("UPDATE requests SET lost_reason=?, lost_note=? WHERE id=?")->execute([$reasonVal, $noteVal, $id]);
        $db->prepare("INSERT INTO request_notes (request_id, user_id, note) VALUES (?,?,?)")
           ->execute([$id, $userId, 'Lost reason changed: ' . $oldLabel . ' → ' . $reasons[$reason] . ($noteVal !== null ? ': ' . $noteVal : '')]);
        timeline_log($id, 'status_change', 'Lost reason: ' . $oldLabel . ' → ' . $reasons[$reason],
                     ['body' => $noteVal]);
        return $chk;
    }

    $db->prepare("UPDATE requests SET status=?, pipeline_column=IF(?='Booked',NULL,pipeline_column), lost_reason=?, lost_note=? WHERE id=?")
       ->execute([$status, $status, $reasonVal, $noteVal, $id]);

    // Parked: when / who / the status to restore on wake-up; cleared when the request leaves Parked.
    if ($status === PK_STATUS && $chk['changed']) {
        $from = in_array($chk['old_status'], PK_RESTORE, true) ? $chk['old_status'] : 'Quoted';
        // parked_wake_after: only mails after this moment can wake it up (pk_wake_from_mail); a migration may move
        // parked_at back (to the Lost date), never this one.
        $db->prepare("UPDATE requests SET parked_at=?, parked_by=?, parked_from=?, parked_wake_after=? WHERE id=?")
           ->execute([date('Y-m-d H:i:s'), $userId ?: null, $from, date('Y-m-d H:i:s'), $id]);
        if (trim($note) !== '') {
            $db->prepare("INSERT INTO request_notes (request_id, user_id, note) VALUES (?,?,?)")->execute([$id, $userId, 'Parked: ' . trim($note)]);
        }
    } elseif ($chk['old_status'] === PK_STATUS && $status !== PK_STATUS) {
        $db->prepare("UPDATE requests SET parked_at=NULL, parked_by=NULL, parked_from=NULL, parked_wake_after=NULL WHERE id=?")->execute([$id]);
    }

    // Request note so the reason is visible in the request history.
    if ($status === 'Lost') {
        $db->prepare("INSERT INTO request_notes (request_id, user_id, note) VALUES (?,?,?)")
           ->execute([$id, $userId, 'Marked Lost — ' . $reasons[$reason] . ($noteVal !== null ? ': ' . $noteVal : '')]);
    }
    if ($chk['changed'] && $chk['old_status'] !== '') {
        // tl_title / tl_body: wake-up and auto-close of Parked requests (parked_service.php) name the event themselves.
        $tlBody = $status === 'Lost' ? $reasons[$reason] . ($noteVal !== null ? ': ' . $noteVal : '')
                : ($status === PK_STATUS && trim($note) !== '' ? trim($note) : null);
        if (!empty($opt['tl_body'])) $tlBody = trim($opt['tl_body'] . ($tlBody !== null ? "\n" . $tlBody : ''));
        timeline_log($id, 'status_change', !empty($opt['tl_title']) ? (string)$opt['tl_title'] : $chk['old_status'] . ' → ' . $status,
                     ['body' => $tlBody]);
    }
    // Cancelled: the Booking follow-up lines of the request (and of its folder) close at once (auto_cancelled).
    // Not when an active request uses the same folder (a cancelled duplicate, GRP0101): its lines move to that request
    // at the next Booking follow-up view / scan instead (followup_close_stale()).
    if ($status === 'Cancelled' && $chk['changed']) {
        $pc = $db->prepare("SELECT practice_code, group_folder FROM requests WHERE id = ?");
        $pc->execute([$id]);
        $me = $pc->fetch(PDO::FETCH_ASSOC) ?: [];
        $folder = trim((string)($me['practice_code'] ?? ''));
        $twin = 0;
        if ($folder !== '') {
            $tw = $db->prepare("SELECT COUNT(*) FROM requests WHERE id <> ? AND practice_code = ? AND COALESCE(group_folder, '') = ?
                                AND COALESCE(status, '') NOT IN ('Cancelled', 'Lost')");
            $tw->execute([$id, $folder, (string)($me['group_folder'] ?? '')]);
            $twin = (int)$tw->fetchColumn();
        }
        if (!$twin) folder_followup_cancelled($db, $id, $folder !== '' ? $folder : null, 'request ' . $id . ' set to Cancelled');
    }
    // Commissions ledger: a cancellation (or a cancelled booking back to Booked) recalculates the lines (no-op without lines).
    if ($chk['changed'] && ($status === 'Cancelled' || $chk['old_status'] === 'Cancelled')) {
        require_once __DIR__ . '/commission_ledger_service.php';
        cl_sync_request($db, $id, 'status ' . $status);
    }
    return $chk;
}

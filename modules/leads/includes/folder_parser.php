<?php
/**
 * Parse start/end dates from a Savannah Dropbox folder/practice_code name.
 *
 * Supported formats:
 *   Normal:  04_12APR_CustomerName_..._START12APR_END17APR2026_CK
 *   GRP:     GRP0206_CustomerName(Agency-Agent)  → start = day 02, month 06
 *
 * @param  string $folder
 * @return array ['start_date'=>'YYYY-MM-DD'|null, 'end_date'=>'YYYY-MM-DD'|null, 'start_ts'=>int|null]
 */
function parse_folder_dates(string $folder): array {
    static $months = [
        'JAN'=>1,'FEB'=>2,'MAR'=>3,'APR'=>4,'MAY'=>5,'JUN'=>6,
        'JUL'=>7,'AUG'=>8,'SEP'=>9,'OCT'=>10,'NOV'=>11,'DEC'=>12
    ];

    $result = ['start_date'=>null, 'end_date'=>null, 'start_ts'=>null];
    if (!$folder) return $result;

    $f = strtoupper($folder);

    // ── Normal format: _END{DD}{MMM}{YYYY} ────────────────────────────────────
    if (!preg_match('/_END(\d{1,2})([A-Z]{3})(\d{4})/', $f, $em)) return $result;
    $end_day = (int)$em[1];
    $end_mon = $months[$em[2]] ?? null;
    $end_yr  = (int)$em[3];
    if (!$end_mon) return $result;

    $result['end_date'] = sprintf('%04d-%02d-%02d', $end_yr, $end_mon, $end_day);

    if (preg_match('/_START(\d{1,2})([A-Z]{3})/', $f, $sm)) {
        $start_day = (int)$sm[1];
        $start_mon = $months[$sm[2]] ?? null;
        if ($start_mon) {
            $start_yr = ($start_mon > $end_mon + 1) ? $end_yr - 1 : $end_yr;
            $result['start_date'] = sprintf('%04d-%02d-%02d', $start_yr, $start_mon, $start_day);
            $result['start_ts']   = mktime(0, 0, 0, $start_mon, $start_day, $start_yr);
        }
    }
    return $result;
}

/**
 * Get the best folder name for date parsing.
 * For GRP bookings the date is encoded in group_folder (e.g. GRP0206_...).
 * For normal bookings use practice_code which has _START/_END tags.
 */
function get_date_folder(array $row): string {
    $gf = trim($row['group_folder'] ?? '');
    $pc = trim($row['practice_code'] ?? '');

    // If group_folder already has START/END tags, use it directly
    if ($gf && stripos($gf, '_START') !== false) return $gf;

    // For GRP bookings without START/END in group_folder (older records),
    // extract the full parent folder name from dropbox_url.
    // dropbox_url format: https://www.dropbox.com/home/001_Safari/PARENT_FOLDER/SUB_FOLDER
    if ($gf && stripos($gf, 'GRP') !== false) {
        $url = trim($row['dropbox_url'] ?? '');
        if ($url) {
            $path = urldecode(parse_url($url, PHP_URL_PATH));
            // Extract the segment after /001_Safari/
            if (preg_match('#/001_Safari/([^/]+)#i', $path, $m)) {
                $parent = $m[1];
                if (stripos($parent, '_START') !== false) return $parent;
            }
        }
        // Still no dates — fall back to group_folder (will yield no dates)
        return $gf;
    }

    // Normal booking: practice_code has _START/_END tags
    if ($pc) return $pc;
    return $gf;
}

/**
 * Extract the agent/agency part from a folder name.
 * Returns the content inside the first set of parentheses, e.g.
 *   "06_LauraBellocchi(Roberto-Drct)_START..." → "Roberto-Drct"
 * For GRP bookings uses group_folder (parent) where the agency tag lives.
 * Returns '' if no parentheses found.
 */
function folder_agency(array $row): string {
    // For GRP: agency is in group_folder; for normal: in practice_code
    $gf = trim($row['group_folder'] ?? '');
    $folder = $gf ?: trim($row['practice_code'] ?? '');
    if (!$folder) return '';
    if (preg_match('/\(([^)]+)\)/', $folder, $m)) {
        return $m[1];
    }
    return '';
}

/**
 * The booking's own agency tag: for a GRP member whose subfolder carries its own "(Agency-Agent)" tag
 * (e.g. "MarcoLao(IlTuareg-LAM-Roberto)_PAID" inside a "(GoWorld-Roberto)" group), that tag — a member's agency
 * and its -PS / -LAM / -ELE come from its subfolder, not the group (Roberto, 27 Nov 2026). Otherwise folder_agency().
 * Operations tags (TREK…) stay on folder_agency(): they live on the group parent.
 */
function folder_own_agency(array $row): string {
    $gf = trim($row['group_folder'] ?? '');
    $pc = trim($row['practice_code'] ?? '');
    if ($gf !== '' && $pc !== '' && $pc !== $gf && preg_match('/\(([^)]+)\)/', $pc, $m)) {
        return $m[1];
    }
    return folder_agency($row);
}

/**
 * Derive payment_status from folder name suffix tags.
 * Used as fallback when payment_status column is null/empty.
 * Check longest tags first to avoid BALANCE matching inside BALANCE-CASH.
 */
function folder_payment_status(array $row): string {
    $folder = strtoupper(get_date_folder($row));
    if (!$folder) return '';
    $map = [
        '_BALANCE-CASH' => 'Balance-Cash',
        '_BALANCE_CASH' => 'Balance-Cash',
        '_BALANCE'      => 'Balance',
        '_DEPOSIT'      => 'Deposit',
        '_PAID'         => 'Paid',
        '_PROGRESS'     => 'Progress',
        '_PROVISIONAL'  => 'Provisional',
        '_CANCELLED'    => 'Cancelled',
    ];
    foreach ($map as $tag => $status) {
        if (strpos($folder, $tag) !== false) return $status;
    }
    return '';
}

/**
 * Client-facing email subject from a folder name: everything up to and
 * including the _END{DD}{MMM}{YYYY} tag, dropping the internal suffixes
 * after it (_BALANCE, _PAID, _CK …). Folder returned as-is if it has no END tag.
 */
function folder_mail_subject(string $folder): string {
    $folder = trim($folder);
    if (preg_match('/^(.*?_END\d{1,2}[A-Za-z]{3}\d{4})/', $folder, $m)) return $m[1];
    return $folder;
}

/**
 * Pasted Windows / Dropbox paths in a mail subject or body → the folder name only
 * (last non-empty segment), e.g. "%DROPBOX_HOME%\001_Safari\X_Y\" → "X_Y".
 * Touches only real paths: starting with %VAR% or a drive letter, or containing a
 * Dropbox root segment (\001_Safari\, \2026\, \00_2025\). Other backslashes stay.
 */
function strip_windows_paths(string $s): string {
    if (strpos($s, '\\') === false) return $s;
    $seg = '(?:(?!&nbsp;)[^\\\\\s<>"\'])+';
    return preg_replace_callback('~(?:' . $seg . ')?(?:\\\\' . $seg . ')+\\\\*|' . $seg . '\\\\+~', function ($m) {
        $p = $m[0];
        $isPath = preg_match('~(?:%[A-Za-z_]+%|(?<![A-Za-z])[A-Za-z]:)\\\\~', $p)
               || preg_match('~(?:^|\\\\)(?:001_Safari|00_\d{4}|20\d\d)\\\\~i', $p);
        if (!$isPath) return $p;
        $parts = explode('\\', $p);
        // Text glued before the path ("reminder-%DROPBOX_HOME%\…") stays; the root goes.
        $lead  = preg_replace('~(?:%[A-Za-z_]+%|(?<![A-Za-z])[A-Za-z]:|Dropbox)$~i', '', array_shift($parts));
        $rest  = array_values(array_filter($parts, 'strlen'));
        return $lead . ($rest ? end($rest) : '');
    }, $s) ?? $s;
}

/**
 * Strip a trailing status/document token from a confirmed-group folder name,
 * returning the "stem" that is stable across status changes.
 * e.g. "..._END09MAR2027_CONFIRMED" and "..._END09MAR2027_PROVISIONAL"
 *      both reduce to "..._END09MAR2027".
 */
function import_folder_stem(string $folder): string {
    $tags = ['_CONFIRMED','_PROVISIONAL','_CANCELLED','_BALANCE-CASH','_BALANCE_CASH',
             '_BALANCE','_DEPOSIT','_PROGRESS','_PAID','_CK'];
    $stem = trim($folder);
    $changed = true;
    while ($changed) {
        $changed = false;
        foreach ($tags as $tag) {
            if (strlen($stem) > strlen($tag)
                && strtoupper(substr($stem, -strlen($tag))) === $tag) {
                $stem    = substr($stem, 0, -strlen($tag));
                $changed = true;
                break;
            }
        }
    }
    return $stem;
}

/**
 * Parse a confirmed-group Dropbox folder name into request fields.
 *
 * Canonical shape (Diamante/Panorama example):
 *   03_02MAR_Panorama05_(Diamante-PS-Roberto)_START02MAR_END09MAR2027_CONFIRMED
 *
 * Parses generically — does not assume a specific TO/programme. The
 * parenthesised block is read as (TourOperator - agencyCode - handler);
 * 2-token and 1-token blocks are handled with a warning.
 *
 * @return array {
 *   ok, folder, stem, customer_name, tour_operator, agency_code, handler,
 *   start_date, end_date, period, status_token, status, errors[], warnings[]
 * }
 */
function parse_import_folder(string $folder): array {
    $out = [
        'ok'            => false,
        'folder'        => trim($folder),
        'stem'          => '',
        'customer_name' => '',
        'tour_operator' => '',
        'agency_code'   => '',
        'handler'       => '',
        'start_date'    => null,
        'end_date'      => null,
        'period'        => '',
        'status_token'  => '',
        'status'        => '',
        'payment_status'=> '',
        'errors'        => [],
        'warnings'      => [],
    ];

    $folder = trim($folder);
    if ($folder === '') {
        $out['errors'][] = 'Empty folder name.';
        return $out;
    }
    $out['stem'] = import_folder_stem($folder);

    // ── Dates (authoritative parser; handles year inheritance + boundary wrap) ──
    $dates = parse_folder_dates($folder);
    $out['start_date'] = $dates['start_date'];
    $out['end_date']   = $dates['end_date'];
    if (!$out['end_date']) {
        $out['errors'][] = 'No _END{DD}{MMM}{YYYY} tag found — cannot determine dates.';
    }

    // ── Parenthesised block: (TourOperator-agencyCode-handler) ─────────────────
    if (preg_match('/\(([^)]+)\)/', $folder, $pm)) {
        $block  = $pm[1];
        $tokens = array_values(array_filter(
            array_map('trim', explode('-', $block)),
            function ($t) { return $t !== ''; }
        ));
        $n = count($tokens);
        if ($n >= 3) {
            $out['tour_operator'] = $tokens[0];
            $out['agency_code']   = $tokens[1];
            $out['handler']       = $tokens[2];
        } elseif ($n === 2) {
            $out['tour_operator'] = $tokens[0];
            $out['handler']       = $tokens[1];
            $out['warnings'][]    = 'Parenthesis block "' . $block
                                  . '" has 2 tokens — assumed (TourOperator-handler). Verify agent & source.';
        } elseif ($n === 1) {
            $out['handler']    = $tokens[0];
            $out['warnings'][] = 'Parenthesis block "' . $block . '" has 1 token — assumed handler only.';
        }
    } else {
        $out['warnings'][] = 'No (TourOperator-agent-handler) block found in folder name.';
    }

    // ── Group / customer name: strip leading "NN_DDMON_", cut at "(" / "_START" ─
    $name = preg_replace('/^\s*\d{1,2}_\d{1,2}[A-Za-z]{3}_/', '', $folder);
    $ppos = strpos($name, '(');
    if ($ppos !== false) $name = substr($name, 0, $ppos);
    $spos = stripos($name, '_START');
    if ($spos !== false) $name = substr($name, 0, $spos);
    $name = trim($name, " _-");
    $out['customer_name'] = $name;
    if ($name === '') $out['errors'][] = 'Could not extract group/customer name.';

    // ── Status / payment-status suffix → HUB status ────────────────────────────
    // The confirmed workflow moves a group from _PROVISIONAL to a payment tag
    // (_BALANCE, _DEPOSIT, _PAID …), which means Booked. Longest tags first so
    // _BALANCE-CASH is not shadowed by _BALANCE. Matched anywhere near the end
    // (contains) so a trailing document marker like _CK does not hide the tag.
    $tagMap = [
        '_BALANCE-CASH' => ['Booked',      'Balance-Cash'],
        '_BALANCE_CASH' => ['Booked',      'Balance-Cash'],
        '_BALANCE'      => ['Booked',      'Balance'],
        '_DEPOSIT'      => ['Booked',      'Deposit'],
        '_PAID'         => ['Booked',      'Paid'],
        '_PROGRESS'     => ['Booked',      ''],
        '_CONFIRMED'    => ['Booked',      ''],
        '_PROVISIONAL'  => ['Provisional', ''],
        '_CANCELLED'    => ['Cancelled',   ''],
    ];
    $up = strtoupper($folder);
    foreach ($tagMap as $tag => $sp) {
        if (strpos($up, $tag) !== false) {
            $out['status_token']   = ltrim($tag, '_');
            $out['status']         = $sp[0];
            $out['payment_status'] = $sp[1];
            break;
        }
    }
    if ($out['status'] === '') {
        $out['status']     = 'Booked';
        $out['warnings'][] = 'No status/payment suffix (_BALANCE, _DEPOSIT, _PROVISIONAL …) — defaulting status to Booked.';
    }

    // ── Human-readable period ──────────────────────────────────────────────────
    if ($out['start_date'] && $out['end_date']) {
        $out['period'] = date('d M', strtotime($out['start_date']))
                       . ' – ' . date('d M Y', strtotime($out['end_date']));
    } elseif ($out['end_date']) {
        $out['period'] = date('d M Y', strtotime($out['end_date']));
    }

    $out['ok'] = empty($out['errors']);
    return $out;
}

/**
 * Is a booking folder cancelled: its status tag is _CANCELLED / _CANCELED, also when a _CK follows
 * ("…_END09JAN2027_CANCELLED", "…_CANCELED_CK"). $name: a folder name or a path (its last segment is read).
 */
function folder_is_cancelled(string $name): bool {
    $seg = basename(str_replace('\\', '/', rtrim(trim($name), '/\\')));
    // 00_CANCELED, 00_2026, 00_POSTPONED … are archive / system containers, never a booking.
    if (preg_match('/^00_/', $seg)) return false;
    return (bool)preg_match('/_CANCELL?ED(?:[_-]+CK)*$/i', $seg);
}

/**
 * Is any booking folder of a path cancelled — the booking's own folder or the group folder it sits in
 * ("GRP…_CANCELLED/Member(…)"). Container folders (00_CANCELED, 00_2026 …) are not booking folders and don't count.
 */
function folder_path_is_cancelled(string $path): bool {
    foreach (preg_split('#[/\\\\]+#', trim($path)) as $seg) {
        if ($seg !== '' && folder_is_booking_leaf($seg) && folder_is_cancelled($seg)) return true;
    }
    return false;
}

/**
 * The Booking follow-up lines of a booking whose folder was just cancelled (renamed _CANCELLED) or whose request
 * became Cancelled: closed at once as auto_cancelled (followup_close_cancelled()). Never blocks the caller.
 */
function folder_followup_cancelled(PDO $db, ?int $requestId, ?string $folder, string $why): void {
    try {
        require_once __DIR__ . '/../../operations/includes/followup_service.php';
        followup_close_cancelled($db, $requestId, $folder, $why);
    } catch (Throwable $e) {
        error_log('folder_followup_cancelled: ' . $e->getMessage());
    }
}

/**
 * Does a single path segment look like an actual booking folder (a leaf), as
 * opposed to a container/parent folder?
 *
 * Real booking folders always carry an agency block "(...)", a date range
 * (_START…/_MIDT…/_END…), or a "NN_DDMON_" progressive+date prefix. Container
 * folders (001_Safari, 00_2026, 2026, Contracts, 000_Contracts, 00_CANCELED …)
 * have none of these.
 */
function folder_is_booking_leaf(string $seg): bool {
    $seg = trim($seg);
    if ($seg === '') return false;
    if (strpos($seg, '(') !== false) return true;
    if (preg_match('/_(?:START|END|MIDT?)\d/i', $seg)) return true;
    if (preg_match('/^\d{1,2}_\d{1,2}[A-Za-z]{3,5}_/', $seg)) return true;
    return false;
}

/**
 * Relative Dropbox path of a request under DROPBOX_HOME (forward-slashed),
 * e.g. "001_Safari/SmithJohn(BTG-Roberto)_..._BALANCE" or "2026/Foo".
 * Derived from dropbox_url (kept in sync); falls back to 001_Safari/<folder>.
 *
 * If dropbox_url points only to a parent container (e.g. ".../001_Safari/" or
 * ".../001_Safari/00_2026") — a link that would open the wrong folder — the
 * booking folder name (practice_code) is appended so Open / Copy-path resolve
 * to the real folder. A link already ending in the booking folder is kept as-is,
 * so archived folders under 00_YYYY still open correctly.
 */
function folder_rel_path(array $r): string {
    $leaf = trim($r['practice_code'] ?? '');
    $url  = trim($r['dropbox_url'] ?? '');
    if ($url !== '') {
        $p = urldecode((string)parse_url($url, PHP_URL_PATH)); // /home/001_Safari/...
        $p = preg_replace('#^/?home/#i', '', ltrim($p, '/'));
        $p = trim((string)$p, '/');
        if ($p !== '') {
            $segs = explode('/', $p);
            $last = (string)end($segs);
            if ($leaf !== '' && !folder_is_booking_leaf($last)) {
                $p .= '/' . $leaf;
            }
            return $p;
        }
    }
    $folder = trim($r['group_folder'] ?? '') ?: $leaf;
    return $folder !== '' ? '001_Safari/' . $folder : '';
}

/** savannah:// URL that opens the request's folder in Explorer ('' if unknown). */
function savannah_open_url(array $r): string {
    $rel = folder_rel_path($r);
    if ($rel === '') return '';
    $enc = implode('/', array_map('rawurlencode', explode('/', $rel)));
    return 'savannah://open?path=' . $enc;
}

/**
 * savannah:// URL that opens the request's quotation Excel ('' if unknown).
 * The local handler picks the file: top-level *_Calc.xlsx, highest number wins.
 */
function savannah_calc_url(array $r): string {
    return savannah_calc_url_for(folder_rel_path($r));
}

/**
 * Same, for a relative Dropbox path. When the parent folder is itself a booking
 * (a GRP member's sub-folder), "&up=1" lets the handler fall back to the group's
 * Calc — the rule Payments uses (cp_payments_for_request).
 */
function savannah_calc_url_for(string $rel): string {
    $rel = trim($rel, '/');
    if ($rel === '') return '';
    $segs = explode('/', $rel);
    $url  = 'savannah://open?path=' . implode('/', array_map('rawurlencode', $segs)) . '&open=calc';
    if (count($segs) > 2 && folder_is_booking_leaf($segs[count($segs) - 2])) $url .= '&up=1';
    return $url;
}

/** Windows path with a %DROPBOX_HOME% prefix, for the Copy-path button. */
function savannah_local_path(array $r): string {
    $rel = folder_rel_path($r);
    if ($rel === '') return '';
    return '%DROPBOX_HOME%\\' . str_replace('/', '\\', $rel);
}

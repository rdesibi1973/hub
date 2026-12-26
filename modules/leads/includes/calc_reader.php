<?php
/**
 * calc_reader.php — read a booking's Calc Excel (*_Calc.xlsx) into plain data.
 *
 * One reader for the Agent API (read_calc), the ITI final programme (built from
 * the confirmed booking's Calc) and fill_calc's file lookup. Dependency-free: it
 * uses the ZipArchive + DOM xlsx reader of safari_check.php (the confirm_preview
 * checks), so it needs no PhpSpreadsheet.
 *
 *   calc_pick_file()     which *_Calc.xlsx of a folder listing to use
 *   calc_read_file()     local .xlsx → data (see the return shape below)
 *   calc_read_request()  a Hub request → download its Calc (+ Dropbox rev) → data
 *
 * Columns of the day table are found by their header text (older templates have
 * another layout). Day dates are the first date + row offset: the A18+ cascade
 * is a formula whose saved value can be missing or stale.
 * Passport numbers are never read. Keep PHP-7 style (no match / arrow functions).
 */
require_once __DIR__ . '/safari_check.php';
require_once __DIR__ . '/../../iti/includes/iti_intl_flights.php';   // AM / PM warnings of the guests' flights

/**
 * The Calc was found but cannot be read as it is (several pax sheets and none marked CONF,
 * group calc with no client sheet, sheet not found): carries what a page needs to let the
 * user choose — 'file', 'candidates' (Calc files of the folder), 'sheets' (pickable sheets).
 */
class CalcSheetException extends InvalidArgumentException {
    public $data = [];
    public function __construct($msg, array $data = array()) { parent::__construct($msg); $this->data = $data; }
}

/** The Calc file asked for ("file") is not in the folder (renamed / deleted since the link was made). */
class CalcFileNotFoundException extends InvalidArgumentException {}

/**
 * The request's folder is not at its path in Dropbox (moved / renamed, or a rename made on a PC that Dropbox has not
 * finished syncing): not the same as a folder without a Calc. 'dir' = the path looked at.
 */
class CalcFolderMissingException extends InvalidArgumentException {
    public $dir = '';
    public function __construct($msg, $dir = '') { parent::__construct($msg); $this->dir = $dir; }
}

/**
 * The sheets a user can pick: the pax sheets ("2PAX", "4PAX CONF", "2PAX Fabio Zanelli")
 * and RECAP, in workbook order; every sheet when none of them says PAX or RECAP.
 */
function calc_pickable_sheets(array $sheets) {
    $out = array();
    foreach ($sheets as $s) {
        if (stripos($s, 'PAX') !== false || stripos($s, 'recap') !== false) $out[] = $s;
    }
    return $out ? $out : array_values($sheets);
}

/**
 * The Calc to use among a folder's file names: the given $file (must exist), else
 * the "*_Calc.xlsx" / "*_Calc_FIXED.xlsx" with the highest leading number (sc_is_calc_name;
 * a FIXED one beats the plain one of the same number — sc_calc_prefer_fixed). 'candidates'
 * leaves out a plain Calc superseded by its FIXED copy; "file" still accepts it by its exact name.
 * @return array{file:string, candidates:string[], warnings:string[]}
 * @throws InvalidArgumentException
 */
function calc_pick_file(array $names, string $file = '', string $dir = ''): array {
    $all = [];
    foreach ($names as $fn) {
        if (sc_is_calc_name($fn)) $all[] = $fn;
    }
    $pf = sc_calc_prefer_fixed($all);
    $cands = $pf['names'];
    $warnings = [];
    $file = trim($file);
    if ($file !== '') {
        if (!in_array($file, $all, true)) {
            throw new CalcFileNotFoundException('File "' . $file . '" not found. Calc files: ' . ($all ? implode(', ', $all) : 'none'));
        }
    } else {
        if (!$cands) throw new InvalidArgumentException('No *_Calc.xlsx or *_Calc_FIXED.xlsx in ' . ($dir !== '' ? $dir : 'the folder') . ' — run copy_program first.');
        rsort($cands, SORT_NATURAL | SORT_FLAG_CASE);
        $file = $cands[0];
        $warnings = $pf['warnings'];
        if (count($cands) > 1) $warnings[] = 'Several Calc files — used ' . $file . ' (pass "file" to choose).';
    }
    if (sc_is_calc_fixed_name($file)) $warnings[] = 'Calc is a _FIXED file (' . $file . ').';
    return ['file' => $file, 'candidates' => $cands, 'warnings' => $warnings];
}

/** Trimmed cell text; a lone space (common in the templates) counts as empty. */
function calc_rd_text(array $v, string $col, int $row): string {
    return trim(sc_cell($v, $col, $row));
}

/** Numeric saved value of a cell, or null. */
function calc_rd_num(array $v, string $col, int $row): ?float {
    $t = calc_rd_text($v, $col, $row);
    return ($t !== '' && is_numeric($t)) ? (float)$t : null;
}

/** First row in [$from, $to] whose column-A text contains $needle (case-insensitive), or 0. */
function calc_rd_row(array $v, string $needle, int $from = 1, int $to = 120): int {
    for ($r = $from; $r <= $to; $r++) {
        if (stripos(calc_rd_text($v, 'A', $r), $needle) !== false) return $r;
    }
    return 0;
}

/** [col, row] of the first cell whose text equals $text (case-insensitive, trimmed), or null. */
function calc_rd_find(array $v, string $text, ?string $col = null): ?array {
    foreach ($v as $ref => $val) {
        if (strcasecmp(trim($val), $text) !== 0) continue;
        $cr = sc_ref_split($ref);
        if ($col === null || $cr[0] === $col) return $cr;
    }
    return null;
}

/**
 * Single supplement written apart above the day table, in any wording — for the booking check, where the exact
 * "single supplement" label of single_supp is not enough (AntonioRachela, 26 Dec 2026: G10 "Inc ZNZ transfers (140 per
 * car) + single suppl 825"). First a label with its amount on the left ("Single room supplement", "single supplement
 * (50 x 7 nights)"), then the amount in the text itself ("inc 1 suppl. SGL (350)", "Suppl. singola: 350 usd"), column M
 * notes last. A price per night, or a text without its amount next to it ("Inc single supp x2"), is not used.
 */
function calc_rd_single_supp_any(array $v, int $hdr): ?float {
    $words = '(?:(?:single|sgl|singola)(?:\s+room)?\s+sup[a-z]*\.?|sup[a-z]*\.?\s+(?:single|sgl|singola)\b)';
    $byText = []; $notes = [];
    foreach ($v as $ref => $val) {
        [$col, $row] = sc_ref_split($ref);
        if ($row >= $hdr || strlen($col) !== 1) continue;
        $val = trim((string)$val);
        if (!preg_match('/\b' . $words . '/i', $val)) continue;
        if ($col > 'A' && preg_match('/^' . $words . '(?!.*(?:per|a|\/)\s*(?:night|notte))/i', $val)) {
            $n = calc_rd_num($v, calc_rd_col_shift($col, -1), $row);
            if ($n !== null && $n > 0) return $n;
        }
        if (preg_match('/\b' . $words . '\s*[:=(]?\s*(?:usd|\$)?\s*(\d[\d.,]*+)(?!\s*(?:x\b|x\d|\*|%|(?:usd\s*)?(?:per|a|\/)\s*(?:night|notte)))/i', $val, $m)) {
            $t = str_replace(',', '', rtrim($m[1], '.,'));
            if (preg_match('/^\d{1,3}\.\d{3}$/', $t)) $t = str_replace('.', '', $t);
            if (is_numeric($t) && (float)$t > 0) { if ($col === 'M') $notes[] = (float)$t; else $byText[] = (float)$t; }
        }
    }
    return $byText[0] ?? $notes[0] ?? null;
}

/** Column letter + $n (e.g. 'E' + 1 → 'F'); single letters only, like the Calc. */
function calc_rd_col_shift(string $col, int $n): string {
    return chr(ord($col) + $n);
}

/**
 * What an undated row under the day rows is (handoff 13 Nov 2026, Cavalli rows 21 / 22) — one rule for the booking
 * check, the booking gate and the ITI final program, so the Calc is read the same way everywhere:
 *   'lost_day'   a hotel / lodge with a cost in J: a real night with no date → the only error
 *   'annotation' supplier text in the HOTEL column + INVOICE / CHECKED marks, no cost ("Flight link | Invoice$290 |
 *                Glady"): a note on the service it names (booking_check attaches the marks to it)
 *   'trip_item'  no hotel text: an activity / fee / cost of the whole trip, not of a day (MEDIVAC, emergency,
 *                insurance, bank costs…)
 *   'note'       hotel text with no J cost and no marks: kept as a warning
 * $sk: a calc_read_file() skipped_rows entry (hotel, invoice, checked, has_cost, stay_cost).
 */
function calc_skipped_kind(array $sk) {
    $hotel = trim((string)($sk['hotel'] ?? ''));
    $stay = isset($sk['stay_cost']) && $sk['stay_cost'] !== null ? (float)$sk['stay_cost'] : 0.0;
    if ($hotel !== '' && $stay != 0) return 'lost_day';
    $marks = trim((string)($sk['invoice'] ?? '')) !== '' || trim((string)($sk['checked'] ?? '')) !== '';
    if ($hotel !== '' && $marks && empty($sk['has_cost'])) return 'annotation';
    if ($hotel === '') return 'trip_item';
    return 'note';
}

/**
 * Free Tour Leaders of a Calc (B2 = paying pax only; the TL's own costs in H4 "TL costs", spread on F9). In order:
 *   sheet name   "8PAX+1TL(9PAX)", "10 PAX+2 TL free", "6PAX + TL"; "(9PAX)" = guests, minus the paying pax
 *   pax text     A35 "9 adults (8 paying + 1 TL)", "+ 1 TL", "1 TOUR LEADER FREE", "2 TL free"
 *   guest list   more names than paying pax, when H4 "TL costs" > 0 or EXTRA DETAILS names a tour leader (else 1)
 * @return array{tl:int, source:string}  tl 0 = no tour leader
 */
function calc_tl_count(string $sheet, int $paying, string $paxText, string $extra, int $guestCount, ?float $tlCost): array {
    $num = '(\d+)\s*(?:x\s*)?(?:free\s+)?(?:T\.?\s?L\.?|tour\s*leaders?|team\s*leaders?|accompagnator[ei])(?:\s*free)?(?![a-z])';
    if (preg_match('/\+\s*' . $num . '/i', $sheet, $m) && (int)$m[1] > 0) return array('tl' => (int)$m[1], 'source' => 'sheet name');
    if (preg_match('/\+\s*(?:free\s+)?T\.?L(?:\s*free)?(?![a-z])/i', $sheet)) return array('tl' => 1, 'source' => 'sheet name');
    if ($paying > 0 && preg_match('/\(\s*(\d+)\s*PAX\s*\)/i', $sheet, $m) && (int)$m[1] > $paying && (int)$m[1] - $paying <= 5) {
        return array('tl' => (int)$m[1] - $paying, 'source' => 'sheet name');
    }
    if (preg_match('/' . $num . '/i', $paxText, $m) && (int)$m[1] > 0) return array('tl' => (int)$m[1], 'source' => 'pax text');
    if (preg_match('/(?:\+|\band\b|&)\s*(?:a\s+|one\s+)?(?:free\s+)?(?:T\.?L\.?|tour\s*leader)(?![a-z])/i', $paxText)) return array('tl' => 1, 'source' => 'pax text');
    $signal = ($tlCost !== null && $tlCost > 0) || preg_match('/tour\s*leader|\bT\.?L\.?\b\s*(?:\(?free|gratis)/i', $extra);
    if ($signal) {
        $d = $guestCount - $paying;
        return array('tl' => ($d >= 1 && $d <= 5) ? $d : 1, 'source' => ($d >= 1 && $d <= 5) ? 'guest list' : 'TL costs');
    }
    return array('tl' => 0, 'source' => '');
}

/** The client sheets of a group calc (every sheet but RECAP). */
function calc_group_client_sheets(array $sheets): array {
    $out = [];
    foreach ($sheets as $s) { if (stripos($s, 'recap') === false) $out[] = $s; }
    return $out;
}

/**
 * Read a local Calc. Throws InvalidArgumentException when the booking is not
 * finalised (several PAX sheets), or is a group calc (RECAP) and no sheet is given.
 * A group calc is read one sheet at a time: a client's own sheet ("2PAX Fabio Zanelli":
 * that client's days, guests, flights) or "RECAP" (the whole group).
 * @return array{sheet:string, pax:array, pax_text:string, room_config:string, extra_details:string,
 *   start_date:?string, end_date:?string, nights:int, days:array, guests:array, guests_tba:bool,
 *   arrival:string, departure:string, price_to_customer:?float, price_total:?float, price_sto:?float,
 *   warnings:string[]}
 */
function calc_read_file(string $path, string $wantSheet = ''): array {
    $sheets = sc_xlsx_sheets($path);
    if (!$sheets) throw new InvalidArgumentException('Not a readable .xlsx file.');
    if (sc_has_recap($sheets) && trim($wantSheet) === '') {
        throw new InvalidArgumentException('Group calc (RECAP sheet) — pass "sheet": the client\'s own sheet ('
            . implode(', ', array_map('trim', calc_group_client_sheets($sheets))) . ') or RECAP for the whole group.');
    }
    $warnings = [];
    $pax = [];
    foreach ($sheets as $s) { if (stripos($s, 'PAX') !== false) $pax[] = $s; }
    $sheet = null;
    if (trim($wantSheet) !== '') {
        // A sheet named on purpose is read even when hidden in Excel (hidden sheets are otherwise not the Calc).
        foreach (sc_xlsx_sheets($path, true) as $s) { if (strcasecmp(trim($s), trim($wantSheet)) === 0) $sheet = $s; }
        if ($sheet === null) throw new InvalidArgumentException('Sheet "' . $wantSheet . '" not found. Sheets: ' . implode(', ', array_map('trim', $sheets)));
    } elseif (count($pax) > 1) {
        // Old quotes are often kept next to the confirmed sheet, which the team
        // marks "CONF" / "CONFIRMED": use it when exactly one sheet says so.
        $conf = [];
        foreach ($pax as $s) { if (stripos($s, 'CONF') !== false) $conf[] = $s; }
        if (count($conf) !== 1) {
            throw new InvalidArgumentException('The Calc has ' . count($pax) . ' pax sheets (' . implode(', ', array_map('trim', $pax)) . ') and '
                . (count($conf) ? count($conf) . ' marked CONF' : 'none marked CONF')
                . ' — the booking is not finalised: keep only the confirmed sheet (or pass "sheet").');
        }
        $sheet = $conf[0];
        $warnings[] = 'Several pax sheets — read "' . trim($sheet) . '" (marked CONF); the others should be deleted.';
    } else {
        $sheet = $pax ? $pax[0] : $sheets[0];
    }
    $full = sc_xlsx_sheet($path, $sheet);
    $v = $full['v']; $f = $full['f'];

    // ── Header block: pax, prices ─────────────────────────────────────────────
    $paxNum = function (string $label) use ($v) {
        $r = calc_rd_row($v, $label, 1, 15);
        $n = $r ? calc_rd_num($v, 'B', $r) : null;
        return $n === null ? 0 : (int)$n;
    };
    $paxOut = ['adults' => $paxNum('adult'), 'teen' => $paxNum('teen'), 'child' => $paxNum('child')];

    $priceNext = function (string $label) use ($v) {
        $at = calc_rd_find($v, $label);
        return $at ? calc_rd_num($v, calc_rd_col_shift($at[0], 1), $at[1]) : null;
    };
    $priceCustomer = $priceNext('Price to customer');
    $priceTotal    = $priceNext('Tot price');
    $sto = calc_rd_find($v, 'sto');       // 'sto' label, amount on its left (cleared once confirmed)
    $priceSto = ($sto && $sto[0] > 'A') ? calc_rd_num($v, calc_rd_col_shift($sto[0], -1), $sto[1]) : null;
    // Per-person price to customer of a teenager / child: "Teenager price" / "Child price" (I7 / I8),
    // amount on the left (H7 = F9 − teenager discount, H8 = F9 − child discount).
    $priceLeft = function (string $label) use ($v) {
        $at = calc_rd_find($v, $label);
        return ($at && $at[0] > 'A') ? calc_rd_num($v, calc_rd_col_shift($at[0], -1), $at[1]) : null;
    };
    $priceTeen  = $priceLeft('Teenager price');
    $priceChild = $priceLeft('Child price');
    // Same block: single supplement ("single supplement" or "single supp"), teenager / child discount.
    $singleSupp = $priceLeft('single supplement');
    if ($singleSupp === null) $singleSupp = $priceLeft('single supp');
    $discTeen  = $priceLeft('teenager discount');
    $discChild = $priceLeft('child discount');

    // ── Day table ─────────────────────────────────────────────────────────────
    $hdr = 16;
    $at = calc_rd_find($v, 'DATE', 'A');
    if ($at) $hdr = $at[1];
    $headers = [];
    foreach ($v as $ref => $val) {
        $cr = sc_ref_split($ref);
        if ($cr[1] === $hdr) $headers[$cr[0]] = strtoupper(trim($val));
    }
    ksort($headers);
    // Price notes (fill_calc notes[]): text in column M above the day-table header.
    $notes = [];
    for ($nr = 1; $nr < $hdr; $nr++) {
        $t = calc_rd_text($v, 'M', $nr);
        if ($t !== '') $notes[] = $t;
    }
    $colFor = function (array $needles) use ($headers) {
        foreach ($headers as $col => $h) {
            foreach ($needles as $n) { if (strpos($h, $n) !== false) return $col; }
        }
        return null;
    };
    $cols = [
        'label'     => $colFor(['OVERNIGHT', 'PARK/']),
        'flight'    => $colFor(['FLIGHT']),
        'park_fees' => $colFor(['PARK FEES']),
        'fees_desc' => $colFor(['FEES DESC']),
        'act_desc'  => $colFor(['ACTIVITY DESC', 'ACTIVITIES DESC']),
        'hotel'     => $colFor(['HOTEL', 'LODGE', 'CAMPSITE']),
        'invoice'   => $colFor(['INVOICE']),
        'checked'   => $colFor(['CHECKED']),
        'stay_cost' => $colFor(['ACCOMM']),
        'act_cost'  => null,
    ];
    // Activities cost (H): the header with ACTIVIT that is not the ACTIVITY DESC column.
    foreach ($headers as $col => $h) {
        if (strpos($h, 'ACTIVIT') !== false && strpos($h, 'DESC') === false && $col !== $cols['act_desc']) { $cols['act_cost'] = $col; break; }
    }
    if ($cols['stay_cost'] === null) $cols['stay_cost'] = 'J';   // booking check amount rules: stays → J, activities → H
    if ($cols['act_cost'] === null)  $cols['act_cost']  = 'H';
    foreach (['label' => 'B', 'hotel' => 'K'] as $k => $def) {
        if ($cols[$k] === null) {
            $cols[$k] = $def;
            $warnings[] = 'Column "' . $k . '" not found in the header row ' . $hdr . ' — assumed ' . $def . '.';
        }
    }
    $cell = function (?string $col, int $row) use ($v) { return $col === null ? '' : calc_rd_text($v, $col, $row); };

    // Dates: a hard-typed date (A17, or a later row typed by hand after a gap) is
    // an anchor; a formula row (=SUM(A{n-1}+1) cascade) is anchor + row offset —
    // its saved value is only compared, never trusted.
    // A day row is found by its PARK/OVERNIGHT text too (sc_calc_day_rows): a row with no date
    // and no formula in A (a day inserted by hand, the departure row left blank) gets the
    // previous day + 1, with a warning, and becomes the anchor of the rows after it.
    $rows = sc_calc_day_rows($v, $f, $cols['label']);
    $anchor = null;
    $days = [];
    $prevDate = null;
    foreach ($rows as $i => $d) {
        $raw   = calc_rd_text($v, 'A', $d['row']);
        $saved = $raw !== '' ? sc_parse_xlsx_date($raw) : null;
        $derived = false;
        if (empty($d['dated']) && $prevDate !== null) {
            $derived = date('Y-m-d', strtotime($prevDate . ' +1 day'));
            $anchor = ['row' => $d['row'], 'date' => $derived];
            $warnings[] = 'Row ' . $d['row'] . ' has no date: used ' . $derived . ' (previous day + 1). Fix the Calc.';
        } elseif (!isset($f[sc_ref('A', $d['row'])]) && $saved !== null) {
            $anchor = ['row' => $d['row'], 'date' => $saved];
        } elseif ($anchor === null && $i === 0 && $saved !== null) {
            $anchor = ['row' => $d['row'], 'date' => $saved];
            $warnings[] = 'No hard-typed first date in the DATE column — used the saved value of A' . $d['row'] . '.';
        }
        $date = null;
        if ($derived !== false) {
            $date = $derived;
        } elseif ($anchor !== null) {
            $date = date('Y-m-d', strtotime($anchor['date'] . ' ' . sprintf('%+d', $d['row'] - $anchor['row']) . ' days'));
            if ($saved !== null && $saved !== $date) {
                $warnings[] = 'A' . $d['row'] . ' shows ' . $saved . ' but follows ' . $anchor['date'] . ' (row ' . $anchor['row'] . ') → used ' . $date . '.';
            }
        }
        if ($date !== null) $prevDate = $date;
        $days[] = [
            'row'            => $d['row'],
            'date'           => $date,
            'date_derived'   => $derived !== false,
            'label'          => $cell($cols['label'], $d['row']),
            'flight_cost'    => $cols['flight'] ? calc_rd_num($v, $cols['flight'], $d['row']) : null,
            'park_fees_desc' => $cell($cols['fees_desc'], $d['row']),
            'activity_desc'  => $cell($cols['act_desc'], $d['row']),
            'hotel_text'     => $cell($cols['hotel'], $d['row']),
            'invoice'        => $cell($cols['invoice'], $d['row']),
            'checked'        => $cell($cols['checked'], $d['row']),
            'stay_cost'      => calc_rd_num($v, $cols['stay_cost'], $d['row']),
            'act_cost'       => calc_rd_num($v, $cols['act_cost'], $d['row']),
        ];
    }
    if (!$days) $warnings[] = 'No day rows found under the DATE header (row ' . $hdr . ').';

    // Rows of the day table with content (hotel, activities, fees) that did not become a day
    // (no date and no PARK/OVERNIGHT text): they would be dropped from the programme without a
    // word, so iti_final_calc_review() blocks on them.
    $isDay = [];
    foreach ($rows as $d) $isDay[$d['row']] = true;
    $skipped = [];
    for ($r = $hdr + 1; $r < $hdr + 40; $r++) {
        $a = calc_rd_text($v, 'A', $r);
        if ($a !== '' && stripos($a, 'total') === 0) break;
        if (isset($isDay[$r])) continue;
        $what = [];
        foreach (['hotel' => 'hotel', 'act_desc' => 'activity', 'fees_desc' => 'park fees'] as $k => $name) {
            $t = $cell($cols[$k], $r);
            if ($t !== '' && !is_numeric($t)) $what[] = $name . ' "' . $t . '"';
        }
        if (!$what) continue;
        // What the booking check needs to tell a Calc annotation row (supplier + INVOICE / CHECKED marks under the
        // day rows, no date, no cost — Cavalli row 22 "Flight link | Invoice$290 | Glady") from a lost day.
        $hasCost = false;
        foreach (array_unique(array_filter([$cols['flight'], 'D', 'E', 'F', $cols['act_cost'], $cols['stay_cost']])) as $cc) {
            $n = calc_rd_num($v, $cc, $r);
            if ($n !== null && $n != 0) $hasCost = true;
        }
        $sk = ['row' => $r, 'text' => implode(', ', $what), 'hotel' => $cell($cols['hotel'], $r),
               'invoice' => $cell($cols['invoice'], $r), 'checked' => $cell($cols['checked'], $r),
               'dated' => calc_rd_text($v, 'A', $r) !== '', 'has_cost' => $hasCost,
               'stay_cost' => calc_rd_num($v, $cols['stay_cost'], $r)];
        $sk['kind'] = calc_skipped_kind($sk);
        $skipped[] = $sk;
    }

    // One day list for everything: nights = days − 1 here, in price_options[].nights, in the
    // plan and in the programme's duration (iti_doc_data: N days / N−1 nights). The last row
    // is the departure day: if it has a hotel, a row is missing or was not read.
    $nights = $days ? count($days) - 1 : 0;
    if ($days && $days[count($days) - 1]['hotel_text'] !== '') {
        $warnings[] = 'The last day row (' . $days[count($days) - 1]['row'] . ') has a hotel: the Calc has no departure day — add it, or check that no row was skipped.';
    }

    // ── Booking details below the table ──────────────────────────────────────
    $below = function (string $label) use ($v) {
        $r = calc_rd_row($v, $label, 20, 120);
        if (!$r) return '';
        $t = calc_rd_text($v, 'A', $r + 1);
        return in_array(strtoupper($t), ['NA', 'N/A', '-', '—'], true) ? '' : $t;
    };
    // "ADULTS/TEEN/CHD": value next to the label (B) or on the row below (A).
    $paxRow  = calc_rd_row($v, 'ADULTS/TEEN', 20, 120);
    $paxText = '';
    if ($paxRow) {
        $paxText = calc_rd_text($v, 'B', $paxRow);
        $nextA   = calc_rd_text($v, 'A', $paxRow + 1);
        if ($paxText === '' && stripos($nextA, 'ROOMS') === false) $paxText = $nextA;
    }

    // Guests: the NAME header row, then one guest per row (A name, title / DOB /
    // COUNTRY found by header; PASSPORT deliberately skipped).
    $guests = []; $tba = false;
    $gh = 0;
    for ($r = 20; $r <= 120; $r++) {
        $a = strtoupper(calc_rd_text($v, 'A', $r));
        if (strpos($a, 'NAME') === 0 && (strpos($a, 'FIRST') !== false || strpos($a, 'SURNAME') !== false)) { $gh = $r; break; }
    }
    if ($gh) {
        $gcol = ['title' => null, 'dob' => null, 'country' => null];
        foreach (['B', 'C', 'D', 'E', 'F', 'G'] as $c) {
            $h = strtoupper(calc_rd_text($v, $c, $gh));
            if ($gcol['title'] === null && strpos($h, 'MR') !== false) $gcol['title'] = $c;
            elseif ($gcol['dob'] === null && strpos($h, 'DOB') !== false) $gcol['dob'] = $c;
            elseif ($gcol['country'] === null && strpos($h, 'COUNTRY') !== false) $gcol['country'] = $c;
        }
        for ($r = $gh + 1, $blank = 0; $r <= $gh + 30; $r++) {
            $name = calc_rd_text($v, 'A', $r);
            if ($name === '') { if (++$blank >= 2) break; continue; }
            if (stripos($name, 'DETAILS') !== false) break;       // reached ARRIVAL DETAILS
            $blank = 0;
            // Placeholder rows ("TBA", "waiting", "tbc", "?", "guest 2") = name not known yet.
            $isTba = (bool)preg_match('/^(tba|tbc|tbd|n\/?a|waiting|wait|pending|unknown|da definire|\?+|-+|(guest|pax|name)\s*\d*)\.?$/i', trim($name));
            $tba = $tba || $isTba;
            $dobRaw = $gcol['dob'] ? calc_rd_text($v, $gcol['dob'], $r) : '';
            $guests[] = [
                'name'    => $name,
                'title'   => $gcol['title'] ? strtoupper(calc_rd_text($v, $gcol['title'], $r)) : '',
                'dob'     => $dobRaw !== '' ? sc_parse_xlsx_date($dobRaw) : null,
                'country' => $gcol['country'] ? calc_rd_text($v, $gcol['country'], $r) : '',
                'tba'     => $isTba,
            ];
        }
    } else {
        $warnings[] = 'Guest table (NAME header) not found.';
    }

    $noVal = 0;
    foreach ($f as $ref => $ftxt) { if (!isset($v[$ref])) $noVal++; }
    if ($noVal) $warnings[] = $noVal . ' formula cell(s) have no saved value — amounts may be missing; dates are computed from the first date.';

    // Free Tour Leader (booking gate TL handoff, 14 Nov 2026): not in B2 (paying pax), but a guest of every booking.
    $tlCost = $priceLeft('TL costs');
    if ($tlCost === null) $tlCost = $priceLeft('TL cost');
    $paying = $paxOut['adults'] + $paxOut['teen'] + $paxOut['child'];
    $tl = calc_tl_count((string)$sheet, $paying, $paxText, $below('EXTRA DETAILS'), count($guests), $tlCost);
    $paxOut['tl'] = $tl['tl'];
    $paxOut['total_guests'] = $paying + $tl['tl'];
    if ($tl['tl'] > 0) $paxOut['tl_source'] = $tl['source'];

    $flights = sc_flight_blocks($v);
    $warnings = array_merge($warnings, iti_if_calc_warnings((string)$flights['arrival'], (string)$flights['departure']));
    $start = $days ? $days[0]['date'] : null;
    $end   = $days ? $days[count($days) - 1]['date'] : null;
    $jeeps = $paxNum('jeep');
    return [
        'sheet'             => trim($sheet),
        'pax'               => $paxOut,
        'jeeps'             => $jeeps > 0 ? $jeeps : null,   // B5 "Number of Jeeps"
        'pax_text'          => $paxText,
        'room_config'       => $below('ROOMS TYPE'),
        'extra_details'     => $below('EXTRA DETAILS'),
        'start_date'        => $start,
        'end_date'          => $end,
        'nights'            => $nights,
        'days'              => $days,
        'skipped_rows'      => $skipped,   // [{row, text}] day-table rows with content that are not days
        'guests'            => $guests,
        'guests_tba'        => $tba || !$guests,
        'arrival'           => $flights['arrival'],
        'departure'         => $flights['departure'],
        'price_to_customer' => $priceCustomer,
        'price_total'       => $priceTotal,
        'price_sto'         => $priceSto,
        'price_teen'        => $priceTeen,
        'price_child'       => $priceChild,
        'single_supp'       => $singleSupp,
        'single_supp_any'   => $singleSupp ?? calc_rd_single_supp_any($v, $hdr),   // also in free text: booking check only
        'discount_teen'     => $discTeen,
        'discount_child'    => $discChild,
        'notes'             => $notes,     // M1… above the day table (fill_calc notes[])
        'warnings'          => $warnings,
    ];
}

/**
 * The sheet of a group calc for one client: the client sheet whose name matches the
 * customer ("1PAX Cacioli" ~ AnnamariaCaciolli, as Payments matches a RECAP row), the
 * only client sheet (or the only "…PAX…" one), else RECAP (the whole group) with a warning.
 * Shared by Operations (ops_group_sheet) and calc_read_request().
 * @return array{sheet:string, whole:bool, warning:string}
 */
function calc_group_sheet(array $sheets, string $customer): array {
    require_once __DIR__ . '/calc_payments.php';   // cp_name_tokens / cp_name_score
    $clients = calc_group_client_sheets($sheets);
    $recap = '';
    foreach ($sheets as $s) { if (stripos($s, 'recap') !== false) { $recap = $s; break; } }
    $tok = cp_name_tokens((string)preg_replace('/_?GRP\d+/i', '', $customer));
    $best = []; $max = 0;
    foreach ($clients as $s) {
        $score = $tok ? cp_name_score($tok, $s) : 0;
        if ($score > $max) { $max = $score; $best = [$s]; }
        elseif ($score === $max && $score > 0) $best[] = $s;
    }
    if (count($best) === 1) return ['sheet' => $best[0], 'whole' => false, 'warning' => ''];
    if (count($clients) === 1) return ['sheet' => $clients[0], 'whole' => false, 'warning' => ''];
    // Extra non-pax sheets (e.g. "MASAI") are not clients: the only "…PAX…" sheet is.
    $pax = [];
    foreach ($clients as $s) { if (stripos($s, 'PAX') !== false) $pax[] = $s; }
    if (count($pax) === 1) return ['sheet' => $pax[0], 'whole' => false, 'warning' => ''];
    return ['sheet' => $recap, 'whole' => true,
            'warning' => 'Group calc: no client sheet named like "' . $customer . '" (' . implode(', ', array_map('trim', $clients))
                       . ') — read RECAP, the whole group.'];
}

/**
 * Folders where a request's Calc may be: its own folder, then — for a GRP member
 * (group_folder set and not the booking itself) — the group folder above it, where the
 * group Calc lives. Same rule as invoice_calc.php / ops_request_dirs().
 * Needs booking_service.php (req_folder_path).
 */
function calc_request_dirs(array $r): array {
    $dir = req_folder_path($r);
    if ($dir === '') return [];
    $dirs = [$dir];
    $gf = trim((string)($r['group_folder'] ?? ''));
    if ($gf !== '' && strcasecmp($gf, trim((string)($r['practice_code'] ?? ''))) !== 0 && dirname($dir) !== $dir) {
        $dirs[] = dirname($dir);
    }
    return $dirs;
}

/**
 * Locate a request's Calc (calc_request_dirs, first folder with a match).
 * @return array{dir:string, pick:array, in_group:bool}
 * @throws InvalidArgumentException (no folder / no Calc / "file" not found)
 */
function calc_locate_request(string $token, array $r, string $file = ''): array {
    require_once __DIR__ . '/folder_link_service.php';   // folder moved outside the Hub: re-linked by its Dropbox id
    if (!empty($r['id'])) $r = folder_heal(db(), $token, $r);
    $dirs = calc_request_dirs($r);
    if (!$dirs) throw new InvalidArgumentException('This request has no Dropbox folder.');
    $err = null;
    foreach ($dirs as $i => $d) {
        try {
            return ['dir' => $d, 'pick' => calc_pick_file(dropbox_list_files($token, $d), $file, $d), 'in_group' => $i > 0];
        } catch (InvalidArgumentException $e) {
            if ($err === null) $err = $e;   // the request folder's message (it is the one to fix)
        }
    }
    // dropbox_list_files() lists a missing folder as empty: say so rather than "No *_Calc.xlsx".
    $m = false;
    try { if (function_exists('dropbox_get_metadata')) $m = dropbox_get_metadata($token, $dirs[0]); } catch (Exception $e) { /* keep the Calc message */ }
    if ($m === null) {
        throw new CalcFolderMissingException('Folder not found in Dropbox: ' . $dirs[0] . ' (moved or renamed — if it was renamed a moment ago,'
            . ' Dropbox may still be syncing it: retry in a minute).', $dirs[0]);
    }
    if (count($dirs) > 1) {
        $msg = $err->getMessage() . ' Not in the group folder ' . $dirs[1] . ' either.';
        throw $err instanceof CalcFileNotFoundException ? new CalcFileNotFoundException($msg) : new InvalidArgumentException($msg);
    }
    throw $err;
}

/** "Lodge A|Lodge B|…": the hotel of each night, to tell a price option from another itinerary. */
function calc_hotel_signature(array $days) {
    $h = array();
    foreach ($days as $d) $h[] = strtolower(preg_replace('/\s+/', ' ', trim((string)($d['hotel_text'] ?? ''))));
    return implode('|', $h);
}

/**
 * Price options of a quote (one pax sheet per group size: 10 / 11 / 12 pax): read every sheet
 * of $priceSheets from the same local Calc and add $data['price_options'] =
 * [{sheet, pax_total, pax, price_to_customer, nights, same_itinerary}] (sorted by pax, the read
 * sheet always included), when at least two sheets are given. A sheet whose nights or hotels
 * differ from the read one is flagged (same_itinerary false + a warning): it is another
 * itinerary, not a price option. Unknown sheet names are skipped with a warning.
 */
function calc_add_price_options($path, array $sheets, array $data, array $priceSheets) {
    if (count($priceSheets) === 1 && trim((string)$priceSheets[0]) === '*') {
        // Default of the Hub page: every pax sheet, unless the Calc is a group calc (RECAP) or
        // has a sheet marked CONF (a confirmed booking: the other sheets are old quotes).
        $priceSheets = array();
        $conf = false;
        foreach ($sheets as $s) { if (stripos($s, 'CONF') !== false) $conf = true; }
        if (!$conf && !sc_has_recap($sheets)) {
            foreach ($sheets as $s) { if (stripos($s, 'PAX') !== false) $priceSheets[] = $s; }
        }
    }
    $want = array(trim((string)$data['sheet']));
    foreach ($priceSheets as $ps) {
        $ps = trim((string)$ps);
        if ($ps === '') continue;
        $hit = null;
        foreach ($sheets as $s) { if (strcasecmp(trim($s), $ps) === 0) $hit = trim($s); }
        if ($hit === null) { $data['warnings'][] = 'Price sheet "' . $ps . '" not found in the Calc — skipped.'; continue; }
        $dup = false;
        foreach ($want as $w) { if (strcasecmp($w, $hit) === 0) $dup = true; }
        if (!$dup) $want[] = $hit;
    }
    if (count($want) < 2) return $data;
    $sig  = calc_hotel_signature($data['days']);
    $opts = array();
    foreach ($want as $s) {
        $d = strcasecmp($s, trim((string)$data['sheet'])) === 0 ? $data : calc_read_file($path, $s);
        $same = (int)$d['nights'] === (int)$data['nights'] && calc_hotel_signature($d['days']) === $sig;
        if (!$same) $data['warnings'][] = 'Sheet "' . $s . '" has other nights or hotels than "' . trim((string)$data['sheet'])
                                         . '" — it looks like another itinerary, not a price option.';
        $p = $d['pax'];
        $opts[] = array('sheet' => $s, 'pax_total' => (int)$p['adults'] + (int)$p['teen'] + (int)$p['child'], 'pax' => $p,
                        'price_to_customer' => $d['price_to_customer'], 'nights' => (int)$d['nights'], 'same_itinerary' => $same);
    }
    usort($opts, function ($a, $b) { return $a['pax_total'] - $b['pax_total']; });
    $data['price_options'] = $opts;
    return $data;
}

/**
 * A Hub request's Calc: locate it in the request's Dropbox folder (GRP member: else
 * the group folder), download it (with its Dropbox rev, to detect later changes) and read it.
 * A group Calc of the group folder read with no $sheet → this client's sheet (calc_group_sheet).
 * 'folder' stays the request's own folder (documents are saved there); 'calc_folder' is
 * where the Calc was found.
 * Needs dropbox_helper.php, booking_service.php (req_folder_path) and
 * calc_service.php (calc_dbx_download) loaded.
 * @throws InvalidArgumentException (not found / not finalised) | RuntimeException (Dropbox)
 */
function calc_read_request(PDO $db, int $requestId, string $file = '', string $sheet = '', array $priceSheets = array()): array {
    $st = $db->prepare('SELECT * FROM requests WHERE id = ?');
    $st->execute([$requestId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new InvalidArgumentException('Request ' . $requestId . ' not found.');

    $token = dropbox_get_access_token();
    require_once __DIR__ . '/folder_link_service.php';
    $r     = folder_heal($db, $token, $r);   // folder moved outside the Hub: re-linked by its Dropbox id
    $own   = req_folder_path($r);
    $loc   = calc_locate_request($token, $r, $file);
    $dir   = $loc['dir'];
    $pick  = $loc['pick'];
    $path  = $dir . '/' . $pick['file'];
    $dl    = calc_dbx_download($token, $path);
    if ($dl === null) throw new RuntimeException('Could not download ' . $path);

    $tmp = tempnam(sys_get_temp_dir(), 'calcrd_');
    file_put_contents($tmp, $dl['bytes']);
    $warnings = $pick['warnings'];
    if ($loc['in_group']) $warnings[] = 'No Calc in the client folder — used the group Calc ' . $path . '.';
    $sheets = array();
    try {
        $sheets = sc_xlsx_sheets($tmp);
        if ($loc['in_group'] && trim($sheet) === '' && sc_has_recap($sheets)) {
            $g = calc_group_sheet($sheets, (string)($r['customer_name'] ?? ''));
            if ($g['whole']) {
                throw new InvalidArgumentException('Group calc ' . $pick['file'] . ': no client sheet named like "' . ($r['customer_name'] ?? '')
                    . '" (' . implode(', ', array_map('trim', calc_group_client_sheets($sheets))) . ') — pass "sheet" (the client\'s sheet, or RECAP for the whole group).');
            }
            $sheet = $g['sheet'];
        }
        $data = calc_read_file($tmp, $sheet);
        if ($priceSheets) $data = calc_add_price_options($tmp, $sheets, $data, $priceSheets);
    } catch (InvalidArgumentException $e) {
        if (!$sheets) throw $e;   // not a readable .xlsx: nothing to choose from
        throw new CalcSheetException($e->getMessage(), array(
            'file' => $pick['file'], 'candidates' => $pick['candidates'], 'sheets' => calc_pickable_sheets($sheets)));
    } finally {
        @unlink($tmp);
    }
    $data['warnings'] = array_merge($warnings, $data['warnings']);
    return array_merge([
        'request_id'  => (int)$r['id'],
        'folder'      => $own,
        'calc_folder' => $dir,
        'file'        => $pick['file'],
        'candidates'  => $pick['candidates'],   // every *_Calc.xlsx of that folder
        'sheets'      => calc_pickable_sheets($sheets),   // to switch sheet (quotes keep several pax sheets)
        'calc_path'   => $path,
        'calc_rev'    => $dl['rev'],
        'request_status' => (string)($r['status'] ?? ''),   // not Booked = a quote: room types not required yet
    ], $data);
}

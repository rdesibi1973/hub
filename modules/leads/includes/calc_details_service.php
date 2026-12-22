<?php
/**
 * calc_details_service.php — fill_calc with only `arrival` / `departure` (22 Dec 2026, Nadia Testa, request 2987): the
 * guests' flights are written in the Calc of a booking and nothing else.
 *
 * The cells are written straight into the sheet XML (ZipArchive + DOM), not through PhpSpreadsheet: every other cell,
 * formula, saved value, style and sheet stays byte for byte as it was, so prices and dates cannot move.
 *
 *   calc_details_only()    is this fill_calc body a details-only one?
 *   calc_details_build()   local file in → local file out, changes[] and checks (no Dropbox, no DB)
 *   calc_xlsx_set_texts()  text cells into one worksheet
 *
 * DomainException = the Calc does not allow it (several pax sheets, title not found…): HTTP 422 in the Agent API.
 * calc_fill() (calc_service.php) does the Dropbox part.
 */
require_once __DIR__ . '/safari_check.php';

/** Field → words of its title in column A; the text goes in the cell below (A51 / A56 on the standard templates). */
const CALC_DETAIL_FIELDS = ['arrival' => ['ARRIVAL', 'DETAIL'], 'departure' => ['DEPARTURE', 'DETAIL']];

/** True when the body has arrival and / or departure and no other Calc field (pax_sheet only chooses the sheet). */
function calc_details_only(array $in): bool {
    $has = false;
    foreach ($in as $k => $v) {
        if (isset(CALC_DETAIL_FIELDS[$k])) { $has = true; continue; }
        if (!in_array($k, ['request_id', 'file', 'confirm', 'pax_sheet', 'action'], true)) return false;
    }
    return $has;
}

/** The sheet to write: pax_sheet, else the only visible pax sheet. Never a guess. */
function calc_details_sheet(string $path, string $want): string {
    $names = sc_xlsx_sheets($path);
    $list = implode(', ', array_map('trim', $names));
    if ($want !== '') {
        foreach ($names as $n) if (strcasecmp(trim($n), $want) === 0) return $n;
        throw new DomainException('Sheet "' . $want . '" not in the Calc. Sheets: ' . $list . '.');
    }
    if (sc_has_recap($names)) throw new DomainException('Group calc (RECAP): give pax_sheet. Sheets: ' . $list . '.');
    $pax = array_values(array_filter($names, fn($n) => stripos($n, 'PAX') !== false));
    if (count($pax) === 1) return $pax[0];
    throw new DomainException(($pax ? count($pax) . ' pax sheets' : 'No pax sheet') . ' in the Calc: give pax_sheet. Sheets: ' . $list . '.');
}

/** Row of the title in column A holding all the words, below the Totals row; 0 = not found. */
function calc_details_title_row(array $cells, array $words): int {
    $from = 1;
    for ($r = 17; $r <= 60; $r++) if (stripos(sc_cell($cells, 'A', $r), 'total') === 0) { $from = $r + 1; break; }
    for ($r = $from; $r <= $from + 60; $r++) {
        $t = strtoupper(sc_cell($cells, 'A', $r));
        if ($t === '') continue;
        foreach ($words as $w) if (strpos($t, $w) === false) continue 2;
        return $r;
    }
    return 0;
}

/**
 * Write the details of $in (arrival / departure) from $src into $dst. $ruleCtx: extra context of sc_calc_rule_checks().
 * -> ['sheet', 'changes' => [{field, cell, from, to}], 'verify' => calc_details_verify(), 'warnings' => [rule errors already in the Calc]]
 */
function calc_details_build(string $src, string $dst, array $in, array $ruleCtx = []): array {
    $sheet = calc_details_sheet($src, trim((string)($in['pax_sheet'] ?? '')));
    $full = sc_xlsx_sheet($src, $sheet);
    $want = []; $changes = [];
    foreach (CALC_DETAIL_FIELDS as $field => $words) {
        if (!array_key_exists($field, $in)) continue;
        $text = is_scalar($in[$field]) ? trim(str_replace(["\r\n", "\r"], "\n", (string)$in[$field])) : '';
        if ($text === '') throw new InvalidArgumentException($field . ' is empty: leave it out to keep the text in the Calc.');
        $row = calc_details_title_row($full['v'], $words);
        if (!$row) throw new DomainException('Title "' . implode(' … ', $words) . 'S" not found in column A of sheet ' . trim($sheet) . ': ' . $field . ' not written.');
        $ref = 'A' . ($row + 1);
        if (isset($full['f'][$ref])) throw new DomainException($ref . ' holds a formula (' . $full['f'][$ref] . '): ' . $field . ' not written.');
        $want[$ref] = $text;
        $from = sc_cell($full['v'], 'A', $row + 1);
        if (str_replace(["\r\n", "\r"], "\n", $from) !== $text) $changes[] = ['field' => $field, 'cell' => $ref, 'from' => $from === '' ? null : $from, 'to' => $text];
    }
    if (!copy($src, $dst)) throw new RuntimeException('Cannot write the temporary Calc.');
    if ($changes) calc_xlsx_set_texts($dst, $sheet, array_column($changes, 'to', 'cell'));

    // Rule errors were there before this call: told, never a reason to refuse the flights.
    $warnings = [];
    foreach (sc_calc_rule_checks($dst, $ruleCtx + ['sheet' => $sheet]) as $c) if ($c['level'] === 'error') $warnings[] = 'Already in the Calc: ' . $c['msg'];
    return ['sheet' => $sheet, 'changes' => $changes, 'verify' => calc_details_verify($src, $dst, $sheet, $want), 'warnings' => $warnings];
}

/** $after against $before: the wanted cells hold the wanted text, every other cell and formula of the sheet is the same. */
function calc_details_verify(string $before, string $after, string $sheet, array $want): array {
    $b = sc_xlsx_sheet($before, $sheet); $a = sc_xlsx_sheet($after, $sheet);
    $checks = [];
    foreach ($want as $ref => $text) {
        $ok = str_replace(["\r\n", "\r"], "\n", $a['v'][$ref] ?? '') === $text;
        $checks[] = ['level' => $ok ? 'ok' : 'error', 'msg' => $ref . ($ok ? ' holds the new text.' : ' does not hold the text asked.')];
        unset($a['v'][$ref], $b['v'][$ref]);
    }
    $diff = [];
    foreach (['v', 'f'] as $k) foreach (array_keys($a[$k] + $b[$k]) as $ref) if (($a[$k][$ref] ?? null) !== ($b[$k][$ref] ?? null)) $diff[$ref] = true;
    $checks[] = $diff ? ['level' => 'error', 'msg' => 'Other cells changed: ' . implode(', ', array_slice(array_keys($diff), 0, 10)) . '.']
                      : ['level' => 'ok', 'msg' => 'Every other cell and formula of the sheet unchanged (prices, costs, dates).'];
    $trip = sc_trip_dates($a['v'], $a['f']);
    $num = fn($ref) => isset($a['v'][$ref]) && is_numeric($a['v'][$ref]) ? round((float)$a['v'][$ref], 2) : null;
    return ['passed' => !in_array('error', array_column($checks, 'level'), true), 'checks' => $checks, 'start' => $trip['start'], 'end' => $trip['end'],
            'price_to_customer' => $num('F9'), 'total_price' => $num('F10'), 'total_costs' => $num('B7')];
}

/** Path of a worksheet inside the xlsx ("xl/worksheets/sheet2.xml"). */
function calc_xlsx_sheet_part(ZipArchive $zip, string $sheet): string {
    $wb = new DOMDocument(); $rels = new DOMDocument();
    if (!@$wb->loadXML((string)$zip->getFromName('xl/workbook.xml')) || !@$rels->loadXML((string)$zip->getFromName('xl/_rels/workbook.xml.rels'))) {
        throw new RuntimeException('Cannot read the Calc workbook.');
    }
    foreach ($wb->getElementsByTagName('sheet') as $s) {
        if ($s->getAttribute('name') !== $sheet) continue;
        $rid = $s->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
        foreach ($rels->getElementsByTagName('Relationship') as $rel) {
            if ($rel->getAttribute('Id') !== $rid) continue;
            $t = $rel->getAttribute('Target');
            return $t[0] === '/' ? ltrim($t, '/') : 'xl/' . $t;
        }
    }
    throw new RuntimeException('Sheet "' . $sheet . '" not found in the Calc.');
}

/** Write text cells (ref => text) into one worksheet of an .xlsx, in place, keeping each cell's style. */
function calc_xlsx_set_texts(string $path, string $sheet, array $texts): void {
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new RuntimeException('Cannot open the Calc.');
    try {
        $part = calc_xlsx_sheet_part($zip, $sheet);
        $dom = new DOMDocument();
        if (!@$dom->loadXML((string)$zip->getFromName($part))) throw new RuntimeException('Cannot read the Calc sheet.');
        $ns = $dom->documentElement->namespaceURI;
        $data = $dom->getElementsByTagNameNS($ns, 'sheetData')->item(0);
        if (!$data) throw new RuntimeException('Cannot read the Calc sheet.');
        $colNo = function (string $ref): int { $n = 0; foreach (str_split(sc_ref_split($ref)[0]) as $ch) $n = $n * 26 + ord($ch) - 64; return $n; };
        foreach ($texts as $ref => $text) {
            $r = sc_ref_split($ref)[1];
            $row = null; $next = null;
            foreach ($data->childNodes as $n) {
                if ($n->nodeType !== XML_ELEMENT_NODE) continue;
                $at = (int)$n->getAttribute('r');
                if ($at === $r) { $row = $n; break; }
                if ($at > $r) { $next = $n; break; }
            }
            if (!$row) {
                $row = $dom->createElementNS($ns, 'row');
                $row->setAttribute('r', (string)$r);
                $data->insertBefore($row, $next);
            }
            $cell = null; $next = null;
            foreach ($row->childNodes as $n) {
                if ($n->nodeType !== XML_ELEMENT_NODE || $n->localName !== 'c') continue;
                if (strtoupper($n->getAttribute('r')) === $ref) { $cell = $n; break; }
                if ($colNo($n->getAttribute('r')) > $colNo($ref)) { $next = $n; break; }
            }
            if (!$cell) {
                $cell = $dom->createElementNS($ns, 'c');
                $cell->setAttribute('r', $ref);
                $row->insertBefore($cell, $next);
            }
            while ($cell->firstChild) $cell->removeChild($cell->firstChild);
            $cell->setAttribute('t', 'inlineStr');
            $is = $cell->appendChild($dom->createElementNS($ns, 'is'));
            $t = $is->appendChild($dom->createElementNS($ns, 't'));
            $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
            $t->appendChild($dom->createTextNode($text));
        }
        if (!$zip->addFromString($part, $dom->saveXML())) throw new RuntimeException('Cannot write the Calc sheet.');
    } catch (Throwable $e) {
        $zip->unchangeAll(); $zip->close();
        throw $e;
    }
    if (!$zip->close()) throw new RuntimeException('Cannot save the Calc.');
}

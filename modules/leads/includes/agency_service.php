<?php
/**
 * agency_service.php — creating and editing an agency (agencies table).
 *
 * agency_create(): agencies.php (Add), ajax_create_agency.php (➕ Add Agency on request_add /
 * staging), api_create_agency.php (Java BackOffice) and the Agent API (create_agency).
 * agency_update(): agencies.php (Edit) and the Agent API (update_agency).
 * agency_contacts() / agency_contact_save() / agency_contact_delete(): agencies.php (contacts) and the
 * Agent API (list_agencies, save_agency_contact, delete_agency_contact).
 */

/** Agency types (radio on the Agencies page) => short_name suffix. */
function agency_types(): array {
    return ['savannah' => '', 'promoservice' => '-PS', 'lamprati' => '-LAM', 'elena' => '-ELE'];
}

/** $short with the suffix of $type: any network suffix (-PS / -LAM / -ELE) already there is replaced, never doubled. */
function agency_with_suffix(string $short, string $type): string {
    $types = agency_types();
    $all   = implode('|', array_map('preg_quote', array_filter($types)));
    return preg_replace('/(?:' . $all . ')$/', '', $short) . ($types[$type] ?? '');
}

/**
 * agencies.type is an ENUM on the server: add the types of agency_types() it lacks ('elena', 4 Dec 2026; migration 093).
 * Once per PHP request, called by comm_schema(). false = a type is still missing (the ALTER failed).
 */
function agency_type_schema(PDO $db): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    $col = (string)$db->query("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                               AND TABLE_NAME = 'agencies' AND COLUMN_NAME = 'type'")->fetchColumn();
    if (stripos($col, 'enum(') !== 0) return $ok = true;
    $add = '';
    foreach (array_keys(agency_types()) as $t) if (strpos($col, "'" . $t . "'") === false) $add .= ",'" . $t . "'";
    if ($add === '') return $ok = true;
    try {
        $db->exec('ALTER TABLE agencies MODIFY COLUMN type ' . substr($col, 0, -1) . $add . ") NOT NULL DEFAULT 'savannah'");
        return $ok = true;
    } catch (PDOException $e) {
        error_log('agency_type_schema: ' . $e->getMessage());
        return $ok = false;
    }
}

/**
 * Short name used in folder tags: given, or CamelCase of the name ("eko spostamenti" →
 * "EkoSpostamenti"); any -PS / -LAM / -ELE is stripped and the type's suffix applied.
 * A word in capitals is kept when the rest of the name is not ("ILV Travel" → "ILVTravel", "MRH GROUP" → "MrhGroup").
 */
function agency_short_name(string $nome, string $short, string $type): string {
    $short = trim($short);
    if ($short === '') {
        $mixed = $nome !== strtoupper($nome);
        foreach (preg_split('/[\s-]+/', trim($nome), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            $short .= $mixed && $w === strtoupper($w) ? $w : ucfirst(strtolower($w));
        }
    }
    return agency_with_suffix($short, $type);
}

/** Name / short name reduced to lower-case letters and digits, for duplicate checks. */
function agency_key(string $s): string {
    return preg_replace('/[^a-z0-9]/', '', strtolower($s));
}

/**
 * Existing agencies whose name or short name matches $nome or $short (ignoring case,
 * spaces and punctuation: "Eko Spostamenti" = "EkoSpostamenti"). Rows: id, nome, short_name, type.
 */
function agency_duplicates(PDO $db, string $nome, string $short): array {
    $keys = array_filter([agency_key($nome), agency_key($short)], 'strlen');
    if (!$keys) return [];
    $out = [];
    foreach ($db->query('SELECT id, nome, short_name, type FROM agencies')->fetchAll(PDO::FETCH_ASSOC) as $a) {
        if (in_array(agency_key((string)$a['nome']), $keys, true) || in_array(agency_key((string)$a['short_name']), $keys, true)) {
            $out[] = ['id' => (int)$a['id'], 'nome' => $a['nome'], 'short_name' => $a['short_name'], 'type' => $a['type']];
        }
    }
    return $out;
}

/**
 * Agency named by a folder tag "Short-Agent" / "Short-PS-Agent" / "Short-ELE-Agent" (first token = short name or name,
 * ignoring case and hyphens). The short name may be stored with or without its network suffix; the one equal to the
 * tag wins. Row id, nome, address, or null. Used by invoices/invoice_add.php (Bill To).
 */
function agency_by_folder_tag(PDO $db, string $tag): ?array {
    $parts = array_map('trim', explode('-', $tag));
    $token = strtolower($parts[0]);
    if ($token === '' || in_array($token, ['drct', 'sb'], true)) return null;
    $sfx = [];
    foreach (array_filter(agency_types()) as $s) $sfx[] = strtolower(ltrim($s, '-'));
    $net  = strtolower($parts[1] ?? '');
    $want = $token . (in_array($net, $sfx, true) ? $net : '');
    $keys = [$token];
    foreach ($sfx as $s) $keys[] = $token . $s;
    $st = $db->prepare("SELECT id, nome, COALESCE(address,'') AS address FROM agencies
                        WHERE REPLACE(LOWER(short_name),'-','') IN (" . implode(',', array_fill(0, count($keys), '?')) . ")
                           OR REPLACE(LOWER(nome),'-','') = ?
                        ORDER BY CASE WHEN REPLACE(LOWER(short_name),'-','') = ? THEN 0
                                      WHEN REPLACE(LOWER(short_name),'-','') = ? OR REPLACE(LOWER(nome),'-','') = ? THEN 1 ELSE 2 END, id
                        LIMIT 1");
    $st->execute(array_merge($keys, [$token, $want, $token, $token]));
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $to = agency_merged_target($db, (int)$row['id']);
    if ($to === (int)$row['id']) return $row;
    $st = $db->prepare("SELECT id, nome, COALESCE(address,'') AS address FROM agencies WHERE id = ?");
    $st->execute([$to]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: $row;
}

/**
 * agencies.merged_into (6 Dec 2026): set by agency_merge() on the deactivated agency, so a folder tag / short name of the
 * old agency (BTG → Bridge the Gap) still leads to the one it was merged into. Lazy column, once per PHP request.
 */
function agency_merge_schema(PDO $db): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $n = (int)$db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                              AND TABLE_NAME = 'agencies' AND COLUMN_NAME = 'merged_into'")->fetchColumn();
        if (!$n) $db->exec('ALTER TABLE agencies ADD COLUMN merged_into INT NULL DEFAULT NULL');
        return $ok = true;
    } catch (PDOException $e) {
        error_log('agency_merge_schema: ' . $e->getMessage());
        return $ok = false;
    }
}

/** The agency $id now stands for: itself, or the agency it was merged into (followed through a chain of merges). */
function agency_merged_target(PDO $db, int $id): int {
    if ($id <= 0 || !agency_merge_schema($db)) return $id;
    $st = $db->prepare('SELECT merged_into FROM agencies WHERE id = ?');
    $seen = [$id => true];
    for ($i = 0; $i < 10; $i++) {
        $st->execute([$id]);
        $next = (int)$st->fetchColumn();
        if ($next <= 0 || isset($seen[$next])) break;
        $seen[$next] = true;
        $id = $next;
    }
    return $id;
}

/**
 * Check (and, unless $dryRun, insert) a new agency.
 * $f: nome*, short_name, type (savannah|promoservice|lamprati|elena; other → savannah), address, email.
 * Returns ok, error, error_code (name|email|short_name|duplicate|db), agency {id?, nome, short_name, type, address, email},
 * duplicates[] (on error_code duplicate).
 */
function agency_create(PDO $db, array $f, bool $dryRun = false): array {
    $nome    = trim((string)($f['nome'] ?? ''));
    $type    = trim((string)($f['type'] ?? 'savannah'));
    if (!array_key_exists($type, agency_types())) $type = 'savannah';
    $address = trim((string)($f['address'] ?? ''));
    $email   = trim((string)($f['email'] ?? ''));
    $res = ['ok' => false, 'error' => null, 'error_code' => null, 'duplicates' => []];
    if ($nome === '') {
        return array_merge($res, ['error' => 'Agency name is required.', 'error_code' => 'name']);
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return array_merge($res, ['error' => 'Invalid email "' . $email . '".', 'error_code' => 'email']);
    }
    $short = agency_short_name($nome, (string)($f['short_name'] ?? ''), $type);
    // The short name goes into folder tags "(Short-Agent)": no spaces, brackets or path characters.
    if (preg_match('#[\s()\[\]/\\\\:*?"<>|]#', $short)) {
        return array_merge($res, ['error' => 'Invalid short name "' . $short . '" (no spaces, brackets or / \ : * ? " < > |).',
                                  'error_code' => 'short_name']);
    }
    $res['agency'] = ['nome' => $nome, 'short_name' => $short, 'type' => $type,
                      'address' => $address !== '' ? $address : null, 'email' => $email !== '' ? $email : null];
    $dup = agency_duplicates($db, $nome, $short);
    if ($dup) {
        return array_merge($res, ['error' => 'Agency "' . $dup[0]['nome'] . '" already exists.', 'error_code' => 'duplicate', 'duplicates' => $dup]);
    }
    if ($dryRun) return array_merge($res, ['ok' => true]);
    if ($type !== 'savannah' && !agency_type_schema($db)) {
        return array_merge($res, ['error' => 'Database error: the agency type "' . $type . '" is not available.', 'error_code' => 'db']);
    }
    try {
        $db->prepare('INSERT INTO agencies (nome, short_name, type, attiva, address, email) VALUES (?, ?, ?, 1, ?, ?)')
           ->execute([$nome, $short, $type, $res['agency']['address'], $res['agency']['email']]);
    } catch (PDOException $e) {
        error_log('agency_create: ' . $e->getMessage());
        return array_merge($res, ['error' => 'Database error while adding the agency.', 'error_code' => 'db']);
    }
    $res['agency'] = ['id' => (int)$db->lastInsertId()] + $res['agency'];
    $res['ok'] = true;
    return $res;
}

/**
 * Check (and, unless $dryRun, save) changes to agency $id. Only the keys present in $f change:
 * nome, short_name ("" → CamelCase of the name), type (re-applies the -PS / -LAM / -ELE suffix), attiva (0|1),
 * address, email ("" / null clears address and email).
 * Returns ok, error, error_code (not_found|name|type|email|short_name|duplicate|db), agency (after),
 * changes {field: {from, to}}, duplicates[] (on error_code duplicate).
 */
function agency_update(PDO $db, int $id, array $f, bool $dryRun = false): array {
    $res = ['ok' => false, 'error' => null, 'error_code' => null, 'changes' => [], 'duplicates' => []];
    // Price level (rack | sto | stospec | custom + custom_markup): price_level_service.php, saved on its own.
    if (array_key_exists('price_level', $f)) {
        require_once __DIR__ . '/price_level_service.php';
        price_level_schema($db);
        try { list($lvl, $mk) = price_level_check($f['price_level'], $f['custom_markup'] ?? null); }
        catch (InvalidArgumentException $e) { return array_merge($res, ['error' => $e->getMessage(), 'error_code' => 'price_level']); }
        $cur = price_level_of_agency($db, $id);
        $lvlChange = $cur['level'] !== $lvl || (string)$cur['markup'] !== (string)$mk;
        unset($f['price_level'], $f['custom_markup']);
        $sub = $f ? agency_update($db, $id, $f, $dryRun) : null;
        if ($sub && !$sub['ok']) return $sub;
        if ($sub === null) {
            $st = $db->prepare('SELECT id, nome, short_name, type, attiva, address, email FROM agencies WHERE id = ?'); $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) return array_merge($res, ['error' => 'Agency ' . $id . ' not found.', 'error_code' => 'not_found']);
            $res['agency'] = ['id' => $id, 'nome' => $row['nome'], 'short_name' => $row['short_name'], 'type' => $row['type'],
                              'attiva' => (int)$row['attiva'], 'address' => $row['address'], 'email' => $row['email']];
        }
        $res = $sub ?: array_merge($res, ['ok' => true]);
        if ($lvlChange) $res['changes']['price_level'] = ['from' => $cur['label'], 'to' => price_level_label($lvl, $mk)];
        $res['price_level'] = ['level' => $lvl, 'markup' => $mk, 'label' => price_level_label($lvl, $mk)];
        if (!$dryRun && $lvlChange) {
            try { $db->prepare('UPDATE agencies SET price_level = ?, custom_markup = ? WHERE id = ?')->execute([$lvl, $mk, $id]); }
            catch (PDOException $e) { error_log('agency_update price_level: ' . $e->getMessage()); return array_merge($res, ['ok' => false, 'error' => 'Database error while saving the price level.', 'error_code' => 'db']); }
        }
        return $res;
    }
    $st = $db->prepare('SELECT id, nome, short_name, type, attiva, address, email FROM agencies WHERE id = ?');
    $st->execute([$id]);
    $cur = $st->fetch(PDO::FETCH_ASSOC);
    if (!$cur) return array_merge($res, ['error' => 'Agency ' . $id . ' not found.', 'error_code' => 'not_found']);

    $new = $cur;
    if (array_key_exists('nome', $f)) $new['nome'] = trim((string)$f['nome']);
    if ($new['nome'] === '') return array_merge($res, ['error' => 'Agency name is required.', 'error_code' => 'name']);
    if (array_key_exists('type', $f)) {
        $new['type'] = trim((string)$f['type']);
        if (!array_key_exists($new['type'], agency_types())) {
            return array_merge($res, ['error' => 'type must be one of: ' . implode(', ', array_keys(agency_types())) . '.', 'error_code' => 'type']);
        }
    }
    if (array_key_exists('attiva', $f)) $new['attiva'] = $f['attiva'] ? 1 : 0;
    foreach (['address', 'email'] as $k) {
        if (array_key_exists($k, $f)) $new[$k] = trim((string)$f[$k]) !== '' ? trim((string)$f[$k]) : null;
    }
    if ($new['email'] !== null && $new['email'] !== $cur['email'] && !filter_var($new['email'], FILTER_VALIDATE_EMAIL)) {
        return array_merge($res, ['error' => 'Invalid email "' . $new['email'] . '".', 'error_code' => 'email']);
    }
    if (array_key_exists('short_name', $f) || $new['type'] !== $cur['type']) {
        $short = array_key_exists('short_name', $f) ? (string)$f['short_name'] : (string)$cur['short_name'];
        $new['short_name'] = agency_short_name($new['nome'], $short, $new['type']);
        if (preg_match('#[\s()\[\]/\\\\:*?"<>|]#', $new['short_name'])) {
            return array_merge($res, ['error' => 'Invalid short name "' . $new['short_name'] . '" (no spaces, brackets or / \ : * ? " < > |).',
                                      'error_code' => 'short_name']);
        }
    }

    foreach (['nome', 'short_name', 'type', 'attiva', 'address', 'email'] as $k) {
        if ((string)$new[$k] !== (string)$cur[$k]) $res['changes'][$k] = ['from' => $cur[$k], 'to' => $new[$k]];
    }
    $res['agency'] = ['id' => $id, 'nome' => $new['nome'], 'short_name' => $new['short_name'], 'type' => $new['type'],
                      'attiva' => (int)$new['attiva'], 'address' => $new['address'], 'email' => $new['email']];
    if (isset($res['changes']['nome']) || isset($res['changes']['short_name'])) {
        $dup = array_values(array_filter(agency_duplicates($db, $new['nome'], (string)$new['short_name']),
                                         function ($d) use ($id) { return $d['id'] !== $id; }));
        if ($dup) {
            return array_merge($res, ['error' => 'Agency "' . $dup[0]['nome'] . '" already exists.', 'error_code' => 'duplicate', 'duplicates' => $dup]);
        }
    }
    if ($dryRun || !$res['changes']) return array_merge($res, ['ok' => true]);
    if (isset($res['changes']['type']) && !agency_type_schema($db)) {
        return array_merge($res, ['error' => 'Database error: the agency type "' . $new['type'] . '" is not available.', 'error_code' => 'db']);
    }
    try {
        $db->prepare('UPDATE agencies SET nome=?, short_name=?, type=?, attiva=?, address=?, email=? WHERE id=?')
           ->execute([$new['nome'], $new['short_name'], $new['type'], $new['attiva'], $new['address'], $new['email'], $id]);
        // Reactivated by hand: no longer stands for the agency it was merged into.
        if (isset($res['changes']['attiva']) && $new['attiva'] && agency_merge_schema($db)) {
            $db->prepare('UPDATE agencies SET merged_into = NULL WHERE id = ?')->execute([$id]);
        }
    } catch (PDOException $e) {
        error_log('agency_update: ' . $e->getMessage());
        return array_merge($res, ['error' => 'Database error while saving the agency.', 'error_code' => 'db']);
    }
    $res['ok'] = true;
    return $res;
}

/**
 * Merge duplicate agency $fromId into $intoId (27 Nov 2026, Mister Holiday #149 → MRH GROUP SRL #222): its requests,
 * contacts and referrer-log rows move to $intoId, an empty email / address of $intoId is filled from $fromId, and $fromId is
 * deactivated (never deleted) with merged_into = $intoId, so its folder tag still finds $intoId (agency_by_folder_tag()).
 * Frozen commission splits and folder names are not touched (`warnings`).
 * Returns ok, error, error_code (same|not_found|db), from, into {id, nome, short_name, type}, requests [{id, customer_name,
 * status}], contacts [{id, name, email}], fill {field: value}, warnings[].
 */
function agency_merge(PDO $db, int $fromId, int $intoId, bool $dryRun = true): array {
    $res = ['ok' => false, 'error' => null, 'error_code' => null, 'requests' => [], 'contacts' => [], 'fill' => [], 'warnings' => []];
    if ($fromId <= 0 || $intoId <= 0 || $fromId === $intoId) {
        return array_merge($res, ['error' => 'Give two different agencies (from_agency_id, into_agency_id).', 'error_code' => 'same']);
    }
    $st = $db->prepare('SELECT id, nome, short_name, type, attiva, address, email FROM agencies WHERE id = ?');
    $ag = [];
    foreach (['from' => $fromId, 'into' => $intoId] as $k => $id) {
        $st->execute([$id]);
        $ag[$k] = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ag[$k]) return array_merge($res, ['error' => 'Agency ' . $id . ' not found.', 'error_code' => 'not_found']);
        $res[$k] = ['id' => (int)$ag[$k]['id'], 'nome' => $ag[$k]['nome'], 'short_name' => $ag[$k]['short_name'],
                    'type' => $ag[$k]['type'], 'active' => (bool)$ag[$k]['attiva']];
    }
    $st = $db->prepare('SELECT id, customer_name, status FROM requests WHERE agency_id = ? ORDER BY id');
    $st->execute([$fromId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $res['requests'][] = ['id' => (int)$r['id'], 'customer_name' => $r['customer_name'], 'status' => $r['status']];
    $st = $db->prepare('SELECT id, name, email FROM agency_contacts WHERE agency_id = ? ORDER BY id');
    $st->execute([$fromId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) $res['contacts'][] = ['id' => (int)$c['id'], 'name' => $c['name'], 'email' => $c['email']];
    foreach (['email', 'address'] as $k) {
        if (trim((string)$ag['into'][$k]) === '' && trim((string)$ag['from'][$k]) !== '') $res['fill'][$k] = $ag['from'][$k];
    }
    if ($ag['from']['type'] !== $ag['into']['type']) {
        $res['warnings'][] = 'Types differ (' . $ag['from']['type'] . ' → ' . $ag['into']['type'] . '): confirmed bookings keep their frozen commission split — check them with set_commission_split.';
    }
    if ($res['requests'] && $ag['from']['short_name'] !== $ag['into']['short_name']) {
        $res['warnings'][] = 'Folders are not renamed: old folders keep the (' . $ag['from']['short_name'] . '-Agent) tag.';
    }
    if ($dryRun) return array_merge($res, ['ok' => true]);

    $mergedCol = agency_merge_schema($db);   // before the transaction: ALTER commits implicitly
    try {
        $db->beginTransaction();
        $db->prepare('UPDATE requests SET agency_id = ? WHERE agency_id = ?')->execute([$intoId, $fromId]);
        $db->prepare('UPDATE agency_contacts SET agency_id = ?, is_primary = 0 WHERE agency_id = ?')->execute([$intoId, $fromId]);
        try { $db->prepare('UPDATE agency_contact_referrer_log SET agency_id = ? WHERE agency_id = ?')->execute([$intoId, $fromId]); }
        catch (PDOException $ig) { /* table not created yet (commission_service.php comm_schema) */ }
        foreach ($res['fill'] as $k => $v) $db->prepare("UPDATE agencies SET $k = ? WHERE id = ?")->execute([$v, $intoId]);
        $db->prepare('UPDATE agencies SET attiva = 0 WHERE id = ?')->execute([$fromId]);
        if ($mergedCol) {
            // The old agency's tag now leads to $intoId; agencies merged earlier into $fromId follow along.
            $db->prepare('UPDATE agencies SET merged_into = ? WHERE id = ? OR merged_into = ?')->execute([$intoId, $fromId, $fromId]);
            $db->prepare('UPDATE agencies SET merged_into = NULL WHERE id = ?')->execute([$intoId]);
        }
        $db->commit();
    } catch (PDOException $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('agency_merge: ' . $e->getMessage());
        return array_merge($res, ['error' => 'Database error while merging the agencies.', 'error_code' => 'db']);
    }
    if ($res['requests'] && function_exists('timeline_log')) {
        foreach ($res['requests'] as $r) {
            try { timeline_log($r['id'], 'status_change', 'Agency merged: ' . $ag['from']['nome'] . ' → ' . $ag['into']['nome']); }
            catch (Throwable $ig) {}
        }
    }
    $res['ok'] = true;
    return $res;
}

// ── Contacts (agency_contacts) ───────────────────────────────────────────────

/** Contacts of the given agencies, primary first: [agency_id => [rows]] (+ commercial referrer columns, commission_service.php). */
function agency_contacts(PDO $db, array $agencyIds): array {
    $agencyIds = array_values(array_unique(array_map('intval', $agencyIds)));
    if (!$agencyIds) return [];
    require_once __DIR__ . '/commission_service.php';
    comm_schema($db);
    $in = implode(',', array_fill(0, count($agencyIds), '?'));
    $st = $db->prepare("SELECT id, agency_id, name, role, email, phone, is_primary, notes, referrer_split_json, referrer_from, referrer_note FROM agency_contacts
                        WHERE agency_id IN ($in) ORDER BY is_primary DESC, name ASC");
    $st->execute($agencyIds);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) $out[(int)$c['agency_id']][] = $c;
    return $out;
}

/**
 * Check (and, unless $dryRun, save) a contact of agency $agencyId. $contactId 0 = new contact.
 * $f (only the keys present change on an edit): name*, role, email, phone, notes ("" / null clears),
 * is_primary (0|1; a primary contact makes the agency's other contacts non-primary).
 * A new contact with the same email, or the same name (ignoring case and punctuation), as an existing
 * contact of the agency → error_code duplicate.
 * Returns ok, error, error_code (not_found|name|email|duplicate|db), contact (after), changes {field: {from, to}},
 * duplicates[].
 */
function agency_contact_save(PDO $db, int $agencyId, int $contactId, array $f, bool $dryRun = false): array {
    $res = ['ok' => false, 'error' => null, 'error_code' => null, 'changes' => [], 'duplicates' => []];
    $st = $db->prepare('SELECT id FROM agencies WHERE id = ?');
    $st->execute([$agencyId]);
    if (!$st->fetchColumn()) return array_merge($res, ['error' => 'Agency ' . $agencyId . ' not found.', 'error_code' => 'not_found']);
    $fields = ['name', 'role', 'email', 'phone', 'is_primary', 'notes'];
    if ($contactId) {
        $st = $db->prepare('SELECT id, agency_id, name, role, email, phone, is_primary, notes FROM agency_contacts WHERE id = ? AND agency_id = ?');
        $st->execute([$contactId, $agencyId]);
        $cur = $st->fetch(PDO::FETCH_ASSOC);
        if (!$cur) return array_merge($res, ['error' => 'Contact ' . $contactId . ' not found for agency ' . $agencyId . '.', 'error_code' => 'not_found']);
    } else {
        $cur = ['id' => null, 'agency_id' => $agencyId, 'name' => '', 'role' => null, 'email' => null, 'phone' => null, 'is_primary' => 0, 'notes' => null];
    }
    $new = $cur;
    foreach ($fields as $k) {
        if (!array_key_exists($k, $f)) continue;
        if ($k === 'is_primary') { $new[$k] = $f[$k] ? 1 : 0; continue; }
        $v = trim((string)$f[$k]);
        $new[$k] = ($v === '' && $k !== 'name') ? null : $v;
    }
    if ($new['name'] === '') return array_merge($res, ['error' => 'Contact name is required.', 'error_code' => 'name']);
    if ($new['email'] !== null && $new['email'] !== $cur['email'] && !filter_var($new['email'], FILTER_VALIDATE_EMAIL)) {
        return array_merge($res, ['error' => 'Invalid email "' . $new['email'] . '".', 'error_code' => 'email']);
    }
    foreach ($fields as $k) {
        if ((string)$new[$k] !== (string)$cur[$k]) $res['changes'][$k] = ['from' => $contactId ? $cur[$k] : null, 'to' => $new[$k]];
    }
    $res['contact'] = $new;
    if (!$contactId) {
        foreach (agency_contacts($db, [$agencyId])[$agencyId] ?? [] as $c) {
            if (($new['email'] !== null && strcasecmp((string)$c['email'], $new['email']) === 0)
                || agency_key((string)$c['name']) === agency_key($new['name'])) {
                $res['duplicates'][] = $c;
            }
        }
        if ($res['duplicates']) {
            return array_merge($res, ['error' => 'Contact "' . $res['duplicates'][0]['name'] . '" already exists for this agency.', 'error_code' => 'duplicate']);
        }
    }
    if ($dryRun || ($contactId && !$res['changes'])) return array_merge($res, ['ok' => true]);
    try {
        if ($new['is_primary']) {
            $db->prepare('UPDATE agency_contacts SET is_primary=0 WHERE agency_id=?')->execute([$agencyId]);
        }
        if ($contactId) {
            $db->prepare('UPDATE agency_contacts SET name=?, role=?, email=?, phone=?, is_primary=?, notes=? WHERE id=? AND agency_id=?')
               ->execute([$new['name'], $new['role'], $new['email'], $new['phone'], $new['is_primary'], $new['notes'], $contactId, $agencyId]);
        } else {
            $db->prepare('INSERT INTO agency_contacts (agency_id, name, role, email, phone, is_primary, notes) VALUES (?, ?, ?, ?, ?, ?, ?)')
               ->execute([$agencyId, $new['name'], $new['role'], $new['email'], $new['phone'], $new['is_primary'], $new['notes']]);
            $res['contact']['id'] = (int)$db->lastInsertId();
        }
    } catch (PDOException $e) {
        error_log('agency_contact_save: ' . $e->getMessage());
        return array_merge($res, ['error' => 'Database error while saving the contact.', 'error_code' => 'db']);
    }
    $res['ok'] = true;
    return $res;
}

/** Check (and, unless $dryRun, delete) contact $contactId. Returns ok, error, error_code (not_found|db), contact. */
function agency_contact_delete(PDO $db, int $contactId, bool $dryRun = false): array {
    $st = $db->prepare('SELECT id, agency_id, name, role, email, phone, is_primary, notes FROM agency_contacts WHERE id = ?');
    $st->execute([$contactId]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) return ['ok' => false, 'error' => 'Contact ' . $contactId . ' not found.', 'error_code' => 'not_found'];
    if (!$dryRun) {
        try {
            $db->prepare('DELETE FROM agency_contacts WHERE id = ?')->execute([$contactId]);
        } catch (PDOException $e) {
            error_log('agency_contact_delete: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Database error while deleting the contact.', 'error_code' => 'db', 'contact' => $c];
        }
    }
    return ['ok' => true, 'error' => null, 'error_code' => null, 'contact' => $c];
}

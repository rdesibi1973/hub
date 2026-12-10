<?php
/**
 * commission_ledger_service.php — the commissions ledger: what is due, approved, paid and carried over for the
 * sellers (Anderson, Nuru, Agustin, Asia, Daniela, Alessandra, Alessia) and the networks (Promoservice, Lamprati,
 * Elena; commercial_referrers). Shared by commission_ledger.php (Reports → 💰 Commissions), the hooks in
 * booking_service.php / invoice_service.php / reassign_service.php, ck_cron.php and the Agent API
 * (commissions_ledger, commission_set, commission_approve, commission_fixed_postpone, commission_payment_add,
 * commission_line_add, commission_beneficiaries, commission_beneficiary_save, commission_settings, commission_network_backfill).
 *
 * ADMIN ONLY (Roberto, 5 Dec 2026): no page, column, export or API field about commissions for any other role.
 * Pages check cl_can_see() server-side; nothing here is written to the request timeline (staff read it): every
 * change goes to commission_audit instead.
 *
 * Rules (handoff 5 Dec 2026; seller rates = skill staff-compensations §2–3, numbers in cl_settings(), editable):
 *  - One 'commission' line per (beneficiary, request), made at confirmation (cl_on_confirm): the seller's is
 *    'proposed' / 'to_review' with the rate the Calc gives; one per referrer of the frozen split, 'approved'
 *    (rate = split) unless cancelled / warned. Already confirmed bookings get no line automatically.
 *  - Base = invoices (not Cancelled) − credit notes (credit applied to an invoice of the same request stays in);
 *    a cancelled booking: the penalty kept = Σ min(paid, total − credited) per invoice, and the commission is 0 while
 *    no_comm_on_penalty (ON by default). Already paid more → a 'clawback' line (negative) deducted from the next payments.
 *  - Sellers: payable once the deposit arrives (first payment > 0, or a DEPOSIT / BALANCE / PAID folder tag), period =
 *    month of that date. Networks: basis travel (start date, default) or deposit, period = quarter.
 *  - Seller lines need "Approved by Roberto" to be paid; the amount follows rate × base unless he set the amount.
 *    Base changes > 1 % after approval, cancellation, seller reassigned → to_review.
 *  - Anderson / Nuru ('orangi') and Agustin from his 6th booking: the seller table of 7 Dec 2026 (cl_table_rate(): markup
 *    band × our lodges at full price; 8–9 % with the safari in March–May = offer rate). Italian and foreign agencies alike.
 *  - Agustin: nothing for his first 5 bookings with deposit in the confirmation calendar month, then the table (cl_agustin_recount()).
 *  - Fixed fees (Daniela 500 USD / month "Salary", Lamprati 1,800 EUR / semester) = 'fixed' lines made by cl_fixed_run();
 *    "Rinvia" moves one to the next period (cl_fixed_postpone()).
 *  - Payments per beneficiary, any currency (fx as written: USD per EUR, TSH per USD), allocated FIFO by payable_from
 *    to the open lines of the same currency, then to USD lines by amount_usd; clawbacks are recovered first; what is
 *    left stays on account and is used when new lines become payable (cl_reallocate()).
 *
 * Tables: migrations/094_commission_ledger.sql, also created by cl_schema(). PHP 7.4 compatible (loaded by invoice_service.php).
 */

require_once __DIR__ . '/commission_service.php';   // comm_resolve(), comm_referrers(), comm_is_cancelled(), cl_actor()

const CL_STATUSES  = ['proposed', 'to_review', 'approved', 'on_hold', 'rejected'];
const CL_KINDS     = ['commission', 'fixed', 'clawback', 'opening', 'adjustment'];
const CL_RULES     = ['orangi', 'scale', 'agustin', 'manual', 'network'];
const CL_CURRENCIES = ['USD', 'EUR', 'TSH'];

// ── Schema, access, settings, audit ─────────────────────────────────────────

function cl_schema(PDO $db): void {
    static $done = false;
    if ($done) return;
    // Never DDL inside a caller's transaction (MySQL implicit commit: the invoice save broke on it, 10 Dec 2026).
    if ($db->inTransaction()) return;
    $done = true;
    comm_schema($db);
    $missing = array_map('strtolower', comm_missing_tables($db, ['commission_beneficiaries', 'commission_lines', 'commission_payments',
                                                                  'commission_payment_alloc', 'commission_audit', 'commission_settings']));
    foreach (cl_schema_sql() as $stmt) {
        if (preg_match('/CREATE TABLE IF NOT EXISTS (\w+)/i', $stmt, $m) && !in_array(strtolower($m[1]), $missing, true)) continue;
        $db->exec($stmt);
    }
    cl_seed_beneficiaries($db);
}

/** Same tables as migrations/094_commission_ledger.sql (keep both in step). */
function cl_schema_sql(): array {
    $t = " ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    return [
        "CREATE TABLE IF NOT EXISTS commission_beneficiaries (
            id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, kind ENUM('seller','network') NOT NULL,
            agent_id INT NULL, referrer_id INT NULL, rule VARCHAR(20) NOT NULL DEFAULT 'manual',
            cadence ENUM('monthly','quarterly') NOT NULL DEFAULT 'monthly', basis ENUM('deposit','travel') NOT NULL DEFAULT 'deposit',
            pay_currency CHAR(3) NOT NULL DEFAULT 'USD', fixed_amount DECIMAL(12,2) NULL, fixed_currency CHAR(3) NULL,
            fixed_every ENUM('month','semester') NULL, fixed_label VARCHAR(60) NULL, fixed_from DATE NULL, note VARCHAR(500) NULL,
            active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NULL, UNIQUE KEY uq_name (name))" . $t,
        "CREATE TABLE IF NOT EXISTS commission_lines (
            id INT AUTO_INCREMENT PRIMARY KEY, beneficiary_id INT NOT NULL, request_id INT NULL,
            kind ENUM('commission','fixed','clawback','opening','adjustment') NOT NULL, currency CHAR(3) NOT NULL DEFAULT 'USD',
            base DECIMAL(12,2) NULL, rate DECIMAL(6,3) NULL, amount DECIMAL(12,2) NOT NULL DEFAULT 0, manual_amount TINYINT(1) NOT NULL DEFAULT 0,
            proposal_json MEDIUMTEXT NULL, status ENUM('proposed','to_review','approved','on_hold','rejected') NOT NULL DEFAULT 'proposed',
            approved_by VARCHAR(100) NULL, approved_at DATETIME NULL, note VARCHAR(1000) NULL,
            pay_state ENUM('waiting','payable','paid') NOT NULL DEFAULT 'waiting', payable_from DATE NULL, period VARCHAR(10) NULL,
            period_fixed TINYINT(1) NOT NULL DEFAULT 0, no_comm_on_penalty TINYINT(1) NOT NULL DEFAULT 1, cancelled TINYINT(1) NOT NULL DEFAULT 0,
            parent_line_id INT NULL, uniq_key VARCHAR(60) NULL, created_at DATETIME NULL, updated_at DATETIME NULL,
            UNIQUE KEY uq_key (uniq_key), KEY idx_ben (beneficiary_id), KEY idx_req (request_id), KEY idx_state (status, pay_state))" . $t,
        "CREATE TABLE IF NOT EXISTS commission_payments (
            id INT AUTO_INCREMENT PRIMARY KEY, beneficiary_id INT NOT NULL, paid_at DATE NOT NULL, amount DECIMAL(14,2) NOT NULL,
            currency CHAR(3) NOT NULL, fx_rate DECIMAL(14,6) NULL, amount_usd DECIMAL(12,2) NULL, reference VARCHAR(200) NULL,
            paid_by VARCHAR(100) NULL, note VARCHAR(500) NULL, created_by VARCHAR(100) NULL, created_at DATETIME NULL, cancelled_at DATETIME NULL,
            KEY idx_ben (beneficiary_id))" . $t,
        "CREATE TABLE IF NOT EXISTS commission_payment_alloc (
            id INT AUTO_INCREMENT PRIMARY KEY, payment_id INT NOT NULL, line_id INT NOT NULL, amount DECIMAL(12,2) NOT NULL,
            created_at DATETIME NULL, KEY idx_pay (payment_id), KEY idx_line (line_id))" . $t,
        "CREATE TABLE IF NOT EXISTS commission_audit (
            id INT AUTO_INCREMENT PRIMARY KEY, at DATETIME NOT NULL, actor VARCHAR(100) NULL, action VARCHAR(40) NOT NULL,
            beneficiary_id INT NULL, line_id INT NULL, payment_id INT NULL, request_id INT NULL, detail_json TEXT NULL,
            KEY idx_line (line_id), KEY idx_req (request_id))" . $t,
        "CREATE TABLE IF NOT EXISTS commission_settings (
            k VARCHAR(40) NOT NULL PRIMARY KEY, v MEDIUMTEXT NOT NULL, updated_at DATETIME NULL, updated_by VARCHAR(100) NULL)" . $t,
    ];
}

/** Commissions are Roberto's only (admin): pages, exports, AJAX. The Agent API key acts as his agent. */
function cl_can_see(): bool {
    if (!empty($GLOBALS['TL_ACTOR']['source']) && $GLOBALS['TL_ACTOR']['source'] === 'api') return true;
    return comm_is_admin();
}

/** Default rules (skill staff-compensations §2–3). Stored as JSON in commission_settings 'rules'; admin edits it. */
function cl_default_settings(): array {
    return [
        'min_markup'   => 12,                        // 'scale' / 'manual' sellers only (the seller table has its own bands)
        // Seller table of 7 Dec 2026 (Anderson, Nuru, Agustin from the 6th): [from markup %, our lodges at full price, otherwise].
        // Markup rounded as the Calc shows it (whole %). Below the lowest band: offer_mar_may when the safari starts in one of
        // its months and the markup is >= from_markup, else 0.
        'bands'        => [[16, 2, 1], [14, 1, 0.5], [10, 0.5, 0.5]],
        'offer_mar_may'=> ['from_markup' => 8, 'rate' => 0.5, 'months' => [3, 4, 5]],
        'orangi'       => [],                        // rule of the old skill (until 7 Dec 2026), no longer read
        'scale'        => [[25, 4], [21, 3], [18, 2], [12, 1]],
        'scale_from'   => '2026-10-13',              // requests received before: old rule
        'scale_old'    => ['agency' => 2, 'direct' => 4],
        'trekking_rate'=> 1,
        'agustin'      => ['free_first' => 5],       // from the 6th booking with deposit in the month: the seller table
        'manual_price_tolerance' => 1.0,             // % below the Calc price = price lowered by hand
        'base_change_review'     => 1.0,             // % change after approval → to_review
        // Minimum cost per DOUBLE room per night (per person = half). 'min_mar_may': in March–May (offer_mar_may.months,
        // by the night's date); 'min_ai' when the hotel text says AI; 'min_bb_mar_may' when it says BB in March–May.
        // 'tolerated' (optional): [{until: confirmation date, min}] lower minimum accepted up to that date.
        'lodges' => [
            ['key' => 'ael',    'label' => 'Arusha Explorers Lodge', 'match' => 'arusha\s*explorers', 'zone' => 'arusha', 'min' => 160,
             'min_mar_may' => 160, 'min_bb_mar_may' => 120],
            ['key' => 'marera', 'label' => 'Ngorongoro Marera Mountain View Lodge', 'match' => 'marera', 'zone' => 'karatu', 'min' => 250, 'min_mar_may' => 200],
            ['key' => 'kifaru', 'label' => 'Serengeti Kifaru Tented Lodge', 'match' => 'kifaru', 'zone' => 'serengeti', 'min' => 527, 'min_mar_may' => 445],
            ['key' => 'orangi', 'label' => 'Serengeti Orangi River Luxury Lodge', 'match' => 'orangi', 'zone' => 'serengeti', 'min' => 527, 'min_ai' => 640,
             'min_mar_may' => 500],
        ],
        'ai_match'        => '\bAI\b|all[\s-]*incl',
        'bb_match'        => '\bBB\b|bed\s*(?:&|and)\s*breakfast',
        // Overnight place (last segment of PARK/OVERNIGHT, or the hotel text) → zone of the Orangi condition.
        'zone_outside'    => 'ndutu|north|kogatende|lobo|mara\b|tarangire|natron|eyasi|zanzibar|znz|pemba|mafia|dar|nairobi|kenya|ruaha|nyerere|selous|lake|home',
        'zone_arusha'     => 'arusha|usa\s*river|kili',
        'zone_karatu'     => 'karatu|manyara|ngorongoro|crater|oldeani',
        'zone_serengeti'  => 'serengeti|seronera|central',
        'trek_match'      => 'machame|marangu|lemosho|rongai|umbwe|shira|barafu|kibo|horombo|mandara|uhuru|mount\s*meru|mt\.?\s*meru|miriakamba|saddle\s*hut|trek',
        // Foreign agencies follow the same table since 7 Dec 2026: kept for old saved rules, never read.
        'foreign_agency_match' => '',
    ];
}

function cl_settings(PDO $db): array {
    cl_schema($db);
    $st = $db->prepare("SELECT v FROM commission_settings WHERE k = 'rules'");
    $st->execute();
    $v = json_decode((string)$st->fetchColumn(), true);
    return cl_settings_merge(is_array($v) ? $v : []);
}

/** Saved rules over the defaults; a saved lodge gets the default keys it lacks (e.g. min_mar_may added on 7 Dec 2026). */
function cl_settings_merge(array $saved): array {
    $def = cl_default_settings();
    $out = array_replace($def, $saved);
    $byKey = [];
    foreach ($def['lodges'] as $l) $byKey[$l['key']] = $l;
    foreach ($out['lodges'] as $i => $l) {
        if (isset($l['key'], $byKey[$l['key']])) $out['lodges'][$i] = $l + $byKey[$l['key']];
    }
    return $out;
}

/** Save the rules (JSON object). Returns [ok, error]. */
function cl_settings_save(PDO $db, $rules): array {
    if (is_string($rules)) $rules = json_decode($rules, true);
    if (!is_array($rules)) return [false, 'rules must be a JSON object.'];
    $unknown = array_diff(array_keys($rules), array_keys(cl_default_settings()));
    if ($unknown) return [false, 'Unknown keys: ' . implode(', ', $unknown)];
    foreach (['zone_outside', 'zone_arusha', 'zone_karatu', 'zone_serengeti', 'trek_match', 'foreign_agency_match', 'ai_match', 'bb_match'] as $k) {
        if (isset($rules[$k]) && @preg_match('/' . $rules[$k] . '/i', '') === false) return [false, $k . ' is not a valid pattern.'];
    }
    $db->prepare("REPLACE INTO commission_settings (k, v, updated_at, updated_by) VALUES ('rules', ?, ?, ?)")
       ->execute([json_encode($rules, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), cl_actor()]);
    cl_audit($db, 'settings_save', [], ['rules' => $rules]);
    return [true, null];
}

/** Who acts: agent_api / cron / the Hub user (no session started for cron runs). */
function cl_actor(): string {
    $src = $GLOBALS['TL_ACTOR']['source'] ?? '';
    if ($src === 'cron') return 'cron';
    return comm_actor();
}

function cl_audit(PDO $db, string $action, array $ids, array $detail = []): void {
    try {
        $db->prepare("INSERT INTO commission_audit (at, actor, action, beneficiary_id, line_id, payment_id, request_id, detail_json) VALUES (?,?,?,?,?,?,?,?)")
           ->execute([date('Y-m-d H:i:s'), cl_actor(), substr($action, 0, 40), $ids['beneficiary_id'] ?? null, $ids['line_id'] ?? null,
                      $ids['payment_id'] ?? null, $ids['request_id'] ?? null, $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE) : null]);
    } catch (Throwable $e) { error_log('cl_audit: ' . $e->getMessage()); }
}

// ── Beneficiaries ───────────────────────────────────────────────────────────

/** First seeding: the sellers found in agents (by first name) and the referrers. Re-run adds only missing names. */
function cl_seed_beneficiaries(PDO $db): void {
    $now = date('Y-m-d H:i:s');
    $have = array_map('strtolower', $db->query("SELECT name FROM commission_beneficiaries")->fetchAll(PDO::FETCH_COLUMN));
    $ins = $db->prepare("INSERT IGNORE INTO commission_beneficiaries
        (name, kind, agent_id, referrer_id, rule, cadence, basis, pay_currency, fixed_amount, fixed_currency, fixed_every, fixed_label, fixed_from, note, active, created_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?)");
    $sellers = [
        'anderson'   => ['orangi', 'TSH', null, 'Paid by Greyson in TSH.'],
        'nuru'       => ['orangi', 'TSH', null, 'Paid by Greyson in TSH.'],
        'agustin'    => ['agustin', 'TSH', null, 'Paid by Greyson in TSH.'],
        'asia'       => ['scale', 'USD', null, 'Invoices Savannah Holidays; 60 USD bank charges.'],
        'daniela'    => ['scale', 'USD', [500, 'USD', 'month', 'Salary', '2026-11-01'], 'Invoices Savannah Holidays; 60 USD bank charges.'],
        'alessia'    => ['scale', 'USD', null, 'Remaining files only.'],
        'alessandra' => ['manual', 'USD', null, 'No rate rule yet: set the rate on each line.'],
    ];
    try {
        $agents = $db->query("SELECT id, name FROM agents ORDER BY active DESC, id")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $agents = []; }
    foreach ($sellers as $first => $s) {
        foreach ($agents as $a) {
            if (stripos(trim($a['name']), $first) !== 0) continue;
            if (in_array(strtolower($a['name']), $have, true)) break;
            $f = $s[2];
            $ins->execute([$a['name'], 'seller', (int)$a['id'], null, $s[0], 'monthly', 'deposit', $s[1],
                           $f[0] ?? null, $f[1] ?? null, $f[2] ?? null, $f[3] ?? null, $f[4] ?? null, $s[3], $now]);
            $have[] = strtolower($a['name']);
            break;
        }
    }
    foreach (comm_referrers($db) as $r) {
        if (in_array(strtolower($r['name']), $have, true)) continue;
        $lam = $r['agency_type'] === 'lamprati';
        $ins->execute([$r['name'], 'network', null, (int)$r['id'], 'network', 'quarterly', 'travel', 'EUR',
                       $lam ? 1800 : null, $lam ? 'EUR' : null, $lam ? 'semester' : null, $lam ? 'Fisso semestrale' : null, $lam ? '2026-01-01' : null,
                       stripos($r['name'], 'elena') !== false ? 'Fixed fee is salary, not here. Lines from 2027.' : null, $now]);
        $have[] = strtolower($r['name']);
    }
}

/** [id => row] (active only unless $all). */
function cl_beneficiaries(PDO $db, bool $all = true): array {
    cl_schema($db);
    $out = [];
    foreach ($db->query("SELECT * FROM commission_beneficiaries ORDER BY kind DESC, name")->fetchAll(PDO::FETCH_ASSOC) as $b) {
        if (!$all && !(int)$b['active']) continue;
        $b['id'] = (int)$b['id'];
        $out[$b['id']] = $b;
    }
    return $out;
}

/** Beneficiary by id or (case-insensitive, start of) name, or null. */
function cl_beneficiary(PDO $db, $idOrName): ?array {
    $all = cl_beneficiaries($db);
    if (is_numeric($idOrName) && isset($all[(int)$idOrName])) return $all[(int)$idOrName];
    $n = strtolower(trim((string)$idOrName));
    if ($n === '') return null;
    $hits = array_values(array_filter($all, function ($b) use ($n) { return strpos(strtolower($b['name']), $n) === 0; }));
    return count($hits) === 1 ? $hits[0] : null;
}

function cl_beneficiary_for_agent(PDO $db, int $agentId): ?array {
    foreach (cl_beneficiaries($db, false) as $b) if ($b['kind'] === 'seller' && (int)$b['agent_id'] === $agentId) return $b;
    return null;
}

function cl_beneficiary_for_referrer(PDO $db, int $refId): ?array {
    foreach (cl_beneficiaries($db) as $b) if ($b['kind'] === 'network' && (int)$b['referrer_id'] === $refId) return $b;
    return null;
}

/** Check (and unless $dryRun save) a beneficiary. $id 0 = new. Returns ok, error, beneficiary, changes. */
function cl_beneficiary_save(PDO $db, int $id, array $f, bool $dryRun = false): array {
    $all = cl_beneficiaries($db);
    if ($id && !isset($all[$id])) return ['ok' => false, 'error' => 'Beneficiary ' . $id . ' not found.'];
    $cur = $id ? $all[$id] : ['id' => 0, 'name' => '', 'kind' => 'seller', 'agent_id' => null, 'referrer_id' => null, 'rule' => 'manual',
                              'cadence' => 'monthly', 'basis' => 'deposit', 'pay_currency' => 'USD', 'fixed_amount' => null, 'fixed_currency' => null,
                              'fixed_every' => null, 'fixed_label' => null, 'fixed_from' => null, 'note' => null, 'active' => 1];
    $new = $cur;
    foreach (['name', 'kind', 'agent_id', 'referrer_id', 'rule', 'cadence', 'basis', 'pay_currency', 'fixed_amount', 'fixed_currency',
              'fixed_every', 'fixed_label', 'fixed_from', 'note', 'active'] as $k) {
        if (!array_key_exists($k, $f)) continue;
        $v = $f[$k];
        $new[$k] = ($v === '' || $v === null) ? null : (is_string($v) ? trim($v) : $v);
    }
    $new['active'] = $new['active'] ? 1 : 0;
    if ((string)$new['name'] === '') return ['ok' => false, 'error' => 'name is required.'];
    if (!in_array($new['kind'], ['seller', 'network'], true)) return ['ok' => false, 'error' => 'kind: seller | network.'];
    if (!in_array($new['rule'], CL_RULES, true)) return ['ok' => false, 'error' => 'rule: ' . implode(' | ', CL_RULES) . '.'];
    if (!in_array($new['cadence'], ['monthly', 'quarterly'], true)) return ['ok' => false, 'error' => 'cadence: monthly | quarterly.'];
    if (!in_array($new['basis'], ['deposit', 'travel'], true)) return ['ok' => false, 'error' => 'basis: deposit | travel.'];
    if ($new['fixed_amount'] !== null) {
        if (!is_numeric($new['fixed_amount']) || (float)$new['fixed_amount'] <= 0) return ['ok' => false, 'error' => 'fixed_amount must be a positive number.'];
        if (!in_array($new['fixed_every'], ['month', 'semester'], true)) return ['ok' => false, 'error' => 'fixed_every: month | semester.'];
        if ($new['fixed_from'] !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$new['fixed_from'])) return ['ok' => false, 'error' => 'fixed_from: YYYY-MM-DD.'];
        $new['fixed_currency'] = strtoupper((string)($new['fixed_currency'] ?: 'USD'));
    }
    foreach ($all as $b) if ($b['id'] !== $id && strcasecmp($b['name'], (string)$new['name']) === 0) return ['ok' => false, 'error' => 'Name already used.'];
    $changes = [];
    foreach ($new as $k => $v) if ($k !== 'id' && $k !== 'created_at' && (string)$v !== (string)($cur[$k] ?? '')) $changes[$k] = ['from' => $cur[$k] ?? null, 'to' => $v];
    if ($dryRun || !$changes) return ['ok' => true, 'error' => null, 'beneficiary' => $new, 'changes' => $changes];
    $cols = ['name', 'kind', 'agent_id', 'referrer_id', 'rule', 'cadence', 'basis', 'pay_currency', 'fixed_amount', 'fixed_currency', 'fixed_every', 'fixed_label', 'fixed_from', 'note', 'active'];
    $vals = array_map(function ($c) use ($new) { return $new[$c]; }, $cols);
    if ($id) {
        $db->prepare("UPDATE commission_beneficiaries SET " . implode('=?, ', $cols) . "=? WHERE id=?")->execute(array_merge($vals, [$id]));
    } else {
        $db->prepare("INSERT INTO commission_beneficiaries (" . implode(',', $cols) . ", created_at) VALUES (" . str_repeat('?,', count($cols)) . "?)")
           ->execute(array_merge($vals, [date('Y-m-d H:i:s')]));
        $id = (int)$db->lastInsertId();
        $new['id'] = $id;
    }
    cl_audit($db, 'beneficiary_save', ['beneficiary_id' => $id], $changes);
    return ['ok' => true, 'error' => null, 'beneficiary' => $new, 'changes' => $changes];
}

// ── Periods, currencies ─────────────────────────────────────────────────────

/** Period of a date for a cadence: monthly 2026-11, quarterly 2026-Q4, semester 2026-H2. */
function cl_period_of(?string $date, string $cadence): ?string {
    if (!$date || !preg_match('/^(\d{4})-(\d{2})/', $date, $m)) return null;
    $mo = (int)$m[2];
    if ($cadence === 'quarterly') return $m[1] . '-Q' . (int)ceil($mo / 3);
    if ($cadence === 'semester') return $m[1] . '-H' . ($mo <= 6 ? 1 : 2);
    return $m[1] . '-' . $m[2];
}

/** [from, to] (Y-m-d) of a period string, or null. */
function cl_period_range(string $p): ?array {
    if (preg_match('/^(\d{4})-(\d{2})$/', $p, $m)) return [$p . '-01', date('Y-m-t', strtotime($p . '-01'))];
    if (preg_match('/^(\d{4})-Q([1-4])$/i', $p, $m)) {
        $s = sprintf('%s-%02d-01', $m[1], ((int)$m[2] - 1) * 3 + 1);
        return [$s, date('Y-m-t', strtotime($s . ' +2 months'))];
    }
    if (preg_match('/^(\d{4})-H([12])$/i', $p, $m)) return $m[2] === '1' ? [$m[1] . '-01-01', $m[1] . '-06-30'] : [$m[1] . '-07-01', $m[1] . '-12-31'];
    if (preg_match('/^(\d{4})$/', $p, $m)) return [$m[1] . '-01-01', $m[1] . '-12-31'];
    return null;
}

/** The period after $p (same kind). */
function cl_period_next(string $p): ?string {
    $r = cl_period_range($p);
    if (!$r) return null;
    $next = date('Y-m-d', strtotime($r[1] . ' +1 day'));
    if (preg_match('/-Q/i', $p)) return cl_period_of($next, 'quarterly');
    if (preg_match('/-H/i', $p)) return cl_period_of($next, 'semester');
    return cl_period_of($next, 'monthly');
}

/** USD value of a payment: EUR × fx (USD per EUR), TSH ÷ fx (TSH per USD). null when fx missing. */
function cl_fx_to_usd(float $amount, string $cur, ?float $fx): ?float {
    $cur = strtoupper($cur);
    if ($cur === 'USD') return round($amount, 2);
    if (!$fx || $fx <= 0) return null;
    if (in_array($cur, ['EUR', 'GBP', 'CHF'], true)) return round($amount * $fx, 2);
    return round($amount / $fx, 2);
}

// ── Money of a request ──────────────────────────────────────────────────────

/**
 * Invoices of a request: base (Σ total − credit notes, credit applied inside the request stays), kept (penalty kept
 * on a cancellation = Σ min(paid, total − credited)), paid, first_paid (date of the first real payment > 0),
 * currencies, invoices[]. One currency is expected; several → 'mixed' = true.
 */
function cl_request_money(PDO $db, int $rid): array {
    $out = ['base' => 0.0, 'kept' => 0.0, 'paid' => 0.0, 'total' => 0.0, 'credit_notes' => 0.0, 'first_paid' => null,
            'currency' => 'USD', 'mixed' => false, 'invoices' => []];
    $st = $db->prepare("SELECT id, invoice_number, currency, total, amount_paid FROM invoices WHERE request_id = ? AND status <> 'Cancelled'");
    $st->execute([$rid]);
    $curs = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $i) {
        $c = $db->prepare("SELECT COALESCE(SUM(total),0) FROM credit_notes WHERE invoice_id = ? AND status <> 'Cancelled'");
        $c->execute([(int)$i['id']]);
        $cred = (float)$c->fetchColumn();
        $t = (float)$i['total']; $p = (float)$i['amount_paid'];
        $out['total'] += $t; $out['credit_notes'] += $cred; $out['paid'] += $p;
        $out['kept'] += max(0.0, min($p, $t - $cred));
        $curs[strtoupper($i['currency'] ?: 'USD')] = true;
        $out['invoices'][] = $i['invoice_number'];
    }
    // Credit notes of the request not tied to a listed invoice, minus credit applied to an invoice of the same request.
    $c = $db->prepare("SELECT COALESCE(SUM(c.total),0) FROM credit_notes c LEFT JOIN invoices i ON i.id = c.invoice_id
                       WHERE c.request_id = ? AND c.status <> 'Cancelled' AND (i.id IS NULL OR i.request_id <> c.request_id OR i.status = 'Cancelled')");
    $c->execute([$rid]);
    $out['credit_notes'] += (float)$c->fetchColumn();
    $applied = 0.0;
    try {
        $a = $db->prepare("SELECT COALESCE(SUM(a.amount_cn),0) FROM credit_note_allocations a JOIN credit_notes c ON c.id = a.credit_note_id
                           JOIN invoices i ON i.id = a.invoice_id
                           WHERE c.request_id = ? AND c.status <> 'Cancelled' AND a.cancelled_at IS NULL AND i.request_id = c.request_id AND i.status <> 'Cancelled'");
        $a->execute([$rid]);
        $applied = (float)$a->fetchColumn();
    } catch (PDOException $e) { /* allocations table missing */ }
    $out['base'] = round($out['total'] - $out['credit_notes'] + $applied, 2);
    $out['kept'] = round($out['kept'], 2);
    $out['paid'] = round($out['paid'], 2);
    $out['total'] = round($out['total'], 2);
    $out['credit_notes'] = round($out['credit_notes'], 2);
    $p = $db->prepare("SELECT MIN(p.payment_date) FROM invoice_payments p JOIN invoices i ON i.id = p.invoice_id
                       WHERE i.request_id = ? AND i.status <> 'Cancelled' AND p.cancelled_at IS NULL AND p.amount > 0
                         AND (p.method IS NULL OR p.method <> 'Credit note')");
    $p->execute([$rid]);
    $out['first_paid'] = $p->fetchColumn() ?: null;
    if ($curs) {
        $out['currency'] = (string)array_key_first($curs);
        $out['mixed'] = count($curs) > 1;
    }
    return $out;
}

/** Folder (or its group) shows the deposit as received: BALANCE / BALANCE-CASH / PAID.
 *  _DEPOSIT = deposit asked, not received (Roberto, 5 Dec 2026: Gambetti _DEPOSIT, invoice unpaid, was payable). */
function cl_folder_has_deposit(array $r): bool {
    $s = (string)($r['practice_code'] ?? '') . ' ' . (string)($r['group_folder'] ?? '');
    return (bool)preg_match('/_(BALANCE|BALANCE[-_]CASH|PAID)(?=_|\b|$)/i', $s);
}

// ── Calc reading + seller rate proposal ─────────────────────────────────────

/**
 * Pricing and nights of a booking Calc (local xlsx path): pax B1, markup D1, markup_to D2, total_costs B7,
 * total_price B9, d9 / d10 (price pp / pp TO), f9 (price to customer), f10 (tot price), room A37,
 * nights[] {date, place (PARK/OVERNIGHT), hotel (K), j (ACCOMMODATION), j_formula}. Group Calc → ['group' => true].
 * Guest rows (passports) are never read.
 */
function cl_calc_read(string $path): array {
    require_once __DIR__ . '/safari_check.php';
    $sheets = sc_xlsx_sheets($path);
    if (sc_has_recap($sheets)) return ['group' => true, 'sheets' => $sheets];
    $pax = array_values(array_filter($sheets, function ($s) { return stripos($s, 'PAX') !== false; }));
    $full = sc_xlsx_sheet($path, null);
    $v = $full['v']; $f = $full['f'];
    $num = function ($ref) use ($v) { $x = $v[$ref] ?? ''; return is_numeric($x) ? (float)$x : null; };
    $out = ['group' => false, 'sheets' => $sheets, 'several_pax_sheets' => count($pax) > 1, 'pax' => $num('B1'),
            'markup' => $num('D1'), 'markup_to' => $num('D2'), 'total_costs' => $num('B7'), 'total_price' => $num('B9'),
            'd9' => $num('D9'), 'd10' => $num('D10'), 'f9' => $num('F9'), 'f10' => $num('F10'), 'room' => $v['A37'] ?? null, 'nights' => []];
    $days = sc_calc_day_rows($v, $f);
    foreach ($days as $i => $d) {
        if ($i === count($days) - 1) break;   // departure day: no night
        $out['nights'][] = ['date' => $d['date'], 'place' => sc_cell($v, 'B', $d['row']), 'hotel' => sc_cell($v, 'K', $d['row']),
                            'j' => is_numeric(sc_cell($v, 'J', $d['row'])) ? (float)sc_cell($v, 'J', $d['row']) : null,
                            'j_formula' => $f['J' . $d['row']] ?? null];
    }
    return $out;
}

/** Markup actually used: D1 / D2 (whichever gives F9), or F10 / B7 − 1 when the price was lowered by hand. */
function cl_calc_markup(array $c, array $set): array {
    $out = ['markup' => null, 'from' => null, 'manual_price' => false, 'calc_total' => $c['f10'] ?? null];
    $pax = (float)($c['pax'] ?: 0);
    $useTo = $c['markup_to'] !== null && $c['d10'] !== null && $c['f9'] !== null && $c['d9'] !== null
          && abs($c['f9'] - $c['d10']) < abs($c['f9'] - $c['d9']) && abs($c['markup_to'] - (float)$c['markup']) > 0.0001;
    $m   = $useTo ? $c['markup_to'] : $c['markup'];
    $ref = $useTo ? ($c['d10'] !== null && $pax ? $c['d10'] * $pax : null) : $c['total_price'];
    if ($m === null) return $out;
    $out['markup'] = round($m * 100, 2);
    $out['from'] = $useTo ? 'D2' : 'D1';
    $tol = (float)$set['manual_price_tolerance'] / 100;
    if ($c['f10'] !== null && $ref !== null && $ref > 0 && $c['f10'] < $ref * (1 - $tol) && $c['total_costs']) {
        $out['markup'] = round(($c['f10'] / $c['total_costs'] - 1) * 100, 2);
        $out['from'] = 'F10/B7';
        $out['manual_price'] = true;
    }
    return $out;
}

/**
 * Orangi condition night by night: every night in Arusha, Manyara/Karatu, Serengeti Central in our lodges;
 * each of our nights against the minimum cost (per person = room minimum / 2): min_mar_may for a night in March–May
 * (offer_mar_may.months), min_ai / min_bb_mar_may by the hotel text. $confDate decides the tolerated minimum.
 * Returns condition, special (= some night below the minimum), uncertain[], ai_low[], trek_nights, nights[].
 */
function cl_orangi_check(array $c, array $set, string $confDate): array {
    $out = ['condition' => true, 'special' => false, 'uncertain' => [], 'ai_low' => [], 'trek_nights' => 0, 'zone_nights' => 0, 'nights' => []];
    $pax = (float)($c['pax'] ?: 0);
    $re = function ($k) use ($set) { return '/' . $set[$k] . '/i'; };
    $mm = array_map('intval', $set['offer_mar_may']['months'] ?? [3, 4, 5]);
    foreach ($c['nights'] as $n) {
        $hotel = trim((string)$n['hotel']);
        $segs = preg_split('/\s*-\s*/', trim((string)$n['place']));
        $over = trim((string)end($segs));
        $row = ['date' => $n['date'], 'hotel' => $hotel, 'place' => $n['place'], 'zone' => null, 'lodge' => null, 'pp' => null, 'min_pp' => null, 'below' => false];
        if (preg_match($re('trek_match'), $hotel . ' ' . $n['place'])) { $out['trek_nights']++; $row['zone'] = 'trek'; $out['nights'][] = $row; continue; }
        $lodge = null;
        foreach ($set['lodges'] as $l) if (preg_match('/' . $l['match'] . '/i', $hotel)) { $lodge = $l; break; }
        if ($lodge) {
            $row['zone'] = $lodge['zone']; $row['lodge'] = $lodge['key'];
            $out['zone_nights']++;
            $marMay = !empty($n['date']) && in_array((int)substr((string)$n['date'], 5, 2), $mm, true);
            $min = (float)$lodge['min'];
            if ($marMay && isset($lodge['min_mar_may'])) $min = (float)$lodge['min_mar_may'];
            if ($marMay && isset($lodge['min_bb_mar_may']) && !empty($set['bb_match']) && preg_match($re('bb_match'), $hotel)) $min = (float)$lodge['min_bb_mar_may'];
            foreach ($lodge['tolerated'] ?? [] as $t) if ($confDate <= $t['until']) $min = min($min, (float)$t['min']);
            $ai = !empty($lodge['min_ai']) && preg_match($re('ai_match'), $hotel);
            if ($ai) $min = (float)$lodge['min_ai'];
            $row['season'] = $marMay ? 'mar_may' : 'year';
            $pp = ($n['j'] !== null && $pax > 0) ? $n['j'] / $pax : null;
            if ($pp === null && $n['j_formula'] && preg_match('/^=\s*([\d.]+)\s*\*\s*\$?B\$?1\s*(\/\s*2)?\s*$/i', $n['j_formula'], $m)) {
                $pp = !empty($m[2]) ? (float)$m[1] / 2 : (float)$m[1];
            }
            $row['pp'] = $pp !== null ? round($pp, 2) : null; $row['min_pp'] = round($min / 2, 2);
            if ($pp === null) {
                $out['uncertain'][] = ($n['date'] ?: '?') . ' ' . $hotel . ': no accommodation cost (J) to compare';
            } elseif ($pp < $min / 2 - 0.5) {
                $row['below'] = true; $out['special'] = true;
                if ($ai) $out['ai_low'][] = ($n['date'] ?: '?') . ' ' . $hotel . ' AI at ' . round($pp * 2) . ' per room (< ' . $lodge['min_ai'] . ')';
            }
            $out['nights'][] = $row;
            continue;
        }
        // Not one of ours: does the night fall in one of the three zones?
        if (preg_match($re('zone_outside'), $hotel) || preg_match($re('zone_outside'), $over)) { $row['zone'] = 'other'; $out['nights'][] = $row; continue; }
        $zone = preg_match($re('zone_arusha'), $over) ? 'arusha' : (preg_match($re('zone_karatu'), $over) ? 'karatu'
              : (preg_match($re('zone_serengeti'), $over) ? 'serengeti' : null));
        $row['zone'] = $zone ?: 'other';
        if ($zone) {
            $out['zone_nights']++;
            $out['condition'] = false;
            if ($zone === 'serengeti' && !preg_match('/seronera|central/i', $hotel . ' ' . $over)) {
                $out['uncertain'][] = ($n['date'] ?: '?') . ' Serengeti at "' . $hotel . '": Central or another area? (not one of our lodges)';
            }
        }
        $out['nights'][] = $row;
    }
    if (!$out['zone_nights']) $out['condition'] = false;   // no night in the three zones: nothing in our lodges
    return $out;
}

/** First night date of the Calc (Y-m-d), else the request's start date. Decides the March–May offer. */
function cl_safari_start(?array $calc, array $r): ?string {
    foreach ($calc['nights'] ?? [] as $n) if (!empty($n['date'])) return (string)$n['date'];
    $s = substr((string)($r['start_date'] ?? ''), 0, 10);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) ? $s : null;
}

/**
 * Seller table of 7 Dec 2026 (rules 'orangi' = Anderson / Nuru, and Agustin from his 6th booking): the band of the markup
 * rounded as the Calc shows it (whole %), column "our lodges at full price" (every night in Arusha, Manyara / Karatu,
 * Central Serengeti in our lodges at no less than the minimum) or "otherwise"; below the lowest band, the March–May offer
 * (safari start in offer_mar_may.months, markup >= from_markup), else 0. All-trekking Calc = trekking_rate.
 * Returns rate, reasons[], review[], orangi (snapshot for proposal_json), band, offer.
 */
function cl_table_rate(array $calc, array $set, float $m, ?string $start, string $conf): array {
    $o = cl_orangi_check($calc, $set, $conf);
    $full = $o['condition'] && !$o['special'];
    $mr = (float)round($m);
    $bands = $set['bands'];
    usort($bands, function ($a, $b) { return $b[0] <=> $a[0]; });
    $offer = $set['offer_mar_may'];
    $inOffer = $start !== null && in_array((int)substr($start, 5, 2), array_map('intval', $offer['months'] ?? []), true);
    $reasons = []; $review = []; $band = null; $isOffer = false;
    foreach ($bands as $b) if ($mr >= (float)$b[0]) { $band = $b; break; }
    $lodgeTxt = $full ? 'our lodges at full price' : ($o['condition'] ? 'our lodges below the minimum price' : 'not all nights in our lodges');
    if ($band) {
        $rate = (float)($full ? $band[1] : $band[2]);
        $reasons[] = 'markup ' . $m . '% (band ' . $band[0] . '%+), ' . $lodgeTxt . ' → ' . $rate . '%';
    } elseif ($inOffer && $mr >= (float)$offer['from_markup']) {
        $rate = (float)$offer['rate']; $isOffer = true;
        $reasons[] = 'markup ' . $m . '%, safari starting ' . $start . ' (March–May offer) → ' . $rate . '%';
    } else {
        $rate = 0.0;
        $low = $bands ? end($bands)[0] : 0;
        $reasons[] = 'markup ' . $m . '% below ' . $low . '%' . ($inOffer ? ' and ' . $offer['from_markup'] . '%' : ($start ? ' outside March–May' : ''))
                   . ': no commission';
    }
    // The lodge column matters only when the two columns differ.
    $matters = $band && (float)$band[1] !== (float)$band[2];
    foreach ($o['nights'] as $n) if ($n['below']) $reasons[] = 'below the minimum: ' . ($n['date'] ?: '?') . ' ' . $n['hotel'] . ' ' . $n['pp'] . ' pp < ' . $n['min_pp'];
    if ($matters) {
        foreach ($o['ai_low'] as $x) $review[] = 'Orangi River AI below the minimum: ' . $x;
        foreach ($o['uncertain'] as $x) $review[] = $x;
    }
    if ($o['trek_nights']) {
        if ($o['trek_nights'] === count($calc['nights'])) { $rate = (float)$set['trekking_rate']; $reasons[] = 'trekking → ' . $rate . '%'; }
        else $review[] = 'trekking + safari: ' . $set['trekking_rate'] . '% on the trekking part, the rest by the table — set the amount';
    }
    return ['rate' => $rate, 'reasons' => $reasons, 'review' => $review, 'band' => $band ? $band[0] : null, 'offer' => $isOffer,
            'orangi' => ['condition' => $o['condition'], 'special' => $o['special'], 'full_price' => $full, 'nights' => $o['nights'], 'trek_nights' => $o['trek_nights']]];
}

/**
 * Proposal for a seller line. $calc = cl_calc_read() result or null (not read). Returns rate (null = unknown),
 * status proposed|to_review, reasons[], snap (markup, Orangi, …).
 */
function cl_seller_proposal(PDO $db, array $ben, array $r, ?array $calc, array $money): array {
    $set = cl_settings($db);
    $reasons = []; $review = []; $rate = null;
    $snap = ['rule' => $ben['rule'], 'calc_read' => $calc !== null && empty($calc['group']), 'confirmation_date' => $r['confirmation_date'] ?? null];
    $conf = (string)($r['confirmation_date'] ?? '') ?: date('Y-m-d');
    // Italian and foreign agencies follow the same rules since 7 Dec 2026 (no foreign-agency exclusion).
    if ($money['mixed'] || $money['currency'] !== 'USD') $review[] = 'invoice in ' . ($money['mixed'] ? 'several currencies' : $money['currency']) . ': check the base';
    $m = null;
    if ($calc === null) $review[] = 'Calc not read: set the rate by hand';
    elseif (!empty($calc['group'])) $review[] = 'group Calc (RECAP): set the rate by hand';
    else {
        if (!empty($calc['several_pax_sheets'])) $review[] = 'Calc has several pax sheets';
        $mk = cl_calc_markup($calc, $set);
        $m = $mk['markup'];
        $snap += ['markup' => $m, 'markup_from' => $mk['from'], 'manual_price' => $mk['manual_price'], 'calc_total' => $mk['calc_total']];
        if ($m === null) $review[] = 'markup not found in the Calc (D1)';
        if ($mk['manual_price']) $review[] = 'price lowered by hand: effective markup ' . $m . '% (F10 / B7 − 1)';
    }
    $table = in_array($ben['rule'], ['orangi', 'agustin'], true);
    if (!$table && $m !== null && $m < (float)$set['min_markup'] - 0.05) {
        $reasons[] = 'markup ' . $m . '% < ' . $set['min_markup'] . '%: no commission';
        $rate = 0.0;
    } elseif ($ben['rule'] === 'manual') {
        $review[] = 'no rate rule for ' . $ben['name'] . ': set the rate';
    } elseif ($ben['rule'] === 'scale' && $m !== null) {
        if (!empty($r['date_received']) && substr((string)$r['date_received'], 0, 10) < $set['scale_from']) {
            $isAgency = !empty($r['agency_id']) && stripos((string)$r['practice_code'], 'Drct') === false;
            $rate = (float)$set['scale_old'][$isAgency ? 'agency' : 'direct'];
            $reasons[] = 'request before ' . $set['scale_from'] . ': old rule, ' . ($isAgency ? 'agency' : 'direct client') . ' ' . $rate . '%';
        } else {
            $rate = 0.0;
            foreach ($set['scale'] as $s) if ($m >= (float)$s[0] - 0.05) { $rate = (float)$s[1]; break; }
            $reasons[] = 'markup ' . $m . '% → ' . $rate . '%';
        }
    } elseif ($ben['rule'] === 'orangi' && $m !== null) {
        $t = cl_table_rate($calc, $set, $m, cl_safari_start($calc, $r), $conf);
        $rate = $t['rate'];
        $snap['orangi'] = $t['orangi'];
        $snap += ['band' => $t['band'], 'offer_mar_may' => $t['offer']];
        $reasons = array_merge($reasons, $t['reasons']);
        $review = array_merge($review, $t['review']);
    } elseif ($ben['rule'] === 'agustin') {
        $rate = 0.0;   // cl_agustin_recount() sets table_rate from his (free_first + 1)-th booking with deposit in the month
        $reasons[] = 'Agustin: nothing for the first ' . $set['agustin']['free_first'] . ' bookings with deposit in the month, then the seller table';
        if ($m !== null) {
            $t = cl_table_rate($calc, $set, $m, cl_safari_start($calc, $r), $conf);
            $snap['orangi'] = $t['orangi'];
            $snap += ['table_rate' => $t['rate'], 'table_reasons' => $t['reasons'], 'table_review' => $t['review'], 'band' => $t['band'], 'offer_mar_may' => $t['offer']];
            $reasons[] = 'from the ' . ((int)$set['agustin']['free_first'] + 1) . 'th: ' . implode('; ', $t['reasons']);
        }
    }
    $status = $review ? 'to_review' : 'proposed';
    return ['rate' => $rate, 'status' => $status, 'reasons' => array_merge($reasons, $review), 'snap' => $snap + ['review' => $review]];
}

// ── Lines ───────────────────────────────────────────────────────────────────

function cl_line(PDO $db, int $id): ?array {
    cl_schema($db);
    $st = $db->prepare("SELECT * FROM commission_lines WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function cl_line_allocated(PDO $db, int $lineId): float {
    $st = $db->prepare("SELECT COALESCE(SUM(a.amount),0) FROM commission_payment_alloc a JOIN commission_payments p ON p.id = a.payment_id
                        WHERE a.line_id = ? AND p.cancelled_at IS NULL");
    $st->execute([$lineId]);
    return round((float)$st->fetchColumn(), 2);
}

function cl_json($v): array { $a = json_decode((string)$v, true); return is_array($a) ? $a : []; }

/** Insert a line (uniq_key collision → the existing id). Returns the id. */
function cl_line_insert(PDO $db, array $f): int {
    $now = date('Y-m-d H:i:s');
    $f += ['request_id' => null, 'currency' => 'USD', 'base' => null, 'rate' => null, 'amount' => 0, 'manual_amount' => 0, 'proposal_json' => null,
           'status' => 'proposed', 'approved_by' => null, 'approved_at' => null, 'note' => null, 'pay_state' => 'waiting', 'payable_from' => null,
           'period' => null, 'period_fixed' => 0, 'no_comm_on_penalty' => 1, 'cancelled' => 0, 'parent_line_id' => null, 'uniq_key' => null];
    if ($f['uniq_key']) {
        $st = $db->prepare("SELECT id FROM commission_lines WHERE uniq_key = ?");
        $st->execute([$f['uniq_key']]);
        if ($id = (int)$st->fetchColumn()) return $id;
    }
    $cols = ['beneficiary_id', 'request_id', 'kind', 'currency', 'base', 'rate', 'amount', 'manual_amount', 'proposal_json', 'status', 'approved_by',
             'approved_at', 'note', 'pay_state', 'payable_from', 'period', 'period_fixed', 'no_comm_on_penalty', 'cancelled', 'parent_line_id', 'uniq_key'];
    $vals = [];
    foreach ($cols as $c) $vals[] = is_array($f[$c]) ? json_encode($f[$c], JSON_UNESCAPED_UNICODE) : $f[$c];
    $db->prepare("INSERT INTO commission_lines (" . implode(',', $cols) . ", created_at, updated_at) VALUES (" . str_repeat('?,', count($cols)) . "?, ?)")
       ->execute(array_merge($vals, [$now, $now]));
    return (int)$db->lastInsertId();
}

function cl_line_update(PDO $db, int $id, array $f): void {
    if (!$f) return;
    $set = []; $vals = [];
    foreach ($f as $k => $v) { $set[] = "$k = ?"; $vals[] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v; }
    $vals[] = date('Y-m-d H:i:s'); $vals[] = $id;
    $db->prepare("UPDATE commission_lines SET " . implode(', ', $set) . ", updated_at = ? WHERE id = ?")->execute($vals);
}

/** Request row with its agency name. */
function cl_request_row(PDO $db, int $rid): ?array {
    $st = $db->prepare("SELECT r.*, a.nome AS agency_name FROM requests r LEFT JOIN agencies a ON a.id = r.agency_id WHERE r.id = ?");
    $st->execute([$rid]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Booking confirmed: the seller line (rate from the Calc) and one line per referrer of the frozen split.
 * $calcPath: local xlsx of the Calc (null → fetched from Dropbox when $token + $folderPath are given).
 * Never throws: returns a short summary for the confirm result (admin only reads it).
 */
function cl_on_confirm(PDO $db, int $rid, ?string $token = null, ?string $folderPath = null, ?string $calcPath = null): array {
    try {
        cl_schema($db);
        $r = cl_request_row($db, $rid);
        if (!$r) return ['ok' => false];
        // Provisional booking (folder _PROVISIONAL, sales_service.php): not sold, no line yet — cl_provisional_sync()
        // makes them when the folder leaves _PROVISIONAL (the audit row is its marker).
        require_once __DIR__ . '/sales_service.php';
        if (sales_is_provisional($r, $db)) {
            cl_audit($db, 'confirm_skipped_provisional', ['request_id' => $rid], ['folder' => $r['practice_code']]);
            return ['ok' => true, 'lines' => [], 'provisional' => true];
        }
        $money = cl_request_money($db, $rid);
        $made = [];
        $ben = !empty($r['agent_id']) ? cl_beneficiary_for_agent($db, (int)$r['agent_id']) : null;
        if ($ben) {
            $calc = null; $tmp = null;
            try {
                if ($calcPath === null && $token && $folderPath) {
                    require_once __DIR__ . '/safari_check.php';
                    $calcPath = $tmp = sc_fetch_calc_xlsx($token, $folderPath);
                }
                if ($calcPath) $calc = cl_calc_read($calcPath);
            } catch (Throwable $e) { error_log('cl_on_confirm calc ' . $rid . ': ' . $e->getMessage()); }
            if ($tmp) @unlink($tmp);
            $p = cl_seller_proposal($db, $ben, $r, $calc, $money);
            $snap = $p['snap'] + ['reasons' => $p['reasons'], 'base_at_proposal' => $money['base'], 'seller_at_confirm' => (int)$r['agent_id']];
            $id = cl_line_insert($db, ['beneficiary_id' => $ben['id'], 'request_id' => $rid, 'kind' => 'commission', 'currency' => 'USD',
                                       'base' => $money['base'], 'rate' => $p['rate'],
                                       'amount' => $p['rate'] !== null ? round($money['base'] * $p['rate'] / 100, 2) : 0,
                                       'proposal_json' => $snap, 'status' => $p['status'], 'uniq_key' => 'c:' . $ben['id'] . ':' . $rid]);
            cl_audit($db, 'line_proposed', ['beneficiary_id' => $ben['id'], 'line_id' => $id, 'request_id' => $rid], ['rate' => $p['rate'], 'reasons' => $p['reasons']]);
            $made[] = $ben['name'] . ' ' . ($p['rate'] === null ? '?' : $p['rate'] . '%') . ' (' . $p['status'] . ')';
        }
        $made = array_merge($made, cl_network_lines($db, $r, $money));
        cl_sync_request($db, $rid, 'confirm');
        return ['ok' => true, 'lines' => $made];
    } catch (Throwable $e) {
        error_log('cl_on_confirm ' . $rid . ': ' . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/** Lines for the referrers of the request's split (made once; a referrer no longer in the split → rejected if unpaid). */
function cl_network_lines(PDO $db, array $r, array $money): array {
    $res = comm_resolve($db, $r);
    $made = [];
    $inSplit = [];
    foreach ($res['split'] as $e) {
        $ben = cl_beneficiary_for_referrer($db, (int)$e['referrer_id']);
        if (!$ben) continue;
        $inSplit[$ben['id']] = true;
        $key = 'c:' . $ben['id'] . ':' . (int)$r['id'];
        $st = $db->prepare("SELECT id FROM commission_lines WHERE uniq_key = ?");
        $st->execute([$key]);
        if ($st->fetchColumn()) continue;
        $warn = $res['warning'];
        $status = ($warn || comm_is_cancelled($r)) ? 'to_review' : 'approved';
        $id = cl_line_insert($db, ['beneficiary_id' => $ben['id'], 'request_id' => (int)$r['id'], 'kind' => 'commission', 'currency' => 'USD',
                                   'base' => $money['base'], 'rate' => (float)$e['rate'], 'amount' => round($money['base'] * (float)$e['rate'] / 100, 2),
                                   'proposal_json' => ['rule' => 'network', 'split' => $res['label'], 'split_source' => $res['source'],
                                                       'reasons' => array_values(array_filter(['split ' . $res['label'], $warn])), 'base_at_proposal' => $money['base']],
                                   'status' => $status, 'approved_by' => $status === 'approved' ? 'auto (split)' : null,
                                   'approved_at' => $status === 'approved' ? date('Y-m-d H:i:s') : null, 'uniq_key' => $key]);
        cl_audit($db, 'line_network', ['beneficiary_id' => $ben['id'], 'line_id' => $id, 'request_id' => (int)$r['id']], ['rate' => $e['rate'], 'status' => $status]);
        $made[] = $ben['name'] . ' ' . $e['rate'] . '%';
    }
    // Referrers dropped from the split (Roberto changed it): their unpaid line is rejected.
    $st = $db->prepare("SELECT l.id, l.beneficiary_id FROM commission_lines l JOIN commission_beneficiaries b ON b.id = l.beneficiary_id
                        WHERE l.request_id = ? AND l.kind = 'commission' AND b.kind = 'network' AND l.status <> 'rejected'");
    $st->execute([(int)$r['id']]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        if (isset($inSplit[(int)$l['beneficiary_id']]) || cl_line_allocated($db, (int)$l['id']) != 0.0) continue;
        cl_line_update($db, (int)$l['id'], ['status' => 'rejected', 'note' => 'Not in the commission split any more.']);
        cl_audit($db, 'line_rejected_split', ['line_id' => (int)$l['id'], 'request_id' => (int)$r['id']]);
    }
    return $made;
}

/** Confirmation rolled back: unpaid lines of the request go; a paid one stays, to_review. */
function cl_on_rollback(PDO $db, int $rid): void {
    try {
        cl_schema($db);
        $st = $db->prepare("SELECT id FROM commission_lines WHERE request_id = ? AND kind IN ('commission','clawback')");
        $st->execute([$rid]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if (cl_line_allocated($db, (int)$id) == 0.0) {
                $db->prepare("DELETE FROM commission_lines WHERE id = ?")->execute([(int)$id]);
                cl_audit($db, 'line_deleted_rollback', ['line_id' => (int)$id, 'request_id' => $rid]);
            } else {
                cl_line_update($db, (int)$id, ['status' => 'to_review', 'note' => 'Confirmation rolled back but the commission was already paid.']);
            }
        }
    } catch (Throwable $e) { error_log('cl_on_rollback ' . $rid . ': ' . $e->getMessage()); }
}

/**
 * Provisional bookings (folder _PROVISIONAL, sales_service.php) have no commission lines (6 Dec 2026, Roberto):
 *  - the request is provisional → its unpaid lines go (as on a rollback, audit 'line_deleted_provisional'); a line
 *    already paid stays, to_review;
 *  - it is a sold booking again, had lines removed / skipped for being provisional, and has no line now →
 *    cl_on_confirm() makes them (seller rate re-proposed from the Calc when $token + $folderPath are given).
 * Called after a folder status change (req_update_folder_status(), fs_rename_record(): they re-read the folder history
 * first, sales_prov_history($db, true)) and by the nightly cl_cron()
 * for renames done elsewhere. Returns a short summary or null when nothing changed. Never throws.
 */
function cl_provisional_sync(PDO $db, int $rid, ?string $token = null, ?string $folderPath = null): ?string {
    try {
        cl_schema($db);
        require_once __DIR__ . '/sales_service.php';
        $r = cl_request_row($db, $rid);
        if (!$r) return null;
        $st = $db->prepare("SELECT id FROM commission_lines WHERE request_id = ? AND kind IN ('commission','clawback')");
        $st->execute([$rid]);
        $lines = $st->fetchAll(PDO::FETCH_COLUMN);
        if (sales_is_provisional($r, $db)) {
            if (!$lines) return null;
            $gone = 0;
            foreach ($lines as $id) {
                if (cl_line_allocated($db, (int)$id) == 0.0) {
                    $db->prepare("DELETE FROM commission_lines WHERE id = ?")->execute([(int)$id]);
                    cl_audit($db, 'line_deleted_provisional', ['line_id' => (int)$id, 'request_id' => $rid], ['folder' => $r['practice_code']]);
                    $gone++;
                } else {
                    cl_line_update($db, (int)$id, ['status' => 'to_review', 'note' => 'Booking provisional again (_PROVISIONAL, or no payment tag since) but the commission was already paid.']);
                }
            }
            return $gone ? $gone . ' commission line(s) removed: booking provisional' : null;
        }
        if ($lines || ($r['status'] ?? '') !== 'Booked') return null;
        $mk = $db->prepare("SELECT 1 FROM commission_audit WHERE request_id = ? AND action IN ('line_deleted_provisional','confirm_skipped_provisional') LIMIT 1");
        $mk->execute([$rid]);
        if (!$mk->fetchColumn()) return null;
        $res = cl_on_confirm($db, $rid, $token, $folderPath);
        cl_audit($db, 'lines_after_provisional', ['request_id' => $rid], ['lines' => $res['lines'] ?? [], 'folder' => $r['practice_code']]);
        return !empty($res['lines']) ? 'commission lines made (left _PROVISIONAL): ' . implode(', ', $res['lines']) : null;
    } catch (Throwable $e) {
        error_log('cl_provisional_sync ' . $rid . ': ' . $e->getMessage());
        return null;
    }
}

/** Seller changed on a confirmed booking: the commission does not move (Roberto) — the seller's line goes to_review. */
function cl_on_reassign(PDO $db, int $rid, int $fromAgent, int $toAgent): void {
    try {
        cl_schema($db);
        $st = $db->prepare("SELECT l.id, l.note, l.proposal_json FROM commission_lines l JOIN commission_beneficiaries b ON b.id = l.beneficiary_id
                            WHERE l.request_id = ? AND l.kind = 'commission' AND b.kind = 'seller' AND l.status <> 'rejected'");
        $st->execute([$rid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $p = cl_json($l['proposal_json']);
            $p['review'][] = 'seller changed (agent ' . $fromAgent . ' → ' . $toAgent . '): whoever takes over gets no commission';
            cl_line_update($db, (int)$l['id'], ['status' => 'to_review', 'proposal_json' => $p]);
            cl_audit($db, 'seller_changed', ['line_id' => (int)$l['id'], 'request_id' => $rid], ['from' => $fromAgent, 'to' => $toAgent]);
        }
    } catch (Throwable $e) { error_log('cl_on_reassign ' . $rid . ': ' . $e->getMessage()); }
}

/**
 * Bring every line of a request up to date (base, cancellation, clawback, deposit, period, pay state) and
 * re-allocate the beneficiaries' payments. Called from sync_request_value() (every payment / invoice / credit note),
 * folder status changes, status Cancelled and the nightly sweep. Cheap when the request has no line. Never throws.
 */
function cl_sync_request(PDO $db, int $rid, string $why = ''): void {
    try {
        // Cheap exit (this runs after every invoice change): no ledger table yet, or no line for the request.
        try {
            $q = $db->prepare("SELECT 1 FROM commission_lines WHERE request_id = ? LIMIT 1");
            $q->execute([$rid]);
            if (!$q->fetchColumn()) return;
        } catch (PDOException $e) { return; }
        cl_schema($db);
        $st = $db->prepare("SELECT l.*, b.kind AS ben_kind, b.rule, b.cadence, b.basis FROM commission_lines l
                            JOIN commission_beneficiaries b ON b.id = l.beneficiary_id WHERE l.request_id = ? AND l.kind = 'commission'");
        $st->execute([$rid]);
        $lines = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$lines) return;
        $r = cl_request_row($db, $rid);
        if (!$r) return;
        $money = cl_request_money($db, $rid);
        $set = cl_settings($db);
        $cancelled = comm_is_cancelled($r);
        $deposit = $money['first_paid'];
        $touched = [];
        foreach ($lines as $l) {
            if ($l['rule'] === 'agustin') { cl_agustin_recount($db, (int)$l['beneficiary_id'], substr((string)$r['confirmation_date'], 0, 7)); }
        }
        // Re-read after the Agustin recount (rates may have changed).
        $st->execute([$rid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $id = (int)$l['id'];
            $p = cl_json($l['proposal_json']);
            $upd = [];
            $review = [];
            // Deposit: first payment, or a payment tag on the folder (date = first time seen).
            $dep = $deposit;
            if (!$dep && cl_folder_has_deposit($r)) $dep = $p['deposit_seen_at'] ?? ($p['deposit_seen_at'] = date('Y-m-d'));
            $base = $cancelled ? $money['kept'] : $money['base'];
            if ((string)$l['base'] === '' || abs((float)$l['base'] - $base) >= 0.005) $upd['base'] = $base;
            // Base moved > 1 % after approval → to_review (amount still follows unless set by hand).
            $ref = isset($p['base_at_approval']) ? (float)$p['base_at_approval'] : null;
            if ($l['status'] === 'approved' && !$cancelled && $ref !== null && $ref > 0 && abs($base - $ref) / $ref * 100 > (float)$set['base_change_review']) {
                $review[] = 'base changed from ' . number_format($ref, 2) . ' to ' . number_format($base, 2) . ' after approval';
                $p['base_at_approval'] = $base;
            }
            // Calc total vs invoices, once the deposit is in (sellers).
            if ($l['ben_kind'] === 'seller' && $dep && empty($p['calc_check_done']) && !empty($p['calc_total'])) {
                $p['calc_check_done'] = true;
                if ($money['base'] > 0 && abs((float)$p['calc_total'] - $money['base']) / $money['base'] * 100 > 1) {
                    $review[] = 'Calc total ' . number_format((float)$p['calc_total'], 2) . ' ≠ invoices ' . number_format($money['base'], 2);
                }
            }
            if ($money['mixed'] || $money['currency'] !== 'USD') {
                if (empty($p['currency_warned'])) { $review[] = 'invoices in ' . ($money['mixed'] ? 'several currencies' : $money['currency']) . ': the amount is not USD'; $p['currency_warned'] = true; }
            }
            // Cancellation: first time seen → to_review; penalty flag decides the commission.
            if ($cancelled && !(int)$l['cancelled']) {
                $upd['cancelled'] = 1;
                $review[] = 'cancelled: penalty kept ' . number_format($money['kept'], 2) . ' — tick off "No commission on the penalty" if it is commissionable';
            } elseif (!$cancelled && (int)$l['cancelled']) {
                $upd['cancelled'] = 0;
            }
            $rate = $l['rate'] !== null ? (float)$l['rate'] : null;
            $target = (int)$l['manual_amount'] ? (float)$l['amount'] : ($rate !== null ? round($base * $rate / 100, 2) : 0.0);
            if ($cancelled && (int)$l['no_comm_on_penalty']) $target = 0.0;
            if (in_array($l['status'], ['rejected'], true)) $target = 0.0;
            $alloc = cl_line_allocated($db, $id);
            $clawKey = 'cb:' . $id;
            if ($alloc > $target + 0.005) {
                // Already paid more than now due: the paid amount stays on this line, the difference is a clawback.
                $amount = $alloc;
                cl_clawback_set($db, $l, $clawKey, round($target - $alloc, 2), $p);
            } else {
                $amount = $target;
                cl_clawback_set($db, $l, $clawKey, 0.0, $p);
            }
            if (abs((float)$l['amount'] - $amount) >= 0.005) $upd['amount'] = $amount;
            // Maturity: sellers / basis deposit = deposit date; basis travel = start date.
            $from = ($l['ben_kind'] === 'network' && $l['basis'] === 'travel') ? ($r['start_date'] ?: null) : $dep;
            if ((string)$l['payable_from'] !== (string)$from) $upd['payable_from'] = $from;
            if (!(int)$l['period_fixed']) {
                $per = cl_period_of($from, $l['cadence']);
                if ((string)$l['period'] !== (string)$per) $upd['period'] = $per;
            }
            if ($review) {
                $p['review'] = array_values(array_unique(array_merge($p['review'] ?? [], $review)));
                if (in_array($l['status'], ['proposed', 'approved'], true)) $upd['status'] = 'to_review';
            }
            if (json_encode($p) !== json_encode(cl_json($l['proposal_json']))) $upd['proposal_json'] = $p;
            if ($upd) {
                cl_line_update($db, $id, $upd);
                cl_audit($db, 'line_sync', ['line_id' => $id, 'request_id' => $rid, 'beneficiary_id' => (int)$l['beneficiary_id']],
                         ['why' => $why] + array_diff_key($upd, ['proposal_json' => 1]) + ($review ? ['review' => $review] : []));
            }
            $touched[(int)$l['beneficiary_id']] = true;
        }
        foreach (array_keys($touched) as $bid) cl_reallocate($db, $bid);
    } catch (Throwable $e) {
        error_log('cl_sync_request ' . $rid . ': ' . $e->getMessage());
    }
}

/** Create / update / drop the clawback of a line ($amount ≤ 0; 0 = none). A recovered clawback is never deleted. */
function cl_clawback_set(PDO $db, array $parent, string $key, float $amount, array $parentProposal): void {
    $st = $db->prepare("SELECT * FROM commission_lines WHERE uniq_key = ?");
    $st->execute([$key]);
    $cb = $st->fetch(PDO::FETCH_ASSOC);
    if (!$cb) {
        if ($amount > -0.005) return;
        $id = cl_line_insert($db, ['beneficiary_id' => (int)$parent['beneficiary_id'], 'request_id' => $parent['request_id'], 'kind' => 'clawback',
                                   'currency' => $parent['currency'], 'amount' => $amount, 'status' => 'approved', 'approved_by' => 'auto (cancellation)',
                                   'approved_at' => date('Y-m-d H:i:s'), 'pay_state' => 'payable', 'payable_from' => date('Y-m-d'),
                                   'period' => cl_period_of(date('Y-m-d'), $parent['cadence'] ?? 'monthly'), 'parent_line_id' => (int)$parent['id'],
                                   'proposal_json' => ['reasons' => ['cancelled after payment: ' . number_format(-$amount, 2) . ' to recover']],
                                   'uniq_key' => $key]);
        cl_audit($db, 'clawback', ['line_id' => $id, 'request_id' => $parent['request_id'], 'beneficiary_id' => (int)$parent['beneficiary_id']], ['amount' => $amount]);
        return;
    }
    if (abs((float)$cb['amount'] - $amount) < 0.005) return;
    $rec = cl_line_allocated($db, (int)$cb['id']);
    if ($amount > -0.005 && abs($rec) < 0.005) {
        $db->prepare("DELETE FROM commission_lines WHERE id = ?")->execute([(int)$cb['id']]);
        cl_audit($db, 'clawback_removed', ['line_id' => (int)$cb['id'], 'request_id' => $parent['request_id']]);
        return;
    }
    cl_line_update($db, (int)$cb['id'], ['amount' => $amount]);
    cl_audit($db, 'clawback_changed', ['line_id' => (int)$cb['id'], 'request_id' => $parent['request_id']], ['from' => (float)$cb['amount'], 'to' => $amount]);
}

/**
 * Agustin's bookings confirmed in $month (YYYY-MM): ordered by confirmation date, those with a deposit get a position;
 * from the (free_first + 1)-th on the rate is the seller table's (proposal table_rate), before 0. A line whose rate
 * changes after approval → to_review.
 */
function cl_agustin_recount(PDO $db, int $benId, string $month): void {
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) return;
    $ben = cl_beneficiaries($db)[$benId] ?? null;
    if (!$ben || empty($ben['agent_id'])) return;
    $set = cl_settings($db)['agustin'];
    $st = $db->prepare("SELECT id, practice_code, group_folder, confirmation_date FROM requests
                        WHERE agent_id = ? AND confirmation_date BETWEEN ? AND ? AND status IN ('Booked','Cancelled') ORDER BY confirmation_date, id");
    $st->execute([(int)$ben['agent_id'], $month . '-01', date('Y-m-t', strtotime($month . '-01'))]);
    $pos = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $m = cl_request_money($db, (int)$r['id']);
        $dep = $m['first_paid'] || cl_folder_has_deposit($r);
        $l = $db->prepare("SELECT * FROM commission_lines WHERE uniq_key = ?");
        $l->execute(['c:' . $benId . ':' . (int)$r['id']]);
        $line = $l->fetch(PDO::FETCH_ASSOC);
        if ($dep) $pos++;
        if (!$line || (int)$line['manual_amount']) continue;
        $p = cl_json($line['proposal_json']);
        $counts = $dep && $pos > (int)$set['free_first'];
        $label = $dep ? $pos . '° in ' . date('F Y', strtotime($month . '-01')) . ' (confirmed ' . date('j M', strtotime($r['confirmation_date'])) . ')'
                      : 'deposit not received: not counted yet';
        $upd = [];
        if (($p['position'] ?? null) !== $label) { $p['position'] = $label; $upd['proposal_json'] = $p; }
        // From the (free_first + 1)-th: the seller table rate worked out at the proposal (cl_table_rate()).
        $tableRate = isset($p['table_rate']) && $p['table_rate'] !== null ? (float)$p['table_rate'] : null;
        if ($counts) {
            $notes = $tableRate === null ? ['beyond the first ' . (int)$set['free_first'] . ': table rate unknown (Calc not read, or line made before 7 Dec 2026) — set the rate']
                                         : (array)($p['table_review'] ?? []);
            $new = array_values(array_diff($notes, (array)($p['review'] ?? [])));
            if ($new) {
                $p['review'] = array_merge((array)($p['review'] ?? []), $new);
                $upd['proposal_json'] = $p;
                if ($line['status'] === 'proposed') $upd['status'] = 'to_review';
            }
            if ($tableRate === null) { if ($upd) cl_line_update($db, (int)$line['id'], $upd); continue; }
        }
        $rate = $counts ? $tableRate : 0.0;
        if ($line['rate'] === null || abs((float)$line['rate'] - $rate) > 0.0001) {
            $upd['rate'] = $rate;
            if ($line['status'] === 'approved') {
                $p['review'][] = 'Agustin rate changed to ' . $rate . '% (' . $label . ')';
                $upd['proposal_json'] = $p; $upd['status'] = 'to_review';
            }
        }
        if ($upd) cl_line_update($db, (int)$line['id'], $upd);
    }
}

// ── Fixed fees ──────────────────────────────────────────────────────────────

/** Fixed-fee lines of every period from fixed_from up to today's (idempotent). Returns the lines made. */
function cl_fixed_run(PDO $db, ?string $today = null, bool $dryRun = false): array {
    cl_schema($db);
    $today = $today ?: date('Y-m-d');
    $made = [];
    foreach (cl_beneficiaries($db, false) as $b) {
        if ($b['fixed_amount'] === null || !$b['fixed_every']) continue;
        $cad = $b['fixed_every'] === 'semester' ? 'semester' : 'monthly';
        $p = cl_period_of($b['fixed_from'] ?: $today, $cad);
        $last = cl_period_of($today, $cad);
        for ($i = 0; $p !== null && $i < 60; $i++, $p = cl_period_next($p)) {
            $key = 'f:' . $b['id'] . ':' . $p;
            $st = $db->prepare("SELECT id FROM commission_lines WHERE uniq_key = ?");
            $st->execute([$key]);
            if (!$st->fetchColumn()) {
                $made[] = ['beneficiary' => $b['name'], 'period' => $p, 'amount' => (float)$b['fixed_amount'], 'currency' => $b['fixed_currency'] ?: 'USD'];
                if (!$dryRun) {
                    $id = cl_line_insert($db, ['beneficiary_id' => $b['id'], 'kind' => 'fixed', 'currency' => $b['fixed_currency'] ?: 'USD',
                                               'amount' => (float)$b['fixed_amount'], 'status' => 'approved', 'approved_by' => 'auto (fixed fee)',
                                               'approved_at' => date('Y-m-d H:i:s'), 'pay_state' => 'payable', 'payable_from' => cl_period_range($p)[0],
                                               'period' => $p, 'note' => $b['fixed_label'], 'uniq_key' => $key,
                                               'proposal_json' => ['reasons' => [($b['fixed_label'] ?: 'Fixed fee') . ' ' . $p]]]);
                    cl_audit($db, 'fixed_line', ['beneficiary_id' => $b['id'], 'line_id' => $id], ['period' => $p]);
                }
            }
            if ($p === $last) break;
        }
        if (!$dryRun) cl_reallocate($db, $b['id']);
    }
    return $made;
}

/** "Rinvia al periodo successivo": a fixed line (unpaid) moves to the next period. */
function cl_fixed_postpone(PDO $db, int $lineId, string $note, bool $dryRun = false): array {
    $l = cl_line($db, $lineId);
    if (!$l || $l['kind'] !== 'fixed') return ['ok' => false, 'error' => 'Line ' . $lineId . ' is not a fixed fee.'];
    if (cl_line_allocated($db, $lineId) != 0.0) return ['ok' => false, 'error' => 'Already (partly) paid: cannot be postponed.'];
    $next = cl_period_next((string)$l['period']);
    $out = ['ok' => true, 'error' => null, 'line_id' => $lineId, 'from' => $l['period'], 'to' => $next];
    if ($dryRun) return $out;
    cl_line_update($db, $lineId, ['period' => $next, 'period_fixed' => 1, 'payable_from' => cl_period_range($next)[0],
                                  'note' => trim(($l['note'] ? $l['note'] . ' · ' : '') . 'rinviato da ' . $l['period'] . ($note !== '' ? ': ' . $note : ''))]);
    cl_audit($db, 'fixed_postpone', ['line_id' => $lineId, 'beneficiary_id' => (int)$l['beneficiary_id']], ['from' => $l['period'], 'to' => $next, 'note' => $note]);
    cl_refresh_pay_states($db, (int)$l['beneficiary_id']);
    return $out;
}

// ── Roberto's actions ───────────────────────────────────────────────────────

/**
 * Change a line: rate, amount (manual; null = back to rate × base), status, note, no_comm_on_penalty, period (fixed / opening).
 * Approving stores who / when and the base at approval. Returns ok, error, line (after), changes.
 */
function cl_line_set(PDO $db, int $lineId, array $f, bool $dryRun = false): array {
    $l = cl_line($db, $lineId);
    if (!$l) return ['ok' => false, 'error' => 'Line ' . $lineId . ' not found.'];
    $upd = []; $p = cl_json($l['proposal_json']);
    if (array_key_exists('rate', $f) && $f['rate'] !== null && $f['rate'] !== '') {
        if (!is_numeric($f['rate']) || (float)$f['rate'] < 0 || (float)$f['rate'] > 30) return ['ok' => false, 'error' => 'rate must be 0–30 (%).'];
        $upd['rate'] = round((float)$f['rate'], 3);
        if (!array_key_exists('amount', $f)) { $upd['manual_amount'] = 0; if ($l['base'] !== null) $upd['amount'] = round((float)$l['base'] * $upd['rate'] / 100, 2); }
    }
    if (array_key_exists('amount', $f)) {
        if ($f['amount'] === null || $f['amount'] === '') { $upd['manual_amount'] = 0; }
        elseif (!is_numeric($f['amount'])) return ['ok' => false, 'error' => 'amount must be a number.'];
        else { $upd['amount'] = round((float)$f['amount'], 2); $upd['manual_amount'] = in_array($l['kind'], ['commission'], true) ? 1 : 0; }
    }
    if (isset($f['status']) && $f['status'] !== '') {
        if (!in_array($f['status'], CL_STATUSES, true)) return ['ok' => false, 'error' => 'status: ' . implode(' | ', CL_STATUSES) . '.'];
        $upd['status'] = $f['status'];
        if ($f['status'] === 'approved') {
            $upd['approved_by'] = cl_actor(); $upd['approved_at'] = date('Y-m-d H:i:s');
            $p['base_at_approval'] = (float)$l['base'];
            $p['review_cleared'] = $p['review'] ?? [];
            unset($p['review']);
            $upd['proposal_json'] = $p;
        } elseif ($l['status'] === 'approved') {
            $upd['approved_by'] = null; $upd['approved_at'] = null;   // back to proposed / on hold: no longer "approved by …"
        }
        if ($f['status'] === 'rejected' && !array_key_exists('amount', $f)) { $upd['amount'] = 0; $upd['manual_amount'] = 1; }
    }
    if (array_key_exists('note', $f) && $f['note'] !== null) $upd['note'] = mb_substr(trim((string)$f['note']), 0, 1000) ?: null;
    if (array_key_exists('no_comm_on_penalty', $f) && $f['no_comm_on_penalty'] !== null && $f['no_comm_on_penalty'] !== '') {
        $upd['no_comm_on_penalty'] = $f['no_comm_on_penalty'] && $f['no_comm_on_penalty'] !== 'false' ? 1 : 0;
    }
    if (!empty($f['period'])) {
        if (!cl_period_range((string)$f['period'])) return ['ok' => false, 'error' => 'period: 2026-11 / 2026-Q4 / 2026-H2.'];
        $upd['period'] = (string)$f['period']; $upd['period_fixed'] = 1;
        if (in_array($l['kind'], ['fixed', 'opening', 'adjustment'], true)) $upd['payable_from'] = cl_period_range((string)$f['period'])[0];
    }
    $changes = [];
    foreach ($upd as $k => $v) if ($k !== 'proposal_json' && (string)$v !== (string)$l[$k]) $changes[$k] = ['from' => $l[$k], 'to' => $v];
    if ($dryRun || !$upd) return ['ok' => true, 'error' => null, 'line' => cl_line_out($db, array_merge($l, $upd)), 'changes' => $changes];
    cl_line_update($db, $lineId, $upd);
    cl_audit($db, 'line_set', ['line_id' => $lineId, 'beneficiary_id' => (int)$l['beneficiary_id'], 'request_id' => $l['request_id']],
             $changes + (isset($f['reason']) ? ['reason' => (string)$f['reason']] : []));
    if ($l['request_id'] && $l['kind'] === 'commission') cl_sync_request($db, (int)$l['request_id'], 'line_set');
    else cl_reallocate($db, (int)$l['beneficiary_id']);
    return ['ok' => true, 'error' => null, 'line' => cl_line_out($db, cl_line($db, $lineId)), 'changes' => $changes];
}

/** Approve several lines (rate as it is). Returns ok, approved[], errors[]. */
function cl_approve(PDO $db, array $ids, string $note = '', bool $dryRun = false): array {
    $out = ['ok' => true, 'approved' => [], 'errors' => []];
    foreach (array_unique(array_map('intval', $ids)) as $id) {
        $l = cl_line($db, $id);
        if (!$l) { $out['errors'][] = $id . ': not found'; continue; }
        if ($l['kind'] === 'commission' && $l['rate'] === null && !(int)$l['manual_amount']) { $out['errors'][] = $id . ': no rate — set it first'; continue; }
        $f = ['status' => 'approved'];
        if ($note !== '') $f['note'] = trim(($l['note'] ? $l['note'] . ' · ' : '') . $note);
        $r = cl_line_set($db, $id, $f, $dryRun);
        if ($r['ok']) $out['approved'][] = $r['line']; else $out['errors'][] = $id . ': ' . $r['error'];
    }
    return $out;
}

/** Opening balance / adjustment / commission line, payable from its period start (commission with a rate: from the deposit).
 *  Status 'proposed' (Roberto approves it) unless $f['approve'] is true (5 Dec 2026: lines added by the agent were approved at once). */
function cl_line_add(PDO $db, array $f, bool $dryRun = false): array {
    $ben = cl_beneficiary($db, $f['beneficiary'] ?? ($f['beneficiary_id'] ?? ''));
    if (!$ben) return ['ok' => false, 'error' => 'beneficiary not found — see commission_beneficiaries.'];
    $kind = (string)($f['kind'] ?? 'opening');
    if (!in_array($kind, ['opening', 'adjustment', 'commission'], true)) return ['ok' => false, 'error' => 'kind: opening | adjustment | commission.'];
    // A commission line with a rate and no amount follows rate × base and matures on the deposit / travel date (cl_sync_request).
    $follow = $kind === 'commission' && isset($f['rate']) && is_numeric($f['rate']) && (!isset($f['amount']) || $f['amount'] === '' || $f['amount'] === null);
    if ($follow) $f['amount'] = 0;
    if (!isset($f['amount']) || !is_numeric($f['amount'])) return ['ok' => false, 'error' => 'amount is required (or, for kind commission, a rate).'];
    $cur = strtoupper((string)($f['currency'] ?? 'USD'));
    $period = (string)($f['period'] ?? cl_period_of(date('Y-m-d'), $ben['cadence']));
    if (!cl_period_range($period)) return ['ok' => false, 'error' => 'period: 2026-11 / 2026-Q4 / 2026-H2.'];
    $rid = !empty($f['request_id']) ? (int)$f['request_id'] : null;
    if ($kind === 'commission' && !$rid) return ['ok' => false, 'error' => 'kind commission needs request_id.'];
    $line = ['beneficiary_id' => $ben['id'], 'request_id' => $rid, 'kind' => $kind, 'currency' => $cur,
             'base' => isset($f['base']) && is_numeric($f['base']) ? round((float)$f['base'], 2) : null,
             'rate' => isset($f['rate']) && is_numeric($f['rate']) ? (float)$f['rate'] : null,
             'amount' => round((float)$f['amount'], 2), 'manual_amount' => $follow ? 0 : 1,
             'status' => !empty($f['approve']) ? 'approved' : 'proposed', 'approved_by' => !empty($f['approve']) ? cl_actor() : null,
             'approved_at' => !empty($f['approve']) ? date('Y-m-d H:i:s') : null, 'note' => mb_substr(trim((string)($f['note'] ?? '')), 0, 1000) ?: null,
             'payable_from' => $follow ? null : (!empty($f['payable_from']) ? (string)$f['payable_from'] : cl_period_range($period)[0]),
             'period' => $follow ? null : $period, 'period_fixed' => $follow ? 0 : 1,
             'no_comm_on_penalty' => isset($f['no_comm_on_penalty']) ? ($f['no_comm_on_penalty'] ? 1 : 0) : 1,
             'proposal_json' => ['reasons' => array_values(array_filter([(string)($f['reason'] ?? '')])), 'source' => (string)($f['source'] ?? 'manual')],
             'uniq_key' => $kind === 'commission' ? 'c:' . $ben['id'] . ':' . $rid : (!empty($f['key']) ? substr('o:' . $f['key'], 0, 60) : null)];
    if ($kind === 'commission') {
        $st = $db->prepare("SELECT id FROM commission_lines WHERE uniq_key = ?");
        $st->execute([$line['uniq_key']]);
        if ($ex = (int)$st->fetchColumn()) return ['ok' => false, 'error' => 'A commission line for this beneficiary and request exists: ' . $ex . ' (use commission_set).'];
    }
    if ($dryRun) return ['ok' => true, 'error' => null, 'line' => $line + ['beneficiary' => $ben['name']]];
    $id = cl_line_insert($db, $line);
    cl_audit($db, 'line_add', ['line_id' => $id, 'beneficiary_id' => $ben['id'], 'request_id' => $rid], ['kind' => $kind, 'amount' => $line['amount'], 'period' => $period]);
    if ($rid && $kind === 'commission') cl_sync_request($db, $rid, 'line_add'); else cl_reallocate($db, $ben['id']);
    return ['ok' => true, 'error' => null, 'line' => cl_line_out($db, cl_line($db, $id))];
}

// ── Payments and allocation ─────────────────────────────────────────────────

/**
 * Record a payment to a beneficiary. $f: amount*, currency*, fx_rate, amount_usd, paid_at, reference, paid_by, note,
 * allocate 'auto' (default, FIFO) | [line ids] (those first, then FIFO). Returns ok, error, payment, allocation[].
 */
function cl_payment_add(PDO $db, array $f, bool $dryRun = false): array {
    $ben = cl_beneficiary($db, $f['beneficiary'] ?? ($f['beneficiary_id'] ?? ''));
    if (!$ben) return ['ok' => false, 'error' => 'beneficiary not found — see commission_beneficiaries.'];
    if (!isset($f['amount']) || !is_numeric($f['amount']) || (float)$f['amount'] <= 0) return ['ok' => false, 'error' => 'amount must be a positive number.'];
    $cur = strtoupper(trim((string)($f['currency'] ?? '')));
    if ($cur === '' || !preg_match('/^[A-Z]{3}$/', $cur)) return ['ok' => false, 'error' => 'currency is required (USD / EUR / TSH).'];
    $amount = round((float)$f['amount'], 2);
    $fx = isset($f['fx_rate']) && is_numeric($f['fx_rate']) && (float)$f['fx_rate'] > 0 ? (float)$f['fx_rate'] : null;
    $usd = isset($f['amount_usd']) && is_numeric($f['amount_usd']) ? round((float)$f['amount_usd'], 2) : cl_fx_to_usd($amount, $cur, $fx);
    $paidAt = (string)($f['paid_at'] ?? '') ?: date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidAt)) return ['ok' => false, 'error' => 'paid_at: YYYY-MM-DD.'];
    $prefer = is_array($f['allocate'] ?? null) ? array_map('intval', $f['allocate']) : [];
    $pay = ['beneficiary_id' => $ben['id'], 'beneficiary' => $ben['name'], 'paid_at' => $paidAt, 'amount' => $amount, 'currency' => $cur, 'fx_rate' => $fx,
            'amount_usd' => $usd, 'reference' => trim((string)($f['reference'] ?? '')) ?: null, 'paid_by' => trim((string)($f['paid_by'] ?? '')) ?: null,
            'note' => trim((string)($f['note'] ?? '')) ?: null];
    $warn = [];
    if ($cur !== 'USD' && $usd === null) $warn[] = 'No fx_rate / amount_usd: the payment can pay only ' . $cur . ' lines.';
    if ($dryRun) {
        $plan = cl_allocation_plan($db, $ben['id'], ['amount' => $amount, 'currency' => $cur, 'amount_usd' => $usd, 'used' => []], $prefer);
        return ['ok' => true, 'error' => null, 'payment' => $pay, 'allocation' => $plan['alloc'], 'unallocated' => $plan['left'], 'warnings' => $warn];
    }
    $db->prepare("INSERT INTO commission_payments (beneficiary_id, paid_at, amount, currency, fx_rate, amount_usd, reference, paid_by, note, created_by, created_at)
                  VALUES (?,?,?,?,?,?,?,?,?,?,?)")
       ->execute([$ben['id'], $paidAt, $amount, $cur, $fx, $usd, $pay['reference'], $pay['paid_by'], $pay['note'], cl_actor(), date('Y-m-d H:i:s')]);
    $pid = (int)$db->lastInsertId();
    cl_audit($db, 'payment_add', ['payment_id' => $pid, 'beneficiary_id' => $ben['id']], $pay);
    $alloc = cl_reallocate($db, $ben['id'], $pid, $prefer);
    return ['ok' => true, 'error' => null, 'payment' => ['id' => $pid] + $pay, 'allocation' => $alloc[$pid] ?? [], 'warnings' => $warn,
            'balance' => cl_balance($db, $ben['id'])];
}

/** Cancel a payment (its allocations go with it). */
function cl_payment_cancel(PDO $db, int $pid, string $reason): array {
    $st = $db->prepare("SELECT * FROM commission_payments WHERE id = ? AND cancelled_at IS NULL");
    $st->execute([$pid]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) return ['ok' => false, 'error' => 'Payment ' . $pid . ' not found or already cancelled.'];
    $db->prepare("UPDATE commission_payments SET cancelled_at = ?, note = CONCAT(COALESCE(note,''), ?) WHERE id = ?")
       ->execute([date('Y-m-d H:i:s'), ' [cancelled: ' . mb_substr($reason, 0, 200) . ']', $pid]);
    $db->prepare("DELETE FROM commission_payment_alloc WHERE payment_id = ?")->execute([$pid]);
    cl_audit($db, 'payment_cancel', ['payment_id' => $pid, 'beneficiary_id' => (int)$p['beneficiary_id']], ['reason' => $reason]);
    cl_reallocate($db, (int)$p['beneficiary_id']);
    return ['ok' => true, 'error' => null];
}

/** Open lines of a beneficiary (approved, matured, |amount − allocated| ≥ 0.01), FIFO by payable_from. */
function cl_open_lines(PDO $db, int $benId): array {
    $st = $db->prepare("SELECT * FROM commission_lines WHERE beneficiary_id = ? AND status = 'approved' AND payable_from IS NOT NULL AND payable_from <= ?
                        ORDER BY payable_from, id");
    $st->execute([$benId, date('Y-m-d')]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $open = round((float)$l['amount'] - cl_line_allocated($db, (int)$l['id']), 2);
        if (abs($open) >= 0.01) { $l['open'] = $open; $out[] = $l; }
    }
    return $out;
}

/**
 * How one payment would spread: clawbacks (negative open lines) first raise what it can pay, then positive open lines
 * FIFO — same currency first, then USD lines by its amount_usd. $pay: amount, currency, amount_usd, used [cur => used].
 * Returns alloc [{line_id, amount (line currency)}], left (in payment currency).
 */
function cl_allocation_plan(PDO $db, int $benId, array $pay, array $prefer = []): array {
    $lines = cl_open_lines($db, $benId);
    $frac = 1.0 - (float)($pay['used_frac'] ?? 0.0);   // capacity left, as a fraction of the payment
    $alloc = [];
    if ($prefer) {
        // The lines named by Roberto first (any currency), in his order; then the rest FIFO.
        $first = []; $rest = [];
        foreach ($lines as $l) { if (in_array((int)$l['id'], $prefer, true)) $first[] = $l; else $rest[] = $l; }
        usort($first, function ($a, $b) use ($prefer) { return array_search((int)$a['id'], $prefer, true) <=> array_search((int)$b['id'], $prefer, true); });
        $r1 = cl_alloc_core($first, $pay, $frac);
        $alloc = $r1['alloc']; $frac = $r1['frac']; $lines = $rest;
    }
    $r2 = $frac > 0.00001 ? cl_alloc_core($lines, $pay, $frac) : ['alloc' => [], 'frac' => $frac];
    $frac = $r2['frac'];
    return ['alloc' => array_merge($alloc, $r2['alloc']), 'left' => round(max(0.0, $frac) * (float)$pay['amount'], 2), 'used_frac' => 1.0 - max(0.0, $frac)];
}

/** Allocation of what is left ($frac) of one payment over $lines (open lines, in order). Returns alloc[], frac left. */
function cl_alloc_core(array $lines, array $pay, float $frac): array {
    $cur = $pay['currency'];
    $cap = function ($lineCur) use ($pay, $cur) {
        if ($lineCur === $cur) return (float)$pay['amount'];
        if ($lineCur === 'USD' && $pay['amount_usd'] !== null) return (float)$pay['amount_usd'];
        return 0.0;
    };
    $alloc = [];
    foreach ([true, false] as $sameFirst) {
        // Clawbacks of the currencies this payment can pay add to what it covers.
        $neg = 0.0;
        $pos = [];
        foreach ($lines as $l) {
            $lc = $l['currency'];
            if (($lc === $cur) !== $sameFirst || $cap($lc) <= 0) continue;
            if ($l['open'] < 0) $neg += -$l['open']; else $pos[] = $l;
        }
        if (!$pos && !$neg) continue;
        $lineCur = $sameFirst ? $cur : 'USD';
        if ($cap($lineCur) <= 0) continue;
        $avail = $frac * $cap($lineCur);
        $posTotal = array_sum(array_column($pos, 'open'));
        $negUsed = min($neg, $posTotal);           // a clawback is recovered only against commissions it offsets
        $pool = min($posTotal, $avail + $negUsed);
        $cashUsed = max(0.0, $pool - $negUsed);
        // Record clawbacks recovered (FIFO) up to $negUsed.
        $n = $negUsed;
        foreach ($lines as $l) {
            if ($n <= 0.004) break;
            if ($l['currency'] !== $lineCur || $l['open'] >= 0) continue;
            $take = min($n, -$l['open']);
            $alloc[] = ['line_id' => (int)$l['id'], 'amount' => -round($take, 2), 'currency' => $lineCur, 'kind' => $l['kind']];
            $n -= $take;
        }
        foreach ($pos as $l) {
            if ($pool <= 0.004) break;
            $take = min($pool, $l['open']);
            $alloc[] = ['line_id' => (int)$l['id'], 'amount' => round($take, 2), 'currency' => $lineCur, 'kind' => $l['kind']];
            $pool -= $take;
        }
        $frac -= $cap($lineCur) > 0 ? $cashUsed / $cap($lineCur) : 0;
        $lines = array_values(array_filter($lines, function ($l) use ($lineCur) { return $l['currency'] !== $lineCur; }));
        if ($frac <= 0.00001) break;
    }
    return ['alloc' => $alloc, 'frac' => $frac];
}

/**
 * Spread the beneficiary's payments that still have something left over the open lines (oldest payment first;
 * $firstPid with $prefer first when given). Writes the allocations, refreshes pay states. Returns [payment_id => alloc[]].
 */
function cl_reallocate(PDO $db, int $benId, int $firstPid = 0, array $prefer = []): array {
    $out = [];
    try {
        $st = $db->prepare("SELECT * FROM commission_payments WHERE beneficiary_id = ? AND cancelled_at IS NULL ORDER BY (id = ?) DESC, paid_at, id");
        $st->execute([$benId, $firstPid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $used = cl_payment_used_frac($db, $p);
            if ($used >= 0.99999) continue;
            $plan = cl_allocation_plan($db, $benId, ['amount' => (float)$p['amount'], 'currency' => $p['currency'],
                                                      'amount_usd' => $p['amount_usd'] !== null ? (float)$p['amount_usd'] : null, 'used_frac' => $used],
                                       (int)$p['id'] === $firstPid ? $prefer : []);
            if (!$plan['alloc']) continue;
            $ins = $db->prepare("INSERT INTO commission_payment_alloc (payment_id, line_id, amount, created_at) VALUES (?,?,?,?)");
            foreach ($plan['alloc'] as $a) $ins->execute([(int)$p['id'], $a['line_id'], $a['amount'], date('Y-m-d H:i:s')]);
            $out[(int)$p['id']] = $plan['alloc'];
        }
    } catch (Throwable $e) { error_log('cl_reallocate ' . $benId . ': ' . $e->getMessage()); }
    cl_refresh_pay_states($db, $benId);
    return $out;
}

/** Part (0–1) of a payment already allocated (positive allocations in its currency, or USD lines by amount_usd). */
function cl_payment_used_frac(PDO $db, array $p): float {
    $st = $db->prepare("SELECT l.currency, SUM(a.amount) AS s FROM commission_payment_alloc a JOIN commission_lines l ON l.id = a.line_id
                        WHERE a.payment_id = ? AND a.amount > 0 GROUP BY l.currency");
    $st->execute([(int)$p['id']]);
    $frac = 0.0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cap = $r['currency'] === $p['currency'] ? (float)$p['amount'] : ($r['currency'] === 'USD' && $p['amount_usd'] !== null ? (float)$p['amount_usd'] : 0.0);
        if ($cap > 0) $frac += max(0.0, (float)$r['s']) / $cap;
    }
    // Clawbacks recovered reduce the cash used: a recovered −100 lets 100 more of commissions be paid by the same cash.
    $st = $db->prepare("SELECT l.currency, SUM(a.amount) AS s FROM commission_payment_alloc a JOIN commission_lines l ON l.id = a.line_id
                        WHERE a.payment_id = ? AND a.amount < 0 GROUP BY l.currency");
    $st->execute([(int)$p['id']]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cap = $r['currency'] === $p['currency'] ? (float)$p['amount'] : ($r['currency'] === 'USD' && $p['amount_usd'] !== null ? (float)$p['amount_usd'] : 0.0);
        if ($cap > 0) $frac -= -(float)$r['s'] / $cap;
    }
    return max(0.0, min(1.0, $frac));
}

/** pay_state of every line of a beneficiary: paid (nothing open), payable (matured), waiting. */
function cl_refresh_pay_states(PDO $db, int $benId): void {
    $st = $db->prepare("SELECT id, amount, payable_from, pay_state, status FROM commission_lines WHERE beneficiary_id = ?");
    $st->execute([$benId]);
    $today = date('Y-m-d');
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $alloc = cl_line_allocated($db, (int)$l['id']);
        $matured = $l['payable_from'] !== null && $l['payable_from'] <= $today;
        $state = ($matured && abs((float)$l['amount'] - $alloc) < 0.01 && (abs((float)$l['amount']) >= 0.01 || abs($alloc) >= 0.01)) ? 'paid' : ($matured ? 'payable' : 'waiting');
        if ($state !== $l['pay_state']) $db->prepare("UPDATE commission_lines SET pay_state = ? WHERE id = ?")->execute([$state, (int)$l['id']]);
    }
}

/** Per currency: due (open, matured, approved), waiting (approved, not matured), to_approve, paid_total, unallocated. */
function cl_balance(PDO $db, int $benId, ?string $asOf = null): array {
    $asOf = $asOf ?: date('Y-m-d');
    $out = [];
    $slot = function ($c) use (&$out) { if (!isset($out[$c])) $out[$c] = ['due' => 0.0, 'waiting' => 0.0, 'to_approve' => 0.0, 'paid' => 0.0, 'on_account' => 0.0]; };
    $st = $db->prepare("SELECT * FROM commission_lines WHERE beneficiary_id = ?");
    $st->execute([$benId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $c = $l['currency']; $slot($c);
        $alloc = cl_line_allocated($db, (int)$l['id']);
        $open = round((float)$l['amount'] - $alloc, 2);
        if (in_array($l['status'], ['proposed', 'to_review'], true)) { $out[$c]['to_approve'] += (float)$l['amount']; continue; }
        if ($l['status'] !== 'approved') continue;
        if ($l['payable_from'] !== null && $l['payable_from'] <= $asOf) $out[$c]['due'] += $open; else $out[$c]['waiting'] += $open;
    }
    $st = $db->prepare("SELECT * FROM commission_payments WHERE beneficiary_id = ? AND cancelled_at IS NULL");
    $st->execute([$benId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $slot($p['currency']);
        $out[$p['currency']]['paid'] += (float)$p['amount'];
        $left = (1.0 - cl_payment_used_frac($db, $p)) * (float)$p['amount'];
        if ($left >= 0.01) $out[$p['currency']]['on_account'] += $left;
    }
    foreach ($out as &$o) foreach ($o as &$v) $v = round($v, 2);
    unset($o, $v);
    return $out;
}

// ── Ledger view ─────────────────────────────────────────────────────────────

/** A line as the page / API show it (request folder, agency, dates, allocated, open, reasons). */
function cl_line_out(PDO $db, array $l): array {
    static $req = [];
    $rid = (int)($l['request_id'] ?? 0);
    if ($rid && !array_key_exists($rid, $req)) $req[$rid] = cl_request_row($db, $rid);
    $r = $rid ? $req[$rid] : null;
    $p = cl_json($l['proposal_json'] ?? null);
    $alloc = !empty($l['id']) ? cl_line_allocated($db, (int)$l['id']) : 0.0;
    $bens = cl_beneficiaries($db);
    $money = $r ? cl_request_money($db, $rid) : null;
    return ['id' => isset($l['id']) ? (int)$l['id'] : null, 'beneficiary_id' => (int)$l['beneficiary_id'],
            'beneficiary' => $bens[(int)$l['beneficiary_id']]['name'] ?? null, 'kind' => $l['kind'], 'request_id' => $rid ?: null,
            'folder' => $r['practice_code'] ?? null, 'group_folder' => $r['group_folder'] ?? null, 'customer' => $r['customer_name'] ?? null,
            'agency' => $r['agency_name'] ?? null, 'confirmation_date' => $r['confirmation_date'] ?? null, 'start_date' => $r['start_date'] ?? null,
            'request_status' => $r['status'] ?? null, 'invoice_total' => $money['total'] ?? null, 'credit_notes' => $money['credit_notes'] ?? null,
            'deposit' => $money ? ($money['first_paid'] !== null || cl_folder_has_deposit($r)) : null, 'first_paid' => $money['first_paid'] ?? null,
            'markup' => $p['markup'] ?? null, 'orangi' => isset($p['orangi']) ? (bool)$p['orangi']['condition'] : null,
            'special_price' => isset($p['orangi']) ? (bool)$p['orangi']['special'] : (isset($p['manual_price']) ? (bool)$p['manual_price'] : null),
            'position' => $p['position'] ?? null, 'currency' => $l['currency'], 'base' => $l['base'] !== null ? (float)$l['base'] : null,
            'rate' => $l['rate'] !== null ? (float)$l['rate'] : null, 'amount' => (float)$l['amount'], 'manual_amount' => (bool)$l['manual_amount'],
            'allocated' => $alloc, 'open' => round((float)$l['amount'] - $alloc, 2), 'status' => $l['status'], 'pay_state' => $l['pay_state'],
            'payable_from' => $l['payable_from'], 'period' => $l['period'], 'cancelled' => (bool)$l['cancelled'],
            'no_comm_on_penalty' => (bool)$l['no_comm_on_penalty'], 'parent_line_id' => $l['parent_line_id'] ? (int)$l['parent_line_id'] : null,
            'reasons' => $p['reasons'] ?? [], 'review' => $p['review'] ?? [], 'approved_by' => $l['approved_by'], 'approved_at' => $l['approved_at'],
            'note' => $l['note']];
}

/**
 * The ledger for a period (2026-11 / 2026-Q4 / 2026-H2 / 2026) and optional beneficiary / state filter.
 * Per beneficiary: to_approve[], due[] (payable lines of this period and earlier, still open), waiting[], paid_in_period
 * (payments), carried (open from earlier periods), balance (cl_balance). $state: proposed|to_review|payable|waiting|paid|all.
 */
function cl_ledger(PDO $db, string $period, $beneficiary = null, string $state = ''): array {
    cl_schema($db);
    $range = cl_period_range($period);
    if (!$range) throw new InvalidArgumentException('period: 2026-11 / 2026-Q4 / 2026-H2 / 2026.');
    [$from, $to] = $range;
    $bens = cl_beneficiaries($db);
    if ($beneficiary !== null && $beneficiary !== '') {
        $b = cl_beneficiary($db, $beneficiary);
        if (!$b) throw new InvalidArgumentException('beneficiary not found.');
        $bens = [$b['id'] => $b];
    }
    $out = ['period' => $period, 'from' => $from, 'to' => $to, 'beneficiaries' => []];
    foreach ($bens as $b) {
        $st = $db->prepare("SELECT * FROM commission_lines WHERE beneficiary_id = ? ORDER BY COALESCE(payable_from, '9999-12-31'), id");
        $st->execute([$b['id']]);
        $g = ['beneficiary' => ['id' => $b['id'], 'name' => $b['name'], 'kind' => $b['kind'], 'rule' => $b['rule'], 'cadence' => $b['cadence'],
                                'basis' => $b['basis'], 'pay_currency' => $b['pay_currency'], 'active' => (bool)$b['active']],
              'to_approve' => [], 'due' => [], 'waiting' => [], 'paid_lines' => [], 'payments' => [], 'totals' => []];
        $tot = function (&$g, $cur, $k, $v) { if (!isset($g['totals'][$cur])) $g['totals'][$cur] = ['to_approve' => 0.0, 'due' => 0.0, 'carried' => 0.0, 'waiting' => 0.0, 'paid_in_period' => 0.0]; $g['totals'][$cur][$k] = round($g['totals'][$cur][$k] + $v, 2); };
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $o = cl_line_out($db, $l);
            $inPeriod = $l['payable_from'] !== null && $l['payable_from'] >= $from && $l['payable_from'] <= $to;
            if (in_array($l['status'], ['proposed', 'to_review'], true)) {
                if (!$state || $state === 'all' || $state === $l['status']) { $g['to_approve'][] = $o; $tot($g, $l['currency'], 'to_approve', $o['amount']); }
                continue;
            }
            if ($l['status'] !== 'approved') { if ($state === 'all') $g['paid_lines'][] = $o; continue; }
            if ($l['payable_from'] !== null && $l['payable_from'] <= $to && abs($o['open']) >= 0.01) {
                if (!$state || in_array($state, ['all', 'payable'], true)) {
                    $g['due'][] = $o; $tot($g, $l['currency'], 'due', $o['open']);
                    if ($l['payable_from'] < $from) $tot($g, $l['currency'], 'carried', $o['open']);
                }
            } elseif ($l['payable_from'] === null || $l['payable_from'] > $to) {
                if (!$state || in_array($state, ['all', 'waiting'], true)) { $g['waiting'][] = $o; $tot($g, $l['currency'], 'waiting', $o['open']); }
            } elseif ($inPeriod || $state === 'paid' || $state === 'all') {
                if (!$state || in_array($state, ['all', 'paid'], true)) $g['paid_lines'][] = $o;
            }
        }
        $ps = $db->prepare("SELECT * FROM commission_payments WHERE beneficiary_id = ? AND cancelled_at IS NULL AND paid_at BETWEEN ? AND ? ORDER BY paid_at, id");
        $ps->execute([$b['id'], $from, $to]);
        foreach ($ps->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $al = $db->prepare("SELECT line_id, amount FROM commission_payment_alloc WHERE payment_id = ?");
            $al->execute([(int)$p['id']]);
            $g['payments'][] = ['id' => (int)$p['id'], 'paid_at' => $p['paid_at'], 'amount' => (float)$p['amount'], 'currency' => $p['currency'],
                                'fx_rate' => $p['fx_rate'] !== null ? (float)$p['fx_rate'] : null, 'amount_usd' => $p['amount_usd'] !== null ? (float)$p['amount_usd'] : null,
                                'reference' => $p['reference'], 'paid_by' => $p['paid_by'], 'note' => $p['note'],
                                'allocation' => array_map(function ($a) { return ['line_id' => (int)$a['line_id'], 'amount' => (float)$a['amount']]; }, $al->fetchAll(PDO::FETCH_ASSOC)),
                                'on_account' => round((1.0 - cl_payment_used_frac($db, $p)) * (float)$p['amount'], 2)];
            $tot($g, $p['currency'], 'paid_in_period', (float)$p['amount']);
        }
        $g['balance'] = cl_balance($db, $b['id']);
        if ($beneficiary === null && !$g['to_approve'] && !$g['due'] && !$g['waiting'] && !$g['paid_lines'] && !$g['payments'] && !(int)$b['active']) continue;
        $out['beneficiaries'][] = $g;
    }
    return $out;
}

/**
 * Month by month (networks: their own period, e.g. 2026-Q4) per beneficiary of $kind (seller|network): what each period
 * owes, how much of it is approved, paid, still to pay. Line period = its `period`, else the period of `payable_from`;
 * none = 'waiting' (deposit / travel not reached yet). Periods older than the last $months months → 'older' (only the
 * part still open or to approve). Rejected lines are left out. Amounts in the line's currency.
 * Returns {kind, periods[] (newest first, then 'older', 'waiting'), current, beneficiaries {id: {id, name, active}},
 *          cells {period: {ben_id: {CUR: cell}}}, period_totals {period: {CUR: cell}}, ben_totals {ben_id: {CUR: cell}}}
 * where cell = {lines, amount, approved, to_approve, on_hold, paid, open, last_paid, review}.
 */
function cl_monthly_summary(PDO $db, string $kind = 'seller', int $months = 12): array {
    cl_schema($db);
    $kind = $kind === 'network' ? 'network' : 'seller';
    $months = max(1, min(60, $months));
    $st = $db->prepare("SELECT l.id, l.beneficiary_id, l.kind, l.currency, l.amount, l.status, l.period, l.payable_from, b.cadence,
            (SELECT COALESCE(SUM(a.amount), 0) FROM commission_payment_alloc a JOIN commission_payments p ON p.id = a.payment_id
              WHERE a.line_id = l.id AND p.cancelled_at IS NULL) AS alloc,
            (SELECT MAX(p.paid_at) FROM commission_payment_alloc a JOIN commission_payments p ON p.id = a.payment_id
              WHERE a.line_id = l.id AND p.cancelled_at IS NULL) AS last_paid
        FROM commission_lines l JOIN commission_beneficiaries b ON b.id = l.beneficiary_id
        WHERE b.kind = ? AND l.status <> 'rejected'");
    $st->execute([$kind]);
    $cutoff = date('Y-m-01', strtotime(date('Y-m-01') . ' -' . ($months - 1) . ' months'));
    $blank = ['lines' => 0, 'amount' => 0.0, 'approved' => 0.0, 'to_approve' => 0.0, 'on_hold' => 0.0, 'paid' => 0.0, 'open' => 0.0, 'last_paid' => null, 'review' => 0];
    $add = function (array &$c, array $l) {
        $amt = (float)$l['amount']; $alloc = (float)$l['alloc'];
        $c['lines']++;
        $c['amount'] += $amt;
        $c['paid'] += $alloc;
        if ($l['status'] === 'approved') { $c['approved'] += $amt; $c['open'] += $amt - $alloc; }
        elseif ($l['status'] === 'on_hold') $c['on_hold'] += $amt;
        else { $c['to_approve'] += $amt; if ($l['status'] === 'to_review') $c['review']++; }
        if ($l['last_paid'] && (!$c['last_paid'] || $l['last_paid'] > $c['last_paid'])) $c['last_paid'] = $l['last_paid'];
    };
    $cells = []; $pt = []; $bt = []; $keys = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $p = $l['period'] ?: ($l['payable_from'] ? cl_period_of($l['payable_from'], $l['cadence'] === 'quarterly' ? 'quarterly' : 'monthly') : null);
        if ($p === null) $p = 'waiting';
        elseif (($r = cl_period_range($p)) && $r[1] < $cutoff) {
            // Old periods: only what is still open or waiting for approval.
            $settled = $l['status'] === 'approved' && abs((float)$l['amount'] - (float)$l['alloc']) < 0.01;
            if ($settled) continue;
            $p = 'older';
        }
        $b = (int)$l['beneficiary_id']; $cur = $l['currency'] ?: 'USD';
        $keys[$p] = true;
        if (!isset($cells[$p][$b][$cur])) $cells[$p][$b][$cur] = $blank;
        if (!isset($pt[$p][$cur])) $pt[$p][$cur] = $blank;
        if (!isset($bt[$b][$cur])) $bt[$b][$cur] = $blank;
        $add($cells[$p][$b][$cur], $l); $add($pt[$p][$cur], $l); $add($bt[$b][$cur], $l);
    }
    $round = function (array &$tree) use (&$round) {
        foreach ($tree as $k => &$v) {
            if (is_array($v)) $round($v);
            elseif (is_float($v)) $v = round($v, 2);
        }
    };
    $round($cells); $round($pt); $round($bt);
    $periods = array_keys(array_diff_key($keys, ['older' => 1, 'waiting' => 1]));
    rsort($periods, SORT_STRING);
    if (isset($keys['older'])) $periods[] = 'older';
    if (isset($keys['waiting'])) $periods[] = 'waiting';
    $bens = [];
    foreach (cl_beneficiaries($db) as $b) {
        if ($b['kind'] !== $kind || (!$b['active'] && !isset($bt[(int)$b['id']]))) continue;
        $bens[(int)$b['id']] = ['id' => (int)$b['id'], 'name' => $b['name'], 'active' => (bool)$b['active']];
    }
    return ['kind' => $kind, 'periods' => $periods, 'current' => cl_period_of(date('Y-m-d'), $kind === 'network' ? 'quarterly' : 'monthly'),
            'beneficiaries' => $bens, 'cells' => $cells, 'period_totals' => $pt, 'ben_totals' => $bt];
}

/**
 * Rows for the export of one beneficiary's ledger. $clean = the version for Promoservice / Lamprati (folder, client,
 * agency, departure, total, credit notes, base, rate, commission — no notes, no markup).
 */
function cl_export_table(array $ledger, bool $clean): array {
    $t = [];
    foreach ($ledger['beneficiaries'] as $g) {
        $t[] = [$g['beneficiary']['name'] . ' — ' . $ledger['period']];
        if ($clean) {
            $t[] = ['Folder', 'Client', 'Agency', 'Departure', 'Invoice total', 'Credit notes', 'Base', 'Rate %', 'Commission', 'Cur'];
            foreach (array_merge($g['due'], $g['paid_lines']) as $l) {
                if ($l['kind'] !== 'commission' && $l['kind'] !== 'clawback') continue;
                $t[] = [(string)$l['folder'], (string)$l['customer'], (string)$l['agency'], (string)$l['start_date'], (float)$l['invoice_total'],
                        (float)$l['credit_notes'], (float)$l['base'], $l['rate'] !== null ? (float)$l['rate'] : '', (float)$l['amount'], $l['currency']];
            }
        } else {
            $t[] = ['Section', 'Line', 'Kind', 'Folder', 'Agency', 'Confirmed', 'Departure', 'Invoice total', 'Deposit', 'Markup %', 'Orangi', 'Special price',
                    'Position', 'Base', 'Rate %', 'Amount', 'Paid', 'Open', 'Cur', 'Status', 'Pay state', 'Payable from', 'Period', 'Penalty flag', 'Reasons', 'Note'];
            foreach (['to_approve' => 'Da approvare', 'due' => 'Da pagare', 'waiting' => 'In attesa', 'paid_lines' => 'Pagato'] as $k => $lab) {
                foreach ($g[$k] as $l) {
                    $t[] = [$lab, $l['id'], $l['kind'], (string)$l['folder'], (string)$l['agency'], (string)$l['confirmation_date'], (string)$l['start_date'],
                            $l['invoice_total'] !== null ? (float)$l['invoice_total'] : '', $l['deposit'] === null ? '' : ($l['deposit'] ? 'yes' : 'no'),
                            $l['markup'] !== null ? (float)$l['markup'] : '', $l['orangi'] === null ? '' : ($l['orangi'] ? 'yes' : 'no'),
                            $l['special_price'] === null ? '' : ($l['special_price'] ? 'yes' : 'no'), (string)$l['position'],
                            $l['base'] !== null ? (float)$l['base'] : '', $l['rate'] !== null ? (float)$l['rate'] : '', (float)$l['amount'], (float)$l['allocated'],
                            (float)$l['open'], $l['currency'], $l['status'], $l['pay_state'], (string)$l['payable_from'], (string)$l['period'],
                            $l['cancelled'] ? ($l['no_comm_on_penalty'] ? 'no comm on penalty' : 'comm on penalty') : '',
                            implode('; ', array_merge($l['reasons'], $l['review'])), (string)$l['note']];
                }
            }
            if ($g['payments']) {
                $t[] = [];
                $t[] = ['Payments', 'Id', 'Date', 'Amount', 'Cur', 'FX', 'USD', 'Reference', 'Paid by', 'On account'];
                foreach ($g['payments'] as $p) $t[] = ['', $p['id'], $p['paid_at'], $p['amount'], $p['currency'], $p['fx_rate'] ?? '', $p['amount_usd'] ?? '', (string)$p['reference'], (string)$p['paid_by'], $p['on_account']];
            }
        }
        $t[] = [];
        foreach ($g['totals'] as $cur => $x) {
            $t[] = $clean ? ['Total', $cur, '', '', '', '', '', '', $x['due']] :
                ['Totals ' . $cur, 'to approve', $x['to_approve'], 'due', $x['due'], 'of which carried', $x['carried'], 'waiting', $x['waiting'], 'paid in period', $x['paid_in_period']];
        }
        $t[] = [];
    }
    return $t;
}

/** One-sheet XLSX of plain rows (numbers stay numbers). */
function cl_xlsx_from_rows(array $rows): string {
    $esc = function ($s) { return htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8'); };
    $col = function (int $n): string { $s = ''; $n++; while ($n > 0) { $n--; $s = chr(65 + $n % 26) . $s; $n = intdiv($n, 26); } return $s; };
    $xml = '';
    foreach ($rows as $ri => $line) {
        $cells = '';
        foreach (array_values($line) as $ci => $v) {
            if ($v === '' || $v === null) continue;
            $ref = $col($ci) . ($ri + 1);
            if (is_int($v) || is_float($v)) $cells .= '<c r="' . $ref . '"><v>' . $v . '</v></c>';
            else $cells .= '<c r="' . $ref . '" t="inlineStr"><is><t>' . $esc($v) . '</t></is></c>';
        }
        $xml .= '<row r="' . ($ri + 1) . '">' . $cells . '</row>';
    }
    $tmp = tempnam(sys_get_temp_dir(), 'cl_');
    $zip = new ZipArchive();
    if ($tmp === false || $zip->open($tmp, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Cannot build the XLSX file.');
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Commissions" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $xml . '</sheetData></worksheet>');
    $zip->close();
    $bin = (string)file_get_contents($tmp);
    @unlink($tmp);
    return $bin;
}

// ── Networks backfill (opening of the ledger) and cron ──────────────────────

/**
 * Network lines for bookings already confirmed (frozen split) with start date in [from, to] — only on request,
 * dry run first (opening balances: Promoservice / Lamprati 2026). Seller lines: cl_seller_backfill().
 */
function cl_network_backfill(PDO $db, string $from, string $to, bool $dryRun = true): array {
    cl_schema($db);
    $st = $db->prepare("SELECT r.*, a.nome AS agency_name FROM requests r LEFT JOIN agencies a ON a.id = r.agency_id
                        WHERE r.commission_split_json IS NOT NULL AND r.commission_split_json <> '[]' AND r.start_date BETWEEN ? AND ? ORDER BY r.start_date, r.id");
    $st->execute([$from, $to]);
    $out = ['count' => 0, 'rows' => [], 'skipped_provisional' => []];
    require_once __DIR__ . '/sales_service.php';
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (sales_is_provisional($r, $db)) { $out['skipped_provisional'][] = (int)$r['id']; continue; }   // not sold yet
        $res = comm_resolve($db, $r);
        $money = cl_request_money($db, (int)$r['id']);
        foreach ($res['split'] as $e) {
            $ben = cl_beneficiary_for_referrer($db, (int)$e['referrer_id']);
            if (!$ben) continue;
            $chk = $db->prepare("SELECT id FROM commission_lines WHERE uniq_key = ?");
            $chk->execute(['c:' . $ben['id'] . ':' . (int)$r['id']]);
            if ($chk->fetchColumn()) continue;
            $out['count']++;
            $out['rows'][] = ['request_id' => (int)$r['id'], 'folder' => $r['practice_code'], 'beneficiary' => $ben['name'], 'rate' => $e['rate'],
                              'base' => comm_is_cancelled($r) ? $money['kept'] : $money['base'], 'cancelled' => comm_is_cancelled($r), 'start_date' => $r['start_date']];
        }
        if (!$dryRun) { cl_network_lines($db, $r, $money); cl_sync_request($db, (int)$r['id'], 'network_backfill'); }
    }
    return $out;
}

/**
 * Seller lines for bookings confirmed before the ledger existed (5 Dec 2026: Daniela's Perelli, confirmed 1 Dec, had none).
 * Booked requests confirmed in [from, to] — or exactly $rids — whose seller has a beneficiary and no line of any kind on
 * that request (an 'opening' line from the old worksheet counts). Each gets cl_on_confirm(): rate proposed from the Calc,
 * status proposed / to_review (never approved), deposit from the invoices. Dry run lists them.
 */
function cl_seller_backfill(PDO $db, ?string $token, string $from, string $to, array $rids = [], bool $dryRun = true): array {
    cl_schema($db);
    if ($rids) {
        $rids = array_values(array_unique(array_map('intval', $rids)));
        $st = $db->prepare("SELECT r.*, a.nome AS agency_name FROM requests r LEFT JOIN agencies a ON a.id = r.agency_id
                            WHERE r.id IN (" . implode(',', array_fill(0, count($rids), '?')) . ") ORDER BY r.confirmation_date, r.id");
        $st->execute($rids);
    } else {
        $st = $db->prepare("SELECT r.*, a.nome AS agency_name FROM requests r LEFT JOIN agencies a ON a.id = r.agency_id
                            WHERE r.status = 'Booked' AND r.confirmation_date BETWEEN ? AND ? ORDER BY r.confirmation_date, r.id");
        $st->execute([$from, $to . ' 23:59:59']);
    }
    $out = ['count' => 0, 'rows' => [], 'skipped' => []];
    $chk = $db->prepare("SELECT id FROM commission_lines WHERE beneficiary_id = ? AND request_id = ? LIMIT 1");
    require_once __DIR__ . '/sales_service.php';
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rid = (int)$r['id'];
        if (sales_is_provisional($r, $db)) { $out['skipped'][] = ['request_id' => $rid, 'why' => 'provisional (folder _PROVISIONAL, or no payment tag since): not sold yet']; continue; }
        $ben = !empty($r['agent_id']) ? cl_beneficiary_for_agent($db, (int)$r['agent_id']) : null;
        if (!$ben) { if ($rids) $out['skipped'][] = ['request_id' => $rid, 'why' => 'seller has no beneficiary']; continue; }
        $chk->execute([$ben['id'], $rid]);
        if ($ex = (int)$chk->fetchColumn()) { if ($rids) $out['skipped'][] = ['request_id' => $rid, 'why' => 'line ' . $ex . ' exists']; continue; }
        $money = cl_request_money($db, $rid);
        $row = ['request_id' => $rid, 'folder' => $r['practice_code'], 'seller' => $ben['name'], 'confirmation_date' => $r['confirmation_date'],
                'invoice_total' => $money['base'], 'deposit' => $money['first_paid'] ?: (cl_folder_has_deposit($r) ? 'folder tag' : null)];
        if (!$dryRun) {
            $path = null;
            if ($token) {
                try {
                    require_once __DIR__ . '/folder_link_service.php';
                    require_once __DIR__ . '/booking_service.php';
                    $path = req_folder_path(folder_heal($db, $token, $r)) ?: null;
                } catch (Throwable $e) { error_log('cl_seller_backfill path ' . $rid . ': ' . $e->getMessage()); }
            }
            $row['result'] = cl_on_confirm($db, $rid, $token, $path);
            cl_audit($db, 'seller_backfill', ['request_id' => $rid, 'beneficiary_id' => $ben['id']], ['lines' => $row['result']['lines'] ?? []]);
        }
        $out['count']++;
        $out['rows'][] = $row;
    }
    return $out;
}

/** cl_cron() once per day (commission_settings 'last_cron'); null when it already ran today. */
function cl_cron_daily(PDO $db): ?array {
    cl_schema($db);
    $today = date('Y-m-d');
    $st = $db->prepare("SELECT v FROM commission_settings WHERE k = 'last_cron'");
    $st->execute();
    if ((string)$st->fetchColumn() === $today) return null;
    $db->prepare("REPLACE INTO commission_settings (k, v, updated_at, updated_by) VALUES ('last_cron', ?, ?, 'cron')")->execute([$today, date('Y-m-d H:i:s')]);
    return cl_cron($db);
}

/** Nightly (ck_cron.php): fixed-fee lines of the period + the requests with open lines brought up to date. */
function cl_cron(PDO $db, int $maxSeconds = 40): array {
    $t0 = microtime(true);
    if (empty($GLOBALS['TL_ACTOR'])) $GLOBALS['TL_ACTOR'] = ['user_id' => null, 'source' => 'cron'];
    cl_schema($db);
    $fixed = cl_fixed_run($db);
    // Provisional bookings: lines removed while _PROVISIONAL, made again once the folder left it (renames done anywhere).
    require_once __DIR__ . '/sales_service.php';
    $provIds = $db->query("SELECT DISTINCT l.request_id FROM commission_lines l JOIN requests r ON r.id = l.request_id
                           WHERE l.kind IN ('commission','clawback') AND " . sales_prov_sql('r', $db))->fetchAll(PDO::FETCH_COLUMN);
    $backIds = $db->query("SELECT DISTINCT a.request_id FROM commission_audit a JOIN requests r ON r.id = a.request_id
                           WHERE a.action IN ('line_deleted_provisional','confirm_skipped_provisional') AND " . sales_sold_sql('r', $db) . "
                             AND NOT EXISTS (SELECT 1 FROM commission_lines l WHERE l.request_id = a.request_id)")->fetchAll(PDO::FETCH_COLUMN);
    $prov = [];
    foreach (array_unique(array_merge($provIds, $backIds)) as $rid) {
        if (microtime(true) - $t0 > $maxSeconds / 2) break;
        if ($m = cl_provisional_sync($db, (int)$rid)) $prov[(int)$rid] = $m;
    }
    $ids = $db->query("SELECT DISTINCT request_id FROM commission_lines WHERE request_id IS NOT NULL AND kind = 'commission'
                       AND (pay_state <> 'paid' OR status IN ('proposed','to_review')) ORDER BY request_id")->fetchAll(PDO::FETCH_COLUMN);
    $n = 0;
    foreach ($ids as $rid) {
        if (microtime(true) - $t0 > $maxSeconds) break;
        cl_sync_request($db, (int)$rid, 'cron');
        $n++;
    }
    foreach (array_keys(cl_beneficiaries($db)) as $bid) cl_refresh_pay_states($db, $bid);
    return ['fixed_made' => count($fixed), 'synced' => $n, 'of' => count($ids)] + ($prov ? ['provisional' => $prov] : []);
}

<?php
/**
 * lead_autoassign_service.php — hourly automatic assignment of direct-client leads in Incoming (lead_staging).
 * Roberto, 29 Nov 2026. Shared by the cron endpoint (lead_autoassign_cron.php), the Incoming page (staging.php: seller
 * load table, proposals in the rows / drawer) and the Agent API (incoming_add, incoming_assign_status, incoming_assign_run).
 *
 *   la_run()            one run: HubSpot sync → evaluate the new Incoming leads → (live) create the request → alert mail
 *   la_evaluate()       rules for one lead → assign (seller + reason) or hold (flags: duplicate, agency, spam, …)
 *   la_detect_language()it / en / other from the free text, the form fields, the email domain / phone prefix
 *   la_topic()          Kilimanjaro trekking / Kenya from the form fields and the text
 *   la_pick()           seller in a pool with the lowest load (direct requests assigned in the last 7 days ÷ share), not on
 *                       leave / paused / at the weekly maximum
 *   la_rules_save()     share %, weekly maximum and pause of a seller (14 Dec 2026; table lead_seller_rules)
 *   la_status()         page / API: mode, last runs, seller load, proposals per Incoming lead, shadow accuracy
 *   la_incoming_add()   a lead from a mail (Cowork reads info@) → lead_staging, source Email, waits for the job
 *   la_record_outcome() Incoming approve / merge / dismiss by a person → compared with the shadow proposal
 *
 * Shadow mode until LEAD_AUTOASSIGN_LIVE (includes/config.php): the job only records what it would do and mails
 * Roberto; nothing is created. Live: bs_create_request() as the Approve button (channel direct, agent notified).
 * Every lead is evaluated once (lead_autoassign.lead_key = LA_KEY_SQL, never staging_id: those ids come back); a held lead
 * stays in Incoming for a person. Exception: a shadow "assign" nobody acted on is evaluated again once live (16 Dec 2026).
 * Live, a lead still in Incoming after LA_STUCK_HOURS without a "hold" is mailed once (lead_staging.stuck_alerted_at).
 *
 * Rules (Roberto, 29 Nov 2026): Italian → Nuru / Anderson / Asia / Paola (since 20 Dec 2026); English → Agustin, Nuru and Anderson help when he
 * has many more than them or is on leave; English from an Italian client (la_italian_origin(): email .it, +39, Italian
 * form, name, IP …; 30 Nov 2026) → the least loaded of Agustin / Nuru / Anderson; other languages → Agustin / Nuru / Anderson (translator / AI); Asia and Paola
 * Italian only; Daniela only Kenya (below), Roberto never; weekends assign too; leave from leave_entries; "Eleonora Ongaro" in the text →
 * folder tag EleonoraOngaro. Agencies, spam, duplicates, unknown language → held + mail.
 * By trip, before the language rules (Roberto, 13 Dec 2026; la_topic()): Kilimanjaro trekking, any language → Nuru;
 * Kenya from an Italian client (Italian text, or English + la_italian_origin()) → Daniela, not when Tanzania is asked too.
 * The seller of the trip on leave / inactive → the language rules.
 * Per seller (Roberto, 14 Dec 2026; lead_seller_rules, no row = 100 %, no maximum, no pause): share % (50 = half the leads of a
 * colleague at 100), also from a future date; maximum of direct requests in 7 days; pause from / to. Paused or at the
 * maximum = as on leave, for every pool; nobody left → held. Only the automatic assignment: a person can still pick them.
 *
 * Requires the leads config.php (db()) and booking_service.php.
 */

require_once __DIR__ . '/booking_service.php';

const LA_PAGE_URL = 'https://hub.savannahexplorers.com/modules/leads/staging.php';

/**
 * Stable identity of a lead (lead_autoassign.lead_key), for a query with lead_staging aliased "s". lead_staging.id is NOT
 * one: handled rows are deleted and the ids come back, so a new lead would find the evaluation of an old one.
 */
const LA_KEY_SQL = "COALESCE(NULLIF(s.hubspot_id, ''), CONCAT('s', s.id, '_', DATE_FORMAT(s.created_at, '%Y%m%d%H%i%s')))";
const LA_STUCK_HOURS = 2;

/** Seller pools (agents.name). LEAD_AUTOASSIGN_POOLS in includes/config.php replaces them (same keys). */
const LA_POOLS_DEFAULT = [
    'it'      => ['Nuru', 'Anderson', 'Asia', 'Paola'],
    'en'      => ['Agustin'],
    'en_help' => ['Nuru', 'Anderson'],
    'other'   => ['Agustin', 'Nuru', 'Anderson'],
    'kili'     => ['Nuru'],      // Kilimanjaro trekking, any language
    'kenya_it' => ['Daniela'],   // Kenya, Italian clients only
];
const LA_TOPIC_LABELS = ['kili' => 'Kilimanjaro trekking', 'kenya_it' => 'Kenya, Italian client'];
// English goes to the helpers when Agustin's 7-day load > ratio × the helpers' average + margin.
const LA_OVERFLOW_RATIO  = 1.5;
const LA_OVERFLOW_MARGIN = 2;
const LA_MIN_GAP_SEC     = 50 * 60;   // a cron call sooner than this after the last run does nothing (unless forced)
const LA_BATCH           = 40;        // leads evaluated per run
const LA_CLOSED_STATUSES = ['Booked', 'Lost', 'Cancelled', 'Parked'];

const LA_FLAGS = [
    'duplicate'     => 'Possible duplicate / client already in the Hub',
    'agency'        => 'Looks like an agency',
    'spam'          => 'Looks like spam',
    'no_contact'    => 'No email and no phone',
    'name'          => 'Client name not valid',
    'empty'         => 'Request without data (destination, period, people, text)',
    'language'      => 'Language not recognised',
    'no_seller'     => 'No seller available (leave / pause / weekly maximum / not active)',
    'create_failed' => 'Creating the request failed',
];

const LA_LANG_NAMES = ['it' => 'Italian', 'en' => 'English', 'fr' => 'French', 'es' => 'Spanish', 'de' => 'German', 'pt' => 'Portuguese'];

const LA_STOPWORDS = [
    'it' => ['il', 'lo', 'gli', 'della', 'delle', 'dei', 'degli', 'che', 'non', 'per', 'siamo', 'vorremmo', 'vorrei', 'sono', 'ciao',
             'buongiorno', 'buonasera', 'salve', 'grazie', 'viaggio', 'nostro', 'nostra', 'nostri', 'nel', 'nella', 'anche', 'come',
             'quando', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre', 'gennaio', 'febbraio', 'marzo', 'aprile', 'maggio',
             'giugno', 'luglio', 'persone', 'adulti', 'bambini', 'notti', 'giorni', 'abbiamo', 'sarebbe', 'possibile', 'preventivo',
             'informazioni', 'mare', 'viaggiare', 'luna', 'miele', 'figli', 'moglie', 'marito', 'cordiali', 'saluti', 'gradirei', 'circa'],
    'en' => ['the', 'and', 'we', 'would', 'like', 'of', 'for', 'with', 'our', 'are', 'is', 'hello', 'hi', 'thanks', 'thank', 'please',
             'trip', 'people', 'adults', 'children', 'kids', 'nights', 'days', 'august', 'september', 'october', 'november',
             'december', 'january', 'february', 'march', 'april', 'june', 'july', 'interested', 'looking', 'quote', 'information',
             'travel', 'honeymoon', 'wife', 'husband', 'regards', 'kind', 'around', 'want', 'have', 'will', 'you', 'your'],
    'fr' => ['les', 'nous', 'pour', 'avec', 'voyage', 'bonjour', 'merci', 'personnes', 'adultes', 'enfants', 'nuits', 'jours',
             'souhaitons', 'voudrions', 'est', 'une', 'des', 'et', 'je', 'vous', 'notre', 'aimerions', 'cordialement', 'août'],
    'es' => ['el', 'los', 'las', 'nosotros', 'para', 'viaje', 'hola', 'gracias', 'personas', 'niños', 'noches', 'días',
             'queremos', 'quisiéramos', 'somos', 'y', 'nuestro', 'nuestra', 'saludos', 'agosto', 'estamos', 'interesados', 'muchas'],
    'de' => ['der', 'die', 'das', 'und', 'wir', 'für', 'mit', 'reise', 'hallo', 'danke', 'personen', 'erwachsene', 'kinder',
             'nächte', 'tage', 'möchten', 'sind', 'eine', 'ich', 'unsere', 'grüße', 'gerne', 'bitte'],
    'pt' => ['os', 'nós', 'viagem', 'olá', 'obrigado', 'obrigada', 'pessoas', 'crianças', 'noites', 'dias', 'gostaríamos',
             'somos', 'uma', 'do', 'nossa', 'nosso', 'estamos', 'você'],
];

// HubSpot properties of the Italian / English forms and iBot (hubspot_sync.php): a filled one tells the form language.
// Not here: numero_di_persone and periodo, which the English forms and iBot fill too (Gary Gastman, 24 Dec 2026).
const LA_FIELDS_IT = ['ibotdestinazioni', 'ibotperiodo', 'nome_cognome', 'numero_whatsapp', 'attivita', 'durata',
                      'livello_sistemazione', 'destinazioni'];
const LA_FIELDS_EN = ['ibotdestinations', 'ibotperiod', 'contact_name', 'whatsapp_phone_number', 'activities', 'duration',
                      'accommodation_level', 'number_of_people', 'period', 'other_info_and_requests', 'destinations'];

// Header labels hubspot_sync.php writes in English whatever the form: removed before reading the language.
const LA_HEADER_LABELS = ['Form', 'Name', 'Email', 'WhatsApp/Phone', 'Number of People', 'Period', 'Destinations', 'Activities',
                          'Duration', 'Accommodation Level', 'Other Info/Requests', 'Conversation', 'Form fields'];

const LA_FREEMAIL = ['gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.it', 'yahoo.fr', 'yahoo.co.uk', 'ymail.com', 'hotmail.com',
    'hotmail.it', 'hotmail.fr', 'hotmail.co.uk', 'outlook.com', 'outlook.it', 'live.com', 'live.it', 'msn.com', 'icloud.com',
    'me.com', 'mac.com', 'aol.com', 'libero.it', 'virgilio.it', 'tiscali.it', 'alice.it', 'tin.it', 'fastwebnet.it', 'email.it',
    'gmx.com', 'gmx.de', 'gmx.net', 'web.de', 't-online.de', 'orange.fr', 'free.fr', 'wanadoo.fr', 'laposte.net', 'sfr.fr',
    'proton.me', 'protonmail.com', 'mail.com', 'zoho.com', 'yandex.com', 'qq.com', 'bluewin.ch', 'pec.it', 'inwind.it', 'katamail.com'];

// ── Italian client writing in English (Roberto, 30 Nov 2026) ─────────────────
// Points per signal; >= LA_IT_ORIGIN_MIN → the English lead goes to the least loaded of Agustin / Nuru / Anderson
// (en + en_help pools) instead of Agustin first. Strong = 2: email .it, phone +39 / Italian mobile, Italian HubSpot form (1 with a foreign contact),
// "Italy / Italian" in the text, Italian first name + Italian-style surname. Medium = 1: first name or surname alone,
// an Italian city / airport in the text, HubSpot IP country Italy.
const LA_IT_ORIGIN_MIN = 2;
const LA_IT_FIRSTNAMES = ['alessandro', 'alessandra', 'alessia', 'alberto', 'alberta', 'aldo', 'alfredo', 'alice', 'ambra', 'andrea',
    'angelo', 'angela', 'anna', 'annalisa', 'antonella', 'antonio', 'antonietta', 'arianna', 'armando', 'arturo', 'aurora', 'barbara',
    'beatrice', 'benedetta', 'bruno', 'camilla', 'carla', 'carlo', 'carlotta', 'carmela', 'carmine', 'caterina', 'cecilia', 'chiara',
    'claudia', 'claudio', 'corrado', 'cristiano', 'cristina', 'damiano', 'daniela', 'daniele', 'dario', 'davide', 'debora', 'denis',
    'diego', 'domenico', 'donatella', 'edoardo', 'elena', 'eleonora', 'elisa', 'elisabetta', 'emanuela', 'emanuele', 'emma',
    'enrico', 'enrica', 'enzo', 'erika', 'ernesto', 'ettore', 'fabio', 'fabiola', 'fabrizio', 'fabrizia', 'federica', 'federico',
    'filippo', 'fiorella', 'flavia', 'flavio', 'francesca', 'francesco', 'franco', 'gabriele', 'gabriella', 'gaetano', 'giacomo',
    'gianluca', 'gianluigi', 'gianmarco', 'gianni', 'giada', 'gilberto', 'gino', 'giorgia', 'giorgio', 'giovanna', 'giovanni',
    'giulia', 'giuliana', 'giuliano', 'giulio', 'giuseppe', 'giuseppina', 'graziella', 'guido', 'ilaria', 'irene', 'isabella',
    'ivan', 'ivana', 'jacopo', 'lara', 'laura', 'leonardo', 'letizia', 'lia', 'lidia', 'lisa', 'lorella', 'lorena', 'lorenzo',
    'loredana', 'luca', 'lucia', 'luciana', 'luciano', 'lucio', 'ludovica', 'luigi', 'luisa', 'manuel', 'manuela', 'marcello',
    'marco', 'margherita', 'maria', 'mariangela', 'marina', 'mario', 'marisa', 'marta', 'martina', 'massimiliano', 'massimo',
    'matilde', 'matteo', 'mattia', 'maurizio', 'mauro', 'michela', 'michele', 'mirella', 'monica', 'nadia', 'nicola', 'nicolò',
    'nicolo', 'noemi', 'ornella', 'paola', 'paolo', 'pasquale', 'patrizia', 'pier', 'pierluigi', 'piero', 'pietro', 'raffaele',
    'raffaella', 'renato', 'riccardo', 'rita', 'roberta', 'roberto', 'rocco', 'romano', 'rosa', 'rossana', 'rossella', 'salvatore',
    'samuele', 'sandro', 'sara', 'serena', 'sergio', 'silvia', 'silvio', 'simona', 'simone', 'sofia', 'stefania', 'stefano',
    'tiziana', 'tiziano', 'tommaso', 'umberto', 'valentina', 'valentino', 'valeria', 'valerio', 'vanessa', 'vincenzo', 'viola',
    'virginia', 'vittoria', 'vittorio',
    // added after the backtest on 12 months of direct requests (30 Nov 2026)
    'erica', 'gaia', 'annabella', 'sabrina', 'cinzia', 'carola', 'nives', 'loretta', 'mirko', 'gianfranco', 'giancarlo', 'pierpaolo',
    'fulvio', 'ugo', 'elio', 'ottavio', 'ludovico', 'oreste', 'marcella', 'rosanna', 'assunta', 'concetta', 'gioia', 'nunzio',
    'emiliano', 'cesare', 'achille', 'attilio', 'aurelio', 'ennio', 'fausto', 'ferdinando', 'osvaldo', 'rodolfo', 'tullio', 'ezio',
    'dino', 'lucrezia', 'ginevra', 'ilenia', 'mariachiara', 'annachiara', 'eugenia', 'delio', 'giorgina', 'luana', 'milena'];
// Italian-style surname: ends in -i (Rossi, Bianchi) or a typical suffix (-ello, -etto, -ino, -one, -ucci, -azzo …).
const LA_IT_SURNAME_RE = '/(?:[^aeiou]i|ii|lai|[^aeiou]io|sso|ello|ella|etto|etta|ino|ina|one|ucci|uccio|acci|accio|azzo|azza|izzo|ozzo|uzzo|otto|otta|aro|ero|iero|ardo|aldo|ese|asso|ato|ito|oso|osa|ano|enzo)$/u';
const LA_IT_PLACES_RE = '/\b(milano|milan|roma|rome|fiumicino|malpensa|linate|torino|turin|napoli|naples|venezia|venice|bologna|firenze|'
    . 'florence|verona|bergamo|orio al serio|genova|genoa|palermo|catania|bari|pisa|cagliari|trieste|padova|padua|brescia|sardinia|'
    . 'sardegna|sicily|sicilia|tuscany|toscana|lombardy|lombardia|piedmont|piemonte|puglia|apulia)\b/iu';

// ── Schema ───────────────────────────────────────────────────────────────────

function la_schema(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db->exec("CREATE TABLE IF NOT EXISTS lead_autoassign (
        id                 INT AUTO_INCREMENT PRIMARY KEY,
        staging_id         INT          NOT NULL,
        lead_key           VARCHAR(40)  DEFAULT NULL,
        customer_name      VARCHAR(200) DEFAULT NULL,
        email              VARCHAR(200) DEFAULT NULL,
        source             VARCHAR(30)  DEFAULT NULL,
        run_id             INT          DEFAULT NULL,
        evaluated_at       DATETIME     NOT NULL,
        mode               VARCHAR(10)  NOT NULL DEFAULT 'shadow',
        decision           VARCHAR(10)  NOT NULL,
        agent_id           INT          DEFAULT NULL,
        language           VARCHAR(10)  DEFAULT NULL,
        direct_tag         VARCHAR(40)  DEFAULT NULL,
        reason             TEXT         DEFAULT NULL,
        flags              TEXT         DEFAULT NULL,
        request_id         INT          DEFAULT NULL,
        alerted_at         DATETIME     DEFAULT NULL,
        outcome            VARCHAR(20)  DEFAULT NULL,
        outcome_agent_id   INT          DEFAULT NULL,
        outcome_request_id INT          DEFAULT NULL,
        outcome_at         DATETIME     DEFAULT NULL,
        UNIQUE KEY uk_lead_key (lead_key),
        KEY idx_staging (staging_id),
        KEY idx_eval (evaluated_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS lead_autoassign_run (
        id           INT AUTO_INCREMENT PRIMARY KEY,
        started_at   DATETIME     NOT NULL,
        finished_at  DATETIME     DEFAULT NULL,
        mode         VARCHAR(10)  NOT NULL DEFAULT 'shadow',
        trigger_by   VARCHAR(20)  DEFAULT NULL,
        synced       INT          NOT NULL DEFAULT 0,
        sync_error   VARCHAR(500) DEFAULT NULL,
        evaluated    INT          NOT NULL DEFAULT 0,
        assigned     INT          NOT NULL DEFAULT 0,
        held         INT          NOT NULL DEFAULT 0,
        mailed       TINYINT      NOT NULL DEFAULT 0,
        error        VARCHAR(500) DEFAULT NULL,
        KEY idx_started (started_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS lead_seller_rules (
        agent_id        INT          NOT NULL PRIMARY KEY,
        share_pct       INT          NOT NULL DEFAULT 100,
        next_share_pct  INT          DEFAULT NULL,
        next_share_from DATE         DEFAULT NULL,
        max_7d          INT          DEFAULT NULL,
        pause_from      DATE         DEFAULT NULL,
        pause_to        DATE         DEFAULT NULL,
        updated_at      DATETIME     DEFAULT NULL,
        updated_by      VARCHAR(80)  DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function la_live(): bool {
    return defined('LEAD_AUTOASSIGN_LIVE') && LEAD_AUTOASSIGN_LIVE;
}

function la_pools(): array {
    $p = (defined('LEAD_AUTOASSIGN_POOLS') && is_array(LEAD_AUTOASSIGN_POOLS)) ? LEAD_AUTOASSIGN_POOLS : [];
    return array_merge(LA_POOLS_DEFAULT, $p);
}

/** Loads hubspot_sync.php as a library (hs_check_duplicates, hs_mark_processed, hs_sync_incremental). false = no token. */
function la_hs_lib(): bool {
    if (function_exists('hs_insert_lead')) return true;
    if (!defined('HUBSPOT_TOKEN')) return false;
    if (!defined('HS_INCLUDED')) define('HS_INCLUDED', true);
    require_once __DIR__ . '/../hubspot_sync.php';
    return true;
}

// ── Share, weekly maximum, pause per seller ──────────────────────────────────

const LA_RULE_DEFAULT = ['share_pct' => 100, 'next_share_pct' => null, 'next_share_from' => null, 'max_7d' => null,
                         'pause_from' => null, 'pause_to' => null];
const LA_SHARE_MIN = 10;   // less than this = a pause

/** A lead_seller_rules row as it stands on $today: a next share already started is the share, a pause already over is gone. */
function la_rule_on(?array $row, string $today): array {
    $r = array_merge(LA_RULE_DEFAULT, array_intersect_key($row ?: [], LA_RULE_DEFAULT));
    foreach (['share_pct', 'next_share_pct', 'max_7d'] as $k) if ($r[$k] !== null) $r[$k] = (int)$r[$k];
    if ($r['next_share_pct'] !== null && $r['next_share_from'] !== null && $r['next_share_from'] <= $today) {
        $r['share_pct'] = $r['next_share_pct'];
        $r['next_share_pct'] = $r['next_share_from'] = null;
    }
    if ($r['pause_to'] !== null && $r['pause_to'] < $today) $r['pause_from'] = $r['pause_to'] = null;
    return $r;
}

/**
 * $cur (la_rule_on()) with the changes of $in: only the keys given, '' / null clears (share_pct → 100).
 * → ['rule' => array, 'error' => string|null].
 */
function la_rule_merge(array $cur, array $in, string $today): array {
    $bad = function (string $e) use ($cur) { return ['rule' => $cur, 'error' => $e]; };
    $r = $cur;
    foreach (array_keys(LA_RULE_DEFAULT) as $k) {
        if (!array_key_exists($k, $in)) continue;
        if ($in[$k] !== null && !is_scalar($in[$k])) return $bad("$k is not valid");
        $v = trim((string)$in[$k]);
        if ($v === '') { $r[$k] = LA_RULE_DEFAULT[$k]; continue; }
        if (in_array($k, ['next_share_from', 'pause_from', 'pause_to'], true)) {
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return $bad("$k must be a date (YYYY-MM-DD)");
            $r[$k] = $v;
            continue;
        }
        if (!preg_match('/^\d{1,3}$/', $v)) return $bad("$k must be a whole number");
        $r[$k] = (int)$v;
    }
    foreach (['share_pct', 'next_share_pct'] as $k) {
        if ($r[$k] !== null && ($r[$k] < LA_SHARE_MIN || $r[$k] > 100)) return $bad('The share must be between ' . LA_SHARE_MIN . ' and 100 % (for no leads at all use the pause)');
    }
    if ($r['max_7d'] !== null && $r['max_7d'] < 1) return $bad('The maximum in 7 days must be at least 1 (for no leads at all use the pause)');
    if (($r['next_share_pct'] === null) !== ($r['next_share_from'] === null)) return $bad('A future share needs both the % and the start date');
    if ($r['pause_to'] !== null && $r['pause_from'] === null) $r['pause_from'] = $today;
    if ($r['pause_from'] !== null && $r['pause_to'] === null) return $bad('The pause needs an end date');
    if ($r['pause_from'] !== null && $r['pause_to'] < $r['pause_from']) return $bad('The pause ends before it starts');
    if ($r['pause_to'] !== null && $r['pause_to'] < $today) return $bad('The pause is already over');
    return ['rule' => la_rule_on($r, $today), 'error' => null];
}

/**
 * Saves the rules of one seller of the pools ($in: share_pct, next_share_pct + next_share_from, max_7d, pause_from, pause_to;
 * only the keys given change). Nothing written unless $confirm. → ['ok', 'error', 'agent', 'before', 'after'].
 */
function la_rules_save(PDO $db, int $agentId, array $in, string $by, bool $confirm): array {
    la_schema($db);
    $name = null;
    foreach (la_sellers($db) as $s) if ($s['agent_id'] && $s['agent_id'] === $agentId) $name = $s['agent_name'];
    if ($name === null) return ['ok' => false, 'error' => 'This agent is not a seller of the automatic assignment'];
    $today = date('Y-m-d');
    $st = $db->prepare("SELECT * FROM lead_seller_rules WHERE agent_id = ?");
    $st->execute([$agentId]);
    $before = la_rule_on($st->fetch(PDO::FETCH_ASSOC) ?: null, $today);
    $m = la_rule_merge($before, $in, $today);
    if ($m['error']) return ['ok' => false, 'error' => $m['error']];
    $r = $m['rule'];
    if ($confirm) {
        $db->prepare("REPLACE INTO lead_seller_rules (agent_id, share_pct, next_share_pct, next_share_from, max_7d, pause_from, pause_to, updated_at, updated_by)
                      VALUES (?,?,?,?,?,?,?,?,?)")
           ->execute([$agentId, $r['share_pct'], $r['next_share_pct'], $r['next_share_from'], $r['max_7d'], $r['pause_from'], $r['pause_to'],
                      date('Y-m-d H:i:s'), mb_substr($by, 0, 80)]);
    }
    return ['ok' => true, 'error' => null, 'agent' => $name, 'before' => $before, 'after' => $r];
}

// ── Sellers, leave, load ─────────────────────────────────────────────────────

/**
 * Sellers of all pools: name => ['name', 'agent_id', 'agent_name', 'active', 'langs' => ['it', …], 'leave_today',
 * 'leave_until', 'error', + the rules of la_rule_on() and 'paused_today']. agents.name exact (case-insensitive), else "<name> …" when unique; LEAD_AUTOASSIGN_AGENT_IDS
 * (name => agent id) fixes a wrong match. Leave: leave_entries.employee_name the same way, today's date (EAT).
 */
function la_sellers(PDO $db): array {
    $ids = (defined('LEAD_AUTOASSIGN_AGENT_IDS') && is_array(LEAD_AUTOASSIGN_AGENT_IDS)) ? LEAD_AUTOASSIGN_AGENT_IDS : [];
    $out = [];
    foreach (la_pools() as $pool => $names) {
        foreach ($names as $n) {
            if (!isset($out[$n])) $out[$n] = ['name' => $n, 'agent_id' => null, 'agent_name' => null, 'active' => false,
                                              'langs' => [], 'leave_today' => false, 'leave_until' => null, 'error' => null]
                                              + LA_RULE_DEFAULT + ['paused_today' => false];
            $lang = $pool === 'en_help' ? 'en (aiuto)' : $pool;
            if (!in_array($lang, $out[$n]['langs'], true)) $out[$n]['langs'][] = $lang;
        }
    }
    $today = date('Y-m-d');
    la_schema($db);
    $rules = [];
    foreach ($db->query("SELECT * FROM lead_seller_rules")->fetchAll(PDO::FETCH_ASSOC) as $r) $rules[(int)$r['agent_id']] = $r;
    foreach ($out as $n => &$s) {
        if (isset($ids[$n])) {
            $st = $db->prepare("SELECT id, name, active FROM agents WHERE id = ?");
            $st->execute([(int)$ids[$n]]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $st = $db->prepare("SELECT id, name, active FROM agents WHERE LOWER(TRIM(name)) = LOWER(?)");
            $st->execute([$n]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) {
                $st = $db->prepare("SELECT id, name, active FROM agents WHERE name LIKE ?");
                $st->execute([$n . ' %']);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            }
        }
        if (count($rows) === 1) {
            $s['agent_id'] = (int)$rows[0]['id'];
            $s['agent_name'] = (string)$rows[0]['name'];
            $s['active'] = (bool)$rows[0]['active'];
        } else {
            $s['error'] = $rows ? 'several agents for "' . $n . '"' : 'no agent "' . $n . '"';
        }
        $s = array_merge($s, la_rule_on($rules[(int)$s['agent_id']] ?? null, $today));
        $s['paused_today'] = $s['pause_from'] !== null && $s['pause_from'] <= $today && $s['pause_to'] >= $today;
        try {
            $st = $db->prepare("SELECT MAX(end_date) FROM leave_entries
                                WHERE (LOWER(TRIM(employee_name)) = LOWER(?) OR employee_name LIKE ?) AND start_date <= ? AND end_date >= ?");
            $st->execute([$n, $n . ' %', $today, $today]);
            $until = $st->fetchColumn();
            if ($until) { $s['leave_today'] = true; $s['leave_until'] = (string)$until; }
        } catch (Throwable $e) {
            // leave module never used: no leave_entries table
        }
    }
    unset($s);
    return $out;
}

/** SQL condition: a direct-client request (channel, else the folder tag of rows without one). */
function la_direct_sql(string $a = 'r'): string {
    return "($a.channel = 'direct' OR ($a.channel IS NULL AND ($a.practice_code LIKE '%-Drct)' OR $a.practice_code LIKE '%-EleonoraOngaro)')))";
}

/**
 * agent_id => ['today', 'd7', 'd30' (direct requests assigned), 'agency_d7', 'open' (open requests, all channels),
 * 'open_direct']. Assignment date = assigned_at, else date_received (assign_date_sql()).
 */
function la_loads(PDO $db, array $agentIds): array {
    $agentIds = array_values(array_filter(array_map('intval', $agentIds)));
    $out = [];
    foreach ($agentIds as $id) $out[$id] = ['today' => 0, 'd7' => 0, 'd30' => 0, 'agency_d7' => 0, 'open' => 0, 'open_direct' => 0];
    if (!$agentIds) return $out;
    assign_schema($db);
    $in = implode(',', $agentIds);
    $ad = assign_date_sql('r');
    $dir = la_direct_sql('r');
    $closed = "'" . implode("','", LA_CLOSED_STATUSES) . "'";
    $today = date('Y-m-d');
    $d7 = date('Y-m-d', strtotime('-6 days'));
    $d30 = date('Y-m-d', strtotime('-29 days'));
    $st = $db->prepare("SELECT r.agent_id,
            SUM($dir AND $ad = ?)  AS today,
            SUM($dir AND $ad >= ?) AS d7,
            SUM($dir AND $ad >= ?) AS d30,
            SUM(r.channel = 'agency' AND $ad >= ?) AS agency_d7,
            SUM(r.status NOT IN ($closed)) AS open_all,
            SUM($dir AND r.status NOT IN ($closed)) AS open_direct
        FROM requests r WHERE r.agent_id IN ($in) GROUP BY r.agent_id");
    $st->execute([$today, $d7, $d30, $d7]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['agent_id']] = ['today' => (int)$r['today'], 'd7' => (int)$r['d7'], 'd30' => (int)$r['d30'],
            'agency_d7' => (int)$r['agency_d7'], 'open' => (int)$r['open_all'], 'open_direct' => (int)$r['open_direct']];
    }
    return $out;
}

/** Direct requests of the last 7 days + what this run already gave. */
function la_load7(array $s, array $loads, array $extra): int {
    return (int)($loads[$s['agent_id']]['d7'] ?? 0) + (int)($extra[$s['agent_id']] ?? 0);
}

/** At the weekly maximum (max_7d). */
function la_capped(array $s, array $loads, array $extra): bool {
    return ($s['max_7d'] ?? null) !== null && la_load7($s, $loads, $extra) >= (int)$s['max_7d'];
}

/** Known, active, not on leave, not paused, below the weekly maximum. */
function la_can_take(?array $s, array $loads, array $extra): bool {
    return $s && $s['agent_id'] && $s['active'] && !$s['leave_today'] && empty($s['paused_today']) && !la_capped($s, $loads, $extra);
}

/** Share as a factor: 1 = 100 %. */
function la_share(array $s): float {
    return max(LA_SHARE_MIN, (int)($s['share_pct'] ?? 100)) / 100;
}

/** "Asia" / "Asia (share 50%)" for the reasons. */
function la_seller_label(array $s): string {
    return $s['name'] . ((int)($s['share_pct'] ?? 100) !== 100 ? ' (share ' . (int)$s['share_pct'] . '%)' : '');
}

/**
 * The seller of $names with the lowest load: (direct requests of the last 7 days + what this run already gave + the new
 * one) ÷ share, then open requests, then name. With every share at 100 % = the fewest requests. null when nobody is available.
 */
function la_pick(array $names, array $sellers, array $loads, array $extra): ?array {
    $best = null; $bestKey = null;
    foreach ($names as $n) {
        $s = $sellers[$n] ?? null;
        if (!la_can_take($s, $loads, $extra)) continue;
        $load = la_load7($s, $loads, $extra);
        $open = (int)($loads[$s['agent_id']]['open'] ?? 0);
        $key = [round(($load + 1) / la_share($s), 4), $open, $n];
        if ($bestKey === null || $key < $bestKey) { $bestKey = $key; $best = $s + ['load' => $load, 'open' => $open]; }
    }
    return $best;
}

/** Available sellers of a pool (names). */
function la_available(array $names, array $sellers, array $loads, array $extra): array {
    return array_values(array_filter($names, function ($n) use ($sellers, $loads, $extra) {
        return la_can_take($sellers[$n] ?? null, $loads, $extra);
    }));
}

/**
 * Seller for a language group with the reason. → ['seller' => array|null, 'reason' => string].
 * $itOrigin (la_italian_origin()['why'], '' = no): an English lead from an Italian client goes to the least loaded of
 * the en + en_help pools (Agustin / Nuru / Anderson) instead of Agustin first.
 */
function la_choose(string $group, array $sellers, array $loads, array $extra, string $itOrigin = ''): array {
    $pools = la_pools();
    if (isset(LA_TOPIC_LABELS[$group])) {
        $s = la_pick($pools[$group], $sellers, $loads, $extra);
        return ['seller' => $s, 'reason' => $s ? LA_TOPIC_LABELS[$group] . " → {$s['name']}, 7-day load {$s['load']}" : ''];
    }
    $load = function ($n) use ($sellers, $loads, $extra) { return la_load7($sellers[$n], $loads, $extra) / la_share($sellers[$n]); };
    if ($group === 'en' && $itOrigin !== '') {
        $names = la_available(array_values(array_unique(array_merge($pools['en'], $pools['en_help']))), $sellers, $loads, $extra);
        $s = la_pick($names, $sellers, $loads, $extra);
        return ['seller' => $s, 'reason' => $s ? sprintf('English, Italian client (%s) → %s, lowest load of %s (7 days %d, open %d)',
                                                        $itOrigin, la_seller_label($s), implode(' / ', $names), $s['load'], $s['open']) : ''];
    }
    if ($group === 'en') {
        $main = la_available($pools['en'], $sellers, $loads, $extra);
        $help = la_available($pools['en_help'], $sellers, $loads, $extra);
        if (!$main) {
            $s = la_pick($help, $sellers, $loads, $extra);
            $who = implode(' / ', $pools['en']);
            return ['seller' => $s, 'reason' => $s ? "English: $who on leave / not available → " . la_seller_label($s) . ", 7-day load {$s['load']}" : ''];
        }
        $m = la_pick($main, $sellers, $loads, $extra);
        if ($help) {
            $avg = array_sum(array_map($load, $help)) / count($help);
            if ($load($m['name']) > LA_OVERFLOW_RATIO * $avg + LA_OVERFLOW_MARGIN) {
                $s = la_pick($help, $sellers, $loads, $extra);
                return ['seller' => $s, 'reason' => sprintf('English: %s has %d direct requests in 7 days, the helpers %.1f on average → %s (%d)',
                                                             la_seller_label($m), $m['load'], $avg, la_seller_label($s), $s['load'])];
            }
        }
        return ['seller' => $m, 'reason' => 'English → ' . la_seller_label($m) . ", 7-day load {$m['load']}"];
    }
    $names = $group === 'it' ? $pools['it'] : $pools['other'];
    $s = la_pick($names, $sellers, $loads, $extra);
    if (!$s) return ['seller' => null, 'reason' => ''];
    $label = $group === 'it' ? 'Italian' : 'other language (translator / AI needed)';
    return ['seller' => $s, 'reason' => "$label → " . la_seller_label($s) . ", lowest load (7 days {$s['load']}, open {$s['open']})"];
}

// ── Reading the lead ─────────────────────────────────────────────────────────

/** The client's own text: initial_request without the English header lines / labels hubspot_sync.php adds. */
function la_free_text(array $lead): string {
    $t = (string)($lead['initial_request'] ?? '');
    $labels = implode('|', array_map(function ($l) { return preg_quote($l, '/'); }, LA_HEADER_LABELS));
    $lines = [];
    foreach (preg_split('/\R/u', $t) as $line) {
        if (preg_match('/^---.*---\s*$/u', $line)) continue;
        $line = preg_replace('/^(' . $labels . '):\s*/u', '', $line);
        if (preg_match('/^(Email|WhatsApp\/Phone):/u', $line)) continue;
        $lines[] = $line;
    }
    $email = (string)($lead['email'] ?? '');
    $out = trim(implode("\n", $lines));
    if ($email !== '') $out = str_ireplace($email, ' ', $out);
    return $out;
}

/** Non-empty raw HubSpot properties (raw_data JSON), plus the Collected Forms values. */
function la_raw(array $lead): array {
    $raw = json_decode((string)($lead['raw_data'] ?? ''), true);
    if (!is_array($raw)) return [];
    $out = [];
    foreach ($raw as $k => $v) {
        if (is_string($v) && trim($v) !== '') $out[strtolower((string)$k)] = trim($v);
    }
    foreach ((array)($raw['_captured_form'] ?? []) as $k => $v) {
        if (is_scalar($v) && trim((string)$v) !== '') $out['cf:' . strtolower((string)$k)] = trim((string)$v);
    }
    if (!empty($raw['_ticket']['content'])) $out['_ticket'] = (string)$raw['_ticket']['content'];
    return $out;
}

/** Language of the last web form from its name ("Beach Simba Form EN", "Booking Form IT"). → it | en | ''. */
function la_form_language(array $raw): string {
    $form = strtolower(trim((string)($raw['recent_conversion_event_name'] ?? '')));
    if ($form === '') return '';
    if (preg_match('/\bform (it|en)$/', $form, $m)) return $m[1];
    if (preg_match('/\b(it|ita|italian|italiano)\b|richiesta|preventivo|contatt/', $form)) return 'it';
    if (preg_match('/\b(en|eng|english)\b|booking form|request|contact us/', $form)) return 'en';
    return '';
}

/**
 * Language of the lead. → ['lang' => it|en|fr|es|de|pt|'', 'group' => it|en|other|'', 'why' => string].
 * Order: the free text (stop words, clear winner), the form fields (Italian / English HubSpot properties), the email
 * domain (.it / .de …) or the phone prefix (+39). An explicit 'language' from the caller (Cowork) wins.
 */
function la_detect_language(array $lead, string $given = ''): array {
    $grp = function ($l) { return $l === 'it' || $l === 'en' ? $l : ($l === '' ? '' : 'other'); };
    $given = strtolower(trim($given));
    if ($given !== '' && preg_match('/^[a-z]{2}$/', $given)) return ['lang' => $given, 'group' => $grp($given), 'why' => 'given by whoever created the lead'];

    $text = mb_strtolower(la_free_text($lead));
    $words = preg_split('/[^\p{L}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
    $score = [];
    foreach (LA_STOPWORDS as $l => $list) {
        $set = array_flip($list);
        $n = 0;
        foreach ($words as $w) if (isset($set[$w])) $n++;
        $score[$l] = $n;
    }
    arsort($score);
    $top = array_keys($score);
    $s1 = $score[$top[0]]; $s2 = $score[$top[1]];
    $byText = ($s1 >= 3 && $s1 >= 1.5 * $s2)
            ? ['lang' => $top[0], 'group' => $grp($top[0]), 'why' => 'text (' . $s1 . ' words ' . (LA_LANG_NAMES[$top[0]] ?? $top[0]) . ')'] : null;
    // iBot: the conversation also holds the bot's own questions, so the form fields come first there.
    $isBot = ($lead['source'] ?? '') === 'iBot';
    if ($byText && !$isBot) return $byText;

    $raw = la_raw($lead);
    $it = 0; $en = 0;
    foreach (LA_FIELDS_IT as $f) if (isset($raw[$f])) $it++;
    foreach (LA_FIELDS_EN as $f) if (isset($raw[$f])) $en++;
    foreach ($raw as $k => $v) {
        if (strpos($k, 'cf:') !== 0) continue;
        if (preg_match('/nome|cognome|viaggio|messaggio|partenza|date_del|richiesta/', $k)) $it++;
        elseif (preg_match('/name|surname|people|travel|arrival|departure|request/', $k)) $en++;
    }
    // A web form: its name decides, the fields may be left from an earlier iBot chat. iBot: the form may be the old one.
    $form = la_form_language($raw);
    if ($form !== '' && !$isBot) { $it = $form === 'it' ? 1 : 0; $en = 1 - $it; }
    elseif ($form === 'it') $it += 2;
    elseif ($form === 'en') $en += 2;
    $contact = la_contact_language($lead);
    if ($it !== $en && max($it, $en) >= 1) {
        $l = $it > $en ? 'it' : 'en';
        // The form (IT / EN page of the site) is only where the client clicked: a phone / email of another country wins,
        // unless the client's own text agrees with the form (Ava Kim, +1 415, "Booking Form IT", no text: 21 Dec 2026).
        // An Italian contact on the English form stays English (la_italian_origin() then picks Agustin / Nuru / Anderson).
        if ($contact['lang'] !== '' && $contact['lang'] !== 'it' && $contact['lang'] !== $l && !($byText && $byText['lang'] === $l)) {
            return ['lang' => $contact['lang'], 'group' => $grp($contact['lang']),
                    'why' => $contact['why'] . ' (the ' . ($l === 'it' ? 'Italian' : 'English') . ' form alone is not enough)'];
        }
        return ['lang' => $l, 'group' => $l, 'why' => ($l === 'it' ? 'Italian' : 'English') . ' form'];
    }
    if ($byText) return $byText;
    if ($s1 >= 2 && $s1 > $s2) {
        return ['lang' => $top[0], 'group' => $grp($top[0]), 'why' => 'short text (' . $s1 . ' words ' . (LA_LANG_NAMES[$top[0]] ?? $top[0]) . ')'];
    }
    if ($contact['lang'] !== '') return ['lang' => $contact['lang'], 'group' => $grp($contact['lang']), 'why' => $contact['why']];
    return ['lang' => '', 'group' => '', 'why' => 'no clue'];
}

/** Language of the client's contact: email country domain, else phone prefix. → ['lang' => it|en|fr|es|de|pt|'', 'why']. */
function la_contact_language(array $lead): array {
    $email = strtolower((string)($lead['email'] ?? ''));
    $tld = ($p = strrpos($email, '.')) !== false ? substr($email, $p + 1) : '';
    $tldLang = ['it' => 'it', 'ch' => '', 'uk' => 'en', 'us' => 'en', 'au' => 'en', 'ie' => 'en', 'ca' => 'en', 'nz' => 'en',
                'za' => 'en', 'fr' => 'fr', 'be' => '', 'es' => 'es', 'mx' => 'es', 'ar' => 'es', 'de' => 'de', 'at' => 'de',
                'pt' => 'pt', 'br' => 'pt'];
    if (!empty($tldLang[$tld])) return ['lang' => $tldLang[$tld], 'why' => 'email domain .' . $tld];
    $phone = preg_replace('/[^\d+]/', '', (string)($lead['phone'] ?? ''));
    if (preg_match('/^(\+|00)39/', $phone)) return ['lang' => 'it', 'why' => 'phone +39'];
    if (preg_match('/^(?:\+|00)(44|1|61|353|64|27)/', $phone, $m)) return ['lang' => 'en', 'why' => 'phone +' . $m[1]];
    if (preg_match('/^(?:\+|00)(33)/', $phone, $m))              return ['lang' => 'fr', 'why' => 'phone +' . $m[1]];
    if (preg_match('/^(?:\+|00)(34|52|54)/', $phone, $m))        return ['lang' => 'es', 'why' => 'phone +' . $m[1]];
    if (preg_match('/^(?:\+|00)(49|43)/', $phone, $m))           return ['lang' => 'de', 'why' => 'phone +' . $m[1]];
    if (preg_match('/^(?:\+|00)(351|55)/', $phone, $m))          return ['lang' => 'pt', 'why' => 'phone +' . $m[1]];
    return ['lang' => '', 'why' => ''];
}

/**
 * Italian client whatever the language they write in (used for English leads).
 * → ['it' => bool, 'score' => int, 'why' => 'email .it + name Marco Rossi' | ''].
 */
function la_italian_origin(array $lead): array {
    $pts = 0; $why = [];
    $add = function (int $p, string $w) use (&$pts, &$why) { $pts += $p; $why[] = $w; };

    $email = strtolower(trim((string)($lead['email'] ?? '')));
    if (preg_match('/@[^@\s]+\.it$/', $email)) $add(2, 'email .it');

    $phone = preg_replace('/[^\d+]/', '', (string)($lead['phone'] ?? ''));
    if (preg_match('/^(\+|00)39/', $phone) || preg_match('/^393\d{8,9}$/', $phone)) $add(2, 'phone +39');
    elseif (preg_match('/^3\d{8,9}$/', $phone)) $add(1, 'Italian mobile?');   // 1 only: US numbers (305…, 312…) look the same

    $raw = la_raw($lead);
    $form = la_form_language($raw);
    $byName = $form !== '' && ($lead['source'] ?? '') !== 'iBot';   // the name of the web form decides, not its fields
    $itForm = $form === 'it';
    if (!$byName && !$itForm) {
        foreach (LA_FIELDS_IT as $f) if (isset($raw[$f])) { $itForm = true; break; }
    }
    if (!$byName && !$itForm) {
        foreach ($raw as $k => $v) {
            if (strpos($k, 'cf:') === 0 && preg_match('/nome|cognome|viaggio|messaggio|partenza|richiesta/', $k)) { $itForm = true; break; }
        }
    }
    // The form is only where the client clicked: with a phone / email of another country it needs a second signal.
    $contact = la_contact_language($lead)['lang'];
    if ($itForm) $add($contact === '' || $contact === 'it' ? 2 : 1, 'Italian form');

    $ipc = strtolower(trim((string)($raw['ip_country_code'] ?? '')));
    $ipn = strtolower(trim((string)($raw['ip_country'] ?? '')));
    if ($ipc === 'it' || in_array($ipn, ['italy', 'italia', 'it'], true)) $add(1, 'IP in Italy');

    $text = la_free_text($lead);
    if (preg_match('/\b(italy|italia|italian[oi]?|italians)\b/iu', $text, $m)) $add(2, 'text: "' . $m[1] . '"');
    elseif (preg_match(LA_IT_PLACES_RE, $text, $m)) $add(1, 'text: "' . $m[1] . '"');

    // Name: first token in the Italian first-name list, last token Italian-style; both = strong, one = medium.
    // "MattiaNiccolai" → "Mattia Niccolai" before lower-casing
    $name = mb_strtolower(preg_replace('/(\p{Ll})(\p{Lu})/u', '$1 $2', trim((string)($lead['customer_name'] ?? ''))));
    if ($name !== '' && strpos($name, '@') === false) {
        $tok = preg_split('/[^\p{L}\']+/u', $name, -1, PREG_SPLIT_NO_EMPTY);
        $first = $tok[0] ?? '';
        $last  = count($tok) > 1 ? $tok[count($tok) - 1] : '';
        $fn = $first !== '' && in_array($first, LA_IT_FIRSTNAMES, true);
        $sn = mb_strlen($last) >= 4 && preg_match(LA_IT_SURNAME_RE, $last);
        $orig = trim((string)$lead['customer_name']);
        if ($fn && $sn) $add(2, 'name ' . $orig);
        elseif ($fn)    $add(1, 'first name ' . ($tok[0] ?? ''));
        elseif ($sn)    $add(1, 'surname ' . $last);
    }
    return ['it' => $pts >= LA_IT_ORIGIN_MIN, 'score' => $pts, 'why' => implode(' + ', $why)];
}

/**
 * Trip with a seller of its own, whatever the load. → ['topic' => kili | kenya | '', 'why' => string].
 * kili: climbing words next to "Kilimanjaro" (most leads name only the airport or the view), a route name, or "trekking"
 * in the form / iBot activities (there it means Kilimanjaro, unless the destination is another country).
 * kenya: Kenya asked and not Tanzania too (form destinations first, else the text); trips already done don't count.
 */
function la_topic(array $lead): array {
    $req = (string)($lead['initial_request'] ?? '');
    $line = function (string $label) use ($req) {
        return preg_match('/^' . $label . ':[ \t]*(.+)$/miu', $req, $m) ? mb_strtolower(trim($m[1])) : '';
    };
    $dest = $line('Destinations'); $act = $line('Activities'); $form = $line('Form');
    $t = mb_strtolower(la_free_text($lead));
    $kili = 'k[iy]l+im[ao]n\w*';
    $no = '(?:non|no|not|senza|without|rather than|nicht|ohne|sin|sans|pas)';

    // Kilimanjaro: drop the airport mentions, then look for a climb in the same sentence.
    $k = preg_replace('/\b(?:airport|a[eé]roporto?|aeropuerto|flughafen)(?:[ \t]+(?:of|di|de|del|du|international|internazionale|internacional|intl))*[ \t]+(?:mount[ \t]+)?' . $kili . '/u', ' ', $t);
    $k = preg_replace('/\b' . $kili . '[ \t]*(?:int(?:ernational|ernazionale|\'?l)\.?[ \t]*)?(?:airport|airoport|flughafen|\(?jro\b\)?)/u', ' ', $k);
    $climb = '(?:trek\w*|climb(?:ing)?|scala(?:re|ta|te)|salit[ae]|salire|vetta|cima|summit\w*|ascen[ts]\w*|(?<!day )(?<!day-)hik(?:e|ing)|'
           . 'besteig\w*|gravir|escalar|subir|subida)';
    $gap = '[^.;!?\n]{0,50}?';
    foreach (['/\b' . $climb . '\b' . $gap . '\b' . $kili . '/u', '/\b' . $kili . $gap . '\b' . $climb . '\b/u'] as $re) {
        if (!preg_match_all($re, $k, $mm, PREG_OFFSET_CAPTURE)) continue;
        foreach ($mm[0] as [$hit, $pos]) {
            if (preg_match('/\b' . $no . '\b/u', $hit)) continue;
            if (preg_match('/\b' . $no . '\W+(?:\w+\W+){0,2}$/u', substr($k, 0, $pos))) continue;
            return ['topic' => 'kili', 'why' => 'text: "' . mb_substr(trim(preg_replace('/\s+/u', ' ', $hit)), 0, 80) . '"'];
        }
    }
    if (preg_match('/\b(?:machame|lemosho|rongai|umbwe)\b|\bmarangu[ \t]+route\b|\b(?:route|via|rotta)[ \t]+marangu\b/u', $k, $m)) {
        return ['topic' => 'kili', 'why' => 'route: ' . $m[0]];
    }
    $kenyaRe = '/\b(?:ken[yi]a|masai mara|maasai mara|amboseli|tsavo|samburu)\b/u';
    if (strpos($act, 'trek') !== false && !preg_match('/ken[yi]a|uganda|r[uw]anda|namibia|madagascar/u', $dest)) {
        return ['topic' => 'kili', 'why' => 'activities: ' . mb_substr($act, 0, 60)];
    }

    // Kenya
    if (preg_match('/\bken[yi]a\b/u', $form)) return ['topic' => 'kenya', 'why' => 'form: ' . mb_substr($form, 0, 60)];
    $tzRe = '/\b(?:tan[zs]ania|serengeti|ngorongoro|tarangire|manyara|arusha|' . $kili . ')\b/u';
    if (preg_match('/ken[yi]a|tan[zs]ania/u', $dest)) {
        $ok = preg_match($kenyaRe, $dest) && !preg_match('/tan[zs]ania|' . $kili . '/u', $dest);
        return $ok ? ['topic' => 'kenya', 'why' => 'destination: ' . mb_substr($dest, 0, 60)] : ['topic' => '', 'why' => ''];
    }
    // The page of the form ("Safari in Tanzania e mare a Zanzibar") is not what the client asks.
    $c = $form !== '' ? str_replace($form, ' ', $t) : $t;
    $c = preg_replace('/\bkenya airways\b|\bmount kenya\b|\bmonte kenya\b/u', ' ', $c);
    // A sentence about a past trip: its Tanzania doesn't count, nor its Kenya when that is the only country there.
    $c = preg_replace_callback('/[^.!?\n]+/u', function ($m) use ($tzRe) {
        if (!preg_match('/\banni fa\b|\byears? ago\b|\bl\W?anno scorso\b|\blast year\b|\bgi[àa] (?:viaggiat|stat|fatt|visitat)|\balready (?:been|visited|done)\b/u', $m[0])) return $m[0];
        $x = preg_replace($tzRe, ' ', $m[0]);
        return $x === $m[0] ? ' ' : $x;
    }, $c);
    // "siamo già stati in Tanzania", "abbiamo fatto un safari in Kenya", "we have been to Kenya"
    $c = preg_replace('/\b(?:stat[oaie]|fatto|visitato|visto|been to|visited)\b[^.;,!?\n]{0,40}?\b(?:ken[yi]a|tan[zs]ania)\b/u', ' ', $c);
    $c = preg_replace('/\b' . $no . '\W+(?:\w+\W+){0,4}?(?:ken[yi]a|tan[zs]ania)\b/u', ' ', $c);
    if (preg_match($kenyaRe, $c, $m) && !preg_match($tzRe, $c)) return ['topic' => 'kenya', 'why' => 'text: "' . $m[0] . '"'];
    return ['topic' => '', 'why' => ''];
}

/** Email domains of the agencies and their contacts (lower case). */
function la_agency_domains(PDO $db): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    $add = function ($s) use (&$cache) {
        foreach (preg_split('/[,;\s]+/', strtolower((string)$s)) as $e) {
            if (($p = strrpos($e, '@')) === false) continue;
            $d = trim(substr($e, $p + 1), " .>");
            if ($d !== '' && !in_array($d, LA_FREEMAIL, true)) $cache[$d] = true;
        }
    };
    try { foreach ($db->query("SELECT email FROM agencies WHERE email IS NOT NULL AND email <> ''")->fetchAll(PDO::FETCH_COLUMN) as $e) $add($e); }
    catch (Throwable $e) {}
    try { foreach ($db->query("SELECT email FROM agency_contacts WHERE email IS NOT NULL AND email <> ''")->fetchAll(PDO::FETCH_COLUMN) as $e) $add($e); }
    catch (Throwable $e) {}
    return $cache;
}

/**
 * Words in the text that show the writer is an agency, '' = none. Trade terms ("our clients", "net rates") count anywhere;
 * "tour operator" / "travel agency" only when the writer means themselves ("we are a …", "our …", a signature line): private
 * clients write them too, about us ("your tour operator licence") or about others (24 Dec 2026).
 */
function la_agency_words(string $text): string {
    if (preg_match('/\b(nostr[io] client[ei]|per (un|una|dei|delle|alcuni) (nostr[aio] )?client[ei]|our clients?|my clients?|'
            . 'on behalf of (a |my |our )?clients?|net rates?|tariffe nette|b2b|commissionabil)/iu', $text, $m)) return $m[0];

    $trade = '(?:agenzi[ae] (?:di )?viagg(?:i|io)|agente (?:di )?viagg(?:i|io)|tour ?operators?|travel agen(?:ts?|cy|cies)|'
           . 'agence de voyages?|reisebüro|agencia de viajes)\b';
    // Up to N words between the opening and the trade word, in the same sentence and without a new clause.
    $gap = function (int $n, string $end): string {
        return '(?:(?!(?:and|or|but|with|from|for|to|e|ed|o|ma|con|per|da|che|who|et|avec|und|mit|y|que|\p{L}+ing|cerc\p{L}*)\b)[^\s.?!;:' . $end . ']+\s+){0,' . $n . '}';
    };
    $self = [
        // "we are a Spanish travel agency", "siamo un'agenzia viaggi", "this is a tour operator in …"
        '(?:siamo|sono|we are|we\'re|we’re|i am|i\'m|i’m|this is|nous sommes|je suis|wir sind|ich bin|somos|soy)\s+'
            . '(?:(?:un|una|uno|an?|the|une|eine?)\s+' . $gap(3, ',') . '|(?:un|l)[\'’]\s*)?' . $trade,
        // "I run a travel agency", "titolare di X, un tour operator", "I work with X, an Italian tour operator"
        '(?:(?:i|we) (?:run|own|manage|represent|work (?:for|with|at|in))|titolare (?:di|della|dell[\'’])|lavoro (?:per|con|in|presso)|rappresent(?:o|iamo))\s*'
            . $gap(6, '') . '(?:un[\'’]|l[\'’])?' . $trade,
        // "our travel agency", "il nostro tour operator"
        '(?:our|my|nostr[oa]|mi[oa]|notre|unser|nuestra)\s+' . $trade,
        // "X is a tour operator company registered in …"
        'is an?\s+' . $gap(2, ',') . $trade . '\s+(?:company\s+)?(?:registered|based|speciali[sz])\p{L}*',
    ];
    foreach ($self as $re) {
        if (preg_match('/(?<![\p{L}\p{N}])' . $re . '/iu', $text, $m)) return trim(preg_replace('/\s+/u', ' ', $m[0]));
    }

    // Signature or company name: a short line with the capitalised trade word, not a greeting, a question or a list item.
    foreach (preg_split('/\R/u', $text) as $line) {
        $line = trim($line, " \t>*_");
        if ($line === '' || mb_strlen($line) > 60 || !preg_match('/\b' . $trade . '/iu', $line, $m)) continue;
        if (!preg_match('/^\p{Lu}/u', $m[0]) || preg_match('/^[-•]|[?]|^(subject|oggetto|re|fwd?)\s*:/iu', $line)) continue;
        if (preg_match('/\b(gentil[ei]|spett\p{L}*|egregi\p{L}*|car[oi]|dear|hello|hi|salve|your|vostr[aoei]|licen[czs]\p{L}*|insurance|assicura\p{L}*)\b/iu', $line)) continue;
        return $line;
    }
    return '';
}

/**
 * Rules for one Incoming lead. $ctx = ['sellers', 'loads', 'extra' (agent_id => leads given this run)].
 * → ['decision' => assign|hold, 'agent_id', 'agent_name', 'language', 'lang_why', 'direct_tag', 'reason', 'flags' => [code => detail]].
 */
function la_evaluate(PDO $db, array $lead, array $ctx, string $givenLang = ''): array {
    $flags = [];
    $name  = trim((string)($lead['customer_name'] ?? ''));
    $email = strtolower(trim((string)($lead['email'] ?? '')));
    $phone = trim((string)($lead['phone'] ?? ''));
    $text  = la_free_text($lead);
    $all   = $name . "\n" . $text;

    // Duplicates: flag of the import, or the same email on a request.
    if (($lead['dup_flag'] ?? 'clean') !== 'clean') {
        $refs = json_decode((string)($lead['dup_refs'] ?? ''), true) ?: [];
        $bits = [];
        foreach (array_slice($refs, 0, 3) as $r) {
            $bits[] = ($r['table'] === 'requests' ? '#' . $r['id'] : 'Incoming') . ' ' . $r['name'] . ' (' . $r['match'] . ')';
        }
        $flags['duplicate'] = ($lead['dup_flag'] === 'definite' ? 'definite' : 'possible') . ($bits ? ': ' . implode(', ', $bits) : '');
    }
    if ($email !== '' && !isset($flags['duplicate'])) {
        $st = $db->prepare("SELECT r.id, r.customer_name, a.name AS agent FROM requests r LEFT JOIN agents a ON a.id = r.agent_id
                            WHERE LOWER(r.email) = ? ORDER BY r.id DESC LIMIT 2");
        $st->execute([$email]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if ($rows) {
            $flags['duplicate'] = 'same email: ' . implode(', ', array_map(function ($r) {
                return '#' . $r['id'] . ' ' . $r['customer_name'] . ($r['agent'] ? ' (' . $r['agent'] . ')' : '');
            }, $rows));
        }
    }

    // Agency: the email domain of an agency, a travel-trade domain, or trade words in the text.
    $domain = ($p = strrpos($email, '@')) !== false ? substr($email, $p + 1) : '';
    if ($domain !== '' && isset(la_agency_domains($db)[$domain])) {
        $flags['agency'] = 'domain ' . $domain . ' of an agency in the Hub';
    } elseif ($domain !== '' && !in_array($domain, LA_FREEMAIL, true)
              && preg_match('/viagg|travel|tour|voyage|reise|viaje|vacanz|holiday|trip|safari|turism|tourism/i', $domain)) {
        $flags['agency'] = 'travel company domain: ' . $domain;
    }
    if (!isset($flags['agency']) && ($w = la_agency_words($all)) !== '') $flags['agency'] = 'text: "' . $w . '"';

    // Spam.
    $urls = preg_match_all('#https?://|www\.#i', $all);
    if ($urls >= 2) $flags['spam'] = $urls . ' links in the text';
    elseif (preg_match('/\b(seo|backlinks?|guest post|crypto|bitcoin|casino|viagra|cialis|loan|forex|investment opportunit\w*|marketing services|'
                     . 'web ?design|website design|google first page|lead generation|ranking|porn|escort)\b/iu', $all, $m)) {
        $flags['spam'] = 'word "' . $m[0] . '"';
    } elseif (preg_match('/[\x{0400}-\x{04FF}\x{4E00}-\x{9FFF}\x{0600}-\x{06FF}]/u', $all)) {
        $flags['spam'] = 'Cyrillic / Chinese / Arabic characters';
    }

    if ($email === '' && preg_replace('/\D/', '', $phone) === '') $flags['no_contact'] = 'contact missing';
    if ($name === '' || strpos($name, '@') !== false || preg_match('#https?://|www\.|\d{3,}#', $name) || mb_strlen($name) > 60
        || bs_customer_name_error($name)) {
        $flags['name'] = '"' . mb_substr($name, 0, 60) . '"';
    }
    $dest = trim((string)($lead['destination'] ?? ''));
    if (trim((string)($lead['period'] ?? '')) === '' && empty($lead['pax']) && ($dest === '' || $dest === 'Other')
        && mb_strlen(preg_replace('/\s+/u', ' ', $text)) < 40) {
        $flags['empty'] = 'no useful data';
    }

    $lg = la_detect_language($lead, $givenLang);
    $directTag = preg_match('/eleonora\s*ongaro/iu', $all) ? 'EleonoraOngaro' : '';
    $ito = $lg['group'] === 'en' ? la_italian_origin($lead) : ['it' => false, 'why' => ''];

    $out = ['decision' => 'hold', 'agent_id' => null, 'agent_name' => null, 'language' => $lg['lang'], 'lang_why' => $lg['why'],
            'it_origin' => $ito['it'] ? $ito['why'] : '', 'direct_tag' => $directTag, 'reason' => '', 'flags' => []];
    // Trips with a seller of their own (Kilimanjaro trekking; Kenya for Italian clients) come before the language rules.
    $tp = la_topic($lead);
    $topic = $tp['topic'] === 'kenya' ? (($lg['group'] === 'it' || $ito['it']) ? 'kenya_it' : '') : $tp['topic'];
    $own = $topic !== '' ? la_choose($topic, $ctx['sellers'], $ctx['loads'], $ctx['extra']) : ['seller' => null, 'reason' => ''];
    if ($lg['group'] === '' && !$own['seller']) $flags['language'] = $lg['why'];
    if (!$flags) {
        if ($own['seller']) {
            $c = ['seller' => $own['seller'], 'reason' => $own['reason'] . ' (' . $tp['why'] . ')' . ($topic === 'kenya_it' && $ito['it'] ? ' · ' . $ito['why'] : '')];
        } else {
            $c = la_choose($lg['group'], $ctx['sellers'], $ctx['loads'], $ctx['extra'], $ito['it'] ? $ito['why'] : '');
            if ($topic !== '' && $c['seller']) {
                $c['reason'] = LA_TOPIC_LABELS[$topic] . ': ' . implode(' / ', la_pools()[$topic]) . ' on leave / not available · ' . $c['reason'];
            }
        }
        if ($c['seller']) {
            $out['decision'] = 'assign';
            $out['agent_id'] = (int)$c['seller']['agent_id'];
            $out['agent_name'] = (string)$c['seller']['agent_name'];
            $out['reason'] = $c['reason'] . ' · language from ' . $lg['why'] . ($directTag ? ' · referral Eleonora Ongaro' : '');
        } else {
            $flags['no_seller'] = 'group ' . $lg['group'];
        }
    }
    $out['flags'] = $flags;
    if ($flags) $out['reason'] = implode(' · ', array_map(function ($k, $v) { return (LA_FLAGS[$k] ?? $k) . ': ' . $v; }, array_keys($flags), $flags));
    return $out;
}

// ── Live creation ────────────────────────────────────────────────────────────

/** Creates the request as the Approve button does. → ['ok', 'request_id', 'folder_name', 'error']. */
function la_create(PDO $db, array $lead, array $ev): array {
    $name = trim((string)$lead['customer_name']);
    $guess = bs_guess_surname_from_email($name, (string)($lead['email'] ?? ''));
    $name = $guess !== '' ? $guess : bs_fix_name_case($name);
    $owner = null;
    if (is_file(__DIR__ . '/../../memo/memo_lib.php')) {
        require_once __DIR__ . '/../../memo/memo_lib.php';
        $owner = memo_owner($db);
    }
    $res = bs_create_request($db, [
        'date_received'   => $lead['date_received'],
        'customer_name'   => $name,
        'email'           => $lead['email'] ?? '',
        'whatsapp'        => $lead['phone'] ?? '',
        'source'          => $lead['source'],
        'channel'         => 'direct',
        'agency_id'       => '',
        'agent_id'        => $ev['agent_id'],
        'destination'     => $lead['destination'] ?? '',
        'period'          => $lead['period'] ?? '',
        'pax'             => $lead['pax'] ?? '',
        'status'          => 'Inquiry',
        'initial_request' => $lead['initial_request'] ?? '',
        'notes'           => $lead['notes'] ?? '',
    ], [
        'dup_override'             => true,   // checked by la_evaluate()
        'notify_agent'             => true,
        'creator_user_id'          => $owner ? (int)$owner['id'] : 0,
        'direct_tag'               => $ev['direct_tag'] ?: 'Drct',
        'initial_request_optional' => true,
    ]);
    if (!$res['ok']) return ['ok' => false, 'error' => implode(' ', $res['errors'])];
    $rid = (int)$res['request_id'];
    if (la_hs_lib()) hs_mark_processed($db, $lead['hubspot_id'] ?? null, 'approved', $name);
    $db->prepare("DELETE FROM lead_staging WHERE id = ?")->execute([(int)$lead['id']]);
    timeline_log($rid, 'note', 'Assigned automatically to ' . $ev['agent_name'], ['body' => tl_cut($ev['reason'], 500)]);
    return ['ok' => true, 'request_id' => $rid, 'folder_name' => $res['folder_name'], 'error' => null];
}

// ── Run ──────────────────────────────────────────────────────────────────────

/**
 * One run. $opt: sync (bool, default true: HubSpot incremental sync first), force (bool: ignore LA_MIN_GAP_SEC),
 * trigger (cron | api | page), mail (bool, default true), dry_run (bool: evaluate and return, write nothing).
 * → ['ok', 'msg', 'run_id', 'mode', 'synced', 'sync_error', 'results' => [{staging_id, customer_name, decision, agent, reason, request_id}]].
 */
function la_run(PDO $db, array $opt = []): array {
    la_schema($db);
    $dry = !empty($opt['dry_run']);
    $mode = la_live() ? 'live' : 'shadow';
    $out = ['ok' => true, 'msg' => '', 'run_id' => null, 'mode' => $mode, 'synced' => 0, 'sync_error' => null, 'results' => []];

    if (!$dry) {
        if ((int)$db->query("SELECT GET_LOCK('lead_autoassign', 0)")->fetchColumn() !== 1) {
            return ['ok' => false, 'msg' => 'Another run is in progress'] + $out;
        }
        if (empty($opt['force'])) {
            $last = $db->query("SELECT MAX(started_at) FROM lead_autoassign_run WHERE error IS NULL")->fetchColumn();
            if ($last && strtotime($last) > time() - LA_MIN_GAP_SEC) {
                $db->query("SELECT RELEASE_LOCK('lead_autoassign')");
                return ['ok' => true, 'msg' => 'Skipped: last run at ' . $last] + $out;
            }
        }
        $db->prepare("INSERT INTO lead_autoassign_run (started_at, mode, trigger_by) VALUES (?, ?, ?)")
           ->execute([date('Y-m-d H:i:s'), $mode, (string)($opt['trigger'] ?? 'cron')]);
        $out['run_id'] = (int)$db->lastInsertId();
    }

    try {
        if (!$dry && ($opt['sync'] ?? true)) {
            if (la_hs_lib()) {
                try {
                    $s = hs_sync_incremental($db);
                    $out['synced'] = $s['staged'];
                } catch (Throwable $e) {
                    $out['sync_error'] = mb_substr($e->getMessage(), 0, 480);
                }
            } else {
                $out['sync_error'] = 'HUBSPOT_TOKEN not defined';
            }
        }

        $sellers = la_sellers($db);
        $ctx = ['sellers' => $sellers, 'loads' => la_loads($db, array_column($sellers, 'agent_id')), 'extra' => []];
        // Never evaluated, or (live) proposed in shadow mode and still waiting. A shadow "hold" stays held: a person looks at it.
        $again = $mode === 'live' ? "OR (la.mode = 'shadow' AND la.decision = 'assign' AND la.outcome IS NULL)" : '';
        $rows = $db->query("SELECT s.*, " . LA_KEY_SQL . " AS la_key
                            FROM lead_staging s LEFT JOIN lead_autoassign la ON la.lead_key = " . LA_KEY_SQL . "
                            WHERE la.id IS NULL $again ORDER BY s.created_at, s.id LIMIT " . LA_BATCH)->fetchAll(PDO::FETCH_ASSOC);
        $ins = $db->prepare("INSERT INTO lead_autoassign (staging_id, lead_key, customer_name, email, source, run_id, evaluated_at, mode,
                                 decision, agent_id, language, direct_tag, reason, flags, request_id, outcome, outcome_agent_id, outcome_request_id, outcome_at)
                             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                             ON DUPLICATE KEY UPDATE staging_id = VALUES(staging_id), customer_name = VALUES(customer_name),
                                 email = VALUES(email), source = VALUES(source), run_id = VALUES(run_id), evaluated_at = VALUES(evaluated_at),
                                 mode = VALUES(mode), decision = VALUES(decision), agent_id = VALUES(agent_id), language = VALUES(language),
                                 direct_tag = VALUES(direct_tag), reason = VALUES(reason), flags = VALUES(flags), request_id = VALUES(request_id),
                                 outcome = VALUES(outcome), outcome_agent_id = VALUES(outcome_agent_id),
                                 outcome_request_id = VALUES(outcome_request_id), outcome_at = VALUES(outcome_at), alerted_at = NULL");
        $assigned = 0; $held = 0;
        foreach ($rows as $lead) {
            $raw = json_decode((string)($lead['raw_data'] ?? ''), true);
            $ev = la_evaluate($db, $lead, $ctx, is_array($raw) ? (string)($raw['_language'] ?? '') : '');
            $rid = null; $outcome = null;
            if ($ev['decision'] === 'assign') {
                $ctx['extra'][$ev['agent_id']] = ($ctx['extra'][$ev['agent_id']] ?? 0) + 1;
                if ($mode === 'live' && !$dry) {
                    // Deletes the lead from Incoming before the row below is written: if that write fails, no second request.
                    $c = la_create($db, $lead, $ev);
                    if ($c['ok']) {
                        $rid = $c['request_id']; $outcome = 'auto';
                    } else {
                        $ev['decision'] = 'hold';
                        $ev['flags']['create_failed'] = $c['error'];
                        $ev['reason'] = LA_FLAGS['create_failed'] . ': ' . $c['error'] . ' · was: ' . $ev['reason'];
                        $ctx['extra'][$ev['agent_id']]--;
                    }
                }
            }
            $ev['decision'] === 'assign' ? $assigned++ : $held++;
            $out['results'][] = ['staging_id' => (int)$lead['id'], 'customer_name' => $lead['customer_name'], 'email' => $lead['email'],
                                 'source' => $lead['source'], 'decision' => $ev['decision'], 'agent_id' => $ev['agent_id'],
                                 'agent' => $ev['agent_name'], 'language' => $ev['language'], 'direct_tag' => $ev['direct_tag'] ?: null,
                                 'flags' => array_keys($ev['flags']), 'reason' => $ev['reason'], 'request_id' => $rid];
            if ($dry) continue;
            $now = date('Y-m-d H:i:s');
            $ins->execute([(int)$lead['id'], $lead['la_key'], mb_substr((string)$lead['customer_name'], 0, 200),
                           $lead['email'] ? mb_substr((string)$lead['email'], 0, 200) : null, $lead['source'], $out['run_id'], $now, $mode,
                           $ev['decision'], $ev['agent_id'], $ev['language'] ?: null, $ev['direct_tag'] ?: null, $ev['reason'],
                           $ev['flags'] ? json_encode($ev['flags'], JSON_UNESCAPED_UNICODE) : null, $rid,
                           $outcome, $outcome ? $ev['agent_id'] : null, $rid, $outcome ? $now : null]);
        }

        if (!$dry) {
            $mailed = ($opt['mail'] ?? true) ? la_alert($db, $out) : 0;
            $db->prepare("UPDATE lead_autoassign_run SET finished_at = ?, synced = ?, sync_error = ?, evaluated = ?, assigned = ?, held = ?, mailed = ?
                          WHERE id = ?")
               ->execute([date('Y-m-d H:i:s'), $out['synced'], $out['sync_error'], count($rows), $assigned, $held, $mailed, $out['run_id']]);
        }
        $out['msg'] = count($rows) . ' evaluated, ' . $assigned . ($mode === 'live' ? ' assigned' : ' would be assigned') . ', ' . $held . ' held'
                    . ($out['sync_error'] ? ' — HubSpot sync failed: ' . $out['sync_error'] : '');
    } catch (Throwable $e) {
        if ($out['run_id']) {
            $db->prepare("UPDATE lead_autoassign_run SET finished_at = ?, error = ? WHERE id = ?")
               ->execute([date('Y-m-d H:i:s'), mb_substr($e->getMessage(), 0, 480), $out['run_id']]);
        }
        $out['ok'] = false;
        $out['msg'] = 'Run failed: ' . $e->getMessage();
    }
    if (!$dry) $db->query("SELECT RELEASE_LOCK('lead_autoassign')");
    return $out;
}

/** Where the alerts go: LEAD_AUTOASSIGN_ALERT_TO (comma-separated), else the memo owner (Roberto). */
function la_alert_to(PDO $db): array {
    if (defined('LEAD_AUTOASSIGN_ALERT_TO') && trim((string)LEAD_AUTOASSIGN_ALERT_TO) !== '') {
        return array_values(array_filter(array_map('trim', preg_split('/[,;]+/', (string)LEAD_AUTOASSIGN_ALERT_TO))));
    }
    if (is_file(__DIR__ . '/../../memo/memo_lib.php')) {
        require_once __DIR__ . '/../../memo/memo_lib.php';
        $u = memo_owner($db);
        if ($u && filter_var($u['email'], FILTER_VALIDATE_EMAIL)) return [$u['email']];
    }
    return ['savannah.explorers@gmail.com'];
}

/**
 * Leads waiting in Incoming for more than LA_STUCK_HOURS that the job neither assigned nor held (held ones were mailed),
 * not mailed yet. Live only: in shadow mode every lead waits for a person. created_at = NOW() of an EAT session, as date().
 */
function la_stuck(PDO $db): array {
    if (!la_live()) return [];
    $st = $db->prepare("SELECT s.id, s.customer_name, s.email, s.source, s.created_at
                        FROM lead_staging s LEFT JOIN lead_autoassign la ON la.lead_key = " . LA_KEY_SQL . " AND la.decision = 'hold'
                        WHERE la.id IS NULL AND s.stuck_alerted_at IS NULL AND s.created_at < ? ORDER BY s.created_at, s.id");
    $st->execute([date('Y-m-d H:i:s', time() - LA_STUCK_HOURS * 3600)]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * One mail per run when there is something new: held leads (to look at), the shadow proposals / live assignments
 * not mailed yet, and the leads left behind (la_stuck()); a HubSpot sync error only when the run before synced fine.
 * → 1 if a mail was sent.
 */
function la_alert(PDO $db, array $run): int {
    $rows = $db->query("SELECT la.*, a.name AS agent_name FROM lead_autoassign la LEFT JOIN agents a ON a.id = la.agent_id
                        WHERE la.alerted_at IS NULL ORDER BY la.decision DESC, la.id")->fetchAll(PDO::FETCH_ASSOC);
    $syncErr = '';
    if (!empty($run['sync_error'])) {
        $st = $db->prepare("SELECT sync_error FROM lead_autoassign_run WHERE id < ? AND error IS NULL ORDER BY id DESC LIMIT 1");
        $st->execute([(int)$run['run_id']]);
        $prev = $st->fetch(PDO::FETCH_ASSOC);
        if (!$prev || $prev['sync_error'] === null) $syncErr = (string)$run['sync_error'];
    }
    $stuck = la_stuck($db);
    if (!$rows && !$stuck && $syncErr === '') return 0;

    $hold = []; $assign = [];
    foreach ($rows as $r) { if ($r['decision'] === 'hold') $hold[] = $r; else $assign[] = $r; }
    $live = la_live();
    $lines = [];
    if ($syncErr !== '') $lines[] = "ATTENZIONE: la sincronizzazione con HubSpot non è riuscita: $syncErr\n";
    if ($hold) {
        $lines[] = 'DA GUARDARE — non assegnate, restano in Incoming (' . count($hold) . '):';
        foreach ($hold as $r) {
            $lines[] = '- ' . $r['customer_name'] . ($r['email'] ? ' <' . $r['email'] . '>' : '') . ' · ' . $r['source'];
            $lines[] = '  ' . $r['reason'];
        }
        $lines[] = '';
    }
    if ($assign) {
        $lines[] = ($live ? 'ASSEGNATE' : 'IN OMBRA — avrei assegnato (nulla è stato creato)') . ' (' . count($assign) . '):';
        foreach ($assign as $r) {
            $lines[] = '- ' . $r['customer_name'] . ' → ' . ($r['agent_name'] ?: '?') . ($r['request_id'] ? ' (richiesta #' . $r['request_id'] . ')' : '')
                     . ($r['direct_tag'] ? ' [' . $r['direct_tag'] . ']' : '');
            $lines[] = '  ' . $r['reason'];
        }
        $lines[] = '';
    }
    if ($stuck) {
        $lines[] = 'FERME IN INCOMING — non valutate dal job (' . count($stuck) . '), da assegnare a mano:';
        foreach ($stuck as $r) {
            $lines[] = '- ' . $r['customer_name'] . ($r['email'] ? ' <' . $r['email'] . '>' : '') . ' · ' . $r['source'] . ' · arrivata il '
                     . date('d/m/Y H:i', strtotime($r['created_at']));
        }
        $lines[] = '  ' . LA_PAGE_URL;
        $lines[] = '';
    }
    $lines[] = 'Incoming e carico dei venditori: ' . LA_PAGE_URL;
    if (!$live) $lines[] = 'Modalità ombra: il job non crea richieste finché LEAD_AUTOASSIGN_LIVE non è attivo.';
    $bits = [];
    if ($hold)   $bits[] = count($hold) . ' da guardare';
    if ($stuck)  $bits[] = count($stuck) . ' ferme';
    if ($assign) $bits[] = count($assign) . ($live ? ' assegnate' : ' proposte');
    $subject = 'Incoming' . ($live ? '' : ' (ombra)') . ': ' . ($bits ? implode(', ', $bits) : 'sincronizzazione HubSpot fallita');
    $res = bs_send_mail(la_alert_to($db), [], $subject, implode("\n", $lines), 0);
    if (empty($res['success'])) return 0;
    if ($rows) {
        $ids = implode(',', array_map('intval', array_column($rows, 'id')));
        $db->prepare("UPDATE lead_autoassign SET alerted_at = ? WHERE id IN ($ids)")->execute([date('Y-m-d H:i:s')]);
    }
    if ($stuck) {
        $ids = implode(',', array_map('intval', array_column($stuck, 'id')));
        $db->prepare("UPDATE lead_staging SET stuck_alerted_at = ? WHERE id IN ($ids)")->execute([date('Y-m-d H:i:s')]);
    }
    return 1;
}

// ── Outcome of a person's action (shadow accuracy) ───────────────────────────

/**
 * Incoming approve / merge / dismiss: what the person did with a lead the job had evaluated. Never throws.
 * Call it before the lead_staging row is deleted: the key is read from there.
 */
function la_record_outcome(PDO $db, int $stagingId, string $action, ?int $agentId = null, ?int $requestId = null): void {
    try {
        la_schema($db);
        $st = $db->prepare("SELECT " . LA_KEY_SQL . " FROM lead_staging s WHERE s.id = ?");
        $st->execute([$stagingId]);
        $key = $st->fetchColumn();
        if ($key === false) { error_log("la_record_outcome: lead $stagingId is no longer in Incoming"); return; }
        $db->prepare("UPDATE lead_autoassign SET outcome = ?, outcome_agent_id = ?, outcome_request_id = ?, outcome_at = ?
                      WHERE lead_key = ? AND outcome IS NULL")
           ->execute([$action, $agentId ?: null, $requestId ?: null, date('Y-m-d H:i:s'), $key]);
    } catch (Throwable $e) {
        error_log('la_record_outcome: ' . $e->getMessage());
    }
}

// ── Status (page, Agent API) ─────────────────────────────────────────────────

/**
 * Read-only check of the language / Italian-client rules on past direct requests (Agent API incoming_italian_backtest).
 * requests have no HubSpot raw_data, so the IP country and the form fields don't count here (email, phone, name, text do).
 * → ['months', 'total', 'by_agent' => [agent => {it, en, en_it_origin, other, unknown}], 'rows' => [{id, agent, status,
 *    date_received, customer_name, email_domain, lang, lang_why, it_score, it_why}]] (rows: English ones only unless $all).
 */
function la_backtest(PDO $db, int $months = 12, bool $all = false): array {
    $st = $db->prepare("SELECT r.id, r.customer_name, r.email, r.whatsapp, r.initial_request, r.source, r.status, r.date_received,
                               a.name AS agent_name
                        FROM requests r LEFT JOIN agents a ON a.id = r.agent_id
                        WHERE (r.channel = 'direct' OR r.practice_code LIKE '%-Drct)%')
                          AND r.date_received >= DATE_SUB(CURDATE(), INTERVAL ? MONTH)
                        ORDER BY r.id DESC");
    $st->execute([$months]);
    $by = []; $rows = []; $total = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $total++;
        $lead = ['customer_name' => $r['customer_name'], 'email' => $r['email'], 'phone' => $r['whatsapp'],
                 'initial_request' => $r['initial_request'], 'source' => $r['source'], 'raw_data' => ''];
        $lg  = la_detect_language($lead);
        $ito = la_italian_origin($lead);
        $ag  = $r['agent_name'] ?: '(nessuno)';
        $by[$ag] = $by[$ag] ?? ['it' => 0, 'en' => 0, 'en_it_origin' => 0, 'other' => 0, 'unknown' => 0];
        $g = $lg['group'];
        if ($g === 'en' && $ito['it']) $by[$ag]['en_it_origin']++;
        elseif ($g === '') $by[$ag]['unknown']++;
        else $by[$ag][$g]++;
        if ($all || $g === 'en') {
            $email = (string)$r['email'];
            $rows[] = ['id' => (int)$r['id'], 'agent' => $ag, 'status' => $r['status'], 'date_received' => $r['date_received'],
                       'customer_name' => $r['customer_name'],
                       'email_domain' => ($p = strrpos($email, '@')) !== false ? strtolower(substr($email, $p + 1)) : '',
                       'lang' => $lg['lang'], 'lang_why' => $lg['why'], 'it_score' => $ito['score'], 'it_why' => $ito['why']];
        }
    }
    ksort($by);
    return ['months' => $months, 'total' => $total, 'by_agent' => $by, 'rows' => $rows];
}

/**
 * → ['mode', 'pools', 'sellers' => [{name, agent_id, agent_name, active, langs, leave_today, leave_until, error, share_pct,
 *    next_share_pct, next_share_from, max_7d, pause_from, pause_to, paused_today, capped, today, d7, d30, agency_d7, open, open_direct}], 'next' => {it, en, other, kili, kenya_it: {agent, reason}|null}, 'runs' => [last 8],
 *    'proposals' => [staging_id => {decision, agent_id, agent, language, direct_tag, reason, flags, evaluated_at}],
 *    'accuracy' => {days, compared, same, held_then_approved, assigned_then_dismissed}].
 */
function la_status(PDO $db, int $days = 30): array {
    la_schema($db);
    $sellers = la_sellers($db);
    $loads = la_loads($db, array_column($sellers, 'agent_id'));
    $list = [];
    foreach ($sellers as $s) {
        $l = $s['agent_id'] ? ($loads[$s['agent_id']] ?? []) : [];
        $list[] = $s + ['today' => $l['today'] ?? 0, 'd7' => $l['d7'] ?? 0, 'd30' => $l['d30'] ?? 0,
                        'capped' => $s['agent_id'] && la_capped($s, $loads, []), 'agency_d7' => $l['agency_d7'] ?? 0, 'open' => $l['open'] ?? 0, 'open_direct' => $l['open_direct'] ?? 0];
    }
    $next = [];
    foreach (['it', 'en', 'other', 'kili', 'kenya_it'] as $g) {
        $c = la_choose($g, $sellers, $loads, []);
        $next[$g] = $c['seller'] ? ['agent' => $c['seller']['agent_name'], 'reason' => $c['reason']] : null;
    }
    $runs = $db->query("SELECT * FROM lead_autoassign_run ORDER BY id DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);
    $props = [];
    foreach ($db->query("SELECT la.*, a.name AS agent_name, s.id AS current_staging_id FROM lead_autoassign la
                         JOIN lead_staging s ON la.lead_key = " . LA_KEY_SQL . "
                         LEFT JOIN agents a ON a.id = la.agent_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $props[(int)$r['current_staging_id']] = ['decision' => $r['decision'], 'agent_id' => $r['agent_id'] ? (int)$r['agent_id'] : null,
            'agent' => $r['agent_name'], 'language' => $r['language'], 'direct_tag' => $r['direct_tag'], 'reason' => $r['reason'],
            'flags' => array_keys(json_decode((string)$r['flags'], true) ?: []), 'evaluated_at' => $r['evaluated_at'], 'mode' => $r['mode']];
    }
    $st = $db->prepare("SELECT
            SUM(decision = 'assign' AND outcome = 'approved') AS compared,
            SUM(decision = 'assign' AND outcome = 'approved' AND outcome_agent_id = agent_id) AS same,
            SUM(decision = 'hold' AND outcome = 'approved') AS held_then_approved,
            SUM(decision = 'hold' AND outcome IN ('dismissed', 'merged')) AS held_then_removed,
            SUM(decision = 'assign' AND outcome IN ('dismissed', 'merged')) AS assigned_then_removed
        FROM lead_autoassign WHERE mode = 'shadow' AND evaluated_at >= ?");
    $st->execute([date('Y-m-d H:i:s', strtotime("-$days days"))]);
    $acc = array_map('intval', $st->fetch(PDO::FETCH_ASSOC) ?: []);
    return ['mode' => la_live() ? 'live' : 'shadow', 'pools' => la_pools(), 'sellers' => $list, 'next' => $next, 'runs' => $runs,
            'proposals' => $props, 'accuracy' => ['days' => $days] + $acc];
}

// ── Lead from a mail (Cowork reads info@) ────────────────────────────────────

/**
 * A direct-client lead read from a mail → lead_staging (source Email), evaluated by the next hourly run.
 * $in: customer_name, email, phone, destination, period, pax, text (the client's request, required), message_id
 * (the mail's Message-ID: the same mail is never added twice), mail_date (YYYY-MM-DD), language (it / en / …, optional),
 * subject, note. Dry run unless $confirm. → ['ok', 'error', 'staging_id', 'lead_key', 'dup_flag', 'dup_refs', 'lead' (dry run)].
 */
function la_incoming_add(PDO $db, array $in, bool $confirm): array {
    $v = [];
    foreach (['customer_name', 'email', 'phone', 'destination', 'period', 'text', 'message_id', 'mail_date', 'language', 'subject', 'note'] as $k) {
        $v[$k] = trim((string)($in[$k] ?? ''));
    }
    $pax = (int)($in['pax'] ?? 0);
    if ($v['customer_name'] === '') return ['ok' => false, 'error' => 'customer_name is required'];
    if ($e = bs_customer_name_error($v['customer_name'])) return ['ok' => false, 'error' => $e];
    if ($v['email'] === '' && $v['phone'] === '') return ['ok' => false, 'error' => 'email or phone is required'];
    if ($v['email'] !== '' && !filter_var($v['email'], FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'email is not valid'];
    if ($v['text'] === '') return ['ok' => false, 'error' => 'text (the client\'s request) is required'];
    if ($v['mail_date'] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v['mail_date'])) return ['ok' => false, 'error' => 'mail_date must be YYYY-MM-DD'];
    if ($v['language'] !== '' && !preg_match('/^[a-z]{2}$/i', $v['language'])) return ['ok' => false, 'error' => 'language must be a 2-letter code (it, en, fr …)'];
    if ($pax < 0 || $pax > 99) return ['ok' => false, 'error' => 'pax must be 1–99'];

    $key = 'm_' . substr(sha1($v['message_id'] !== '' ? $v['message_id'] : strtolower($v['email'] . '|' . $v['phone'] . '|' . $v['text'])), 0, 28);
    $st = $db->prepare("SELECT id FROM lead_staging WHERE hubspot_id = ?");
    $st->execute([$key]);
    if ($id = $st->fetchColumn()) return ['ok' => false, 'error' => 'This mail is already in Incoming (#' . $id . ')', 'staging_id' => (int)$id, 'lead_key' => $key];
    try {
        $st = $db->prepare("SELECT action FROM lead_processed WHERE hubspot_id = ?");
        $st->execute([$key]);
        if ($a = $st->fetchColumn()) return ['ok' => false, 'error' => 'This mail was already handled in Incoming (' . $a . ')', 'lead_key' => $key];
    } catch (Throwable $e) { /* table created by the first approve */ }

    $dest = $v['destination'];
    if (la_hs_lib() && ($dest === '' || !in_array($dest, ['Safari', 'Kilimanjaro', 'Safari+Beach', 'Meru Trekking', 'Trekking+Safari', 'Tailor-made', 'Other'], true))) {
        $dest = hs_map_destination($dest . ' ' . $v['text']);
    }
    $lines = ['--- Mail (info@) ---'];
    if ($v['subject'] !== '') $lines[] = 'Subject: ' . $v['subject'];
    $lines[] = '';
    $lines[] = $v['text'];
    $lead = [
        'hubspot_id' => $key, 'date_received' => $v['mail_date'] ?: date('Y-m-d'), 'customer_name' => $v['customer_name'],
        'email' => $v['email'] ?: null, 'phone' => $v['phone'] ?: null, 'source' => 'Email', 'destination' => $dest ?: null,
        'period' => $v['period'] ?: null, 'pax' => $pax ?: null, 'initial_request' => implode("\n", $lines),
        'notes' => 'From a mail on info@' . ($v['message_id'] !== '' ? ' | Message-ID: ' . mb_substr($v['message_id'], 0, 200) : '') . ($v['note'] !== '' ? ' | ' . $v['note'] : ''),
        'raw_data' => json_encode(['_mail' => ['message_id' => $v['message_id'], 'subject' => $v['subject']], '_language' => strtolower($v['language'])], JSON_UNESCAPED_UNICODE),
    ];
    $dup = ['flag' => 'clean', 'refs' => []];
    if (function_exists('hs_check_duplicates')) $dup = hs_check_duplicates($db, $v['customer_name'], $v['email'], $v['phone'], $key);
    $lead['dup_flag'] = $dup['flag'] === 'definite' || $dup['flag'] === 'possible' ? $dup['flag'] : 'clean';
    $lead['dup_refs'] = $dup['refs'] ? json_encode($dup['refs']) : null;
    if (!$confirm) return ['ok' => true, 'dry_run' => true, 'lead_key' => $key, 'dup_flag' => $lead['dup_flag'], 'dup_refs' => $dup['refs'], 'lead' => $lead];

    if (function_exists('hs_ensure_table')) hs_ensure_table($db);
    $cols = array_keys($lead);
    $db->prepare("INSERT INTO lead_staging (" . implode(', ', $cols) . ") VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")")
       ->execute(array_values($lead));
    return ['ok' => true, 'staging_id' => (int)$db->lastInsertId(), 'lead_key' => $key, 'dup_flag' => $lead['dup_flag'], 'dup_refs' => $dup['refs']];
}

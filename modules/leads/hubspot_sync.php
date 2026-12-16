<?php
// hubspot_sync.php — polls HubSpot contacts + tickets, inserts into lead_staging.
//
// Can run as CLI script OR be included as a library:
//   define('HS_INCLUDED', true);
//   require_once __DIR__ . '/hubspot_sync.php';
//   // then call hs_fetch_all($since), hs_insert_lead($db, $lead), etc.
//
// CLI commands (Pass 1: search by createdate, Pass 2: search by recent_conversion_date, Pass 3: CRM list fallback for index lag):
//   php hubspot_sync.php               normal run
//   php hubspot_sync.php --dry-run     shows what would be staged, inserts nothing
//   php hubspot_sync.php --reset       look back 24h ignoring saved timestamp
//   php hubspot_sync.php --since=7     look back N days
//   php hubspot_sync.php --debug       dump raw contacts + tickets, inserts nothing
//   php hubspot_sync.php --email=a@b.c  stage one contact by email
//   php hubspot_sync.php --contact=ID   stage one contact by HubSpot numeric ID

// ── Credentials (safe to define here — skipped if already defined by config.php) ──
if (!defined('DB_HOST'))       define('DB_HOST',       'localhost');
if (!defined('DB_NAME'))       define('DB_NAME',       'savannp5_savannah_leads');
if (!defined('DB_USER'))       define('DB_USER',       'savannp5_rdesibi');
if (!defined('DB_PASS'))       define('DB_PASS',       'Savannah2026');
require_once __DIR__ . '/../../includes/timezone.php';   // Tanzania time (date(), hs_db() session)

// ── HubSpot token ────────────────────────────────────────────────────────────
// When running as web request, config.php is loaded first by the caller.
// When running as CLI (cron), load config.php directly from this file.
if (!defined('HUBSPOT_TOKEN')) {
    $cfgFile = __DIR__ . '/config.php';
    if (file_exists($cfgFile)) require_once $cfgFile;
}
if (!defined('HUBSPOT_TOKEN')) {
    fwrite(STDERR, "ERROR: HUBSPOT_TOKEN not defined. Check config.php.\n");
    exit(1);
}

// ── Lag floor: HubSpot's /search endpoint indexes asynchronously and a freshly
//    created contact can be invisible there for up to ~1h. The incremental cron
//    window advances forward, so without a floor a contact indexed *after* the
//    window has passed its createdate would be skipped forever. We therefore make
//    every incremental run look back at least this many seconds. Re-encountered
//    leads are cheap (skipped via hubspot_id + lead_processed), so a wide floor is safe.
if (!defined('HS_LAG_FLOOR_SEC')) define('HS_LAG_FLOOR_SEC', 3 * 3600); // 3 hours

// ─────────────────────────────────────────────────────────────────────────────
// ── Shared library functions (available when included as HS_INCLUDED)  ──────
// ─────────────────────────────────────────────────────────────────────────────

/** Returns a static PDO connection using the DB_* constants. */
function hs_db(): PDO {
    static $db;
    if ($db) return $db;
    $db = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    hub_db_timezone($db);
    return $db;
}

/** Performs a HubSpot API call. POST when $body is provided, GET otherwise. */
function hs_curl(string $url, ?array $body = null): array {
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . HUBSPOT_TOKEN,
        ],
    ];
    if ($body !== null) {
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($body);
    }
    curl_setopt_array($ch, $opts);
    $resp     = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($httpCode !== 200) {
        throw new RuntimeException("HubSpot API HTTP $httpCode: $resp");
    }
    return json_decode($resp, true) ?? [];
}

function hs_map_destination(string $raw): string {
    $r = strtolower($raw);
    if (str_contains($r, 'kilimanjaro'))                                   return 'Kilimanjaro';
    if (str_contains($r, 'meru'))                                          return 'Meru Trekking';
    if (str_contains($r, 'beach')    || str_contains($r, 'mare')
     || str_contains($r, 'spiaggia') || str_contains($r, 'zanzibar')
     || str_contains($r, 'seychell') || str_contains($r, 'pemba'))         return 'Safari+Beach';
    if (str_contains($r, 'trekking') || str_contains($r, 'trek'))
        return str_contains($r, 'safari') ? 'Trekking+Safari' : 'Kilimanjaro';
    if (str_contains($r, 'safari')   || str_contains($r, 'tanzania')
     || str_contains($r, 'namibia')  || str_contains($r, 'uganda')
     || str_contains($r, 'rwanda')   || str_contains($r, 'kenya'))         return 'Safari';
    if (str_contains($r, 'tailor')   || str_contains($r, 'personaliz'))   return 'Tailor-made';
    return 'Other';
}

/**
 * Classify the request type from all available lead text — not just the
 * Destinations field. Activities ("safari+mare") and the accommodation notes
 * often carry the beach/trekking intent that Destinations ("Tanzania") lacks.
 */
function hs_classify_type(string $destRaw, string $activities = '', string $accomLevel = '', string $formName = ''): string {
    $t = trim($destRaw . ' ' . $activities . ' ' . $accomLevel . ' ' . $formName);
    return $t !== '' ? hs_map_destination($t) : '';
}

/** Converts a HubSpot date value to milliseconds.
 *  Handles both ms-as-string ("1745867520000") and ISO-8601 ("2026-04-28T19:22:00.000Z"). */
function hs_parse_ms(mixed $val): int {
    if (!$val) return 0;
    $s = (string)$val;
    // Purely numeric → already milliseconds
    if (ctype_digit($s)) return (int)$s;
    // ISO string → strtotime → seconds → ms
    $ts = strtotime($s);
    return $ts ? $ts * 1000 : 0;
}


function hs_normalize(string $s): string {
    return mb_strtolower(trim(preg_replace('/\s+/', ' ', $s)));
}

function hs_jaro_winkler(string $s1, string $s2): float {
    $s1 = hs_normalize($s1); $s2 = hs_normalize($s2);
    $l1 = strlen($s1); $l2 = strlen($s2);
    if ($l1 === 0 && $l2 === 0) return 1.0;
    if ($l1 === 0 || $l2 === 0) return 0.0;
    $matchDist = max((int)floor(max($l1,$l2)/2)-1, 0);
    $s1m = array_fill(0,$l1,false); $s2m = array_fill(0,$l2,false);
    $matches = 0; $transpositions = 0;
    for ($i=0;$i<$l1;$i++) {
        $start=max(0,$i-$matchDist); $end=min($i+$matchDist+1,$l2);
        for ($j=$start;$j<$end;$j++) {
            if ($s2m[$j]||$s1[$i]!==$s2[$j]) continue;
            $s1m[$i]=$s2m[$j]=true; $matches++; break;
        }
    }
    if ($matches===0) return 0.0;
    $k=0;
    for ($i=0;$i<$l1;$i++) {
        if (!$s1m[$i]) continue;
        while (!$s2m[$k]) $k++;
        if ($s1[$i]!==$s2[$k]) $transpositions++;
        $k++;
    }
    $jaro=($matches/$l1+$matches/$l2+($matches-$transpositions/2)/$matches)/3;
    $prefix=0;
    for ($i=0;$i<min(4,$l1,$l2);$i++) { if ($s1[$i]===$s2[$i]) $prefix++; else break; }
    return $jaro + $prefix * 0.1 * (1 - $jaro);
}

/**
 * Checks for duplicates against requests and lead_staging tables.
 * @return array{flag: string, refs: array}
 */
function hs_check_duplicates(PDO $db, string $name, string $email, string $phone, ?string $hsId): array {
    $flag = 'clean'; $refs = [];

    if ($email) {
        $r = $db->prepare("SELECT id, customer_name, created_at FROM requests WHERE email = ? LIMIT 3");
        $r->execute([$email]);
        foreach ($r->fetchAll() as $row) {
            $refs[] = ['table'=>'requests','id'=>$row['id'],'name'=>$row['customer_name'],
                       'match'=>'email','level'=>'definite','created_at'=>$row['created_at']];
            $flag = 'definite';
        }
        if ($flag !== 'definite') {
            $r = $db->prepare("SELECT id, customer_name FROM requests
                                WHERE email IS NULL
                                  AND (notes LIKE ? OR initial_request LIKE ?)
                                  AND created_at >= NOW() - INTERVAL 90 DAY LIMIT 3");
            $r->execute(["%$email%", "%$email%"]);
            foreach ($r->fetchAll() as $row) {
                $refs[] = ['table'=>'requests','id'=>$row['id'],'name'=>$row['customer_name'],
                           'match'=>'email','level'=>'definite'];
                $flag = 'definite';
            }
        }
        $r = $db->prepare("SELECT id, customer_name FROM lead_staging
                            WHERE email = ? AND (hubspot_id IS NULL OR hubspot_id != ?) LIMIT 3");
        $r->execute([$email, $hsId ?? '']);
        foreach ($r->fetchAll() as $row) {
            $refs[] = ['table'=>'staging','id'=>$row['id'],'name'=>$row['customer_name'],
                       'match'=>'email','level'=>'definite'];
            $flag = 'definite';
        }
    }

    if ($phone && strlen($phone) >= 7) {
        $phoneTail = substr(preg_replace('/\D/','',$phone), -7);
        $r = $db->prepare("SELECT id, customer_name FROM requests
                            WHERE notes LIKE ? AND created_at >= NOW() - INTERVAL 90 DAY LIMIT 3");
        $r->execute(["%$phoneTail%"]);
        foreach ($r->fetchAll() as $row) {
            if (!in_array($row['id'], array_column($refs,'id'))) {
                $refs[] = ['table'=>'requests','id'=>$row['id'],'name'=>$row['customer_name'],
                           'match'=>'phone','level'=>'definite'];
                $flag = 'definite';
            }
        }
    }

    $nameTokens = array_filter(explode(' ', hs_normalize($name)));
    if ($flag !== 'definite' && count($nameTokens) >= 2) {
        $all = $db->query("SELECT id, customer_name FROM requests
                            WHERE created_at >= NOW() - INTERVAL 90 DAY")->fetchAll();
        foreach ($all as $row) {
            if (count(array_filter(explode(' ', hs_normalize($row['customer_name'])))) < 2) continue;
            $jw = hs_jaro_winkler($name, $row['customer_name']);
            if ($jw >= 0.93) {
                $level = $jw >= 0.97 ? 'definite' : 'possible';
                $refs[] = ['table'=>'requests','id'=>$row['id'],'name'=>$row['customer_name'],
                           'match'=>'name','level'=>$level];
                if ($level === 'definite') $flag = 'definite';
                elseif ($flag === 'clean') $flag = 'possible';
            }
        }
        $allS = $db->prepare("SELECT id, customer_name FROM lead_staging WHERE hubspot_id != ? OR hubspot_id IS NULL");
        $allS->execute([$hsId ?? '']);
        foreach ($allS->fetchAll() as $row) {
            if (count(array_filter(explode(' ', hs_normalize($row['customer_name'])))) < 2) continue;
            $jw = hs_jaro_winkler($name, $row['customer_name']);
            if ($jw >= 0.93) {
                $level = $jw >= 0.97 ? 'definite' : 'possible';
                $refs[] = ['table'=>'staging','id'=>$row['id'],'name'=>$row['customer_name'],
                           'match'=>'name','level'=>$level];
                if ($flag === 'clean') $flag = 'possible';
            }
        }
    }

    return ['flag' => $flag, 'refs' => array_slice($refs, 0, 5)];
}

/**
 * Fetches HubSpot contacts created since $since (ms timestamp).
 * Returns raw HubSpot results array.
 */
function hs_fetch_contacts(int $since): array {
    $props = [
        // Standard HubSpot
        'firstname', 'lastname', 'email', 'phone', 'mobilephone',
        'createdate', 'hs_analytics_source', 'hs_latest_source',
        // Form reconversion tracking
        'recent_conversion_event_name',  // Name of the last form submitted
        'recent_conversion_date',        // Timestamp of last form submission
        // iBot — English (primary)
        'contact_name',           // Full name from iBot
        'whatsapp_phone_number',  // WhatsApp number
        'ibotdestinations',       // Destinations
        'pax',                    // Number of people
        'ibotperiod',             // Travel period
        'activities',             // Activities
        'duration',               // Duration
        'accommodation_level',    // Accommodation level
        // iBot — Italian (fallback)
        'nome_cognome',
        'numero_whatsapp',
        'ibotdestinazioni',
        'ibotperiodo',
        'attivita',
        'durata',
        'livello_sistemazione',
        // Form / legacy
        'numero_di_persone', 'periodo', 'message', 'destinazioni', 'destinations',
        // Booking Form EN custom fields
        'name', 'surname', 'number_of_people', 'period', 'other_info_and_requests',
        // Country of the visitor's IP (HubSpot default properties): Italian client writing in English (lead_autoassign)
        'ip_country', 'ip_country_code',
    ];

    // ── Pass 1: brand-new contacts (createdate >= $since) ────────────────────
    $contacts = []; $after = null;
    do {
        $body = [
            'filterGroups' => [[
                'filters' => [[
                    'propertyName' => 'createdate',
                    'operator'     => 'GTE',
                    'value'        => (string)$since,
                ]],
            ]],
            'properties' => $props,
            'sorts'      => [['propertyName' => 'createdate', 'direction' => 'ASCENDING']],
            'limit'      => 100,
        ];
        if ($after) $body['after'] = $after;
        $data     = hs_curl('https://api.hubapi.com/crm/v3/objects/contacts/search', $body);
        $contacts = array_merge($contacts, $data['results'] ?? []);
        $after    = $data['paging']['next']['after'] ?? null;
    } while ($after);

    // ── Pass 2: reconversions — existing contacts who submitted a form since $since ──
    // (contacts whose createdate predates $since but recent_conversion_date >= $since)
    $newIds = array_flip(array_column($contacts, 'id'));
    $after  = null;
    do {
        $body2 = [
            'filterGroups' => [[
                'filters' => [[
                    'propertyName' => 'recent_conversion_date',
                    'operator'     => 'GTE',
                    'value'        => (string)$since,
                ]],
            ]],
            'properties' => $props,
            'sorts'      => [['propertyName' => 'recent_conversion_date', 'direction' => 'ASCENDING']],
            'limit'      => 100,
        ];
        if ($after) $body2['after'] = $after;
        $data = hs_curl('https://api.hubapi.com/crm/v3/objects/contacts/search', $body2);
        foreach ($data['results'] ?? [] as $c) {
            if (!isset($newIds[$c['id']])) {
                $c['_is_reconversion'] = true; // flag for hs_contact_to_lead()
                $contacts[] = $c;
                $newIds[$c['id']] = true;
            }
        }
        $after = $data['paging']['next']['after'] ?? null;
    } while ($after);

    // ── (Former Pass 3 removed) ──────────────────────────────────────────────
    // A CRM-list "live storage" fallback used to live here to catch contacts the
    // search index hadn't picked up yet. It relied on GET /objects/contacts with
    // &sort=-createdate — but that endpoint IGNORES sort and returns contacts
    // oldest-first, so the newest-first walk stopped on the very first (oldest)
    // contact and fetched nothing. With 15k+ contacts a full walk to reach the
    // newest ones is not viable (~155 calls/run). Search-index lag is instead
    // handled by HS_LAG_FLOOR_SEC in the cron entry point, which keeps the
    // incremental window wide enough that a late-indexed contact is re-checked
    // on a later run (safe against re-import via lead_processed).

    return $contacts;
}

/**
 * Fetches HubSpot tickets (iBot conversations) created since $since (ms).
 * For each ticket, resolves the associated contact and builds a normalised lead array.
 * Uses hubspot_id = 't_{ticketId}' to distinguish from contact-based entries.
 */
function hs_fetch_tickets(int $since): array {
    $ticketBody = [
        'filterGroups' => [[
            'filters' => [[
                'propertyName' => 'createdate',
                'operator'     => 'GTE',
                'value'        => (string)$since,
            ]],
        ]],
        'properties' => ['subject','content','createdate','hs_pipeline_stage'],
        'sorts'      => [['propertyName' => 'createdate', 'direction' => 'ASCENDING']],
        'limit'      => 100,
    ];
    $tickets = []; $after = null;
    do {
        if ($after) $ticketBody['after'] = $after;
        $data    = hs_curl('https://api.hubapi.com/crm/v3/objects/tickets/search', $ticketBody);
        $tickets = array_merge($tickets, $data['results'] ?? []);
        $after   = $data['paging']['next']['after'] ?? null;
    } while ($after);

    if (empty($tickets)) return [];

    $contactProps = implode(',', [
        'firstname','lastname','email','phone','mobilephone','createdate',
        'contact_name','whatsapp_phone_number',
        'ibotdestinations','pax','ibotperiod','activities','duration','accommodation_level',
        'nome_cognome','numero_whatsapp',
        'ibotdestinazioni','ibotperiodo','attivita','durata','livello_sistemazione',
        'numero_di_persone','periodo','message','destinazioni','destinations',
        'ip_country','ip_country_code',
    ]);
    $leads = [];

    foreach ($tickets as $ticket) {
        $ticketId = $ticket['id'];
        $tp       = $ticket['properties'];

        // Get contacts associated with this ticket
        try {
            $assoc = hs_curl("https://api.hubapi.com/crm/v3/objects/tickets/{$ticketId}/associations/contacts");
        } catch (RuntimeException $e) {
            continue;
        }
        $contactIds = array_column($assoc['results'] ?? [], 'id');
        if (empty($contactIds)) continue;

        // Fetch the first associated contact's properties
        $contactId = $contactIds[0];
        try {
            $cData = hs_curl("https://api.hubapi.com/crm/v3/objects/contacts/{$contactId}?properties={$contactProps}");
        } catch (RuntimeException $e) {
            continue;
        }
        $cp = $cData['properties'] ?? [];

        // Name — iBot contact_name first, then firstname+lastname
        $contactNameRaw = trim($cp['contact_name'] ?? $cp['nome_cognome'] ?? '');
        $first = trim($cp['firstname'] ?? '');
        $last  = trim($cp['lastname']  ?? '');
        $name  = $contactNameRaw ?: trim("$first $last");
        if (!$name) $name = trim($cp['email'] ?? '');
        if (!$name) continue;

        // Contact / iBot fields with EN→IT fallbacks
        $email      = trim($cp['email'] ?? '');
        $phone      = trim($cp['whatsapp_phone_number'] ?? $cp['numero_whatsapp'] ?? $cp['phone'] ?? $cp['mobilephone'] ?? '');
        $destRaw    = trim($cp['ibotdestinations']    ?? $cp['ibotdestinazioni']    ?? $cp['destinazioni'] ?? $cp['destinations'] ?? '');
        $rawPax     = trim($cp['pax']                 ?? $cp['numero_di_persone']   ?? '');
        $period     = trim($cp['ibotperiod']          ?? $cp['ibotperiodo']         ?? $cp['periodo']      ?? '');
        $activities = trim($cp['activities']          ?? $cp['attivita']            ?? '');
        $duration   = trim($cp['duration']            ?? $cp['durata']              ?? '');
        $accomLevel = trim($cp['accommodation_level'] ?? $cp['livello_sistemazione']?? '');
        $pax        = ($rawPax !== '' && (float)$rawPax > 0) ? (int)round((float)$rawPax) : null;
        $destNorm   = hs_classify_type($destRaw, $activities, $accomLevel);

        // Ticket conversation text
        $ticketContent = trim($tp['content'] ?? $tp['subject'] ?? '');

        // Build initial_request
        $lines = ['--- HubSpot iBot ---'];
        if ($name)        $lines[] = "Name: $name";
        if ($email)       $lines[] = "Email: $email";
        if ($phone)       $lines[] = "WhatsApp/Phone: $phone";
        if ($pax)         $lines[] = "Number of People: $pax";
        if ($period)      $lines[] = "Period: $period";
        if ($destRaw)     $lines[] = "Destinations: " . str_replace(';', ', ', $destRaw);
        if ($activities)  $lines[] = "Activities: $activities";
        if ($duration)    $lines[] = "Duration: $duration";
        if ($accomLevel)  $lines[] = "Accommodation Level: $accomLevel";
        if ($ticketContent) { $lines[] = ''; $lines[] = 'Conversation:'; $lines[] = $ticketContent; }
        $initialRequest = implode("\n", $lines);

        $leads[] = [
            'hubspot_id'      => 't_' . $ticketId,
            'contact_id'      => $contactId,
            'source'          => 'iBot',
            'customer_name'   => $name,
            'email'           => $email,
            'phone'           => $phone,
            'pax'             => $pax,
            'period'          => $period,
            'destination'     => $destNorm,
            'initial_request' => $initialRequest,
            'notes'           => "HubSpot Ticket: $ticketId | Contact: $contactId",
            'raw_data'        => array_merge($cp, ['_ticket' => $tp]),
            'date_created_ms' => hs_parse_ms($tp['createdate'] ?? 0),
        ];
    }
    return $leads;
}

/**
 * Converts a raw HubSpot contact object into a normalised lead array.
 * Returns null if no usable name found.
 */
function hs_contact_to_lead(array $contact): ?array {
    $p    = $contact['properties'];
    $hsId = $contact['id'];
    $isReconversion = !empty($contact['_is_reconversion']);

    // Name — iBot contact_name field first, then firstname+lastname,
    // then Booking Form EN custom fields (name / surname)
    $contactNameRaw = trim($p['contact_name'] ?? $p['nome_cognome'] ?? '');
    if ($contactNameRaw) {
        $name = $contactNameRaw;
    } else {
        $first = trim($p['firstname'] ?? $p['name']    ?? '');
        $last  = trim($p['lastname']  ?? $p['surname'] ?? '');
        $name  = trim("$first $last");
    }
    if (!$name) $name = trim($p['email'] ?? '');
    if (!$name) return null;

    // Contact fields — WhatsApp preferred over standard phone
    $email = trim($p['email'] ?? '');
    $phone = trim(
        $p['whatsapp_phone_number'] ?? $p['numero_whatsapp'] ??
        $p['phone']                 ?? $p['mobilephone']     ?? ''
    );

    // iBot-specific fields (EN then IT fallback), plus Booking Form EN custom fields
    $destRaw   = trim($p['ibotdestinations']    ?? $p['ibotdestinazioni']    ?? $p['destinazioni'] ?? $p['destinations'] ?? '');
    $rawPax    = trim($p['pax']                 ?? $p['numero_di_persone']   ?? $p['number_of_people'] ?? '');
    $period    = trim($p['ibotperiod']          ?? $p['ibotperiodo']         ?? $p['periodo']      ?? $p['period'] ?? '');
    $activities= trim($p['activities']          ?? $p['attivita']            ?? '');
    $duration  = trim($p['duration']            ?? $p['durata']              ?? '');
    $accomLevel= trim($p['accommodation_level'] ?? $p['livello_sistemazione']?? '');
    $message   = trim($p['message'] ?? $p['other_info_and_requests'] ?? '');

    $pax = ($rawPax !== '' && (float)$rawPax > 0) ? (int)round((float)$rawPax) : null;

    // ── Reconversion: existing contact submitted a new form ──────────────────
    if ($isReconversion) {
        $reconvMs      = hs_parse_ms($p['recent_conversion_date'] ?? 0);
        $formName      = trim($p['recent_conversion_event_name'] ?? 'Website Form');
        // Unique hubspot_id per reconversion event: f_{contactId}_{ms}
        $reconvHsId    = 'f_' . $hsId . '_' . $reconvMs;

        $lines = ['--- HubSpot Form (Reconversion) ---'];
        $lines[] = "Form: $formName";
        if ($name)    $lines[] = "Name: $name";
        if ($email)   $lines[] = "Email: $email";
        if ($phone)   $lines[] = "WhatsApp/Phone: $phone";
        if ($pax)     $lines[] = "Number of People: $pax";
        if ($period)  $lines[] = "Period: $period";
        if ($destRaw) $lines[] = "Destinations: " . str_replace(';', ', ', $destRaw);
        if ($message) { $lines[] = ''; $lines[] = 'Other Info/Requests:'; $lines[] = $message; }

        return [
            'hubspot_id'      => $reconvHsId,
            'contact_id'      => $hsId,
            'source'          => 'Form',
            'customer_name'   => $name,
            'email'           => $email,
            'phone'           => $phone,
            'pax'             => $pax,
            'period'          => $period,
            'destination'     => hs_classify_type($destRaw, $activities, $accomLevel, $formName),
            'initial_request' => implode("\n", $lines),
            'notes'           => "HubSpot Reconversion | Contact: $hsId | Form: $formName",
            'raw_data'        => $p,
            'date_created_ms' => $reconvMs ?: hs_parse_ms($p['createdate'] ?? 0),
        ];
    }

    // Source: a populated recent_conversion_event_name means a web form was submitted → Form.
    // Fall back to iBot heuristic only when that property is absent.
    $formName = trim($p['recent_conversion_event_name'] ?? '');
    $hasIbotFields = $destRaw || $period || $activities || $duration || $accomLevel || $contactNameRaw;
    if ($formName) {
        $source = 'Form';
    } else {
        $source = ($hasIbotFields || (!$message && !$pax)) ? 'iBot' : 'Form';
        // Override: if Form-specific fields present alongside no iBot fields → Form
        if (!$hasIbotFields && ($pax || $message)) $source = 'Form';
    }

    $destNorm = hs_classify_type($destRaw, $activities, $accomLevel, $formName);

    // Build initial_request
    $lines = ["--- HubSpot $source ---"];
    if ($formName)   $lines[] = "Form: $formName";
    if ($name)       $lines[] = "Name: $name";
    if ($email)      $lines[] = "Email: $email";
    if ($phone)      $lines[] = "WhatsApp/Phone: $phone";
    if ($pax)        $lines[] = "Number of People: $pax";
    if ($period)     $lines[] = "Period: $period";
    if ($destRaw)    $lines[] = "Destinations: " . str_replace(';', ', ', $destRaw);
    if ($activities) $lines[] = "Activities: $activities";
    if ($duration)   $lines[] = "Duration: $duration";
    if ($accomLevel) $lines[] = "Accommodation Level: $accomLevel";
    if ($message)  { $lines[] = ''; $lines[] = 'Other Info/Requests:'; $lines[] = $message; }

    return [
        'hubspot_id'      => $hsId,
        'contact_id'      => $hsId,
        'source'          => $source,
        'customer_name'   => $name,
        'email'           => $email,
        'phone'           => $phone,
        'pax'             => $pax,
        'period'          => $period,
        'destination'     => $destNorm,
        'initial_request' => implode("\n", $lines),
        'notes'           => "HubSpot ID: $hsId",
        'raw_data'        => $p,
        'date_created_ms' => hs_parse_ms($p['createdate'] ?? 0),
    ];
}

/**
 * Collected Forms (non-HubSpot forms on the website, form-type CAPTURED) only map
 * email/phone onto the contact: custom fields such as nome_e_cognome, numero di
 * persone, date_del_viaggio live in the submission alone. This reads them back:
 * contact profile (v1) → form-id of the submission at $convMs → form-integrations
 * submissions of that form → values. Needs the token scope `forms`; without it
 * returns ['error' => 'scope'] once and stops calling for the rest of the run.
 * @return array{values?: array<string,string>, error?: string}
 */
function hs_fetch_captured_values(string $contactId, int $convMs): array {
    static $noScope = false;
    if ($noScope) return ['error' => 'scope'];

    try {
        $prof = hs_curl("https://api.hubapi.com/contacts/v1/contact/vid/{$contactId}/profile"
            . '?formSubmissionMode=all&propertyMode=value_only&showListMemberships=false');
    } catch (RuntimeException $e) {
        return ['error' => 'profile'];
    }
    $sub = null;
    foreach ($prof['form-submissions'] ?? [] as $s) {
        // Contact properties carry ms rounded to the second on some paths: match within 2s
        if ($convMs && abs((int)($s['timestamp'] ?? 0) - $convMs) <= 2000) { $sub = $s; break; }
    }
    if (!$sub) $sub = $prof['form-submissions'][0] ?? null; // newest first
    if (!$sub || strtoupper($sub['form-type'] ?? '') !== 'CAPTURED') return [];

    $formId = $sub['form-id'] ?? '';
    $ts     = (int)($sub['timestamp'] ?? 0);
    $after  = null;
    for ($page = 0; $page < 3 && $formId; $page++) {
        $url = "https://api.hubapi.com/form-integrations/v1/submissions/forms/{$formId}?limit=50"
             . ($after ? '&after=' . urlencode($after) : '');
        try {
            $data = hs_curl($url);
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'HTTP 403')) { $noScope = true; return ['error' => 'scope']; }
            return ['error' => 'submissions'];
        }
        foreach ($data['results'] ?? [] as $r) {
            if (abs((int)($r['submittedAt'] ?? 0) - $ts) > 2000) continue;
            $vals = [];
            foreach ($r['values'] ?? [] as $v) {
                $n = trim($v['name'] ?? ''); $val = trim((string)($v['value'] ?? ''));
                if ($n !== '' && $val !== '') $vals[$n] = $val;
            }
            return ['values' => $vals];
        }
        $after = $data['paging']['next']['after'] ?? null;
        if (!$after) break;
    }
    return ['error' => 'not_found'];
}

/**
 * Fills a Form lead with the Collected Forms fields that are not on the contact
 * (name, pax, period, free text). No-op for HubSpot forms and iBot leads.
 */
function hs_enrich_captured_form(array $lead): array {
    if (($lead['source'] ?? '') !== 'Form' || empty($lead['contact_id'])) return $lead;
    $res = hs_fetch_captured_values((string)$lead['contact_id'], (int)($lead['date_created_ms'] ?? 0));
    if (($res['error'] ?? '') === 'scope') {
        $lead['initial_request'] .= "\n\n(Collected Form fields not read: HubSpot token lacks the 'forms' scope — see the notification email)";
        return $lead;
    }
    return empty($res['values']) ? $lead : hs_apply_captured_values($lead, $res['values']);
}

/** Maps Collected Forms values onto the lead: name if missing, pax, period, text lines. */
function hs_apply_captured_values(array $lead, array $values): array {
    $lines = [];
    $extra = '';
    foreach ($values as $key => $val) {
        $k = strtolower($key);
        if (in_array($k, ['email', 'phone', 'mobilephone'], true)) continue;
        $label = ucfirst(str_replace('_', ' ', $key));
        if (mb_strlen($label) > 60) $label = mb_substr($label, 0, 57) . '...';
        $lines[] = "$label: $val";
        $extra  .= ' ' . $val;

        $nameLike = preg_match('/(^|_)(nome|name|cognome|surname)/', $k);
        if ($nameLike && ($lead['customer_name'] === '' || $lead['customer_name'] === $lead['email'])) {
            // The header was built with the email as name: fix its "Name:" line too
            $lead['initial_request'] = preg_replace('/^Name: ' . preg_quote($lead['customer_name'], '/') . '$/m',
                'Name: ' . str_replace(['\\', '$'], ['\\\\', '\\$'], $val), $lead['initial_request'], 1);
            $lead['customer_name'] = $val;
        } elseif (preg_match('/persone|people|pax|partecipanti|travell?ers/', $k) && !$lead['pax']
                  && preg_match('/\d+/', $val, $m) && (int)$m[0] > 0 && (int)$m[0] < 100) {
            $lead['pax'] = (int)$m[0];
        } elseif (preg_match('/date|period|quando|when/', $k) && !$lead['period']) {
            $lead['period'] = mb_substr($val, 0, 200);
        }
    }
    if (!$lines) return $lead;

    $lead['initial_request'] .= "\n\nForm fields:\n" . implode("\n", $lines);
    if (in_array($lead['destination'], ['', 'Other'], true)) {
        $lead['destination'] = hs_map_destination($extra);
    }
    $lead['raw_data']['_captured_form'] = $values;
    return $lead;
}

/**
 * Fetches all new leads (contacts + tickets) since $since ms.
 * Tickets take priority: if iBot creates both a contact and a ticket for the
 * same person, only the ticket lead is returned (richer data, avoids duplicates).
 */
function hs_fetch_all(int $since): array {
    $leads = [];

    // Fetch tickets first so we know which contacts they already cover
    $ticketLeads = hs_fetch_tickets($since);
    $contactsCoveredByTicket = array_flip(array_column($ticketLeads, 'contact_id'));

    foreach (hs_fetch_contacts($since) as $contact) {
        // Skip contacts already represented by a ticket (prevents contact+ticket duplicates)
        if (isset($contactsCoveredByTicket[$contact['id']])) continue;
        $lead = hs_contact_to_lead($contact);
        if ($lead) $leads[] = $lead;
    }
    foreach ($ticketLeads as $lead) {
        $leads[] = $lead;
    }
    return $leads;
}

/**
 * Inserts a single normalised lead into lead_staging with dup check.
 * @return array{status: string, message: string}
 */
function hs_insert_lead(PDO $db, array $lead, bool $dryRun = false): array {
    $hsId = $lead['hubspot_id'];
    $name = $lead['customer_name'];

    $exists = $db->prepare("SELECT id FROM lead_staging WHERE hubspot_id = ? LIMIT 1");
    $exists->execute([$hsId]);
    if ($exists->fetch()) {
        return ['status' => 'skipped', 'message' => "Already staged: $name"];
    }

    // Already approved / merged / dismissed in a prior session — never re-import.
    hs_ensure_processed_table($db);
    $wasProcessed = $db->prepare("SELECT action FROM lead_processed WHERE hubspot_id = ? LIMIT 1");
    $wasProcessed->execute([$hsId]);
    if ($row = $wasProcessed->fetch()) {
        return ['status' => 'skipped', 'message' => "Already {$row['action']}: $name"];
    }

    // Only for leads about to be staged: costs 2+ API calls per lead
    $lead = hs_enrich_captured_form($lead);
    $name = $lead['customer_name'];

    $dup =hs_check_duplicates($db, $name, $lead['email'], $lead['phone'], $hsId);

    // Downgrade 'definite' to 'returning' for old matches, map to 'possible' for DB storage
    $dbDupFlag = $dup['flag'];
    if ($dup['flag'] === 'definite') {
        $againstRequests = array_filter($dup['refs'], fn($r) => $r['table'] === 'requests');
        if (!empty($againstRequests)) {
            $refId = array_values($againstRequests)[0]['id'];
            $age   = $db->prepare("SELECT DATEDIFF(NOW(), created_at) AS days FROM requests WHERE id = ?");
            $age->execute([$refId]);
            $days  = (int)($age->fetchColumn() ?? 0);
            if ($days >= 180) {
                $dup['flag'] = 'returning';
                $dbDupFlag   = 'possible'; // 'returning' not in ENUM — store as 'possible'
            }
        }
    }

    if ($dryRun) {
        return ['status' => 'dry-run', 'message' => "$name | {$lead['source']} | dup={$dup['flag']}"];
    }

    $ts = (int)($lead['date_created_ms'] / 1000);
    // Sanity check: if timestamp is before year 2000, fall back to today
    $dateReceived = ($ts > 946684800)
        ? date('Y-m-d', $ts)
        : date('Y-m-d');

    try {
        $db->prepare(
            "INSERT INTO lead_staging
                 (hubspot_id, date_received, customer_name, email, phone, source,
                  destination, period, pax, initial_request, notes, raw_data, dup_flag, dup_refs)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
        )->execute([
            $hsId,
            $dateReceived,
            $name,
            $lead['email']           ?: null,
            $lead['phone']           ?: null,
            $lead['source'],
            $lead['destination']     ?: null,
            $lead['period']          ?: null,
            $lead['pax'],
            $lead['initial_request'] ?: null,
            $lead['notes']           ?: null,
            json_encode($lead['raw_data'], JSON_UNESCAPED_UNICODE),
            $dbDupFlag,
            $dup['refs'] ? json_encode($dup['refs']) : null,
        ]);
        $dupLabel = $dup['flag'] !== 'clean' ? " [{$dup['flag']} dup]" : '';
        return ['status' => 'staged', 'message' => "STAGED: $name | {$lead['source']}$dupLabel"];
    } catch (PDOException $e) {
        return ['status' => 'error', 'message' => "ERROR $name: " . $e->getMessage()];
    }
}

/**
 * Creates the lead_processed suppression table if it does not exist.
 * Holds hubspot_ids of leads that have been approved / merged / dismissed so they
 * are never re-imported by a later sync, regardless of how wide the lookback window is.
 */
function hs_ensure_processed_table(PDO $db): void {
    static $done = false;
    if ($done) return;
    $db->exec("CREATE TABLE IF NOT EXISTS lead_processed (
        id           INT AUTO_INCREMENT PRIMARY KEY,
        hubspot_id   VARCHAR(30)  NOT NULL,
        action       VARCHAR(20)  DEFAULT NULL,
        customer_name VARCHAR(200) DEFAULT NULL,
        processed_at DATETIME     NOT NULL DEFAULT NOW(),
        UNIQUE KEY uk_hubspot (hubspot_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** Records a lead as processed so future syncs skip it. Safe to call repeatedly. */
function hs_mark_processed(PDO $db, ?string $hubspotId, string $action, string $name = ''): void {
    if (!$hubspotId) return;
    hs_ensure_processed_table($db);
    $db->prepare("INSERT IGNORE INTO lead_processed (hubspot_id, action, customer_name) VALUES (?,?,?)")
       ->execute([$hubspotId, $action, $name ?: null]);
}

/** Incremental sync window: last sync time (hubspot_last_sync.txt), floored by HS_LAG_FLOOR_SEC; 24 h on the first run. ms. */
function hs_sync_since_default(): int {
    $syncFile = __DIR__ . '/hubspot_last_sync.txt';
    if (!file_exists($syncFile)) return (time() - 86400) * 1000;
    $since = (int)trim((string)file_get_contents($syncFile));
    $lagFloor = (time() - HS_LAG_FLOOR_SEC) * 1000;
    return $since > $lagFloor ? $lagFloor : $since;
}

/** Saves the sync time with a 5-minute overlap (contacts created just before the run, not yet indexed). */
function hs_sync_save(int $runStartMs): void {
    @file_put_contents(__DIR__ . '/hubspot_last_sync.txt', $runStartMs - 300000);
}

/**
 * One incremental sync (CLI normal run, hourly auto-assign job lead_autoassign_service.php):
 * fetch → hs_insert_lead() each → save the sync time. → ['staged', 'skipped', 'errors', 'messages' => []].
 * Throws RuntimeException on a HubSpot error (sync time not saved).
 */
function hs_sync_incremental(PDO $db): array {
    $since = hs_sync_since_default();
    $runStart = time() * 1000;
    $leads = hs_fetch_all($since);
    $out = ['staged' => 0, 'skipped' => 0, 'errors' => 0, 'messages' => []];
    if ($leads) hs_ensure_table($db);
    foreach ($leads as $lead) {
        $r = hs_insert_lead($db, $lead, false);
        $out['messages'][] = $r['message'];
        if ($r['status'] === 'staged') $out['staged']++;
        elseif ($r['status'] === 'skipped') $out['skipped']++;
        else $out['errors']++;
    }
    hs_sync_save($runStart);
    return $out;
}

/** Creates lead_staging table if it does not exist. */
function hs_ensure_table(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS lead_staging (
        id              INT AUTO_INCREMENT PRIMARY KEY,
        hubspot_id      VARCHAR(30)   DEFAULT NULL,
        created_at      DATETIME      NOT NULL DEFAULT NOW(),
        date_received   DATE          NOT NULL,
        customer_name   VARCHAR(200)  NOT NULL,
        email           VARCHAR(200)  DEFAULT NULL,
        phone           VARCHAR(60)   DEFAULT NULL,
        source          VARCHAR(30)   NOT NULL DEFAULT 'Form',
        destination     VARCHAR(60)   DEFAULT NULL,
        period          VARCHAR(200)  DEFAULT NULL,
        pax             TINYINT       DEFAULT NULL,
        initial_request TEXT          DEFAULT NULL,
        notes           TEXT          DEFAULT NULL,
        raw_data        JSON          DEFAULT NULL,
        dup_flag        ENUM('clean','possible','definite') NOT NULL DEFAULT 'clean',
        dup_refs        JSON          DEFAULT NULL,
        stuck_alerted_at DATETIME     DEFAULT NULL,
        UNIQUE KEY uk_hubspot (hubspot_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// ═════════════════════════════════════════════════════════════════════════════
// CLI execution block — skipped when included as a library (HS_INCLUDED=true)
// ═════════════════════════════════════════════════════════════════════════════
if (!defined('HS_INCLUDED')) {

    if (php_sapi_name() !== 'cli') {
        die("This script must be run from the command line or cron.\n");
    }

    $debugMode = in_array('--debug',   $argv, true);
    $dryRun    = in_array('--dry-run', $argv, true);
    $resetSync = in_array('--reset',   $argv, true);
    $sinceArg  = null;
    $emailArg  = null;
    $contactArg = null;
    foreach ($argv as $arg) {
        if (preg_match('/^--since=(\d+)$/', $arg, $m)) { $sinceArg = (int)$m[1]; }
        if (preg_match('/^--email=(.+)$/',  $arg, $m)) { $emailArg = trim($m[1]); }
        if (preg_match('/^--contact=(\d+)$/', $arg, $m)) { $contactArg = trim($m[1]); }
    }

    // ── --email mode: fetch a single contact by email and stage it ────────────
    if ($emailArg !== null) {
        echo "[EMAIL] Fetching contact for: $emailArg\n";
        $searchBody = [
            'filterGroups' => [[
                'filters' => [[
                    'propertyName' => 'email',
                    'operator'     => 'EQ',
                    'value'        => $emailArg,
                ]],
            ]],
            'properties' => [
                'firstname','lastname','email','phone','mobilephone',
                'createdate','recent_conversion_event_name','recent_conversion_date',
                'contact_name','whatsapp_phone_number',
                'ibotdestinations','pax','ibotperiod','activities','duration','accommodation_level',
                'nome_cognome','numero_whatsapp','ibotdestinazioni','ibotperiodo',
                'attivita','durata','livello_sistemazione',
                'numero_di_persone','periodo','message','destinazioni','destinations',
                'number_of_people','period','other_info_and_requests','surname','name',
            ],
            'limit' => 1,
        ];
        $data     = hs_curl('https://api.hubapi.com/crm/v3/objects/contacts/search', $searchBody);
        $contacts = $data['results'] ?? [];
        if (empty($contacts)) {
            die("[EMAIL] No contact found with email: $emailArg\n");
        }
        $contact = $contacts[0];
        echo "[EMAIL] Found contact ID: {$contact['id']}\n";
        echo "[EMAIL] Properties set:\n";
        foreach ($contact['properties'] as $k => $v) {
            if ($v !== null && $v !== '') echo "  $k = $v\n";
        }
        // Try to normalise and stage
        $lead = hs_contact_to_lead($contact);
        if (!$lead) {
            die("[EMAIL] Could not normalise contact (name/email empty?)\n");
        }
        echo "[EMAIL] Normalised lead: {$lead['customer_name']} | {$lead['email']} | source={$lead['source']}\n";
        if ($dryRun) {
            echo "[EMAIL] Dry-run — not staging.\n";
        } else {
            $db  = hs_db();
            $res = hs_insert_lead($db, $lead, false);
            echo "[EMAIL] Stage result: {$res['status']} — {$res['message']}\n";
        }
        exit(0);
    }

    // ── --contact=ID mode: fetch a single contact by HubSpot ID and stage it ─
    // Useful when a contact exists in HubSpot but wasn't picked up by the sync
    // (e.g. search-index delay, missing recent_conversion_date).
    // Usage: php hubspot_sync.php --contact=12345678
    if ($contactArg !== null) {
        echo "[CONTACT] Fetching contact ID: $contactArg\n";
        $propsQS = implode(',', [
            'firstname','lastname','email','phone','mobilephone',
            'createdate','recent_conversion_event_name','recent_conversion_date',
            'contact_name','whatsapp_phone_number',
            'ibotdestinations','pax','ibotperiod','activities','duration','accommodation_level',
            'nome_cognome','numero_whatsapp','ibotdestinazioni','ibotperiodo',
            'attivita','durata','livello_sistemazione',
            'numero_di_persone','periodo','message','destinazioni','destinations',
            'number_of_people','period','other_info_and_requests','surname','name',
            'ip_country','ip_country_code',
        ]);
        try {
            $contact = hs_curl(
                'https://api.hubapi.com/crm/v3/objects/contacts/' . $contactArg
                . '?properties=' . urlencode($propsQS)
            );
        } catch (RuntimeException $e) {
            die("[CONTACT] HubSpot API error: " . $e->getMessage() . "\n");
        }
        if (empty($contact['id'])) {
            die("[CONTACT] Contact $contactArg not found.\n");
        }
        echo "[CONTACT] Found: {$contact['id']}\n";
        echo "[CONTACT] Properties set:\n";
        foreach ($contact['properties'] as $k => $v) {
            if ($v !== null && $v !== '') echo "  $k = $v\n";
        }
        $lead = hs_contact_to_lead($contact);
        if (!$lead) {
            die("[CONTACT] Could not normalise contact (name/email empty?)\n");
        }
        echo "[CONTACT] Normalised: {$lead['customer_name']} | {$lead['email']} | source={$lead['source']}\n";
        if ($dryRun) {
            echo "[CONTACT] Dry-run — not staging.\n";
        } else {
            $db  = hs_db();
            $res = hs_insert_lead($db, $lead, false);
            echo "[CONTACT] Stage result: {$res['status']} — {$res['message']}\n";
        }
        exit(0);
    }

    $syncFile = __DIR__ . '/hubspot_last_sync.txt';

    if ($sinceArg !== null) {
        $since = (time() - $sinceArg * 86400) * 1000;
        echo "[INFO] Looking back {$sinceArg} day(s).\n";
    } elseif ($debugMode) {
        $since = (time() - 7 * 86400) * 1000;
        echo "[DEBUG] Looking back 7 days.\n";
    } elseif ($resetSync) {
        $since = (time() - 86400) * 1000;
        echo "[RESET] Ignoring last sync timestamp, looking back 24 hours.\n";
    } else {
        // Last sync floored to outlast search-index lag (see HS_LAG_FLOOR_SEC); 24 h on the first run.
        $since = hs_sync_since_default();
        echo "[INFO] Last sync (lag-floored): " . date('Y-m-d H:i:s', (int)($since / 1000)) . "\n";
    }

    $runStart = time() * 1000;

    // ── Fetch ────────────────────────────────────────────────────────────────
    try {
        if ($debugMode) {
            // Debug: show raw contacts first, then tickets
            $contacts = hs_fetch_contacts($since);
            $newCount   = count(array_filter($contacts, fn($c) => empty($c['_is_reconversion'])));
            $reconvCount= count(array_filter($contacts, fn($c) => !empty($c['_is_reconversion'])));
            echo "[DEBUG] " . count($contacts) . " contacts found ($newCount new, $reconvCount reconversions)\n\n";
            foreach ($contacts as $c) {
                $tag = !empty($c['_is_reconversion']) ? ' [RECONVERSION]' : '';
                echo "--- CONTACT {$c['id']}$tag ---\n";
                foreach ($c['properties'] as $k => $v) {
                    if ($v !== null && $v !== '') echo "  $k = $v\n";
                }
                echo "\n";
            }
            $tickets = hs_fetch_tickets($since);
            echo "[DEBUG] " . count($tickets) . " iBot ticket leads found\n\n";
            foreach ($tickets as $l) {
                echo "--- TICKET {$l['hubspot_id']} | {$l['customer_name']} ---\n";
                echo "  email = {$l['email']}\n  phone = {$l['phone']}\n\n";
            }
            exit(0);
        }

        $allLeads = hs_fetch_all($since);
    } catch (RuntimeException $e) {
        die("[ERROR] " . $e->getMessage() . "\n");
    }

    if (empty($allLeads)) {
        echo "[" . date('Y-m-d H:i:s') . "] No new leads.\n";
        if (!$dryRun) hs_sync_save($runStart);
        exit(0);
    }

    // ── DB ───────────────────────────────────────────────────────────────────
    try {
        $db = hs_db();
        hs_ensure_table($db);
    } catch (PDOException $e) {
        die("[ERROR] DB: " . $e->getMessage() . "\n");
    }

    // ── Process ──────────────────────────────────────────────────────────────
    $staged = 0; $skipped = 0; $errors = 0;
    foreach ($allLeads as $lead) {
        $result = hs_insert_lead($db, $lead, $dryRun);
        echo "[" . date('H:i:s') . "] " . $result['message'] . "\n";
        match ($result['status']) {
            'staged',
            'dry-run' => $staged++,
            'skipped' => $skipped++,
            default   => $errors++,
        };
    }

    // Save with 5-minute overlap so the next run re-checks contacts that may
    // have been created just before $runStart but not yet indexed by HubSpot.
    // hs_insert_lead handles re-encounters safely via hubspot_id uniqueness.
    if (!$dryRun) hs_sync_save($runStart);
    echo "[" . date('Y-m-d H:i:s') . "] Done — staged: $staged | skipped: $skipped | errors: $errors\n";
}

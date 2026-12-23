<?php
/**
 * predeparture_service.php — pre-departure travel-information mail for a booked request (Booked page,
 * "✈ Travel info"): Jambo PDF, map of the northern parks (tz only), passport, visa / Kenya eTA, NIC / ZIC / Kenya health insurance, Ebola health
 * form, own travel insurance. Built per language (it, en, fr, es) and per country (tz = mainland Tanzania,
 * znz = Zanzibar, ke = Kenya); the seller edits it in the send modal before sending.
 * Facts: docs/skills/agency-email.md §5 (entry requirements, 26 Oct 2026). Jambo / insurance PDFs:
 * modules/iti/includes/client_docs.php (public links on the website).
 * Shared with the Agent API (predeparture_list / predeparture_email).
 */
require_once __DIR__ . '/folder_parser.php';

/** Subject prefixes per language: also how the page spots a mail already sent (request_notes.subject). */
const PREDEP_SUBJECTS = [
    'it' => 'Informazioni di viaggio',
    'en' => 'Travel information',
    'fr' => 'Informations de voyage',
    'es' => 'Información para el viaje',
];
const PREDEP_COUNTRIES = ['tz', 'znz', 'ke'];
/** Booked page: the button turns red when the arrival is this close and no travel info was sent (= the automatic window). */
const PREDEP_DUE_DAYS = 30;

/** SQL condition on a request_notes alias: the note is a pre-departure mail. */
function predep_note_sql(PDO $pdo, string $alias = 'rn'): string {
    $or = [];
    foreach (PREDEP_SUBJECTS as $s) $or[] = $alias . '.subject LIKE ' . $pdo->quote($s . '%');
    return "({$alias}.note_type = 'email_sent' AND (" . implode(' OR ', $or) . '))';
}

/** Client documents (client_docs.php), loaded once: it declares a constant. */
function predep_client_docs(): array {
    static $docs = null;
    if ($docs === null) {
        $f = __DIR__ . '/../../iti/includes/client_docs.php';
        $docs = is_file($f) ? (require $f) : [];
    }
    return $docs;
}

/** Public link of a client document group in $lang (EN when that language is missing), '' if none. */
function predep_doc_url(string $group, string $lang): string {
    $files = predep_client_docs()[$group] ?? [];
    $file  = $files[strtoupper($lang)] ?? ($files['EN'] ?? '');
    return ($file !== '' && defined('ITI_CLIENT_DOCS_BASE')) ? ITI_CLIENT_DOCS_BASE . rawurlencode($file) : '';
}

/**
 * Default language and countries for a request: its linked itinerary (iti_programs.lead_request_id —
 * display_language, country, title), then words in the folder / request type. Only a starting point:
 * the seller checks them in the dialog.
 */
function predep_defaults(PDO $pdo, array $req): array {
    $lang = 'it';
    $text = ($req['practice_code'] ?? '') . ' ' . ($req['group_folder'] ?? '') . ' ' . ($req['destination'] ?? '');
    $pc   = '';
    $pid  = 0;
    $plang = null;
    try {
        // The confirmed program first (iti_confirmed_service.php), then the active final, newest.
        $st = $pdo->prepare("SELECT * FROM iti_programs WHERE lead_request_id = ? AND status <> 'cancelled'
                              ORDER BY (status = 'confirmed' AND superseded_by IS NULL) DESC, (stage = 'final' AND superseded_by IS NULL) DESC, id DESC LIMIT 1");
        $st->execute([(int)$req['id']]);
        if ($p = $st->fetch(PDO::FETCH_ASSOC)) {
            $pid = (int)$p['id'];
            if (isset(PREDEP_SUBJECTS[$p['display_language'] ?? ''])) $lang = $plang = $p['display_language'];
            $pc = strtoupper((string)($p['country'] ?? ''));
            foreach ($p as $k => $v) if (str_starts_with($k, 'title') && is_string($v)) $text .= ' ' . $v;
        }
    } catch (Throwable $e) {}   // ITI tables/columns missing: folder words only

    $ke  = str_contains($pc, 'KE') || preg_match('/kenya|masai\s*mara|amboseli|tsavo|samburu|naivasha|nakuru|nairobi/i', $text);
    $znz = (bool)preg_match('/zanzibar|znz|beach|\bmare\b|pemba|mafia/i', $text);   // "znz" also glued to a word: _PumbaZNZ(
    // Mainland: the itinerary says so, a Tanzania park is named, or no Kenya and not a beach-only stay.
    $tz  = str_contains($pc, 'TZ') || preg_match('/serengeti|ngorongoro|tarangire|manyara|arusha|kilimanjaro|meru/i', $text)
        || (!$ke && (!$znz || preg_match('/safari|kili|trek/i', $text)));
    $words = array_keys(array_filter(['tz' => (bool)$tz, 'znz' => $znz, 'ke' => (bool)$ke]));
    $days  = $pid ? predep_program_countries($pdo, $pid) : ['countries' => [], 'known' => 0, 'unknown' => 0];
    return [
        'lang'        => $lang,
        'countries'   => $days['countries'] ?: $words,
        // How sure: program_id (0 = no ITI program), lang_from 'iti' | 'default', countries_from 'days' | 'words',
        // words = the folder / title guess (the automatic send compares it with the days).
        'program_id'  => $pid,
        'lang_from'   => $plang !== null ? 'iti' : 'default',
        'countries_from' => $days['countries'] ? 'days' : 'words',
        'words'       => $words,
        'days_known'  => $days['known'],
        'days_unknown'=> $days['unknown'],
    ];
}

/** Zanzibar islands (Unguja, Pemba) by coordinates — Tanga / Dar es Salaam / Mafia stay outside. */
function predep_in_zanzibar(float $lat, float $lng): bool {
    return ($lat >= -6.55 && $lat <= -5.65 && $lng >= 39.15 && $lng <= 39.62)    // Unguja
        || ($lat >= -5.50 && $lat <= -4.85 && $lng >= 39.55 && $lng <= 39.90);   // Pemba
}

/**
 * Countries of an ITI program from its days: the night's lodge (else the day's destination) — Kenya when the
 * destination's country says so, Zanzibar by name or lodge coordinates, else mainland Tanzania. Days with neither
 * lodge nor destination count as unknown. → ['countries' => [...] in PREDEP_COUNTRIES order, 'known' => n, 'unknown' => n]
 */
function predep_program_countries(PDO $pdo, int $programId): array {
    $out = ['countries' => [], 'known' => 0, 'unknown' => 0];
    $sql = "SELECT d.day_number, l.latitude, l.longitude, l.name AS lodge_name, d.end_lodge_id, d.destination_id,
                   CONCAT_WS(' ', l.name, d.end_lodge_custom, ld.name_en, ld.name_it, dd.name_en, dd.name_it) AS names%s
              FROM iti_program_days d LEFT JOIN iti_lodges l ON l.id = d.end_lodge_id
              LEFT JOIN iti_destinations ld ON ld.id = l.destination_id
              LEFT JOIN iti_destinations dd ON dd.id = d.destination_id
             WHERE d.program_id = ? ORDER BY d.day_number";
    try {
        try {
            $st = $pdo->prepare(sprintf($sql, ", COALESCE(ld.country, dd.country) AS country"));
            $st->execute([$programId]);
        } catch (PDOException $e) {   // iti_destinations.country not created yet
            $st = $pdo->prepare(sprintf($sql, ", '' AS country"));
            $st->execute([$programId]);
        }
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return $out;
    }
    $found = [];
    $last  = count($rows) - 1;
    foreach ($rows as $k => $d) {
        $names = trim((string)$d['names']);
        $mapped = $d['end_lodge_id'] || $d['destination_id'];
        if (!$mapped && ($names === '' || !preg_match('/\p{L}{3}/u', $names))) {
            if ($k !== $last) $out['unknown']++;   // the departure day usually has no lodge
            continue;
        }
        if (!$mapped && !preg_match('/kenya|zanzibar|unguja|pemba|stone\s*town|nungwi|kendwa|paje|jambiani|matemwe|kiwengwa/i', $names)) {
            $out['unknown']++;   // a lodge typed as text: its country is not known
            continue;
        }
        $out['known']++;
        $lat = (float)($d['latitude'] ?? 0); $lng = (float)($d['longitude'] ?? 0);
        // Kenya: the destination's country, or a Kenya place name (iti_destinations.country defaults to Tanzania).
        if (preg_match('/kenya/i', (string)$d['country'])
            || preg_match('/kenya|masai\s*mara|maasai\s*mara|amboseli|tsavo|samburu|naivasha|nakuru|nairobi|diani|watamu|malindi|lamu\b/i', $names)) $found['ke'] = true;
        elseif (preg_match('/zanzibar|unguja|pemba|stone\s*town|nungwi|kendwa|paje|jambiani|michamvi|matemwe|kiwengwa|pongwe|uroa|bwejuu|mnemba|kizimkazi/i', $names)
                || ((abs($lat) > 0.0001 || abs($lng) > 0.0001) && predep_in_zanzibar($lat, $lng))) $found['znz'] = true;
        else $found['tz'] = true;
    }
    $out['countries'] = array_values(array_filter(PREDEP_COUNTRIES, fn($c) => isset($found[$c])));
    return $out;
}

/**
 * 'agency' or 'direct' for a request: a direct folder tag (own tag for a GRP member) wins, then the agency link. Direct tags:
 * "Drct" and the blog-referral tag that replaces it ("EleonoraOngaro", in any position: "(Nuru-EleonoraOngaro)",
 * "(EleonoraOngaro-Anderson)"; a referrer, not an agency — Roberto, 1 Dec 2026).
 */
function predep_audience(array $req): string {
    if (preg_match('/(^|[-_])(Drct|EleonoraOngaro)\b/i', folder_own_agency($req))) return 'direct';
    return (($req['channel'] ?? '') === 'agency' || (int)($req['agency_id'] ?? 0) > 0) ? 'agency' : 'direct';
}

/**
 * Who gets the travel-info mail and whom the greeting names. Direct: the request email, "Dear <customer>". Agency: the
 * request email (the consultant who wrote), else the request's agency contact (agency_contact_id), else the agency's
 * primary contact, else the agency email; the greeting names that contact when known.
 * → ['audience' => 'agency'|'direct', 'to' => [emails], 'name' => string]
 */
function predep_recipient(PDO $pdo, array $req): array {
    $valid = fn($list) => array_values(array_unique(array_filter(array_map('trim', $list), fn($a) => filter_var($a, FILTER_VALIDATE_EMAIL))));
    $aud = predep_audience($req);
    $to  = $valid(preg_split('/[,;\s]+/', (string)($req['email'] ?? '')));
    if ($aud === 'direct') return ['audience' => 'direct', 'to' => $to, 'name' => trim((string)($req['customer_name'] ?? ''))];

    $name = '';
    $agId = (int)($req['agency_id'] ?? 0);
    $contacts = [];
    if ($agId > 0) {
        try {
            $st = $pdo->prepare("SELECT id, name, email, is_primary FROM agency_contacts WHERE agency_id = ? ORDER BY is_primary DESC, id");
            $st->execute([$agId]);
            $contacts = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {}
    }
    // The greeting names a contact only when the mail goes to that contact's address.
    $pick = null;
    $mine = (int)($req['agency_contact_id'] ?? 0);
    usort($contacts, fn($a, $b) => ((int)$b['id'] === $mine) <=> ((int)$a['id'] === $mine));   // the request's contact first
    if ($to) {
        foreach ($contacts as $c) if (in_array(strtolower(trim((string)$c['email'])), array_map('strtolower', $to), true)) { $pick = $c; break; }
    } else {
        foreach ($contacts as $c) if (filter_var(trim((string)$c['email']), FILTER_VALIDATE_EMAIL)) { $pick = $c; break; }
        if ($pick) $to = $valid([(string)$pick['email']]);
    }
    if (!$to && $agId > 0) {
        try {
            $st = $pdo->prepare("SELECT email FROM agencies WHERE id = ?");
            $st->execute([$agId]);
            $to = array_slice($valid(preg_split('/[,;\s]+/', (string)$st->fetchColumn())), 0, 1);
        } catch (Throwable $e) {}
    }
    if ($pick) $name = trim((string)$pick['name']);
    return ['audience' => 'agency', 'to' => $to, 'name' => $name];
}

function predep_date(?string $ymd, string $lang): string {
    if (!$ymd || !($ts = strtotime($ymd))) return '';
    $m = [
        'it' => ['gennaio','febbraio','marzo','aprile','maggio','giugno','luglio','agosto','settembre','ottobre','novembre','dicembre'],
        'fr' => ['janvier','février','mars','avril','mai','juin','juillet','août','septembre','octobre','novembre','décembre'],
        'es' => ['enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre'],
    ];
    if ($lang === 'en') return date('j F Y', $ts);
    $d = (int)date('j', $ts);
    return ($lang === 'fr' && $d === 1 ? '1er' : $d) . ' ' . ($lang === 'es' ? 'de ' : '') . $m[$lang][(int)date('n', $ts) - 1] . ($lang === 'es' ? ' de ' : ' ') . date('Y', $ts);
}

function predep_link(string $url, string $label = ''): string {
    return '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '">' . htmlspecialchars($label !== '' ? $label : preg_replace('#^https?://#', '', $url)) . '</a>';
}

/** Texts per language. Items with a country key are kept only when that country is in the trip. */
function predep_texts(string $lang): array {
    $T = [
        'it' => [
            'hello'   => 'Buongiorno %s,',
            'hello0'  => 'Buongiorno,',
            'intro'   => 'manca poco alla vostra partenza%s! Vi riepiloghiamo qui le informazioni utili e i documenti da preparare prima del viaggio.',
            'on'      => ' del %s',
            'intro_ag'=> 'vi inviamo le informazioni di viaggio per i vostri clienti %s%s: qui sotto trovate le informazioni utili e i documenti da preparare prima della partenza. Potete inoltrare questa mail direttamente ai clienti.',
            'on_ag'   => ' (partenza il %s)',
            'h_info'  => 'Informazioni di viaggio:',
            'jambo'   => 'la nostra guida "Jambo" con tutte le informazioni pratiche (clima, abbigliamento, valuta, mance, cosa portare): %s',
            'jambo_ke'=> 'la guida "Jambo" per il Kenya: %s',
            'map'     => 'la mappa dei parchi del nord della Tanzania: %s',
            'map_label' => 'Mappa (PDF)',
            'guide'   => 'la nostra "Guida al Safari ed al Trekking in Tanzania" (animali, parchi, popoli e consigli pratici), da scaricare prima di partire: %s oppure %s',
            'guide_phone' => 'versione per smartphone (PDF, 10 MB)',
            'guide_pc'    => 'versione per PC e tablet (PDF, 20 MB)',
            'h_docs'  => 'Documenti:',
            'passport'=> 'passaporto con validità di almeno 6 mesi dalla data di ingresso e almeno 2 pagine libere;',
            'visa_tz' => 'visto per la Tanzania (anche per Zanzibar): da richiedere online 3-4 settimane prima della partenza, solo sul sito ufficiale %s (USD 50 per i cittadini italiani). In alternativa si può fare direttamente in aeroporto all\'arrivo, che a volte è la soluzione migliore;',
            'eta_ke'  => 'Kenya: eTA (autorizzazione elettronica di viaggio) da richiedere online prima della partenza su %s.',
            'h_ins'   => 'Assicurazioni obbligatorie:',
            'nic'     => 'Tanzania: assicurazione obbligatoria NIC, USD 44 per persona (in vigore dal 1° ottobre 2026), da acquistare prima della partenza o all\'arrivo. Non sostituisce la vostra assicurazione di viaggio;',
            'zic'     => 'Zanzibar: assicurazione obbligatoria ZIC, USD 44 per persona, da acquistare prima dell\'arrivo su %s, anche se avete già un\'assicurazione di viaggio;',
            'ins_one' => 'ne basta una sola, valida sia per la Tanzania continentale sia per Zanzibar, USD 44 per adulto; dipende da dove arrivate per primo. Non sostituisce la vostra assicurazione di viaggio;',
            'ins_nic1'=> 'se arrivate prima nella Tanzania continentale (Kilimanjaro, Arusha, Dar es Salaam): la NIC, su %s, valida anche per Zanzibar;',
            'ins_zic1'=> 'se arrivate prima a Zanzibar: la ZIC, su %s, valida anche per il safari;',
            'ins_pdf' => 'tutti i dettagli su NIC e ZIC in questo documento: %s',
            'ins_ke'  => 'Kenya: assicurazione sanitaria obbligatoria, USD 44 per persona (bambini inclusi) più le commissioni del portale, da acquistare sul portale governativo insieme all\'eTA (%s). Non c\'è un documento di polizza: conservate il riferimento e la schermata con lo stato "Valid".',
            'h_health'=> 'Modulo sanitario (Ebola):',
            'eb_tz'   => 'per l\'ingresso in Tanzania ogni viaggiatore, bambini inclusi, compila il Traveller\'s Health Surveillance Form del Ministero della Salute su %s, possibilmente nelle 24 ore prima dell\'arrivo (si può fare anche all\'arrivo);',
            'eb_znz'  => 'per Zanzibar il modulo è sul portale %s;',
            'eb_qr'   => 'conservate il codice QR (anche uno screenshot) per il controllo sanitario in aeroporto, dove viene misurata anche la temperatura.',
            'h_other' => 'Da ricordare:',
            'travel'  => 'la vostra assicurazione di viaggio deve coprire l\'evacuazione sanitaria d\'emergenza; se non ce l\'avete ancora mandata, inviateci per favore una copia della polizza;',
            'znz_tax' => 'a Zanzibar la tassa di soggiorno di USD 5 per persona per notte si paga direttamente in hotel.',
            'close'   => 'Rimango a disposizione per maggiori informazioni e domande.',
            'bye'     => 'Buon viaggio e buona giornata',
        ],
        'en' => [
            'hello'   => 'Dear %s,',
            'hello0'  => 'Hello,',
            'intro'   => 'your trip%s is getting close! Here is a summary of the useful information and the documents to prepare before you travel.',
            'on'      => ' starting on %s',
            'intro_ag'=> 'please find below the travel information for your clients %s%s: the useful information and the documents to prepare before departure. Feel free to forward this email to them.',
            'on_ag'   => ' (travelling on %s)',
            'h_info'  => 'Travel information:',
            'jambo'   => 'our "Jambo" guide with all the practical information (weather, clothing, currency, tips, what to pack): %s',
            'jambo_ke'=> 'the "Jambo" guide for Kenya: %s',
            'map'     => 'a map of the northern Tanzania parks: %s',
            'map_label' => 'Map (PDF)',
            'h_docs'  => 'Documents:',
            'passport'=> 'passport valid for at least 6 months from the date of entry, with at least 2 blank pages;',
            'visa_tz' => 'Tanzania visa (Zanzibar included): apply online 3-4 weeks before departure, only on the official website %s (the fee depends on your nationality). Alternatively, you can get the visa at the airport on arrival, which is sometimes the better option;',
            'eta_ke'  => 'Kenya: eTA (electronic travel authorisation), to apply for online before departure on %s.',
            'h_ins'   => 'Mandatory insurance:',
            'nic'     => 'Tanzania: NIC mandatory insurance, USD 44 per person (in force since 1 October 2026), to buy before travelling or on arrival. It does not replace your own travel insurance;',
            'zic'     => 'Zanzibar: ZIC mandatory insurance, USD 44 per person, to buy before arrival on %s, even if you already have travel insurance;',
            'ins_one' => 'you need only one, valid for both mainland Tanzania and Zanzibar, USD 44 per adult; it depends on where you arrive first. It does not replace your own travel insurance;',
            'ins_nic1'=> 'if you arrive in mainland Tanzania first (Kilimanjaro, Arusha, Dar es Salaam): the NIC, on %s, also valid for Zanzibar;',
            'ins_zic1'=> 'if you arrive in Zanzibar first: the ZIC, on %s, also valid for the safari;',
            'ins_pdf' => 'all the details on NIC and ZIC in this document: %s',
            'ins_ke'  => 'Kenya: mandatory Kenya health insurance, USD 44 per person (children included) plus portal fees, bought only on the government portal together with the eTA (%s). There is no policy document: keep the reference and the screenshot showing "Valid".',
            'h_health'=> 'Health declaration (Ebola):',
            'eb_tz'   => 'to enter Tanzania every traveller, children included, fills in the Ministry of Health Traveller\'s Health Surveillance Form at %s, ideally within 24 hours before arrival (also possible on arrival);',
            'eb_znz'  => 'for Zanzibar the form is on %s;',
            'eb_qr'   => 'keep the QR code (a screenshot is fine) for the port health check at the airport, where your temperature is also taken.',
            'h_other' => 'Please remember:',
            'travel'  => 'your travel insurance must cover emergency medical evacuation; if you haven\'t sent it yet, please send us a copy of the policy;',
            'znz_tax' => 'in Zanzibar the infrastructure tax of USD 5 per person per night is paid directly at the hotel.',
            'close'   => 'I remain at your disposal for any further information or questions.',
            'bye'     => 'Have a great trip and kind regards',
        ],
        'fr' => [
            'hello'   => 'Bonjour %s,',
            'hello0'  => 'Bonjour,',
            'intro'   => 'votre départ%s approche ! Voici un récapitulatif des informations utiles et des documents à préparer avant le voyage.',
            'on'      => ' du %s',
            'intro_ag'=> 'voici les informations de voyage pour vos clients %s%s : les informations utiles et les documents à préparer avant le départ. Vous pouvez leur transférer ce mail tel quel.',
            'on_ag'   => ' (départ le %s)',
            'h_info'  => 'Informations de voyage :',
            'jambo'   => 'notre guide « Jambo » avec toutes les informations pratiques (climat, vêtements, monnaie, pourboires, que mettre dans la valise) : %s',
            'jambo_ke'=> 'le guide « Jambo » pour le Kenya : %s',
            'map'     => 'la carte des parcs du nord de la Tanzanie : %s',
            'map_label' => 'Carte (PDF)',
            'h_docs'  => 'Documents :',
            'passport'=> 'passeport valable au moins 6 mois après la date d\'entrée, avec au moins 2 pages vierges ;',
            'visa_tz' => 'visa pour la Tanzanie (Zanzibar compris) : à demander en ligne 3 à 4 semaines avant le départ, uniquement sur le site officiel %s (le tarif dépend de la nationalité). Il est aussi possible de l\'obtenir à l\'aéroport à l\'arrivée, ce qui est parfois la meilleure solution ;',
            'eta_ke'  => 'Kenya : eTA (autorisation de voyage électronique), à demander en ligne avant le départ sur %s.',
            'h_ins'   => 'Assurances obligatoires :',
            'nic'     => 'Tanzanie : assurance obligatoire NIC, USD 44 par personne (en vigueur depuis le 1er octobre 2026), à acheter avant le départ ou à l\'arrivée. Elle ne remplace pas votre assurance voyage ;',
            'zic'     => 'Zanzibar : assurance obligatoire ZIC, USD 44 par personne, à acheter avant l\'arrivée sur %s, même si vous avez déjà une assurance voyage ;',
            'ins_one' => 'une seule suffit, valable pour la Tanzanie continentale et pour Zanzibar, USD 44 par adulte ; elle dépend de votre premier point d\'arrivée. Elle ne remplace pas votre assurance voyage ;',
            'ins_nic1'=> 'si vous arrivez d\'abord en Tanzanie continentale (Kilimandjaro, Arusha, Dar es Salaam) : la NIC, sur %s, valable aussi pour Zanzibar ;',
            'ins_zic1'=> 'si vous arrivez d\'abord à Zanzibar : la ZIC, sur %s, valable aussi pour le safari ;',
            'ins_pdf' => 'tous les détails sur NIC et ZIC dans ce document : %s',
            'ins_ke'  => 'Kenya : assurance santé obligatoire, USD 44 par personne (enfants compris) plus les frais du portail, à acheter uniquement sur le portail du gouvernement avec l\'eTA (%s). Il n\'y a pas de document de police : gardez la référence et la capture d\'écran avec le statut « Valid ».',
            'h_health'=> 'Formulaire sanitaire (Ebola) :',
            'eb_tz'   => 'pour entrer en Tanzanie, chaque voyageur, enfants compris, remplit le Traveller\'s Health Surveillance Form du Ministère de la Santé sur %s, de préférence dans les 24 heures avant l\'arrivée (possible aussi à l\'arrivée) ;',
            'eb_znz'  => 'pour Zanzibar, le formulaire est sur %s ;',
            'eb_qr'   => 'gardez le code QR (une capture d\'écran suffit) pour le contrôle sanitaire à l\'aéroport, où la température est aussi prise.',
            'h_other' => 'À retenir :',
            'travel'  => 'votre assurance voyage doit couvrir l\'évacuation sanitaire d\'urgence ; si vous ne nous l\'avez pas encore envoyée, merci de nous transmettre une copie de la police ;',
            'znz_tax' => 'à Zanzibar, la taxe d\'infrastructure de USD 5 par personne et par nuit se paie directement à l\'hôtel.',
            'close'   => 'Je reste à votre disposition pour toute information ou question.',
            'bye'     => 'Bon voyage et bonne journée',
        ],
        'es' => [
            'hello'   => 'Buenos días %s:',
            'hello0'  => 'Buenos días:',
            'intro'   => '¡ya falta poco para vuestro viaje%s! Os resumimos aquí la información útil y los documentos que hay que preparar antes de salir.',
            'on'      => ' del %s',
            'intro_ag'=> 'os enviamos la información para el viaje de vuestros clientes %s%s: la información útil y los documentos que hay que preparar antes de salir. Podéis reenviarles este correo tal cual.',
            'on_ag'   => ' (salida el %s)',
            'h_info'  => 'Información para el viaje:',
            'jambo'   => 'nuestra guía "Jambo" con toda la información práctica (clima, ropa, moneda, propinas, qué llevar): %s',
            'jambo_ke'=> 'la guía "Jambo" para Kenia: %s',
            'map'     => 'el mapa de los parques del norte de Tanzania: %s',
            'map_label' => 'Mapa (PDF)',
            'h_docs'  => 'Documentos:',
            'passport'=> 'pasaporte con validez mínima de 6 meses desde la fecha de entrada y al menos 2 páginas en blanco;',
            'visa_tz' => 'visado para Tanzania (también para Zanzíbar): se solicita online 3-4 semanas antes de salir, solo en la web oficial %s (el precio depende de la nacionalidad). También se puede obtener en el aeropuerto a la llegada, que a veces es la mejor opción;',
            'eta_ke'  => 'Kenia: eTA (autorización electrónica de viaje), que se solicita online antes de salir en %s.',
            'h_ins'   => 'Seguros obligatorios:',
            'nic'     => 'Tanzania: seguro obligatorio NIC, USD 44 por persona (vigente desde el 1 de octubre de 2026), que se compra antes del viaje o a la llegada. No sustituye vuestro seguro de viaje;',
            'zic'     => 'Zanzíbar: seguro obligatorio ZIC, USD 44 por persona, que se compra antes de la llegada en %s, aunque ya tengáis seguro de viaje;',
            'ins_one' => 'basta con uno solo, válido tanto para la Tanzania continental como para Zanzíbar, USD 44 por adulto; depende de dónde lleguéis primero. No sustituye vuestro seguro de viaje;',
            'ins_nic1'=> 'si llegáis primero a la Tanzania continental (Kilimanjaro, Arusha, Dar es Salaam): el NIC, en %s, válido también para Zanzíbar;',
            'ins_zic1'=> 'si llegáis primero a Zanzíbar: el ZIC, en %s, válido también para el safari;',
            'ins_pdf' => 'todos los detalles sobre NIC y ZIC en este documento: %s',
            'ins_ke'  => 'Kenia: seguro médico obligatorio, USD 44 por persona (niños incluidos) más las comisiones del portal, que se compra solo en el portal del gobierno junto con la eTA (%s). No hay documento de póliza: guardad la referencia y la captura de pantalla con el estado "Valid".',
            'h_health'=> 'Formulario sanitario (ébola):',
            'eb_tz'   => 'para entrar en Tanzania cada viajero, niños incluidos, rellena el Traveller\'s Health Surveillance Form del Ministerio de Sanidad en %s, preferiblemente en las 24 horas antes de la llegada (también es posible a la llegada);',
            'eb_znz'  => 'para Zanzíbar el formulario está en %s;',
            'eb_qr'   => 'guardad el código QR (vale una captura de pantalla) para el control sanitario en el aeropuerto, donde también se toma la temperatura.',
            'h_other' => 'Para recordar:',
            'travel'  => 'vuestro seguro de viaje debe cubrir la evacuación médica de emergencia; si todavía no nos lo habéis enviado, mandadnos por favor una copia de la póliza;',
            'znz_tax' => 'en Zanzíbar la tasa de infraestructura de USD 5 por persona y noche se paga directamente en el hotel.',
            'close'   => 'Quedo a vuestra disposición para cualquier información o pregunta.',
            'bye'     => 'Buen viaje y un saludo',
        ],
    ];
    return $T[$lang] ?? $T['en'];
}

/**
 * The mail for a request: ['subject', 'body' (HTML, without signature: send_hub_email() adds it)].
 * $countries ⊆ PREDEP_COUNTRIES; $start_date 'YYYY-MM-DD' or null.
 * $opt: audience 'direct' (default: written to the travellers, "Dear <customer>") | 'agency' (written to the agency
 * consultant "for your clients <customer>", ready to forward); name = who the greeting names ('' = no name; default
 * the customer for direct, none for agency). predep_recipient() gives both.
 */
function predep_build(array $req, string $lang, array $countries, ?string $start_date, array $opt = []): array {
    $lang = isset(PREDEP_SUBJECTS[$lang]) ? $lang : 'en';
    $c    = array_flip(array_intersect(PREDEP_COUNTRIES, $countries));
    $tz   = isset($c['tz']); $znz = isset($c['znz']); $ke = isset($c['ke']);
    $t    = predep_texts($lang);
    $e    = fn(string $s) => htmlspecialchars($s, ENT_QUOTES);
    $L    = fn(string $key, string $url, string $label = '') => sprintf($e($t[$key]), predep_link($url, $label));

    $sections = [];
    $info = [];
    if (($tz || $znz) && ($u = predep_doc_url('Travel info Tanzania (Jambo)', $lang)) !== '') $info[] = $L('jambo', $u, 'Jambo (PDF)');
    // The map covers the northern parks only: not on Zanzibar-only or Kenya-only trips.
    if ($tz && ($u = predep_doc_url('Map Tanzania (northern circuit)', $lang)) !== '') $info[] = $L('map', $u, $t['map_label']);
    // Safari & trekking guide: only in the languages it exists in (Italian), only with mainland Tanzania.
    $gPhone = predep_doc_url('Safari & trekking guide – smartphone', $lang);
    $gPc    = predep_doc_url('Safari & trekking guide – PC / tablet', $lang);
    if ($tz && isset($t['guide']) && $gPhone !== '' && $gPc !== '') $info[] = sprintf($e($t['guide']), predep_link($gPhone, $t['guide_phone']), predep_link($gPc, $t['guide_pc']));
    if ($ke && ($u = predep_doc_url('Travel info Kenya (Jambo)', $lang)) !== '') $info[] = $L($tz || $znz ? 'jambo_ke' : 'jambo', $u, 'Jambo Kenya (PDF)');
    $sections['h_info'] = $info;

    $docs = [$e($t['passport'])];
    if ($tz || $znz) $docs[] = $L('visa_tz', 'https://visa.immigration.go.tz');
    if ($ke)         $docs[] = $L('eta_ke', 'https://www.etakenya.go.ke');
    $sections['h_docs'] = $docs;

    $ins = [];
    if ($tz && $znz) {   // only one is needed: the one of the first point of entry (Roberto, 22 Dec 2026)
        $ins[] = $e($t['ins_one']);
        $ins[] = $L('ins_nic1', 'https://inbound.nicinsurance.co.tz');
        $ins[] = $L('ins_zic1', 'https://visitzanzibar.go.tz');
    } elseif ($tz) $ins[] = $e($t['nic']);
    elseif ($znz)  $ins[] = $L('zic', 'https://visitzanzibar.go.tz');
    if (($tz || $znz) && ($u = predep_doc_url('Insurance Tanzania & Zanzibar (NIC / ZIC)', $lang)) !== '') $ins[] = $L('ins_pdf', $u, 'NIC / ZIC (PDF)');
    if ($ke)  $ins[] = $L('ins_ke', 'https://www.etakenya.go.ke');
    $sections['h_ins'] = $ins;

    $health = [];
    if ($tz)  $health[] = $L('eb_tz', 'https://afyamsafiri.moh.go.tz');
    if ($znz) $health[] = $L('eb_znz', 'https://healthtravelznz.mohz.go.tz');
    if ($health) $health[] = $e($t['eb_qr']);
    $sections['h_health'] = $health;

    $other = [$e($t['travel'])];
    if ($znz) $other[] = $e($t['znz_tax']);
    $sections['h_other'] = $other;

    $when     = predep_date($start_date, $lang);
    $agency   = ($opt['audience'] ?? 'direct') === 'agency';
    $customer = trim((string)($req['customer_name'] ?? ''));
    $name     = trim((string)($opt['name'] ?? ($agency ? '' : $customer)));
    $html = '<p>' . ($name !== '' ? sprintf($e($t['hello']), $e($name)) : $e($t['hello0'])) . '</p>'
          . '<p>' . $e($agency ? sprintf($t['intro_ag'], $customer, $when !== '' ? sprintf($t['on_ag'], $when) : '')
                               : sprintf($t['intro'], $when !== '' ? sprintf($t['on'], $when) : '')) . '</p>';
    foreach ($sections as $h => $items) {
        if (!$items) continue;
        $items[count($items) - 1] = preg_replace('/\s*;$/u', '.', end($items));   // the list's last item ends with a full stop
        $html .= '<p><br></p><p>' . $e($t[$h]) . '</p><ul>';
        foreach ($items as $it) $html .= '<li>' . $it . '</li>';
        $html .= '</ul>';
    }
    $html .= '<p><br></p><p>' . $e($t['close']) . '</p><p><br></p><p>' . $e($t['bye']) . '</p>';

    $pc     = trim((string)($req['practice_code'] ?? ''));
    $folder = folder_mail_subject(stripos($pc, '_END') !== false ? $pc : get_date_folder($req));
    return [
        'subject' => PREDEP_SUBJECTS[$lang] . ($folder !== '' ? ' - ' . $folder : ''),
        'body'    => $html,
    ];
}

/** Arrival date (YYYY-MM-DD or null) of a request, from its folder. */
function predep_start_date(array $req): ?string {
    return parse_folder_dates(get_date_folder($req))['start_date'];
}

/**
 * Booked requests (as the Booked page: Booked / Paid / Balance / Deposit, not cancelled) arriving from
 * today to today + $days, arrival order. Each: the request row + start_date, predep_sent (last travel-info
 * mail, or null), defaults (lang, countries). $only_unsent drops the ones already sent.
 */
function predep_due(PDO $pdo, int $days = PREDEP_DUE_DAYS, bool $only_unsent = false): array {
    $rows = $pdo->query(
        "SELECT r.*, a.name AS agent_name,
                (SELECT MAX(rn.created_at) FROM request_notes rn WHERE rn.request_id = r.id AND " . predep_note_sql($pdo) . ") AS predep_sent
         FROM requests r LEFT JOIN agents a ON a.id = r.agent_id
         WHERE r.status IN ('Booked','Paid','Balance','Deposit')
           AND (r.payment_status IS NULL OR r.payment_status != 'Cancelled')"
    )->fetchAll(PDO::FETCH_ASSOC);
    $from = date('Y-m-d');
    $to   = date('Y-m-d', strtotime('+' . max(0, $days) . ' days'));
    $out  = [];
    foreach ($rows as $r) {
        $start = predep_start_date($r);
        if ($start === null || $start < $from || $start > $to) continue;
        if (($r['payment_status'] ?: folder_payment_status($r)) === 'Cancelled') continue;
        if ($only_unsent && $r['predep_sent']) continue;
        $out[] = $r + ['start_date_parsed' => $start, 'defaults' => predep_defaults($pdo, $r)];
    }
    usort($out, fn($a, $b) => strcmp($a['start_date_parsed'], $b['start_date_parsed']));
    return $out;
}

/** The active Hub user who signs for the request's agent (users.agent_id): ['id', 'full_name', 'email'] or null. */
function predep_sender(PDO $pdo, $agent_id): ?array {
    if (!$agent_id) return null;
    $st = $pdo->prepare("SELECT id, full_name, email FROM users WHERE agent_id = ? AND is_active = 1 ORDER BY id LIMIT 1");
    $st->execute([(int)$agent_id]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    return ($u && filter_var($u['email'], FILTER_VALIDATE_EMAIL)) ? $u : null;
}

/**
 * Send a travel-info mail as the request's agent (From / Reply-To / signature, BCC to the agent as
 * every Hub mail), logged in request_notes like the Booked page — so the page shows it as sent.
 * Returns ['ok' => bool, 'msg' => string].
 */
function predep_send(PDO $pdo, array $req, array $to, string $subject, string $body, ?int $log_user_id): array {
    require_once __DIR__ . '/mail_helper.php';
    $sender = predep_sender($pdo, $req['agent_id'] ?? null);
    if (!$sender) return ['ok' => false, 'msg' => 'No Hub user with an email address for the agent of this request.'];
    $to = array_values(array_filter(array_map('trim', $to), fn($a) => filter_var($a, FILTER_VALIDATE_EMAIL)));
    if (!$to) return ['ok' => false, 'msg' => 'No valid recipient.'];
    if (!send_hub_email(implode(', ', $to), $subject, $body, $sender['full_name'] ?: 'Savannah Explorers', $sender['email'],
                        $sender['email'], [], (int)$sender['id'])) {
        return ['ok' => false, 'msg' => 'Send failed. Check server mail configuration.'];
    }
    log_email_note($pdo, (int)$req['id'], $log_user_id, $subject, $body);
    return ['ok' => true, 'msg' => 'Sent to ' . implode(', ', $to) . ' as ' . $sender['email']];
}

// ── Automatic travel info (1 Dec 2026) ───────────────────────────────────────────────────────────────────────────
// Once a day (predeparture_cron.php from cron-job.org, first call after 07:00 EAT) the booked trips arriving in
// PREDEP_AUTO_MIN_DAYS..PREDEP_AUTO_DAYS days without a travel-info mail are decided once each (table predep_auto):
//  - sent automatically from the seller's address when everything is sure: linked ITI program in it / en, countries
//    from its days and matching the folder words, a recipient, a seller with an email, a private non-provisional booking;
//  - otherwise the case goes to Roberto's list, one memo "Travel info to decide" (predep_todo_memo(); Roberto, 1 Dec 2026:
//    he resolves the doubtful ones, not the sellers); a case leaves it once the mail is logged, dismissed
//    (predeparture_dismiss) or the trip has started. Arrivals closer than PREDEP_AUTO_MIN_DAYS (booked late) too;
//  - agencies with agencies.predep_auto_off (they send their own documents) are skipped.
// Shadow until includes/config.php has define('PREDEP_AUTO_LIVE', true): nothing sent, no list — a daily memo
// for Roberto lists what would have happened (ext_key predep-auto-shadow).

const PREDEP_AUTO_DAYS     = 30;           // the window opens this many days before arrival
const PREDEP_AUTO_MIN_DAYS = 21;           // closer than this: to Roberto's list (late booking / launch backlog)
const PREDEP_AUTO_LANGS    = ['it', 'en']; // fr / es programs go to Roberto's list
const PREDEP_AUTO_MAX      = 25;           // mails per run; the rest the next day
const PREDEP_AUTO_PAUSE    = 4;            // seconds between two mails: BlueHost (25 processes) refuses mail() in a burst (23 Dec 2026)
const PREDEP_AUTO_HOUR     = 7;            // EAT
const PREDEP_SHADOW_MEMO   = 'predep-auto-shadow';
const PREDEP_TODO_MEMO     = 'predep-todo';
const PREDEP_COUNTRY_NAMES = ['tz' => 'Tanzania', 'znz' => 'Zanzibar', 'ke' => 'Kenya'];

function predep_auto_live(): bool {
    return defined('PREDEP_AUTO_LIVE') && PREDEP_AUTO_LIVE;
}

/** Lazy schema (also migrations/092_predeparture_auto.sql): table predep_auto + agencies.predep_auto_off. Never throws. */
function predep_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS predep_auto (
            request_id INT NOT NULL PRIMARY KEY,
            outcome    VARCHAR(20) NOT NULL,
            reasons    VARCHAR(500) NULL,
            lang       VARCHAR(5) NULL,
            countries  VARCHAR(20) NULL,
            recipients VARCHAR(255) NULL,
            arrival    DATE NULL,
            live       TINYINT(1) NOT NULL DEFAULT 0,
            memo_id    INT NULL,
            decided_at DATETIME NOT NULL,
            closed_at  DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) { error_log('predep_schema table: ' . $e->getMessage()); }
    try {
        $st = $pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                           AND TABLE_NAME = 'agencies' AND COLUMN_NAME = 'predep_auto_off'");
        if (!(int)$st->fetchColumn()) $pdo->exec("ALTER TABLE agencies ADD COLUMN predep_auto_off TINYINT(1) NOT NULL DEFAULT 0");
    } catch (Throwable $e) { error_log('predep_schema agencies: ' . $e->getMessage()); }
}

/** Is the automatic travel info off for this agency? */
function predep_agency_off(PDO $pdo, int $agencyId): bool {
    if ($agencyId <= 0) return false;
    predep_schema($pdo);
    try {
        $st = $pdo->prepare("SELECT predep_auto_off FROM agencies WHERE id = ?");
        $st->execute([$agencyId]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) { return false; }
}

/**
 * Agencies page / Agent API update_agency: switch the automatic travel info off (true) or back on for agency $id.
 * → ['ok', 'error', 'changes' => ['predep_auto_off' => {from, to}] | []]
 */
function predep_agency_set(PDO $pdo, int $agencyId, bool $off, bool $dryRun = false): array {
    predep_schema($pdo);
    $st = $pdo->prepare("SELECT predep_auto_off FROM agencies WHERE id = ?");
    $st->execute([$agencyId]);
    $cur = $st->fetchColumn();
    if ($cur === false) return ['ok' => false, 'error' => 'Agency ' . $agencyId . ' not found.', 'changes' => []];
    if ((bool)$cur === $off) return ['ok' => true, 'error' => null, 'changes' => []];
    if (!$dryRun) $pdo->prepare("UPDATE agencies SET predep_auto_off = ? WHERE id = ?")->execute([$off ? 1 : 0, $agencyId]);
    return ['ok' => true, 'error' => null, 'changes' => ['predep_auto_off' => ['from' => (bool)$cur, 'to' => $off]]];
}

/**
 * What the automatic run does with one due request (a predep_due() row): ['action' => 'send' | 'review' (Roberto decides) | 'skip',
 * 'reasons' => [why not automatic], 'lang', 'countries', 'audience', 'to', 'name', 'sender' (user row | null), 'days' (to arrival)].
 */
function predep_auto_plan(PDO $pdo, array $r): array {
    $start = $r['start_date_parsed'] ?? predep_start_date($r);
    $days  = $start ? (int)round((strtotime($start) - strtotime(date('Y-m-d'))) / 86400) : null;
    $def   = $r['defaults'] ?? predep_defaults($pdo, $r);
    $rec   = predep_recipient($pdo, $r);
    $plan  = ['action' => 'send', 'reasons' => [], 'lang' => $def['lang'], 'countries' => $def['countries'],
              'audience' => $rec['audience'], 'to' => $rec['to'], 'name' => $rec['name'],
              'sender' => predep_sender($pdo, $r['agent_id'] ?? null), 'days' => $days];
    $names = fn(array $cs) => implode(' + ', array_map(fn($c) => PREDEP_COUNTRY_NAMES[$c] ?? $c, $cs));

    if ($rec['audience'] === 'agency' && predep_agency_off($pdo, (int)($r['agency_id'] ?? 0))) {
        return array_merge($plan, ['action' => 'skip', 'reasons' => ['the agency sends its own travel information (Agencies: no automatic travel info)']]);
    }
    $why = [];
    if (trim((string)($r['group_folder'] ?? '')) !== '') $why[] = 'group booking: decide who gets it (the agency once for the group, or each participant)';
    $ps = folder_payment_status($r);
    if (in_array($ps, ['Progress', 'Provisional'], true)) $why[] = 'the folder is still _' . strtoupper($ps);
    if ($days !== null && $days < PREDEP_AUTO_MIN_DAYS) $why[] = 'arrival in ' . $days . ' days: check whether the client already has the information';
    if (empty($def['program_id'])) {
        $why[] = 'no ITI program linked: language and countries are a guess (' . strtoupper($def['lang']) . ', ' . $names($def['countries']) . ')';
    } else {
        if ($def['lang_from'] !== 'iti') $why[] = 'the ITI program has no display language';
        elseif (!in_array($def['lang'], PREDEP_AUTO_LANGS, true)) $why[] = 'program language ' . strtoupper($def['lang']) . ': check the text before sending';
        if ($def['countries_from'] !== 'days') {
            $why[] = 'the ITI program days have no lodges / destinations: countries are a guess (' . $names($def['countries']) . ')';
        } else {
            $extra = array_diff(array_intersect($def['words'], ['znz', 'ke']), $def['countries']);
            if ($extra) $why[] = 'the folder / title mentions ' . $names($extra) . ' but the program days do not: check the countries';
            if ($def['days_unknown'] > 0) $why[] = $def['days_unknown'] . ' program day(s) without lodge / destination: check the countries';
        }
    }
    if (!$rec['to']) $why[] = $rec['audience'] === 'agency' ? 'no email for the agency / consultant' : 'the request has no valid email';
    if (!$plan['sender']) $why[] = 'the seller of the request has no Hub user with an email';
    if ($why) $plan = array_merge($plan, ['action' => 'review', 'reasons' => $why]);
    return $plan;
}

function predep_hub_url(string $path): string {
    return 'https://hub.savannahexplorers.com/modules/leads/' . ltrim($path, '/');
}

/**
 * The cases to decide by hand, one memo on Roberto's board (ext_key PREDEP_TODO_MEMO, rewritten every run; Roberto,
 * 1 Dec 2026: he resolves the doubtful ones, the sellers get nothing). A case leaves the list when its travel info is
 * logged as sent (Booked → ✈ Travel info, Agent API predeparture_email), when it is dismissed (predeparture_dismiss:
 * sent outside the Hub / not needed) or once the trip has started. No case left → the memo is closed.
 * → ['open' => n, 'closed' => n (cases that left the list this run), 'memo' => id | 0]
 */
function predep_todo_memo(PDO $pdo): array {
    require_once __DIR__ . '/folder_link_service.php';
    $res = ['open' => 0, 'closed' => 0, 'memo' => 0];
    $done = $pdo->query("SELECT p.request_id FROM predep_auto p WHERE p.outcome = 'review' AND p.live = 1 AND p.closed_at IS NULL
                           AND (p.arrival < CURDATE() OR EXISTS (SELECT 1 FROM request_notes rn WHERE rn.request_id = p.request_id AND "
                         . predep_note_sql($pdo) . "))")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($done as $rid) {
        $pdo->prepare("UPDATE predep_auto SET closed_at = NOW() WHERE request_id = ?")->execute([(int)$rid]);
        $res['closed']++;
    }
    $rows = $pdo->query("SELECT p.*, r.customer_name, r.practice_code, a.name AS agent_name
                           FROM predep_auto p JOIN requests r ON r.id = p.request_id LEFT JOIN agents a ON a.id = r.agent_id
                          WHERE p.outcome = 'review' AND p.live = 1 AND p.closed_at IS NULL ORDER BY p.arrival, p.request_id")->fetchAll(PDO::FETCH_ASSOC);
    $res['open'] = count($rows);
    if (!$rows) {
        fl_memo_close($pdo, PREDEP_TODO_MEMO, 'No travel info left to decide');
        return $res;
    }
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
    $html = '<p>Travel info (Jambo, visa, NIC / ZIC, Ebola form) not sent automatically: send it from '
          . '<a href="' . $e(predep_hub_url('booked.php')) . '">Leads → Booked</a> → ✈ Travel info (check language, countries and '
          . 'recipient), or ask Cowork. Already sent outside the Hub / not needed → Cowork <code>predeparture_dismiss</code>. '
          . 'An agency that sends its own → Agencies: "No auto travel info". A case leaves this list by itself once sent.</p><ul>';
    foreach ($rows as $p) {
        $days = $p['arrival'] ? (int)round((strtotime($p['arrival']) - strtotime(date('Y-m-d'))) / 86400) : null;
        $html .= '<li><a href="' . $e(predep_hub_url('request_view.php?id=' . (int)$p['request_id'])) . '">' . $e($p['customer_name']) . '</a>'
               . ' — arrival ' . $e($p['arrival'] ? date('d M', strtotime($p['arrival'])) : '?') . ($days !== null ? ' (' . $days . ' d)' : '')
               . ', ' . $e($p['agent_name'] ?: '—') . ', proposed ' . $e(strtoupper((string)$p['lang'])) . ' ' . $e(str_replace(',', '+', (string)$p['countries']))
               . ', to ' . $e($p['recipients'] ?: '—')
               . '<br><small>' . $e($p['practice_code']) . ' · ' . $e(str_replace(' | ', ' · ', (string)$p['reasons'])) . '</small></li>';
    }
    $html .= '</ul>';
    $res['memo'] = fl_memo_upsert($pdo, PREDEP_TODO_MEMO, 'Travel info to decide: ' . count($rows), $html, null, 'normal', 'travel-info');
    return $res;
}

/**
 * Agent API predeparture_dismiss: a case of the list needs no mail from the Hub (sent outside it, not needed). Logged
 * with the reason; the list is rewritten. → ['ok', 'error', 'open' (cases left)]
 */
function predep_dismiss(PDO $pdo, int $requestId, string $reason): array {
    predep_schema($pdo);
    $st = $pdo->prepare("SELECT outcome, closed_at, reasons FROM predep_auto WHERE request_id = ? AND live = 1");
    $st->execute([$requestId]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p || $p['outcome'] !== 'review') return ['ok' => false, 'error' => 'Request ' . $requestId . ' is not in the travel-info list to decide.', 'open' => null];
    if ($p['closed_at']) return ['ok' => true, 'error' => null, 'open' => predep_todo_memo($pdo)['open'], 'unchanged' => true];
    $pdo->prepare("UPDATE predep_auto SET outcome = 'dismissed', closed_at = NOW(), reasons = ? WHERE request_id = ?")
        ->execute([mb_substr('dismissed: ' . trim($reason) . ' | ' . $p['reasons'], 0, 500), $requestId]);
    return ['ok' => true, 'error' => null, 'open' => predep_todo_memo($pdo)['open']];
}

/**
 * The daily automatic run. $live false = test mode (decisions logged with live = 0, nothing sent, no list; a memo
 * for Roberto lists every due trip). $write false = plan only, nothing written (Agent API dry run).
 * → ['live', 'due', 'sent' => [ids], 'review' => [ids], 'skipped' => [ids], 'failed' => [ids], 'held' => n (over
 *    PREDEP_AUTO_MAX), 'closed' => n (cases that left Roberto's list), 'items' => [one per due trip]]
 */
function predep_auto_run(PDO $pdo, bool $live, bool $write = true): array {
    predep_schema($pdo);
    $out = ['live' => $live, 'due' => 0, 'sent' => [], 'review' => [], 'skipped' => [], 'failed' => [], 'held' => 0, 'closed' => 0, 'items' => []];

    $done = [];
    foreach ($pdo->query("SELECT request_id, live FROM predep_auto")->fetchAll(PDO::FETCH_ASSOC) as $p) $done[(int)$p['request_id']] = (int)$p['live'];
    $due = predep_due($pdo, PREDEP_AUTO_DAYS, true);
    $out['due'] = count($due);
    $sends = 0;
    foreach ($due as $r) {
        $rid  = (int)$r['id'];
        $plan = predep_auto_plan($pdo, $r);
        $item = ['request_id' => $rid, 'customer_name' => $r['customer_name'], 'folder' => $r['practice_code'], 'arrival' => $r['start_date_parsed'],
                 'days' => $plan['days'], 'action' => $plan['action'], 'reasons' => $plan['reasons'], 'audience' => $plan['audience'],
                 'lang' => $plan['lang'], 'countries' => $plan['countries'], 'to' => $plan['to'], 'greeting_name' => $plan['name'],
                 'from' => $plan['sender']['email'] ?? null,
                 // A live decision is final; a test decision only blocks other test runs.
                 'already_decided' => isset($done[$rid]) && ($done[$rid] === 1 || !$live)];
        $out['items'][] = $item;
        if ($item['already_decided'] || !$write) continue;

        $outcome = ['send' => 'sent', 'review' => 'review', 'skip' => 'skipped'][$plan['action']];
        $memo = null;
        if ($live) {
            if ($outcome === 'sent') {
                if ($sends >= PREDEP_AUTO_MAX) { $out['held']++; continue; }
                if ($sends > 0) sleep(PREDEP_AUTO_PAUSE);
                $mail = predep_build($r, $plan['lang'], $plan['countries'], $r['start_date_parsed'], ['audience' => $plan['audience'], 'name' => $plan['name']]);
                $res  = predep_send($pdo, $r, $plan['to'], $mail['subject'], $mail['body'], null);
                $sends++;
                if (!$res['ok']) {   // sent ones show in the request history through their request_notes row
                    $outcome = 'review';
                    $plan['reasons'][] = 'automatic send failed: ' . $res['msg'];
                    $out['failed'][] = $rid;
                }
            }
        }
        $logged = $live ? $outcome : ['sent' => 'would_send', 'review' => 'would_review', 'skipped' => 'would_skip'][$outcome];
        $pdo->prepare("REPLACE INTO predep_auto (request_id, outcome, reasons, lang, countries, recipients, arrival, live, memo_id, decided_at, closed_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NULL)")
            ->execute([$rid, $logged, mb_substr(implode(' | ', $plan['reasons']), 0, 500), $plan['lang'], implode(',', $plan['countries']),
                       mb_substr(implode(', ', $plan['to']), 0, 255), $r['start_date_parsed'], $live ? 1 : 0, $memo]);
        $out[$outcome === 'skipped' ? 'skipped' : $outcome][] = $rid;
    }
    if ($write) {
        if ($live) $out['closed'] = predep_todo_memo($pdo)['closed'];
        else predep_shadow_memo($pdo, $out);
    }
    return $out;
}

/** Test mode: one memo for Roberto with what the automatic run would do for every trip in the window (rewritten daily). */
function predep_shadow_memo(PDO $pdo, array $run): void {
    require_once __DIR__ . '/folder_link_service.php';
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
    $label = ['send' => 'Would send automatically', 'review' => 'Would go to your list', 'skip' => 'Skipped (agency sends its own)'];
    $html = '<p>Automatic travel info is in <b>test mode</b> (PREDEP_AUTO_LIVE off): nothing was sent. Trips arriving in the next '
          . PREDEP_AUTO_DAYS . ' days without travel info, ' . date('d M Y') . ':</p>';
    if (!$run['items']) $html .= '<p>None.</p>';
    $count = ['send' => 0, 'review' => 0, 'skip' => 0];
    foreach (['send', 'review', 'skip'] as $a) {
        $rows = array_filter($run['items'], fn($i) => $i['action'] === $a);
        $count[$a] = count($rows);
        if (!$rows) continue;
        $html .= '<p><b>' . $label[$a] . ' (' . count($rows) . ')</b></p><ul>';
        foreach ($rows as $i) {
            $html .= '<li><a href="' . $e(predep_hub_url('request_view.php?id=' . $i['request_id'])) . '">' . $e($i['customer_name']) . '</a> — arrival '
                   . $e($i['arrival'] ? date('d M', strtotime($i['arrival'])) : '?') . ' (' . (int)$i['days'] . ' d), ' . $e($i['audience']) . ', '
                   . $e(strtoupper($i['lang'])) . ' ' . $e(implode('+', $i['countries'])) . ', to ' . $e(implode(', ', $i['to']) ?: '—')
                   . ($i['greeting_name'] !== '' ? ' ("' . $e($i['greeting_name']) . '")' : '') . ', from ' . $e($i['from'] ?: '—');
            if ($i['reasons']) $html .= '<br><small>' . $e(implode(' · ', $i['reasons'])) . '</small>';
            $html .= '</li>';
        }
        $html .= '</ul>';
    }
    fl_memo_upsert($pdo, PREDEP_SHADOW_MEMO, 'Automatic travel info (test): ' . $count['send'] . ' would be sent, ' . $count['review'] . ' for you',
                   $html, null, 'low', 'travel-info');
}

/** predeparture_cron.php: once a day, first call after PREDEP_AUTO_HOUR EAT (ck_meta 'predep_auto_last'). One log line. */
function predep_cron(PDO $pdo, bool $force = false): string {
    $pdo->exec("CREATE TABLE IF NOT EXISTS ck_meta (k VARCHAR(40) PRIMARY KEY, v VARCHAR(255) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!$force) {
        if ((int)date('G') < PREDEP_AUTO_HOUR) return 'travel info: not yet (before ' . PREDEP_AUTO_HOUR . ':00)';
        $st = $pdo->prepare("SELECT v FROM ck_meta WHERE k = 'predep_auto_last'");
        $st->execute();
        if ($st->fetchColumn() === date('Y-m-d')) return 'travel info: already run today';
    }
    $pdo->prepare("INSERT INTO ck_meta (k, v) VALUES ('predep_auto_last', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([date('Y-m-d')]);
    $live = predep_auto_live();
    $r = predep_auto_run($pdo, $live);
    return 'travel info ' . ($live ? 'LIVE' : 'test') . ': ' . $r['due'] . ' due, ' . count($r['sent']) . ($live ? ' sent' : ' would send')
         . ', ' . count($r['review']) . ' to decide, ' . count($r['skipped']) . ' skipped'
         . ($r['failed'] ? ', ' . count($r['failed']) . ' failed' : '') . ($r['held'] ? ', ' . $r['held'] . ' held to tomorrow' : '')
         . ($live ? ', ' . $r['closed'] . ' left the list' : '');
}

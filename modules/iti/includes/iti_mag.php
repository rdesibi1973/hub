<?php
/**
 * iti_mag.php — the programme in the photo "magazine" layout: cover photo,
 * route map, stays overview, day by day with destination photos and lodge
 * cards, prices, included / not included, contacts, terms.
 *
 * Data from iti_doc_data() (iti_doc.php), the same for web, print
 * and PDF stay in step. Used by program_doc.php (internal preview) and itinerary.php (public link).
 * Printing (browser or headless Chrome) gives an A4 PDF: cover page, then sections.
 *
 * Keep PHP-7 style (no match / arrow functions / str_contains).
 */

/** Extra UI strings of this layout (on top of iti_doc_labels()). */
function iti_mag_labels(string $lang): array {
    $L = [
        'it' => ['ph_room' => 'Esempio di camera', 'ph_bathroom' => 'Bagno', 'ph_all' => 'Tutte le foto', 'ph_close' => 'Chiudi', 'ph_prev' => 'Foto precedente', 'ph_next' => 'Foto successiva',
                 'overview' => 'Il viaggio', 'facts' => 'In breve', 'route' => 'Il percorso', 'stays' => 'Le sistemazioni',
                 'days_nav' => 'Giorni', 'prices_nav' => 'Quote', 'info_nav' => 'Info', 'see_day' => 'vedi giorno',
                 'website' => 'Sito web', 'start' => 'Arrivo', 'end' => 'Partenza', 'km' => 'km in linea d\'aria',
                 'destinations' => 'Destinazioni', 'lodges' => 'Sistemazioni', 'online' => 'Itinerario digitale', 'online_btn' => 'Apri l’itinerario digitale',
                 'about_dest' => 'La destinazione', 'pdf' => 'Scarica PDF',
                 'adult' => 'adulto', 'adults' => 'adulti', 'child' => 'bambino', 'children' => 'bambini', 'dates' => 'Date', 'dates_ind' => 'date indicative',
                 'teen' => 'ragazzo', 'teens' => 'ragazzi', 'teen_age' => '(minori di 16 anni)', 'child_age' => '(minori di 12 anni)',
                 'months' => ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'],
                 'wdays' => ['dom', 'lun', 'mar', 'mer', 'gio', 'ven', 'sab']],
        'en' => ['ph_room' => 'Sample room', 'ph_bathroom' => 'Bathroom', 'ph_all' => 'All photos', 'ph_close' => 'Close', 'ph_prev' => 'Previous photo', 'ph_next' => 'Next photo',
                 'overview' => 'Your journey', 'facts' => 'At a glance', 'route' => 'The route', 'stays' => 'Where you stay',
                 'days_nav' => 'Days', 'prices_nav' => 'Rates', 'info_nav' => 'Info', 'see_day' => 'see day',
                 'website' => 'Website', 'start' => 'Arrival', 'end' => 'Departure', 'km' => 'km as the crow flies',
                 'destinations' => 'Destinations', 'lodges' => 'Accommodation', 'online' => 'Digital itinerary', 'online_btn' => 'Open the digital itinerary',
                 'about_dest' => 'The destination', 'pdf' => 'Download PDF',
                 'adult' => 'adult', 'adults' => 'adults', 'child' => 'child', 'children' => 'children', 'dates' => 'Dates', 'dates_ind' => 'indicative dates',
                 'teen' => 'teenager', 'teens' => 'teenagers', 'teen_age' => '(under 16)', 'child_age' => '(under 12)',
                 'months' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
                 'wdays' => ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']],
        'fr' => ['ph_room' => 'Exemple de chambre', 'ph_bathroom' => 'Salle de bain', 'ph_all' => 'Toutes les photos', 'ph_close' => 'Fermer', 'ph_prev' => 'Photo précédente', 'ph_next' => 'Photo suivante',
                 'overview' => 'Votre voyage', 'facts' => 'En bref', 'route' => 'L\'itinéraire', 'stays' => 'Vos hébergements',
                 'days_nav' => 'Jours', 'prices_nav' => 'Tarifs', 'info_nav' => 'Infos', 'see_day' => 'voir jour',
                 'website' => 'Site web', 'start' => 'Arrivée', 'end' => 'Départ', 'km' => 'km à vol d\'oiseau',
                 'destinations' => 'Destinations', 'lodges' => 'Hébergements', 'online' => 'Itinéraire numérique', 'online_btn' => 'Ouvrir l’itinéraire numérique',
                 'about_dest' => 'La destination', 'pdf' => 'Télécharger le PDF',
                 'adult' => 'adulte', 'adults' => 'adultes', 'child' => 'enfant', 'children' => 'enfants', 'dates' => 'Dates', 'dates_ind' => 'dates indicatives',
                 'teen' => 'adolescent', 'teens' => 'adolescents', 'teen_age' => '(moins de 16 ans)', 'child_age' => '(moins de 12 ans)',
                 'months' => ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'],
                 'wdays' => ['dim', 'lun', 'mar', 'mer', 'jeu', 'ven', 'sam']],
        'es' => ['ph_room' => 'Ejemplo de habitación', 'ph_bathroom' => 'Baño', 'ph_all' => 'Todas las fotos', 'ph_close' => 'Cerrar', 'ph_prev' => 'Foto anterior', 'ph_next' => 'Foto siguiente',
                 'overview' => 'Tu viaje', 'facts' => 'En breve', 'route' => 'El recorrido', 'stays' => 'Alojamientos',
                 'days_nav' => 'Días', 'prices_nav' => 'Precios', 'info_nav' => 'Info', 'see_day' => 'ver día',
                 'website' => 'Sitio web', 'start' => 'Llegada', 'end' => 'Salida', 'km' => 'km en línea recta',
                 'destinations' => 'Destinos', 'lodges' => 'Alojamientos', 'online' => 'Itinerario digital', 'online_btn' => 'Abrir el itinerario digital',
                 'about_dest' => 'El destino', 'pdf' => 'Descargar PDF',
                 'adult' => 'adulto', 'adults' => 'adultos', 'child' => 'niño', 'children' => 'niños', 'dates' => 'Fechas', 'dates_ind' => 'fechas orientativas',
                 'teen' => 'adolescente', 'teens' => 'adolescentes', 'teen_age' => '(menos de 16 años)', 'child_age' => '(menos de 12 años)',
                 'months' => ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'],
                 'wdays' => ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb']],
        'de' => ['ph_room' => 'Zimmerbeispiel', 'ph_bathroom' => 'Badezimmer', 'ph_all' => 'Alle Fotos', 'ph_close' => 'Schließen', 'ph_prev' => 'Vorheriges Foto', 'ph_next' => 'Nächstes Foto',
                 'overview' => 'Ihre Reise', 'facts' => 'Auf einen Blick', 'route' => 'Die Route', 'stays' => 'Ihre Unterkünfte',
                 'days_nav' => 'Tage', 'prices_nav' => 'Preise', 'info_nav' => 'Infos', 'see_day' => 'siehe Tag',
                 'website' => 'Webseite', 'start' => 'Ankunft', 'end' => 'Abreise', 'km' => 'km Luftlinie',
                 'destinations' => 'Reiseziele', 'lodges' => 'Unterkünfte', 'online' => 'Digitale Reiseroute', 'online_btn' => 'Digitale Reiseroute öffnen',
                 'about_dest' => 'Das Reiseziel', 'pdf' => 'PDF herunterladen',
                 'adult' => 'Erwachsener', 'adults' => 'Erwachsene', 'child' => 'Kind', 'children' => 'Kinder', 'dates' => 'Reisedaten', 'dates_ind' => 'voraussichtliche Daten',
                 'teen' => 'Jugendlicher', 'teens' => 'Jugendliche', 'teen_age' => '(unter 16)', 'child_age' => '(unter 12)',
                 'months' => ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'],
                 'wdays' => ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa']],
    ];
    return isset($L[$lang]) ? $L[$lang] : $L['en'];
}

/**
 * Consecutive nights in the same lodge (and room) → one stay row (first day, nights, photo, …).
 * With $T (client documents) 'meals' = the meals served at the lodge (iti_doc_stay_meals()), '' for a
 * free-text hotel booked by the agency; without it (guide sheet) the first day's meals.
 */
function iti_mag_stays(array $days, ?array $T = null): array {
    $stays = []; $prevKey = ''; $prevN = -1;
    foreach ($days as $d) {
        if ($d['lodge'] === '') { $prevKey = ''; continue; }
        $room = isset($d['room']) ? $d['room'] : '';
        $key = ($d['lodge_key'] !== '' ? $d['lodge_key'] : $d['lodge']) . '|' . $room;
        if ($stays && $key === $prevKey && $d['n'] === $prevN + 1) {
            $stays[count($stays) - 1]['nights']++;
        } else {
            $stays[] = ['day' => $d['n'], 'lodge' => $d['lodge'], 'dest' => $d['lodge_area'] ?? '', 'nights' => 1, 'room' => $room,
                        'meals' => !empty($d['own_arrangement']) ? '' : $d['meals'], 'photo' => $d['lodge_photos'] ? $d['lodge_photos'][0] : ''];
        }
        $prevKey = $key; $prevN = $d['n'];
    }
    if ($T !== null) {
        $byN = [];
        foreach ($days as $d) $byN[$d['n']] = $d;
        foreach ($stays as &$s) {
            // Own arrangement (flag, iti_oa_day()) or a free-text hotel: booked by the agency, no meals shown.
            $s['meals'] = !empty($byN[$s['day']]['own_arrangement']) || strpos($byN[$s['day']]['lodge_key'], 'C') === 0 ? '' : iti_doc_stay_meals($byN, $s['day'], $s['nights'], $T);
        }
        unset($s);
    }
    // A later stay in the same lodge reuses the photo found on the first one.
    $photo = [];
    foreach ($stays as $s) if ($s['photo'] !== '' && !isset($photo[$s['lodge']])) $photo[$s['lodge']] = $s['photo'];
    foreach ($stays as &$s) if ($s['photo'] === '' && isset($photo[$s['lodge']])) $s['photo'] = $photo[$s['lodge']];
    unset($s);
    return $stays;
}

/**
 * Day by day for the client document: consecutive days in the same hotel of a "beach / relax
 * stay" destination (Zanzibar, Pemba, Mafia… — iti_destinations.is_beach_stay) become one block
 * when the later days have the same room and no flight or transfer. The arrival day stays on its
 * own (flight / transfer, check-in), and so does the departure day: the block starts on the
 * first full day in the hotel. The block keeps that day's text and photo and shows the meals of
 * most of its days.
 * The later days' texts follow: a text repeated on several days ("relax on the beach") once, a
 * text of one day only (an excursion) with its date ("gio 12 marzo: …"); a later day's activities
 * get their date too. A block has 'n_to' / 'date_to'; a single day has neither.
 */
function iti_mag_compact_days(array $days, array $T, array $M): array {
    $out = []; $extra = []; $meals = [];   // per block: [when, text] of the later days; meals → days
    $open = []; $prevKey = null;           // $open[i]: block i can take the next days (a full day in the hotel, not the arrival)
    foreach ($days as $d) {
        $i = count($out) - 1;
        $last = $i >= 0 ? $out[$i] : null;
        $key = $d['lodge_key'] !== '' ? $d['lodge_key'] : $d['lodge'];
        $stayDay = !empty($d['beach']) && $d['lodge'] !== '' && $key === $prevKey   // same hotel as the night before
                && empty($d['flights']) && empty($d['transfers']);
        $prevKey = $key;
        $join = $last && !empty($open[$i]) && !empty($d['beach']) && $d['lodge'] !== ''
             && $key === ($last['lodge_key'] !== '' ? $last['lodge_key'] : $last['lodge'])
             && $d['n'] === (isset($last['n_to']) ? $last['n_to'] : $last['n']) + 1
             && ($d['room'] ?? '') === ($last['room'] ?? '')
             && empty($d['flights']) && empty($d['transfers']);
        if (!$join) { $out[] = $d; $meals[count($out) - 1] = [$d['meals'] => 1]; $open[count($out) - 1] = $stayDay; continue; }
        $meals[$i][$d['meals']] = ($meals[$i][$d['meals']] ?? 0) + 1;
        $when = !empty($d['date']) ? iti_mag_date($d['date'], $M, false, true) : $T['day'] . ' ' . $d['n'];
        $txt = trim((string)$d['narrative']);
        if ($txt !== '') $extra[$i][] = [$when, $txt];
        foreach ($d['activities'] as $a) {
            if (!in_array($a, $out[$i]['activities'], true)) $out[$i]['activities'][] = $a . ' (' . $when . ')';
        }
        $out[$i]['n_to'] = $d['n'];
        $out[$i]['date_to'] = $d['date'] ?? null;
        if (!empty($d['tip_note'])) $out[$i]['tip_note'] = $d['tip_note'];   // the tip note stays at the end of the block
    }
    foreach ($out as $i => $b) {   // a block shows the meals of most of its days (the arrival day often differs)
        if (!empty($b['n_to'])) { arsort($meals[$i]); $out[$i]['meals'] = (string)key($meals[$i]); }
    }
    foreach ($extra as $i => $rows) {
        $first = trim((string)$out[$i]['narrative']);
        $count = [];
        foreach ($rows as $r) $count[$r[1]] = ($count[$r[1]] ?? 0) + 1;
        $paras = $first !== '' ? [$first] : [];
        $done = [$first => true];
        foreach ($rows as $r) {
            if (isset($done[$r[1]])) continue;
            $done[$r[1]] = true;
            $paras[] = $count[$r[1]] > 1 ? $r[1] : $r[0] . ': ' . $r[1];
        }
        $out[$i]['narrative'] = implode("\n\n", $paras);
    }
    return $out;
}

/** Day-head kicker: "Giorno · gio 12 marzo", or "Giorni · gio 12 marzo – dom 15 marzo" for a block. */
function iti_mag_day_kicker(array $d, array $T, array $M): string {
    if (empty($d['n_to'])) return $T['day'] . (!empty($d['date']) ? ' · ' . iti_mag_date($d['date'], $M, false, true) : '');
    $s = function_exists('mb_convert_case') ? mb_convert_case($T['days'], MB_CASE_TITLE, 'UTF-8') : ucfirst($T['days']);
    if (!empty($d['date']) && !empty($d['date_to'])) $s .= ' · ' . iti_mag_date($d['date'], $M, false, true) . ' – ' . iti_mag_date($d['date_to'], $M, false, true);
    return $s;
}

/** Stay row kicker: "Giorno 3" for one night, "Giorni 3–7" for several. */
function iti_mag_stay_kicker(array $st, array $T): string {
    if ($st['nights'] <= 1) return $T['day'] . ' ' . $st['day'];
    $days = function_exists('mb_convert_case') ? mb_convert_case($T['days'], MB_CASE_TITLE, 'UTF-8') : ucfirst($T['days']);
    return $days . ' ' . $st['day'] . '–' . ($st['day'] + $st['nights'] - 1);
}

/** Day number(s) of the day head: "9", or "9–12" for a block. */
function iti_mag_day_no(array $d): string {
    return (string)(int)$d['n'] . (!empty($d['n_to']) ? '–' . (int)$d['n_to'] : '');
}

/** "2027-03-12" → "12 marzo 2027" ($year) / "gio 12 marzo" ($wday). */
function iti_mag_date(string $ymd, array $M, bool $year = true, bool $wday = false): string {
    $t = strtotime($ymd);
    if (!$t) return '';
    return ($wday ? $M['wdays'][(int)date('w', $t)] . ' ' : '') . (int)date('j', $t) . ' ' . $M['months'][(int)date('n', $t) - 1] . ($year ? ' ' . date('Y', $t) : '');
}

/** Travel dates of the cover: "12 – 17 marzo 2027" (or across months / years), "… (date indicative)" when not final. */
function iti_mag_date_range(array $D, array $M): string {
    $days = $D['days'];
    $ind = !empty($D['indicative_range']);
    if ($ind) {
        list($a, $b) = $D['indicative_range'];
    } elseif ($days && !empty($days[0]['date'])) {
        $a = $days[0]['date']; $b = $days[count($days) - 1]['date'];
    } else {
        return '';
    }
    if (substr($a, 0, 7) === substr($b, 0, 7)) $s = (int)substr($a, 8) . ' – ' . iti_mag_date($b, $M);
    elseif (substr($a, 0, 4) === substr($b, 0, 4)) $s = iti_mag_date($a, $M, false) . ' – ' . iti_mag_date($b, $M);
    else $s = iti_mag_date($a, $M) . ' – ' . iti_mag_date($b, $M);
    return $ind ? $s . ' (' . $M['dates_ind'] . ')' : $s;
}

/** Participants line: the free wording if there is one, else "2 adulti · 1 ragazzo (minori di 16 anni) · 1 bambino (minori di 12 anni)" for personal programmes ('' for samples and with pax_open). */
function iti_mag_pax(array $D, array $M): string {
    if (!empty($D['pax_label'])) return (string)$D['pax_label'];
    $p = $D['program'];
    if (($p['program_type'] ?? '') !== 'personal' || !empty($p['pax_open'])) return '';
    $a = (int)($p['pax_adults'] ?? 0); $t = (int)($p['pax_teens'] ?? 0); $c = (int)($p['pax_children'] ?? 0);
    $out = [];
    if ($a) $out[] = $a . ' ' . ($a === 1 ? $M['adult'] : $M['adults']);
    if ($t) $out[] = $t . ' ' . ($t === 1 ? $M['teen'] : $M['teens']) . ' ' . $M['teen_age'];
    if ($c) $out[] = $c . ' ' . ($c === 1 ? $M['child'] : $M['children']) . ' ' . $M['child_age'];
    return implode(' · ', $out);
}

/** Accommodation summary: ["Mdonya Old River Camp · 5 notti", …] in stay order (nights added up per lodge). */
function iti_mag_lodge_nights(array $stays, array $T): array {
    $n = [];
    foreach ($stays as $s) $n[$s['lodge']] = ($n[$s['lodge']] ?? 0) + $s['nights'];
    $out = [];
    foreach ($n as $lodge => $k) $out[] = $lodge . ' · ' . $k . ' ' . ($k === 1 ? $T['night1'] : $T['nights']);
    return $out;
}

/** Caption of a lodge photo: "Esempio di camera" (a room of the lodge, not necessarily the booked category), "Bagno"; else ''. */
function iti_mag_photo_caption(array $ph, array $M): string {
    return isset($M['ph_' . $ph['kind']]) && in_array($ph['kind'], ['room', 'bathroom'], true) ? $M['ph_' . $ph['kind']] : '';
}

/** Cover photo: the destination where most days are spent, else the first lodge photo. */
function iti_mag_cover(array $D): string {
    if (!empty($D['program']['cover_photo'])) return (string)$D['program']['cover_photo'];
    if (!empty($D['cover'])) return (string)$D['cover'];   // safari photo chosen by iti_doc_day_photos()
    $count = []; $photo = [];
    foreach ($D['days'] as $d) {
        if ($d['dest_photo'] === '') continue;
        $count[$d['dest']] = ($count[$d['dest']] ?? 0) + 1;
        $photo[$d['dest']] = $d['dest_photo'];
    }
    if ($count) { arsort($count); return $photo[key($count)]; }
    foreach ($D['days'] as $d) if ($d['lodge_photos']) return $d['lodge_photos'][0];
    return '';
}

/** Destinations in visiting order, without repeats ("Arusha · Tarangire · …"). */
function iti_mag_route_names(array $days): array {
    $out = [];
    foreach ($days as $d) {
        if ($d['dest'] !== '' && !in_array($d['dest'], $out, true)) $out[] = $d['dest'];
    }
    return $out;
}

/** Scoped CSS (class .mag). */
function iti_mag_css(): string {
    return '
.mag{--red:#B3241C;--ink:#231f1c;--mute:#6f675f;--line:#e6ddd0;--sand:#f6f0e6;--paper:#fffdf9;--ochre:#b5822f;
     font-variant-numeric:lining-nums;color:var(--ink);font-family:"Open Sans","Segoe UI",Roboto,Arial,sans-serif;font-size:15.5px;line-height:1.65;background:var(--paper);
     -webkit-print-color-adjust:exact;print-color-adjust:exact}
.mag *{box-sizing:border-box}
.mag img{max-width:100%;display:block}
.mag h1,.mag h2,.mag h3,.mag .mag-serif{font-family:"Cormorant Garamond",Georgia,serif;font-weight:600;letter-spacing:.005em}
.mag p{margin:0 0 .8em}
.mag a{color:var(--red)}
.mag-wrap{max-width:980px;margin:0 auto;padding:0 28px}
.mag-kicker{font-size:11.5px;letter-spacing:.3em;text-transform:uppercase;font-weight:700;color:var(--red)}

/* Cover */
.mag-cover{position:relative;min-height:88vh;display:flex;align-items:flex-end;color:#fff;background:#3b3128 center/cover no-repeat;overflow:hidden}
.mag-cover:before{content:"";position:absolute;inset:0;background:linear-gradient(180deg,rgba(0,0,0,.35) 0%,rgba(0,0,0,0) 30%,rgba(0,0,0,.15) 55%,rgba(0,0,0,.72) 100%)}
.mag-cover-logo{position:absolute;top:26px;left:28px;width:92px;height:92px;border-radius:50%;background:#fff;padding:3px;box-shadow:0 4px 18px rgba(0,0,0,.25)}
.mag-cover-in{position:relative;width:100%;max-width:980px;margin:0 auto;padding:0 28px 56px}
.mag-cover .mag-kicker{color:#fff;opacity:.9}
.mag-cover h1{font-size:68px;line-height:1;margin:.12em 0 .15em;text-shadow:0 2px 24px rgba(0,0,0,.35)}
.mag-cover-sub{font-size:19px;max-width:640px;margin:0 0 18px;opacity:.95}
.mag-cover-route{font-family:"Cormorant Garamond",Georgia,serif;font-size:22px;font-style:italic;margin:0 0 22px}
.mag-pills{display:flex;flex-wrap:wrap;gap:8px}
.mag-pill{font-size:12.5px;font-weight:600;letter-spacing:.04em;padding:6px 14px;border-radius:999px;background:rgba(255,255,255,.16);border:1px solid rgba(255,255,255,.45);backdrop-filter:blur(4px)}

/* Sticky section nav (screen only) */
.mag-nav{position:sticky;top:0;z-index:20;background:rgba(255,253,249,.94);backdrop-filter:blur(6px);border-bottom:1px solid var(--line)}
.mag-nav .mag-wrap{display:flex;gap:4px;align-items:center;overflow-x:auto;padding-top:8px;padding-bottom:8px;scrollbar-width:none}
.mag-nav a{flex:none;font-size:12.5px;font-weight:600;color:var(--ink);text-decoration:none;padding:5px 11px;border-radius:999px;white-space:nowrap}
.mag-nav a:hover{background:var(--sand)}
.mag-nav a.d{min-width:30px;text-align:center;padding:5px 8px;color:var(--mute)}
.mag-nav .sep{width:1px;height:18px;background:var(--line);margin:0 6px;flex:none}
.mag-nav .lbl{flex:none;font-size:10.5px;letter-spacing:.18em;text-transform:uppercase;font-weight:700;color:var(--mute);margin:0 2px 0 4px}

/* Sections */
.mag-sec{padding:64px 0 8px}
.mag-sec h2{font-size:42px;line-height:1.05;margin:.1em 0 .55em}
.mag-intro{display:grid;grid-template-columns:1.6fr 1fr;gap:44px;align-items:start}
.mag-intro-txt{font-size:16.5px}
.mag-intro-txt p:first-child:first-letter{font-family:"Cormorant Garamond",Georgia,serif;float:left;font-size:64px;line-height:.8;padding:6px 8px 0 0;color:var(--red)}
.mag-facts{background:var(--sand);border-radius:4px;padding:22px 24px}
.mag-facts dl{margin:10px 0 0;display:grid;grid-template-columns:auto 1fr;gap:10px 16px;font-size:14px}
.mag-facts dt{color:var(--mute)}
.mag-facts dd{margin:0;font-weight:600}

/* Map + legend */
.mag-route{display:grid;grid-template-columns:1.55fr 1fr;gap:28px;align-items:stretch}
.mag-map{height:440px;border-radius:4px;background:var(--sand);border:1px solid var(--line)}
.mag .leaflet-container img{max-width:none;display:inline}
.mag-legend{list-style:none;margin:0;padding:0;font-size:14px}
.mag-legend li{display:grid;grid-template-columns:34px 1fr;gap:10px;padding:9px 0;border-bottom:1px solid var(--line);align-items:center}
.mag-legend .n{width:28px;height:28px;border-radius:50%;background:var(--red);color:#fff;font-weight:700;font-size:13px;display:flex;align-items:center;justify-content:center}
.mag-legend .n.ap{background:var(--ink);font-size:14px}
.mag-legend small{display:block;color:var(--mute);font-size:12px}
.mag-pin{width:28px;height:28px;border-radius:50%;background:#B3241C;color:#fff;border:2px solid #fff;box-shadow:0 2px 6px rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;font:700 12px "Open Sans",Arial,sans-serif;white-space:nowrap}
.mag-pin.ap{background:#231f1c}
.mag-pin.wide{width:auto;min-width:28px;padding:0 8px;border-radius:14px}

/* Stays */
.mag-stays{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:18px}
.mag-stay{background:#fff;border:1px solid var(--line);border-radius:4px;overflow:hidden}
.mag-stay-img{display:block;width:100%;aspect-ratio:4/3;object-fit:cover;background:var(--sand)}
.mag-stay-b{padding:12px 14px 14px}
.mag-stay-day{font-size:11px;letter-spacing:.2em;text-transform:uppercase;color:var(--red);font-weight:700}
.mag-stay-name{font-family:"Cormorant Garamond",Georgia,serif;font-size:21px;font-weight:600;line-height:1.15;margin:3px 0 4px}
.mag-stay-meta{font-size:12.5px;color:var(--mute)}

/* Days */
.mag-day{padding:56px 0 8px;border-top:1px solid var(--line)}
.mag-day:first-of-type{border-top:0}
.mag-hero{position:relative;margin:0 0 26px;border-radius:4px;overflow:hidden;aspect-ratio:2/1;background:var(--sand)}
.mag-hero img{width:100%;height:100%;object-fit:cover;object-position:50% 30%}   /* animals / faces sit high in the frame */
.mag-hero figcaption{position:absolute;left:0;right:0;bottom:0;padding:44px 26px 18px;color:#fff;background:linear-gradient(180deg,rgba(0,0,0,0),rgba(0,0,0,.65))}
.mag-dayhead{display:grid;grid-template-columns:auto 1fr;gap:22px;align-items:end;margin:0 0 14px}
.mag-dayno{font-family:"Cormorant Garamond",Georgia,serif;font-size:84px;line-height:.78;color:var(--red);font-weight:600}
.mag-hero .mag-dayno{color:#fff}
.mag-dayno small{display:block;font-family:"Open Sans",Arial,sans-serif;font-size:11px;letter-spacing:.3em;text-transform:uppercase;font-weight:700;margin-bottom:8px}
.mag-day h3{font-size:36px;line-height:1.08;margin:0}
.mag-chips{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 20px}
.mag-chip{font-size:12.5px;padding:5px 12px;border-radius:999px;background:var(--sand);color:var(--ink)}
.mag-chip b{font-weight:700;color:var(--red);margin-right:4px}
.mag-daybody{display:grid;grid-template-columns:1.6fr 1fr;gap:40px}
.mag-daybody.solo{grid-template-columns:1fr;max-width:720px}
/* Short day text, long destination text: the destination goes below, full width, in two columns (no empty column). */
.mag-daybody.stack{grid-template-columns:1fr;gap:18px}
.mag-daybody.stack .mag-aside{border-left:0;border-top:2px solid var(--ochre);padding:14px 0 0;columns:2;column-gap:36px}
.mag-daybody.stack .mag-aside .mag-kicker,.mag-daybody.stack .mag-aside h4{column-span:all}
.mag-daybody.stack .mag-aside p{margin-top:0}
.mag-aside{font-size:14px;color:#4a433d;border-left:2px solid var(--ochre);padding-left:18px}
.mag-aside .mag-kicker{color:var(--ochre);margin-bottom:6px}
.mag-aside h4{font-family:"Cormorant Garamond",Georgia,serif;font-size:22px;margin:0 0 6px;font-weight:600;color:var(--ink)}
.mag-acts{margin:4px 0 0;font-size:14px}
.mag-acts b{font-size:11px;letter-spacing:.2em;text-transform:uppercase;color:var(--mute);margin-right:8px}

/* Lodge card: main photo, room and bathroom side by side above the text; a tap opens the gallery (iti_mag_gallery_js()) */
.mag-lodge{margin:26px 0 0;background:var(--sand);border-radius:4px;overflow:hidden}
.mag-lodge-ph{position:relative;display:grid;grid-template-columns:repeat(3,1fr);gap:3px}
.mag-lodge-ph a{position:relative;display:block;aspect-ratio:4/3;overflow:hidden;background:#d9cfbf;cursor:zoom-in}
.mag-lodge-ph img{width:100%;height:100%;object-fit:cover}
.mag-lodge-ph.two{grid-template-columns:1fr 1fr}
.mag-lodge-ph.two a{aspect-ratio:3/2}
.mag-lodge-ph span{position:absolute;left:0;bottom:0;padding:4px 11px;background:rgba(35,31,28,.72);color:#fff;font-size:12px;font-weight:600}
.mag-lodge-ph button{position:absolute;right:10px;top:10px;border:0;border-radius:999px;padding:6px 14px;background:rgba(255,253,249,.94);color:var(--ink);font:600 12.5px "Open Sans","Segoe UI",Arial,sans-serif;cursor:pointer;box-shadow:0 1px 6px rgba(0,0,0,.3)}
.mag-lodge-ph button:hover{color:var(--red)}
.mag-lodge.one{display:grid;grid-template-columns:1.1fr 1fr}
.mag-lodge.one .mag-lodge-ph{grid-template-columns:1fr}
.mag-lodge.one .mag-lodge-ph a{aspect-ratio:auto;min-height:280px;height:100%}
.mag-lodge.one .mag-lodge-ph img{position:absolute;inset:0}
/* Full-screen gallery */
.mag-gal{position:fixed;inset:0;z-index:2000;background:rgba(20,17,15,.95);color:#fff;display:flex;flex-direction:column;font-family:"Open Sans","Segoe UI",Arial,sans-serif;touch-action:pan-y pinch-zoom}
.mag-gal-top,.mag-gal-cap{flex:none;display:flex;align-items:center;gap:14px;padding:10px 16px;font-size:14px;min-height:48px}
.mag-gal-top b{font-family:"Cormorant Garamond",Georgia,serif;font-size:21px;font-weight:600;flex:1;line-height:1.1}
.mag-gal-cap{justify-content:center}
.mag-gal-pic{flex:1;min-height:0;display:flex;align-items:center;justify-content:center;padding:0 64px}
.mag-gal-pic img{max-width:100%;max-height:100%;object-fit:contain;transition:opacity .15s}
.mag-gal button{border:0;background:rgba(255,255,255,.14);color:#fff;width:44px;height:44px;border-radius:50%;font-size:22px;line-height:1;cursor:pointer;flex:none}
.mag-gal button:hover,.mag-gal button:focus-visible{background:rgba(255,255,255,.32)}
.mag-gal .prev,.mag-gal .next{position:absolute;top:50%;margin-top:-22px}
.mag-gal .prev{left:10px}.mag-gal .next{right:10px}
.mag-lodge-b{padding:22px 26px}
.mag-lodge-b h4{font-family:"Cormorant Garamond",Georgia,serif;font-size:28px;line-height:1.1;margin:4px 0 10px;font-weight:600}
.mag-lodge-b p{font-size:14px}
.mag-lodge-meta{font-size:12.5px;color:var(--mute);margin-top:6px}
.mag-again{margin:22px 0 0;padding:12px 16px;background:var(--sand);border-radius:4px;font-size:14px}
.mag-again b{font-family:"Cormorant Garamond",Georgia,serif;font-size:19px;font-weight:600}
/* Tip note on the last safari day: a quiet note, not a highlight. */
.mag-tip{margin:22px 0 0;padding:10px 16px;border-left:2px solid var(--line);font-size:13.5px;font-style:italic;color:var(--mute)}

/* Prices, lists, contacts, terms */
.mag table{width:100%;border-collapse:collapse;font-size:14.5px}
.mag th{text-align:left;font-size:11px;letter-spacing:.18em;text-transform:uppercase;color:var(--mute);font-weight:700;padding:8px 12px;border-bottom:2px solid var(--ink)}
.mag td{padding:11px 12px;border-bottom:1px solid var(--line)}
.mag td.num{font-family:"Cormorant Garamond",Georgia,serif;font-size:22px;font-weight:600;text-align:right;white-space:nowrap}
.mag-prices{display:grid;grid-template-columns:1fr 1fr;gap:40px;align-items:start}
.mag-notes{font-size:14px;color:#4a433d}
.mag-lists{display:grid;grid-template-columns:1fr 1fr;gap:40px}
.mag-lists h3{font-size:28px;margin:0 0 10px}
.mag-lists ul{list-style:none;margin:0;padding:0;font-size:14.5px}
.mag-lists li{position:relative;padding:7px 0 7px 28px;border-bottom:1px solid var(--line)}
.mag-lists li:before{position:absolute;left:2px;top:7px;font-weight:700}
.mag-in li:before{content:"✓";color:#2f7a45}
.mag-out li:before{content:"✕";color:var(--red)}
.mag-terms{font-size:13.5px;color:#4a433d;columns:2;column-gap:40px}
.mag-terms h1,.mag-terms h2,.mag-terms h3{font-family:"Open Sans",Arial,sans-serif;font-size:14px;font-weight:700;margin:14px 0 6px;break-after:avoid}
.mag-terms ul{padding-left:1.1em}
.mag-terms details summary{cursor:pointer}
.mag-foot{margin:70px 0 0;padding:40px 0 50px;background:var(--ink);color:#e9e2d6;font-size:13.5px}
.mag-foot .mag-wrap{display:flex;gap:24px;align-items:center;flex-wrap:wrap}
.mag-foot img{width:64px;height:64px;border-radius:50%;background:#fff;padding:2px}
.mag-foot a{color:#fff}
.mag-foot .mag-serif{font-size:24px;color:#fff}

@media (max-width:760px){
  .mag-wrap{padding:0 16px}
  .mag-cover{min-height:78vh}.mag-cover-in{padding:0 16px 36px}.mag-cover-logo{left:16px;top:16px;width:70px;height:70px}
  .mag-cover h1{font-size:44px}.mag-sec h2{font-size:32px}.mag-day h3{font-size:28px}.mag-dayno{font-size:60px}
  .mag-intro,.mag-route,.mag-daybody,.mag-lodge.one,.mag-prices,.mag-lists{grid-template-columns:1fr;gap:24px}
  .mag-map{height:320px}.mag-hero{aspect-ratio:16/9}.mag-terms{columns:1}
  .mag-daybody.stack .mag-aside{columns:1}
  .mag-lodge-ph{grid-template-columns:1fr 1fr}.mag-lodge-ph:not(.two) a:first-child{grid-column:1/3;aspect-ratio:3/2}
  .mag-lodge.one{gap:0}.mag-lodge.one .mag-lodge-ph a:first-child{grid-column:auto;min-height:220px}
  .mag-gal-pic{padding:0}.mag-gal .prev,.mag-gal .next{top:auto;bottom:6px}
}
@media print{
  @page{size:A4;margin:14mm 13mm}
  @page :first{margin:0}
  .mag{font-size:10.5pt;background:#fff}
  .mag-nav,.mag-noprint{display:none!important}
  .mag-wrap{max-width:none;padding:0}
  .mag-cover{height:297mm;min-height:0;break-after:page}
  .mag-cover-in{padding:0 16mm 22mm}.mag-cover-logo{top:14mm;left:16mm}
  .mag-sec{padding:10mm 0 2mm}
  /* One continuous document: only the cover has its own page, the sections and days follow on. */
  .leaflet-control-zoom{display:none}
  .mag-day{padding:9mm 0 2mm;break-inside:auto}
  .mag-hero{break-after:avoid;aspect-ratio:3/1}   /* lower band: a tall photo + heading left half-empty pages */
  .mag-hero,.mag-lodge-ph,.mag-stay,.mag-again,.mag-tip,tr,.mag-lists li{break-inside:avoid}
  .mag-dayhead,.mag-sec h2,.mag-sec h3{break-after:avoid}
  .mag-stays{break-before:avoid}
  .mag-map{height:110mm}
  .mag-lodge-ph{break-after:avoid}.mag-lodge-ph button,.mag-gal{display:none!important}
  .mag-foot{margin-top:10mm;break-inside:avoid}
  .mag a{text-decoration:none}
}
';
}

/** The document body (HTML). $publicUrl: link to the digital itinerary, shown in the footer (PDF).
 *  $printBtn: the "Download PDF" button in the nav (the client's page; the Hub has its own PDF in the bar). */
function iti_mag_render(array $D, string $publicUrl = '', bool $printBtn = true): string {
    $T = $D['T'];
    $M = iti_mag_labels($D['lang']);
    $stays = iti_mag_stays($D['days'], $T);
$cover = iti_mag_cover($D);
    $routeNames = iti_mag_route_names($D['days']);
    $map = isset($D['map']) ? $D['map'] : ['route' => [], 'markers' => [], 'legend' => []];
    $hasMap = count($map['markers']) >= 2;
    $nNights = 0; foreach ($stays as $s) $nNights += $s['nights'];
    $lodgeNames = []; foreach ($stays as $s) $lodgeNames[$s['lodge']] = true;
    $seenLodge = []; $seenDestPhoto = [];
    $days = iti_mag_compact_days($D['days'], $T, $M);   // beach days in one hotel → one block
    $paxLabel = iti_mag_pax($D, $M);
    $dateRange = iti_mag_date_range($D, $M);
    ob_start(); ?>
<div class="mag" lang="<?= h($D['lang']) ?>">

  <section class="mag-cover"<?= $cover !== '' ? ' style="background-image:url(\'' . h(iti_photo_variant($cover, 1600)) . '\')"' : '' ?>>
    <?php if ($D['logo']): ?><img class="mag-cover-logo" src="<?= h($D['logo']) ?>" alt="Savannah Explorers"><?php endif; ?>
    <div class="mag-cover-in">
      <div class="mag-kicker"><?= h($T['kicker']) ?></div>
      <h1><?= h($D['title']) ?></h1>
      <?php if ($D['subtitle'] !== ''): ?><p class="mag-cover-sub"><?= h($D['subtitle']) ?></p><?php endif; ?>
      <?php if ($routeNames && $D['subtitle'] === ''): ?><p class="mag-cover-route"><?= h(implode(' · ', $routeNames)) ?></p><?php endif; ?>
      <div class="mag-pills">
        <?php if ($dateRange !== ''): ?><span class="mag-pill"><?= h($dateRange) ?></span><?php endif; ?>
        <span class="mag-pill"><?= h($D['duration']) ?></span>
        <span class="mag-pill"><?= h($T['safari_pill']) ?></span>
        <?php if ($paxLabel !== ''): ?><span class="mag-pill"><?= h($paxLabel) ?></span><?php endif; ?>
      </div>
    </div>
  </section>

  <nav class="mag-nav"><div class="mag-wrap">
    <a href="#mag-overview"><?= h($M['overview']) ?></a>
    <?php if ($hasMap || $stays): ?><a href="#mag-route"><?= h($M['route']) ?></a><?php endif; ?>
    <span class="sep"></span>
    <span class="lbl"><?= h($M['days_nav']) ?></span>
    <?php foreach ($days as $d): ?><a class="d" href="#day-<?= (int)$d['n'] ?>" title="<?= h(iti_mag_day_kicker($d, $T, $M) . ($d['title'] !== '' ? ' · ' . $d['title'] : '')) ?>"><?= h(iti_mag_day_no($d)) ?></a><?php endforeach; ?>
    <span class="sep"></span>
    <?php if ($D['prices']): ?><a href="#mag-prices"><?= h($M['prices_nav']) ?></a><?php endif; ?>
    <a href="#mag-info"><?= h($M['info_nav']) ?></a>
    <span style="flex:1"></span>
    <?php if ($printBtn): ?><a href="#" onclick="magPrint(this);return false" style="background:var(--red);color:#fff">⤓ <?= h($M['pdf']) ?></a><?php endif; ?>
  </div></nav>

  <div class="mag-wrap">

    <section class="mag-sec" id="mag-overview">
      <div class="mag-kicker"><?= h($T['brief']) ?></div>
      <h2><?= h($M['overview']) ?></h2>
      <div class="mag-intro">
        <div class="mag-intro-txt"><?= iti_doc_paras($D['intro']) ?></div>
        <aside class="mag-facts">
          <div class="mag-kicker"><?= h($M['facts']) ?></div>
          <dl>
            <dt><?= h(ucfirst($T['days'])) ?></dt><dd><?= h($D['duration']) ?></dd>
            <?php if ($routeNames): ?><dt><?= h($M['destinations']) ?></dt><dd><?= h(implode(', ', $routeNames)) ?></dd><?php endif; ?>
            <?php if ($lodgeNames): ?><dt><?= h($M['lodges']) ?></dt><dd><?= implode('<br>', array_map('h', iti_mag_lodge_nights($stays, $T))) ?></dd><?php endif; ?>
            <?php if ($dateRange !== ''): ?><dt><?= h($M['dates']) ?></dt><dd><?= h($dateRange) ?></dd><?php endif; ?>
            <?php if ($paxLabel !== ''): ?><dt><?= h(ucfirst($T['pax'])) ?></dt><dd><?= h($paxLabel) ?></dd><?php endif; ?>
          </dl>
        </aside>
      </div>
    </section>

    <?php if ($hasMap || $stays): ?>
    <section class="mag-sec" id="mag-route">
      <div class="mag-kicker"><?= h($D['duration']) ?></div>
      <h2><?= h($M['route']) ?></h2>
      <?php if ($hasMap): ?>
      <div class="mag-route">
        <div class="mag-map" id="mag-map" data-map="<?= h(json_encode($map, JSON_UNESCAPED_UNICODE)) ?>"></div>
        <ol class="mag-legend">
          <?php foreach ($map['legend'] as $l): $ap = $l['role'] !== 'stop'; ?>
            <li><span class="n<?= $ap ? ' ap' : '' ?>"><?= $ap ? '✈' : (int)$l['num'] ?></span>
              <span><?= h($l['name']) ?>
                <small><?= $ap ? h($l['role'] === 'start' ? $M['start'] : $M['end']) . ($l['code'] ? ' · ' . h($l['code']) : '') : '' ?><?= $l['dist'] !== null ? ($ap ? ' · ' : '') . '≈ ' . number_format($l['dist'], 0, ',', '.') . ' ' . h($M['km']) : '' ?></small></span></li>
          <?php endforeach; ?>
        </ol>
      </div>
      <?php endif; ?>
      <?php if ($stays): ?>
        <h3 class="mag-serif" style="font-size:28px;margin:44px 0 16px"><?= h($M['stays']) ?></h3>
        <div class="mag-stays">
          <?php foreach ($stays as $s): ?>
            <a class="mag-stay" href="#day-<?= (int)$s['day'] ?>" style="text-decoration:none;color:inherit">
              <?php if ($s['photo'] !== ''): ?><img class="mag-stay-img" src="<?= h(iti_photo_variant($s['photo'], 480)) ?>" alt="<?= h($s['lodge']) ?>" loading="lazy" decoding="async"><?php else: ?><div class="mag-stay-img"></div><?php endif; ?>
              <div class="mag-stay-b">
                <div class="mag-stay-day"><?= h(iti_mag_stay_kicker($s, $T)) ?></div>
                <div class="mag-stay-name"><?= h($s['lodge']) ?></div>
                <div class="mag-stay-meta"><?= $s['dest'] !== '' ? h($s['dest']) . ' · ' : '' ?><?= (int)$s['nights'] ?> <?= h($s['nights'] === 1 ? $T['night1'] : $T['nights']) ?><?= $s['meals'] !== '' ? ' · ' . h($s['meals']) : '' ?><?= $s['room'] !== '' ? ' · ' . h($s['room']) : '' ?></div>
              </div>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="mag-sec" id="mag-days">
      <div class="mag-kicker"><?= h($T['program']) ?></div>
      <?php foreach ($days as $i => $d):
          $photo = ($d['dest_photo'] !== '' && empty($seenDestPhoto[$d['dest_photo']])) ? $d['dest_photo'] : '';
          if ($photo !== '') $seenDestPhoto[$photo] = true;
          $lk = $d['lodge_key'] !== '' ? $d['lodge_key'] : $d['lodge'];
          $prevSame = $i > 0 && $d['lodge'] !== '' && ($days[$i - 1]['lodge_key'] !== '' ? $days[$i - 1]['lodge_key'] : $days[$i - 1]['lodge']) === $lk;
          $firstLodge = $d['lodge'] !== '' && !isset($seenLodge[$lk]);
          $aside = $d['dest_desc'] !== '';
          // Two columns side by side only when the day text is about as long as the destination text; else stacked.
          $stack = $aside && mb_strlen($d['dest_desc']) > 1.3 * (mb_strlen((string)$d['narrative']) + 60 * count($d['activities']));
      ?>
      <article class="mag-day" id="day-<?= (int)$d['n'] ?>">
        <?php for ($k = (int)$d['n'] + 1; $k <= (int)($d['n_to'] ?? 0); $k++): ?><span id="day-<?= $k ?>"></span><?php endfor; /* links to a day inside a block */ ?>
        <?php if ($photo !== ''): ?>
          <figure class="mag-hero"><img src="<?= h(iti_photo_variant($photo, 1600)) ?>"<?= ($ss = iti_photo_srcset($photo)) !== '' ? ' srcset="' . h($ss) . '" sizes="(max-width: 760px) 100vw, 930px"' : '' ?> alt="<?= h($d['dest']) ?>" loading="lazy" decoding="async">
            <figcaption><div class="mag-dayhead"><div class="mag-dayno"><small><?= h(iti_mag_day_kicker($d, $T, $M)) ?></small><?= h(iti_mag_day_no($d)) ?></div><h3><?= h($d['title']) ?></h3></div></figcaption>
          </figure>
        <?php else: ?>
          <div class="mag-dayhead"><div class="mag-dayno"><small><?= h(iti_mag_day_kicker($d, $T, $M)) ?></small><?= h(iti_mag_day_no($d)) ?></div><h3><?= h($d['title']) ?></h3></div>
        <?php endif; ?>

        <div class="mag-chips">
          <?php foreach ($d['flights'] ?? [] as $fl): ?><span class="mag-chip"><b>✈</b><?= h($fl) ?></span><?php endforeach; ?>
          <?php foreach ($d['transfers'] as $tr): ?><span class="mag-chip"><b>⇢</b><?= h($tr) ?></span><?php endforeach; ?>
          <span class="mag-chip"><b><?= h($T['meals']) ?></b><?= h($d['meals']) ?></span>
          <?php if ($d['lodge'] !== ''): ?><span class="mag-chip"><b><?= h($T['overnight']) ?></b><?= h($d['lodge']) ?><?= $d['room'] !== '' ? ' · ' . h($d['room']) : '' ?></span><?php endif; ?>
        </div>

        <div class="mag-daybody<?= !$aside ? ' solo' : ($stack ? ' stack' : '') ?>">
          <div>
            <?= iti_doc_paras($d['narrative']) ?>
            <?php if ($d['activities']): ?><p class="mag-acts"><b><?= h($T['activities']) ?></b><?= h(implode(' · ', $d['activities'])) ?></p><?php endif; ?>
          </div>
          <?php if ($aside): ?>
            <aside class="mag-aside">
              <div class="mag-kicker"><?= h($M['about_dest']) ?></div>
              <h4><?= h($d['dest']) ?></h4>
              <?= iti_doc_paras($d['dest_desc']) ?>
            </aside>
          <?php endif; ?>
        </div>

        <?php if ($firstLodge): $seenLodge[$lk] = (int)$d['n']; $gal = $d['lodge_gallery']; $ph = array_slice($gal, 0, 3); ?>
          <div class="mag-lodge<?= count($ph) === 1 ? ' one' : '' ?>">
            <?php if ($ph): ?>
              <div class="mag-lodge-ph<?= count($ph) === 2 ? ' two' : '' ?>" data-name="<?= h($d['lodge']) ?>" data-gal="<?= h(json_encode(array_map(function ($g) use ($M) { return [iti_photo_variant($g['url'], 1600), iti_mag_photo_caption($g, $M)]; }, $gal), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">
                <?php foreach ($ph as $k => $g): $cap = iti_mag_photo_caption($g, $M); ?><a href="<?= h(iti_photo_variant($g['url'], 1600)) ?>" target="_blank" data-i="<?= $k ?>"><img src="<?= h(iti_photo_variant($g['url'], 960)) ?>" alt="<?= h($d['lodge'] . ($cap !== '' ? ' — ' . $cap : '')) ?>" loading="lazy" decoding="async"><?php if ($cap !== ''): ?><span><?= h($cap) ?></span><?php endif; ?></a><?php endforeach; ?>
                <?php if (count($gal) > count($ph)): ?><button type="button"><?= h($M['ph_all']) ?> (<?= count($gal) ?>)</button><?php endif; ?>
              </div>
            <?php endif; ?>
            <div class="mag-lodge-b">
              <div class="mag-kicker"><?= h($T['overnight']) ?></div>
              <h4><?= h($d['lodge']) ?></h4>
              <?= iti_doc_paras($d['lodge_desc']) ?>
              <div class="mag-lodge-meta">
                <?= h($d['lodge_area'] ?? '') ?>
                <?php if ($d['lodge_url'] !== ''): ?><?= !empty($d['lodge_area']) ? ' · ' : '' ?><a href="<?= h($d['lodge_url']) ?>" target="_blank" rel="noopener"><?= h($M['website']) ?> ↗</a><?php endif; ?>
              </div>
            </div>
          </div>
        <?php elseif ($d['lodge'] !== '' && !$prevSame): ?>
          <div class="mag-again"><span class="mag-kicker"><?= h($T['overnight']) ?></span><br><b><?= h($d['lodge']) ?></b> — <a href="#day-<?= (int)$seenLodge[$lk] ?>"><?= h($M['see_day']) ?> <?= (int)$seenLodge[$lk] ?></a></div>
        <?php endif; ?>
        <?php if (!empty($d['tip_note'])): ?><p class="mag-tip"><?= h($d['tip_note']) ?></p><?php endif; ?>
      </article>
      <?php endforeach; ?>
    </section>

    <?php if ($D['prices']): ?>
    <section class="mag-sec" id="mag-prices">
      <div class="mag-kicker"><?= h($T['pp']) ?></div>
      <h2><?= h($T['prices']) ?></h2>
      <div class="mag-prices">
        <table>
          <tr><th><?= h($T['group']) ?></th><th style="text-align:right"><?= h($T['pp']) ?></th></tr>
          <?php foreach ($D['prices'] as $pr): ?>
            <tr<?= iti_doc_price_bold($pr) ? ' style="font-weight:700"' : '' ?>><td><?= h($pr['label'] ?? '') ?></td><td class="num"><?= h(isset($pr['price']) ? number_format((float)$pr['price'], 0, ',', '.') . ' ' . ($pr['currency'] ?? 'USD') : '') ?></td></tr>
          <?php endforeach; ?>
        </table>
        <?php if ($D['price_notes'] !== ''): ?><div class="mag-notes"><?= iti_doc_paras($D['price_notes']) ?></div><?php endif; ?>
      </div>
    </section>
    <?php endif; ?>

    <?php if ($D['incl'] || $D['excl']): ?>
    <section class="mag-sec">
      <div class="mag-lists">
        <?php if ($D['incl']): ?><div class="mag-in"><h3><?= h($T['incl']) ?></h3><ul><?php foreach ($D['incl'] as $x): ?><li><?= h($x) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
        <?php if ($D['excl']): ?><div class="mag-out"><h3><?= h($T['excl']) ?></h3><ul><?php foreach ($D['excl'] as $x): ?><li><?= h($x) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
      </div>
    </section>
    <?php endif; ?>

    <section class="mag-sec" id="mag-info">
      <h2><?= h($T['contacts']) ?></h2>
      <table>
        <tr><th><?= h($T['ref']) ?></th><th><?= h($T['phone']) ?></th><th><?= h($T['email']) ?></th></tr>
        <?php foreach ($D['contacts'] as $c): ?>
          <tr><td><?= h($c['name']) ?></td><td><?= h($c['phone']) ?></td><td><?= $c['email'] !== '' ? '<a href="mailto:' . h($c['email']) . '">' . h($c['email']) . '</a>' : '' ?></td></tr>
        <?php endforeach; ?>
      </table>
      <?php if ($D['terms'] !== ''): ?>
        <h3 class="mag-serif" style="font-size:28px;margin:44px 0 14px"><?= h($T['terms']) ?></h3>
        <div class="mag-terms"><?= strpos($D['terms'], '<') !== false ? iti_sanitize_richtext($D['terms']) : iti_doc_paras($D['terms']) ?></div>
      <?php endif; ?>
    </section>
  </div>

  <footer class="mag-foot"><div class="mag-wrap">
    <?php if ($D['logo']): ?><img src="<?= h($D['logo']) ?>" alt=""><?php endif; ?>
    <div>
      <div class="mag-serif">Savannah Explorers</div>
      <?php $fMail = (string)($D['contacts'][0]['email'] ?? '');   // '' on the agency link (emergency phone only) ?><?= h($D['contacts'][0]['phone'] ?? '') ?><?= $fMail !== '' ? ' · <a href="mailto:' . h($fMail) . '">' . h($fMail) . '</a>' : '' ?>

      <?php if ($publicUrl !== ''): ?><br><a href="<?= h($publicUrl) ?>" target="_blank" style="display:inline-block;margin-top:10px;background:var(--red);color:#fff;font-weight:700;padding:7px 16px;border-radius:18px;text-decoration:none"><?= h($M['online_btn']) ?> →</a><?php endif; ?>
    </div>
  </div></footer>
  <div class="mag-gal" id="mag-gal" role="dialog" aria-modal="true" hidden style="display:none">
    <div class="mag-gal-top"><b></b><span></span><button type="button" class="x" aria-label="<?= h($M['ph_close']) ?>" title="<?= h($M['ph_close']) ?>">×</button></div>
    <div class="mag-gal-pic"><img alt=""></div>
    <div class="mag-gal-cap"></div>
    <button type="button" class="prev" aria-label="<?= h($M['ph_prev']) ?>">‹</button><button type="button" class="next" aria-label="<?= h($M['ph_next']) ?>">›</button>
  </div>
</div>
<?php
    return (string)ob_get_clean();
}

/**
 * Full-screen gallery of a lodge card (data-gal = [[url, caption], …]): arrows, keys, swipe; the phone's Back button
 * closes it. Without JS a photo opens in a new tab.
 */
function iti_mag_gallery_js(): string {
    return <<<'JS'
(function(){
  var box = document.getElementById('mag-gal');
  if (!box) return;
  var img = box.querySelector('.mag-gal-pic img'), name = box.querySelector('.mag-gal-top b'), num = box.querySelector('.mag-gal-top span');
  var cap = box.querySelector('.mag-gal-cap'), prev = box.querySelector('.prev'), next = box.querySelector('.next'), x = box.querySelector('.x');
  var list = [], i = 0, open = false, from = null, x0 = null;
  function show(n) {
    i = (n + list.length) % list.length;
    if (img.src !== list[i][0]) { img.style.opacity = 0; img.src = list[i][0]; }   // the old photo never shows under the new caption
    img.alt = name.textContent + (list[i][1] ? ' — ' + list[i][1] : '');
    cap.textContent = list[i][1]; num.textContent = (i + 1) + ' / ' + list.length;
    prev.style.display = next.style.display = list.length > 1 ? '' : 'none';
    if (list.length > 1) new Image().src = list[(i + 1) % list.length][0];   // the next one is ready
  }
  function hide() {
    if (!open) return;
    open = false; box.hidden = true; box.style.display = 'none'; document.documentElement.style.overflow = ''; img.removeAttribute('src');   // reopened: loads again
    if (from) from.focus({preventScroll: true});
  }
  function close() { if (open) history.back(); }   // → popstate → hide()
  document.querySelectorAll('.mag-lodge-ph').forEach(function (ph) {
    ph.addEventListener('click', function (e) {
      var t = e.target.closest('a,button');
      if (!t || e.ctrlKey || e.metaKey || e.shiftKey) return;
      e.preventDefault();
      list = JSON.parse(ph.getAttribute('data-gal')); name.textContent = ph.getAttribute('data-name');
      from = t; open = true; box.hidden = false; box.style.display = ''; document.documentElement.style.overflow = 'hidden';
      history.pushState({magGal: 1}, '');
      show(+(t.getAttribute('data-i') || 0)); x.focus({preventScroll: true});
    });
  });
  img.addEventListener('load', function () { img.style.opacity = 1; });
  window.addEventListener('popstate', hide);
  x.addEventListener('click', close);
  prev.addEventListener('click', function () { show(i - 1); });
  next.addEventListener('click', function () { show(i + 1); });
  box.querySelector('.mag-gal-pic').addEventListener('click', function (e) { if (e.target !== img) close(); });
  document.addEventListener('keydown', function (e) {
    if (!open) return;
    if (e.key === 'Escape') close();
    else if (e.key === 'ArrowLeft') show(i - 1);
    else if (e.key === 'ArrowRight') show(i + 1);
    else if (e.key === 'Tab') {   // the focus stays in the gallery
      var b = Array.prototype.filter.call(box.querySelectorAll('button'), function (k) { return k.style.display !== 'none'; });
      e.preventDefault();
      b[(b.indexOf(document.activeElement) + (e.shiftKey ? b.length - 1 : 1)) % b.length].focus();
    }
  });
  box.addEventListener('touchstart', function (e) { x0 = e.touches.length === 1 ? e.touches[0].clientX : null; }, {passive: true});
  box.addEventListener('touchend', function (e) {
    if (x0 === null || list.length < 2 || (window.visualViewport && visualViewport.scale > 1.05)) return;   // zoomed in: the finger moves the photo
    var d = e.changedTouches[0].clientX - x0; x0 = null;
    if (Math.abs(d) > 45) show(i + (d < 0 ? 1 : -1));
  }, {passive: true});
})();
JS;
}

/** Leaflet map from the data-map JSON (iti_get_program_map()). Static fallback if Leaflet is missing. */
function iti_mag_map_js(): string {
    return <<<'JS'
// "Download PDF": photos load as you scroll, so load them all first, then print (max 15 s).
function magPrint(btn) {
  var imgs = Array.prototype.slice.call(document.querySelectorAll('.mag img[src]'));   // not the closed gallery's
  imgs.forEach(function (i) { i.loading = 'eager'; });
  var label = btn ? btn.innerHTML : '';
  if (btn) btn.innerHTML = '…';
  var done = false, go = function () { if (done) return; done = true; if (btn) btn.innerHTML = label; window.print(); };
  Promise.all(imgs.map(function (i) {
    return i.complete && i.naturalWidth ? null : new Promise(function (r) { i.addEventListener('load', r); i.addEventListener('error', r); });
  })).then(go);
  setTimeout(go, 15000);
}
(function(){
  var el = document.getElementById('mag-map');
  if (!el || !window.L) return;
  var M = JSON.parse(el.getAttribute('data-map') || '{}');
  if (!M.markers || M.markers.length < 2) return;
  var map = L.map(el, {scrollWheelZoom:false, zoomControl:true, attributionControl:true});
  L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Topo_Map/MapServer/tile/{z}/{y}/{x}',
    {maxZoom:13, attribution:'Tiles &copy; Esri'}).addTo(map);
  var line = M.route.map(function(p){ return [p.lat, p.lng]; });
  L.polyline(line, {color:'#ffffff', weight:7, opacity:.8}).addTo(map);
  L.polyline(line, {color:'#B3241C', weight:3.5, opacity:.95, dashArray:'2 7', lineCap:'round'}).addTo(map);
  M.markers.forEach(function(m){
    var txt = m.label || '✈', wide = txt.length > 2, w = wide ? 14 + txt.length * 7 : 28;
    var cls = 'mag-pin' + (m.label ? '' : ' ap') + (wide ? ' wide' : '');
    L.marker([m.lat, m.lng], {icon:L.divIcon({className:'', html:'<div class="'+cls+'">'+txt+'</div>', iconSize:[w,28], iconAnchor:[w/2,14]})})
      .bindTooltip(m.name, {direction:'top', offset:[0,-12]}).addTo(map);
  });
  map.fitBounds(L.latLngBounds(line).pad(0.12));
  // Print: open collapsed parts and refit the map to the printed size.
  window.addEventListener('beforeprint', function(){
    document.querySelectorAll('.mag img[loading="lazy"]').forEach(function(i){ i.loading = 'eager'; });
    document.querySelectorAll('.mag details').forEach(function(d){ d.open = true; });
    map.invalidateSize(); map.fitBounds(L.latLngBounds(line).pad(0.12));
  });
})();
JS;
}

/** Full standalone HTML page (public link / internal preview). $bar: optional toolbar above the document. */
function iti_mag_page(array $D, string $bar = '', string $publicUrl = '', bool $printBtn = true): void {
    header('Content-Type: text/html; charset=utf-8');
    ?><!DOCTYPE html>
<html lang="<?= h($D['lang']) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($D['title']) ?> — Savannah Explorers</title>
<meta name="robots" content="noindex">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,500;0,600;1,500&family=Open+Sans:wght@400;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<style>
html,body{margin:0;background:#fffdf9}
.etn-bar{font-family:"Open Sans","Segoe UI",Arial,sans-serif;font-size:13px;display:flex;gap:6px;align-items:center;flex-wrap:wrap;
         margin:0;padding:8px 16px;background:#231f1c;color:#fff}
.etn-bar a{color:#e9e2d6;text-decoration:none;padding:4px 10px;border-radius:14px;font-weight:600}
.etn-bar a.on{background:#B3241C;color:#fff}
.etn-bar .sep{flex:1}
.etn-bar button{font:inherit}
@media print{.etn-bar{display:none}}
<?= iti_mag_css() ?>
</style>
</head>
<body>
<?= $bar ?>
<?= iti_mag_render($D, $publicUrl, $printBtn) ?>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script><?= iti_mag_map_js() ?></script>
<script><?= iti_mag_gallery_js() ?></script>
</body>
</html>
<?php
}
